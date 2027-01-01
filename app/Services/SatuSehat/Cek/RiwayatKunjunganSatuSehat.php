<?php

namespace App\Services\SatuSehat\Cek;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : Cek data terkirim — BACA SAJA (GET), tidak mengirim apa pun
// │ Jalur       : RJ · UGD · RI (dipakai komponen pages::transaksi.satu-sehat.cek-satu-sehat)
// │ Arah data   : satusehat.encounterId kunjungan → GET Encounter/{id} + pencarian per resource
// │ Catatan     : Tampilan mengikuti Riwayat Lengkap SSRME (tanda vital per waktu label–nilai, alergi = badge di
// │               kartu pasien, obat Peresepan/Penebusan), tapi HANYA kunjungan ini (satu Encounter). Detail teknis
// │               (status, jam, waktu diperbarui, id) tetap dibawa untuk memastikan Kirim / Kirim Update sudah sampai.
// │               Live 2026-12-24: AllergyIntolerance?encounter= & MedicationDispense?context= → "Invalid query",
// │               maka keduanya dicari per pasien lalu disaring ke Encounter ini. Pencarian yang tetap ditolak
// │               dilaporkan per resource, tidak menggagalkan bagian lain. Waktu UTC → zona aplikasi.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\SatuSehatTrait;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class RiwayatKunjunganSatuSehat
{
    use SatuSehatTrait;

    /**
     * Pencarian per resource: daftar percobaan [parameter, nilai ('encounter'|'pasien'), jalur referensi Encounter
     * untuk menyaring hasil per pasien (null = hasil sudah per Encounter)]. Percobaan pertama yang dijawab dipakai.
     */
    private const PENCARIAN_PER_RESOURCE = [
        'Observation' => [['encounter', 'encounter', null]],
        'Condition' => [['encounter', 'encounter', null]],
        'Procedure' => [['encounter', 'encounter', null]],
        'AllergyIntolerance' => [['patient', 'pasien', 'encounter.reference']],
        'MedicationRequest' => [['encounter', 'encounter', null]],
        'MedicationDispense' => [['patient', 'pasien', 'context.reference'], ['subject', 'pasien', 'context.reference']],
        'ServiceRequest' => [['encounter', 'encounter', null]],
        'DiagnosticReport' => [['encounter', 'encounter', null]],
        'Composition' => [['encounter', 'encounter', null]],
        'ClinicalImpression' => [['encounter', 'encounter', null]],
        'CarePlan' => [['encounter', 'encounter', null]],
        'QuestionnaireResponse' => [['encounter', 'encounter', null]],
        'NutritionOrder' => [['encounter', 'encounter', null]],
    ];

    /** Urutan & judul kartu (alergi tidak berkartu — badge di kartu pasien, seperti SSRME). */
    public const BAGIAN = [
        'tandaVital' => 'Tanda Vital',
        'keluhan' => 'Keluhan',
        'diagnosa' => 'Diagnosa',
        'tindakan' => 'Tindakan',
        'obat' => 'Obat',
        'penunjang' => 'Laboratorium & Radiologi',
        'resume' => 'Resume Medis',
        'lainnya' => 'Lainnya',
    ];

    /** LOINC tanda vital → label SSRME. */
    private const LABEL_TANDA_VITAL = [
        '8867-4' => 'Nadi', '9279-1' => 'Pernapasan', '29463-7' => 'Berat Badan', '8302-2' => 'Tinggi Badan',
        '8310-5' => 'Suhu Tubuh', '59408-5' => 'Saturasi Oksigen', '41653-7' => 'GDA (stik)', '2708-6' => 'Saturasi Oksigen', '8480-6' => 'Sistolik',
        '8462-4' => 'Diastolik', '39156-5' => 'IMT', '9843-4' => 'Lingkar Kepala', '8287-5' => 'Lingkar Kepala',
    ];

    private const URUTAN_TANDA_VITAL = ['Tekanan Darah', 'Nadi', 'Pernapasan', 'Berat Badan', 'Tinggi Badan', 'Suhu Tubuh', 'Saturasi Oksigen'];

    /** Satuan UCUM → tulisan SSRME. */
    private const SATUAN_TAMPIL = [
        '/min' => 'kali/menit', 'beats/minute' => 'kali/menit', 'breaths/minute' => 'kali/menit', '{beats}/min' => 'kali/menit',
        '{breaths}/min' => 'kali/menit', 'Cel' => 'C', '°C' => 'C', 'mm[Hg]' => 'mmHg',
    ];

    private const BATAS_HALAMAN = 5;

    private const STATUS_BATAL = ['entered-in-error', 'cancelled', 'revoked', 'stopped'];

    private const BULAN_SINGKAT = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    public function __construct()
    {
        $this->initializeSatuSehat();
    }

    /**
     * @return array{encounter: array, bagianList: array<string, array{judul: string, kelompokList: list<array>}>,
     *               alergiList: list<array>, galatList: list<string>, jumlahResource: int, diambilPada: string}
     */
    public function baca(string $encounterId): array
    {
        $encounter = $this->makeRequest('get', '/Encounter/' . rawurlencode($encounterId));
        if (($encounter['resourceType'] ?? '') !== 'Encounter') {
            throw new \RuntimeException('Encounter tidak terbaca dari SATUSEHAT.');
        }
        $ihsPasien = str_replace('Patient/', '', (string) ($encounter['subject']['reference'] ?? ''));

        $peringkatDiagnosaPerReferensi = [];
        foreach ((array) ($encounter['diagnosis'] ?? []) as $diagnosaEncounter) {
            $referensiCondition = (string) ($diagnosaEncounter['condition']['reference'] ?? '');
            if ($referensiCondition !== '') {
                $peringkatDiagnosaPerReferensi[$referensiCondition] = (int) ($diagnosaEncounter['rank'] ?? 0);
            }
        }

        $entriPerBagian = array_fill_keys(array_keys(self::BAGIAN), []);
        $alergiList = [];
        $galatList = [];
        $jumlahResource = 0;
        foreach (self::PENCARIAN_PER_RESOURCE as $jenisResource => $percobaanList) {
            try {
                $resourceList = $this->cariResourceEncounter($jenisResource, $percobaanList, $encounterId, $ihsPasien);
            } catch (\Throwable $exception) {
                $galatList[] = "{$jenisResource}: " . $this->ringkasGalatPencarian($exception->getMessage());
                continue;
            }
            foreach ($resourceList as $resource) {
                $jumlahResource++;
                $entriResource = $this->entri($resource, $peringkatDiagnosaPerReferensi);
                if ($jenisResource === 'AllergyIntolerance') {
                    $alergiList[] = $entriResource;
                    continue;
                }
                $entriPerBagian[$this->bagianResource($resource)][] = $entriResource;
            }
        }

        $entriPerBagian['tandaVital'] = $this->gabungTekananDarah($entriPerBagian['tandaVital']);
        $bagianList = [];
        foreach (self::BAGIAN as $kunciBagian => $judulBagian) {
            if ($entriPerBagian[$kunciBagian] !== []) {
                $bagianList[$kunciBagian] = [
                    'judul' => $judulBagian,
                    'kelompokList' => $this->kelompokkanPerWaktu($entriPerBagian[$kunciBagian], $kunciBagian === 'tandaVital'),
                ];
            }
        }

        return [
            'encounter' => $this->ringkasEncounter($encounter),
            'bagianList' => $bagianList,
            'alergiList' => $alergiList,
            'galatList' => $galatList,
            'jumlahResource' => $jumlahResource,
            'diambilPada' => Carbon::now()->format('d/m/Y H:i:s'),
        ];
    }

    /** Coba pencarian satu per satu; per pasien → disaring ke resource yang menunjuk Encounter ini. */
    private function cariResourceEncounter(string $jenisResource, array $percobaanList, string $encounterId, string $ihsPasien): array
    {
        $galatTerakhir = null;
        foreach ($percobaanList as [$parameterPencarian, $sumberNilai, $jalurReferensiEncounter]) {
            $nilaiPencarian = $sumberNilai === 'pasien' ? $ihsPasien : $encounterId;
            if ($nilaiPencarian === '') {
                continue;
            }
            try {
                $resourceList = $this->cariSemua("/{$jenisResource}?{$parameterPencarian}=" . rawurlencode($nilaiPencarian));
            } catch (\Throwable $exception) {
                $galatTerakhir = $exception;
                continue;
            }
            if ($jalurReferensiEncounter === null) {
                return $resourceList;
            }

            return array_values(array_filter($resourceList, fn(array $resource) => data_get($resource, $jalurReferensiEncounter) === "Encounter/{$encounterId}"));
        }

        throw $galatTerakhir ?? new \RuntimeException('tidak ada pencarian yang bisa dijalankan');
    }

    /** "API request failed: {OperationOutcome}" → teks issue-nya saja. */
    private function ringkasGalatPencarian(string $pesanGalat): string
    {
        return mb_substr(preg_match('/"(?:text|diagnostics)"\s*:\s*"([^"]+)"/', $pesanGalat, $cocokIssue) ? $cocokIssue[1] : $pesanGalat, 0, 160);
    }

    /** Hasil pencarian (Bundle) beserta halaman berikutnya → daftar resource. */
    private function cariSemua(string $endpointPencarian): array
    {
        $resourceList = [];
        for ($halaman = 0; $halaman < self::BATAS_HALAMAN && $endpointPencarian !== ''; $halaman++) {
            $bundle = $this->makeRequest('get', $endpointPencarian);
            if (($bundle['resourceType'] ?? '') !== 'Bundle') {
                throw new \RuntimeException((string) ($bundle['issue'][0]['details']['text'] ?? $bundle['issue'][0]['diagnostics'] ?? 'jawaban bukan Bundle'));
            }
            foreach ((array) ($bundle['entry'] ?? []) as $entriBundle) {
                if (is_array($entriBundle['resource'] ?? null)) {
                    $resourceList[] = $entriBundle['resource'];
                }
            }
            $endpointPencarian = '';
            foreach ((array) ($bundle['link'] ?? []) as $tautanBundle) {
                if (($tautanBundle['relation'] ?? '') === 'next' && str_starts_with((string) ($tautanBundle['url'] ?? ''), (string) $this->baseUrl)) {
                    $endpointPencarian = substr((string) $tautanBundle['url'], strlen((string) $this->baseUrl));
                }
            }
        }

        return $resourceList;
    }

    private function bagianResource(array $resource): string
    {
        $kodeKategoriList = [];
        foreach ((array) ($resource['category'] ?? []) as $kategori) {
            foreach ((array) ($kategori['coding'] ?? []) as $kodingKategori) {
                $kodeKategoriList[] = (string) ($kodingKategori['code'] ?? '');
            }
        }

        return match ($resource['resourceType'] ?? '') {
            // SSRME: skor/survey/pemeriksaan (Morse, triase, status mental) tampil di Keluhan.
            'Observation' => match (true) {
                in_array('vital-signs', $kodeKategoriList, true) => 'tandaVital',
                in_array('laboratory', $kodeKategoriList, true), in_array('imaging', $kodeKategoriList, true) => 'penunjang',
                default => 'keluhan',
            },
            'Condition' => in_array('encounter-diagnosis', $kodeKategoriList, true) ? 'diagnosa' : 'keluhan',
            'Procedure' => 'tindakan',
            'MedicationRequest', 'MedicationDispense' => 'obat',
            'ServiceRequest', 'DiagnosticReport' => 'penunjang',
            'Composition' => 'resume',
            default => 'lainnya',
        };
    }

    /**
     * Satu baris kartu: label (nama) + nilai, plus detail teknis (status, jam, diperbarui, referensi).
     *
     * @return array{jenisResource: string, referensi: string, label: string, nilai: string, keterangan: string,
     *               status: string, dibatalkan: bool, diperbarui: string, waktu: ?string}
     */
    private function entri(array $resource, array $peringkatDiagnosaPerReferensi): array
    {
        $jenisResource = (string) ($resource['resourceType'] ?? '');
        $idResource = (string) ($resource['id'] ?? '');
        $statusResource = $this->statusResource($resource);
        [$labelEntri, $nilaiEntri, $keteranganEntri] = $this->isiEntri($resource);
        if ($jenisResource === 'Condition' && isset($peringkatDiagnosaPerReferensi["Condition/{$idResource}"])) {
            $keteranganEntri = trim(($peringkatDiagnosaPerReferensi["Condition/{$idResource}"] === 1 ? 'Primer' : 'Sekunder') . ' · ' . $keteranganEntri, ' ·');
        }

        return [
            'jenisResource' => $jenisResource,
            'referensi' => "{$jenisResource}/{$idResource}",
            'label' => $labelEntri,
            'nilai' => $nilaiEntri,
            'keterangan' => $keteranganEntri,
            'status' => $statusResource,
            'dibatalkan' => in_array($statusResource, self::STATUS_BATAL, true),
            'diperbarui' => $this->waktuLokal((string) ($resource['meta']['lastUpdated'] ?? ''))?->format('d/m/Y H:i:s') ?? '-',
            'waktu' => $this->waktuLokal($this->waktuUtamaResource($resource))?->toIso8601String(),
        ];
    }

    /** @return array{0: string, 1: string, 2: string} label, nilai (tebal), keterangan (baris kecil di bawah) */
    private function isiEntri(array $resource): array
    {
        $jenisResource = (string) ($resource['resourceType'] ?? '');
        if ($jenisResource === 'Observation') {
            $kodeLoinc = (string) ($resource['code']['coding'][0]['code'] ?? '');
            $labelObservation = self::LABEL_TANDA_VITAL[$kodeLoinc] ?? $this->teksKode($resource['code'] ?? [], false);
            $nilaiKomponenList = [];
            $angkaTekananPerKode = [];
            foreach ((array) ($resource['component'] ?? []) as $komponen) {
                $nilaiKomponen = $this->nilaiValue($komponen);
                $kodeKomponen = (string) ($komponen['code']['coding'][0]['code'] ?? '');
                if (in_array($kodeKomponen, ['8480-6', '8462-4'], true) && isset($komponen['valueQuantity']['value'])) {
                    $angkaTekananPerKode[$kodeKomponen] = (int) $komponen['valueQuantity']['value'];
                }
                if ($nilaiKomponen !== '') {
                    $nilaiKomponenList[] = $this->teksKode($komponen['code'] ?? []) . ': ' . $nilaiKomponen;
                }
            }
            // Panel tekanan darah (mis. LOINC 85354-9): sistolik/diastolik ada di component → satu baris seperti SSRME.
            if (isset($angkaTekananPerKode['8480-6'], $angkaTekananPerKode['8462-4'])) {
                return ['Tekanan Darah', $angkaTekananPerKode['8480-6'] . '/' . $angkaTekananPerKode['8462-4'] . ' mmHg', ''];
            }

            return [$labelObservation, $this->nilaiValue($resource), implode(' · ', $nilaiKomponenList)];
        }
        if ($jenisResource === 'Condition') {
            $kodeIcd = (string) ($resource['code']['coding'][0]['code'] ?? '');
            $namaKondisi = (string) ($resource['code']['coding'][0]['display'] ?? '') ?: (string) ($resource['code']['text'] ?? '') ?: $kodeIcd;
            $sistemKode = (string) ($resource['code']['coding'][0]['system'] ?? '');
            $diagnosaKunjungan = str_contains($sistemKode, 'icd-10') || $this->bagianResource($resource) === 'diagnosa';

            // Diagnosa ICD-10: kode jadi nilai; keluhan/riwayat SNOMED: kode cukup di keterangan (tidak dobel).
            return $diagnosaKunjungan
                ? [$namaKondisi, $kodeIcd, (string) ($resource['code']['text'] ?? '') !== $namaKondisi ? (string) ($resource['code']['text'] ?? '') : '']
                : [$namaKondisi, '', $kodeIcd !== '' ? "SNOMED {$kodeIcd}" : 'teks saja (belum ber-kode)'];
        }
        if (in_array($jenisResource, ['MedicationRequest', 'MedicationDispense'], true)) {
            $namaObat = $this->teksKode($resource['medicationCodeableConcept'] ?? [], false)
                ?: (string) ($resource['medicationReference']['display'] ?? '');
            foreach ((array) ($resource['contained'] ?? []) as $resourceTerkandung) {
                if ($namaObat === '' && ($resourceTerkandung['resourceType'] ?? '') === 'Medication') {
                    $namaObat = $this->teksKode($resourceTerkandung['code'] ?? [], false) ?: 'Obat racikan';
                }
            }
            $keteranganObat = $jenisResource === 'MedicationRequest'
                ? (string) ($resource['dosageInstruction'][0]['text'] ?? '')
                : trim(($resource['quantity']['value'] ?? '') . ' ' . ($resource['quantity']['unit'] ?? $resource['quantity']['code'] ?? ''));

            return [$namaObat ?: '-', '', $keteranganObat];
        }
        if ($jenisResource === 'AllergyIntolerance') {
            return [$this->teksKode($resource['code'] ?? [], false) ?: 'Alergi', '', (string) ($resource['criticality'] ?? '')];
        }
        if ($jenisResource === 'Composition') {
            return [(string) ($resource['title'] ?? $this->teksKode($resource['type'] ?? [])), '', count((array) ($resource['section'] ?? [])) . ' bagian'];
        }
        if ($jenisResource === 'DiagnosticReport') {
            return [$this->teksKode($resource['code'] ?? [], false) ?: 'Laporan', '', (string) ($resource['conclusion'] ?? '')];
        }
        if ($jenisResource === 'CarePlan') {
            return [(string) ($resource['title'] ?? $resource['description'] ?? 'Rencana'), '', ''];
        }
        if ($jenisResource === 'QuestionnaireResponse') {
            return ['Kuesioner', '', (string) ($resource['questionnaire'] ?? '')];
        }
        if ($jenisResource === 'NutritionOrder') {
            return ['Diet', $this->teksKode($resource['oralDiet']['type'][0] ?? [], false), ''];
        }

        return [$this->teksKode($resource['code'] ?? [], false) ?: $jenisResource, '', ''];
    }

    /** Sistolik + diastolik pada waktu yang sama → satu baris "Tekanan Darah 113/82 mmHg" (seperti SSRME). */
    private function gabungTekananDarah(array $entriTandaVitalList): array
    {
        $tekananPerWaktu = [];
        foreach ($entriTandaVitalList as $indeksEntri => $entriTandaVital) {
            if (in_array($entriTandaVital['label'], ['Sistolik', 'Diastolik'], true) && !$entriTandaVital['dibatalkan']) {
                $tekananPerWaktu[(string) $entriTandaVital['waktu']][$entriTandaVital['label']] = $indeksEntri;
            }
        }
        foreach ($tekananPerWaktu as $indeksPerLabel) {
            if (!isset($indeksPerLabel['Sistolik'], $indeksPerLabel['Diastolik'])) {
                continue;
            }
            $entriSistolik = $entriTandaVitalList[$indeksPerLabel['Sistolik']];
            $entriDiastolik = $entriTandaVitalList[$indeksPerLabel['Diastolik']];
            $entriTandaVitalList[$indeksPerLabel['Sistolik']] = [
                'label' => 'Tekanan Darah',
                'nilai' => (int) $entriSistolik['nilai'] . '/' . (int) $entriDiastolik['nilai'] . ' mmHg',
                'referensi' => $entriSistolik['referensi'] . ' + ' . $entriDiastolik['referensi'],
                'diperbarui' => max($entriSistolik['diperbarui'], $entriDiastolik['diperbarui']),
            ] + $entriSistolik;
            unset($entriTandaVitalList[$indeksPerLabel['Diastolik']]);
        }

        return array_values($entriTandaVitalList);
    }

    /**
     * Kelompok tanggal seperti SSRME (kotak "Des / 21 / 2026" di kiri). Tanda vital per waktu ukur (tanggal + jam)
     * dengan urutan label SSRME; bagian lain per tanggal, urut jam.
     */
    private function kelompokkanPerWaktu(array $entriList, bool $perJam): array
    {
        usort($entriList, function (array $entriA, array $entriB) use ($perJam) {
            $bandingWaktu = strcmp((string) $entriA['waktu'], (string) $entriB['waktu']);
            if (!$perJam || $bandingWaktu !== 0) {
                return $bandingWaktu;
            }
            $urutanA = array_search($entriA['label'], self::URUTAN_TANDA_VITAL, true);
            $urutanB = array_search($entriB['label'], self::URUTAN_TANDA_VITAL, true);

            return ($urutanA === false ? 99 : $urutanA) <=> ($urutanB === false ? 99 : $urutanB);
        });
        $kelompokPerKunci = [];
        foreach ($entriList as $entriKelompok) {
            $waktuEntri = $entriKelompok['waktu'] !== null ? Carbon::parse($entriKelompok['waktu']) : null;
            $kunciKelompok = $waktuEntri?->format($perJam ? 'Y-m-d H:i' : 'Y-m-d') ?? '-';
            $kelompokPerKunci[$kunciKelompok] ??= [
                'bulan' => $waktuEntri ? self::BULAN_SINGKAT[(int) $waktuEntri->format('n')] : '-',
                'tanggal' => $waktuEntri?->format('d') ?? '',
                'tahun' => $waktuEntri?->format('Y') ?? '',
                'jam' => $perJam ? ($waktuEntri?->format('H:i') ?? '') : '',
                'entriList' => [],
            ];
            $kelompokPerKunci[$kunciKelompok]['entriList'][] = $entriKelompok + ['jam' => $waktuEntri?->format('H:i') ?? ''];
        }

        return array_values($kelompokPerKunci);
    }

    private function waktuUtamaResource(array $resource): string
    {
        foreach ([
            'effectiveDateTime', 'effectivePeriod.start', 'issued', 'recordedDate', 'onsetDateTime', 'onsetPeriod.start',
            'performedDateTime', 'performedPeriod.start', 'authoredOn', 'whenHandedOver', 'whenPrepared', 'occurrenceDateTime',
            'date', 'dateTime', 'authored', 'created', 'period.start', 'meta.lastUpdated',
        ] as $jalurWaktu) {
            $nilaiWaktu = data_get($resource, $jalurWaktu);
            if (is_string($nilaiWaktu) && $nilaiWaktu !== '') {
                return $nilaiWaktu;
            }
        }

        return '';
    }

    private function nilaiValue(array $pemilikNilai): string
    {
        if (isset($pemilikNilai['valueQuantity'])) {
            $satuan = (string) ($pemilikNilai['valueQuantity']['unit'] ?? $pemilikNilai['valueQuantity']['code'] ?? '');

            return trim(($pemilikNilai['valueQuantity']['value'] ?? '') . ' ' . (self::SATUAN_TAMPIL[$satuan] ?? $satuan));
        }

        return match (true) {
            isset($pemilikNilai['valueCodeableConcept']) => $this->teksKode($pemilikNilai['valueCodeableConcept'], false),
            isset($pemilikNilai['valueString']) => (string) $pemilikNilai['valueString'],
            isset($pemilikNilai['valueBoolean']) => $pemilikNilai['valueBoolean'] ? 'Ya' : 'Tidak',
            isset($pemilikNilai['valueInteger']) => (string) $pemilikNilai['valueInteger'],
            isset($pemilikNilai['valueDateTime']) => $this->waktuLokal((string) $pemilikNilai['valueDateTime'])?->format('d/m/Y H:i') ?? '',
            default => '',
        };
    }

    /** CodeableConcept → teks terbaca: text, lalu display, lalu kode. $denganKode = kode ditambahkan dalam kurung. */
    private function teksKode(array $codeableConcept, bool $denganKode = true): string
    {
        $koding = (array) ($codeableConcept['coding'][0] ?? []);
        $kode = (string) ($koding['code'] ?? '');
        $teks = (string) ($codeableConcept['text'] ?? '') ?: (string) ($koding['display'] ?? '');
        if ($teks === '') {
            return $kode;
        }

        return $denganKode && $kode !== '' && !str_contains($teks, $kode) ? "{$teks} [{$kode}]" : $teks;
    }

    private function statusResource(array $resource): string
    {
        $statusVerifikasi = (string) ($resource['verificationStatus']['coding'][0]['code'] ?? '');
        if ($statusVerifikasi === 'entered-in-error') {
            return 'entered-in-error';
        }
        $statusUtama = (string) ($resource['status'] ?? '');

        return $statusUtama !== '' ? $statusUtama : $statusVerifikasi;
    }

    private function ringkasEncounter(array $encounter): array
    {
        $pesertaList = [];
        foreach ((array) ($encounter['participant'] ?? []) as $peserta) {
            $pesertaList[] = (string) ($peserta['individual']['display'] ?? $peserta['individual']['reference'] ?? '-')
                . (isset($peserta['period']['end']) ? ' (s.d. ' . $this->waktuLokal((string) $peserta['period']['end'])?->format('d/m H:i') . ')' : '');
        }
        $lokasiList = [];
        foreach ((array) ($encounter['location'] ?? []) as $lokasiEncounter) {
            $lokasiList[] = $this->namaLokasi($lokasiEncounter['location'] ?? [])
                . ' · ' . ($this->waktuLokal((string) ($lokasiEncounter['period']['start'] ?? ''))?->format('d/m H:i') ?? '?')
                . ' – ' . ($this->waktuLokal((string) ($lokasiEncounter['period']['end'] ?? ''))?->format('d/m H:i') ?? 'sekarang');
        }
        $riwayatStatusList = [];
        foreach ((array) ($encounter['statusHistory'] ?? []) as $riwayatStatus) {
            $riwayatStatusList[] = (string) ($riwayatStatus['status'] ?? '') . ' ' . ($this->waktuLokal((string) ($riwayatStatus['period']['start'] ?? ''))?->format('d/m H:i') ?? '');
        }
        $mulaiKunjungan = $this->waktuLokal((string) ($encounter['period']['start'] ?? ''));

        return [
            'id' => (string) ($encounter['id'] ?? ''),
            'status' => (string) ($encounter['status'] ?? ''),
            'pasien' => (string) ($encounter['subject']['display'] ?? ''),
            'ihsPasien' => str_replace('Patient/', '', (string) ($encounter['subject']['reference'] ?? '')),
            'tanggal' => $mulaiKunjungan ? $mulaiKunjungan->format('d') . ' ' . self::BULAN_SINGKAT[(int) $mulaiKunjungan->format('n')] . ' ' . $mulaiKunjungan->format('Y') : '-',
            'mulai' => $mulaiKunjungan?->format('d/m/Y H:i') ?? '-',
            'selesai' => $this->waktuLokal((string) ($encounter['period']['end'] ?? ''))?->format('d/m/Y H:i') ?? '-',
            'pesertaList' => $pesertaList,
            'lokasiList' => $lokasiList,
            'riwayatStatusList' => $riwayatStatusList,
            'jumlahDiagnosa' => count((array) ($encounter['diagnosis'] ?? [])),
            'caraKeluar' => $this->teksKode($encounter['hospitalization']['dischargeDisposition'] ?? [], false),
            'diperbarui' => $this->waktuLokal((string) ($encounter['meta']['lastUpdated'] ?? ''))?->format('d/m/Y H:i:s') ?? '-',
        ];
    }

    /** Location tanpa display (SATUSEHAT tak selalu mengisinya) → nama poli / kamar dari master lokal. */
    private function namaLokasi(array $referensiLokasi): string
    {
        if (filled($referensiLokasi['display'] ?? null)) {
            return (string) $referensiLokasi['display'];
        }
        $ihsLokasi = str_replace('Location/', '', (string) ($referensiLokasi['reference'] ?? ''));
        if ($ihsLokasi === '') {
            return '-';
        }

        return (string) (DB::table('rsmst_polis')->where('poli_uuid', $ihsLokasi)->value('poli_desc')
            ?? DB::table('rsmst_rooms')->where('room_uuid', $ihsLokasi)->value('room_name')
            ?? "Location/{$ihsLokasi}");
    }

    /** Waktu ISO dari SATUSEHAT (umumnya UTC) → zona aplikasi; kosong/tak terbaca = null. */
    private function waktuLokal(string $waktuIso): ?Carbon
    {
        if ($waktuIso === '') {
            return null;
        }
        try {
            return Carbon::parse($waktuIso)->setTimezone(config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }
}
