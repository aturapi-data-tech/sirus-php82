<?php

namespace Tests\Feature;

use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Models\User;
use Illuminate\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/** No. IHS rujukan masuk vs No. RM di master. Facade DB dipalsukan: tidak ada koneksi database. */
class RujukanMasukPasienLokalTest extends TestCase
{
    private const LAYAR = 'pages::transaksi.rujukan.rujukan-masuk.rujukan-masuk';
    private const MODAL = 'pages::transaksi.rujukan.rujukan-masuk.rujukan-masuk-actions';
    private const BASE = 'https://satusehat.test/fhir-r4/v1/';

    /** Potongan teks keempat badge. */
    private const SEMUA_KETERANGAN = ['No. RM RM', 'IHS belum terhubung', 'IHS dipakai', 'No. RM belum dapat diperiksa'];

    /** Daftar IHS tiap query ke rsmst_pasiens; satu elemen = satu query. */
    private array $pasienIhsPerQuery = [];
    private bool $masterPasienGagal = false;

    /** [pasienIhs => [[regNo, regName], ...]] */
    private array $masterPasien = [
        'P-COCOK' => [['RM001', 'PASIEN CONTOH SATU']],
        'P-GANDA' => [['RM002', 'PASIEN CONTOH DUA'], ['RM003', 'PASIEN CONTOH TIGA']],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['satusehat.base_url' => self::BASE, 'satusehat.organization_id' => 'org-uji']);
        Cache::put('satusehat_rujukan_access_token', 'token-uji', 3500);
        Http::preventStrayRequests();

        DB::shouldReceive('table')->andReturnUsing(function (string $namaTabel) {
            if ($namaTabel !== 'rsmst_pasiens') {
                // web_log_status dan sejenisnya: diterima tanpa disimpan.
                return Mockery::mock()->shouldIgnoreMissing();
            }

            // Hanya metode baca yang dikenal: insert/update akan menggagalkan uji.
            $query = Mockery::mock();
            $query->shouldReceive('whereIn')->with('patient_uuid', Mockery::type('array'))->andReturnUsing(function (string $kolom, array $pasienIhsList) use ($query) {
                $this->pasienIhsPerQuery[] = $pasienIhsList;

                return $query;
            });
            $query->shouldReceive('select', 'orderBy')->andReturnSelf();
            $query->shouldReceive('get')->andReturnUsing(function () {
                if ($this->masterPasienGagal) {
                    throw new RuntimeException('basis data mati');
                }

                return collect(end($this->pasienIhsPerQuery))->flatMap(fn (string $pasienIhs) => array_map(
                    fn (array $pasien) => (object) ['reg_no' => $pasien[0], 'reg_name' => $pasien[1], 'patient_uuid' => $pasienIhs],
                    $this->masterPasien[$pasienIhs] ?? [],
                ));
            });

            return $query;
        });

