<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 6. Rencana → ServiceRequest (kontrol, 185389009 Follow-up visit) · ServiceRequest rawat inap internal
// │               (3457005 / 737481003) bila Tindak Lanjut = MRS · pencabutan SR rujukan IGD bila transfer ke UGD dibatalkan
// │ Jalur       : RJ
// │ Arah data   : kontrol (SKDP): tglKontrol, drKontrol/drKontrolDesc, poliKontrolDesc, catatan, noSKDPBPJS ·
// │               perencanaan.tindakLanjut (MRS) · rstxn_ugdbiayaselamadirjs (tautan transfer ke UGD masih ada?)
// │ Menunjuk ke : Patient · Encounter · Practitioner (requester = DPJP, performer = dokter kontrol)
// │ Urutan kirim: sesudah prognosis
// │ Simpan key  : satusehat.rencanaTindakLanjutId · rujukanRawatInapId · rujukanRawatInapDicabut · rujukanIgdId
// │               (ditulis RujukanIgdTrait sisi UGD; di sini hanya DICABUT) · rujukanIgdDicabut
// │ Dipakai oleh: kartu umum
// │ Catatan     : Playbook RJ bab 23, disamakan dgn alur apikesehatan.com: category SNOMED 3457005 Patient
// │               referral, code 185389009 Follow-up visit (diverifikasi tx.fhir.org), occurrenceDateTime =
// │               tanggal kontrol, identifier `RJ-{rjNo}-KONTROL`. MRS (bab 24, 2026-12-20): RawatInapInternalTrait,
// │               identifier `RJ-{rjNo}-RAWAT-INAP` (SPRI tetap langkah permintaan-rawat-inap). Batal Transfer UGD →
// │               SR rujukan IGD (3457005/306104004) dicabut (revoked). OPSIONAL — tak ada yang berlaku = dilewati.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ServiceRequestTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\RawatInapInternalTrait;
use Carbon\Carbon;

/**
 * Rencana tindak lanjut RJ: ServiceRequest kontrol (SKDP), rawat inap internal (Tindak Lanjut MRS), dan pencabutan
 * rujukan IGD bila transfer kasir ke UGD dibatalkan. Masing-masing dikirim sekali.
 */
