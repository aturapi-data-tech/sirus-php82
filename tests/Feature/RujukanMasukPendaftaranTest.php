<?php

namespace Tests\Feature;

use App\Http\Traits\Txn\RujukanMasuk\RujukanMasukTrait;
use App\Models\User;
use Illuminate\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Janji rujukan masuk → form pendaftaran UGD/RI: masalah IHS tidak boleh memilihkan pasien
 * dan tidak boleh menahan petugas. Facade DB dipalsukan: tidak ada koneksi database.
 */
class RujukanMasukPendaftaranTest extends TestCase
{
    private const JANJI = 'pages::transaksi.rujukan.rujukan-masuk.rujukan-masuk-janji';
    private const DISETUJUI = 'pages::transaksi.rujukan.rujukan-masuk.rujukan-masuk-disetujui';
    private const FORM = [
        'ugd' => ['pages::transaksi.ugd.daftar-ugd.daftar-ugd-actions', 'daftar-ugd.create.open', 'ugdFormPasien'],
        'ri' => ['pages::transaksi.ri.daftar-ri.daftar-ri-actions', 'daftar-ri.create.open', 'riFormPasien'],
    ];
    private const DIKENALI = 'Pasien dikenali dari IHS';
    private const DISIMPAN = 'akan disimpan ke pasien yang Anda pilih';

    /** Isi tabel tiruan per nama tabel. */
    private array $tabel = [];

    /** Tabel yang dibaca lewat whereIn('patient_uuid'); satu elemen = satu query. */
    private array $queryIhsList = [];
    private array $updateList = [];
    private bool $masterPasienGagal = false;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::put('rujukanmasuk.tabel.ada', true, 300);
        $this->tabel['rsmst_pasiens'] = [
            ['reg_no' => 'RM001', 'reg_name' => 'PASIEN CONTOH SATU', 'patient_uuid' => 'P-COCOK'],
            ['reg_no' => 'RM002', 'reg_name' => 'PASIEN CONTOH DUA', 'patient_uuid' => 'P-GANDA'],
            ['reg_no' => 'RM003', 'reg_name' => 'PASIEN CONTOH TIGA', 'patient_uuid' => 'P-GANDA'],
            ['reg_no' => 'RM004', 'reg_name' => 'PASIEN CONTOH EMPAT', 'patient_uuid' => null],
        ];
        // Kolom lain yang dibaca LOV Cari Pasien dan identitas pasien di form.
        $kolomLain = array_fill_keys(['sex', 'birth_date', 'birth_place', 'address', 'phone', 'nik_bpjs', 'nokartu_bpjs', 'birth_date_formatted', 'rt', 'rw'], '');
        $this->tabel['rsmst_pasiens'] = array_map(fn (array $pasien) => $pasien + $kolomLain, $this->tabel['rsmst_pasiens']);
        DB::shouldReceive('raw')->andReturnUsing(fn ($nilai) => new Expression($nilai));
        DB::shouldReceive('table')->andReturnUsing(fn (string $namaTabel) => $this->tabelTiruan($namaTabel));

