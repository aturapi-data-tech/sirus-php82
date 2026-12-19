<?php

namespace App\Support\Options;

/**
 * Sumber tunggal pilihan formulir SERTIFIKAT MEDIS PENYEBAB KEMATIAN (SMPK) — dipakai formulir Surat Kematian
 * (UGD; RI menyusul), cetakan, dan langkah kirim SATUSEHAT `App\Services\SatuSehat\Kirim\Ugd\SmpkUgd`.
 *
 * Acuan: Buku Panduan SATUSEHAT SMPK v1.5 (9 September 2026) — Lampiran 1 (formulir), Lampiran 3 (cara mati),
 * Lampiran 4 (tempat kejadian penyebab eksternal), Lampiran 5 (kondisi ibu), Tabel 6–9.
 * Yang DISIMPAN ke JSON EMR = kunci pilihan ('sakit', 'rumah', 'ya', ...); kode FHIR diturunkan saat kirim.
 */
class SmpkOptions
{
    private const SNOMED = 'http://snomed.info/sct';
    private const LOINC = 'http://loinc.org';
    private const KEMKES = 'http://terminology.kemkes.go.id';
    private const ICD_10_PM = 'http://terminology.kemkes.go.id/CodeSystem/icd-10-pm';

    /** Lampiran 3 — Cara mati (LOINC 69449-7). */
    public const CARA_KEMATIAN = [
        'sakit' => ['label' => 'Sakit', 'system' => self::SNOMED, 'code' => '39104002', 'display' => 'Illness'],
        'kecelakaan' => ['label' => 'Kecelakaan', 'system' => self::LOINC, 'code' => 'LA18034-1', 'display' => 'Accident'],
        'bunuhDiri' => ['label' => 'Bunuh Diri', 'system' => self::LOINC, 'code' => 'LA18036-6', 'display' => 'Suicide'],
        'kekerasan' => ['label' => 'Kekerasan', 'system' => self::SNOMED, 'code' => '417928002', 'display' => 'Abuse'],
        'keputusanHukum' => ['label' => 'Keputusan Hukum', 'system' => self::SNOMED, 'code' => '219290002', 'display' => 'Legal Execution'],
        'perangKonflik' => ['label' => 'Perang/Konflik', 'system' => self::SNOMED, 'code' => '15863006', 'display' => 'Conflict'],
        'tidakDapatDitentukan' => ['label' => 'Tidak Dapat Ditentukan', 'system' => self::LOINC, 'code' => 'LA11137-9', 'display' => 'Unable to Determine'],
        'investigasi' => ['label' => 'Investigasi Masih Berjalan', 'system' => self::KEMKES, 'code' => 'TK000252', 'display' => 'Investigasi Masih Berjalan'],
        'tidakDiketahui' => ['label' => 'Tidak Diketahui', 'system' => self::SNOMED, 'code' => '87309006', 'display' => 'Death of Unknown Cause'],
        'lainnya' => ['label' => 'Lainnya', 'system' => self::SNOMED, 'code' => '74964007', 'display' => 'Other'],
    ];

    /** Cara mati yang TIDAK memunculkan bagian Penyebab Eksternal. */
    public const CARA_KEMATIAN_TANPA_PENYEBAB_EKSTERNAL = ['sakit', 'tidakDiketahui', ''];

    /** Lampiran 4 — Tempat kejadian penyebab eksternal (TK000255). */
    public const TEMPAT_KEJADIAN = [
        'rumah' => ['label' => 'Rumah', 'code' => '264362003', 'display' => 'Home'],
        'areaOlahraga' => ['label' => 'Area Olahraga', 'code' => '257703003', 'display' => 'Sports center'],
        'areaIndustri' => ['label' => 'Area Industri', 'code' => '272505000', 'display' => 'Industrial site'],
        'areaKonstruksi' => ['label' => 'Area Konstruksi', 'code' => '75414001', 'display' => 'Construction site'],
        'asrama' => ['label' => 'Asrama', 'code' => '257573002', 'display' => 'Boarding house'],
        'panti' => ['label' => 'Panti', 'code' => '74056004', 'display' => 'Orphanage'],
        'sekolah' => ['label' => 'Sekolah', 'code' => '257698009', 'display' => 'School'],
        'institusi' => ['label' => 'Institusi', 'code' => '385437003', 'display' => 'Institution'],
        'pelayananPublik' => ['label' => 'Tempat Pelayanan Publik', 'code' => '276052003', 'display' => 'Public facilities'],
        'areaPertanian' => ['label' => 'Area Pertanian', 'code' => '272504001', 'display' => 'Agricultural site'],
        'jalanRaya' => ['label' => 'Jalan Raya', 'code' => '272510001', 'display' => 'Highway'],
        'jalanTol' => ['label' => 'Jalan Tol', 'code' => '272509006', 'display' => 'Freeway'],
        'areaPerdagangan' => ['label' => 'Area Perdagangan/Jasa', 'code' => '284438004', 'display' => 'Trade and service environment'],
        'lainnya' => ['label' => 'Tempat lainnya', 'code' => '74964007', 'display' => 'Other'],
    ];

    /** Jawaban Ya / Tidak / Tidak Diketahui (SNOMED) — dipakai banyak variabel SMPK. */
    public const YA_TIDAK = [
        'ya' => ['label' => 'Ya', 'code' => '373066001', 'display' => 'Yes'],
        'tidak' => ['label' => 'Tidak', 'code' => '373067005', 'display' => 'No'],
        'tidakDiketahui' => ['label' => 'Tidak Diketahui', 'code' => '261665006', 'display' => 'Unknown'],
    ];

