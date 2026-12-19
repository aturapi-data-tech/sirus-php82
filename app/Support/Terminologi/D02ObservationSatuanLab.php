<?php

namespace App\Support\Terminologi;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 4. Penunjang → Observation (hasil lab, valueQuantity.code UCUM)
// │ Jalur       : RJ (LabRj), UGD (LabUgd)
// │ Arah data   : lbmst_clabitems.unit_desc (teks bebas master, mis. "MG/DL") → kode UCUM yang DITERIMA SATUSEHAT
// │               → valueQuantity.code; valueQuantity.unit tetap teks master (tampilan).
// │ Dipakai oleh: App\Services\SatuSehat\Kirim\Rj\LabRj · App\Services\SatuSehat\Kirim\Ugd\LabUgd
// │ Catatan     : UCUM peka huruf besar-kecil: "MG/DL" ditolak (RuleNumber 10012), "mg/dL" diterima. Validator
// │               SATUSEHAT juga menolak sebagian kode UCUM sah: '1', 'mL/L', '/mm3', '10*3/mm3' — padanan setara
// │               dipakai ('{ratio}', '[ppth]', '/uL', '10*3/uL'). Semua kode di DAFTAR diuji POST Observation ke
// │               staging 2026-12-20 (201). Satuan yang tak dikenal dikirim apa adanya (perilaku lama) — tambahkan ke DAFTAR.
// └─────────────────────────────────────────────────────────────────────────

class D02ObservationSatuanLab
{
    public const SISTEM = 'http://unitsofmeasure.org';

    /** Hasil numerik tanpa satuan ('1' ditolak SATUSEHAT, '{ratio}' diterima). */
    public const TANPA_SATUAN = '{ratio}';

    /** Teks satuan master (dinormalkan: huruf besar, tanpa spasi) => kode UCUM yang diterima SATUSEHAT. */
    private const DAFTAR = [
        '%' => '%',
        'VOL%' => '%',
        '/UL' => '/uL',
        '/MM3' => '/uL',
        'RB/MM3' => '10*3/uL',
        'RB/UL' => '10*3/uL',
        'JT/UL' => '10*6/uL',
        'MG/DL' => 'mg/dL',
        'G/DL' => 'g/dL',
        'GR/DL' => 'g/dL',
        'MMOL/L' => 'mmol/L',
        'NMOL/L' => 'nmol/L',
        'PMOL/L' => 'pmol/L',
        'MEQ/L' => 'meq/L',
        'NG/ML' => 'ng/mL',
        'UIU/ML' => 'u[IU]/mL',
        'UUIU/ML' => 'u[IU]/mL',
        'U/L' => 'U/L',
        'FL' => 'fL',
        'PG' => 'pg',
        'MM/JAM' => 'mm/h',
        'MM/J' => 'mm/h',
        'MENIT' => 'min',
        'MMHG' => 'mm[Hg]',
        'ML/L' => '[ppth]',
        'ML/DL' => 'mL/dL',
        '/LP' => '/[HPF]',
        '/LPB' => '/[HPF]',
        'PH' => '[pH]',
        '1' => self::TANPA_SATUAN,
    ];

    /** Kode UCUM untuk valueQuantity.code. Kosong = tanpa satuan; tak dikenal = teks apa adanya. */
    public static function kodeUcum(?string $satuanMaster): string
    {
        $satuanMaster = trim((string) $satuanMaster);
        if ($satuanMaster === '') {
            return self::TANPA_SATUAN;
        }

        return self::DAFTAR[self::normalkan($satuanMaster)] ?? $satuanMaster;
    }

    /** Satuan master sudah punya padanan UCUM yang teruji? (untuk laporan/peringatan) */
    public static function dikenal(?string $satuanMaster): bool
    {
        $satuanMaster = trim((string) $satuanMaster);

        return $satuanMaster === '' || isset(self::DAFTAR[self::normalkan($satuanMaster)]);
    }

    private static function normalkan(string $satuanMaster): string
    {
        // "U IU/ML" → "UIU/ML"; huruf besar supaya "mmol/L", "MMOL/L", "Mmol/l" satu kunci.
        return strtoupper(preg_replace('/\s+/', '', $satuanMaster));
    }
}
