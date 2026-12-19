<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

use App\Services\SatuSehat\Kirim\LangkahPersalinan;

/** Persalinan (INC) data ibu — UGD. Logika di Kirim\LangkahPersalinan. */
class PersalinanUgd extends LangkahPersalinan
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
