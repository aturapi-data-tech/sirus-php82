<?php

namespace App\Support\Pacs;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Master Alat PACS (RSMST_PACS_ALATS, DDL: docs/ddl-pacs-alat.sql): alat yang hasilnya masuk PACS.
 *
 * Kolom CARA_KIRIM:
 *   DICOM  alat bicara langsung dengan Orthanc (AE Title, IP, port); didaftarkan, menerima worklist, bisa dites;
 *   FTP    alat tanpa DICOM: PDF-nya ditaruh alat di FOLDER_FTP, SIRUS yang membungkusnya jadi DICOM (BerkasAlat).
 * Kolom LOKASI = order yang diterima alat:
 *   RAD  (Radiologi)        order radiologi RJ/UGD/RI yang kelompok modalitasnya sama;
 *   ALAT (Pemeriksaan Alat) nomor A... dari EMR RJ/UGD/RI. POLI_ID (boleh kosong) hanya menyaring pasien RJ;
 *        UGD & RI selalu ikut, sama seperti PemeriksaanAlat::pilihanUntuk(). Nilai lama POLI dibaca sama dengan ALAT.
 * Untuk ALAT, dokter memilih nama alatnya di EMR, lalu pemeriksaannya (detail RSMST_PACS_ALAT_PEMERIKSAANS: nama, template
 * bacaan, LOINC; DDL: docs/ddl-pacs-alat-pemeriksaan.sql).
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

    /** Cara hasil alat sampai ke Orthanc (kolom CARA_KIRIM). */
    public const CARA_KIRIM = ['DICOM' => 'DICOM langsung', 'FTP' => 'FTP (PDF)'];

    /** Order yang diterima alat (kolom LOKASI). */
    public const LOKASI = ['RAD' => 'Radiologi', 'ALAT' => 'Pemeriksaan Alat'];

    /** Alat penerima Pemeriksaan Alat? (ALAT, atau POLI dari versi pertama Master Alat PACS) */
    public static function terimaPemeriksaanAlat(object $alat): bool
    {
        return in_array(strtoupper(trim((string) $alat->lokasi)), ['ALAT', 'POLI'], true);
    }

    /** Ringkasan order yang diterima, untuk tabel: "Pemeriksaan Alat · RJ Poli Kandungan, UGD, RI". */
    public static function ringkasanOrder(object $alat): string
    {
        if (! self::terimaPemeriksaanAlat($alat)) {
            return 'Radiologi · RJ, UGD, RI';
        }
        $poli = filled($alat->poli_id) ? 'RJ '.($alat->poli_desc ?: 'poli '.$alat->poli_id) : 'RJ semua poli';

        return "Pemeriksaan Alat · {$poli}, UGD, RI";
    }

    public static function kirimFtp(object $alat): bool
    {
        return trim((string) $alat->cara_kirim) === 'FTP';
    }

    /** Alat FTP aktif, tujuan pengambilan PDF. */
    public function ftpList(): Collection
    {
        if (! self::siap()) {
            return collect();
        }

        return DB::table('rsmst_pacs_alats')->where('active_status', '1')->where('cara_kirim', 'FTP')->whereNotNull('folder_ftp')
            ->orderBy('alat_id')->get(['alat_id', 'alat_name', 'folder_ftp', 'modalitas']);
    }

    /** Semua alat aktif penerima Pemeriksaan Alat: dokter memilih nama alatnya di EMR. Tabel belum siap = kosong. */
    public static function alatPemeriksaanList(): Collection
    {
        if (! self::siap()) {
            return collect();
        }

        return DB::table('rsmst_pacs_alats')->where('active_status', '1')->orderBy('alat_id')->get(['alat_id', 'alat_name', 'cara_kirim', 'modalitas', 'lokasi', 'poli_id'])
            ->filter(fn (object $alat) => self::terimaPemeriksaanAlat($alat))->values();
    }

    /** Tabel detail pemeriksaan per alat sudah dipasang? */
    public static function pemeriksaanSiap(): bool
    {
        try {
            return DB::getSchemaBuilder()->hasTable('rsmst_pacs_alat_pemeriksaans');
        } catch (Throwable) {
            return false;
        }
    }

    /** @return Collection<int, object> pemeriksaan_id => pemeriksaan aktif milik satu alat */
    public static function pemeriksaanDariAlat(int $alatId): Collection
    {
        if ($alatId <= 0 || ! self::pemeriksaanSiap()) {
            return collect();
        }

        return DB::table('rsmst_pacs_alat_pemeriksaans')->where('alat_id', $alatId)->where('active_status', '1')
            ->orderBy('pemeriksaan_name')->get()->keyBy(fn (object $pemeriksaan) => (int) $pemeriksaan->pemeriksaan_id);
    }

    /** Tabel & kolom terbaru (CARA_KIRIM, FOLDER_FTP) sudah dipasang? Selama belum, worklist tidak punya alat tujuan. */
    public static function siap(): bool
    {
        try {
            return (bool) DB::scalar("SELECT COUNT(*) FROM user_tab_columns WHERE table_name = 'RSMST_PACS_ALATS' AND column_name = 'FOLDER_FTP'");
        } catch (Throwable) {
            return false;
        }
    }

    /** Alat DICOM aktif yang sudah didaftarkan petugas, beserta nama polinya. Tabel belum ada = kosong. */
    public function terdaftarList(): Collection
    {
        if (! self::siap()) {
            return collect();
        }

        return DB::table('rsmst_pacs_alats as a')
            ->leftJoin('rsmst_polis as p', 'a.poli_id', '=', 'p.poli_id')
            ->where('a.active_status', '1')
            ->where('a.terdaftar_orthanc', '1')
            ->where('a.cara_kirim', 'DICOM')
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
