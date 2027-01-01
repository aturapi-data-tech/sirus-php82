<?php

namespace Tests\Unit;

use App\Models\User;
use App\Support\Keuangan\TutupBukuAkun;
use App\Support\Keuangan\TutupBukuStok;
use App\Support\Keuangan\TutupBukuSupplier;
use App\Support\Keuangan\TutupBukuTahunan;
use Illuminate\Auth\Access\Gate as PenentuHak;
use Illuminate\Contracts\Auth\Access\Gate as KontrakGate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Tests\TestCase;

/** Aturan Proses / Batal tutup buku tahunan. Facade DB diganti tabel palsu di memori: tidak ada koneksi database. */
class TutupBukuTahunanTest extends TestCase
{
    /** Ganti facade DB dengan tabel palsu. $tabelList: nama tabel => daftar baris. */
    private function palsukanDb(array $tabelList): object
    {
        $db = new class($tabelList)
        {
            public array $jejak = [];

            /** nama tabel transaksi => baris hasil DB::select yang menyebutnya */
            public array $hasilSelect = [];

            public function __construct(public array $tabelList) {}

            public function transaction(callable $isi): mixed
            {
                $this->jejak[] = 'transaksi';

                return $isi();
            }

            public function statement(string $sql): bool
            {
                $this->jejak[] = $sql;

                return true;
            }

            public function select(string $sql, array $binding = []): array
            {
                if (str_contains($sql, 'txn_acc') || str_contains($sql, 'product_id')) {
                    return []; // jurnal & mutasi stok palsu selalu kosong
                }
                foreach ($this->hasilSelect as $tabelTransaksi => $rows) {
                    if (str_contains($sql, $tabelTransaksi)) {
                        return $rows;
                    }
                }

                return [];
            }

            public function table(string $tabel): object
            {
                return new class($this, $tabel)
                {
                    private array $syaratList = [];

                    public function __construct(private object $db, private string $tabel) {}

                    public function where(string $kolom, mixed $nilai): static
                    {
                        $this->syaratList[$kolom] = $nilai;

                        return $this;
                    }

                    public function orderBy(string $kolom): static
                    {
                        return $this;
                    }

                    public function pluck(string $nilai, string $kunci): Collection
                    {
                        return $this->get()->pluck($nilai, $kunci);
                    }

                    private function cocok(array $row): bool
                    {
                        foreach ($this->syaratList as $kolom => $nilai) {
                            if ($row[$kolom] !== $nilai) {
                                return false;
                            }
                        }

                        return true;
                    }

                    public function get(array $kolomList = []): Collection
                    {
                        return collect($this->db->tabelList[$this->tabel] ?? [])
                            ->filter(fn ($row) => $this->cocok($row))->map(fn ($row) => (object) $row)->values();
                    }

                    public function count(): int
                    {
                        return $this->get()->count();
                    }

                    public function insert(array $rows): bool
                    {
                        $this->db->jejak[] = 'insert ' . $this->tabel;
                        array_push($this->db->tabelList[$this->tabel], ...$rows);

                        return true;
                    }

                    public function delete(): int
                    {
                        $this->db->jejak[] = 'delete ' . $this->tabel;
                        $jumlah = $this->count();
                        $this->db->tabelList[$this->tabel] = array_values(array_filter(
                            $this->db->tabelList[$this->tabel], fn ($row) => !$this->cocok($row)));

                        return $jumlah;
                    }
                };
            }
        };
        DB::swap($db);

        return $db;
    }

    private function barisStok(string $tahun, int $jumlah): array
    {
        return array_map(fn ($nomor) => [
            'sa_year' => $tahun, 'product_id' => "P{$nomor}", 'sa_stockwh' => 10, 'sa_stockapt' => 5, 'hpp_product' => 1000,
        ], range(1, $jumlah));
    }

    private function masterProduk(int $jumlah): array
    {
        return array_map(fn ($nomor) => [
            'product_id' => "P{$nomor}", 'product_name' => "OBAT {$nomor}", 'cost_price' => 1500, 'active_status' => '1',
        ], range(1, $jumlah));
    }

