<?php

namespace App\Support\Terminologi;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Observation.code + value (LOINC/SNOMED skala nyeri & kesadaran)
// │ Jalur       : RJ · UGD · RI
// │ Arah data   : penilaian.nyeri[] · pemeriksaan.tandaVital.tingkatKesadaran (cadangan screening.kesadaran;
// │               UGD: tingkatKesadaran → disability → screening) · pemeriksaan.tandaVital.e/v/m (GCS, UGD)
// │               · observasiLanjutan.tandaVital[].gcs / .intensif.gcs (UGD/RI) · neurologi.gcs Pengkajian Awal RI (teks)
// │               → Observation NRS/BPS/NIPS, tingkat kesadaran, dan GCS
// │ Dipakai oleh: Kirim/Rj|Ugd (langkah nyeri-kesadaran), langkah observation UGD/RI (GCS),
// │               Z01TampilanCodingObservasi,
// │               Kirim/Ugd (langkah kedatangan), coding-pemeriksaan-rj|ugd|ri
// │ Catatan     : kode hanya dari contoh Postman resmi; skala tanpa kode dilaporkan, bukan ditebak
// └─────────────────────────────────────────────────────────────────────────

use App\Support\Options\NyeriOptions;

/**
 * Pemetaan Skala Nyeri & Tingkat Kesadaran ke Observation SATUSEHAT.
 *
 * Sumber kode: koleksi Postman resmi "30. Use Case - Rujukan Pasien V30062026"
 * (Observation - NRS, Observation - BPS, Observation - Total score NIPS,
 * Observation - Tingkat Kesadaran). TIDAK ada kode yang dikarang di sini —
 * skala yang belum punya contoh resmi sengaja dibiarkan kosong dan dilaporkan
 * ke pengguna, bukan dikirim dengan kode tebakan. Salah kode berarti kondisi
 * klinis pasien tercatat sebagai konsep yang keliru di SATUSEHAT — jauh lebih
 * berbahaya daripada sekadar ditolak validator.
 *
 * Dipisah dari [[C05ObservationPenilaian]] karena sumber datanya beda node
 * (penilaian.nyeri[] & screening.kesadaran, bukan penilaian.resikoJatuh/gizi).
 */
class C03ObservationNyeriKesadaran
{
    /**
     * Kode per skala nyeri. Kunci = kode skala di NyeriOptions.
     *
     * 'nilai' menentukan bentuk pengiriman skor:
     *   'integer'  → valueInteger        (contoh resmi NRS & BPS/Wong-Baker)
     *   'quantity' → valueQuantity {score} (contoh resmi Total score NIPS)
     *
     * BELUM ADA CONTOH RESMI: VAS, FLACC, CPOT, PAINAD. Keempatnya tetap boleh
     * dipakai petugas di EMR — hanya tidak ikut terkirim, dan jumlahnya
     * dimunculkan di kartu supaya tidak hilang diam-diam.
     */
    private const SKALA = [
        'NRS' => [
            'system'  => 'http://snomed.info/sct',
            'code'    => '1172399009',
            'display' => 'Numeric rating scale score',
            'nilai'   => 'integer',
        ],
        // NyeriOptions memakai kode 'WBS'; contoh resminya bernama "Observation - BPS"
        // tapi display-nya jelas Wong-Baker FACES, jadi dipetakan ke WBS — bukan ke
        // 'BPS' (Behavioral Pain Scale) yang instrumennya berbeda sama sekali.
        'WBS' => [
            'system'  => 'http://loinc.org',
            'code'    => '38221-8',
            'display' => 'Pain severity Wong-Baker FACES pain rating scale',
            'nilai'   => 'integer',
        ],
        'NIPS' => [
            'system'  => 'http://loinc.org',
            'code'    => '98012-8',
            'display' => 'Total score NIPS',
            'nilai'   => 'quantity',
        ],
    ];

