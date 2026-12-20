<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 6. Rencana → CarePlan Rencana Rawat Pasien — jalur UGD
// │ Catatan     : logika di LangkahRencanaRawat; di sini hanya kategori & sumber data. Playbook IGD v6.1 bab 10 — kategori Kemkes TK000068 Emergency care plan (WAJIB di IGD).
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\Kirim\LangkahRencanaRawat;
use Carbon\Carbon;

class RencanaRawatUgd extends LangkahRencanaRawat
{
    public function __construct(private SumberDataUgd $sumberDataUgd) {}

    protected function kategoriCarePlan(): array
    {
        return ['coding' => [['system' => 'http://terminology.kemkes.go.id', 'code' => 'TK000068', 'display' => 'Emergency care plan']]];
    }

    protected function ihsPasien(array $dataKunjungan): string
    {
        return $this->sumberDataUgd->ihsPasien($dataKunjungan);
    }

    protected function ihsDokter(array $dataKunjungan): string
    {
        return $this->sumberDataUgd->ihsDokter($dataKunjungan);
    }

    protected function tanggal(string $teksTanggal, string $namaData): Carbon
    {
        return $this->sumberDataUgd->tanggal($teksTanggal, $namaData);
    }
}
