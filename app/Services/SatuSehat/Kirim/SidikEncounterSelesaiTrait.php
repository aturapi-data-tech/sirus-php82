<?php

namespace App\Services\SatuSehat\Kirim;

use App\Services\SatuSehat\HasilKirim;

/**
 * Sidik Encounter selesai (EncounterSelesaiRj/Ugd/Ri) — keputusan user 2026-12-23.
 *
 * Yang disidik = isian EMR yang menentukan PUT finish: jam selesai (RJ/UGD task 5/7 atau Jam Datang UGD tujuan,
 * RI exitDate) dan cara keluar (dischargeDisposition). Berubah sesudah finished → GET Encounter, koreksi jam selesai
 * (EncounterTrait::koreksiSelesaiEncounter) + cara keluar, lalu PUT ke Encounter yang sama.
 * Data sebelum fitur ini: sidik pertama hanya dicatat sebagai patokan. diagnosis milik langkah Diagnosa.
 */
trait SidikEncounterSelesaiTrait
{
    /** Ber-sidik: jam selesai / cara keluar berubah sesudah finished → kartu kuning "Kirim Update" → PUT. */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    /** Sidik isian finish, disimpan saat finish pertama. */
    private function sidikIsianSelesai(string $waktuSelesaiEmr, ?array $caraKeluar): string
    {
        return $this->sidik(['waktuSelesai' => $waktuSelesaiEmr, 'caraKeluar' => $caraKeluar]);
    }

    /** Encounter sudah finished: kirim koreksi bila jam selesai / cara keluar di EMR berubah. */
    private function perbaruiEncounterSelesai(KonteksKirim $konteks, string $encounterId, string $waktuSelesaiEmr, string $akhirIso, ?array $caraKeluar): HasilKirim
    {
        $sidikIsianSelesaiSekarang = $this->sidikIsianSelesai($waktuSelesaiEmr, $caraKeluar);
        $sidikIsianSelesaiTerkirim = (string) $konteks->satuSehat('encounterSelesaiSidik', '');
        if ($sidikIsianSelesaiTerkirim === $sidikIsianSelesaiSekarang) {
            return HasilKirim::sudahTerkirim('Encounter sudah finished.');
        }
        if ($sidikIsianSelesaiTerkirim === '') {
            if (!$this->modePeriksaPerubahan) {
                $konteks->simpan(['encounterSelesaiSidik' => $sidikIsianSelesaiSekarang]);   // patokan awal, tanpa PUT
            }

            return HasilKirim::sudahTerkirim('Encounter sudah finished.');
        }
        if ($this->modePeriksaPerubahan) {
            $this->laporPemeriksaan(0, 1);
        }

        $encounterSelesaiTerkoreksi = $this->koreksiSelesaiEncounter($this->getEncounter($encounterId), $akhirIso);
        if ($caraKeluar !== null) {
            $encounterSelesaiTerkoreksi['hospitalization']['dischargeDisposition'] = $caraKeluar;   // dikosongkan di EMR → yang lama dibiarkan
        }
        $this->makeRequest('put', "Encounter/{$encounterId}", $encounterSelesaiTerkoreksi);
        $konteks->simpan(['encounterSelesaiSidik' => $sidikIsianSelesaiSekarang]);

        return HasilKirim::sukses('Encounter finished diperbarui di SATUSEHAT (jam selesai / cara keluar berubah) — cara keluar: '
            . ($caraKeluar['text'] ?? 'kosong') . '.');
    }
}