    /** LOINC untuk tingkat kesadaran (contoh resmi "Observation - Tingkat Kesadaran"). */
    private const KESADARAN_CODE = ['system' => 'http://loinc.org', 'code' => '67775-7', 'display' => 'Level of responsiveness'];

    /**
     * Padanan SNOMED tiap pilihan kesadaran di EMR RJ.
     *
     * HANYA "Mengantuk / Gelisah" yang punya kode dari contoh resmi
     * (300202002 Response to voice = pasien merespons saat dipanggil). Dua
     * lainnya BELUM ada padanan resminya, jadi dikirim sebagai teks saja —
     * CodeableConcept dengan `text` tanpa `coding` itu sah di FHIR. Begitu kode
     * SNOMED-nya didapat dari Lampiran Terminologi SATUSEHAT, cukup isi 'code'
     * di sini; tidak ada tempat lain yang perlu disentuh.
     */
    private const KESADARAN = [
        // RJ — 3 pilihan
        'Sadar'                => ['code' => null, 'display' => null],
        'Mengantuk / Gelisah'  => ['code' => '300202002', 'display' => 'Responds to voice'],
        'Tidak Sadar'          => ['code' => null, 'display' => null],

        // UGD — 5 pilihan, SELURUHNYA berbeda dari RJ (skrining gawat darurat memang
        // lebih rinci). Belum satu pun punya padanan resmi, jadi semuanya dikirim
        // sebagai teks sampai kodenya didapat. Didaftarkan eksplisit meski nilainya
        // null supaya terlihat bahwa keberadaannya sudah diketahui — bukan terlewat.
        'Sadar Penuh'          => ['code' => null, 'display' => null],
        'Tampak Mengantuk'     => ['code' => null, 'display' => null],
        'Gelisah'              => ['code' => null, 'display' => null],
        'Bicara Tidak Jelas'   => ['code' => null, 'display' => null],
        'Tidak Ada Respons'    => ['code' => null, 'display' => null],
    ];

    /**
     * Tingkat kesadaran PEMERIKSAAN RJ (pemeriksaan.tandaVital.tingkatKesadaran, skala AVPU) — sumber
     * utama kesadaran RJ (925/1.500 kunjungan terisi vs skrining 375). Kode = alur Rawat Jalan
     * apikesehatan.com bab 4 (Composmentis/Somnolens/Sopor/Koma), diverifikasi aktif & benar arti di
     * tx.fhir.org 2026-10-28. Dua pilihan tanpa padanan resmi → teks saja (sah di FHIR).
     */
    private const KESADARAN_AVPU = [
        'Sadar Baik / Alert'                            => ['code' => '248234008', 'display' => 'Mentally alert'],
        'Berespon Dengan Kata-Kata / Voice'             => ['code' => '300202002', 'display' => 'Responds to voice'],
        'Hanya Beresponse Jika Dirangsang Nyeri / Pain' => ['code' => '450847001', 'display' => 'Responds to pain'],
        'Pasien Tidak Sadar / Unresponsive'             => ['code' => '422768004', 'display' => 'Unresponsive'],
        'Gelisah Atau Bingung'                          => ['code' => null, 'display' => null],
        'Acute Confusional States'                      => ['code' => null, 'display' => null],
    ];

    /**
     * Kesadaran RI — skala klasik Pengkajian Awal Rawat Inap (key App\Support\Options\PengkajianAwalRiOptions
     * ::TINGKAT_KESADARAN) → SNOMED AVPU, padanan yang dipakai alur Rawat Inap apikesehatan.com
     * (Composmentis/Somnolens/Sopor/Koma). Apatis & Delirium tak punya padanan AVPU → teks saja.
     * Diverifikasi aktif di tx.fhir.org 2026-10-28.
     */
    private const KESADARAN_RI = [
        'komposMentis' => ['code' => '248234008', 'display' => 'Mentally alert'],
        'somnolen'     => ['code' => '300202002', 'display' => 'Responds to voice'],
        'sopor'        => ['code' => '450847001', 'display' => 'Responds to pain'],
        'koma'         => ['code' => '422768004', 'display' => 'Unresponsive'],
        'apatis'       => ['code' => null, 'display' => null],
        'delirium'     => ['code' => null, 'display' => null],
    ];

