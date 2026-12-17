<?php

namespace App\Support;

/**
 * Menulis nilai klinis beserta satuannya untuk tampilan: "88 x/mnt", "120/80 mmHg".
 *
 * Satuan hanya ditambahkan bila isinya murni angka (boleh koma, titik, garis miring). Isian lama berupa teks
 * bebas seperti "120/80 mmHg" atau "2 jari bawah pusat" ditulis apa adanya supaya satuannya tidak dobel.
 */
class NilaiBersatuan
{
    public static function teks(mixed $nilai, string $satuan): string
    {
        $nilai = trim((string) $nilai);

        if ($nilai === '') {
            return '-';
        }

        return preg_match('~^\d[\d.,/\s]*$~', $nilai) ? "{$nilai} {$satuan}" : $nilai;
    }
}
