<?php

namespace App\Support\Keuangan;

use Illuminate\Support\Facades\DB;

/**
 * Tutup buku tahunan saldo supplier — meniru PERSIS tutup buku Forms 6i ke
 * TKTXN_SALDOAWALHUTANGS[NON] (dibuktikan di data lokal 2026-11-18: DP 142/142 & 147/147,
 * hutang 142/142 & 145/147 — 2 sisanya berubah setelah Forms menutup buku).
 *
 *   SAH_VALUE     (T+1) = SAH_VALUE (T) + Σ nilai nota H/L tahun T (imtxn_receivehdrs[non] + detail)
 *                         − Σ (cashout_value + cashout_value_topup) tahun T
 *   SAH_VALUE_TOP (T+1) = SAH_VALUE_TOP (T) + Σ setor DP tahun T − Σ cashout_value_topup tahun T
 *
 * Opname saldo DP SENGAJA tidak dimasukkan: dengan begitu tutup buku dari Forms maupun web
 * menghasilkan angka yang sama (opname tidak hilang). Opname tetap dihitung terpisah oleh
 * SaldoDpSupplier (Σ semua opname).
 *
 * Proses & Batal selalu untuk SELURUH supplier setahun (dijalankan TutupBukuTahunan).
 *
 * Nama tabel ditulis literal per jenis (keputusan user: auditor membaca SELECT dengan jelas).
 */
final class TutupBukuSupplier
{
    private const TABEL = [
        SaldoDpSupplier::JENIS_PBF => [
            'saldoAwal' => 'tktxn_saldoawalhutangs',
            'nota'      => 'imtxn_receivehdrs',
            'detailNota' => 'imtxn_receivedtls',
            'kasKeluar' => 'imtxn_cashouthdrs',
            'setor'     => 'imtxn_cashouthdrtopups',
        ],
        SaldoDpSupplier::JENIS_NON_MEDIS => [
            'saldoAwal' => 'tktxn_saldoawalhutangsnon',
            'nota'      => 'imtxn_receivehdrsnon',
            'detailNota' => 'imtxn_receivedtlsnon',
            'kasKeluar' => 'imtxn_cashouthdrsnon',
            'setor'     => 'imtxn_cashouthdrtopupsnon',
        ],
    ];

