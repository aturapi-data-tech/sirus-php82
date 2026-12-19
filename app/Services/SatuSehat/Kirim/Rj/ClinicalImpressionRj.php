<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → ClinicalImpression (asesmen "A" SOAP)
// │ Jalur       : RJ
// │ Arah data   : diagnosis[] (icdX ?? diagId, diagDesc) → summary · rjDate → effective & date
// │ Menunjuk ke : Patient · Encounter · Practitioner (assessor) · Condition keluhan utama (problem)
// │ Urutan kirim: sesudah radiologi
// │ Simpan key  : satusehat.clinicalImpressionId
// │ Dipakai oleh: kartu umum
// │ Catatan     : EMR RJ tak punya satu field "narasi impresi"; summary = ringkasan daftar diagnosa.
// │               finding SNOMED dikosongkan (diagnosa = ICD-10, bukan SNOMED).
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ClinicalImpressionTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;

/** Impresi klinik RJ: satu ClinicalImpression berisi ringkasan diagnosa. Sudah ada id → tidak dikirim lagi. */
class ClinicalImpressionRj extends LangkahKirim
{
    use ClinicalImpressionTrait;

    public function __construct(private SumberDataRj $sumberDataRj) {}

    public function nama(): string
    {
        return 'clinical-impression';
    }

    public function judul(): string
    {
        return 'Clinical Impression';
    }

    public function keterangan(): string
    {
        return 'Impresi klinik (ringkasan diagnosa).';
    }

    public function keyMilik(): array
    {
        return ['clinicalImpressionId'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        if (!empty($konteks->satuSehat('clinicalImpressionId'))) {
            return HasilKirim::sudahTerkirim('Impresi klinik sudah pernah dikirim.');
        }

        $data = $konteks->dataKunjungan;
        $ihsPasien = $this->sumberDataRj->ihsPasien($data) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDokter = $this->sumberDataRj->ihsDokter($data) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong.');

        $ringkasan = $this->ringkasanDiagnosa($data);
        if ($ringkasan === '') {
            throw new \DomainException('Belum ada diagnosa sebagai dasar impresi klinik.');
        }
        $waktuKunjungan = $this->sumberDataRj->tanggal((string) ($data['rjDate'] ?? ''), 'Tanggal kunjungan')->toIso8601String();

        $respons = $this->createClinicalImpression([
            'patientId'   => $ihsPasien,
            'encounterId' => $encounterId,
            'assessorId'  => $ihsDokter,
            'summary'     => $ringkasan,
            'description' => 'Asesmen kunjungan rawat jalan',
            'effective'   => $waktuKunjungan,
            // Playbook RJ 12: tanggal = waktu kunjungan (bukan jam klik), problem = keluhan utama.
            'date'        => $waktuKunjungan,
            'problemIds'  => array_filter([$konteks->satuSehat('chiefComplaintId')]),
        ]);
        $clinicalImpressionId = (string) ($respons['id'] ?? '')
            ?: throw new \RuntimeException('Impresi klinik gagal: respons tanpa id.');

        $konteks->simpan(['clinicalImpressionId' => $clinicalImpressionId]);

        return HasilKirim::sukses('Impresi klinik berhasil dikirim.');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada diagnosa di EMR — Clinical Impression merangkumnya, jadi Kirim akan ditolak.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $barisList = [];
        foreach ($konteks->dataKunjungan['diagnosis'] ?? [] as $urutan => $diagnosa) {
            $kode = $diagnosa['icdX'] ?? ($diagnosa['diagId'] ?? '');
            if (empty($kode)) {
                continue;
            }
            $barisList[] = ['label' => 'Diagnosa ' . ($urutan + 1), 'nilai' => $kode, 'ket' => $diagnosa['diagDesc'] ?? ''];
        }

        return $barisList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $terkirim = !empty($konteks->satuSehat('clinicalImpressionId'));

        return new KeadaanKartu(
            terkirim: $terkirim,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $terkirim ? 'Terkirim' : 'Kirim',
            catatanList: $terkirim ? [KeadaanKartu::catatan('terkirim', 'sukses')] : [],
        );
    }

    /** "Kesimpulan klinis: kode - deskripsi; …" dari diagnosis[]; '' bila belum ada diagnosa. */
    private function ringkasanDiagnosa(array $dataDaftarPoliRJ): string
    {
        $bagianList = [];
        foreach ($dataDaftarPoliRJ['diagnosis'] ?? [] as $diagnosa) {
            $kode = $diagnosa['icdX'] ?? ($diagnosa['diagId'] ?? '');
            $deskripsi = $diagnosa['diagDesc'] ?? '';
            if ($kode !== '' || $deskripsi !== '') {
                $bagianList[] = trim("{$kode} - {$deskripsi}", ' -');
            }
        }

        return $bagianList ? 'Kesimpulan klinis: ' . implode('; ', $bagianList) : '';
    }
}
