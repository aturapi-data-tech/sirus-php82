<?php

namespace App\Http\Traits\SATUSEHAT;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 4. Penunjang → Specimen (jenis sampel lab)
// │ Jalur       : RJ · UGD · RI
// │ Arah data   : order lab dari pemanggil → postSpecimen() POST · getSpecimen() / searchSpecimen() GET
// │ Menunjuk ke : Patient (subject) · ServiceRequest (request) · Organization (identifier.assigner)
// │ Urutan kirim: sesudah ServiceRequest lab; sebelum Observation hasil & DiagnosticReport
// │ Dipakai oleh: langkah lab RJ/UGD/RI (Kirim/*)
// │ Catatan     : jenis sampel dari pemanggil (Lab RJ: App\Support\Terminologi\D01SpecimenJenisLab); collection.method opsional
// └─────────────────────────────────────────────────────────────────────────

use Carbon\Carbon;

trait SpecimenTrait
{
    use SatuSehatTrait;

    /**
     * Build payload for a SatuSehat Specimen
     *
     * @param array $data  Required keys:
     *  - identifier: [
     *        'system'   => string,
     *        'value'    => string,
     *        'assigner' => string (reference, e.g. 'Organization/{id}')
     *    ]
     *  - status: string (e.g. 'available')
     *  - subject: string (reference, e.g. 'Patient/{id}')
     *  - type: [ 'system' => string, 'code' => string, 'display' => string ]
     *  - collection: [
     *        'collectedDateTime' => string (ISO8601),
     *        'method' => [ 'system' => string, 'code' => string, 'display' => string ]
     *    ]
     *  - receivedTime: string (ISO8601)
     *  - request: array of references (e.g. [ 'ServiceRequest/{id}' ])
     *
     * @return array
     */
    protected function buildSpecimen(array $data): array
    {
        $payload = [
            'resourceType' => 'Specimen',
            'identifier'   => [[
                'system'   => $data['identifier']['system'],
                'value'    => $data['identifier']['value'],
                'assigner' => ['reference' => $data['identifier']['assigner']],
            ]],
            'status'       => $data['status'] ?? 'available',
            'subject'      => ['reference' => $data['subject']],
            'type'         => [
                'coding' => [[
                    'system'  => $data['type']['system'],
                    'code'    => $data['type']['code'],
                    'display' => $data['type']['display'],
                ]]
            ],
            'collection'   => [
                'collectedDateTime' => $data['collection']['collectedDateTime'] ?? throw new \RuntimeException('Specimen.collectedDateTime: tanggal tidak dikirim dari data — tidak diisi jam sekarang.'),
            ],
            'receivedTime' => $data['receivedTime'] ?? throw new \RuntimeException('Specimen.receivedTime: tanggal tidak dikirim dari data — tidak diisi jam sekarang.'),
            'request'      => array_map(function ($ref) {
                return ['reference' => $ref];
            }, $data['request'] ?? []),
        ];

        // collection.method opsional (0..1): dikirim hanya bila pemanggil memberikannya — objek kosong ditolak validator.
        if (!empty($data['collection']['method'])) {
            $payload['collection']['method'] = ['coding' => [[
                'system'  => $data['collection']['method']['system'],
                'code'    => $data['collection']['method']['code'],
                'display' => $data['collection']['method']['display'],
            ]]];
        }

        return $payload;
    }

    /**
     * Create a Specimen in SatuSehat
     *
     * @param array $data  Parameters to build the payload
     * @return array
     * @throws \Exception on API error
     */
    public function postSpecimen(array $data): array
    {
        $payload = $this->buildSpecimen($data);
        return $this->makeRequest('post', '/Specimen', $payload);
    }

    /**
     * Retrieve a Specimen by its UUID
     *
     * @param string $id
     * @return array
     */
    public function getSpecimen(string $id): array
    {
        return $this->makeRequest('get', "/Specimen/{$id}");
    }

    /**
     * Search for Specimens with query parameters
     *
     * @param array $params  e.g. ['patient' => '{id}', 'date' => '2022-06-14']
     * @return array
     */
    public function searchSpecimen(array $params = []): array
    {
        return $this->makeRequest('get', '/Specimen', [], $params);
    }
}
