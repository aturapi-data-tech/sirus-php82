<?php

namespace App\Support\Options;

/**
 * Cairan masuk untuk balance cairan, dari entri Obat & Cairan RI/UGD
 * (observasi.obatDanCairan.pemberianObatDanCairan[]).
 *
 * Tiap entri boleh membawa `volumeMasuk` (cc) dan `jalurMasuk` (PARENTERAL / ORAL / NGT). Jalur menentukan baris lembar
 * Monitoring Harian: Parenteral = Koloid/Kristaloid (infus, injeksi, pelarut, darah), Oral = minum lewat mulut,
 * NGT = diet cair / bilasan lewat selang. Entri lama tanpa kunci ini = tidak dihitung, kecuali transfusi darah yang
 * volumenya memang sudah tercatat di `volumeDarah`.
 */
class CairanMasukOptions
{
    /**
     * OBAT = obat/cairan dari Master Obat; DARAH = transfusi; ORAL = minum lewat mulut; NGT = cairan lewat selang/sonde.
     * ORAL & NGT bukan obat (tidak dikirim SATUSEHAT) dan jalurMasuk-nya = jenisnya sendiri.
     */
    public const JENIS_PEMBERIAN = [
        'OBAT' => 'Obat / Cairan',
        'DARAH' => 'Transfusi Darah',
        'ORAL' => 'Oral (minum)',
        'NGT' => 'NGT / Sonde',
    ];

    public const JALUR = [
        'PARENTERAL' => 'Parenteral',
        'ORAL' => 'Oral',
        'NGT' => 'NGT / Sonde',
    ];

    /** Pilihan isian Jenis Cairan untuk Oral / NGT; tetap bisa diketik bebas. */
    public const JENIS_CAIRAN_ORAL_NGT = [
        'Air putih',
        'Susu',
        'Teh',
        'Jus',
        'Kuah / sup',
        'Diet cair / sonde',
        'Air bilasan NGT',
    ];

    /** Jenis entri yang BUKAN obat: tidak dikirim ke SATUSEHAT sebagai MedicationAdministration. */
    public static function bukanObat(array $entri): bool
    {
        return in_array($entri['jenisPemberian'] ?? 'OBAT', ['DARAH', 'ORAL', 'NGT'], true);
    }

    /** cc yang masuk; null = tidak dihitung (entri lama, tablet, volume kosong). */
    public static function volumeMasuk(array $entri): ?float
    {
        $volume = ($entri['jenisPemberian'] ?? '') === 'DARAH' && blank($entri['volumeMasuk'] ?? null)
            ? ($entri['volumeDarah'] ?? null)
            : ($entri['volumeMasuk'] ?? null);

        return is_numeric($volume) && (float) $volume > 0 ? (float) $volume : null;
    }

    /** PARENTERAL / ORAL / NGT; null bila entri tidak dihitung. Darah selalu parenteral. */
    public static function jalurMasuk(array $entri): ?string
    {
        if (self::volumeMasuk($entri) === null) {
            return null;
        }
        if (($entri['jenisPemberian'] ?? '') === 'DARAH') {
            return 'PARENTERAL';
        }
        $jalur = strtoupper(trim((string) ($entri['jalurMasuk'] ?? '')));

        return isset(self::JALUR[$jalur]) ? $jalur : null;
    }

    /** Teks tabel: "500 cc · Parenteral", atau "-" bila tidak dihitung. */
    public static function ringkasan(array $entri): string
    {
        $jalur = self::jalurMasuk($entri);
        if ($jalur === null) {
            return '-';
        }
        $volume = self::volumeMasuk($entri);

        return rtrim(rtrim(number_format($volume, 1, ',', '.'), '0'), ',') . ' cc · ' . self::JALUR[$jalur];
    }
}
