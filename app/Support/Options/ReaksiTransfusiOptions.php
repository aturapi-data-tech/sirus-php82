<?php

namespace App\Support\Options;

/**
 * Sumber tunggal pilihan & label Laporan Reaksi Transfusi Darah.
 * Dipakai form (actions), cetak PDF, dan viewer Rekam Medis — jangan diduplikasi.
 */
class ReaksiTransfusiOptions
{
    /** Produk darah yang dilaporkan (bantuan ketik; jenis lain tetap boleh diketik). */
    public const JENIS_DARAH = [
        'Whole Blood (WB)',
        'Packed Red Cell (PRC)',
        'Thrombocyte Concentrate (TC)',
        'Fresh Frozen Plasma (FFP)',
    ];

    /** Daftar periksa — jawaban 'Ya' | 'Tidak' | '' (belum diisi). */
    public const DAFTAR_PERIKSA = [
        'identitasPasienBenar' => 'Apakah identitas pasien benar?',
        'kantongDarahBenar' => 'Kantong darah benar?',
        'nomorKantongBenar' => 'No. kantong darah benar?',
    ];

    /** Gejala & tanda klinis, urutan mengikuti formulir kertas (per kolom). "BAK merah" di kertas tertulis "BAK biru" (salah tulis). */
    public const GEJALA = [
        'demam' => 'Demam',
        'menggigil' => 'Menggigil',
        'gatal' => 'Gatal-gatal',
        'nyeriPinggangBawah' => 'Nyeri pinggang bawah',
        'nyeriDada' => 'Nyeri dada',
        'cemas' => 'Cemas',
        'sakitKepala' => 'Sakit kepala',
        'kulitBiru' => 'Kulit biru',
        'bakMerah' => 'BAK merah / kecoklatan',
        'sesakNafas' => 'Sesak nafas',
        'perdarahanLuka' => 'Perdarahan dari luka',
    ];

    public const WAKTU_TANDA_VITAL = [
        'sebelumReaksi' => 'Sebelum terjadi reaksi transfusi',
        'saatReaksi' => 'Pada waktu terjadi reaksi transfusi',
    ];

    /** Bentuk kosong satu baris produk darah 12 jam sebelumnya. */
    public static function barisRiwayatKosong(): array
    {
        return [
            'nomorKantong' => '',
            'jenisDarah' => '',
            'tanggal' => '',
            'jamMulai' => '',
            'jamBerhenti' => '',
            'volume' => '',
            'reaksi' => 'Tidak',
        ];
    }

    /** Nama gejala yang dicentang, mis. ['Demam', 'Menggigil']. */
    public static function gejalaTerpilih(array $gejala): array
    {
        return array_values(array_filter(self::GEJALA, fn($kunci) => !empty($gejala[$kunci]), ARRAY_FILTER_USE_KEY));
    }
}
