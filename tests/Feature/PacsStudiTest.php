<?php

namespace Tests\Feature;

use App\Http\Middleware\CekAksesHalaman;
use App\Models\User;
use App\Support\Pacs\ImagingStudySatuSehat;
use App\Support\Pacs\StudiService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** PACS: sinkron Orthanc, kirim ke DICOM Router, dan viewer. Tabel dibuat di sqlite, kolom sesuai docs/ddl-pacs-studi.sql. */
class PacsStudiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::getDriverName());

        Schema::create('rstxn_pacs_studis', function (Blueprint $table) {
            $table->string('study_uid', 64)->primary();
            foreach (['orthanc_id', 'accession_no', 'reg_no', 'reg_name', 'sex', 'modalitas', 'studi_desc', 'imagingstudy_id'] as $kolom) {
                $table->string($kolom)->nullable();
            }
            foreach (['birth_date', 'studi_date', 'router_date', 'satusehat_date', 'created_at', 'updated_at'] as $kolom) {
                $table->dateTime($kolom)->nullable();
            }
            $table->integer('jml_series')->default(0);
            $table->integer('jml_gambar')->default(0);
            $table->string('router_status', 1)->default('B');
        });
        Schema::create('rstxn_pacs_kirims', function (Blueprint $table) {
            $table->string('study_uid', 64);
            $table->string('user_name')->nullable();
            $table->string('sukses_status', 1);
            $table->string('keterangan')->nullable();
            $table->integer('durasi_ms')->nullable();
            $table->dateTime('created_at');
        });
    }

    private function studi(array $tag = [], int $gambar = 2): array
    {
        return [
            'ID' => 'orthanc-1',
            'Series' => ['s1'],
            'MainDicomTags' => $tag + ['StudyInstanceUID' => '1.2.3', 'AccessionNumber' => 'R-261221-00015', 'StudyDate' => '20261221', 'StudyTime' => '093015.123', 'StudyDescription' => 'THORAX PA'],
            'PatientMainDicomTags' => ['PatientID' => '000000', 'PatientName' => 'BELAKANG^DEPAN', 'PatientBirthDate' => '19900230', 'PatientSex' => 'F'],
            'RequestedTags' => ['ModalitiesInStudy' => 'DX\\SR', 'NumberOfStudyRelatedInstances' => (string) $gambar],
        ];
    }

    public function test_sinkron_aman_diulang(): void
    {
        Http::fake(['*/studies*' => Http::response([$this->studi()])]);
        $service = app(StudiService::class);

        $this->assertSame(['baru' => 1, 'diperbarui' => 0], $service->sinkron());
        $this->assertSame(['baru' => 0, 'diperbarui' => 1], $service->sinkron());

        $row = DB::table('rstxn_pacs_studis')->sole();
        $this->assertSame('BELAKANG DEPAN', $row->reg_name);
        $this->assertSame('DX, SR', $row->modalitas);
        $this->assertStringStartsWith('2026-12-21 09:30:15', $row->studi_date);
        $this->assertNull($row->birth_date); // 30 Februari dari alat → null
    }

    public function test_kirim_router_dan_gambar_susulan(): void
    {
        $gambar = 2;
        Http::fake([
            '*/studies*' => function () use (&$gambar) {
                return Http::response([$this->studi(gambar: $gambar)]);
            },
            '*/modalities/*/store' => Http::sequence()->push(['FailedInstancesCount' => 0])->push(['Details' => 'router mati'], 500),
        ]);
        $service = app(StudiService::class);
        $service->sinkron();

        $this->assertTrue($service->kirimKeRouter('1.2.3', 'uji')['berhasil']);
        $this->assertSame('T', DB::table('rstxn_pacs_studis')->value('router_status'));

        $gambar = 3;
        $service->sinkron();
        $this->assertSame('B', DB::table('rstxn_pacs_studis')->value('router_status'));

        $this->assertSame(['berhasil' => false, 'pesan' => 'Gagal mengirim ke DICOM Router: router mati'], $service->kirimKeRouter('1.2.3', 'uji'));
        $this->assertSame('G', DB::table('rstxn_pacs_studis')->value('router_status'));
        $this->assertSame(2, DB::table('rstxn_pacs_kirims')->where('user_name', 'uji')->count());
    }

    public function test_studi_terkirim_tidak_dikirim_dobel_kecuali_disengaja(): void
    {
        Http::fake([
            '*/studies*' => Http::response([$this->studi()]),
            '*/modalities/*' => Http::response(['FailedInstancesCount' => 0]),
        ]);
        $service = app(StudiService::class);
        $service->sinkron();

        $this->assertTrue($service->kirimKeRouter('1.2.3', 'uji')['berhasil']);
        $this->assertFalse($service->kirimKeRouter('1.2.3', 'uji')['berhasil']);
        $this->assertSame(1, DB::table('rstxn_pacs_kirims')->count());

        $this->assertTrue($service->kirimKeRouter('1.2.3', 'uji', ulang: true)['berhasil']);
        $this->assertSame(2, DB::table('rstxn_pacs_kirims')->count());
    }

    public function test_masuk_satusehat_hanya_bila_kiriman_terakhir_dan_berkasnya_sampai(): void
    {
        Http::fake(['*/studies*' => Http::response([$this->studi()]), '*/modalities/*' => Http::response(['FailedInstancesCount' => 0])]);
        $jawaban = null;
        $this->mock(ImagingStudySatuSehat::class)->shouldReceive('cari')->andReturnUsing(function () use (&$jawaban) {
            return $jawaban instanceof \Throwable ? throw $jawaban : $jawaban;
        });
        $service = app(StudiService::class);
        $service->sinkron();
        $label = fn () => StudiService::status(DB::table('rstxn_pacs_studis')->sole())['label'];

        $this->assertFalse($service->cekSatuSehat('1.2.3')['masuk']);
        $service->kirimKeRouter('1.2.3', 'uji');
        $this->assertSame('Menunggu SATUSEHAT', $label());

        $lengkap = ['id' => 'is-1', 'diubah' => now(), 'jumlah' => 2, 'berkas' => 2];
        foreach ([null, ['diubah' => now()->subHour()] + $lengkap, ['berkas' => 1] + $lengkap] as $jawaban) {
            $this->assertFalse($service->cekSatuSehat('1.2.3')['masuk']);
        }
        $jawaban = new \RuntimeException('putus');
        $this->assertTrue($service->cekSatuSehat('1.2.3')['galat']);
        $this->travel(31)->minutes();
        $this->assertSame('Belum masuk SATUSEHAT', $label());
        $this->travelBack();

        $jawaban = $lengkap;
        $this->artisan('pacs:cek-satusehat')->assertSuccessful();
        $this->assertSame('Masuk SATUSEHAT', $label());
        $this->assertSame('is-1', DB::table('rstxn_pacs_studis')->value('imagingstudy_id'));

        // Kirim ulang harus dipastikan lagi dari awal.
        $service->kirimKeRouter('1.2.3', 'uji', ulang: true);
        $this->assertSame('Menunggu SATUSEHAT', $label());
        $this->assertNull(DB::table('rstxn_pacs_studis')->value('imagingstudy_id'));
    }

    public function test_tanpa_accession_number_tidak_dikirim(): void
    {
        Http::fake(['*/studies*' => Http::response([$this->studi(['AccessionNumber' => ''])])]);
        $service = app(StudiService::class);
        $service->sinkron();

        $this->assertFalse($service->kirimKeRouter('1.2.3', null)['berhasil']);
        Http::assertNotSent(fn($request) => str_contains($request->url(), '/modalities/'));
    }

    public function test_viewer_butuh_login(): void
    {
        Http::fake();
        $this->get('/ohif/viewer?StudyInstanceUIDs=1.2.3')->assertRedirect('/login');
        $this->get('/dicom-web/studies/1.2.3/metadata')->assertRedirect('/login');
        Http::assertNothingSent();
    }

    public function test_viewer_meneruskan_dengan_login_orthanc_di_server(): void
    {
        // Dibuat acak saat uji berjalan, supaya tidak ada kata sandi tertulis di kode.
        [$user, $password] = [Str::random(12), Str::random(24)];
        config(['services.orthanc.user' => $user, 'services.orthanc.password' => $password]);
        Http::fake(['*' => Http::response('ISI', 200, ['Content-Type' => 'application/dicom+json', 'WWW-Authenticate' => 'Basic'])]);
        $this->withoutMiddleware(CekAksesHalaman::class)->actingAs(new User());

        $respons = $this->get('/dicom-web/studies/1.2.3/metadata?a=1&b=2');
        $respons->assertOk()->assertHeader('Content-Type', 'application/dicom+json')->assertHeaderMissing('WWW-Authenticate');
        $this->assertSame('ISI', $respons->streamedContent());
        Http::assertSent(fn($request) => str_ends_with($request->url(), '/dicom-web/studies/1.2.3/metadata?a=1&b=2') && $request->hasHeader('Authorization', 'Basic ' . base64_encode("{$user}:{$password}")));
    }

    public function test_alamat_ohif_hanya_untuk_berkas_viewer_tanpa_password_orthanc(): void
    {
        config(['services.orthanc.url' => 'http://orthanc.uji:8042', 'services.orthanc.user' => 'pengguna', 'services.orthanc.password' => Str::random(24)]);
        Http::fake(['*' => Http::response('ISI', 200, ['Content-Type' => 'text/html'])]);
        $this->withoutMiddleware(CekAksesHalaman::class)->actingAs(new User());

        // Kosong atau sama dengan URL Orthanc = OHIF bawaan, dengan login Orthanc.
        foreach ([null, '', 'http://orthanc.uji:8042/'] as $ohifUrl) {
            config(['services.orthanc.ohif_url' => $ohifUrl]);
            $this->get('/ohif/viewer?StudyInstanceUIDs=1.2.3')->assertOk();
        }
        Http::assertSentCount(3);
        Http::assertNotSent(fn($request) => $request->url() !== 'http://orthanc.uji:8042/ohif/viewer?StudyInstanceUIDs=1.2.3' || !$request->hasHeader('Authorization'));

        config(['services.orthanc.ohif_url' => 'http://ohif.uji:8050/']);
        $this->get('/ohif/viewer?StudyInstanceUIDs=9')->assertOk();
        $this->get('/ohif/app-config.js')->assertHeader('Cache-Control', 'no-store, private');
        $this->get('/dicom-web/studies/9/metadata')->assertOk();
        Http::assertSent(fn($request) => $request->url() === 'http://ohif.uji:8050/ohif/viewer?StudyInstanceUIDs=9' && !$request->hasHeader('Authorization'));
        Http::assertSent(fn($request) => $request->url() === 'http://orthanc.uji:8042/dicom-web/studies/9/metadata' && $request->hasHeader('Authorization'));
    }

    public function test_tes_koneksi_menolak_ohif_yang_bukan_di_alamat_ohif(): void
    {
        config(['services.orthanc.ohif_url' => 'http://ohif.uji:8050']);
        $halaman = ['<script src="/ohif/app-config.js">' => true, '<script src="./app-config.js">' => true, '<script src="/app-config.js">' => false, 'halaman lain' => false];
        Http::fakeSequence()->push(array_keys($halaman)[0])->push(array_keys($halaman)[1])->push(array_keys($halaman)[2])->push(array_keys($halaman)[3])->push('', 502);
        foreach ([...array_values($halaman), false] as $menjawab) {
            $this->assertSame($menjawab, app(\App\Support\Pacs\OrthancClient::class)->viewerMenjawab());
        }
    }

    public function test_viewer_hanya_baca_dan_terbatas(): void
    {
        Http::fake();
        $this->withoutMiddleware(CekAksesHalaman::class)->actingAs(new User());

        $this->post('/dicom-web/studies')->assertStatus(405);
        $this->delete('/dicom-web/studies/1.2.3')->assertStatus(405);
        foreach (['/dicom-web/servers', '/dicom-web/studies/%2e%2e/%2e%2e/system', '/ohif/..%2f..%2fsystem', '/ohif/%252e%252e/system'] as $url) {
            $this->get($url)->assertNotFound();
        }
        Http::assertNothingSent();
    }
}
