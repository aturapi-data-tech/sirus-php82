<?php

namespace App\Support;

use Livewire\Component;

/**
 * Mengabari jendela Modul Dokumen (RJ/UGD/RI) supaya angka di tabnya dihitung ulang begitu sebuah dokumen
 * disimpan, di-TTD, dibuka kuncinya, atau dihapus.
 *
 * Dipanggil dari updateJsonRJ/UGD/RI, satu-satunya jalan tulis dokumen — modul baru ikut otomatis, tidak perlu
 * memancarkan event sendiri. Penulis JSON di luar folder modul-dokumen (EMR, pendaftaran, dst.) tidak mengabari.
 */
class PenandaTabModulDokumen
{
    public static function kabari(object $penulis, string $jalur, string $namaParameter, int|string $nomorKunjungan): void
    {
        if (!$penulis instanceof Component || !str_contains($penulis->getName(), '.modul-dokumen.')) {
            return;
        }

        $penulis->dispatch("refresh-modul-dokumen-{$jalur}-data", ...[$namaParameter => $nomorKunjungan]);
    }
}