    /** Pilihan "D — Disability" Pemeriksaan UGD → key KESADARAN_RI (skala klasik yang sama). */
    private const DISABILITY_UGD = [
        'Composmentis' => 'komposMentis',
        'Apatis'       => 'apatis',
        'Somnolen'     => 'somnolen',
        'Sopor'        => 'sopor',
        'Coma'         => 'koma',
    ];

    /** LOINC total GCS (contoh resmi "Observation - Total Skor GCS"). */
    private const GCS_TOTAL_CODE = ['system' => 'http://loinc.org', 'code' => '9269-2', 'display' => 'Glasgow coma score total'];

    /**
     * Komponen GCS: key = key JSON pemeriksaan.tandaVital; jawaban = skor → [kode, display] LOINC answer list.
     * Contoh resmi Postman memuat LA6555-2, LA6560-2, LA6565-1; sisanya dari answer list LOINC yang sama
     * (contoh HL7 questionnaire-example-gcs).
     */
    private const GCS_KOMPONEN = [
        'e' => [
            'code' => ['system' => 'http://loinc.org', 'code' => '9267-6', 'display' => 'Glasgow coma score eye opening'],
            'jawaban' => [
                1 => ['LA6553-7', 'No eye opening'],
                2 => ['LA6554-5', 'Eye opening to pain'],
                3 => ['LA6555-2', 'Eye opening to verbal command'],
                4 => ['LA6556-0', 'Eyes open spontaneously'],
            ],
        ],
        'v' => [
            'code' => ['system' => 'http://loinc.org', 'code' => '9270-0', 'display' => 'Glasgow coma score verbal'],
            'jawaban' => [
                1 => ['LA6557-8', 'No verbal response'],
                2 => ['LA6558-6', 'Incomprehensible sounds'],
                3 => ['LA6559-4', 'Inappropriate words'],
                4 => ['LA6560-2', 'Confused'],
                5 => ['LA6561-0', 'Oriented'],
            ],
        ],
        'm' => [
            'code' => ['system' => 'http://loinc.org', 'code' => '9268-4', 'display' => 'Glasgow coma score motor'],
            'jawaban' => [
                1 => ['LA6562-8', 'No motor response'],
                2 => ['LA6563-6', 'Extension to pain'],
                3 => ['LA6564-4', 'Flexion to pain'],
                4 => ['LA6565-1', 'Withdrawal from pain'],
                5 => ['LA6566-9', 'Localizing pain'],
                6 => ['LA6567-7', 'Obeys commands'],
            ],
        ],
    ];

    /**
     * Kesadaran UGD → 0..1 Observation (category exam, contoh resmi). Pemeriksaan didahulukan karena lebih
     * rinci & ber-SNOMED: tingkatKesadaran (AVPU, pilihannya sama dengan RJ) → disability → skrining (teks).
     */
    public static function kesadaranUgd(array $tandaVital, ?string $kesadaranSkrining): array
    {
        $tingkatKesadaran = trim((string) ($tandaVital['tingkatKesadaran'] ?? ''));
        $disability = self::disabilityUgd($tandaVital);

        $observationList = match (true) {
            $tingkatKesadaran !== '' => self::kesadaranRj($tingkatKesadaran, null),
            $disability !== '' => self::kesadaranRi(self::DISABILITY_UGD[$disability] ?? $disability, $disability),
            default => self::kesadaran($kesadaranSkrining),
        };

        return array_map(fn(array $observation) => array_merge($observation, ['category' => self::examCategory()]), $observationList);
    }

    /** true = kesadaran UGD diambil dari Pemeriksaan (bukan skrining) → waktu & pemeriksanya ikut Pemeriksaan. */
    public static function kesadaranUgdDariPemeriksaan(array $tandaVital): bool
    {
        return trim((string) ($tandaVital['tingkatKesadaran'] ?? '')) !== '' || self::disabilityUgd($tandaVital) !== '';
    }

