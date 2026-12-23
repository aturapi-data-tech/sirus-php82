<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 6. Rencana → ServiceRequest (kontrol, 185389009 Follow-up visit)
// │ Jalur       : RJ
// │ Arah data   : kontrol (SKDP): tglKontrol, drKontrol/drKontrolDesc, poliKontrolDesc, catatan, noSKDPBPJS
// │ Menunjuk ke : Patient · Encounter · Practitioner (requester = DPJP, performer = dokter kontrol)
// │ Urutan kirim: sesudah prognosis
// │ Simpan key  : satusehat.rencanaTindakLanjutId
// │ Dipakai oleh: kartu umum
// │ Catatan     : Playbook RJ bab 23, disamakan dgn alur apikesehatan.com: category SNOMED 3457005 Patient
// │               referral, code 185389009 Follow-up visit (diverifikasi tx.fhir.org), occurrenceDateTime =
// │               tanggal kontrol, identifier `RJ-{rjNo}-KONTROL`. OPSIONAL — tanpa tanggal kontrol = dilewati.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ServiceRequestTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use Carbon\Carbon;

/** Rencana kontrol kembali RJ: satu ServiceRequest dari SKDP. Sudah ada id → tidak dikirim lagi. */
class RencanaTindakLanjutRj extends LangkahKirim
{
    use ServiceRequestTrait;

    public function __construct(private SumberDataRj $sumberDataRj) {}

    public function nama(): string
    {
        return 'rencana-tindak-lanjut';
    }

    public function judul(): string
    {
        return 'Rencana Tindak Lanjut';
    }

    public function keterangan(): string
    {
        return 'Kontrol kembali (ServiceRequest), dari SKDP — opsional.';
    }

    /** Ber-sidik (kirimSatuResourceBerSidik): isi EMR berubah sesudah terkirim → kartu kuning "Kirim Update" → PUT. */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['rencanaTindakLanjutId', 'rencanaTindakLanjutSidik'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();

        $dataKunjunganRj = $konteks->dataKunjungan;
        $kontrol = $dataKunjunganRj['kontrol'] ?? [];
        $tglKontrol = trim((string) ($kontrol['tglKontrol'] ?? ''));
        if ($tglKontrol === '') {
            return HasilKirim::dilewati('Belum ada tanggal kontrol (SKDP) — rencana tindak lanjut dilewati (opsional).');
        }
        try {
            // Tanggal + jam wajib (RuleNumber 10360): tanggal kontrol pukul 00:00 WIB; '!' = tanpa jam sekarang.
            $tglKontrolIso = Carbon::createFromFormat('!d/m/Y', $tglKontrol)->toIso8601String();
        } catch (\Throwable) {
            throw new \DomainException('Format tanggal kontrol tidak dikenali: ' . $tglKontrol);
        }

        $ihsPasien = $this->sumberDataRj->ihsPasien($dataKunjunganRj) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDokter = $this->sumberDataRj->ihsDokter($dataKunjunganRj) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong — lengkapi di master dokter.');
        // Dokter kontrol tak punya IHS / tak diisi → DPJP kunjungan ini.
        $ihsDokterKontrol = $this->sumberDataRj->ihsDokter(['drId' => (string) ($kontrol['drKontrol'] ?? '')]) ?: $ihsDokter;

        $uraian = trim('Kontrol kembali ' . $tglKontrol
            . (filled($kontrol['poliKontrolDesc'] ?? null) ? ' di ' . $kontrol['poliKontrolDesc'] : '')
            . (filled($kontrol['drKontrolDesc'] ?? null) ? ' — ' . $kontrol['drKontrolDesc'] : ''));
        $instruksi = trim(implode('. ', array_filter([
            trim((string) ($kontrol['catatan'] ?? '')),
            filled($kontrol['noSKDPBPJS'] ?? null) ? 'No. SKDP ' . $kontrol['noSKDPBPJS'] : null,
        ])));
        $waktuKunjungan = $this->sumberDataRj->tanggal((string) ($dataKunjunganRj['rjDate'] ?? ''), 'Tanggal kunjungan')->toIso8601String();

        $statusKirimRencanaTindakLanjut = $this->kirimSatuResourceBerSidik((string) $konteks->satuSehat('rencanaTindakLanjutId', ''), $konteks->satuSehat('rencanaTindakLanjutSidik'), [
            'identifier' => ['system' => 'http://sys-ids.kemkes.go.id/servicerequest/' . config('satusehat.organization_id'), 'value' => 'RJ-' . $konteks->noKunjungan . '-KONTROL'],
            'status' => 'active', 'intent' => 'original-order', 'priority' => 'routine',
            'category' => ['system' => 'http://snomed.info/sct', 'code' => '3457005', 'display' => 'Patient referral'],
            'code' => ['system' => 'http://snomed.info/sct', 'code' => '185389009', 'display' => 'Follow-up visit'],
            'codeText' => $uraian,
            'subject' => "Patient/{$ihsPasien}", 'encounter' => "Encounter/{$encounterId}",
            'occurrenceDateTime' => $tglKontrolIso, 'authoredOn' => $waktuKunjungan,
            'requester' => "Practitioner/{$ihsDokter}", 'requesterDisplay' => (string) ($dataKunjunganRj['drDesc'] ?? ''),
            'performer' => "Practitioner/{$ihsDokterKontrol}", 'performerDisplay' => (string) ($kontrol['drKontrolDesc'] ?? ''),
            'patientInstruction' => $instruksi !== '' ? $instruksi : $uraian,
        ],
            fn(array $payloadRencanaTindakLanjut) => $this->postServiceRequest($payloadRencanaTindakLanjut),
            fn(string $idRencanaTindakLanjut, string $sidikRencanaTindakLanjut) => $konteks->simpan(['rencanaTindakLanjutId' => $idRencanaTindakLanjut, 'rencanaTindakLanjutSidik' => $sidikRencanaTindakLanjut]));

        return $this->hasilKirimSatuResource($statusKirimRencanaTindakLanjut, 'Rencana tindak lanjut');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada tanggal kontrol (SKDP) di EMR (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $kontrol = $konteks->dataKunjungan['kontrol'] ?? [];
        if (blank($kontrol['tglKontrol'] ?? null)) {
            return [];
        }

        return [
            ['label' => 'Kontrol', 'nilai' => (string) $kontrol['tglKontrol'], 'ket' => trim(($kontrol['poliKontrolDesc'] ?? '') . ' — ' . ($kontrol['drKontrolDesc'] ?? ''), ' —')],
            ['label' => 'Kode', 'nilai' => 'SNOMED 185389009 Follow-up visit', 'ket' => 'category 3457005 Patient referral'],
        ];
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $terkirim = !empty($konteks->satuSehat('rencanaTindakLanjutId'));

        return new KeadaanKartu(
            terkirim: $terkirim,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $terkirim ? 'Terkirim' : 'Kirim',
            catatanList: $terkirim ? [KeadaanKartu::catatan('1/1 terkirim', 'sukses')] : [],
        );
    }
}
