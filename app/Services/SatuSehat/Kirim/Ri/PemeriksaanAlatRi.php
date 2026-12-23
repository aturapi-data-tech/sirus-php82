<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 4. Penunjang → Pemeriksaan dengan Alat (USG dll., nomor A1001) — jalur RI
// │ Catatan     : logika di LangkahPemeriksaanAlat; di sini hanya sumber data jalur.
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\Kirim\LangkahPemeriksaanAlat;
use Carbon\Carbon;

class PemeriksaanAlatRi extends LangkahPemeriksaanAlat
{
    public function __construct(private SumberDataRi $sumberDataRi) {}

    protected function ihsPasien(array $dataKunjungan): string
    {
        return $this->sumberDataRi->ihsPasien($dataKunjungan);
    }

    protected function ihsDokter(array $dataKunjungan): string
    {
        return $this->sumberDataRi->ihsDokter($dataKunjungan);
    }

    protected function tanggal(string $teksTanggal, string $namaData): Carbon
    {
        return $this->sumberDataRi->tanggal($teksTanggal, $namaData);
    }
}
