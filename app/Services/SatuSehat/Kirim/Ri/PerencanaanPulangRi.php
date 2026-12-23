<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 6. Rencana → CarePlan rencana pemulangan (category 736372004 Discharge care plan)
// │ Jalur       : RI
// │ Arah data   : perencanaan.dischargePlanning.pelayananBerkelanjutan.pelayananBerkelanjutanData[] → activity
// │               ServiceRequest · penggunaanAlatBantu.penggunaanAlatBantuData[] → activity DeviceRequest
// │               (snomedCode per entri, lihat DischargePlanningOptions) · ket* → description naratif ·
// │               entryDate (created) · exitDate (period.end, bila sudah pulang)
// │ Menunjuk ke : Patient · Encounter RI · Practitioner (author = DPJP, bila IHS-nya ada)
// │ Urutan kirim: sesudah Encounter
// │ Simpan key  : satusehat.perencanaanPulangId
// │ Dipakai oleh: kartu umum (jalur RI)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-perencanaan-pulang (2026-12-20), payload sama (Playbook RI
// │               bab 22b, alur Rawat Inap apikesehatan.com). OPSIONAL — kedua bagian "Tidak Ada" / kosong = dilewati.
// │               Satu resource, sudah ada id → tidak dikirim lagi (tanpa sidik, sama PerencanaanPulangUgd).
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\CarePlanTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;

/** Rencana pemulangan RI: satu CarePlan dari form Discharge Planning. Sudah ada id → tidak dikirim lagi. */
class PerencanaanPulangRi extends LangkahKirim
{
    use CarePlanTrait;

    public function __construct(protected SumberDataRi $sumberDataRi) {}

    public function nama(): string
    {
        return 'perencanaan-pulang';
    }

    public function judul(): string
    {
        return 'Perencanaan Pemulangan';
    }

    public function keterangan(): string
    {
        return 'Discharge Planning (CarePlan) — pelayanan berkelanjutan & alat bantu, opsional.';
    }

    /** Ber-sidik (kirimSatuResourceBerSidik): isi EMR berubah sesudah terkirim → kartu kuning "Kirim Update" → PUT. */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['perencanaanPulangId', 'perencanaanPulangSidik'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();

        $dataKunjunganRi = $konteks->dataKunjungan;
        $rencanaPulangRi = $this->rencanaPulangRi($dataKunjunganRi);
        if ($rencanaPulangRi === null) {
            return HasilKirim::dilewati('Discharge Planning belum berisi rencana (opsional) — dilewati.');
        }

        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');
        $tanggalKeluar = trim((string) ($dataKunjunganRi['exitDate'] ?? ''));

        $statusKirimPerencanaanPulang = $this->kirimSatuResourceBerSidik((string) $konteks->satuSehat('perencanaanPulangId', ''), $konteks->satuSehat('perencanaanPulangSidik'), [
            'patientId'   => $ihsPasien,
            'encounterId' => $encounterId,
            // Kartu lama: dr_uuid DPJP, kosong → CarePlan tanpa author (builder).
            'authorId'    => $this->sumberDataRi->ihsDokter($dataKunjunganRi),
            'created'     => $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)')->toIso8601String(),
            'description' => $rencanaPulangRi['description'],
            'periodEnd'   => $tanggalKeluar !== '' ? $this->sumberDataRi->tanggal($tanggalKeluar, 'Tanggal keluar rawat inap (exit_date)')->toIso8601String() : null,
            'aktivitas'   => $rencanaPulangRi['aktivitas'],
        ],
            fn(array $payloadPerencanaanPulang) => $this->createCarePlanPemulangan($payloadPerencanaanPulang),
            fn(string $idPerencanaanPulang, string $sidikPerencanaanPulang) => $konteks->simpan(['perencanaanPulangId' => $idPerencanaanPulang, 'perencanaanPulangSidik' => $sidikPerencanaanPulang]));

