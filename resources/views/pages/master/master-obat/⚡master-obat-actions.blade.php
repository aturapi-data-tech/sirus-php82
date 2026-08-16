<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Database\QueryException;
use App\Support\CakupanKfa;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use App\Http\Traits\SATUSEHAT\KfaTrait;

new class extends Component {
    use WithRenderVersioningTrait;
    use WithValidationToastTrait;
    use KfaTrait;

    /* -------------------------
     | Form Mode
     * ------------------------- */
    public string $formMode = 'create'; // create|edit
    public array $renderVersions = [];
    protected array $renderAreas = ['modal'];

    /* -------------------------
     | Informasi Dasar
     * ------------------------- */
    public ?string $productId = null;
    public string $productName = '';
    public string $kode = '';

    /* -------------------------
     | Relasi Master
     * ------------------------- */
    public ?string $uomId = null;
    public ?string $catId = null;
    public ?string $grpId = null;
    public ?string $suppId = null;

    /* -------------------------
     | Harga
     * ------------------------- */
    public ?string $costPrice = null;
    public ?string $salesPrice = null;

    /* -------------------------
     | Stok Gudang Utama
     * ------------------------- */
    public ?string $stock = '0';
    public ?string $stockwh = '0';
    public ?string $stockklinik = '0';

    /* -------------------------
     | Stok Per Unit
     * ------------------------- */
    public ?string $stockOk = '0';
    public ?string $stockUgd = '0';
    public ?string $stockLaborat = '0';
    public ?string $stockUtara = '0';
    public ?string $stockSelatan = '0';
    public ?string $stockVk = '0';
    public ?string $stockTu = '0';
    public ?string $stockArm = '0';
    public ?string $stockRd = '0';

    /* -------------------------
     | Limit Stok
     * ------------------------- */
    public ?string $limitStock = '0';
    public ?string $limitStockwh = '0';
    public ?string $limitStockklinik = '0';

    /* -------------------------
     | Informasi Tambahan
     * ------------------------- */
    public ?string $qtyPerBox = null;
    public ?string $takar = null;
    public ?string $qtyBox = null;
    public ?string $stockPrintNumber = null;
    public ?string $stockwhPrintNumber = null;

    /* -------------------------
     | Status & Integrasi
     * ------------------------- */
    public string $productStatus = '1';
    public string $activeStatus = '1';
    public string $fornasNonfornasStatus = '0';
    public ?string $productIdSatusehat = null;
    public ?string $productNameSatusehat = null;

    /** Kode obat DPHO BPJS (Apotek Online, field KDOBT). Diisi lewat LOV. */
    public ?string $kodeDpho = null;

    /** Hasil Cek Kode KFA ke API KFA v2: ['kode', 'status' => ada|tidak_ada|gagal, 'produk' => ?array]. */
    public ?array $hasilCekKfa = null;

    /* -------------------------
     | Auto-Generate (readonly)
     * ------------------------- */
    public ?string $productNumber = null;

    /* -------------------------
     | Dropdown Options
     * ------------------------- */
    public $uomOptions = [];
    public $catOptions = [];
    public $grpOptions = [];
    public $suppOptions = [];

     public function mount(): void
    {
        $this->registerAreas(['modal']);
    }

    /* -------------------------
     | Open Create Modal
     * ------------------------- */
    #[On('master.obat.openCreate')]
    #[Authorize('master.obat.tambah')]
    public function openCreate(): void
    {
        $this->resetFormFields();
        $this->formMode = 'create';
        $this->resetValidation();
        $this->loadDropdownOptions();
        $this->incrementVersion('modal');

        $this->dispatch('open-modal', name: 'master-obat-actions');
        $this->dispatch('focus-field', mode: 'create');
    }

    /* -------------------------
     | Open Edit Modal
     * ------------------------- */
    #[On('master.obat.openEdit')]
    #[Authorize('master.obat.ubah')]
    public function openEdit(string $productId): void
    {
        $row = DB::table('immst_products')->where('product_id', $productId)->first();
        if (!$row) {
            return;
        }

        $this->resetFormFields();
        $this->formMode = 'edit';
        $this->fillFormFromRow($row);
        $this->resetValidation();
        $this->loadDropdownOptions();
        $this->incrementVersion('modal');

        $this->dispatch('open-modal', name: 'master-obat-actions');
        $this->dispatch('focus-field', mode: 'edit');
    }

    /* -------------------------
     | Close Modal
     * ------------------------- */
    public function closeModal(): void
    {
        $this->resetValidation();
        $this->dispatch('close-modal', name: 'master-obat-actions');
    }

    /* -------------------------
     | Load Dropdown Options
     * ------------------------- */
    protected function loadDropdownOptions(): void
    {
        // Load UOM
        $this->uomOptions = DB::table('immst_uoms')->select('uom_id', 'uom_desc')->orderBy('uom_desc')->get();

        // Load Kategori
        $this->catOptions = DB::table('immst_catproducts')->select('cat_id', 'cat_desc')->orderBy('cat_desc')->get();

        // Load Grup
        $this->grpOptions = DB::table('immst_groupproducts')->select('grp_id', 'grp_name')->orderBy('grp_name')->get();

        // Load Supplier
        $this->suppOptions = DB::table('immst_suppliers')->select('supp_id', 'supp_name')->orderBy('supp_name')->get();
    }

    /* -------------------------
     | Reset Form Fields
     * ------------------------- */
    protected function resetFormFields(): void
    {
        $this->reset(['productId', 'productName', 'kode', 'uomId', 'catId', 'grpId', 'suppId', 'costPrice', 'salesPrice', 'stock', 'stockwh', 'stockklinik', 'stockOk', 'stockUgd', 'stockLaborat', 'stockUtara', 'stockSelatan', 'stockVk', 'stockTu', 'stockArm', 'stockRd', 'limitStock', 'limitStockwh', 'limitStockklinik', 'qtyPerBox', 'takar', 'qtyBox', 'stockPrintNumber', 'stockwhPrintNumber', 'productStatus', 'activeStatus', 'fornasNonfornasStatus', 'productIdSatusehat', 'productNameSatusehat', 'kodeDpho', 'productNumber']);

        // Set default values
        $this->stock = '0';
        $this->stockwh = '0';
        $this->stockklinik = '0';
        $this->stockOk = '0';
        $this->stockUgd = '0';
        $this->stockLaborat = '0';
        $this->stockUtara = '0';
        $this->stockSelatan = '0';
        $this->stockVk = '0';
        $this->stockTu = '0';
        $this->stockArm = '0';
        $this->stockRd = '0';
        $this->limitStock = '0';
        $this->limitStockwh = '0';
        $this->limitStockklinik = '0';
        $this->productStatus = '1';
        $this->activeStatus = '1';
        $this->fornasNonfornasStatus = '0';
        $this->hasilCekKfa = null;
        $this->resetVersion();
    }

    /* -------------------------
     | Fill Form From Row
     * ------------------------- */
    protected function fillFormFromRow(object $row): void
    {
        // Informasi Dasar
        $this->productId = (string) $row->product_id;
        $this->productName = (string) ($row->product_name ?? '');
        $this->kode = (string) ($row->kode ?? '');

        // Relasi Master
        $this->uomId = $row->uom_id;
        $this->catId = $row->cat_id;
        $this->grpId = $row->grp_id;
        $this->suppId = $row->supp_id;

        // Harga
        $this->costPrice = $row->cost_price;
        $this->salesPrice = $row->sales_price;

        // Stok Gudang Utama
        $this->stock = (string) ($row->stock ?? '0');
        $this->stockwh = (string) ($row->stockwh ?? '0');
        $this->stockklinik = (string) ($row->stockklinik ?? '0');

        // Stok Per Unit
        $this->stockOk = (string) ($row->stock_ok ?? '0');
        $this->stockUgd = (string) ($row->stock_ugd ?? '0');
        $this->stockLaborat = (string) ($row->stock_laborat ?? '0');
        $this->stockUtara = (string) ($row->stock_utara ?? '0');
        $this->stockSelatan = (string) ($row->stock_selatan ?? '0');
        $this->stockVk = (string) ($row->stock_vk ?? '0');
        $this->stockTu = (string) ($row->stock_tu ?? '0');
        $this->stockArm = (string) ($row->stock_arm ?? '0');
        $this->stockRd = (string) ($row->stock_rd ?? '0');

        // Limit Stok
        $this->limitStock = (string) ($row->limit_stock ?? '0');
        $this->limitStockwh = (string) ($row->limit_stockwh ?? '0');
        $this->limitStockklinik = (string) ($row->limit_stockklinik ?? '0');

        // Informasi Tambahan
        $this->qtyPerBox = $row->qty_per_box;
        $this->takar = $row->takar;
        $this->qtyBox = $row->qty_box;
        $this->stockPrintNumber = $row->stock_print_number;
        $this->stockwhPrintNumber = $row->stockwh_print_number;

        // Status & Integrasi
        $this->productStatus = (string) ($row->product_status ?? '1');
        $this->activeStatus = (string) ($row->active_status ?? '1');
        $this->fornasNonfornasStatus = (string) ($row->fornas_nonfornas_status ?? '0');
        $this->productIdSatusehat = $row->product_id_satusehat;
        $this->productNameSatusehat = $row->product_name_satusehat;
        $this->kodeDpho = $row->kode_dpho ?? null;

        // Auto-Generate
        $this->productNumber = $row->product_number;
    }

    /* -------------------------
     | Validation Rules
     * ------------------------- */
    protected function rules(): array
    {
        // Stok hanya ditulis saat Tambah (stok awal). Saat Edit kolom stok tidak ikut disimpan,
        // dan data lama boleh minus (stok minus hanya peringatan), jadi jangan diblok min:0.
        $aturanStok = $this->formMode === 'create' ? ['nullable', 'numeric', 'min:0'] : ['nullable'];

        return [
            // Informasi Dasar
            // Batas panjang = ukuran kolom IMMST_PRODUCTS (product_id VARCHAR2(10), product_name 50, kode 10).
            'productId' => ['required', 'string', 'max:10', $this->formMode === 'create' ? Rule::unique('immst_products', 'product_id') : Rule::unique('immst_products', 'product_id')->ignore($this->productId, 'product_id')],
            'productName' => ['required', 'string', 'max:50'],
            'kode' => ['nullable', 'string', 'max:10'], // 2.839 dari 2.840 obat lama kosong

            // Relasi Master
            'uomId' => ['required', 'exists:immst_uoms,uom_id'],
            'catId' => ['required', 'exists:immst_catproducts,cat_id'],
            'grpId' => ['nullable', 'exists:immst_groupproducts,grp_id'], // 216 obat aktif lama tanpa grup; grp_id hanya untuk tampilan daftar
            'suppId' => ['required', 'exists:immst_suppliers,supp_id'],

            // Harga
            'costPrice' => ['required', 'numeric', 'min:0'],
            'salesPrice' => ['required', 'numeric', 'min:0'],

            // Stok Gudang Utama
            'stock' => $aturanStok,
            'stockwh' => $aturanStok,
            'stockklinik' => $aturanStok,

            // Stok Per Unit
            'stockOk' => $aturanStok,
            'stockUgd' => $aturanStok,
            'stockLaborat' => $aturanStok,
            'stockUtara' => $aturanStok,
            'stockSelatan' => $aturanStok,
            'stockVk' => $aturanStok,
            'stockTu' => $aturanStok,
            'stockArm' => $aturanStok,
            'stockRd' => $aturanStok,

            // Limit Stok
            'limitStock' => ['nullable', 'numeric', 'min:0'],
            'limitStockwh' => ['nullable', 'numeric', 'min:0'],
            'limitStockklinik' => ['nullable', 'numeric', 'min:0'],

            // Informasi Tambahan
            'qtyPerBox' => ['nullable', 'numeric', 'min:0'],
            'takar' => ['nullable', 'string', 'max:50'],
            'qtyBox' => ['nullable', 'numeric', 'min:0'],
            'stockPrintNumber' => ['nullable', 'string', 'max:50'],
            'stockwhPrintNumber' => ['nullable', 'string', 'max:50'],

            // Status & Integrasi
            'productStatus' => ['nullable'], // field disembunyikan; nilai lama dibawa apa adanya
            'activeStatus' => ['required', Rule::in(['0', '1'])],
            'fornasNonfornasStatus' => ['required', Rule::in(['0', '1'])],
            'productIdSatusehat' => ['nullable', 'string', 'max:25'],
            'productNameSatusehat' => ['nullable', 'string', 'max:250'],
            'kodeDpho' => ['nullable', 'string', 'max:20'],
        ];
    }

    /* -------------------------
     | Custom Validation Messages
     * ------------------------- */
    protected function messages(): array
    {
        return [
            // Informasi Dasar
            'productId.required' => ':attribute wajib diisi.',
            'productId.unique' => ':attribute sudah digunakan, silakan pilih ID lain.',
            'productId.max' => ':attribute maksimal :max karakter.',
            'productName.required' => ':attribute wajib diisi.',
            'productName.max' => ':attribute maksimal :max karakter.',
            'kode.max' => ':attribute maksimal :max karakter.',
            'productIdSatusehat.max' => ':attribute maksimal :max karakter.',
            'productNameSatusehat.max' => ':attribute maksimal :max karakter.',

            // Relasi Master
            'uomId.required' => ':attribute wajib dipilih.',
            'uomId.exists' => ':attribute tidak valid.',
            'catId.required' => ':attribute wajib dipilih.',
            'catId.exists' => ':attribute tidak valid.',
            'grpId.exists' => ':attribute tidak valid.',
            'suppId.required' => ':attribute wajib dipilih.',
            'suppId.exists' => ':attribute tidak valid.',

            // Harga
            'costPrice.required' => ':attribute wajib diisi.',
            'costPrice.numeric' => ':attribute harus berupa angka.',
            'costPrice.min' => ':attribute minimal :min.',
            'salesPrice.required' => ':attribute wajib diisi.',
            'salesPrice.numeric' => ':attribute harus berupa angka.',
            'salesPrice.min' => ':attribute minimal :min.',
            'stock.numeric' => ':attribute harus berupa angka.',
            'stock.min' => ':attribute minimal :min.',
            'stockwh.numeric' => ':attribute harus berupa angka.',
            'stockwh.min' => ':attribute minimal :min.',
            'stockklinik.numeric' => ':attribute harus berupa angka.',
            'stockklinik.min' => ':attribute minimal :min.',
            'stockOk.numeric' => ':attribute harus berupa angka.',
            'stockOk.min' => ':attribute minimal :min.',
            'stockUgd.numeric' => ':attribute harus berupa angka.',
            'stockUgd.min' => ':attribute minimal :min.',
            'stockLaborat.numeric' => ':attribute harus berupa angka.',
            'stockLaborat.min' => ':attribute minimal :min.',
            'stockUtara.numeric' => ':attribute harus berupa angka.',
            'stockUtara.min' => ':attribute minimal :min.',
            'stockSelatan.numeric' => ':attribute harus berupa angka.',
            'stockSelatan.min' => ':attribute minimal :min.',
            'stockVk.numeric' => ':attribute harus berupa angka.',
            'stockVk.min' => ':attribute minimal :min.',
            'stockTu.numeric' => ':attribute harus berupa angka.',
            'stockTu.min' => ':attribute minimal :min.',
            'stockArm.numeric' => ':attribute harus berupa angka.',
            'stockArm.min' => ':attribute minimal :min.',
            'stockRd.numeric' => ':attribute harus berupa angka.',
            'stockRd.min' => ':attribute minimal :min.',
            'limitStock.numeric' => ':attribute harus berupa angka.',
            'limitStock.min' => ':attribute minimal :min.',
            'limitStockwh.numeric' => ':attribute harus berupa angka.',
            'limitStockwh.min' => ':attribute minimal :min.',
            'limitStockklinik.numeric' => ':attribute harus berupa angka.',
            'limitStockklinik.min' => ':attribute minimal :min.',
            'qtyPerBox.numeric' => ':attribute harus berupa angka.',
            'qtyPerBox.min' => ':attribute minimal :min.',
            'takar.max' => ':attribute maksimal :max karakter.',
            'qtyBox.numeric' => ':attribute harus berupa angka.',
            'qtyBox.min' => ':attribute minimal :min.',
            'stockPrintNumber.max' => ':attribute maksimal :max karakter.',
            'stockwhPrintNumber.max' => ':attribute maksimal :max karakter.',
            'activeStatus.required' => ':attribute wajib diisi.',
            'activeStatus.in' => ':attribute tidak valid.',
            'fornasNonfornasStatus.required' => ':attribute wajib diisi.',
            'fornasNonfornasStatus.in' => ':attribute tidak valid.',
        ];
    }

    /* -------------------------
     | Validation Attributes
     * ------------------------- */
    protected function validationAttributes(): array
    {
        return [
            'productId' => 'ID Produk',
            'productName' => 'Nama Obat / Barang',
            'kode' => 'Kode Obat (internal)',
            'uomId' => 'Satuan Obat',
            'catId' => 'Kategori Produk',
            'grpId' => 'Grup Produk',
            'suppId' => 'Supplier / PBF',
            'costPrice' => 'Harga Beli per Satuan',
            'salesPrice' => 'Harga Jual per Satuan',
            'stock' => 'Stok',
            'stockwh' => 'Stok Warehouse',
            'stockklinik' => 'Stok Klinik',
            'limitStock' => 'Limit Stok Minimum Apotek',
            'limitStockwh' => 'Limit Stok Minimum Gudang',
            'qtyPerBox' => 'Qty Per Box (lama)',
            'takar' => 'Satuan Takar Racikan',
            'qtyBox' => 'Isi per Box',
            'productIdSatusehat' => 'Kode KFA (SATUSEHAT)',
            'productNameSatusehat' => 'Nama KFA (SATUSEHAT)',
            'limitStockklinik' => 'Limit stok klinik',
            'stockPrintNumber' => 'Nomor cetak stok apotek',
            'stockwhPrintNumber' => 'Nomor cetak stok gudang',
            'activeStatus' => 'Status aktif',
            'fornasNonfornasStatus' => 'Status fornas',
        ];
    }

    /* -------------------------
     | Save Data
     * ------------------------- */
    public function save(): void
    {
        Gate::authorize($this->formMode === 'create' ? 'master.obat.tambah' : 'master.obat.ubah');

        $data = $this->validateWithToast();

        // Prepare payload untuk insert/update
        $payload = [
            'product_name' => $data['productName'],
            'kode' => $data['kode'] ?? null,
            'uom_id' => $data['uomId'],
            'cat_id' => $data['catId'],
            'grp_id' => $data['grpId'],
            'supp_id' => $data['suppId'],
            'cost_price' => $data['costPrice'],
            'sales_price' => $data['salesPrice'],
            'limit_stock' => $data['limitStock'] ?? 0,
            'limit_stockwh' => $data['limitStockwh'] ?? 0,
            'limit_stockklinik' => $data['limitStockklinik'] ?? 0,
            'qty_per_box' => $data['qtyPerBox'],
            'takar' => $data['takar'],
            'qty_box' => $data['qtyBox'],
            'stock_print_number' => $data['stockPrintNumber'],
            'stockwh_print_number' => $data['stockwhPrintNumber'],
            'product_status' => $data['productStatus'],
            'active_status' => $data['activeStatus'],
            'fornas_nonfornas_status' => $data['fornasNonfornasStatus'],
            'product_id_satusehat' => $data['productIdSatusehat'],
            'product_name_satusehat' => $data['productNameSatusehat'],
            'kode_dpho' => $data['kodeDpho'] ?? null,
        ];

        if ($this->formMode === 'create') {
            // Stok hanya diisi saat Tambah (stok awal). Saat Edit tidak ditulis agar stok
            // yang berubah oleh transaksi selama modal terbuka tidak tertimpa angka lama.
            $payload += [
                'stock' => $data['stock'] ?? 0,
                'stockwh' => $data['stockwh'] ?? 0,
                'stockklinik' => $data['stockklinik'] ?? 0,
                'stock_ok' => $data['stockOk'] ?? 0,
                'stock_ugd' => $data['stockUgd'] ?? 0,
                'stock_laborat' => $data['stockLaborat'] ?? 0,
                'stock_utara' => $data['stockUtara'] ?? 0,
                'stock_selatan' => $data['stockSelatan'] ?? 0,
                'stock_vk' => $data['stockVk'] ?? 0,
                'stock_tu' => $data['stockTu'] ?? 0,
                'stock_arm' => $data['stockArm'] ?? 0,
                'stock_rd' => $data['stockRd'] ?? 0,
            ];

            // Auto-generate PRODUCT_NUMBER
            $maxNumber = DB::table('immst_products')->max('product_number');
            $nextNumber = $maxNumber ? (int) $maxNumber + 1 : 1;

            DB::table('immst_products')->insert([
                'product_id' => $data['productId'],
                'product_number' => str_pad($nextNumber, 6, '0', STR_PAD_LEFT),
                ...$payload,
            ]);
        } else {
            // Update existing record
            DB::table('immst_products')->where('product_id', $data['productId'])->update($payload);
        }

        CakupanKfa::lupakan();
        $this->dispatch('toast', type: 'success', message: 'Data obat berhasil disimpan.');
        $this->closeModal();
        $this->dispatch('master.obat.saved');
    }

    /* -------------------------
     | Delete Data
     * ------------------------- */
    #[On('master.obat.requestDelete')]
    #[Authorize('master.obat.hapus')]
    public function deleteFromGrid(string $productId): void
    {
        try {
            // TODO: Cek apakah obat sudah dipakai di transaksi (sesuaikan dengan tabel transaksi Anda)
            // Contoh:
            // $isUsed = DB::table('rstxn_rjdtls')->where('product_id', $productId)->exists();
            // if ($isUsed) {
            //     $this->dispatch('toast', type: 'error', message: 'Data obat sudah dipakai pada transaksi.');
            //     return;
            // }

            $deleted = DB::table('immst_products')->where('product_id', $productId)->delete();

            if ($deleted === 0) {
                $this->dispatch('toast', type: 'error', message: 'Data obat tidak ditemukan.');
                return;
            }

            $this->dispatch('toast', type: 'success', message: 'Data obat berhasil dihapus.');
            CakupanKfa::lupakan();
            $this->dispatch('master.obat.saved');
        } catch (QueryException $e) {
            // Handle foreign key constraint error
            if (str_contains($e->getMessage(), 'ORA-02292')) {
                $this->dispatch('toast', type: 'error', message: 'Obat tidak bisa dihapus karena masih dipakai di data lain.');
                return;
            }

            throw $e;
        }
    }

    /* -------------------------
     | Handle LOV Selected
     * ------------------------- */
    #[On('lov.selected.masterObatUom')]
    public function masterObatUom(string $target, array $payload): void
    {
        $this->uomId = $payload['uom_id'] ?? null;
        $this->resetValidation('uomId');
    }

    #[On('lov.selected.masterObatCat')]
    public function masterObatCat(string $target, array $payload): void
    {
        $this->catId = $payload['cat_id'] ?? null;
        $this->resetValidation('catId');
    }

    #[On('lov.selected.masterObatGrp')]
    public function masterObatGrp(string $target, array $payload): void
    {
        $this->grpId = $payload['grp_id'] ?? null;
        $this->resetValidation('grpId');
    }

    #[On('lov.selected.masterObatSupp')]
    public function masterObatSupp(string $target, array $payload): void
    {
        $this->suppId = $payload['supp_id'] ?? null;
        $this->resetValidation('suppId');
    }

    /**
     * Selisih harga jual terhadap harga beli, untuk ditampilkan di bawah isian harga.
     * Persentase = (jual - beli) / beli × 100 (markup dari harga beli). Null bila salah satu belum terisi.
     */
    public function selisihHarga(): ?array
    {
        $hargaBeli = (float) ($this->costPrice ?? 0);
        $hargaJual = (float) ($this->salesPrice ?? 0);

        if ($hargaBeli <= 0 || $hargaJual <= 0) {
            return null;
        }

        return [
            'selisih' => $hargaJual - $hargaBeli,
            'persen' => ($hargaJual - $hargaBeli) / $hargaBeli * 100,
        ];
    }

    #[On('lov.selected.masterObatDpho')]
    public function masterObatDpho(string $target, array $payload): void
    {
        // payload kosong = LOV di-clear; simpan '' agar kolom ikut dikosongkan saat save.
        $this->kodeDpho = ($payload['kode'] ?? '') !== '' ? $payload['kode'] : null;
    }

    /* -------------------------
     | KFA (API KFA v2 Kemkes)
     * ------------------------- */
    #[On('lov.selected.masterObatKfa')]
    public function masterObatKfa(string $target, array $payload): void
    {
        $this->productIdSatusehat = $payload['kfa_code'] ?? null;
        $this->productNameSatusehat = mb_substr((string) ($payload['name'] ?? ''), 0, 250) ?: null;
        $this->hasilCekKfa = ['kode' => (string) $this->productIdSatusehat, 'status' => 'ada', 'produk' => $payload];
    }

    public function updatedProductIdSatusehat(): void
    {
        $this->hasilCekKfa = null;
    }

    public function cekKodeKfa(): void
    {
        $kode = trim((string) $this->productIdSatusehat);

        if ($kode === '') {
            $this->dispatch('toast', type: 'info', message: 'Isi Kode KFA dulu sebelum dicek.');
            return;
        }

        $this->productIdSatusehat = $kode;
        $this->hasilCekKfa = ['kode' => $kode, ...$this->periksaKodeKfa($kode)];
    }

    public function pakaiNamaKfa(): void
    {
        $namaKfa = $this->hasilCekKfa['produk']['name'] ?? '';
        if ($namaKfa !== '') {
            $this->productNameSatusehat = mb_substr($namaKfa, 0, 250);
        }
    }

    public function pakaiPenggantiKfa(): void
    {
        $kodePengganti = $this->hasilCekKfa['produk']['pengganti_kode'] ?? '';
        if ($kodePengganti === '') {
            return;
        }

        $this->productIdSatusehat = $kodePengganti;
        $this->hasilCekKfa = ['kode' => $kodePengganti, ...$this->periksaKodeKfa($kodePengganti)];
        $this->pakaiNamaKfa();
    }
};
?>


