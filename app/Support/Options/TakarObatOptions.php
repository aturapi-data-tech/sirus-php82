<?php

namespace App\Support\Options;

/**
 * SUMBER TUNGGAL pilihan "Takar" (satuan aturan pakai) di Administrasi Obat RJ/UGD/RI & Kasir Resep RI.
 *
 * ACUAN: daftar Takar di aplikasi lama (Oracle Forms 6i), urutan sama — jangan menyalin
 * daftarnya ke form, tambahkan di sini saja. Tambahan web di luar daftar 6i: 'Oles' (16/12/2026). Nilai disimpan apa adanya (teks) di
 * rj_takar / ugd_takar / resep_takar dan tercetak di etiket obat.
 *
 * Tiap pilihan WAJIB membawa padanan SATUSEHAT-nya (bentuk obat & satuan jumlah, dipakai E05MedicationFormTakar) —
 * menambah Takar baru cukup satu baris di PADANAN.
 */
final class TakarObatOptions
{
    /** Takar (urutan = urutan pilihan) → [kode medication-form Kemkes, nama, kode v3-orderableDrugForm HL7, nama]. */
    public const PADANAN = [
        'Tablet' => ['BS066', 'Tablet', 'TAB', 'Tablet'],
        'Kapsul' => ['BS019', 'Kapsul', 'CAP', 'Capsule'],
        'Puyer' => ['BS047', 'Serbuk Oral', 'POWD', 'Powder'],
        // Sendok = cara minum; obatnya sirup, jumlah di resep = botol.
        'Sendok Teh' => ['BS055', 'Sirup', 'SYRUP', 'Syrup'],
        'Sendok Makan' => ['BS055', 'Sirup', 'SYRUP', 'Syrup'],
        // ml (sirup / injeksi) & Tetes (mata / telinga / hidung) memuat beberapa bentuk → bentuk umumnya.
        'ml' => ['BS032', 'Larutan', 'SOL', 'Solution'],
        'Bungkus' => ['BS047', 'Serbuk Oral', 'POWD', 'Powder'],
        'Tetes' => ['BS032', 'Larutan', 'DROP', 'Drops'],
        'Semprot' => ['BS002', 'Aerosol Metered Dose', 'MDINHL', 'Metered Dose Inhaler'],
        'Unit' => ['BS034', 'Larutan Injeksi', 'SOL', 'Solution'],
        'Supp' => ['BS059', 'Supositoria', 'SUPP', 'Suppository'],
        'Oles' => ['BS042', 'Salep', 'OINT', 'Ointment'],
    ];

    /** Nilai lama yang tak ada di pilihan form tetapi masih tersimpan di data → Takar yang setara. */
    public const NILAI_LAMA = ['Sirup' => 'Sendok Teh', 'Salep' => 'Oles'];

    /** @return list<string> pilihan Takar untuk form */
    public static function daftar(): array
    {
        return array_keys(self::PADANAN);
    }

    /**
     * Pilihan untuk form edit: daftar() + nilai baris lama bila di luar daftar
     * (mis. 'Sirup'/'Salep' dari daftar web sebelumnya) supaya tidak tergeser diam-diam ke 'Tablet'.
     *
     * @return array<int, string>
     */
    public static function denganNilai(?string $nilai): array
    {
        $nilai = trim((string) $nilai);

        return $nilai === '' || isset(self::PADANAN[$nilai]) ? self::daftar() : [...self::daftar(), $nilai];
    }
}
