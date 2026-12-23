<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → ClinicalImpression (riwayat perjalanan penyakit, SNOMED 312850006 H/O: Disorder)
// │               — Playbook RJ bab 6, disamakan dgn alur apikesehatan.com (status completed, summary = narasi)
// │ Jalur       : RJ
// │ Arah data   : anamnesa.riwayatPenyakitSekarangUmum.riwayatPenyakitSekarangUmum (teks, tanpa isian baru)
// │               + rjDate (effective/date) + dr_uuid (assessor)
// │ Menunjuk ke : Patient · Encounter · Practitioner (assessor)
// │ Urutan kirim: sesudah riwayat-pengobatan
// │ Simpan key  : satusehat.riwayatPerjalananId
// │ Dipakai oleh: kartu umum
// │ Catatan     : OPSIONAL — teks kosong = dilewati.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ClinicalImpressionTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;

/** Riwayat perjalanan penyakit RJ: satu ClinicalImpression per kunjungan; sudah ada id → tidak dikirim ulang. */
class RiwayatPerjalananRj extends LangkahKirim
{
    use ClinicalImpressionTrait;

    public function __construct(private SumberDataRj $sumberDataRj) {}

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
        return 'Narasi perjalanan penyakit (ClinicalImpression), opsional.';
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
        $narasi = $this->narasi($konteks->dataKunjungan);
        if ($narasi === '') {
            return HasilKirim::dilewati('Riwayat Penyakit Sekarang belum diisi di anamnesa (opsional) — dilewati.');
        }
        $ihsPasien = $this->sumberDataRj->ihsPasien($konteks->dataKunjungan) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDokter = $this->sumberDataRj->ihsDokter($konteks->dataKunjungan) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong — lengkapi di master dokter.');

        $tanggalIso = $this->sumberDataRj->tanggal((string) ($konteks->dataKunjungan['rjDate'] ?? ''), 'Tanggal kunjungan')->toIso8601String();
        $statusKirimRiwayatPerjalanan = $this->kirimSatuResourceBerSidik((string) $konteks->satuSehat('riwayatPerjalananId', ''), $konteks->satuSehat('riwayatPerjalananSidik'), [
            'patientId'   => $ihsPasien,
            'encounterId' => $encounterId,
            'assessorId'  => $ihsDokter,
            'effective'   => $tanggalIso,
            'date'        => $tanggalIso,
            'code'        => ['system' => 'http://snomed.info/sct', 'code' => '312850006', 'display' => 'H/O: Disorder'],
            'summary'     => $narasi,
        ],
            fn(array $payloadRiwayatPerjalanan) => $this->createClinicalImpression($payloadRiwayatPerjalanan),
            fn(string $idRiwayatPerjalanan, string $sidikRiwayatPerjalanan) => $konteks->simpan(['riwayatPerjalananId' => $idRiwayatPerjalanan, 'riwayatPerjalananSidik' => $sidikRiwayatPerjalanan]));

        return $this->hasilKirimSatuResource($statusKirimRiwayatPerjalanan, 'Riwayat perjalanan penyakit');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Riwayat Penyakit Sekarang belum diisi di anamnesa EMR (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $narasi = $this->narasi($konteks->dataKunjungan);

        return $narasi === '' ? [] : [['label' => 'Narasi', 'nilai' => mb_strimwidth($narasi, 0, 120, '…'), 'ket' => 'SNOMED 312850006 H/O: Disorder']];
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

    /** Teks Riwayat Penyakit Sekarang di anamnesa EMR. */
    private function narasi(array $dataDaftarPoliRJ): string
    {
        return trim((string) ($dataDaftarPoliRJ['anamnesa']['riwayatPenyakitSekarangUmum']['riwayatPenyakitSekarangUmum'] ?? ''));
    }
}
