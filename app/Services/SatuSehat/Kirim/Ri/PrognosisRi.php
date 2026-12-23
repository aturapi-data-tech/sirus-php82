<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → ClinicalImpression (prognosis, code 20481000 + SNOMED)
// │ Jalur       : RI
// │ Arah data   : perencanaan.prognosis (prognosis, keteranganPrognosis) → C11ClinicalImpressionPrognosis ·
// │               entryDate (effective & date) · satusehat.conditionIds (problem)
// │ Menunjuk ke : Patient · Encounter · Practitioner DPJP (assessor) · Condition diagnosa terkirim (problem)
// │ Urutan kirim: sesudah Condition (merujuk conditionIds)
// │ Simpan key  : satusehat.prognosisId
// │ Dipakai oleh: kartu umum (jalur RI)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-prognosis (2026-12-20), logika & payload sama.
// │               Playbook RI bab 23 (port RJ 22). Pola alur apikesehatan.com (code 20481000 Determination of
// │               prognosis + prognosisCodeableConcept), TAPI kode pilihannya dari C11ClinicalImpressionPrognosis —
// │               kode mereka salah arti. OPSIONAL: prognosis belum dipilih = dilewati.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ClinicalImpressionTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\Terminologi\C11ClinicalImpressionPrognosis;

/** Prognosis RI: satu ClinicalImpression dari pilihan dokter di Perencanaan. Sudah ada id → tidak dikirim lagi. */
class PrognosisRi extends LangkahKirim
{
    use ClinicalImpressionTrait;

    public function __construct(protected SumberDataRi $sumberDataRi) {}

    public function nama(): string
    {
        return 'prognosis';
    }

    public function judul(): string
    {
        return 'Prognosis';
    }

    public function keterangan(): string
    {
        return 'Prognosis pasien (ClinicalImpression, SNOMED CT), opsional.';
    }

    /** Ber-sidik (kirimSatuResourceBerSidik): isi EMR berubah sesudah terkirim → kartu kuning "Kirim Update" → PUT. */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['prognosisId', 'prognosisSidik'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();

        $dataKunjunganRi = $konteks->dataKunjungan;
        $prognosis = $dataKunjunganRi['perencanaan']['prognosis'] ?? [];
        $labelPrognosis = trim((string) ($prognosis['prognosis'] ?? ''));
        $kodePrognosis = C11ClinicalImpressionPrognosis::kode($labelPrognosis);
        if ($kodePrognosis === null) {
            return HasilKirim::dilewati('Prognosis belum dipilih di Perencanaan EMR (opsional) — dilewati.');
        }

        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDpjp = $this->sumberDataRi->ihsDokter($dataKunjunganRi) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong — lengkapi di master dokter.');

        $keteranganPrognosis = trim((string) ($prognosis['keteranganPrognosis'] ?? ''));
        $waktuMasukRi = $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)')->toIso8601String();
        $statusKirimPrognosis = $this->kirimSatuResourceBerSidik((string) $konteks->satuSehat('prognosisId', ''), $konteks->satuSehat('prognosisSidik'), [
            'patientId'   => $ihsPasien,
            'encounterId' => $encounterId,
            'assessorId'  => $ihsDpjp,
            'effective'   => $waktuMasukRi,
            'date'        => $waktuMasukRi,
            'code'        => C11ClinicalImpressionPrognosis::CODE,
            'prognosis'   => $kodePrognosis,
            'summary'     => 'Prognosis ' . mb_strtolower($labelPrognosis) . ($keteranganPrognosis !== '' ? ' — ' . $keteranganPrognosis : ''),
            'problemIds'  => array_values(array_filter((array) $konteks->satuSehat('conditionIds', []))),
        ],
            fn(array $payloadPrognosis) => $this->createClinicalImpression($payloadPrognosis),
            fn(string $idPrognosis, string $sidikPrognosis) => $konteks->simpan(['prognosisId' => $idPrognosis, 'prognosisSidik' => $sidikPrognosis]));

        return $this->hasilKirimSatuResource($statusKirimPrognosis, 'Prognosis');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Prognosis belum dipilih di Perencanaan EMR (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $prognosis = $konteks->dataKunjungan['perencanaan']['prognosis'] ?? [];
        $kodePrognosis = C11ClinicalImpressionPrognosis::kode($prognosis['prognosis'] ?? null);

        return $kodePrognosis === null ? [] : [['label' => 'Prognosis', 'nilai' => (string) $prognosis['prognosis'],
            'ket' => 'SNOMED ' . $kodePrognosis['code'] . ' ' . $kodePrognosis['display']]];
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $terkirim = !empty($konteks->satuSehat('prognosisId'));

        return new KeadaanKartu(
            terkirim: $terkirim,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $terkirim ? 'Terkirim' : 'Kirim',
            catatanList: $terkirim ? [KeadaanKartu::catatan('1/1 terkirim', 'sukses')] : [],
        );
    }
}
