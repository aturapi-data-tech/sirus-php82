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

    public function ringkasGalat(\Throwable $exception): string
    {
        return $this->ringkasErrorSatuSehat($exception);
    }
}
