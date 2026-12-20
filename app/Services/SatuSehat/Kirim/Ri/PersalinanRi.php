<?php

namespace App\Services\SatuSehat\Kirim\Ri;

use App\Services\SatuSehat\Kirim\LangkahPersalinan;

/** Persalinan (INC) data ibu — RI (VK). Logika di Kirim\LangkahPersalinan. */
class PersalinanRi extends LangkahPersalinan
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
