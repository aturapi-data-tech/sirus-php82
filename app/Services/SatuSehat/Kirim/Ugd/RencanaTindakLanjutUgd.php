<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 6. Rencana → ServiceRequest (kontrol, 185389009 Follow-up visit) · ServiceRequest rawat inap internal
// │               (3457005 / 737481003 Inpatient care management) bila Tindak Lanjut = MRS
// │ Jalur       : UGD
// │ Arah data   : kontrol (SKDP): tglKontrol, drKontrol/drKontrolDesc, poliKontrolDesc, catatan, noSKDPBPJS · rjDate ·
// │               perencanaan.tindakLanjut (MRS) · pengkajianMedis.selesaiPemeriksaan → waktuPemeriksaan → rjDate (waktu MRS)
// │ Menunjuk ke : Patient · Encounter · Practitioner (requester = dokter UGD, performer = dokter kontrol)
// │ Urutan kirim: sesudah telaah-resep
// │ Simpan key  : satusehat.rencanaTindakLanjutId · satusehat.rujukanRawatInapId (MRS, DIPAKAI ULANG Encounter RI —
// │               RujukanRawatInapTrait membaca key & identifier yang sama, jadi tak POST dobel)
// │ Dipakai oleh: kartu umum (jalur UGD)
// │ Catatan     : dipindah dari kartu Volt ugd/satu-sehat/⚡kirim-rencana-tindak-lanjut (2026-12-20). Playbook IGD
// │               bab 23 (port RJ), disamakan dgn alur apikesehatan.com: category SNOMED 3457005 Patient referral,
// │               code 185389009 Follow-up visit, occurrenceDateTime = tanggal kontrol, identifier
// │               `UGD-{rjNo}-KONTROL`. MRS (Playbook IGD bab 24 "rawat inap internal", 2026-12-20): identifier
// │               `UGD-{rjNo}-RAWAT-INAP`, dicari lewat identifier dulu sebelum POST. OPSIONAL — tanpa tanggal
// │               kontrol & bukan MRS = dilewati.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ServiceRequestTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use Carbon\Carbon;

