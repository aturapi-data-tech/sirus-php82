<?php

namespace Tests\Feature;

use App\Support\Pacs\AlatPacs;
use App\Support\Pacs\BerkasAlat;
use App\Support\Pacs\OrthancClient;
use App\Support\Pacs\StudiService;
use App\Support\Pacs\WorklistAlat;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** PDF alat tanpa DICOM: folder FTP → DICOM di Orthanc; yang nomornya tidak sah menunggu petugas. */
class PacsBerkasAlatTest extends TestCase
{
    private const PDF = "%PDF-1.4\nisi\n%%EOF";

    private Filesystem $ftp;

    /** @var array<string, array> nomor => entri EMR */
    private array $entriList = [];

    /** @var list<array> tag DICOM yang dikirim ke Orthanc */
    private array $tagList = [];

    /** @var list<string> */
    private array $instanceDihapusList = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
        DB::purge('sqlite');
        Schema::create('rstxn_pacs_berkas', function (Blueprint $table) {
            $table->integer('berkas_id')->primary();
            $table->integer('alat_id');
            foreach (['nama_berkas', 'arsip_path', 'sidik', 'status'] as $kolom) {
                $table->string($kolom);
            }
            foreach (['nomor', 'instance_id', 'keterangan', 'user_name'] as $kolom) {
                $table->string($kolom)->nullable();
            }
            foreach (['rekam_date', 'created_at', 'updated_at'] as $kolom) {
                $table->dateTime($kolom)->nullable();
            }
        });
        Schema::create('rsmst_pacs_alats', function (Blueprint $table) {
            $table->integer('alat_id');
            $table->string('alat_name');
            $table->string('modalitas');
        });
        Schema::create('rsmst_pasiens', function (Blueprint $table) {
            foreach (['reg_no', 'reg_name', 'sex', 'birth_date'] as $kolom) {
                $table->string($kolom)->nullable();
            }
        });
        DB::table('rsmst_pacs_alats')->insert(['alat_id' => 1, 'alat_name' => 'EKG', 'modalitas' => 'ECG']);
        DB::table('rsmst_pasiens')->insert(['reg_no' => '000000', 'reg_name' => 'BELAKANG^DEPAN', 'sex' => 'P', 'birth_date' => '1990-02-03 00:00:00']);
        $this->ftp = Storage::fake('ftp-uji');
        $this->entriList = ['A1001' => ['nomor' => 'A1001', 'jenis' => 'ekg']];
    }

    private function berkasAlat(): BerkasAlat
    {
        $orthanc = $this->createMock(OrthancClient::class);
        $orthanc->method('simpanPdf')->willReturnCallback(function (array $tag) {
            $this->tagList[] = $tag;

            return 'instance-'.count($this->tagList);
        });
        $orthanc->method('hapusInstance')->willReturnCallback(function (string $instanceId) { $this->instanceDihapusList[] = $instanceId; });
        $this->app->instance(OrthancClient::class, $orthanc);
        $alatPacs = $this->createMock(AlatPacs::class);
        $alatPacs->method('ftpList')->willReturn(collect([(object) ['alat_id' => 1, 'alat_name' => 'EKG', 'folder_ftp' => 'ecg_vk', 'modalitas' => 'ECG']]));

        return new class($orthanc, $this->createMock(StudiService::class), $alatPacs, $this->ftp, $this->entriList) extends BerkasAlat
        {
            public function __construct(OrthancClient $orthanc, StudiService $studi, AlatPacs $alatPacs, private Filesystem $ftpUji, private array $entriList)
            {
                parent::__construct($orthanc, $studi, $alatPacs);
            }

            protected function ftp(): Filesystem
            {
                return $this->ftpUji;
            }

            protected function cariEntri(string $nomor, int $hariMundur): ?array
            {
                return isset($this->entriList[$nomor]) && empty($this->entriList[$nomor]['kunjunganLama']) ? $this->temuan($nomor) : null;
            }

            protected function entriDiKunjungan(string $nomor, string $jalur, string $noKunjungan): ?array
            {
                return $noKunjungan === '1' && isset($this->entriList[$nomor]) ? $this->temuan($nomor) : null;
            }

            private function temuan(string $nomor): array
            {
                return ['jalur' => 'RI', 'regNo' => '000000', 'entri' => $this->entriList[$nomor]];
            }
        };
    }

    public function test_nomor_dibaca_dari_nama_berkas(): void
    {
        $this->assertSame('A1001', BerkasAlat::nomorDariNama('A1001_20261228.pdf'));
        $this->assertSame('A1001', BerkasAlat::nomorDariNama('ecg-a1001-a1001.PDF'));
        $this->assertNull(BerkasAlat::nomorDariNama('DATA1001.pdf'));
        $this->assertNull(BerkasAlat::nomorDariNama('A1001 A1002.pdf'));
        $this->assertNull(BerkasAlat::nomorDariNama('BUDI 12345.pdf'));
    }

    public function test_pdf_bernomor_masuk_orthanc_dan_diarsipkan(): void
    {
        $this->ftp->put('ecg_vk/A1001_x.pdf', self::PDF);

        $this->assertSame(['cocok' => 1, 'belumCocok' => 0, 'tertunda' => 0], $this->berkasAlat()->jalankan());

        $tag = $this->tagList[0];
        $this->assertSame(['000000', 'BELAKANG DEPAN', 'F', '19900203', 'A1001', 'ECG', WorklistAlat::studyUid('A1001')],
            [$tag['PatientID'], $tag['PatientName'], $tag['PatientSex'], $tag['PatientBirthDate'], $tag['AccessionNumber'], $tag['Modality'], $tag['StudyInstanceUID']]);
        $this->assertSame([], $this->ftp->files('ecg_vk'));
        $berkas = DB::table('rstxn_pacs_berkas')->first();
        $this->assertSame(['C', 'A1001', 'instance-1'], [$berkas->status, $berkas->nomor, $berkas->instance_id]);
        $this->assertSame([$berkas->arsip_path], $this->ftp->allFiles('_arsip'));
        $this->assertSame('EKG', BerkasAlat::alatRekam('A1001'));
    }

    public function test_rekam_ulang_menggantikan_yang_lama_kecuali_sudah_ttd(): void
    {
        $this->ftp->put('ecg_vk/A1001.pdf', self::PDF);
        $this->berkasAlat()->jalankan();
        $this->ftp->put('ecg_vk/A1001.pdf', "%PDF-1.4\nulang\n%%EOF");
        $this->berkasAlat()->jalankan();
        $this->assertSame(['G', 'C'], DB::table('rstxn_pacs_berkas')->orderBy('berkas_id')->pluck('status')->all());
        $this->assertSame(['instance-1'], $this->instanceDihapusList);
        $this->assertSame($this->tagList[0]['StudyInstanceUID'], $this->tagList[1]['StudyInstanceUID']);

        $this->entriList['A1001']['bacaan'] = ['ttd' => ['nama' => 'dr']];
        $this->ftp->put('ecg_vk/A1001.pdf', "%PDF-1.4\nketiga\n%%EOF");
        $this->assertSame(1, $this->berkasAlat()->jalankan()['belumCocok']);
        $this->assertCount(2, $this->tagList);
        $this->assertStringContainsString('TTD-E', DB::table('rstxn_pacs_berkas')->where('status', 'B')->value('keterangan'));
    }

    public function test_pdf_yang_sama_tidak_disimpan_dua_kali(): void
    {
        $this->ftp->put('ecg_vk/A1001.pdf', self::PDF);
        $waktu = $this->ftp->lastModified('ecg_vk/A1001.pdf');
        $this->berkasAlat()->jalankan();
        // Pemindahan ke arsip dulu gagal: berkasnya muncul lagi di folder alat.
        $this->ftp->put('ecg_vk/A1001.pdf', self::PDF);
        touch($this->ftp->path('ecg_vk/A1001.pdf'), $waktu);
        $this->berkasAlat()->jalankan();
        $this->assertCount(1, $this->tagList);
        $this->assertSame([], $this->ftp->files('ecg_vk'));
    }

    public function test_pdf_yang_masih_dikirim_alat_ditunggu(): void
    {
        $this->ftp->put('ecg_vk/A1001.pdf', "%PDF-1.4\nsetengah");
        $this->assertSame(1, $this->berkasAlat()->jalankan()['tertunda']);
        $this->assertSame(['ecg_vk/A1001.pdf'], $this->ftp->files('ecg_vk'));

        touch($this->ftp->path('ecg_vk/A1001.pdf'), time() - 1200);
        $this->assertSame(1, $this->berkasAlat()->jalankan()['belumCocok']);
        $this->assertSame([], $this->tagList);
    }

    public function test_nomor_tak_sah_menunggu_petugas(): void
    {
        $this->entriList += ['A1002' => ['nomor' => 'A1002', 'modalitas' => 'US', 'pemeriksaan' => 'USG Kandungan'], 'A1003' => ['nomor' => 'A1003', 'jenis' => 'ekg', 'batal' => true]];
        foreach (['tanpa nomor', 'A9999', 'A1002', 'A1003'] as $urutan => $nama) {
            $this->ftp->put("ecg_vk/{$nama}.pdf", "%PDF-1.4\n{$urutan}\n%%EOF");
        }
        $berkasAlat = $this->berkasAlat();
        $this->assertSame(4, $berkasAlat->jalankan()['belumCocok']);
        $this->assertSame([], $this->tagList);

        $berkasId = (int) DB::table('rstxn_pacs_berkas')->where('nama_berkas', 'tanpa nomor.pdf')->value('berkas_id');
        $this->assertSame('BELAKANG^DEPAN', $berkasAlat->periksaNomor($berkasId, ' a1001 ')['regName']);
        $berkasAlat->cocokkan($berkasId, 'A1001', 'PETUGAS');
        $this->assertCount(1, $this->tagList);
        $this->assertSame(3, $berkasAlat->belumCocokList()->count());

        $this->expectException(\DomainException::class);
        $berkasAlat->periksaNomor((int) $berkasAlat->belumCocokList()->first()->berkas_id, 'A1002');
    }

    public function test_cek_gambar_mengambil_pdf_nomor_itu_saja(): void
    {
        config(['services.ftp_alat.aktif' => true]);
        $this->entriList += ['A1002' => ['nomor' => 'A1002', 'jenis' => 'ekg'], 'A1003' => ['nomor' => 'A1003', 'jenis' => 'ekg', 'batal' => true]];
        $this->assertNull($this->berkasAlat()->ambilNomor('A1001', 'RI', '1', 'DOKTER'));

        foreach (['A1001', 'A1002', 'A1003', 'tanpa nomor'] as $nama) {
            $this->ftp->put("ecg_vk/{$nama}.pdf", "%PDF-1.4\n{$nama}\n%%EOF");
        }
        $this->assertNull($this->berkasAlat()->ambilNomor('A1001', 'RI', '1', 'DOKTER'));
        $this->assertSame(['A1001'], array_column($this->tagList, 'AccessionNumber'));
        $this->assertSame(['ecg_vk/A1002.pdf', 'ecg_vk/A1003.pdf'], $this->ftp->files('ecg_vk'));
        $this->assertSame('tanpa nomor.pdf', DB::table('rstxn_pacs_berkas')->where('status', 'B')->value('nama_berkas'));

        $this->assertStringContainsString('sudah dibatalkan', $this->berkasAlat()->ambilNomor('A1003', 'RI', '1', 'DOKTER'));
        $this->ftp->put('ecg_vk/A1001.pdf', "%PDF-1.4\nsetengah");
        $this->assertStringContainsString('belum selesai', $this->berkasAlat()->ambilNomor('A1001', 'RI', '1', 'DOKTER'));
    }

    public function test_cek_gambar_di_kunjungan_lama_tanpa_batas_hari(): void
    {
        config(['services.ftp_alat.aktif' => true]);
        $this->entriList = ['A1002' => ['nomor' => 'A1002', 'jenis' => 'ekg', 'kunjunganLama' => true], 'A1004' => ['nomor' => 'A1004', 'jenis' => 'ekg', 'kunjunganLama' => true, 'batal' => true]];
        $this->ftp->put('ecg_vk/A1002.pdf', self::PDF);
        $this->ftp->put('ecg_vk/A1004.pdf', "%PDF-1.4\nbatal\n%%EOF");

        // Jadwal tetap menolak kunjungan lama; Cek Gambar dari kunjungannya sendiri mengambil PDF itu dari arsip.
        $this->assertSame(2, $this->berkasAlat()->jalankan()['belumCocok']);
        $this->assertStringContainsString('tidak ditemukan di kunjungan ini', $this->berkasAlat()->ambilNomor('A1004', 'RI', '2', 'DOKTER'));
        $this->assertStringContainsString('tidak ditemukan di kunjungan ini', $this->berkasAlat()->ambilNomor('A1002', 'RI', '2', 'DOKTER'));
        $this->assertNull($this->berkasAlat()->ambilNomor('A1002', 'RI', '1', 'DOKTER'));
        $this->assertSame(['A1002'], array_column($this->tagList, 'AccessionNumber'));
        $berkas = DB::table('rstxn_pacs_berkas')->where('nomor', 'A1002')->first();
        $this->assertSame(['C', 'DOKTER', null], [$berkas->status, $berkas->user_name, $berkas->keterangan]);

        // Klik lagi tidak menyimpan dua kali; PDF baru yang masih di folder alat juga langsung diterima.
        $this->assertNull($this->berkasAlat()->ambilNomor('A1002', 'RI', '1', 'DOKTER'));
        $this->assertCount(1, $this->tagList);
        $this->ftp->put('ecg_vk/A1002.pdf', "%PDF-1.4\nulang\n%%EOF");
        $this->assertNull($this->berkasAlat()->ambilNomor('A1002', 'RI', '1', 'DOKTER'));
        $this->assertCount(2, $this->tagList);
        $this->assertSame(['instance-1'], $this->instanceDihapusList);
    }

    public function test_cek_gambar_kunjungan_lama_tetap_menolak_nomor_batal(): void
    {
        config(['services.ftp_alat.aktif' => true]);
        $this->entriList = ['A1004' => ['nomor' => 'A1004', 'jenis' => 'ekg', 'kunjunganLama' => true, 'batal' => true]];
        $this->ftp->put('ecg_vk/A1004.pdf', self::PDF);
        $this->berkasAlat()->jalankan();
        $this->assertStringContainsString('sudah dibatalkan', $this->berkasAlat()->ambilNomor('A1004', 'RI', '1', 'DOKTER'));
        $this->assertSame([], $this->tagList);
    }

    public function test_cek_gambar_menyebut_sebab_gagal(): void
    {
        config(['services.ftp_alat.aktif' => false]);
        $this->assertStringContainsString('belum aktif', $this->berkasAlat()->ambilNomor('A1001', 'RI', '1', 'DOKTER'));

        config(['services.ftp_alat.aktif' => true]);
        $kunci = \Illuminate\Support\Facades\Cache::lock('pacs-berkas-alat', 600);
        $kunci->get();
        $this->assertStringContainsString('sedang diambil', $this->berkasAlat()->ambilNomor('A1001', 'RI', '1', 'DOKTER'));
        $kunci->release();

        $berkasAlat = $this->berkasAlat();
        $this->app->make(OrthancClient::class)->method('sistem')->willThrowException(new \Illuminate\Http\Client\ConnectionException('mati'));
        $this->ftp->put('ecg_vk/A1001.pdf', self::PDF);
        $this->assertStringContainsString('Orthanc', $berkasAlat->ambilNomor('A1001', 'RI', '1', 'DOKTER'));
        $this->assertSame(['ecg_vk/A1001.pdf'], $this->ftp->files('ecg_vk'));
    }
}
