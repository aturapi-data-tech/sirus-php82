<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 6. Rencana → ServiceRequest (kontrol, 185389009 Follow-up visit)
// │ Jalur       : RI
// │ Arah data   : kontrol (SKDP): tglKontrol, drKontrol/drKontrolDesc, poliKontrolDesc, catatan, noSKDPBPJS ·
// │               entryDate (authoredOn)
// │ Menunjuk ke : Patient · Encounter · Practitioner (requester = DPJP, performer = dokter kontrol)
// │ Urutan kirim: sesudah Encounter
// │ Simpan key  : satusehat.rencanaTindakLanjutId (dibaca resume medis RI)
// │ Dipakai oleh: kartu umum (jalur RI)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-rencana-tindak-lanjut (2026-12-20), logika & payload
// │               sama. Playbook RI bab 24 (port RJ 23), disamakan dgn alur apikesehatan.com: category SNOMED 3457005
// │               Patient referral, code 185389009 Follow-up visit, occurrenceDateTime = tanggal kontrol, identifier
// │               `RI-{riHdrNo}-KONTROL`. OPSIONAL — tanpa tanggal kontrol = dilewati.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ServiceRequestTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use Carbon\Carbon;

/** Rencana kontrol kembali sesudah rawat inap: satu ServiceRequest dari SKDP. Sudah ada id → tidak dikirim lagi. */
class RencanaTindakLanjutRi extends LangkahKirim
{
    use ServiceRequestTrait;

    public function __construct(protected SumberDataRi $sumberDataRi) {}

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

        $dataKunjunganRi = $konteks->dataKunjungan;
        $kontrolRi = $dataKunjunganRi['kontrol'] ?? [];
        $tglKontrol = trim((string) ($kontrolRi['tglKontrol'] ?? ''));
        if ($tglKontrol === '') {
            return HasilKirim::dilewati('Belum ada tanggal kontrol (SKDP) — rencana tindak lanjut dilewati (opsional).');
        }
        try {
            // Tanggal + jam wajib (RuleNumber 10360): tanggal kontrol pukul 00:00 WIB; '!' = tanpa jam sekarang.
            $tglKontrolIso = Carbon::createFromFormat('!d/m/Y', $tglKontrol)->toIso8601String();
        } catch (\Throwable) {
            throw new \DomainException('Format tanggal kontrol tidak dikenali: ' . $tglKontrol . ' — betulkan tanggal kontrol (SKDP), format dd/mm/yyyy.');
        }

        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDpjp = $this->sumberDataRi->ihsDokter($dataKunjunganRi) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong — lengkapi di master dokter.');
        // Dokter kontrol tak punya IHS / tak diisi → DPJP rawat inap ini.
        $ihsDokterKontrol = $this->sumberDataRi->ihsDokter(['drId' => (string) ($kontrolRi['drKontrol'] ?? '')]) ?: $ihsDpjp;

        $uraianKontrol = trim('Kontrol kembali ' . $tglKontrol
            . (filled($kontrolRi['poliKontrolDesc'] ?? null) ? ' di ' . $kontrolRi['poliKontrolDesc'] : '')
            . (filled($kontrolRi['drKontrolDesc'] ?? null) ? ' — ' . $kontrolRi['drKontrolDesc'] : ''));
        $instruksiPasien = trim(implode('. ', array_filter([
            trim((string) ($kontrolRi['catatan'] ?? '')),
            filled($kontrolRi['noSKDPBPJS'] ?? null) ? 'No. SKDP ' . $kontrolRi['noSKDPBPJS'] : null,
        ])));
        $waktuMasukRiIso = $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)')->toIso8601String();

        $statusKirimRencanaTindakLanjut = $this->kirimSatuResourceBerSidik((string) $konteks->satuSehat('rencanaTindakLanjutId', ''), $konteks->satuSehat('rencanaTindakLanjutSidik'), [
            'identifier' => ['system' => 'http://sys-ids.kemkes.go.id/servicerequest/' . config('satusehat.organization_id'), 'value' => 'RI-' . $konteks->noKunjungan . '-KONTROL'],
            'status' => 'active', 'intent' => 'original-order', 'priority' => 'routine',
            'category' => ['system' => 'http://snomed.info/sct', 'code' => '3457005', 'display' => 'Patient referral'],
            'code' => ['system' => 'http://snomed.info/sct', 'code' => '185389009', 'display' => 'Follow-up visit'],
            'codeText' => $uraianKontrol,
            'subject' => "Patient/{$ihsPasien}", 'encounter' => "Encounter/{$encounterId}",
            'occurrenceDateTime' => $tglKontrolIso, 'authoredOn' => $waktuMasukRiIso,
            'requester' => "Practitioner/{$ihsDpjp}", 'requesterDisplay' => (string) ($dataKunjunganRi['drDesc'] ?? ''),
            'performer' => "Practitioner/{$ihsDokterKontrol}", 'performerDisplay' => (string) ($kontrolRi['drKontrolDesc'] ?? ''),
            'patientInstruction' => $instruksiPasien !== '' ? $instruksiPasien : $uraianKontrol,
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
        $kontrolRi = $konteks->dataKunjungan['kontrol'] ?? [];
        if (blank($kontrolRi['tglKontrol'] ?? null)) {
            return [];
        }

        return [
            ['label' => 'Kontrol', 'nilai' => (string) $kontrolRi['tglKontrol'], 'ket' => trim(($kontrolRi['poliKontrolDesc'] ?? '') . ' — ' . ($kontrolRi['drKontrolDesc'] ?? ''), ' —')],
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
