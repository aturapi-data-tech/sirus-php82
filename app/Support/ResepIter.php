<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Penghitung pengambilan ulangan resep iter Rawat Jalan.
 *
 * Tiap pengambilan ulangan adalah kunjungan RJ tersendiri yang menunjuk resep
 * ASLINYA lewat rstxn_rjhdrs.rj_no_iter_asal. Jumlah pengambilan TIDAK disimpan,
 * selalu dihitung dari kunjungan yang SUDAH diposting kasir (rj_status 'L'): yang batal
 * maupun yang masih antri (belum tentu jadi diambil) tidak terhitung.
 *
 * iter_qty (per obat, di resep asli) hanya keterangan: pengambilan TIDAK dikunci
 * oleh jumlah itu (keputusan user 2026-12-17).
 */
class ResepIter
{
    /** Bisa diambil = pengambilan terakhir + 30 hari (obatnya sebulan). */
    public const JARAK_HARI = 30;

    /** Masa aktif resep = tanggal resep asal + jumlah iter x 35 hari; lebih 5 hari karena pasien kadang menyesuaikan jadwal dokter. */
    public const HARI_AKTIF_PER_ITER = 35;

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
     * Urutan = kunjungan ulangan sebelumnya yang sudah diposting kasir + kunjungan ini, jadi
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
            ->where('rj_no', '<', $rjNo)
            ->where('rj_status', 'L')
            ->count() + 1;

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

    /** Jumlah pengambilan ulangan yang sudah diposting kasir dari satu resep asli. */
    public static function jumlahUlangan(int $rjNoAsal): int
    {
        return DB::table('rstxn_rjhdrs')
            ->where('rj_no_iter_asal', $rjNoAsal)
            ->where('rj_status', 'L')
            ->count();
    }

    /**
     * Perkiraan tanggal untuk tiap iter yang BELUM diambil:
     * iter ke-n = pengambilan terakhir + (n - sudah diambil) x JARAK_HARI.
     * Belum pernah diulang → pengambilan terakhir = tanggal resep asal. Kosong bila jatah habis.
     *
     * @return array<int,string> [iter ke- => dd/mm/yyyy]
     */
    public static function estimasiPengambilan(string $tanggalTerakhir, int $sudahDiambil, int $iterQty): array
    {
        $estimasi = [];
        for ($iterKe = $sudahDiambil + 1; $iterKe <= $iterQty; $iterKe++) {
            $estimasi[$iterKe] = Carbon::createFromFormat('!d/m/Y', $tanggalTerakhir)
                ->addDays(($iterKe - $sudahDiambil) * self::JARAK_HARI)
                ->format('d/m/Y');
        }

        return $estimasi;
    }

    /** Sisa ulangan untuk tulisan di kertas pasien; tidak pernah minus karena pengambilan boleh melebihi iter_qty. */
    public static function hitungSisa(int $iterQty, int $jumlahUlangan): int
    {
        return max(0, $iterQty - $jumlahUlangan);
    }
}
