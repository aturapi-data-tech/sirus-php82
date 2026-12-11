<?php

namespace App\Livewire\Hooks;

use Carbon\Carbon;

use function Livewire\on;

/**
 * Nama file PDF unduhan (Livewire download) = <jenis dokumen>-<ddmmyyyyHHmiss>.pdf — keputusan user
 * 2026-12-11: nama file tidak memuat nomor apa pun (No. RJ/UGD/RI/SLS, No. RM), sejalan dgn cetakan
 * yang sudah tidak mencetak primary key. Jenis dokumen = kata-kata huruf dari nama asal
 * (mis. 'eresep-0124517Z-668253.pdf' → 'eresep-11122026153045.pdf').
 *
 * Pengecualian: nama yang memuat No. SEP BPJS (hasil Gabung Berkas BPJS/Kronis) dibiarkan — dipakai
 * Casemix untuk upload klaim.
 *
 * Terpusat di sini (bukan di ±150 komponen cetak), jadi cetakan baru otomatis ikut. Hanya .pdf.
 * Dipasang sebagai listener event 'dehydrate' Livewire dari AppServiceProvider::boot(). Listener ini
 * terdaftar SETELAH listener hook bawaan, jadi berjalan sesudah SupportFileDownloads menaruh effect
 * 'download'. (Bukan ComponentHook: hook yang didaftarkan setelah Livewire boot tidak pernah aktif.)
 */
final class SaringNamaUnduhan
{
    public static function pasang(): void
    {
        on('dehydrate', function ($component, $context) {
            $nama = $context->effects['download']['name'] ?? null;
            if (is_string($nama) && $nama !== '') {
                $context->effects['download']['name'] = self::bersihkan($nama);
            }
        });
    }

    public static function bersihkan(string $nama): string
    {
        if (!preg_match('/^(.*)\.pdf$/i', $nama, $bagian)) {
            return $nama;
        }
        $tokenList = preg_split('/[-_\s]+/', $bagian[1], -1, PREG_SPLIT_NO_EMPTY);

        // Nama No. SEP (Gabung Berkas) tetap — dipakai upload klaim BPJS.
        foreach ($tokenList as $token) {
            if (preg_match('/^\d{4}R\d{7}V\d{6}$/i', $token)) {
                return $nama;
            }
        }

        $jenis = implode('-', array_filter($tokenList, fn(string $token) => preg_match('/^[A-Za-z]+$/', $token) === 1));
        $waktu = Carbon::now(config('app.timezone'))->format('dmYHis');

        return ($jenis !== '' ? $jenis . '-' : '') . $waktu . '.pdf';
    }
}
