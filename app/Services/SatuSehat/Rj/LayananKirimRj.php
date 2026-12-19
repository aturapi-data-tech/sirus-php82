<?php

namespace App\Services\SatuSehat\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : — (dasar layanan kirim Rawat Jalan, dipakai semua langkah RJ)
// │ Jalur       : RJ
// │ Arah data   : datadaftarpolirj_json (Oracle) → layanan langkah → SATUSEHAT
// │               → id balikan ditulis HANYA ke key milik langkah itu di node `satusehat`
// │ Dipakai oleh: KirimEncounterRj (langkah lain menyusul), dipanggil kartu ⚡kirim-* RJ
// │               dan (nanti) job antrean
// │ Catatan     : tiap hasil dicatat ke RSTXN_SATUSEHAT_KIRIMS (StatusKirimSatuSehat).
// │               kunci per kunjungan+langkah di cache DATABASE (CACHE_LOCKS), bukan Redis,
// │               supaya tombol manual tetap jalan saat Redis/antrean mati
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\StatusKirimSatuSehat;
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
 *  3. Penyimpanan HANYA menulis key milik langkah itu (`simpanKeyMilikLangkah`), dibaca ulang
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
     * Jalankan $prosesKirim di bawah kunci langkah ini. Kunci dipegang orang lain → HasilKirim terkunci.
     * Hasilnya dicatat ke RSTXN_SATUSEHAT_KIRIMS (StatusKirimSatuSehat) — tombol & worker sama-sama lewat sini.
     *
     * @param  callable(): HasilKirim $prosesKirim
     * @param  string|null $namaLangkahStatus nama baris status bila beda dari langkah kunci (mis. `encounter-selesai`)
     */
    protected function jalankanDenganKunci(string $rjNo, callable $prosesKirim, ?string $namaLangkahStatus = null): HasilKirim
    {
        $kunciKirim = Cache::store('database')->lock("satusehat:RJ:{$rjNo}:{$this->langkah()}", self::DURASI_KUNCI);
        if (!$kunciKirim->get()) {
            // Bukan hasil kirim (pihak lain sedang mengirim) → tidak dicatat ke tabel status.
            return HasilKirim::terkunci('Langkah ' . $this->langkah() . ' RJ ' . $rjNo . ' sedang dikirim proses lain — tunggu sebentar lalu muat ulang.');
        }

        try {
            $hasilKirim = $prosesKirim();
        } finally {
            $kunciKirim->release();
        }

        StatusKirimSatuSehat::catat('RJ', $rjNo, $namaLangkahStatus ?? $this->langkah(), $hasilKirim);

        return $hasilKirim;
    }

    /**
     * Tulis key-key milik langkah ini ke node `satusehat`, dibaca ulang di dalam lock baris.
     * Key lain di node itu (milik langkah lain) tidak disentuh.
     *
     * @param  array<string, mixed> $nilaiPerKey
     */
    protected function simpanKeyMilikLangkah(string $rjNo, array $nilaiPerKey): void
    {
        DB::transaction(function () use ($rjNo, $nilaiPerKey) {
            $this->lockRJRow($rjNo);
            $dataDaftarPoliRJ = $this->findDataRJ($rjNo);
            foreach ($nilaiPerKey as $key => $nilai) {
                $dataDaftarPoliRJ['satusehat'][$key] = $nilai;
            }
            $this->updateJsonRJ((int) $rjNo, $dataDaftarPoliRJ);
        });
    }

    /** Node `satusehat` terbaru dari JSON kunjungan (dibaca langsung, tanpa lock). */
    protected function bacaNodeSatuSehatTerbaru(string $rjNo): array
    {
        return $this->findDataRJ($rjNo)['satusehat'] ?? [];
    }
}
