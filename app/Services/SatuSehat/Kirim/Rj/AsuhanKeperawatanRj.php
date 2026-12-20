<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 6. Rencana → Goal (nursing) + CarePlan instruksi keperawatan — jalur RJ
// │ Catatan     : logika di LangkahAsuhanKeperawatan; di sini hanya kategori & sumber data. Playbook RJ v7.0 bab 7 & 9 — kategori SNOMED 736271009 Outpatient care plan.
// │               Cadangan PPA = Perawat Penerima → dokter (SumberDataRj).
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\Kirim\LangkahAsuhanKeperawatan;
use Carbon\Carbon;

class AsuhanKeperawatanRj extends LangkahAsuhanKeperawatan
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

    protected function ihsPerawatPenerimaAtauDokter(array $dataKunjungan): string
    {
        return $this->sumberDataRj->ihsPerawatAtauDokter($dataKunjungan);
    }

    protected function tanggal(string $teksTanggal, string $namaData): Carbon
    {
        return $this->sumberDataRj->tanggal($teksTanggal, $namaData);
    }
}
