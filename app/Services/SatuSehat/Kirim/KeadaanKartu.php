<?php

namespace App\Services\SatuSehat\Kirim;

/** Apa yang ditampilkan kartu kirim untuk satu langkah — dihitung langkahnya, digambar kartu umum. */
final class KeadaanKartu
{
    /**
     * @param  list<array{teks: string, nada: string}> $catatanList nada: sukses | peringatan | biasa
     */
    public function __construct(
        /** Kartu ditampilkan? (mis. Finish baru muncul setelah Encounter ada) */
        public readonly bool $tampil = true,
        /** Langkah sudah tuntas → tombol hijau + ikon centang. */
        public readonly bool $terkirim = false,
        /** Tombol boleh ditekan? (mis. Condition butuh Encounter dulu) */
        public readonly bool $bisaDikirim = true,
        public readonly string $labelTombol = 'Kirim',
        public readonly array $catatanList = [],
        /** Sudah terkirim TAPI isi EMR berubah sesudahnya → tombol kuning "Kirim Update" + badge. */
        public readonly bool $perluUpdate = false,
        /** Tulisan badge kuning saat perluUpdate. */
        public readonly string $teksBadge = 'Perlu update',
    ) {}

    public static function catatan(string $teksCatatan, string $nada = 'biasa'): array
    {
        return ['teks' => $teksCatatan, 'nada' => $nada];
    }
}
