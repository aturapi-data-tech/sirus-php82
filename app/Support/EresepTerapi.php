<?php

namespace App\Support;

use App\Support\Options\RacikanOptions;

/**
 * Teks resep di Perencanaan → Terapi (RJ/UGD), disusun dari `eresep` + `eresepRacikan`:
 *
 *   R/ CLORILEX TAB 100MG | No. 10 | S 2dd1 (Sesudah Makan)
 *   R1/ AMLODIPIN TAB 10MG - 2 mg
 *   Jml Racikan 12 | Kapsul | S 2 dd 1
 *
 * Kolom Terapi juga diketik dokter sendiri ("kontrol 1 minggu"): gabung() hanya mengganti baris resep,
 * baris lain dipertahankan di tempatnya.
 */
final class EresepTerapi
{
    private const BARIS_NON_RACIKAN = '/^R\/ .+ \| No\. .*\| S /';

    private const BARIS_BAHAN_RACIKAN = '/^R\d+\/ .+ -( |$)/';

    public static function teks(array $data): string
    {
        $barisNonRacikan = collect($data['eresep'] ?? [])->map(function (array $obat): string {
            $catatan = !empty($obat['catatanKhusus']) ? " ({$obat['catatanKhusus']})" : '';

            return "R/ {$obat['productName']} | No. {$obat['qty']} | S {$obat['signaX']}dd{$obat['signaHari']}{$catatan}";
        });

        $barisRacikan = collect($data['eresepRacikan'] ?? [])
            ->filter(fn($bahan) => isset($bahan['jenisKeterangan']))
            ->flatMap(function (array $bahan): array {
                $satuan = !empty($bahan['takar']) ? " {$bahan['takar']}" : '';

                return array_filter([
                    "{$bahan['noRacikan']}/ {$bahan['productName']} - " . ($bahan['dosis'] ?? '') . $satuan,
                    self::barisAturan($bahan),
                ]);
            });

        return $barisNonRacikan->concat($barisRacikan)->implode(PHP_EOL);
    }

    /** Terapi lama dengan baris resepnya diganti resep terbaru; ketikan dokter tetap di atas / di bawahnya. */
    public static function gabung(?string $terapiLama, array $data): string
    {
        $aturanSekarang = collect($data['eresepRacikan'] ?? [])->map(fn($bahan) => self::barisAturan((array) $bahan))->filter()->all();
        $sebelumResep = [];
        $sesudahResep = [];
        $resepDitemukan = false;
        $sesudahBahan = false;

        foreach (preg_split('/\R/', (string) $terapiLama) as $baris) {
            $barisBahan = (bool) preg_match(self::BARIS_BAHAN_RACIKAN, $baris);
            $barisResep = $barisBahan
                || preg_match(self::BARIS_NON_RACIKAN, $baris)
                || preg_match('/^Jml Racikan \d/', $baris)
                || ($sesudahBahan && self::barisAturanRacikan($baris, $aturanSekarang));
            $sesudahBahan = $barisBahan;

            if ($barisResep) {
                $resepDitemukan = true;
            } elseif ($resepDitemukan) {
                $sesudahResep[] = $baris;
            } else {
                $sebelumResep[] = $baris;
            }
        }

        // Belum pernah ada resep di Terapi: resep di atas, ketikan dokter di bawahnya
        if (!$resepDitemukan) {
            [$sebelumResep, $sesudahResep] = [[], $sebelumResep];
        }

        return collect([implode(PHP_EOL, $sebelumResep), self::teks($data), implode(PHP_EOL, $sesudahResep)])
            ->map(fn(string $bagian) => trim($bagian, "\r\n"))
            ->filter(fn(string $bagian) => trim($bagian) !== '')
            ->implode(PHP_EOL);
    }

    /** Penanda isi resep, untuk mengetahui resep berubah selama modal terbuka. */
    public static function sidik(array $data): string
    {
        return sha1(self::teks($data));
    }

    /** "Jml Racikan 12 | Kapsul | S 2 dd 1"; tiap bagian tampil walau yang lain kosong. */
    private static function barisAturan(array $bahan): string
    {
        return implode(' | ', array_filter([
            !empty($bahan['qty']) ? "Jml Racikan {$bahan['qty']}" : '',
            trim((string) ($bahan['catatan'] ?? '')),
            RacikanOptions::teksSigna($bahan['catatanKhusus'] ?? ''),
        ], fn(string $bagian) => $bagian !== ''));
    }

    private static function barisAturanRacikan(string $baris, array $aturanSekarang): bool
    {
        $baris = trim($baris);

        return preg_match('/(^|\| )S \S/', $baris) === 1
            || in_array($baris, RacikanOptions::BENTUK, true)
            || in_array($baris, $aturanSekarang, true);
    }
}
