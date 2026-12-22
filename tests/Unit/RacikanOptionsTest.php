<?php

namespace Tests\Unit;

use App\Support\Options\RacikanOptions;
use App\Support\RacikanEresep;
use Tests\TestCase;

class RacikanOptionsTest extends TestCase
{
    public function test_ketikan_dosis_diurai_menjadi_nilai_dan_satuan(): void
    {
        foreach ([
            '5' => ['5', ''], '5 mg' => ['5', 'mg'], '0.5MG' => ['0.5', 'mg'], '1/2 tab' => ['1/2', 'tablet'],
            '1 / 3tab' => ['1/3', 'tablet'], '2 kaps' => ['2', 'kapsul'], '3 tablet dibagi rata' => ['3', 'tablet'],
            'sesuai bb' => ['sesuai bb', ''], '1/9tan' => ['1/9tan', ''], '' => ['', ''],
        ] as $ketikan => [$nilai, $satuan]) {
            $hasilUrai = RacikanOptions::uraiDosis((string) $ketikan);
            $this->assertSame([$nilai, $satuan], [$hasilUrai['nilai'], $hasilUrai['satuan']], (string) $ketikan);
        }
    }

    public function test_validasi_dosis_satuan_dan_bentuk(): void
    {
        $gagal = function (array $isian, ?string $bentukLama = null): array {
            $isian = RacikanOptions::rapikanIsian($isian + ['qty' => '', 'catatan' => '', 'catatanKhusus' => '']);

            return array_keys(validator($isian, RacikanOptions::aturanBahan() + RacikanOptions::aturanRacikan('', $bentukLama), RacikanOptions::pesan())->errors()->toArray());
        };

        $this->assertSame([], $gagal(['dosis' => '5', 'takar' => 'mg']));
        $this->assertSame([], $gagal(['dosis' => '0,5 mg', 'takar' => '']));
        $this->assertSame([], $gagal(['dosis' => '1/2', 'takar' => 'tablet', 'qty' => '10', 'catatan' => 'Puyer']));
        $this->assertSame(['takar'], $gagal(['dosis' => '5', 'takar' => '']));
        $this->assertSame(['dosis'], $gagal(['dosis' => '5 mg', 'takar' => 'tablet']));
        foreach (['0', '1/0', '0/2', 'abc'] as $nilaiSalah) {
            $this->assertSame(['dosis'], $gagal(['dosis' => $nilaiSalah, 'takar' => 'mg']), $nilaiSalah);
        }
        $this->assertSame(['catatan'], $gagal(['dosis' => '5', 'takar' => 'mg', 'qty' => '60']));
        $this->assertSame(['catatan'], $gagal(['dosis' => '5', 'takar' => 'mg', 'catatan' => 'kp nyeri']));
        $this->assertSame([], $gagal(['dosis' => '5', 'takar' => 'mg', 'catatan' => 'kp nyeri'], 'kp nyeri'));
    }

    public function test_jml_bentuk_signa_satu_per_racikan_di_bahan_terakhir(): void
    {
        $bahan = fn(string $no, string $qty = '', string $catatan = '', string $signa = '') => ['noRacikan' => $no, 'qty' => $qty, 'catatan' => $catatan, 'catatanKhusus' => $signa];
        $nilai = fn(array $bahanList) => array_map(fn($satu) => implode('|', [$satu['qty'], $satu['catatan'], $satu['catatanKhusus']]), $bahanList);

        $bahanList = [$bahan('R1', '60', 'Kapsul', 'pagi malam'), $bahan('R2', '10', 'Puyer', '3x1'), $bahan('R1')];
        $tersusun = RacikanOptions::susunNilaiRacikan($bahanList, 'R1', []);
        $this->assertSame(['||', '10|Puyer|3x1', '60|Kapsul|pagi malam'], $nilai($tersusun));
        $this->assertSame(['60|Kapsul|pagi malam', '10|Puyer|3x1'], $nilai(RacikanOptions::buangBahan($tersusun, 2)));
        $this->assertSame($nilai(array_slice($tersusun, 1)), $nilai(RacikanOptions::buangBahan($tersusun, 0)));

        $bertentangan = [$bahan('R1', '60', 'Kapsul'), $bahan('R1', '1', 'Puyer'), $bahan('R1')];
        $this->assertSame($bertentangan, RacikanOptions::susunNilaiRacikan($bertentangan, 'R1', []));
        $this->assertSame(['||', '||', '30|Kapsul|2x1'], $nilai(RacikanOptions::pasangNilaiRacikan($bertentangan, 'R1', ['qty' => 30, 'catatan' => 'Kapsul', 'catatanKhusus' => '2x1'])));
        $this->assertSame('pagi, malam', RacikanOptions::nilaiRacikan([$bahan('R1', '', '', 'pagi'), $bahan('R1', '', '', 'malam')], 'R1')['catatanKhusus']);
    }

    public function test_usulan_jumlah_obat_apotek(): void
    {
        $this->assertSame(30, RacikanEresep::hitungQtyUsulan('5 mg', 'CLOBAZAM TAB 10MG', 60));
        $this->assertSame(12, RacikanEresep::hitungQtyUsulan('1 mg', 'TRIFLUOPERAZIN TAB 5MG', 60));
        $this->assertSame(5, RacikanEresep::hitungQtyUsulan('1/2 tab', 'CETIRIZINE TAB 10MG', 10));
        $this->assertSame(3, RacikanEresep::hitungQtyUsulan('3 tablet dibagi rata', 'CETIRIZINE TAB 10MG', 10));
        $this->assertSame(10, RacikanEresep::hitungQtyUsulan('1 kapsul', 'ERDOSTEIN CAPS 300MG', 10));
        $this->assertNull(RacikanEresep::hitungQtyUsulan('sesuai bb', 'SANMOL TAB 500MG', 10));
    }
}
