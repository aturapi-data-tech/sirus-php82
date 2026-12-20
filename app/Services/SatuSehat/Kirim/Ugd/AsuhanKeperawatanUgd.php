<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 6. Rencana → Goal (nursing) + CarePlan instruksi keperawatan — jalur UGD
// │ Catatan     : logika di LangkahAsuhanKeperawatan; di sini hanya kategori & sumber data. Playbook IGD v6.1 bab 9 & 11 — kategori Kemkes TK000068 Emergency care plan (WAJIB di IGD).
// │               Cadangan PPA = Perawat Penerima → dokter (SumberDataUgd).
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\Kirim\LangkahAsuhanKeperawatan;
use Carbon\Carbon;

class AsuhanKeperawatanUgd extends LangkahAsuhanKeperawatan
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

    protected function ihsPerawatPenerimaAtauDokter(array $dataKunjungan): string
    {
        return $this->sumberDataUgd->ihsPerawatPenerimaAtauDokter($dataKunjungan);
    }

    protected function tanggal(string $teksTanggal, string $namaData): Carbon
    {
        return $this->sumberDataUgd->tanggal($teksTanggal, $namaData);
    }
}
