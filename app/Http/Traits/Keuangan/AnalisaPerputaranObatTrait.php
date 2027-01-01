<?php

namespace App\Http\Traits\Keuangan;

use App\Support\Keuangan\StokCabang;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Analisa perputaran obat — FAST / SLOW / DEAD moving.
 *
 * Sumber data = LEDGER stok, sama dengan Kartu Stock. JANGAN pakai kolom snapshot
 * IMMST_PRODUCTS.STOCK_* — kolom itu tidak punya dimensi waktu.
 *
 * Master barang & saldo awal tiap lokasi ditulis TERPISAH dengan nama tabel LITERAL (pola sama dengan
 * PiutangPasienTrait) supaya programmer yang mengaudit SELECT tidak perlu menelusuri helper. Mutasi stok dibaca
 * langsung dari tabel transaksi lewat StokCabang (tanpa view), lalu digabung & diklasifikasi di PHP:
 *
 *   perputaranGudangMedis()    immst_products    · StokCabang · tktxn_saldoawalstocks(sa_stockwh)    · limit_stockwh
 *   perputaranApotekMedis()    immst_products    · StokCabang · tktxn_saldoawalstocks(sa_stockapt)   · limit_stock
 *   perputaranGudangNonMedis() immst_productsnon · StokCabang · tktxn_saldoawalstocksnon(sa_stockwh) · limit_stockwh
 *
 * Klasifikasi memakai **jumlah bulan yang ada pemakaian** dalam periode, bukan
 * sekadar total qty — barang mahal yang keluar sekali setahun tetap SLOW:
 *   DEAD : tidak ada pemakaian sama sekali sepanjang periode
 *   FAST : persen bulan aktif ≥ ambang (default 70% panjang periode)
 *   SLOW : sisanya (ada pemakaian, tapi belum memenuhi ambang fast)
 *
 * "Ambang fast" = berapa persen bulan dalam periode yang HARUS ada pemakaian.
 * Contoh: periode 12 bulan, ambang 70% → butuh pemakaian di ≥ 9 bulan berbeda.
 *
 * Kolom bantu untuk menentukan mana yang krusial diperiksa lebih dulu:
 *   persenAktif   → kolom `persen_aktif`, bulan aktif dibagi panjang periode
 *   cakupanBulan  → kolom `cakupan_bulan`, stok ÷ rata-rata pemakaian per bulan
 *                   (NULL bila tidak ada pemakaian sama sekali)
 *   limitStok     → kolom `limit_stok`, batas minimum dari master obat
 *
 * Agregasi per bulan dikerjakan Oracle per tabel transaksi; hasilnya (satu baris per barang) disaring, diurut,
 * dan dipaginasi di PHP.
 */
trait AnalisaPerputaranObatTrait
{
    /** Ambang default: minimal 70% bulan dalam periode ada pemakaian → FAST. */
    public const AMBANG_FAST_DEFAULT = 70;

    /** Panjang periode default (bulan ke belakang, termasuk bulan berjalan). */
    public const PERIODE_BULAN_DEFAULT = 12;

    /** Kombinasi kategori|lokasi yang punya ledger — di luar ini ditolak, bukan ditebak. */
    public const LOKASI_DIDUKUNG = ['medis|04', 'medis|02', 'nonmedis|04'];

    /* ═══════════════════════════════════════════════════════════════
     | Periode & ambang
     ═══════════════════════════════════════════════════════════════ */

    /** Awal periode = awal bulan, N bulan ke belakang termasuk bulan berjalan. */
    protected function perputaranAwalPeriode(int $bulanPeriode): Carbon
    {
        return Carbon::now()->startOfMonth()->subMonths(max(1, $bulanPeriode) - 1);
    }

    protected function perputaranAkhirPeriode(): Carbon
    {
        return Carbon::now()->endOfMonth();
    }

