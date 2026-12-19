<?php

namespace App\Support\Terminologi;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 4. Penunjang → Specimen (jenis sampel lab, Specimen.type)
// │ Jalur       : RJ (LabRj), UGD (LabUgd); RI menyusul
// │ Arah data   : lbmst_clabitems.spesimen_kode + spesimen_display (per item; keputusan user 2026-12-19 — tidak di kategori;
// │               display hanya untuk dibaca di tabel, kiriman SATUSEHAT tetap memakai display dari helper ini)
// │               → kosong = darah 119297000 (perilaku lama)
// │ Dipakai oleh: Master Laborat (tab Mapping item) · App\Services\SatuSehat\Kirim\Rj\LabRj · App\Services\SatuSehat\Kirim\Ugd\LabUgd
// │ Catatan     : kode SNOMED dicek aktif di tx.fhir.org 2026-12-19 (semua konsep lama, < edisi 2024).
// │               Metode pengambilan hanya dikirim untuk darah/serum/plasma (129300006 sudah terbukti diterima);
// │               jenis lain tanpa collection.method — elemen opsional, lebih aman daripada kode yang belum diuji.
// └─────────────────────────────────────────────────────────────────────────

class D01SpecimenJenisLab
{
    public const SISTEM = 'http://snomed.info/sct';

    /** Bawaan bila item belum dipetakan — sama dengan perilaku kirim sebelum master ini ada. */
    public const BAWAAN = '119297000';

    /** kode SNOMED => [label tampilan, display SNOMED, pakai metode tusuk] */
    private const DAFTAR = [
        '119297000' => ['Darah', 'Blood specimen', true],
        '119364003' => ['Serum', 'Serum specimen', true],
        '119361006' => ['Plasma', 'Plasma specimen', true],
        '122592007' => ['Serum / Plasma', 'Serum or plasma specimen', true],
        '122575003' => ['Urin', 'Urine specimen', false],
        '119339001' => ['Feses', 'Stool specimen', false],
        '119334006' => ['Sputum / Dahak', 'Sputum specimen', false],
        '258500001' => ['Swab Nasofaring', 'Nasopharyngeal swab', false],
        '258529004' => ['Swab Tenggorok', 'Throat swab', false],
        '258450006' => ['Cairan Otak (LCS)', 'Cerebrospinal fluid specimen', false],
    ];

    /** Pilihan untuk select master: kode => "Label (kode)". */
    public static function pilihanList(): array
    {
        $pilihan = [];
        foreach (self::DAFTAR as $kode => [$label]) {
            $pilihan[$kode] = "{$label} ({$kode})";
        }

        return $pilihan;
    }

    public static function dikenal(?string $kode): bool
    {
        return isset(self::DAFTAR[trim((string) $kode)]);
    }

    /** Label singkat untuk daftar/pratinjau; kode tak dikenal ditampilkan apa adanya. */
    public static function label(?string $kode): string
    {
        $kode = trim((string) $kode);

        return self::DAFTAR[$kode][0] ?? $kode;
    }

    /** Kode spesimen satu item (lbmst_clabitems.spesimen_kode); kosong / tak dikenal → darah. */
    public static function kodeItem(?string $kodeItem): string
    {
        $kode = trim((string) $kodeItem);

        return self::dikenal($kode) ? $kode : self::BAWAAN;
    }

    /** Specimen.type untuk SpecimenTrait. */
    public static function jenis(string $kode): array
    {
        $kode = self::dikenal($kode) ? $kode : self::BAWAAN;

        return ['system' => self::SISTEM, 'code' => $kode, 'display' => self::DAFTAR[$kode][1]];
    }

    /** Specimen.collection.method — null untuk jenis non-darah (tidak dikirim). */
    public static function metode(string $kode): ?array
    {
        $kode = self::dikenal($kode) ? $kode : self::BAWAAN;

        return self::DAFTAR[$kode][2]
            ? ['system' => self::SISTEM, 'code' => '129300006', 'display' => 'Puncture - action']
            : null;
    }
}