    private static function disabilityUgd(array $tandaVital): string
    {
        $disability = $tandaVital['disability'] ?? '';

        return trim((string) (is_array($disability) ? ($disability['disability'] ?? '') : $disability));
    }

    /**
     * GCS → 0..4 Observation (category exam): total lalu mata, verbal, motorik. Total dihitung ulang dari
     * ketiganya dan HANYA dikirim bila ketiganya sah; komponen kosong / di luar skala dilewati.
     * Isian yang hanya punya total (komponenGcs*) memakai key `totalGcs` → 1 Observation total (3–15).
     */
    public static function gcs(array $tandaVital): array
    {
        $komponenList = [];
        $totalGcs = 0;
        foreach (self::GCS_KOMPONEN as $keyKomponen => $komponen) {
            $skor = trim((string) ($tandaVital[$keyKomponen] ?? ''));
            $jawaban = ctype_digit($skor) ? ($komponen['jawaban'][(int) $skor] ?? null) : null;
            if ($jawaban === null) {
                continue;
            }
            $totalGcs += (int) $skor;
            $komponenList[] = [
                'category' => self::examCategory(),
                'code'     => $komponen['code'],
                'valueCodeableConcept' => ['system' => 'http://loinc.org', 'code' => $jawaban[0], 'display' => $jawaban[1]],
            ];
        }
        if ($komponenList === [] && isset($tandaVital['totalGcs'])) {
            return [self::observationTotalGcs((int) $tandaVital['totalGcs'])];
        }
        if (count($komponenList) !== count(self::GCS_KOMPONEN)) {
            return $komponenList;
        }

        return [self::observationTotalGcs($totalGcs), ...$komponenList];
    }

    private static function observationTotalGcs(int $totalGcs): array
    {
        return [
            'category' => self::examCategory(),
            'code'     => self::GCS_TOTAL_CODE,
            'valueQuantity' => ['value' => $totalGcs, 'unit' => '{score}', 'system' => 'http://unitsofmeasure.org', 'code' => '{score}'],
        ];
    }

    /**
     * Entri Observasi Lanjutan UGD/RI → isian gcs(). Observasi intensif (ICU) punya E/V/M: itu yang dipakai
     * (V = T terintubasi → tanpa verbal & total). Selain itu hanya total di kolom GCS.
     */
    public static function komponenGcsObservasi(array $entriObservasiLanjutan): array
    {
        $gcsIntensif = (array) ($entriObservasiLanjutan['intensif']['gcs'] ?? []);

        return $gcsIntensif !== [] ? $gcsIntensif : self::totalGcsSah((string) ($entriObservasiLanjutan['gcs'] ?? ''));
    }

    /**
     * GCS Pengkajian Awal RI = teks bebas ("E4V5M6", "4/5/6", "456", "E4 V5 M6 = 15", "15") → isian gcs().
     * Dibaca ketat: bentuk lain, atau total tertulis yang tak sama dengan jumlahnya → [] (tidak ditebak).
     */
    public static function komponenGcsTeks(?string $teksGcs): array
    {
        $teksRapi = (string) preg_replace('/^GCS[:=]?/', '', (string) preg_replace('/\s+/', '', strtoupper((string) $teksGcs)));
        if (!preg_match('/^(\d{1,2})?[^0-9A-Z]*E?([1-4])[^0-9A-Z]*V?([1-5T])[^0-9A-Z]*M?([1-6])[^0-9A-Z]*(\d{1,2})?[^0-9A-Z]*$/', $teksRapi, $cocok)) {
            return self::totalGcsSah($teksRapi);
        }
        foreach ([$cocok[1], $cocok[5] ?? ''] as $totalTertulis) {
            if ($totalTertulis !== '' && (int) $totalTertulis !== (int) $cocok[2] + (int) $cocok[3] + (int) $cocok[4]) {
                return [];
            }
        }

        return ['e' => $cocok[2], 'v' => $cocok[3], 'm' => $cocok[4]];
    }

