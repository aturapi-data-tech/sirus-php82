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
     *  - SIDIK (bila $sidikLama diberikan, bukan null): tiap item disidik (hash isinya). Item yang sudah
     *    terkirim tapi isinya berubah → PUT ke id lama lewat perbaruiLewat(). Item terkirim yang belum
     *    punya sidik (dikirim sebelum fitur ini) hanya dicatat sidiknya, tidak di-PUT. Item yang hilang
     *    dari EMR dibiarkan di SATUSEHAT (keputusan user 2026-12-19).
     *
     * @param  array<string, string>  $petaId        peta yang sudah tersimpan
     * @param  array<string, mixed>   $itemPerKunci  semua item yang seharusnya terkirim
     * @param  callable(mixed, string): string  $kirimSatu   kirim satu item → id ('' = SATUSEHAT tak mengembalikan id)
     * @param  callable(array<string, string>, array<string, string>): void  $simpanPeta  tulis peta id (+ sidik) ke JSON
     * @param  array<string, string>|null  $sidikLama  sidik tersimpan; null = tanpa fitur perbarui
     * @return array{petaId: array<string, string>, sidikPerKunci: array<string, string>, jumlahBaru: int, jumlahDiperbarui: int, tanpaIdList: list<string>}
     */
    protected function kirimPerItem(array $petaId, array $itemPerKunci, callable $kirimSatu, callable $simpanPeta, ?array $sidikLama = null): array
    {
        $pakaiSidik = $sidikLama !== null;
        $sidikPerKunci = (array) $sidikLama;
        $jumlahBaru = 0;
        $jumlahDiperbarui = 0;
        $tanpaIdList = [];
        try {
            foreach ($itemPerKunci as $kunciItem => $item) {
                $kunciItem = (string) $kunciItem;
                $sidikItem = $pakaiSidik ? $this->sidik($item) : '';
                if (isset($petaId[$kunciItem])) {
                    if (!$pakaiSidik || ($sidikPerKunci[$kunciItem] ?? '') === $sidikItem) {
                        continue;
                    }
                    if (!isset($sidikPerKunci[$kunciItem])) {
                        $sidikPerKunci[$kunciItem] = $sidikItem; // patokan awal item lama, tanpa PUT
                        continue;
                    }
                    $this->perbaruiLewat($petaId[$kunciItem], fn() => $kirimSatu($item, $kunciItem));
                    $sidikPerKunci[$kunciItem] = $sidikItem;
                    $jumlahDiperbarui++;
                    continue;
                }
                $idSatuSehat = $kirimSatu($item, $kunciItem);
                if ($idSatuSehat === '') {
                    $tanpaIdList[] = $kunciItem;
                    continue;
                }
                $petaId[$kunciItem] = $idSatuSehat;
                if ($pakaiSidik) {
                    $sidikPerKunci[$kunciItem] = $sidikItem;
                }
                $jumlahBaru++;
            }
        } catch (\Throwable $exception) {
            // Dibungkus try sendiri supaya kegagalan menyimpan tidak menutupi galat aslinya.
            try {
                $simpanPeta($petaId, $sidikPerKunci);
            } catch (\Throwable) {
            }
            throw $exception;
        }
        $simpanPeta($petaId, $sidikPerKunci);

        return ['petaId' => $petaId, 'sidikPerKunci' => $sidikPerKunci, 'jumlahBaru' => $jumlahBaru,
            'jumlahDiperbarui' => $jumlahDiperbarui, 'tanpaIdList' => $tanpaIdList];
    }

    /**
     * Jalankan $kirim dengan pengait perbarui terpasang: POST pertama di dalamnya menjadi PUT ke $idSatuSehat
     * (SatuSehatTrait::makeRequest). Pengait selalu dilepas lagi, juga bila $kirim gagal sebelum mengirim.
     */
    protected function perbaruiLewat(string $idSatuSehat, callable $kirim): mixed
    {
        $this->idPerbaruiSatuSehat = $idSatuSehat;
        try {
            return $kirim();
        } finally {
            $this->idPerbaruiSatuSehat = null;
        }
    }

    /** Sidik isi item: hash dari isinya dengan kunci array diurutkan, supaya urutan field tak dianggap perubahan. */
    protected function sidik(mixed $item): string
    {
        $urutkan = function (mixed $nilai) use (&$urutkan): mixed {
            if (!is_array($nilai)) {
                return $nilai;
            }
            if (!array_is_list($nilai)) {
                ksort($nilai);
            }

            return array_map($urutkan, $nilai);
        };

        return sha1(json_encode($urutkan($item), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** Ringkasan hasil per item untuk pesan: "2 baru, 1 diperbarui, 5 total". */
    protected function ringkasPerItem(array $hasilPerItem, string $satuan = 'item'): string
    {
        $bagianList = [];
        if ($hasilPerItem['jumlahBaru'] > 0) {
            $bagianList[] = "{$hasilPerItem['jumlahBaru']} {$satuan} baru";
        }
        if (($hasilPerItem['jumlahDiperbarui'] ?? 0) > 0) {
            $bagianList[] = "{$hasilPerItem['jumlahDiperbarui']} diperbarui";
        }
        $bagianList[] = count($hasilPerItem['petaId']) . ' total';

        return implode(', ', $bagianList);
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
