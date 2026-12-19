<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 6. Rencana → ServiceRequest (kontrol, 185389009 Follow-up visit) · ServiceRequest rawat inap internal
// │               (3457005 / 737481003 Inpatient care management) bila Tindak Lanjut = MRS
// │ Jalur       : UGD
// │ Arah data   : kontrol (SKDP): tglKontrol, drKontrol/drKontrolDesc, poliKontrolDesc, catatan, noSKDPBPJS · rjDate ·
// │               perencanaan.tindakLanjut (MRS) · pengkajianMedis.selesaiPemeriksaan → waktuPemeriksaan → rjDate (waktu MRS)
// │               · rstxn_ribiayaselamadugds (tautan transfer kasir ke RI → MRS walau Tindak Lanjut tak diisi MRS;
// │               dokter RI penerima = performer). Tak MRS & tak ada transfer lagi (Batal Transfer RI) → SR dicabut.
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
use App\Services\SatuSehat\Kirim\RawatInapInternalTrait;
use Carbon\Carbon;

/**
 * Rencana tindak lanjut UGD: ServiceRequest kontrol (SKDP) dan/atau ServiceRequest rawat inap internal (Tindak Lanjut
 * MRS). Masing-masing dikirim sekali; sudah ada id → bagian itu dilewati.
 */
