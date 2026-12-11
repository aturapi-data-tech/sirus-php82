<?php

namespace Tests\Unit;

use App\Support\NomorPelayanan;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Uji pembuat nomor pelayanan tanpa Oracle: query ke tabel header dipalsukan. */
class NomorPelayananTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Cache::flush();
        Carbon::setTestNow(Carbon::create(2026, 12, 11, 14, 30, 5, config('app.timezone')));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function palsukanTabelKosong(): void
    {
        DB::shouldReceive('table')->with('rstxn_rihdrs')->andReturnSelf();
        DB::shouldReceive('where')->andReturnSelf();
        DB::shouldReceive('exists')->andReturn(false);
    }

    public function test_format_jam_empat_acak_dan_kode_layanan(): void
    {
        $this->palsukanTabelKosong();
        $this->assertMatchesRegularExpression('/^2026121114[2-9A-HJ-NP-Z]{4}RI$/', NomorPelayanan::buatNomorBaru(NomorPelayanan::LAYANAN_RI));
    }

    public function test_nomor_tidak_berulang_dalam_jam_yang_sama(): void
    {
        $this->palsukanTabelKosong();
        $nomorList = [];
        for ($urutan = 0; $urutan < 3000; $urutan++) {
            $nomorList[] = NomorPelayanan::buatNomorBaru(NomorPelayanan::LAYANAN_RI);
        }

        $this->assertCount(3000, array_unique($nomorList));
    }

    public function test_nomor_yang_sudah_tersimpan_dilewati(): void
    {
        DB::shouldReceive('table')->twice()->with('rstxn_rjhdrs')->andReturnSelf();
        DB::shouldReceive('where')->twice()->andReturnSelf();
        DB::shouldReceive('exists')->twice()->andReturn(true, false);

        $this->assertStringEndsWith('RJ', NomorPelayanan::buatNomorBaru(NomorPelayanan::LAYANAN_RJ));
    }

    public function test_nomor_form_hanya_dipakai_bila_format_benar_dan_belum_tersimpan(): void
    {
        DB::shouldReceive('table')->with('rstxn_rjhdrs')->andReturnSelf();
        DB::shouldReceive('where')->andReturnSelf();
        DB::shouldReceive('exists')->twice()->andReturn(false, true);

        $this->assertTrue(NomorPelayanan::nomorFormBolehDipakai(NomorPelayanan::LAYANAN_RJ, '2026121114K7QXRJ'));
        $this->assertFalse(NomorPelayanan::nomorFormBolehDipakai(NomorPelayanan::LAYANAN_RJ, '2026121114K7QXRJ'));

        foreach ([null, '', '20261211143000RSIM', '2026121114K7QXUGD', '2026121114K7Q0RJ', "2026121114K7QXRJ\n"] as $nomorSalah) {
            $this->assertFalse(NomorPelayanan::nomorFormBolehDipakai(NomorPelayanan::LAYANAN_RJ, $nomorSalah));
        }
    }

    public function test_kode_layanan_tidak_dikenal_ditolak(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        NomorPelayanan::buatNomorBaru('XX');
    }
}
