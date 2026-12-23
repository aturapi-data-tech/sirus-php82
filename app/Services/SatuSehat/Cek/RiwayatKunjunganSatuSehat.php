<?php

namespace App\Services\SatuSehat\Cek;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : Cek data terkirim — BACA SAJA (GET), tidak mengirim apa pun
// │ Jalur       : RJ · UGD · RI (dipakai komponen pages::transaksi.satu-sehat.cek-satu-sehat)
// │ Arah data   : satusehat.encounterId kunjungan → GET Encounter/{id} + pencarian ?encounter={id} per resource
// │ Catatan     : Tampilan mirip Riwayat Lengkap SSRME, tapi HANYA kunjungan ini (satu Encounter). Gunanya
// │               memastikan isi di SATUSEHAT sudah sama dengan EMR sesudah Kirim / Kirim Update (kasus triase UGD
// │               P3 → P2, 2026-12-23). Pencarian yang ditolak SATUSEHAT dilaporkan per bagian, tidak menggagalkan
// │               bagian lain. Waktu dari SATUSEHAT (UTC) ditampilkan dalam zona aplikasi.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\SatuSehatTrait;
use Carbon\Carbon;

class RiwayatKunjunganSatuSehat
{
    use SatuSehatTrait;

    /** Resource yang dicari per Encounter → parameter pencariannya. */
    private const PENCARIAN_PER_RESOURCE = [
        'Observation' => 'encounter',
        'Condition' => 'encounter',
        'Procedure' => 'encounter',
        'AllergyIntolerance' => 'encounter',
        'MedicationRequest' => 'encounter',
        'MedicationDispense' => 'context',
        'ServiceRequest' => 'encounter',
        'DiagnosticReport' => 'encounter',
        'Composition' => 'encounter',
        'ClinicalImpression' => 'encounter',
        'CarePlan' => 'encounter',
        'QuestionnaireResponse' => 'encounter',
        'NutritionOrder' => 'encounter',
    ];

    /** Urutan & judul kartu (mirip SSRME). */
    public const BAGIAN = [
        'tandaVital' => 'Tanda Vital',
        'keluhan' => 'Keluhan & Riwayat',
        'pemeriksaan' => 'Pemeriksaan & Kedatangan',
        'diagnosa' => 'Diagnosa',
        'tindakan' => 'Tindakan',
        'alergi' => 'Alergi',
        'obat' => 'Obat',
        'penunjang' => 'Laboratorium & Radiologi',
        'resume' => 'Resume Medis',
        'lainnya' => 'Lainnya',
    ];

    /** Paling banyak halaman hasil pencarian yang diikuti per resource. */
    private const BATAS_HALAMAN = 5;

    private const STATUS_BATAL = ['entered-in-error', 'cancelled', 'revoked', 'stopped'];

    public function __construct()
    {
        $this->initializeSatuSehat();
    }

