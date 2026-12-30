<?php

namespace Tests\Unit;

use App\Services\SatuSehat\AntreanSatuSehat;
use App\Services\SatuSehat\BatalLayanan\LayananTerkirim;
use App\Services\SatuSehat\Kirim\DaftarLangkahKirim;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\Ri\EdukasiRi;
use App\Services\SatuSehat\Kirim\Ri\SumberDataRi;
use App\Services\SatuSehat\Kirim\Rj\EdukasiRj;
use App\Services\SatuSehat\Kirim\Rj\ResumeMedisRj;
use App\Services\SatuSehat\Kirim\Rj\SumberDataRj;
use App\Services\SatuSehat\Kirim\SumberDataKunjungan;
use App\Services\SatuSehat\Kirim\Ugd\EdukasiUgd;
use App\Support\Options\EdukasiTerintegrasiOptions;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Langkah Edukasi RJ: pemetaan tujuan → kode, satu Procedure per tujuan, PUT bukan dobel, pembatalan. HTTP palsu, sqlite :memory:. */
class EdukasiRjTest extends TestCase
{
    /** @var object{tersimpan: array} penyimpanan node satusehat palsu */
    private object $sumberData;

    /** @var EdukasiRj&object{kirimanList: list<array{0: string, 1: string, 2: array}>, galatPadaKirimanKe: int} */
    private object $langkah;

