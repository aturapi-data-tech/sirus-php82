<?php

namespace App\Http\Traits\SATUSEHAT;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 4. Penunjang → ServiceRequest lab/radiologi; 6. Rencana → ServiceRequest kontrol/rujukan
// │ Jalur       : RJ · UGD · RI
// │ Arah data   : order lab/radiologi, rencana tindak lanjut, tautan rujukan (dari pemanggil)
// │               → postServiceRequest() POST · getServiceRequest() / searchServiceRequest() GET
// │ Menunjuk ke : Patient (subject) · Encounter (encounter) · Practitioner (requester, performer)
// │ Urutan kirim: sesudah Encounter; sebelum Specimen / ImagingStudy / Observation hasil
// │ Dipakai oleh: langkah lab RJ/UGD/RI (Kirim/*) · langkah radiologi · langkah rencana-tindak-lanjut;
// │               RujukanIgdTrait · RujukanRawatInapTrait · KirimRawatJalanTrait (lama)
// │               · App\Support\PenanggungJawabPenunjang
// └─────────────────────────────────────────────────────────────────────────

trait ServiceRequestTrait
{
    use SatuSehatTrait;

    /**
     * Build payload for a SatuSehat ServiceRequest
     *
     * @param array $data  Required keys:
     *- identifier: [ 'system' => string, 'value' => string ]
     *- acsn (opsional): nomor order radiologi (radnum_no) → identifier KEDUA berjenis ACSN, dipakai
     *  DICOM Router mencocokkan gambar dengan order ini. Kosong → payload tetap satu identifier.
     *- status: string (e.g. 'active')
     *- intent: string (e.g. 'original-order')
     *- priority: string (e.g. 'routine')
     *- category: [ 'system' => string, 'code' => string, 'display' => string ]
     *- code: [ 'system' => string, 'code' => string, 'display' => string ]
     *- subject: string (reference, e.g. 'Patient/{id}')
     *- encounter: string (reference, e.g. 'Encounter/{id}')
     *- occurrenceDateTime: string (ISO8601)
     *- authoredOn: string (ISO8601)
     *- requester: string (reference, e.g. 'Practitioner/{id}')
     *- performer (opsional): string reference praktisi yang MENGERJAKAN pemeriksaan.
     *  Bila tidak diisi, requester dipakai sebagai pengganti — lihat catatan di
     *  buildServiceRequest(). Field ini wajib ada di payload (RuleNumber 10377).
     *- reasonCode (optional): array of either text or coding arrays
     *
     * @return array
     */
    protected function buildServiceRequest(array $data)
    {
        $payload = [
            'resourceType' => 'ServiceRequest',
            'identifier' => [
                [
                    'system' => $data['identifier']['system'],
                    'value'  => $data['identifier']['value'],
                ],
                ...$this->identifierAcsn((string) ($data['acsn'] ?? '')),
            ],
            'status' => $data['status'] ?? 'active',
            'intent' => $data['intent'] ?? 'original-order',
            'priority'  => $data['priority'] ?? 'routine',
            'category'  => [[
                'coding' => [$data['category']],
            ]],
            'code' => [
                'coding' => [$data['code']],
                'text' => $data['codeText'] ?? ($data['code']['display'] ?? null),
            ],
            'subject' => ['reference' => $data['subject']],
            'encounter' => ['reference' => $data['encounter']],
            'occurrenceDateTime' => $data['occurrenceDateTime'] ?? throw new \RuntimeException('ServiceRequest.occurrenceDateTime: tanggal tidak dikirim dari data — tidak diisi jam sekarang.'),
            'authoredOn' => $data['authoredOn'] ?? throw new \RuntimeException('ServiceRequest.authoredOn: tanggal tidak dikirim dari data — tidak diisi jam sekarang.'),
            'requester' => ['reference' => $data['requester'], 'display' => $data['requesterDisplay']],
        ];

        // performer WAJIB — SATUSEHAT menolak tanpanya:
        //   "Reference is mandatory : ServiceRequest.performer (RuleNumber: 10377)"
        //
        // Menurut koleksi Postman resmi, isinya praktisi yang MENGERJAKAN pemeriksaan
        // (Practitioner_Id_Lab / Practitioner_Id_Rad), bukan dokter pengirim. Masalahnya
        // kita belum punya IHS untuk petugas lab/radiologi: satu-satunya pemetaan ke
        // Practitioner di basis data adalah rsmst_doctors.dr_uuid, sementara petugas
        // penunjang tersimpan sebagai emp_id tanpa uuid.
        //
        // Jadi bila pemanggil tidak menyebut performer, dokter pengirim dipakai sebagai
        // penggantinya — kiriman jalan, tapi nilainya BELUM AKURAT. Begitu ada master
        // dokter penanggung jawab lab/radiologi (atau pemetaan emp_id → IHS), pemanggil
        // tinggal mengirim performer sendiri dan baris ini tidak perlu diubah.
        $performer = $data['performer'] ?? $data['requester'];
        $performerDisplay = $data['performerDisplay'] ?? ($data['requesterDisplay'] ?? null);

        $payload['performer'] = [
            ['reference' => $performer, 'display' => $performerDisplay],
        ];

        if (!empty($data['reasonCode'])) {
            $payload['reasonCode'] = $data['reasonCode'];
        }

        // Opsional (aditif) — instruksi untuk pasien, mis. rencana kontrol (Playbook RJ bab 23).
        if (filled($data['patientInstruction'] ?? null)) {
            $payload['patientInstruction'] = $data['patientInstruction'];
        }

        return $payload;
    }

