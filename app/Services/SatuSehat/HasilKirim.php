<?php

namespace App\Services\SatuSehat;

/**
 * Hasil satu langkah kirim SATUSEHAT — dipakai bersama oleh tombol di modal (jadi toast)
 * dan worker antrean (jadi status/log). Layanan kirim TIDAK pernah memanggil toast sendiri,
 * karena worker tidak punya layar.
 *
 * tipe: success | info | warning | error (sama dengan tipe toast SIRUS).
 */
final class HasilKirim
{
    public function __construct(
        public readonly string $tipe,
        public readonly string $pesan,
        /** true bila SATUSEHAT menerima (atau resource sudah ada); false bila berhenti/gagal. */
        public readonly bool $berhasil,
        /** true bila berhenti karena proses lain sedang mengirim langkah yang sama — coba lagi nanti. */
        public readonly bool $sedangDikirim = false,
        /** true bila gagal karena jaringan/balasan SATUSEHAT — layak dicoba ulang; false = data perlu dibetulkan. */
        public readonly bool $bolehDiulang = false,
    ) {}

    public static function sukses(string $pesan): self
    {
        return new self('success', $pesan, true);
    }

    public static function info(string $pesan, bool $berhasil = true): self
    {
        return new self('info', $pesan, $berhasil);
    }

    public static function peringatan(string $pesan, bool $berhasil = true): self
    {
        return new self('warning', $pesan, $berhasil);
    }

    public static function gagal(string $pesan): self
    {
        return new self('error', $pesan, false);
    }

    /** Gagal saat berbicara dengan SATUSEHAT (jaringan, token, ditolak/eror server) — antrean mencoba ulang. */
    public static function gagalSementara(string $pesan): self
    {
        return new self('error', $pesan, false, false, true);
    }

    public static function terkunci(string $pesan): self
    {
        return new self('info', $pesan, false, true);
    }
}
