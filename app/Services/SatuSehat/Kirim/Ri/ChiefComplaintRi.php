<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Condition (kategori kemkes chief-complaint, SNOMED CT) — Playbook RI 3a
// │ Jalur       : RI
// │ Arah data   : teks = AnamnesaRi::keluhanUtama() (Pengkajian Dokter, cadangan Pengkajian Awal perawat) ·
// │               kode = datadaftarri_json.kodingSatuSehat.keluhanUtama.{snomedCode, snomedDisplayEn,
// │               snomedDisplayId} (layar Coding SATUSEHAT RI) · entryDate (onset/recorded) · drId DPJP → dr_uuid
// │ Menunjuk ke : Patient · Encounter · Practitioner DPJP (recorder)
// │ Urutan kirim: sesudah Encounter
// │ Simpan key  : satusehat.chiefComplaintId
// │ Dipakai oleh: kartu umum (jalur RI), encounter-selesai (Encounter.diagnosis CC)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-chief-complaint (2026-12-20), logika sama.
// │               createChiefComplaint WAJIB snomed_code — guard ramah lebih dulu (kode diisi lewat Coding SATUSEHAT).
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ConditionTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\AnamnesaRi;

/** Keluhan utama RI: satu Condition per rawat inap; sudah ada `chiefComplaintId` → tidak dikirim ulang. */
class ChiefComplaintRi extends LangkahKirim
{
    use ConditionTrait;

    public function __construct(protected SumberDataRi $sumberDataRi) {}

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

    public function keyMilik(): array
    {
        return ['chiefComplaintId'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        if (!empty($konteks->satuSehat('chiefComplaintId'))) {
            return HasilKirim::sudahTerkirim('Keluhan utama sudah pernah dikirim.');
        }
        $dataKunjunganRi = $konteks->dataKunjungan;
        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');

        $keluhanUtamaRi = $this->keluhanUtamaRi($dataKunjunganRi);
        $teksKeluhan = trim((string) ($keluhanUtamaRi['keluhanUtama'] ?? ''));
        $kodeSnomed = trim((string) ($keluhanUtamaRi['snomedCode'] ?? ''));
        if ($teksKeluhan === '') {
            throw new \DomainException('Keluhan utama belum diisi di Pengkajian Dokter maupun Pengkajian Awal.');
        }
        if ($kodeSnomed === '') {
            throw new \DomainException('Kode SNOMED Keluhan Utama belum diisi — isi lewat menu Coding SATUSEHAT (wajib utk Satu Sehat).');
        }

        $tanggalMasukRiIso = $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)')->toIso8601String();
        $responsChiefComplaint = $this->createChiefComplaint([
            'patientId'      => $ihsPasien,
            'encounterId'    => $encounterId,
            'snomed_code'    => $kodeSnomed,
            'snomed_display' => $keluhanUtamaRi['snomedDisplayEn'] ?? '',
            'complaint_text' => $keluhanUtamaRi['snomedDisplayId'] ?? $teksKeluhan,
            'recordedDate'   => $tanggalMasukRiIso,
            // Playbook RI 3a, disamakan dgn alur apikesehatan.com:
            'kategori'       => 'chief-complaint',
            'onsetDate'      => $tanggalMasukRiIso,
            'recorderId'     => $this->sumberDataRi->ihsDokter($dataKunjunganRi),
            'note'           => $teksKeluhan,
        ]);
        $chiefComplaintId = (string) ($responsChiefComplaint['id'] ?? '') ?: throw new \RuntimeException('Keluhan utama gagal: respons tanpa id.');

        $konteks->simpan(['chiefComplaintId' => $chiefComplaintId]);

        return HasilKirim::sukses('Keluhan utama berhasil dikirim.');
    }

    /** Kode SNOMED ditampilkan karena kirim() MENOLAK bila kosong — petugas melihat sebabnya sebelum menekan tombol. */
    public function teksPratinjauKosong(): string
    {
        return 'Keluhan utama (EMR) atau kode SNOMED-nya (Coding SATUSEHAT) belum diisi — Kirim akan ditolak.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $keluhanUtamaRi = $this->keluhanUtamaRi($konteks->dataKunjungan);
        $teksKeluhan = trim((string) ($keluhanUtamaRi['keluhanUtama'] ?? ''));
        $kodeSnomed = trim((string) ($keluhanUtamaRi['snomedCode'] ?? ''));
        if ($teksKeluhan === '' && $kodeSnomed === '') {
            return [];
        }

        return [
            ['label' => 'Keluhan utama', 'nilai' => $teksKeluhan ?: '(kosong)'],
            ['label' => 'Kode SNOMED', 'nilai' => $kodeSnomed ?: '(belum diisi — Kirim akan ditolak)',
             'ket' => trim((string) ($keluhanUtamaRi['snomedDisplayEn'] ?? ($keluhanUtamaRi['snomedDisplayId'] ?? '')))],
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

    /** Teks keluhan (EMR) + kodenya (Coding) dalam satu bentuk — sumber sama untuk pratinjau & kirim. */
    private function keluhanUtamaRi(array $dataKunjunganRi): array
    {
        return [...AnamnesaRi::koding($dataKunjunganRi, 'keluhanUtama'), 'keluhanUtama' => AnamnesaRi::keluhanUtama($dataKunjunganRi)];
    }
}
