<?php

namespace App\Services\SatuSehat\Kirim\Ri;

use App\Services\SatuSehat\Kirim\LangkahBayiBaruLahir;

/** Bayi baru lahir — kunjungan RI bayi. Logika di Kirim\LangkahBayiBaruLahir. */
class BayiBaruLahirRi extends LangkahBayiBaruLahir
{
    public function __construct(private SumberDataRi $sumberDataRi)
    {
        parent::__construct($sumberDataRi);
    }

    protected function akhiranKeyJson(): string
    {
        return 'RI';
    }

    protected function ihsDokterKunjungan(array $dataKunjungan): string
    {
        return $this->sumberDataRi->ihsDokter($dataKunjungan);
    }
}
