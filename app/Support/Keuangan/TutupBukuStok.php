<?php

namespace App\Support\Keuangan;

use Illuminate\Support\Facades\DB;

/**
 * Tutup buku tahunan SALDO STOK ke TKTXN_SALDOAWALSTOCKS[NON] — meniru tutup buku Forms 6i
 * (dibuktikan di data lokal 2026-11-18, tutup 2024 & 2025: gudang 99,6%, apotek 98%, non-medis 100%;
 * sisanya mutasi yang berubah setelah tutup buku):
 *
 *   produk yang ikut : SEMUA produk master (aktif maupun tidak) — Forms 2026 = 2.840 = isi master
 *   SA_STOCKWH (T+1)  = SA_STOCKWH (T)  + Σ qty_d − Σ qty_k tahun T   (StokCabang, langsung tabel transaksi)
 *   SA_STOCKAPT (T+1) = SA_STOCKAPT (T) + Σ qty_d − Σ qty_k tahun T   (StokCabang; non-medis tak punya apotek)
 *   HPP_PRODUCT       = harga beli master (cost_price) SAAT tutup buku dijalankan (snapshot; 326 dari 327
 *                       beda HPP 2026 vs master sekarang = produk yang dibeli lagi di 2026). Batal lalu
 *                       proses ulang memakai harga master TERBARU, sehingga HPP di Laba Rugi T+1 ikut berubah.
 *
 * Proses & Batal selalu untuk SELURUH produk setahun (dijalankan TutupBukuTahunan).
 *
 * Nama tabel literal per jenis (keputusan user: auditor membaca SELECT dengan jelas).
 */
final class TutupBukuStok
{
    public const JENIS_MEDIS = 'medis';
    public const JENIS_NON_MEDIS = 'non-medis';

    private const TABEL = [
        self::JENIS_MEDIS => [
            'saldoAwal' => 'tktxn_saldoawalstocks',
            'produk'    => 'immst_products',
            'gudang'    => StokCabang::LOKASI_GUDANG,
            'apotek'    => StokCabang::LOKASI_APOTEK,
        ],
        self::JENIS_NON_MEDIS => [
            'saldoAwal' => 'tktxn_saldoawalstocksnon',
            'produk'    => 'immst_productsnon',
            'gudang'    => StokCabang::LOKASI_GUDANG_NON_MEDIS,
            'apotek'    => null,
        ],
    ];

