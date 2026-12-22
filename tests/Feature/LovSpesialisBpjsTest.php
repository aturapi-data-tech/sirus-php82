<?php

namespace Tests\Feature;

use App\Support\Options\SpesialisBpjsOptions;
use Livewire\Livewire;
use Tests\TestCase;

/** Spesialis yang tidak dimiliki RS sendiri (THT) harus tetap bisa dipilih untuk rujukan. */
class LovSpesialisBpjsTest extends TestCase
{
    private const LOV = 'lov.spesialis-bpjs.lov-spesialis-bpjs';

    public function test_pencarian_mendahulukan_kode_persis_lalu_spesialis(): void
    {
        $this->assertSame('THT', SpesialisBpjsOptions::cari('tht')[0]['kode_spesialis']);
        $this->assertSame('KLT', SpesialisBpjsOptions::cari('kulit')[0]['kode_spesialis']);
        $this->assertSame('132', SpesialisBpjsOptions::cari('132')[0]['kode_spesialis']);
        $this->assertSame([], SpesialisBpjsOptions::cari('  '));
        $this->assertNull(SpesialisBpjsOptions::nama('ZZZ'));
    }

    public function test_memilih_dan_mengganti_spesialis(): void
    {
        Livewire::test(self::LOV, ['target' => 'uji', 'initialKodeSpesialis' => 'JAN'])
            ->assertSet('selected.kode_spesialis', 'JAN')
            ->call('clearSelected')
            ->assertDispatched('lov.selected.uji', payload: null)
            ->set('search', 'tht')
            ->assertSee('THT-KL')
            ->call('chooseHighlighted')
            ->assertSet('selected.kode_spesialis', 'THT')
            ->assertDispatched('lov.selected.uji', payload: ['kode_spesialis' => 'THT', 'nama_spesialis' => 'THT-KL']);
    }

    public function test_kode_di_luar_daftar_tetap_terlihat_dan_form_terkunci_tidak_berubah(): void
    {
        Livewire::test(self::LOV, ['initialKodeSpesialis' => 'ZZZ', 'disabled' => true])
            ->assertSet('selected.nama_spesialis', 'ZZZ')
            ->call('clearSelected')
            ->assertSet('selected.kode_spesialis', 'ZZZ');
    }
}