class RencanaTindakLanjutRj extends LangkahKirim
{
    use ServiceRequestTrait, RawatInapInternalTrait;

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
        return 'Kontrol kembali (SKDP) & rawat inap internal (Tindak Lanjut MRS) sebagai ServiceRequest — opsional.';
    }

    public function keyMilik(): array
    {
        return ['rencanaTindakLanjutId', 'rujukanRawatInapId', 'rujukanRawatInapDicabut', 'rujukanIgdId', 'rujukanIgdDicabut'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $dataKunjunganRj = $konteks->dataKunjungan;
        $kontrolSudahTerkirim = !empty($konteks->satuSehat('rencanaTindakLanjutId'));

        $pesanTerkirimList = [];
        if (!$kontrolSudahTerkirim) {
            $pesanKontrol = $this->kirimKontrol($konteks, $encounterId);
            if ($pesanKontrol !== null) {
                $pesanTerkirimList[] = $pesanKontrol;
            }
        }
        $perluRawatInap = $this->tindakLanjutMrs($dataKunjunganRj);
        $isiPermintaanRawatInap = $perluRawatInap && empty($konteks->satuSehat('rujukanRawatInapId'))
            ? $this->isiPermintaanRawatInapRj($dataKunjunganRj) : null;
        $pesanRawatInap = $this->selaraskanRawatInapInternal($konteks, $encounterId, 'RJ', $perluRawatInap, $isiPermintaanRawatInap);
        if ($pesanRawatInap !== null) {
            $pesanTerkirimList[] = $pesanRawatInap;
        }
        if ($this->rujukanIgdPerluDicabut($konteks)) {
            $rujukanIgdId = (string) $konteks->satuSehat('rujukanIgdId');
            $this->cabutServiceRequest($rujukanIgdId);
            $rujukanIgdDicabut = (array) $konteks->satuSehat('rujukanIgdDicabut', []);
            $rujukanIgdDicabut[] = ['id' => $rujukanIgdId, 'waktuCabut' => now()->format('d/m/Y H:i:s')];
            $konteks->simpan(['rujukanIgdId' => '', 'rujukanIgdDicabut' => $rujukanIgdDicabut]);
            $pesanTerkirimList[] = 'rujukan ke IGD dicabut (transfer ke UGD dibatalkan)';
        }

        if ($pesanTerkirimList === []) {
            if ($kontrolSudahTerkirim || !empty($konteks->satuSehat('rujukanRawatInapId'))) {
                return HasilKirim::sudahTerkirim('Rencana tindak lanjut sudah pernah dikirim.');
            }

            return HasilKirim::dilewati('Belum ada tanggal kontrol (SKDP) dan Tindak Lanjut bukan MRS — rencana tindak lanjut dilewati (opsional).');
        }

        return HasilKirim::sukses('Rencana tindak lanjut: ' . implode(', ', $pesanTerkirimList) . '.');
    }

    /** ServiceRequest kontrol kembali dari SKDP. null = tanggal kontrol kosong (tidak ada yang dikirim). */
    private function kirimKontrol(KonteksKirim $konteks, string $encounterId): ?string
    {
        $dataKunjunganRj = $konteks->dataKunjungan;
        $kontrol = $dataKunjunganRj['kontrol'] ?? [];
        $tglKontrol = trim((string) ($kontrol['tglKontrol'] ?? ''));
        if ($tglKontrol === '') {
            return null;
        }
        try {
            $tglKontrolIso = Carbon::createFromFormat('d/m/Y', $tglKontrol)->format('Y-m-d');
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

        $responsServiceRequestRtl = $this->postServiceRequest([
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
        ]);
        $rencanaTindakLanjutId = (string) ($responsServiceRequestRtl['id'] ?? '')
            ?: throw new \RuntimeException('Rencana tindak lanjut gagal: respons tanpa id.');

        $konteks->simpan(['rencanaTindakLanjutId' => $rencanaTindakLanjutId]);

        return 'kontrol terkirim';

    }

    /** Isi SR rawat inap internal RJ. Waktu = jam pasien keluar poli (task 5) → masuk poli (task 4) → rj_date. */
    private function isiPermintaanRawatInapRj(array $dataKunjunganRj): array
    {
        $taskIdPelayanan = $dataKunjunganRj['taskIdPelayanan'] ?? [];
        $jamKeputusanMrs = trim((string) ($taskIdPelayanan['taskId5'] ?? '')) ?: trim((string) ($taskIdPelayanan['taskId4'] ?? ''));
        $keteranganTindakLanjut = trim((string) ($dataKunjunganRj['perencanaan']['tindakLanjut']['keteranganTindakLanjut'] ?? ''));

        return [
            'ihsPasien' => $this->sumberDataRj->ihsPasien($dataKunjunganRj) ?: throw new \DomainException('Patient IHS Number kosong.'),
            'ihsDokter' => $this->sumberDataRj->ihsDokter($dataKunjunganRj) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong — lengkapi di master dokter.'),
            'namaDokter' => (string) ($dataKunjunganRj['drDesc'] ?? ''),
            'waktuKeputusan' => $jamKeputusanMrs !== ''
                ? $this->sumberDataRj->tanggal($jamKeputusanMrs, 'Jam keluar/masuk poli (task 5/4)')
                : $this->sumberDataRj->tanggal((string) ($dataKunjunganRj['rjDate'] ?? ''), 'Tanggal kunjungan'),
            'uraian' => 'Permintaan rawat inap dari Rawat Jalan' . ($keteranganTindakLanjut !== '' ? ' — ' . $keteranganTindakLanjut : ''),
        ];
    }

    private function tindakLanjutMrs(array $dataKunjunganRj): bool
    {
        return trim((string) ($dataKunjunganRj['perencanaan']['tindakLanjut']['tindakLanjut'] ?? '')) === 'MRS';
    }

    /** SR rujukan IGD sudah terbit, tapi tautan transfer kasir ke UGD sudah tak ada (Batal Transfer UGD). */
    private function rujukanIgdPerluDicabut(KonteksKirim $konteks): bool
    {
        return !empty($konteks->satuSehat('rujukanIgdId')) && $this->sumberDataRj->transferKeUgd($konteks->noKunjungan) === null;
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada tanggal kontrol (SKDP) dan Tindak Lanjut bukan MRS (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $kontrol = $konteks->dataKunjungan['kontrol'] ?? [];
        $pratinjauRencanaTindakLanjutList = [];
        if (!blank($kontrol['tglKontrol'] ?? null)) {
            $pratinjauRencanaTindakLanjutList[] = ['label' => 'Kontrol', 'nilai' => (string) $kontrol['tglKontrol'], 'ket' => trim(($kontrol['poliKontrolDesc'] ?? '') . ' — ' . ($kontrol['drKontrolDesc'] ?? ''), ' —')];
            $pratinjauRencanaTindakLanjutList[] = ['label' => 'Kode', 'nilai' => 'SNOMED 185389009 Follow-up visit', 'ket' => 'category 3457005 Patient referral'];
        }
        $rawatInapSudahTerkirim = !empty($konteks->satuSehat('rujukanRawatInapId'));
        if ($this->tindakLanjutMrs($konteks->dataKunjungan)) {
            $pratinjauRencanaTindakLanjutList[] = ['label' => 'Rawat inap internal', 'nilai' => 'SNOMED 737481003 Inpatient care management',
                'ket' => 'Tindak Lanjut MRS' . ($rawatInapSudahTerkirim ? ' (terkirim)' : '')];
        } elseif ($rawatInapSudahTerkirim) {
            $pratinjauRencanaTindakLanjutList[] = ['label' => 'Rawat inap internal', 'nilai' => 'akan dicabut (revoked)', 'ket' => 'Tindak Lanjut bukan MRS lagi'];
        }
        if ($this->rujukanIgdPerluDicabut($konteks)) {
            $pratinjauRencanaTindakLanjutList[] = ['label' => 'Rujukan ke IGD', 'nilai' => 'akan dicabut (revoked)', 'ket' => 'transfer ke UGD dibatalkan di kasir'];
        }

        return $pratinjauRencanaTindakLanjutList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $dataKunjunganRj = $konteks->dataKunjungan;
        $kontrolSudahTerkirim = !empty($konteks->satuSehat('rencanaTindakLanjutId'));
        $rawatInapSudahTerkirim = !empty($konteks->satuSehat('rujukanRawatInapId'));
        $perluRawatInap = $this->tindakLanjutMrs($dataKunjunganRj);
        $kontrolPerluDikirim = !blank($dataKunjunganRj['kontrol']['tglKontrol'] ?? null) && !$kontrolSudahTerkirim;
        $rawatInapPerluDikirim = $perluRawatInap && !$rawatInapSudahTerkirim;
        $rawatInapPerluDicabut = !$perluRawatInap && $rawatInapSudahTerkirim;
        $rujukanIgdPerluDicabut = $this->rujukanIgdPerluDicabut($konteks);
        $jumlahDicabut = count((array) $konteks->satuSehat('rujukanRawatInapDicabut', [])) + count((array) $konteks->satuSehat('rujukanIgdDicabut', []));
        $adaPekerjaan = $kontrolPerluDikirim || $rawatInapPerluDikirim || $rawatInapPerluDicabut || $rujukanIgdPerluDicabut;
        $terkirim = ($kontrolSudahTerkirim || $rawatInapSudahTerkirim || $jumlahDicabut > 0) && !$adaPekerjaan;

        $catatanList = [];
        if ($kontrolSudahTerkirim) {
            $catatanList[] = KeadaanKartu::catatan('Kontrol terkirim', 'sukses');
        }
        if ($rawatInapSudahTerkirim && !$rawatInapPerluDicabut) {
            $catatanList[] = KeadaanKartu::catatan('Rawat inap internal terkirim', 'sukses');
        }
        if ($rawatInapPerluDicabut) {
            $catatanList[] = KeadaanKartu::catatan('Perlu dicabut: rawat inap internal (Tindak Lanjut bukan MRS lagi).', 'peringatan');
        }
        if ($rujukanIgdPerluDicabut) {
            $catatanList[] = KeadaanKartu::catatan('Perlu dicabut: rujukan ke IGD (transfer ke UGD dibatalkan).', 'peringatan');
        }
        if (($kontrolSudahTerkirim || $rawatInapSudahTerkirim) && ($kontrolPerluDikirim || $rawatInapPerluDikirim)) {
            $catatanList[] = KeadaanKartu::catatan('Belum dikirim: ' . ($kontrolPerluDikirim ? 'kontrol' : 'rawat inap internal') . '.', 'peringatan');
        }
        if ($jumlahDicabut > 0) {
            $catatanList[] = KeadaanKartu::catatan("{$jumlahDicabut} ServiceRequest dicabut", 'biasa');
        }

        return new KeadaanKartu(
            terkirim: $terkirim,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $terkirim ? 'Terkirim' : 'Kirim',
            catatanList: $catatanList,
        );
    }
}
