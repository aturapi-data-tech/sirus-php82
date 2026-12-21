<?php

namespace App\Services\SatuSehat\Kirim;

use App\Support\TaskIdAntrean;
use App\Services\SatuSehat\BatalLayanan\LangkahBatalLayanan;
use App\Services\SatuSehat\BatalLayanan\LayananTerkirim;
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
 *  4. Langkah milik modul khusus Sandbox ditolak di luar staging (ModulSandbox).
 *  5. Hasil dicatat ke RSTXN_SATUSEHAT_KIRIMS (tab Status Kirim).
 */
final class MesinKirim
{
    /** Detik. Lebih lama dari waktu terburuk satu langkah (beberapa request × batas 10 detik). */
    private const DURASI_KUNCI = 120;

    public function jalankan(string $jalur, string $namaLangkah, string $noKunjungan, bool $kirimManual = false): HasilKirim
    {
        // Ditolak sebelum menyentuh SATUSEHAT, dan tidak dicatat ke tabel status (bukan hasil kirim).
        $alasanDitutup = ModulSandbox::alasanDitutup($namaLangkah);
        if ($alasanDitutup !== '') {
            return HasilKirim::gagal($alasanDitutup);
        }

        $langkah = DaftarLangkahKirim::buat($jalur, $namaLangkah);
        $kunciKirim = Cache::store('database')->lock("satusehat:{$jalur}:{$noKunjungan}:{$langkah->namaKunci()}", self::DURASI_KUNCI);
        if (!$kunciKirim->get()) {
            // Bukan hasil kirim (pihak lain sedang mengirim) → tidak dicatat ke tabel status.
            return HasilKirim::terkunci("{$langkah->judul()} {$jalur} {$noKunjungan} sedang dikirim proses lain — tunggu sebentar lalu muat ulang.");
        }

        $konteks = null;
        try {
            $langkah->siapkan();
            $langkah->tandaiKirimManual($kirimManual);
            $konteks = $this->konteks($jalur, $langkah, $noKunjungan, $kirimManual);
            $hasilKirim = $this->ditahanTask99($jalur, $langkah, $konteks)
                ? HasilKirim::dilewati('Kunjungan dibatalkan (Batal Layanan) — tidak dikirim ke SATUSEHAT.')
                : $langkah->kirim($konteks);
        } catch (PrasyaratBelumTerkirim $exception) {
            $hasilKirim = HasilKirim::prasyaratBelum($exception->getMessage());
        } catch (\DomainException $exception) {
            $hasilKirim = HasilKirim::gagal($exception->getMessage());
        } catch (\Throwable $exception) {
            $namaItemDitolak = $langkah->namaItemDitolak();
            $hasilKirim = HasilKirim::gagalSementara($langkah->judul() . ($namaItemDitolak !== '' ? " gagal pada {$namaItemDitolak}: " : ' gagal: ') . $langkah->ringkasGalat($exception));
        } finally {
            $kunciKirim->release();
        }

        StatusKirimSatuSehat::catat($jalur, $noKunjungan, $langkah->nama(), $hasilKirim);
        if ($konteks !== null && $langkah->nama() === 'encounter') {
            $this->catatKeMenuBatalLayanan($jalur, $konteks, $hasilKirim);
        }

        return $hasilKirim;
    }

    /**
     * Encounter kunjungan ber-Task 99 yang GAGAL dibatalkan harus tetap terlihat di menu Batal Layanan SATUSEHAT
     * (Belum selesai), walau semua layanan lainnya sudah beres atau memang tidak ada. Berhasil sesudahnya → selesai.
     */
    private function catatKeMenuBatalLayanan(string $jalur, KonteksKirim $konteks, HasilKirim $hasilBatalEncounter): void
    {
        if (TaskIdAntrean::waktuTask99($konteks->dataKunjungan) === '') {
            return;
        }
        if (!$hasilBatalEncounter->berhasil) {
            StatusKirimSatuSehat::catat($jalur, $konteks->noKunjungan, LangkahBatalLayanan::NAMA,
                HasilKirim::gagalSementara('Encounter belum berhasil dibatalkan di SATUSEHAT. Klik Batalkan untuk mengulang.'));

            return;
        }
        $layananBelumBeresList = LayananTerkirim::layananBelumBeres($jalur, (array) ($konteks->dataKunjungan['satusehat'] ?? []));
        if ($layananBelumBeresList === [] && StatusKirimSatuSehat::statusTerakhir($jalur, $konteks->noKunjungan, LangkahBatalLayanan::NAMA) === StatusKirimSatuSehat::GAGAL) {
            StatusKirimSatuSehat::catat($jalur, $konteks->noKunjungan, LangkahBatalLayanan::NAMA, HasilKirim::sukses('Encounter dibatalkan di SATUSEHAT. Semua sudah selesai.'));
        }
    }

