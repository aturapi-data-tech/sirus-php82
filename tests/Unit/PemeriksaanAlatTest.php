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
        $this->assertSame(['usg-kandungan' => 'USG Kandungan'], PemeriksaanAlat::pilihanUntuk('RJ', '6'));
        $this->assertSame([], PemeriksaanAlat::pilihanUntuk('RJ', '16'));
        $this->assertSame([], PemeriksaanAlat::pilihanUntuk('RJ', null));
        $this->assertSame(['usg-kandungan' => 'USG Kandungan'], PemeriksaanAlat::pilihanUntuk('UGD', 'apa saja'));
        $this->assertSame(['usg-kandungan' => 'USG Kandungan'], PemeriksaanAlat::pilihanUntuk('RI'));
        $this->assertSame([], PemeriksaanAlat::pilihanUntuk('LAIN'));
    }

    public function test_setiap_jenis_lengkap(): void
    {
        foreach (PemeriksaanAlat::JENIS as $kunci => $jenis) {
            $this->assertNotEmpty($jenis['nama'], $kunci);
            $this->assertNotEmpty($jenis['jalur'], $kunci);
            $this->assertSame([], array_diff($jenis['jalur'], array_keys(PemeriksaanAlat::KUNJUNGAN)), $kunci);
            $this->assertIsArray($jenis['poli'], $kunci);
            $this->assertIsString($jenis['templat'], $kunci);
        }
    }
}
