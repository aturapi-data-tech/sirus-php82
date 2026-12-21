<?php

namespace Tests\Unit;

use App\Support\Terminologi\E02MedicationCompoundKfa;
use PHPUnit\Framework\TestCase;

class MedicationCompoundKfaTest extends TestCase
{
    private function strength(string $dosis, string $pembagianDosis, int|float|null $qty, string $takar = 'Kapsul', bool $diserahkan = false): string
    {
        $grupRacikan = ['pembagianDosis' => $pembagianDosis, 'qty' => $qty, 'takar' => $takar, 'bahanList' => [['code' => '93000001', 'display' => 'Obat', 'dosis' => $dosis]]];
        $strength = E02MedicationCompoundKfa::fhirIngredient($grupRacikan, $diserahkan)[0]['strength'] ?? null;

        return $strength === null ? '-' : "{$strength['numerator']['value']} {$strength['numerator']['code']} / {$strength['denominator']['value']} {$strength['denominator']['code']}";
    }

    public function test_dosis_tiap_unit(): void
    {
        $this->assertSame('5 mg / 1 CAP', $this->strength('5 mg', 'perUnit', 60));
        $this->assertSame('0.5 TAB / 1 CAP', $this->strength('1/2 tablet', 'perUnit', 60));
        $this->assertSame('30 TAB / 60 CAP', $this->strength('1/2 tablet', 'perUnit', 60, diserahkan: true));
        $this->assertSame('2.5 mL / 1 SYRUP', $this->strength('2,5 ml', 'perUnit', null, 'Sirup'));
    }

    public function test_dosis_dibagi_rata(): void
    {
        $this->assertSame('10 TAB / 30 CAP', $this->strength('10 tablet dibagi rata', 'dibagiRata', 30));
        $this->assertSame('10 TAB / 30 CAP', $this->strength('10 tablet dibagi rata', 'dibagiRata', 30, diserahkan: true));
        $this->assertSame('EP', E02MedicationCompoundKfa::jenis(['pembagianDosis' => 'dibagiRata'])['medicationTypeCode']);
        $this->assertSame('SD', E02MedicationCompoundKfa::jenis(['pembagianDosis' => ''])['medicationTypeCode']);
    }

    public function test_yang_tak_pasti_tidak_dikirim(): void
    {
        $this->assertSame('-', $this->strength('5 mg', '', 60));
        $this->assertSame('-', $this->strength('sesuai bb', 'perUnit', 60));
        $this->assertSame('-', $this->strength('5', 'perUnit', 60));
        $this->assertSame('-', $this->strength('10 tablet dibagi rata', 'dibagiRata', null));
        $this->assertSame('-', $this->strength('5 mg', 'perUnit', 60, ''));
    }
}