        $gate = new Gate($this->app, fn () => auth()->user());
        $gate->before(fn () => true);
        $this->app->instance(GateContract::class, $gate);
        $this->actingAs(new class extends User {
            public function hasRole($roles, ?string $guard = null): bool
            {
                return false;
            }
        });
    }

    /** Query builder secukupnya: where/whereIn pada kolom yang dikenal, sisanya dilewatkan. */
    private function tabelTiruan(string $namaTabel): object
    {
        $gagal = function () use ($namaTabel): void {
            if ($namaTabel === 'rsmst_pasiens' && $this->masterPasienGagal) {
                throw new RuntimeException('basis data mati');
            }
        };
        $catatQueryIhs = function (array $pasienIhsList): void {
            $this->queryIhsList[] = $pasienIhsList;
        };
        $catatUpdate = function (array $isi) use ($namaTabel): void {
            $this->updateList[] = [$namaTabel, $isi];
        };

        return new class(collect($this->tabel[$namaTabel] ?? []), $gagal, $catatQueryIhs, $catatUpdate) {
            public function __construct(private Collection $rows, private \Closure $gagal, private \Closure $catatQueryIhs, private \Closure $catatUpdate) {}

            public function where($kolom, $operator = null, $nilai = null): self
            {
                if (is_string($kolom)) {
                    $this->rows = func_num_args() === 2 ? $this->rows->where($kolom, $operator) : $this->rows->where($kolom, $operator, $nilai);
                }

                return $this;
            }

            public function whereIn($kolom, $nilaiList): self
            {
                if ($kolom === 'patient_uuid') {
                    ($this->catatQueryIhs)($nilaiList);
                }
                $this->rows = $this->rows->whereIn($kolom, $nilaiList);

                return $this;
            }

            public function get(): Collection
            {
                ($this->gagal)();

                return $this->rows->map(fn (array $row) => (object) $row)->values();
            }

            public function first(): ?object
            {
                return $this->get()->first();
            }

            public function value(string $kolom): mixed
            {
                return $this->first()?->{$kolom} ?? null;
            }

            public function pluck(string $kolom, ?string $kunci = null): Collection
            {
                return $this->get()->pluck($kolom, $kunci);
            }

            public function exists(): bool
            {
                return $this->get()->isNotEmpty();
            }

            public function update(array $isi): int
            {
                ($this->catatUpdate)($isi);

                return 1;
            }

            public function insert(): never
            {
                throw new RuntimeException('uji ini tidak boleh menulis baris baru');
            }

            public function __call(string $metode, array $argumen): self
            {
                return $this;
            }
        };
    }

    /** @param array<string, string> $pasienIhsPerTask taskId => IHS */
    private function janji(array $pasienIhsPerTask, string $jalur = 'igd', array $regNoTerdaftar = []): void
    {
        $nomor = 0;
        foreach ($pasienIhsPerTask as $taskId => $pasienIhs) {
            $this->tabel['rstxn_rujukanmasuks'][] = [
                'rujukanmasuk_no' => ++$nomor,
                'task_id' => $taskId,
                'rujukanmasuk_json' => json_encode([
                    'permintaan' => ['taskId' => $taskId, 'pasienIhs' => $pasienIhs, 'jalur' => $jalur, 'perujukNama' => 'RS CONTOH'],
                    'disetujui' => ['waktu' => now(config('app.timezone'))->format('d/m/Y H:i:s'), 'oleh' => 'PETUGAS'],
                    'pendaftaran' => ['regNo' => $regNoTerdaftar[$taskId] ?? '', 'noKunjungan' => null],
                ]),
            ];
        }
    }

    public function test_tab_janji_semua_keadaan_dengan_satu_query(): void
    {
        $this->janji(
            ['t-satu' => 'P-COCOK', 't-asing' => 'P-ASING', 't-ganda' => 'P-GANDA', 't-kosong' => '', 't-terdaftar' => 'P-GANDA'],
            regNoTerdaftar: ['t-terdaftar' => 'RM004'],
        );

        $layar = Livewire::test(self::JANJI)
            ->assertSee('No. RM RM001')->assertSee('PASIEN CONTOH SATU')
            ->assertSee('Belum terpetakan ke No. RM')
            ->assertSee('IHS dipakai 2 No. RM')->assertSee('No. RM RM002, RM003.')
            ->assertDontSee('PASIEN CONTOH DUA')->assertDontSee('PASIEN CONTOH TIGA')
            // Sudah didaftarkan: No. RM dari pendaftarannya, walau IHS-nya ganda.
            ->assertSee('No. RM RM004')->assertSee('PASIEN CONTOH EMPAT');
        $this->assertCount(1, $this->queryIhsList);

        // No. RM kandidat ikut tercari.
        $layar->set('searchKeyword', 'rm003')->assertSee('IHS dipakai 2 No. RM')->assertDontSee('No. RM RM001');
    }

    public function test_tab_janji_tetap_tampil_saat_master_pasien_gagal(): void
    {
        $this->masterPasienGagal = true;
        $this->janji(['t-satu' => 'P-COCOK', 't-terdaftar' => 'P-GANDA'], regNoTerdaftar: ['t-terdaftar' => 'RM004']);

        Livewire::test(self::JANJI)
            ->assertSee('No. RM belum dapat diperiksa')
            ->assertSee('No. RM RM004')
            ->assertDontSee('Belum terpetakan');
    }

    public static function keadaanPerPintu(): array
    {
        $keadaanList = [
            'satu' => ['P-COCOK', false, 'cocok', 'RM001', [], 'No. RM RM001'],
            'tidak cocok' => ['P-ASING', false, 'tidakCocok', '', [], 'Cari pasiennya di form'],
            'ganda' => ['P-GANDA', false, 'ganda', '', ['RM002', 'RM003'], 'IHS dipakai 2 No. RM'],
            'gagal' => ['P-COCOK', true, 'gagal', '', [], 'No. RM belum dapat diperiksa'],
        ];
        $hasil = [];
        foreach (['ugd', 'ri'] as $pintu) {
            foreach ($keadaanList as $nama => $keadaan) {
                $hasil["{$pintu}: {$nama}"] = [$pintu, ...$keadaan];
            }
        }

        return $hasil;
    }

    #[DataProvider('keadaanPerPintu')]
    public function test_daftarkan_sampai_form(string $pintu, string $pasienIhs, bool $gagal, string $statusIhs, string $regNo, array $kandidatRegNoList, string $badge): void
    {
        [$form, $event, $targetLov] = self::FORM[$pintu];
        $this->masterPasienGagal = $gagal;
        $this->janji(['t-uji' => $pasienIhs, 't-lain' => 'P-LAIN'], $pintu === 'ri' ? 'ranap' : 'igd');

        $bahan = null;
        Livewire::test(self::DISETUJUI, ['pintu' => $pintu])
            ->call('buka')
            ->assertSee($badge)
            ->call('daftarkan', $this->indeksJanji('t-uji'))
            ->assertDispatched($event, function (string $nama, array $parameter) use (&$bahan) {
                $bahan = $parameter['rujukanMasuk'];

                return true;
            });
        $this->assertCount(1, $this->queryIhsList);
        $this->assertSame([$statusIhs, $regNo], [$bahan['statusIhs'], $bahan['regNo']]);
        $this->assertSame($regNo === '', $bahan['regName'] === '');
        $this->assertSame($kandidatRegNoList, array_column($bahan['kandidatPasienList'], 'regNo'));

        // Form dibuka sesudah master pasien pulih; statusnya tetap dari saat Daftarkan ditekan.
        $this->masterPasienGagal = false;
        $layar = Livewire::test($form)->call('openCreate', $bahan)
            ->assertSet('formDaftar.regNo', $regNo ?: fn ($nilai) => blank($nilai))
            ->assertSee('Pendaftaran dari rujukan masuk');

        match ($statusIhs) {
            'cocok' => $layar->assertSee(self::DIKENALI)->assertDontSee(self::DISIMPAN),
            'tidakCocok' => $layar->assertSee(self::DISIMPAN)->assertDontSee(self::DIKENALI),
            'ganda' => $layar->assertSee('No. RM RM002: PASIEN CONTOH DUA')->assertSee('No. RM RM003: PASIEN CONTOH TIGA')
                ->assertSee('Pilih pasien yang benar di kolom Cari Pasien')->assertDontSee(self::DISIMPAN)->assertDontSee(self::DIKENALI),
            'gagal' => $layar->assertSee('master pasien gagal dibaca')->assertDontSee(self::DISIMPAN)->assertDontSee(self::DIKENALI),
        };

        // Petugas tetap bebas memilih siapa pun lewat Cari Pasien.
        $layar->dispatch("lov.selected.{$targetLov}", target: $targetLov, payload: ['reg_no' => 'RM004', 'reg_name' => 'PASIEN CONTOH EMPAT'])
            ->assertSet('formDaftar.regNo', 'RM004')
            ->assertSee('Pasien dipilih lewat Cari Pasien')
            ->assertDontSee(self::DIKENALI)->assertDontSee(self::DISIMPAN);
        $this->assertSame([], $this->updateList);
    }

    private function indeksJanji(string $taskId): int
    {
        // Urutan layar: terbaru dulu, lalu nomor terbesar.
        return $taskId === 't-lain' ? 0 : 1;
    }

    /** Nama yang tampil di sini juga yang dikirim ke SATUSEHAT. */
    public function test_rekam_medis_nasional_dari_rujukan_tidak_memilihkan_pasien(): void
    {
        $this->tabel['rsmst_doctors'] = [['dr_id' => 'D1', 'dr_name' => 'DOKTER CONTOH', 'dr_uuid' => 'N-UJI']];
        $dokter = new class extends User {
            public function hasRole($roles, ?string $guard = null): bool
            {
                return $roles === 'Dokter';
            }
        };
        $dokter->myuser_code = 'D1';
        $this->actingAs($dokter);

        $buka = fn (string $pasienIhs, string $namaPerujuk = '') => Livewire::test('pages::components.rekam-medis.rekam-medis-nasional.rekam-medis-nasional-actions')
            ->call('openDariIhs', $pasienIhs, $namaPerujuk)
            ->assertSet('pasienIhs', $pasienIhs)
            ->assertDispatched('open-modal');

        $buka('P-COCOK')->assertSet('regNo', 'RM001')->assertSet('namaPasien', 'PASIEN CONTOH SATU')->assertDontSee('IHS dipakai');
        $buka('P-ASING')->assertSet('regNo', '')->assertSet('namaPasien', '')->assertSee('No. RM belum diketahui');
        $buka('P-GANDA')->assertSet('regNo', '')->assertSet('namaPasien', '')->assertSee('IHS dipakai 2 No. RM')->assertSee('No. RM RM002, RM003.');
        $buka('P-GANDA', 'NAMA PERUJUK')->assertSet('namaPasien', 'NAMA PERUJUK');

        $this->masterPasienGagal = true;
        $buka('P-COCOK')->assertSet('regNo', '')->assertSee('No. RM belum dapat diperiksa');
    }

    public function test_ihs_tidak_pernah_ditimpa_atau_dipindah(): void
    {
        $penulis = new class {
            use RujukanMasukTrait {
                simpanPatientUuidPasien as public;
            }
        };

        // Kandidat ganda dipilih: IHS-nya sudah terpasang, tidak ada yang ditulis.
        $this->assertSame(['tersimpan' => false, 'bentrok' => false, 'pesan' => ''], $penulis->simpanPatientUuidPasien('RM002', 'P-GANDA'));
        // Pasien lain dipilih padahal IHS sudah dipegang No. RM lain.
        $this->assertTrue($penulis->simpanPatientUuidPasien('RM004', 'P-GANDA')['bentrok']);
        // Pasien yang dipilih sudah punya IHS lain.
        $this->assertTrue($penulis->simpanPatientUuidPasien('RM001', 'P-BARU')['bentrok']);
        $this->assertSame([], $this->updateList);

        // Hanya kolom kosong dengan IHS yang belum dipakai yang ditulis.
        $this->assertTrue($penulis->simpanPatientUuidPasien('RM004', 'P-BARU')['tersimpan']);
        $this->assertSame([['rsmst_pasiens', ['patient_uuid' => 'P-BARU']]], $this->updateList);
    }
}
