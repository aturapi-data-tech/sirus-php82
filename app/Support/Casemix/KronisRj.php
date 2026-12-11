<?php

namespace App\Support\Casemix;

/**
 * SUMBER TUNGGAL syarat kunjungan kronis Rawat Jalan — dipakai tab Casemix "Obat Kronis Rawat Jalan"
 * dan proses Gabung Berkas Massal Kronis. Query wajib memuat alias h = rstxn_rjhdrs dan
 * k = rsmst_klaimtypes (LEFT JOIN k.klaim_id = h.klaim_id).
 *
 *  LAMA → pasien didaftar ulang dengan klaim berstatus KRONIS (mis. KR); seluruh obat = kronis.
 *  BARU → satu kunjungan BPJS, obat dibagi BPJS + Kronis di apotek (rstxn_rjhdrs.status_kronis 'Y').
 *  Berkas kronis KEDUA model = slot 300–399 (komponen berkas-kronis-rj-actions); Gabung Massal hanya
 *  mengambil slot ini. Berkas KR lama di slot BPJS tetap ada di Berkas BPJS, tidak ikut digabung.
 */
final class KronisRj
{
    public const SYARAT_LAMA = "k.klaim_status = 'KRONIS'";

    public const SYARAT_BARU = "(k.klaim_status = 'BPJS' AND h.status_kronis = 'Y')";

    /** Slot berkas kronis model baru di rstxn_rjuploadbpjses.seq_file. */
    public const SLOT_KRONIS_AWAL = 300;
    public const SLOT_KRONIS_AKHIR = 399;

    public static function syaratSemua(): string
    {
        return '(' . self::SYARAT_LAMA . ' OR ' . self::SYARAT_BARU . ')';
    }
}
