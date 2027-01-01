<?php

namespace App\Support\Keuangan;

use Illuminate\Support\Facades\DB;

/**
 * Tutup buku tahunan SALDO AKUN (Kas & Neraca) ke TKTXN_SALDOAWALAKUNS — meniru tutup buku Forms 6i
 * (dibuktikan di data lokal 2026-11-18 untuk tutup 2023, 2024, 2025):
 *
 *   akun yang ikut  = akun yang sudah punya baris saldo awal tahun T  ∪  akun master bpl_flag 'BL'
 *                     (akun laba-rugi seperti 4.1J / 5.1L1 / 5.1L2 TIDAK dibuatkan baris)
 *   akun D          : SA_ACC_D(T+1) = SA_ACC_D(T) + Σ debit − Σ kredit tahun T
 *   akun K          : SA_ACC_K(T+1) = SA_ACC_K(T) + Σ kredit − Σ debit tahun T
 *   L01 LABA (RUGI) : PENYEIMBANG — Σ saldo awal akun D − Σ akun K tahun T+1 dibuat sama dengan tahun T
 *                     (dari data: selisih itu konstan 2023=2024 dan 2025=2026; pergeseran 2025 = isi
 *                     manual KAS 1.1A01 500.000.000 setelah tutup buku).
 *
 * Arus memakai Jurnal::arusPerAkunPerCabang (bukan UNION ALL raksasa — wrong result Oracle 10g).
 * Selisih terhadap baris Forms = koreksi manual / data yang berubah setelah tutup buku.
 * Proses & Batal selalu untuk SELURUH akun setahun (dijalankan TutupBukuTahunan).
 *
 * Catatan: jurnal web punya 6 cabang sumber WEB (non-medis) yang tidak ada di view 6i — tutup buku
 * web dan Forms bisa berbeda sebesar transaksi non-medis yang dibayar lewat web.
 */
final class TutupBukuAkun
{
    public const AKUN_LABA = 'L01';

    private const TABEL = 'tktxn_saldoawalakuns';

