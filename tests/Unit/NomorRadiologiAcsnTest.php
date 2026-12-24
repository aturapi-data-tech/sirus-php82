<?php

namespace Tests\Unit;

use App\Support\NomorRadiologi;
use PHPUnit\Framework\TestCase;

class NomorRadiologiAcsnTest extends TestCase
{
    public function test_hanya_format_baru_yang_dipakai_sebagai_acsn(): void
    {
        $this->assertSame('R-261221-00015', NomorRadiologi::untukAcsn(' R-261221-00015 '));

        // Nomor lama berulang di banyak pasien → tidak boleh jadi ACSN.
        foreach (['98', '102', '', null, 'R-261221-15', 'R-261221-000155', "R-261221-00015\nX"] as $nomor) {
            $this->assertSame('', NomorRadiologi::untukAcsn($nomor));
        }
    }
}
