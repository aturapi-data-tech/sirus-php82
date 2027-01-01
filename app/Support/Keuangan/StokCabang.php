<?php

namespace App\Support\Keuangan;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * KATALOG MUTASI STOK, dibaca LANGSUNG dari tabel transaksi (keputusan user 2027-01-01: tanpa view). Satu-satunya sumber
 * mutasi stok di web: tutup buku, Kartu Stok, cek saldo (StockBalanceTrait), batal penerimaan, analisa perputaran.
 * Diturunkan dari DDL TKVIEW_IOSTOCKWHS / TKVIEW_IOSTOCKAPTS / TKVIEW_IOSTOCKWHSNON, yang kini hanya dipakai form 6i.
 *
 * Tabel transaksi stok baru: tambah satu cabang di sini; view hanya bila form 6i juga perlu melihatnya.
 * Tiap cabang = satu SELECT sendiri (tanpa UNION, lihat Jurnal::sqlCabang):
 *   kode  : kode mutasi yang tampil di Kartu Stok (sama dengan txn_status view 6i)
 *   jenis : nama mutasi   arah : 'masuk' | 'keluar'   qty / tanggal / nomor : kolom jumlah, tanggal, nomor transaksi
 *   from  : tabel header hd + detail dt               where : syarat transaksi yang sah
 *
 * Semua rentang tanggal inklusif 'YYYY-MM-DD'; $sampai null = tanpa batas akhir.
 * $productIdList null = semua barang; array kosong = tidak ada barang (hasil kosong).
 */
final class StokCabang
{
    public const LOKASI_GUDANG = 'gudang';
    public const LOKASI_APOTEK = 'apotek';
    public const LOKASI_GUDANG_NON_MEDIS = 'gudang-non-medis';