    /**
     * Stok awal T+1 hasil hitungan mutasi tahun T, berdampingan dengan yang sudah tersimpan (null = belum ada baris).
     *
     * @return array<int, array{productId: string, namaProduk: string, aktif: bool,
     *   stokGudangAwal: float, mutasiGudang: float, stokGudangHitung: float, stokGudangTersimpan: ?float,
     *   stokApotekAwal: float, mutasiApotek: float, stokApotekHitung: float, stokApotekTersimpan: ?float, hpp: float}>
     */
    public static function hitungStokAwalBerikutnya(string $jenis, int $tahun): array
    {
        $tabelStok = self::TABEL[$jenis] ?? throw new \InvalidArgumentException("Jenis tidak dikenal: {$jenis}");
        $tahunDitutup = (string) $tahun;
        $tahunBerikutnya = (string) ($tahun + 1);

        $mutasiGudangPerProduk = StokCabang::mutasiPerProduk($tabelStok['gudang'], "{$tahunDitutup}-01-01", "{$tahunDitutup}-12-31");
        $mutasiApotekPerProduk = $tabelStok['apotek'] !== null
            ? StokCabang::mutasiPerProduk($tabelStok['apotek'], "{$tahunDitutup}-01-01", "{$tahunDitutup}-12-31")
            : [];

        $stokAwalPerProduk = DB::table($tabelStok['saldoAwal'])->where('sa_year', $tahunDitutup)
            ->get(['product_id', 'sa_stockwh', 'sa_stockapt'])->keyBy(fn ($row) => (string) $row->product_id);
        $stokTersimpanPerProduk = DB::table($tabelStok['saldoAwal'])->where('sa_year', $tahunBerikutnya)
            ->get(['product_id', 'sa_stockwh', 'sa_stockapt', 'hpp_product'])->keyBy(fn ($row) => (string) $row->product_id);

        return DB::table($tabelStok['produk'])->orderBy('product_name')
            ->get(['product_id', 'product_name', 'cost_price', 'active_status'])
            ->map(function ($rowProduk) use ($stokAwalPerProduk, $stokTersimpanPerProduk, $mutasiGudangPerProduk, $mutasiApotekPerProduk) {
                $productId = (string) $rowProduk->product_id;
                $rowStokAwal = $stokAwalPerProduk[$productId] ?? null;
                $rowTersimpan = $stokTersimpanPerProduk[$productId] ?? null;
                $stokGudangAwal = (float) ($rowStokAwal->sa_stockwh ?? 0);
                $stokApotekAwal = (float) ($rowStokAwal->sa_stockapt ?? 0);
                $mutasiGudang = (float) ($mutasiGudangPerProduk[$productId] ?? 0);
                $mutasiApotek = (float) ($mutasiApotekPerProduk[$productId] ?? 0);

                return [
                    'productId' => $productId,
                    'namaProduk' => (string) ($rowProduk->product_name ?? ''),
                    'aktif' => (string) ($rowProduk->active_status ?? '') === '1',
                    'stokGudangAwal' => $stokGudangAwal,
                    'mutasiGudang' => $mutasiGudang,
                    'stokGudangHitung' => $stokGudangAwal + $mutasiGudang,
                    'stokGudangTersimpan' => $rowTersimpan !== null ? (float) $rowTersimpan->sa_stockwh : null,
                    'stokApotekAwal' => $stokApotekAwal,
                    'mutasiApotek' => $mutasiApotek,
                    'stokApotekHitung' => $stokApotekAwal + $mutasiApotek,
                    'stokApotekTersimpan' => $rowTersimpan !== null ? (float) ($rowTersimpan->sa_stockapt ?? 0) : null,
                    // sudah diproses → HPP tersimpan; belum → harga master sekarang
                    'hpp' => (float) ($rowTersimpan !== null ? ($rowTersimpan->hpp_product ?? 0) : ($rowProduk->cost_price ?? 0)),
                ];
            })->all();
    }

    public static function sama(?float $stokTersimpan, ?float $stokHitung): bool
    {
        return $stokTersimpan !== null && $stokHitung !== null && abs($stokTersimpan - $stokHitung) < 0.001;
    }

    /**
     * Jumlah produk yang qty tersimpannya tidak sama dengan hitungan. Produk tanpa baris dianggap tersimpan 0
     * (produk master baru yang belum bermutasi tidak ikut terhitung).
     */
    public static function jumlahStokBerbeda(array $rows): int
    {
        return count(array_filter($rows, fn ($row) => !self::sama($row['stokGudangTersimpan'] ?? 0.0, $row['stokGudangHitung'])
            || !self::sama($row['stokApotekTersimpan'] ?? 0.0, $row['stokApotekHitung'])));
    }

    /** Jumlah baris saldo awal milik $tahunSaldoAwal. */
    public static function jumlahStokAwalTersimpan(string $jenis, int $tahunSaldoAwal): int
    {
        return DB::table(self::tabelSaldoAwal($jenis))->where('sa_year', (string) $tahunSaldoAwal)->count();
    }

    /**
     * Baris saldo awal T+1 siap tulis (ditulis oleh TutupBukuTahunan).
     *
     * @return list<array<string, mixed>>
     */
    public static function barisSaldoAwal(string $jenis, int $tahun): array
    {
        return array_map(fn ($row) => [
            'sa_year' => (string) ($tahun + 1),
            'product_id' => $row['productId'],
            'sa_stockwh' => $row['stokGudangHitung'],
            'sa_stockapt' => $row['stokApotekHitung'],
            'hpp_product' => $row['hpp'],
        ], self::hitungStokAwalBerikutnya($jenis, $tahun));
    }

    private static function tabelSaldoAwal(string $jenis): string
    {
        return self::TABEL[$jenis]['saldoAwal'] ?? throw new \InvalidArgumentException("Jenis tidak dikenal: {$jenis}");
    }
}
