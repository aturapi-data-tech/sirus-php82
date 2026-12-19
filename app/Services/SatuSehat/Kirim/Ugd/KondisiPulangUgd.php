<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Condition (problem-list-item, kondisi saat meninggalkan RS, SNOMED)
// │ Jalur       : UGD
// │ Arah data   : perencanaan.kondisiPulang.kondisiPulang → C09ConditionKondisiPulang ·
// │               taskIdPelayanan.taskId7 → perencanaan.pengkajianMedis.selesaiPemeriksaan → rjDate (waktu)
// │ Menunjuk ke : Patient · Encounter · Practitioner (dokter UGD, bila IHS-nya ada)
// │ Urutan kirim: sesudah perencanaan-pulang, sebelum encounter-selesai
// │ Simpan key  : satusehat.kondisiPulangId (dibaca resume medis UGD)
// │ Dipakai oleh: kartu umum (jalur UGD)
// │ Catatan     : dipindah dari kartu Volt ugd/satu-sehat/⚡kirim-kondisi-pulang (2026-12-20). Playbook IGD bab 25,
// │               WAJIB. Kode tetap dari C09ConditionKondisiPulang (tanpa coding). Waktu sama dengan finish
// │               Encounter UGD — UGD TIDAK memakai task 5.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ConditionTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\Terminologi\C09ConditionKondisiPulang;

/** Kondisi saat meninggalkan rumah sakit (UGD): satu Condition. Sudah ada id → tidak dikirim lagi. */
class KondisiPulangUgd extends LangkahKirim
{
    use ConditionTrait;

    public function __construct(private SumberDataUgd $sumberDataUgd) {}

    public function nama(): string
    {
        return 'kondisi-pulang';
    }

    public function judul(): string
    {
        return 'Kondisi Saat Keluar';
    }

    public function keterangan(): string
    {
        return 'Kondisi saat meninggalkan rumah sakit (SNOMED CT), wajib.';
    }

    public function keyMilik(): array
    {
        return ['kondisiPulangId'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        if (!empty($konteks->satuSehat('kondisiPulangId'))) {
            return HasilKirim::sudahTerkirim('Kondisi saat keluar sudah pernah dikirim.');
        }

        $dataKunjunganUgd = $konteks->dataKunjungan;
        $labelKondisiPulang = $this->labelKondisiPulang($dataKunjunganUgd);
        $kodeKondisiPulang = C09ConditionKondisiPulang::kode($labelKondisiPulang)
            ?? throw new \DomainException('Kondisi Saat Keluar belum diisi di Perencanaan EMR (wajib utk Satu Sehat).');

        $ihsPasien = $this->sumberDataUgd->ihsPasien($dataKunjunganUgd) ?: throw new \DomainException('Patient IHS Number kosong.');

        // Waktu = jam layanan berakhir, sama dengan finish Encounter UGD: task 7 → "Selesai Pemeriksaan"
        // (UGD tak memakai task 5); cadangan jam masuk UGD.
        $waktuSelesaiUgd = trim((string) ($dataKunjunganUgd['taskIdPelayanan']['taskId7'] ?? ''))
            ?: trim((string) ($dataKunjunganUgd['perencanaan']['pengkajianMedis']['selesaiPemeriksaan'] ?? ''))
            ?: (string) ($dataKunjunganUgd['rjDate'] ?? '');

        $responsKondisiPulang = $this->createKondisiPulang([
            'patientId'      => $ihsPasien,
            'encounterId'    => $encounterId,
            'snomedCode'     => $kodeKondisiPulang['code'],
            'snomedDisplay'  => $kodeKondisiPulang['display'],
            'teks'           => $labelKondisiPulang,
            'waktuIso'       => $this->sumberDataUgd->tanggal($waktuSelesaiUgd, 'Jam selesai layanan')->toIso8601String(),
            'practitionerId' => $this->sumberDataUgd->ihsDokter($dataKunjunganUgd),
        ]);
        $kondisiPulangId = (string) ($responsKondisiPulang['id'] ?? '') ?: throw new \RuntimeException('Kondisi saat keluar gagal: respons tanpa id.');

        $konteks->simpan(['kondisiPulangId' => $kondisiPulangId]);

        return HasilKirim::sukses('Kondisi saat keluar berhasil dikirim.');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Kondisi Saat Keluar belum diisi di Perencanaan EMR — Kirim akan ditolak.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $labelKondisiPulang = $this->labelKondisiPulang($konteks->dataKunjungan);
        $kodeKondisiPulang = C09ConditionKondisiPulang::kode($labelKondisiPulang);

        return [
            ['label' => 'Kondisi saat keluar', 'nilai' => $labelKondisiPulang ?: '(belum diisi — Kirim akan ditolak)',
             'ket' => $kodeKondisiPulang !== null ? 'SNOMED ' . $kodeKondisiPulang['code'] . ' ' . $kodeKondisiPulang['display'] : ''],
        ];
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $terkirim = !empty($konteks->satuSehat('kondisiPulangId'));

        return new KeadaanKartu(
            terkirim: $terkirim,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $terkirim ? 'Terkirim' : 'Kirim',
            catatanList: $terkirim ? [KeadaanKartu::catatan('terkirim', 'sukses')] : [],
        );
    }

    private function labelKondisiPulang(array $dataKunjunganUgd): string
    {
        return trim((string) ($dataKunjunganUgd['perencanaan']['kondisiPulang']['kondisiPulang'] ?? ''));
    }
}
