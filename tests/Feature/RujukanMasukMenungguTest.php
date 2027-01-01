<?php

namespace Tests\Feature;

use App\Http\Traits\SATUSEHAT\SatuSehatRujukanTrait;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/** Permintaan rujukan baru tidak boleh terlewat, dan angka di tombol harus bisa dipercaya. */
class RujukanMasukMenungguTest extends TestCase
{
    private const TOMBOL = 'pages::transaksi.rujukan.rujukan-masuk.rujukan-masuk-tombol-menunggu';
    private const LAYAR = 'pages::transaksi.rujukan.rujukan-masuk.rujukan-masuk';
    private const PERISTIWA = 'rujukan-masuk-menunggu-diperiksa';
    private const KUNCI_CACHE = 'rujukan-masuk.jumlah-menunggu';
    private const BASE = 'https://satusehat.test/fhir-r4/v1/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::getDriverName());
        // Tiap panggilan SATUSEHAT dicatat ke tabel ini.
        Schema::create('web_log_status', function (Blueprint $table) {
            foreach (['code', 'date_ref', 'response', 'http_req', 'http_payload', 'requestTransferTime'] as $kolom) {
                $table->text($kolom)->nullable();
            }
        });
        config(['app.timezone' => 'Asia/Jakarta', 'satusehat.base_url' => self::BASE, 'satusehat.organization_id' => 'org-uji']);
        Cache::put('satusehat_rujukan_access_token', 'token-uji', 3500);
        Http::preventStrayRequests();
        Carbon::setTestNow(Carbon::parse('2026-12-31 10:00:00', 'Asia/Jakarta'));
        // Gate polos: yang bawaan membaca tabel hak akses.
        $gate = new Gate($this->app, fn () => auth()->user());
        $gate->before(fn ($user, string $hak) => $hak === 'rujukan.masuk.lihat');
        $this->app->instance(GateContract::class, $gate);
        $this->actingAs(new User());
    }

    private function task(string $id, string $waktu = '2026-12-31T09:53:00+07:00', string $keputusan = '', string $status = 'requested'): array
    {
        return ['resource' => array_filter([
            'resourceType' => 'Task', 'id' => $id, 'status' => $status, 'authoredOn' => $waktu,
            'output' => $keputusan === '' ? null : [['valueCoding' => ['code' => $keputusan]]],
        ])];
    }

    private function tersembunyi(string $id): array
    {
        return ['resource' => ['resourceType' => 'OperationOutcome', 'issue' => [['code' => 'suppressed', 'diagnostics' => 'No consent available for Task/' . $id]]]];
    }

    private function bundle(array $entry, string $berikutnya = ''): array
    {
        return ['resourceType' => 'Bundle', 'entry' => $entry,
            'link' => $berikutnya === '' ? [] : [['relation' => 'self', 'url' => self::BASE . 'Task'], ['relation' => 'next', 'url' => $berikutnya]]];
    }

    /** Jawaban berurutan; satu elemen = satu panggilan. */
    private function jawab(array ...$bundleList): void
    {
        $urutan = Http::sequence();
        foreach ($bundleList as $bundle) {
            $urutan->push($bundle);
        }
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake(['satusehat.test/*' => $urutan]);
    }

    private function trait(): object
    {
        return new class {
            use SatuSehatRujukanTrait {
                rujukanTaskMasuk as public;
                rujukanRequest as public;
                rujukanUmurDetik as public;
                rujukanJumlahMenunggu as public;
            }
        };
    }

    public function test_semua_halaman_dibaca_dan_task_kembar_dihitung_sekali(): void
    {
        // Task "a" bergeser ke halaman 2 dan di sana sudah dijawab: bacaan terakhir yang dipakai.
        $this->jawab(
            $this->bundle([$this->task('a'), $this->task('b')], self::BASE . 'Task?halaman=2'),
            $this->bundle([$this->task('a', keputusan: 'accepted'), $this->task('b'), $this->task('c')]),
        );

        Livewire::test(self::TOMBOL)->call('periksa')
            ->assertDispatched(self::PERISTIWA, taskIdList: ['b', 'c'], pasti: true)
            ->assertDontSee('Belum lengkap');
        $this->assertSame(2, Cache::get(self::KUNCI_CACHE)['total']);
        Http::assertSentCount(2);
    }

    public function test_layar_membaca_semua_halaman_dan_menampilkan_umur(): void
    {
        $this->jawab(
            $this->bundle([$this->task('a')], self::BASE . 'Task?halaman=2'),
            $this->bundle([$this->task('b', '2026-12-31T00:30:00Z'), $this->task('c', '2026-12-28T10:00:00+07:00'), $this->task('d', ''), $this->task('e', keputusan: 'rejected')]),
        );

        Livewire::test(self::LAYAR)
            ->assertCount('daftarPermintaan', 5)
            ->assertSee('masuk 7 menit lalu')
            ->assertSee('masuk 2 jam 30 menit lalu')
            ->assertSee('masuk 3 hari lalu')
            ->assertSee('waktu masuk tidak terbaca')
            ->assertSee('Menunggu: 4 (1 lebih dari 24 jam)')
            ->assertDontSee('Daftar belum lengkap')
            ->assertDontSee('15 menit');
        Http::assertSentCount(2);
    }

    public function test_link_next_ke_host_lain_tidak_diikuti(): void
    {
        $alamatAsing = ['https://lain.test/Task?halaman=2', 'http://satusehat.test/Task?halaman=2', 'https://satusehat.test:8443/Task',
            'https://satusehat.test@lain.test/Task', 'https://lain.test\\@satusehat.test/Task', '//lain.test/Task', 'https://satusehat.test.lain.test/Task'];
        foreach ($alamatAsing as $alamat) {
            // Semua host dijawab, supaya panggilan yang lolos ikut terhitung.
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::fake(['*' => Http::response($this->bundle([$this->task('a')], $alamat))]);
            $hasil = $this->trait()->rujukanTaskMasuk();

            $this->assertTrue($hasil['terbaca'], $alamat);
            $this->assertFalse($hasil['lengkap'], $alamat);
            $this->assertCount(1, $hasil['body']['entry']);
            Http::assertSentCount(1);
        }

        $this->assertSame(0, $this->trait()->rujukanRequest('GET', 'https://lain.test/Task')['code']);
        Http::assertSentCount(1);
    }

    public function test_halaman_kedua_gagal_ditandai_belum_lengkap(): void
    {
        $urutan = fn () => Http::sequence()->push($this->bundle([$this->task('a')], self::BASE . 'Task?halaman=2'))->push(['issue' => []], 500);
        Http::fake(['satusehat.test/*' => $urutan()]);
        Livewire::test(self::TOMBOL)->call('periksa')->assertSee('1+')->assertSee('Belum lengkap');

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['satusehat.test/*' => $urutan()]);
        Livewire::test(self::LAYAR)->assertCount('daftarPermintaan', 1)
            ->assertSee('Daftar belum lengkap')->assertSee('halaman 2 gagal dibaca [500]');
    }

    public function test_jumlah_halaman_waktu_dan_halaman_berulang_dibatasi(): void
    {
        $nomor = 0;
        Http::fake(function () use (&$nomor) {
            $nomor++;

            return Http::response($this->bundle([$this->task('t' . $nomor)], self::BASE . 'Task?halaman=' . ($nomor + 1)));
        });
        $hasil = $this->trait()->rujukanTaskMasuk();
        $this->assertSame(10, $nomor);
        $this->assertCount(10, $hasil['body']['entry']);
        $this->assertSame('dibatasi 10 halaman', $hasil['sebabBelumLengkap']);

        $this->jawab($this->bundle([], self::BASE . 'Task?halaman=2'), $this->bundle([], self::BASE . 'Task?halaman=2'));
        $this->assertSame('SATUSEHAT mengulang halaman yang sama', $this->trait()->rujukanTaskMasuk()['sebabBelumLengkap']);
    }

    public function test_batas_24_jam_sadar_zona_waktu(): void
    {
        $this->jawab($this->bundle([
            $this->task('tepat-24-jam', '2026-12-30T03:00:00Z'),
            $this->task('lewat-sedetik', '2026-12-30T02:59:59Z'),
            $this->task('lama-wita', '2026-12-30T10:30:00+08:00'),
            $this->task('kosong', ''),
            $this->task('rusak', 'bukan-tanggal'),
            $this->task('dibatalkan', status: 'cancelled'),
        ]));

        Livewire::test(self::TOMBOL)->call('periksa')
            ->assertDispatched(self::PERISTIWA, taskIdList: ['rusak', 'tepat-24-jam', 'kosong'], pasti: true)
            ->assertSee('2 lama');
        $this->assertSame(3, Cache::get(self::KUNCI_CACHE)['total']);
        $this->assertNull($this->trait()->rujukanUmurDetik('2026'));
    }

    /** Tombol sengaja tidak menulis yang tersembunyi; hitungan dan bunyinya tetap jalan. */
    public function test_task_tersembunyi_berbunyi_24_jam_tanpa_tulisan_di_tombol(): void
    {
        $this->jawab($this->bundle([$this->tersembunyi('x')]), $this->bundle([$this->tersembunyi('x')]), $this->bundle([$this->tersembunyi('x'), $this->tersembunyi('y')]));
        $jumlahTersembunyi = fn () => [Cache::get(self::KUNCI_CACHE)['tersembunyiBaru'], Cache::get(self::KUNCI_CACHE)['tersembunyiLama']];

        $tombol = Livewire::test(self::TOMBOL)->call('periksa')->assertDontSee('sembunyi')
            ->assertDispatched(self::PERISTIWA, taskIdList: ['x'], pasti: true);
        $this->assertSame(0, Cache::get(self::KUNCI_CACHE)['total']);
        $this->assertSame([1, 0], $jumlahTersembunyi());

        // Lewat 24 jam: cache angka sudah kedaluwarsa, catatan pertama terlihat tidak.
        Carbon::setTestNow(Carbon::now()->addHours(25));
        Cache::put('satusehat_rujukan_access_token', 'token-uji', 3500);
        $tombol->call('periksa')->assertDontSee('sembunyi')
            ->assertDispatched(self::PERISTIWA, taskIdList: [], pasti: true);
        $this->assertSame([0, 1], $jumlahTersembunyi());

        Carbon::setTestNow(Carbon::now()->addMinutes(3));
        $tombol->call('periksa')->assertDontSee('sembunyi')
            ->assertDispatched(self::PERISTIWA, taskIdList: ['y'], pasti: true);
        $this->assertSame([1, 1], $jumlahTersembunyi());
    }

    public function test_satu_dijawab_satu_masuk_mengirim_task_id_baru_walau_angka_tetap(): void
    {
        $this->jawab($this->bundle([$this->task('a')]), $this->bundle([$this->task('a', keputusan: 'accepted'), $this->task('b')]));

        $tombol = Livewire::test(self::TOMBOL)->call('periksa')->assertDispatched(self::PERISTIWA, taskIdList: ['a'], pasti: true);
        $this->assertSame(1, Cache::get(self::KUNCI_CACHE)['total']);
        Carbon::setTestNow(Carbon::now()->addSeconds(120));
        $tombol->call('periksa')->assertDispatched(self::PERISTIWA, taskIdList: ['b'], pasti: true);
        $this->assertSame(1, Cache::get(self::KUNCI_CACHE)['total']);
    }

    public function test_cache_bentuk_lama_tidak_error_dan_langsung_dicek_ulang(): void
    {
        $cacheLama = ['igd' => 2, 'ranap' => 1, 'lain' => 0, 'total' => 3, 'waktu' => '31/12/2026 09:59', 'dicekPada' => now()->timestamp, 'gagal' => false];
        Cache::put(self::KUNCI_CACHE, $cacheLama);
        $this->jawab($this->bundle([$this->task('a')]));
        $tombol = Livewire::test(self::TOMBOL)->assertSee('IGD 2');
        $tombol->call('periksa');
        $this->assertSame(1, Cache::get(self::KUNCI_CACHE)['total']);

        // Cache lama + SATUSEHAT gagal: angka lama bertahan, tidak ditanya lagi sebelum 2 menit.
        Cache::put(self::KUNCI_CACHE, $cacheLama);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['satusehat.test/*' => Http::response('gangguan', 503)]);
        $tombol->call('periksa')->call('periksa')->assertSee('Gagal dicek, terakhir 09:59');
        $this->assertSame(3, Cache::get(self::KUNCI_CACHE)['total']);
        Http::assertSentCount(1);
    }

    public function test_jawaban_200_yang_bukan_bundle_bukan_nol(): void
    {
        $this->jawab(['resourceType' => 'OperationOutcome'], ['resourceType' => 'OperationOutcome']);

        Livewire::test(self::TOMBOL)->call('periksa')->assertSee('Gagal dicek')->assertDontSee('IGD 0');
        Livewire::test(self::LAYAR)->assertSee('Gagal membaca kotak masuk rujukan [200]')->assertDontSee('Belum ada permintaan rujukan masuk');
    }

    public function test_satu_komputer_bertanya_tiap_dua_menit(): void
    {
        $this->jawab($this->bundle([]), $this->bundle([]));
        Cache::put('rujukan-masuk.sedang-dicek', true, 60);
        $tombol = Livewire::test(self::TOMBOL)->call('periksa')->assertDispatched(self::PERISTIWA, taskIdList: [], pasti: false);
        Http::assertSentCount(0);

        Cache::forget('rujukan-masuk.sedang-dicek');
        $tombol->call('periksa')->call('periksa');
        Livewire::test(self::TOMBOL)->call('periksa');
        Http::assertSentCount(1);
        Carbon::setTestNow(Carbon::now()->addSeconds(119));
        $tombol->call('periksa');
        Http::assertSentCount(1);
        Carbon::setTestNow(Carbon::now()->addSecond());
        $tombol->call('periksa');
        Http::assertSentCount(2);
    }

    public function test_tanpa_hak_akses_tidak_bertanya_dan_tidak_tampil(): void
    {
        $this->jawab();
        auth()->logout();

        Livewire::test(self::TOMBOL)->call('periksa')->assertNotDispatched(self::PERISTIWA)->assertDontSee('Permintaan Rujukan');
        Http::assertSentCount(0);
    }
}
