<?php

namespace App\Services\SatuSehat\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : — (dasar layanan kirim Rawat Jalan, dipakai semua langkah RJ)
// │ Jalur       : RJ
// │ Arah data   : datadaftarpolirj_json (Oracle) → layanan langkah → SATUSEHAT
// │               → id balikan ditulis HANYA ke key milik langkah itu di node `satusehat`
// │ Dipakai oleh: KirimEncounterRj (langkah lain menyusul), dipanggil kartu ⚡kirim-* RJ
// │               dan (nanti) job antrean
// │ Catatan     : kunci per kunjungan+langkah di cache DATABASE (CACHE_LOCKS), bukan Redis,
// │               supaya tombol manual tetap jalan saat Redis/antrean mati
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Services\SatuSehat\HasilKirim;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Dasar semua layanan kirim SATUSEHAT Rawat Jalan.
 *
 * Tiga aturan yang dijaga di sini supaya tombol modal dan worker antrean bisa berjalan
 * berdampingan tanpa data dobel atau saling timpa:
 *
 *  1. KUNCI per kunjungan + langkah (`satusehat:RJ:{rjNo}:{langkah}`). Pihak kedua yang
 *     datang saat kunci dipegang langsung diberi tahu "sedang dikirim" — tidak menunggu,
 *     tidak mengirim. Kunci lepas sendiri setelah DURASI_KUNCI detik bila pemegangnya mati.
 *  2. Keputusan kirim/tidak dibuat dari JSON yang dibaca SESUDAH kunci didapat — jadi bila
 *     pihak pertama sudah menyimpan id, pihak kedua melihatnya dan tidak POST lagi.
 *  3. Penyimpanan HANYA menulis key milik langkah itu (`simpanKeySatuSehat`), dibaca ulang
 *     di dalam lock baris Oracle. Dulu kartu menimpa SELURUH node `satusehat` dengan salinan
 *     yang dibaca sebelum mengirim — aman bila berurutan, tapi menghapus id langkah lain
 *     bila dua pengirim berjalan bersamaan.
 */
abstract class LayananKirimRj
{
    use EmrRJTrait;

    /** Detik. Lebih lama dari waktu terburuk satu langkah (beberapa request × batas 10 detik). */
    protected const DURASI_KUNCI = 120;

    /** Nama langkah, sama dengan nama kartu (`encounter`, `condition`, …) — dipakai di nama kunci. */
    abstract protected function langkah(): string;

    /**
     * Jalankan $kerja di bawah kunci langkah ini. Kunci dipegang orang lain → HasilKirim terkunci.
     *
     * @param  callable(): HasilKirim $kerja
     */
    protected function denganKunci(string $rjNo, callable $kerja): HasilKirim
    {
        $kunci = Cache::store('database')->lock("satusehat:RJ:{$rjNo}:{$this->langkah()}", self::DURASI_KUNCI);
        if (!$kunci->get()) {
            return HasilKirim::terkunci('Langkah ' . $this->langkah() . ' RJ ' . $rjNo . ' sedang dikirim proses lain — tunggu sebentar lalu muat ulang.');
        }

        try {
            return $kerja();
        } finally {
            $kunci->release();
        }
    }

    /**
     * Tulis key-key milik langkah ini ke node `satusehat`, dibaca ulang di dalam lock baris.
     * Key lain di node itu (milik langkah lain) tidak disentuh.
     *
     * @param  array<string, mixed> $keyNilai
     */
    protected function simpanKeySatuSehat(string $rjNo, array $keyNilai): void
    {
        DB::transaction(function () use ($rjNo, $keyNilai) {
            $this->lockRJRow($rjNo);
            $data = $this->findDataRJ($rjNo);
            foreach ($keyNilai as $key => $nilai) {
                $data['satusehat'][$key] = $nilai;
            }
            $this->updateJsonRJ((int) $rjNo, $data);
        });
    }

    /** Node `satusehat` terbaru dari JSON kunjungan (dibaca langsung, tanpa lock). */
    protected function satuSehatTerbaru(string $rjNo): array
    {
        return $this->findDataRJ($rjNo)['satusehat'] ?? [];
    }
}
