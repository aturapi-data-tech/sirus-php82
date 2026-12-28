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

    private function alat(string $modalitas, string $caraKirim = 'DICOM', ?string $poliId = null): object
    {
        return (object) ['modalitas' => $modalitas, 'cara_kirim' => $caraKirim, 'poli_id' => $poliId];
    }

    public function test_pilihan_mengikuti_alat_di_master(): void
    {
        $this->assertSame([], PemeriksaanAlat::pilihanUntuk('RI', null, collect()));
        $this->assertSame(['ekg' => 'EKG'], PemeriksaanAlat::pilihanUntuk('RI', null, collect([$this->alat('ECG', 'FTP'), $this->alat('DX')])));

        // Poli alat hanya menyaring pasien RJ.
        $alatList = collect([$this->alat('ECG', 'FTP'), $this->alat('US', 'DICOM', '6')]);
        $semua = ['usg-kandungan' => 'USG Kandungan', 'ekg' => 'EKG'];
        $this->assertSame($semua, PemeriksaanAlat::pilihanUntuk('RJ', '6', $alatList));
        $this->assertSame(['ekg' => 'EKG'], PemeriksaanAlat::pilihanUntuk('RJ', '16', $alatList));
        $this->assertSame($semua, PemeriksaanAlat::pilihanUntuk('UGD', '16', $alatList));
        $this->assertSame([], PemeriksaanAlat::pilihanUntuk('LAIN', null, $alatList));
    }

    public function test_petunjuk_ftp_hanya_bila_semua_alatnya_ftp(): void
    {
        $this->assertTrue(PemeriksaanAlat::lewatFtp('ekg', 'RI', null, collect([$this->alat('ECG', 'FTP')])));
        $this->assertFalse(PemeriksaanAlat::lewatFtp('ekg', 'RI', null, collect([$this->alat('ECG', 'FTP'), $this->alat('ECG')])));
        $this->assertFalse(PemeriksaanAlat::lewatFtp('ekg', 'RI', null, collect()));
        $this->assertFalse(PemeriksaanAlat::lewatFtp(null, 'RI', null, collect([$this->alat('ECG', 'FTP')])));
    }

    public function test_setiap_jenis_lengkap(): void
    {
        foreach (PemeriksaanAlat::JENIS as $kunci => $jenis) {
            $this->assertNotEmpty($jenis['nama'], $kunci);
            $this->assertNotEmpty($jenis['jalur'], $kunci);
            $this->assertSame([], array_diff($jenis['jalur'], array_keys(PemeriksaanAlat::KUNJUNGAN)), $kunci);
            $this->assertNotEmpty($jenis['modalitas'], $kunci);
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