<div>
    <x-modal name="master-obat-actions" size="full" height="full" focusable>
        <x-dirty-modal-content
            name="master-obat-actions"
            event="master.obat.saved"
            label="Obat"
            :wireKey="$this->renderKey('modal', [$formMode, $productId ?? 'new'])">

            {{-- HEADER --}}
            <x-modul-dokumen.header
                :judul="$formMode === 'edit' ? 'Ubah Data Obat' : 'Tambah Data Obat'"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                tutupAlpine="tryClose()">
                Lengkapi informasi obat untuk kebutuhan aplikasi.
                <x-slot:badge>
                    <x-badge :variant="$formMode === 'edit' ? 'warning' : 'success'">
                        {{ $formMode === 'edit' ? 'Mode: Edit' : 'Mode: Tambah' }}
                    </x-badge>
                </x-slot:badge>
            </x-modul-dokumen.header>

            {{-- BODY --}}
            <div class="flex-1 px-4 py-4 overflow-y-auto bg-surface-soft dark:bg-gray-950/20" x-enter-chain>
                <div>

                    {{-- FOKUS DINAMIS BERDASARKAN MODE --}}
                    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2" x-data="{ 
                            formMode: @entangle('formMode'),
                            init() {
                                // Listen untuk event focus dari Livewire
                                Livewire.on('focus-field', (data) => {
                                    setTimeout(() => {
                                        if (data.mode === 'create' && this.$refs.productId && !this.$refs.productId.disabled) {
                                            this.$refs.productId.focus();
                                        } else if (data.mode === 'edit' && this.$refs.productName) {
                                            this.$refs.productName.focus();
                                        }
                                    }, 150); // Delay untuk memastikan modal sudah terbuka
                                });
                            }
                        }">

                        {{-- SECTION 1: Informasi Dasar --}}
                        <div
                            class="lg:col-span-2 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                            <div class="px-5 py-3 border-b border-hairline dark:border-gray-700">
                                <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300 border-b border-gray-100 dark:border-gray-800 pb-2">1. Informasi Dasar</h3>
                            </div>
                            <div class="p-5 space-y-4">
                                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                    {{-- Product ID --}}
                                    <div>
                                        <x-input-label value="ID Produk *" />
                                        <x-text-input x-ref="productId" wire:model.live="productId"
                                            :disabled="$formMode === 'edit'" :error="$errors->has('productId')"
                                            class="w-full mt-1"
                                            x-on:keydown.enter.prevent="$refs.productName.focus()" />
                                        <x-input-error :messages="$errors->get('productId')" class="mt-1" />
                                        <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">Kunci data obat yang dipakai di semua transaksi; tidak bisa diubah setelah disimpan.</p>
                                    </div>

                                    {{-- Product Name --}}
                                    <div class="sm:col-span-2">
                                        <x-input-label value="Nama Obat / Barang *" />
                                        <x-text-input x-ref="productName" wire:model.live="productName"
                                            :error="$errors->has('productName')" class="w-full mt-1"
                                            x-on:keydown.enter.prevent="$refs.kode.focus()" />
                                        <x-input-error :messages="$errors->get('productName')" class="mt-1" />
                                        <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">Nama yang muncul di pencarian resep, kasir, dan cetakan.</p>
                                    </div>
                                </div>

                                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    {{-- Kode --}}
                                    <div>
                                        <x-input-label value="Kode Obat (internal)" />
                                        <x-text-input x-ref="kode" wire:model.live="kode" :error="$errors->has('kode')"
                                            class="w-full mt-1"
                                            x-on:keydown.enter.prevent="$refs.costPrice.focus()" />
                                        <x-input-error :messages="$errors->get('kode')" class="mt-1" />
                                        <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">Opsional, maks. 10 karakter. Untuk pencarian; tampil di samping ID Produk di daftar dan di daftar tarif downtime.</p>
                                    </div>

                                    {{-- DINONAKTIFKAN 2026-11-15: Nomor Urut Produk (product_number) tidak dibaca web mana pun.
                                         Tetap dibuat otomatis saat Tambah (MAX+1) agar kolom lama terisi seperti biasa.
                                    <div>
                                        <x-input-label value="Nomor Urut Produk (otomatis)" />
                                        <x-text-input x-ref="productNumber" wire:model.live="productNumber" disabled
                                            class="w-full mt-1 bg-gray-100 dark:bg-gray-800" />
                                    </div>
                                    --}}
                                </div>
                            </div>
                        </div>

                        {{-- SECTION 2: Relasi Master --}}
                        <div
                            class="bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                            <div class="px-5 py-3 border-b border-hairline dark:border-gray-700">
                                <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300 border-b border-gray-100 dark:border-gray-800 pb-2">2. Relasi Master Data</h3>
                            </div>
                            <div class="p-5 space-y-4">
                                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    {{-- UOM --}}
                                    <div>
                                        @if ($formMode == 'create')
                                        <livewire:lov.uom.lov-uom label="Satuan Obat (UOM) *" target="masterObatUom" />
                                        @else
                                        <livewire:lov.uom.lov-uom label="Satuan Obat (UOM) *" target="masterObatUom" :initial-uom-id="$uomId" />
                                        @endif
                                        <x-input-error :messages="$errors->get('uomId')" class="mt-1" />
                                        <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">Satuan jual/stok, mis. Tablet, Botol, Ampul.</p>
                                    </div>

                                    {{-- Category --}}
                                    <div>
                                        @if ($formMode == 'create')
                                        <livewire:lov.cat-product.lov-cat-product label="Kategori Produk *" target="masterObatCat" />
                                        @else
                                        <livewire:lov.cat-product.lov-cat-product label="Kategori Produk *" target="masterObatCat"
                                            :initial-cat-id="$catId" />
                                        @endif
                                        <x-input-error :messages="$errors->get('catId')" class="mt-1" />
                                        <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">Menentukan obat ikut dihitung cakupan KFA atau tidak (alkes dkk tidak).</p>
                                    </div>

                                    {{-- Group --}}
                                    <div>
                                        @if ($formMode == 'create')
                                        <livewire:lov.group-product.lov-group-product label="Grup Produk" target="masterObatGrp" />
                                        @else
                                        <livewire:lov.group-product.lov-group-product label="Grup Produk" target="masterObatGrp"
                                            :initial-grp-id="$grpId" />
                                        @endif
                                        <x-input-error :messages="$errors->get('grpId')" class="mt-1" />
                                    </div>

                                    {{-- Supplier --}}
                                    <div>
                                        @if ($formMode == 'create')
                                        <livewire:lov.supplier.lov-supplier label="Supplier / PBF *" target="masterObatSupp" />
                                        @else
                                        <livewire:lov.supplier.lov-supplier label="Supplier / PBF *" target="masterObatSupp"
                                            :initial-supp-id="$suppId" />
                                        @endif
                                        <x-input-error :messages="$errors->get('suppId')" class="mt-1" />
                                        <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">Pemasok utama obat ini.</p>
                                    </div>
                                </div>
                            </div>
                        </div>

                        {{-- SECTION 3: Harga --}}
                        <div
                            class="bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                            <div class="px-5 py-3 border-b border-hairline dark:border-gray-700">
                                <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300 border-b border-gray-100 dark:border-gray-800 pb-2">3. Harga</h3>
                            </div>
                            <div class="p-5 space-y-4">
                                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    {{-- Cost Price --}}
                                    <div>
                                        <x-input-label value="Harga Beli per Satuan *" />
                                        <x-text-input-number x-ref="costPrice" wire:model="costPrice"
                                            :error="$errors->has('costPrice')" class="w-full mt-1"
                                            x-on:keydown.enter.prevent="$refs.salesPrice.focus()" />
                                        <x-input-error :messages="$errors->get('costPrice')" class="mt-1" />
                                        <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">Harga dari supplier, dasar HPP.</p>
                                    </div>

                                    {{-- Sales Price --}}
                                    <div>
                                        <x-input-label value="Harga Jual per Satuan *" />
                                        <x-text-input-number x-ref="salesPrice" wire:model="salesPrice"
                                            :error="$errors->has('salesPrice')" class="w-full mt-1"
                                            x-on:keydown.enter.prevent="$refs.limitStock.focus()" />
                                        <x-input-error :messages="$errors->get('salesPrice')" class="mt-1" />
                                        <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">Harga yang ditagihkan ke pasien.</p>
                                    </div>
                                </div>

                                {{-- Ringkasan: beli, jual, selisih & persentase (diperbarui saat isian harga ditinggalkan) --}}
                                @php $selisihHarga = $this->selisihHarga(); @endphp
                                <div class="grid grid-cols-3 gap-2 p-3 text-sm border rounded-lg border-hairline bg-surface-soft dark:bg-gray-800 dark:border-gray-700">
                                    <div>
                                        <div class="text-xs text-gray-600 dark:text-gray-400">Harga Beli</div>
                                        <div class="font-mono text-gray-900 dark:text-gray-100">Rp {{ number_format((float) ($costPrice ?? 0), 0, ',', '.') }}</div>
                                    </div>
                                    <div>
                                        <div class="text-xs text-gray-600 dark:text-gray-400">Harga Jual</div>
                                        <div class="font-mono text-gray-900 dark:text-gray-100">Rp {{ number_format((float) ($salesPrice ?? 0), 0, ',', '.') }}</div>
                                    </div>
                                    <div>
                                        <div class="text-xs text-gray-600 dark:text-gray-400">Selisih / Persentase</div>
                                        @if ($selisihHarga)
                                            <div @class([
                                                'font-mono font-semibold',
                                                'text-success-deep dark:text-green-300' => $selisihHarga['selisih'] > 0,
                                                'text-error-deep dark:text-red-300' => $selisihHarga['selisih'] < 0,
                                                'text-gray-900 dark:text-gray-100' => $selisihHarga['selisih'] == 0,
                                            ])>
                                                Rp {{ number_format($selisihHarga['selisih'], 0, ',', '.') }}
                                                ({{ number_format($selisihHarga['persen'], 1, ',', '.') }}%)
                                            </div>
                                        @else
                                            <div class="text-gray-600 dark:text-gray-400">-</div>
                                        @endif
                                    </div>
                                </div>
                                @if ($selisihHarga && $selisihHarga['selisih'] < 0)
                                    <p class="text-xs text-error-deep dark:text-red-300">Harga jual lebih rendah dari harga beli.</p>
                                @endif
                            </div>
                        </div>

                        {{-- DINONAKTIFKAN 2026-11-15: bagian Stok Gudang Utama & Stok Per Unit disembunyikan.
                             Kolom stok immst_products tidak dipakai web (stok berjalan = ledger tkview_iostock*), dan saat
                             Ubah Data Obat kolom stok memang tidak disimpan. Saat Tambah, stok terisi default 0.
                             SECTION 4: Stok Gudang Utama
                        <div
                            class="mb-4 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                            <div class="px-5 py-3 border-b border-hairline dark:border-gray-700">
                                <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300 border-b border-gray-100 dark:border-gray-800 pb-2">4. Stok Gudang Utama</h3>
                                @if ($formMode === 'edit')
                                    <p class="mt-2 text-xs text-gray-600 dark:text-gray-400">Hanya tampilan: saat Ubah Data Obat, stok tidak ikut disimpan karena stok berjalan mengikuti transaksi.</p>
                                @endif
                            </div>
                            <div class="p-5 space-y-4">
                                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                    <div>
                                        <x-input-label value="Stok" />
                                        <x-text-input x-ref="stock" wire:model.defer="stock" type="number" :readonly="$formMode === 'edit'"
                                            class="w-full mt-1" x-on:keydown.enter.prevent="$refs.stockwh.focus()" />
                                    </div>
                                    <div>
                                        <x-input-label value="Stok Warehouse" />
                                        <x-text-input x-ref="stockwh" wire:model.defer="stockwh" type="number" :readonly="$formMode === 'edit'"
                                            class="w-full mt-1"
                                            x-on:keydown.enter.prevent="$refs.stockklinik.focus()" />
                                    </div>
                                    <div>
                                        <x-input-label value="Stok Klinik" />
                                        <x-text-input x-ref="stockklinik" wire:model.defer="stockklinik" type="number" :readonly="$formMode === 'edit'"
                                            class="w-full mt-1" x-on:keydown.enter.prevent="$refs.stockOk.focus()" />
                                    </div>
                                </div>
                            </div>
                        </div>

                             SECTION 5: Stok Per Unit
                        <div
                            class="mb-4 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                            <div class="px-5 py-3 border-b border-hairline dark:border-gray-700">
                                <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300 border-b border-gray-100 dark:border-gray-800 pb-2">5. Stok Per Unit</h3>
                                @if ($formMode === 'edit')
                                    <p class="mt-2 text-xs text-gray-600 dark:text-gray-400">Hanya tampilan: saat Ubah Data Obat, stok tidak ikut disimpan karena stok berjalan mengikuti transaksi.</p>
                                @endif
                            </div>
                            <div class="p-5 space-y-4">
                                <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4">
                                    <div>
                                        <x-input-label value="Stok OK" />
                                        <x-text-input x-ref="stockOk" wire:model.defer="stockOk" type="number" :readonly="$formMode === 'edit'"
                                            class="w-full mt-1" x-on:keydown.enter.prevent="$refs.stockUgd.focus()" />
                                    </div>
                                    <div>
                                        <x-input-label value="Stok UGD" />
                                        <x-text-input x-ref="stockUgd" wire:model.defer="stockUgd" type="number" :readonly="$formMode === 'edit'"
                                            class="w-full mt-1"
                                            x-on:keydown.enter.prevent="$refs.stockLaborat.focus()" />
                                    </div>
                                    <div>
                                        <x-input-label value="Stok Laborat" />
                                        <x-text-input x-ref="stockLaborat" wire:model.defer="stockLaborat" type="number" :readonly="$formMode === 'edit'"
                                            class="w-full mt-1" x-on:keydown.enter.prevent="$refs.stockUtara.focus()" />
                                    </div>
                                    <div>
                                        <x-input-label value="Stok Utara" />
                                        <x-text-input x-ref="stockUtara" wire:model.defer="stockUtara" type="number" :readonly="$formMode === 'edit'"
                                            class="w-full mt-1"
                                            x-on:keydown.enter.prevent="$refs.stockSelatan.focus()" />
                                    </div>
                                    <div>
                                        <x-input-label value="Stok Selatan" />
                                        <x-text-input x-ref="stockSelatan" wire:model.defer="stockSelatan" type="number" :readonly="$formMode === 'edit'"
                                            class="w-full mt-1" x-on:keydown.enter.prevent="$refs.stockVk.focus()" />
                                    </div>
                                    <div>
                                        <x-input-label value="Stok VK" />
                                        <x-text-input x-ref="stockVk" wire:model.defer="stockVk" type="number" :readonly="$formMode === 'edit'"
                                            class="w-full mt-1" x-on:keydown.enter.prevent="$refs.stockTu.focus()" />
                                    </div>
                                    <div>
                                        <x-input-label value="Stok TU" />
                                        <x-text-input x-ref="stockTu" wire:model.defer="stockTu" type="number" :readonly="$formMode === 'edit'"
                                            class="w-full mt-1" x-on:keydown.enter.prevent="$refs.stockArm.focus()" />
                                    </div>
                                    <div>
                                        <x-input-label value="Stok ARM" />
                                        <x-text-input x-ref="stockArm" wire:model.defer="stockArm" type="number" :readonly="$formMode === 'edit'"
                                            class="w-full mt-1" x-on:keydown.enter.prevent="$refs.stockRd.focus()" />
                                    </div>
                                    <div>
                                        <x-input-label value="Stok RD" />
                                        <x-text-input x-ref="stockRd" wire:model.defer="stockRd" type="number" :readonly="$formMode === 'edit'"
                                            class="w-full mt-1" x-on:keydown.enter.prevent="$refs.limitStock.focus()" />
                                    </div>
                                </div>
                            </div>
                        </div>
                        --}}

                        {{-- SECTION 4: Limit Stok --}}
                        <div
                            class="bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                            <div class="px-5 py-3 border-b border-hairline dark:border-gray-700">
                                <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300 border-b border-gray-100 dark:border-gray-800 pb-2">4. Limit Stok</h3>
                            </div>
                            <div class="p-5 space-y-4">
                                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    <div>
                                        {{-- limit_stock = batas minimum stok Apotek (dipakai Analisa Perputaran Obat) --}}
                                        <x-input-label value="Limit Stok Minimum Apotek" />
                                        <x-text-input x-ref="limitStock" wire:model.defer="limitStock" type="number"
                                            class="w-full mt-1"
                                            x-on:keydown.enter.prevent="$refs.limitStockwh.focus()" />
                                        <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">Batas bawah stok apotek; dipakai Analisa Perputaran Obat.</p>
                                    </div>
                                    <div>
                                        {{-- limit_stockwh = batas minimum stok Gudang --}}
                                        <x-input-label value="Limit Stok Minimum Gudang" />
                                        <x-text-input x-ref="limitStockwh" wire:model.defer="limitStockwh" type="number"
                                            class="w-full mt-1"
                                            x-on:keydown.enter.prevent="$refs.takar.focus()" />
                                        <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">Batas bawah stok gudang medis; dipakai Analisa Perputaran Obat.</p>
                                    </div>
                                    {{-- DINONAKTIFKAN 2026-11-15: Limit Stok Klinik (limit_stockklinik) tidak dipakai web.
                                         Nilainya tetap terbawa dari data lama saat Edit (tidak berubah).
                                    <div>
                                        <x-input-label value="Limit Stok Klinik" />
                                        <x-text-input x-ref="limitStockklinik" wire:model.defer="limitStockklinik"
                                            type="number" class="w-full mt-1"
                                            x-on:keydown.enter.prevent="$refs.qtyPerBox.focus()" />
                                    </div>
                                    --}}
                                </div>
                            </div>
                        </div>

                        {{-- SECTION 5: Informasi Tambahan --}}
                        <div
                            class="bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                            <div class="px-5 py-3 border-b border-hairline dark:border-gray-700">
                                <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300 border-b border-gray-100 dark:border-gray-800 pb-2">5. Informasi Tambahan</h3>
                            </div>
                            <div class="p-5 space-y-4">
                                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    {{-- DINONAKTIFKAN 2026-11-15: qty_per_box tidak dipakai web; isi per box yang dipakai = qty_box (Isi per Box).
                                    <div>
                                        <x-input-label value="Qty Per Box (lama)" />
                                        <x-text-input x-ref="qtyPerBox" wire:model.defer="qtyPerBox" type="number"
                                            class="w-full mt-1" x-on:keydown.enter.prevent="$refs.takar.focus()" />
                                        <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">Kolom lama, tidak dipakai web. Isi per box yang dipakai adalah kolom Isi per Box.</p>
                                    </div>
                                    --}}
                                    <div>
                                        <x-input-label value="Satuan Takar Racikan" />
                                        {{-- Pilihan = daftar Takar bersama (TakarObatOptions, sama dgn aplikasi lama & Administrasi Obat);
                                             nilai lama di luar daftar tetap tampil agar tidak tergeser saat simpan. --}}
                                        <div class="mt-1">
                                            <x-select-input x-ref="takar" wire:model.defer="takar"
                                                x-on:keydown.enter.prevent="$refs.qtyBox.focus()">
                                                <option value="">— Kosong (Tablet) —</option>
                                                @foreach (\App\Support\Options\TakarObatOptions::denganNilai($takar) as $opsiTakar)
                                                    <option value="{{ $opsiTakar }}">{{ $opsiTakar }}</option>
                                                @endforeach
                                            </x-select-input>
                                        </div>
                                        <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">Takar bawaan saat dokter memilih obat ini di e-resep; kosong = Tablet.</p>
                                    </div>
                                    <div>
                                        <x-input-label value="Isi per Box" />
                                        <x-text-input x-ref="qtyBox" wire:model.defer="qtyBox" type="number"
                                            class="w-full mt-1"
                                            x-on:keydown.enter.prevent="$refs.productIdSatusehat.focus()" />
                                        <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">Jumlah satuan dalam 1 box; dipakai Kartu Stock dan pembulatan order di Analisa Perputaran Obat.</p>
                                    </div>
                                </div>

                                {{-- DINONAKTIFKAN 2026-11-15: Nomor Cetak Stok Apotek/Gudang (stock_print_number,
                                     stockwh_print_number) tidak dipakai web. Nilai lama tetap terbawa saat Edit.
                                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    <div>
                                        <x-input-label value="Nomor Cetak Stok Apotek (lama)" />
                                        <x-text-input x-ref="stockPrintNumber" wire:model.defer="stockPrintNumber"
                                            class="w-full mt-1"
                                            x-on:keydown.enter.prevent="$refs.stockwhPrintNumber.focus()" />
                                    </div>
                                    <div>
                                        <x-input-label value="Nomor Cetak Stok Gudang (lama)" />
                                        <x-text-input x-ref="stockwhPrintNumber" wire:model.defer="stockwhPrintNumber"
                                            class="w-full mt-1"
                                            x-on:keydown.enter.prevent="$refs.activeStatus.focus()" />
                                    </div>
                                </div>
                                --}}
                            </div>
                        </div>

                        {{-- SECTION 6: Status & Integrasi --}}
                        <div
                            class="lg:col-span-2 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                            <div class="px-5 py-3 border-b border-hairline dark:border-gray-700">
                                <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300 border-b border-gray-100 dark:border-gray-800 pb-2">6. Status & Integrasi</h3>
                            </div>
                            <div class="grid grid-cols-1 gap-4 p-5 lg:grid-cols-3">
                                {{-- Kolom kiri: status, atas-bawah --}}
                                <div class="grid self-start grid-cols-1 gap-4">
                                    {{-- DINONAKTIFKAN 2026-11-15: Status Produk (product_status) tidak dibaca web mana pun;
                                         yang dipakai Status Aktif (active_status). Nilai lama tetap terbawa saat Edit,
                                         obat baru terisi '1'.
                                    <div>
                                        <x-input-label value="Status Produk *" />
                                        <x-select-input x-ref="productStatus" wire:model.defer="productStatus"
                                            :error="$errors->has('productStatus')" class="w-full mt-1"
                                            x-on:keydown.enter.prevent="$refs.activeStatus.focus()">
                                            <option value="0">Tidak Aktif</option>
                                            <option value="1">Aktif</option>
                                        </x-select-input>
                                    </div>
                                    --}}

                                    {{-- Active Status --}}
                                    <div>
                                        <x-input-label value="Status Aktif *" />
                                        <div class="mt-2">
                                            <x-toggle wire:model="activeStatus" trueValue="1" falseValue="0"
                                                :label="$activeStatus === '1' ? 'Aktif' : 'Tidak Aktif'" />
                                        </div>
                                        <x-input-error :messages="$errors->get('activeStatus')" class="mt-1" />
                                        <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">Tidak Aktif = obat hilang dari pilihan resep dan transaksi.</p>
                                    </div>

                                    {{-- Fornas Status --}}
                                    <div>
                                        <x-input-label value="Fornas *" />
                                        <div class="mt-2">
                                            <x-toggle wire:model="fornasNonfornasStatus" trueValue="1" falseValue="0"
                                                :label="$fornasNonfornasStatus === '1' ? 'Fornas' : 'Non-Fornas'" />
                                        </div>
                                        <x-input-error :messages="$errors->get('fornasNonfornasStatus')" class="mt-1" />
                                        <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">Aktif = obat masuk Formularium Nasional.</p>
                                    </div>

                                    {{-- Kode DPHO BPJS (Apotek Online). Sumber LOV = API referensi/dpho;
                                         selama CID belum aktif, LOV menampilkan status "belum bisa diakses"
                                         dan field tetap siap dipakai begitu koneksi hidup. --}}
                                    <div>
                                        <x-input-label value="Kode DPHO BPJS (Apotek Online)" />
                                        <div class="mt-1">
                                            @if ($formMode === 'edit')
                                                <livewire:lov.dpho.lov-dpho target="masterObatDpho"
                                                    :initial-kode="$kodeDpho"
                                                    wire:key="lov-dpho-{{ $productId ?? 'new' }}" />
                                            @else
                                                <livewire:lov.dpho.lov-dpho target="masterObatDpho"
                                                    wire:key="lov-dpho-new" />
                                            @endif
                                        </div>
                                        <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">
                                            Kode obat DPHO untuk klaim Apotek Online (PRB / kronis / kemoterapi).
                                            Dipilih dari daftar BPJS, bukan diketik manual.
                                        </p>
                                    </div>
                                </div>

                                {{-- Kolom kanan: satu kelompok KFA --}}
                                <div class="p-4 space-y-4 border lg:col-span-2 rounded-xl border-hairline dark:border-gray-700">
                                <div>
                                    <livewire:lov.kfa.lov-kfa target="masterObatKfa" label="Cari KFA dari Nama Obat" />
                                    <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">Cari langsung ke Kamus Farmasi dan Alkes (KFA) Kemkes. Memilih hasil mengisi Kode KFA dan Nama KFA di bawah.</p>
                                </div>

                                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    <div>
                                        <x-input-label value="Kode KFA (SATUSEHAT)" />
                                        <div class="flex items-center gap-2 mt-1">
                                            <x-text-input x-ref="productIdSatusehat" wire:model.defer="productIdSatusehat"
                                                class="w-full"
                                                x-on:keydown.enter.prevent="$refs.productNameSatusehat.focus()" />
                                            <x-outline-button type="button" wire:click="cekKodeKfa" class="whitespace-nowrap"
                                                wire:loading.attr="disabled" wire:target="cekKodeKfa,pakaiPenggantiKfa">
                                                <span wire:loading.remove wire:target="cekKodeKfa" class="inline-flex items-center gap-2"><x-ikon nama="cari" /> Cek Kode KFA</span>
                                                <span wire:loading wire:target="cekKodeKfa">Mengecek...</span>
                                            </x-outline-button>
                                        </div>
                                        <x-input-error :messages="$errors->get('productIdSatusehat')" class="mt-1" />
                                        <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">Kode Kamus Farmasi dan Alkes; obat tanpa KFA dilewati saat kirim resep ke SATUSEHAT.</p>
                                    </div>
                                    <div>
                                        <x-input-label value="Nama KFA (SATUSEHAT)" />
                                        <x-text-input x-ref="productNameSatusehat"
                                            wire:model.defer="productNameSatusehat" class="w-full mt-1"
                                            x-on:keydown.enter.prevent="$wire.save()" />
                                        <x-input-error :messages="$errors->get('productNameSatusehat')" class="mt-1" />
                                        <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">Nama sesuai kamus KFA untuk kode di sebelahnya.</p>
                                    </div>
                                </div>

                                @if ($hasilCekKfa)
                                    @php $produkKfa = $hasilCekKfa['produk'] ?? null; @endphp
                                    <div class="p-3 text-xs border rounded-lg text-ink border-hairline bg-surface-soft dark:bg-gray-800 dark:border-gray-700 dark:text-gray-200">
                                        @if ($hasilCekKfa['status'] === 'ada' && $produkKfa)
                                            @if ($produkKfa['aktif'])
                                                <x-badge variant="success">Kode ada di KFA</x-badge>
                                            @else
                                                <x-badge variant="warning">Kode ada di KFA, tetapi tidak aktif</x-badge>
                                            @endif
                                            <p class="mt-2">Kode {{ $hasilCekKfa['kode'] }}: <span class="font-semibold">{{ $produkKfa['name'] }}</span></p>
                                            @if (collect([$produkKfa['zat_aktif'], $produkKfa['sediaan'], $produkKfa['pabrik']])->filter()->isNotEmpty())
                                                <p class="mt-1 text-gray-600 dark:text-gray-400">{{ collect(['Zat aktif: ' . $produkKfa['zat_aktif'], 'Sediaan: ' . $produkKfa['sediaan'], 'Pabrik: ' . $produkKfa['pabrik']])->reject(fn($teks) => str_ends_with($teks, ': '))->implode(' · ') }}</p>
                                            @endif

                                            @if (!$produkKfa['aktif'])
                                                <p class="mt-1">Produk ini sudah tidak dipakai di KFA. Sebaiknya pilih produk lain yang aktif.</p>
                                                @if ($produkKfa['pengganti_kode'] !== '')
                                                    <div class="flex flex-wrap items-center gap-2 mt-1">
                                                        <span>Pengganti dari KFA: {{ $produkKfa['pengganti_nama'] ?: '-' }} ({{ $produkKfa['pengganti_kode'] }})</span>
                                                        <x-secondary-button type="button" wire:click="pakaiPenggantiKfa"><x-ikon nama="setujui" /> Pakai Pengganti</x-secondary-button>
                                                    </div>
                                                @endif
                                            @endif

                                            @if (mb_strtolower(trim((string) $productNameSatusehat)) !== mb_strtolower(trim($produkKfa['name'])))
                                                <div class="flex flex-wrap items-center gap-2 mt-2">
                                                    <span>Nama KFA di form {{ filled($productNameSatusehat) ? 'berbeda: ' . $productNameSatusehat : 'masih kosong' }}.</span>
                                                    <x-secondary-button type="button" wire:click="pakaiNamaKfa"><x-ikon nama="setujui" /> Pakai Nama dari KFA</x-secondary-button>
                                                </div>
                                            @endif

                                            <p class="mt-2 text-gray-600 dark:text-gray-400">Pastikan produknya sama dengan obat ini (zat aktif, kekuatan, sediaan). Kode yang salah tetap terkirim sebagai obat lain.</p>
                                        @elseif ($hasilCekKfa['status'] === 'tidak_ada')
                                            <x-badge variant="danger">Kode tidak ada di KFA</x-badge>
                                            <p class="mt-2">Kode {{ $hasilCekKfa['kode'] }} tidak dikenal KFA, resep obat ini akan ditolak saat kirim. Cari kode yang benar lewat Cari KFA di atas.</p>
                                        @else
                                            <x-badge variant="warning">Belum bisa dicek</x-badge>
                                            <p class="mt-2">Server KFA tidak merespons. Coba lagi beberapa saat.</p>
                                        @endif
                                    </div>
                                @endif
                                </div>
                            </div>
                        </div>

                    </div> {{-- Tutup x-data --}}

                </div>
            </div>

            {{-- FOOTER --}}
            <div
                class="sticky bottom-0 z-10 px-6 py-4 mt-auto bg-surface-soft border-t border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex items-center justify-between gap-3">
                    <div class="text-xs text-muted dark:text-gray-400">
                        <span class="hidden sm:inline">Tekan </span>
                        <kbd
                            class="px-1.5 py-0.5 text-xs font-semibold bg-surface-card border border-hairline rounded dark:bg-gray-800 dark:border-gray-600">Enter</kbd>
                        <span class="mx-0.5">untuk berpindah field,</span>
                        <kbd
                            class="px-1.5 py-0.5 text-xs font-semibold bg-surface-card border border-hairline rounded dark:bg-gray-800 dark:border-gray-600">Enter</kbd>
                        <span class="hidden sm:inline"> di field terakhir untuk menyimpan</span>
                    </div>

                    <div class="flex justify-end gap-2">
                        <x-secondary-button type="button" x-on:click="tryClose()">
                            <x-ikon nama="batal" />
                            Batal
                        </x-secondary-button>

                        <x-primary-button type="button" wire:click="save" wire:loading.attr="disabled">
                            <span wire:loading.remove class="inline-flex items-center gap-2"><x-ikon nama="simpan" /> Simpan</span>
                            <span wire:loading>Saving...</span>
                        </x-primary-button>
                    </div>
                </div>
            </div>

        </x-dirty-modal-content>
    </x-modal>
</div>