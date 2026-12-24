<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 4. Penunjang → Pemeriksaan dengan Alat (USG dll., nomor A1001) — jalur RJ
// │ Catatan     : logika di LangkahPemeriksaanAlat; di sini hanya sumber data jalur.
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\Kirim\LangkahPemeriksaanAlat;
use Carbon\Carbon;

class PemeriksaanAlatRj extends LangkahPemeriksaanAlat
{
    public function __construct(private SumberDataRj $sumberDataRj) {}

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
