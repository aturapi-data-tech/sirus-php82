<?php

use Livewire\Component;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Computed;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Stock\StockBalanceTrait;
use App\Support\RacikanEresep;

new class extends Component {
    use EmrRJTrait, WithRenderVersioningTrait, StockBalanceTrait;

    /** Sumber obat resep RJ = Apotek. */
    private const SL_CODE_APOTEK = '02';

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-obat-rj'];

    public bool $isFormLocked = false;
    public bool $isBpjsPatient = false; // hanya pasien BPJS yang bisa pakai split kronis
    public bool $isIterEnabledByDokter = false; // toggle iter per-obat hanya tersedia setelah dokter klik Status Iter di e-resep
    #[Locked] // kunci record — tak boleh diubah dari klien (celah ID)
    public ?int $rjNo = null;
    public array $rjObat = [];

    // Saldo stok apotek untuk obat yang sedang dipilih di form entry.
    // null = belum pilih obat. 0.0 = sudah pilih tapi stok kosong.
    public ?float $stokTersedia = null;

    // State inline editing
    #[Locked] // kunci record — tak boleh diubah dari klien (celah ID)
    public ?int $editingDtl = null;
    public array $editRow = [];

    /**
     * Komponen racikan e-resep kunjungan ini (rstxn_rjobatracikans) untuk "Ambil dari Racikan".
     * Racikan tidak ikut tagihan/stok; apoteker mengambilnya ke rstxn_rjobats dengan qty yang ia cek.
     */
    public array $racikanEresep = [];
    /** Qty yang akan diambil per komponen racikan, kunci = rstxn_rjobatracikans.rjobat_dtl (awalnya = qty usulan). */
    public array $qtyAmbilRacikan = [];

    public array $formEntryObat = [
        'productId' => '',
        'productName' => '',
        'price' => '',
        'qty' => null,
        'carapakai' => null,
        'kapsul' => 1,
        'takar' => 'Tablet',
        'ket' => '',
        'expDate' => '',
        'catatanKhusus' => '-',
        'etiketStatus' => 0,
    ];

    /* ===============================
     | LISTENER — sync lock saat parent broadcast (post/batal transaksi)
     =============================== */
    #[On('rj.administrasi-selesai')]
    public function onAdministrasiSelesai(int $rjNo): void
    {
        // Re-check status DB — lock kalau completed, unlock kalau di-batal-kan.
        if ((int) ($this->rjNo ?? 0) === $rjNo) {
            $this->isFormLocked = $this->checkRJStatus($this->rjNo);
        }
    }

    /** Daftar Master Signa Catatan untuk kolom Keterangan — sama dengan Catatan Khusus e-resep dokter. */
    #[Computed]
    public function signaCatatanOptions(): array
    {
        return DB::table('rsmst_signa_catatans')->where('active_status', '1')->orderBy('catatan')->pluck('catatan')->all();
    }

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(): void
    {
        $this->registerAreas($this->renderAreas);

        if ($this->rjNo) {
            $this->findData($this->rjNo);
            $this->isFormLocked = $this->checkRJStatus($this->rjNo);
            $this->isBpjsPatient = $this->resolveIsBpjsPatient($this->rjNo);
            $this->isIterEnabledByDokter = (DB::table('rstxn_rjhdrs')->where('rj_no', $this->rjNo)->value('status_iter') ?? 'N') === 'Y';
        }
    }

    /**
     * Cek apakah kunjungan ini punya klaim BPJS (rsmst_klaimtypes.klaim_status = 'BPJS').
     * Split kronis hanya berlaku untuk pasien BPJS.
     */
    private function resolveIsBpjsPatient(int $rjNo): bool
    {
        $klaimStatus = DB::table('rstxn_rjhdrs as h')
            ->leftJoin('rsmst_klaimtypes as k', 'k.klaim_id', '=', 'h.klaim_id')
            ->where('h.rj_no', $rjNo)
            ->value('k.klaim_status');

        return $klaimStatus === 'BPJS';
    }

    /**
     * Daftar product_id yang terdaftar di master obat kronis BPJS,
     * dipotong ke obat-obat yang ada di tabel resep saat ini.
     */
    #[Computed]
    public function kronisProductIds(): array
    {
        $ids = collect($this->rjObat)->pluck('productId')->filter()->map(fn($v) => (string) $v)->unique()->values()->all();

        if (empty($ids)) {
            return [];
        }

        return DB::table('rsmst_listobatbpjses')->whereIn('product_id', $ids)->pluck('product_id')->map(fn($v) => (string) $v)->all();
    }

    /* ===============================
     | FIND DATA
     =============================== */
    private function findData(int $rjNo): void
    {
        $this->rjObat = DB::table('rstxn_rjobats')
            ->join('immst_products', 'immst_products.product_id', 'rstxn_rjobats.product_id')
            ->select('rstxn_rjobats.rjobat_dtl', 'rstxn_rjobats.product_id', 'immst_products.product_name', 'rstxn_rjobats.qty', 'rstxn_rjobats.price', 'rstxn_rjobats.rj_carapakai', 'rstxn_rjobats.rj_kapsul', 'rstxn_rjobats.rj_takar', 'rstxn_rjobats.rj_ket', 'rstxn_rjobats.exp_date', 'rstxn_rjobats.catatan_khusus', 'rstxn_rjobats.etiket_status', 'rstxn_rjobats.status_kronis', 'rstxn_rjobats.qty_kronis', 'rstxn_rjobats.qty_bpjs', 'rstxn_rjobats.status_iter', 'rstxn_rjobats.iter_qty')
            ->where('rj_no', $rjNo)
            ->orderBy('rstxn_rjobats.rjobat_dtl')
            ->get()
            ->map(
                fn($r) => [
                    'rjobatDtl' => (int) $r->rjobat_dtl,
                    'productId' => $r->product_id,
                    'productName' => $r->product_name,
                    'qty' => $r->qty,
                    'price' => $r->price,
                    'total' => $r->price * $r->qty,
                    'carapakai' => $r->rj_carapakai,
                    'kapsul' => $r->rj_kapsul,
                    'takar' => $r->rj_takar,
                    'ket' => $r->rj_ket,
                    'expDate' => $r->exp_date,
                    'expDateDisplay' => $r->exp_date ? Carbon::parse($r->exp_date)->format('d/m/Y') : '-',
                    'catatanKhusus' => $r->catatan_khusus,
                    'etiketStatus' => $r->etiket_status,
                    // NULL safety: DDL dieksekusi tanpa DEFAULT, treat NULL = 'N'/0
                    'statusKronis' => $r->status_kronis ?? 'N',
                    'qtyKronis' => (float) ($r->qty_kronis ?? 0),
                    'qtyBpjs' => (float) ($r->qty_bpjs ?? 0),
                    'statusIter' => $r->status_iter ?? 'N',
                    'iterQty' => (int) ($r->iter_qty ?? 0),
                ],
            )
            ->toArray();

        $this->muatRacikanEresep($rjNo);
    }

    /* ===============================
     | RACIKAN E-RESEP → AMBIL KE ADMINISTRASI OBAT
     =============================== */

    /** Penanda "sudah diambil" = rstxn_rjobatracikans.admin_rjobat_dtl (lihat App\Support\RacikanEresep). */
    private function racikanSiap(): bool
    {
        return RacikanEresep::strukturSiap('rstxn_rjobatracikans', 'admin_rjobat_dtl');
    }

    private function muatRacikanEresep(int $rjNo): void
    {
        $this->racikanEresep = [];

        if (!$this->racikanSiap()) {
            return;
        }

        // Bahan racikan dibaca dari JSON e-resep (sama seperti RI). Qty usulan hanya awal —
        // apoteker bebas mengubah qty / mengganti obat di baris Administrasi Obat.
        $bahanJson = collect($this->findDataRJ($rjNo)['eresepRacikan'] ?? [])->filter(fn($entri) => !empty($entri['rjObatDtl']))->values();
        if ($bahanJson->isEmpty()) {
            return;
        }

        // Penanda "sudah diambil" tetap di tabel racikan (kolom admin_rjobat_dtl), kunci = rjObatDtl.
        $sudahDiambil = DB::table('rstxn_rjobatracikans')->where('rj_no', $rjNo)->whereNotNull('admin_rjobat_dtl')->pluck('rjobat_dtl')->map(fn($kunci) => (int) $kunci)->all();

        $this->racikanEresep = RacikanEresep::susun(
            $bahanJson
                ->map(
                    fn($entri) => [
                        'kunci' => (int) $entri['rjObatDtl'],
                        'noRacikan' => $entri['noRacikan'] ?? '',
                        'productId' => $entri['productId'] ?? null,
                        'productName' => $entri['productName'] ?? '',
                        'dosis' => $entri['dosis'] ?? '',
                        'qty' => $entri['qty'] ?? '',
                        'catatan' => $entri['catatan'] ?? '',
                        'signaX' => $entri['signaX'] ?? '',
                        'signaHari' => $entri['signaHari'] ?? '',
                        'catatanKhusus' => $entri['catatanKhusus'] ?? '',
                        'sudahDiambil' => in_array((int) $entri['rjObatDtl'], $sudahDiambil, true),
                    ],
                )
                ->all(),
        );

        foreach ($this->racikanEresep as $bahan) {
            if (!$bahan['sudahDiambil'] && !array_key_exists($bahan['kunci'], $this->qtyAmbilRacikan)) {
                $this->qtyAmbilRacikan[$bahan['kunci']] = $bahan['qtyUsulan'];
            }
        }
    }

    public function ambilRacikan(int $kunci): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, transaksi terkunci.');
            return;
        }

        $racikan = collect($this->racikanEresep)->firstWhere('kunci', $kunci);
        if (!$racikan || !$this->racikanSiap()) {
            return;
        }
        if ($racikan['sudahDiambil']) {
            $this->dispatch('toast', type: 'info', message: 'Komponen racikan ini sudah diambil.');
            return;
        }
        if (!$racikan['productId']) {
            $this->dispatch('toast', type: 'error', message: 'Kode obat "' . $racikan['productName'] . '" tak dikenali — tambahkan manual lewat Cari Obat.');
            return;
        }

        $kunciQty = 'qtyAmbilRacikan.' . $kunci;
        $this->resetErrorBag($kunciQty);
        $qty = RacikanEresep::qtyValid($this->qtyAmbilRacikan[$kunci] ?? null);
        if ($qty === null) {
            $this->addError($kunciQty, 'Qty 1–999.');
            $this->dispatch('toast', type: 'error', message: 'Isi qty ' . $racikan['productName'] . ' dulu (1–999).');
            return;
        }

        $policy = $this->terapkanKebijakanStok(self::SL_CODE_APOTEK, (string) $racikan['productId'], (float) $qty);
        if (!$policy['boleh']) {
            $stokDisplay = rtrim(rtrim(number_format($policy['tersedia'], 2, ',', '.'), '0'), ',');
            $this->dispatch('toast', type: 'error', message: 'Stok ' . $this->namaLokasi(self::SL_CODE_APOTEK) . ' hanya ' . $stokDisplay . ' — tidak cukup.');
            return;
        }

        try {
            DB::transaction(function () use ($racikan, $qty) {
                $this->lockRJRow($this->rjNo);

                // Cek ulang di DB — tab/pengguna lain bisa saja baru mengambilnya.
                $sudahDiambil = DB::table('rstxn_rjobatracikans')
                    ->where('rj_no', $this->rjNo)
                    ->where('rjobat_dtl', $racikan['kunci'])
                    ->value('admin_rjobat_dtl');
                if ($sudahDiambil) {
                    throw new \RuntimeException('Komponen racikan ini sudah diambil.');
                }

                $last = DB::table('rstxn_rjobats')->select(DB::raw('nvl(max(rjobat_dtl)+1,1) as rjobat_dtl_max'))->first();
                $rjDate = DB::table('rstxn_rjhdrs')->where('rj_no', $this->rjNo)->value('rj_date');
                $expDate = ($rjDate ? Carbon::parse($rjDate) : Carbon::now())->addDays(30)->startOfDay()->format('Y-m-d H:i:s');

                DB::table('rstxn_rjobats')->insert([
                    'rjobat_dtl' => $last->rjobat_dtl_max,
                    'rj_no' => $this->rjNo,
                    'product_id' => $racikan['productId'],
                    'qty' => $qty,
                    'price' => $racikan['price'],
                    'rj_carapakai' => mb_substr($racikan['signaX'] !== '' ? $racikan['signaX'] : '1', 0, 25),
                    'rj_kapsul' => mb_substr($racikan['signaHari'] !== '' ? $racikan['signaHari'] : '1', 0, 25),
                    'rj_takar' => RacikanEresep::takaran($racikan),
                    'rj_ket' => 'RACIKAN ' . $racikan['noRacikan'],
                    'catatan_khusus' => '-',
                    'exp_date' => DB::raw("to_date('" . $expDate . "','yyyy-mm-dd hh24:mi:ss')"),
                    // Etiket racikan dicetak per racikan, bukan per bahan
                    'etiket_status' => 0,
                    'status_kronis' => 'N',
                    'qty_kronis' => 0,
                    'qty_bpjs' => 0,
                    'status_iter' => 'N',
                    'iter_qty' => 0,
                ]);

                $ditandai = DB::table('rstxn_rjobatracikans')->where('rj_no', $this->rjNo)->where('rjobat_dtl', $racikan['kunci'])->update(['admin_rjobat_dtl' => $last->rjobat_dtl_max]);
                if ($ditandai !== 1) {
                    // Tanpa baris tabel penanda tak tersimpan → batalkan supaya tak bisa diambil dobel.
                    throw new \RuntimeException('Bahan racikan tak ditemukan di tabel e-resep — tambahkan manual lewat Cari Obat.');
                }

                $this->appendAdminLogRJ($this->rjNo, 'Ambil Racikan ' . $racikan['noRacikan'] . ': ' . $racikan['productName'] . ' x' . $qty);
            });

            if (!$policy['cukup']) {
                $stokDisplay = rtrim(rtrim(number_format($policy['tersedia'], 2, ',', '.'), '0'), ',');
                $this->dispatch('toast', type: 'warning', message: 'Stok ' . $this->namaLokasi(self::SL_CODE_APOTEK) . ' hanya ' . $stokDisplay . ' — perlu dilengkapi dari gudang sebelum diserahkan.');
            }

            unset($this->qtyAmbilRacikan[$kunci]);
            $this->findData($this->rjNo);
            $this->dispatch('administrasi-rj.updated');
            $this->dispatch('toast', type: 'success', message: $racikan['productName'] . ' x' . $qty . ' diambil dari racikan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
            $this->findData($this->rjNo);
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    /* ===============================
     | REFRESH — event dari parent
     =============================== */
    #[On('administrasi-obat-rj.updated')]
    public function onAdministrasiUpdated(): void
    {
        if ($this->rjNo) {
            $this->findData($this->rjNo);
            $this->isIterEnabledByDokter = (DB::table('rstxn_rjhdrs')->where('rj_no', $this->rjNo)->value('status_iter') ?? 'N') === 'Y';
        }
    }

    /* ===============================
     | LOV SELECTED — PRODUCT
     =============================== */
    #[On('lov.selected.obat-rj')]
    public function onProductSelected(?array $payload): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form dalam mode read-only.');
            return;
        }

        if (!$payload) {
            $this->formEntryObat['productId'] = '';
            $this->formEntryObat['productName'] = '';
            $this->formEntryObat['price'] = '';
            $this->stokTersedia = null;
            return;
        }

        $rjDate = DB::table('rstxn_rjhdrs')->where('rj_no', $this->rjNo)->value('rj_date');

        $this->formEntryObat['productId'] = $payload['product_id'];
        $this->formEntryObat['productName'] = $payload['product_name'];
        $this->formEntryObat['price'] = $payload['sales_price'];
        $this->formEntryObat['expDate'] = ($rjDate ? Carbon::parse($rjDate) : Carbon::now())->addDays(30)->format('d/m/Y');

        // Muat saldo apotek begitu obat dipilih — supaya badge stok langsung tampil sebelum user ketik qty.
        $this->stokTersedia = $this->saldoStok(self::SL_CODE_APOTEK, (string) $payload['product_id']);

        $this->dispatch('focus-input-qty-obat');
    }

    /**
     * Status pengecekan stok untuk qty yang sedang diketik di form entry.
     *
     * Return:
     *   - 'idle'       → belum pilih obat (badge tidak ditampilkan)
     *   - 'cukup'      → qty <= stok
     *   - 'kurang'     → qty > stok
     *
     * Catatan: hanya indikator visual + warning toast — tidak memblokir insert,
     * karena posting final tetap di antrian apotek (telaah resep) yang lebih otoritatif.
     */
    #[Computed]
    public function stokStatus(): string
    {
        if ($this->stokTersedia === null) {
            return 'idle';
        }
        $qty = (float) ($this->formEntryObat['qty'] ?? 0);
        return $qty > $this->stokTersedia ? 'kurang' : 'cukup';
    }

    protected function rules(): array
    {
        return [
            'formEntryObat.productId' => 'bail|required|exists:immst_products,product_id',
            'formEntryObat.price' => 'bail|required|numeric|min:0',
            'formEntryObat.qty' => 'bail|required|numeric|min:1',
            'formEntryObat.carapakai' => 'bail|required|max:25',
            'formEntryObat.kapsul' => 'bail|required|max:25',
            'formEntryObat.takar' => 'bail|required|string',
            'formEntryObat.expDate' => 'bail|required|date_format:d/m/Y',
            'formEntryObat.ket' => 'bail|nullable|string|max:100',
            'formEntryObat.catatanKhusus' => 'bail|nullable|string',
            'formEntryObat.etiketStatus' => 'bail|required|integer',
        ];
    }

    protected function messages(): array
    {
        return [
            'formEntryObat.productId.required' => ':attribute wajib dipilih.',
            'formEntryObat.productId.exists' => ':attribute tidak valid.',
            'formEntryObat.price.required' => ':attribute wajib diisi.',
            'formEntryObat.price.numeric' => ':attribute harus berupa angka.',
            'formEntryObat.price.min' => ':attribute minimal :min.',
            'formEntryObat.qty.required' => ':attribute wajib diisi.',
            'formEntryObat.qty.min' => ':attribute minimal 1.',
            'formEntryObat.qty.numeric' => ':attribute harus berupa angka.',
            'formEntryObat.carapakai.required' => ':attribute wajib diisi.',
            'formEntryObat.carapakai.max' => ':attribute maksimal :max karakter.',
            'formEntryObat.kapsul.required' => ':attribute wajib diisi.',
            'formEntryObat.kapsul.max' => ':attribute maksimal :max karakter.',
            'formEntryObat.takar.required' => ':attribute wajib diisi.',
            'formEntryObat.ket.max' => ':attribute maksimal 100 karakter.',
            'formEntryObat.expDate.required' => ':attribute wajib diisi.',
            'formEntryObat.expDate.date_format' => 'Format harus dd/mm/yyyy.',
            'formEntryObat.etiketStatus.required' => ':attribute wajib dipilih.',
            'formEntryObat.etiketStatus.integer' => ':attribute harus angka bulat.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formEntryObat.price' => 'Harga',
            'formEntryObat.qty' => 'Qty',
            'formEntryObat.carapakai' => 'x/Hari',
            'formEntryObat.kapsul' => 'Per minum',
            'formEntryObat.etiketStatus' => 'Etiket',
            'formEntryObat.productId' => 'Obat',
            'formEntryObat.takar' => 'Takar',
            'formEntryObat.ket' => 'Keterangan',
            'formEntryObat.expDate' => 'Exp. Date',
        ];
    }

    /* ===============================
     | INSERT OBAT
     =============================== */
    public function insertObat(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, transaksi terkunci.');
            return;
        }

        $this->validate();

        // Policy stok ditentukan oleh flag 'strict' di trait — block kalau gudang, warn kalau apotek.
        $policy = $this->terapkanKebijakanStok(self::SL_CODE_APOTEK, (string) $this->formEntryObat['productId'], (float) $this->formEntryObat['qty']);
        if (!$policy['boleh']) {
            $stokDisplay = rtrim(rtrim(number_format($policy['tersedia'], 2, ',', '.'), '0'), ',');
            $this->dispatch('toast', type: 'error', message: 'Stok ' . $this->namaLokasi(self::SL_CODE_APOTEK) . ' hanya ' . $stokDisplay . ' — tidak cukup.');
            return;
        }

        try {
            DB::transaction(function () {
                // Lock row RJ — cegah race condition sequence rjobat_dtl
                $this->lockRJRow($this->rjNo);

                $last = DB::table('rstxn_rjobats')->select(DB::raw('nvl(max(rjobat_dtl)+1,1) as rjobat_dtl_max'))->first();

                $expDateFormatted = Carbon::createFromFormat('d/m/Y', $this->formEntryObat['expDate'])->startOfDay()->format('Y-m-d H:i:s');

                DB::table('rstxn_rjobats')->insert([
                    'rjobat_dtl' => $last->rjobat_dtl_max,
                    'rj_no' => $this->rjNo,
                    'product_id' => $this->formEntryObat['productId'],
                    'qty' => $this->formEntryObat['qty'],
                    'price' => $this->formEntryObat['price'],
                    'rj_carapakai' => $this->formEntryObat['carapakai'],
                    'rj_kapsul' => $this->formEntryObat['kapsul'],
                    'rj_takar' => $this->formEntryObat['takar'],
                    'rj_ket' => $this->formEntryObat['ket'] ?: null,
                    'catatan_khusus' => $this->formEntryObat['catatanKhusus'] ?: '-',
                    'exp_date' => DB::raw("to_date('" . $expDateFormatted . "','yyyy-mm-dd hh24:mi:ss')"),
                    'etiket_status' => $this->formEntryObat['etiketStatus'],
                    // DDL tanpa DEFAULT → set explicit agar tidak NULL
                    'status_kronis' => 'N',
                    'qty_kronis' => 0,
                    'qty_bpjs' => 0,
                    'status_iter' => 'N',
                    'iter_qty' => 0,
                ]);

                $this->rjObat[] = [
                    'rjobatDtl' => (int) $last->rjobat_dtl_max,
                    'productId' => $this->formEntryObat['productId'],
                    'productName' => $this->formEntryObat['productName'],
                    'qty' => $this->formEntryObat['qty'],
                    'price' => $this->formEntryObat['price'],
                    'total' => $this->formEntryObat['price'] * $this->formEntryObat['qty'],
                    'carapakai' => $this->formEntryObat['carapakai'],
                    'kapsul' => $this->formEntryObat['kapsul'],
                    'takar' => $this->formEntryObat['takar'],
                    'ket' => $this->formEntryObat['ket'],
                    'expDate' => Carbon::createFromFormat('d/m/Y', $this->formEntryObat['expDate'])->format('Y-m-d'),
                    'expDateDisplay' => $this->formEntryObat['expDate'],
                    'catatanKhusus' => $this->formEntryObat['catatanKhusus'],
                    'etiketStatus' => $this->formEntryObat['etiketStatus'],
                    'statusKronis' => 'N',
                    'qtyKronis' => 0,
                    'qtyBpjs' => 0,
                    'statusIter' => 'N',
                    'iterQty' => 0,
                ];

                $this->appendAdminLogRJ($this->rjNo, 'Tambah Obat: ' . $this->formEntryObat['productName'] . ' x' . $this->formEntryObat['qty']);
            });

            // Warning saldo (warn-mode dari trait) — insert sudah lolos policy, tinggal beri tahu user.
            if (!$policy['cukup']) {
                $stokDisplay = rtrim(rtrim(number_format($policy['tersedia'], 2, ',', '.'), '0'), ',');
                $this->dispatch('toast', type: 'warning', message: 'Stok ' . $this->namaLokasi(self::SL_CODE_APOTEK) . ' hanya ' . $stokDisplay . ' — perlu dilengkapi dari gudang sebelum diserahkan.');
            }

            $this->resetFormEntry();
            $this->dispatch('focus-lov-obat-rj');
            $this->dispatch('administrasi-rj.updated');
            $this->dispatch('toast', type: 'success', message: 'Obat berhasil ditambahkan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    /* ===============================
     | INLINE EDIT — START / CANCEL
     =============================== */
    public function startEdit(int $rjobatDtl): void
    {
        if ($this->isFormLocked) {
            return;
        }

        $row = collect($this->rjObat)->firstWhere('rjobatDtl', $rjobatDtl);
        if (!$row) {
            return;
        }

        $this->editingDtl = $rjobatDtl;
        $this->editRow = [
            'qty' => $row['qty'],
            'carapakai' => $row['carapakai'],
            'kapsul' => $row['kapsul'],
            'takar' => $row['takar'],
            'ket' => $row['ket'] ?? '',
            'expDate' => $row['expDate'] ? Carbon::parse($row['expDate'])->format('d/m/Y') : '',
            'catatanKhusus' => $row['catatanKhusus'] ?? '-',
            'statusKronis' => $row['statusKronis'] ?? 'N',
            'qtyKronis' => $row['qtyKronis'] ?? 0,
            'qtyBpjs' => $row['qtyBpjs'] ?? 0,
            'statusIter' => $row['statusIter'] ?? 'N',
            'iterQty' => $row['iterQty'] ?? 0,
        ];
    }

    public function cancelEdit(): void
    {
        $this->editingDtl = null;
        $this->editRow = [];
        $this->resetValidation();
    }

    /* ===============================
     | TOGGLE STATUS ITER — server-state, semua pasien.
     | Hanya aktif jika dokter sudah klik Status Iter di e-resep (header status_iter='Y').
     =============================== */
    public function toggleStatusIter(): void
    {
        if ($this->isFormLocked || !$this->editingDtl || !$this->isIterEnabledByDokter) {
            return;
        }

        $new = ($this->editRow['statusIter'] ?? 'N') === 'Y' ? 'N' : 'Y';
        $this->editRow['statusIter'] = $new;

        // ON → iter_qty mulai 0, apoteker wajib mengisi minimal 1 (dicek di saveEdit)
        // OFF → reset iter_qty ke 0
        if ($new === 'N') {
            $this->editRow['iterQty'] = 0;
        }
    }

    /* ===============================
     | TOGGLE STATUS KRONIS — server-state (hindari desync Alpine x-toggle)
     =============================== */
    public function toggleStatusKronis(): void
    {
        if ($this->isFormLocked || !$this->editingDtl || !$this->isBpjsPatient) {
            return;
        }

        $new = ($this->editRow['statusKronis'] ?? 'N') === 'Y' ? 'N' : 'Y';
        $this->editRow['statusKronis'] = $new;

        if ($new === 'Y') {
            // Lookup tabel pembagian — kalau qty ada di tabel pakai split sesuai tabel.
            // Kalau tidak → fallback full BPJS, kronis 0 (user bisa adjust manual).
            $split = $this->lookupKronisSplit((float) ($this->editRow['qty'] ?? 0));
            $this->editRow['qtyBpjs'] = $split['bpjs'];
            $this->editRow['qtyKronis'] = $split['kronis'];
        } else {
            // OFF → reset 0/0 (akan tetap di-reset di saveEdit untuk safety)
            $this->editRow['qtyBpjs'] = 0;
            $this->editRow['qtyKronis'] = 0;
        }
    }

    /**
     * Tabel pembagian qty obat kronis BPJS (manual lookup).
     *  qty => [bpjs (porsi kecil, paket InaCBG ~7 hari), kronis (porsi besar, luar paket ~23 hari)]
     * Total selalu = qty.
     */
    private function lookupKronisSplit(float $qty): array
    {
        $table = [
            6   => [2,  4],
            8   => [2,  6],
            12  => [3,  9],
            15  => [4,  11],
            18  => [5,  13],
            20  => [5,  15],
            24  => [6,  18],
            30  => [7,  23],
            36  => [9,  27],
            38  => [9,  29],
            45  => [10, 35],
            48  => [12, 36],
            60  => [14, 46],
            90  => [21, 69],
            120 => [28, 92],
        ];

        $key = (int) $qty;
        if ((float) $key === $qty && isset($table[$key])) {
            return ['bpjs' => $table[$key][0], 'kronis' => $table[$key][1]];
        }

        // Tidak ada di tabel → full BPJS
        return ['bpjs' => $qty, 'kronis' => 0];
    }

    /* ===============================
     | INLINE EDIT — SAVE
     =============================== */
    public function saveEdit(): void
    {
        if ($this->isFormLocked || !$this->editingDtl) {
            return;
        }

        $this->validateOnly('editRow.qty', ['editRow.qty' => 'required|numeric|min:1'], [
            'editRow.qty.required' => ':attribute wajib diisi.',
            'editRow.qty.min' => ':attribute minimal 1.',
            'editRow.qty.numeric' => ':attribute harus berupa angka.',
        ], ['editRow.qty' => 'Qty']);
        $this->validateOnly('editRow.carapakai', ['editRow.carapakai' => 'required|max:25'], [
            'editRow.carapakai.required' => ':attribute wajib diisi.',
            'editRow.carapakai.max' => ':attribute maksimal :max karakter.',
        ], ['editRow.carapakai' => 'x/Hari']);
        $this->validateOnly('editRow.kapsul', ['editRow.kapsul' => 'required|max:25'], [
            'editRow.kapsul.required' => ':attribute wajib diisi.',
            'editRow.kapsul.max' => ':attribute maksimal :max karakter.',
        ], ['editRow.kapsul' => 'Per minum']);
        $this->validateOnly('editRow.takar', ['editRow.takar' => 'required|string'], ['editRow.takar.required' => ':attribute wajib diisi.'], [
            'editRow.takar' => 'Takar',
        ]);
        $this->validateOnly('editRow.ket', ['editRow.ket' => 'nullable|string|max:100'], ['editRow.ket.max' => ':attribute maksimal 100 karakter.'], [
            'editRow.ket' => 'Keterangan',
        ]);
        $this->validateOnly('editRow.expDate', ['editRow.expDate' => 'required|date_format:d/m/Y'], ['editRow.expDate.required' => ':attribute wajib diisi.', 'editRow.expDate.date_format' => 'Format harus dd/mm/yyyy.'], [
            'editRow.expDate' => 'Exp. Date',
        ]);

        // Normalisasi & validasi split kronis (hanya saat ON)
        $statusKronis = ($this->editRow['statusKronis'] ?? 'N') === 'Y' ? 'Y' : 'N';

        if ($statusKronis === 'Y') {
            $this->validateOnly('editRow.qtyBpjs', ['editRow.qtyBpjs' => 'required|numeric|min:0'], [
                'editRow.qtyBpjs.required' => ':attribute wajib diisi.',
                'editRow.qtyBpjs.min' => ':attribute tidak boleh negatif.',
                'editRow.qtyBpjs.numeric' => ':attribute harus berupa angka.',
            ], ['editRow.qtyBpjs' => 'Qty BPJS']);
            $this->validateOnly('editRow.qtyKronis', ['editRow.qtyKronis' => 'required|numeric|min:0'], [
                'editRow.qtyKronis.required' => ':attribute wajib diisi.',
                'editRow.qtyKronis.min' => ':attribute tidak boleh negatif.',
                'editRow.qtyKronis.numeric' => ':attribute harus berupa angka.',
            ], ['editRow.qtyKronis' => 'Qty Kronis']);

            $qty = (float) $this->editRow['qty'];
            $qtyBpjs = (float) $this->editRow['qtyBpjs'];
            $qtyKronis = (float) $this->editRow['qtyKronis'];

            if (abs($qtyBpjs + $qtyKronis - $qty) > 0.0001) {
                $this->addError('editRow.qtyBpjs', 'BPJS + Kronis (' . rtrim(rtrim(number_format($qtyBpjs + $qtyKronis, 2, '.', ''), '0'), '.') . ') harus sama dengan Qty (' . rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.') . ').');
                return;
            }

            $finalQtyBpjs = $qtyBpjs;
            $finalQtyKronis = $qtyKronis;
        } else {
            $finalQtyBpjs = 0;
            $finalQtyKronis = 0;
        }

        // Normalisasi & validasi iter
        $statusIter = ($this->editRow['statusIter'] ?? 'N') === 'Y' ? 'Y' : 'N';
        if ($statusIter === 'Y') {
            $this->validateOnly('editRow.iterQty', ['editRow.iterQty' => 'required|integer|min:1'], [
                'editRow.iterQty.required' => ':attribute wajib diisi.',
                'editRow.iterQty.min' => ':attribute minimal 1 kali.',
                'editRow.iterQty.integer' => ':attribute harus angka bulat.',
            ], ['editRow.iterQty' => 'Jumlah Iter']);
            $finalIterQty = (int) $this->editRow['iterQty'];
        } else {
            $finalIterQty = 0;
        }

        try {
            DB::transaction(function () use ($statusKronis, $finalQtyBpjs, $finalQtyKronis, $statusIter, $finalIterQty) {
                // Lock row RJ — update + array lokal harus atomik
                $this->lockRJRow($this->rjNo);

                $expDateFormatted = Carbon::createFromFormat('d/m/Y', $this->editRow['expDate'])->startOfDay()->format('Y-m-d H:i:s');

                DB::table('rstxn_rjobats')
                    ->where('rjobat_dtl', $this->editingDtl)
                    ->where('rj_no', $this->rjNo)
                    ->update([
                        'qty' => $this->editRow['qty'],
                        'rj_carapakai' => $this->editRow['carapakai'],
                        'rj_kapsul' => $this->editRow['kapsul'],
                        'rj_takar' => $this->editRow['takar'],
                        'rj_ket' => $this->editRow['ket'] ?: null,
                        'catatan_khusus' => $this->editRow['catatanKhusus'] ?: '-',
                        'exp_date' => DB::raw("to_date('" . $expDateFormatted . "','yyyy-mm-dd hh24:mi:ss')"),
                        'status_kronis' => $statusKronis,
                        'qty_bpjs' => $finalQtyBpjs,
                        'qty_kronis' => $finalQtyKronis,
                        'status_iter' => $statusIter,
                        'iter_qty' => $finalIterQty,
                    ]);

                $this->rjObat = collect($this->rjObat)
                    ->map(function ($item) use ($statusKronis, $finalQtyBpjs, $finalQtyKronis, $statusIter, $finalIterQty) {
                        if ($item['rjobatDtl'] !== $this->editingDtl) {
                            return $item;
                        }
                        return array_merge($item, [
                            'qty' => $this->editRow['qty'],
                            'total' => $item['price'] * $this->editRow['qty'],
                            'carapakai' => $this->editRow['carapakai'],
                            'kapsul' => $this->editRow['kapsul'],
                            'takar' => $this->editRow['takar'],
                            'ket' => $this->editRow['ket'],
                            'expDate' => Carbon::createFromFormat('d/m/Y', $this->editRow['expDate'])->format('Y-m-d'),
                            'expDateDisplay' => $this->editRow['expDate'],
                            'catatanKhusus' => $this->editRow['catatanKhusus'],
                            'statusKronis' => $statusKronis,
                            'qtyBpjs' => $finalQtyBpjs,
                            'qtyKronis' => $finalQtyKronis,
                            'statusIter' => $statusIter,
                            'iterQty' => $finalIterQty,
                        ]);
                    })
                    ->toArray();

                // Sinkron header rstxn_rjhdrs.status_kronis dengan kondisi terbaru obat
                $this->syncRJHdrsKronisStatus();
                // Catatan: header status_iter TIDAK di-sync dari obat-rj.
                // Otoritas iter ada di dokter (via e-resep toggle Status Iter).
                // Apoteker hanya detail qty per-obat; header tetap utuh sesuai keputusan dokter.

                $this->appendAdminLogRJ($this->rjNo, 'Edit Obat #' . $this->editingDtl);
            });

            $this->editingDtl = null;
            $this->editRow = [];
            $this->dispatch('administrasi-rj.updated');
            $this->dispatch('toast', type: 'success', message: 'Obat berhasil diperbarui.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    /* ===============================
     | REMOVE OBAT
     =============================== */
    public function removeObat(int $rjobatDtl): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, transaksi terkunci.');
            return;
        }

        try {
            DB::transaction(function () use ($rjobatDtl) {
                // Lock row RJ dulu
                $this->lockRJRow($this->rjNo);

                DB::table('rstxn_rjobats')->where('rjobat_dtl', $rjobatDtl)->where('rj_no', $this->rjNo)->delete();

                // Baris hasil "Ambil dari Racikan" dihapus → komponen racikannya bisa diambil lagi.
                if ($this->racikanSiap()) {
                    DB::table('rstxn_rjobatracikans')->where('rj_no', $this->rjNo)->where('admin_rjobat_dtl', $rjobatDtl)->update(['admin_rjobat_dtl' => null]);
                }

                $this->rjObat = collect($this->rjObat)->where('rjobatDtl', '!=', $rjobatDtl)->values()->toArray();

                // Sinkron header rstxn_rjhdrs.status_kronis (mungkin obat kronis terakhir baru saja dihapus)
                $this->syncRJHdrsKronisStatus();
                // Header status_iter tidak disinkron dari sini (otoritas dokter).

                $this->appendAdminLogRJ($this->rjNo, 'Hapus Obat #' . $rjobatDtl);
            });

            if ($this->editingDtl === $rjobatDtl) {
                $this->cancelEdit();
            }

            $this->muatRacikanEresep($this->rjNo);
            $this->dispatch('administrasi-rj.updated');
            $this->dispatch('toast', type: 'success', message: 'Obat berhasil dihapus.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    /* ===============================
     | SYNC HEADER status_kronis (denormalisasi dari RSTXN_RJOBATS)
     =============================== */
    private function syncRJHdrsKronisStatus(): void
    {
        if (!$this->rjNo) {
            return;
        }

        $hasKronis = DB::table('rstxn_rjobats')
            ->where('rj_no', $this->rjNo)
            ->where('status_kronis', 'Y')
            ->exists();

        DB::table('rstxn_rjhdrs')
            ->where('rj_no', $this->rjNo)
            ->update(['status_kronis' => $hasKronis ? 'Y' : 'N']);
    }

/* ===============================
     | CETAK ETIKET
     =============================== */
    public function cetakEtiketItem(int $rjobatDtl): void
    {
        $this->dispatch('cetak-etiket-obat.open', rjObatNo: $rjobatDtl);
    }

    /** Cetak semua etiket kunjungan ini — hanya baris yang toggle Etiket-nya aktif (etiket_status = 1). */
    public function cetakEtiketSemua(): void
    {
        if (!$this->rjNo) {
            return;
        }
        if (!collect($this->rjObat)->contains(fn($o) => (string) $o['etiketStatus'] === '1')) {
            $this->dispatch('toast', type: 'warning', message: 'Tidak ada obat dengan toggle Etiket aktif.');
            return;
        }
        $this->dispatch('cetak-etiket-obat.open-semua', rjNo: (int) $this->rjNo);
    }

    /** Toggle ikut/tidaknya satu obat di Cetak Semua Etiket (kolom etiket_status 1/0). */
    public function toggleEtiket(int $rjobatDtl): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, transaksi terkunci.');
            return;
        }

        $idx = collect($this->rjObat)->search(fn($o) => $o['rjobatDtl'] === $rjobatDtl);
        if ($idx === false) {
            return;
        }
        $baru = (string) $this->rjObat[$idx]['etiketStatus'] === '1' ? 0 : 1;

        DB::table('rstxn_rjobats')->where('rjobat_dtl', $rjobatDtl)->where('rj_no', $this->rjNo)->update(['etiket_status' => $baru]);
        $this->rjObat[$idx]['etiketStatus'] = $baru;
    }

    /* ===============================
     | RESET FORM ENTRY
     =============================== */
    public function resetFormEntry(): void
    {
        $this->reset(['formEntryObat']);
        $this->formEntryObat['qty'] = null;
        $this->formEntryObat['carapakai'] = null;
        $this->formEntryObat['kapsul'] = 1;
        $this->formEntryObat['takar'] = 'Tablet';
        $this->formEntryObat['catatanKhusus'] = '-';
        $this->formEntryObat['etiketStatus'] = 0;
        $this->stokTersedia = null;
        $this->resetValidation();
        $this->incrementVersion('modal-obat-rj');
    }
};
?>

<div class="space-y-4" wire:key="{{ $this->renderKey('modal-obat-rj', [$rjNo ?? 'new']) }}" x-data>

    {{-- LOCKED BANNER --}}
    @if ($isFormLocked)
        <div
            class="flex items-center gap-2 px-4 py-2.5 text-sm font-medium text-amber-700 bg-amber-50 border border-amber-200 rounded-xl dark:bg-amber-900/20 dark:border-amber-600 dark:text-amber-300">
            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                    d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
            </svg>
            Pasien sudah pulang — data obat terkunci, tidak dapat diubah.
        </div>
    @endif

    {{-- Kiri: form entri · Kanan: daftar data --}}
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-5 items-start">
        {{-- Kolom kiri: form entri + racikan dari e-resep --}}
        <div class="lg:col-span-2 space-y-4">
        {{-- FORM INPUT --}}
        <div class="p-4 border border-hairline rounded-2xl dark:border-gray-700 bg-surface-soft dark:bg-gray-800/40" x-data
            x-on:focus-lov-obat-rj.window="$nextTick(() => {
                const fokus = () => {
                    const el = $refs.lovObatRj?.querySelector('input');
                    if (!el || el === document.activeElement) return;
                    if (document.activeElement?.matches('input, select, textarea')) return;
                    el.focus();
                };
                fokus();
                setTimeout(fokus, 150);
            })"
            x-on:focus-input-qty-obat.window="$nextTick(() => { $refs.inputQty?.focus(); $refs.inputQty?.select(); })">

            @if ($isFormLocked)
                <p class="text-sm italic text-muted-soft dark:text-gray-600">Form input dinonaktifkan.</p>
            @elseif (empty($formEntryObat['productId']))
                {{-- Enter saat kolom cari masih kosong = selesai di tab ini → lompat ke Laboratorium. --}}
                <div x-ref="lovObatRj"
                    x-on:keydown.enter="if (!$event.target.value?.trim()) $dispatch('administrasi-rj-goto-tab', { tab: 'Laboratorium', focus: 'focus-panel-laboratorium-rj' })">
                    <livewire:lov.product.lov-product target="obat-rj" label="Cari Obat"
                        placeholder="Ketik nama/kode/kandungan obat..."
                        wire:key="lov-obat-rj-{{ $rjNo }}-{{ $renderVersions['modal-obat-rj'] ?? 0 }}" />
                </div>
            @else
                {{-- Identitas obat terpilih (read-only, hasil pilih LOV) --}}
                <div class="flex flex-wrap items-center mb-3 gap-x-3 gap-y-1">
                    <span
                        class="px-2 py-0.5 text-xs font-mono rounded-md border border-hairline dark:border-gray-700 bg-surface-soft dark:bg-gray-800 text-muted dark:text-gray-300">{{ $formEntryObat['productId'] }}</span>
                    <span
                        class="text-lg font-bold text-ink dark:text-gray-100">{{ $formEntryObat['productName'] }}</span>

                    {{-- Indikator saldo apotek — live ketika qty berubah --}}
                    @if ($this->stokStatus !== 'idle')
                        @php
                            $stokDisplay = rtrim(rtrim(number_format((float) $stokTersedia, 2, ',', '.'), '0'), ',');
                        @endphp
                        @if ($this->stokStatus === 'cukup')
                            <span class="inline-flex items-center gap-1 ml-auto text-sm font-medium text-green-700 dark:text-green-400"
                                title="Saldo Apotek">
                                <svg class="w-3 h-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M5 13l4 4L19 7" />
                                </svg>
                                Stok Apotek: {{ $stokDisplay }}
                            </span>
                        @else
                            <span class="inline-flex items-center gap-1 ml-auto text-sm font-medium text-red-700 dark:text-red-400"
                                title="Stok Apotek kurang dari qty diminta">
                                <svg class="w-3 h-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M12 9v2m0 4h.01M4.93 19h14.14a2 2 0 001.74-3l-7.07-12a2 2 0 00-3.48 0l-7.07 12a2 2 0 001.74 3z" />
                                </svg>
                                Stok Apotek: {{ $stokDisplay }} (kurang)
                            </span>
                        @endif
                    @endif
                </div>

                {{-- Semua field entri dalam satu baris (wrap otomatis di layar sempit) --}}
                <div class="flex flex-wrap items-start gap-2">
                    <div class="w-20">
                        <x-input-label value="Qty" class="mb-1" />
                        <x-text-input wire:model.live.debounce.150ms="formEntryObat.qty" :error="$errors->has('formEntryObat.qty')" placeholder="0"
                            class="w-full text-sm" x-ref="inputQty"
                            x-on:keyup.enter="$nextTick(() => $refs.inputHarga?.focus())" />
                        @error('formEntryObat.qty')
                            <x-input-error :messages="$message" class="mt-1" />
                        @enderror
                    </div>
                    <div class="w-28">
                        <x-input-label value="Harga" class="mb-1" />
                        <x-text-input-number wire:model="formEntryObat.price" :error="$errors->has('formEntryObat.price')" placeholder="Harga"
                            class="text-sm" x-ref="inputHarga"
                            x-on:keyup.enter="$el.blur(); $nextTick(() => $refs.inputCarapakai?.focus())" />
                        @error('formEntryObat.price')
                            <x-input-error :messages="$message" class="mt-1" />
                        @enderror
                    </div>
                    <div class="w-16">
                        <x-input-label value="x/Hari" class="mb-1" />
                        <x-text-input wire:model="formEntryObat.carapakai" :error="$errors->has('formEntryObat.carapakai')" placeholder="0" class="w-full text-sm"
                            x-ref="inputCarapakai" x-on:keyup.enter="$nextTick(() => $refs.inputKapsul?.focus())" />
                        @error('formEntryObat.carapakai')
                            <x-input-error :messages="$message" class="mt-1" />
                        @enderror
                    </div>
                    <div class="w-20">
                        <x-input-label value="Per Minum" class="mb-1" />
                        <x-text-input wire:model="formEntryObat.kapsul" :error="$errors->has('formEntryObat.kapsul')" placeholder="1" class="w-full text-sm"
                            x-ref="inputKapsul" x-on:keyup.enter="$nextTick(() => $refs.inputTakar?.focus())" />
                        @error('formEntryObat.kapsul')
                            <x-input-error :messages="$message" class="mt-1" />
                        @enderror
                    </div>
                    <div class="w-28">
                        <x-input-label value="Takar" class="mb-1" />
                        <x-select-input id="takar" wire:model="formEntryObat.takar" :error="$errors->has('formEntryObat.takar')" x-ref="inputTakar"
                            x-on:keyup.enter="$nextTick(() => document.getElementById('ket-obat-rj')?.focus())"
                            class="block w-full text-sm rounded-lg shadow-sm dark:bg-gray-700 dark:text-white focus:ring-brand-green focus:border-brand-green">
                            @foreach (\App\Support\Options\TakarObatOptions::daftar() as $opsiTakar)
                                <option value="{{ $opsiTakar }}">{{ $opsiTakar }}</option>
                            @endforeach
                        </x-select-input>
                        <x-input-error :messages="$errors->get('formEntryObat.takar')" class="mt-1" />
                    </div>
                    <div class="flex-1 min-w-[14rem]">
                        <x-input-label value="Keterangan" class="mb-1" />
                        <x-catatan-signa-combobox wireModel="formEntryObat.ket" :error="$errors->has('formEntryObat.ket')" :options="$this->signaCatatanOptions"
                            inputId="ket-obat-rj" placeholder="Pilih / ketik keterangan" :maxlength="100" class="text-sm"
                            enterAction="$nextTick(() => $refs.inputExpDate?.focus())" />
                        <x-input-error :messages="$errors->get('formEntryObat.ket')" class="mt-1" />
                    </div>
                    <div class="w-36">
                        <x-input-label value="Exp. Date" class="mb-1" />
                        <x-text-input wire:model="formEntryObat.expDate" :error="$errors->has('formEntryObat.expDate')" placeholder="dd/mm/yyyy" inputmode="numeric"
                            maxlength="10" class="w-full text-sm" x-ref="inputExpDate"
                            x-on:keydown.enter.prevent="$nextTick(() => $refs.inputCatatan?.focus())" />
                        @error('formEntryObat.expDate')
                            <x-input-error :messages="$message" class="mt-1" />
                        @enderror
                    </div>
                    <div class="flex-1 min-w-[8rem]">
                        <x-input-label value="Catatan Khusus" class="mb-1" />
                        <x-text-input wire:model="formEntryObat.catatanKhusus" :error="$errors->has('formEntryObat.catatanKhusus')" placeholder="Catatan..."
                            class="w-full text-sm" x-ref="inputCatatan" x-on:keydown.enter.prevent="$el.blur(); $wire.insertObat()" />
                        <x-input-error :messages="$errors->get('formEntryObat.catatanKhusus')" class="mt-1" />
                    </div>
                    <div class="w-24">
                        <x-input-label value="Etiket" class="mb-1" />
                        <x-select-input wire:model="formEntryObat.etiketStatus" :error="$errors->has('formEntryObat.etiketStatus')"
                            class="block w-full text-sm rounded-lg shadow-sm dark:bg-gray-700 dark:text-white focus:ring-brand-green focus:border-brand-green">
                            <option value="0">Belum</option>
                            <option value="1">Sudah</option>
                        </x-select-input>
                        <x-input-error :messages="$errors->get('formEntryObat.etiketStatus')" class="mt-1" />
                    </div>
                    <div class="flex items-center gap-2 pt-6 shrink-0">
                        <x-icon-button color="gray" type="button" wire:click.prevent="resetFormEntry"
                            title="Batal — kosongkan form entri">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </x-icon-button>
                    </div>
                </div>
                {{-- Petunjuk cara simpan — tombol Tambah sudah ditiadakan --}}
                <p class="mt-3 text-xs text-muted dark:text-gray-400">
                    Tekan <span class="px-1.5 py-0.5 font-semibold rounded border border-hairline bg-canvas text-body dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200">Enter</span>
                    di kolom terakhir untuk menyimpan.
                </p>
            @endif
        </div>

        {{-- RACIKAN DARI E-RESEP — bahan racikan tak ikut tagihan/stok sampai diambil ke daftar obat --}}
        @unless ($isFormLocked)
            <x-racikan-eresep.panel-ambil :racikanList="$racikanEresep" kunciWire="racikan-rj-{{ $rjNo }}" />
        @endunless
        </div>{{-- /kolom kiri --}}

        {{-- TABEL DATA --}}
        <div class="lg:col-span-3 overflow-hidden bg-canvas border border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left">
                    <thead
                        class="text-sm font-semibold tracking-wide text-left text-gray-600 uppercase dark:text-gray-300 bg-surface-soft dark:bg-gray-800/50">
                        <tr>
                            <th class="px-3 py-3">Obat</th>
                            <th class="px-3 py-3 text-right">Qty</th>
                            <th class="px-3 py-3 text-right">Harga</th>
                            <th class="px-3 py-3 text-right">Total</th>
                            <th class="px-3 py-3">Signa</th>
                            <th class="px-3 py-3 text-center">
                                <div class="flex items-center justify-center gap-2">
                                    <span>Etiket</span>
                                    @if (!empty($rjObat))
                                        {{-- Cetak Semua = langsung ke printer "etiket" via sirus-print-agent (bukan unduh PDF) --}}
                                        <x-secondary-button type="button" wire:click="cetakEtiketSemua" class="!p-2.5"
                                            wire:loading.attr="disabled" wire:target="cetakEtiketSemua"
                                            title="Cetak semua etiket yang toggle-nya aktif — langsung ke printer etiket (print agent)">
                                            <span wire:loading.remove wire:target="cetakEtiketSemua"><x-ikon nama="cetak" /></span>
                                            <span wire:loading wire:target="cetakEtiketSemua"><x-loading /></span>
                                        </x-secondary-button>
                                    @endif
                                </div>
                            </th>
                            @if (!$isFormLocked)
                                <th class="w-24 px-3 py-3 text-center">Aksi</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-hairline-soft dark:divide-gray-800">
                        @forelse ($rjObat as $item)
                            @php
                                $isEditing = $editingDtl === $item['rjobatDtl'];
                                $isKronisProduct = in_array((string) $item['productId'], $this->kronisProductIds, true);
                                $fmtNumView = fn($v) => rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.') ?:
                                '0';
                            @endphp

                            @if ($isEditing)
                                @php
                                    $editQtyNum = (float) ($editRow['qty'] ?? 0);
                                    $editBpjs = (float) ($editRow['qtyBpjs'] ?? 0);
                                    $editKronisQ = (float) ($editRow['qtyKronis'] ?? 0);
                                    $editSum = $editBpjs + $editKronisQ;
                                    $editSumOk = abs($editSum - $editQtyNum) < 0.0001;
                                    $editLabel =
                                        'text-[10px] uppercase font-semibold tracking-wide text-muted dark:text-gray-400 leading-none mb-1';
                                @endphp
                                {{-- BARIS EDIT — tata letaknya dibuat sama dengan form entri di kolom kiri --}}
                                <tr wire:key="obat-row-{{ $item['rjobatDtl'] }}-edit" x-data
                                    class="bg-blue-50 dark:bg-blue-900/20 transition">
                                    <td colspan="7" class="px-3 py-3">

                                        {{-- Identitas obat — sejajar dengan baris identitas di form entri --}}
                                        <div class="flex flex-wrap items-center mb-3 gap-x-3 gap-y-1">
                                            <span
                                                class="px-2 py-0.5 text-xs font-mono rounded-md border border-hairline dark:border-gray-700 bg-canvas dark:bg-gray-800 text-muted dark:text-gray-300">{{ $item['productId'] }}</span>
                                            <span
                                                class="text-lg font-bold text-ink dark:text-gray-100">{{ $item['productName'] }}</span>
                                            @if ($isKronisProduct)
                                                <span
                                                    class="inline-flex items-center px-1.5 py-0.5 text-[10px] font-semibold rounded bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-200"
                                                    title="Obat ini terdaftar di master Obat Kronis BPJS">
                                                    KRONIS
                                                </span>
                                            @endif
                                            <span class="ml-auto text-sm text-muted dark:text-gray-400">
                                                Total
                                                <span class="text-base font-bold text-ink dark:text-gray-100">Rp
                                                    {{ number_format($item['price'] * (float) ($editRow['qty'] ?? $item['qty'])) }}</span>
                                            </span>
                                        </div>

                                        {{-- Field — urutan & lebar mengikuti form entri --}}
                                        <div class="flex flex-wrap items-start gap-2">
                                            <div class="w-20">
                                                <x-input-label value="Qty" class="mb-1" />
                                                <x-text-input wire:model="editRow.qty" :error="$errors->has('editRow.qty')" class="w-full text-sm text-right"
                                                    x-ref="editQty"
                                                    x-init="$el.focus();
                                                    $el.select()"
                                                    x-on:keyup.enter="$nextTick(() => $refs.editCarapakai?.focus())" />
                                                <x-input-error :messages="$errors->get('editRow.qty')" class="mt-1" />
                                            </div>
                                            <div class="w-28">
                                                <x-input-label value="Harga" class="mb-1" />
                                                <x-text-input value="{{ number_format($item['price']) }}" disabled
                                                    class="w-full text-sm text-right" />
                                            </div>
                                            <div class="w-16">
                                                <x-input-label value="x/Hari" class="mb-1" />
                                                <x-text-input wire:model="editRow.carapakai" :error="$errors->has('editRow.carapakai')"
                                                    class="w-full text-sm text-center" x-ref="editCarapakai"
                                                    x-on:keyup.enter="$nextTick(() => $refs.editKapsul?.focus())" />
                                                <x-input-error :messages="$errors->get('editRow.carapakai')" class="mt-1" />
                                            </div>
                                            <div class="w-20">
                                                <x-input-label value="Per Minum" class="mb-1" />
                                                <x-text-input wire:model="editRow.kapsul" :error="$errors->has('editRow.kapsul')"
                                                    class="w-full text-sm text-center" x-ref="editKapsul"
                                                    x-on:keyup.enter="$nextTick(() => $refs.editTakar?.focus())" />
                                                <x-input-error :messages="$errors->get('editRow.kapsul')" class="mt-1" />
                                            </div>
                                            <div class="w-28">
                                                <x-input-label value="Takar" class="mb-1" />
                                                <x-select-input wire:model="editRow.takar" :error="$errors->has('editRow.takar')" x-ref="editTakar"
                                                    x-on:keyup.enter="$nextTick(() => document.getElementById('edit-ket-obat-rj')?.focus())"
                                                    class="block w-full text-sm rounded-lg shadow-sm dark:bg-gray-700 dark:text-white focus:ring-brand-green focus:border-brand-green">
                                                    @foreach (\App\Support\Options\TakarObatOptions::denganNilai($editRow['takar'] ?? null) as $opsiTakar)
                                                        <option value="{{ $opsiTakar }}">{{ $opsiTakar }}</option>
                                                    @endforeach
                                                </x-select-input>
                                                <x-input-error :messages="$errors->get('editRow.takar')" class="mt-1" />
                                            </div>
                                            <div class="flex-1 min-w-[14rem]">
                                                <x-input-label value="Keterangan" class="mb-1" />
                                                <x-catatan-signa-combobox wireModel="editRow.ket" :error="$errors->has('editRow.ket')" :options="$this->signaCatatanOptions"
                                                    inputId="edit-ket-obat-rj" placeholder="Pilih / ketik keterangan" :maxlength="100" class="text-sm"
                                                    enterAction="$nextTick(() => $refs.editExpDate?.focus())" />
                                                <x-input-error :messages="$errors->get('editRow.ket')" class="mt-1" />
                                            </div>
                                            <div class="w-36">
                                                <x-input-label value="Exp. Date" class="mb-1" />
                                                <x-text-input wire:model="editRow.expDate" :error="$errors->has('editRow.expDate')" placeholder="dd/mm/yyyy"
                                                    inputmode="numeric" maxlength="10" class="w-full text-sm"
                                                    x-ref="editExpDate"
                                                    x-on:keydown.enter.prevent="$nextTick(() => $refs.editCatatan?.focus())" />
                                                <x-input-error :messages="$errors->get('editRow.expDate')" class="mt-1" />
                                            </div>
                                            <div class="flex-1 min-w-[8rem]">
                                                <x-input-label value="Catatan Khusus" class="mb-1" />
                                                <x-text-input wire:model="editRow.catatanKhusus" placeholder="Catatan..."
                                                    class="w-full text-sm" x-ref="editCatatan"
                                                    x-on:keydown.enter.prevent="$el.blur(); $wire.saveEdit()" />
                                            </div>
                                            <div class="w-24">
                                                <x-input-label value="Etiket" class="mb-1" />
                                                <x-cetak-button wire:click="cetakEtiketItem({{ $item['rjobatDtl'] }})" title="Cetak etiket obat ini" />
                                            </div>
                                            @if (!$isFormLocked)
                                                <div class="flex items-center gap-2 pt-6 shrink-0">
                                                    <x-primary-button type="button" wire:click="saveEdit"
                                                        wire:loading.attr="disabled" wire:target="saveEdit">
                                                        <span wire:loading.remove wire:target="saveEdit" class="inline-flex items-center gap-2"><x-ikon nama="simpan" /> Simpan</span>
                                                        <span wire:loading wire:target="saveEdit"><x-loading /></span>
                                                    </x-primary-button>
                                                    <x-icon-button color="gray" type="button" wire:click="cancelEdit"
                                                        title="Batal — tutup baris edit">
                                                        <svg class="w-4 h-4" fill="none" stroke="currentColor"
                                                            viewBox="0 0 24 24">
                                                            <path stroke-linecap="round" stroke-linejoin="round"
                                                                stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                                        </svg>
                                                    </x-icon-button>
                                                </div>
                                            @endif
                                        </div>

                                        {{-- Kronis & Iter — hanya untuk pasien BPJS / setelah dokter menyalakan Iter.
                                             Ditaruh di baris sendiri karena kolom Qty terlalu sempit untuk menampungnya. --}}
                                        @if (
                                            ($isKronisProduct && $isBpjsPatient) ||
                                                $isIterEnabledByDokter ||
                                                ($editRow['statusKronis'] ?? 'N') === 'Y' ||
                                                ($editRow['statusIter'] ?? 'N') === 'Y')
                                            <div class="flex flex-wrap items-center gap-4 pt-3 mt-3 border-t border-hairline dark:border-gray-700">
                                                @if ($isKronisProduct && $isBpjsPatient)
                                                    <div class="flex items-center gap-2">
                                                        <x-toggle :current="$editRow['statusKronis'] ?? 'N'" trueValue="Y"
                                                            falseValue="N" wireClick="toggleStatusKronis"
                                                            :disabled="$isFormLocked">
                                                            Kronis
                                                        </x-toggle>
                                                    </div>
                                                @endif
                                                @if ($isKronisProduct && ($editRow['statusKronis'] ?? 'N') === 'Y')
                                                    <div class="flex items-center gap-2">
                                                        <div class="text-sm font-semibold whitespace-nowrap {{ $editSumOk ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400' }}"
                                                            title="{{ $editSumOk ? 'BPJS + Kronis = Qty' : 'BPJS + Kronis harus = Qty' }}">
                                                            BPJS + Kronis {{ $editSumOk ? '✓' : '✗' }}
                                                            {{ $fmtNumView($editSum) }}/{{ $fmtNumView($editQtyNum) }}
                                                        </div>
                                                        <div class="flex items-center gap-1">
                                                            <div class="w-20">
                                                                <x-text-input wire:model.live.debounce.250ms="editRow.qtyBpjs"
                                                                    placeholder="BPJS" class="text-sm text-right" />
                                                            </div>
                                                            <span class="text-xs text-muted-soft">+</span>
                                                            <div class="w-20">
                                                                <x-text-input
                                                                    wire:model.live.debounce.250ms="editRow.qtyKronis"
                                                                    placeholder="Kronis" class="text-sm text-right" />
                                                            </div>
                                                        </div>
                                                    </div>
                                                @endif
                                                @if ($isIterEnabledByDokter)
                                                    <div class="flex items-center gap-2">
                                                        <x-toggle :current="$editRow['statusIter'] ?? 'N'" trueValue="Y"
                                                            falseValue="N" wireClick="toggleStatusIter"
                                                            :disabled="$isFormLocked">
                                                            Iter
                                                        </x-toggle>
                                                    </div>
                                                @endif
                                                @if (($editRow['statusIter'] ?? 'N') === 'Y')
                                                    <div class="flex items-center gap-2">
                                                        <div
                                                            class="text-sm font-semibold whitespace-nowrap text-indigo-600 dark:text-indigo-400">
                                                            Jumlah Iter (kali)
                                                        </div>
                                                        <div class="w-20">
                                                            <x-text-input type="number" min="1"
                                                                wire:model.live.debounce.250ms="editRow.iterQty"
                                                                class="text-sm text-right" placeholder="0" />
                                                        </div>
                                                    </div>
                                                @endif
                                            </div>
                                        @endif

                                        {{-- Pesan validasi --}}
                                        @error('editRow.qtyBpjs')
                                            <p class="mt-1 text-sm text-red-500">{{ $message }}</p>
                                        @enderror
                                        @error('editRow.iterQty')
                                            <p class="mt-1 text-sm text-red-500">{{ $message }}</p>
                                        @enderror
                                    </td>
                                </tr>
                            @else
                                {{-- VIEW ROW (single) --}}
                                <tr wire:key="obat-row-{{ $item['rjobatDtl'] }}-view" x-data
                                    class="hover:bg-surface-soft dark:hover:bg-gray-800/40 transition">
                                    {{-- Obat --}}
                                    <td class="px-3 py-1.5 whitespace-nowrap">
                                        {{-- Badge KRONIS/ITER di baris atas — baris kode & nama bersih, kolom tak melebar --}}
                                        <div class="flex flex-col leading-tight">
                                            <div class="flex items-center gap-1.5">
                                                @if ($isKronisProduct)
                                                    <span
                                                        class="inline-flex items-center px-1.5 py-0.5 text-[10px] font-semibold rounded bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-200"
                                                        title="Obat ini terdaftar di master Obat Kronis BPJS">
                                                        KRONIS
                                                    </span>
                                                @endif
                                                @if (($item['statusIter'] ?? 'N') === 'Y')
                                                    <span
                                                        class="inline-flex items-center px-1.5 py-0.5 text-[10px] font-semibold rounded bg-indigo-100 text-indigo-800 dark:bg-indigo-900/30 dark:text-indigo-200"
                                                        title="Obat iter — boleh tebus ulang {{ (int) ($item['iterQty'] ?? 0) }}x">
                                                        ITER{{ (int) ($item['iterQty'] ?? 0) > 0 ? ' ' . (int) $item['iterQty'] . 'x' : '' }}
                                                    </span>
                                                @endif
                                            </div>
                                            <span class="text-ink dark:text-gray-200"><span class="text-muted dark:text-gray-400">{{ $item['productId'] }} -</span> {{ $item['productName'] }}</span>
                                        </div>
                                    </td>
                                    {{-- Qty (+ breakdown saat status_kronis='Y') --}}
                                    <td class="px-3 py-1.5 whitespace-nowrap">
                                        <div class="flex flex-col items-end leading-tight">
                                            <span
                                                class="text-right text-body dark:text-gray-300">{{ number_format($item['qty']) }}</span>
                                            @if (($item['statusKronis'] ?? 'N') === 'Y')
                                                <span class="text-[10px] text-amber-700 dark:text-amber-300 font-medium"
                                                    title="BPJS InaCBG: {{ $fmtNumView($item['qtyBpjs']) }} • Kronis: {{ $fmtNumView($item['qtyKronis']) }}">
                                                    B:{{ $fmtNumView($item['qtyBpjs']) }} •
                                                    K:{{ $fmtNumView($item['qtyKronis']) }}
                                                </span>
                                            @endif
                                            @if (($item['statusIter'] ?? 'N') === 'Y')
                                                <span class="text-[10px] text-indigo-700 dark:text-indigo-300 font-medium"
                                                    title="Iter — boleh tebus ulang {{ (int) ($item['iterQty'] ?? 0) }}x">
                                                    ITER {{ (int) ($item['iterQty'] ?? 0) }}x
                                                </span>
                                            @endif
                                        </div>
                                    </td>
                                    {{-- Harga --}}
                                    <td class="px-3 py-1.5 text-right text-body dark:text-gray-300 whitespace-nowrap">
                                        Rp {{ number_format($item['price']) }}
                                    </td>
                                    {{-- Total --}}
                                    <td
                                        class="px-3 py-1.5 font-semibold text-right text-ink dark:text-gray-200 whitespace-nowrap">
                                        Rp {{ number_format($item['total']) }}
                                    </td>
                                    {{-- Signa = aturan pakai + takaran + ket, exp. date & catatan --}}
                                    <td class="px-3 py-1.5">
                                        {{-- Signa = urutan etiket obat (cetak-etiket-obat-print): "1 X SEHARI 1 Tablet",
                                             "( KET )", lalu ED. Catatan khusus (tak ada di etiket) ikut baris ED. --}}
                                        @php
                                            $aturanPakai = trim((trim((string) $item['carapakai']) !== '' ? trim((string) $item['carapakai']) . ' X SEHARI ' : '') . trim($item['kapsul'] . ' ' . $item['takar']));
                                        @endphp
                                        <div class="flex flex-col gap-0.5 leading-tight">
                                            <span class="font-semibold whitespace-nowrap text-ink dark:text-gray-100">{{ $aturanPakai !== '' ? $aturanPakai : '-' }}</span>
                                            @if (!empty($item['ket']) && $item['ket'] !== '-')
                                                <span class="font-medium uppercase text-body-strong dark:text-gray-200">( {{ $item['ket'] }} )</span>
                                            @endif
                                            <span class="text-body dark:text-gray-300">
                                                <span class="whitespace-nowrap"><span class="text-muted dark:text-gray-400">ED :</span> {{ $item['expDateDisplay'] ?? '-' }}</span>
                                                @if (!empty($item['catatanKhusus']) && $item['catatanKhusus'] !== '-')
                                                    <span class="font-medium text-amber-800 dark:text-amber-300">&middot;&nbsp;{{ $item['catatanKhusus'] }}</span>
                                                @endif
                                            </span>
                                        </div>
                                    </td>
                                    {{-- Etiket --}}
                                    <td class="px-3 py-1.5 whitespace-nowrap">
                                        {{-- Toggle = ikut Cetak Semua Etiket; ikon printer = cetak etiket baris ini saja --}}
                                        <div class="flex items-center justify-center gap-2">
                                            <x-toggle :current="(string) $item['etiketStatus']" trueValue="1" falseValue="0"
                                                :disabled="$isFormLocked"
                                                wireClick="toggleEtiket({{ $item['rjobatDtl'] }})"
                                                title="Ikut dicetak di Cetak Semua Etiket" />
                                            <x-cetak-button wire:click="cetakEtiketItem({{ $item['rjobatDtl'] }})" title="Cetak etiket obat ini" />
                                        </div>
                                    </td>
                                    {{-- Aksi --}}
                                    @if (!$isFormLocked)
                                        <td class="px-3 py-1.5 whitespace-nowrap">
                                            <div class="flex items-center gap-1">
                                                <x-icon-button color="gray" type="button" wire:click="startEdit({{ $item['rjobatDtl'] }})"
                                                    title="Edit baris obat ini">
                                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                            d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                                                    </svg>
                                                </x-icon-button>
                                                <x-hapus-button action="removeObat({{ $item['rjobatDtl'] }})" title="Hapus Obat" message="Obat ini akan dihapus. Lanjutkan?" />
                                            </div>
                                        </td>
                                    @endif
                                </tr>
                            @endif
                        @empty
                            <tr>
                                <td colspan="{{ $isFormLocked ? 6 : 7 }}"
                                    class="px-4 py-10 text-sm text-center text-muted-soft dark:text-gray-600">
                                    <svg class="w-8 h-8 mx-auto mb-2 opacity-40" fill="none" stroke="currentColor"
                                        viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                                            d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2" />
                                    </svg>
                                    Belum ada data obat
                                </td>
                            </tr>
                        @endforelse
                    </tbody>

                    @if (!empty($rjObat))
                        <tfoot class="border-t border-hairline bg-surface-soft dark:bg-gray-800/50 dark:border-gray-700">
                            <tr>
                                <td colspan="3"
                                    class="px-3 py-3 text-sm font-semibold text-muted dark:text-gray-400">Total</td>
                                <td class="px-3 py-3 text-sm font-bold text-right whitespace-nowrap text-ink dark:text-white">
                                    Rp {{ number_format(collect($rjObat)->sum('total')) }}
                                </td>
                                <td colspan="{{ $isFormLocked ? 2 : 3 }}"></td>
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
        </div>
    </div>

    <livewire:pages::components.rekam-medis.rj.etiket-obat.cetak-etiket-obat wire:key="cetak-etiket-obat" />

</div>
