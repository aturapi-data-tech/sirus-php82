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
 * RI: node `rujukanMasuk` disalin dari UGD saat transfer inap; biasanya id-nya sudah terisi oleh
 * Encounter UGD.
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
}