/**
 * Rencana tindak lanjut UGD: ServiceRequest kontrol (SKDP) dan/atau ServiceRequest rawat inap internal (Tindak Lanjut
 * MRS). Masing-masing dikirim sekali; sudah ada id → bagian itu dilewati.
 */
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
        return 'Kontrol kembali (SKDP) & rawat inap internal (Tindak Lanjut MRS) sebagai ServiceRequest — opsional.';
    }

    public function keyMilik(): array
    {
        return ['rencanaTindakLanjutId', 'rujukanRawatInapId'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $kontrolSudahTerkirim = !empty($konteks->satuSehat('rencanaTindakLanjutId'));
        $rawatInapSudahTerkirim = !empty($konteks->satuSehat('rujukanRawatInapId'));
        $tindakLanjutMrs = $this->tindakLanjutMrs($konteks->dataKunjungan);
        if ($kontrolSudahTerkirim && (!$tindakLanjutMrs || $rawatInapSudahTerkirim)) {
            return HasilKirim::sudahTerkirim('Rencana tindak lanjut sudah pernah dikirim.');
        }
        if ($rawatInapSudahTerkirim && !$kontrolSudahTerkirim && blank($konteks->dataKunjungan['kontrol']['tglKontrol'] ?? null)) {
            return HasilKirim::sudahTerkirim('Rencana rawat inap internal sudah pernah dikirim.');
        }

        $pesanTerkirimList = [];
        if (!$kontrolSudahTerkirim) {
            $pesanKontrol = $this->kirimKontrol($konteks, $encounterId);
            if ($pesanKontrol !== null) {
                $pesanTerkirimList[] = $pesanKontrol;
            }
        }
        if ($tindakLanjutMrs && !$rawatInapSudahTerkirim) {
            $pesanTerkirimList[] = $this->kirimRawatInapInternal($konteks, $encounterId);
        }

        if ($pesanTerkirimList === []) {
            return HasilKirim::dilewati('Belum ada tanggal kontrol (SKDP) dan Tindak Lanjut bukan MRS — rencana tindak lanjut dilewati (opsional).');
        }

        return HasilKirim::sukses('Rencana tindak lanjut: ' . implode(', ', $pesanTerkirimList) . '.');
    }

    /** ServiceRequest kontrol kembali dari SKDP. null = tanggal kontrol kosong (tidak ada yang dikirim). */
    private function kirimKontrol(KonteksKirim $konteks, string $encounterId): ?string
    {
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $kontrolUgd = $dataKunjunganUgd['kontrol'] ?? [];
        $tglKontrol = trim((string) ($kontrolUgd['tglKontrol'] ?? ''));
        if ($tglKontrol === '') {
            return null;
        }
        try {
            $tglKontrolIso = Carbon::createFromFormat('d/m/Y', $tglKontrol)->format('Y-m-d');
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

        $responsServiceRequestRtl = $this->postServiceRequest([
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
        ]);
        $rencanaTindakLanjutId = (string) ($responsServiceRequestRtl['id'] ?? '')
            ?: throw new \RuntimeException('Rencana tindak lanjut gagal: respons tanpa id.');

        $konteks->simpan(['rencanaTindakLanjutId' => $rencanaTindakLanjutId]);

        return 'kontrol terkirim';

    }

    /**
     * Tindak Lanjut MRS → ServiceRequest rawat inap internal di Encounter UGD (Playbook IGD bab 24). Bentuk & identifier
     * sama dengan RujukanRawatInapTrait (sisi RI), id disimpan di key yang sama → Encounter RI memakai ulang lewat basedOn.
     */
    private function kirimRawatInapInternal(KonteksKirim $konteks, string $encounterId): string
    {
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $sistemIdentifier = 'http://sys-ids.kemkes.go.id/servicerequest/' . config('satusehat.organization_id');
        $nilaiIdentifier = 'UGD-' . $konteks->noKunjungan . '-RAWAT-INAP';

        // Sudah dibuat sebelumnya tapi id tak tersimpan (mis. kiriman RI lama gagal di tengah) → pulihkan, jangan POST dobel.
        $hasilCari = $this->searchServiceRequest(['identifier' => $sistemIdentifier . '|' . $nilaiIdentifier]);
        $idTerpulihkan = (string) ($hasilCari['entry'][0]['resource']['id'] ?? '');
        if ($idTerpulihkan !== '') {
            $konteks->simpan(['rujukanRawatInapId' => $idTerpulihkan]);

            return 'rawat inap internal (MRS) sudah ada di SATUSEHAT — id dipulihkan';
        }

        $ihsPasien = $this->sumberDataUgd->ihsPasien($dataKunjunganUgd) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDokterUgd = $this->sumberDataUgd->ihsDokter($dataKunjunganUgd) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong — lengkapi di master dokter.');
        $pengkajianMedis = $dataKunjunganUgd['perencanaan']['pengkajianMedis'] ?? [];
        $jamKeputusanMrs = trim((string) ($pengkajianMedis['selesaiPemeriksaan'] ?? '')) ?: trim((string) ($pengkajianMedis['waktuPemeriksaan'] ?? ''));
        $waktuKeputusanMrsIso = ($jamKeputusanMrs !== ''
            ? $this->sumberDataUgd->tanggal($jamKeputusanMrs, 'Waktu pemeriksaan dokter UGD')
            : $this->sumberDataUgd->tanggal((string) ($dataKunjunganUgd['rjDate'] ?? ''), 'Tanggal masuk UGD (rj_date)'))->toIso8601String();
        $keteranganTindakLanjut = trim((string) ($dataKunjunganUgd['perencanaan']['tindakLanjut']['keteranganTindakLanjut'] ?? ''));

        $responsServiceRequestRawatInap = $this->postServiceRequest([
            'identifier' => ['system' => $sistemIdentifier, 'value' => $nilaiIdentifier],
            'status' => 'active', 'intent' => 'original-order', 'priority' => 'routine',
            'category' => ['system' => 'http://snomed.info/sct', 'code' => '3457005', 'display' => 'Patient referral'],
            'code' => ['system' => 'http://snomed.info/sct', 'code' => '737481003', 'display' => 'Inpatient care management'],
            'codeText' => 'Permintaan rawat inap dari IGD' . ($keteranganTindakLanjut !== '' ? ' — ' . $keteranganTindakLanjut : ''),
            'subject' => "Patient/{$ihsPasien}", 'encounter' => "Encounter/{$encounterId}",
            'occurrenceDateTime' => $waktuKeputusanMrsIso, 'authoredOn' => $waktuKeputusanMrsIso,
            'requester' => "Practitioner/{$ihsDokterUgd}", 'requesterDisplay' => (string) ($dataKunjunganUgd['drDesc'] ?? ''),
        ]);
        $rujukanRawatInapId = (string) ($responsServiceRequestRawatInap['id'] ?? '')
            ?: throw new \RuntimeException('Rencana rawat inap internal gagal: respons tanpa id.');
        $konteks->simpan(['rujukanRawatInapId' => $rujukanRawatInapId]);

        return 'rawat inap internal (MRS) terkirim';
    }

    private function tindakLanjutMrs(array $dataKunjunganUgd): bool
    {
        return trim((string) ($dataKunjunganUgd['perencanaan']['tindakLanjut']['tindakLanjut'] ?? '')) === 'MRS';
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada tanggal kontrol (SKDP) dan Tindak Lanjut bukan MRS (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $kontrolUgd = $konteks->dataKunjungan['kontrol'] ?? [];
        $pratinjauRencanaTindakLanjutList = [];
        if (!blank($kontrolUgd['tglKontrol'] ?? null)) {
            $pratinjauRencanaTindakLanjutList[] = ['label' => 'Kontrol', 'nilai' => (string) $kontrolUgd['tglKontrol'], 'ket' => trim(($kontrolUgd['poliKontrolDesc'] ?? '') . ' — ' . ($kontrolUgd['drKontrolDesc'] ?? ''), ' —')];
            $pratinjauRencanaTindakLanjutList[] = ['label' => 'Kode', 'nilai' => 'SNOMED 185389009 Follow-up visit', 'ket' => 'category 3457005 Patient referral'];
        }
        if ($this->tindakLanjutMrs($konteks->dataKunjungan)) {
            $pratinjauRencanaTindakLanjutList[] = ['label' => 'Rawat inap internal (MRS)', 'nilai' => 'SNOMED 737481003 Inpatient care management',
                'ket' => 'category 3457005 Patient referral' . (!empty($konteks->satuSehat('rujukanRawatInapId')) ? ' (terkirim)' : '')];
        }

        return $pratinjauRencanaTindakLanjutList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $kontrolSudahTerkirim = !empty($konteks->satuSehat('rencanaTindakLanjutId'));
        $rawatInapSudahTerkirim = !empty($konteks->satuSehat('rujukanRawatInapId'));
        $kontrolPerluDikirim = !blank($dataKunjunganUgd['kontrol']['tglKontrol'] ?? null) && !$kontrolSudahTerkirim;
        $rawatInapPerluDikirim = $this->tindakLanjutMrs($dataKunjunganUgd) && !$rawatInapSudahTerkirim;
        $terkirim = ($kontrolSudahTerkirim || $rawatInapSudahTerkirim) && !$kontrolPerluDikirim && !$rawatInapPerluDikirim;

        $catatanList = [];
        if ($kontrolSudahTerkirim) {
            $catatanList[] = KeadaanKartu::catatan('Kontrol terkirim', 'sukses');
        }
        if ($rawatInapSudahTerkirim) {
            $catatanList[] = KeadaanKartu::catatan('Rawat inap internal (MRS) terkirim', 'sukses');
        }
        if (($kontrolSudahTerkirim || $rawatInapSudahTerkirim) && ($kontrolPerluDikirim || $rawatInapPerluDikirim)) {
            $catatanList[] = KeadaanKartu::catatan('Belum dikirim: ' . ($kontrolPerluDikirim ? 'kontrol' : 'rawat inap internal (MRS)') . '.', 'peringatan');
        }

        return new KeadaanKartu(
            terkirim: $terkirim,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $terkirim ? 'Terkirim' : 'Kirim',
            catatanList: $catatanList,
        );
    }
}