    /**
     * @return array{encounter: array, bagianList: array<string, array{judul: string, entriList: list<array>}>,
     *               galatList: list<string>, jumlahResource: int, diambilPada: string}
     */
    public function baca(string $encounterId): array
    {
        $encounter = $this->makeRequest('get', '/Encounter/' . rawurlencode($encounterId));
        if (($encounter['resourceType'] ?? '') !== 'Encounter') {
            throw new \RuntimeException('Encounter tidak terbaca dari SATUSEHAT.');
        }

        $peringkatDiagnosaPerReferensi = [];
        foreach ((array) ($encounter['diagnosis'] ?? []) as $diagnosaEncounter) {
            $referensiCondition = (string) ($diagnosaEncounter['condition']['reference'] ?? '');
            if ($referensiCondition !== '') {
                $peringkatDiagnosaPerReferensi[$referensiCondition] = (int) ($diagnosaEncounter['rank'] ?? 0);
            }
        }

        $bagianList = array_map(fn(string $judulBagian) => ['judul' => $judulBagian, 'entriList' => []], self::BAGIAN);
        $galatList = [];
        $jumlahResource = 0;
        foreach (self::PENCARIAN_PER_RESOURCE as $jenisResource => $parameterPencarian) {
            try {
                $resourceList = $this->cariSemua("/{$jenisResource}?{$parameterPencarian}=" . rawurlencode($encounterId));
            } catch (\Throwable $exception) {
                // "API request failed: {OperationOutcome}" → ambil teks issue-nya saja.
                $pesanGalat = $exception->getMessage();
                $galatList[] = "{$jenisResource}: " . mb_substr(preg_match('/"(?:text|diagnostics)"\s*:\s*"([^"]+)"/', $pesanGalat, $cocokIssue) ? $cocokIssue[1] : $pesanGalat, 0, 160);
                continue;
            }
            foreach ($resourceList as $resource) {
                $jumlahResource++;
                $kunciBagian = $this->bagianResource($resource);
                $bagianList[$kunciBagian]['entriList'][] = $this->entri($resource, $peringkatDiagnosaPerReferensi);
            }
        }
        foreach ($bagianList as $kunciBagian => $bagian) {
            usort($bagian['entriList'], fn(array $entriA, array $entriB) => strcmp($entriA['urutWaktu'], $entriB['urutWaktu']));
            $bagianList[$kunciBagian]['entriList'] = $bagian['entriList'];
        }

        return [
            'encounter' => $this->ringkasEncounter($encounter),
            'bagianList' => array_filter($bagianList, fn(array $bagian) => $bagian['entriList'] !== []),
            'galatList' => $galatList,
            'jumlahResource' => $jumlahResource,
            'diambilPada' => Carbon::now()->format('d/m/Y H:i:s'),
        ];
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
            'Observation' => match (true) {
                in_array('vital-signs', $kodeKategoriList, true) => 'tandaVital',
                in_array('laboratory', $kodeKategoriList, true), in_array('imaging', $kodeKategoriList, true) => 'penunjang',
                default => 'pemeriksaan',
            },
            'Condition' => in_array('encounter-diagnosis', $kodeKategoriList, true) ? 'diagnosa' : 'keluhan',
            'Procedure' => 'tindakan',
            'AllergyIntolerance' => 'alergi',
            'MedicationRequest', 'MedicationDispense' => 'obat',
            'ServiceRequest', 'DiagnosticReport' => 'penunjang',
            'Composition' => 'resume',
            default => 'lainnya',
        };
    }

    /**
     * Satu baris kartu.
     *
     * @return array{jenisResource: string, id: string, tanggal: string, jam: string, urutWaktu: string, judul: string,
     *               nilai: string, status: string, dibatalkan: bool, diperbarui: string, versi: string}
     */
    private function entri(array $resource, array $peringkatDiagnosaPerReferensi): array
    {
        $jenisResource = (string) ($resource['resourceType'] ?? '');
        $idResource = (string) ($resource['id'] ?? '');
        $waktuResource = $this->waktuLokal($this->waktuUtamaResource($resource));
        $statusResource = $this->statusResource($resource);

        $nilaiResource = $this->nilaiResource($resource);
        if ($jenisResource === 'Condition' && isset($peringkatDiagnosaPerReferensi["Condition/{$idResource}"])) {
            $peringkatDiagnosa = $peringkatDiagnosaPerReferensi["Condition/{$idResource}"];
            $nilaiResource = trim(($peringkatDiagnosa === 1 ? 'Primer' : 'Sekunder') . " (rank {$peringkatDiagnosa}) · " . $nilaiResource, ' ·');
        }

        return [
            'jenisResource' => $jenisResource,
            'id' => $idResource,
            'tanggal' => $waktuResource?->locale('id')->translatedFormat('d M Y') ?? '-',
            'jam' => $waktuResource?->format('H:i') ?? '',
            'urutWaktu' => $waktuResource?->format('YmdHis') ?? '0',
            'judul' => $this->judulResource($resource),
            'nilai' => $nilaiResource,
            'status' => $statusResource,
            'dibatalkan' => in_array($statusResource, self::STATUS_BATAL, true),
            'diperbarui' => $this->waktuLokal((string) ($resource['meta']['lastUpdated'] ?? ''))?->format('d/m/Y H:i:s') ?? '-',
            'versi' => (string) ($resource['meta']['versionId'] ?? ''),
        ];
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

    private function judulResource(array $resource): string
    {
        $jenisResource = (string) ($resource['resourceType'] ?? '');
        if ($jenisResource === 'Composition') {
            return (string) ($resource['title'] ?? $this->teksKode($resource['type'] ?? []));
        }
        if (in_array($jenisResource, ['MedicationRequest', 'MedicationDispense'], true)) {
            $namaObat = $this->teksKode($resource['medicationCodeableConcept'] ?? [])
                ?: (string) ($resource['medicationReference']['display'] ?? '');
            foreach ((array) ($resource['contained'] ?? []) as $resourceTerkandung) {
                if ($namaObat === '' && ($resourceTerkandung['resourceType'] ?? '') === 'Medication') {
                    $namaObat = $this->teksKode($resourceTerkandung['code'] ?? []) ?: 'Obat racikan';
                }
            }

            return ($jenisResource === 'MedicationDispense' ? 'Diserahkan: ' : 'Resep: ') . ($namaObat ?: '-');
        }
        if ($jenisResource === 'CarePlan') {
            return (string) ($resource['title'] ?? $resource['description'] ?? 'Rencana');
        }
        if ($jenisResource === 'QuestionnaireResponse') {
            return 'Kuesioner ' . (string) ($resource['questionnaire'] ?? '');
        }
        if ($jenisResource === 'NutritionOrder') {
            return 'Diet: ' . $this->teksKode($resource['oralDiet']['type'][0] ?? []);
        }

        return $this->teksKode($resource['code'] ?? []) ?: $jenisResource;
    }

    private function nilaiResource(array $resource): string
    {
        $jenisResource = (string) ($resource['resourceType'] ?? '');
        if ($jenisResource === 'Observation') {
            $nilaiObservation = $this->nilaiValue($resource);
            $nilaiKomponenList = [];
            foreach ((array) ($resource['component'] ?? []) as $komponen) {
                $nilaiKomponen = $this->nilaiValue($komponen);
                if ($nilaiKomponen !== '') {
                    $nilaiKomponenList[] = $this->teksKode($komponen['code'] ?? []) . ': ' . $nilaiKomponen;
                }
            }

            return trim(implode(' · ', array_filter([$nilaiObservation, implode(' · ', $nilaiKomponenList)])));
        }
        if ($jenisResource === 'Condition') {
            $kodeIcd = (string) ($resource['code']['coding'][0]['code'] ?? '');

            return $kodeIcd !== '' ? $kodeIcd : 'teks saja (belum ber-kode)';
        }
        if ($jenisResource === 'MedicationRequest') {
            return (string) ($resource['dosageInstruction'][0]['text'] ?? '');
        }
        if ($jenisResource === 'MedicationDispense') {
            return trim(($resource['quantity']['value'] ?? '') . ' ' . ($resource['quantity']['unit'] ?? $resource['quantity']['code'] ?? ''));
        }
        if ($jenisResource === 'DiagnosticReport') {
            return (string) ($resource['conclusion'] ?? '');
        }
        if ($jenisResource === 'AllergyIntolerance') {
            return (string) ($resource['criticality'] ?? '');
        }
        if ($jenisResource === 'Composition') {
            return count((array) ($resource['section'] ?? [])) . ' bagian';
        }

        return '';
    }

    private function nilaiValue(array $pemilikNilai): string
    {
        return match (true) {
            isset($pemilikNilai['valueQuantity']) => trim(($pemilikNilai['valueQuantity']['value'] ?? '') . ' ' . ($pemilikNilai['valueQuantity']['unit'] ?? $pemilikNilai['valueQuantity']['code'] ?? '')),
            isset($pemilikNilai['valueCodeableConcept']) => $this->teksKode($pemilikNilai['valueCodeableConcept']),
            isset($pemilikNilai['valueString']) => (string) $pemilikNilai['valueString'],
            isset($pemilikNilai['valueBoolean']) => $pemilikNilai['valueBoolean'] ? 'Ya' : 'Tidak',
            isset($pemilikNilai['valueInteger']) => (string) $pemilikNilai['valueInteger'],
            isset($pemilikNilai['valueDateTime']) => $this->waktuLokal((string) $pemilikNilai['valueDateTime'])?->format('d/m/Y H:i') ?? '',
            default => '',
        };
    }

    /** CodeableConcept → teks yang terbaca: text, lalu display, lalu kode (dengan kode di belakang bila ada). */
    private function teksKode(array $codeableConcept): string
    {
        $koding = (array) ($codeableConcept['coding'][0] ?? []);
        $kode = (string) ($koding['code'] ?? '');
        $teks = (string) ($codeableConcept['text'] ?? '') ?: (string) ($koding['display'] ?? '');
        if ($teks === '') {
            return $kode;
        }

        return $kode !== '' && !str_contains($teks, $kode) ? "{$teks} [{$kode}]" : $teks;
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
            $pesertaList[] = trim((string) ($peserta['type'][0]['coding'][0]['code'] ?? '') . ' ' . ($peserta['individual']['display'] ?? $peserta['individual']['reference'] ?? ''))
                . (isset($peserta['period']['end']) ? ' (s.d. ' . $this->waktuLokal($peserta['period']['end'])?->format('d/m H:i') . ')' : '');
        }
        $lokasiList = [];
        foreach ((array) ($encounter['location'] ?? []) as $lokasiEncounter) {
            $lokasiList[] = (string) ($lokasiEncounter['location']['display'] ?? $lokasiEncounter['location']['reference'] ?? '-')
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
            'kelas' => (string) ($encounter['class']['display'] ?? $encounter['class']['code'] ?? ''),
            'pasien' => (string) ($encounter['subject']['display'] ?? ''),
            'ihsPasien' => str_replace('Patient/', '', (string) ($encounter['subject']['reference'] ?? '')),
            'tanggal' => $mulaiKunjungan?->locale('id')->translatedFormat('d M Y') ?? '-',
            'mulai' => $mulaiKunjungan?->format('d/m/Y H:i') ?? '-',
            'selesai' => $this->waktuLokal((string) ($encounter['period']['end'] ?? ''))?->format('d/m/Y H:i') ?? '-',
            'pesertaList' => $pesertaList,
            'lokasiList' => $lokasiList,
            'riwayatStatusList' => $riwayatStatusList,
            'jumlahDiagnosa' => count((array) ($encounter['diagnosis'] ?? [])),
            'caraKeluar' => $this->teksKode($encounter['hospitalization']['dischargeDisposition'] ?? []),
            'diperbarui' => $this->waktuLokal((string) ($encounter['meta']['lastUpdated'] ?? ''))?->format('d/m/Y H:i:s') ?? '-',
            'versi' => (string) ($encounter['meta']['versionId'] ?? ''),
        ];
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