    /**
     * Saldo awal akun T+1 hasil hitungan jurnal tahun T, berdampingan dengan yang sudah tersimpan (null = belum ada baris).
     *
     * @return array<int, array{accId: string, namaAkun: string, sisiDebitKredit: string, saldoAwal: float, debit: float,
     *   kredit: float, saldoHitung: float, saldoTersimpan: ?float, akunPenyeimbang: bool}>
     */
    public static function hitungSaldoAwalAkunBerikutnya(int $tahun): array
    {
        $tahunDitutup = (string) $tahun;
        $tahunBerikutnya = (string) ($tahun + 1);

        $akunMasterPerId = DB::table('acmst_accounts')->get(['acc_id', 'acc_name', 'dk_status', 'bpl_flag'])->keyBy(fn ($row) => (string) $row->acc_id);
        $saldoAwalPerAkun = DB::table('tktxn_saldoawalakuns')->where('sa_year', $tahunDitutup)->get()->keyBy(fn ($row) => (string) $row->acc_id);
        $saldoTersimpanPerAkun = DB::table('tktxn_saldoawalakuns')->where('sa_year', $tahunBerikutnya)->get()->keyBy(fn ($row) => (string) $row->acc_id);

        $accIdList = $saldoAwalPerAkun->keys()
            ->merge($akunMasterPerId->filter(fn ($row) => $row->bpl_flag === 'BL')->keys())
            ->map(fn ($accId) => (string) $accId)
            ->unique()->sort()->values()->all();

        $arusPerAkun = Jurnal::arusPerAkunPerCabang($accIdList, "{$tahunDitutup}-01-01", "{$tahunDitutup}-12-31");

        $saldoAkunPerId = [];
        $selisihDebitKredit = 0.0; // perubahan (Σ D − Σ K) dari akun selain L01 → diserap L01
        foreach ($accIdList as $accId) {
            $sisiDebitKredit = ($akunMasterPerId[$accId]->dk_status ?? 'D') === 'K' ? 'K' : 'D';
            $rowSaldoAwal = $saldoAwalPerAkun[$accId] ?? null;
            $saldoAwal = (float) ($sisiDebitKredit === 'D' ? ($rowSaldoAwal->sa_acc_d ?? 0) : ($rowSaldoAwal->sa_acc_k ?? 0));
            $totalDebit = $arusPerAkun[$accId]['debit'] ?? 0.0;
            $totalKredit = $arusPerAkun[$accId]['kredit'] ?? 0.0;
            $saldoHitung = $sisiDebitKredit === 'D' ? $saldoAwal + $totalDebit - $totalKredit : $saldoAwal + $totalKredit - $totalDebit;

            if ($accId !== self::AKUN_LABA) {
                $selisihDebitKredit += $sisiDebitKredit === 'D' ? ($saldoHitung - $saldoAwal) : -($saldoHitung - $saldoAwal);
            }

            $rowTersimpan = $saldoTersimpanPerAkun[$accId] ?? null;
            // Akun neraca tanpa baris, tanpa arus, bernilai 0 → Forms tidak membuatkan baris; ikut.
            if ($rowSaldoAwal === null && $rowTersimpan === null && abs($totalDebit) < 0.01 && abs($totalKredit) < 0.01 && abs($saldoAwal) < 0.01) {
                continue;
            }
            $saldoAkunPerId[$accId] = [
                'accId' => $accId,
                'namaAkun' => (string) ($akunMasterPerId[$accId]->acc_name ?? ''),
                'sisiDebitKredit' => $sisiDebitKredit,
                'saldoAwal' => round($saldoAwal, 2),
                'debit' => round($totalDebit, 2),
                'kredit' => round($totalKredit, 2),
                'saldoHitung' => round($saldoHitung, 2),
                'saldoTersimpan' => $rowTersimpan !== null ? round((float) ($sisiDebitKredit === 'D' ? $rowTersimpan->sa_acc_d : $rowTersimpan->sa_acc_k), 2) : null,
                'akunPenyeimbang' => $accId === self::AKUN_LABA,
            ];
        }

        // L01 = penyeimbang: menyerap seluruh perubahan akun lain (+ arus jurnal L01 sendiri, bila ada).
        if (isset($saldoAkunPerId[self::AKUN_LABA])) {
            $saldoAkunPerId[self::AKUN_LABA]['saldoHitung'] = round($saldoAkunPerId[self::AKUN_LABA]['saldoHitung'] + $selisihDebitKredit, 2);
        }

        return array_values($saldoAkunPerId);
    }

    public static function sama(?float $saldoTersimpan, ?float $saldoHitung): bool
    {
        return $saldoTersimpan !== null && $saldoHitung !== null && abs($saldoTersimpan - $saldoHitung) < 0.01;
    }

    /**
     * Jumlah akun yang saldo tersimpannya tidak sama dengan hitungan. Akun tanpa baris dianggap tersimpan 0.
     */
    public static function jumlahSaldoBerbeda(array $rows): int
    {
        return count(array_filter($rows, fn ($row) => !self::sama($row['saldoTersimpan'] ?? 0.0, $row['saldoHitung'])));
    }

    /** Jumlah baris saldo awal milik $tahunSaldoAwal. */
    public static function jumlahSaldoAwalTersimpan(int $tahunSaldoAwal): int
    {
        return DB::table(self::TABEL)->where('sa_year', (string) $tahunSaldoAwal)->count();
    }

    /**
     * Baris saldo awal T+1 siap tulis (ditulis oleh TutupBukuTahunan).
     *
     * @return list<array<string, mixed>>
     */
    public static function barisSaldoAwal(int $tahun): array
    {
        return array_map(fn ($row) => [
            'sa_year' => (string) ($tahun + 1),
            'acc_id' => $row['accId'],
            'sa_acc_d' => $row['sisiDebitKredit'] === 'D' ? $row['saldoHitung'] : 0,
            'sa_acc_k' => $row['sisiDebitKredit'] === 'K' ? $row['saldoHitung'] : 0,
        ], self::hitungSaldoAwalAkunBerikutnya($tahun));
    }
}
