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
        return 'Kesan Klinis (Clinical Impression)';
    }

    public function keterangan(): string
    {
        return 'Impresi klinik (ringkasan diagnosa).';
    }

    /** Ber-sidik (kirimSatuResourceBerSidik): isi EMR berubah sesudah terkirim → kartu kuning "Kirim Update" → PUT. */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['clinicalImpressionId', 'clinicalImpressionSidik'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();

        $dataKunjunganRj = $konteks->dataKunjungan;
        $ihsPasien = $this->sumberDataRj->ihsPasien($dataKunjunganRj) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDokter = $this->sumberDataRj->ihsDokter($dataKunjunganRj) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong.');

        $ringkasanDiagnosaTeks = $this->ringkasanDiagnosa($dataKunjunganRj);
        if ($ringkasanDiagnosaTeks === '') {
            throw new \DomainException('Belum ada diagnosa sebagai dasar impresi klinik.');
        }
        $waktuKunjungan = $this->sumberDataRj->tanggal((string) ($dataKunjunganRj['rjDate'] ?? ''), 'Tanggal kunjungan')->toIso8601String();

        $statusKirimImpresiKlinik = $this->kirimSatuResourceBerSidik((string) $konteks->satuSehat('clinicalImpressionId', ''), $konteks->satuSehat('clinicalImpressionSidik'), [
            'patientId'   => $ihsPasien,
            'encounterId' => $encounterId,
            'assessorId'  => $ihsDokter,
            'summary'     => $ringkasanDiagnosaTeks,
            'description' => 'Asesmen kunjungan rawat jalan',
            'effective'   => $waktuKunjungan,
            // Playbook RJ 12: tanggal = waktu kunjungan (bukan jam klik), problem = keluhan utama.
            'date'        => $waktuKunjungan,
            'problemIds'  => array_filter([$konteks->satuSehat('chiefComplaintId')]),
        ],
            fn(array $payloadImpresiKlinik) => $this->createClinicalImpression($payloadImpresiKlinik),
            fn(string $idImpresiKlinik, string $sidikImpresiKlinik) => $konteks->simpan(['clinicalImpressionId' => $idImpresiKlinik, 'clinicalImpressionSidik' => $sidikImpresiKlinik]));

        return $this->hasilKirimSatuResource($statusKirimImpresiKlinik, 'Impresi klinik');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada diagnosa di EMR — Clinical Impression merangkumnya, jadi Kirim akan ditolak.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $pratinjauClinicalImpressionList = [];
        foreach ($konteks->dataKunjungan['diagnosis'] ?? [] as $urutanDiagnosa => $diagnosa) {
            $kodeIcd10 = $diagnosa['icdX'] ?? ($diagnosa['diagId'] ?? '');
            if (empty($kodeIcd10)) {
                continue;
            }
            $pratinjauClinicalImpressionList[] = ['label' => 'Diagnosa ' . ($urutanDiagnosa + 1), 'nilai' => $kodeIcd10, 'ket' => $diagnosa['diagDesc'] ?? ''];
        }

        return $pratinjauClinicalImpressionList;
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
        $bagianRingkasanDiagnosaList = [];
        foreach ($dataDaftarPoliRJ['diagnosis'] ?? [] as $diagnosa) {
            $kodeIcd10 = $diagnosa['icdX'] ?? ($diagnosa['diagId'] ?? '');
            $deskripsi = $diagnosa['diagDesc'] ?? '';
            if ($kodeIcd10 !== '' || $deskripsi !== '') {
                $bagianRingkasanDiagnosaList[] = trim("{$kodeIcd10} - {$deskripsi}", ' -');
            }
        }

        return $bagianRingkasanDiagnosaList ? 'Kesimpulan klinis: ' . implode('; ', $bagianRingkasanDiagnosaList) : '';
    }
}
