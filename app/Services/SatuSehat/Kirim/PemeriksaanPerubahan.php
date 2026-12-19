<?php

namespace App\Services\SatuSehat\Kirim;

/**
 * Bukan galat: dilempar kirimPerItem() / langkah ber-sidik saat LangkahKirim::periksaPerubahan() berjalan,
 * untuk menghentikan kirim() tepat sebelum ada yang berangkat ke SATUSEHAT, membawa hitungan perubahannya.
 */
final class PemeriksaanPerubahan extends \RuntimeException
{
    public function __construct(public readonly int $jumlahBaru, public readonly int $jumlahBerubah)
    {
        parent::__construct('Pemeriksaan perubahan selesai.');
    }
}