        $gate = new Gate($this->app, fn () => auth()->user());
        $gate->before(fn () => false);
        $this->app->instance(GateContract::class, $gate);
        // hasRole() bawaan membaca tabel hak akses.
        $this->actingAs(new class extends User {
            public function hasRole($roles, ?string $guard = null): bool
            {
                return false;
            }
        });
    }

    private function kotakMasuk(string ...$pasienIhsList): void
    {
        $entryList = [];
        foreach ($pasienIhsList as $indeks => $pasienIhs) {
            $entryList[] = ['resource' => array_filter([
                'resourceType' => 'Task', 'id' => "task-{$indeks}", 'status' => 'requested', 'authoredOn' => '2026-12-31T09:53:00+07:00',
                'for' => $pasienIhs === '' ? null : ['reference' => "Patient/{$pasienIhs}"],
                'basedOn' => [['reference' => "CarePlan/rencana-{$indeks}"]],
            ])];
            $entryList[] = ['resource' => ['resourceType' => 'OperationOutcome', 'issue' => [['code' => 'suppressed', 'diagnostics' => "No consent available for CarePlan/rencana-{$indeks}"]]]];
        }
        Http::fake(['satusehat.test/*' => Http::response(['resourceType' => 'Bundle', 'entry' => $entryList])]);
    }

    public function test_kotak_masuk_ihs_cocok(): void
    {
        $this->kotakMasuk('P-COCOK');

        Livewire::test(self::LAYAR)
            ->assertSee('No. RM RM001')
            ->assertSee('Nama di master pasien RS: PASIEN CONTOH SATU')
            ->assertSee('(belum terbuka — menunggu persetujuan)')
            ->assertDontSee('IHS belum terhubung');
    }

    public function test_kotak_masuk_ihs_tidak_cocok(): void
    {
        $this->kotakMasuk('P-ASING');

        Livewire::test(self::LAYAR)
            ->assertSee('IHS belum terhubung ke No. RM')
            ->assertDontSee('belum terdaftar');
    }

    public function test_kotak_masuk_ihs_kosong_tanpa_badge_dan_tanpa_query(): void
    {
        $this->kotakMasuk('');

        Livewire::test(self::LAYAR)
            ->assertCount('daftarPermintaan', 1)
            ->assertDontSee(self::SEMUA_KETERANGAN);
        $this->assertSame([], $this->pasienIhsPerQuery);
    }

    public function test_kotak_masuk_ihs_ganda_tidak_dipilihkan(): void
    {
        $this->kotakMasuk('P-GANDA');

        Livewire::test(self::LAYAR)
            ->assertSee('IHS dipakai 2 No. RM')
            ->assertSee('No. RM RM002, RM003.')
            ->assertDontSee('Nama di master pasien RS');
    }

    public function test_satu_query_untuk_seluruh_daftar_dan_tidak_diulang_saat_render(): void
    {
        $this->kotakMasuk('P-COCOK', 'P-ASING', 'P-GANDA', 'P-COCOK', '');

        $layar = Livewire::test(self::LAYAR)
            ->set('searchKeyword', 'task')
            ->set('filterStatus', 'menunggu')
            ->call('$refresh')
            ->assertSee('No. RM RM001');
        $this->assertCount(1, $this->pasienIhsPerQuery);
        $this->assertEqualsCanonicalizing(['P-COCOK', 'P-ASING', 'P-GANDA'], $this->pasienIhsPerQuery[0]);

        $layar->call('muatPermintaan');
        $this->assertCount(2, $this->pasienIhsPerQuery);
    }

    public function test_query_gagal_daftar_tetap_tampil(): void
    {
        $this->masterPasienGagal = true;
        $this->kotakMasuk('P-COCOK');

        Livewire::test(self::LAYAR)
            ->assertCount('daftarPermintaan', 1)
            ->assertSee('task-0')
            ->assertSee('No. RM belum dapat diperiksa')
            ->assertDontSee('IHS belum terhubung');
    }

    public function test_tinjau_menampilkan_keterangan_yang_sama(): void
    {
        $buka = fn (string $pasienIhs) => Livewire::test(self::MODAL)
            ->call('open', ['taskId' => 'task-0', 'pasienId' => $pasienIhs, 'rencanaDiblokir' => true]);

        $buka('P-COCOK')->assertSee('No. RM RM001')->assertSee('Nama di master pasien RS: PASIEN CONTOH SATU')
            ->assertSee('(belum terbuka — menunggu persetujuan)')->assertDontSee('RM ganda');
        $buka('P-ASING')->assertSee('IHS belum terhubung ke No. RM')->assertSee('supaya tidak terbuat RM ganda');
        $buka('P-GANDA')->assertSee('IHS dipakai 2 No. RM')->assertSee('RM002')->assertSee('RM003')->assertSee('Pastikan dulu pasien yang benar');
        $buka('')->assertDontSee(self::SEMUA_KETERANGAN);

        $this->masterPasienGagal = true;
        $buka('P-COCOK')->assertSee('No. RM belum dapat diperiksa')->assertDontSee('IHS belum terhubung');
    }

    public function test_lebih_dari_seribu_ihs_dipecah(): void
    {
        $pencocok = new class {
            use MasterPasienTrait {
                findPasienLokalPerIhs as public;
            }
        };
        $pasienIhsList = array_map(fn (int $nomor) => "P-{$nomor}", range(1, 2000));

        $hasil = $pencocok->findPasienLokalPerIhs([...$pasienIhsList, ' P-COCOK ', '']);

        $this->assertSame([1000, 1000, 1], array_map('count', $this->pasienIhsPerQuery));
        $this->assertSame(['P-COCOK' => [['regNo' => 'RM001', 'regName' => 'PASIEN CONTOH SATU']]], $hasil);
    }
}
