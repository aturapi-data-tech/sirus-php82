<?php

namespace Tests\Feature;

use App\Support\RujukanKelompokLayanan;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Nomor kelompok layanan BPJS bisa berganti; kelompok yang salah tidak boleh terisi diam-diam. */
class RujukanKelompokLayananTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Trait BPJS mencatat tiap panggilan ke tabel ini.
        $this->assertSame('sqlite', DB::getDriverName());
        Schema::create('web_log_status', function (Blueprint $table) {
            foreach (['code', 'date_ref', 'response', 'http_req', 'http_payload', 'requestTransferTime'] as $kolom) {
                $table->text($kolom)->nullable();
            }
        });
    }

    private function saranDariJawabanBpjs(array $kelompokList): array
    {
        config(['bpjs.sisrute.url' => 'https://sisrute.test', 'bpjs.sisrute.proxy_aktif' => false]);
        Http::fake(['*' => Http::response(['metaData' => ['code' => 200, 'message' => 'Ok'], 'response' => ['list' => $kelompokList]])]);

        return RujukanKelompokLayanan::saranKodeSatuSehat('N18.5');
    }

    public function test_nomor_dan_nama_cocok_disarankan(): void
    {
        $saran = $this->saranDariJawabanBpjs([['id' => 11, 'nama' => 'Saraf-Neurosain'], ['id' => 20, 'nama' => 'TRAUMA ']]);

        $this->assertSame(['kodeList' => ['TK000573', 'TK000582'], 'pesan' => ''], $saran);
    }

    public function test_nomor_berganti_tidak_diisi_dan_ada_pesan(): void
    {
        $saran = $this->saranDariJawabanBpjs([['id' => 18, 'nama' => 'Uronefro-Ginjal']]);

        $this->assertSame([], $saran['kodeList']);
        $this->assertStringContainsString('Nomor kelompok BPJS berubah (18 = Uronefro-Ginjal)', $saran['pesan']);
    }

    public function test_satu_kelompok_tidak_cocok_membatalkan_semua_saran(): void
    {
        $saran = $this->saranDariJawabanBpjs([['id' => 1, 'nama' => 'Jantung & Pembuluh darah'], ['id' => 25, 'nama' => 'Kelompok Baru']]);

        $this->assertSame([], $saran['kodeList']);
        $this->assertStringContainsString('25 = Kelompok Baru', $saran['pesan']);
    }
}