    /** @return list<array{kode: string, jenis: string, arah: string, qty: string, tanggal: string, nomor: string, from: string, where: string}> */
    public static function cabangList(string $lokasi): array
    {
        return match ($lokasi) {
            self::LOKASI_GUDANG => [
                ['kode' => 'RCV', 'jenis' => 'Penerimaan PBF', 'arah' => 'masuk', 'qty' => 'dt.qty', 'tanggal' => 'hd.rcv_date', 'nomor' => 'hd.rcv_no',
                    'from' => 'imtxn_receivehdrs hd join imtxn_receivedtls dt on dt.rcv_no = hd.rcv_no', 'where' => "hd.rcv_status not in ('A','F')"],
                ['kode' => 'TRF_IN', 'jenis' => 'Transfer masuk', 'arah' => 'masuk', 'qty' => 'dt.qty', 'tanggal' => 'hd.trf_date', 'nomor' => 'hd.trf_no',
                    'from' => 'imtxn_trfhdrs hd join imtxn_trfdtls dt on dt.trf_no = hd.trf_no', 'where' => "hd.trf_status = 'L' and hd.sl_codeto = '04'"],
                ['kode' => 'TRF_OUT', 'jenis' => 'Transfer keluar', 'arah' => 'keluar', 'qty' => 'dt.qty', 'tanggal' => 'hd.trf_date', 'nomor' => 'hd.trf_no',
                    'from' => 'imtxn_trfhdrs hd join imtxn_trfdtls dt on dt.trf_no = hd.trf_no', 'where' => "hd.trf_status = 'L' and hd.sl_codefrom = '04'"],
                ['kode' => 'RTN', 'jenis' => 'Retur ke PBF', 'arah' => 'keluar', 'qty' => 'dt.qty', 'tanggal' => 'hd.rtnrcv_date', 'nomor' => 'hd.rcv_no',
                    'from' => 'imtxn_rtnrcvhdrs hd join imtxn_rtnrcvdtls dt on dt.rcv_no = hd.rcv_no', 'where' => "hd.rtnrcv_status not in ('A','F')"],
                ['kode' => 'B', 'jenis' => 'Beban gudang', 'arah' => 'keluar', 'qty' => 'dt.qty', 'tanggal' => 'hd.beban_date', 'nomor' => 'hd.beban_no',
                    'from' => 'imtxn_bebanwhhdrs hd join imtxn_bebanwhdtls dt on dt.beban_no = hd.beban_no', 'where' => "hd.beban_status = 'L'"],
                ['kode' => 'SOD', 'jenis' => 'Opname tambah', 'arah' => 'masuk', 'qty' => 'dt.so_d', 'tanggal' => 'dt.so_date', 'nomor' => 'dt.so_no', 'from' => 'tktxn_sowhs dt', 'where' => 'nvl(dt.so_d,0) <> 0'],
                ['kode' => 'SOK', 'jenis' => 'Opname kurang', 'arah' => 'keluar', 'qty' => 'dt.so_k', 'tanggal' => 'dt.so_date', 'nomor' => 'dt.so_no', 'from' => 'tktxn_sowhs dt', 'where' => 'nvl(dt.so_k,0) <> 0'],
            ],
            self::LOKASI_APOTEK => [
                ['kode' => 'RJ', 'jenis' => 'Obat Rawat Jalan', 'arah' => 'keluar', 'qty' => 'dt.qty', 'tanggal' => 'hd.rj_date', 'nomor' => 'hd.rj_no',
                    'from' => 'rstxn_rjhdrs hd join rstxn_rjobats dt on dt.rj_no = hd.rj_no', 'where' => "hd.rj_status = 'L'"],
                ['kode' => 'UGD', 'jenis' => 'Obat UGD', 'arah' => 'keluar', 'qty' => 'dt.qty', 'tanggal' => 'hd.rj_date', 'nomor' => 'hd.rj_no',
                    'from' => 'rstxn_ugdhdrs hd join rstxn_ugdobats dt on dt.rj_no = hd.rj_no', 'where' => "hd.rj_status = 'L'"],
                ['kode' => 'R', 'jenis' => 'Resep / penjualan', 'arah' => 'keluar', 'qty' => 'dt.qty', 'tanggal' => 'hd.sls_date', 'nomor' => 'hd.sls_no',
                    'from' => 'imtxn_slshdrs hd join imtxn_slsdtls dt on dt.sls_no = hd.sls_no', 'where' => "hd.status = 'L'"],
                ['kode' => 'RTN', 'jenis' => 'Retur penjualan', 'arah' => 'masuk', 'qty' => 'dt.qty', 'tanggal' => 'hd.rtn_date', 'nomor' => 'hd.rtn_no',
                    'from' => 'imtxn_rtnhdrs hd join imtxn_rtndtls dt on dt.rtn_no = hd.rtn_no', 'where' => "hd.rtn_status = 'L'"],
                ['kode' => 'TRF_I', 'jenis' => 'Transfer masuk', 'arah' => 'masuk', 'qty' => 'dt.qty', 'tanggal' => 'hd.trf_date', 'nomor' => 'hd.trf_no',
                    'from' => 'imtxn_trfhdrs hd join imtxn_trfdtls dt on dt.trf_no = hd.trf_no', 'where' => "hd.trf_status = 'L' and hd.sl_codeto = '02'"],
                ['kode' => 'TRF_O', 'jenis' => 'Transfer keluar', 'arah' => 'keluar', 'qty' => 'dt.qty', 'tanggal' => 'hd.trf_date', 'nomor' => 'hd.trf_no',
                    'from' => 'imtxn_trfhdrs hd join imtxn_trfdtls dt on dt.trf_no = hd.trf_no', 'where' => "hd.trf_status = 'L' and hd.sl_codefrom = '02'"],
                ['kode' => 'B', 'jenis' => 'Beban apotek', 'arah' => 'keluar', 'qty' => 'dt.qty', 'tanggal' => 'hd.beban_date', 'nomor' => 'hd.beban_no',
                    'from' => 'imtxn_bebanhdrs hd join imtxn_bebandtls dt on dt.beban_no = hd.beban_no', 'where' => "hd.beban_status = 'L'"],
                ['kode' => 'SOD', 'jenis' => 'Opname tambah', 'arah' => 'masuk', 'qty' => 'dt.so_d', 'tanggal' => 'dt.so_date', 'nomor' => 'dt.so_no', 'from' => 'tktxn_soapts dt', 'where' => 'nvl(dt.so_d,0) <> 0'],
                ['kode' => 'SOK', 'jenis' => 'Opname kurang', 'arah' => 'keluar', 'qty' => 'dt.so_k', 'tanggal' => 'dt.so_date', 'nomor' => 'dt.so_no', 'from' => 'tktxn_soapts dt', 'where' => 'nvl(dt.so_k,0) <> 0'],
            ],
            self::LOKASI_GUDANG_NON_MEDIS => [
                ['kode' => 'RCV', 'jenis' => 'Penerimaan non-medis', 'arah' => 'masuk', 'qty' => 'dt.qty', 'tanggal' => 'hd.rcv_date', 'nomor' => 'hd.rcv_no',
                    'from' => 'imtxn_receivehdrsnon hd join imtxn_receivedtlsnon dt on dt.rcv_no = hd.rcv_no', 'where' => "hd.rcv_status not in ('A','F')"],
                ['kode' => 'TRF_IN', 'jenis' => 'Transfer masuk', 'arah' => 'masuk', 'qty' => 'dt.qty', 'tanggal' => 'hd.trf_date', 'nomor' => 'hd.trf_no',
                    'from' => 'imtxn_trfhdrnonmedes hd join imtxn_trfdtlnonmedes dt on dt.trf_no = hd.trf_no', 'where' => "hd.trf_status = 'L' and hd.sl_codeto = '04'"],
                ['kode' => 'TRF_OUT', 'jenis' => 'Transfer keluar', 'arah' => 'keluar', 'qty' => 'dt.qty', 'tanggal' => 'hd.trf_date', 'nomor' => 'hd.trf_no',
                    'from' => 'imtxn_trfhdrnonmedes hd join imtxn_trfdtlnonmedes dt on dt.trf_no = hd.trf_no', 'where' => "hd.trf_status = 'L' and hd.sl_codefrom = '04'"],
                ['kode' => 'SOD', 'jenis' => 'Opname tambah', 'arah' => 'masuk', 'qty' => 'dt.so_d', 'tanggal' => 'dt.so_date', 'nomor' => 'dt.so_no', 'from' => 'tktxn_sowhsnon dt', 'where' => 'nvl(dt.so_d,0) <> 0'],
                ['kode' => 'SOK', 'jenis' => 'Opname kurang', 'arah' => 'keluar', 'qty' => 'dt.so_k', 'tanggal' => 'dt.so_date', 'nomor' => 'dt.so_no', 'from' => 'tktxn_sowhsnon dt', 'where' => 'nvl(dt.so_k,0) <> 0'],
            ],
        };
    }

