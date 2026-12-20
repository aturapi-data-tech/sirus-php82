<?php

namespace App\Support\Terminologi;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Observation.code + value (LOINC risiko jatuh & gizi, kategori survey)
// │ Jalur       : RJ · UGD · RI
// │ Arah data   : penilaian.resikoJatuh[] · penilaian.gizi[]
// │               → Observation skor risiko jatuh dan status gizi
// │ Dipakai oleh: langkah penilaian RJ/UGD/RI (Kirim/*)
// │ Catatan     : interpretasi OI0000xx risiko jatuh belum ada (ceklis B3)
// └─────────────────────────────────────────────────────────────────────────

/**
 * Pemetaan entri Penilaian EMR → payload FHIR Observation (SATUSEHAT).
 *
 * Dipakai bersama oleh sender RI (kirim-penilaian) dan UGD (kirim-penilaian):
 * struktur node JSON penilaian di kedua modul IDENTIK, hanya trait/PK/event yang beda.
 * Ditaruh sebagai helper statis (bukan trait) supaya tidak menambah risiko tabrakan
 * nama method di komponen EMR yang sudah menumpuk banyak trait.
 *
 * Struktur entri (bersarang ganda, sesuai writer rm-penilaian-*-actions):
 *   penilaian.resikoJatuh[] → { tglPenilaian, resikoJatuh: { kategoriResiko,
 *                                resikoJatuhMetode: { resikoJatuhMetode, resikoJatuhMetodeScore } } }
 *   penilaian.gizi[]        → { tglPenilaian, gizi: { beratBadan, tinggiBadan, imt,
 *                                skorSkrining, kategoriGizi } }
 *
 * Kode LOINC di bawah SEMUA diverifikasi via terminology server tx.fhir.org
 * (CodeSystem/$lookup + ValueSet/$expand). Jangan mengganti dari hafalan —
 * pakai App\Http\Traits\SATUSEHAT\LoincTrait untuk cek ulang.
 */
class C05ObservationPenilaian
{
    /**
     * Kategori repo → interpretasi clinical-term Kemkes (Observation.interpretation di Observation skor Morse).
     * Jawaban LOINC LL905-1 (LA13038-7/LA13039-5/LA13040-3, kode 59461-4) DITOLAK SATUSEHAT PROD 2026-12-20
     * ("Code not found … loinc", RuleNumber 10297). OI000026–28 terbukti diterima staging (simulator satusehatsirus).
     * Ambang sama dengan EMR: Rendah < 25, Sedang 25–44, Tinggi ≥ 45.
     */
    private const MORSE_INTERPRETASI = [
        'rendah' => ['code' => 'OI000026', 'display' => '0 - 24 (Risiko rendah)'],
        'sedang' => ['code' => 'OI000027', 'display' => '25 - 44 (Risiko sedang)'],
        'tinggi' => ['code' => 'OI000028', 'display' => '>= 45 (Risiko tinggi)'],
    ];

    /** Category FHIR untuk observasi skala/kuesioner (LOINC CLASSTYPE=4 Surveys). */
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

