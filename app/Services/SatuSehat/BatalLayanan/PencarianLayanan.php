<?php

namespace App\Services\SatuSehat\BatalLayanan;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : mencari layanan satu Encounter yang id-nya TIDAK tersimpan di SIRUS — BACA SAJA (GET)
// │ Jalur       : RJ · UGD · RI
// │ Dipakai oleh: halaman Batal Layanan SATUSEHAT (tombol Cari layanan yang belum tercatat)
// │ Catatan     : parameter diuji staging 2026-12-30. Obat diberikan / diserahkan, riwayat obat, dan alergi hanya bisa
// │               dicari per PASIEN → disaring ketat ke Encounter ini. Goal, FamilyMemberHistory, dan Specimen tidak
// │               menyebut Encounter → tidak dicari sama sekali (bisa milik kunjungan lain).
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\SatuSehatTrait;

class PencarianLayanan
{
    use SatuSehatTrait;

    /** resource => parameter pencarian: `encounter` (id Encounter), selain itu id pasien. */
    private const PARAMETER_PER_RESOURCE = [
        'Composition' => 'encounter', 'DiagnosticReport' => 'encounter', 'QuestionnaireResponse' => 'encounter', 'ClinicalImpression' => 'encounter',
        'MedicationRequest' => 'encounter', 'Procedure' => 'encounter', 'CarePlan' => 'encounter', 'NutritionOrder' => 'encounter',
        'Observation' => 'encounter', 'ServiceRequest' => 'encounter', 'Condition' => 'encounter',
        'MedicationDispense' => 'subject', 'MedicationAdministration' => 'subject', 'MedicationStatement' => 'subject', 'AllergyIntolerance' => 'patient',
    ];

    private const BATAS_HALAMAN = 5;

    public function __construct()
    {
        $this->initializeSatuSehat();
    }

    /**
     * @return array{temuanList: list<array{resource: string, id: string, nama: string}>, galatList: list<string>}
     *         temuanList = layanan Encounter ini yang masih berlaku; galatList = pencarian yang gagal / terpotong
     */
    public function cari(string $encounterId): array
    {
        $encounter = $this->makeRequest('get', '/Encounter/' . rawurlencode($encounterId));
        $ihsPasien = str_replace('Patient/', '', (string) ($encounter['subject']['reference'] ?? ''));
        if ($ihsPasien === '') {
            throw new \RuntimeException('Encounter tidak terbaca dari SATUSEHAT.');
        }

        $temuanList = [];
        $galatList = [];
        foreach (self::PARAMETER_PER_RESOURCE as $resource => $parameter) {
            try {
                [$resourceList, $terpotong] = $this->cariSemuaHalaman($resource, "{$parameter}=" . rawurlencode($parameter === 'encounter' ? $encounterId : $ihsPasien));
            } catch (\Throwable $exception) {
                $galatList[] = "{$resource}: " . $this->ringkasErrorSatuSehat($exception);
                continue;
            }
            if ($terpotong) {
                $galatList[] = "{$resource}: hasil terlalu banyak, tidak semua diperiksa.";
            }
            foreach ($resourceList as $resourceTersimpan) {
                if (($resourceTersimpan['resourceType'] ?? '') !== $resource || LayananTerkirim::encounterResource($resourceTersimpan) !== $encounterId
                    || LayananTerkirim::payloadBatal($resourceTersimpan) === null) {
                    continue;
                }
                $temuanList[] = ['resource' => $resource, 'id' => (string) ($resourceTersimpan['id'] ?? ''), 'nama' => $this->nama($resourceTersimpan)];
            }
        }

        return ['temuanList' => $temuanList, 'galatList' => $galatList];
    }

    /** @return array{0: list<array>, 1: bool} resource semua halaman, dan apakah berhenti sebelum habis */
    private function cariSemuaHalaman(string $resource, string $queryPencarian): array
    {
        $resourceList = [];
        for ($halaman = 0; $halaman < self::BATAS_HALAMAN && $queryPencarian !== ''; $halaman++) {
            $bundle = $this->makeRequest('get', "/{$resource}?{$queryPencarian}");
            foreach ((array) ($bundle['entry'] ?? []) as $entriBundle) {
                if (is_array($entriBundle['resource'] ?? null)) {
                    $resourceList[] = $entriBundle['resource'];
                }
            }
            $queryPencarian = '';
            foreach ((array) ($bundle['link'] ?? []) as $tautanBundle) {
                if (($tautanBundle['relation'] ?? '') === 'next') {
                    // Hanya query-nya yang dipakai: alamat server di tautan bisa berbeda dari base URL kita.
                    $queryPencarian = (string) parse_url((string) ($tautanBundle['url'] ?? ''), PHP_URL_QUERY);
                }
            }
        }

        return [$resourceList, $queryPencarian !== ''];
    }

    private function nama(array $resource): string
    {
        $nama = $resource['title'] ?? $resource['code']['text'] ?? $resource['code']['coding'][0]['display'] ?? $resource['description'] ?? $resource['resourceType'];

        return mb_substr((string) $nama, 0, 80);
    }
}
