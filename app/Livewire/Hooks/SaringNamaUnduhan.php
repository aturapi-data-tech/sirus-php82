<?php

namespace App\Livewire\Hooks;

use function Livewire\on;

/**
 * Nama file PDF unduhan (Livewire download) tidak boleh memuat nomor transaksi internal
 * (rj_no, rihdr_no, sls_no, checkup_no, …) — keputusan user 2026-12-11, sejalan dgn cetakan
 * yang sudah tidak mencetak primary key.
 *
 * Terpusat di sini (bukan di ±150 komponen cetak): token nama yang SELURUHNYA angka dan ≥5 digit
 * dibuang. No. RM (mis. 0124517Z) dan No. SEP (…R…V…) memuat huruf, jadi tetap; periode/tanggal
 * yang dipisah tanda hubung (06-2026) tokennya pendek, jadi tetap. Hanya .pdf.
 *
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
        $tokenList = array_filter($tokenList, fn(string $token) => !preg_match('/^\d{5,}$/', $token));
        $dasar = implode('-', $tokenList);
        return ($dasar !== '' ? $dasar : 'dokumen') . '.pdf';
    }
}
