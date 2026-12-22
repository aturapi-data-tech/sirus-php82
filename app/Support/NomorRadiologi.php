<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

class NomorRadiologi
{
    /**
     * Generate RADNUM_NO unik untuk order radiologi.
     * Format: R-YYMMDD-NNNNN (15 karakter, pas VARCHAR2(15)).
     * Sequence per hari, atomic via SELECT MAX + 1 dalam transaksi.
     *
     * Dipanggil di dalam DB::transaction() — caller harus memastikan itu.
     */
    public static function generate(): string
    {
        $tanggal = now()->format('ymd');
        $prefix = "R-{$tanggal}-";

        $max = DB::scalar(
            "SELECT MAX(RADNUM_NO) FROM ("
            . " SELECT RADNUM_NO FROM RSTXN_RJRADS WHERE RADNUM_NO LIKE ?"
            . " UNION ALL"
            . " SELECT RADNUM_NO FROM RSTXN_UGDRADS WHERE RADNUM_NO LIKE ?"
            . " UNION ALL"
            . " SELECT RADNUM_NO FROM RSTXN_RIRADIOLOGS WHERE RADNUM_NO LIKE ?"
            . ")",
            ["{$prefix}%", "{$prefix}%", "{$prefix}%"]
        );

        if ($max) {
            $seq = (int) substr($max, -5) + 1;
        } else {
            $seq = 1;
        }

        return $prefix . str_pad($seq, 5, '0', STR_PAD_LEFT);
    }

    /**
     * Nomor yang aman dipakai sebagai ACSN SATUSEHAT, atau '' bila tidak.
     * Nomor lama (1-3 digit) dipakai BERULANG oleh banyak pasien — bila dikirim sebagai ACSN, DICOM Router
     * bisa menautkan gambar ke order pasien lain. Hanya format R-YYMMDD-NNNNN yang unik.
     */
    public static function untukAcsn(?string $nomorRadiologi): string
    {
        $nomorRadiologi = trim((string) $nomorRadiologi);

        return preg_match('/^R-\d{6}-\d{5}$/D', $nomorRadiologi) === 1 ? $nomorRadiologi : '';
    }
}