        return $this->hasilKirimSatuResource($statusKirimPerencanaanPulang, 'Perencanaan pemulangan');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Discharge Planning belum berisi pelayanan berkelanjutan / alat bantu (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $rencanaPulangRi = $this->rencanaPulangRi($konteks->dataKunjungan);
        if ($rencanaPulangRi === null) {
            return [];
        }
        $pratinjauPerencanaanPulangList = array_map(fn($aktivitasPulang) => [
            'label' => $aktivitasPulang['kind'] === 'ServiceRequest' ? 'Pelayanan berkelanjutan' : 'Alat bantu',
            'nilai' => $aktivitasPulang['text'],
            'ket' => isset($aktivitasPulang['code']['code']) ? 'SNOMED ' . $aktivitasPulang['code']['code'] : 'teks (tanpa kode)',
        ], $rencanaPulangRi['aktivitas']);

        return $pratinjauPerencanaanPulangList !== []
            ? $pratinjauPerencanaanPulangList
            : [['label' => 'Rencana', 'nilai' => $rencanaPulangRi['description'], 'ket' => 'naratif']];
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $terkirim = !empty($konteks->satuSehat('perencanaanPulangId'));

        return new KeadaanKartu(
            terkirim: $terkirim,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $terkirim ? 'Terkirim' : 'Kirim',
            catatanList: $terkirim ? [KeadaanKartu::catatan('terkirim', 'sukses')] : [],
        );
    }

    /**
     * Rencana pemulangan dari form Discharge Planning — sumber tunggal pratinjau & kirim (sama persis dgn kartu lama).
     *
     * @return array{description: string, aktivitas: list<array>}|null null = tak ada rencana (kedua bagian Tidak Ada)
     */
    private function rencanaPulangRi(array $dataKunjunganRi): ?array
    {
        $dischargePlanning = $dataKunjunganRi['perencanaan']['dischargePlanning'] ?? [];
        $pelayananBerkelanjutan = (array) ($dischargePlanning['pelayananBerkelanjutan'] ?? []);
        $penggunaanAlatBantu = (array) ($dischargePlanning['penggunaanAlatBantu'] ?? []);
        $aktivitasList = [];
        $kalimatList = [];

        foreach ((array) ($pelayananBerkelanjutan['pelayananBerkelanjutanData'] ?? []) as $entriPelayanan) {
            $namaPelayanan = trim(($entriPelayanan['jenisPelayanan'] ?? '') . (filled($entriPelayanan['ketJenis'] ?? null) ? ' (' . $entriPelayanan['ketJenis'] . ')' : ''));
            $teksPelayanan = trim($namaPelayanan . (filled($entriPelayanan['tempatFasyankes'] ?? null) ? ' di ' . $entriPelayanan['tempatFasyankes'] : ''));
            $aktivitasList[] = ['kind' => 'ServiceRequest', 'text' => $teksPelayanan, 'tanggal' => trim((string) ($entriPelayanan['tglRencana'] ?? '')) ?: null,
                'code' => filled($entriPelayanan['snomedCode'] ?? null) ? ['system' => 'http://snomed.info/sct', 'code' => $entriPelayanan['snomedCode'], 'display' => $entriPelayanan['snomedDisplay'] ?? ''] : []];
            $kalimatList[] = 'Pelayanan berkelanjutan: ' . $teksPelayanan . (filled($entriPelayanan['tglRencana'] ?? null) ? ', rencana ' . $entriPelayanan['tglRencana'] : '') . '.';
        }
        foreach ((array) ($penggunaanAlatBantu['penggunaanAlatBantuData'] ?? []) as $entriAlatBantu) {
            $teksAlatBantu = trim(($entriAlatBantu['jenisAlat'] ?? '') . (filled($entriAlatBantu['ketAlat'] ?? null) ? ' (' . $entriAlatBantu['ketAlat'] . ')' : ''));
            $aktivitasList[] = ['kind' => 'DeviceRequest', 'text' => $teksAlatBantu, 'tanggal' => null,
                'code' => filled($entriAlatBantu['snomedCode'] ?? null) ? ['system' => 'http://snomed.info/sct', 'code' => $entriAlatBantu['snomedCode'], 'display' => $entriAlatBantu['snomedDisplay'] ?? ''] : []];
            $kalimatList[] = 'Alat bantu: ' . $teksAlatBantu . (filled($entriAlatBantu['sumberAlat'] ?? null) ? ', ' . strtolower($entriAlatBantu['sumberAlat']) : '') . (filled($entriAlatBantu['durasi'] ?? null) ? ', ' . $entriAlatBantu['durasi'] : '') . '.';
        }
        foreach ([$pelayananBerkelanjutan['ketPelayananBerkelanjutan'] ?? '', $penggunaanAlatBantu['ketPenggunaanAlatBantu'] ?? ''] as $keteranganRencana) {
            if (trim((string) $keteranganRencana) !== '') {
                $kalimatList[] = trim((string) $keteranganRencana);
            }
        }

        return $kalimatList === [] ? null : ['description' => implode(' ', $kalimatList), 'aktivitas' => $aktivitasList];
    }
}
