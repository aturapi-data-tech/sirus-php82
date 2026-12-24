<?php

namespace App\Support\Pacs;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Master Alat PACS (RSMST_PACS_ALATS, DDL: docs/ddl-pacs-alat.sql): alat DICOM yang menerima worklist.
 *
 * Lokasi RAD (Radiologi) menerima order radiologi RJ/UGD/RI yang kelompok modalitasnya sama.
 * Lokasi POLI menerima Pemeriksaan Alat (nomor A...) dari kunjungan RJ di poli itu, juga dari UGD dan RI
 * (UGD & RI tidak disaring poli, sama seperti PemeriksaanAlat::pilihanUntuk()).
 * Simpan hanya menulis ke tabel. Petugas menekan Daftarkan, lalu SIRUS mendaftarkan alat di Orthanc dengan nama
 * sirus-alat-{alat_id} (TERDAFTAR_ORTHANC = '1'); node lain tidak disentuh. Hanya alat aktif & terdaftar yang menerima
 * worklist dan dipasang ulang otomatis sesudah Orthanc restart.
 */
class AlatPacs
{
    public const AWALAN_ORTHANC = 'sirus-alat-';

    /** Kode DICOM yang bisa dipilih => keterangan. */
    public const MODALITAS = [
        'DX' => 'DX - Rontgen digital',
        'CR' => 'CR - Rontgen CR',
        'CT' => 'CT - CT Scan',
        'MR' => 'MR - MRI',
        'US' => 'US - USG',
        'ECG' => 'ECG - EKG',
    ];

    public const LOKASI = ['RAD' => 'Radiologi', 'POLI' => 'Poli'];

    /** Tabel sudah dipasang? Selama belum, worklist tidak punya alat tujuan. */
    public static function siap(): bool
    {
        try {
            return (bool) DB::scalar("SELECT COUNT(*) FROM user_tables WHERE table_name = 'RSMST_PACS_ALATS'");
        } catch (Throwable) {
            return false;
        }
    }

    /** Alat aktif yang sudah didaftarkan petugas, beserta nama polinya. Tabel belum ada = kosong. */
    public function terdaftarList(): Collection
    {
        if (! self::siap()) {
            return collect();
        }

        return DB::table('rsmst_pacs_alats as a')
            ->leftJoin('rsmst_polis as p', 'a.poli_id', '=', 'p.poli_id')
            ->where('a.active_status', '1')
            ->where('a.terdaftar_orthanc', '1')
            ->orderBy('a.alat_id')
            ->get(['a.alat_id', 'a.alat_name', 'a.ae_title', 'a.ip_alat', 'a.port_alat', 'a.modalitas', 'a.lokasi', 'a.poli_id', 'p.poli_desc']);
    }

    /** Rontgen DX dan CR satu kelompok: order foto rontgen tidak tahu alatnya DX atau CR. */
    public static function kelompok(string $modalitas): string
    {
        $modalitas = strtoupper(trim($modalitas));

        return in_array($modalitas, ['DX', 'CR'], true) ? 'RONTGEN' : $modalitas;
    }

    public static function namaDiOrthanc(int|string $alatId): string
    {
        return self::AWALAN_ORTHANC.$alatId;
    }

    /** Isian DicomModalities Orthanc untuk satu alat. */
    public static function setelanOrthanc(object $alat): array
    {
        return [
            'AET' => trim((string) $alat->ae_title),
            'Host' => trim((string) $alat->ip_alat),
            'Port' => (int) $alat->port_alat,
            'AllowEcho' => true,
            'AllowFind' => true,
            'AllowFindWorklist' => true,
            'AllowStore' => true,
        ];
    }
}
