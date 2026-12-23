<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Condition (kategori kemkes chief-complaint, SNOMED CT) — Playbook RJ 3a
// │ Jalur       : RJ
// │ Arah data   : anamnesa.keluhanUtama.{keluhanUtama, snomedCode, snomedDisplayEn, snomedDisplayId}
// │               (struktur NESTED, bukan key flat blueprint) + rjDate (onset/recorded) + IHS Perawat Penerima (recorder, cadangan dr_uuid)
// │ Menunjuk ke : Patient · Encounter · Practitioner (recorder = Perawat Penerima, cadangan dokter poli)
// │ Urutan kirim: sesudah Encounter (dulu: sesudah medication-request)
// │ Simpan key  : satusehat.chiefComplaintId
// │ Dipakai oleh: kartu umum, encounter-selesai (Encounter.diagnosis CC)
// │ Catatan     : createChiefComplaint WAJIB snomed_code — guard ramah lebih dulu (kode diisi lewat Coding SATUSEHAT).
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ConditionTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;

/** Keluhan utama RJ: satu Condition per kunjungan; sudah ada `chiefComplaintId` → tidak dikirim ulang. */
class ChiefComplaintRj extends LangkahKirim
{
    use ConditionTrait;

    public function __construct(private SumberDataRj $sumberDataRj) {}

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
        $ihsPasien = $this->sumberDataRj->ihsPasien($konteks->dataKunjungan) ?: throw new \DomainException('Patient IHS Number kosong.');

        $keluhanUtama = $this->keluhanUtama($konteks->dataKunjungan);
        $teksKeluhan = trim((string) ($keluhanUtama['keluhanUtama'] ?? ''));
        $kodeSnomed = trim((string) ($keluhanUtama['snomedCode'] ?? ''));
        if ($teksKeluhan === '') {
            throw new \DomainException('Keluhan utama belum diisi di anamnesa.');
        }
        if ($kodeSnomed === '') {
            throw new \DomainException('Kode SNOMED Keluhan Utama belum diisi — isi lewat menu Coding SATUSEHAT (wajib utk Satu Sehat).');
        }

        $tanggalKunjungan = $this->sumberDataRj->tanggal((string) ($konteks->dataKunjungan['rjDate'] ?? ''), 'Tanggal kunjungan');
        $statusKirimKeluhanUtama = $this->kirimSatuResourceBerSidik((string) $konteks->satuSehat('chiefComplaintId', ''), $konteks->satuSehat('chiefComplaintSidik'), [
            'patientId'      => $ihsPasien,
            'encounterId'    => $encounterId,
            'snomed_code'    => $kodeSnomed,
            'snomed_display' => $keluhanUtama['snomedDisplayEn'] ?? '',
            'complaint_text' => $keluhanUtama['snomedDisplayId'] ?? $teksKeluhan,
            'recordedDate'   => $tanggalKunjungan->toIso8601String(),
            // Playbook RJ 3a, disamakan dgn alur apikesehatan.com:
            'kategori'       => 'chief-complaint',
            'onsetDate'      => $tanggalKunjungan->toIso8601String(),
            'recorderId'     => $this->sumberDataRj->ihsPerawatAtauDokter($konteks->dataKunjungan),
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
        $keluhanUtama = $this->keluhanUtama($konteks->dataKunjungan);
        $teksKeluhan = trim((string) ($keluhanUtama['keluhanUtama'] ?? ''));
        $kodeSnomed = trim((string) ($keluhanUtama['snomedCode'] ?? ''));
        if ($teksKeluhan === '' && $kodeSnomed === '') {
            return [];
        }

        return [
            ['label' => 'Keluhan utama', 'nilai' => $teksKeluhan ?: '(kosong)'],
            ['label' => 'Kode SNOMED', 'nilai' => $kodeSnomed ?: '(belum diisi — Kirim akan ditolak)',
             'ket' => trim((string) ($keluhanUtama['snomedDisplayEn'] ?? ($keluhanUtama['snomedDisplayId'] ?? '')))],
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

    private function keluhanUtama(array $dataDaftarPoliRJ): array
    {
        return (array) ($dataDaftarPoliRJ['anamnesa']['keluhanUtama'] ?? []);
    }
}
