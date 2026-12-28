<?php

namespace Tests\Unit;

use App\Support\Pacs\PemeriksaanAlat;
use Tests\TestCase;

/** Pemeriksaan dengan alat di EMR: nomor A1001, pilihan per poli, dan bentuk entri. */
class PemeriksaanAlatTest extends TestCase
{
    public function test_nomor_alat_dikenali(): void
    {
        foreach (['A1001', 'A99999'] as $nomor) {
            $this->assertTrue(PemeriksaanAlat::nomorAlat($nomor), $nomor);
        }
        foreach (['A1', 'a1001', 'R-261222-00001', 'A10x1', '', null] as $nomor) {
            $this->assertFalse(PemeriksaanAlat::nomorAlat($nomor), (string) $nomor);
        }
    }

    public function test_pilihan_rj_mengikuti_poli_ugd_ri_semua(): void
    {
        $semua = ['usg-kandungan' => 'USG Kandungan', 'ekg' => 'EKG'];
        $this->assertSame($semua, PemeriksaanAlat::pilihanUntuk('RJ', '6'));
        // EKG tanpa daftar poli = semua poli.
        $this->assertSame(['ekg' => 'EKG'], PemeriksaanAlat::pilihanUntuk('RJ', '16'));
        $this->assertSame(['ekg' => 'EKG'], PemeriksaanAlat::pilihanUntuk('RJ', null));
        $this->assertSame($semua, PemeriksaanAlat::pilihanUntuk('UGD', 'apa saja'));
        $this->assertSame($semua, PemeriksaanAlat::pilihanUntuk('RI'));
        $this->assertSame([], PemeriksaanAlat::pilihanUntuk('LAIN'));
    }

    public function test_setiap_jenis_lengkap(): void
    {
        foreach (PemeriksaanAlat::JENIS as $kunci => $jenis) {
            $this->assertNotEmpty($jenis['nama'], $kunci);
            $this->assertNotEmpty($jenis['jalur'], $kunci);
            $this->assertSame([], array_diff($jenis['jalur'], array_keys(PemeriksaanAlat::KUNJUNGAN)), $kunci);
            $this->assertTrue($jenis['poli'] === null || is_array($jenis['poli']), $kunci);
            $this->assertIsBool($jenis['satuSehat'], $kunci);
            $this->assertIsString($jenis['templat'], $kunci);
        }
    }

    public function test_ekg_dan_pdf_alat_ftp_belum_ke_satusehat(): void
    {
        $this->assertFalse(PemeriksaanAlat::dikirimKeSatuSehat(['jenis' => 'ekg']));
        $this->assertTrue(PemeriksaanAlat::dikirimKeSatuSehat(['jenis' => 'usg-kandungan']));
        $this->assertFalse(PemeriksaanAlat::dikirimKeSatuSehat(['jenis' => 'usg-kandungan', 'gambar' => ['dariPdf' => true]]));
        // Jenis tak dikenal tidak boleh terlewat diam-diam di langkah kirim.
        $this->assertTrue(PemeriksaanAlat::dikirimKeSatuSehat(['jenis' => 'tidak-ada']));
    }
}
