<?php

namespace App\Services\SatuSehat\Kirim;

use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\StatusKirimSatuSehat;
use Illuminate\Support\Facades\Cache;

/**
 * Menjalankan satu langkah kirim — SATU pintu untuk tombol kartu, job antrean, dan Kirim Ulang di
 * Monitoring. Aturan yang dijaga di sini (tidak perlu ditulis ulang di tiap langkah):
 *
 *  1. KUNCI per jalur + kunjungan + langkah, di cache DATABASE (bukan Redis) supaya tombol tetap jalan
 *     saat antrean mati. Kunci dipegang pihak lain → "sedang dikirim", tidak menunggu, tidak mengirim.
 *  2. JSON kunjungan dibaca SESUDAH kunci didapat — keputusan kirim memakai data terbaru.
 *  3. Penggolongan galat: \DomainException = gagal DATA (betulkan data, tidak diulang);
 *     PrasyaratBelumTerkirim (turunan DomainException) = gagal data juga, tapi job antrean menunda lalu
 *     mencoba lagi (langkah syarat mungkin masih antre); galat lain (HTTP / SATUSEHAT) = gagal SEMENTARA.
 *  4. Hasil dicatat ke RSTXN_SATUSEHAT_KIRIMS (tab Status Kirim).
 */
final class MesinKirim
{
    /** Detik. Lebih lama dari waktu terburuk satu langkah (beberapa request × batas 10 detik). */
    private const DURASI_KUNCI = 120;

    public function jalankan(string $jalur, string $namaLangkah, string $noKunjungan): HasilKirim
    {
        $langkah = DaftarLangkahKirim::buat($jalur, $namaLangkah);
        $kunciKirim = Cache::store('database')->lock("satusehat:{$jalur}:{$noKunjungan}:{$langkah->namaKunci()}", self::DURASI_KUNCI);
        if (!$kunciKirim->get()) {
            // Bukan hasil kirim (pihak lain sedang mengirim) → tidak dicatat ke tabel status.
            return HasilKirim::terkunci("{$langkah->judul()} {$jalur} {$noKunjungan} sedang dikirim proses lain — tunggu sebentar lalu muat ulang.");
        }

        try {
            $langkah->siapkan();
            $hasilKirim = $langkah->kirim($this->konteks($jalur, $langkah, $noKunjungan));
        } catch (PrasyaratBelumTerkirim $exception) {
            $hasilKirim = HasilKirim::prasyaratBelum($exception->getMessage());
        } catch (\DomainException $exception) {
            $hasilKirim = HasilKirim::gagal($exception->getMessage());
        } catch (\Throwable $exception) {
            $hasilKirim = HasilKirim::gagalSementara("{$langkah->judul()} gagal: " . $langkah->ringkasGalat($exception));
        } finally {
            $kunciKirim->release();
        }

        StatusKirimSatuSehat::catat($jalur, $noKunjungan, $langkah->nama(), $hasilKirim);

        return $hasilKirim;
    }

    /** Keadaan + pratinjau untuk kartu (tanpa kunci, tanpa menulis apa pun). */
    public function bacaKartu(string $jalur, string $namaLangkah, string $noKunjungan, bool $denganPratinjau): array
    {
        $langkah = DaftarLangkahKirim::buat($jalur, $namaLangkah);
        try {
            $konteks = $this->konteks($jalur, $langkah, $noKunjungan);
        } catch (\DomainException $exception) {
            return [$langkah, new KeadaanKartu(bisaDikirim: false, catatanList: [KeadaanKartu::catatan($exception->getMessage(), 'peringatan')]), []];
        }

        $keadaan = $langkah->keadaan($konteks);
        // Sudah terkirim → periksa apakah isi EMR berubah sesudahnya (tanpa mengirim). Berubah → tombol kuning.
        if ($keadaan->tampil && $keadaan->terkirim) {
            $perubahan = $langkah->periksaPerubahan($konteks);
            if (($perubahan['jumlah'] ?? 0) > 0) {
                $keadaan = new KeadaanKartu(
                    tampil: true,
                    terkirim: true,
                    bisaDikirim: $keadaan->bisaDikirim,
                    labelTombol: 'Kirim Update',
                    catatanList: [...$keadaan->catatanList, KeadaanKartu::catatan($perubahan['teks'], 'peringatan')],
                    perluUpdate: true,
                );
            }
        }

        return [$langkah, $keadaan, $denganPratinjau ? $langkah->pratinjau($konteks) : []];
    }

    private function konteks(string $jalur, LangkahKirim $langkah, string $noKunjungan): KonteksKirim
    {
        $sumberData = DaftarLangkahKirim::sumberData($jalur);

        return new KonteksKirim($noKunjungan, $sumberData->baca($noKunjungan), $sumberData, $langkah->keyMilik());
    }
}