    /** Keadaan + pratinjau untuk kartu (tanpa kunci, tanpa menulis apa pun). */
    public function bacaKartu(string $jalur, string $namaLangkah, string $noKunjungan, bool $denganPratinjau): array
    {
        $langkah = DaftarLangkahKirim::buat($jalur, $namaLangkah);
        if (ModulSandbox::alasanDitutup($namaLangkah) !== '') {
            return [$langkah, new KeadaanKartu(tampil: false, bisaDikirim: false), []];
        }
        try {
            $konteks = $this->konteks($jalur, $langkah, $noKunjungan);
        } catch (\DomainException $exception) {
            return [$langkah, new KeadaanKartu(bisaDikirim: false, catatanList: [KeadaanKartu::catatan($exception->getMessage(), 'peringatan')]), []];
        }

        $keadaan = $langkah->keadaan($konteks);
        if ($this->ditahanTask99($jalur, $langkah, $konteks)) {
            return [$langkah, new KeadaanKartu(
                tampil: $keadaan->tampil,
                terkirim: $keadaan->terkirim,
                bisaDikirim: false,
                labelTombol: $keadaan->terkirim ? $keadaan->labelTombol : 'Tidak dikirim',
                catatanList: [...$keadaan->catatanList, KeadaanKartu::catatan('Kunjungan dibatalkan (Batal Layanan) — tidak dikirim ke SATUSEHAT.', 'biasa')],
            ), $denganPratinjau ? $langkah->pratinjau($konteks) : []];
        }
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
            } elseif (($perubahan['tanpaSidik'] ?? 0) > 0) {
                // Terkirim sebelum fitur sidik: isi di SATUSEHAT tak diketahui → pengingat (abu-abu, bukan kuning).
                $keadaan = new KeadaanKartu(
                    tampil: $keadaan->tampil,
                    terkirim: $keadaan->terkirim,
                    bisaDikirim: $keadaan->bisaDikirim,
                    labelTombol: $keadaan->labelTombol,
                    catatanList: [...$keadaan->catatanList, KeadaanKartu::catatan("{$perubahan['tanpaSidik']} item terkirim sebelum ada sidik — tekan Kirim untuk menyamakan dengan EMR.", 'biasa')],
                );
            }
        }

        return [$langkah, $keadaan, $denganPratinjau ? $langkah->pratinjau($konteks) : []];
    }

    /**
     * Kunjungan RJ / UGD / RI ber-Task 99 (kunjungan dibatalkan, tak bisa dikembalikan): semua langkah ditahan kecuali
     * Encounter & Batal Layanan — yang justru membatalkan data terkirim. Status F kasir sengaja TIDAK dipakai (bisa F → A).
     */
    private function ditahanTask99(string $jalur, LangkahKirim $langkah, KonteksKirim $konteks): bool
    {
        // Nama langkah, bukan instanceof: EncounterSelesaiRj (Finish) turunan EncounterRj dan HARUS ditahan.
        return in_array($jalur, ['RJ', 'UGD', 'RI'], true) && !in_array($langkah->nama(), ['encounter', LangkahBatalLayanan::NAMA], true) && TaskIdAntrean::waktuTask99($konteks->dataKunjungan) !== '';
    }

    private function konteks(string $jalur, LangkahKirim $langkah, string $noKunjungan, bool $kirimManual = false): KonteksKirim
    {
        $sumberData = DaftarLangkahKirim::sumberData($jalur);

        return new KonteksKirim($noKunjungan, $sumberData->baca($noKunjungan), $sumberData, $langkah->keyMilik(), $kirimManual);
    }
}