    private static function totalGcsSah(string $totalGcs): array
    {
        $totalGcs = trim($totalGcs);

        return ctype_digit($totalGcs) && (int) $totalGcs >= 3 && (int) $totalGcs <= 15 ? ['totalGcs' => (int) $totalGcs] : [];
    }

    /**
     * Susun item kirim supaya GCS berangkat sesudah item lain (urutan selebihnya tetap): kirimPerItem berhenti di
     * item yang ditolak, dan belum semua kode jawaban GCS terbukti diterima SATUSEHAT.
     *
     * @param  array<string, array> $observationPerKunci
     * @return array<string, array>
     */
    public static function gcsPalingAkhir(array $observationPerKunci): array
    {
        $kodeGcsList = [self::GCS_TOTAL_CODE['code'], ...array_map(fn(array $komponen) => $komponen['code']['code'], array_values(self::GCS_KOMPONEN))];
        $apakahGcs = fn(array $observation) => in_array($observation['code']['code'] ?? '', $kodeGcsList, true);

        return array_filter($observationPerKunci, fn($observation) => !$apakahGcs($observation))
            + array_filter($observationPerKunci, $apakahGcs);
    }

    /** Ringkasan GCS untuk layar, mis. "9 (E2 V3 M4)"; belum lengkap → "E2 V- M4"; hanya total → "9". Semua kosong → ''. */
    public static function teksGcs(array $tandaVital): string
    {
        $observationGcsList = self::gcs($tandaVital);
        if ($observationGcsList === []) {
            return '';
        }
        if (count($observationGcsList) === 1 && isset($observationGcsList[0]['valueQuantity'])) {
            return (string) $observationGcsList[0]['valueQuantity']['value'];
        }
        $skor = fn(string $keyKomponen) => trim((string) ($tandaVital[$keyKomponen] ?? '')) ?: '-';
        $rincian = 'E' . $skor('e') . ' V' . $skor('v') . ' M' . $skor('m');
        $totalGcs = $observationGcsList[0]['valueQuantity']['value'] ?? null;

        return $totalGcs === null ? $rincian : "{$totalGcs} ({$rincian})";
    }

    /** Kesadaran RI (key opsi) + labelnya → 0..1 Observation (category vital-signs). Kosong → []. */
    public static function kesadaranRi(?string $kunciOpsi, ?string $label = null): array
    {
        $kunci = trim((string) $kunciOpsi);
        if ($kunci === '') {
            return [];
        }

        $konsep = ['text' => trim((string) $label) ?: $kunci];
        $padanan = self::KESADARAN_RI[$kunci] ?? null;
        if ($padanan && $padanan['code'] !== null) {
            $konsep['system'] = 'http://snomed.info/sct';
            $konsep['code'] = $padanan['code'];
            $konsep['display'] = $padanan['display'];
        }

        return [[
            'category' => self::vitalSignsCategory(),
            'code'     => self::KESADARAN_CODE,
            'valueCodeableConcept' => $konsep,
        ]];
    }

    public static function vitalSignsCategory(): array
    {
        return [[
            'coding' => [[
                'system'  => 'http://terminology.hl7.org/CodeSystem/observation-category',
                'code'    => 'vital-signs',
                'display' => 'Vital Signs',
            ]],
        ]];
    }

    /**
     * Kesadaran RJ → 0..1 Observation: tingkat kesadaran pemeriksaan (AVPU, category vital-signs);
     * bila kosong, jatuh ke skrining awal lewat kesadaran() (perilaku lama). UGD: kesadaranUgd().
     */
    public static function kesadaranRj(?string $tingkatKesadaran, ?string $kesadaranSkrining): array
    {
        $nilai = trim((string) $tingkatKesadaran);
        if ($nilai === '') {
            return self::kesadaran($kesadaranSkrining);
        }

        $konsep = ['text' => $nilai];
        $padanan = self::KESADARAN_AVPU[$nilai] ?? null;
        if ($padanan && $padanan['code'] !== null) {
            $konsep['system'] = 'http://snomed.info/sct';
            $konsep['code'] = $padanan['code'];
            $konsep['display'] = $padanan['display'];
        }

        return [[
            'category' => self::vitalSignsCategory(),
            'code'     => self::KESADARAN_CODE,
            'valueCodeableConcept' => $konsep,
        ]];
    }