    /**
     * Satu entri risiko jatuh → 0..1 potongan payload Observation.
     *
     * Morse ber-skor: skor total LOINC 59460-6 + kategori sebagai interpretation clinical-term (OI000026–28).
     * Humpty Dumpty TIDAK punya padanan LOINC → kode generik 73830-2 + nilai teks.
     *
     * Entri TANPA metode DAN tanpa kategori tidak menghasilkan apa-apa. Ini pola dominan
     * di RJ (nilai default form: resikoJatuh='Tidak', metode='', skor=0, kategori='') —
     * artinya tidak ada skala yang dipakai, jadi tidak ada temuan untuk dilaporkan.
     * Jangan gantungkan guard pada skor: skor 0 itu default sekaligus nilai Morse yang sah.
     * Field resikoJatuh ('Ya'/'Tidak') juga tidak dipakai sebagai penentu karena 'Tidak'
     * adalah nilai default — entri yang tersimpan apa adanya tak bisa dibedakan dari
     * pernyataan "tidak berisiko" yang disengaja.
     *
     * @return array<int, array>
     */
    public static function resikoJatuh(array $entry): array
    {
        $node = $entry['resikoJatuh'] ?? [];
        $metode = trim((string) ($node['resikoJatuhMetode']['resikoJatuhMetode'] ?? ''));
        $skor = $node['resikoJatuhMetode']['resikoJatuhMetodeScore'] ?? null;
        $kategori = trim((string) ($node['kategoriResiko'] ?? ''));

        if ($metode === '' && $kategori === '') {
            return [];
        }

        $adaSkor = is_numeric($skor);
        $out = [];

        // Morse ber-skor: satu Observation skor total + kategori sebagai interpretation (bukan Observation kedua).
        // Morse tanpa skor jatuh ke cabang teks di bawah.
        if (stripos($metode, 'morse') !== false && $adaSkor) {
            $observationSkor = [
                'category' => self::surveyCategory(),
                'code' => ['system' => 'http://loinc.org', 'code' => '59460-6', 'display' => 'Fall risk total [Morse Fall Scale]'],
                'valueQuantity' => ['value' => (float) $skor, 'unit' => '{score}', 'system' => 'http://unitsofmeasure.org', 'code' => '{score}'],
            ];
            $interpretasi = self::MORSE_INTERPRETASI[strtolower($kategori)] ?? null;
            if ($interpretasi !== null) {
                $observationSkor['interpretation'] = [[
                    'coding' => [['system' => 'http://terminology.kemkes.go.id/CodeSystem/clinical-term',
                        'code' => $interpretasi['code'], 'display' => $interpretasi['display']]],
                    'text' => $interpretasi['display'],
                ]];
            }
            $out[] = $observationSkor;

            return $out;
        }

        // Humpty Dumpty / metode lain: tanpa padanan LOINC → kode generik + nilai teks.
        $label = $kategori !== '' ? $kategori : 'Tidak diketahui';
        if ($metode !== '') {
            $label .= ' (' . $metode . ($adaSkor ? ', skor ' . $skor : '') . ')';
        }
        $out[] = [
            'category' => self::surveyCategory(),
            'code' => ['system' => 'http://loinc.org', 'code' => '73830-2', 'display' => 'Fall risk assessment'],
            'valueString' => $label,
        ];

        return $out;
    }

    /**
     * Satu entri gizi → 0..3 potongan payload Observation antropometri (category default vital-signs).
     *
     * skorSkrining/kategoriGizi SENGAJA dilewati: skrining gizi di repo ini skala custom
     * 3-item (bukan MST/MUST/Strong-Kids) sehingga tidak punya padanan LOINC.
     *
     * Nilai di luar batas kewajaran DILEWATI. Form gizi tidak punya validasi rentang,
     * dan data nyata sempat berisi bb=1 kg / tb=1 cm → imt=10000 kg/m2; angka mustahil
     * seperti itu tidak boleh lolos ke SATUSEHAT sebagai data klinis. Batas dibuat lebar
     * (neonatus s/d dewasa obes) supaya hanya menyaring yang jelas mustahil, bukan ekstrem.
     *
     * @return array<int, array>
     */
    public static function gizi(array $entry): array
    {
        $node = $entry['gizi'] ?? [];

        $items = [
            ['val' => $node['beratBadan'] ?? null,  'loinc' => '29463-7', 'display' => 'Body weight',                  'unit' => 'kg',    'ucum' => 'kg',    'min' => 0.3, 'max' => 500.0],
            ['val' => $node['tinggiBadan'] ?? null, 'loinc' => '8302-2',  'display' => 'Body height',                  'unit' => 'cm',    'ucum' => 'cm',    'min' => 20.0, 'max' => 260.0],
            ['val' => $node['imt'] ?? null,         'loinc' => '39156-5', 'display' => 'Body mass index (BMI) [Ratio]', 'unit' => 'kg/m2', 'ucum' => 'kg/m2', 'min' => 5.0,  'max' => 200.0],
        ];

        $out = [];
        foreach ($items as $v) {
            if ($v['val'] === null || $v['val'] === '' || !is_numeric($v['val'])) {
                continue;
            }
            $num = (float) $v['val'];
            if ($num < $v['min'] || $num > $v['max']) {
                continue;
            }
            $out[] = [
                'code' => ['system' => 'http://loinc.org', 'code' => $v['loinc'], 'display' => $v['display']],
                'valueQuantity' => ['value' => $num, 'unit' => $v['unit'], 'system' => 'http://unitsofmeasure.org', 'code' => $v['ucum']],
            ];
        }

        return $out;
    }
}
