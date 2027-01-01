<?php

namespace App\Support\Keuangan;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Jurnal umum dibaca LANGSUNG dari tabel transaksi — pengganti view TKVIEW_ACCOUNTS
 * (dan turunannya _LABARUGI / _NERACA1) untuk laporan keuangan.
 *
 * Katalog cabangnya (JurnalCabang, dirawat di PHP; diturunkan dari DDL view) berbentuk
 * SAMA dengan view: TXN_NAME, TXN_ACC, TXN_ACC_K, SHIFT, TXN_DATE, TXN_D, TXN_K, termasuk
 * baris cermin tiap transaksi. Bedanya, tiap cabang dijalankan SENDIRI (lihat sqlCabang):
 *   - cabang yang akunnya akun konfigurasi (tkacc_confacctxns) dan bukan akun yang diminta
 *     dibuang di PHP, sama sekali tidak dikirim ke Oracle;
 *   - cabang yang akunnya kolom tabel sumber diberi predikat `kolom IN (?)`;
 *   - predikat tanggal sargable ditanam di TIAP cabang (bukan di luar).
 * Hasilnya untuk akun kas hanya 12 cabang (24 baris) yang benar-benar dibaca.
 *
 * Konvensi sisi: baris `txn_acc = akun` adalah baris MILIK akun itu (txn_d/txn_k = debit/kredit
 * akun itu sendiri); baris `txn_acc_k = akun` adalah baris cermin milik akun lawan.
 */
final class Jurnal
{
    public const SISI_ACC  = 'txn_acc';
    public const SISI_ACCK = 'txn_acc_k';

    private static ?array $konfigurasi = null;

    /** conf_id => acc_id dari tkacc_confacctxns (di-cache satu request). */
    public static function konfigurasiAkun(): array
    {
        return self::$konfigurasi ??= DB::table('tkacc_confacctxns')
            ->pluck('acc_id', 'conf_id')
            ->map(fn ($accId) => (string) $accId)
            ->all();
    }

    private static function isKonfigurasi(string $ekspresi): bool
    {
        return str_starts_with($ekspresi, 'conf:');
    }

    private static function akunKonfigurasi(string $ekspresi, array $petaKonfigurasi): ?string
    {
        return $petaKonfigurasi[substr($ekspresi, 5)] ?? null;
    }

    /**
     * SATU-SATUNYA pembuat SQL jurnal: satu cabang katalog = satu SELECT berkolom txn_name, txn_acc, txn_acc_k,
     * shift, txn_date, txn_d, txn_k. Semua pemakai (Buku Besar, Saldo Kas, Laba Rugi, Neraca, tutup buku, API
     * SIKEU) lewat sini, jadi tabel baru / berubah cukup diurus di JurnalCabang.
     *
     * JANGAN digabung dengan UNION ALL: Oracle 10.2.0.1 (DB lokal) terbukti memberi WRONG RESULT yang bergantung
     * pada cabang mana yang ikut (akun 4.1BB tahun 2025 sendiri → kredit 8,19 M; bersama 2.1A04 → 3,01 M, yang
     * benar) sampai ORA-01426, dan hint optimizer tidak menolong. Lihat docs/jurnal-keuangan.md.
     *
     * $accIdList null = semua akun; selain itu hanya baris yang kolom $sisi-nya termasuk daftar.
     * Hasil [sql, binding], atau null bila cabang ini tidak memuat akun yang diminta.
     */
    private static function sqlCabang(array $cabang, string $dari, string $sampai, ?array $accIdList = null, string $sisi = self::SISI_ACC): ?array
    {
        $petaKonfigurasi = self::konfigurasiAkun();
        $akunSisi        = $sisi === self::SISI_ACCK ? $cabang['akunLawan'] : $cabang['akun'];
        $saringAkun      = $accIdList !== null && !self::isKonfigurasi($akunSisi);

        if ($accIdList !== null && !$saringAkun && !in_array(self::akunKonfigurasi($akunSisi, $petaKonfigurasi), $accIdList, true)) {
            return null;
        }

        // Akun konfigurasi → binding literal (NULL bila belum dipetakan), kolom → apa adanya.
        $bindingList     = [];
        $sqlAkunPerKolom = [];
        foreach (['akun', 'akunLawan'] as $kolom) {
            $sqlAkunPerKolom[$kolom] = $cabang[$kolom];
            if (self::isKonfigurasi($cabang[$kolom])) {
                $sqlAkunPerKolom[$kolom] = '?';
                $bindingList[]           = self::akunKonfigurasi($cabang[$kolom], $petaKonfigurasi);
            }
        }

        $sql = "select {$cabang['label']} txn_name, {$sqlAkunPerKolom['akun']} txn_acc, {$sqlAkunPerKolom['akunLawan']} txn_acc_k, {$cabang['shift']} shift, "
            . "{$cabang['tanggal']} txn_date, {$cabang['debit']} txn_d, {$cabang['kredit']} txn_k from {$cabang['from']}"
            . " where {$cabang['tanggal']} >= TO_DATE(?,'YYYY-MM-DD') and {$cabang['tanggal']} < TO_DATE(?,'YYYY-MM-DD') + 1"
            . ($cabang['where'] !== '' ? " and ({$cabang['where']})" : '');
        array_push($bindingList, $dari, $sampai);

        if ($saringAkun) {
            $sql .= " and {$akunSisi} in (" . implode(',', array_fill(0, count($accIdList), '?')) . ')';
            array_push($bindingList, ...$accIdList);
        }

        return [$sql, $bindingList];
    }

