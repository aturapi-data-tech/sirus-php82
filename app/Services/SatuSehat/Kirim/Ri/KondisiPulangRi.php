<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Condition (problem-list-item, kondisi saat meninggalkan RS, SNOMED)
// │ Jalur       : RI
// │ Arah data   : perencanaan.kondisiPulang.kondisiPulang → C09ConditionKondisiPulang ·
// │               exitDate → entryDate (waktu, sama dengan finish Encounter RI)
// │ Menunjuk ke : Patient · Encounter · Practitioner DPJP (recorder, bila IHS-nya ada)
// │ Urutan kirim: sebelum encounter-selesai
// │ Simpan key  : satusehat.kondisiPulangId (dibaca resume medis RI)
// │ Dipakai oleh: kartu umum (jalur RI)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-kondisi-pulang (2026-12-20), logika & payload sama.
// │               Playbook RI bab 26 (port RJ 25), WAJIB. Kode tetap dari C09ConditionKondisiPulang (tanpa coding).
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ConditionTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\Terminologi\C09ConditionKondisiPulang;

/** Kondisi saat meninggalkan rumah sakit (RI): satu Condition. Sudah ada id → tidak dikirim lagi. */
class KondisiPulangRi extends LangkahKirim
{
    use ConditionTrait;

    public function __construct(protected SumberDataRi $sumberDataRi) {}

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

    /** Ber-sidik (kirimSatuResourceBerSidik): isi EMR berubah sesudah terkirim → kartu kuning "Kirim Update" → PUT. */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['kondisiPulangId', 'kondisiPulangSidik'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();

        $dataKunjunganRi = $konteks->dataKunjungan;
        $labelKondisiPulang = $this->labelKondisiPulang($dataKunjunganRi);
        $kodeKondisiPulang = C09ConditionKondisiPulang::kode($labelKondisiPulang)
            ?? throw new \DomainException('Kondisi Saat Keluar belum diisi di Perencanaan EMR (wajib utk Satu Sehat).');

        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');

        // Waktu = tanggal pulang rawat inap (exitDate), sama dengan finish Encounter RI; cadangan tanggal masuk.
        $waktuPulangRi = (string) (($dataKunjunganRi['exitDate'] ?? '') ?: ($dataKunjunganRi['entryDate'] ?? ''));

        $statusKirimKondisiPulang = $this->kirimSatuResourceBerSidik((string) $konteks->satuSehat('kondisiPulangId', ''), $konteks->satuSehat('kondisiPulangSidik'), [
            'patientId'      => $ihsPasien,
            'encounterId'    => $encounterId,
            'snomedCode'     => $kodeKondisiPulang['code'],
            'snomedDisplay'  => $kodeKondisiPulang['display'],
            'teks'           => $labelKondisiPulang,
            'waktuIso'       => $this->sumberDataRi->tanggal($waktuPulangRi, 'Tanggal pulang rawat inap (exit_date)')->toIso8601String(),
            'practitionerId' => $this->sumberDataRi->ihsDokter($dataKunjunganRi),
        ],
            fn(array $payloadKondisiPulang) => $this->createKondisiPulang($payloadKondisiPulang),
            fn(string $idKondisiPulang, string $sidikKondisiPulang) => $konteks->simpan(['kondisiPulangId' => $idKondisiPulang, 'kondisiPulangSidik' => $sidikKondisiPulang]));

        return $this->hasilKirimSatuResource($statusKirimKondisiPulang, 'Kondisi saat keluar');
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

    private function labelKondisiPulang(array $dataKunjunganRi): string
    {
        return trim((string) ($dataKunjunganRi['perencanaan']['kondisiPulang']['kondisiPulang'] ?? ''));
    }
}
