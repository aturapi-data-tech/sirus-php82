<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 6. Rencana → NutritionOrder (instruksi gizi / diet, free-text)
// │ Jalur       : RI
// │ Arah data   : datadaftarri_json.pengkajianDokter.rencana.diet (teks) · pengkajianDokter.tandaTanganDokter.jamDokterPengkaji
// │               (dateTime, cadangan entryDate)
// │ Menunjuk ke : Patient · Encounter RI · Practitioner (orderer = DPJP, wajib)
// │ Urutan kirim: sesudah Encounter
// │ Simpan key  : satusehat.nutritionOrderId
// │ Dipakai oleh: kartu umum (jalur RI)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-diet (2026-12-20), payload sama. MVP text-only:
// │               oralDiet.type.text + instruction (tanpa coding SNOMED; upgrade nanti lewat master diet ber-SNOMED →
// │               dietCode). Satu resource, sudah ada id → tidak dikirim lagi (tanpa sidik, seperti langkah satu resource lain).
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\NutritionOrderTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;

/** Instruksi diet RI dari Pengkajian Dokter (Rencana) → satu NutritionOrder. */
class DietRi extends LangkahKirim
{
    use NutritionOrderTrait;

    public function __construct(protected SumberDataRi $sumberDataRi) {}

    public function nama(): string
    {
        return 'diet';
    }

    public function judul(): string
    {
        return 'Diet (Nutrition Order)';
    }

    public function keterangan(): string
    {
        return 'Instruksi gizi dari Pengkajian Dokter. Text-only (tanpa kode SNOMED).';
    }

    /** Ber-sidik (kirimSatuResourceBerSidik): isi EMR berubah sesudah terkirim → kartu kuning "Kirim Update" → PUT. */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['nutritionOrderId', 'nutritionOrderSidik'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $dataKunjunganRi = $konteks->dataKunjungan;
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();

        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDpjp = $this->sumberDataRi->ihsDokter($dataKunjunganRi) ?: throw new \DomainException('IHS DPJP (dr_uuid) kosong — lengkapi di master dokter.');
        $teksDiet = $this->teksDiet($dataKunjunganRi) ?: throw new \DomainException('Diet belum diisi di Pengkajian Dokter (Rencana).');

        // Waktu instruksi = jam TTD dokter pengkaji (diet ditulis di Pengkajian Dokter); cadangan tanggal masuk.
        $jamDokterPengkaji = trim((string) ($dataKunjunganRi['pengkajianDokter']['tandaTanganDokter']['jamDokterPengkaji'] ?? ''));
        $waktuInstruksi = $jamDokterPengkaji !== ''
            ? $this->sumberDataRi->tanggal($jamDokterPengkaji, 'Jam TTD dokter pengkaji')
            : $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)');

        $statusKirimDiet = $this->kirimSatuResourceBerSidik((string) $konteks->satuSehat('nutritionOrderId', ''), $konteks->satuSehat('nutritionOrderSidik'), [
            'patientId'   => $ihsPasien,
            'encounterId' => $encounterId,
            'ordererId'   => $ihsDpjp,
            'dietText'    => $teksDiet,
            'instruction' => $teksDiet,
            'dateTime'    => $waktuInstruksi->toIso8601String(),
        ],
            fn(array $payloadDiet) => $this->createNutritionOrder($payloadDiet),
            fn(string $idDiet, string $sidikDiet) => $konteks->simpan(['nutritionOrderId' => $idDiet, 'nutritionOrderSidik' => $sidikDiet]));

        return $this->hasilKirimSatuResource($statusKirimDiet, 'Instruksi gizi (diet)');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Diet belum diisi di Pengkajian Dokter (Rencana) — Kirim akan ditolak.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $teksDiet = $this->teksDiet($konteks->dataKunjungan);
        if ($teksDiet === '') {
            return [];
        }

        return [
            ['label' => 'Instruksi diet', 'nilai' => $teksDiet, 'ket' => 'dikirim sebagai NutritionOrder free-text — belum ber-SNOMED'],
        ];
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $terkirim = !empty($konteks->satuSehat('nutritionOrderId'));
        $adaDiet = $this->teksDiet($konteks->dataKunjungan) !== '';

        $catatanList = [];
        if (!$adaDiet && !$terkirim) {
            $catatanList[] = KeadaanKartu::catatan('Diet belum diisi.', 'peringatan');
        }
        if ($terkirim) {
            $catatanList[] = KeadaanKartu::catatan('terkirim', 'sukses');
        }

        return new KeadaanKartu(
            terkirim: $terkirim,
            // Kartu lama: tombol mati bila diet belum diisi.
            bisaDikirim: (bool) $konteks->satuSehat('encounterId') && ($adaDiet || $terkirim),
            labelTombol: $terkirim ? 'Terkirim' : 'Kirim',
            catatanList: $catatanList,
        );
    }

    private function teksDiet(array $dataKunjunganRi): string
    {
        return trim((string) ($dataKunjunganRi['pengkajianDokter']['rencana']['diet'] ?? ''));
    }
}