    /**
     * Mutasi bersih (masuk − keluar) per barang.
     *
     * @return array<string, float> product_id => qty; barang tanpa mutasi tidak ada di hasil
     */
    public static function mutasiPerProduk(string $lokasi, string $dari, ?string $sampai, ?array $productIdList = null): array
    {
        return array_map(
            fn (array $mutasi) => round($mutasi['masuk'] - $mutasi['keluar'], 6),
            self::masukKeluarPerProduk($lokasi, $dari, $sampai, $productIdList),
        );
    }

    /** @return array<string, array{masuk: float, keluar: float}> product_id => jumlah; barang tanpa mutasi tidak ada di hasil */
    public static function masukKeluarPerProduk(string $lokasi, string $dari, ?string $sampai, ?array $productIdList = null): array
    {
        $masukKeluarPerProduk = [];
        foreach (self::cabangList($lokasi) as $cabang) {
            foreach (self::barisCabang($cabang, 'dt.product_id', '', $dari, $sampai, $productIdList) as $row) {
                $productId = (string) $row->product_id;
                $masukKeluarPerProduk[$productId] ??= ['masuk' => 0.0, 'keluar' => 0.0];
                $masukKeluarPerProduk[$productId][$cabang['arah']] += (float) $row->total_qty;
            }
        }

        return array_map(fn (array $mutasi) => array_map(self::bulatkan(...), $mutasi), $masukKeluarPerProduk);
    }

    /**
     * Masuk & keluar per barang per bulan, urut bulan. keluar_terakhir = waktu mutasi keluar (qty > 0) terakhir di bulan itu.
     *
     * @return Collection<int, object{product_id: string, bulan_kode: string, masuk: float, keluar: float, keluar_terakhir: ?string}> bulan_kode = 'YYYYMM'
     */
    public static function mutasiBulanan(string $lokasi, string $dari, ?string $sampai, ?array $productIdList = null): Collection
    {
        $mutasiBulananList = [];
        foreach (self::cabangList($lokasi) as $cabang) {
            $bulanKode = "to_char({$cabang['tanggal']},'YYYYMM')";
            $terakhir = "to_char(max(case when nvl({$cabang['qty']},0) > 0 then {$cabang['tanggal']} end),'YYYY-MM-DD HH24:MI:SS')";
            foreach (self::barisCabang($cabang, "dt.product_id, {$bulanKode}", "{$bulanKode} bulan_kode, {$terakhir} terakhir,", $dari, $sampai, $productIdList) as $row) {
                $mutasiBulanan = $mutasiBulananList["{$row->bulan_kode}|{$row->product_id}"] ??= (object) [
                    'product_id' => (string) $row->product_id, 'bulan_kode' => (string) $row->bulan_kode,
                    'masuk' => 0.0, 'keluar' => 0.0, 'keluar_terakhir' => null,
                ];
                $mutasiBulanan->{$cabang['arah']} = self::bulatkan($mutasiBulanan->{$cabang['arah']} + (float) $row->total_qty);
                if ($cabang['arah'] === 'keluar') {
                    $mutasiBulanan->keluar_terakhir = max($mutasiBulanan->keluar_terakhir, $row->terakhir);
                }
            }
        }
        ksort($mutasiBulananList, SORT_STRING);

        return collect(array_values($mutasiBulananList));
    }

