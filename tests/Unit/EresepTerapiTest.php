<?php

namespace Tests\Unit;

use App\Support\EresepTerapi;
use PHPUnit\Framework\TestCase;

class EresepTerapiTest extends TestCase
{
    private function resep(string $qty = '12'): array
    {
        return [
            'eresep' => [['productName' => 'CLORILEX', 'qty' => 10, 'signaX' => 2, 'signaHari' => 1, 'catatanKhusus' => 'Sesudah Makan']],
            'eresepRacikan' => [
                ['jenisKeterangan' => 'Racikan', 'noRacikan' => 'R1', 'productName' => 'AMLODIPIN', 'dosis' => '2 mg', 'takar' => '', 'qty' => '', 'catatan' => '', 'catatanKhusus' => ''],
                ['jenisKeterangan' => 'Racikan', 'noRacikan' => 'R1', 'productName' => 'LODOMER', 'dosis' => '1', 'takar' => 'tab', 'qty' => $qty, 'catatan' => 'Kapsul', 'catatanKhusus' => '2 dd 1'],
            ],
        ];
    }

    private function baris(string ...$baris): string
    {
        return implode(PHP_EOL, $baris);
    }

    public function test_susunan_teks_resep(): void
    {
        $this->assertSame($this->baris(
            'R/ CLORILEX | No. 10 | S 2dd1 (Sesudah Makan)',
            'R1/ AMLODIPIN - 2 mg',
            'R1/ LODOMER - 1 tab',
            'Jml Racikan 12 | Kapsul | S 2 dd 1',
        ), EresepTerapi::teks($this->resep()));
        $this->assertStringEndsWith(PHP_EOL . 'Kapsul | S 2 dd 1', EresepTerapi::teks($this->resep('')));
        $this->assertSame('', EresepTerapi::teks([]));
    }

    public function test_ketikan_dokter_bertahan_dan_resep_diganti(): void
    {
        $lama = $this->baris('Istirahat cukup', EresepTerapi::teks($this->resep()), 'kontrol 1 minggu', '', 'Saran: S1 fisio');
        $baru = EresepTerapi::gabung($lama, $this->resep('20'));

        $this->assertSame($this->baris('Istirahat cukup', EresepTerapi::teks($this->resep('20')), 'kontrol 1 minggu', '', 'Saran: S1 fisio'), $baru);
        $this->assertSame($baru, EresepTerapi::gabung($baru, $this->resep('20')));
        $this->assertSame($baru, str_replace("\r\n", "\n", EresepTerapi::gabung(str_replace("\n", "\r\n", $baru), $this->resep('20'))));
    }

    public function test_tanpa_resep_lama_ketikan_di_bawah_resep(): void
    {
        $this->assertSame($this->baris(EresepTerapi::teks($this->resep()), 'kontrol 1 minggu', 'R/ tulis tangan 3x1'), EresepTerapi::gabung($this->baris('kontrol 1 minggu', 'R/ tulis tangan 3x1'), $this->resep()));
        $this->assertSame(EresepTerapi::teks($this->resep()), EresepTerapi::gabung(null, $this->resep()));
    }

    public function test_resep_dihapus_semua_menyisakan_ketikan_dokter(): void
    {
        $this->assertSame('kontrol 1 minggu', EresepTerapi::gabung($this->baris(EresepTerapi::teks($this->resep()), 'kontrol 1 minggu'), []));
    }

    public function test_bentuk_saja_ikut_terganti(): void
    {
        $resep = $this->resep('');
        $resep['eresepRacikan'][1]['catatanKhusus'] = '';
        $teks = EresepTerapi::teks($resep);
        $this->assertStringEndsWith(PHP_EOL . 'Kapsul', $teks);
        $this->assertSame(EresepTerapi::teks($this->resep()), EresepTerapi::gabung($teks, $this->resep()));
    }

    public function test_sidik_berubah_bila_resep_berubah(): void
    {
        $this->assertSame(EresepTerapi::sidik($this->resep()), EresepTerapi::sidik($this->resep()));
        $this->assertNotSame(EresepTerapi::sidik($this->resep()), EresepTerapi::sidik($this->resep('13')));
    }
}