    /** Minimal jumlah bulan aktif supaya sebuah produk dianggap FAST. */
    protected function perputaranMinimalBulanFast(int $bulanPeriode, int $ambangFastPersen): int
    {
        $minimalBulan = (int) ceil(max(1, $bulanPeriode) * max(1, $ambangFastPersen) / 100);

        return max(1, $minimalBulan);
    }

    /* ═══════════════════════════════════════════════════════════════
     | Query per lokasi — nama tabel ditulis literal
     ═══════════════════════════════════════════════════════════════ */

    /**
     * GUDANG MEDIS — immst_products + tktxn_saldoawalstocks.sa_stockwh + mutasi StokCabang.
     */
    protected function perputaranGudangMedis(int $bulanPeriode, int $ambangFastPersen, string $keyword, ?string $productId = null): Collection
    {
        $tahunBerjalan = Carbon::now()->format('Y');

        $query = DB::table('immst_products as p')
            ->leftJoin('tktxn_saldoawalstocks as s', function ($join) use ($tahunBerjalan) {
                $join->on('s.product_id', '=', 'p.product_id')
                    ->whereRaw("s.sa_year = '{$tahunBerjalan}'");
            })
            ->whereRaw("p.active_status = '1'")
            ->when($productId !== null, fn ($query) => $query->where('p.product_id', $productId))
            ->orderBy('p.product_name')->orderBy('p.product_id')
            ->selectRaw('p.product_id, p.product_name, p.uom_id, NVL(p.cost_price,0) as cost_price,
                NVL(p.limit_stockwh,0) as limit_stok, NVL(s.sa_stockwh,0) as saldo_awal');
        $this->perputaranTerapkanPencarian($query, $keyword);

        return $this->perputaranKlasifikasikan($query->get(), StokCabang::LOKASI_GUDANG, $bulanPeriode, $ambangFastPersen, $productId);
    }

    /**
     * APOTEK MEDIS — immst_products + tktxn_saldoawalstocks.sa_stockapt + mutasi StokCabang.
     * Batas minimum apotek memakai kolom limit_stock (bukan limit_stockwh).
     */
    protected function perputaranApotekMedis(int $bulanPeriode, int $ambangFastPersen, string $keyword, ?string $productId = null): Collection
    {
        $tahunBerjalan = Carbon::now()->format('Y');

        $query = DB::table('immst_products as p')
            ->leftJoin('tktxn_saldoawalstocks as s', function ($join) use ($tahunBerjalan) {
                $join->on('s.product_id', '=', 'p.product_id')
                    ->whereRaw("s.sa_year = '{$tahunBerjalan}'");
            })
            ->whereRaw("p.active_status = '1'")
            ->when($productId !== null, fn ($query) => $query->where('p.product_id', $productId))
            ->orderBy('p.product_name')->orderBy('p.product_id')
            ->selectRaw('p.product_id, p.product_name, p.uom_id, NVL(p.cost_price,0) as cost_price,
                NVL(p.limit_stock,0) as limit_stok, NVL(s.sa_stockapt,0) as saldo_awal');
        $this->perputaranTerapkanPencarian($query, $keyword);

        return $this->perputaranKlasifikasikan($query->get(), StokCabang::LOKASI_APOTEK, $bulanPeriode, $ambangFastPersen, $productId);
    }

    /**
     * GUDANG NON-MEDIS — immst_productsnon + tktxn_saldoawalstocksnon.sa_stockwh + mutasi StokCabang.
     * Master non-medis tabelnya SENDIRI; menjoin ke immst_products menghasilkan
     * angka yang kelihatan wajar tapi salah pasangan produknya.
     */
    protected function perputaranGudangNonMedis(int $bulanPeriode, int $ambangFastPersen, string $keyword, ?string $productId = null): Collection
    {
        $tahunBerjalan = Carbon::now()->format('Y');

        $query = DB::table('immst_productsnon as p')
            ->leftJoin('tktxn_saldoawalstocksnon as s', function ($join) use ($tahunBerjalan) {
                $join->on('s.product_id', '=', 'p.product_id')
                    ->whereRaw("s.sa_year = '{$tahunBerjalan}'");
            })
            ->whereRaw("p.active_status = '1'")
            ->when($productId !== null, fn ($query) => $query->where('p.product_id', $productId))
            ->orderBy('p.product_name')->orderBy('p.product_id')
            ->selectRaw('p.product_id, p.product_name, p.uom_id, NVL(p.cost_price,0) as cost_price,
                NVL(p.limit_stockwh,0) as limit_stok, NVL(s.sa_stockwh,0) as saldo_awal');
        $this->perputaranTerapkanPencarian($query, $keyword);

        return $this->perputaranKlasifikasikan($query->get(), StokCabang::LOKASI_GUDANG_NON_MEDIS, $bulanPeriode, $ambangFastPersen, $productId);
    }

    /**
     * Gabungkan barang + mutasi bulanan, lalu hitung saldo, pemakaian, cakupan, dan kelas FAST / SLOW / DEAD.
     * Saldo memakai mutasi tahun berjalan; pemakaian memakai mutasi dalam periode.
     */
    protected function perputaranKlasifikasikan(Collection $produkRows, string $lokasiStok, int $bulanPeriode, int $ambangFastPersen, ?string $productId): Collection
    {
        $tahunBerjalan = Carbon::now()->format('Y');
        $bulanAwalPeriode = $this->perputaranAwalPeriode($bulanPeriode)->format('Ym');
        $bulanAkhirPeriode = $this->perputaranAkhirPeriode()->format('Ym');
        $minimalBulanFast = $this->perputaranMinimalBulanFast($bulanPeriode, $ambangFastPersen);
        $hariIni = Carbon::today();

        $mutasiBulananPerProduk = StokCabang::mutasiBulanan(
            $lokasiStok,
            min($this->perputaranAwalPeriode($bulanPeriode)->format('Y-m-d'), "{$tahunBerjalan}-01-01"),
            "{$tahunBerjalan}-12-31",
            $productId !== null ? [$productId] : null,
        )->groupBy('product_id');

        return $produkRows->map(function (object $row) use ($mutasiBulananPerProduk, $tahunBerjalan, $bulanAwalPeriode, $bulanAkhirPeriode, $minimalBulanFast, $bulanPeriode, $hariIni) {
            $mutasiBulananList = $mutasiBulananPerProduk->get($row->product_id, collect());
            $mutasiTahunBerjalan = $mutasiBulananList->filter(fn (object $mutasi) => str_starts_with($mutasi->bulan_kode, $tahunBerjalan));
            $pemakaianPeriode = $mutasiBulananList->whereBetween('bulan_kode', [$bulanAwalPeriode, $bulanAkhirPeriode]);

            $saldoAkhir = round((float) $row->saldo_awal + $mutasiTahunBerjalan->sum('masuk') - $mutasiTahunBerjalan->sum('keluar'), 6);
            $keluar = round($pemakaianPeriode->sum('keluar'), 6);
            $bulanAktif = $pemakaianPeriode->whereNotNull('keluar_terakhir')->count();
            $keluarTerakhir = $pemakaianPeriode->max('keluar_terakhir');
            $tanggalKeluarTerakhir = $keluarTerakhir !== null ? Carbon::parse($keluarTerakhir)->startOfDay() : null;

            return (object) [
                'product_id' => (string) $row->product_id,
                'product_name' => $row->product_name,
                'uom_id' => $row->uom_id,
                'cost_price' => (float) $row->cost_price,
                'limit_stok' => (float) $row->limit_stok,
                'saldo_akhir' => $saldoAkhir,
                'keluar' => $keluar,
                'bulan_aktif' => $bulanAktif,
                'persen_aktif' => round($bulanAktif * 100 / $bulanPeriode),
                'rata_bulan' => round($keluar / $bulanPeriode, 2),
                'cakupan_bulan' => $keluar > 0 ? round($saldoAkhir * $bulanPeriode / $keluar, 1) : null,
                'keluar_terakhir' => $tanggalKeluarTerakhir?->format('d/m/Y'),
                'hari_diam' => $tanggalKeluarTerakhir !== null ? (int) round($tanggalKeluarTerakhir->diffInDays($hariIni, false)) : null,
                'klasifikasi' => match (true) {
                    $bulanAktif === 0 => 'DEAD',
                    $bulanAktif >= $minimalBulanFast => 'FAST',
                    default => 'SLOW',
                },
                'nilai_stok' => round($saldoAkhir * (float) $row->cost_price),
            ];
        });
    }

    /** Pencarian kode / nama produk — satu-satunya nilai yang di-bind. */
    protected function perputaranTerapkanPencarian(Builder $query, string $keyword): void
    {
        if (trim($keyword) === '') {
            return;
        }

        $keywordUpper = mb_strtoupper(trim($keyword));

        $query->where(function ($subQuery) use ($keywordUpper) {
            $subQuery->whereRaw('UPPER(p.product_name) LIKE ?', ["%{$keywordUpper}%"])
                ->orWhereRaw('UPPER(p.product_id) LIKE ?', ["%{$keywordUpper}%"]);
        });
    }

    /* ═══════════════════════════════════════════════════════════════
     | Pemilih lokasi + kolom turunan
     ═══════════════════════════════════════════════════════════════ */

    /**
     * Daftar perputaran untuk (kategori, lokasi) tertentu, satu baris per barang aktif, urut nama barang.
     * $productId diisi → hanya barang itu (panel detail).
     *
     * Cabang ditulis eksplisit per kombinasi: lokasi yang belum punya ledger menghasilkan daftar kosong,
     * tidak diam-diam dibaca dari tabel milik lokasi lain.
     */
    protected function perputaranList(
        string $slCode,
        string $kategori,
        int $bulanPeriode,
        int $ambangFastPersen,
        string $klasifikasi = '',
        string $keyword = '',
        ?string $productId = null,
    ): Collection {
        $perputaranList = match ($kategori . '|' . $slCode) {
            'medis|04' => $this->perputaranGudangMedis($bulanPeriode, $ambangFastPersen, $keyword, $productId),
            'medis|02' => $this->perputaranApotekMedis($bulanPeriode, $ambangFastPersen, $keyword, $productId),
            'nonmedis|04' => $this->perputaranGudangNonMedis($bulanPeriode, $ambangFastPersen, $keyword, $productId),
            default => collect(),
        };

        return in_array($klasifikasi, ['FAST', 'SLOW', 'DEAD'], true)
            ? $perputaranList->where('klasifikasi', $klasifikasi)->values()
            : $perputaranList;
    }

    /**
     * Urutan "perlu dicek lebih dulu" — SATU aturan per kelas, bukan seragam:
     *   FAST → cakupan stok PALING TIPIS dulu (risiko kehabisan obat yang dipakai rutin)
     *   SLOW & DEAD → NILAI STOK terbesar dulu (modal paling banyak mengendap)
     * Produk FAST tanpa cakupan (pemakaian nol) didorong ke belakang bloknya.
     */
    protected function perputaranUrutPerhatian(Collection $perputaranList): Collection
    {
        $urutanKelas = ['FAST' => 1, 'SLOW' => 2, 'DEAD' => 3];

        return $perputaranList->sortBy(fn (object $row) => [
            $urutanKelas[$row->klasifikasi],
            $row->klasifikasi === 'FAST' ? ($row->cakupan_bulan ?? 9999) : -$row->nilai_stok,
        ])->values();
    }

    /* ═══════════════════════════════════════════════════════════════
     | Ringkasan
     ═══════════════════════════════════════════════════════════════ */

    /**
     * Jumlah item & nilai stok per klasifikasi — di-cache 120 detik karena
     * agregatnya menyapu seluruh ledger periode.
     *
     * @return array{FAST: array{item: int, nilai: int}, SLOW: array{item: int, nilai: int}, DEAD: array{item: int, nilai: int}, total: array{item: int, nilai: int}}
     */
    protected function perputaranRingkasan(
        string $slCode,
        string $kategori,
        int $bulanPeriode,
        int $ambangFastPersen,
        string $keyword = '',
    ): array {
        $kunciCache = $this->perputaranKunciCache($slCode, $kategori, $bulanPeriode, $ambangFastPersen, $keyword);

        return Cache::remember($kunciCache, 120, function () use ($slCode, $kategori, $bulanPeriode, $ambangFastPersen, $keyword) {
            $perputaranList = $this->perputaranList($slCode, $kategori, $bulanPeriode, $ambangFastPersen, '', $keyword);

            $ringkasan = [
                'FAST' => ['item' => 0, 'nilai' => 0],
                'SLOW' => ['item' => 0, 'nilai' => 0],
                'DEAD' => ['item' => 0, 'nilai' => 0],
                'total' => ['item' => 0, 'nilai' => 0],
            ];

            foreach ($perputaranList as $row) {
                $nilaiStok = (int) max(0, $row->nilai_stok);
                foreach ([$row->klasifikasi, 'total'] as $kelas) {
                    $ringkasan[$kelas]['item']++;
                    $ringkasan[$kelas]['nilai'] += $nilaiStok;
                }
            }

            return $ringkasan;
        });
    }

    /** Buang cache ringkasan untuk kombinasi filter tertentu. */
    protected function perputaranForgetRingkasan(
        string $slCode,
        string $kategori,
        int $bulanPeriode,
        int $ambangFastPersen,
        string $keyword = '',
    ): void {
        Cache::forget($this->perputaranKunciCache($slCode, $kategori, $bulanPeriode, $ambangFastPersen, $keyword));
    }

    protected function perputaranKunciCache(
        string $slCode,
        string $kategori,
        int $bulanPeriode,
        int $ambangFastPersen,
        string $keyword,
    ): string {
        return 'perputaran-obat:ringkasan:' . md5(implode('|', [$slCode, $kategori, $bulanPeriode, $ambangFastPersen, $keyword]));
    }

    /* ═══════════════════════════════════════════════════════════════
     | Detail per produk — riwayat pembelian & pemakaian bulanan
     ═══════════════════════════════════════════════════════════════ */

    /**
     * RIWAYAT PEMBELIAN OBAT MEDIS — imtxn_receivedtls + imtxn_receivehdrs.
     *
     * Harga satuan netto = nilai baris setelah dua lapis diskon (persen + rupiah),
     * dibagi qty. Rumusnya disamakan dengan Pembayaran Hutang PBF supaya angka
     * pembelian di dua layar tidak pernah berbeda. PPN dihitung terpisah karena
     * melekat di faktur (header), bukan di baris.
     */
    protected function perputaranPembelianMedis(string $productId, int $bulanPeriode): Collection
    {
        $awalPeriode = $this->perputaranAwalPeriode($bulanPeriode)->format('d/m/Y');

        return DB::table('imtxn_receivedtls as d')
            ->join('imtxn_receivehdrs as h', 'h.rcv_no', '=', 'd.rcv_no')
            ->leftJoin('immst_suppliers as sup', 'sup.supp_id', '=', 'h.supp_id')
            ->where('d.product_id', $productId)
            ->whereRaw("h.rcv_date >= TO_DATE('{$awalPeriode}','dd/mm/yyyy')")
            ->selectRaw("
                h.rcv_no, h.faktur, TO_CHAR(h.rcv_date,'dd/mm/yyyy') as tgl_display, h.rcv_date,
                NVL(sup.supp_name, h.supp_id) as supp_name,
                NVL(d.qty,0) as qty, NVL(d.cost_price,0) as harga_bruto,
                NVL(d.dtl_persen,0) as diskon_persen, NVL(d.dtl_diskon,0) as diskon_rupiah,
                NVL(d.dtl_persen1,0) as diskon_persen2, NVL(d.dtl_diskon1,0) as diskon_rupiah2,
                CASE WHEN NVL(h.rcv_ppn_status,'1') = '1' THEN NVL(h.rcv_ppn,0) ELSE 0 END as ppn_persen,
                NVL(h.rcv_ppn_status,'1') as ppn_status,
                NVL(h.rcv_diskon,0) as diskon_faktur, NVL(h.rcv_materai,0) as materai_faktur,
                (
                    (NVL(d.qty,0)*NVL(d.cost_price,0))
                    - ((NVL(d.qty,0)*NVL(d.cost_price,0)) * NVL(d.dtl_persen,0)/100)
                    - NVL(d.dtl_diskon,0)
                    - ((((NVL(d.qty,0)*NVL(d.cost_price,0))
                         - ((NVL(d.qty,0)*NVL(d.cost_price,0)) * NVL(d.dtl_persen,0)/100)
                         - NVL(d.dtl_diskon,0)) * NVL(d.dtl_persen1,0)/100))
                    - NVL(d.dtl_diskon1,0)
                ) as netto_baris
            ")
            ->orderByDesc('h.rcv_date')
            ->orderByDesc('h.rcv_no')
            ->get();
    }

    /**
     * RIWAYAT PEMBELIAN BARANG NON-MEDIS — imtxn_receivedtlsnon + imtxn_receivehdrsnon.
     */
    protected function perputaranPembelianNonMedis(string $productId, int $bulanPeriode): Collection
    {
        $awalPeriode = $this->perputaranAwalPeriode($bulanPeriode)->format('d/m/Y');

        return DB::table('imtxn_receivedtlsnon as d')
            ->join('imtxn_receivehdrsnon as h', 'h.rcv_no', '=', 'd.rcv_no')
            ->leftJoin('immst_suppliers as sup', 'sup.supp_id', '=', 'h.supp_id')
            ->where('d.product_id', $productId)
            ->whereRaw("h.rcv_date >= TO_DATE('{$awalPeriode}','dd/mm/yyyy')")
            ->selectRaw("
                h.rcv_no, h.faktur, TO_CHAR(h.rcv_date,'dd/mm/yyyy') as tgl_display, h.rcv_date,
                NVL(sup.supp_name, h.supp_id) as supp_name,
                NVL(d.qty,0) as qty, NVL(d.cost_price,0) as harga_bruto,
                NVL(d.dtl_persen,0) as diskon_persen, NVL(d.dtl_diskon,0) as diskon_rupiah,
                NVL(d.dtl_persen1,0) as diskon_persen2, NVL(d.dtl_diskon1,0) as diskon_rupiah2,
                CASE WHEN NVL(h.rcv_ppn_status,'1') = '1' THEN NVL(h.rcv_ppn,0) ELSE 0 END as ppn_persen,
                NVL(h.rcv_ppn_status,'1') as ppn_status,
                NVL(h.rcv_diskon,0) as diskon_faktur, NVL(h.rcv_materai,0) as materai_faktur,
                (
                    (NVL(d.qty,0)*NVL(d.cost_price,0))
                    - ((NVL(d.qty,0)*NVL(d.cost_price,0)) * NVL(d.dtl_persen,0)/100)
                    - NVL(d.dtl_diskon,0)
                    - ((((NVL(d.qty,0)*NVL(d.cost_price,0))
                         - ((NVL(d.qty,0)*NVL(d.cost_price,0)) * NVL(d.dtl_persen,0)/100)
                         - NVL(d.dtl_diskon,0)) * NVL(d.dtl_persen1,0)/100))
                    - NVL(d.dtl_diskon1,0)
                ) as netto_baris
            ")
            ->orderByDesc('h.rcv_date')
            ->orderByDesc('h.rcv_no')
            ->get();
    }

    /** PEMAKAIAN BULANAN — GUDANG MEDIS (StokCabang). */
    protected function perputaranBulananGudangMedis(string $productId, int $bulanPeriode): Collection
    {
        return $this->perputaranBulanan(StokCabang::LOKASI_GUDANG, $productId, $bulanPeriode);
    }

    /** PEMAKAIAN BULANAN — APOTEK MEDIS (StokCabang). */
    protected function perputaranBulananApotekMedis(string $productId, int $bulanPeriode): Collection
    {
        return $this->perputaranBulanan(StokCabang::LOKASI_APOTEK, $productId, $bulanPeriode);
    }

    /** PEMAKAIAN BULANAN — GUDANG NON-MEDIS (StokCabang). */
    protected function perputaranBulananGudangNonMedis(string $productId, int $bulanPeriode): Collection
    {
        return $this->perputaranBulanan(StokCabang::LOKASI_GUDANG_NON_MEDIS, $productId, $bulanPeriode);
    }

    private function perputaranBulanan(string $lokasiStok, string $productId, int $bulanPeriode): Collection
    {
        return StokCabang::mutasiBulanan($lokasiStok, $this->perputaranAwalPeriode($bulanPeriode)->format('Y-m-d'), null, [$productId])
            ->map(fn (object $mutasi) => (object) [
                'bulan_kode' => $mutasi->bulan_kode,
                'bulan_display' => substr($mutasi->bulan_kode, 4, 2) . '/' . substr($mutasi->bulan_kode, 0, 4),
                'masuk' => $mutasi->masuk,
                'keluar' => $mutasi->keluar,
            ]);
    }

    /** Master obat medis (harga jual ada di sini). */
    protected function perputaranMasterMedis(string $productId): ?object
    {
        return DB::table('immst_products as p')
            ->leftJoin('immst_suppliers as sup', 'sup.supp_id', '=', 'p.supp_id')
            ->leftJoin('immst_uoms as u', 'u.uom_id', '=', 'p.uom_id')
            ->where('p.product_id', $productId)
            ->selectRaw("
                p.product_id, p.product_name, p.uom_id, NVL(u.uom_desc, p.uom_id) as uom_desc,
                NVL(p.cost_price,0) as cost_price, NVL(p.sales_price,0) as sales_price,
                NVL(p.qty_box,0) as qty_box, NVL(p.limit_stock,0) as limit_stock,
                NVL(p.limit_stockwh,0) as limit_stockwh,
                NVL(sup.supp_name, p.supp_id) as supp_name
            ")
            ->first();
    }

    /** Master barang non-medis — TIDAK punya kolom sales_price. */
    protected function perputaranMasterNonMedis(string $productId): ?object
    {
        return DB::table('immst_productsnon as p')
            ->leftJoin('immst_suppliers as sup', 'sup.supp_id', '=', 'p.supp_id')
            ->leftJoin('immst_uoms as u', 'u.uom_id', '=', 'p.uom_id')
            ->where('p.product_id', $productId)
            ->selectRaw("
                p.product_id, p.product_name, p.uom_id, NVL(u.uom_desc, p.uom_id) as uom_desc,
                NVL(p.cost_price,0) as cost_price, 0 as sales_price,
                NVL(p.qty_box,0) as qty_box, 0 as limit_stock,
                NVL(p.limit_stockwh,0) as limit_stockwh,
                NVL(sup.supp_name, p.supp_id) as supp_name
            ")
            ->first();
    }

    /**
     * DISTRIBUSI KE RUANGAN — OBAT MEDIS (imtxn_trfdtls + imtxn_trfhdrs).
     *
     * Ruangan (OK, UGD, VK, ICU, laborat, dst.) TIDAK punya ledger stok sendiri —
     * yang dicatat hanya gudang, apotek, dan gudang non-medis. Jadi
     * jejak obat ke ruangan hanya bisa ditelusuri sampai **serah-terima transfer**,
     * bukan sampai pemakaian di dalam ruangannya.
     *
     * Hanya transfer berstatus POSTED ('L') yang dihitung; draft ('A') dan batal
     * ('F') diabaikan supaya angkanya sama dengan yang benar-benar mengurangi stok.
     */
    protected function perputaranDistribusiRuanganMedis(string $productId, int $bulanPeriode): Collection
    {
        $awalPeriode = $this->perputaranAwalPeriode($bulanPeriode)->format('d/m/Y');

        return DB::table('imtxn_trfdtls as d')
            ->join('imtxn_trfhdrs as h', 'h.trf_no', '=', 'd.trf_no')
            ->leftJoin('immst_stocklocations as asal', 'asal.sl_code', '=', 'h.sl_codefrom')
            ->leftJoin('immst_stocklocations as tujuan', 'tujuan.sl_code', '=', 'h.sl_codeto')
            ->where('d.product_id', $productId)
            ->where('h.trf_status', 'L')
            ->whereRaw("h.trf_date >= TO_DATE('{$awalPeriode}','dd/mm/yyyy')")
            ->groupBy('h.sl_codefrom', 'asal.sl_name', 'h.sl_codeto', 'tujuan.sl_name')
            ->selectRaw("
                h.sl_codefrom, NVL(asal.sl_name, h.sl_codefrom) as asal_nama,
                h.sl_codeto, NVL(tujuan.sl_name, h.sl_codeto) as tujuan_nama,
                COUNT(DISTINCT h.trf_no) as jumlah_transfer,
                NVL(SUM(d.qty),0) as qty,
                TO_CHAR(MAX(h.trf_date),'dd/mm/yyyy') as transfer_terakhir
            ")
            ->orderByRaw('NVL(SUM(d.qty),0) DESC')
            ->get();
    }

    /** DISTRIBUSI KE RUANGAN — NON-MEDIS (imtxn_trfdtlnonmedes + imtxn_trfhdrnonmedes). */
    protected function perputaranDistribusiRuanganNonMedis(string $productId, int $bulanPeriode): Collection
    {
        $awalPeriode = $this->perputaranAwalPeriode($bulanPeriode)->format('d/m/Y');

        return DB::table('imtxn_trfdtlnonmedes as d')
            ->join('imtxn_trfhdrnonmedes as h', 'h.trf_no', '=', 'd.trf_no')
            ->leftJoin('immst_stocklocations as asal', 'asal.sl_code', '=', 'h.sl_codefrom')
            ->leftJoin('immst_stocklocations as tujuan', 'tujuan.sl_code', '=', 'h.sl_codeto')
            ->where('d.product_id', $productId)
            ->where('h.trf_status', 'L')
            ->whereRaw("h.trf_date >= TO_DATE('{$awalPeriode}','dd/mm/yyyy')")
            ->groupBy('h.sl_codefrom', 'asal.sl_name', 'h.sl_codeto', 'tujuan.sl_name')
            ->selectRaw("
                h.sl_codefrom, NVL(asal.sl_name, h.sl_codefrom) as asal_nama,
                h.sl_codeto, NVL(tujuan.sl_name, h.sl_codeto) as tujuan_nama,
                COUNT(DISTINCT h.trf_no) as jumlah_transfer,
                NVL(SUM(d.qty),0) as qty,
                TO_CHAR(MAX(h.trf_date),'dd/mm/yyyy') as transfer_terakhir
            ")
            ->orderByRaw('NVL(SUM(d.qty),0) DESC')
            ->get();
    }
}
