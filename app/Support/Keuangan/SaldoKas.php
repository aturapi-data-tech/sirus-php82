<?php

namespace App\Support\Keuangan;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rumus saldo kas Oracle Forms 6i (MASTER_KAS → hitung_saldo_tanggal), dipakai
 * halaman Cek Saldo Kas supaya angkanya dapat dibandingkan langsung dengan form legacy.
 *
 * Sumber : App\Support\Keuangan\Jurnal — jurnal dibaca LANGSUNG dari tabel transaksi
 *          (bukan TKVIEW_ACCOUNTS / _NERACA1). Untuk akun kas, Jurnal hanya menyisakan
 *          12 cabang yang memuat kolom akun kas dari tabel sumbernya (CI/CO kas TU,
 *          BAYAR RJ/UGD/RESEP/RI, angsuran awal RI + 2 pengembalian, bayar PBF + bayar
 *          dimuka PBF, retur obat); cabang lain ber-akun konfigurasi dan dibuang di PHP.
 * Akun D : baris dengan txn_acc   = akun, arus = txn_d - txn_k.
 * Akun K : baris dengan txn_acc_k = akun, arus = txn_k - txn_d.
 * Saldo  : saldo awal tahun (TKTXN_SALDOAWALAKUNS) + arus 1 Januari s/d tanggal;
 *          hari terakhir dipotong sampai shift yang diminta (6i: yyyymmdd||shift).
 *
 * 6i juga membuang baris yang D dan K-nya nol (to_number(abs(txn_d)||abs(txn_k))>0);
 * itu tidak mengubah penjumlahan sehingga tidak ditiru.
 */
final class SaldoKas
{
    public static function saldoAwalTahun(string $accId, string $dkStatus, int $tahun): float
    {
        $saldoAwal = DB::table('tktxn_saldoawalakuns')
            ->where('acc_id', $accId)
            ->where('sa_year', (string) $tahun)
            ->first();

        return $dkStatus === 'D'
            ? (float) ($saldoAwal->sa_acc_d ?? 0)
            : (float) ($saldoAwal->sa_acc_k ?? 0);
    }

    /** Kolom sisi 6i: akun D dibaca dari baris txn_acc, akun K dari baris txn_acc_k. */
    public static function sisi(string $dkStatus): array
    {
        return $dkStatus === 'D'
            ? ['filter' => Jurnal::SISI_ACC,  'lawan' => Jurnal::SISI_ACCK, 'debit' => 'txn_d', 'kredit' => 'txn_k']
            : ['filter' => Jurnal::SISI_ACCK, 'lawan' => Jurnal::SISI_ACC,  'debit' => 'txn_k', 'kredit' => 'txn_d'];
    }

    /** Baris jurnal akun ini pada rentang tanggal (inklusif), urut tanggal. */
    public static function baris(string $accId, string $dkStatus, string $dari, string $sampai): Collection
    {
        return Jurnal::baris($accId, self::sisi($dkStatus)['filter'], $dari, $sampai);
    }

    /** Arus (mutasi bersih) akun pada rentang tanggal; hari terakhir dipotong per shift bila diminta. */
    public static function arus(string $accId, string $dkStatus, string $dari, string $sampai, ?string $shift = null): float
    {
        $arus = Jurnal::arusPerAkunPerCabang([$accId], $dari, $sampai, self::sisi($dkStatus)['filter'], $shift)[$accId];

        return $dkStatus === 'D' ? $arus['debit'] - $arus['kredit'] : $arus['kredit'] - $arus['debit'];
    }

    /** Saldo per tanggal (s/d shift tertentu bila diminta) — padanan hitung_saldo_tanggal 6i. */
    public static function hitung(string $accId, string $dkStatus, string $tanggal, ?string $shift = null): float
    {
        $tahun = (int) substr($tanggal, 0, 4);

        return self::saldoAwalTahun($accId, $dkStatus, $tahun)
            + self::arus($accId, $dkStatus, sprintf('%04d-01-01', $tahun), $tanggal, $shift);
    }

    /** Arus satu tahun penuh (Jan–Des), dipakai back-calc Edit Saldo. */
    public static function arusTahun(string $accId, string $dkStatus, int $tahun): float
    {
        return self::arus($accId, $dkStatus, sprintf('%04d-01-01', $tahun), sprintf('%04d-12-31', $tahun));
    }
}
