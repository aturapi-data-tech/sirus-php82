<?php

/**
 * Kartu Stock Obat — Apotek (Read-only + opname).
 *
 * Equivalent dgn Oracle Forms TKVIEW_SALDOAWALSTOCKS (tab IOSTOCKAPTS):
 *   - Pilih tahun & produk
 *   - Tampilkan saldo awal (TKTXN_SALDOAWALSTOCKS.sa_stockapt) +
 *     mutasi tahun berjalan (TKVIEW_IOSTOCKAPTS qty_d - qty_k) = saldo akhir
 *   - List history mutasi: txn_status SLS=OBAT BEBAS, RCV=BELI PBF, RJ=RAWAT JALAN
 *
 * Sumber tabel (sirus, lokasi APOTEK):
 *   - IMMST_PRODUCTS              (master barang medis)
 *   - TKTXN_SALDOAWALSTOCKS       (saldo awal per tahun: SA_YEAR+PRODUCT_ID, kolom sa_stockapt)
 *   - TKVIEW_IOSTOCKAPTS          (view mutasi in/out apotek: qty_d / qty_k per txn)
 *   - TKTXN_SOAPTS                (insert mutasi stock opname apotek)
 *
 * Komponen ini juga melayani route gudang.kartu-stock-okt-apt (Kartu Stock OKT — Apotek): isi & aturannya
 * sama, hanya daftar obat disaring ke RSMST_OKTS (Master Obat OKT). Mode ditentukan dari
 * route saat mount dan dikunci, supaya menu dan hak aksesnya tetap terpisah.
 */

use Livewire\Component;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Locked;
use Livewire\WithPagination;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use App\Http\Traits\Stock\StockBalanceTrait;

