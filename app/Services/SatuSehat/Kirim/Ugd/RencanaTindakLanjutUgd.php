<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 6. Rencana → ServiceRequest (kontrol, 185389009 Follow-up visit)
// │ Jalur       : UGD
// │ Arah data   : kontrol (SKDP): tglKontrol, drKontrol/drKontrolDesc, poliKontrolDesc, catatan, noSKDPBPJS · rjDate
// │ Menunjuk ke : Patient · Encounter · Practitioner (requester = dokter UGD, performer = dokter kontrol)
// │ Urutan kirim: sesudah telaah-resep
// │ Simpan key  : satusehat.rencanaTindakLanjutId
// │ Dipakai oleh: kartu umum (jalur UGD)
// │ Catatan     : dipindah dari kartu Volt ugd/satu-sehat/⚡kirim-rencana-tindak-lanjut (2026-12-20). Playbook IGD
// │               bab 23 (port RJ), disamakan dgn alur apikesehatan.com: category SNOMED 3457005 Patient referral,
// │               code 185389009 Follow-up visit, occurrenceDateTime = tanggal kontrol, identifier
// │               `UGD-{rjNo}-KONTROL`. OPSIONAL — tanpa tanggal kontrol = dilewati.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ServiceRequestTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use Carbon\Carbon;

/** Rencana kontrol kembali UGD: satu ServiceRequest dari SKDP. Sudah ada id → tidak dikirim lagi. */
class RencanaTindakLanjutUgd extends LangkahKirim
{
    use ServiceRequestTrait;

    public function __construct(private SumberDataUgd $sumberDataUgd) {}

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

        $dataKunjunganUgd = $konteks->dataKunjungan;
        $kontrolUgd = $dataKunjunganUgd['kontrol'] ?? [];
        $tglKontrol = trim((string) ($kontrolUgd['tglKontrol'] ?? ''));
        if ($tglKontrol === '') {
            return HasilKirim::dilewati('Belum ada tanggal kontrol (SKDP) — rencana tindak lanjut dilewati (opsional).');
        }
        try {
            // Tanggal + jam wajib (RuleNumber 10360): tanggal kontrol pukul 00:00 WIB; '!' = tanpa jam sekarang.
            $tglKontrolIso = Carbon::createFromFormat('!d/m/Y', $tglKontrol)->toIso8601String();
        } catch (\Throwable) {
            throw new \DomainException('Format tanggal kontrol tidak dikenali: ' . $tglKontrol);
        }

        $ihsPasien = $this->sumberDataUgd->ihsPasien($dataKunjunganUgd) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDokterUgd = $this->sumberDataUgd->ihsDokter($dataKunjunganUgd) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong — lengkapi di master dokter.');
        // Dokter kontrol tak punya IHS / tak diisi → dokter UGD kunjungan ini.
        $ihsDokterKontrol = $this->sumberDataUgd->ihsDokter(['drId' => (string) ($kontrolUgd['drKontrol'] ?? '')]) ?: $ihsDokterUgd;

        $uraianKontrol = trim('Kontrol kembali ' . $tglKontrol
            . (filled($kontrolUgd['poliKontrolDesc'] ?? null) ? ' di ' . $kontrolUgd['poliKontrolDesc'] : '')
            . (filled($kontrolUgd['drKontrolDesc'] ?? null) ? ' — ' . $kontrolUgd['drKontrolDesc'] : ''));
        $instruksiPasien = trim(implode('. ', array_filter([
            trim((string) ($kontrolUgd['catatan'] ?? '')),
            filled($kontrolUgd['noSKDPBPJS'] ?? null) ? 'No. SKDP ' . $kontrolUgd['noSKDPBPJS'] : null,
        ])));
        $waktuMasukUgdIso = $this->sumberDataUgd->tanggal((string) ($dataKunjunganUgd['rjDate'] ?? ''), 'Tanggal masuk UGD (rj_date)')->toIso8601String();

        $statusKirimRencanaTindakLanjut = $this->kirimSatuResourceBerSidik((string) $konteks->satuSehat('rencanaTindakLanjutId', ''), $konteks->satuSehat('rencanaTindakLanjutSidik'), [
            'identifier' => ['system' => 'http://sys-ids.kemkes.go.id/servicerequest/' . config('satusehat.organization_id'), 'value' => 'UGD-' . $konteks->noKunjungan . '-KONTROL'],
            'status' => 'active', 'intent' => 'original-order', 'priority' => 'routine',
            'category' => ['system' => 'http://snomed.info/sct', 'code' => '3457005', 'display' => 'Patient referral'],
            'code' => ['system' => 'http://snomed.info/sct', 'code' => '185389009', 'display' => 'Follow-up visit'],
            'codeText' => $uraianKontrol,
            'subject' => "Patient/{$ihsPasien}", 'encounter' => "Encounter/{$encounterId}",
            'occurrenceDateTime' => $tglKontrolIso, 'authoredOn' => $waktuMasukUgdIso,
            'requester' => "Practitioner/{$ihsDokterUgd}", 'requesterDisplay' => (string) ($dataKunjunganUgd['drDesc'] ?? ''),
            'performer' => "Practitioner/{$ihsDokterKontrol}", 'performerDisplay' => (string) ($kontrolUgd['drKontrolDesc'] ?? ''),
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
        $kontrolUgd = $konteks->dataKunjungan['kontrol'] ?? [];
        if (blank($kontrolUgd['tglKontrol'] ?? null)) {
            return [];
        }

        return [
            ['label' => 'Kontrol', 'nilai' => (string) $kontrolUgd['tglKontrol'], 'ket' => trim(($kontrolUgd['poliKontrolDesc'] ?? '') . ' — ' . ($kontrolUgd['drKontrolDesc'] ?? ''), ' —')],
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
