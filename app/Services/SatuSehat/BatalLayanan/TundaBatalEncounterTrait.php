<?php

namespace App\Services\SatuSehat\BatalLayanan;

use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\StatusKirimSatuSehat;

/** Langkah Encounter RJ/UGD/RI sesudah Task 99: Encounter dibatalkan terakhir, setelah semua layanannya beres. */
trait TundaBatalEncounterTrait
{
    /**
     * null = tidak ada layanan tersisa, Encounter boleh dibatalkan. Selain itu kunjungan dicatat ke daftar kerja
     * menu Batal Layanan SATUSEHAT (baris langkah `batal-layanan` di RSTXN_SATUSEHAT_KIRIMS).
     */
    protected function tundaBatalEncounterBilaLayananBelumBeres(KonteksKirim $konteks): ?HasilKirim
    {
        $jalur = $konteks->sumberData->jalur();
        $jumlahLayananBelumBeres = count(LayananTerkirim::layananBelumBeres($jalur, (array) ($konteks->dataKunjungan['satusehat'] ?? [])));
        if ($jumlahLayananBelumBeres === 0) {
            return null;
        }
        StatusKirimSatuSehat::catat($jalur, $konteks->noKunjungan, LangkahBatalLayanan::NAMA,
            HasilKirim::dilewati("{$jumlahLayananBelumBeres} layanan menunggu dipilih petugas di menu Batal Layanan SATUSEHAT."));

        return HasilKirim::dilewati("Encounter belum dibatalkan — {$jumlahLayananBelumBeres} layanan terkirim perlu diselesaikan dulu di menu Batal Layanan SATUSEHAT.");
    }
}
