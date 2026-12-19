<?php

namespace App\Services\SatuSehat\Kirim;

use App\Services\SatuSehat\Kirim\Rj\ConditionRj;
use App\Services\SatuSehat\Kirim\Rj\EncounterRj;
use App\Services\SatuSehat\Kirim\Rj\EncounterSelesaiRj;
use App\Services\SatuSehat\Kirim\Rj\SumberDataRj;

/**
 * Daftar langkah kirim per jalur: nama langkah → kelas langkah. Satu-satunya tempat mendaftarkan
 * langkah — dipakai kartu, antrean, dan Kirim Ulang. Nama di luar daftar ditolak (tak ada cabang "lainnya").
 */
final class DaftarLangkahKirim
{
    /** @var array<string, class-string<LangkahKirim>> */
    public const RJ = [
        'encounter' => EncounterRj::class,
        'condition' => ConditionRj::class,
        'encounter-selesai' => EncounterSelesaiRj::class,
    ];

    public static function ada(string $jalur, string $namaLangkah): bool
    {
        return isset(self::kelasPerLangkah($jalur)[$namaLangkah]);
    }

    public static function buat(string $jalur, string $namaLangkah): LangkahKirim
    {
        $kelasLangkah = self::kelasPerLangkah($jalur)[$namaLangkah]
            ?? throw new \InvalidArgumentException("Langkah SATUSEHAT {$jalur} tidak dikenal: {$namaLangkah}");

        return app($kelasLangkah);
    }

    public static function sumberData(string $jalur): SumberDataKunjungan
    {
        if ($jalur === 'RJ') {
            return app(SumberDataRj::class);
        }
        throw new \InvalidArgumentException("Jalur SATUSEHAT belum didukung model langkah: {$jalur}");
    }

    /** @return array<string, class-string<LangkahKirim>> */
    private static function kelasPerLangkah(string $jalur): array
    {
        if ($jalur === 'RJ') {
            return self::RJ;
        }

        return [];
    }
}