    /**
     * Rincian mutasi per transaksi, urut waktu lalu nomor lalu kode (urutan saldo berjalan Kartu Stok).
     *
     * @return Collection<int, object{product_id: string, txn_date: string, txn_date_display: string, txn_no: string, txn_status: string, qty_d: float, qty_k: float}>
     */
    public static function barisMutasi(string $lokasi, array $productIdList, string $dari, ?string $sampai): Collection
    {
        $mutasiList = [];
        foreach (self::cabangList($lokasi) as $cabang) {
            $tanggalNomor = "to_char({$cabang['tanggal']},'YYYY-MM-DD HH24:MI:SS') txn_date, to_char({$cabang['tanggal']},'dd/mm/yyyy hh24:mi:ss') txn_date_display, {$cabang['nomor']} txn_no,";
            foreach (self::barisCabang($cabang, "dt.product_id, {$cabang['tanggal']}, {$cabang['nomor']}", $tanggalNomor, $dari, $sampai, $productIdList) as $row) {
                $mutasiList[] = (object) [
                    'product_id' => (string) $row->product_id,
                    'txn_date' => (string) $row->txn_date,
                    'txn_date_display' => (string) $row->txn_date_display,
                    'txn_no' => (string) $row->txn_no,
                    'txn_status' => $cabang['kode'],
                    'qty_d' => $cabang['arah'] === 'masuk' ? (float) $row->total_qty : 0.0,
                    'qty_k' => $cabang['arah'] === 'keluar' ? (float) $row->total_qty : 0.0,
                ];
            }
        }
        usort($mutasiList, fn (object $mutasi, object $pembanding) => [$mutasi->txn_date, (float) $mutasi->txn_no, $mutasi->txn_status]
            <=> [$pembanding->txn_date, (float) $pembanding->txn_no, $pembanding->txn_status]);

        return collect($mutasiList);
    }

    /**
     * SELECT satu cabang, dijumlah per $kelompok; nomor barang dipecah per 1000 (batas IN Oracle).
     *
     * @return list<object> product_id, total_qty, dan kolom tambahan
     */
    private static function barisCabang(array $cabang, string $kelompok, string $kolomTambahan, string $dari, ?string $sampai, ?array $productIdList): array
    {
        $sql = "select dt.product_id, {$kolomTambahan} sum(nvl({$cabang['qty']},0)) total_qty from {$cabang['from']}"
            . " where {$cabang['where']} and {$cabang['tanggal']} >= TO_DATE(?,'YYYY-MM-DD')"
            . ($sampai !== null ? " and {$cabang['tanggal']} < TO_DATE(?,'YYYY-MM-DD') + 1" : '');
        $bindingTanggal = $sampai !== null ? [$dari, $sampai] : [$dari];

        if ($productIdList === null) {
            return DB::select("{$sql} group by {$kelompok}", $bindingTanggal);
        }

        $rows = [];
        foreach (array_chunk($productIdList, 1000) as $productIdPotongan) {
            $tandaTanya = implode(',', array_fill(0, count($productIdPotongan), '?'));
            array_push($rows, ...DB::select("{$sql} and dt.product_id in ({$tandaTanya}) group by {$kelompok}", [...$bindingTanggal, ...$productIdPotongan]));
        }

        return $rows;
    }

    /** Qty boleh desimal; buang sisa float (mis. -33,19999999999993) supaya tidak ikut tersimpan. */
    private static function bulatkan(float $qty): float
    {
        return round($qty, 6);
    }
}
