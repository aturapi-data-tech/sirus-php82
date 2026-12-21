<?php

namespace App\Services\SatuSehat\Kirim;

/**
 * Pengaman modul SATUSEHAT yang di Playbook masih "hanya tersedia di Environment Sandbox"
 * (config satusehat.modul_sandbox). Langkahnya hanya hidup di staging: di production kartunya tidak
 * tampil dan MesinKirim menolak menjalankannya.
 *
 * Modul dibuka Kemenkes di production → hapus entrinya dari config; tak ada kode lain yang diubah.
 */
final class ModulSandbox
{
    /** Alasan langkah ini ditutup di environment aktif; '' = boleh jalan. */
    public static function alasanDitutup(string $namaLangkah): string
    {
        if (self::diStaging()) {
            return '';
        }
        foreach (config('satusehat.modul_sandbox', []) as $modul) {
            if (in_array($namaLangkah, $modul['langkah'], true)) {
                return "Modul {$modul['label']} masih khusus Sandbox SATUSEHAT (dicek {$modul['dicek']}) — belum boleh dijalankan di production.";
            }
        }

        return '';
    }

    /** Dikenali dari alamat server uji Kemenkes; alamat lain (termasuk kosong) dianggap production. */
    public static function diStaging(): bool
    {
        return str_contains((string) parse_url((string) config('satusehat.base_url'), PHP_URL_HOST), 'api-satusehat-stg');
    }
}