    public function test_alasan_tolak_proses_dan_batal(): void
    {
        $kosong = ['Saldo Akun' => 0, 'Stok Medis' => 0];
        $this->assertNull(TutupBukuTahunan::alasanTolakProses(2026, $kosong));
        $this->assertStringContainsString('(Saldo Akun). Batalkan dulu tutup buku 2026', TutupBukuTahunan::alasanTolakProses(2026, ['Saldo Akun' => 1, 'Stok Medis' => 0]));
        $this->assertNull(TutupBukuTahunan::alasanTolakBatal(2026, ['Saldo Akun' => 1, 'Stok Medis' => 0], $kosong));
        $this->assertStringContainsString('belum diproses', TutupBukuTahunan::alasanTolakBatal(2026, $kosong, $kosong));
        $this->assertStringContainsString('Batalkan dulu tutup buku 2027', TutupBukuTahunan::alasanTolakBatal(2026, ['Saldo Akun' => 1], ['Stok Medis' => 1]));
    }

    public function test_jumlah_berbeda_menganggap_baris_tak_ada_sebagai_nol(): void
    {
        $this->assertSame(2, TutupBukuAkun::jumlahSaldoBerbeda([
            ['saldoTersimpan' => 100.0, 'saldoHitung' => 100.004], ['saldoTersimpan' => 100.0, 'saldoHitung' => 101.0],
            ['saldoTersimpan' => null, 'saldoHitung' => 0.0], ['saldoTersimpan' => null, 'saldoHitung' => 7.0],
        ]));
        $this->assertSame(2, TutupBukuStok::jumlahStokBerbeda([
            ['stokGudangTersimpan' => 1.0, 'stokGudangHitung' => 1.0, 'stokApotekTersimpan' => 2.0, 'stokApotekHitung' => 2.0],
            ['stokGudangTersimpan' => 1.0, 'stokGudangHitung' => 1.0, 'stokApotekTersimpan' => 2.0, 'stokApotekHitung' => 3.0],
            ['stokGudangTersimpan' => null, 'stokGudangHitung' => 0.0, 'stokApotekTersimpan' => null, 'stokApotekHitung' => 0.0],
            ['stokGudangTersimpan' => null, 'stokGudangHitung' => 4.0, 'stokApotekTersimpan' => null, 'stokApotekHitung' => 0.0],
        ]));
        $this->assertSame(1, TutupBukuSupplier::jumlahSaldoBerbeda([
            ['hutangTersimpan' => 5.0, 'hutangHitung' => 5.0, 'dpTersimpan' => 1.0, 'dpHitung' => 1.0],
            ['hutangTersimpan' => 5.0, 'hutangHitung' => 5.0, 'dpTersimpan' => 1.0, 'dpHitung' => 2.0],
        ]));
    }

    /** Kelima tabel saldo awal terisi untuk tahun 2026 beserta masternya. */
    private function isiTahun2026(): array
    {
        return [
            'acmst_accounts' => [
                ['acc_id' => '1.1A01', 'acc_name' => 'KAS', 'dk_status' => 'D', 'bpl_flag' => 'BL'],
                ['acc_id' => 'L01', 'acc_name' => 'LABA', 'dk_status' => 'K', 'bpl_flag' => 'BL'],
            ],
            'tktxn_saldoawalakuns' => [
                ['sa_year' => '2026', 'acc_id' => '1.1A01', 'sa_acc_d' => 500, 'sa_acc_k' => 0],
                ['sa_year' => '2026', 'acc_id' => 'L01', 'sa_acc_d' => 0, 'sa_acc_k' => 500],
            ],
            'immst_suppliers' => [['supp_id' => 'S1', 'supp_name' => 'PBF UJI'], ['supp_id' => 'S2', 'supp_name' => 'TANPA TRANSAKSI']],
            'immst_products' => $this->masterProduk(450),
            'immst_productsnon' => $this->masterProduk(2),
            'tktxn_saldoawalstocks' => $this->barisStok('2026', 450),
            'tktxn_saldoawalstocksnon' => $this->barisStok('2026', 2),
            'tktxn_saldoawalhutangs' => [['sah_year' => '2026', 'supp_id' => 'S1', 'sah_value' => 100, 'sah_value_top' => 0]],
            'tktxn_saldoawalhutangsnon' => [['sah_year' => '2026', 'supp_id' => 'S1', 'sah_value' => 100, 'sah_value_top' => 0]],
        ];
    }

    /** Transaksi supplier S1: beli 50, bayar 25, tanpa DP. */
    private function transaksiSupplier(): array
    {
        return [
            'imtxn_receivehdrs' => [(object) ['supp_id' => 'S1', 'total_beli' => 50]],
            'imtxn_cashouthdrs' => [(object) ['supp_id' => 'S1', 'total_bayar' => 25, 'total_pakai_dp' => 0]],
        ];
    }

