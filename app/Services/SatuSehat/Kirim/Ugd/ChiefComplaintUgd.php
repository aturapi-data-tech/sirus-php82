<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Condition (kategori kemkes chief-complaint, SNOMED CT) — Playbook IGD 4a
// │ Jalur       : UGD
// │ Arah data   : datadaftarugd_json.anamnesa.keluhanUtama.{keluhanUtama, snomedCode, snomedDisplayEn,
// │               snomedDisplayId} + rjDate (onset/recorded) + drId → dr_uuid (recorder)
// │ Menunjuk ke : Patient · Encounter · Practitioner (recorder = Perawat Penerima (cadangan dokter UGD))
// │ Urutan kirim: sesudah medication-request
// │ Simpan key  : satusehat.chiefComplaintId
// │ Dipakai oleh: kartu umum (jalur UGD), clinical-impression (problem), encounter-selesai (Encounter.diagnosis)
// │ Catatan     : dipindah dari kartu Volt ugd/satu-sehat/⚡kirim-chief-complaint (2026-12-20), logika sama.
// │               createChiefComplaint WAJIB snomed_code — guard ramah lebih dulu (kode diisi lewat Coding SATUSEHAT).
// │               Recorder tetap dr_uuid seperti kartu UGD (RJ sudah pindah ke Perawat Penerima).
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ConditionTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;

/** Keluhan utama UGD: satu Condition per kunjungan; sudah ada `chiefComplaintId` → tidak dikirim ulang. */
class ChiefComplaintUgd extends LangkahKirim
{
    use ConditionTrait;

    public function __construct(private SumberDataUgd $sumberDataUgd) {}

    public function nama(): string
    {
        return 'chief-complaint';
    }

    public function judul(): string
    {
        return 'Keluhan Utama (Chief Complaint)';
    }

    public function keterangan(): string
    {
        return 'Keluhan utama pasien (SNOMED CT).';
    }

    /** Ber-sidik (kirimSatuResourceBerSidik): isi EMR berubah sesudah terkirim → kartu kuning "Kirim Update" → PUT. */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['chiefComplaintId', 'chiefComplaintSidik'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $ihsPasien = $this->sumberDataUgd->ihsPasien($dataKunjunganUgd) ?: throw new \DomainException('Patient IHS Number kosong.');

        $keluhanUtamaUgd = $this->keluhanUtamaUgd($dataKunjunganUgd);
        $teksKeluhan = trim((string) ($keluhanUtamaUgd['keluhanUtama'] ?? ''));
        $kodeSnomed = trim((string) ($keluhanUtamaUgd['snomedCode'] ?? ''));
        if ($teksKeluhan === '') {
            throw new \DomainException('Keluhan utama belum diisi di anamnesa.');
        }
        if ($kodeSnomed === '') {
            throw new \DomainException('Kode SNOMED Keluhan Utama belum diisi — isi lewat menu Coding SATUSEHAT (wajib utk Satu Sehat).');
        }

        $tanggalMasukUgdIso = $this->sumberDataUgd->tanggal((string) ($dataKunjunganUgd['rjDate'] ?? ''), 'Tanggal masuk UGD (rj_date)')->toIso8601String();
        $statusKirimKeluhanUtama = $this->kirimSatuResourceBerSidik((string) $konteks->satuSehat('chiefComplaintId', ''), $konteks->satuSehat('chiefComplaintSidik'), [
            'patientId'      => $ihsPasien,
            'encounterId'    => $encounterId,
            'snomed_code'    => $kodeSnomed,
            'snomed_display' => $keluhanUtamaUgd['snomedDisplayEn'] ?? '',
            'complaint_text' => $keluhanUtamaUgd['snomedDisplayId'] ?? $teksKeluhan,
            'recordedDate'   => $tanggalMasukUgdIso,
            // Playbook IGD 4a, disamakan dgn alur apikesehatan.com (pola RJ 3a):
            'kategori'       => 'chief-complaint',
            'onsetDate'      => $tanggalMasukUgdIso,
            'recorderId'     => $this->sumberDataUgd->ihsPerawatPenerimaAtauDokter($dataKunjunganUgd),
            'note'           => $teksKeluhan,
        ],
            fn(array $payloadKeluhanUtama) => $this->createChiefComplaint($payloadKeluhanUtama),
            fn(string $idKeluhanUtama, string $sidikKeluhanUtama) => $konteks->simpan(['chiefComplaintId' => $idKeluhanUtama, 'chiefComplaintSidik' => $sidikKeluhanUtama]));

        return $this->hasilKirimSatuResource($statusKirimKeluhanUtama, 'Keluhan utama');
    }

    /** Kode SNOMED ditampilkan karena kirim() MENOLAK bila kosong — petugas melihat sebabnya sebelum menekan tombol. */
    public function teksPratinjauKosong(): string
    {
        return 'Keluhan utama (EMR) atau kode SNOMED-nya (Coding SATUSEHAT) belum diisi — Kirim akan ditolak.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $keluhanUtamaUgd = $this->keluhanUtamaUgd($konteks->dataKunjungan);
        $teksKeluhan = trim((string) ($keluhanUtamaUgd['keluhanUtama'] ?? ''));
        $kodeSnomed = trim((string) ($keluhanUtamaUgd['snomedCode'] ?? ''));
        if ($teksKeluhan === '' && $kodeSnomed === '') {
            return [];
        }

        return [
            ['label' => 'Keluhan utama', 'nilai' => $teksKeluhan ?: '(kosong)'],
            ['label' => 'Kode SNOMED', 'nilai' => $kodeSnomed ?: '(belum diisi — Kirim akan ditolak)',
             'ket' => trim((string) ($keluhanUtamaUgd['snomedDisplayEn'] ?? ($keluhanUtamaUgd['snomedDisplayId'] ?? '')))],
        ];
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $terkirim = !empty($konteks->satuSehat('chiefComplaintId'));

        return new KeadaanKartu(
            terkirim: $terkirim,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $terkirim ? 'Terkirim' : 'Kirim',
            catatanList: $terkirim ? [KeadaanKartu::catatan('terkirim', 'sukses')] : [],
        );
    }

    private function keluhanUtamaUgd(array $dataKunjunganUgd): array
    {
        return (array) ($dataKunjunganUgd['anamnesa']['keluhanUtama'] ?? []);
    }
}
