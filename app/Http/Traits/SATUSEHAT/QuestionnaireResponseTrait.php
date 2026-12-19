<?php

namespace App\Http\Traits\SATUSEHAT;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 5. Obat → QuestionnaireResponse (telaah resep Q0007)
// │ Jalur       : RJ · UGD
// │ Arah data   : pohon item dari E04QuestionnaireResponseQ0007 (telaah resep apotek)
// │               → createQuestionnaireResponse() → POST QuestionnaireResponse
// │ Menunjuk ke : Patient (subject, source) · Encounter (encounter) · Practitioner (author)
// │ Urutan kirim: sesudah Encounter (dan resep / MedicationRequest)
// │ Dipakai oleh: rj|ugd/satu-sehat/⚡kirim-telaah-resep
// └─────────────────────────────────────────────────────────────────────────

/**
 * Pengirim QuestionnaireResponse ke SATUSEHAT.
 *
 * Sengaja tipis: pohon `item` dibangun kelas pemetaan per kuesioner (mis.
 * [[\App\Support\Terminologi\E04QuestionnaireResponseQ0007]]), bukan di sini — tiap kuesioner
 * Kemkes punya linkId & bentuk bersarang sendiri, dan menaruhnya di trait berarti
 * satu berkas membengkak tiap ada kuesioner baru.
 */
trait QuestionnaireResponseTrait
{
    use SatuSehatTrait;

    /**
     * @param array $data
     *   - questionnaire  (string)  canonical URL kuesioner
     *   - patientId      (string)  IHS pasien
     *   - patientName    (string)  optional, jadi subject.display
     *   - encounterId    (string)
     *   - authorId       (string)  IHS nakes pengisi (apoteker)
     *   - authorName     (string)  optional
     *   - authored       (string)  ISO8601
     *   - item           (array)   pohon item dari kelas pemetaan
     */
    public function createQuestionnaireResponse(array $data): array
    {
        foreach (['questionnaire', 'patientId', 'encounterId', 'item'] as $wajib) {
            if (empty($data[$wajib])) {
                throw new \InvalidArgumentException("Parameter {$wajib} wajib untuk QuestionnaireResponse.");
            }
        }

        $payload = [
            'resourceType'  => 'QuestionnaireResponse',
            'questionnaire' => $data['questionnaire'],
            'status'        => $data['status'] ?? 'completed',
            'subject'       => array_filter([
                'reference' => 'Patient/' . $data['patientId'],
                'display'   => $data['patientName'] ?? null,
            ]),
            'encounter'     => ['reference' => 'Encounter/' . $data['encounterId']],
            'authored'      => $data['authored'] ?? throw new \RuntimeException('QuestionnaireResponse.authored: tanggal tidak dikirim dari data — tidak diisi jam sekarang.'),
            // source = dari siapa jawabannya berasal. Pada telaah resep yang dinilai
            // adalah resep milik pasien, jadi contoh resmi pun menunjuk Patient.
            'source'        => ['reference' => 'Patient/' . $data['patientId']],
            'item'          => $data['item'],
        ];

        // author WAJIB di validator (RuleNumber 10371 "Reference is mandatory", PROD 2026-12-19) —
        // pemanggil menolak lebih dulu bila IHS penulis kosong. Blok if dipertahankan supaya objek
        // kosong tak pernah terkirim.
        if (!empty($data['authorId'])) {
            $payload['author'] = array_filter([
                'reference' => 'Practitioner/' . $data['authorId'],
                'display'   => $data['authorName'] ?? null,
            ]);
        }

        return $this->makeRequest('post', 'QuestionnaireResponse', $payload);
    }
}
