<?php

namespace Tests\Unit;

use App\Support\ResepIter;
use Tests\TestCase;

class ResepIterTest extends TestCase
{
    public function test_sisa_berkurang_tiap_ulangan_dan_tidak_pernah_minus(): void
    {
        $this->assertSame(2, ResepIter::hitungSisa(2, 0)); // det orig
        $this->assertSame(1, ResepIter::hitungSisa(2, 1)); // det iter 1x
        $this->assertSame(0, ResepIter::hitungSisa(2, 2)); // habis
        $this->assertSame(0, ResepIter::hitungSisa(2, 3));
        $this->assertSame(0, ResepIter::hitungSisa(0, 0));
    }

    public function test_tulisan_di_kertas_pasien(): void
    {
        $this->assertSame('iter 2x, det orig', ResepIter::tulisanDetur(2, 0));
        $this->assertSame('iter 2x, det iter 1x', ResepIter::tulisanDetur(2, 1));
    }

    public function test_estimasi_tiap_iter_mengikuti_pengambilan_terakhir(): void
    {
        $this->assertSame(
            [1 => '16/01/2027', 2 => '15/02/2027', 3 => '17/03/2027'],
            ResepIter::estimasiPengambilan('17/12/2026', 0, 3),
        );
        // Ke-1 terlambat diambil 25/01: sisanya ikut bergeser.
        $this->assertSame([2 => '24/02/2027', 3 => '26/03/2027'], ResepIter::estimasiPengambilan('25/01/2027', 1, 3));
        $this->assertSame([], ResepIter::estimasiPengambilan('26/03/2027', 3, 3));
        $this->assertSame([], ResepIter::estimasiPengambilan('26/03/2027', 4, 3));
    }

    public function test_nomor_sep_ulangan_mengikuti_resep_asal(): void
    {
        $this->assertSame('0184R0060626V001458/ITER', ResepIter::nomorSepUlangan(' 0184R0060626V001458 '));
        $this->assertSame('ITER', ResepIter::nomorSepUlangan(null));
        $this->assertLessThanOrEqual(100, mb_strlen(ResepIter::nomorSepUlangan(str_repeat('9', 100))));
    }
}