    public function test_satu_kali_proses_menulis_kelima_buku(): void
    {
        $db = $this->palsukanDb($this->isiTahun2026());
        $db->hasilSelect = $this->transaksiSupplier();

        $this->assertSame(
            ['Saldo Akun' => 2, 'Stok Medis' => 450, 'Stok Non-Medis' => 2, 'Hutang & DP PBF' => 1, 'Hutang & DP Non-Medis' => 1],
            TutupBukuTahunan::proses(2026),
        );

        // Satu transaksi; kelima tabel dikunci sebelum apa pun ditulis.
        $this->assertSame(1, count(array_keys($db->jejak, 'transaksi', true)));
        $this->assertSame('transaksi', $db->jejak[0]);
        foreach (array_slice($db->jejak, 1, 5) as $sql) {
            $this->assertStringStartsWith('LOCK TABLE tktxn_saldoawal', $sql);
        }
        $this->assertContains(['sa_year' => '2027', 'acc_id' => '1.1A01', 'sa_acc_d' => 500.0, 'sa_acc_k' => 0], $db->tabelList['tktxn_saldoawalakuns']);
        $this->assertContains(['sa_year' => '2027', 'product_id' => 'P450', 'sa_stockwh' => 10.0, 'sa_stockapt' => 5.0, 'hpp_product' => 1500.0], $db->tabelList['tktxn_saldoawalstocks']);
        $this->assertContains(['sah_year' => '2027', 'supp_id' => 'S1', 'sah_value' => 125.0, 'sah_value_top' => 0.0], $db->tabelList['tktxn_saldoawalhutangsnon']);
    }

    public function test_proses_ditolak_utuh_walau_hanya_satu_baris_di_satu_buku(): void
    {
        $tabelList = $this->isiTahun2026();
        $tabelList['tktxn_saldoawalakuns'][] = ['sa_year' => '2027', 'acc_id' => '1.1A01', 'sa_acc_d' => 1, 'sa_acc_k' => 0];
        $db = $this->palsukanDb($tabelList);

        try {
            TutupBukuTahunan::proses(2026);
            $this->fail('Proses seharusnya ditolak.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Saldo Akun', $e->getMessage());
        }
        $this->assertSame($tabelList, $db->tabelList);
    }

    public function test_batal_menghapus_kelima_buku_dan_mencatat_semua_baris(): void
    {
        $tabelListSebelum = $this->isiTahun2026();
        $db = $this->palsukanDb($tabelListSebelum);
        $db->tabelList['tktxn_saldoawalstocks'] = [...$this->barisStok('2026', 450), ...$this->barisStok('2027', 1200)];
        $db->tabelList['tktxn_saldoawalhutangs'][] = ['sah_year' => '2027', 'supp_id' => 'S1', 'sah_value' => 125, 'sah_value_top' => 0];
        $saldoAwalTercatatRows = [];
        Log::shouldReceive('info')->times(4)->andReturnUsing(function (string $pesan, array $konteksLog) use (&$saldoAwalTercatatRows) {
            $this->assertLessThanOrEqual(500, count($konteksLog['baris']));
            array_push($saldoAwalTercatatRows, ...$konteksLog['baris']);
        });

        $this->assertSame(1201, array_sum(TutupBukuTahunan::batal(2026)));

        $this->assertCount(1201, $saldoAwalTercatatRows);
        $this->assertSame($tabelListSebelum, $db->tabelList);
    }

    public function test_batal_ditolak_bila_saldo_awal_tahun_sesudahnya_ada(): void
    {
        $tabelList = ['tktxn_saldoawalakuns' => [['sa_year' => '2027', 'acc_id' => 'A']], 'tktxn_saldoawalstocks' => $this->barisStok('2028', 1)];
        $db = $this->palsukanDb($tabelList);
        Log::shouldReceive('info')->never();

        try {
            TutupBukuTahunan::batal(2026);
            $this->fail('Batal seharusnya ditolak.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Batalkan dulu tutup buku 2027', $e->getMessage());
        }
        $this->assertSame($tabelList, $db->tabelList);
    }

    /** Login tanpa DB: semua hak dijawab $boleh, kecuali hak lihat yang selalu boleh. */
    private function masukDenganHak(bool $boleh): void
    {
        $gate = new PenentuHak($this->app, fn () => auth()->user());
        $gate->before(fn ($user, string $hak) => $boleh || str_ends_with($hak, '.lihat'));
        $this->app->instance(KontrakGate::class, $gate);
        Gate::clearResolvedInstance(KontrakGate::class);
        $this->actingAs(new User);
        $this->travelTo('2027-01-05');
    }

