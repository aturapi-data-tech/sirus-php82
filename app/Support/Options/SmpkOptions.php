<?php

namespace App\Support\Options;

/**
 * Sumber tunggal pilihan formulir SERTIFIKAT MEDIS PENYEBAB KEMATIAN (SMPK) — dipakai formulir Surat Kematian
 * (UGD & RI — isian bersama komponen x-modul-dokumen.isian-smpk), cetakan, dan langkah kirim SATUSEHAT
 * `App\Services\SatuSehat\Kirim\LangkahSmpk` (Ugd\SmpkUgd, Ri\SmpkRi).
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

    /**
     * Key isian SMPK di form Surat Kematian (Lampiran 1) — DIGABUNG ke defaultForm() tiap jalur. sebabKematian
     * (baris a) tetap milik form jalur karena key lama. Key boleh kurang pada surat lama → array_replace default.
     */
    public static function isianKosong(): array
    {
        return [
            'deadOnArrival' => '',
            'caraKematian' => '',
            'caraKematianLainnya' => '',
            'intervalNilaiA' => '', 'intervalSatuanA' => '',
            'penyebabB' => '', 'intervalNilaiB' => '', 'intervalSatuanB' => '',
            'penyebabC' => '', 'intervalNilaiC' => '', 'intervalSatuanC' => '',
            'penyebabD' => '', 'intervalNilaiD' => '', 'intervalSatuanD' => '',
            'kondisiLain' => '', 'intervalNilaiLain' => '', 'intervalSatuanLain' => '',
            'tanggalKejadianEksternal' => '',
            'deskripsiPenyebabEksternal' => '',
            'tempatKejadianEksternal' => '',
            'tempatKejadianEksternalLainnya' => '',
            'riwayatHamilSetahun' => '',
            'kondisiSaatMeninggal' => '',
            'kehamilanBerkontribusi' => '',
            'kehamilanKembar' => '',
            'lahirMati' => '',
            'lamaHidupJam' => '',
            'beratLahirGram' => '',
            'usiaKehamilanMinggu' => '',
            'usiaIbuTahun' => '',
            'kondisiIbu' => '',
            'kondisiIbuLainnya' => '',
            'operasiEmpatMinggu' => '',
            'tanggalOperasi' => '',
            'alasanOperasi' => '',
            'dasarDiagnosisRekamMedis' => false,
            'dasarDiagnosisPemeriksaanLuar' => false,
            'dasarDiagnosisAutopsiForensik' => false,
            'dasarDiagnosisAutopsiKlinis' => false,
            'dasarDiagnosisLainnya' => '',
            'hasilAutopsiDipakai' => '',
        ];
    }

    /** Aturan validasi isian SMPK (prefix newForm.) — digabung ke rules() form jalur. */
    public static function aturanValidasi(): array
    {
        $pilihanSatuan = 'in:' . implode(',', array_keys(self::SATUAN_INTERVAL));
        $aturan = [
            'newForm.deadOnArrival' => 'required|in:ya,tidak',
            'newForm.caraKematian' => 'required|in:' . implode(',', array_keys(self::CARA_KEMATIAN)),
            'newForm.caraKematianLainnya' => 'required_if:newForm.caraKematian,lainnya|nullable|string|max:200',
            'newForm.penyebabB' => 'nullable|string|max:300',
            'newForm.penyebabC' => 'nullable|string|max:300',
            'newForm.penyebabD' => 'nullable|string|max:300',
            'newForm.kondisiLain' => 'nullable|string|max:300',
            'newForm.tanggalKejadianEksternal' => 'nullable|date_format:d/m/Y H:i:s',
            'newForm.deskripsiPenyebabEksternal' => 'nullable|string|max:300',
            'newForm.tempatKejadianEksternal' => 'nullable|in:' . implode(',', array_keys(self::TEMPAT_KEJADIAN)),
            'newForm.tanggalOperasi' => 'nullable|date_format:d/m/Y',
            'newForm.alasanOperasi' => 'nullable|string|max:300',
            'newForm.lamaHidupJam' => 'nullable|numeric|min:0|max:24',
            'newForm.beratLahirGram' => 'nullable|numeric|min:100|max:7000',
            'newForm.usiaKehamilanMinggu' => 'nullable|numeric|min:10|max:45',
            'newForm.usiaIbuTahun' => 'nullable|numeric|min:10|max:60',
        ];
        foreach (['A', 'B', 'C', 'D', 'Lain'] as $akhiranBaris) {
            $aturan["newForm.intervalNilai{$akhiranBaris}"] = 'nullable|numeric|min:0';
            $aturan["newForm.intervalSatuan{$akhiranBaris}"] = "required_with:newForm.intervalNilai{$akhiranBaris}|nullable|{$pilihanSatuan}";
        }

        return $aturan;
    }

    /** Pesan validasi umum isian SMPK — digabung ke messages() form jalur. */
    public static function pesanValidasi(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'required_if' => ':attribute wajib diisi.',
            'required_with' => ':attribute wajib dipilih bila angka selang waktu diisi.',
            'in' => ':attribute tidak valid.',
            'numeric' => ':attribute harus angka.',
            'min' => ':attribute minimal :min.',
            'max' => ':attribute maksimal :max.',
            'newForm.tanggalKejadianEksternal.date_format' => ':attribute harus format dd/mm/yyyy hh:mm:ss.',
            'newForm.tanggalOperasi.date_format' => ':attribute harus format dd/mm/yyyy.',
        ];
    }

    /** Nama atribut isian SMPK — digabung ke validationAttributes() form jalur. */
    public static function namaAtributValidasi(): array
    {
        $namaAtribut = [
            'newForm.sebabKematian' => 'Penyebab langsung (a)',
            'newForm.deadOnArrival' => 'Meninggal sebelum tiba (DoA)',
            'newForm.caraKematian' => 'Cara Kematian',
            'newForm.caraKematianLainnya' => 'Keterangan cara kematian lainnya',
            'newForm.penyebabB' => 'Penyebab b', 'newForm.penyebabC' => 'Penyebab c', 'newForm.penyebabD' => 'Penyebab d',
            'newForm.kondisiLain' => 'Kondisi lain yang berkontribusi',
            'newForm.tanggalKejadianEksternal' => 'Tanggal kejadian penyebab eksternal',
            'newForm.deskripsiPenyebabEksternal' => 'Deskripsi penyebab eksternal',
            'newForm.tempatKejadianEksternal' => 'Tempat kejadian',
            'newForm.tanggalOperasi' => 'Tanggal operasi', 'newForm.alasanOperasi' => 'Alasan operasi',
            'newForm.lamaHidupJam' => 'Lama bertahan hidup', 'newForm.beratLahirGram' => 'Berat lahir',
            'newForm.usiaKehamilanMinggu' => 'Usia kehamilan', 'newForm.usiaIbuTahun' => 'Usia ibu',
        ];
        foreach (['A' => 'a', 'B' => 'b', 'C' => 'c', 'D' => 'd', 'Lain' => 'kondisi lain'] as $akhiranBaris => $namaBaris) {
            $namaAtribut["newForm.intervalNilai{$akhiranBaris}"] = "Selang waktu {$namaBaris}";
            $namaAtribut["newForm.intervalSatuan{$akhiranBaris}"] = "Satuan selang waktu {$namaBaris}";
        }

        return $namaAtribut;
    }

    /**
     * Bagian bersyarat formulir: [tampilKematianPerempuan (P, 10–54 th), tampilKematianBayi (< 1 th)] dari jenis
     * kelamin & tanggal lahir master pasien, umur dihitung pada $tanggalAcuan (tgl kunjungan, d/m/Y H:i:s).
     *
     * @return array{0: bool, 1: bool}
     */
    public static function bagianBersyarat(string $regNo, string $tanggalAcuan): array
    {
        $pasien = \Illuminate\Support\Facades\DB::table('rsmst_pasiens')->where('reg_no', $regNo)->first(['sex', 'birth_date']);
        $perempuan = trim((string) ($pasien->sex ?? '')) === 'P';
        if ($pasien === null || empty($pasien->birth_date)) {
            return [$perempuan, false];
        }
        $tanggalLahir = \Carbon\Carbon::parse($pasien->birth_date);
        try {
            $acuan = \Carbon\Carbon::createFromFormat('d/m/Y H:i:s', trim($tanggalAcuan));
        } catch (\Throwable) {
            $acuan = $tanggalLahir;
        }
        $usiaTahun = $tanggalLahir->diffInYears($acuan, true);

        return [$perempuan && $usiaTahun >= 10 && $usiaTahun < 55, $usiaTahun < 1];
    }

    public static function systemKondisiIbu(): string
    {
        return self::ICD_10_PM;
    }

    /** @return array<string, string> kunci => label, untuk <option>. */
    public static function labelList(array $definisiList): array
    {
        return array_map(fn(array $definisi) => $definisi['label'], $definisiList);
    }

    /**
     * Baris tabel penyebab untuk cetakan/tampilan: [label, penyebab, interval] per baris a–d + kondisi lain yang terisi.
     *
     * @return list<array{label: string, penyebab: string, interval: string}>
     */
    public static function barisPenyebabCetak(array $surat): array
    {
        $barisList = [];
        foreach (['a' => 'sebabKematian', 'b' => 'penyebabB', 'c' => 'penyebabC', 'd' => 'penyebabD', 'lain' => 'kondisiLain'] as $kunciBaris => $kunciPenyebab) {
            if (trim((string) ($surat[$kunciPenyebab] ?? '')) === '') {
                continue;
            }
            $barisList[] = [
                'label' => $kunciBaris === 'lain' ? 'II. Kondisi lain yang berkontribusi' : self::BARIS_PENYEBAB[$kunciBaris]['label'],
                'penyebab' => (string) $surat[$kunciPenyebab],
                'interval' => self::teksInterval($surat, $kunciBaris),
            ];
        }

        return $barisList;
    }

    /** Surat berformat SMPK (punya baris b–d / selang waktu) → cetak tabel; surat lama → satu baris "Sebab Kematian". */
    public static function pakaiTabelPenyebab(array $surat): bool
    {
        return count(self::barisPenyebabCetak($surat)) > 1 || !empty($surat['intervalSatuanA']);
    }

    /** Isian SMPK lain yang terisi, label => teks, untuk cetakan. Kosong dibuang (surat lama tetap ringkas). */
    public static function isianTambahanCetak(array $surat): array
    {
        $labelPilihan = fn(array $daftar, $kunci) => $daftar[(string) ($kunci ?? '')]['label'] ?? '';
        $adaEksternal = !in_array($surat['caraKematian'] ?? '', self::CARA_KEMATIAN_TANPA_PENYEBAB_EKSTERNAL, true);
        $dasarDiagnosis = collect(self::DASAR_DIAGNOSIS)->filter(fn($dasar, $kunciDasar) => !empty($surat['dasarDiagnosis' . ucfirst($kunciDasar)]))
            ->pluck('label')->push(trim((string) ($surat['dasarDiagnosisLainnya'] ?? '')))->filter()->implode(', ');
        $tempatKejadian = ($surat['tempatKejadianEksternal'] ?? '') === 'lainnya'
            ? (string) ($surat['tempatKejadianEksternalLainnya'] ?? '') : $labelPilihan(self::TEMPAT_KEJADIAN, $surat['tempatKejadianEksternal'] ?? '');

        return array_filter([
            'Meninggal sebelum tiba (DoA)' => ['ya' => 'Ya', 'tidak' => 'Tidak'][$surat['deadOnArrival'] ?? ''] ?? '',
            'Cara kematian' => trim($labelPilihan(self::CARA_KEMATIAN, $surat['caraKematian'] ?? '')
                . (($surat['caraKematian'] ?? '') === 'lainnya' && !empty($surat['caraKematianLainnya']) ? ' (' . $surat['caraKematianLainnya'] . ')' : '')),
            'Kejadian penyebab eksternal' => $adaEksternal
                ? implode(', ', array_filter([$surat['tanggalKejadianEksternal'] ?? '', $surat['deskripsiPenyebabEksternal'] ?? '', $tempatKejadian])) : '',
            'Hamil 1 tahun terakhir' => $labelPilihan(self::YA_TIDAK, $surat['riwayatHamilSetahun'] ?? ''),
            'Kondisi saat meninggal' => $labelPilihan(self::KONDISI_PEREMPUAN, $surat['kondisiSaatMeninggal'] ?? ''),
            'Kehamilan berkontribusi' => $labelPilihan(self::YA_TIDAK, $surat['kehamilanBerkontribusi'] ?? ''),
            'Kehamilan kembar / lahir mati' => implode(' / ', array_filter([$labelPilihan(self::YA_TIDAK, $surat['kehamilanKembar'] ?? ''), $labelPilihan(self::YA_TIDAK, $surat['lahirMati'] ?? '')])),
            'Data bayi' => implode(', ', array_filter([
                !empty($surat['lamaHidupJam']) ? 'hidup ' . $surat['lamaHidupJam'] . ' jam' : '',
                !empty($surat['beratLahirGram']) ? 'BB lahir ' . $surat['beratLahirGram'] . ' g' : '',
                !empty($surat['usiaKehamilanMinggu']) ? 'usia kehamilan ' . $surat['usiaKehamilanMinggu'] . ' mgg' : '',
                !empty($surat['usiaIbuTahun']) ? 'usia ibu ' . $surat['usiaIbuTahun'] . ' th' : '',
            ])),
            'Kondisi ibu' => ($surat['kondisiIbu'] ?? '') === 'M6' ? 'M6 - ' . ($surat['kondisiIbuLainnya'] ?? '') : $labelPilihan(self::KONDISI_IBU, $surat['kondisiIbu'] ?? ''),
            'Operasi 4 minggu terakhir' => trim($labelPilihan(self::YA_TIDAK, $surat['operasiEmpatMinggu'] ?? '')
                . (($surat['operasiEmpatMinggu'] ?? '') === 'ya' ? ' ' . trim(($surat['tanggalOperasi'] ?? '') . ' ' . ($surat['alasanOperasi'] ?? '')) : '')),
            'Dasar diagnosis' => $dasarDiagnosis,
            'Hasil autopsi digunakan' => $labelPilihan(self::YA_TIDAK, $surat['hasilAutopsiDipakai'] ?? ''),
        ], fn($nilai) => trim((string) $nilai) !== '');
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
