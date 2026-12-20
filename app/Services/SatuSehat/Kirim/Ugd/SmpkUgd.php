<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

use App\Services\SatuSehat\Kirim\LangkahSmpk;

/** SMPK — UGD (Surat Kematian UGD). Logika di Kirim\LangkahSmpk. */
class SmpkUgd extends LangkahSmpk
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

    protected function tempatMeninggalBawaan(): string
    {
        return 'Instalasi Gawat Darurat';
    }
}
