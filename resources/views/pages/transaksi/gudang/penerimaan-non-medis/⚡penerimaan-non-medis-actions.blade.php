<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Locked;
use Illuminate\Support\Facades\Gate;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\QueryException;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Stock\StockBalanceTrait;
use App\Support\Keuangan\RiwayatBayarHutang;
use App\Support\Keuangan\SaldoDpSupplier;

/*
 | Penerimaan dari supplier — pola Administrasi RJ/UGD/RI:
 |   Kepala nota (tanggal, supplier, keterangan) → tab Barang (tiap baris langsung tersimpan)
 |   → tab Pembayaran (diskon, PPN, materai, bayar awal, akun kas, shift) → Posting.
 | Nota dibuat berstatus A (Daftar Tunggu) saat barang pertama disimpan. Nota A TIDAK menambah
 | stok maupun jurnal (keduanya hanya membaca nota H/L), jadi aman ditinggal lalu dilanjutkan.
 |
 | Berkas ini kembar dengan penerimaan-medis: bedanya hanya di blok konstanta di bawah,
 | atribut #[On], dan isian Batch/ED. Jaga tetap kembar (cek dengan diff).
 */
new class extends Component {
    use WithRenderVersioningTrait, StockBalanceTrait;

    // ── Pembeda medis / non-medis ──
    public const MEDIS = false;
    /** Kategori ledger stok untuk cek batal posting (StockBalanceTrait). */
    private const KATEGORI_STOK = 'nonmedis';
    public const PREFIX = 'penerimaan-non-medis';
    private const T_HDR = 'imtxn_receivehdrsnon';
    private const T_DTL = 'imtxn_receivedtlsnon';
    private const T_PAY = 'imtxn_receivepaymentsnon';
    private const T_COH = 'imtxn_cashouthdrsnon';
    private const T_COD = 'imtxn_cashoutdtlsnon';
    private const T_PRODUK = 'immst_productsnon';
    private const V_STOK = 'tkview_iostockwhsnon';
    public const JUDUL = 'Barang Non-Medis dari Supplier';
    public const MENU_HUTANG = 'Pembayaran Hutang Non-Medis';
    public const KATA_BARANG = 'barang';

    public array $renderVersions = [];

    // ── Kepala nota ──
    #[Locked] // kunci record — tak boleh diubah dari klien (celah ID)
    public ?int $rcvNo = null;
    /** Nota dibuat di sesi modal ini → hak entri ikut "tambah", bukan "ubah". */
    #[Locked]
    public bool $notaBaru = false;
    #[Locked]
    public ?string $rcvStatus = null;
    public ?string $rcvDate = null;
    public ?string $suppId = null;
    public ?string $suppName = null;
    public ?string $rcvDesc = null;

    public string $activeTab = 'Barang';

    // ── Entri barang ──
    public ?string $entryProductId = null;
    public ?string $entryProductName = null;
    public ?int $entryQty = 1;
    public ?int $entryCostPrice = 0;
    public ?string $entryDiscount1 = null; // "10%" atau "50000"
    public ?string $entryDiscount2 = null;
    public ?string $entryRcvBath = null;
    public ?string $entryRcvEd = null;

    /** Baris nota — dibaca dari DB (bukan keranjang di memori). Hanya tampilan. */
    #[Locked]
    public array $details = [];
    #[Locked] // diisi server (cekHargaBeli); kalau tak dikunci, klien bisa ubah harga pokok produk lain
    public array $pendingPriceUpdate = [];
    /** product_id => harga beli baru yang disetujui/otomatis; ditulis ke master saat barang itu tersimpan di nota. */
    #[Locked]
    public array $hargaMasterBaru = [];

    // ── Ringkasan ──
    public int $totalBarang = 0;
    public int $totalQty = 0;
    public ?int $rcvDiskon = 0;
    public int $totalSetelahDiskon = 0;
    public ?float $rcvPpn = 0;
    public string $rcvPpnStatus = '1';
    public int $ppnNominal = 0;
    public ?int $rcvMaterai = 0;
    public int $grandTotal = 0;
    public ?int $bayar = 0;
    public int $sisa = 0;

    // ── Cara bayar (akun kas keluar) ──
    public ?string $accId = null;
    public ?string $accName = null;
    /** Shift kas keluar angsuran awal — otomatis dari jam Tanggal Penerimaan, tetap bisa dipilih manual. */
    public ?string $shift = null;
    /** Ringkasan posting untuk dialog konfirmasi — kosong = dialog tertutup. Hanya tampilan. */
    public array $pratinjau = [];

    public function mount(): void
    {
        $this->registerAreas(['modal', 'entry', 'bayar']);
    }

    /* ══════════════════════════════
     | BUKA MODAL
     ══════════════════════════════ */
    #[On('penerimaan-non-medis.openCreate')]
    public function openCreate(): void
    {
        Gate::authorize('gudang.' . self::PREFIX . '.tambah');

        $this->resetFormFields();
        $this->rcvDate = Carbon::now()->format('d/m/Y H:i:s');
        $this->shift = $this->shiftPadaJam($this->rcvDate);
        $this->isiPpnBawaan();
        $this->hitungSemua();
        $this->bukaModal();
        $this->dispatch('focus-rcv-date');
    }

    #[On('penerimaan-non-medis.openEdit')]
    public function openEdit(string $rcvNo): void
    {
        $this->resetFormFields();
        if (!$this->muatNota((int) $rcvNo)) {
            $this->dispatch('toast', type: 'error', message: 'Data tidak ditemukan.');
            return;
        }
        $this->bukaModal();
        if ($this->rcvStatus === 'A') {
            $this->dispatch('focus-entry-product');
        }
    }

    private function bukaModal(): void
    {
        $this->incrementVersion('modal');
        $this->incrementVersion('entry');
        $this->incrementVersion('bayar');
        $this->dispatch('open-modal', name: self::PREFIX . '-actions');
    }

    /** Muat kepala + baris nota dari DB. false bila tidak ada. */
    private function muatNota(int $rcvNo): bool
    {
        $hdr = DB::table(self::T_HDR)->where('rcv_no', $rcvNo)->first();
        if (!$hdr) {
            return false;
        }

        $this->rcvNo = (int) $hdr->rcv_no;
        $this->rcvStatus = (string) ($hdr->rcv_status ?? '');
        $this->rcvDate = $hdr->rcv_date ? Carbon::parse($hdr->rcv_date)->format('d/m/Y H:i:s') : null;
        $this->suppId = $hdr->supp_id;
        $this->suppName = $hdr->supp_id ? DB::table('immst_suppliers')->where('supp_id', $hdr->supp_id)->value('supp_name') : null;
        $this->rcvDesc = $hdr->rcv_desc;
        $this->rcvDiskon = (int) ($hdr->rcv_diskon ?? 0);
        $this->rcvMaterai = (int) ($hdr->rcv_materai ?? 0);
        $this->accId = $hdr->acc_id ?? null;
        $this->accName = $this->accId ? (DB::table('acmst_accounts')->where('acc_id', $this->accId)->value('acc_name') ?? $this->accId) : null;

        if ($hdr->rcv_ppn_status === null && $this->rcvStatus === 'A') {
            $this->isiPpnBawaan();
        } else {
            $this->rcvPpnStatus = (string) ($hdr->rcv_ppn_status ?? '1');
            $this->rcvPpn = (float) ($hdr->rcv_ppn ?? 0);
        }

        if ($this->rcvStatus === 'A') {
            // Bayar awal baru diketik saat posting; shift ikut jam tanggal nota.
            $this->bayar = 0;
            $this->shift = $this->rcvDate ? ($this->shiftPadaJam($this->rcvDate) ?? ($hdr->shift ? (string) $hdr->shift : null)) : null;
        } else {
            $this->bayar = (int) ($hdr->rcv_bayar ?? 0);
            $this->shift = $hdr->shift ? (string) $hdr->shift : null;
        }

        $this->muatBaris();
        $this->hitungSemua();
        return true;
    }

    /** PPN bawaan dari RSMST_IDENTITASES (port Forms): AUTO_PPN_STATUS '0' → 0%, selain itu PPN_VALUE. */
    private function isiPpnBawaan(): void
    {
        $idn = DB::table('rsmst_identitases')->select('auto_ppn_status', 'ppn_value')->first();
        $this->rcvPpnStatus = (string) ($idn->auto_ppn_status ?? '1');
        $this->rcvPpn = $this->rcvPpnStatus === '0' ? 0 : (float) ($idn->ppn_value ?? 0);
    }

    /* ══════════════════════════════
     | HAK & STATUS
     ══════════════════════════════ */
    /** Gate entri: nota yang dibuat di sesi ini (atau belum ada) = tambah; nota lama = ubah. */
    private function izinkanEntri(): void
    {
        Gate::authorize('gudang.' . self::PREFIX . '.' . ($this->rcvNo === null || $this->notaBaru ? 'tambah' : 'ubah'));
    }

    private function bolehUbah(): bool
    {
        return $this->rcvNo === null || $this->rcvStatus === 'A';
    }

    /** Kunci baris kepala nota & pastikan masih Daftar Tunggu. Dipanggil di dalam transaksi. */
    private function kunciNotaA(): void
    {
        $status = (string) (DB::table(self::T_HDR)->where('rcv_no', $this->rcvNo)->lockForUpdate()->value('rcv_status') ?? '');
        if ($status !== 'A') {
            throw new \RuntimeException("Nota #{$this->rcvNo} berstatus '{$status}' — sudah final / batal, tidak bisa diubah. Tutup lalu buka lagi.");
        }
    }

    /* ══════════════════════════════
     | KEPALA NOTA
     ══════════════════════════════ */
    protected function rules(): array
    {
        return [
            'rcvDate' => 'required|date_format:d/m/Y H:i:s',
            'suppId' => 'required|string',
            'rcvDesc' => 'nullable|string|max:100',
        ];
    }

    protected function messages(): array
    {
        return [
            'rcvDate.required' => ':attribute wajib diisi.',
            'rcvDate.date_format' => 'Format tanggal harus dd/mm/yyyy hh:mm:ss.',
            'suppId.required' => ':attribute wajib dipilih.',
            'rcvDesc.max' => ':attribute maksimal 100 karakter.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'rcvDate' => 'Tanggal',
            'suppId' => 'Supplier',
            'rcvDesc' => 'Keterangan',
        ];
    }

    #[On('lov.selected.supplier-rcv')]
    public function onSupplierSelected(string $target, ?array $payload): void
    {
        $this->suppId = $payload['supp_id'] ?? null;
        $this->suppName = $payload['supp_name'] ?? null;
        $this->resetErrorBag('suppId');
        $this->simpanKepala();
        $this->dispatch('focus-rcv-desc');
    }

    /** Tanggal berubah → shift kas keluar ikut jam tanggal itu, lalu kepala nota disimpan. */
    public function updatedRcvDate(): void
    {
        $this->shift = $this->shiftPadaJam((string) $this->rcvDate) ?? $this->shift;
        $this->simpanKepala();
    }

    public function updatedRcvDesc(): void
    {
        $this->simpanKepala();
    }

    /**
     * Simpan perubahan kepala nota yang SUDAH ada (status A). Nota baru belum ditulis di sini —
     * dibuat bersama barang pertama supaya tidak ada nota kosong.
     */
    private function simpanKepala(): void
    {
        if ($this->rcvNo === null || $this->rcvStatus !== 'A') {
            return;
        }
        $this->izinkanEntri();
        $this->validate();

        try {
            DB::transaction(function () {
                $this->kunciNotaA();
                DB::table(self::T_HDR)->where('rcv_no', $this->rcvNo)->update([
                    'rcv_date' => DB::raw("to_date('{$this->rcvDate}','dd/mm/yyyy hh24:mi:ss')"),
                    'supp_id' => $this->suppId,
                    'rcv_desc' => $this->rcvDesc,
                    'shift' => $this->shift,
                ]);
            });
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        }
    }

    /** Buat kepala nota status A. Dipanggil di dalam transaksi barang pertama. */
    private function buatNota(string $empId): void
    {
        $rcvNo = (int) DB::selectOne('SELECT NVL(MAX(rcv_no),0)+1 AS val FROM ' . self::T_HDR)->val;

        DB::table(self::T_HDR)->insert(array_merge([
            'rcv_no' => $rcvNo,
            'rcv_date' => DB::raw("to_date('{$this->rcvDate}','dd/mm/yyyy hh24:mi:ss')"),
            'supp_id' => $this->suppId,
            'emp_id' => $empId,
            'shift' => $this->shift,
            'rcv_desc' => $this->rcvDesc,
            'rcv_diskon' => $this->rcvDiskon ?? 0,
            'rcv_ppn' => $this->rcvPpn ?? 0,
            'rcv_ppn_status' => $this->rcvPpnStatus,
            'rcv_materai' => $this->rcvMaterai ?? 0,
            'rcv_bayar' => 0,
            'rcv_status' => 'A',
            'acc_id' => $this->accId,
        ]));

        $this->rcvNo = $rcvNo;
        $this->rcvStatus = 'A';
        $this->notaBaru = true;
    }

    /* ══════════════════════════════
     | TAB BARANG — tiap Enter langsung tersimpan
     ══════════════════════════════ */
    #[On('lov.selected.product-rcv')]
    public function onProductSelected(string $target, ?array $payload): void
    {
        $this->entryProductId = $payload['product_id'] ?? null;
        $this->entryProductName = $payload['product_name'] ?? null;
        $this->entryCostPrice = (int) ($payload['cost_price'] ?? 0);
        $this->entryQty = 1;
        $this->resetErrorBag('entryProductId');
        $this->dispatch('focus-entry-qty');
    }

    protected function entryRules(): array
    {
        return [
            'entryProductId' => 'required|string',
            'entryQty' => 'required|integer|min:1',
            'entryCostPrice' => 'required|integer|min:0',
            'entryDiscount1' => 'nullable|string',
            'entryDiscount2' => 'nullable|string',
            'entryRcvBath' => self::MEDIS ? 'required|string|max:25' : 'nullable|string|max:25',
            'entryRcvEd' => self::MEDIS ? 'required|date_format:d/m/Y' : 'nullable|date_format:d/m/Y',
        ];
    }

    protected function entryMessages(): array
    {
        return [
            'entryProductId.required' => ':attribute wajib dipilih.',
            'entryQty.required' => ':attribute wajib diisi.',
            'entryQty.min' => ':attribute minimal 1.',
            'entryQty.integer' => ':attribute harus angka bulat.',
            'entryCostPrice.required' => ':attribute wajib diisi.',
            'entryCostPrice.min' => ':attribute tidak boleh negatif.',
            'entryCostPrice.integer' => ':attribute harus angka bulat.',
            'entryRcvBath.required' => ':attribute wajib diisi.',
            'entryRcvBath.max' => ':attribute maksimal 25 karakter.',
            'entryRcvEd.required' => ':attribute wajib diisi.',
            'entryRcvEd.date_format' => 'Format Exp. Date harus dd/mm/yyyy.',
        ];
    }

    public function tambahBarang(): void
    {
        if (!$this->bolehUbah()) {
            return;
        }
        $this->izinkanEntri();
        // Kepala & entri divalidasi bersama supaya semua field salah ditandai merah sekaligus.
        $this->validate(array_merge($this->rules(), $this->entryRules()), array_merge($this->messages(), $this->entryMessages()), [
            'entryQty' => 'Qty',
            'entryCostPrice' => 'Harga',
            'rcvDate' => 'Tanggal',
            'suppId' => 'Supplier',
            'rcvDesc' => 'Keterangan',
            'entryProductId' => 'Barang',
            'entryRcvBath' => 'Batch',
            'entryRcvEd' => 'Exp. Date',
        ]);

        $empId = auth()->user()->emp_id ?? null;
        if (!$empId) {
            $this->dispatch('toast', type: 'error', message: 'EMP ID belum diisi di profil user.');
            return;
        }

        $qty = (int) ($this->entryQty ?? 0);
        $costPrice = (int) ($this->entryCostPrice ?? 0);
        $total = $qty * $costPrice;
        [$dtlPersen, $dtlDiskon] = $this->parseDiscount($this->entryDiscount1, $total);
        $afterDisc1 = $total - ($total * $dtlPersen) / 100 - $dtlDiskon;
        [$dtlPersen1, $dtlDiskon1] = $this->parseDiscount($this->entryDiscount2, $afterDisc1);

        $kolom = [
            'product_id' => $this->entryProductId,
            'qty' => $qty,
            'cost_price' => $costPrice,
            'dtl_persen' => $dtlPersen,
            'dtl_diskon' => $dtlDiskon,
            'dtl_persen1' => $dtlPersen1,
            'dtl_diskon1' => $dtlDiskon1,
        ];
        if (self::MEDIS) {
            $kolom['rcv_bath'] = $this->entryRcvBath;
            $kolom['rcv_ed'] = $this->entryRcvEd;
        } else {
            // Non-medis: tak ada kolom batch; ED di exp_date (DATE), opsional.
            $kolom['exp_date'] = !empty($this->entryRcvEd) ? DB::raw("to_date('{$this->entryRcvEd}','dd/mm/yyyy')") : null;
        }

        $productId = (string) $this->entryProductId;
        $diperbarui = false;
        // buatNota() mengisi rcvNo di dalam transaksi — kalau transaksi gagal, kembalikan supaya tak menunjuk nota yang di-rollback.
        $sebelum = [$this->rcvNo, $this->rcvStatus, $this->notaBaru];

        try {
            DB::transaction(function () use ($empId, $kolom, $productId, &$diperbarui) {
                if ($this->rcvNo === null) {
                    $this->buatNota((string) $empId);
                } else {
                    $this->kunciNotaA();
                }

                // Barang yang sama di nota ini → baris lama diperbarui (pola keranjang sebelumnya).
                $rcvDtl = DB::table(self::T_DTL)->where('rcv_no', $this->rcvNo)->where('product_id', $productId)->orderBy('rcv_dtl')->value('rcv_dtl');
                if ($rcvDtl !== null) {
                    DB::table(self::T_DTL)->where('rcv_no', $this->rcvNo)->where('rcv_dtl', $rcvDtl)->update($kolom);
                    $diperbarui = true;
                } else {
                    DB::table(self::T_DTL)->insert(array_merge(['rcv_no' => $this->rcvNo, 'rcv_dtl' => DB::raw('rcvdtl_seq.nextval')], $kolom));
                }

                if (isset($this->hargaMasterBaru[$productId])) {
                    DB::table(self::T_PRODUK)->where('product_id', $productId)->update(['cost_price' => (int) $this->hargaMasterBaru[$productId]]);
                }
            });
        } catch (\RuntimeException | QueryException $e) {
            [$this->rcvNo, $this->rcvStatus, $this->notaBaru] = $sebelum;
            $this->dispatch('toast', type: 'error', message: $e instanceof QueryException ? 'Gagal menyimpan barang: ' . $e->getMessage() : $e->getMessage());
            return;
        }

        // Konfirmasi harga yang belum dijawab tetap tampil; jawabannya langsung ditulis ke master (confirmUpdateHarga).
        unset($this->hargaMasterBaru[$productId]);

        $this->muatBaris();
        $this->hitungSemua();
        $this->resetEntry();
        $this->incrementVersion('entry');
        $this->dispatch('toast', type: 'success', message: $diperbarui ? 'Barang sudah ada di nota — barisnya diperbarui.' : 'Barang tersimpan di nota #' . $this->rcvNo . '.');
        $this->dispatch('focus-entry-product');
    }

    public function hapusBarang(int $rcvDtl): void
    {
        if (!$this->bolehUbah() || $this->rcvNo === null) {
            return;
        }
        $this->izinkanEntri();

        try {
            DB::transaction(function () use ($rcvDtl) {
                $this->kunciNotaA();
                DB::table(self::T_DTL)->where('rcv_no', $this->rcvNo)->where('rcv_dtl', $rcvDtl)->delete();
            });
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
            return;
        }

        $this->muatBaris();
        $this->hitungSemua();
        $this->cekBayarMelebihi();
        $this->dispatch('toast', type: 'success', message: 'Barang dihapus dari nota.');
    }

    public function resetEntryForm(): void
    {
        $this->resetEntry();
        $this->resetErrorBag(['entryProductId', 'entryQty', 'entryCostPrice', 'entryDiscount1', 'entryDiscount2', 'entryRcvBath', 'entryRcvEd']);
        $this->incrementVersion('entry');
        $this->dispatch('focus-entry-product');
    }

    /* ══════════════════════════════
     | CEK HARGA BELI vs MASTER
     ══════════════════════════════ */
    public function cekHargaBeliEntry(): void
    {
        // Bisa menulis harga master (auto update) — ikut hak entri.
        $this->izinkanEntri();

        if (!$this->entryProductId || !$this->entryCostPrice) {
            return;
        }

        $productName = $this->entryProductName ?? $this->entryProductId;
        $this->cekHargaBeli($this->entryProductId, $productName, (int) $this->entryCostPrice);
    }

    private function cekHargaBeli(string $productId, string $productName, int $newPrice): void
    {
        $masterPrice = (int) (DB::table(self::T_PRODUK)->where('product_id', $productId)->value('cost_price') ?? 0);

        if ($newPrice === $masterPrice) {
            return;
        }

        $fmtOld = number_format($masterPrice);
        $fmtNew = number_format($newPrice);

        if ($newPrice > $masterPrice) {
            $this->dispatch('toast', type: 'warning', message: "Harga {$productName} NAIK, dari Rp {$fmtOld} menjadi Rp {$fmtNew}");
        } else {
            $this->dispatch('toast', type: 'info', message: "Harga {$productName} TURUN, dari Rp {$fmtOld} menjadi Rp {$fmtNew}");
        }

        $autoUpdate = DB::table('rsmst_identitases')->value('rcvupdate_cost_price') ?? '0';

        // Ikut nilai DB produksi: 'Y' = otomatis (konvensi 6i); '1' dari versi lama Master Identitas juga nyala.
        if (in_array($autoUpdate, ['Y', '1'], true)) {
            // Dicatat dulu; master baru diubah saat barang ini TERSIMPAN di nota, bukan saat harga diketik.
            $this->hargaMasterBaru[$productId] = $newPrice;
            $this->dispatch('toast', type: 'info', message: "Harga master {$productName} akan diperbarui saat barang disimpan.");
        } else {
            $this->pendingPriceUpdate = [
                'product_id' => $productId,
                'product_name' => $productName,
                'old_price' => $masterPrice,
                'new_price' => $newPrice,
            ];
        }
    }

    public function confirmUpdateHarga(): void
    {
        $this->izinkanEntri();

        if (empty($this->pendingPriceUpdate)) {
            return;
        }

        $productId = (string) $this->pendingPriceUpdate['product_id'];
        $hargaBaru = (int) $this->pendingPriceUpdate['new_price'];
        $nama = $this->pendingPriceUpdate['product_name'];

        // Barang sudah tersimpan di nota (Enter di ED lebih dulu) → master langsung diubah.
        if (in_array($productId, array_map('strval', array_column($this->details, 'product_id')), true)) {
            DB::table(self::T_PRODUK)->where('product_id', $productId)->update(['cost_price' => $hargaBaru]);
            $this->dispatch('toast', type: 'success', message: "Harga master {$nama} diperbarui.");
        } else {
            $this->hargaMasterBaru[$productId] = $hargaBaru;
            $this->dispatch('toast', type: 'success', message: "Harga master {$nama} akan diperbarui saat barang disimpan.");
        }
        $this->pendingPriceUpdate = [];
    }

    public function skipUpdateHarga(): void
    {
        $this->pendingPriceUpdate = [];
    }

    /* ══════════════════════════════
     | BARIS NOTA DARI DB
     ══════════════════════════════ */
    private function muatBaris(): void
    {
        $this->details = [];
        if ($this->rcvNo === null) {
            return;
        }

        $kolomEd = self::MEDIS ? ['a.rcv_bath', 'a.rcv_ed'] : [DB::raw('NULL as rcv_bath'), DB::raw("to_char(a.exp_date,'dd/mm/yyyy') as rcv_ed")];
        $rows = DB::table(self::T_DTL . ' as a')
            ->leftJoin(self::T_PRODUK . ' as b', 'a.product_id', '=', 'b.product_id')
            ->where('a.rcv_no', $this->rcvNo)
            ->select(array_merge(['a.rcv_dtl', 'a.product_id', 'b.product_name', 'a.qty', 'a.cost_price', 'a.dtl_persen', 'a.dtl_diskon', 'a.dtl_persen1', 'a.dtl_diskon1'], $kolomEd))
            ->orderBy('a.rcv_dtl')
            ->get();

        foreach ($rows as $row) {
            $item = [
                'rcv_dtl' => (int) $row->rcv_dtl,
                'product_id' => $row->product_id,
                'product_name' => $row->product_name,
                'qty' => $row->qty,
                'cost_price' => $row->cost_price,
                'dtl_persen' => $row->dtl_persen,
                'dtl_diskon' => $row->dtl_diskon,
                'dtl_persen1' => $row->dtl_persen1,
                'dtl_diskon1' => $row->dtl_diskon1,
                'dsp_discount' => ($row->dtl_persen ?? 0) > 0 ? "{$row->dtl_persen}%" : (($row->dtl_diskon ?? 0) > 0 ? (string) (int) $row->dtl_diskon : null),
                'dsp_discount1' => ($row->dtl_persen1 ?? 0) > 0 ? "{$row->dtl_persen1}%" : (($row->dtl_diskon1 ?? 0) > 0 ? (string) (int) $row->dtl_diskon1 : null),
                'rcv_bath' => $row->rcv_bath,
                'rcv_ed' => $row->rcv_ed,
            ];
            $item['vtotal'] = $this->hitungVtotal($item);
            $this->details[] = $item;
        }
    }

    /* ══════════════════════════════
     | PARSE DISCOUNT ("10%" → persen, "50000" → rupiah)
     ══════════════════════════════ */
    private function parseDiscount(?string $input, float $maxTotal): array
    {
        if (!$input || trim($input) === '') {
            return [0, 0]; // [persen, rupiah]
        }

        $clean = str_replace(',', '', trim($input));

        if (str_ends_with($clean, '%')) {
            $persen = min(100, (float) str_replace('%', '', $clean));
            return [$persen, 0];
        }

        $rupiah = (float) $clean;
        if ($rupiah > $maxTotal) {
            $this->dispatch('toast', type: 'error', message: 'Diskon melebihi total.');
            return [0, 0];
        }

        return [0, $rupiah];
    }

    private function hitungVtotal(array $item): float
    {
        $total = ($item['qty'] ?? 0) * ($item['cost_price'] ?? 0);
        $persen1 = ($total * ($item['dtl_persen'] ?? 0)) / 100;
        $afterDisc1 = $total - $persen1 - ($item['dtl_diskon'] ?? 0);
        $persen2 = ($afterDisc1 * ($item['dtl_persen1'] ?? 0)) / 100;
        return $afterDisc1 - $persen2 - ($item['dtl_diskon1'] ?? 0);
    }

    /* ══════════════════════════════
     | HITUNG SEMUA (sesuai Oracle hitung_semua)
     ══════════════════════════════ */
    public function hitungSemua(): void
    {
        $this->totalBarang = (int) array_sum(array_column($this->details, 'vtotal'));
        $this->totalQty = (int) array_sum(array_column($this->details, 'qty'));
        $this->totalSetelahDiskon = $this->totalBarang - ($this->rcvDiskon ?? 0);
        // ppn — di Oracle dihitung di kedua kondisi (status '1' dan '0')
        $this->ppnNominal = (int) round(($this->totalSetelahDiskon * ($this->rcvPpn ?? 0)) / 100);
        $this->grandTotal = $this->totalSetelahDiskon + $this->ppnNominal + ($this->rcvMaterai ?? 0);
        $this->sisa = ($this->bayar ?? 0) - $this->grandTotal;
    }

    /* ══════════════════════════════
     | TAB PEMBAYARAN — diskon/PPN/materai/akun/shift tersimpan di kepala nota
     ══════════════════════════════ */
    /**
     * Toggle "Kena PPN" — status dan nilai persen harus SELALU sejalan.
     * Dulu rcv_ppn_status bisa tersimpan '0' padahal PPN diketik > 0 (faktur 10833 th. 2020);
     * penerimaan menghitung PPN apa adanya, pembayaran hutang menganggap bebas PPN.
     */
    public function updatedRcvPpnStatus(): void
    {
        if ($this->rcvPpnStatus === '0') {
            $this->rcvPpn = 0;
        } elseif (($this->rcvPpn ?? 0) <= 0) {
            $this->rcvPpn = (float) (DB::table('rsmst_identitases')->value('ppn_value') ?? 0);
        }
        $this->ubahRingkasan();
    }

    public function updatedRcvDiskon(): void
    {
        $this->ubahRingkasan();
    }
    public function updatedRcvPpn(): void
    {
        $this->ubahRingkasan();
    }
    public function updatedRcvMaterai(): void
    {
        $this->ubahRingkasan();
    }
    public function updatedBayar(): void
    {
        $this->hitungSemua();
        $this->cekBayarMelebihi();
    }
    public function updatedShift(): void
    {
        $this->simpanPembayaran();
    }

    #[On('lov.selected.kas-rcv')]
    public function onKasSelected(string $target, ?array $payload): void
    {
        $this->accId = $payload['acc_id'] ?? null;
        $this->accName = $payload['acc_name'] ?? null;
        $this->resetErrorBag('accId');
        $this->simpanPembayaran();
        // Akun Kas = langkah terakhir (Diskon → PPN → Materai → Bayar → Akun Kas → Posting).
        $this->dispatch('focus-btn-posting-rcv');
    }

    private function ubahRingkasan(): void
    {
        $this->hitungSemua();
        $this->cekBayarMelebihi();
        $this->simpanPembayaran();
    }

    /** Diskon, PPN, materai, akun kas & shift nota A ditulis ke kepala nota (bayar awal baru saat posting). */
    private function simpanPembayaran(): void
    {
        if ($this->rcvNo === null || $this->rcvStatus !== 'A') {
            return;
        }
        $this->izinkanEntri();

        $this->validate(
            [
                'rcvPpn' => 'nullable|numeric|min:0|max:100',
                'rcvDiskon' => 'nullable|numeric|min:0',
                'rcvMaterai' => 'nullable|numeric|min:0',
            ],
            $this->pembayaranMessages(),
            [
                'rcvPpn' => 'PPN',
                'rcvDiskon' => 'Diskon faktur',
                'rcvMaterai' => 'Materai',
            ],
        );

        try {
            DB::transaction(function () {
                $this->kunciNotaA();
                DB::table(self::T_HDR)->where('rcv_no', $this->rcvNo)->update([
                    'rcv_diskon' => $this->rcvDiskon ?? 0,
                    'rcv_ppn' => $this->rcvPpn ?? 0,
                    'rcv_ppn_status' => $this->rcvPpnStatus,
                    'rcv_materai' => $this->rcvMaterai ?? 0,
                    'acc_id' => $this->accId,
                    'shift' => $this->shift,
                ]);
            });
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        }
    }

    protected function pembayaranMessages(): array
    {
        return [
            'rcvPpn.numeric' => ':attribute harus berupa angka.',
            'rcvPpn.min' => ':attribute tidak boleh negatif.',
            'rcvPpn.max' => ':attribute maksimal 100%.',
            'rcvDiskon.numeric' => ':attribute harus berupa angka.',
            'rcvDiskon.min' => ':attribute tidak boleh negatif.',
            'rcvMaterai.numeric' => ':attribute harus berupa angka.',
            'rcvMaterai.min' => ':attribute tidak boleh negatif.',
            'bayar.numeric' => ':attribute harus berupa angka.',
            'bayar.min' => ':attribute tidak boleh negatif.',
            'shift.required' => ':attribute belum dipilih.',
            'shift.in' => ':attribute tidak valid.',
        ];
    }

    /** Bayar ke supplier tidak mengenal kembalian: nominal > grand total ditandai merah. */
    protected function cekBayarMelebihi(): bool
    {
        $this->resetErrorBag('bayar');
        if ((int) ($this->bayar ?? 0) > (int) $this->grandTotal) {
            $this->addError('bayar', 'Melebihi grand total Rp ' . number_format($this->grandTotal, 0, ',', '.') . ' — bayar ke supplier tidak ada kembalian.');
            return true;
        }

        return false;
    }

    /* ══════════════════════════════
     | POSTING (A → H/L)
     ══════════════════════════════ */
    /** Semua pemeriksaan sebelum posting. Mengembalikan emp_id, atau null bila ditolak. */
    protected function periksaPosting(): ?string
    {
        // validate() DULUAN, sebelum guard toast lain — kalau ditaruh setelahnya,
        // early-return bikin field bernilai salah tidak pernah ditandai merah.
        $this->validate(
            array_merge($this->rules(), [
                'rcvPpn' => 'nullable|numeric|min:0|max:100',
                'rcvDiskon' => 'nullable|numeric|min:0',
                'rcvMaterai' => 'nullable|numeric|min:0',
                'bayar' => 'nullable|numeric|min:0',
                'shift' => 'required|in:1,2,3',
            ]),
            array_merge($this->messages(), $this->pembayaranMessages()),
            [
                'rcvDate' => 'Tanggal',
                'suppId' => 'Supplier',
                'rcvDesc' => 'Keterangan',
                'rcvPpn' => 'PPN',
                'rcvDiskon' => 'Diskon faktur',
                'rcvMaterai' => 'Materai',
                'bayar' => 'Nominal bayar',
                'shift' => 'Shift',
            ],
        );

        if ($this->rcvNo === null) {
            $this->dispatch('toast', type: 'error', message: 'Nota masih kosong — tambahkan barang dulu di tab Barang.');
            return null;
        }

        $currentStatus = (string) (DB::table(self::T_HDR)->where('rcv_no', $this->rcvNo)->value('rcv_status') ?? '');
        if ($currentStatus !== 'A') {
            $this->dispatch('toast', type: 'error', message: "Status '{$currentStatus}' — transaksi sudah final, tidak bisa diposting ulang. Batalkan dulu untuk mengembalikan ke Daftar Tunggu.");
            return null;
        }

        $this->muatBaris();
        if (count($this->details) === 0) {
            $this->dispatch('toast', type: 'error', message: 'Nota belum berisi barang.');
            return null;
        }

        if (!$this->accId) {
            $this->addError('accId', 'Cara bayar wajib dipilih.');
            $this->dispatch('toast', type: 'error', message: 'Cara bayar wajib dipilih.');
            return null;
        }

        $empId = auth()->user()->emp_id ?? null;
        if (!$empId) {
            $this->dispatch('toast', type: 'error', message: 'EMP ID belum diisi di profil user.');
            return null;
        }

        $this->hitungSemua();
        if ($this->cekBayarMelebihi()) {
            $this->dispatch('toast', type: 'error', message: 'Nominal bayar melebihi grand total.');
            return null;
        }

        return (string) $empId;
    }

    /** Langkah 1 posting: periksa, lalu tampilkan dialog konfirmasi — belum menulis apa pun. */
    public function siapkanPosting(): void
    {
        $this->izinkanEntri();
        if ($this->periksaPosting() === null) {
            return;
        }

        $bayar = (int) ($this->bayar ?? 0);
        $grandTotal = (int) $this->grandTotal;
        $this->pratinjau = [
            'grandTotal' => $grandTotal,
            'bayar' => $bayar,
            'status' => $bayar >= $grandTotal && $grandTotal > 0 ? 'L' : 'H',
            'sisaHutang' => max(0, $grandTotal - $bayar),
            'jumlahItem' => count($this->details),
            'accName' => (string) (DB::table('acmst_accounts')->where('acc_id', $this->accId)->value('acc_name') ?? $this->accId),
        ];
    }

    public function batalKonfirmasiPosting(): void
    {
        $this->pratinjau = [];
    }

    /** Langkah 2 posting: tulis. Pemeriksaan diulang — dialog hanya tampilan. Baris barang tidak ditulis ulang. */
    public function posting(): void
    {
        $this->izinkanEntri();

        $this->pratinjau = [];
        $empId = $this->periksaPosting();
        if ($empId === null) {
            return;
        }

        $bayar = (int) ($this->bayar ?? 0);
        $grandTotal = (int) $this->grandTotal;
        $rcvStatus = $bayar >= $grandTotal && $grandTotal > 0 ? 'L' : 'H';
        $cashoutValue = min($bayar, $grandTotal);
        $suppName = DB::table('immst_suppliers')->where('supp_id', $this->suppId)->value('supp_name') ?? ($this->suppName ?? '');
        // Shift ikut Tanggal Penerimaan (= cashout_date), bukan jam tombol ditekan — Saldo Kas per shift membaca kolom ini.
        $shift = (string) $this->shift;
        $tglRaw = "to_date('{$this->rcvDate}','dd/mm/yyyy hh24:mi:ss')";

        try {
            DB::transaction(function () use ($empId, $shift, $bayar, $grandTotal, $rcvStatus, $cashoutValue, $suppName, $tglRaw) {
                $this->kunciNotaA();

                // Grand total dihitung ulang dari baris DB setelah nota dikunci — bukan dari layar.
                $this->muatBaris();
                $this->hitungSemua();
                if ((int) $this->grandTotal !== $grandTotal || count($this->details) === 0) {
                    throw new \RuntimeException('Isi nota berubah sejak dikonfirmasi. Periksa lagi lalu posting ulang.');
                }

                // Nota Daftar Tunggu tidak boleh sudah punya pembayaran (batal posting menghapusnya).
                if (DB::table(self::T_PAY)->where('rcv_no', $this->rcvNo)->exists() || DB::table(self::T_COD)->where('rcv_no', $this->rcvNo)->exists()) {
                    throw new \RuntimeException('Nota ini masih punya catatan pembayaran lama. Periksa di menu ' . self::MENU_HUTANG . '.');
                }

                DB::table(self::T_HDR)->where('rcv_no', $this->rcvNo)->update([
                    'rcv_date' => DB::raw($tglRaw),
                    'supp_id' => $this->suppId,
                    'emp_id' => $empId,
                    'shift' => $shift,
                    'rcv_desc' => $this->rcvDesc,
                    'rcv_diskon' => $this->rcvDiskon ?? 0,
                    'rcv_ppn' => $this->rcvPpn ?? 0,
                    'rcv_ppn_status' => $this->rcvPpnStatus,
                    'rcv_materai' => $this->rcvMaterai ?? 0,
                    'rcv_bayar' => $bayar,
                    'rcv_status' => $rcvStatus,
                    'pay_date' => $rcvStatus === 'L' ? DB::raw($tglRaw) : null,
                    'acc_id' => $this->accId,
                ]);

                // Angsuran awal: satu kas keluar eksklusif milik nota ini.
                if ($bayar > 0) {
                    $cashoutNo = (int) DB::selectOne('SELECT cashout_seq.nextval AS val FROM dual')->val;
                    $desc = mb_substr('Angsuran Awal, Atas Nama :"' . $suppName . '" Nota No "' . $this->rcvNo . '".', 0, 100);

                    DB::table(self::T_COH)->insert([
                        'shift' => $shift,
                        'acc_id' => $this->accId,
                        'cashout_no' => $cashoutNo,
                        'cashout_date' => DB::raw($tglRaw),
                        'cashout_desc' => $desc,
                        'cashout_value' => $cashoutValue,
                        'emp_id' => $empId,
                        'supp_id' => $this->suppId,
                    ]);

                    DB::table(self::T_COD)->insert([
                        'cashout_no' => $cashoutNo,
                        'rcv_no' => $this->rcvNo,
                        'cashout_dtl' => DB::raw('codtl_seq.nextval'),
                    ]);

                    DB::table(self::T_PAY)->insert([
                        'rcvp_no' => DB::raw('rcvp_seq.nextval'),
                        'rcv_no' => $this->rcvNo,
                        'rcvp_date' => DB::raw($tglRaw),
                        'rcvp_value' => $cashoutValue,
                        'emp_id' => $empId,
                    ]);
                }
            });
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
            return;
        } catch (QueryException $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal posting: ' . $e->getMessage());
            return;
        }

        $this->dispatch('toast', type: 'success', message: self::JUDUL . ' #' . $this->rcvNo . ($rcvStatus === 'L' ? ' — lunas, diposting.' : ' — status Hutang, diposting.'));
        $this->closeModal();
    }

    /* ══════════════════════════════
     | DELETE
     ══════════════════════════════ */
    #[On('penerimaan-non-medis.requestDelete')]
    public function deleteFromGrid(string $rcvNo): void
    {
        if (!auth()->user()->can('gudang.' . self::PREFIX . '.hapus')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak memiliki akses untuk menghapus.');
            return;
        }

        // Nota terposting (H/L) sudah masuk stok & kas — hapus fisik akan merusak keduanya.
        $statusHapus = (string) (DB::table(self::T_HDR)->where('rcv_no', $rcvNo)->value('rcv_status') ?? '');
        if (!in_array($statusHapus, ['A', 'F'], true)) {
            $this->dispatch('toast', type: 'error', message: 'Hanya nota Daftar Tunggu / Batal yang boleh dihapus. Batalkan posting dulu.');
            return;
        }

        try {
            DB::transaction(function () use ($rcvNo) {
                DB::table(self::T_DTL)->where('rcv_no', $rcvNo)->delete();
                DB::table(self::T_HDR)->where('rcv_no', $rcvNo)->delete();
            });

            $this->dispatch('toast', type: 'success', message: 'Data penerimaan berhasil dihapus.');
            $this->dispatch(self::PREFIX . '.saved');
        } catch (QueryException $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghapus: ' . $e->getMessage());
        }
    }

    /* ══════════════════════════════
     | BATAL TRANSAKSI
     | Port dari Oracle Forms:
     |   - status 'A'      → set 'F'
     |   - status 'H'/'L'  → rollback cashout+payment + set status kembali 'A',
     |                       kecuali jumlah cashoutdtls untuk rcv_no > 1 (terkunci nota lain).
     ══════════════════════════════ */
    public function batalCurrentRcv(): void
    {
        if (!$this->rcvNo) {
            $this->dispatch('toast', type: 'error', message: 'Transaksi belum disimpan.');
            return;
        }
        $rcvNo = $this->rcvNo;
        $this->batalFromGrid((string) $rcvNo);

        // Batal posting → nota kembali A: tetap di layar supaya bisa langsung direvisi.
        $status = (string) (DB::table(self::T_HDR)->where('rcv_no', $rcvNo)->value('rcv_status') ?? '');
        if ($status === 'A') {
            $this->resetFormFields();
            $this->muatNota($rcvNo);
            $this->incrementVersion('modal');
            $this->incrementVersion('entry');
            $this->incrementVersion('bayar');
            return;
        }
        $this->closeModal();
    }

    #[On('penerimaan-non-medis.requestBatal')]
    public function batalFromGrid(string $rcvNo): void
    {
        if (!auth()->user()->can('transaksi.batalPenerimaan')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak memiliki akses untuk membatalkan.');
            return;
        }

        try {
            $hdr = DB::table(self::T_HDR)->where('rcv_no', $rcvNo)->first();
            if (!$hdr) {
                $this->dispatch('toast', type: 'error', message: 'Data transaksi tidak ditemukan.');
                return;
            }

            $status = (string) ($hdr->rcv_status ?? '');

            if ($status === 'F') {
                $this->dispatch('toast', type: 'warning', message: 'Transaksi sudah dibatalkan sebelumnya.');
                return;
            }

            if ($status === 'A') {
                DB::transaction(function () use ($rcvNo) {
                    DB::table(self::T_HDR)->where('rcv_no', $rcvNo)->update(['rcv_status' => 'F']);
                });
                $this->dispatch('toast', type: 'success', message: 'Transaksi berhasil dibatalkan.');
                $this->dispatch(self::PREFIX . '.saved');
                return;
            }

            if (in_array($status, ['H', 'L'], true)) {
                $penghalang = $this->penghalangBatalPosting($rcvNo, $hdr);
                if ($penghalang !== null) {
                    $this->dispatch('toast', type: 'error', message: $penghalang);
                    return;
                }

                $cashoutNos = DB::transaction(function () use ($rcvNo) {
                    // Kunci & periksa ulang — bisa saja user lain membayar di antara cek dan tulis.
                    $kini = (string) (DB::table(self::T_HDR)->where('rcv_no', $rcvNo)->lockForUpdate()->value('rcv_status') ?? '');
                    if (!in_array($kini, ['H', 'L'], true)) {
                        throw new \RuntimeException('Status nota sudah berubah. Muat ulang daftar.');
                    }

                    $cashoutNos = DB::table(self::T_COD)->where('rcv_no', $rcvNo)->pluck('cashout_no')->unique()->values()->all();
                    // Penjaga terakhir: kas keluar yang juga menutup nota lain TIDAK boleh ikut terhapus.
                    if (!empty($cashoutNos) && DB::table(self::T_COD)->whereIn('cashout_no', $cashoutNos)->where('rcv_no', '<>', $rcvNo)->exists()) {
                        throw new \RuntimeException('Pembayaran nota ini satu kas keluar dengan nota lain — hapus dulu di menu ' . self::MENU_HUTANG . '.');
                    }

                    DB::table(self::T_PAY)->where('rcv_no', $rcvNo)->delete();
                    DB::table(self::T_COD)->where('rcv_no', $rcvNo)->delete();
                    if (!empty($cashoutNos)) {
                        DB::table(self::T_COH)->whereIn('cashout_no', $cashoutNos)->delete();
                    }

                    DB::table(self::T_HDR)->where('rcv_no', $rcvNo)->update([
                        'rcv_status' => 'A',
                        'rcv_bayar' => 0,
                        'pay_date' => null,
                    ]);

                    return $cashoutNos;
                });

                Log::info('Batal posting penerimaan ' . self::KATEGORI_STOK, [
                    'rcv_no' => $rcvNo,
                    'status_lama' => $status,
                    'cashout_dihapus' => $cashoutNos,
                    'user' => auth()->user()?->myuser_code,
                ]);

                $this->dispatch('toast', type: 'success', message: 'Posting dibatalkan — stok ditarik dari gudang' . (empty($cashoutNos) ? '' : ', angsuran awal dihapus dari kas') . '. Status kembali ke Daftar Tunggu.');
                $this->dispatch(self::PREFIX . '.saved');
                return;
            }

            $this->dispatch('toast', type: 'warning', message: "Status '{$status}' tidak dikenal, pembatalan dilewati.");
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (QueryException $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal membatalkan: ' . $e->getMessage());
        }
    }

    /**
     * Alasan batal posting DITOLAK, atau null bila boleh.
     *  1. Hanya nota tahun berjalan — saldo awal stok tahun ini sudah memuat nota tahun lalu.
     *  2. Pembayaran: yang boleh ikut terhapus hanya SATU kas keluar milik nota ini sendiri
     *     (angsuran awal). Pelunasan lain / kas keluar bersama nota lain → hapus dulu di menu
     *     pembayaran hutang (header kas keluar yang menutup nota lain tak boleh hilang).
     *  3. Stok gudang harus cukup untuk ditarik kembali: ditolak bila tanpa nota ini stok minus
     *     DAN ada barang keluar sejak tanggal nota (ledger yang sudah minus dari dulu tak menghalangi).
     */
    protected function penghalangBatalPosting(string $rcvNo, object $hdr): ?string
    {
        if ($hdr->rcv_date && Carbon::parse($hdr->rcv_date)->year !== (int) now()->year) {
            return 'Nota tahun lalu tidak bisa dibatalkan — saldo awal stok tahun ini sudah memuatnya.';
        }

        $cashoutNos = DB::table(self::T_COD)->where('rcv_no', $rcvNo)->pluck('cashout_no')->unique()->values();
        $jumlahBayar = (int) DB::table(self::T_PAY)->where('rcv_no', $rcvNo)->count();
        if ($cashoutNos->count() > 1 || $jumlahBayar > 1) {
            return 'Nota ini sudah punya ' . max($cashoutNos->count(), $jumlahBayar) . ' pembayaran (angsuran awal + pelunasan). Hapus pelunasannya dulu di menu ' . self::MENU_HUTANG . '.';
        }
        if ($cashoutNos->isNotEmpty()) {
            $notaLain = DB::table(self::T_COD)->whereIn('cashout_no', $cashoutNos->all())->where('rcv_no', '<>', $rcvNo)->pluck('rcv_no')->unique()->take(5)->implode(', ');
            if ($notaLain !== '') {
                return "Pembayaran nota ini satu kas keluar dengan nota lain ({$notaLain}). Hapus dulu pembayaran itu di menu " . self::MENU_HUTANG . '.';
            }
        }

        $qtyPerProduk = DB::table(self::T_DTL)->where('rcv_no', $rcvNo)
            ->select('product_id', DB::raw('SUM(NVL(qty,0)) as qty'))
            ->groupBy('product_id')
            ->pluck('qty', 'product_id');

        // Ditolak hanya bila tanpa nota ini stok jadi minus DAN ada barang keluar sejak nota diposting.
        // Ledger yang memang sudah minus sebelum nota ini (data lama) tidak menghalangi — batal hanya
        // mengembalikan ke keadaan sebelum posting.
        $kurang = [];
        foreach ($qtyPerProduk as $productId => $qty) {
            $saldo = $this->saldoStok('04', (string) $productId, null, self::KATEGORI_STOK);
            if ($saldo - (float) $qty >= 0) {
                continue;
            }
            $keluarSejakPosting = (float) DB::table(self::V_STOK)
                ->where('product_id', (string) $productId)
                ->where('txn_date', '>=', $hdr->rcv_date)
                ->sum(DB::raw('NVL(qty_k,0)'));
            if ($keluarSejakPosting > 0) {
                $kurang[] = (string) $productId;
            }
        }
        if (!empty($kurang)) {
            $nama = DB::table(self::T_PRODUK)->whereIn('product_id', array_slice($kurang, 0, 5))->pluck('product_name')->implode(', ');
            return 'Stok gudang tidak cukup untuk ditarik — ' . count($kurang) . ' ' . self::KATA_BARANG . ' sudah terpakai/ditransfer (' . $nama . (count($kurang) > 5 ? ', …' : '') . '). Batal posting akan membuat stok minus.';
        }

        return null;
    }

    /** Shift dari jam tanggal (rstxn_shiftctls); null bila jam di luar master. */
    protected function shiftPadaJam(string $tanggal): ?string
    {
        try {
            $jam = Carbon::createFromFormat('d/m/Y H:i:s', $tanggal)->format('H:i:s');
        } catch (\Throwable) {
            return null;
        }

        $shift = DB::table('rstxn_shiftctls')
            ->whereNotNull('shift_start')
            ->whereNotNull('shift_end')
            ->whereRaw('? BETWEEN shift_start AND shift_end', [$jam])
            ->value('shift');

        return $shift !== null ? (string) $shift : null;
    }

    /* ══════════════════════════════
     | CLOSE & RESET
     ══════════════════════════════ */
    /**
     * Riwayat pembayaran nota ini — angsuran awal saat posting + pelunasan dari menu Pembayaran Hutang.
     * Hanya tampilan (tanpa hapus). Nota Daftar Tunggu belum punya pembayaran → tak perlu query.
     */
    public function riwayatBayarNota(): array
    {
        if (empty($this->rcvNo) || !in_array($this->rcvStatus, ['H', 'L'], true)) {
            return [];
        }

        return RiwayatBayarHutang::nota(
            self::MEDIS ? SaldoDpSupplier::JENIS_PBF : SaldoDpSupplier::JENIS_NON_MEDIS,
            (string) $this->rcvNo,
        );
    }

    public function closeModal(): void
    {
        $adaNota = $this->rcvNo !== null;
        $this->resetFormFields();
        $this->dispatch('close-modal', name: self::PREFIX . '-actions');
        // JANGAN resetVersion — open berikutnya tinggal incrementVersion dapat angka baru.
        $this->incrementVersion('modal');
        $this->incrementVersion('entry');
        $this->incrementVersion('bayar');
        if ($adaNota) {
            // Isi nota tersimpan per baris — daftar disegarkan supaya nota Daftar Tunggu terlihat.
            $this->dispatch(self::PREFIX . '.saved');
        }
    }

    protected function resetFormFields(): void
    {
        $this->reset(['rcvNo', 'notaBaru', 'rcvStatus', 'rcvDate', 'suppId', 'suppName', 'rcvDesc', 'activeTab', 'entryProductId', 'entryProductName', 'entryQty', 'entryCostPrice', 'entryDiscount1', 'entryDiscount2', 'entryRcvBath', 'entryRcvEd', 'details', 'totalBarang', 'totalQty', 'rcvDiskon', 'totalSetelahDiskon', 'rcvPpn', 'rcvPpnStatus', 'ppnNominal', 'rcvMaterai', 'grandTotal', 'bayar', 'sisa', 'pendingPriceUpdate', 'hargaMasterBaru', 'accId', 'accName', 'shift', 'pratinjau']);
        $this->resetValidation();
    }

    private function resetEntry(): void
    {
        $this->reset(['entryProductId', 'entryProductName', 'entryQty', 'entryCostPrice', 'entryDiscount1', 'entryDiscount2', 'entryRcvBath', 'entryRcvEd']);
    }
};
?>

<div>
    <x-modal name="{{ self::PREFIX }}-actions" size="full" height="full" focusable>
        <div class="flex flex-col min-h-[calc(100vh-8rem)]"
            wire:key="{{ $this->renderKey('modal', [$rcvNo ?? 'new']) }}">

            @php
                $hakEntri = 'gudang.' . self::PREFIX . '.' . ($rcvNo === null || $notaBaru ? 'tambah' : 'ubah');
                // Nota A dibuka user tanpa hak ubah → tampil baca-saja (isian tersimpan otomatis, jadi wajib dikunci).
                $isReadOnly = in_array($rcvStatus, ['H', 'L', 'F'], true) || !auth()->user()->can($hakEntri);
                [$modalTitle, $modeBadgeLabel, $modeBadgeVariant] = match (true) {
                    $rcvNo === null => ['Tambah ' . self::JUDUL, 'Nota Baru', 'success'],
                    in_array($rcvStatus, ['H', 'L'], true) => [self::JUDUL . " #{$rcvNo}", $rcvStatus === 'L' ? 'Lunas' : 'Hutang', $rcvStatus === 'L' ? 'success' : 'warning'],
                    $rcvStatus === 'F' => [self::JUDUL . " #{$rcvNo}", 'Batal', 'danger'],
                    default => [self::JUDUL . " #{$rcvNo}", 'Daftar Tunggu', 'alternative'],
                };
                $modalSubtitle = match (true) {
                    $rcvNo === null => 'Isi kepala nota lalu tambahkan barang — nota tersimpan otomatis sebagai Daftar Tunggu saat barang pertama disimpan.',
                    in_array($rcvStatus, ['H', 'L'], true) => 'Sudah diposting — hanya bisa dilihat. Gunakan "Batalkan Transaksi" kalau perlu revisi.',
                    $rcvStatus === 'F' => 'Transaksi sudah dibatalkan — hanya untuk riwayat.',
                    default => 'Daftar Tunggu — setiap baris sudah tersimpan. Belum menambah stok sampai diposting di tab Pembayaran.',
                };
            @endphp

            {{-- ═══════════ HEADER ═══════════ --}}
            <x-modul-dokumen.header :judul="$modalTitle" ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z">
                {{ $modalSubtitle }}
                <x-slot:badge>
                    <x-badge :variant="$modeBadgeVariant">{{ $modeBadgeLabel }}</x-badge>
                </x-slot:badge>
            </x-modul-dokumen.header>

            {{-- ═══════════ KEPALA NOTA + TOTAL (pola Display Pasien + Total Tagihan) ═══════════ --}}
            <div class="px-6 pt-3 pb-3 border-b border-hairline dark:border-gray-700" x-data
                x-on:focus-rcv-date.window="$nextTick(() => setTimeout(() => $refs.inputRcvDate?.focus(), 150))"
                x-on:focus-rcv-desc.window="$nextTick(() => setTimeout(() => $refs.inputRcvDesc?.focus(), 150))">
                <div class="flex items-stretch gap-3">
                    <div class="flex-1 min-w-0 p-3 border border-hairline rounded-2xl bg-canvas dark:bg-gray-900 dark:border-gray-700">
                        <div class="grid grid-cols-1 gap-3 lg:grid-cols-12">
                            <div class="lg:col-span-3">
                                <x-input-label value="Tanggal" :required="true" />
                                <x-text-input type="text" wire:model.blur="rcvDate" placeholder="dd/mm/yyyy hh:mm:ss"
                                    class="w-full mt-1" x-ref="inputRcvDate" :disabled="$isReadOnly"
                                    :error="$errors->has('rcvDate')"
                                    x-on:keydown.enter.prevent="$refs.lovSupplierWrapper?.querySelector('input:not([disabled])')?.focus() || $refs.inputRcvDesc?.focus()" />
                                <x-input-error :messages="$errors->get('rcvDate')" class="mt-1" />
                            </div>
                            <div class="lg:col-span-5" x-ref="lovSupplierWrapper">
                                <livewire:lov.supplier.lov-supplier target="supplier-rcv" label="Supplier"
                                    :jenisSupplier="self::MEDIS ? 'medis' : 'nonmedis'" :initialSuppId="$suppId" :readonly="$isReadOnly"
                                    wire:key="lov-supp-{{ $rcvNo ?? 'new' }}-{{ $renderVersions['modal'] ?? 0 }}" />
                                <x-input-error :messages="$errors->get('suppId')" class="mt-1" />
                            </div>
                            <div class="lg:col-span-4">
                                <x-input-label value="Keterangan" />
                                <x-text-input type="text" wire:model.blur="rcvDesc" placeholder="Keterangan penerimaan / no. faktur"
                                    class="w-full mt-1" x-ref="inputRcvDesc" :disabled="$isReadOnly" maxlength="100"
                                    :error="$errors->has('rcvDesc')"
                                    x-on:keydown.enter.prevent="$el.blur(); $dispatch('penerimaan-goto-tab', { tab: 'Barang', focus: 'focus-entry-product' })" />
                                <x-input-error :messages="$errors->get('rcvDesc')" class="mt-1" />
                            </div>
                        </div>
                    </div>

                    {{-- Total Tagihan --}}
                    <div class="flex flex-col justify-center flex-shrink-0 px-8 py-3 min-w-[220px] text-right border rounded-2xl bg-brand-green/10 dark:bg-brand-lime/10 border-brand-green/20 dark:border-brand-lime/20">
                        <p class="mb-1 text-xs font-medium tracking-wide uppercase text-brand-green dark:text-brand-lime whitespace-nowrap">
                            Grand Total
                        </p>
                        <p class="text-2xl font-bold text-ink dark:text-white tabular-nums whitespace-nowrap">
                            Rp {{ number_format($grandTotal) }}
                        </p>
                        <p class="pt-1.5 mt-1.5 text-xs font-semibold border-t border-brand-green/20 dark:border-brand-lime/20 text-muted dark:text-gray-300 whitespace-nowrap">
                            {{ count($details) }} item &middot; Qty {{ number_format($totalQty) }}
                        </p>
                    </div>
                </div>
            </div>

            {{-- ═══════════ BODY: TAB BARANG | PEMBAYARAN ═══════════ --}}
            <div class="flex-1 px-4 py-3 overflow-y-auto bg-surface-soft/70 dark:bg-gray-950/20">
                <div x-data="{ tab: @entangle('activeTab'), panduan: false }"
                    x-on:penerimaan-goto-tab.window="
                        document.activeElement?.blur();
                        tab = $event.detail.tab;
                        if ($event.detail.focus) setTimeout(() => window.dispatchEvent(new CustomEvent($event.detail.focus)), 120);
                    "
                    class="bg-canvas border border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">

                    <div class="relative">
                        <x-tabs variant="underline" class="flex-wrap p-2 pr-36">
                            <x-tab active-expr="tab === 'Barang'" x-on:click="tab = 'Barang'">
                                Barang ({{ count($details) }})
                            </x-tab>
                            <x-tab active-expr="tab === 'Pembayaran'" x-on:click="tab = 'Pembayaran'">
                                Pembayaran
                            </x-tab>
                        </x-tabs>
                        {{-- Panduan biru dipindah ke baris tab supaya isi tab Pembayaran muat tanpa scroll --}}
                        <button type="button" x-on:click="panduan = !panduan"
                            class="absolute flex items-center gap-1.5 -translate-y-1/2 top-1/2 right-3 px-3 py-1.5 text-xs font-semibold text-blue-900 border border-blue-200 rounded-xl bg-blue-50 hover:bg-blue-100 dark:text-blue-200 dark:bg-blue-900/20 dark:border-blue-700 dark:hover:bg-blue-900/30">
                            <svg class="w-4 h-4 text-blue-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                            </svg>
                            Cara Pakai
                            <svg class="w-3.5 h-3.5 text-blue-600 transition-transform" :class="panduan ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                            </svg>
                        </button>
                    </div>

                    {{-- PANDUAN (biru-info, default tertutup) — Cara Pakai — Nota, Posting & Batal Penerimaan --}}
                    <div x-show="panduan" x-collapse x-cloak
                        class="px-4 py-3 mx-3 mb-1 text-xs text-blue-900 border border-blue-200 rounded-2xl bg-blue-50 dark:bg-blue-900/20 dark:border-blue-700 dark:text-blue-200">
                        <p class="mb-1 font-semibold">Cara Pakai — Nota, Posting &amp; Batal Penerimaan</p>
                        <ul class="ml-4 space-y-1 list-disc">
                            <li>Nota tersimpan sebagai <strong>Daftar Tunggu</strong> begitu barang pertama disimpan; setiap baris barang dan isian diskon/PPN/materai/akun kas/shift langsung tersimpan. Boleh ditutup lalu dilanjutkan dari daftar.</li>
                            <li>Nota Daftar Tunggu <strong>belum menambah stok</strong> dan belum tercatat sebagai hutang — baru setelah <strong>Posting</strong>.</li>
                            <li>Urutan: Diskon → PPN → Materai → Bayar → Akun Kas → Shift → <strong>Posting</strong> → periksa dialog konfirmasi.</li>
                            <li>Bayar sekarang (angsuran awal) <strong>tidak boleh melebihi grand total</strong> — bayar ke supplier tidak ada kembalian. Bayar 0 / sebagian = HUTANG, dilunasi di menu {{ self::MENU_HUTANG }} (bisa memakai Saldo DP).</li>
                            <li>Shift kas keluar mengikuti jam Tanggal Penerimaan, bukan jam tombol ditekan.</li>
                            <li>Setelah diposting, nota tidak bisa diubah. Untuk revisi: <strong>Batalkan Transaksi</strong> (Admin/TU) → nota kembali ke Daftar Tunggu dan langsung bisa diubah.</li>
                            <li>Batal posting <strong>ditolak</strong> bila: nota tahun lalu; stok {{ self::KATA_BARANG }} sudah terpakai/ditransfer; sudah ada pelunasan dari menu {{ self::MENU_HUTANG }}; atau pembayarannya satu transaksi dengan nota lain.</li>
                        </ul>
                    </div>

                    {{-- ─────────── TAB BARANG — kiri: isian · kanan: daftar barang (pola Administrasi RI) ─────────── --}}
                    <div x-show="tab === 'Barang'" x-cloak class="p-3 min-h-[300px]"
                        x-on:focus-entry-product.window="$nextTick(() => setTimeout(() => $refs.entryProductWrapper?.querySelector('input:not([disabled])')?.focus(), 150))"
                        x-on:focus-entry-qty.window="$nextTick(() => setTimeout(() => $refs.inputEntryQty?.focus(), 150))">

                        @if (empty($suppId))
                            <div class="flex flex-col items-center justify-center gap-2 py-12 text-center border border-dashed rounded-2xl border-gray-300 bg-surface-soft/60 dark:bg-gray-800/30 dark:border-gray-700">
                                <svg class="w-10 h-10 text-muted-soft" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z" />
                                </svg>
                                <p class="text-sm text-muted dark:text-gray-400">
                                    Pilih <span class="font-semibold text-brand dark:text-brand-lime">Supplier</span> di kepala nota untuk mulai menambahkan barang.
                                </p>
                            </div>
                        @else
                            <div class="grid items-start grid-cols-1 gap-3 {{ $isReadOnly ? '' : 'lg:grid-cols-5' }}">

                                {{-- ══ KIRI: isian barang — Enter di ED = tersimpan ══ --}}
                                @if (!$isReadOnly)
                                    <div class="p-4 border lg:col-span-2 border-hairline rounded-2xl bg-surface-soft dark:border-gray-700 dark:bg-gray-800/40"
                                        wire:key="entry-section-{{ $renderVersions['entry'] ?? 0 }}">
                                        <div class="grid grid-cols-4 gap-3">
                                            {{-- Barang — Enter di LOV kosong → lompat ke tab Pembayaran --}}
                                            <div class="col-span-4" x-ref="entryProductWrapper"
                                                x-on:keydown.enter="if (!$event.target.value?.trim()) $dispatch('penerimaan-goto-tab', { tab: 'Pembayaran', focus: 'focus-input-diskon-rcv' })">
                                                @if (self::MEDIS)
                                                    <livewire:lov.product.lov-product target="product-rcv" label="Barang"
                                                        :initialProductId="$entryProductId"
                                                        wire:key="lov-prod-{{ $rcvNo ?? 'new' }}-{{ $renderVersions['entry'] ?? 0 }}" />
                                                @else
                                                    <livewire:lov.product-non.lov-product-non target="product-rcv" label="Barang"
                                                        :initialProductId="$entryProductId"
                                                        wire:key="lov-prod-{{ $rcvNo ?? 'new' }}-{{ $renderVersions['entry'] ?? 0 }}" />
                                                @endif
                                                <x-input-error :messages="$errors->get('entryProductId')" class="mt-1" />
                                            </div>
                                            <div>
                                                <x-input-label value="Qty" />
                                                <x-text-input-number wire:model="entryQty" x-ref="inputEntryQty"
                                                    :error="$errors->has('entryQty')"
                                                    x-on:keydown.enter.prevent="$el.blur(); $nextTick(() => $refs.inputEntryCost?.focus())" />
                                                <x-input-error :messages="$errors->get('entryQty')" class="mt-1" />
                                            </div>
                                            <div>
                                                <x-input-label value="Harga" />
                                                <x-text-input-number wire:model="entryCostPrice" x-ref="inputEntryCost"
                                                    :error="$errors->has('entryCostPrice')"
                                                    x-on:keydown.enter.prevent="$el.blur(); $nextTick(() => { $wire.cekHargaBeliEntry(); $refs.inputEntryDisc1?.focus() })" />
                                                <x-input-error :messages="$errors->get('entryCostPrice')" class="mt-1" />
                                            </div>
                                            <div>
                                                <x-input-label value="Disc 1" />
                                                <x-text-input type="text" wire:model="entryDiscount1" class="mt-1"
                                                    placeholder="10% / 5000" :error="$errors->has('entryDiscount1')" x-ref="inputEntryDisc1"
                                                    x-on:keydown.enter.prevent="$refs.inputEntryDisc2?.focus()" />
                                                <x-input-error :messages="$errors->get('entryDiscount1')" class="mt-1" />
                                            </div>
                                            <div>
                                                <x-input-label value="Disc 2" />
                                                <x-text-input type="text" wire:model="entryDiscount2" class="mt-1"
                                                    placeholder="5% / 1000" :error="$errors->has('entryDiscount2')" x-ref="inputEntryDisc2"
                                                    x-on:keydown.enter.prevent="($refs.inputEntryBatch ?? $refs.inputEntryEd)?.focus()" />
                                                <x-input-error :messages="$errors->get('entryDiscount2')" class="mt-1" />
                                            </div>
                                            @if (self::MEDIS)
                                                <div class="col-span-2">
                                                    <x-input-label value="Batch" />
                                                    <x-text-input type="text" wire:model="entryRcvBath" class="mt-1"
                                                        placeholder="Batch" :error="$errors->has('entryRcvBath')" x-ref="inputEntryBatch"
                                                        x-on:keydown.enter.prevent="$refs.inputEntryEd?.focus()" />
                                                    <x-input-error :messages="$errors->get('entryRcvBath')" class="mt-1" />
                                                </div>
                                            @endif
                                            <div class="{{ self::MEDIS ? 'col-span-2' : 'col-span-4' }}">
                                                <x-input-label :value="self::MEDIS ? 'ED' : 'ED (opsional)'" />
                                                <x-text-input type="text" wire:model="entryRcvEd" class="mt-1"
                                                    placeholder="dd/mm/yyyy" :error="$errors->has('entryRcvEd')" x-ref="inputEntryEd"
                                                    x-on:keydown.enter.prevent="$wire.tambahBarang()" />
                                                <x-input-error :messages="$errors->get('entryRcvEd')" class="mt-1" />
                                            </div>
                                        </div>

                                        <div class="flex items-start justify-between gap-3 mt-3">
                                            <p class="text-xs text-muted dark:text-gray-400">
                                                Tekan <span class="px-1.5 py-0.5 font-semibold rounded border border-hairline bg-canvas text-body dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200">Enter</span>
                                                di kolom <strong>ED</strong> untuk menyimpan barang ke nota. Enter di kolom Barang yang kosong → tab Pembayaran.
                                            </p>
                                            {{-- Batal — ikon ×, BUKAN tombol Tambah --}}
                                            <x-icon-button color="gray" type="button" wire:click.prevent="resetEntryForm"
                                                title="Batal — kosongkan form entri">
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                                </svg>
                                            </x-icon-button>
                                        </div>

                                        {{-- KONFIRMASI UPDATE HARGA (amber = warning) --}}
                                        @if (!empty($pendingPriceUpdate))
                                            <div class="px-3 py-2.5 mt-3 border border-amber-300 rounded-xl bg-amber-50 dark:bg-amber-900/20 dark:border-amber-700">
                                                <div class="text-sm text-amber-800 dark:text-amber-200">
                                                    Harga <strong>{{ $pendingPriceUpdate['product_name'] }}</strong> berubah
                                                    (Rp {{ number_format($pendingPriceUpdate['old_price']) }} &rarr; Rp
                                                    {{ number_format($pendingPriceUpdate['new_price']) }}).
                                                    Update harga di master barang?
                                                </div>
                                                <div class="flex gap-2 mt-2">
                                                    <x-primary-button type="button" wire:click="confirmUpdateHarga" class="!py-1 !px-3 text-sm">
                                                        <x-ikon nama="simpan" /> Ya, Update
                                                    </x-primary-button>
                                                    <x-secondary-button type="button" wire:click="skipUpdateHarga" class="!py-1 !px-3 text-sm">
                                                        <x-ikon nama="batal" /> Tidak
                                                    </x-secondary-button>
                                                </div>
                                            </div>
                                        @endif
                                    </div>
                                @endif

                                {{-- ══ KANAN: daftar barang ══ --}}
                                <div class="overflow-hidden border bg-canvas border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900 {{ $isReadOnly ? '' : 'lg:col-span-3' }}">
                                    <div class="flex items-center justify-between px-4 py-2.5 border-b border-hairline dark:border-gray-700">
                                        <h3 class="text-sm font-semibold text-body dark:text-gray-300">Daftar Barang</h3>
                                        <x-badge variant="gray">{{ count($details) }} item</x-badge>
                                    </div>
                                    <div class="overflow-x-auto">
                                        <table class="min-w-full text-sm">
                                            <thead class="text-xs font-semibold tracking-wide text-left text-gray-600 uppercase bg-surface-soft dark:bg-gray-800 dark:text-gray-300">
                                                <tr>
                                                    <th class="px-3 py-2">#</th>
                                                    <th class="px-3 py-2">Barang</th>
                                                    <th class="px-3 py-2 text-right">Qty</th>
                                                    <th class="px-3 py-2 text-right">Harga · Disc</th>
                                                    <th class="px-3 py-2 text-right">Total</th>
                                                    <th class="px-3 py-2">{{ self::MEDIS ? 'Batch · ED' : 'ED' }}</th>
                                                    @if (!$isReadOnly)
                                                        <th class="px-3 py-2"></th>
                                                    @endif
                                                </tr>
                                            </thead>
                                            <tbody class="divide-y divide-hairline dark:divide-gray-700">
                                                @forelse($details as $i => $dtl)
                                                    <tr wire:key="dtl-{{ $dtl['rcv_dtl'] }}" class="hover:bg-surface-soft dark:hover:bg-gray-800/50">
                                                        <td class="px-3 py-1.5 text-muted-soft">{{ $i + 1 }}</td>
                                                        <td class="px-3 py-1.5">
                                                            <div class="font-medium text-ink dark:text-gray-100">{{ $dtl['product_name'] ?? '-' }}</div>
                                                            <div class="text-xs text-muted-soft">{{ $dtl['product_id'] }}</div>
                                                        </td>
                                                        <td class="px-3 py-1.5 font-mono text-right">{{ number_format($dtl['qty'] ?? 0) }}</td>
                                                        <td class="px-3 py-1.5 text-right">
                                                            <div class="font-mono">{{ number_format($dtl['cost_price'] ?? 0) }}</div>
                                                            @if (!empty($dtl['dsp_discount']) || !empty($dtl['dsp_discount1']))
                                                                <div class="text-xs text-amber-700 dark:text-amber-400">
                                                                    {{ collect([$dtl['dsp_discount'] ?? null, $dtl['dsp_discount1'] ?? null])->filter()->implode(' + ') }}
                                                                </div>
                                                            @endif
                                                        </td>
                                                        <td class="px-3 py-1.5 font-mono font-semibold text-right whitespace-nowrap text-brand dark:text-brand-lime">
                                                            Rp {{ number_format($dtl['vtotal'] ?? 0) }}</td>
                                                        <td class="px-3 py-1.5 whitespace-nowrap">
                                                            @if (self::MEDIS)
                                                                <div>{{ $dtl['rcv_bath'] ?? '-' }}</div>
                                                                <div class="text-xs text-muted-soft">{{ $dtl['rcv_ed'] ?: '-' }}</div>
                                                            @else
                                                                {{ $dtl['rcv_ed'] ?: '-' }}
                                                            @endif
                                                        </td>
                                                        @if (!$isReadOnly)
                                                            <td class="px-3 py-1.5 text-right">
                                                                {{-- Tombol hapus baku: dialog konfirmasi modal, tinggi standar 40px --}}
                                                                <x-hapus-button :action="'hapusBarang(' . (int) $dtl['rcv_dtl'] . ')'"
                                                                    title="Hapus dari nota"
                                                                    :message="'Hapus ' . ($dtl['product_name'] ?? 'barang ini') . ' dari nota?'" />
                                                            </td>
                                                        @endif
                                                    </tr>
                                                @empty
                                                    <tr>
                                                        <td colspan="{{ $isReadOnly ? 6 : 7 }}" class="px-4 py-10 text-sm text-center text-muted-soft">
                                                            Belum ada barang{{ $isReadOnly ? '.' : ' — isi di kiri, tiap baris langsung tersimpan.' }}
                                                        </td>
                                                    </tr>
                                                @endforelse
                                            </tbody>
                                            @if (count($details) > 0)
                                                <tfoot class="border-t border-hairline bg-surface-soft dark:bg-gray-800 dark:border-gray-700">
                                                    <tr>
                                                        <td colspan="2" class="px-3 py-2 font-semibold text-right text-muted dark:text-gray-300">Total Barang</td>
                                                        <td class="px-3 py-2 font-mono font-semibold text-right">{{ number_format($totalQty) }}</td>
                                                        <td></td>
                                                        <td class="px-3 py-2 font-mono font-bold text-right whitespace-nowrap text-brand dark:text-brand-lime">Rp {{ number_format($totalBarang) }}</td>
                                                        <td colspan="{{ $isReadOnly ? 1 : 2 }}"></td>
                                                    </tr>
                                                </tfoot>
                                            @endif
                                        </table>
                                    </div>
                                </div>
                            </div>
                        @endif
                    </div>

                    {{-- ─────────── TAB PEMBAYARAN — ringkas, muat satu layar tanpa scroll ─────────── --}}
                    <div x-show="tab === 'Pembayaran'" x-cloak class="px-3 pt-2 pb-3"
                        wire:key="{{ $this->renderKey('bayar', [$rcvNo ?? 'new']) }}"
                        x-data="{
                            fokusKe(ref) {
                                const coba = () => {
                                    const el = this.$refs[ref];
                                    if (!el || el === document.activeElement) return;
                                    if (document.activeElement?.matches('input, select, textarea')) return;
                                    el.focus();
                                    el.select?.();
                                };
                                this.$nextTick(() => { coba(); setTimeout(coba, 150); });
                            }
                        }"
                        x-on:focus-lov-kas-rcv.window="$nextTick(() => {
                            const fokus = () => {
                                const el = $refs.lovKasRcv?.querySelector('input:not([disabled])') || $refs.lovKasRcv?.querySelector('button');
                                if (!el || el === document.activeElement) return;
                                if (document.activeElement?.matches('input, select, textarea')) return;
                                el.focus();
                            };
                            fokus();
                            setTimeout(fokus, 150);
                        })"
                        x-on:focus-btn-posting-rcv.window="fokusKe('btnPostingRcv')"
                        x-on:focus-input-diskon-rcv.window="fokusKe('inputDiskonRcv')">

                        @if ($rcvStatus === 'F')
                            <div class="p-6 text-sm text-center border rounded-2xl text-muted border-hairline dark:border-gray-700 dark:text-gray-400">
                                Transaksi dibatalkan — tidak ada pembayaran.
                            </div>
                        @else
                            @php
                                // Baris ringkas: label text-sm, angka text-base — muat satu layar tanpa scroll.
                                $baris = 'flex items-center justify-between gap-3 py-1.5';
                                $barisIsi = 'flex items-center justify-between gap-3 py-1 px-2 -mx-2 rounded-lg bg-amber-50/70 dark:bg-amber-900/10';
                                $angka = 'text-base font-bold tabular-nums text-ink dark:text-gray-100';
                                // Nota sudah diposting → kartu kanan = Riwayat Pembayaran (pola kasir Administrasi RJ):
                                // angsuran awal + pelunasan dari menu hutang. Nota Daftar Tunggu tak di-query.
                                $sudahPosting = in_array($rcvStatus, ['H', 'L'], true);
                                $riwayatBayar = $sudahPosting ? $this->riwayatBayarNota() : [];
                                $sudahDibayar = (int) collect($riwayatBayar)->sum('nominal');
                                // Status nota yang jadi patokan (sama dengan menu hutang): L = lunas → sisa 0.
                                // Banyak nota L data lama (Forms/Cash Out) tanpa receivepayments → rincian tak lengkap.
                                $sisaHutang = $rcvStatus === 'L' ? 0 : max(0, $grandTotal - $sudahDibayar);
                                $rincianTakLengkap = $rcvStatus === 'L' && $sudahDibayar < $grandTotal;
                            @endphp
                            <div class="grid items-start w-full grid-cols-1 gap-4 mx-auto max-w-6xl lg:grid-cols-2">

                                {{-- ══ KIRI: perhitungan tagihan ══ --}}
                                <div class="px-4 py-3 border border-hairline rounded-2xl dark:border-gray-700 bg-canvas dark:bg-gray-900">
                                    <h3 class="flex items-center gap-2 mb-1 text-xs font-semibold tracking-wide text-blue-700 uppercase dark:text-blue-300">
                                        <span class="inline-block w-2 h-2 bg-blue-500 rounded-full"></span>
                                        Perhitungan Tagihan
                                    </h3>
                                    <dl class="text-sm divide-y divide-hairline dark:divide-gray-700">
                                        <div class="{{ $baris }}">
                                            <dt class="text-muted dark:text-gray-400">Total Barang</dt>
                                            <dd class="{{ $angka }}">Rp {{ number_format($totalBarang) }}</dd>
                                        </div>

                                        <div class="{{ $barisIsi }}">
                                            <dt class="font-semibold text-amber-700 dark:text-amber-400">Diskon <span class="text-xs font-normal opacity-70">(Rp)</span></dt>
                                            <dd class="text-right">
                                                @if ($isReadOnly)
                                                    <span class="text-base font-bold tabular-nums text-amber-700 dark:text-amber-300">&minus; Rp {{ number_format($rcvDiskon ?? 0) }}</span>
                                                @else
                                                    <div class="w-40">
                                                        <x-text-input-number wire:model="rcvDiskon" placeholder="0" x-ref="inputDiskonRcv"
                                                            :error="$errors->has('rcvDiskon')"
                                                            x-on:keydown.enter.prevent="$el.blur(); fokusKe('inputPpnRcv')" />
                                                    </div>
                                                    <x-input-error :messages="$errors->get('rcvDiskon')" class="mt-1 text-right" />
                                                @endif
                                            </dd>
                                        </div>

                                        <div class="{{ $baris }}">
                                            <dt class="text-muted dark:text-gray-400">Setelah Diskon</dt>
                                            <dd class="{{ $angka }}">Rp {{ number_format($totalSetelahDiskon) }}</dd>
                                        </div>

                                        {{-- Saklar status PPN (rcv_ppn_status) + persen dalam satu baris.
                                             Dimatikan → persen dinolkan; dinyalakan → ambil PPN_VALUE dari identitas RS. --}}
                                        <div class="{{ $barisIsi }}">
                                            <dt class="flex items-center gap-3 font-semibold text-amber-700 dark:text-amber-400">
                                                <span>PPN <span class="text-xs font-normal opacity-70">(%)</span></span>
                                                @if ($isReadOnly)
                                                    <span class="text-xs font-normal text-muted dark:text-gray-400">{{ $rcvPpnStatus === '1' ? 'Kena PPN' : 'Bebas PPN' }}</span>
                                                @else
                                                    <x-toggle wire:model="rcvPpnStatus" trueValue="1" falseValue="0"
                                                        :label="$rcvPpnStatus === '1' ? 'Kena PPN' : 'Bebas PPN'" />
                                                @endif
                                                <span class="text-xs font-normal text-muted dark:text-gray-400 tabular-nums">= Rp {{ number_format($ppnNominal) }}</span>
                                            </dt>
                                            <dd class="text-right">
                                                @if ($isReadOnly)
                                                    <span class="{{ $angka }}">{{ $rcvPpn ?? 0 }}%</span>
                                                @else
                                                    {{-- PPN persen: input biasa, BUKAN x-text-input-number — komponen itu
                                                         mengirim integer bersih, sedangkan $rcvPpn float (mis. 11,5%).
                                                         Huruf disaring di input supaya ?float tidak TypeError sebelum validasi. --}}
                                                    <div class="w-40">
                                                        <x-text-input type="text" inputmode="decimal" wire:model.blur="rcvPpn"
                                                            placeholder="0" x-ref="inputPpnRcv" class="text-right tabular-nums"
                                                            :error="$errors->has('rcvPpn')" :disabled="$rcvPpnStatus === '0'"
                                                            x-on:input="$el.value = $el.value.replace(/[^0-9.,]/g, '').replace(',', '.')"
                                                            x-on:keydown.enter.prevent="$el.blur(); fokusKe('inputMateraiRcv')" />
                                                    </div>
                                                    <x-input-error :messages="$errors->get('rcvPpn')" class="mt-1 text-right" />
                                                @endif
                                            </dd>
                                        </div>

                                        <div class="{{ $barisIsi }}">
                                            <dt class="font-semibold text-amber-700 dark:text-amber-400">Materai <span class="text-xs font-normal opacity-70">(Rp)</span></dt>
                                            <dd class="text-right">
                                                @if ($isReadOnly)
                                                    <span class="{{ $angka }}">Rp {{ number_format($rcvMaterai ?? 0) }}</span>
                                                @else
                                                    <div class="w-40">
                                                        <x-text-input-number wire:model="rcvMaterai" placeholder="0"
                                                            x-ref="inputMateraiRcv" :error="$errors->has('rcvMaterai')"
                                                            x-on:keydown.enter.prevent="$el.blur(); fokusKe('inputBayarRcv')" />
                                                    </div>
                                                    <x-input-error :messages="$errors->get('rcvMaterai')" class="mt-1 text-right" />
                                                @endif
                                            </dd>
                                        </div>

                                        <div class="flex items-center justify-between gap-3 px-2 py-1 -mx-2 rounded-lg bg-blue-50 dark:bg-blue-900/15">
                                            <dt class="font-bold text-blue-700 dark:text-blue-300">Grand Total</dt>
                                            <dd class="text-lg font-bold text-blue-700 tabular-nums dark:text-blue-300">Rp {{ number_format($grandTotal) }}</dd>
                                        </div>
                                    </dl>
                                </div>

                                @if ($sudahPosting)
                                {{-- ══ KANAN (nota diposting): pembayaran NOTA INI saja — ringkasan dulu, lalu rinciannya.
                                     Nominal = bagian untuk nota ini (receivepayments), bukan total kas keluar gabungan. ══ --}}
                                <div class="px-4 py-3 border border-hairline rounded-2xl dark:border-gray-700 bg-canvas dark:bg-gray-900">
                                    <div class="flex items-center justify-between gap-2">
                                        <h3 class="flex items-center gap-2 text-xs font-semibold tracking-wide uppercase text-emerald-700 dark:text-emerald-300">
                                            <span class="inline-block w-2 h-2 rounded-full bg-emerald-500"></span>
                                            Pembayaran Nota Ini
                                        </h3>
                                        @if ($sisaHutang > 0)
                                            <x-badge variant="danger">Belum Lunas</x-badge>
                                        @else
                                            <x-badge variant="success">Lunas</x-badge>
                                        @endif
                                    </div>
                                    <dl class="text-sm divide-y divide-hairline dark:divide-gray-700">
                                        <div class="{{ $baris }}">
                                            <dt class="font-bold text-blue-700 dark:text-blue-300">Grand Total Nota</dt>
                                            <dd class="text-lg font-bold text-blue-700 tabular-nums dark:text-blue-300">Rp {{ number_format($grandTotal) }}</dd>
                                        </div>
                                        <div class="{{ $baris }}">
                                            <dt class="text-muted dark:text-gray-400">Sudah dibayar <span class="text-xs">({{ count($riwayatBayar) }}x)</span></dt>
                                            <dd class="text-base font-bold tabular-nums text-emerald-700 dark:text-emerald-300">Rp {{ number_format($sudahDibayar) }}</dd>
                                        </div>
                                        <div class="{{ $baris }} px-2 -mx-2 rounded-lg {{ $sisaHutang > 0 ? 'bg-rose-50 dark:bg-rose-900/15' : 'bg-emerald-50 dark:bg-emerald-900/15' }}">
                                            <dt class="font-bold {{ $sisaHutang > 0 ? 'text-error dark:text-rose-400' : 'text-success' }}">Sisa Hutang</dt>
                                            <dd class="text-base font-bold tabular-nums {{ $sisaHutang > 0 ? 'text-error dark:text-rose-300' : 'text-emerald-700 dark:text-emerald-300' }}">Rp {{ number_format($sisaHutang) }}</dd>
                                        </div>
                                    </dl>

                                    {{-- Rincian: tiap baris = bagian pembayaran untuk nota ini --}}
                                    <div class="mt-1.5 overflow-auto border max-h-40 border-hairline rounded-xl dark:border-gray-700">
                                        <table class="w-full text-sm">
                                            <thead class="sticky top-0 text-xs text-left text-muted bg-surface-soft dark:bg-gray-800 dark:text-gray-300">
                                                <tr>
                                                    <th class="px-3 py-1.5 font-semibold">Tanggal</th>
                                                    <th class="px-3 py-1.5 font-semibold">Dibayar dari</th>
                                                    <th class="px-3 py-1.5 font-semibold text-right">Nominal</th>
                                                </tr>
                                            </thead>
                                            <tbody class="divide-y divide-hairline dark:divide-gray-700">
                                                @forelse ($riwayatBayar as $row)
                                                    <tr wire:key="bayar-nota-{{ $row['id'] }}">
                                                        <td class="px-3 py-1.5 whitespace-nowrap">
                                                            <div class="text-ink dark:text-gray-200">{{ $row['tgl'] }}</div>
                                                            <div class="text-xs text-muted dark:text-gray-400">
                                                                {{ $row['angsuranAwal'] ? 'Bayar saat posting' : 'Pelunasan' }} · Shift {{ $row['shift'] ?: '-' }}
                                                            </div>
                                                        </td>
                                                        <td class="px-3 py-1.5 text-ink dark:text-gray-200">{{ $row['accName'] ?: '-' }}</td>
                                                        <td class="px-3 py-1.5 font-semibold text-right tabular-nums whitespace-nowrap text-ink dark:text-gray-100">Rp {{ number_format($row['nominal']) }}</td>
                                                    </tr>
                                                @empty
                                                    <tr>
                                                        <td colspan="3" class="px-3 py-4 text-sm text-center text-muted-soft dark:text-gray-500">
                                                            {{ $rcvStatus === 'L' ? 'Rincian pembayaran tidak tercatat (data lama).' : 'Belum ada pembayaran — seluruh nota masih hutang.' }}
                                                        </td>
                                                    </tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                    <p class="mt-1.5 text-xs text-muted dark:text-gray-400">
                                        @if ($rincianTakLengkap)
                                            Nota sudah lunas; sebagian pembayarannya tercatat di sistem lama sehingga tidak tampil rinci di sini.
                                        @else
                                            Pelunasan berikutnya &amp; hapus salah bayar ada di menu {{ self::MENU_HUTANG }}.
                                        @endif
                                    </p>
                                </div>
                                @else
                                {{-- ══ KANAN: pembayaran ══ --}}
                                <div class="px-4 py-3 border border-hairline rounded-2xl dark:border-gray-700 bg-canvas dark:bg-gray-900">
                                    <h3 class="flex items-center gap-2 mb-1 text-xs font-semibold tracking-wide uppercase text-emerald-700 dark:text-emerald-300">
                                        <span class="inline-block w-2 h-2 rounded-full bg-emerald-500"></span>
                                        {{ $isReadOnly ? 'Pembayaran Awal' : 'Pembayaran' }}
                                    </h3>
                                    {{-- Grand Total tidak diulang di sini — sudah sejajar di kartu kiri & kepala nota;
                                         ruangnya dipakai baris info LOV kas supaya tab tetap tanpa scroll. --}}
                                    <dl class="text-sm divide-y divide-hairline dark:divide-gray-700">
                                        <div class="{{ $barisIsi }}">
                                            <dt class="font-bold text-amber-700 dark:text-amber-400">Bayar <span class="text-xs font-normal opacity-70">(Rp)</span></dt>
                                            <dd class="text-right">
                                                @if ($isReadOnly)
                                                    <span class="{{ $angka }}">Rp {{ number_format($bayar ?? 0) }}</span>
                                                @else
                                                    <div class="w-40">
                                                        <x-text-input-number wire:model="bayar" placeholder="0" x-ref="inputBayarRcv"
                                                            :error="$errors->has('bayar')"
                                                            x-on:keydown.enter.prevent="$el.blur(); $dispatch('focus-lov-kas-rcv')" />
                                                    </div>
                                                @endif
                                            </dd>
                                        </div>

                                        {{-- Hasil: kurang / pas / lebih — selalu satu baris supaya tinggi kartu tetap --}}
                                        @php $adaBayar = $isReadOnly || (int) ($bayar ?? 0) > 0; @endphp
                                        <div class="{{ $baris }} px-2 -mx-2 rounded-lg {{ !$adaBayar ? '' : ($sisa < 0 ? 'bg-rose-50 dark:bg-rose-900/15' : 'bg-emerald-50 dark:bg-emerald-900/15') }}">
                                            @if (!$adaBayar)
                                                <dt class="text-muted dark:text-gray-400">Belum dibayar — seluruhnya jadi hutang</dt>
                                                <dd class="{{ $angka }}">Rp {{ number_format($grandTotal) }}</dd>
                                            @elseif ($sisa < 0)
                                                <dt class="font-bold text-error dark:text-rose-400">{{ $isReadOnly ? 'Sisa saat posting' : 'Sisa (jadi hutang)' }}</dt>
                                                <dd class="text-base font-bold tabular-nums text-error dark:text-rose-300">Rp {{ number_format(abs($sisa)) }}</dd>
                                            @elseif ($sisa === 0)
                                                <dt class="font-bold text-success dark:text-success">Pas — Lunas</dt>
                                                <dd class="text-base font-bold text-emerald-700 dark:text-emerald-300">Rp 0</dd>
                                            @else
                                                <dt class="font-bold text-error dark:text-rose-400">Melebihi Grand Total</dt>
                                                <dd class="text-base font-bold tabular-nums text-error dark:text-rose-300">Rp {{ number_format($sisa) }}</dd>
                                            @endif
                                        </div>
                                    </dl>
                                    <x-input-error :messages="$errors->get('bayar')" class="mt-1 text-right" />

                                    @if ($isReadOnly)
                                        <dl class="pt-2 mt-2 space-y-1.5 text-sm border-t border-hairline dark:border-gray-700">
                                            <div class="flex justify-between gap-3">
                                                <dt class="text-muted dark:text-gray-400">Akun kas</dt>
                                                <dd class="font-medium text-ink dark:text-gray-100">{{ $accName ?: ($accId ?: '-') }}</dd>
                                            </div>
                                            <div class="flex justify-between gap-3">
                                                <dt class="text-muted dark:text-gray-400">Shift</dt>
                                                <dd class="font-medium text-ink dark:text-gray-100">{{ $shift ?: '-' }}</dd>
                                            </div>
                                            <p class="text-xs text-muted dark:text-gray-400">Pelunasan berikutnya ada di menu {{ self::MENU_HUTANG }}.</p>
                                        </dl>
                                    @else
                                        {{-- Akun Kas + Shift sebaris — langkah TERAKHIR sebelum posting --}}
                                        <div class="grid grid-cols-3 gap-3 pt-3 mt-2 border-t border-hairline dark:border-gray-700">
                                            <div class="col-span-2" x-ref="lovKasRcv">
                                                <livewire:lov.kas.lov-kas target="kas-rcv" tipe="" label="Cara Bayar (Akun Kas)"
                                                    :initialAccId="$accId"
                                                    wire:key="lov-kas-rcv-{{ $rcvNo ?? 'new' }}-{{ $renderVersions['bayar'] ?? 0 }}" />
                                                <x-input-error :messages="$errors->get('accId')" class="mt-1" />
                                            </div>
                                            {{-- Shift kas keluar — otomatis dari jam Tanggal Penerimaan, tetap bisa dipilih manual --}}
                                            <div title="Diisi otomatis dari jam Tanggal Penerimaan">
                                                <x-input-label value="Shift" :required="true" />
                                                <x-select-input wire:model.live="shift" class="mt-1" :error="$errors->has('shift')">
                                                    <option value="">-- Shift --</option>
                                                    <option value="1">Shift 1</option>
                                                    <option value="2">Shift 2</option>
                                                    <option value="3">Shift 3</option>
                                                </x-select-input>
                                                <x-input-error :messages="$errors->get('shift')" class="mt-1" />
                                            </div>
                                        </div>

                                        <div class="flex items-center justify-between gap-3 mt-3">
                                            <p class="text-xs text-muted dark:text-gray-400">Shift otomatis dari jam Tanggal Penerimaan.</p>
                                            <x-primary-button type="button" wire:click="siapkanPosting" wire:loading.attr="disabled"
                                                wire:target="siapkanPosting" x-ref="btnPostingRcv"
                                                :disabled="count($details) === 0 || (int) ($bayar ?? 0) > $grandTotal">
                                                <span wire:loading.remove wire:target="siapkanPosting" class="inline-flex items-center gap-2"><x-ikon nama="proses" /> Posting</span>
                                                <span wire:loading wire:target="siapkanPosting"><x-loading /> Memeriksa...</span>
                                            </x-primary-button>
                                        </div>
                                    @endif
                                </div>
                                @endif
                            </div>
                        @endif
                    </div>
                </div>
            </div>

            {{-- ═══════════ FOOTER ═══════════ --}}
            <div class="sticky bottom-0 z-10 px-6 py-3 mt-auto border-t bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    {{-- KIRI: Batalkan Transaksi --}}
                    <div class="flex items-center gap-3">
                        @can('transaksi.batalPenerimaan')
                            @if ($rcvNo && $rcvStatus !== 'F')
                                @php
                                    $batalMsg = $rcvStatus === 'A'
                                        ? 'Nota Daftar Tunggu akan di-set ke status Batal (F). Lanjut?'
                                        : 'Posting dibatalkan: stok nota ini ditarik dari gudang, angsuran awal (bila ada) dihapus dari kas, status kembali ke Daftar Tunggu. Ditolak bila stok sudah terpakai, nota tahun lalu, atau sudah ada pelunasan dari menu ' . self::MENU_HUTANG . '. Lanjut?';
                                @endphp
                                <x-confirm-button variant="danger" action="batalCurrentRcv()"
                                    title="Batalkan Transaksi" :message="$batalMsg"
                                    confirmText="Ya, batalkan" cancelText="Tidak">
                                    <x-ikon nama="batalkan" />
                                    Batalkan Transaksi
                                </x-confirm-button>
                            @endif
                        @endcan
                        @if ($rcvNo)
                            <span class="text-xs text-muted dark:text-gray-400">Nota <strong class="font-mono">#{{ $rcvNo }}</strong></span>
                        @endif
                    </div>

                    {{-- KANAN: Tutup --}}
                    <div class="flex flex-wrap justify-end gap-2">
                        <x-secondary-button type="button" wire:click="closeModal"><x-ikon nama="batal" /> Tutup</x-secondary-button>
                    </div>
                </div>
            </div>

            {{-- KONFIRMASI POSTING — ringkasan sebelum stok & kas tercatat --}}
            @if (!empty($pratinjau))
                <div class="fixed inset-0 z-[70] flex items-center justify-center p-4 bg-gray-900/50"
                    x-data x-init="$nextTick(() => $refs.btnYaPosting?.focus())">
                    <div class="w-full max-w-lg overflow-hidden border shadow-xl bg-canvas rounded-2xl border-hairline dark:bg-gray-900 dark:border-gray-700">
                        <div class="px-5 py-4 border-b border-hairline dark:border-gray-700">
                            <h3 class="text-base font-semibold text-ink dark:text-gray-100">Konfirmasi Posting</h3>
                            <p class="mt-0.5 text-sm text-muted dark:text-gray-400">
                                Setelah diposting, stok masuk gudang dan nota tidak bisa diubah lagi.
                            </p>
                        </div>

                        <dl class="px-5 py-4 space-y-2 text-sm">
                            <div class="flex justify-between gap-3">
                                <dt class="text-muted dark:text-gray-400">Supplier</dt>
                                <dd class="font-medium text-right text-ink dark:text-gray-100">{{ $suppName }}</dd>
                            </div>
                            <div class="flex justify-between gap-3">
                                <dt class="text-muted dark:text-gray-400">Jumlah item</dt>
                                <dd class="text-ink dark:text-gray-100">{{ $pratinjau['jumlahItem'] }}</dd>
                            </div>
                            <div class="flex justify-between gap-3">
                                <dt class="text-muted dark:text-gray-400">Grand total</dt>
                                <dd class="font-mono font-semibold text-ink dark:text-gray-100">Rp {{ number_format($pratinjau['grandTotal']) }}</dd>
                            </div>
                            <div class="flex justify-between gap-3">
                                <dt class="text-muted dark:text-gray-400">Dibayar sekarang</dt>
                                <dd class="font-mono font-semibold text-brand-green dark:text-brand-lime">Rp {{ number_format($pratinjau['bayar']) }}</dd>
                            </div>
                            @if ($pratinjau['bayar'] > 0)
                                <div class="flex justify-between gap-3">
                                    <dt class="text-muted dark:text-gray-400">Akun kas · shift</dt>
                                    <dd class="text-right text-ink dark:text-gray-100">{{ $pratinjau['accName'] }} · Shift {{ $shift }}</dd>
                                </div>
                            @endif
                            <div class="flex items-center justify-between gap-3 pt-2 border-t border-hairline dark:border-gray-700">
                                <dt class="text-muted dark:text-gray-400">Status</dt>
                                <dd>
                                    @if ($pratinjau['status'] === 'L')
                                        <x-badge variant="success">LUNAS</x-badge>
                                    @else
                                        <x-badge variant="warning">HUTANG Rp {{ number_format($pratinjau['sisaHutang']) }}</x-badge>
                                    @endif
                                </dd>
                            </div>
                        </dl>

                        <div class="flex justify-end gap-2 px-5 py-4 border-t border-hairline bg-surface-soft dark:bg-gray-800/50 dark:border-gray-700">
                            <x-secondary-button type="button" wire:click="batalKonfirmasiPosting"><x-ikon nama="batal" /> Batal</x-secondary-button>
                            <x-primary-button type="button" wire:click="posting" x-ref="btnYaPosting"
                                wire:loading.attr="disabled" wire:target="posting">
                                <span wire:loading.remove wire:target="posting" class="inline-flex items-center gap-2"><x-ikon nama="simpan" /> Ya, posting</span>
                                <span wire:loading wire:target="posting"><x-loading /> Menyimpan...</span>
                            </x-primary-button>
                        </div>
                    </div>
                </div>
            @endif
        </div>
    </x-modal>
</div>
