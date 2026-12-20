<?php

namespace App\Services\SatuSehat\BatalTransfer;

use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Services\SatuSehat\AntreanSatuSehat;
use App\Support\TaskIdAntrean;
use Carbon\Carbon;

/**
 * Batal Transfer RJ → UGD di sisi SATUSEHAT.
 *
 * Tombol "Batal Transfer UGD" di kasir RJ adalah ACUAN: kunjungan UGD tujuan batal permanen (tautannya dihapus),
 * jadi diberi stempel Task 99 — dan seluruh mesin pembatalan Task 99 UGD yang sudah ada langsung bekerja
 * (langkah UGD lain ditahan, Encounter UGD terkirim → `cancelled`, antrean mati → kartu "Perlu dibatalkan").
 *
 * Rujukan internal RJ → IGD (ServiceRequest di Encounter RJ, id di JSON RJ `satusehat.rujukanIgdId`) dipindah ke
 * JSON UGD `satusehat.rujukanInternalDicabutId`; langkah Encounter UGD mencabutnya (`revoked`). JSON RJ langsung
 * bersih, sehingga transfer ulang membuat rujukan baru, bukan memakai yang sudah batal.
 *
 * Dua tahap supaya panggilan SATUSEHAT tak pernah terjadi di dalam transaksi DB:
 *   tandai()     — DIPANGGIL DI DALAM DB::transaction kasir, sesudah lockRJRow(RJ asal).
 *   jadwalkan()  — SESUDAH transaksi selesai.
 */
class BatalTransferRjKeUgd
{
    use EmrRJTrait, EmrUGDTrait;

    /** @return bool  true = ada yang perlu dibereskan di SATUSEHAT (Encounter UGD terkirim / rujukan internal ada) */
    public function tandai(int|string $rjNo, int|string $ugdRjNo): bool
    {
        // RJ asal (sudah di-lock pemanggil): lepas id rujukan internal.
        $dataRj = $this->findDataRJ($rjNo);
        $rujukanInternalId = trim((string) ($dataRj['satusehat']['rujukanIgdId'] ?? ''));
        if ($rujukanInternalId !== '') {
            unset($dataRj['satusehat']['rujukanIgdId']);
            $this->updateJsonRJ((int) $rjNo, $dataRj);
        }

        // UGD tujuan: stempel Task 99 + id rujukan yang harus dicabut.
        $this->lockUGDRow($ugdRjNo);
        $dataUgd = $this->findDataUGD($ugdRjNo);
        if (empty($dataUgd)) {
            throw new \RuntimeException("Data UGD #{$ugdRjNo} tidak ditemukan saat menandai Batal Transfer.");
        }
        $rujukanInternalId = $rujukanInternalId !== '' ? $rujukanInternalId : trim((string) ($dataUgd['satusehat']['rujukanIgdId'] ?? ''));

        $dataUgd['taskIdPelayanan'] ??= [];
        if (TaskIdAntrean::waktuTask99($dataUgd) === '') {
            $dataUgd['taskIdPelayanan']['taskId99'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
        }
        if ($rujukanInternalId !== '') {
            $dataUgd['satusehat']['rujukanInternalDicabutId'] = $rujukanInternalId;
        }
        $this->updateJsonUGD((int) $ugdRjNo, $dataUgd);

        // Log WAJIB sesudah updateJsonUGD — appendAdminLogUGD membaca lalu menulis ulang JSON yang sama.
        $this->appendAdminLogUGD((int) $ugdRjNo, TaskIdAntrean::keterangan(99, $dataUgd['taskIdPelayanan']['taskId99'], null, 'Batal Transfer dari RJ #' . $rjNo));

        return filled($dataUgd['satusehat']['encounterId'] ?? '') || $rujukanInternalId !== '';
    }

    /** @return bool  false = antrean tak terjangkau (pemanggil menampilkan peringatan; kartu UGD tampil "Perlu dibatalkan") */
    public static function jadwalkan(int|string $ugdRjNo): bool
    {
        return AntreanSatuSehat::jadwalkanKirimUgd((string) $ugdRjNo, 'encounter');
    }
}