    /**
     * Identifier ACSN (Accession Number) — harus sama persis dengan Accession Number di file DICOM.
     *
     * @return array<int, array<string, mixed>>
     */
    private function identifierAcsn(string $acsn): array
    {
        $acsn = trim($acsn);
        if ($acsn === '') {
            return [];
        }

        return [[
            'use' => 'usual',
            'type' => ['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/v2-0203', 'code' => 'ACSN']]],
            'system' => 'http://sys-ids.kemkes.go.id/acsn/' . config('satusehat.organization_id'),
            'value' => $acsn,
        ]];
    }

    /**
     * Create a ServiceRequest in SatuSehat
     *
     * @param array $data  Build parameters for the payload
     * @return array
     * @throws \Exception on API error
     */
    public function postServiceRequest(array $data)
    {
        $payload = $this->buildServiceRequest($data);
        return $this->makeRequest('post', '/ServiceRequest', $payload);
    }

    /**
     * Retrieve a ServiceRequest by its UUID
     *
     * @param string $id
     * @return array
     */
    public function getServiceRequest(string $id)
    {
        return $this->makeRequest('get', "/ServiceRequest/{$id}");
    }

    /**
     * Search for ServiceRequests with query parameters
     *
     * @param array $params  e.g. ['patient' => '{id}', 'date' => '2025-05-07']
     * @return array
     */
    public function searchServiceRequest(array $params = []): array
    {
        // makeRequest() hanya menerima 3 argumen; $params yang dulu dikirim sebagai
        // argumen KEEMPAT dibuang diam-diam oleh PHP, sehingga fungsi ini sebenarnya
        // mengambil SELURUH ServiceRequest tanpa filter apa pun. Query string kini
        // dirangkai ke endpoint, sebagaimana pencarian lain di trait-trait SATUSEHAT.
        $endpoint = '/ServiceRequest';
        if (!empty($params)) {
            $endpoint .= '?' . http_build_query($params);
        }

        return $this->makeRequest('get', $endpoint);
    }

    /**
     * Cabut ServiceRequest yang sudah terkirim: GET → buang meta → status `revoked` → PUT.
     *
     * Dipakai saat Batal Transfer RJ → UGD / UGD → RI: rujukan internal yang ditunjuk Encounter tujuan
     * tak berlaku lagi. Pola sama dengan PenunjangKirimTrait::ubahStatusResource (SR lab/radiologi
     * `revoked` diterima staging 2026-12-19). Sudah `revoked` → tidak dikirim ulang.
     */
    public function cabutServiceRequest(string $serviceRequestId): void
    {
        $serviceRequestTersimpan = $this->makeRequest('get', "/ServiceRequest/{$serviceRequestId}");
        if (($serviceRequestTersimpan['resourceType'] ?? '') !== 'ServiceRequest') {
            throw new \RuntimeException("ServiceRequest/{$serviceRequestId} tidak terbaca dari SATUSEHAT — pencabutan ditunda.");
        }
        if (($serviceRequestTersimpan['status'] ?? '') === 'revoked') {
            return;
        }
        unset($serviceRequestTersimpan['meta']);
        $serviceRequestTersimpan['status'] = 'revoked';
        $this->makeRequest('put', "/ServiceRequest/{$serviceRequestId}", $serviceRequestTersimpan);
    }
}