    /** Kondisi saat meninggal bila pernah hamil (TK000264). */
    public const KONDISI_PEREMPUAN = [
        'sedangHamil' => ['label' => 'Sedang hamil', 'system' => self::SNOMED, 'code' => '77386006', 'display' => 'Pregnancy'],
        'nifas' => ['label' => 'Dalam 42 hari sebelum kematian (nifas)', 'system' => self::SNOMED, 'code' => '255410009', 'display' => 'Maternal postpartum'],
        'setahun' => ['label' => '43 hari - 1 tahun sebelum kematian', 'system' => self::KEMKES, 'code' => 'TK000265', 'display' => '43 hari - 1 tahun sebelum kematian'],
        'tidakDiketahui' => ['label' => 'Tidak diketahui', 'system' => self::SNOMED, 'code' => '261665006', 'display' => 'Unknown'],
    ];

    /** Lampiran 5 — Kondisi ibu mempengaruhi janin/neonatal (TK000257). M6 = teks bebas (valueString). */
    public const KONDISI_IBU = [
        'M1' => ['label' => 'M1 — Komplikasi plasenta, tali pusat, selaput ketuban', 'display' => 'Complications of placenta, cord and membranes'],
        'M2' => ['label' => 'M2 — Komplikasi kehamilan ibu', 'display' => 'Maternal complications of pregnancy'],
        'M3' => ['label' => 'M3 — Komplikasi inpartu/persalinan', 'display' => 'Other complications of labour and delivery'],
        'M4' => ['label' => 'M4 — Kondisi medis/operasi ibu', 'display' => 'Maternal medical and surgical conditions'],
        'M5' => ['label' => 'M5 — Tidak ada komplikasi kondisi ibu', 'display' => 'No maternal condition identified'],
        'M6' => ['label' => 'M6 — Kondisi/penyakit lainnya (sebutkan)', 'display' => ''],
    ];

    /** Satuan selang waktu penyebab → kematian (UCUM). 'tidakDiketahui' → dataAbsentReason asked-unknown. */
    public const SATUAN_INTERVAL = [
        'a' => ['label' => 'tahun', 'unit' => 'year'],
        'mo' => ['label' => 'bulan', 'unit' => 'month'],
        'wk' => ['label' => 'minggu', 'unit' => 'week'],
        'd' => ['label' => 'hari', 'unit' => 'day'],
        'h' => ['label' => 'jam', 'unit' => 'hour'],
        'min' => ['label' => 'menit', 'unit' => 'minute'],
        'tidakDiketahui' => ['label' => 'tidak diketahui', 'unit' => ''],
    ];

    /** Baris penyebab a–d: kunci form, line-number, kode komponen interval. */
    public const BARIS_PENYEBAB = [
        'a' => ['label' => 'a. Penyebab langsung kematian', 'nomorBaris' => 1, 'system' => self::LOINC, 'code' => '69440-6', 'display' => 'Disease onset to death interval', 'labelInterval' => 'Selang waktu a sampai kematian'],
        'b' => ['label' => 'b. Penyebab terjadinya (a)', 'nomorBaris' => 2, 'system' => self::KEMKES, 'code' => 'TK000259', 'display' => 'Interval waktu terjadinya b sampai terjadinya a', 'labelInterval' => 'Selang waktu b sampai a'],
        'c' => ['label' => 'c. Penyebab terjadinya (b)', 'nomorBaris' => 3, 'system' => self::KEMKES, 'code' => 'TK000260', 'display' => 'Interval waktu terjadinya c sampai terjadinya b', 'labelInterval' => 'Selang waktu c sampai b'],
        'd' => ['label' => 'd. Penyebab terjadinya (c)', 'nomorBaris' => 4, 'system' => self::KEMKES, 'code' => 'TK000261', 'display' => 'Interval waktu terjadinya d sampai terjadinya c', 'labelInterval' => 'Selang waktu d sampai c'],
    ];

    /** Dasar diagnosis penyebab kematian (TK000635) — komponen boolean; 'lainnya' = teks. */
    public const DASAR_DIAGNOSIS = [
        'rekamMedis' => ['label' => 'Rekam medis', 'system' => self::SNOMED, 'code' => '129465004', 'display' => 'Medical record'],
        'pemeriksaanLuar' => ['label' => 'Pemeriksaan luar', 'system' => self::KEMKES, 'code' => 'TK000636', 'display' => 'Pemeriksaan luar'],
        'autopsiForensik' => ['label' => 'Autopsi forensik', 'system' => self::SNOMED, 'code' => '5785009', 'display' => 'Forensic autopsy'],
        'autopsiKlinis' => ['label' => 'Autopsi klinis', 'system' => self::KEMKES, 'code' => 'TK000637', 'display' => 'Autopsi Klinis'],
    ];

    public static function systemKondisiIbu(): string
    {
        return self::ICD_10_PM;
    }

    /** @return array<string, string> kunci => label, untuk <option>. */
    public static function labelList(array $definisiList): array
    {
        return array_map(fn(array $definisi) => $definisi['label'], $definisiList);
    }

    /** Teks satu baris penyebab + selang waktu, untuk tampilan & cetak. */
    public static function teksInterval(array $surat, string $kunciBaris): string
    {
        $satuan = (string) ($surat["intervalSatuan" . ucfirst($kunciBaris)] ?? '');
        if ($satuan === 'tidakDiketahui') {
            return 'tidak diketahui';
        }
        $nilai = trim((string) ($surat["intervalNilai" . ucfirst($kunciBaris)] ?? ''));

        return $nilai === '' || !isset(self::SATUAN_INTERVAL[$satuan]) ? '' : $nilai . ' ' . self::SATUAN_INTERVAL[$satuan]['label'];
    }
}
