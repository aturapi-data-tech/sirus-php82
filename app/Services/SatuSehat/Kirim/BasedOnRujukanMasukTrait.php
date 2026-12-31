<?php

namespace App\Services\SatuSehat\Kirim;

use App\Http\Traits\SATUSEHAT\SatuSehatRujukanTrait;
use App\Http\Traits\Txn\RujukanMasuk\RujukanMasukTrait;

/**
 * ServiceRequest rujukan masuk untuk `Encounter.basedOn`, dipakai langkah Encounter UGD & RI.
 *
 * Dipindah dari kartu Volt lama ugd/ri ⚡kirim-encounter (feat/rujukan-antar-rs) saat kartu itu
 * diganti model langkah (2026-12-20). Logikanya sama:
 * - Pasien rujukan masuk WAJIB punya basedOn ke rujukan resminya (aturan Kemkes 19/08/26), tapi
 *   rujukan itu baru diterbitkan perujuk SESUDAH kita menyetujui permintaannya. Pencariannya
 *   ditunda sampai Encounter dibuat — saat paling akhir yang masih berguna.
 * - Kunjungan tanpa node `rujukanMasuk` (pasien datang sendiri) tidak memicu satu pun panggilan API.
 * - Rujukan resmi belum terbit → Encounter TETAP dikirim tanpa basedOn (menahan kunjungan karena
 *   dokumen di RS lain belum ada akan menghentikan pelayanan); alasannya dikembalikan sebagai
 *   peringatan supaya tampil di toast kartu — layanan kirim tidak boleh memanggil toast sendiri.
 * - Ditemukan → dicatat di kunjungan (pengiriman berikutnya tak mencari lagi) dan di janji rujukan
 *   (jejaknya tetap ada walau kunjungannya kelak dihapus).
 * RI: node `rujukanMasuk` ditulis Pendaftaran RI saat janji RAWAT INAP didaftarkan langsung (tombol
 * Rujukan Masuk di /ri/daftar). Transfer UGD → RI tidak lagi menyalinnya (sejak 2026-12-20: satu rujukan
 * resmi = satu Encounter); kunjungan RI lama yang terlanjur mewarisinya tetap terbaca.
 */
trait BasedOnRujukanMasukTrait
{
    use SatuSehatRujukanTrait, RujukanMasukTrait;

    /**
     * @param  callable(string $serviceRequestId, string $noRujukan): void  $catatKeKunjungan  tulis ke node
     *         `rujukanMasuk` kunjungan di dalam lock baris
     * @return array{serviceRequestId: string, peringatan: string}
     */
    protected function serviceRequestRujukanMasuk(array $dataKunjungan, callable $catatKeKunjungan): array
    {
        $rujukanMasuk = (array) ($dataKunjungan['rujukanMasuk'] ?? []);
        if ($rujukanMasuk === []) {
            return ['serviceRequestId' => '', 'peringatan' => ''];
        }

        $serviceRequestTersimpan = trim((string) ($rujukanMasuk['serviceRequestId'] ?? ''));
        if ($serviceRequestTersimpan !== '') {
            return ['serviceRequestId' => $serviceRequestTersimpan, 'peringatan' => ''];
        }

        $hasilPencarian = $this->rujukanCariServiceRequestMasuk([
            'rencanaId' => (string) ($rujukanMasuk['rencanaId'] ?? ''),
            'taskId' => (string) ($rujukanMasuk['taskId'] ?? ''),
            'pasienIhs' => (string) ($rujukanMasuk['pasienIhs'] ?? ''),
        ]);

        if (!$hasilPencarian['ditemukan']) {
            return ['serviceRequestId' => '', 'peringatan' => 'rujukan resmi belum bisa dipungut: ' . $hasilPencarian['pesan']
                . ' Encounter dikirim TANPA basedOn — hubungi RS perujuk bila rujukannya memang belum diterbitkan'];
        }

        $peringatan = '';
        try {
            $catatKeKunjungan($hasilPencarian['serviceRequestId'], $hasilPencarian['noRujukan']);
        } catch (\Throwable $exception) {
            // Gagal mencatat bukan alasan membatalkan basedOn yang sudah di tangan — pencarian berikutnya mengulang.
            $peringatan = 'rujukan resmi ditemukan tapi gagal dicatat di kunjungan: ' . $exception->getMessage();
        }

        $nomorJanjiRujukan = (int) ($rujukanMasuk['rujukanMasukNo'] ?? 0);
        if ($nomorJanjiRujukan > 0) {
            $this->simpanRujukanResmiJanji($nomorJanjiRujukan, $hasilPencarian['serviceRequestId'], $hasilPencarian['noRujukan']);
        }

        return ['serviceRequestId' => $hasilPencarian['serviceRequestId'], 'peringatan' => $peringatan];
    }

