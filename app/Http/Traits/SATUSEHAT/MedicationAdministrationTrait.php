<?php

namespace App\Http\Traits\SATUSEHAT;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 5. Obat → MedicationAdministration (obat diberikan, Medication KFA contained)
// │ Jalur       : UGD · RI
// │ Arah data   : pemberian obat & cairan (observasi) JSON EMR + KFA master obat
// │               → createMedicationAdministration() → POST MedicationAdministration
// │ Menunjuk ke : Patient (subject) · Encounter (context) · MedicationRequest (request)
// │               · Practitioner (performer.actor) · Organization (Medication.manufacturer)
// │ Urutan kirim: sesudah Encounter (dan MedicationRequest bila ada)
// │ Dipakai oleh: langkah observasi-lanjutan RI (Kirim/*), Kirim/Ugd (langkah pemberian-obat)
// │ Terminologi : C07ObservationLanjutanRi
// └─────────────────────────────────────────────────────────────────────────

use App\Support\Terminologi\C07ObservationLanjutanRi;

/**
 * FHIR MedicationAdministration (SATUSEHAT) — obat/cairan yang BENAR-BENAR DIBERIKAN
 * ke pasien (beda dari MedicationRequest = diresepkan, MedicationDispense = diserahkan).
 *
 * Wajib menurut profil SATUSEHAT: status (1..1), medication[x] (1..1), subject (1..1),
 * effective[x] (1..1). Opsional: context (Encounter), performer, dosage.
 *
 * PENTING — `dosage` punya constraint FHIR **mad-1**: kalau `dosage` disertakan, ia WAJIB
 * punya `dose` atau `rate`. Jadi bila dosis tak bisa diurai jadi Quantity yang sah,
 * `dosage` harus DIHILANGKAN seluruhnya (termasuk route) — bukan dikirim setengah.
 *
 * Pola contained Medication + KFA + extension MedicationType meniru MedicationDispenseTrait.
 */
trait MedicationAdministrationTrait
{
    use SatuSehatTrait;

