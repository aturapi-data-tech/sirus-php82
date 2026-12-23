<?php

namespace App\Services\SatuSehat\Kirim;

use App\Services\SatuSehat\HasilKirim;

/**
 * Sidik Encounter AWAL (EncounterRj / EncounterUgd) — keputusan user 2026-12-23: koreksi dokter, poli, jam datang,
 * jam triase, jam masuk ruang sesudah Encounter terkirim dikirim lewat KIRIM MANUAL saja (kartu kuning "Kirim
 * Update"), tanpa pemicu Redis baru. Antrean yang kebetulan menjalankan langkah ini tidak mengoreksi.
 *
 * Yang disimpan = NILAI isian (satusehat.encounterIsianAwal), bukan hash — koreksi butuh nilai lama untuk menemukan
 * bagian Encounter yang diganti (EncounterTrait::koreksiAwalEncounter). Encounter terkirim sebelum fitur ini: isian
 * pertama hanya dicatat sebagai patokan, tanpa PUT. Jam selesai/cara keluar milik SidikEncounterSelesaiTrait.
 */
trait SidikEncounterAwalTrait
{
    /** Ber-sidik: dokter/poli/jam berubah sesudah terkirim → kartu kuning → koreksi lewat Kirim manual. */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    /**
     * Encounter sudah sampai in-progress: bandingkan isian EMR dengan isian waktu terkirim. null = tidak ada yang
     * perlu dikirim (sama / baru dicatat sebagai patokan / IHS kosong sehingga tak bisa dibandingkan).
     */
    private function perbaruiEncounterAwal(KonteksKirim $konteks, string $encounterId, array $isianAwalEmr): ?HasilKirim
    {
        if (($isianAwalEmr['ihsDokter'] ?? '') === '' || ($isianAwalEmr['ihsLokasi'] ?? '') === '') {
            return null;
        }
        $isianAwalTerkirim = (array) $konteks->satuSehat('encounterIsianAwal', []);
        if ($isianAwalTerkirim === []) {
            if (!$this->modePeriksaPerubahan) {
                $konteks->simpan(['encounterIsianAwal' => $isianAwalEmr]);   // patokan awal, tanpa PUT
            }

            return null;
        }
        $bagianBerubahList = $this->bagianEncounterAwalBerubah($isianAwalTerkirim, $isianAwalEmr);
        if ($bagianBerubahList === []) {
            return null;
        }
        if ($this->modePeriksaPerubahan) {
            $this->laporPemeriksaan(0, 1);
        }
        $teksBagianBerubah = implode(', ', $bagianBerubahList);
        if (!$konteks->kirimManual) {
            return HasilKirim::info("Encounter sudah terkirim — {$teksBagianBerubah} berubah di SIRUS; koreksinya dikirim lewat tombol Kirim (manual).");
        }

        $encounterTerkoreksi = $this->koreksiAwalEncounter($this->getEncounter($encounterId), $isianAwalTerkirim, $isianAwalEmr);
        $this->makeRequest('put', "Encounter/{$encounterId}", $encounterTerkoreksi);
        // Jam yang dulu tak terkirim tetap kosong di catatan — statusnya memang tidak ada di Encounter.
        foreach (['waktuDatang', 'waktuTriase', 'waktuMasukRuang'] as $kunciWaktu) {
            if ((string) ($isianAwalTerkirim[$kunciWaktu] ?? '') === '') {
                $isianAwalEmr[$kunciWaktu] = '';
            }
        }
        $konteks->simpan(['encounterIsianAwal' => $isianAwalEmr]);

        return HasilKirim::sukses("Encounter {$encounterId} dikoreksi di SATUSEHAT: {$teksBagianBerubah}.");
    }

    /** @return list<string> nama bagian yang berubah (untuk pesan & kartu) */
    private function bagianEncounterAwalBerubah(array $isianAwalTerkirim, array $isianAwalEmr): array
    {
        $samaWaktu = function (string $waktuSatu, string $waktuDua): bool {
            if ($waktuSatu === '' || $waktuDua === '') {
                return $waktuSatu === $waktuDua;
            }
            try {
                return \Carbon\Carbon::parse($waktuSatu)->equalTo(\Carbon\Carbon::parse($waktuDua));
            } catch (\Throwable) {
                return $waktuSatu === $waktuDua;
            }
        };
        $bagianBerubahList = [];
        foreach (['ihsDokter' => 'dokter', 'ihsLokasi' => 'poli/lokasi'] as $kunciIhs => $namaBagian) {
            if ((string) ($isianAwalTerkirim[$kunciIhs] ?? '') !== (string) ($isianAwalEmr[$kunciIhs] ?? '')) {
                $bagianBerubahList[] = $namaBagian;
            }
        }
        foreach (['waktuDatang' => 'jam datang', 'waktuTriase' => 'jam triase', 'waktuMasukRuang' => 'jam masuk ruang'] as $kunciWaktu => $namaBagian) {
            $waktuTerkirim = (string) ($isianAwalTerkirim[$kunciWaktu] ?? '');
            $waktuEmr = (string) ($isianAwalEmr[$kunciWaktu] ?? '');
            // Jam yang dulu tidak terkirim (mis. triase kosong) tidak bisa "dikoreksi" — status baru tidak ditambahkan.
            if ($waktuTerkirim !== '' && $waktuEmr !== '' && !$samaWaktu($waktuTerkirim, $waktuEmr)) {
                $bagianBerubahList[] = $namaBagian;
            }
        }

        return $bagianBerubahList;
    }
}
