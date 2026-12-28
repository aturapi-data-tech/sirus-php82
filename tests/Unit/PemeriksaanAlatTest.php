<?php

namespace Tests\Unit;

use App\Support\Pacs\PemeriksaanAlat;
use Tests\TestCase;

/** Pemeriksaan dengan alat di EMR: nomor A1001, pilihan alat dari master, dan isi entri. */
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

    private function alat(int $alatId, string $alatName, string $modalitas, string $caraKirim = 'DICOM', ?string $poliId = null): object
    {
        return (object) ['alat_id' => $alatId, 'alat_name' => $alatName, 'modalitas' => $modalitas, 'cara_kirim' => $caraKirim, 'poli_id' => $poliId];
    }

    private function pemeriksaan(string $nama, ?string $loinc = null): object
    {
        return (object) ['pemeriksaan_id' => 7, 'pemeriksaan_name' => $nama, 'template_bacaan' => null, 'loinc_code' => $loinc, 'loinc_display' => $loinc ? 'NAMA LOINC' : null];
    }

    public function test_pilihan_adalah_nama_alat_dari_master(): void
    {
        $this->assertTrue(PemeriksaanAlat::pilihanUntuk('RI', null, collect())->isEmpty());

        // Dua alat berjenis sama tampil sendiri-sendiri; poli alat hanya menyaring pasien RJ.
        $alatList = collect([$this->alat(3, 'ECG VK', 'ECG', 'FTP'), $this->alat(5, 'ECG UGD', 'ECG', 'FTP'), $this->alat(8, 'USG POLI', 'US', 'DICOM', '6')]);
        $nama = fn (string $jalur, ?string $poliId) => PemeriksaanAlat::pilihanUntuk($jalur, $poliId, $alatList)->map(fn ($alat) => $alat->alat_name)->all();
        $semua = [3 => 'ECG VK', 5 => 'ECG UGD', 8 => 'USG POLI'];
        $this->assertSame($semua, $nama('RJ', '6'));
        $this->assertSame([3 => 'ECG VK', 5 => 'ECG UGD'], $nama('RJ', '16'));
        $this->assertSame($semua, $nama('UGD', '16'));
    }

    public function test_entri_menyalin_alat_dan_pemeriksaan(): void
    {
        $this->assertSame(['alatId' => 3, 'alatName' => 'ECG VK', 'pemeriksaanId' => 7, 'pemeriksaan' => 'EKG', 'modalitas' => 'ECG', 'caraKirim' => 'FTP', 'loinc' => null],
            PemeriksaanAlat::salinanMaster($this->alat(3, 'ECG VK', 'ECG', 'FTP'), $this->pemeriksaan('EKG')));
    }

    public function test_petunjuk_mengikuti_cara_kirim_alat(): void
    {
        $this->assertTrue(PemeriksaanAlat::lewatFtp(['caraKirim' => 'FTP'], collect()));
        $this->assertFalse(PemeriksaanAlat::lewatFtp(['caraKirim' => 'DICOM'], collect()));
        // Entri lama tanpa caraKirim: dilihat dari alat bermodalitas sama.
        $this->assertTrue(PemeriksaanAlat::lewatFtp(['jenis' => 'ekg'], collect([$this->alat(3, 'ECG VK', 'ECG', 'FTP')])));
        $this->assertFalse(PemeriksaanAlat::lewatFtp(['jenis' => 'ekg'], collect([$this->alat(3, 'ECG VK', 'ECG', 'FTP'), $this->alat(5, 'ECG 2', 'ECG')])));
        $this->assertFalse(PemeriksaanAlat::lewatFtp([], collect([$this->alat(3, 'ECG VK', 'ECG', 'FTP')])));
    }

    public function test_loinc_menentukan_pengiriman_satusehat(): void
    {
        // Tanpa pemeriksaanId = pemeriksaan sudah tidak ada di master, dipakai salinan di entri.
        $entri = fn (string $modalitas, ?string $loinc) => ['pemeriksaanId' => null] + PemeriksaanAlat::salinanMaster($this->alat(1, 'ALAT', $modalitas), $this->pemeriksaan('UJI', $loinc));
        $this->assertTrue(PemeriksaanAlat::dikirimKeSatuSehat($entri('US', '11525-3')));
        $this->assertSame('11525-3', PemeriksaanAlat::loinc($entri('US', '11525-3'))['code']);
        $this->assertFalse(PemeriksaanAlat::dikirimKeSatuSehat($entri('US', null)));
        $this->assertStringContainsString('LOINC', PemeriksaanAlat::alasanDitahan($entri('US', null)));
        // EKG ditahan walau LOINC-nya diisi.
        $this->assertFalse(PemeriksaanAlat::dikirimKeSatuSehat($entri('ECG', '11524-6')));
    }

    public function test_entri_lama_ekg_dan_pdf_alat_ftp_belum_ke_satusehat(): void
    {
        $this->assertFalse(PemeriksaanAlat::dikirimKeSatuSehat(['jenis' => 'ekg']));
        $this->assertTrue(PemeriksaanAlat::dikirimKeSatuSehat(['jenis' => 'usg-kandungan']));
        $this->assertFalse(PemeriksaanAlat::dikirimKeSatuSehat(['jenis' => 'usg-kandungan', 'gambar' => ['dariPdf' => true]]));
        // Jenis tak dikenal tidak boleh terlewat diam-diam di langkah kirim.
        $this->assertTrue(PemeriksaanAlat::dikirimKeSatuSehat(['jenis' => 'tidak-ada']));
    }
}
