<?php

namespace Tests\Unit;

use App\Support\Keuangan\StokCabang;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Penjaga katalog mutasi stok tutup buku. Facade DB dipalsukan: tidak ada koneksi database. */
class StokCabangTest extends TestCase
{
    private const LOKASI_LIST = [StokCabang::LOKASI_GUDANG, StokCabang::LOKASI_APOTEK, StokCabang::LOKASI_GUDANG_NON_MEDIS];

    public function test_tiap_cabang_lengkap_dan_langsung_ke_tabel_transaksi(): void
    {
        foreach (self::LOKASI_LIST as $lokasi) {
            foreach (StokCabang::cabangList($lokasi) as $cabang) {
                $this->assertSame(['kode', 'jenis', 'arah', 'qty', 'tanggal', 'nomor', 'from', 'where'], array_keys($cabang));
                $this->assertContains($cabang['arah'], ['masuk', 'keluar'], "{$lokasi}: {$cabang['jenis']}");
                $this->assertStringNotContainsStringIgnoringCase('view', $cabang['from'], "{$lokasi}: {$cabang['jenis']}");
                $this->assertStringNotContainsString('?', implode(' ', $cabang), "{$lokasi}: {$cabang['jenis']}");
            }
        }
    }

    public function test_mutasi_adalah_masuk_dikurangi_keluar_tanpa_sisa_pembulatan(): void
    {
        $sqlList = [];
        DB::shouldReceive('select')->andReturnUsing(function (string $sql, array $bindingList) use (&$sqlList) {
            $sqlList[] = $sql;
            $this->assertSame(['2026-01-01', '2026-12-31'], $bindingList);

            return match (true) {
                str_contains($sql, 'imtxn_receivehdrsnon') => [(object) ['product_id' => 'P1', 'total_qty' => '0.3']],
                str_contains($sql, 'sl_codefrom') => [(object) ['product_id' => 'P1', 'total_qty' => '0.1'], (object) ['product_id' => 'P2', 'total_qty' => '4']],
                default => [],
            };
        });

        $this->assertSame(['P1' => 0.2, 'P2' => -4.0], StokCabang::mutasiPerProduk(StokCabang::LOKASI_GUDANG_NON_MEDIS, '2026-01-01', '2026-12-31'));
        $this->assertCount(5, $sqlList);
        $this->assertStringNotContainsStringIgnoringCase('union', implode(' ', $sqlList));
    }

    public function test_rincian_mutasi_urut_waktu_nomor_kode(): void
    {
        DB::shouldReceive('select')->andReturnUsing(fn (string $sql, array $bindingList) => match (true) {
            str_contains($sql, 'imtxn_receivehdrs ') => [
                (object) ['product_id' => 'P1', 'txn_date' => '2026-02-01 08:00:00', 'txn_date_display' => '01/02/2026 08:00:00', 'txn_no' => '10', 'total_qty' => '5'],
                (object) ['product_id' => 'P1', 'txn_date' => '2026-02-01 08:00:00', 'txn_date_display' => '01/02/2026 08:00:00', 'txn_no' => '9', 'total_qty' => '7'],
            ],
            str_contains($sql, 'dt.so_k') => [
                (object) ['product_id' => 'P1', 'txn_date' => '2026-01-05 00:00:00', 'txn_date_display' => '05/01/2026 00:00:00', 'txn_no' => '99', 'total_qty' => '2'],
            ],
            default => [],
        });

        $mutasiList = StokCabang::barisMutasi(StokCabang::LOKASI_GUDANG, ['P1'], '2026-01-01', '2026-12-31');

        $this->assertSame(['SOK', 'RCV', 'RCV'], $mutasiList->pluck('txn_status')->all());
        $this->assertSame(['99', '9', '10'], $mutasiList->pluck('txn_no')->all());
        $this->assertSame([2.0, 0.0, 0.0], $mutasiList->pluck('qty_k')->all());
        $this->assertSame([0.0, 7.0, 5.0], $mutasiList->pluck('qty_d')->all());
    }

    /** Daftar barang kosong berarti tidak ada barang, bukan semua barang; lebih dari 1000 barang dipecah (batas IN Oracle). */
    public function test_daftar_barang_kosong_tidak_query_dan_banyak_barang_dipecah(): void
    {
        $jumlahQuery = 0;
        DB::shouldReceive('select')->andReturnUsing(function () use (&$jumlahQuery) {
            $jumlahQuery++;

            return [];
        });

        $this->assertSame([], StokCabang::masukKeluarPerProduk(StokCabang::LOKASI_GUDANG_NON_MEDIS, '2026-01-01', '2026-12-31', []));
        $this->assertSame(0, $jumlahQuery);

        StokCabang::masukKeluarPerProduk(StokCabang::LOKASI_GUDANG_NON_MEDIS, '2026-01-01', '2026-12-31', range(1, 1500));
        $this->assertSame(10, $jumlahQuery);
    }

    /** Keputusan user 2027-01-01: kode web tidak membaca view stok & nota 6i. Nama view hanya boleh ada di komentar. */
    public function test_kode_web_tidak_membaca_view_stok_dan_nota(): void
    {
        foreach ([app_path(), resource_path('views')] as $folder) {
            foreach (\Illuminate\Support\Facades\File::allFiles($folder) as $berkas) {
                $isi = $berkas->getContents();
                if (stripos($isi, 'tkview_iostock') === false && stripos($isi, 'tkview_rcvhdrs') === false) {
                    continue;
                }
                $this->assertDoesNotMatchRegularExpression('/[\'"]\s*tkview_(iostock|rcvhdrs)|\b(from|join)\s+tkview_(iostock|rcvhdrs)/i', $isi, $berkas->getRelativePathname());
            }
        }
    }
}
