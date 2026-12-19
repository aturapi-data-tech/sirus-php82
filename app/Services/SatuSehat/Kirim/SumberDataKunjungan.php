<?php

namespace App\Services\SatuSehat\Kirim;

use Carbon\Carbon;

/**
 * Akses data satu JALUR (RJ / UGD / RI) untuk langkah kirim — ditulis SEKALI per jalur,
 * bukan disalin ke tiap kartu (dulu parseDate/IHS pasien/saveResult ada di 22–23 kartu RJ saja).
 */
interface SumberDataKunjungan
{
    /** 'RJ' | 'UGD' | 'RI' */
    public function jalur(): string;

    /** JSON kunjungan. Tidak ditemukan → \DomainException. */
    public function baca(string $noKunjungan): array;

    /** Tulis key ke node `satusehat` di dalam lock baris; key lain tidak disentuh. */
    public function simpanKeySatuSehat(string $noKunjungan, array $nilaiPerKey): void;

    /** IHS pasien dari Master Pasien ('' bila kosong). */
    public function ihsPasien(array $dataKunjungan): string;

    /** Teks tanggal 'd/m/Y H:i:s' dari JSON. Kosong / tak terbaca → \DomainException (tidak diisi jam sekarang). */
    public function tanggal(string $teksTanggal, string $namaData): Carbon;
}