    /**
     * Hutang & DP awal T+1 per supplier hasil hitungan tahun T, berdampingan dengan yang sudah tersimpan (null = belum ada baris).
     *
     * @return array<int, array{suppId: string, namaSupplier: string,
     *   hutangAwal: float, beli: float, bayar: float, hutangHitung: float, hutangTersimpan: ?float,
     *   dpAwal: float, setor: float, pakaiDp: float, dpHitung: float, dpTersimpan: ?float}>
     */
    public static function hitungSaldoAwalSupplierBerikutnya(string $jenis, int $tahun): array
    {
        $tabelSupplier = self::TABEL[$jenis] ?? throw new \InvalidArgumentException("Jenis tidak dikenal: {$jenis}");
        $tahunDitutup = (string) $tahun;
        $tahunBerikutnya = (string) ($tahun + 1);
        $rentangTahun = ["{$tahunDitutup}-01-01", "{$tahunBerikutnya}-01-01"];

        // Tiap tabel transaksi dijumlah sendiri per supplier (tanpa view & UNION), digabung di PHP.
        // Nilai nota = Σ baris setelah dua lapis diskon − diskon nota + PPN + materai (rumus TOTALALL TKVIEW_RCVHDRS).
        $pembelianPerSupplier = self::perSupplier(DB::select(
            "select supp_id, sum(nvl(nilai_barang + materai + nilai_barang * ppn_persen / 100, 0)) total_beli
               from (select hd.supp_id, hd.rcv_no, nvl(hd.rcv_materai,0) materai, nvl(hd.rcv_ppn,0) ppn_persen,
                            sum((nvl(dt.qty,0) * nvl(dt.cost_price,0) * (1 - nvl(dt.dtl_persen,0) / 100) - nvl(dt.dtl_diskon,0))
                                * (1 - nvl(dt.dtl_persen1,0) / 100) - nvl(dt.dtl_diskon1,0)) - nvl(hd.rcv_diskon,0) nilai_barang
                       from {$tabelSupplier['nota']} hd left join {$tabelSupplier['detailNota']} dt on dt.rcv_no = hd.rcv_no
                      where hd.rcv_status in ('H','L')
                        and hd.rcv_date >= TO_DATE(?,'YYYY-MM-DD') and hd.rcv_date < TO_DATE(?,'YYYY-MM-DD')
                      group by hd.supp_id, hd.rcv_no, hd.rcv_materai, hd.rcv_ppn, hd.rcv_diskon)
              group by supp_id", $rentangTahun));
        $pembayaranPerSupplier = self::perSupplier(DB::select(
            "select supp_id, sum(nvl(cashout_value,0) + nvl(cashout_value_topup,0)) total_bayar, sum(nvl(cashout_value_topup,0)) total_pakai_dp
               from {$tabelSupplier['kasKeluar']}
              where cashout_date >= TO_DATE(?,'YYYY-MM-DD') and cashout_date < TO_DATE(?,'YYYY-MM-DD')
              group by supp_id", $rentangTahun));
        $setorDpPerSupplier = self::perSupplier(DB::select(
            "select supp_id, sum(nvl(cashout_value,0)) total_setor from {$tabelSupplier['setor']}
              where cashout_date >= TO_DATE(?,'YYYY-MM-DD') and cashout_date < TO_DATE(?,'YYYY-MM-DD')
              group by supp_id", $rentangTahun));
        $saldoAwalPerSupplier = self::perSupplier(DB::table($tabelSupplier['saldoAwal'])->where('sah_year', $tahunDitutup)->get());
        $saldoTersimpanPerSupplier = self::perSupplier(DB::table($tabelSupplier['saldoAwal'])->where('sah_year', $tahunBerikutnya)->get());

        // Semua supplier yang punya saldo awal tahun ini / transaksi tahun ini / baris tahun depan.
        $supplierDipakaiPerId = $saldoAwalPerSupplier + $saldoTersimpanPerSupplier + $pembelianPerSupplier + $pembayaranPerSupplier + $setorDpPerSupplier;

        // Forms menyimpan desimal apa adanya (mis. 5.060.822,99) — hitung & simpan tanpa membulatkan
        // per komponen; hanya dibulatkan 2 desimal (sen) agar sisa float tak ikut tertulis.
        return DB::table('immst_suppliers')->orderBy('supp_name')->get(['supp_id', 'supp_name'])
            ->filter(fn ($rowSupplier) => isset($supplierDipakaiPerId[(string) $rowSupplier->supp_id]))
            ->map(function ($rowSupplier) use ($pembelianPerSupplier, $pembayaranPerSupplier, $setorDpPerSupplier, $saldoAwalPerSupplier, $saldoTersimpanPerSupplier) {
                $suppId = (string) $rowSupplier->supp_id;
                $rowTersimpan = $saldoTersimpanPerSupplier[$suppId] ?? null;
                $hutangAwal = (float) ($saldoAwalPerSupplier[$suppId]->sah_value ?? 0);
                $dpAwal = (float) ($saldoAwalPerSupplier[$suppId]->sah_value_top ?? 0);
                $beli = (float) ($pembelianPerSupplier[$suppId]->total_beli ?? 0);
                $bayar = (float) ($pembayaranPerSupplier[$suppId]->total_bayar ?? 0);
                $pakaiDp = (float) ($pembayaranPerSupplier[$suppId]->total_pakai_dp ?? 0);
                $setor = (float) ($setorDpPerSupplier[$suppId]->total_setor ?? 0);

                return [
                    'suppId' => $suppId,
                    'namaSupplier' => (string) ($rowSupplier->supp_name ?? ''),
                    'hutangAwal' => round($hutangAwal, 2),
                    'beli' => round($beli, 2),
                    'bayar' => round($bayar, 2),
                    'hutangHitung' => round($hutangAwal + $beli - $bayar, 2),
                    'dpAwal' => round($dpAwal, 2),
                    'setor' => round($setor, 2),
                    'pakaiDp' => round($pakaiDp, 2),
                    'dpHitung' => round($dpAwal + $setor - $pakaiDp, 2),
                    'hutangTersimpan' => $rowTersimpan !== null ? round((float) $rowTersimpan->sah_value, 2) : null,
                    'dpTersimpan' => $rowTersimpan !== null ? round((float) $rowTersimpan->sah_value_top, 2) : null,
                ];
            })->values()->all();
    }

    /** @return array<string, object> supp_id => baris */
    private static function perSupplier(iterable $rows): array
    {
        return collect($rows)->keyBy(fn ($row) => (string) $row->supp_id)->all();
    }

    /** Sama bila selisih < 1 sen (sisa pembulatan float). */
    public static function sama(?float $saldoTersimpan, ?float $saldoHitung): bool
    {
        return $saldoTersimpan !== null && $saldoHitung !== null && abs($saldoTersimpan - $saldoHitung) < 0.01;
    }

    /**
     * Jumlah supplier yang hutang / DP tersimpannya tidak sama dengan hitungan. Supplier tanpa baris
     * dianggap tersimpan 0.
     */
    public static function jumlahSaldoBerbeda(array $rows): int
    {
        return count(array_filter($rows, fn ($row) => !self::sama($row['hutangTersimpan'] ?? 0.0, $row['hutangHitung'])
            || !self::sama($row['dpTersimpan'] ?? 0.0, $row['dpHitung'])));
    }

    /** Jumlah baris saldo awal milik $tahunSaldoAwal. */
    public static function jumlahSaldoAwalTersimpan(string $jenis, int $tahunSaldoAwal): int
    {
        return DB::table(self::tabelSaldoAwal($jenis))->where('sah_year', (string) $tahunSaldoAwal)->count();
    }

    /**
     * Baris saldo awal T+1 siap tulis (ditulis oleh TutupBukuTahunan).
     *
     * @return list<array<string, mixed>>
     */
    public static function barisSaldoAwal(string $jenis, int $tahun): array
    {
        return array_map(fn ($row) => [
            'sah_year' => (string) ($tahun + 1),
            'supp_id' => $row['suppId'],
            'sah_value' => $row['hutangHitung'],
            'sah_value_top' => $row['dpHitung'],
        ], self::hitungSaldoAwalSupplierBerikutnya($jenis, $tahun));
    }

    private static function tabelSaldoAwal(string $jenis): string
    {
        return self::TABEL[$jenis]['saldoAwal'] ?? throw new \InvalidArgumentException("Jenis tidak dikenal: {$jenis}");
    }
}
