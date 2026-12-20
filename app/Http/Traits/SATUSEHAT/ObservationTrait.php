<?php

namespace App\Http\Traits\SATUSEHAT;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Observation (juga hasil lab/radiologi di 4. Penunjang)
// │ Jalur       : RJ · UGD · RI
// │ Arah data   : kode + nilai dari pemanggil (peta Terminologi C01–C07, hasil penunjang)
// │               → createObservation() → POST Observation; searchObservationsByEncounter() GET
// │ Menunjuk ke : Patient (subject) · Encounter (encounter) · Practitioner (performer)
// │               · ServiceRequest (basedOn, penunjang) · Specimen (specimen, lab)
// │ Urutan kirim: sesudah Encounter; hasil lab sesudah Specimen, hasil rad sesudah ServiceRequest
// │ Dipakai oleh: langkah observation RJ/UGD/RI (Kirim/*) · langkah head-to-toe · langkah penilaian
// │               · langkah status-psikologis · langkah lab · langkah radiologi; rj|ugd kirim-nyeri-kesadaran;
// │               ugd kirim-kedatangan; ri kirim-observasi-lanjutan; KirimRawatJalanTrait (lama)
// │ Catatan     : issued WAJIB (10296): diisi dari issued, selain itu = effectiveDateTime
// └─────────────────────────────────────────────────────────────────────────

trait ObservationTrait
{
    use SatuSehatTrait;

