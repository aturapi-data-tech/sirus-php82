<?php

namespace App\Services\TempatTidur;

use App\Services\SatuSehat\Kirim\DaftarLangkahKirim;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\MesinKirim;
use App\Services\SatuSehat\Kirim\Ri\SumberDataRi;
use Illuminate\Support\Facades\DB;

/**
 * UPDATE TT → SATUSEHAT: riwayat kamar pasien rawat inap di Encounter RI (Encounter.location).
 *
 * Semua aturan riwayat kamar SATUSEHAT ada di sini:
 *  - sumber = rsmst_trfrooms urut jam masuk, dibaca ulang tiap kirim (koreksi hapus / entri ulang / ubah tanggal
 *    Administrasi Kamar ikut terkirim apa adanya);
 *  - berubah? = sidik (kamar + jam masuk) beda dengan yang terakhir dikirim (`encounterRoomsSidik`);
 *  - Encounter.location dibangun ULANG UTUH: tiap kamar completed (end = jam masuk kamar berikutnya), kamar
 *    terakhir active, extension lokasi lama (kelas layanan) dipertahankan.
 *
 * HTTP (GET + PUT Encounter) TETAP dijalankan langkah EncounterRi / EncounterSelesaiRi lewat MesinKirim, supaya
 * kunci kirim, konversi UTC, mode periksa-perubahan, dan tabel Status Kirim berlaku sama dengan tombol kartu.
 * update() = pintu job SinkronTempatTidur: menjalankan langkah `encounter` lewat mesin yang sama.
 */
class UpdateTtSatuSehat
{
    public function __construct(private SumberDataRi $sumberDataRi) {}

    /** Pintu job antrean. @return array{status: string, pesan: string} */
    public function update(string $riHdrNo): array
    {
        if (!config('satusehat.antrean_redis')) {
            return ['status' => 'skip', 'pesan' => 'Saklar antrean SATUSEHAT mati'];
        }
        $dataKunjunganRi = DaftarLangkahKirim::sumberData('RI')->baca($riHdrNo);
        if (blank($dataKunjunganRi['satusehat']['encounterId'] ?? '')) {
            // Encounter RI dibuat pemicu klinis (TTD pengkajian), bukan oleh pindah kamar — riwayatnya ikut saat dibuat.
            return ['status' => 'skip', 'pesan' => 'Encounter RI belum ada'];
        }

        $hasilKirim = app(MesinKirim::class)->jalankan('RI', 'encounter', $riHdrNo);
        if ($hasilKirim->sedangDikirim) {
            return ['status' => 'error', 'pesan' => 'Encounter sedang dikirim proses lain — dicoba ulang'];
        }
        if (!$hasilKirim->berhasil) {
            return ['status' => 'error', 'pesan' => $hasilKirim->pesan];
        }

        return ['status' => ($hasilKirim->dilewati || $hasilKirim->sudahTerkirim) ? 'skip' : 'ok', 'pesan' => $hasilKirim->pesan];
    }

    /** @return list<array{roomId: string, mulai: string}> mulai = 'd/m/Y H:i:s' */
    public function riwayatKamar(string $riHdrNo): array
    {
        return DB::table('rsmst_trfrooms')
            ->where('rihdr_no', $riHdrNo)
            ->whereNotNull('start_date')
            ->orderBy('start_date')
            ->orderBy('trfr_no')
            ->get(['room_id', DB::raw("to_char(start_date, 'dd/mm/yyyy hh24:mi:ss') as mulai")])
            ->map(fn($row) => ['roomId' => (string) $row->room_id, 'mulai' => (string) $row->mulai])
            ->all();
    }

    /**
     * Beda dengan yang terakhir dikirim? Encounter lama tanpa sidik dibandingkan lewat urutan kamar (encounterRooms).
     *
     * @param list<array{roomId: string, mulai: string}> $riwayatKamarList
     */
    public function berubah(KonteksKirim $konteks, array $riwayatKamarList): bool
    {
        if ($riwayatKamarList === []) {
            return false;
        }
        $sidikTerkirim = (string) $konteks->satuSehat('encounterRoomsSidik', '');
        if ($sidikTerkirim !== '') {
            return $sidikTerkirim !== $this->sidik($riwayatKamarList);
        }

        return $this->kamarList($riwayatKamarList) !== array_values((array) $konteks->satuSehat('encounterRooms', []));
    }

    /** @param list<array{roomId: string, mulai: string}> $riwayatKamarList */
    public function sidik(array $riwayatKamarList): string
    {
        return md5(json_encode(array_map(fn($kamar) => [$kamar['roomId'], $kamar['mulai']], $riwayatKamarList)));
    }

    /**
     * Encounter.location baru dari riwayat kamar. Kamar tanpa Location UUID → berhenti (data), bukan dilewati.
     *
     * @param array                                      $lokasiLamaList   Encounter.location yang tersimpan di SATUSEHAT
     * @param list<array{roomId: string, mulai: string}> $riwayatKamarList
     */
    public function lokasiEncounter(array $lokasiLamaList, array $riwayatKamarList): array
    {
        $extensionPerLokasi = [];
        foreach ($lokasiLamaList as $lokasiLama) {
            if (!empty($lokasiLama['extension'])) {
                $extensionPerLokasi[(string) ($lokasiLama['location']['reference'] ?? '')] ??= $lokasiLama['extension'];
            }
        }

        $lokasiList = [];
        $riwayatKamarList = array_values($riwayatKamarList);
        foreach ($riwayatKamarList as $indeks => $kamar) {
            $ihsKamar = $this->sumberDataRi->ihsKamar($kamar['roomId'])
                ?: throw new \DomainException("Kamar {$kamar['roomId']} belum punya Location UUID. Daftarkan di Master Kamar → SATUSEHAT Kamar dulu.");
            $mulai = $this->sumberDataRi->tanggal($kamar['mulai'], "Jam masuk kamar {$kamar['roomId']}");
            $lokasi = ['location' => ['reference' => 'Location/' . $ihsKamar], 'status' => 'active', 'period' => ['start' => $mulai->toIso8601String()]];
            if (isset($riwayatKamarList[$indeks + 1])) {
                $mulaiBerikutnya = $this->sumberDataRi->tanggal($riwayatKamarList[$indeks + 1]['mulai'], 'Jam masuk kamar berikutnya');
                $lokasi['status'] = 'completed';
                // Dijepit: selesai tak boleh mendahului mulai (jam masuk sama / data terbalik).
                $lokasi['period']['end'] = ($mulaiBerikutnya->lessThan($mulai) ? $mulai : $mulaiBerikutnya)->toIso8601String();
            }
            if (isset($extensionPerLokasi[$lokasi['location']['reference']])) {
                $lokasi['extension'] = $extensionPerLokasi[$lokasi['location']['reference']];
            }
            $lokasiList[] = $lokasi;
        }

        return $lokasiList;
    }

    /** Key node satusehat sesudah riwayat kamar terkirim. @param list<array{roomId: string, mulai: string}> $riwayatKamarList */
    public function keyTerkirim(array $riwayatKamarList): array
    {
        return ['encounterRooms' => $this->kamarList($riwayatKamarList), 'encounterRoomsSidik' => $this->sidik($riwayatKamarList)];
    }

    /** @return list<string> urutan kamar unik */
    private function kamarList(array $riwayatKamarList): array
    {
        return array_values(array_unique(array_column($riwayatKamarList, 'roomId')));
    }
}