    private string $nodeDokumen = 'edukasiPasienTerintegrasiRJ';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName(), 'Tes ini hanya boleh memakai sqlite :memory:.');
        Schema::create('rsmst_pasiens', fn($table) => [$table->string('reg_no'), $table->string('patient_uuid')]);
        Schema::create('rsmst_doctors', fn($table) => [$table->string('dr_id'), $table->string('dr_uuid')]);
        Schema::create('users', fn($table) => [$table->string('myuser_code'), $table->string('myuser_ihs')->nullable()]);
        DB::table('rsmst_pasiens')->insert(['reg_no' => 'UJI1', 'patient_uuid' => 'P-UJI']);
        DB::table('rsmst_doctors')->insert(['dr_id' => 'D1', 'dr_uuid' => 'N-DOKTER']);
        DB::table('users')->insert([['myuser_code' => 'PRW', 'myuser_ihs' => 'N-PERAWAT'], ['myuser_code' => 'BARU', 'myuser_ihs' => null]]);

        $this->sumberData = new class implements SumberDataKunjungan {
            public array $tersimpan = [];

            public function jalur(): string { return 'RJ'; }

            public function baca(string $noKunjungan): array { return []; }

            public function simpanKeySatuSehat(string $noKunjungan, array $nilaiPerKey): void { $this->tersimpan = array_merge($this->tersimpan, $nilaiPerKey); }

            public function ihsPasien(array $dataKunjungan): string { return ''; }

            public function tanggal(string $teksTanggal, string $namaData): Carbon { return Carbon::now(); }
        };
        $this->sumberData->tersimpan = ['encounterId' => 'ENC'];

        $this->langkah = new class(app(SumberDataRj::class)) extends EdukasiRj {
            use PengirimEdukasiPalsu;
        };
    }

    private function entri(array $tujuanList, array $ubahanForm = [], bool $finalized = true, string $idEntri = 'e1'): array
    {
        return ['id' => $idEntri, 'finalized' => $finalized, 'form' => array_replace_recursive([
            'tglEdukasi' => '30/12/2026 09:15:00',
            'pemberiInformasi' => ['petugasCode' => 'PRW', 'petugasName' => 'Perawat Uji'],
            'bersediaMenerimaInformasi' => true,
            'tujuan' => ['opsi' => $tujuanList, 'lainnya' => ''],
            'materi' => ['topik' => 'Minum obat teratur'],
            'kebutuhan' => ['opsi' => ['obatEfek'], 'lainnya' => ''],
            'metodeMedia' => ['opsi' => ['lisan', 'lainnya'], 'lainnya' => 'Boneka peraga'],
        ], $ubahanForm)];
    }

    private function konteks(array $entriList, bool $kirimManual = true): KonteksKirim
    {
        return new KonteksKirim('1', ['regNo' => 'UJI1', 'drId' => 'D1', $this->nodeDokumen => $entriList, 'satusehat' => $this->sumberData->tersimpan],
            $this->sumberData, $this->langkah->keyMilik(), $kirimManual);
    }

    /** @return list<string> "metode endpoint" kiriman yang terjadi pada panggilan ini saja */
    private function kirim(array $entriList, bool $kirimManual = true): array
    {
        $this->langkah->kirimanList = [];
        $this->langkah->tandaiKirimManual($kirimManual);
        $this->langkah->kirim($this->konteks($entriList, $kirimManual));

        return array_map(fn(array $kiriman) => "{$kiriman[0]} {$kiriman[1]}", $this->langkah->kirimanList);
    }

    public function test_setiap_tujuan_satu_procedure_dengan_kode_yang_benar(): void
    {
        $kodePerTujuan = ['penyakit' => '84635008', 'obat' => '967006', 'nutrisi' => '61310001', 'aktivitas' => '311401005',
            'perawatanRumah' => '311401005', 'pencegahan' => '311401005', 'lainnya' => '311401005'];
        $this->assertSame(array_keys(EdukasiTerintegrasiOptions::tujuan()), array_keys($kodePerTujuan), 'Tujuan baru harus diputuskan kodenya.');

        $this->kirim([$this->entri(array_keys($kodePerTujuan), ['tujuan' => ['lainnya' => 'Senam kaki']])]);

        $payloadList = array_column($this->langkah->kirimanList, 2);
        $this->assertSame(array_values($kodePerTujuan), array_map(fn(array $payload) => $payload['code']['coding'][0]['code'], $payloadList));
        $this->assertSame(array_map(fn(string $tujuan) => "e1|{$tujuan}", array_keys($kodePerTujuan)), array_keys($this->sumberData->tersimpan['edukasiIds']));
        // Catatan membedakan Procedure berkode umum yang sama.
        $this->assertCount(7, array_unique(array_map(fn(array $payload) => $payload['note'][0]['text'], $payloadList)));
        $this->assertStringContainsString('Tujuan: Senam kaki', $payloadList[6]['note'][0]['text']);
    }

    public function test_bentuk_payload(): void
    {
        $this->kirim([$this->entri(['obat'])]);
        $payload = $this->langkah->kirimanList[0][2];

        $this->assertSame(['system' => 'http://snomed.info/sct', 'code' => '409073007', 'display' => 'Education'], $payload['category']['coding'][0]);
        $this->assertSame([
            ['system' => 'http://snomed.info/sct', 'code' => '967006', 'display' => 'Medication education'],
            ['system' => 'http://terminology.kemkes.go.id/CodeSystem/kptl', 'code' => '10913', 'display' => 'Edukasi Kesehatan Individu'],
        ], $payload['code']['coding']);
        $this->assertSame('completed', $payload['status']);
        $this->assertSame('Patient/P-UJI', $payload['subject']['reference']);
        $this->assertSame('Encounter/ENC', $payload['encounter']['reference']);
        $this->assertSame('Practitioner/N-PERAWAT', $payload['performer'][0]['actor']['reference']);
        $this->assertStringStartsWith('2026-12-30T09:15:00', $payload['performedDateTime']);
        $this->assertSame('Tujuan: Penggunaan obat yang aman. Materi: Minum obat teratur. Kebutuhan: Penggunaan obat & efek samping. '
            . 'Metode: Penjelasan lisan, Boneka peraga. Pemberi edukasi: Perawat Uji', $payload['note'][0]['text']);
    }

    public function test_petugas_tanpa_ihs_memakai_dokter_poli(): void
    {
        $this->kirim([$this->entri(['obat'], ['pemberiInformasi' => ['petugasCode' => 'BARU']])]);
        $this->assertSame('Practitioner/N-DOKTER', $this->langkah->kirimanList[0][2]['performer'][0]['actor']['reference']);
    }

    public function test_kirim_ulang_tidak_dobel_dan_perubahan_menjadi_put(): void
    {
        $this->assertSame(['post /Procedure', 'post /Procedure'], $this->kirim([$this->entri(['penyakit', 'obat'])]));
        $this->assertSame([], $this->kirim([$this->entri(['penyakit', 'obat'])]));
        // Urutan centang berubah bukan perubahan isi.
        $this->assertSame([], $this->kirim([$this->entri(['obat', 'penyakit'])]));

        $entriBerubah = $this->entri(['penyakit', 'obat'], ['materi' => ['topik' => 'Topik baru']]);
        $this->assertSame(2, $this->langkah->periksaPerubahan($this->konteks([$entriBerubah]))['jumlah']);
        // Antrean tidak mengoreksi (pola laborat), dan kartunya tetap kuning sampai Kirim manual.
        $this->assertSame([], $this->kirim([$entriBerubah], kirimManual: false));
        $hasilAntrean = $this->langkah->kirim($this->konteks([$entriBerubah], kirimManual: false));
        $this->assertTrue($hasilAntrean->sudahTerkirim);
        $this->assertStringContainsString('2 edukasi yang berubah menunggu Kirim manual', $hasilAntrean->pesan);
        $this->assertSame(2, $this->langkah->periksaPerubahan($this->konteks([$entriBerubah]))['jumlah']);
        $this->assertSame(['put /Procedure/PROC-1', 'put /Procedure/PROC-2'], $this->kirim([$entriBerubah]));
        $this->assertSame(['e1|penyakit' => 'PROC-1', 'e1|obat' => 'PROC-2'], $this->sumberData->tersimpan['edukasiIds']);

        // Tujuan ditambah belakangan sambil materi diubah: antrean hanya mem-POST yang baru.
        $this->assertSame(['post /Procedure'], $this->kirim([$this->entri(['penyakit', 'obat', 'nutrisi'], ['materi' => ['topik' => 'Topik ketiga']])], kirimManual: false));
    }

    public function test_terputus_di_tengah_dilanjutkan_tanpa_dobel(): void
    {
        $this->langkah->galatPadaKirimanKe = 2;
        try {
            $this->kirim([$this->entri(['penyakit', 'obat'])]);
            $this->fail('Galat jaringan harus diteruskan.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('jaringan putus', $exception->getMessage());
        }
        $this->assertSame(['e1|penyakit' => 'PROC-1'], $this->sumberData->tersimpan['edukasiIds']);
        $this->assertSame(['post /Procedure'], $this->kirim([$this->entri(['penyakit', 'obat'])]));
    }

    public function test_tujuan_dicabut_hanya_dibatalkan_kirim_manual(): void
    {
        $this->kirim([$this->entri(['penyakit', 'obat'])]);
        $entriDicabut = [$this->entri(['penyakit'])];

        $this->assertSame([], $this->kirim($entriDicabut, kirimManual: false));
        $this->assertArrayHasKey('e1|obat', $this->sumberData->tersimpan['edukasiIds']);
        $keadaanKartu = $this->langkah->keadaan($this->konteks($entriDicabut));
        $this->assertFalse($keadaanKartu->terkirim);
        $this->assertTrue($keadaanKartu->perluUpdate);
        $this->assertSame('Perlu dibatalkan', $keadaanKartu->teksBadge);
        $this->assertSame(1, $this->langkah->periksaPerubahan($this->konteks($entriDicabut))['jumlah']);

        $this->assertSame(['put /Procedure/PROC-2'], $this->kirim($entriDicabut));
        $this->assertSame('entered-in-error', $this->langkah->kirimanList[0][2]['status']);
        $this->assertArrayNotHasKey('meta', $this->langkah->kirimanList[0][2]);
        $this->assertSame(['e1|penyakit' => 'PROC-1'], $this->sumberData->tersimpan['edukasiIds']);
        $this->assertSame('PROC-2', $this->sumberData->tersimpan['edukasiDibatalkan']['e1|obat']['idProcedure']);
        $this->assertTrue($this->langkah->keadaan($this->konteks($entriDicabut))->terkirim);
        $this->assertFalse($this->langkah->keadaan($this->konteks($entriDicabut))->perluUpdate);
        $this->assertSame([], $this->kirim($entriDicabut));
        // Batal Layanan tidak menawarkan yang sudah dibatalkan.
        $this->assertSame(['Procedure/PROC-1'], array_keys(LayananTerkirim::daftar('RJ', $this->sumberData->tersimpan)));
    }

    public function test_tujuan_dipilih_lagi_memakai_id_lama(): void
    {
        $this->kirim([$this->entri(['penyakit', 'obat'])]);
        $this->kirim([$this->entri(['penyakit'])]);

        // PUT pemulihan gagal → catatan batal tetap, tidak dianggap terkirim.
        $this->langkah->galatPadaKirimanKe = 1;
        try {
            $this->kirim([$this->entri(['penyakit', 'obat'])]);
            $this->fail('Galat jaringan harus diteruskan.');
        } catch (\RuntimeException) {
        }
        $this->assertArrayNotHasKey('e1|obat', $this->sumberData->tersimpan['edukasiIds']);
        $this->assertArrayHasKey('e1|obat', $this->sumberData->tersimpan['edukasiDibatalkan']);
        $this->assertSame([], $this->kirim([$this->entri(['penyakit', 'obat'])], kirimManual: false));
        $this->assertArrayHasKey('e1|obat', $this->sumberData->tersimpan['edukasiDibatalkan']);

        $this->assertSame(['put /Procedure/PROC-2'], $this->kirim([$this->entri(['penyakit', 'obat'])]));
        $this->assertSame('completed', $this->langkah->kirimanList[0][2]['status']);
        $this->assertSame('PROC-2', $this->sumberData->tersimpan['edukasiIds']['e1|obat']);
        $this->assertSame([], $this->sumberData->tersimpan['edukasiDibatalkan']);
        $this->assertSame([], $this->kirim([$this->entri(['penyakit', 'obat'])]));
    }

    public function test_entri_dihapus_dan_penolakan_dibatalkan_draft_dibiarkan(): void
    {
        $this->kirim([$this->entri(['obat']), $this->entri(['nutrisi'], idEntri: 'e2')]);

        // e1 dibuka kuncinya: tidak dikirim, tidak dibatalkan.
        $this->assertSame([], $this->kirim([$this->entri(['penyakit'], finalized: false), $this->entri(['nutrisi'], idEntri: 'e2')]));
        // e1 kini menolak informasi, e2 dihapus.
        $this->assertSame(['put /Procedure/PROC-1', 'put /Procedure/PROC-2'], $this->kirim([$this->entri(['obat'], ['bersediaMenerimaInformasi' => false])]));
        $this->assertSame([], $this->sumberData->tersimpan['edukasiIds']);
    }

    public function test_draft_penolakan_dan_kosong_dilewati(): void
    {
        foreach ([[], [$this->entri(['obat'], finalized: false)], [$this->entri(['obat'], ['bersediaMenerimaInformasi' => false])]] as $entriList) {
            $hasil = $this->langkah->kirim($this->konteks($entriList));
            $this->assertTrue($hasil->dilewati);
        }
        $this->assertSame([], $this->langkah->kirimanList);
    }

    public function test_tanpa_tujuan_tetap_satu_procedure_umum_dan_tanggal_kosong_ditolak(): void
    {
        $this->assertSame(['post /Procedure'], $this->kirim([$this->entri([])]));
        $this->assertSame('311401005', $this->langkah->kirimanList[0][2]['code']['coding'][0]['code']);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('tanggal edukasi kosong');
        $this->kirim([$this->entri(['obat'], ['tglEdukasi' => ''], idEntri: 'e9'), $this->entri([], finalized: false)]);
    }

    public function test_resume_medis_dan_pemicu_membawa_edukasi(): void
    {
        $this->sumberData->tersimpan['edukasiIds'] = ['e1|obat' => 'PROC-1'];
        $pratinjauResume = collect(app(ResumeMedisRj::class)->pratinjau($this->konteks([])))->keyBy('label');
        $this->assertSame('Procedure/PROC-1', $pratinjauResume['edukasi']['ket']);
        $this->assertContains('edukasi', AntreanSatuSehat::PEMICU_RJ['ttd-dokter']);
    }

    public function test_ugd_memakai_aturan_yang_sama_dari_node_ugd(): void
    {
        $this->assertInstanceOf(EdukasiUgd::class, DaftarLangkahKirim::buat('UGD', 'edukasi'));
        $this->assertContains('edukasi', AntreanSatuSehat::PEMICU_UGD['ttd-dokter']);

        $entriUgd = $this->entri(['penyakit', 'obat']);
        $konteks = fn(string $nodeDokumen) => new KonteksKirim('1', [$nodeDokumen => [$entriUgd], 'satusehat' => []], $this->sumberData, []);
        $langkahUgd = app(EdukasiUgd::class);
        $this->assertSame(['SNOMED 84635008 Disease process or condition education', 'SNOMED 967006 Medication education'],
            array_column($langkahUgd->pratinjau($konteks('edukasiPasienTerintegrasiUGD')), 'nilai'));
        // Node RJ tidak ikut terbaca di UGD.
        $this->assertSame([], $langkahUgd->pratinjau($konteks('edukasiPasienTerintegrasiRJ')));
    }

    private function pakaiJalurRi(): void
    {
        $this->nodeDokumen = 'edukasiPasienTerintegrasi';
        $this->langkah = new class(app(SumberDataRi::class)) extends EdukasiRi {
            use PengirimEdukasiPalsu;
        };
    }

    public function test_ri_satu_per_tujuan_hanya_terkunci_dan_bisa_dibatalkan(): void
    {
        $this->pakaiJalurRi();
        $this->assertInstanceOf(EdukasiRi::class, DaftarLangkahKirim::buat('RI', 'edukasi'));
        $this->assertSame([], $this->kirim([$this->entri(['obat'], finalized: false)]));
        $this->assertSame(['post /Procedure', 'post /Procedure'], $this->kirim([$this->entri(['obat', 'nutrisi'])]));
        $this->assertSame('967006', $this->langkah->kirimanList[0][2]['code']['coding'][0]['code']);
        $this->assertSame(['put /Procedure/PROC-1', 'put /Procedure/PROC-2'], $this->kirim([]));
        $this->assertSame('entered-in-error', $this->langkah->kirimanList[0][2]['status']);
    }

    public function test_ri_kunci_lama_diperbarui_bukan_dibuat_ulang(): void
    {
        $this->pakaiJalurRi();
        $this->sumberData->tersimpan += ['edukasiIds' => ['e1' => 'LAMA-1'], 'edukasiSidikPerItem' => ['e1' => 'sidik-lama']];
        $entriList = [$this->entri(['obat', 'nutrisi'])];

        $this->assertFalse($this->langkah->keadaan($this->konteks($entriList))->terkirim);
        $this->assertSame(2, $this->langkah->periksaPerubahan($this->konteks($entriList))['jumlah']);
        $this->assertSame(['put /Procedure/LAMA-1', 'post /Procedure'], $this->kirim($entriList));
        $this->assertSame('967006', $this->langkah->kirimanList[0][2]['code']['coding'][0]['code']);
        $this->assertSame(['e1|obat' => 'LAMA-1', 'e1|nutrisi' => 'PROC-1'], $this->sumberData->tersimpan['edukasiIds']);
        $this->assertSame(['e1|obat', 'e1|nutrisi'], array_keys($this->sumberData->tersimpan['edukasiSidikPerItem']));
        $this->assertSame([], $this->kirim($entriList));
    }

    public function test_ri_kunci_lama_draft_dibiarkan_dan_terhapus_dibatalkan(): void
    {
        $this->pakaiJalurRi();
        $this->sumberData->tersimpan += ['edukasiIds' => ['e1' => 'LAMA-1', 'e2' => 'LAMA-2']];   // sebelum sidik ada
        $this->assertTrue(EdukasiRi::entriPernahTerkirim($this->sumberData->tersimpan, 'e2'));
        $this->assertTrue(EdukasiRi::entriPernahTerkirim(['edukasiIds' => ['e2|obat' => 'X']], 'e2'));
        $this->assertFalse(EdukasiRi::entriPernahTerkirim(['edukasiIds' => ['e22|obat' => 'X']], 'e2'));
        $entriDraft = $this->entri(['obat'], finalized: false);

        // e1 belum dikunci: dibiarkan. e2 dihapus: menunggu kirim manual, lalu dibatalkan.
        $this->assertSame([], $this->kirim([$entriDraft], kirimManual: false));
        $this->assertSame(['put /Procedure/LAMA-2'], $this->kirim([$entriDraft]));
        $this->assertSame('entered-in-error', $this->langkah->kirimanList[0][2]['status']);
        $this->assertSame(['e1|obat' => 'LAMA-1'], $this->sumberData->tersimpan['edukasiIds']);

        // Tanpa sidik = patokan: antrean tidak menyentuhnya, kiriman manual menyamakannya.
        $this->assertSame([], $this->kirim([$this->entri(['obat'])], kirimManual: false));
        $this->assertSame(['put /Procedure/LAMA-1'], $this->kirim([$this->entri(['obat'])]));
    }
}