new class extends Component {
    use WithPagination, StockBalanceTrait;

    /** sl_code lokasi kartu stock ini di StockBalanceTrait::LEDGER_CONFIG. */
    private const LOKASI_STOK = '02';

    public string $year;
    public string $searchProduct = '';      // filter master list (kode/nama)
    public int    $itemsPerPage  = 25;
    public ?string $productId = null;
    public ?array $product = null;

    /* ── Stock Opname (port Oracle Forms edit_saldo flow) ── */
    public string $editSaldo = '0';
    public ?int $stockFisik = null;

    /** '1' = daftar hanya obat ber-stok 0 / minus, urut paling lama habis (tahun berjalan saja). */
    public string $filterStokHabis = '0';

    /** true = Kartu Stock OKT: daftar obat hanya yang ada di rsmst_okts. */
    #[Locked]
    public bool $hanyaOkt = false;

    public function mount(): void
    {
        $this->year = (string) Carbon::now()->year;
        $this->hanyaOkt = request()->routeIs('gudang.kartu-stock-okt-apt');
        // OKT cuma puluhan obat → satu halaman memuat semuanya, tanpa pindah halaman
        if ($this->hanyaOkt) {
            $this->itemsPerPage = 50;
        }
    }

    public function updatedYear(): void
    {
        if (!$this->tahunBerjalan()) {
            $this->filterStokHabis = '0';
        }
        unset($this->mutations, $this->saldo, $this->productList, $this->stokHabisTerpilih);
        $this->resetPage();
    }

    public function updatedFilterStokHabis(): void
    {
        // Tiap kali filter dinyalakan, hitung ulang dari ledger (cache hanya utk pindah halaman / klik obat)
        if ($this->filterStokHabis === '1') {
            $this->lupakanStokHabis(self::LOKASI_STOK);
        }
        $this->resetPage();
        unset($this->productList);
    }

    protected function tahunBerjalan(): bool
    {
        return $this->year === (string) Carbon::now()->year;
    }

    public function updatedSearchProduct(): void
    {
        $this->resetPage();
        unset($this->productList);
    }

    public function updatedItemsPerPage(): void
    {
        $this->resetPage();
    }

    public function selectProduct(string $productId): void
    {
        $this->productId = $productId;
        $this->loadProduct();
        $this->reset(['editSaldo', 'stockFisik']);
        unset($this->mutations, $this->mutationsWithBalance, $this->saldo, $this->stokHabisTerpilih);
    }

    public function clearProduct(): void
    {
        $this->reset(['productId', 'product', 'editSaldo', 'stockFisik']);
    }

    /**
     * Rentang tanggal tahun terpilih utk filter txn_date (sargable, ganti filter TO_CHAR tahun).
     * Tahun tak valid (input belum 4 digit) → null → daftar/mutasi kosong.
     */
    protected function rentangTahun(): ?array
    {
        if (!preg_match('/^\d{4}$/', (string) $this->year)) return null;
        return [$this->year . '-01-01', ((int) $this->year + 1) . '-01-01'];
    }

    /* ── Master list produk + saldo per tahun ──
     * Dua tahap (perf): (1) paginate master produk saja — murah;
     * (2) saldo awal + agregat mutasi HANYA utk product_id di halaman aktif.
     * Dulu agregat tkview_iostockapts dihitung utk SEMUA produk setahun penuh,
     * dua kali (count + data) di SETIAP request (~1,8 dtk di apotek).
     */
    #[Computed]
    public function productList()
    {
        if ($this->filterStokHabis === '1' && $this->tahunBerjalan()) {
            return $this->productListStokHabis();
        }

        $query = DB::table('immst_products as p')
            ->select([
                'p.product_id',
                'p.product_name',
                'p.qty_box',
                'p.limit_stock',
                'p.active_status',
            ])
            ->where('p.active_status', '1');

        $this->saringProduk($query);

        $halaman = $query->orderBy('p.product_name')->paginate($this->itemsPerPage);

        $productIds = $halaman->getCollection()->pluck('product_id')->all();
        $rentang = $this->rentangTahun();
        $saldoAwalList = collect();
        $mutasiList = collect();

        if ($productIds && $rentang) {
            $saldoAwalList = DB::table('tktxn_saldoawalstocks')
                ->whereIn('product_id', $productIds)
                ->where('sa_year', $this->year)
                ->groupBy('product_id')
                ->selectRaw('product_id, NVL(SUM(sa_stockapt),0) as saldo_awal')
                ->pluck('saldo_awal', 'product_id');

            $mutasiList = DB::table('tkview_iostockapts')
                ->whereIn('product_id', $productIds)
                ->whereRaw("txn_date >= TO_DATE(?,'YYYY-MM-DD') AND txn_date < TO_DATE(?,'YYYY-MM-DD')", $rentang)
                ->groupBy('product_id')
                ->selectRaw('product_id, NVL(SUM(qty_d),0) as masuk, NVL(SUM(qty_k),0) as keluar')
                ->get()
                ->keyBy('product_id');
        }

        $halaman->getCollection()->transform(function ($row) use ($saldoAwalList, $mutasiList) {
            $mutasi = $mutasiList->get($row->product_id);
            $row->saldo_awal  = (float) ($saldoAwalList[$row->product_id] ?? 0);
            $row->masuk       = (float) ($mutasi->masuk ?? 0);
            $row->keluar      = (float) ($mutasi->keluar ?? 0);
            $row->saldo_akhir = $row->saldo_awal + $row->masuk - $row->keluar;
            return $row;
        });

        return $halaman;
    }

    /** Saringan daftar obat yang sama utk mode biasa & mode stok habis: OKT + kata kunci. */
    protected function saringProduk($query): void
    {
        if ($this->hanyaOkt) {
            $query->whereExists(fn ($subQuery) => $subQuery->select(DB::raw(1))
                ->from('rsmst_okts as o')
                ->whereColumn('o.product_id', 'p.product_id'));
        }

        if ($this->searchProduct !== '') {
            $keyword = mb_strtoupper(trim($this->searchProduct));
            $query->where(function ($subQuery) use ($keyword) {
                $subQuery->whereRaw('UPPER(p.product_id) LIKE ?', ["%{$keyword}%"])
                    ->orWhereRaw('UPPER(p.product_name) LIKE ?', ["%{$keyword}%"]);
            });
        }
    }

    /**
     * Mode filter Stok 0 / Minus: obat ber-saldo ≤ 0 + sejak kapan habis (StockBalanceTrait::daftarStokHabis),
     * urut paling lama habis. Daftarnya sudah kecil (ratusan) → dipaginasi di PHP.
     */
    protected function productListStokHabis(): LengthAwarePaginator
    {
        $stokHabisList = $this->daftarStokHabis(self::LOKASI_STOK);

        $rows = collect();
        foreach ($stokHabisList->keys()->chunk(1000) as $potongan) {
            $query = DB::table('immst_products as p')
                ->select(['p.product_id', 'p.product_name', 'p.qty_box', 'p.limit_stock'])
                ->whereIn('p.product_id', $potongan->all());
            $this->saringProduk($query);
            $rows = $rows->concat($query->get());
        }

        $rows = $rows->map(function ($row) use ($stokHabisList) {
            $stokHabis = $stokHabisList[$row->product_id];
            $row->saldo_akhir = $stokHabis['saldo'];
            foreach ($this->keteranganStokHabis($stokHabis) as $kunci => $nilai) {
                $row->{$kunci} = $nilai;
            }
            return $row;
        })->sortBy([['lamaHabis', 'desc'], ['product_name', 'asc']])->values();

        $halaman = $this->getPage();

        return new LengthAwarePaginator(
            $rows->forPage($halaman, $this->itemsPerPage)->values(),
            $rows->count(),
            $this->itemsPerPage,
            $halaman,
            ['path' => Paginator::resolveCurrentPath()],
        );
    }

    /**
     * Teks tampilan satu entri daftarStokHabis().
     *
     * @return array{habisSejakTeks: string, lamaHabis: int, lamaHabisTeks: string, opnameTeks: ?string}
     */
    protected function keteranganStokHabis(array $stokHabis): array
    {
        // sejakAwalTahun: sudah ≤ 0 sejak saldo awal — ledger tahun lalu tidak ditelusuri, jadi lamanya "≥"
        $lamaHabis = (int) self::lamaHabisHari($stokHabis['habisSejak']);
        $sejakAwalTahun = $stokHabis['sejakAwalTahun'];

        return [
            'habisSejakTeks' => Carbon::parse($stokHabis['habisSejak'])->format('d/m/Y') . ($sejakAwalTahun ? ' (awal tahun)' : ''),
            'lamaHabis' => $lamaHabis,
            'lamaHabisTeks' => $lamaHabis === 0 && !$sejakAwalTahun ? 'hari ini' : ($sejakAwalTahun ? '≥ ' : '') . number_format($lamaHabis) . ' hari',
            'opnameTeks' => $stokHabis['opnameTerakhir'] ? Carbon::parse($stokHabis['opnameTerakhir'])->format('d/m/Y') : null,
        ];
    }

    /**
     * Keterangan habis utk obat terpilih (panel kanan). null = stok > 0 / bukan tahun berjalan.
     * ['tidakBeredar' => true] = saldo 0 tapi tak ada mutasi tahun ini.
     */
    #[Computed]
    public function stokHabisTerpilih(): ?array
    {
        if (!$this->productId || !$this->tahunBerjalan() || $this->saldo['akhir'] > 0) {
            return null;
        }

        $stokHabis = $this->daftarStokHabis(self::LOKASI_STOK, self::KATEGORI_MEDIS, $this->productId)->first();

        return $stokHabis ? $this->keteranganStokHabis($stokHabis) : ['tidakBeredar' => true];
    }

    /* ── Stock Opname (port Oracle Forms NEW logic) ──
     * Tidak adjust saldo awal — INSERT mutasi opname ke TKTXN_SOAPTS:
     *   updatestock := mutasi + saldo_awal - stock_fisik   (= saldo_akhir_db - stock_fisik)
     *   updatestock > 0 → stock fisik kurang → INSERT (so_d=0, so_k=updatestock)   [keluar]
     *   updatestock < 0 → stock fisik lebih → INSERT (so_d=|updatestock|, so_k=0)  [masuk]
     *   updatestock = 0 → no-op (tidak ada selisih)
     * Hanya boleh opname tahun berjalan.
     */
    public function simpanOpname(): void
    {
        if (!auth()->user()->can('gudang.opnameMedis')) {
            $this->dispatch('toast', type: 'error', message: 'Hanya Admin & Apoteker yang dapat melakukan stock opname.');
            return;
        }

        if ($this->editSaldo !== '1') {
            $this->dispatch('toast', type: 'error', message: 'Aktifkan toggle "Edit Saldo" terlebih dahulu sebelum menyimpan.');
            return;
        }

        if (!$this->productId) {
            $this->dispatch('toast', type: 'error', message: 'Pilih produk terlebih dahulu.');
            return;
        }

        if ($this->stockFisik === null || $this->stockFisik < 0) {
            $this->dispatch('toast', type: 'error', message: 'Stock fisik wajib diisi (≥ 0).');
            return;
        }

        // Hanya boleh opname tahun berjalan
        $currentYear = (string) Carbon::now()->year;
        if ($this->year !== $currentYear) {
            $this->dispatch('toast', type: 'error',
                message: "Data terkunci. Opname hanya boleh dilakukan untuk tahun berjalan ({$currentYear}).");
            return;
        }

        // Resolve emp_id (sirus pakai emp_id di tktxn_soapts, bukan kasir_id)
        $empId = auth()->user()->emp_id ?? null;
        if (!$empId) {
            $this->dispatch('toast', type: 'error',
                message: 'Profil pegawai Anda belum di-mapping (emp_id). Hubungi admin.');
            return;
        }

        $selisih = $this->saldo['akhir'] - (int) $this->stockFisik;

        if ($selisih === 0) {
            $this->dispatch('toast', type: 'info', message: 'Stock fisik sama dengan catatan — tidak ada selisih untuk dicatat.');
            $this->editSaldo = '0';
            $this->stockFisik = null;
            return;
        }

        try {
            DB::transaction(function () use ($selisih, $empId) {
                // Generate so_no = NVL(MAX(so_no),0)+1
                $soNo = (int) (DB::table('tktxn_soapts')->max('so_no') ?? 0) + 1;

                $payload = [
                    'product_id' => $this->productId,
                    'so_no'      => $soNo,
                    'so_date'    => DB::raw('SYSDATE'),
                    'emp_id'     => $empId,
                    'so_desc'    => 'SO',
                ];

                if ($selisih > 0) {
                    // Stock fisik KURANG dari catatan → keluar (so_k)
                    $payload['so_d'] = 0;
                    $payload['so_k'] = $selisih;
                } else {
                    // Stock fisik LEBIH dari catatan → masuk (so_d)
                    $payload['so_d'] = abs($selisih);
                    $payload['so_k'] = 0;
                }

                DB::table('tktxn_soapts')->insert($payload);
            });

            $arah = $selisih > 0 ? 'kurang ' . number_format($selisih) : 'lebih ' . number_format(abs($selisih));
            $this->dispatch('toast', type: 'success',
                message: "Opname disimpan. Stock fisik {$arah} dari catatan — selisih dicatat sebagai mutasi SO.");

            $this->stockFisik = null;
            $this->editSaldo = '0';
            $this->lupakanStokHabis(self::LOKASI_STOK);
            unset($this->saldo, $this->mutations, $this->mutationsWithBalance, $this->productList, $this->stokHabisTerpilih);
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal simpan opname: ' . $e->getMessage());
        }
    }

    protected function loadProduct(): void
    {
        if (!$this->productId) return;

        $row = DB::table('immst_products as p')
            ->leftJoin('immst_uoms as u', 'p.uom_id', '=', 'u.uom_id')
            ->select([
                'p.product_id', 'p.product_name',
                DB::raw("'' as product_type"),  // TODO: tidak ada di immst_products
                DB::raw("'' as product_rak"),   // TODO: tidak ada di immst_products
                'p.sales_price', 'p.cost_price', 'p.qty_box', 'p.limit_stock',
                'p.cat_id', 'p.uom_id', 'u.uom_desc',
            ])
            ->where('p.product_id', $this->productId)
            ->first();

        $this->product = $row ? (array) $row : null;
    }

    /* ── Saldo summary utk product+year terpilih ── */
    #[Computed]
    public function saldo(): array
    {
        if (!$this->productId) {
            return ['awal' => 0, 'masuk' => 0, 'keluar' => 0, 'akhir' => 0];
        }

        $awal = (int) (DB::table('tktxn_saldoawalstocks')
            ->where('product_id', $this->productId)
            ->where('sa_year', $this->year)
            ->sum('sa_stockapt') ?? 0);

        // Masuk/keluar dijumlah dari baris mutations (filter sama, sudah di-load utk tabel)
        // → hemat satu scan view per request.
        $masuk  = (int) $this->mutations->sum('qty_d');
        $keluar = (int) $this->mutations->sum('qty_k');

        return [
            'awal'   => $awal,
            'masuk'  => $masuk,
            'keluar' => $keluar,
            'akhir'  => $awal + $masuk - $keluar,
        ];
    }

    /* ── List mutasi (history) per product+year ──
     * Query ASC dulu (utk hitung running balance dari saldo awal),
     * di mutationsWithBalance dibalik jadi DESC supaya tampil terbaru di atas.
     */
    #[Computed]
    public function mutations()
    {
        $rentang = $this->rentangTahun();
        if (!$this->productId || !$rentang) return collect();

        $rows = DB::table('tkview_iostockapts')
            ->select([
                DB::raw("TO_CHAR(txn_date,'dd/mm/yyyy hh24:mi:ss') as txn_date_display"),
                'txn_date',
                'txn_no',
                'txn_status',
                DB::raw('NVL(qty_d,0) as qty_d'),
                DB::raw('NVL(qty_k,0) as qty_k'),
            ])
            ->where('product_id', $this->productId)
            ->whereRaw("txn_date >= TO_DATE(?,'YYYY-MM-DD') AND txn_date < TO_DATE(?,'YYYY-MM-DD')", $rentang)
            ->orderBy('txn_date')
            ->orderBy('txn_no')
            ->get();

        return $this->lengkapiKeterangan($rows);
    }

    /**
     * Keterangan rinci per baris mutasi, sesuai sumber view tkview_iostockapts:
     *   RJ  → rstxn_rjhdrs  (no reg + nama pasien)
     *   UGD → rstxn_ugdhdrs (no reg + nama pasien)
     *   R   → imtxn_slshdrs (resep RI: no reg + nama pasien + ruang dari rstxn_rihdrs.room_id)
     *   RTN → imtxn_rtnhdrs (no reg + nama pasien + rtn_desc)
     *   TRF_I / TRF_O → imtxn_trfhdrs (lokasi asal / tujuan transfer)
     *   B   → imtxn_bebanhdrs (beban_desc)
     * Lookup per jenis, nomor dipecah per 1000 (batas IN Oracle).
     */
    protected function lengkapiKeterangan(\Illuminate\Support\Collection $rows): \Illuminate\Support\Collection
    {
        $nomorPerStatus = $rows->groupBy('txn_status')
            ->map(fn ($rowsStatus) => $rowsStatus->pluck('txn_no')->filter()->unique()->values());

        $ambil = function (string $status, callable $buatQuery) use ($nomorPerStatus): array {
            $daftarNomor = $nomorPerStatus->get($status);
            if (!$daftarNomor || $daftarNomor->isEmpty()) return [];

            $detailList = [];
            foreach ($daftarNomor->chunk(1000) as $potongan) {
                foreach ($buatQuery($potongan->all())->get() as $row) {
                    $detailList[(string) $row->nomor] = $row;
                }
            }
            return $detailList;
        };

        $kunjungan = fn (string $tabel) => fn (array $nomor) => DB::table("{$tabel} as h")
            ->leftJoin('rsmst_pasiens as p', 'p.reg_no', '=', 'h.reg_no')
            ->whereIn('h.rj_no', $nomor)
            ->select(['h.rj_no as nomor', 'h.reg_no', 'p.reg_name']);

        $transfer = fn (array $nomor) => DB::table('imtxn_trfhdrs as h')
            ->leftJoin('immst_stocklocations as asal', 'asal.sl_code', '=', 'h.sl_codefrom')
            ->leftJoin('immst_stocklocations as tujuan', 'tujuan.sl_code', '=', 'h.sl_codeto')
            ->whereIn('h.trf_no', $nomor)
            ->select([
                'h.trf_no as nomor',
                DB::raw('NVL(asal.sl_name, h.sl_codefrom) as asal_nama'),
                DB::raw('NVL(tujuan.sl_name, h.sl_codeto) as tujuan_nama'),
            ]);

        $detailPerStatus = [
            'RJ'  => $ambil('RJ', $kunjungan('rstxn_rjhdrs')),
            'UGD' => $ambil('UGD', $kunjungan('rstxn_ugdhdrs')),
            'R'   => $ambil('R', fn (array $nomor) => DB::table('imtxn_slshdrs as h')
                ->leftJoin('rsmst_pasiens as p', 'p.reg_no', '=', 'h.reg_no')
                ->leftJoin('rstxn_rihdrs as ri', 'ri.rihdr_no', '=', 'h.rihdr_no')
                ->leftJoin('rsmst_rooms as rm', 'rm.room_id', '=', 'ri.room_id')
                ->whereIn('h.sls_no', $nomor)
                ->select(['h.sls_no as nomor', 'h.reg_no', 'p.reg_name', 'rm.room_name'])),
            'RTN' => $ambil('RTN', fn (array $nomor) => DB::table('imtxn_rtnhdrs as h')
                ->leftJoin('rsmst_pasiens as p', 'p.reg_no', '=', 'h.reg_no')
                ->whereIn('h.rtn_no', $nomor)
                ->select(['h.rtn_no as nomor', 'h.reg_no', 'p.reg_name', 'h.rtn_desc'])),
            'TRF_I' => $ambil('TRF_I', $transfer),
            'TRF_O' => $ambil('TRF_O', $transfer),
            'B'   => $ambil('B', fn (array $nomor) => DB::table('imtxn_bebanhdrs as h')
                ->whereIn('h.beban_no', $nomor)
                ->select(['h.beban_no as nomor', 'h.beban_desc'])),
        ];

        return $rows->map(function ($row) use ($detailPerStatus) {
            $detail = $detailPerStatus[$row->txn_status][(string) $row->txn_no] ?? null;

            $row->judul = match ($row->txn_status) {
                'RJ'    => 'RAWAT JALAN ' . $row->txn_no,
                'UGD'   => 'UGD ' . $row->txn_no,
                'R'     => 'RESEP RI ' . $row->txn_no,
                'RTN'   => 'RETUR ' . $row->txn_no,
                'TRF_I' => 'TRANSFER MASUK ' . $row->txn_no,
                'TRF_O' => 'TRANSFER KELUAR ' . $row->txn_no,
                'B'     => 'BEBAN ' . $row->txn_no,
                'SOD', 'SOK' => 'OPNAME #' . $row->txn_no,
                default => trim($row->txn_status . ' ' . $row->txn_no),
            };
            $row->regNo      = $detail->reg_no ?? null;
            $row->namaPasien = $detail->reg_name ?? null;
            $row->ruang = match ($row->txn_status) {
                'R'     => $detail->room_name ?? null,
                'TRF_I' => isset($detail->asal_nama) ? 'dari ' . $detail->asal_nama : null,
                'TRF_O' => isset($detail->tujuan_nama) ? 'ke ' . $detail->tujuan_nama : null,
                default => null,
            };
            $row->catatan = $detail->rtn_desc ?? $detail->beban_desc ?? null;

            return $row;
        });
    }

    /**
     * Mapping txn_status (kode di view tkview_iostockapts) → label + warna badge.
     */
    public static function statusLabel(string $status): array
    {
        return match ($status) {
            'RJ'    => ['RJ', 'bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-300', 'Rawat Jalan'],
            'UGD'   => ['UGD', 'bg-rose-100 text-rose-800 dark:bg-rose-900/30 dark:text-rose-300', 'UGD'],
            'R'     => ['RI', 'bg-blue-100 text-blue-800 dark:bg-blue-900/30 dark:text-blue-300', 'Resep RI'],
            'RTN'   => ['RTN', 'bg-teal-100 text-teal-800 dark:bg-teal-900/30 dark:text-teal-300', 'Retur'],
            'TRF_I' => ['TRF-I', 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/30 dark:text-emerald-300', 'Transfer Masuk'],
            'TRF_O' => ['TRF-O', 'bg-sky-100 text-sky-800 dark:bg-sky-900/30 dark:text-sky-300', 'Transfer Keluar'],
            'B'     => ['BBN', 'bg-orange-100 text-orange-800 dark:bg-orange-900/30 dark:text-orange-300', 'Beban'],
            'SOD'   => ['SO+', 'bg-purple-100 text-purple-800 dark:bg-purple-900/30 dark:text-purple-300', 'Opname (+)'],
            'SOK'   => ['SO−', 'bg-purple-100 text-purple-800 dark:bg-purple-900/30 dark:text-purple-300', 'Opname (−)'],
            default => [$status ?: '—', 'bg-surface-soft text-body dark:bg-gray-800 dark:text-gray-300', $status ?: '—'],
        };
    }

    /* ── Saldo berjalan per row (running balance) ──
     * Compute pakai urut ASC (oldest first) supaya saldo benar,
     * lalu reverse jadi DESC utk display (terbaru di atas).
     */
    #[Computed]
    public function mutationsWithBalance()
    {
        $running = $this->saldo['awal'];
        $rows = $this->mutations->map(function ($r) use (&$running) {
            $running += (int) $r->qty_d - (int) $r->qty_k;
            return (object) [
                ...((array) $r),
                'saldo' => $running,
            ];
        });

        return $rows->reverse()->values();
    }
};
?>

<div>
    <x-page-title
        :title="$hanyaOkt ? 'Kartu Stock OKT — Apotek' : 'Kartu Stock Apotek'"
        :subtitle="$hanyaOkt
            ? 'Riwayat mutasi stok obat OKT (narkotika, psikotropika, obat keras tertentu) di lokasi apotek. Daftar obat diatur di Master Obat OKT.'
            : 'Riwayat mutasi stok obat di lokasi apotek (saldo awal + masuk − keluar = saldo akhir)'" />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-4 pb-6 space-y-4">

            {{-- TOOLBAR: tahun + search produk + per page --}}
            <div class="sticky z-30 px-4 py-3 bg-canvas border border-hairline shadow-sm rounded-2xl top-20 dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-end gap-3">
                    <div class="w-28">
                        <x-input-label value="Tahun" :required="true" />
                        <x-text-input type="number" wire:model.live.debounce.500ms="year"
                            class="mt-1" min="2020" max="2099" />
                    </div>
                    <div class="flex-1 min-w-[200px]">
                        <x-input-label value="Cari Produk" />
                        <x-text-input wire:model.live.debounce.300ms="searchProduct"
                            placeholder="Ketik kode / nama produk..." class="w-full mt-1" />
                    </div>
                    <div class="w-24">
                        <x-input-label value="Per hal." />
                        <x-select-input wire:model.live="itemsPerPage" class="mt-1">
                            <option value="10">10</option>
                            <option value="25">25</option>
                            <option value="50">50</option>
                            <option value="100">100</option>
                        </x-select-input>
                    </div>
                    <div>
                        <x-input-label value="Filter" />
                        {{-- Hanya tahun berjalan: lama habis dihitung sampai hari ini --}}
                        <div class="mt-2" title="{{ $year !== (string) now()->year ? 'Hanya untuk tahun berjalan' : 'Obat ber-stok 0 / minus, urut paling lama habis' }}">
                            <x-toggle wire:model.live="filterStokHabis" trueValue="1" falseValue="0" onColor="bg-error"
                                :disabled="$year !== (string) now()->year">
                                Stok 0 / Minus
                            </x-toggle>
                        </div>
                    </div>
                </div>
            </div>

            {{-- MAIN GRID: KIRI = list produk (col-3) | KANAN = detail (col-9).
                 Layar lebar: grid mengisi sisa tinggi layar, tiap panel scroll sendiri (tanpa ruang kosong). --}}
            <div class="grid grid-cols-1 gap-4 lg:grid-cols-12 lg:grid-rows-1 lg:flex-1 lg:min-h-0">

                {{-- KIRI: LIST PRODUK --}}
                <div class="lg:col-span-3 lg:flex lg:flex-col lg:min-h-0 bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                    <div class="px-5 py-4 border-b border-hairline dark:border-gray-700">
                        <h3 class="text-base font-semibold text-ink dark:text-gray-100">
                            {{ $hanyaOkt ? 'Daftar Obat OKT' : 'Daftar Obat' }}
                        </h3>
                        <p class="mt-1 text-xs text-muted dark:text-gray-400">
                            @if ($filterStokHabis === '1')
                                Stok 0 / minus, urut paling lama habis. Hari dihitung sejak saldo menyentuh 0 — opname tidak mereset hitungan.
                            @else
                                Klik baris untuk lihat detail kartu stock {{ $year }}
                            @endif
                        </p>
                    </div>

                    <div class="overflow-x-auto max-h-[calc(100dvh-300px)] overflow-y-auto lg:flex-1 lg:min-h-0 lg:max-h-none">
                        <table class="min-w-full text-sm">
                            <thead class="sticky top-0 z-10 text-muted bg-surface-soft dark:bg-gray-800 dark:text-gray-200">
                                <tr class="text-left">
                                    <th class="px-3 py-2 font-semibold">Produk</th>
                                    <th class="px-3 py-2 font-semibold text-right">Saldo {{ $year }}</th>
                                </tr>
                            </thead>
                            <tbody class="text-body divide-y divide-hairline dark:divide-gray-700 dark:text-gray-200">
                                @forelse($this->productList as $row)
                                    @php
                                        $isActive = $productId === $row->product_id;
                                        $belowMin = ($row->limit_stock ?? 0) > 0 && $row->saldo_akhir < $row->limit_stock;
                                    @endphp
                                    <tr wire:key="prod-{{ $row->product_id }}"
                                        wire:click="selectProduct('{{ $row->product_id }}')"
                                        class="cursor-pointer transition-colors
                                            {{ $isActive ? 'bg-brand/10 dark:bg-brand-lime/15' : 'hover:bg-surface-soft dark:hover:bg-gray-800/60' }}">
                                        <td class="px-3 py-2">
                                            <div class="font-medium text-ink dark:text-gray-100 line-clamp-1">{{ $row->product_name }}</div>
                                            <div class="font-mono text-xs text-muted-soft">{{ $row->product_id }}</div>
                                            @if (isset($row->habisSejakTeks))
                                                {{-- Mode filter Stok 0 / Minus --}}
                                                <div class="text-xs text-error dark:text-rose-400">
                                                    Habis sejak {{ $row->habisSejakTeks }}
                                                    · <span class="font-semibold whitespace-nowrap">{{ $row->lamaHabisTeks }}</span>
                                                </div>
                                                <div class="mt-0.5">
                                                    @if ($row->opnameTeks)
                                                        <span class="px-1.5 py-0.5 text-[10px] whitespace-nowrap rounded-full bg-purple-100 text-purple-800 dark:bg-purple-900/30 dark:text-purple-300">Opname {{ $row->opnameTeks }}</span>
                                                    @else
                                                        <span class="px-1.5 py-0.5 text-[10px] font-semibold whitespace-nowrap rounded-full bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-300">Belum opname</span>
                                                    @endif
                                                </div>
                                            @elseif ($hanyaOkt)
                                                {{-- Rekap OKT langsung di daftar: tak perlu klik obat satu per satu --}}
                                                <div class="font-mono text-xs text-muted dark:text-gray-400">
                                                    Awal {{ number_format($row->saldo_awal) }}
                                                    · <span class="text-emerald-700">+{{ number_format($row->masuk) }}</span>
                                                    · <span class="text-error">−{{ number_format($row->keluar) }}</span>
                                                </div>
                                            @endif
                                        </td>
                                        <td class="px-3 py-2 text-right whitespace-nowrap">
                                            <div class="font-mono font-semibold {{ $belowMin ? 'text-error dark:text-rose-400' : 'text-ink dark:text-gray-100' }}">
                                                {{ number_format($row->saldo_akhir) }}
                                            </div>
                                            @if ($belowMin)
                                                <div class="text-[10px] text-error dark:text-rose-400">⚠ &lt; {{ number_format($row->limit_stock) }}</div>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="2" class="px-4 py-12 text-center text-muted dark:text-gray-400">
                                            {{ $filterStokHabis === '1' ? 'Tidak ada obat ber-stok 0 / minus.' : 'Tidak ada produk yang cocok.' }}
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    <div class="sticky bottom-0 z-10 px-3 py-2 text-xs bg-canvas border-t border-hairline rounded-b-2xl dark:bg-gray-900 dark:border-gray-700">
                        {{-- Pagination ringkas: panel sempit (col-3), template bersama terlalu lebar --}}
                        @php $halamanProduk = $this->productList; @endphp
                        @if ($halamanProduk->total() > 0)
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-muted dark:text-gray-400 whitespace-nowrap">
                                    {{ number_format($halamanProduk->firstItem()) }}–{{ number_format($halamanProduk->lastItem()) }}
                                    dari {{ number_format($halamanProduk->total()) }}
                                </span>
                                @if ($halamanProduk->hasPages())
                                    <div class="flex items-center gap-1">
                                        <button type="button" class="ds-page-btn" wire:click="previousPage" wire:loading.attr="disabled"
                                            @disabled($halamanProduk->onFirstPage()) aria-label="Halaman sebelumnya">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" /></svg>
                                        </button>
                                        <span class="px-1 text-body dark:text-gray-300 whitespace-nowrap">
                                            Hal <span class="font-semibold text-ink dark:text-gray-100">{{ $halamanProduk->currentPage() }}</span> / {{ $halamanProduk->lastPage() }}
                                        </span>
                                        <button type="button" class="ds-page-btn" wire:click="nextPage" wire:loading.attr="disabled"
                                            @disabled(!$halamanProduk->hasMorePages()) aria-label="Halaman berikutnya">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" /></svg>
                                        </button>
                                    </div>
                                @endif
                            </div>
                        @endif
                    </div>
                </div>

                {{-- KANAN: DETAIL --}}
                <div class="lg:col-span-9 lg:min-h-0">
                    @if ($productId && $product)
                        {{-- Sub-grid dalam kanan: history (col-8) + info+opname (col-4) --}}
                        <div class="grid grid-cols-1 gap-4 lg:grid-cols-12 lg:grid-rows-1 lg:h-full lg:min-h-0">

                    {{-- HISTORY MUTASI (kiri dlm panel kanan) --}}
                    <div class="lg:col-span-8 lg:flex lg:flex-col lg:min-h-0 bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                        <div class="flex items-start justify-between gap-3 px-5 py-4 border-b border-hairline dark:border-gray-700">
                            <div>
                                <h3 class="text-base font-semibold text-ink dark:text-gray-100">
                                    History Mutasi {{ $year }}
                                </h3>
                                <p class="mt-1 text-xs text-muted dark:text-gray-400">
                                    Saldo Awal: <span class="font-mono text-body dark:text-gray-300">{{ number_format($this->saldo['awal']) }}</span>
                                    &middot; Total Mutasi: {{ $this->mutations->count() }} transaksi
                                </p>
                            </div>
                            {{-- Unduh pemakaian per pasien (RJ/UGD/Resep RI) — dipasang ulang tiap ganti obat --}}
                            <livewire:pages::transaksi.gudang.kartu-stock-apt.kartu-stock-apt-unduh
                                :productId="$productId" wire:key="kartu-stock-apt-unduh-{{ $productId }}" />
                        </div>

                        <div class="overflow-x-auto max-h-[calc(100dvh-380px)] overflow-y-auto lg:flex-1 lg:min-h-0 lg:max-h-none">
                            <table class="min-w-full text-sm">
                                <thead class="sticky top-0 z-10 text-muted bg-surface-soft dark:bg-gray-800 dark:text-gray-200">
                                    <tr class="text-left">
                                        <th class="px-3 py-2 font-semibold">Tanggal</th>
                                        <th class="px-3 py-2 font-semibold">Status</th>
                                        <th class="px-3 py-2 font-semibold">Keterangan</th>
                                        <th class="px-3 py-2 font-semibold text-right text-emerald-700">Masuk</th>
                                        <th class="px-3 py-2 font-semibold text-right text-error">Keluar</th>
                                        <th class="px-3 py-2 font-semibold text-right">Saldo</th>
                                    </tr>
                                </thead>
                                <tbody class="text-body divide-y divide-hairline dark:divide-gray-700 dark:text-gray-200">
                                    @forelse($this->mutationsWithBalance as $row)
                                        @php
                                            [$label, $badgeClass, $labelLengkap] = $this::statusLabel($row->txn_status);
                                        @endphp
                                        <tr wire:key="kartu-stock-apt-mut-{{ $row->txn_status }}-{{ $row->txn_no ?? $loop->index }}" class="hover:bg-surface-soft dark:hover:bg-gray-800/60">
                                            <td class="px-3 py-2 font-mono text-xs whitespace-nowrap">{{ $row->txn_date_display }}</td>
                                            <td class="px-3 py-2">
                                                <span title="{{ $labelLengkap }}" class="px-2 py-0.5 text-xs whitespace-nowrap rounded-full cursor-help {{ $badgeClass }}">{{ $label }}</span>
                                            </td>
                                            <td class="px-3 py-2">
                                                <div class="text-ink dark:text-gray-100">{{ $row->judul }}</div>
                                                @if ($row->regNo || $row->namaPasien)
                                                    <div class="text-xs text-muted dark:text-gray-400">
                                                        <span class="font-mono">{{ $row->regNo ?? '-' }}</span>
                                                        &middot; <span class="font-medium text-body dark:text-gray-300">{{ $row->namaPasien ?? '-' }}</span>
                                                    </div>
                                                @endif
                                                @if ($row->ruang)
                                                    <div class="text-xs text-muted dark:text-gray-400">Ruang: <span class="font-medium text-body dark:text-gray-300">{{ $row->ruang }}</span></div>
                                                @endif
                                                @if ($row->catatan)
                                                    <div class="text-xs italic text-muted dark:text-gray-400">{{ $row->catatan }}</div>
                                                @endif
                                            </td>
                                            <td class="px-3 py-2 font-mono text-right text-emerald-700">
                                                {{ $row->qty_d > 0 ? number_format($row->qty_d) : '-' }}
                                            </td>
                                            <td class="px-3 py-2 font-mono text-right text-error">
                                                {{ $row->qty_k > 0 ? number_format($row->qty_k) : '-' }}
                                            </td>
                                            <td class="px-3 py-2 font-mono font-semibold text-right">{{ number_format($row->saldo) }}</td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="6" class="px-4 py-12 text-center text-muted dark:text-gray-400">
                                                Tidak ada mutasi di tahun {{ $year }}.
                                            </td>
                                        </tr>
                                    @endforelse

                                    {{-- Row penutup: saldo awal (paling bawah karena urut DESC) --}}
                                    <tr class="bg-surface-soft/50 dark:bg-gray-800/30">
                                        <td class="px-3 py-2 font-mono text-xs whitespace-nowrap">01/01/{{ $year }} 00:00:00</td>
                                        <td class="px-3 py-2">
                                            <span class="px-2 py-0.5 text-xs rounded-full bg-gray-200 text-body dark:bg-gray-700 dark:text-gray-200 cursor-help" title="Saldo Awal">SA</span>
                                        </td>
                                        <td class="px-3 py-2 italic text-muted">Saldo awal tahun {{ $year }}</td>
                                        <td class="px-3 py-2 font-mono text-right text-muted-soft">-</td>
                                        <td class="px-3 py-2 font-mono text-right text-muted-soft">-</td>
                                        <td class="px-3 py-2 font-mono font-semibold text-right">{{ number_format($this->saldo['awal']) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    {{-- DATA OBAT + SALDO + OPNAME (kanan dlm panel kanan) --}}
                    <div class="lg:col-span-4 lg:min-h-0 lg:overflow-y-auto space-y-4">
                        {{-- Card: Data Obat --}}
                        <div class="bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                            <div class="px-5 py-4 border-b border-hairline dark:border-gray-700">
                                <h3 class="text-base font-semibold text-ink dark:text-gray-100">Data Obat</h3>
                            </div>
                            <div class="px-5 py-4 space-y-3 text-sm">
                                <div>
                                    <div class="text-xs text-muted dark:text-gray-400">Kode Produk</div>
                                    <div class="font-mono font-semibold text-ink dark:text-gray-100">{{ $product['product_id'] ?? '-' }}</div>
                                </div>
                                <div>
                                    <div class="text-xs text-muted dark:text-gray-400">Nama Produk</div>
                                    <div class="font-semibold text-ink dark:text-gray-100">{{ $product['product_name'] ?? '-' }}</div>
                                </div>
                                <div class="grid grid-cols-2 gap-3">
                                    <div>
                                        <div class="text-xs text-muted dark:text-gray-400">Tipe</div>
                                        <div class="text-body dark:text-gray-200">{{ $product['product_type'] ?? '-' }}</div>
                                    </div>
                                    <div>
                                        <div class="text-xs text-muted dark:text-gray-400">Satuan</div>
                                        <div class="text-body dark:text-gray-200">{{ $product['uom_desc'] ?? ($product['uom_id'] ?? '-') }}</div>
                                    </div>
                                    <div>
                                        <div class="text-xs text-muted dark:text-gray-400">Qty per Box</div>
                                        <div class="font-mono text-body dark:text-gray-200">{{ number_format($product['qty_box'] ?? 0) }}</div>
                                    </div>
                                    <div>
                                        <div class="text-xs text-muted dark:text-gray-400">Min Stock</div>
                                        <div class="font-mono text-body dark:text-gray-200">{{ number_format($product['limit_stock'] ?? 0) }}</div>
                                    </div>
                                    <div>
                                        <div class="text-xs text-muted dark:text-gray-400">Rak</div>
                                        <div class="font-mono text-body dark:text-gray-200">{{ $product['product_rak'] ?? '-' }}</div>
                                    </div>
                                    <div>
                                        <div class="text-xs text-muted dark:text-gray-400">Harga Jual</div>
                                        <div class="font-mono text-body dark:text-gray-200">Rp {{ number_format($product['sales_price'] ?? 0) }}</div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        {{-- Card: Saldo Stock --}}
                        <div class="bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                            <div class="px-5 py-4 border-b border-hairline dark:border-gray-700">
                                <h3 class="text-base font-semibold text-ink dark:text-gray-100">Saldo Stock {{ $year }}</h3>
                            </div>
                            <div class="px-5 py-4 space-y-3 text-sm">
                                <div class="flex items-center justify-between">
                                    <span class="text-muted dark:text-gray-400">Saldo Awal</span>
                                    <span class="font-mono font-semibold text-ink dark:text-gray-100">{{ number_format($this->saldo['awal']) }}</span>
                                </div>
                                <div class="flex items-center justify-between">
                                    <span class="text-muted dark:text-gray-400">Total Masuk</span>
                                    <span class="font-mono font-semibold text-success dark:text-success">+ {{ number_format($this->saldo['masuk']) }}</span>
                                </div>
                                <div class="flex items-center justify-between">
                                    <span class="text-muted dark:text-gray-400">Total Keluar</span>
                                    <span class="font-mono font-semibold text-error dark:text-rose-400">− {{ number_format($this->saldo['keluar']) }}</span>
                                </div>
                                <hr class="border-hairline dark:border-gray-700" />
                                <div class="flex items-center justify-between p-3 -mx-2 rounded-xl bg-brand/5 dark:bg-brand-lime/10">
                                    <span class="font-semibold text-ink dark:text-gray-100">Saldo Akhir</span>
                                    <span class="font-mono text-2xl font-bold {{ $this->saldo['akhir'] < ($product['limit_stock'] ?? 0) ? 'text-error dark:text-rose-400' : 'text-success dark:text-success' }}">
                                        {{ number_format($this->saldo['akhir']) }}
                                    </span>
                                </div>
                                @if (($product['limit_stock'] ?? 0) > 0 && $this->saldo['akhir'] < $product['limit_stock'])
                                    <div class="px-3 py-2 text-xs border rounded-lg border-rose-200 bg-rose-50 text-error dark:bg-rose-950/30 dark:border-rose-700 dark:text-rose-400">
                                        ⚠ Stock di bawah minimum ({{ number_format($product['limit_stock']) }})
                                    </div>
                                @endif
                                @if ($this->stokHabisTerpilih)
                                    @php $stokHabis = $this->stokHabisTerpilih; @endphp
                                    {{-- Sejak kapan habis: dihitung dari saldo berjalan ledger, bukan dari opname terakhir --}}
                                    <div class="px-3 py-2 space-y-1 text-xs border rounded-lg border-rose-200 bg-rose-50 text-error dark:bg-rose-950/30 dark:border-rose-700 dark:text-rose-400">
                                        @if (!empty($stokHabis['tidakBeredar']))
                                            Stok habis — tidak ada mutasi tahun ini.
                                        @else
                                            <div class="flex items-center justify-between gap-2">
                                                <span>Habis sejak</span>
                                                <span class="font-mono font-semibold">{{ $stokHabis['habisSejakTeks'] }}</span>
                                            </div>
                                            <div class="flex items-center justify-between gap-2">
                                                <span>Lama habis</span>
                                                <span class="font-semibold">{{ $stokHabis['lamaHabisTeks'] }}</span>
                                            </div>
                                            <div class="flex items-center justify-between gap-2">
                                                <span>Opname sejak habis</span>
                                                <span class="font-semibold {{ $stokHabis['opnameTeks'] ? 'text-purple-800 dark:text-purple-300' : 'text-amber-800 dark:text-amber-300' }}">
                                                    {{ $stokHabis['opnameTeks'] ?? 'Belum' }}
                                                </span>
                                            </div>
                                        @endif
                                    </div>
                                @endif
                            </div>
                        </div>

                        {{-- Card: Stock Opname --}}
                        @can('gudang.opnameMedis')
                            @php $isCurrentYear = $year === (string) now()->year; @endphp
                            <div class="bg-canvas border-2 border-amber-200 shadow-sm rounded-2xl dark:border-amber-700 dark:bg-gray-900">
                                <div class="px-5 py-4 border-b border-amber-200 dark:border-amber-700 bg-amber-50/50 dark:bg-amber-950/20">
                                    <div class="flex items-center justify-between gap-3">
                                        <h3 class="text-base font-semibold text-amber-900 dark:text-amber-200">
                                            Stock Opname
                                        </h3>
                                        <x-toggle wire:model.live="editSaldo" trueValue="1" falseValue="0"
                                            :disabled="!$isCurrentYear">
                                            {{ $editSaldo === '1' ? 'Edit Aktif' : 'Edit Terkunci' }}
                                        </x-toggle>
                                    </div>
                                    @if (!$isCurrentYear)
                                        <p class="mt-1 text-xs text-error dark:text-rose-400">
                                            ⛔ Data terkunci. Opname hanya boleh tahun berjalan ({{ now()->year }}).
                                        </p>
                                    @else
                                        <p class="mt-1 text-xs text-amber-800/80 dark:text-amber-300/80">
                                            Selisih akan dicatat sebagai mutasi <strong>SO</strong> di history. Saldo awal tidak diubah.
                                        </p>
                                    @endif
                                </div>
                                <div class="px-5 py-4 space-y-3">
                                    <div>
                                        <x-input-label value="Stock Fisik (hasil hitung)" />
                                        <x-text-input-number wire:model="stockFisik"
                                            :disabled="$editSaldo !== '1'" class="mt-1" />
                                        <p class="mt-1 text-xs text-muted dark:text-gray-400">
                                            Masukkan jumlah stock fisik hasil opname.
                                        </p>
                                    </div>

                                    @if ($editSaldo === '1' && $stockFisik !== null)
                                        @php
                                            // delta: stock fisik - saldo akhir saat ini
                                            //   delta > 0 → fisik LEBIH → mutasi MASUK (so_d)
                                            //   delta < 0 → fisik KURANG → mutasi KELUAR (so_k)
                                            $delta = (int) $stockFisik - $this->saldo['akhir'];
                                        @endphp
                                        <div class="p-3 space-y-1 text-xs border rounded-lg bg-surface-soft border-hairline dark:bg-gray-800/40 dark:border-gray-700">
                                            <div class="flex items-center justify-between">
                                                <span class="text-muted">Saldo akhir saat ini</span>
                                                <span class="font-mono">{{ number_format($this->saldo['akhir']) }}</span>
                                            </div>
                                            <div class="flex items-center justify-between">
                                                <span class="text-muted">Stock fisik (input)</span>
                                                <span class="font-mono">{{ number_format($stockFisik) }}</span>
                                            </div>
                                            <div class="flex items-center justify-between font-semibold">
                                                <span class="{{ $delta > 0 ? 'text-emerald-700' : ($delta < 0 ? 'text-error' : 'text-muted') }}">
                                                    Selisih
                                                </span>
                                                <span class="font-mono {{ $delta > 0 ? 'text-emerald-700' : ($delta < 0 ? 'text-error' : 'text-muted') }}">
                                                    {{ $delta > 0 ? '+' : '' }}{{ number_format($delta) }}
                                                </span>
                                            </div>
                                            <hr class="my-1 border-hairline dark:border-gray-700" />
                                            @if ($delta !== 0)
                                                <div class="flex items-center justify-between text-purple-800 dark:text-purple-300">
                                                    <span>Akan dicatat sebagai mutasi</span>
                                                    <span class="font-semibold">
                                                        SO {{ $delta > 0 ? '(MASUK)' : '(KELUAR)' }}
                                                    </span>
                                                </div>
                                                <div class="text-xs text-muted">
                                                    Saldo awal tetap. Mutasi opname ditambahkan ke history.
                                                </div>
                                            @else
                                                <div class="text-xs text-muted">Tidak ada selisih — tidak akan ditulis ke history.</div>
                                            @endif
                                        </div>
                                    @endif

                                    <x-confirm-button variant="primary"
                                        action="simpanOpname()"
                                        title="Simpan Stock Opname"
                                        message="Yakin menyimpan? Selisih akan ditulis ke history sebagai mutasi SO."
                                        confirmText="Ya, Simpan"
                                        cancelText="Batal"
                                        :disabled="!$isCurrentYear || $editSaldo !== '1' || $stockFisik === null"
                                        class="w-full justify-center">
                                        <x-ikon nama="simpan" />
                                        Simpan Opname
                                    </x-confirm-button>
                                </div>
                            </div>
                        @endcan
                    </div>
                </div>
            @else
                <div class="px-6 py-16 text-center bg-canvas border border-hairline border-dashed rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                    <svg class="w-16 h-16 mx-auto text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M20 13V6a2 2 0 00-2-2H6a2 2 0 00-2 2v7m16 0v5a2 2 0 01-2 2H6a2 2 0 01-2-2v-5m16 0h-2.586a1 1 0 00-.707.293l-2.414 2.414a1 1 0 01-.707.293h-3.172a1 1 0 01-.707-.293l-2.414-2.414A1 1 0 006.586 13H4" />
                    </svg>
                    <p class="mt-3 text-sm text-muted dark:text-gray-400">
                        Klik salah satu obat di tabel kiri untuk melihat detail kartu stock.
                    </p>
                </div>
            @endif
                </div> {{-- close: KANAN col-span-9 wrapper --}}
            </div> {{-- close: MAIN GRID lg:grid-cols-12 --}}
        </div>
    </div>
</div>
