<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Procedure Edukasi Pasien — jalur UGD
// │ Catatan     : logika di LangkahEdukasi; di sini hanya node dokumen & sumber data. Aturan disamakan dengan RJ (playbook RJ bab 21); resume medis IGD tidak punya slot Edukasi.
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\Kirim\LangkahEdukasi;
use Carbon\Carbon;

class EdukasiUgd extends LangkahEdukasi
{
    public function __construct(private SumberDataUgd $sumberDataUgd) {}

    protected function nodeDokumen(): string
    {
        return 'edukasiPasienTerintegrasiUGD';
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