/** Pengirim HTTP palsu: mencatat kiriman, tidak pernah menyentuh jaringan. */
trait PengirimEdukasiPalsu
{
    public array $kirimanList = [];
    public int $galatPadaKirimanKe = 0;
    private int $nomorId = 0;

    protected function makeRequest($method, $endpoint, $payloadRequest = [])
    {
        if ($this->modePeriksaPerubahan) {
            throw new \LogicException('Mode periksa tidak boleh memanggil HTTP.');
        }
        if ($method === 'get') {
            return ['resourceType' => 'Procedure', 'id' => basename($endpoint), 'status' => 'completed', 'meta' => ['versionId' => '1']];
        }
        // Sama dengan SatuSehatTrait: POST di dalam perbaruiLewat() menjadi PUT ke id lama.
        if ($method === 'post' && $this->idPerbaruiSatuSehat !== null) {
            [$method, $endpoint] = ['put', "/Procedure/{$this->idPerbaruiSatuSehat}"];
            $this->idPerbaruiSatuSehat = null;
        }
        if (count($this->kirimanList) + 1 === $this->galatPadaKirimanKe) {
            $this->galatPadaKirimanKe = 0;
            throw new \RuntimeException('jaringan putus');
        }
        $this->kirimanList[] = [$method, $endpoint, $payloadRequest];

        return ['id' => $method === 'post' ? 'PROC-' . ++$this->nomorId : basename($endpoint)] + $payloadRequest;
    }
}
