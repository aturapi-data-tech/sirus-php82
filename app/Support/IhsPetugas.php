<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * IHS Practitioner (SATUSEHAT) seorang petugas dari KODE USER-nya (myuser_code = userLogCode di stempel TTD).
 *
 * Dua sumber, berurutan:
 *   1. users.myuser_ihs — diisi di User Control lewat NIK (nakes non-dokter: apoteker, gizi, perawat,
 *      penunjang; DDL database/sql/2026_12_19_alter_users_nik_ihs.sql).
 *   2. rsmst_doctors.dr_uuid dengan dr_id = kode user — dokter yang kodenya sama dengan master dokter.
 *
 * Kosong = petugas belum punya IHS; PEMANGGIL yang memutuskan (tolak dengan pesan jelas), jangan diganti
 * IHS orang lain (keputusan user 2026-12-19: penelaah resep ≠ dokter penulis resep).
 */
final class IhsPetugas
{
    public static function dariKodeUser(string $kodeUser): string
    {
        $kodeUser = trim($kodeUser);
        if ($kodeUser === '') {
            return '';
        }

        $ihsUser = trim((string) (DB::table('users')->where('myuser_code', $kodeUser)->value('myuser_ihs') ?? ''));
        if ($ihsUser !== '') {
            return $ihsUser;
        }

        return trim((string) (DB::table('rsmst_doctors')->where('dr_id', $kodeUser)->value('dr_uuid') ?? ''));
    }
}