class RencanaTindakLanjutUgd extends LangkahKirim
{
    use ServiceRequestTrait, RawatInapInternalTrait;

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
        return ['rencanaTindakLanjutId', 'rujukanRawatInapId', 'rujukanRawatInapDicabut'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $kontrolSudahTerkirim = !empty($konteks->satuSehat('rencanaTindakLanjutId'));

        $pesanTerkirimList = [];
        if (!$kontrolSudahTerkirim) {
            $pesanKontrol = $this->kirimKontrol($konteks, $encounterId);
            if ($pesanKontrol !== null) {
                $pesanTerkirimList[] = $pesanKontrol;
            }
        }
        $transferKeRi = $this->sumberDataUgd->transferKeRi($konteks->noKunjungan);
        $perluRawatInap = $this->tindakLanjutMrs($dataKunjunganUgd) || $transferKeRi !== null;
        $isiPermintaanRawatInap = $perluRawatInap && empty($konteks->satuSehat('rujukanRawatInapId'))
            ? $this->isiPermintaanRawatInapUgd($dataKunjunganUgd, $transferKeRi) : null;
        $pesanRawatInap = $this->selaraskanRawatInapInternal($konteks, $encounterId, 'UGD', $perluRawatInap, $isiPermintaanRawatInap);
        if ($pesanRawatInap !== null) {
            $pesanTerkirimList[] = $pesanRawatInap;
        }

        if ($pesanTerkirimList === []) {
            if ($kontrolSudahTerkirim || !empty($konteks->satuSehat('rujukanRawatInapId'))) {
                return HasilKirim::sudahTerkirim('Rencana tindak lanjut sudah pernah dikirim.');
            }

            return HasilKirim::dilewati('Belum ada tanggal kontrol (SKDP) dan bukan MRS / transfer RI — rencana tindak lanjut dilewati (opsional).');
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

    /** Isi SR rawat inap internal UGD. Ada tautan transfer kasir → dokter RI penerima jadi performer & No. RI ikut uraian. */
    private function isiPermintaanRawatInapUgd(array $dataKunjunganUgd, ?array $transferKeRi): array
    {
        $pengkajianMedis = $dataKunjunganUgd['perencanaan']['pengkajianMedis'] ?? [];
        $jamKeputusanMrs = trim((string) ($pengkajianMedis['selesaiPemeriksaan'] ?? '')) ?: trim((string) ($pengkajianMedis['waktuPemeriksaan'] ?? ''));
        $keteranganTindakLanjut = trim((string) ($dataKunjunganUgd['perencanaan']['tindakLanjut']['keteranganTindakLanjut'] ?? ''));

        return [
            'ihsPasien' => $this->sumberDataUgd->ihsPasien($dataKunjunganUgd) ?: throw new \DomainException('Patient IHS Number kosong.'),
            'ihsDokter' => $this->sumberDataUgd->ihsDokter($dataKunjunganUgd) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong — lengkapi di master dokter.'),
            'namaDokter' => (string) ($dataKunjunganUgd['drDesc'] ?? ''),
            'waktuKeputusan' => $jamKeputusanMrs !== ''
                ? $this->sumberDataUgd->tanggal($jamKeputusanMrs, 'Waktu pemeriksaan dokter UGD')
                : $this->sumberDataUgd->tanggal((string) ($dataKunjunganUgd['rjDate'] ?? ''), 'Tanggal masuk UGD (rj_date)'),
            'uraian' => 'Permintaan rawat inap dari IGD' . ($transferKeRi !== null ? ' — RI #' . $transferKeRi['noRawatInap'] : '')
                . ($keteranganTindakLanjut !== '' ? ' — ' . $keteranganTindakLanjut : ''),
            'ihsDokterPenerima' => $transferKeRi !== null ? $this->sumberDataUgd->ihsDokter(['drId' => $transferKeRi['drIdPenerima']]) : '',
            'namaDokterPenerima' => $transferKeRi['namaDokterPenerima'] ?? '',
        ];
    }

    private function tindakLanjutMrs(array $dataKunjunganUgd): bool
    {
        return trim((string) ($dataKunjunganUgd['perencanaan']['tindakLanjut']['tindakLanjut'] ?? '')) === 'MRS';
    }

    /** Rawat inap diperlukan: Tindak Lanjut MRS ATAU tautan transfer kasir ke RI (RI tidak Batal). */
    private function perluRawatInap(KonteksKirim $konteks): bool
    {
        return $this->tindakLanjutMrs($konteks->dataKunjungan) || $this->sumberDataUgd->transferKeRi($konteks->noKunjungan) !== null;
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada tanggal kontrol (SKDP), Tindak Lanjut bukan MRS, dan tidak ada transfer ke RI (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $kontrolUgd = $konteks->dataKunjungan['kontrol'] ?? [];
        $pratinjauRencanaTindakLanjutList = [];
        if (!blank($kontrolUgd['tglKontrol'] ?? null)) {
            $pratinjauRencanaTindakLanjutList[] = ['label' => 'Kontrol', 'nilai' => (string) $kontrolUgd['tglKontrol'], 'ket' => trim(($kontrolUgd['poliKontrolDesc'] ?? '') . ' — ' . ($kontrolUgd['drKontrolDesc'] ?? ''), ' —')];
            $pratinjauRencanaTindakLanjutList[] = ['label' => 'Kode', 'nilai' => 'SNOMED 185389009 Follow-up visit', 'ket' => 'category 3457005 Patient referral'];
        }
        $transferKeRi = $this->sumberDataUgd->transferKeRi($konteks->noKunjungan);
        $rawatInapSudahTerkirim = !empty($konteks->satuSehat('rujukanRawatInapId'));
        if ($this->tindakLanjutMrs($konteks->dataKunjungan) || $transferKeRi !== null) {
            $pratinjauRencanaTindakLanjutList[] = ['label' => 'Rawat inap internal', 'nilai' => 'SNOMED 737481003 Inpatient care management',
                'ket' => ($transferKeRi !== null ? 'transfer ke RI #' . $transferKeRi['noRawatInap'] : 'Tindak Lanjut MRS') . ($rawatInapSudahTerkirim ? ' (terkirim)' : '')];
        } elseif ($rawatInapSudahTerkirim) {
            $pratinjauRencanaTindakLanjutList[] = ['label' => 'Rawat inap internal', 'nilai' => 'akan dicabut (revoked)', 'ket' => 'Tindak Lanjut bukan MRS & tidak ada transfer ke RI'];
        }

        return $pratinjauRencanaTindakLanjutList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $kontrolSudahTerkirim = !empty($konteks->satuSehat('rencanaTindakLanjutId'));
        $rawatInapSudahTerkirim = !empty($konteks->satuSehat('rujukanRawatInapId'));
        $perluRawatInap = $this->perluRawatInap($konteks);
        $kontrolPerluDikirim = !blank($dataKunjunganUgd['kontrol']['tglKontrol'] ?? null) && !$kontrolSudahTerkirim;
        $rawatInapPerluDikirim = $perluRawatInap && !$rawatInapSudahTerkirim;
        $rawatInapPerluDicabut = !$perluRawatInap && $rawatInapSudahTerkirim;
        $jumlahDicabut = count((array) $konteks->satuSehat('rujukanRawatInapDicabut', []));
        $terkirim = ($kontrolSudahTerkirim || $rawatInapSudahTerkirim || $jumlahDicabut > 0)
            && !$kontrolPerluDikirim && !$rawatInapPerluDikirim && !$rawatInapPerluDicabut;

        $catatanList = [];
        if ($kontrolSudahTerkirim) {
            $catatanList[] = KeadaanKartu::catatan('Kontrol terkirim', 'sukses');
        }
        if ($rawatInapSudahTerkirim && !$rawatInapPerluDicabut) {
            $catatanList[] = KeadaanKartu::catatan('Rawat inap internal terkirim', 'sukses');
        }
        if ($rawatInapPerluDicabut) {
            $catatanList[] = KeadaanKartu::catatan('Perlu dicabut: rawat inap internal (Tindak Lanjut bukan MRS / transfer RI dibatalkan).', 'peringatan');
        }
        if (($kontrolSudahTerkirim || $rawatInapSudahTerkirim) && ($kontrolPerluDikirim || $rawatInapPerluDikirim)) {
            $catatanList[] = KeadaanKartu::catatan('Belum dikirim: ' . ($kontrolPerluDikirim ? 'kontrol' : 'rawat inap internal') . '.', 'peringatan');
        }
        if ($jumlahDicabut > 0) {
            $catatanList[] = KeadaanKartu::catatan("{$jumlahDicabut} rawat inap internal dicabut", 'biasa');
        }

        return new KeadaanKartu(
            terkirim: $terkirim,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $terkirim ? 'Terkirim' : 'Kirim',
            catatanList: $catatanList,
        );
    }
}
