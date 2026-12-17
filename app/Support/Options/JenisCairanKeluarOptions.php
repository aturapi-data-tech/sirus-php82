<?php

namespace App\Support\Options;

/**
 * SUMBER TUNGGAL pilihan "Jenis Output" di Pengeluaran Cairan RI & UGD.
 *
 * Daftar ini bantuan ketik, bukan pagar: jenis lain tetap boleh diketik dan tersimpan apa adanya
 * (teks) di observasi.pengeluaranCairan.pengeluaranCairan[].jenisOutput.
 */
final class JenisCairanKeluarOptions
{
    public const DAFTAR = ['Urine', 'Muntah', 'NGT', 'Drain', 'Feses'];

    /**
     * DAFTAR + jenis lain yang pernah dicatat pada pasien ini, tanpa kembar beda huruf besar-kecil.
     *
     * @param  array<int, mixed>  $jenisTercatat
     * @return array<int, string>
     */
    public static function denganTercatat(array $jenisTercatat): array
    {
        return collect(self::DAFTAR)
            ->concat($jenisTercatat)
            ->map(fn ($jenis) => trim((string) $jenis))
            ->filter(fn (string $jenis) => $jenis !== '')
            ->unique(fn (string $jenis) => mb_strtolower($jenis))
            ->values()
            ->all();
    }

    /** "urine" / "URINE" → "Urine" bila sama dengan salah satu pilihan; selain itu ketikan tidak diubah. */
    public static function seragamkan(string $jenis, array $pilihan = self::DAFTAR): string
    {
        $jenis = trim($jenis);
        foreach ($pilihan as $namaBaku) {
            if (mb_strtolower($namaBaku) === mb_strtolower($jenis)) {
                return $namaBaku;
            }
        }

        return $jenis;
    }
}