    public function test_alur_layar_satu_klik_proses_lalu_batal(): void
    {
        Log::spy();
        $this->masukDenganHak(true);
        $db = $this->palsukanDb($tabelListSebelum = $this->isiTahun2026());
        $db->hasilSelect = $this->transaksiSupplier();

        $layar = Livewire::test('pages::transaksi.keuangan.tutup-buku.tutup-buku')
            ->assertSee('Belum diproses')->assertSeeHtml('$wire.proses()')->assertDontSeeHtml('$wire.batalTutupBuku()')->assertDontSeeHtml('--}}')
            ->call('proses')
            ->assertSee('Sudah diproses')->assertSee('termasuk koreksi manual')->assertSeeHtml('$wire.batalTutupBuku()')->assertDontSeeHtml('$wire.proses()');
        $this->assertCount(900, $db->tabelList['tktxn_saldoawalstocks']);

        $layar->call('batalTutupBuku')->assertSee('Belum diproses');
        $this->assertSame($tabelListSebelum, $db->tabelList);
    }

    public function test_tab_stok_mencatat_data_berubah_dan_tanpa_tombol(): void
    {
        $this->masukDenganHak(true);
        $this->palsukanDb([
            'immst_products' => $this->masterProduk(1),
            'tktxn_saldoawalstocks' => [...$this->barisStok('2027', 1)],
        ]);
        Livewire::test('pages::transaksi.keuangan.tutup-buku.tutup-buku-stok', ['tahun' => 2026])
            ->assertSee('Data berubah sesudah diproses')->assertDontSeeHtml('$wire.proses()')->assertDontSeeHtml('$wire.batalTutupBuku()');
    }

    public function test_tabel_akun_dan_supplier_menampilkan_saldo_tersimpan(): void
    {
        $this->masukDenganHak(true);
        $this->palsukanDb(['tktxn_saldoawalakuns' => [['sa_year' => '2027', 'acc_id' => '1.1A01']]]);
        Livewire::test('pages::transaksi.keuangan.tutup-buku.tutup-buku-akun', ['tahun' => 2026])
            ->set('saldoAkunRows', [[
                'accId' => '1.1A01', 'namaAkun' => 'KAS', 'sisiDebitKredit' => 'D', 'saldoAwal' => 1.0, 'debit' => 2.0, 'kredit' => 0.0,
                'saldoHitung' => 3.0, 'saldoTersimpan' => 987654.0, 'akunPenyeimbang' => false, 'saldoTampil' => 987654.0,
            ]])
            ->set('tahunDihitung', 2026)
            ->assertSee('987.654')->assertSee('tidak sama dengan yang tersimpan');

        $db = $this->palsukanDb([
            'immst_suppliers' => [['supp_id' => 'S1', 'supp_name' => 'PBF UJI']],
            'tktxn_saldoawalhutangs' => [['sah_year' => '2027', 'supp_id' => 'S1', 'sah_value' => 987654, 'sah_value_top' => 0]],
        ]);
        $db->hasilSelect = $this->transaksiSupplier();
        Livewire::test('pages::transaksi.keuangan.tutup-buku-supplier.tutup-buku-supplier', ['tahun' => 2026])
            ->assertSee('PBF UJI')->assertSee('987.654')->assertSee('Data berubah sesudah diproses');
    }

    public function test_halaman_induk_tampil(): void
    {
        $this->masukDenganHak(true);
        $this->palsukanDb([]);
        Livewire::test('pages::transaksi.keuangan.tutup-buku.tutup-buku')->assertSee('Belum diproses')
            ->call('setTab', 'stok')->assertSee('Cari produk')
            ->call('setTab', 'supplier')->assertSee('Jenis Supplier');
    }

    public function test_tanpa_hak_ubah_tombol_hilang_dan_aksi_ditolak(): void
    {
        $this->masukDenganHak(false);
        $db = $this->palsukanDb(['tktxn_saldoawalstocks' => $this->barisStok('2027', 2)]);

        Livewire::test('pages::transaksi.keuangan.tutup-buku.tutup-buku')
            ->assertSee('Sudah diproses')->assertDontSeeHtml('$wire.batalTutupBuku()')
            ->call('batalTutupBuku')->call('proses');

        $this->assertCount(2, $db->tabelList['tktxn_saldoawalstocks']);
        $this->assertSame([], $db->jejak);
    }
}
