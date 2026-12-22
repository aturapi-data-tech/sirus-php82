<?php
// resources/views/pages/transaksi/ugd/administrasi-ugd/obat-ugd.blade.php

use Livewire\Component;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Computed;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Stock\StockBalanceTrait;
use App\Support\RacikanEresep;

new class extends Component {
    use EmrUGDTrait, WithRenderVersioningTrait, StockBalanceTrait;

    /** Sumber obat resep UGD = Apotek (sama dengan RJ). */
    private const SL_CODE_APOTEK = '02';

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-obat-ugd'];

    public bool $isFormLocked = false;
    public ?int $rjNo = null;
    public array $rjObat = [];

    // Saldo stok apotek untuk obat yang sedang dipilih di form entry.
    public ?float $stokTersedia = null;

    #[Locked] // kunci record — tak boleh diubah dari klien (celah ID)
    public ?int $editingDtl = null;
    public array $editRow = [];

    /** Bahan racikan e-resep kunjungan ini untuk "Ambil dari Racikan" (App\Support\RacikanEresep). */
    public array $racikanEresep = [];
    /** Qty yang akan diambil per bahan, kunci = rstxn_ugdobatracikans.rjobat_dtl (awalnya = qty usulan). */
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
    #[On('ugd.administrasi-selesai')]
    public function onAdministrasiSelesai(int $rjNo): void
    {
        // Re-check status DB — lock kalau completed, unlock kalau di-batal-kan.
        if ((int) ($this->rjNo ?? 0) === $rjNo) {
            $this->isFormLocked = $this->checkUGDStatus($this->rjNo);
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
            $this->loadData($this->rjNo);
            $this->isFormLocked = $this->checkUGDStatus($this->rjNo);
        }
    }

    /* ===============================
     | LOAD DATA
     =============================== */
    private function loadData(int $rjNo): void
    {
        $this->rjObat = DB::table('rstxn_ugdobats')
            ->join('immst_products', 'immst_products.product_id', 'rstxn_ugdobats.product_id')
            ->select('rstxn_ugdobats.rjobat_dtl', 'rstxn_ugdobats.product_id', 'immst_products.product_name', 'rstxn_ugdobats.qty', 'rstxn_ugdobats.price', 'rstxn_ugdobats.ugd_carapakai', 'rstxn_ugdobats.ugd_kapsul', 'rstxn_ugdobats.ugd_takar', 'rstxn_ugdobats.ugd_ket', 'rstxn_ugdobats.exp_date', 'rstxn_ugdobats.catatan_khusus', 'rstxn_ugdobats.etiket_status')
            ->where('rstxn_ugdobats.rj_no', $rjNo)
            ->orderBy('rstxn_ugdobats.rjobat_dtl')
            ->get()
            ->map(
                fn($r) => [
                    'rjobatDtl' => (int) $r->rjobat_dtl,
                    'productId' => $r->product_id,
                    'productName' => $r->product_name,
                    'qty' => $r->qty,
                    'price' => $r->price,
                    'total' => $r->price * $r->qty,
                    'carapakai' => $r->ugd_carapakai,
                    'kapsul' => $r->ugd_kapsul,
                    'takar' => $r->ugd_takar,
                    'ket' => $r->ugd_ket,
                    'expDate' => $r->exp_date,
                    'expDateDisplay' => $r->exp_date ? Carbon::parse($r->exp_date)->format('d/m/Y') : '-',
                    'catatanKhusus' => $r->catatan_khusus,
                    'etiketStatus' => $r->etiket_status,
                ],
            )
            ->toArray();

        $this->muatRacikanEresep($rjNo);
    }

    /* ===============================
     | RACIKAN E-RESEP → AMBIL KE ADMINISTRASI OBAT
     =============================== */

    /** Penanda "sudah diambil" = rstxn_ugdobatracikans.admin_rjobat_dtl (lihat App\Support\RacikanEresep). */
    private function racikanSiap(): bool
    {
        return RacikanEresep::strukturSiap('rstxn_ugdobatracikans', 'admin_rjobat_dtl');
    }

    private function muatRacikanEresep(int $rjNo): void
    {
        $this->racikanEresep = [];

        if (!$this->racikanSiap()) {
            return;
        }

        // Bahan racikan dibaca dari JSON e-resep (sama seperti RI). Qty usulan hanya awal —
        // apoteker bebas mengubah qty / mengganti obat di baris Administrasi Obat.
        $bahanJson = collect($this->findDataUGD($rjNo)['eresepRacikan'] ?? [])->filter(fn($entri) => !empty($entri['rjObatDtl']))->values();
        if ($bahanJson->isEmpty()) {
            return;
        }

        // Penanda "sudah diambil" tetap di tabel racikan (kolom admin_rjobat_dtl), kunci = rjObatDtl.
        $sudahDiambil = DB::table('rstxn_ugdobatracikans')->where('rj_no', $rjNo)->whereNotNull('admin_rjobat_dtl')->pluck('rjobat_dtl')->map(fn($kunci) => (int) $kunci)->all();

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
                $this->lockUGDRow($this->rjNo);

                // Cek ulang di DB — tab/pengguna lain bisa saja baru mengambilnya.
                $sudahDiambil = DB::table('rstxn_ugdobatracikans')->where('rj_no', $this->rjNo)->where('rjobat_dtl', $racikan['kunci'])->value('admin_rjobat_dtl');
                if ($sudahDiambil) {
                    throw new \RuntimeException('Komponen racikan ini sudah diambil.');
                }

                $last = DB::table('rstxn_ugdobats')->select(DB::raw('nvl(max(rjobat_dtl)+1,1) as rjobat_dtl_max'))->first();
                $rjDate = DB::table('rstxn_ugdhdrs')->where('rj_no', $this->rjNo)->value('rj_date');
                $expDate = ($rjDate ? Carbon::parse($rjDate) : Carbon::now())->addDays(30)->startOfDay()->format('Y-m-d H:i:s');

                DB::table('rstxn_ugdobats')->insert([
                    'rjobat_dtl' => $last->rjobat_dtl_max,
                    'rj_no' => $this->rjNo,
                    'product_id' => $racikan['productId'],
                    'qty' => $qty,
                    'price' => $racikan['price'],
                    'ugd_carapakai' => mb_substr($racikan['signaX'] !== '' ? $racikan['signaX'] : '1', 0, 25),
                    'ugd_kapsul' => mb_substr($racikan['signaHari'] !== '' ? $racikan['signaHari'] : '1', 0, 25),
                    'ugd_takar' => RacikanEresep::takaran($racikan),
                    'ugd_ket' => 'RACIKAN ' . $racikan['noRacikan'],
                    'catatan_khusus' => '-',
                    'exp_date' => DB::raw("to_date('" . $expDate . "','yyyy-mm-dd hh24:mi:ss')"),
                    // Etiket racikan dicetak per racikan, bukan per bahan
                    'etiket_status' => 0,
                ]);

                $ditandai = DB::table('rstxn_ugdobatracikans')->where('rj_no', $this->rjNo)->where('rjobat_dtl', $racikan['kunci'])->update(['admin_rjobat_dtl' => $last->rjobat_dtl_max]);
                if ($ditandai !== 1) {
                    // Tanpa baris tabel penanda tak tersimpan → batalkan supaya tak bisa diambil dobel.
                    throw new \RuntimeException('Bahan racikan tak ditemukan di tabel e-resep — tambahkan manual lewat Cari Obat.');
                }

                $this->appendAdminLogUGD($this->rjNo, 'Ambil Racikan ' . $racikan['noRacikan'] . ': ' . $racikan['productName'] . ' x' . $qty);
            });

            if (!$policy['cukup']) {
                $stokDisplay = rtrim(rtrim(number_format($policy['tersedia'], 2, ',', '.'), '0'), ',');
                $this->dispatch('toast', type: 'warning', message: 'Stok ' . $this->namaLokasi(self::SL_CODE_APOTEK) . ' hanya ' . $stokDisplay . ' — perlu dilengkapi dari gudang sebelum diserahkan.');
            }

            unset($this->qtyAmbilRacikan[$kunci]);
            $this->loadData($this->rjNo);
            $this->dispatch('administrasi-ugd.updated');
            $this->dispatch('toast', type: 'success', message: $racikan['productName'] . ' x' . $qty . ' diambil dari racikan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
            $this->loadData($this->rjNo);
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    /* ===============================
     | LISTENER
     =============================== */
    #[On('administrasi-obat-ugd.updated')]
    public function onAdministrasiUpdated(): void
    {
        if ($this->rjNo) {
            $this->loadData($this->rjNo);
        }
    }

    /* ===============================
     | LOV SELECTED
     =============================== */
    #[On('lov.selected.obat-ugd')]
    public function onProductSelected(?array $payload): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form dalam mode read-only.');
            return;
        }
        if (!$payload) {
            $this->formEntryObat['productId'] = $this->formEntryObat['productName'] = $this->formEntryObat['price'] = '';
            $this->stokTersedia = null;
            return;
        }
        $rjDate = DB::table('rstxn_ugdhdrs')->where('rj_no', $this->rjNo)->value('rj_date');
        $this->formEntryObat['productId'] = $payload['product_id'];
        $this->formEntryObat['productName'] = $payload['product_name'];
        $this->formEntryObat['price'] = $payload['sales_price'];
        $this->formEntryObat['expDate'] = ($rjDate ? Carbon::parse($rjDate) : Carbon::now())->addDays(30)->format('d/m/Y');

        // Muat saldo apotek begitu obat dipilih — badge stok langsung tampil sebelum user ketik qty.
        $this->stokTersedia = $this->saldoStok(self::SL_CODE_APOTEK, (string) $payload['product_id']);

        $this->dispatch('focus-input-qty-obat-ugd');
    }

    /**
     * Status pengecekan stok untuk qty yang sedang diketik di form entry.
     *   'idle'   → belum pilih obat (badge tidak ditampilkan)
     *   'cukup'  → qty <= stok
     *   'kurang' → qty > stok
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

        // Policy stok ditentukan oleh flag 'strict' di trait — block kalau lokasi strict.
        $policy = $this->terapkanKebijakanStok(self::SL_CODE_APOTEK, (string) $this->formEntryObat['productId'], (float) $this->formEntryObat['qty']);
        if (!$policy['boleh']) {
            $stokDisplay = rtrim(rtrim(number_format($policy['tersedia'], 2, ',', '.'), '0'), ',');
            $this->dispatch('toast', type: 'error', message: 'Stok ' . $this->namaLokasi(self::SL_CODE_APOTEK) . ' hanya ' . $stokDisplay . ' — tidak cukup.');
            return;
        }

        try {
            DB::transaction(function () {
                $this->lockUGDRow($this->rjNo);
                $last = DB::table('rstxn_ugdobats')->select(DB::raw('nvl(max(rjobat_dtl)+1,1) as rjobat_dtl_max'))->first();
                $expDateFormatted = Carbon::createFromFormat('d/m/Y', $this->formEntryObat['expDate'])->startOfDay()->format('Y-m-d H:i:s');
                DB::table('rstxn_ugdobats')->insert([
                    'rjobat_dtl' => $last->rjobat_dtl_max,
                    'rj_no' => $this->rjNo,
                    'product_id' => $this->formEntryObat['productId'],
                    'qty' => $this->formEntryObat['qty'],
                    'price' => $this->formEntryObat['price'],
                    'ugd_carapakai' => $this->formEntryObat['carapakai'],
                    'ugd_kapsul' => $this->formEntryObat['kapsul'],
                    'ugd_takar' => $this->formEntryObat['takar'],
                    'ugd_ket' => $this->formEntryObat['ket'] ?: null,
                    'catatan_khusus' => $this->formEntryObat['catatanKhusus'] ?: '-',
                    'exp_date' => DB::raw("to_date('" . $expDateFormatted . "','yyyy-mm-dd hh24:mi:ss')"),
                    'etiket_status' => $this->formEntryObat['etiketStatus'],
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
                ];

                $this->appendAdminLogUGD($this->rjNo, 'Tambah Obat: ' . $this->formEntryObat['productName'] . ' x' . $this->formEntryObat['qty']);
            });
            // Warning saldo (warn-mode dari trait) — insert sudah lolos policy, tinggal beri tahu user.
            if (!$policy['cukup']) {
                $stokDisplay = rtrim(rtrim(number_format($policy['tersedia'], 2, ',', '.'), '0'), ',');
                $this->dispatch('toast', type: 'warning', message: 'Stok ' . $this->namaLokasi(self::SL_CODE_APOTEK) . ' hanya ' . $stokDisplay . ' — perlu dilengkapi dari gudang sebelum diserahkan.');
            }

            $this->resetFormEntry();
            $this->dispatch('focus-lov-obat-ugd');
            $this->dispatch('administrasi-ugd.updated');
            $this->dispatch('toast', type: 'success', message: 'Obat berhasil ditambahkan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    /* ===============================
     | INLINE EDIT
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
        ];
    }

    public function cancelEdit(): void
    {
        $this->editingDtl = null;
        $this->editRow = [];
        $this->resetValidation();
    }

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
        try {
            DB::transaction(function () {
                $this->lockUGDRow($this->rjNo);
                $expDateFormatted = Carbon::createFromFormat('d/m/Y', $this->editRow['expDate'])->startOfDay()->format('Y-m-d H:i:s');
                DB::table('rstxn_ugdobats')
                    ->where('rjobat_dtl', $this->editingDtl)
                    ->where('rj_no', $this->rjNo)
                    ->update([
                        'qty' => $this->editRow['qty'],
                        'ugd_carapakai' => $this->editRow['carapakai'],
                        'ugd_kapsul' => $this->editRow['kapsul'],
                        'ugd_takar' => $this->editRow['takar'],
                        'ugd_ket' => $this->editRow['ket'] ?: null,
                        'catatan_khusus' => $this->editRow['catatanKhusus'] ?: '-',
                        'exp_date' => DB::raw("to_date('" . $expDateFormatted . "','yyyy-mm-dd hh24:mi:ss')"),
                    ]);
                $this->rjObat = collect($this->rjObat)
                    ->map(
                        fn($item) => $item['rjobatDtl'] !== $this->editingDtl
                            ? $item
                            : array_merge($item, [
                                'qty' => $this->editRow['qty'],
                                'total' => $item['price'] * $this->editRow['qty'],
                                'carapakai' => $this->editRow['carapakai'],
                                'kapsul' => $this->editRow['kapsul'],
                                'takar' => $this->editRow['takar'],
                                'ket' => $this->editRow['ket'],
                                'expDate' => Carbon::createFromFormat('d/m/Y', $this->editRow['expDate'])->format('Y-m-d'),
                                'expDateDisplay' => $this->editRow['expDate'],
                                'catatanKhusus' => $this->editRow['catatanKhusus'],
                            ]),
                    )
                    ->toArray();

                $this->appendAdminLogUGD($this->rjNo, 'Edit Obat #' . $this->editingDtl);
            });
            $this->editingDtl = null;
            $this->editRow = [];
            $this->dispatch('administrasi-ugd.updated');
            $this->dispatch('toast', type: 'success', message: 'Obat berhasil diperbarui.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    /* ===============================
     | REMOVE
     =============================== */
    public function removeObat(int $rjobatDtl): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, transaksi terkunci.');
            return;
        }
        try {
            DB::transaction(function () use ($rjobatDtl) {
                $this->lockUGDRow($this->rjNo);
                DB::table('rstxn_ugdobats')->where('rjobat_dtl', $rjobatDtl)->where('rj_no', $this->rjNo)->delete();
                // Baris hasil "Ambil dari Racikan" dihapus → bahan racikannya bisa diambil lagi.
                if ($this->racikanSiap()) {
                    DB::table('rstxn_ugdobatracikans')->where('rj_no', $this->rjNo)->where('admin_rjobat_dtl', $rjobatDtl)->update(['admin_rjobat_dtl' => null]);
                }
                $this->rjObat = collect($this->rjObat)->where('rjobatDtl', '!=', $rjobatDtl)->values()->toArray();
                $this->appendAdminLogUGD($this->rjNo, 'Hapus Obat #' . $rjobatDtl);
            });
            if ($this->editingDtl === $rjobatDtl) {
                $this->cancelEdit();
            }
            $this->muatRacikanEresep($this->rjNo);
            $this->dispatch('administrasi-ugd.updated');
            $this->dispatch('toast', type: 'success', message: 'Obat berhasil dihapus.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    /* ===============================
     | CETAK ETIKET
     =============================== */
    public function cetakEtiketItem(int $rjobatDtl): void
    {
        $this->dispatch('cetak-etiket-obat-ugd.open', rjObatNo: $rjobatDtl);
    }

    /** Cetak semua etiket — hanya baris yang toggle Etiket-nya aktif (etiket_status = 1). */
    public function cetakEtiketSemua(): void
    {
        if (!$this->rjNo) {
            return;
        }
        if (!collect($this->rjObat)->contains(fn($o) => (string) $o['etiketStatus'] === '1')) {
            $this->dispatch('toast', type: 'warning', message: 'Tidak ada obat dengan toggle Etiket aktif.');
            return;
        }
        $this->dispatch('cetak-etiket-obat-ugd.open-semua', rjNo: (int) $this->rjNo);
    }

    /** Toggle ikut/tidaknya satu obat di Cetak Semua Etiket (kolom etiket_status 1/0). */
    public function toggleEtiket(int $dtl): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, transaksi terkunci.');
            return;
        }

        $idx = collect($this->rjObat)->search(fn($o) => (int) $o['rjobatDtl'] === $dtl);
        if ($idx === false) {
            return;
        }
        $baru = (string) $this->rjObat[$idx]['etiketStatus'] === '1' ? 0 : 1;

        DB::table('rstxn_ugdobats')->where('rjobat_dtl', $dtl)->where('rj_no', $this->rjNo)->update(['etiket_status' => $baru]);
        $this->rjObat[$idx]['etiketStatus'] = $baru;
    }

    /* ===============================
     | RESET FORM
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
        $this->incrementVersion('modal-obat-ugd');
    }
};
?>

<div class="space-y-4" wire:key="{{ $this->renderKey('modal-obat-ugd', [$rjNo ?? 'new']) }}" x-data>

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
            x-on:focus-lov-obat-ugd.window="$nextTick(() => {
                const fokus = () => {
                    const el = $refs.lovObatUgd?.querySelector('input');
                    if (!el || el === document.activeElement) return;
                    if (document.activeElement?.matches('input, select, textarea')) return;
                    el.focus();
                };
                fokus();
                setTimeout(fokus, 150);
            })"
            x-on:focus-input-qty-obat-ugd.window="$nextTick(() => { $refs.inputQty?.focus(); $refs.inputQty?.select(); })">

            @if ($isFormLocked)
                <p class="text-sm italic text-muted-soft dark:text-gray-600">Form input dinonaktifkan.</p>
            @elseif (empty($formEntryObat['productId']))
                {{-- Enter saat kolom cari masih kosong = selesai di tab ini → lompat ke Laboratorium. --}}
                <div x-ref="lovObatUgd"
                    x-on:keydown.enter="if (!$event.target.value?.trim()) $dispatch('administrasi-ugd-goto-tab', { tab: 'Laboratorium', focus: 'focus-panel-laboratorium-ugd' })">
                    <livewire:lov.product.lov-product target="obat-ugd" label="Cari Obat"
                        placeholder="Ketik nama/kode/kandungan obat..."
                        wire:key="lov-obat-ugd-{{ $rjNo }}-{{ $renderVersions['modal-obat-ugd'] ?? 0 }}" />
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
                        <x-input-error :messages="$errors->get('formEntryObat.qty')" class="mt-1" />
                    </div>
                    <div class="w-28">
                        <x-input-label value="Harga" class="mb-1" />
                        <x-text-input-number wire:model="formEntryObat.price" :error="$errors->has('formEntryObat.price')" placeholder="Harga"
                            class="text-sm" x-ref="inputHarga"
                            x-on:keyup.enter="$el.blur(); $nextTick(() => $refs.inputCarapakai?.focus())" />
                        <x-input-error :messages="$errors->get('formEntryObat.price')" class="mt-1" />
                    </div>
                    <div class="w-16">
                        <x-input-label value="x/Hari" class="mb-1" />
                        <x-text-input wire:model="formEntryObat.carapakai" :error="$errors->has('formEntryObat.carapakai')" placeholder="0" class="w-full text-sm"
                            x-ref="inputCarapakai" x-on:keyup.enter="$nextTick(() => $refs.inputKapsul?.focus())" />
                        <x-input-error :messages="$errors->get('formEntryObat.carapakai')" class="mt-1" />
                    </div>
                    <div class="w-20">
                        <x-input-label value="Per Minum" class="mb-1" />
                        <x-text-input wire:model="formEntryObat.kapsul" :error="$errors->has('formEntryObat.kapsul')" placeholder="1" class="w-full text-sm"
                            x-ref="inputKapsul" x-on:keyup.enter="$nextTick(() => $refs.inputTakar?.focus())" />
                        <x-input-error :messages="$errors->get('formEntryObat.kapsul')" class="mt-1" />
                    </div>
                    <div class="w-28">
                        <x-input-label value="Takar" class="mb-1" />
                        <x-select-input wire:model="formEntryObat.takar" :error="$errors->has('formEntryObat.takar')" x-ref="inputTakar"
                            x-on:keyup.enter="$nextTick(() => document.getElementById('ket-obat-ugd')?.focus())"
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
                            inputId="ket-obat-ugd" placeholder="Pilih / ketik keterangan" :maxlength="100" class="text-sm"
                            enterAction="$nextTick(() => $refs.inputExpDate?.focus())" />
                        <x-input-error :messages="$errors->get('formEntryObat.ket')" class="mt-1" />
                    </div>
                    <div class="w-36">
                        <x-input-label value="Exp. Date" class="mb-1" />
                        <x-text-input wire:model="formEntryObat.expDate" :error="$errors->has('formEntryObat.expDate')" placeholder="dd/mm/yyyy" inputmode="numeric"
                            maxlength="10" class="w-full text-sm" x-ref="inputExpDate"
                            x-on:keydown.enter.prevent="$nextTick(() => $refs.inputCatatan?.focus())" />
                        <x-input-error :messages="$errors->get('formEntryObat.expDate')" class="mt-1" />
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
            <x-racikan-eresep.panel-ambil :racikanList="$racikanEresep" kunciWire="racikan-ugd-{{ $rjNo }}" />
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
                            @php $isEditing = $editingDtl === $item['rjobatDtl']; @endphp
                            @if ($isEditing)
                                {{-- BARIS EDIT — tata letaknya dibuat sama dengan form entri di kolom kiri --}}
                                <tr wire:key="obat-row-{{ $item['rjobatDtl'] }}-edit" x-data
                                    class="bg-blue-50 dark:bg-blue-900/20 transition">
                                    <td colspan="{{ $isFormLocked ? 6 : 7 }}" class="px-3 py-3">

                                        {{-- Identitas obat — sejajar dengan baris identitas di form entri --}}
                                        <div class="flex flex-wrap items-center mb-3 gap-x-3 gap-y-1">
                                            <span
                                                class="px-2 py-0.5 text-xs font-mono rounded-md border border-hairline dark:border-gray-700 bg-canvas dark:bg-gray-800 text-muted dark:text-gray-300">{{ $item['productId'] }}</span>
                                            <span
                                                class="text-lg font-bold text-ink dark:text-gray-100">{{ $item['productName'] }}</span>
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
                                                    x-on:keyup.enter="$nextTick(() => document.getElementById('edit-ket-obat-ugd')?.focus())"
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
                                                    inputId="edit-ket-obat-ugd" placeholder="Pilih / ketik keterangan" :maxlength="100" class="text-sm"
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

                                    </td>
                                </tr>
                            @else
                                <tr wire:key="obat-row-{{ $item['rjobatDtl'] }}-view"
                                    class="hover:bg-surface-soft dark:hover:bg-gray-800/40 transition">

                                    {{-- Kode kecil di atas nama (satu kolom, hemat tempat — sama dgn Administrasi RJ/RI) --}}
                                    <td class="px-3 py-1.5 whitespace-nowrap">
                                        <div class="flex flex-col leading-tight">
                                            <span class="text-ink dark:text-gray-200"><span class="text-muted dark:text-gray-400">{{ $item['productId'] }} -</span> {{ $item['productName'] }}</span>
                                        </div>
                                    </td>
                                    <td class="px-3 py-1.5 whitespace-nowrap">
                                        <span
                                            class="block text-right text-body dark:text-gray-300">{{ number_format($item['qty']) }}</span>
                                    </td>
                                    <td class="px-3 py-1.5 text-right text-body dark:text-gray-300 whitespace-nowrap">Rp
                                        {{ number_format($item['price']) }}</td>
                                    <td
                                        class="px-3 py-1.5 font-semibold text-right text-ink dark:text-gray-200 whitespace-nowrap">
                                        Rp
                                        {{ number_format($item['total']) }}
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

    <livewire:pages::components.rekam-medis.ugd.etiket-obat.cetak-etiket-obat wire:key="cetak-etiket-obat-ugd" />

</div>