    /**
     * Generic FHIR Observation creator
     *
     * @param array $data
     *   - patientId       (string)  required
     *   - encounterId     (string)  required
     *   - performerId     (string)  optional
     *   - effectiveDate   (string)  ISO8601 optional (default: now)
     *   - category        (array)   FHIR category coding array (default: vital-signs)
     *   - code            (array)   ['system'=>..., 'code'=>..., 'display'=>...] required
     *   - valueQuantity   (array)   ['value'=>float|int,'unit'=>string,'system'=>string,'code'=>string]
     *   - valueString     (string)  optional
     *   - valueCodeableConcept (array) ['system'=>...,'code'=>...,'display'=>...] optional
     *   - components      (array)   list of buildVitalSignComponent(...) items
     *   - bodySite        (array)   ['system'=>...,'code'=>...,'display'=>...] optional
     *
     * @return array  decoded JSON response
     * @throws \Exception on HTTP error
     */
    public function createObservation(array $data): array
    {
        // Basic payload
        $payload = [
            'resourceType'      => 'Observation',
            'status'            => $data['status']       ?? 'final',
            'category'          => $data['category']     ?? [[
                'coding' => [[
                    'system'  => 'http://terminology.hl7.org/CodeSystem/observation-category',
                    'code'    => 'vital-signs',
                    'display' => 'Vital Signs',
                ]],
            ]],
            'code'              => [
                'coding' => [[
                    'system'  => $data['code']['system'],
                    'code'    => $data['code']['code'],
                    'display' => $data['code']['display'],
                ]],
                'text' => $data['code']['display'],
            ],
            'subject'           => ['reference' => 'Patient/' . $data['patientId']],
            'encounter'         => ['reference' => 'Encounter/' . $data['encounterId']],
            'effectiveDateTime' => $data['effectiveDate'] ?? throw new \RuntimeException('Observation.effectiveDate: tanggal tidak dikirim dari data — tidak diisi jam sekarang.'),
        ];

        // Optional performer
        if (!empty($data['performerId'])) {
            $payload['performer'] = [[
                'reference' => 'Practitioner/' . $data['performerId']
            ]];
        }

        // Opsional (aditif): tautan ke order & spesimen + waktu terbit — Playbook RJ 10.4/11.5,
        // disamakan dgn alur apikesehatan.com. basedOn = daftar referensi "ServiceRequest/{id}".
        if (!empty($data['basedOn'])) {
            $payload['basedOn'] = array_map(fn($referensi) => ['reference' => $referensi], array_values((array) $data['basedOn']));
        }
        if (!empty($data['specimen'])) {
            $payload['specimen'] = ['reference' => $data['specimen']];
        }
        // issued WAJIB (RuleNumber 10296 — "Element not found: Observation.issued"). Lab/radiologi
        // mengirim jam hasil terbit; tanda vital dkk. tak punya jam terbit terpisah → hasilnya
        // tersedia saat diukur, jadi disamakan dengan effectiveDateTime (tetap dari data, bukan now()).
        $payload['issued'] = !empty($data['issued']) ? $data['issued'] : $payload['effectiveDateTime'];
        // Opsional (aditif): catatan bebas — mis. asal surat rujukan (Playbook IGD 3b).
        if (filled($data['note'] ?? null)) {
            $payload['note'] = [['text' => (string) $data['note']]];
        }

        // Opsional (aditif): interpretasi hasil, daftar CodeableConcept siap pakai — mis. kategori risiko jatuh
        // clinical-term OI000026–28 (C05ObservationPenilaian). Hanya disertakan bila ada.
        if (!empty($data['interpretation']) && is_array($data['interpretation'])) {
            $payload['interpretation'] = array_values($data['interpretation']);
        }

        // Opsional (aditif): lokasi tubuh — Head to Toe, mis. Tonsil 91636008. Hanya disertakan bila ada.
        if (!empty($data['bodySite'])) {
            $payload['bodySite'] = ['coding' => [$data['bodySite']], 'text' => $data['bodySite']['display']];
        }

        // Either a single valueQuantity...
        if (!empty($data['valueQuantity']) && is_array($data['valueQuantity'])) {
            $payload['valueQuantity'] = [
                'value'  => $data['valueQuantity']['value'],
                'unit'   => $data['valueQuantity']['unit'],
                'system' => $data['valueQuantity']['system'],
                'code'   => $data['valueQuantity']['code'],
            ];
        }
        // ...or a simple string
        elseif (isset($data['valueString'])) {
            $payload['valueString'] = $data['valueString'];
        }
        // ...or a plain integer score (mis. NRS & Wong-Baker — contoh resmi Postman
        // memakai valueInteger, bukan valueQuantity; jangan "dirapikan" jadi seragam)
        elseif (isset($data['valueInteger'])) {
            $payload['valueInteger'] = (int) $data['valueInteger'];
        }
        // ...or a yes/no answer (aditif) — mis. "membawa surat pengantar rujukan?" (Playbook IGD 3b).
        // is_bool, bukan isset: false juga jawaban yang sah dan wajib terkirim.
        elseif (is_bool($data['valueBoolean'] ?? null)) {
            $payload['valueBoolean'] = $data['valueBoolean'];
        }
        // ...or a coded answer (mis. LOINC answer list LA* untuk skala survey)
        elseif (!empty($data['valueCodeableConcept']) && is_array($data['valueCodeableConcept'])) {
            $konsep = $data['valueCodeableConcept'];

            // Kode boleh TIDAK ADA. CodeableConcept dengan `text` saja itu sah di FHIR,
            // dan jauh lebih jujur daripada mengarang kode: nilai yang belum punya
            // padanan terminologi resmi tetap terkirim sebagai teks, bukan sebagai
            // konsep yang keliru. Tanpa cabang ini, coding terisi null bertiga.
            if (empty($konsep['code'])) {
                $payload['valueCodeableConcept'] = [
                    'text' => $konsep['text'] ?? ($konsep['display'] ?? ''),
                ];
            } else {
                $payload['valueCodeableConcept'] = [
                    'coding' => [[
                        'system'  => $konsep['system'],
                        'code'    => $konsep['code'],
                        'display' => $konsep['display'],
                    ]],
                    // `text` eksplisit dipakai bila ada — label yang dibaca petugas
                    // sering lebih berarti daripada display terminologi.
                    'text' => $konsep['text'] ?? $konsep['display'],
                ];
            }
        }
        // ...or a range (mis. dosis oksigen "3-4 L/menit" — rentang pilihan, BUKAN hasil ukur;
        // jangan dipaksa jadi angka tunggal karena itu mengarang presisi yang tak pernah diukur)
        elseif (!empty($data['valueRange']) && is_array($data['valueRange'])) {
            $range = [];
            foreach (['low', 'high'] as $sisi) {
                if (isset($data['valueRange'][$sisi])) {
                    $range[$sisi] = [
                        'value'  => $data['valueRange'][$sisi]['value'],
                        'unit'   => $data['valueRange'][$sisi]['unit'],
                        'system' => 'http://unitsofmeasure.org',
                        'code'   => $data['valueRange'][$sisi]['code'],
                    ];
                }
            }
            if ($range !== []) {
                $payload['valueRange'] = $range;
            }
        }
        // ...or multiple components
        elseif (!empty($data['components']) && is_array($data['components'])) {
            $payload['component'] = $data['components'];
        }
        // dd($payload);
        return $this->makeRequest('post', '/Observation', $payload);
    }


    /**
     * Cari semua Observation untuk sebuah encounter.
     *
     * @param string $encounterId
     * @return array
     * @throws \Exception on HTTP error
     */
    public function searchObservationsByEncounter(string $encounterId): array
    {
        // Inisialisasi request ke endpoint Observation dengan filter encounter
        return $this->makeRequest('get', "/Observation?encounter={$encounterId}");
    }
}
