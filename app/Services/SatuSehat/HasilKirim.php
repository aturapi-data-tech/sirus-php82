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
        /** true bila langkah tidak mengirim apa pun karena data opsionalnya memang kosong (bukan kekurangan EMR). */
        public readonly bool $dilewati = false,
        /** true bila semua isinya sudah terkirim sebelumnya — tak ada POST; status hijau & pesan lama dipertahankan. */
        public readonly bool $sudahTerkirim = false,
        /** true bila langkah syarat (Encounter / Resep) belum terkirim — antrean menunda & mencoba lagi. */
        public readonly bool $prasyaratBelum = false,
    ) {}

    public static function sukses(string $pesan): self
    {
        return new self('success', $pesan, true);
    }

    public static function info(string $pesan, bool $berhasil = true): self
    {
        return new self('info', $pesan, $berhasil);
    }

    /** Data opsional kosong — tidak ada yang dikirim, tapi juga bukan kegagalan. Tercatat DILEWATI di Monitoring. */
    public static function dilewati(string $pesan): self
    {
        return new self('info', $pesan, true, dilewati: true);
    }

    /** Semua isinya sudah terkirim sebelumnya — tidak ada kiriman baru. */
    public static function sudahTerkirim(string $pesan): self
    {
        return new self('info', $pesan, true, sudahTerkirim: true);
    }

    public static function peringatan(string $pesan, bool $berhasil = true): self
    {
        return new self('warning', $pesan, $berhasil);
    }

    public static function gagal(string $pesan): self
    {
        return new self('error', $pesan, false);
    }

    /** Gagal karena langkah syarat belum terkirim. Tercatat gagal DATA; job antrean menunda lalu mencoba lagi. */
    public static function prasyaratBelum(string $pesan): self
    {
        return new self('error', $pesan, false, prasyaratBelum: true);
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
