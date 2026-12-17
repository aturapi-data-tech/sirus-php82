<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;

new class extends Component {
    use EmrRITrait, WithRenderVersioningTrait;

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-obat-pinjam-ri'];

    public bool $isFormLocked = false;
    public ?int $riHdrNo = null;
    /**
     * Daftar baris RiObatPinjam hasil query DB — BUKAN dokumen EMR.
     *
     * Dulu dibungkus di properti yang dinamai seperti dokumen `datadaftarri_json`,
     * padahal komponen ini tidak pernah membaca dokumen itu sama sekali. Namanya
     * diluruskan supaya tidak menyesatkan.
     */
    public array $daftarObatPinjam = [];

    public array $formEntry = [
        'riobatDate'   => '',
        'productId'    => '',
        'productName'  => '',
        'productPrice' => '',
        'productQty'   => '1',
    ];

    private function nowFormatted(): string
    {
        return Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
    }

    /* ===============================
     | LISTENER — sync lock saat parent broadcast (post/batal transaksi)
     =============================== */
    #[On('ri.administrasi-selesai')]
    public function onAdministrasiSelesai(?int $riHdrNo = null): void
    {
        if (!$riHdrNo) return;
        // Re-check status DB — lock kalau completed, unlock kalau di-batal-kan.
        if ((int) ($this->riHdrNo ?? 0) === $riHdrNo) {
            $this->isFormLocked = $this->checkRIStatus($this->riHdrNo);
        }
    }

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(): void
    {
        $this->registerAreas($this->renderAreas);
        $this->formEntry['riobatDate'] = $this->nowFormatted();

        if ($this->riHdrNo) {
            $this->findData($this->riHdrNo);
        } else {
            $this->daftarObatPinjam = [];
        }
    }

    private function findData(int $riHdrNo): void
    {
        $rows = DB::table('rstxn_riobats')
            ->join('immst_products', 'immst_products.product_id', '=', 'rstxn_riobats.product_id')
            ->select(
                DB::raw("to_char(riobat_date, 'dd/mm/yyyy hh24:mi:ss') as riobat_date"),
                'rstxn_riobats.product_id',
                'immst_products.product_name',
                'rstxn_riobats.riobat_qty',
                'rstxn_riobats.riobat_price',
                'rstxn_riobats.riobat_no',
            )
            ->where('rstxn_riobats.rihdr_no', $riHdrNo)
            ->orderByDesc('rstxn_riobats.riobat_date')
            ->get();

        $this->daftarObatPinjam = $rows->map(fn($r) => (array) $r)->toArray();
    }

    /* ===============================
     | REFRESH — event dari sibling (paket jasa medis/dokter)
     =============================== */
    #[On('administrasi-obat-pinjam-ri.updated')]
    public function onAdministrasiUpdated(): void
    {
        if ($this->riHdrNo) {
            $this->findData($this->riHdrNo);
        }
    }

    /* ===============================
     | LOV SELECTED — PRODUCT
     =============================== */
    #[On('lov.selected.product-obat-pinjam-ri')]
    public function onProductSelected(?array $payload): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form dalam mode read-only.');
            return;
        }

        if (!$payload) {
            $this->formEntry['productId']    = '';
            $this->formEntry['productName']  = '';
            $this->formEntry['productPrice'] = '';
            return;
        }

        $this->formEntry['productId']    = $payload['product_id'];
        $this->formEntry['productName']  = $payload['product_name'];
        $this->formEntry['productPrice'] = $payload['sales_price'] ?? 0;

        $this->dispatch('focus-input-obat-qty');
    }

    protected function rules(): array
    {
        return [
            'formEntry.productId'    => 'bail|required|exists:immst_products,product_id',
            'formEntry.productPrice' => 'bail|required|numeric|min:0',
            'formEntry.productQty'   => 'bail|required|numeric|min:1',
        ];
    }

    protected function messages(): array
    {
        return [
            'formEntry.productId.required'    => ':attribute wajib dipilih.',
            'formEntry.productId.exists'      => ':attribute tidak valid.',
            'formEntry.productPrice.required' => ':attribute wajib diisi.',
            'formEntry.productPrice.numeric'  => ':attribute harus berupa angka.',
            'formEntry.productPrice.min' => ':attribute minimal :min.',
            'formEntry.productQty.required'   => ':attribute wajib diisi.',
            'formEntry.productQty.min'        => ':attribute minimal 1.',
            'formEntry.productQty.numeric' => ':attribute harus berupa angka.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formEntry.productPrice' => 'Harga',
            'formEntry.productQty' => 'Jumlah',
            'formEntry.productId' => 'Produk',
        ];
    }

    /* ===============================
     | INSERT
     =============================== */
    public function insertObatPinjam(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, transaksi terkunci.');
            return;
        }

        $this->validate();

        try {
            DB::transaction(function () {
                $this->lockRIRow($this->riHdrNo);

                $last = DB::table('rstxn_riobats')
                    ->select(DB::raw("nvl(max(riobat_no)+1,1) as riobat_no_max"))
                    ->first();

                DB::table('rstxn_riobats')->insert([
                    'riobat_no'    => $last->riobat_no_max,
                    'rihdr_no'     => $this->riHdrNo,
                    'product_id'   => $this->formEntry['productId'],
                    'riobat_date'  => DB::raw("TO_DATE('" . $this->formEntry['riobatDate'] . "','dd/mm/yyyy hh24:mi:ss')"),
                    'riobat_price' => $this->formEntry['productPrice'],
                    'riobat_qty'   => $this->formEntry['productQty'],
                ]);
                $this->appendAdminLogRI($this->riHdrNo, 'Tambah Obat Pinjam: ' . $this->formEntry['productName']);
            });

            $this->resetFormEntry();
            $this->findData($this->riHdrNo);
            $this->dispatch('administrasi-ri.updated');
            $this->dispatch('focus-lov-obat-pinjam-ri');
            $this->dispatch('toast', type: 'success', message: 'Obat pinjam berhasil ditambahkan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    /* ===============================
     | REMOVE
     =============================== */
    public function removeObatPinjam(int $riobatNo): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, transaksi terkunci.');
            return;
        }

        try {
            DB::transaction(function () use ($riobatNo) {
                $this->lockRIRow($this->riHdrNo);
                DB::table('rstxn_riobats')->where('riobat_no', $riobatNo)->where('rihdr_no', $this->riHdrNo)->delete();
                $this->appendAdminLogRI($this->riHdrNo, 'Hapus Obat Pinjam #' . $riobatNo);
            });

            $this->findData($this->riHdrNo);
            $this->dispatch('administrasi-ri.updated');
            $this->dispatch('toast', type: 'success', message: 'Obat pinjam berhasil dihapus.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    public function refreshRiobatDate(): void
    {
        $this->formEntry['riobatDate'] = $this->nowFormatted();
    }

    public function resetFormEntry(): void
    {
        $this->reset(['formEntry']);
        $this->formEntry['riobatDate'] = $this->nowFormatted();
        $this->formEntry['productQty'] = '1';
        $this->resetValidation();
        $this->incrementVersion('modal-obat-pinjam-ri');
    }
};
?>

<div class="space-y-4" wire:key="{{ $this->renderKey('modal-obat-pinjam-ri', [$riHdrNo ?? 'new']) }}">

    @if ($isFormLocked)
        <div class="flex items-center gap-2 px-4 py-2.5 text-sm font-medium text-amber-700 bg-amber-50 border border-amber-200 rounded-xl dark:bg-amber-900/20 dark:border-amber-600 dark:text-amber-300">
            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                    d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
            </svg>
            Pasien sudah pulang — transaksi terkunci.
        </div>
    @endif

    {{-- Kiri: form entri · Kanan: daftar data --}}
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2 items-start">
        @if (!$isFormLocked)
            <div class="p-4 border border-hairline rounded-2xl dark:border-gray-700 bg-surface-soft dark:bg-gray-800/40"
                x-data
                x-on:focus-input-obat-qty.window="$nextTick(() => $refs.inputObatQty?.focus())"
                x-on:focus-lov-obat-pinjam-ri.window="$nextTick(() => {
                const fokus = () => {
                    const el = $refs.lovObatPinjam?.querySelector('input');
                    if (!el || el === document.activeElement) return;
                    if (document.activeElement?.matches('input, select, textarea')) return;
                    el.focus();
                };
                fokus();
                setTimeout(fokus, 150);
            })">

                @if (empty($formEntry['productId']))
                    {{-- Enter saat kolom cari masih kosong = selesai di tab ini → lompat ke tab berikutnya. --}}
                <div x-ref="lovObatPinjam"
                    x-on:keydown.enter="if (!$event.target.value?.trim()) $dispatch('administrasi-ri-goto-tab', { tab: 'RiAngsuranAwal', focus: 'focus-angsuran-awal-ri' })">
                        <livewire:lov.product.lov-product target="product-obat-pinjam-ri" label="Produk / Obat"
                            placeholder="Ketik kode/nama produk..."
                            wire:key="lov-product-{{ $riHdrNo }}-{{ $renderVersions['modal-obat-pinjam-ri'] ?? 0 }}" />
                    </div>
                @else
                    <div class="grid grid-cols-12 gap-3 items-start">
                        {{-- Tanggal --}}
                        <div class="col-span-5">
                            <x-input-label value="Tanggal" class="mb-1" />
                            <div class="flex gap-1">
                                <x-text-input wire:model="formEntry.riobatDate" placeholder="dd/mm/yyyy hh:mm:ss"
                                    class="flex-1 text-sm font-mono min-w-0" />
                                <button type="button" wire:click="refreshRiobatDate" title="Waktu sekarang"
                                    class="shrink-0 px-2 text-muted-soft hover:text-blue-500 dark:hover:text-blue-400 transition">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                                    </svg>
                                </button>
                            </div>
                        </div>
                        {{-- Kode --}}
                        <div class="col-span-2">
                            <x-input-label value="Kode" class="mb-1" />
                            <x-text-input wire:model="formEntry.productId" disabled class="w-full text-sm" />
                        </div>
                        {{-- Produk --}}
                        <div class="col-span-5">
                            <x-input-label value="Produk" class="mb-1" />
                            <x-text-input wire:model="formEntry.productName" disabled class="w-full text-sm" />
                        </div>
                        {{-- Harga --}}
                        <div class="col-span-3">
                            <x-input-label value="Harga" class="mb-1" />
                            <x-text-input-number wire:model="formEntry.productPrice" :error="$errors->has('formEntry.productPrice')"
                                x-on:keydown.enter.prevent="$nextTick(() => $refs.inputObatQty?.focus())" />
                            @error('formEntry.productPrice') <x-input-error :messages="$message" class="mt-1" /> @enderror
                        </div>
                        {{-- Qty --}}
                        <div class="col-span-3">
                            <x-input-label value="Qty" class="mb-1" />
                            <x-text-input-number wire:model="formEntry.productQty" :error="$errors->has('formEntry.productQty')"
                                placeholder="Qty"
                                x-ref="inputObatQty"
                                x-on:keydown.enter.prevent="$el.blur(); $wire.insertObatPinjam()" />
                            @error('formEntry.productQty') <x-input-error :messages="$message" class="mt-1" /> @enderror
                        </div>
                        {{-- Buttons --}}
                        <div class="col-span-2 flex gap-2 items-center pt-6">
                            <x-icon-button color="gray" type="button" wire:click.prevent="resetFormEntry"
                                title="Batal — kosongkan form entri">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </x-icon-button>
                        </div>
                        {{-- Petunjuk cara simpan — tombol Simpan/Tambah ditiadakan --}}
                        <p class="col-span-full text-xs text-muted dark:text-gray-400">
                            Tekan <span class="px-1.5 py-0.5 font-semibold rounded border border-hairline bg-canvas text-body dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200">Enter</span>
                            di kolom terakhir untuk menyimpan.
                        </p>
                    </div>
                @endif
            </div>
        @endif

        <div class="overflow-hidden bg-canvas border border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
            <div class="flex items-center justify-between px-4 py-3 border-b border-hairline dark:border-gray-700">
                <h3 class="text-sm font-semibold text-body dark:text-gray-300">Daftar Obat Pinjam</h3>
                <x-badge variant="gray">{{ count($daftarObatPinjam ?? []) }} item</x-badge>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left">
                    <thead class="text-sm font-semibold tracking-wide text-left text-gray-600 uppercase dark:text-gray-300 bg-surface-soft dark:bg-gray-800/50">
                        <tr>
                            <th class="px-4 py-3">Tanggal</th>
                            <th class="px-4 py-3">Produk</th>
                            <th class="px-4 py-3 text-right">Qty</th>
                            <th class="px-4 py-3 text-right">Harga</th>
                            <th class="px-4 py-3 text-right">Subtotal</th>
                            @if (!$isFormLocked) <th class="w-20 px-4 py-3 text-center">Hapus</th> @endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-hairline-soft dark:divide-gray-800">
                        @forelse ($daftarObatPinjam ?? [] as $item)
                            <tr wire:key="obat-pinjam-ri-{{ $item['riobat_no'] ?? $loop->index }}" class="transition hover:bg-surface-soft dark:hover:bg-gray-800/40">
                                <td class="px-4 py-1.5 font-mono text-sm text-muted whitespace-nowrap">{{ $item['riobat_date'] ?? '-' }}</td>
                                <td class="px-4 py-1.5 text-ink dark:text-gray-200 whitespace-nowrap">{{ $item['product_name'] ?? $item['product_id'] }}</td>
                                <td class="px-4 py-1.5 text-right text-body dark:text-gray-300">{{ $item['riobat_qty'] ?? 0 }}</td>
                                <td class="px-4 py-1.5 text-right text-body dark:text-gray-300 whitespace-nowrap">Rp {{ number_format($item['riobat_price'] ?? 0) }}</td>
                                <td class="px-4 py-1.5 font-semibold text-right text-ink dark:text-gray-200 whitespace-nowrap">
                                    Rp {{ number_format(($item['riobat_qty'] ?? 0) * ($item['riobat_price'] ?? 0)) }}
                                </td>
                                @if (!$isFormLocked)
                                    <td class="px-4 py-1.5 text-center">
                                        <x-hapus-button action="removeObatPinjam({{ $item['riobat_no'] }})" title="Hapus Obat Pinjam" message="Obat pinjam ini akan dihapus. Lanjutkan?" />
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ $isFormLocked ? 5 : 6 }}"
                                    class="px-4 py-10 text-sm text-center text-muted-soft dark:text-gray-600">
                                    Belum ada obat pinjam
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                    @if (!empty($daftarObatPinjam))
                        <tfoot class="border-t border-hairline bg-surface-soft dark:bg-gray-800/50 dark:border-gray-700">
                            <tr>
                                <td colspan="4" class="px-4 py-3 text-sm font-semibold text-muted dark:text-gray-400">Total</td>
                                <td class="px-4 py-3 text-sm font-bold text-right text-ink dark:text-white">
                                    Rp {{ number_format(collect($daftarObatPinjam)->sum(fn($i) => ($i['riobat_qty'] ?? 0) * ($i['riobat_price'] ?? 0))) }}
                                </td>
                                @if (!$isFormLocked) <td></td> @endif
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
        </div>
    </div>

</div>
