<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Condition (problem-list-item, kondisi saat pulang SNOMED)
// │ Jalur       : RJ
// │ Arah data   : perencanaan.kondisiPulang.kondisiPulang → C09ConditionKondisiPulang ·
// │               taskIdPelayanan.taskId7 → taskId5 → rjDate (waktu)
// │ Menunjuk ke : Patient · Encounter · Practitioner (dokter, bila IHS-nya ada)
// │ Urutan kirim: sesudah rencana-tindak-lanjut, sebelum encounter-selesai
// │ Simpan key  : satusehat.kondisiPulangId
// │ Dipakai oleh: kartu umum
// │ Catatan     : Playbook RJ bab 25, WAJIB. Kode tetap dari C09ConditionKondisiPulang (tanpa coding).
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ConditionTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Support\Terminologi\C09ConditionKondisiPulang;

/** Kondisi saat meninggalkan fasyankes RJ: satu Condition. Sudah ada id → tidak dikirim lagi. */
class KondisiPulangRj extends LangkahKirim
{
    use ConditionTrait;

    public function __construct(private SumberDataRj $sumberDataRj) {}

    public function nama(): string
    {
        return 'kondisi-pulang';
    }

    public function judul(): string
    {
        return 'Kondisi Pulang';
    }

    public function keterangan(): string
    {
        return 'Kondisi saat meninggalkan fasyankes (SNOMED CT), wajib.';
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

        $dataKunjunganRj = $konteks->dataKunjungan;
        $labelKondisi = $this->labelKondisi($dataKunjunganRj);
        $kodeKondisi = C09ConditionKondisiPulang::kode($labelKondisi)
            ?? throw new \DomainException('Kondisi Saat Pulang belum diisi di Perencanaan EMR (wajib utk Satu Sehat).');

        $ihsPasien = $this->sumberDataRj->ihsPasien($dataKunjunganRj) ?: throw new \DomainException('Patient IHS Number kosong.');

        // Waktu = jam layanan berakhir (task 7 → task 5), sama dengan finish Encounter; cadangan jam daftar.
        $taskIdPelayanan = $dataKunjunganRj['taskIdPelayanan'] ?? [];
        $waktuSelesai = trim((string) ($taskIdPelayanan['taskId7'] ?? '')) ?: trim((string) ($taskIdPelayanan['taskId5'] ?? ''))
            ?: (string) ($dataKunjunganRj['rjDate'] ?? '');

        $statusKirimKondisiPulang = $this->kirimSatuResourceBerSidik((string) $konteks->satuSehat('kondisiPulangId', ''), $konteks->satuSehat('kondisiPulangSidik'), [
            'patientId'      => $ihsPasien,
            'encounterId'    => $encounterId,
            'snomedCode'     => $kodeKondisi['code'],
            'snomedDisplay'  => $kodeKondisi['display'],
            'teks'           => $labelKondisi,
            'waktuIso'       => $this->sumberDataRj->tanggal($waktuSelesai, 'Jam selesai layanan')->toIso8601String(),
            'practitionerId' => $this->sumberDataRj->ihsDokter($dataKunjunganRj),
        ],
            fn(array $payloadKondisiPulang) => $this->createKondisiPulang($payloadKondisiPulang),
            fn(string $idKondisiPulang, string $sidikKondisiPulang) => $konteks->simpan(['kondisiPulangId' => $idKondisiPulang, 'kondisiPulangSidik' => $sidikKondisiPulang]));

        return $this->hasilKirimSatuResource($statusKirimKondisiPulang, 'Kondisi pulang');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Kondisi Saat Pulang belum diisi di Perencanaan EMR — Kirim akan ditolak.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $labelKondisi = $this->labelKondisi($konteks->dataKunjungan);
        $kodeKondisi = C09ConditionKondisiPulang::kode($labelKondisi);

        return [
            ['label' => 'Kondisi saat pulang', 'nilai' => $labelKondisi ?: '(belum diisi — Kirim akan ditolak)',
             'ket' => $kodeKondisi !== null ? 'SNOMED ' . $kodeKondisi['code'] . ' ' . $kodeKondisi['display'] : ''],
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

    private function labelKondisi(array $dataDaftarPoliRJ): string
    {
        return trim((string) ($dataDaftarPoliRJ['perencanaan']['kondisiPulang']['kondisiPulang'] ?? ''));
    }
}
