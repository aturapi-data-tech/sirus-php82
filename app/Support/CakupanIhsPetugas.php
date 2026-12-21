<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Cakupan IHS (Practitioner) petugas non-dokter pada users.myuser_ihs: dasar halaman Mapping SATUSEHAT dan
 * filter "belum IHS" di User Control. Dokter tidak dihitung di sini, IHS-nya milik master dokter (CakupanIhsDokter).
 *
 * Hanya persen master. Pemakaian tidak dihitung: kode petugas tersimpan di JSON EMR (CLOB), membacanya untuk
 * seluruh kunjungan 90 hari terlalu berat.
 */
class CakupanIhsPetugas
{
    /** Profesi (users.myuser_profesi) yang IHS-nya dipakai saat kirim SATUSEHAT. Admin/kasir/akun sistem tidak dihitung. */
    public const PROFESI = ['Apoteker', 'Perawat', 'Gizi'];

    private const KUNCI_CACHE = 'cakupan-ihs-petugas.ringkasan';
    private const DETIK_CACHE = 3600;

    /**
     * Ringkasan tersimpan sejam. Null bila gagal dihitung: halaman Mapping SATUSEHAT
     * menandai baris ini saja, baris lain tetap tampil.
     *
     * @return array{total: int, berkode: int, persen: float}|null
     */
    public static function ringkasan(): ?array
    {
        try {
            return Cache::remember(self::KUNCI_CACHE, self::DETIK_CACHE, fn() => self::hitung());
        } catch (\Throwable $e) {
            Log::warning('Cakupan IHS petugas gagal dihitung: ' . $e->getMessage());

            return null;
        }
    }

    /** Dipanggil saat user disimpan, supaya angkanya langsung mengikuti. */
    public static function lupakan(): void
    {
        Cache::forget(self::KUNCI_CACHE);
    }

    private static function hitung(): array
    {
        $petugas = DB::table('users')
            ->where('active_status', '1')
            ->whereIn('myuser_profesi', self::PROFESI)
            ->selectRaw('COUNT(*) AS total, NVL(SUM(CASE WHEN TRIM(myuser_ihs) IS NOT NULL THEN 1 ELSE 0 END), 0) AS berkode')
            ->first();

        $total = (int) $petugas->total;
        $berkode = (int) $petugas->berkode;

        return [
            'total' => $total,
            'berkode' => $berkode,
            'persen' => $total > 0 ? round($berkode / $total * 100, 1) : 0.0,
        ];
    }
}
