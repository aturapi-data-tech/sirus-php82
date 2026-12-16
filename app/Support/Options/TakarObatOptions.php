<?php

namespace App\Support\Options;

/**
 * SUMBER TUNGGAL pilihan "Takar" (satuan aturan pakai) di Administrasi Obat RJ/UGD/RI & Kasir Resep RI.
 *
 * ACUAN: daftar Takar di aplikasi lama (Oracle Forms 6i), urutan sama — jangan menyalin
 * daftarnya ke form, tambahkan di sini saja. Tambahan web di luar daftar 6i: 'Oles' (16/12/2026). Nilai disimpan apa adanya (teks) di
 * rj_takar / ugd_takar / resep_takar dan tercetak di etiket obat.
 */
final class TakarObatOptions
{
    public const DAFTAR = ['Tablet', 'Kapsul', 'Puyer', 'Sendok Teh', 'Sendok Makan', 'ml', 'Bungkus', 'Tetes', 'Semprot', 'Unit', 'Supp', 'Oles'];

    /**
     * Pilihan untuk form edit: DAFTAR + nilai baris lama bila di luar daftar
     * (mis. 'Sirup'/'Salep' dari daftar web sebelumnya) supaya tidak tergeser diam-diam ke 'Tablet'.
     *
     * @return array<int, string>
     */
    public static function denganNilai(?string $nilai): array
    {
        $nilai = trim((string) $nilai);

        return $nilai === '' || in_array($nilai, self::DAFTAR, true) ? self::DAFTAR : [...self::DAFTAR, $nilai];
    }
}
