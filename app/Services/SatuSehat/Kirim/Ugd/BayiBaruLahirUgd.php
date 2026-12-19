<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

use App\Services\SatuSehat\Kirim\LangkahBayiBaruLahir;

/** Bayi baru lahir — kunjungan UGD bayi. Logika di Kirim\LangkahBayiBaruLahir. */
class BayiBaruLahirUgd extends LangkahBayiBaruLahir
{
    public function __construct(private SumberDataUgd $sumberDataUgd)
    {
        parent::__construct($sumberDataUgd);
    }

    protected function akhiranKeyJson(): string
    {
        return 'UGD';
    }

    protected function ihsDokterKunjungan(array $dataKunjungan): string
    {
        return $this->sumberDataUgd->ihsDokter($dataKunjungan);
    }
}
