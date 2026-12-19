<?php

namespace App\Http\Traits\SATUSEHAT;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 4. Penunjang → DiagnosticReport (LOINC, laporan hasil lab/radiologi)
// │ Jalur       : RJ · UGD · RI
// │ Arah data   : hasil lab/radiologi + id Observation/Specimen/ServiceRequest yang sudah terkirim
// │               → createDiagnosticReport() → POST DiagnosticReport
// │ Menunjuk ke : Patient (subject) · Encounter (encounter) · Observation (result)
// │               · ServiceRequest (basedOn) · Specimen (specimen) · performer (referensi dari pemanggil)
// │ Urutan kirim: PALING AKHIR rantai penunjang: ServiceRequest → Specimen → Observation → ini
// │ Dipakai oleh: langkah lab RJ/UGD/RI (Kirim/*), langkah radiologi
// │ Catatan     : radiologi: `result` wajib (10385); `issued` wajib dari data, bukan jam sekarang
// └─────────────────────────────────────────────────────────────────────────

trait DiagnosticReportTrait
{
    use SatuSehatTrait;


    /**
     * Kirim hasil pemeriksaan penunjang (lab / radiologi / mikrobiologi) ke SATUSEHAT
     *
     * @param array $data  Contoh struktur data:
     *  - identifier       => [ ['system'=>..., 'use'=>..., 'value'=>...], ... ]
     *  - status           => 'final'
     *  - categoryCode     => 'LAB' atau 'MB' atau 'RAD'
     *  - categoryDisplay  => 'Laboratory' atau 'Microbiology' atau 'Radiology'
     *  - codeSystem       => 'http://loinc.org'
     *  - code             => kode LOINC atau lokal
     *  - display          => nama pemeriksaan
     *  - patientId        => Patient/{id}
     *  - encounterId      => Encounter/{uuid}
     *  - effectiveDate    => YYYY-MM-DDThh:mm:ss+ZZ:zz
     *  - issued           => YYYY-MM-DDThh:mm:ss+ZZ:zz
     *  - performer        => ['Practitioner/ID1', 'Organization/ID2']
     *  - specimen         => ['Specimen/UUID1', ...]
     *  - observationIds   => ['obs-id-1', 'obs-id-2']
     *  - conclusionCode   => [ ['coding'=>[ ['system'=>..., 'code'=>..., 'display'=>...] ] ], ... ]
     *
     * @return array
     */
    public function createDiagnosticReport(array $data): array
    {
        $payload = [
            'resourceType'      => 'DiagnosticReport',
            'status'            => $data['status']           ?? 'final',
            'category'          => [[
                'coding' => [[
                    'system'  => 'http://terminology.hl7.org/CodeSystem/v2-0074',
                    'code'    => $data['categoryCode']    ?? 'MB',  // Ganti dengan kategori yang sesuai: 'LAB', 'MB', atau 'RAD'
                    'display' => $data['categoryDisplay'] ?? 'Microbiology',  // Ganti dengan kategori display yang sesuai
                ]]
            ]],
            'code'  => [
                'coding' => [[
                    'system'  => $data['codeSystem'] ?? 'http://loinc.org',
                    'code'    => $data['code'],
                    'display' => $data['display'],
                ]],
                'text'   => $data['display'],
            ],
            'subject'           => ['reference' => 'Patient/' . $data['patientId']],
            'encounter'         => ['reference' => 'Encounter/' . $data['encounterId']],
            'effectiveDateTime' => $data['effectiveDate'] ?? throw new \RuntimeException('DiagnosticReport.effectiveDate: tanggal tidak dikirim dari data — tidak diisi jam sekarang.'),
            'issued'            => $data['issued'] ?? throw new \RuntimeException('DiagnosticReport.issued: tanggal tidak dikirim dari data — tidak diisi jam sekarang.'),
        ];

        // Identifier (optional)
        if (!empty($data['identifier']) && is_array($data['identifier'])) {
            $payload['identifier'] = $data['identifier'];
        }

        // Performer (optional)
        if (!empty($data['performer']) && is_array($data['performer'])) {
            $payload['performer'] = array_map(function ($ref) {
                return ['reference' => $ref];
            }, $data['performer']);
        }

        // Specimen (optional)
        if (!empty($data['specimen']) && is_array($data['specimen'])) {
            $payload['specimen'] = array_map(function ($ref) {
                return ['reference' => $ref];
            }, $data['specimen']);
        }

        // Results Observasi (optional)
        if (!empty($data['observationIds']) && is_array($data['observationIds'])) {
            $payload['result'] = array_map(function ($id) {
                return ['reference' => 'Observation/' . $id];
            }, $data['observationIds']);
        }

        // BasedOn (optional) - Referensi ke ServiceRequest
        if (!empty($data['basedOn']) && is_array($data['basedOn'])) {
            $payload['basedOn'] = array_map(function ($ref) {
                return ['reference' => 'ServiceRequest/'  . $ref];
            }, $data['basedOn']);
        }

        // Conclusion Code (optional)
        // Kesimpulan teks (opsional, aditif) — Playbook RJ 10.5/11.6.
        if (filled($data['conclusion'] ?? null)) {
            $payload['conclusion'] = $data['conclusion'];
        }

        if (!empty($data['conclusionCode']) && is_array($data['conclusionCode'])) {
            $payload['conclusionCode'] = $data['conclusionCode'];
        }
        return $this->makeRequest('post', '/DiagnosticReport', $payload);
    }
}
