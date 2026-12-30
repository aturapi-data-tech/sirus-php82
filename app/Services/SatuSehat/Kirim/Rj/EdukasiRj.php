<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Procedure Edukasi Pasien — jalur RJ
// │ Catatan     : logika di LangkahEdukasi; di sini hanya node dokumen & sumber data. Playbook RJ bab 21.
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\Kirim\LangkahEdukasi;
use Carbon\Carbon;

class EdukasiRj extends LangkahEdukasi
{
    public function __construct(private SumberDataRj $sumberDataRj) {}

    protected function nodeDokumen(): string
    {
        return 'edukasiPasienTerintegrasiRJ';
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
