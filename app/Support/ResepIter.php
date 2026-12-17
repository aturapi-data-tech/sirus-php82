<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Penghitung pengambilan ulangan resep iter Rawat Jalan.
 *
 * Tiap pengambilan ulangan adalah kunjungan RJ tersendiri yang menunjuk resep
 * ASLINYA lewat rstxn_rjhdrs.rj_no_iter_asal. Jumlah pengambilan TIDAK disimpan,
 * selalu dihitung, sehingga kunjungan yang dibatalkan otomatis tidak terhitung.
 *
 * iter_qty (per obat, di resep asli) hanya keterangan: pengambilan TIDAK dikunci
 * oleh jumlah itu (keputusan user 2026-12-17).
 */
class ResepIter
{
    /** Jarak pengambilan berikutnya: 30 hari sesudah pengambilan terakhir. */
    public const JARAK_HARI = 30;

    /**
     * Kolom rj_no_iter_asal sudah ada? Selama DDL 2026_12_17 belum dijalankan, daftar Pasien Iter
     * menampilkan pemberitahuan dan cetakan tetap "det orig" — tidak ada yang error.
     */
    public static function siap(): bool
    {
        return RacikanEresep::strukturSiap('rstxn_rjhdrs', 'rj_no_iter_asal');
    }

    /**
     * Kedudukan satu kunjungan ulangan terhadap resep asalnya; null = bukan kunjungan ulangan (atau batal).
     * Urutan dihitung dari kunjungan ulangan yang tidak batal sampai kunjungan ini, jadi
     * mencetak ulang pengambilan ke-1 sesudah ada pengambilan ke-2 tetap tertulis ke-1.
     *
     * @return array{rjNoAsal:int,ulanganKe:int,iterTerbanyak:int}|null
     */
    public static function statusUlangan(int $rjNo): ?array
    {
        if (!self::siap()) {
            return null;
        }

        $kunjungan = DB::table('rstxn_rjhdrs')->where('rj_no', $rjNo)->first(['rj_no_iter_asal', 'rj_status']);
        if (!$kunjungan || !$kunjungan->rj_no_iter_asal || $kunjungan->rj_status === 'F') {
            return null;
        }
        $rjNoAsal = (int) $kunjungan->rj_no_iter_asal;

        $ulanganKe = DB::table('rstxn_rjhdrs')
            ->where('rj_no_iter_asal', $rjNoAsal)
            ->where('rj_no', '<=', $rjNo)
            ->whereRaw("nvl(rj_status, 'A') <> 'F'")
            ->count();

        $iterTerbanyak = (int) DB::table('rstxn_rjobats')->where('rj_no', $rjNoAsal)->where('status_iter', 'Y')->max('iter_qty');

        return [
            'rjNoAsal' => $rjNoAsal,
            'ulanganKe' => $ulanganKe,
            'iterTerbanyak' => $iterTerbanyak,
        ];
    }

    /** Tulisan di kolom Iter kertas pasien: 0 = resep asli (det orig), 1 dst. = pengambilan ulangan. */
    public static function tulisanDetur(int $iterQty, int $ulanganKe): string
    {
        return "iter {$iterQty}x, " . ($ulanganKe === 0 ? 'det orig' : "det iter {$ulanganKe}x");
    }

    /** No SEP kunjungan ulangan = SEP resep asal + "/ITER" (kebiasaan loket, kolom vno_sep 100 karakter). */
    public static function nomorSepUlangan(?string $nomorSepAsal): string
    {
        $nomorSepAsal = trim((string) $nomorSepAsal);

        return $nomorSepAsal === '' ? 'ITER' : mb_substr($nomorSepAsal, 0, 95) . '/ITER';
    }

    /** Jumlah kunjungan ulangan yang tidak batal dari satu resep asli. */
    public static function jumlahUlangan(int $rjNoAsal): int
    {
        // rj_status lama bisa NULL: di Oracle NULL <> 'F' tidak pernah benar, jadi wajib nvl.
        return DB::table('rstxn_rjhdrs')
            ->where('rj_no_iter_asal', $rjNoAsal)
            ->whereRaw("nvl(rj_status, 'A') <> 'F'")
            ->count();
    }

    /** Sisa ulangan untuk tulisan di kertas pasien; tidak pernah minus karena pengambilan boleh melebihi iter_qty. */
    public static function hitungSisa(int $iterQty, int $jumlahUlangan): int
    {
        return max(0, $iterQty - $jumlahUlangan);
    }
}
