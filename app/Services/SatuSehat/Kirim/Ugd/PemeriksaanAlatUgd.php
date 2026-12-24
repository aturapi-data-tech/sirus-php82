<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 4. Penunjang → Pemeriksaan dengan Alat (USG dll., nomor A1001) — jalur UGD
// │ Catatan     : logika di LangkahPemeriksaanAlat; di sini hanya sumber data jalur.
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\Kirim\LangkahPemeriksaanAlat;
use Carbon\Carbon;

class PemeriksaanAlatUgd extends LangkahPemeriksaanAlat
{
    public function __construct(private SumberDataUgd $sumberDataUgd) {}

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
