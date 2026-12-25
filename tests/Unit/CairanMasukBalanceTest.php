<?php

namespace Tests\Unit;

use App\Http\Traits\Dokumen\MonitoringHarianTrait;
use App\Support\Options\CairanMasukOptions;
use Carbon\Carbon;
use Tests\TestCase;

/** Cairan masuk (volumeMasuk + jalurMasuk di Obat & Cairan) dan balance di lembar Monitoring Harian. */
class CairanMasukBalanceTest extends TestCase
{
    private function lembar(): object
    {
        return new class {
            use MonitoringHarianTrait;

            private function kodeUnit(): string { return 'RI'; }
            private function judulUnit(): string { return 'RAWAT INAP'; }
            private function nomorKunjungan(): ?string { return null; }
            private function dataKunjungan(): array { return []; }
            private function waktuMasuk(array $dataKunjungan): ?Carbon { return null; }
            private function waktuKeluar(array $dataKunjungan): ?Carbon { return null; }
            private function susunPerawatan(array $dataKunjungan, Carbon $selesai): array { return []; }

            public function panggil(string $method, mixed ...$argumen): mixed
            {
                return $this->{$method}(...$argumen);
            }
        };
    }

    public function test_entri_lama_tidak_dihitung_kecuali_darah(): void
    {
        $this->assertNull(CairanMasukOptions::jalurMasuk(['namaObatAtauJenisCairan' => 'RL', 'dosis' => '500 cc', 'rute' => 'IV']));
        $this->assertSame('-', CairanMasukOptions::ringkasan(['namaObatAtauJenisCairan' => 'PARACETAMOL']));

        $darahLama = ['jenisPemberian' => 'DARAH', 'volumeDarah' => '250'];
        $this->assertSame(250.0, CairanMasukOptions::volumeMasuk($darahLama));
        $this->assertSame('PARENTERAL', CairanMasukOptions::jalurMasuk($darahLama));
        $this->assertSame('250 cc · Parenteral', CairanMasukOptions::ringkasan($darahLama));
    }

    public function test_minum_dan_darah_bukan_obat(): void
    {
        $this->assertTrue(CairanMasukOptions::bukanObat(['jenisPemberian' => 'ORAL']));
        $this->assertTrue(CairanMasukOptions::bukanObat(['jenisPemberian' => 'DARAH']));
        $this->assertFalse(CairanMasukOptions::bukanObat([]));
        $this->assertSame('1.000 cc · NGT / Sonde', CairanMasukOptions::ringkasan(['jenisPemberian' => 'NGT', 'volumeMasuk' => '1000', 'jalurMasuk' => 'NGT']));
    }

    public function test_cc_masuk_per_jalur_jumlah_kumulatif_dan_balance(): void
    {
        $lembar = $this->lembar();
        $mulai = Carbon::create(2026, 12, 20, 7);
        $entri = $lembar->panggil('entriDalamHari', [
            ['waktuPemberian' => '20/12/2026 08:10:00', 'namaObatAtauJenisCairan' => 'RL', 'volumeMasuk' => '500', 'jalurMasuk' => 'PARENTERAL'],
            ['waktuPemberian' => '20/12/2026 08:40:00', 'namaObatAtauJenisCairan' => 'Ceftriaxone', 'volumeMasuk' => '100', 'jalurMasuk' => 'PARENTERAL'],
            ['waktuPemberian' => '20/12/2026 09:00:00', 'jenisPemberian' => 'ORAL', 'namaObatAtauJenisCairan' => 'Air putih', 'volumeMasuk' => '200', 'jalurMasuk' => 'ORAL'],
            ['waktuPemberian' => '20/12/2026 12:00:00', 'jenisPemberian' => 'NGT', 'namaObatAtauJenisCairan' => 'Susu', 'volumeMasuk' => '150', 'jalurMasuk' => 'NGT'],
            ['waktuPemberian' => '20/12/2026 13:00:00', 'namaObatAtauJenisCairan' => 'Paracetamol tab', 'volumeMasuk' => '', 'jalurMasuk' => ''],
            ['waktuPemberian' => '20/12/2026 14:00:00', 'jenisPemberian' => 'DARAH', 'namaObatAtauJenisCairan' => 'PRC', 'golonganDarah' => 'O', 'rhesus' => '+', 'volumeDarah' => '250'],
        ], 'waktuPemberian', $mulai, $mulai->copy()->addDay());

        $masuk = $lembar->panggil('susunCairanMasukCc', $entri);
        $this->assertSame([1 => 600.0, 2 => 200.0, 5 => 150.0, 7 => 250.0], $masuk['jumlah']);
        $this->assertSame([1 => 600.0, 2 => 800.0, 5 => 950.0, 7 => 1200.0], $masuk['kumulatif']);
        $this->assertSame([2 => 200.0], $masuk['oral']);
        $this->assertSame([5 => 150.0], $masuk['ngt']);
        $this->assertSame(['RL', 'CEFTRIAXONE', 'PRC GOL. O+'], array_keys($masuk['barisParenteral']));
        $this->assertSame(1200.0, $masuk['total']);

        $this->assertSame(['input' => 1200.0, 'output' => 900.0, 'exces' => 300.0, 'defisit' => null], $lembar->panggil('hitungBalance', 1200.0, 900.0));
        $this->assertSame(['input' => 500.0, 'output' => 900.0, 'exces' => null, 'defisit' => 400.0], $lembar->panggil('hitungBalance', 500.0, 900.0));
    }

    public function test_hari_tanpa_cc_masuk_balance_dikosongkan(): void
    {
        $lembar = $this->lembar();
        $this->assertNull($lembar->panggil('susunCairanMasukCc', [])['total']);
        $this->assertSame(['input' => null, 'output' => 1500.0, 'exces' => null, 'defisit' => null], $lembar->panggil('hitungBalance', null, 1500.0));
    }
}
