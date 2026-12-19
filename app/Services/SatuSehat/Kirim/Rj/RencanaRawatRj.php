<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 6. Rencana → CarePlan Rencana Rawat Pasien — jalur RJ
// │ Catatan     : logika di LangkahRencanaRawat; di sini hanya kategori & sumber data. Playbook RJ v7.0 bab 8 — kategori SNOMED 736271009 Outpatient care plan.
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\Kirim\LangkahRencanaRawat;
use Carbon\Carbon;

class RencanaRawatRj extends LangkahRencanaRawat
{
    public function __construct(private SumberDataRj $sumberDataRj) {}

    protected function kategoriCarePlan(): array
    {
        return ['coding' => [['system' => 'http://snomed.info/sct', 'code' => '736271009', 'display' => 'Outpatient care plan']]];
    }

    protected function ihsPasien(array $dataKunjungan): string
    {
        return $this->sumberDataRj->ihsPasien($dataKunjungan);
    }

    protected function ihsDokter(array $dataKunjungan): string
    {
        return $this->sumberDataRj->ihsDokter($dataKunjungan);
    }

    protected function tanggal(string $teksTanggal, string $namaData): Carbon
    {
        return $this->sumberDataRj->tanggal($teksTanggal, $namaData);
    }
}
