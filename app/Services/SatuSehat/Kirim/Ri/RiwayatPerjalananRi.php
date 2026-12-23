<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → ClinicalImpression (riwayat perjalanan penyakit, SNOMED 312850006 H/O: Disorder)
// │               — Playbook RI bab 6, disamakan dgn alur apikesehatan.com: status completed, summary = narasi
// │ Jalur       : RI
// │ Arah data   : datadaftarri_json → AnamnesaRi::riwayatPenyakitSekarang() (Pengkajian Dokter, teks)
// │               + entryDate (effective/date) + drId DPJP → dr_uuid (assessor, wajib)
// │ Menunjuk ke : Patient · Encounter · Practitioner DPJP (assessor)
// │ Urutan kirim: sesudah Encounter
// │ Simpan key  : satusehat.riwayatPerjalananId
// │ Dipakai oleh: kartu umum (jalur RI)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-riwayat-perjalanan (2026-12-20), logika sama.
// │               OPSIONAL — teks kosong = dilewati. Sudah ada id → tidak dikirim ulang.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ClinicalImpressionTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\AnamnesaRi;

/** Riwayat perjalanan penyakit RI: satu ClinicalImpression per rawat inap. */
class RiwayatPerjalananRi extends LangkahKirim
{
    use ClinicalImpressionTrait;

    public function __construct(protected SumberDataRi $sumberDataRi) {}

    public function nama(): string
    {
        return 'riwayat-perjalanan';
    }

    public function judul(): string
    {
        return 'Riwayat Perjalanan Penyakit';
    }

    public function keterangan(): string
    {
        return 'Narasi Riwayat Penyakit Sekarang (ClinicalImpression), opsional.';
    }

    /** Ber-sidik (kirimSatuResourceBerSidik): isi EMR berubah sesudah terkirim → kartu kuning "Kirim Update" → PUT. */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['riwayatPerjalananId', 'riwayatPerjalananSidik'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $dataKunjunganRi = $konteks->dataKunjungan;
        $narasiPerjalanan = AnamnesaRi::riwayatPenyakitSekarang($dataKunjunganRi);
        if ($narasiPerjalanan === '') {
            return HasilKirim::dilewati('Riwayat Penyakit Sekarang belum diisi di Pengkajian Dokter (opsional) — dilewati.');
        }
        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDpjp = $this->sumberDataRi->ihsDokter($dataKunjunganRi) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong — lengkapi di master dokter.');

        $tanggalMasukRiIso = $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)')->toIso8601String();
        $statusKirimRiwayatPerjalanan = $this->kirimSatuResourceBerSidik((string) $konteks->satuSehat('riwayatPerjalananId', ''), $konteks->satuSehat('riwayatPerjalananSidik'), [
            'patientId'   => $ihsPasien,
            'encounterId' => $encounterId,
            'assessorId'  => $ihsDpjp,
            'effective'   => $tanggalMasukRiIso,
            'date'        => $tanggalMasukRiIso,
            'code'        => ['system' => 'http://snomed.info/sct', 'code' => '312850006', 'display' => 'H/O: Disorder'],
            'summary'     => $narasiPerjalanan,
        ],
            fn(array $payloadRiwayatPerjalanan) => $this->createClinicalImpression($payloadRiwayatPerjalanan),
            fn(string $idRiwayatPerjalanan, string $sidikRiwayatPerjalanan) => $konteks->simpan(['riwayatPerjalananId' => $idRiwayatPerjalanan, 'riwayatPerjalananSidik' => $sidikRiwayatPerjalanan]));

        return $this->hasilKirimSatuResource($statusKirimRiwayatPerjalanan, 'Riwayat perjalanan penyakit');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Riwayat Penyakit Sekarang belum diisi di Pengkajian Dokter RI (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $narasiPerjalanan = AnamnesaRi::riwayatPenyakitSekarang($konteks->dataKunjungan);

        return $narasiPerjalanan === '' ? [] : [['label' => 'Narasi', 'nilai' => mb_strimwidth($narasiPerjalanan, 0, 120, '…'), 'ket' => 'SNOMED 312850006 H/O: Disorder']];
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $terkirim = !empty($konteks->satuSehat('riwayatPerjalananId'));

        return new KeadaanKartu(
            terkirim: $terkirim,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $terkirim ? 'Terkirim' : 'Kirim',
            catatanList: $terkirim ? [KeadaanKartu::catatan('1/1 terkirim', 'sukses')] : [],
        );
    }
}