    public static function surveyCategory(): array
    {
        return [[
            'coding' => [[
                'system'  => 'http://terminology.hl7.org/CodeSystem/observation-category',
                'code'    => 'survey',
                'display' => 'Survey',
            ]],
        ]];
    }

    public static function examCategory(): array
    {
        return [[
            'coding' => [[
                'system'  => 'http://terminology.hl7.org/CodeSystem/observation-category',
                'code'    => 'exam',
                'display' => 'Exam',
            ]],
        ]];
    }

    /** Skala yang dipakai petugas tapi belum bisa dikirim — untuk dilaporkan, bukan disembunyikan. */
    public static function skalaTanpaKode(): array
    {
        return array_values(array_diff(array_keys(NyeriOptions::SKALA), array_keys(self::SKALA)));
    }

    public static function skalaDidukung(string $kode): bool
    {
        return isset(self::SKALA[$kode]);
    }

    /**
     * Satu entri nyeri → 0..1 Observation.
     *
     * Kosong bila: pasien menjawab tidak nyeri, skala belum dipilih, skalanya
     * belum punya kode resmi, atau skornya bukan angka.
     */
    public static function nyeri(mixed $entri): array
    {
        $baku = NyeriOptions::normalisasiEntri($entri);
        if ($baku === []) {
            return [];
        }

        $node = $baku['nyeri'] ?? [];
        // Record lama menyimpan 'nyeri' sebagai string 'Ya'/'Tidak'; yang baru array.
        $adaNyeri = is_string($node['nyeri'] ?? null) ? $node['nyeri'] : ($baku['nyeri']['nyeri'] ?? '');
        if (is_string($adaNyeri) && $adaNyeri !== '' && strcasecmp(trim($adaNyeri), 'Ya') !== 0) {
            return [];
        }

        $kodeSkala = (string) ($node['nyeriMetode']['nyeriMetode'] ?? '');
        $skor = $node['nyeriMetode']['nyeriMetodeScore'] ?? null;

        if (!self::skalaDidukung($kodeSkala) || $skor === null || $skor === '' || !is_numeric($skor)) {
            return [];
        }

        $skala = self::SKALA[$kodeSkala];
        $observation = [
            'category' => self::surveyCategory(),
            'code'     => ['system' => $skala['system'], 'code' => $skala['code'], 'display' => $skala['display']],
        ];

        if ($skala['nilai'] === 'quantity') {
            $observation['valueQuantity'] = [
                'value'  => (float) $skor,
                'unit'   => '{score}',
                'system' => 'http://unitsofmeasure.org',
                'code'   => '{score}',
            ];
        } else {
            $observation['valueInteger'] = (int) $skor;
        }

        return [$observation];
    }

    /** Tingkat kesadaran → 0..1 Observation. Kosong bila belum diisi. */
    public static function kesadaran(?string $nilai): array
    {
        $nilai = trim((string) $nilai);
        if ($nilai === '') {
            return [];
        }

        $konsep = ['text' => $nilai];
        $padanan = self::KESADARAN[$nilai] ?? null;
        if ($padanan && $padanan['code'] !== null) {
            $konsep['system'] = 'http://snomed.info/sct';
            $konsep['code'] = $padanan['code'];
            $konsep['display'] = $padanan['display'];
        }

        return [[
            'category' => self::examCategory(),
            'code'     => self::KESADARAN_CODE,
            'valueCodeableConcept' => $konsep,
        ]];
    }
}
