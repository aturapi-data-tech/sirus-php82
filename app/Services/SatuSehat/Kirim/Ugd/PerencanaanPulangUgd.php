<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 6. Rencana → CarePlan rencana pemulangan (category 736372004 Discharge care plan)
// │ Jalur       : UGD
// │ Arah data   : perencanaan.dischargePlanning.pelayananBerkelanjutan.pelayananBerkelanjutanData[] → activity
// │               ServiceRequest · penggunaanAlatBantu.penggunaanAlatBantuData[] → activity DeviceRequest
// │               (snomedCode per entri, lihat DischargePlanningOptions) · ket* → description naratif ·
// │               rjDate (created) · taskIdPelayanan.taskId7 → perencanaan.pengkajianMedis.selesaiPemeriksaan (period.end)
// │ Menunjuk ke : Patient · Encounter · Practitioner (author = dokter UGD, bila IHS-nya ada)
// │ Urutan kirim: sesudah rencana-tindak-lanjut
// │ Simpan key  : satusehat.perencanaanPulangId (dibaca section Perencanaan Perawatan resume medis UGD)
// │ Dipakai oleh: kartu umum (jalur UGD)
// │ Catatan     : dipindah dari kartu Volt ugd/satu-sehat/⚡kirim-perencanaan-pulang (2026-12-20). Playbook IGD bab
// │               22, port kartu RI (RJ tak punya langkah ini). OPSIONAL — kedua bagian "Tidak Ada" / kosong =
// │               dilewati. Jam selesai belum tercatat → CarePlan tanpa period (UGD tak memakai task 5).
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\CarePlanTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;

/** Rencana pemulangan UGD: satu CarePlan dari form Discharge Planning. Sudah ada id → tidak dikirim lagi. */
class PerencanaanPulangUgd extends LangkahKirim
{
    use CarePlanTrait;

    public function __construct(private SumberDataUgd $sumberDataUgd) {}

    public function nama(): string
    {
        return 'perencanaan-pulang';
    }

    public function judul(): string
    {
        return 'Rencana Pemulangan';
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

        $dataKunjunganUgd = $konteks->dataKunjungan;
        $rencanaPulangUgd = $this->rencanaPulangUgd($dataKunjunganUgd);
        if ($rencanaPulangUgd === null) {
            return HasilKirim::dilewati('Discharge Planning di Perencanaan UGD belum berisi rencana (opsional) — dilewati.');
        }

        $ihsPasien = $this->sumberDataUgd->ihsPasien($dataKunjunganUgd) ?: throw new \DomainException('Patient IHS Number kosong.');

        // Akhir rencana = jam layanan UGD berakhir (pola finish Encounter UGD); belum ada → tanpa period.
        $waktuSelesaiUgd = $this->waktuSelesaiUgd($dataKunjunganUgd);

        $statusKirimPerencanaanPulang = $this->kirimSatuResourceBerSidik((string) $konteks->satuSehat('perencanaanPulangId', ''), $konteks->satuSehat('perencanaanPulangSidik'), [
            'patientId'   => $ihsPasien,
            'encounterId' => $encounterId,
            // Kartu lama: dr_uuid dokter UGD, kosong → CarePlan tanpa author (builder).
            'authorId'    => $this->sumberDataUgd->ihsDokter($dataKunjunganUgd),
            'created'     => $this->sumberDataUgd->tanggal((string) ($dataKunjunganUgd['rjDate'] ?? ''), 'Tanggal masuk UGD (rj_date)')->toIso8601String(),
            'description' => $rencanaPulangUgd['description'],
            'periodEnd'   => $waktuSelesaiUgd !== '' ? $this->sumberDataUgd->tanggal($waktuSelesaiUgd, 'Jam selesai layanan')->toIso8601String() : null,
            'aktivitas'   => $rencanaPulangUgd['aktivitas'],
        ],
            fn(array $payloadPerencanaanPulang) => $this->createCarePlanPemulangan($payloadPerencanaanPulang),
            fn(string $idPerencanaanPulang, string $sidikPerencanaanPulang) => $konteks->simpan(['perencanaanPulangId' => $idPerencanaanPulang, 'perencanaanPulangSidik' => $sidikPerencanaanPulang]));

        return $this->hasilKirimSatuResource($statusKirimPerencanaanPulang, 'Rencana pemulangan');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Discharge Planning di Perencanaan UGD belum berisi pelayanan berkelanjutan / alat bantu (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $rencanaPulangUgd = $this->rencanaPulangUgd($konteks->dataKunjungan);
        if ($rencanaPulangUgd === null) {
            return [];
        }
        $pratinjauPerencanaanPulangUgdList = array_map(fn($aktivitasPulang) => [
            'label' => $aktivitasPulang['kind'] === 'ServiceRequest' ? 'Pelayanan berkelanjutan' : 'Alat bantu',
            'nilai' => $aktivitasPulang['text'],
            'ket' => isset($aktivitasPulang['code']['code']) ? 'SNOMED ' . $aktivitasPulang['code']['code'] : 'teks (tanpa kode)',
        ], $rencanaPulangUgd['aktivitas']);

        return $pratinjauPerencanaanPulangUgdList !== []
            ? $pratinjauPerencanaanPulangUgdList
            : [['label' => 'Rencana', 'nilai' => $rencanaPulangUgd['description'], 'ket' => 'naratif']];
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
    private function rencanaPulangUgd(array $dataKunjunganUgd): ?array
    {
        $dischargePlanning = $dataKunjunganUgd['perencanaan']['dischargePlanning'] ?? [];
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

    /** Jam layanan UGD berakhir: task 7 → Selesai Pemeriksaan (UGD tak memakai task 5). '' = belum tercatat. */
    private function waktuSelesaiUgd(array $dataKunjunganUgd): string
    {
        return trim((string) ($dataKunjunganUgd['taskIdPelayanan']['taskId7'] ?? ''))
            ?: trim((string) ($dataKunjunganUgd['perencanaan']['pengkajianMedis']['selesaiPemeriksaan'] ?? ''));
    }
}