    /**
     * @param array $data
     *   - medContainedId    (string)  required — id contained Medication (mis. "medadm-1")
     *   - orgId             (string)  required
     *   - medicationCode    (string)  required — KFA
     *   - medicationDisplay (string)  required
     *   - patientId         (string)  required
     *   - patientName       (string)  optional
     *   - encounterId       (string)  optional → context
     *   - effectiveDate     (string)  required — ISO8601
     *   - performerId       (string)  optional — Practitioner IHS
     *   - status            (string)  optional — default 'completed'
     *   - dose              (array)   optional — ['value'=>float,'unit'=>string,'code'=>string, 'system'=>bawaan UCUM]
     *   - routeCode         (string)  optional — kode ATC dari C07ObservationLanjutanRi::rute() (butuh dose juga, lihat mad-1)
     *   - routeDisplay      (string)  optional
     *   - dosageText        (string)  optional — teks dosis asli dari EMR
     *   - note             (string)  optional
     *   - identifierValue   (string)  optional (aditif) — identifier resmi, system
     *                                 http://sys-ids.kemkes.go.id/medicationadministration/{orgId}
     *   - category          (string)  optional (aditif) — kode medication-admin-category, mis. 'inpatient'
     *   - requestId         (string)  optional (aditif) — MedicationRequest asal (resep)
     */
    public function createMedicationAdministration(array $data): array
    {
        $med = [
            'resourceType' => 'Medication',
            'id'           => $data['medContainedId'],
            'meta'         => [
                'profile' => ['https://fhir.kemkes.go.id/r4/StructureDefinition/Medication'],
            ],
            'code' => [
                'coding' => [[
                    'system'  => 'http://sys-ids.kemkes.go.id/kfa',
                    'code'    => $data['medicationCode'],
                    'display' => $data['medicationDisplay'],
                ]],
            ],
            'status' => 'active',
            'extension' => [[
                'url' => 'https://fhir.kemkes.go.id/r4/StructureDefinition/MedicationType',
                'valueCodeableConcept' => [
                    'coding' => [[
                        'system'  => 'http://terminology.kemkes.go.id/CodeSystem/medication-type',
                        'code'    => 'NC',
                        'display' => 'Non-compound',
                    ]],
                ],
            ]],
        ];

        if (!empty($data['orgId'])) {
            $med['manufacturer'] = ['reference' => 'Organization/' . $data['orgId']];
            // Medication.identifier WAJIB di contained MedicationAdministration (RuleNumber 10380, PROD 2026-12-20).
            // Pola sama dengan MedicationDispenseTrait: system medication/{org}, nilai = identifier MA / id contained.
            $med['identifier'] = [[
                'system' => 'http://sys-ids.kemkes.go.id/medication/' . $data['orgId'],
                'use'    => 'official',
                'value'  => (string) (filled($data['identifierValue'] ?? null) ? $data['identifierValue'] : $data['medContainedId']),
            ]];
        }

        $payload = [
            'resourceType' => 'MedicationAdministration',
            'contained'    => [$med],
            'status'       => $data['status'] ?? 'completed',
            'medicationReference' => ['reference' => '#' . $data['medContainedId']],
            'subject' => array_filter([
                'reference' => 'Patient/' . $data['patientId'],
                'display'   => $data['patientName'] ?? null,
            ]),
            'effectiveDateTime' => $data['effectiveDate'],
        ];

        if (!empty($data['encounterId'])) {
            $payload['context'] = ['reference' => 'Encounter/' . $data['encounterId']];
        }

        // Opsional (aditif, Playbook IGD 21 — disamakan dgn alur apikesehatan.com): identifier resmi,
        // kategori, dan tautan ke resep. Tidak diisi pemanggil = payload lama (RI) tak berubah.
        if (filled($data['identifierValue'] ?? null) && filled($data['orgId'] ?? null)) {
            $payload['identifier'] = [[
                'use'    => 'official',
                'system' => 'http://sys-ids.kemkes.go.id/medicationadministration/' . $data['orgId'],
                'value'  => (string) $data['identifierValue'],
            ]];
        }
        if (filled($data['category'] ?? null)) {
            $kategori = (string) $data['category'];
            $payload['category'] = ['coding' => [[
                'system'  => 'http://terminology.hl7.org/CodeSystem/medication-admin-category',
                'code'    => $kategori,
                'display' => ucfirst($kategori),
            ]]];
        }
        if (filled($data['requestId'] ?? null)) {
            $payload['request'] = ['reference' => 'MedicationRequest/' . $data['requestId']];
        }

        if (!empty($data['performerId'])) {
            $payload['performer'] = [[
                'actor' => ['reference' => 'Practitioner/' . $data['performerId']],
            ]];
        }

        // mad-1: dosage hanya boleh dikirim bila ADA dose. Tanpa dose → seluruh dosage
        // (termasuk route) dibuang, supaya payload tetap valid.
        if (!empty($data['dose']) && is_array($data['dose']) && isset($data['dose']['value'])) {
            $dosage = [
                'dose' => array_filter([
                    'value'  => $data['dose']['value'],
                    'unit'   => $data['dose']['unit'] ?? null,
                    'system' => !empty($data['dose']['code']) ? ($data['dose']['system'] ?? 'http://unitsofmeasure.org') : null,
                    'code'   => $data['dose']['code'] ?? null,
                ], fn ($v) => $v !== null),
            ];

            if (!empty($data['dosageText'])) {
                $dosage['text'] = $data['dosageText'];
            }

            if (!empty($data['routeCode'])) {
                $dosage['route'] = [
                    'coding' => [[
                        'system'  => C07ObservationLanjutanRi::RUTE_SISTEM,
                        'code'    => $data['routeCode'],
                        'display' => $data['routeDisplay'] ?? '',
                    ]],
                ];
            }

            $payload['dosage'] = $dosage;
        }

        if (!empty($data['note'])) {
            $payload['note'] = [['text' => $data['note']]];
        }

        return $this->makeRequest('post', '/MedicationAdministration', $payload);
    }
}
