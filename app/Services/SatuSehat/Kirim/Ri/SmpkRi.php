<?php

namespace App\Services\SatuSehat\Kirim\Ri;

use App\Services\SatuSehat\Kirim\LangkahSmpk;

/** SMPK — RI (Surat Kematian RI). Logika di Kirim\LangkahSmpk. */
class SmpkRi extends LangkahSmpk
{
    public function __construct(private SumberDataRi $sumberDataRi)
    {
        parent::__construct($sumberDataRi);
    }

    protected function akhiranKeyJson(): string
    {
        return 'RI';
    }

    protected function ihsDokterKunjungan(array $dataKunjungan): string
    {
        return $this->sumberDataRi->ihsDokter($dataKunjungan);
    }

    protected function tempatMeninggalBawaan(): string
    {
        return 'Ruang Rawat Inap';
    }

    /**
     * Surat Kematian RI tidak menyimpan nomor & tanggal sendiri: keduanya milik Perencanaan (tindakLanjut
     * noSuratMeninggal / tglMeninggal — nomor yang sama dikirim ke BPJS). tglMeninggal hanya tanggal, jadi jam
     * diambil dari isian SMPK jamMeninggal (H:i). Tanpa jam → tanggalMeninggal kosong → langkah dilewati.
     */
    protected function suratKematian(array $dataKunjungan): array
    {
        $surat = (array) ($dataKunjungan['suratKematianRI'] ?? []);
        $tindakLanjut = (array) ($dataKunjungan['perencanaan']['tindakLanjut'] ?? []);
        $tanggalMeninggal = trim((string) ($tindakLanjut['tglMeninggal'] ?? ''));
        $jamMeninggal = trim((string) ($surat['jamMeninggal'] ?? ''));
        $surat['nomorSurat'] = trim((string) ($tindakLanjut['noSuratMeninggal'] ?? ''));
        $surat['tanggalMeninggal'] = $tanggalMeninggal !== '' && preg_match('/^\d{2}:\d{2}$/', $jamMeninggal) ? "{$tanggalMeninggal} {$jamMeninggal}:00" : '';

        return $surat;
    }

    protected function alasanTanggalMeninggalKosong(array $dataKunjungan): string
    {
        $surat = $this->suratKematian($dataKunjungan);
        if (empty($surat['isFinal']) || $surat['tanggalMeninggal'] !== '') {
            return '';
        }

        return trim((string) ($dataKunjungan['perencanaan']['tindakLanjut']['tglMeninggal'] ?? '')) === ''
            ? 'Tanggal Meninggal belum diisi di Perencanaan RI — lengkapi di sana.'
            : 'Jam Meninggal belum diisi di Surat Kematian RI (surat lama) — buka kunci, isi jam, lalu TTD ulang.';
    }
}
