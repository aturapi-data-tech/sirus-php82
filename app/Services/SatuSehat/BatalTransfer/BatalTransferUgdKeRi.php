<?php

namespace App\Services\SatuSehat\BatalTransfer;

use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Services\SatuSehat\AntreanSatuSehat;
use App\Support\TaskIdAntrean;
use Carbon\Carbon;

/**
 * Batal Transfer UGD → RI di sisi SATUSEHAT — pasangan BatalTransferRjKeUgd.
 *
 * Kunjungan RI tujuan diberi stempel Task 99 (mesin pembatalan Task 99 RI: Encounter RI terkirim → `cancelled`).
 * Rujukan internal IGD → RI (id di JSON UGD `satusehat.rujukanRawatInapId`) dipindah ke JSON RI
 * `satusehat.rujukanInternalDicabutId` untuk dicabut (`revoked`) oleh langkah Encounter RI.
 *
 * Dipakai oleh: Batal Transfer RI (kasir UGD) dan pembersihan tautan RI yang sudah Batal lewat SIRUS lama
 * (transfer-ugd-ke-ri-actions).
 *   tandai()     — DIPANGGIL DI DALAM DB::transaction pemanggil, sesudah lockUGDRow(UGD asal).
 *   jadwalkan()  — SESUDAH transaksi selesai.
 */
class BatalTransferUgdKeRi
{
    use EmrUGDTrait, EmrRITrait;

    /** @return bool  true = ada yang perlu dibereskan di SATUSEHAT (Encounter RI terkirim / rujukan internal ada) */
    public function tandai(int|string $ugdRjNo, int|string $riHdrNo): bool
    {
        // UGD asal (sudah di-lock pemanggil): lepas id rujukan internal.
        $dataUgd = $this->findDataUGD($ugdRjNo);
        $rujukanInternalId = trim((string) ($dataUgd['satusehat']['rujukanRawatInapId'] ?? ''));
        if ($rujukanInternalId !== '') {
            unset($dataUgd['satusehat']['rujukanRawatInapId']);
            $this->updateJsonUGD((int) $ugdRjNo, $dataUgd);
        }

        // RI tujuan: stempel Task 99 + id rujukan yang harus dicabut.
        $this->lockRIRow($riHdrNo);
        $dataRi = $this->findDataRI($riHdrNo);
        if (empty($dataRi)) {
            throw new \RuntimeException("Data RI #{$riHdrNo} tidak ditemukan saat menandai Batal Transfer.");
        }
        $rujukanInternalId = $rujukanInternalId !== '' ? $rujukanInternalId : trim((string) ($dataRi['satusehat']['rujukanRawatInapId'] ?? ''));

        $dataRi['taskIdPelayanan'] ??= [];
        if (TaskIdAntrean::waktuTask99($dataRi) === '') {
            $dataRi['taskIdPelayanan']['taskId99'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
        }
        if ($rujukanInternalId !== '') {
            $dataRi['satusehat']['rujukanInternalDicabutId'] = $rujukanInternalId;
        }
        $this->updateJsonRI((int) $riHdrNo, $dataRi);

        // Log WAJIB sesudah updateJsonRI — appendAdminLogRI membaca lalu menulis ulang JSON yang sama.
        $this->appendAdminLogRI((int) $riHdrNo, TaskIdAntrean::keterangan(99, $dataRi['taskIdPelayanan']['taskId99'], null, 'Batal Transfer dari UGD #' . $ugdRjNo));

        return filled($dataRi['satusehat']['encounterId'] ?? '') || $rujukanInternalId !== '';
    }

    /** @return bool  false = antrean tak terjangkau (pemanggil menampilkan peringatan; kartu RI tampil "Perlu dibatalkan") */
    public static function jadwalkan(int|string $riHdrNo): bool
    {
        return AntreanSatuSehat::jadwalkanKirimRi((string) $riHdrNo, 'encounter');
    }
}
