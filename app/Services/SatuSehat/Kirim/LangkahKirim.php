<?php

namespace App\Services\SatuSehat\Kirim;

use App\Http\Traits\SATUSEHAT\SatuSehatTrait;
use App\Services\SatuSehat\HasilKirim;

/**
 * SATU langkah kirim SATUSEHAT (= satu kartu di modal SATUSEHAT), mis. `encounter`, `condition`.
 *
 * Kelas langkah HANYA berisi aturan resource-nya:
 *   data apa yang dibaca  →  payload apa yang dikirim  →  key apa yang disimpan.
 * Yang bukan urusan langkah (kunci kirim, baca JSON kunjungan, simpan key, catat status, toast,
 * antrean, tampilan kartu) sudah diurus MesinKirim, SumberData per jalur, dan kartu umum.
 *
 * Menambah langkah baru = buat satu kelas turunan ini + daftarkan di DaftarLangkahKirim.
 */
abstract class LangkahKirim
{
    // Token, HTTP, log, konversi UTC. Kelas turunan boleh menambah trait resource (EncounterTrait, …)
    // sebagai penyusun payload.
    use SatuSehatTrait;

    /** Nama langkah: kunci di DaftarLangkahKirim, kolom LANGKAH tabel status, event kartu. */
    abstract public function nama(): string;

    /** Judul & keterangan singkat di kartu. */
    abstract public function judul(): string;

    abstract public function keterangan(): string;

    /**
     * Key node `satusehat` yang BOLEH ditulis langkah ini. KonteksKirim menolak key lain —
     * satu langkah tak bisa menimpa id milik langkah lain.
     *
     * @return list<string>
     */
    abstract public function keyMilik(): array;

    /**
     * Kirim. Data tak lengkap → lempar \DomainException (jadi "gagal data", tidak diulang antrean).
     * Galat HTTP / SATUSEHAT dibiarkan terlempar (jadi "gagal sementara", diulang antrean).
     */
    abstract public function kirim(KonteksKirim $konteks): HasilKirim;

    /**
     * Isi yang AKAN dikirim, untuk panel pratinjau kartu.
     *
     * @return list<array{label: string, nilai: string, ket?: string}>
     */
    abstract public function pratinjau(KonteksKirim $konteks): array;

    /** Kalimat panel pratinjau saat tak ada yang akan dikirim — sebut sebabnya (data EMR mana yang kosong). */
    public function teksPratinjauKosong(): string
    {
        return 'Belum ada data yang akan dikirim — lihat pesan saat menekan Kirim.';
    }

    /** Keadaan kartu: sudah terkirim?, tulisan tombol, catatan di bawah judul. */
    abstract public function keadaan(KonteksKirim $konteks): KeadaanKartu;

    /**
     * Nama kunci kirim. Dua langkah yang mengubah resource SAMA memakai kunci yang sama
     * (encounter & encounter-selesai sama-sama mengubah Encounter).
     */
    public function namaKunci(): string
    {
        return $this->nama();
    }

    /** Dipanggil MesinKirim sebelum kirim(): kredensial dari config (Pengaturan Integrasi). */
    public function siapkan(): void
    {
        $this->initializeSatuSehat();
    }

    /**
     * PETA PER ITEM — kirim hanya item yang kuncinya BELUM ada di peta (kunci item → id SATUSEHAT).
     *
     *  - Item yang sudah terkirim dilewati → kirim ulang MELANJUTKAN sisa, tidak menggandakan, dan item
     *    yang ditambahkan belakangan ikut terkirim.
     *  - Galat di tengah: peta yang sudah terisi DISIMPAN dulu, lalu galat diteruskan ke MesinKirim
     *    (gagal sementara → antrean mencoba lagi mulai dari item yang tersisa).
     *  - Kunci item WAJIB stabil antar-kiriman (mis. kode LOINC, productId, tanggal penilaian) — jangan
     *    nomor urut yang bisa bergeser.
     *
     * @param  array<string, string>  $petaId        peta yang sudah tersimpan
     * @param  array<string, mixed>   $itemPerKunci  semua item yang seharusnya terkirim
     * @param  callable(mixed, string): string  $kirimSatu   kirim satu item → id ('' = SATUSEHAT tak mengembalikan id)
     * @param  callable(array<string, string>): void  $simpanPeta  tulis peta (+ daftar id turunannya) ke JSON
     * @return array{petaId: array<string, string>, jumlahBaru: int, tanpaIdList: list<string>}
     */
    protected function kirimPerItem(array $petaId, array $itemPerKunci, callable $kirimSatu, callable $simpanPeta): array
    {
        $jumlahBaru = 0;
        $tanpaIdList = [];
        try {
            foreach ($itemPerKunci as $kunciItem => $item) {
                $kunciItem = (string) $kunciItem;
                if (isset($petaId[$kunciItem])) {
                    continue;
                }
                $idSatuSehat = $kirimSatu($item, $kunciItem);
                if ($idSatuSehat === '') {
                    $tanpaIdList[] = $kunciItem;
                    continue;
                }
                $petaId[$kunciItem] = $idSatuSehat;
                $jumlahBaru++;
            }
        } catch (\Throwable $exception) {
            // Dibungkus try sendiri supaya kegagalan menyimpan tidak menutupi galat aslinya.
            try {
                $simpanPeta($petaId);
            } catch (\Throwable) {
            }
            throw $exception;
        }
        $simpanPeta($petaId);

        return ['petaId' => $petaId, 'jumlahBaru' => $jumlahBaru, 'tanpaIdList' => $tanpaIdList];
    }

    /**
     * Kunci unik untuk item yang bisa muncul lebih dari sekali (mis. obat sama diresepkan dua kali):
     * kemunculan pertama = kunci apa adanya, berikutnya diberi akhiran #2, #3, …
     *
     * @param  array<string, int>  $jumlahPerKunci  penghitung, diteruskan antar-panggilan
     */
    protected function kunciUnik(string $kunciDasar, array &$jumlahPerKunci): string
    {
        $jumlahPerKunci[$kunciDasar] = ($jumlahPerKunci[$kunciDasar] ?? 0) + 1;

        return $jumlahPerKunci[$kunciDasar] === 1 ? $kunciDasar : "{$kunciDasar}#{$jumlahPerKunci[$kunciDasar]}";
    }

    public function ringkasGalat(\Throwable $exception): string
    {
        return $this->ringkasErrorSatuSehat($exception);
    }
}