    /**
     * Baris jurnal satu akun pada rentang tanggal (inklusif), urut tanggal.
     * $sisi: kolom yang harus sama dengan $accId — SISI_ACC (baris milik akun) atau SISI_ACCK (baris lawan).
     */
    public static function baris(string $accId, string $sisi, string $dari, string $sampai): Collection
    {
        $jurnalRows = [];
        foreach (JurnalCabang::semua() as $cabang) {
            $sqlDanBinding = self::sqlCabang($cabang, $dari, $sampai, [$accId], $sisi);
            if ($sqlDanBinding !== null) {
                array_push($jurnalRows, ...DB::select(...$sqlDanBinding));
            }
        }

        return collect($jurnalRows)->sortBy('txn_date')->values();
    }

    /**
     * Arus D/K per akun: [acc_id => ['debit' => float, 'kredit' => float]], akun tanpa transaksi tetap ada (nol).
     * Tiap panggilan menjalankan semua cabang terkait, jadi kumpulkan akunnya dalam satu panggilan.
     * $sampaiShift: hari terakhir dipotong sampai shift itu (6i: yyyymmdd||shift).
     */
    public static function arusPerAkunPerCabang(array $accIdList, string $dari, string $sampai, string $sisi = self::SISI_ACC, ?string $sampaiShift = null): array
    {
        $accIdList = array_values(array_unique(array_map('strval', $accIdList)));
        $arusPerAkun = array_fill_keys($accIdList, ['debit' => 0.0, 'kredit' => 0.0]);
        if ($accIdList === []) {
            return $arusPerAkun;
        }

        foreach (JurnalCabang::semua() as $cabang) {
            $sqlDanBinding = self::sqlCabang($cabang, $dari, $sampai, $accIdList, $sisi);
            if ($sqlDanBinding === null) {
                continue;
            }
            [$sql, $bindingList] = $sqlDanBinding;
            $saringShift = '';
            if ($sampaiShift !== null && $sampaiShift !== '') {
                $saringShift = " where (txn_date < TO_DATE(?,'YYYY-MM-DD') or shift <= ?)";
                array_push($bindingList, $sampai, $sampaiShift);
            }

            foreach (DB::select("select {$sisi} acc_id, sum(nvl(txn_d,0)) total_debit, sum(nvl(txn_k,0)) total_kredit from ({$sql}) j{$saringShift} group by {$sisi}", $bindingList) as $row) {
                $accId = (string) $row->acc_id;
                if (isset($arusPerAkun[$accId])) {
                    $arusPerAkun[$accId]['debit'] += (float) $row->total_debit;
                    $arusPerAkun[$accId]['kredit'] += (float) $row->total_kredit;
                }
            }
        }

        return $arusPerAkun;
    }

    /**
     * Kunci tetap satu cabang katalog (12 heksa dari definisinya). Dipakai SIKEU untuk mengenali cabang
     * antar-snapshot: berubah HANYA bila definisi cabangnya di JurnalCabang diubah — dan itu memang perubahan.
     * Kecuali cabang ber-kunciTetap: query-nya ditulis ulang, isi barisnya sama, jadi kunci lamanya dipertahankan.
     */
    public static function kunciCabang(array $cabang): string
    {
        return $cabang['kunciTetap'] ?? substr(sha1(json_encode($cabang)), 0, 12);
    }

    /**
     * SEMUA baris jurnal satu cabang pada rentang tanggal (inklusif), semua akun — dipakai API SIKEU. Akun
     * konfigurasi yang belum dipetakan di tkacc_confacctxns keluar NULL, barisnya tetap ikut supaya transaksi
     * tidak hilang.
     */
    public static function barisCabang(array $cabang, string $dari, string $sampai): array
    {
        return DB::select(...self::sqlCabang($cabang, $dari, $sampai));
    }

    /**
     * Saldo awal tahun (tktxn_saldoawalakuns) untuk sekumpulan akun:
     * [acc_id => ['debit' => sa_acc_d, 'kredit' => sa_acc_k]], akun tanpa baris = nol.
     */
    public static function saldoAwalPerAkun(array $accIdList, int $tahun): array
    {
        $accIdList    = array_values(array_unique(array_map('strval', $accIdList)));
        $saldoList = array_fill_keys($accIdList, ['debit' => 0.0, 'kredit' => 0.0]);

        foreach (array_chunk($accIdList, 900) as $kelompokAkun) {
            $rows = DB::table('tktxn_saldoawalakuns')
                ->whereIn('acc_id', $kelompokAkun)
                ->where('sa_year', (string) $tahun)
                ->get();
            foreach ($rows as $baris) {
                $saldoList[(string) $baris->acc_id] = [
                    'debit'  => (float) ($baris->sa_acc_d ?? 0),
                    'kredit' => (float) ($baris->sa_acc_k ?? 0),
                ];
            }
        }

        return $saldoList;
    }

    /** Nama akun untuk kumpulan acc_id (query kecil terpisah; jangan join di atas jurnal). */
    public static function namaAkun(iterable $accIdList): array
    {
        $accIdList = collect($accIdList)->filter()->unique()->values()->all();

        return $accIdList === [] ? [] : DB::table('acmst_accounts')
            ->whereIn('acc_id', $accIdList)
            ->pluck('acc_name', 'acc_id')
            ->all();
    }
}
