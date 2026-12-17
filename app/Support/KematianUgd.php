<?php

namespace App\Support;

/**
 * Penanda "pasien UGD ini meninggal" dari dokumen EMR UGD. Satu sumber untuk syarat Surat Keterangan
 * Kematian: tab Modul Dokumen, formulirnya, dan viewer Rekam Medis.
 */
class KematianUgd
{
    public const SAAT_DATANG = 'saatDatang';
    public const DI_UGD = 'diUgd';

    /** '' = tidak meninggal · SAAT_DATANG = Screening P0 · DI_UGD = Tindak Lanjut dokter "Meninggal". */
    public static function dasar(array $dataUGD): string
    {
        if (data_get($dataUGD, 'screening.triaseSaran') === 'P0') {
            return self::SAAT_DATANG;
        }

        return data_get($dataUGD, 'perencanaan.tindakLanjut.tindakLanjut') === 'Meninggal' ? self::DI_UGD : '';
    }
}
