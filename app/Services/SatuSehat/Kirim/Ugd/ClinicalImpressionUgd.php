<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → ClinicalImpression (kesimpulan klinis UGD)
// │ Jalur       : UGD
// │ Arah data   : datadaftarugd_json.diagnosis[] (icdX ?? diagId, diagDesc) → summary · rjDate → effective & date
// │               · drId → dr_uuid (assessor)
// │ Menunjuk ke : Patient · Encounter · Practitioner (assessor) · Condition keluhan utama (problem, bila ada)
// │ Urutan kirim: sesudah radiologi
// │ Simpan key  : satusehat.clinicalImpressionId
// │ Dipakai oleh: kartu umum (jalur UGD)
// │ Catatan     : dipindah dari kartu Volt ugd/satu-sehat/⚡kirim-clinical-impression (2026-12-20), logika sama:
// │               summary "Kesimpulan klinis UGD: kode - nama; …", Playbook IGD 14 (tanggal = waktu kunjungan,
// │               problem = keluhan utama). Satu resource; sudah ada id → tidak dikirim lagi.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ClinicalImpressionTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\DiagnosaKunjungan;

/** Impresi klinik UGD: satu ClinicalImpression berisi ringkasan diagnosa. */
class ClinicalImpressionUgd extends LangkahKirim
{
    use ClinicalImpressionTrait;

    public function __construct(private SumberDataUgd $sumberDataUgd) {}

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

        $dataKunjunganUgd = $konteks->dataKunjungan;
        $ihsPasien = $this->sumberDataUgd->ihsPasien($dataKunjunganUgd) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDokter = $this->sumberDataUgd->ihsDokter($dataKunjunganUgd) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong.');

        $ringkasanDiagnosaUgdTeks = $this->ringkasanDiagnosaUgd($dataKunjunganUgd);
        if ($ringkasanDiagnosaUgdTeks === '') {
            throw new \DomainException('Belum ada diagnosa sebagai dasar impresi klinik.');
        }
        $waktuMasukUgdIso = $this->sumberDataUgd->tanggal((string) ($dataKunjunganUgd['rjDate'] ?? ''), 'Tanggal masuk UGD (rj_date)')->toIso8601String();

        $statusKirimImpresiKlinik = $this->kirimSatuResourceBerSidik((string) $konteks->satuSehat('clinicalImpressionId', ''), $konteks->satuSehat('clinicalImpressionSidik'), [
            'patientId'   => $ihsPasien,
            'encounterId' => $encounterId,
            'assessorId'  => $ihsDokter,
            'summary'     => $ringkasanDiagnosaUgdTeks,
            'description' => 'Asesmen kunjungan gawat darurat',
            'effective'   => $waktuMasukUgdIso,
            // Playbook IGD 14 (pola RJ): tanggal = waktu kunjungan, problem = keluhan utama.
            'date'        => $waktuMasukUgdIso,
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
        $pratinjauDiagnosaUgdList = [];
        foreach (DiagnosaKunjungan::daftarIcd10UrutPrimer($konteks->dataKunjungan) as $urutanDiagnosa => $diagnosaIcd10Ugd) {
            $pratinjauClinicalImpressionList[] = ['label' => 'Diagnosa ' . ($urutanDiagnosa + 1) . ($diagnosaIcd10Ugd['diagnosaPrimer'] ? ' (primer)' : ''), 'nilai' => $diagnosaIcd10Ugd['kodeIcd10'], 'ket' => $diagnosaIcd10Ugd['namaDiagnosa']];
        }

        return $pratinjauDiagnosaUgdList;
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

    /** "Kesimpulan klinis UGD: kode - deskripsi; …" dari diagnosis[]; '' bila belum ada diagnosa. */
    private function ringkasanDiagnosaUgd(array $dataKunjunganUgd): string
    {
        $bagianRingkasanDiagnosaList = DiagnosaKunjungan::teksKodeNamaIcd10(DiagnosaKunjungan::daftarIcd10UrutPrimer($dataKunjunganUgd));

        return $bagianRingkasanDiagnosaList ? 'Kesimpulan klinis UGD: ' . implode('; ', $bagianRingkasanDiagnosaList) : '';
    }
}
