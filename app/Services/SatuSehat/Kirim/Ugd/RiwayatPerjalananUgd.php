<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → ClinicalImpression (riwayat perjalanan penyakit, SNOMED 312850006 H/O: Disorder)
// │               — Playbook IGD bab 8b (port RJ bab 6), status completed, summary = narasi
// │ Jalur       : UGD
// │ Arah data   : datadaftarugd_json.anamnesa.riwayatPenyakitSekarangUmum.riwayatPenyakitSekarangUmum (teks)
// │               + rjDate (effective/date) + drId → dr_uuid (assessor)
// │ Menunjuk ke : Patient · Encounter · Practitioner (assessor)
// │ Urutan kirim: sesudah riwayat-pengobatan
// │ Simpan key  : satusehat.riwayatPerjalananId
// │ Dipakai oleh: kartu umum (jalur UGD)
// │ Catatan     : dipindah dari kartu Volt ugd/satu-sehat/⚡kirim-riwayat-perjalanan (2026-12-20), logika sama.
// │               OPSIONAL — teks kosong = dilewati.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ClinicalImpressionTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;

/** Riwayat perjalanan penyakit UGD: satu ClinicalImpression per kunjungan; sudah ada id → tidak dikirim ulang. */
class RiwayatPerjalananUgd extends LangkahKirim
{
    use ClinicalImpressionTrait;

    public function __construct(private SumberDataUgd $sumberDataUgd) {}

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

    public function keyMilik(): array
    {
        return ['riwayatPerjalananId'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        if (!empty($konteks->satuSehat('riwayatPerjalananId'))) {
            return HasilKirim::sudahTerkirim('Riwayat perjalanan penyakit sudah pernah dikirim.');
        }
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $narasiPerjalananUgd = $this->narasiPerjalananUgd($dataKunjunganUgd);
        if ($narasiPerjalananUgd === '') {
            return HasilKirim::dilewati('Riwayat Penyakit Sekarang belum diisi di anamnesa (opsional) — dilewati.');
        }
        $ihsPasien = $this->sumberDataUgd->ihsPasien($dataKunjunganUgd) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDokter = $this->sumberDataUgd->ihsDokter($dataKunjunganUgd) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong — lengkapi di master dokter.');

        $tanggalMasukUgdIso = $this->sumberDataUgd->tanggal((string) ($dataKunjunganUgd['rjDate'] ?? ''), 'Tanggal masuk UGD (rj_date)')->toIso8601String();
        $responsRiwayatPerjalanan = $this->createClinicalImpression([
            'patientId'   => $ihsPasien,
            'encounterId' => $encounterId,
            'assessorId'  => $ihsDokter,
            'effective'   => $tanggalMasukUgdIso,
            'date'        => $tanggalMasukUgdIso,
            'code'        => ['system' => 'http://snomed.info/sct', 'code' => '312850006', 'display' => 'H/O: Disorder'],
            'summary'     => $narasiPerjalananUgd,
        ]);
        $riwayatPerjalananId = (string) ($responsRiwayatPerjalanan['id'] ?? '')
            ?: throw new \RuntimeException('Riwayat perjalanan penyakit gagal: respons tanpa id.');

        $konteks->simpan(['riwayatPerjalananId' => $riwayatPerjalananId]);

        return HasilKirim::sukses('Riwayat perjalanan penyakit berhasil dikirim.');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Riwayat Penyakit Sekarang belum diisi di anamnesa EMR (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $narasiPerjalananUgd = $this->narasiPerjalananUgd($konteks->dataKunjungan);

        return $narasiPerjalananUgd === '' ? [] : [['label' => 'Narasi', 'nilai' => mb_strimwidth($narasiPerjalananUgd, 0, 120, '…'), 'ket' => 'SNOMED 312850006 H/O: Disorder']];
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

    /** Teks Riwayat Penyakit Sekarang di anamnesa EMR UGD. */
    private function narasiPerjalananUgd(array $dataKunjunganUgd): string
    {
        return trim((string) ($dataKunjunganUgd['anamnesa']['riwayatPenyakitSekarangUmum']['riwayatPenyakitSekarangUmum'] ?? ''));
    }
}