    /**
     * Kunjungan rujukan masuk yang Encounter-nya terkirim TANPA basedOn ke rujukan resmi — kasus pasien dikirim
     * RS perujuk sebelum nomor rujukannya terbit. Patokannya node `rujukanMasuk.serviceRequestId` (diisi begitu
     * rujukan resmi ditemukan). Hanya membaca JSON, tanpa API — aman dipanggil dari keadaan kartu.
     */
    protected function rujukanMasukBelumTertaut(array $dataKunjungan): bool
    {
        $rujukanMasuk = (array) ($dataKunjungan['rujukanMasuk'] ?? []);

        return $rujukanMasuk !== [] && trim((string) ($rujukanMasuk['serviceRequestId'] ?? '')) === '';
    }

    /** Tambahkan ServiceRequest ke Encounter.basedOn bila belum ada (tidak menggandakan, tidak menimpa tautan lain). */
    protected function tambahBasedOnEncounter(array $encounter, string $serviceRequestId): array
    {
        $referensiRujukan = 'ServiceRequest/' . $serviceRequestId;
        if (!in_array($referensiRujukan, array_column((array) ($encounter['basedOn'] ?? []), 'reference'), true)) {
            $encounter['basedOn'][] = ['reference' => $referensiRujukan];
        }

        return $encounter;
    }

    /**
     * Tautkan belakangan: cari rujukan resmi lagi; ketemu → GET Encounter, tambah basedOn, PUT.
     * Dipakai langkah Encounter UGD/RI saat kartu "Perlu update" diklik / dijalankan ulang antrean.
     * Belum terbit → tidak ada PUT; peringatannya dikembalikan (kartu tetap kuning).
     * Kunjungan dicatat SESUDAH basedOn benar-benar ada di Encounter: catatan itulah patokan "sudah tertaut",
     * jadi GET/PUT yang gagal membiarkan kartu tetap kuning dan bisa diulang.
     *
     * @return array{tertaut: bool, pesan: string}
     */
    protected function tautkanRujukanMasukKeEncounterTerkirim(string $encounterId, array $dataKunjungan, callable $catatKeKunjungan): array
    {
        $noRujukanDitemukan = '';
        $hasilRujukan = $this->serviceRequestRujukanMasuk($dataKunjungan,
            function (string $serviceRequestId, string $noRujukan) use (&$noRujukanDitemukan): void {
                $noRujukanDitemukan = $noRujukan;
            });
        if ($hasilRujukan['serviceRequestId'] === '') {
            return ['tertaut' => false, 'pesan' => $hasilRujukan['peringatan']];
        }

        $encounterTersimpan = $this->makeRequest('get', "/Encounter/{$encounterId}");
        if (($encounterTersimpan['resourceType'] ?? '') !== 'Encounter') {
            throw new \RuntimeException("Encounter/{$encounterId} tidak terbaca dari SATUSEHAT — basedOn rujukan resmi ditunda.");
        }
        $sudahAda = in_array('ServiceRequest/' . $hasilRujukan['serviceRequestId'], array_column((array) ($encounterTersimpan['basedOn'] ?? []), 'reference'), true);
        if (!$sudahAda) {
            unset($encounterTersimpan['meta']);
            $this->makeRequest('put', "/Encounter/{$encounterId}", $this->tambahBasedOnEncounter($encounterTersimpan, $hasilRujukan['serviceRequestId']));
        }
        try {
            $catatKeKunjungan($hasilRujukan['serviceRequestId'], $noRujukanDitemukan);
        } catch (\Throwable $exception) {
            // basedOn sudah masuk; kartu tetap kuning dan klik berikutnya hanya mencatat (tanpa PUT lagi).
            $hasilRujukan['peringatan'] = 'gagal dicatat di kunjungan: ' . $exception->getMessage();
        }

        return ['tertaut' => true, 'pesan' => "rujukan resmi {$hasilRujukan['serviceRequestId']} ditautkan ke Encounter (basedOn)"
            . ($hasilRujukan['peringatan'] !== '' ? " — {$hasilRujukan['peringatan']}" : '')];
    }
}
