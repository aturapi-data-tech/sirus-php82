<?php

namespace App\Services\SatuSehat\Kirim;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 6. Rencana → ServiceRequest rawat inap internal (3457005 Patient referral / 737481003 Inpatient
// │               care management) · pencabutan ServiceRequest tautan (status revoked)
// │ Jalur       : RJ · UGD (dipakai Rj\RencanaTindakLanjutRj & Ugd\RencanaTindakLanjutUgd; host wajib ServiceRequestTrait)
// │ Arah data   : keputusan "perlu rawat inap" dari host (Tindak Lanjut MRS; UGD juga tautan transfer kasir ke RI)
// │ Menunjuk ke : Patient · Encounter kunjungan ini · Practitioner (requester dokter, performer dokter RI bila ada)
// │ Simpan key  : satusehat.rujukanRawatInapId · rujukanRawatInapDicabut — identifier `{RJ|UGD}-{no}-RAWAT-INAP`
// │               SAMA dengan RujukanRawatInapTrait (sisi RI) → Encounter RI memakai ulang, tak POST dobel.
// │ Catatan     : 2026-12-20. Rencana tak berlaku lagi (Tindak Lanjut diganti / Batal Transfer RI) → SR dicabut
// │               (GET → status revoked → PUT; staging 200, pencarian identifier
// │               ikut mengembalikan status revoked), id dipindah ke rujukanRawatInapDicabut. Waktu = data, bukan now().
// └─────────────────────────────────────────────────────────────────────────

use Carbon\Carbon;

trait RawatInapInternalTrait
{
    /**
     * Kirim SR rawat inap internal bila diperlukan & belum ada; cabut bila sudah terkirim tapi tak diperlukan lagi.
     *
     * @param  array{ihsPasien: string, ihsDokter: string, namaDokter: string, waktuKeputusan: Carbon, uraian: string,
     *               ihsDokterPenerima?: string, namaDokterPenerima?: string}|null  $isiPermintaan  wajib bila $diperlukan
     * @return string|null  pesan hasil; null = tak ada yang dikerjakan
     */
    protected function selaraskanRawatInapInternal(KonteksKirim $konteks, string $encounterId, string $awalanJalur, bool $diperlukan, ?array $isiPermintaan): ?string
    {
        $rujukanRawatInapId = (string) $konteks->satuSehat('rujukanRawatInapId', '');
        if (!$diperlukan) {
            if ($rujukanRawatInapId === '') {
                return null;
            }
            $this->cabutServiceRequest($rujukanRawatInapId);
            $rujukanRawatInapDicabut = (array) $konteks->satuSehat('rujukanRawatInapDicabut', []);
            // Waktu pencatatan pencabutan (bukan tanggal klinis) — pola Observasi Lanjutan / Asuhan Keperawatan.
            $rujukanRawatInapDicabut[] = ['id' => $rujukanRawatInapId, 'waktuCabut' => now()->format('d/m/Y H:i:s')];
            $konteks->simpan(['rujukanRawatInapId' => '', 'rujukanRawatInapDicabut' => $rujukanRawatInapDicabut]);

            return 'rawat inap internal dicabut (Tindak Lanjut bukan MRS / transfer RI dibatalkan)';
        }
        if ($rujukanRawatInapId !== '') {
            return null;
        }

        $sistemIdentifier = 'http://sys-ids.kemkes.go.id/servicerequest/' . config('satusehat.organization_id');
        $nilaiIdentifier = $awalanJalur . '-' . $konteks->noKunjungan . '-RAWAT-INAP';
        // Sudah ada di SATUSEHAT tapi id tak tersimpan → pulihkan. SR yang sudah dicabut tidak dipakai ulang.
        $idDicabutList = array_column((array) $konteks->satuSehat('rujukanRawatInapDicabut', []), 'id');
        foreach ((array) ($this->searchServiceRequest(['identifier' => $sistemIdentifier . '|' . $nilaiIdentifier])['entry'] ?? []) as $entriCari) {
            $resourceDitemukan = (array) ($entriCari['resource'] ?? []);
            $idDitemukan = (string) ($resourceDitemukan['id'] ?? '');
            if ($idDitemukan !== '' && ($resourceDitemukan['status'] ?? 'active') !== 'revoked' && !in_array($idDitemukan, $idDicabutList, true)) {
                $konteks->simpan(['rujukanRawatInapId' => $idDitemukan]);

                return 'rawat inap internal sudah ada di SATUSEHAT — id dipulihkan';
            }
        }

        $isiPermintaan ?? throw new \LogicException('Isi permintaan rawat inap wajib saat diperlukan.');
        $waktuKeputusanIso = $isiPermintaan['waktuKeputusan']->toIso8601String();
        $ihsDokterPenerima = (string) ($isiPermintaan['ihsDokterPenerima'] ?? '');
        $responsServiceRequest = $this->postServiceRequest([
            'identifier' => ['system' => $sistemIdentifier, 'value' => $nilaiIdentifier],
            'status' => 'active', 'intent' => 'original-order', 'priority' => 'routine',
            'category' => ['system' => 'http://snomed.info/sct', 'code' => '3457005', 'display' => 'Patient referral'],
            'code' => ['system' => 'http://snomed.info/sct', 'code' => '737481003', 'display' => 'Inpatient care management'],
            'codeText' => $isiPermintaan['uraian'],
            'subject' => "Patient/{$isiPermintaan['ihsPasien']}", 'encounter' => "Encounter/{$encounterId}",
            'occurrenceDateTime' => $waktuKeputusanIso, 'authoredOn' => $waktuKeputusanIso,
            'requester' => "Practitioner/{$isiPermintaan['ihsDokter']}", 'requesterDisplay' => $isiPermintaan['namaDokter'],
            // performer = dokter RI penerima (tautan transfer); tak ada → buildServiceRequest memakai requester.
            'performer' => $ihsDokterPenerima !== '' ? "Practitioner/{$ihsDokterPenerima}" : null,
            'performerDisplay' => $ihsDokterPenerima !== '' ? (string) ($isiPermintaan['namaDokterPenerima'] ?? '') : null,
        ]);
        $idBaru = (string) ($responsServiceRequest['id'] ?? '') ?: throw new \RuntimeException('Rencana rawat inap internal gagal: respons tanpa id.');
        $konteks->simpan(['rujukanRawatInapId' => $idBaru]);

        return 'rawat inap internal (MRS) terkirim';
    }

    /** ServiceRequest terkirim → status revoked (GET lalu PUT). Sudah revoked → tak dikirim lagi. */
    protected function cabutServiceRequest(string $idServiceRequest): void
    {
        $serviceRequestTersimpan = $this->getServiceRequest($idServiceRequest);
        if (($serviceRequestTersimpan['id'] ?? '') === '') {
            throw new \RuntimeException("ServiceRequest {$idServiceRequest} tidak ditemukan di SATUSEHAT.");
        }
        if (($serviceRequestTersimpan['status'] ?? '') === 'revoked') {
            return;
        }
        unset($serviceRequestTersimpan['meta']);
        $serviceRequestTersimpan['status'] = 'revoked';
        $this->makeRequest('put', "/ServiceRequest/{$idServiceRequest}", $serviceRequestTersimpan);
    }
}
