<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;

new class extends Component {
    use EmrRJTrait, WithRenderVersioningTrait;

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-jasa-medis-rj'];

    public bool $isFormLocked = false;
    public ?int $rjNo = null;

    /** Daftar jasa medis dari line table (gabungan sirus-php82 + Oradev 6i). */
    public array $rjJasaMedis = [];

    /** Tanggal RJ — dipakai untuk hitung exp_date paket obat. */
    public string $rjDateStr = '';

    /** Status klaim ('BPJS' atau lainnya) — dipakai untuk pricing pas LOV select. */
    public string $klaimStatus = 'UMUM';

    public array $formEntryJasaMedis = [
        'jasaMedisId' => '',
        'jasaMedisDesc' => '',
        'jasaMedisPrice' => '',
    ];

    /* ===============================
     | LISTENER — sync lock saat parent broadcast (post/batal transaksi)
     =============================== */
    #[On('rj.administrasi-selesai')]
    public function onAdministrasiSelesai(int $rjNo): void
    {
        if ((int) ($this->rjNo ?? 0) === $rjNo) {
            $this->isFormLocked = $this->checkRJStatus($this->rjNo);
        }
    }

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(): void
    {
        $this->registerAreas($this->renderAreas);

        if ($this->rjNo) {
            $this->loadRJMeta($this->rjNo);
            $this->findData($this->rjNo);
            $this->isFormLocked = $this->checkRJStatus($this->rjNo);
        }
    }

    /**
     * Ambil status klaim (BPJS/UMUM) untuk pricing tarif saat LOV select,
     * dan tanggal RJ untuk exp_date paket obat. Pakai findDataRJ() di trait
     * yang sudah populate kedua field dari rsview_rjkasir.
     */
    private function loadRJMeta(int $rjNo): void
    {
        $data = $this->findDataRJ($rjNo);
        $this->klaimStatus = $data['klaimStatus'] ?? 'UMUM';
        $this->rjDateStr = $data['rjDate'] ?? '';
    }

    /* ===============================
     | FIND DATA — langsung dari line table
     =============================== */
    private function findData(int $rjNo): void
    {
        $this->rjJasaMedis = DB::table('rstxn_rjactparams as rja')
            ->leftJoin('rsmst_actparamedics as rsm', 'rsm.pact_id', '=', 'rja.pact_id')
            ->where('rja.rj_no', $rjNo)
            ->select('rja.pact_dtl', 'rja.pact_id', 'rja.pact_price', 'rsm.pact_desc')
            ->orderBy('rja.pact_dtl')
            ->get()
            ->map(fn($r) => [
                'JasaMedisId' => $r->pact_id,
                'JasaMedisDesc' => $r->pact_desc ?? '-',
                'JasaMedisPrice' => (int) $r->pact_price,
                'rjpactDtl' => (int) $r->pact_dtl,
            ])
            ->toArray();
    }

    /* ===============================
     | REFRESH — event dari parent
     =============================== */
    #[On('administrasi-jasa-medis-rj.updated')]
    public function onAdministrasiUpdated(): void
    {
        if ($this->rjNo) {
            $this->findData($this->rjNo);
        }
    }

    /* ===============================
     | LOV SELECTED — JASA MEDIS
     =============================== */
    #[On('lov.selected.jasa-medis')]
    public function onJasaMedisSelected(?array $payload): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form dalam mode read-only, tidak dapat memilih jasa medis.');
            return;
        }

        if (!$payload) {
            $this->formEntryJasaMedis['jasaMedisId'] = '';
            $this->formEntryJasaMedis['jasaMedisDesc'] = '';
            $this->formEntryJasaMedis['jasaMedisPrice'] = '';
            return;
        }

        $this->formEntryJasaMedis['jasaMedisId'] = $payload['pact_id'];
        $this->formEntryJasaMedis['jasaMedisDesc'] = $payload['pact_desc'];
        $this->formEntryJasaMedis['jasaMedisPrice'] = $this->klaimStatus === 'BPJS' ? $payload['pact_price_bpjs'] ?? $payload['pact_price'] : $payload['pact_price'];

        $this->dispatch('focus-input-tarif-jm');
    }

    /* ===============================
     | VALIDASI
     =============================== */
    protected function rules(): array
    {
        return [
            'formEntryJasaMedis.jasaMedisId' => 'bail|required|exists:rsmst_actparamedics,pact_id',
            'formEntryJasaMedis.jasaMedisDesc' => 'bail|required',
            'formEntryJasaMedis.jasaMedisPrice' => 'bail|required|numeric|min:0',
        ];
    }

    protected function messages(): array
    {
        return [
            'formEntryJasaMedis.jasaMedisId.required' => ':attribute wajib diisi.',
            'formEntryJasaMedis.jasaMedisId.exists' => ':attribute tidak valid.',
            'formEntryJasaMedis.jasaMedisDesc.required' => ':attribute wajib diisi.',
            'formEntryJasaMedis.jasaMedisPrice.required' => ':attribute wajib diisi.',
            'formEntryJasaMedis.jasaMedisPrice.numeric' => ':attribute harus berupa angka.',
            'formEntryJasaMedis.jasaMedisPrice.min' => ':attribute tidak boleh negatif.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formEntryJasaMedis.jasaMedisId' => 'ID jasa medis',
            'formEntryJasaMedis.jasaMedisDesc' => 'Deskripsi jasa medis',
            'formEntryJasaMedis.jasaMedisPrice' => 'Harga jasa medis',
        ];
    }

    /* ===============================
     | INSERT JASA MEDIS
     =============================== */
    public function insertJasaMedis(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, transaksi terkunci.');
            return;
        }

        $this->validate();

        try {
            DB::transaction(function () {
                $this->lockRJRow($this->rjNo);

                $lastInserted = DB::table('rstxn_rjactparams')->select(DB::raw('nvl(max(pact_dtl)+1,1) as pact_dtl_max'))->first();

                DB::table('rstxn_rjactparams')->insert([
                    'pact_dtl' => $lastInserted->pact_dtl_max,
                    'rj_no' => $this->rjNo,
                    'pact_id' => $this->formEntryJasaMedis['jasaMedisId'],
                    'pact_price' => $this->formEntryJasaMedis['jasaMedisPrice'],
                ]);

                // Paket lain-lain + obat (insert ke line table only)
                $this->paketLainLainJasaMedis($this->formEntryJasaMedis['jasaMedisId'], $this->rjNo, $lastInserted->pact_dtl_max);
                $this->paketObatJasaMedis($this->formEntryJasaMedis['jasaMedisId'], $this->rjNo, $lastInserted->pact_dtl_max);

                $this->appendAdminLogRJ($this->rjNo, 'Tambah Jasa Medis: ' . $this->formEntryJasaMedis['jasaMedisDesc']);
            });

            // Refresh local list dari DB (gabung sirus + oradev)
            $this->findData($this->rjNo);

            $this->resetFormEntry();
            $this->dispatch('focus-lov-jasa-medis');
            $this->dispatch('administrasi-rj.updated');
            $this->dispatch('toast', type: 'success', message: 'Jasa Medis berhasil ditambahkan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    /* ===============================
     | REMOVE JASA MEDIS
     =============================== */
    public function removeJasaMedis(int $rjpactDtl): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, transaksi terkunci.');
            return;
        }

        // Lookup deskripsi item — untuk audit log
        $itemDesc = collect($this->rjJasaMedis)->firstWhere('rjpactDtl', $rjpactDtl)['JasaMedisDesc'] ?? '-';

        try {
            DB::transaction(function () use ($rjpactDtl, $itemDesc) {
                $this->lockRJRow($this->rjNo);

                $this->removepaketLainLainJasaMedis($rjpactDtl);
                $this->removepaketObatJasaMedis($rjpactDtl);

                DB::table('rstxn_rjactparams')->where('pact_dtl', $rjpactDtl)->where('rj_no', $this->rjNo)->delete();

                $this->appendAdminLogRJ($this->rjNo, 'Hapus Jasa Medis: ' . $itemDesc . ' #' . $rjpactDtl);
            });

            $this->findData($this->rjNo);

            $this->dispatch('administrasi-rj.updated');
            $this->dispatch('toast', type: 'success', message: 'Jasa Medis berhasil dihapus.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    /* ===============================
     | PAKET LAIN-LAIN — insert ke line table only
     =============================== */
    private function paketLainLainJasaMedis(string $pactId, int $rjNo, int $pactDtl): void
    {
        $items = DB::table('rsmst_actparothers')->select('other_id', 'acto_price')->where('pact_id', $pactId)->orderBy('pact_id')->get();

        foreach ($items as $item) {
            $this->insertLainLain($rjNo, $pactDtl, $item->other_id, $item->acto_price);
        }
    }

    private function insertLainLain(int $rjNo, int $pactDtl, string $otherId, $otherPrice): void
    {
        $validator = Validator::make(
            [
                'LainLainId' => $otherId,
                'LainLainPrice' => $otherPrice,
                'pactDtl' => $pactDtl,
                'rjNo' => $rjNo,
            ],
            [
                'LainLainId' => 'bail|required|exists:rsmst_others,other_id',
                'LainLainPrice' => 'bail|required|numeric',
                'pactDtl' => 'bail|required|numeric',
                'rjNo' => 'bail|required|numeric',
            ],
            [
                'LainLainId.required' => ':attribute wajib diisi.',
                'LainLainId.exists' => ':attribute tidak ditemukan.',
                'LainLainPrice.required' => ':attribute wajib diisi.',
                'LainLainPrice.numeric' => ':attribute harus berupa angka.',
                'pactDtl.required' => ':attribute wajib diisi.',
                'pactDtl.numeric' => ':attribute harus berupa angka.',
                'rjNo.required' => ':attribute wajib diisi.',
                'rjNo.numeric' => ':attribute harus berupa angka.',
            ],
            [
                'LainLainId' => 'Lain-lain paket',
                'LainLainPrice' => 'Tarif lain-lain paket',
                'pactDtl' => 'Nomor baris jasa medis',
                'rjNo' => 'Nomor kunjungan',
            ],
        );

        if ($validator->fails()) {
            throw new \RuntimeException('Validasi paket lain-lain gagal: ' . $validator->errors()->first());
        }

        $last = DB::table('rstxn_rjothers')->select(DB::raw('nvl(max(rjo_dtl)+1,1) as rjo_dtl_max'))->first();

        DB::table('rstxn_rjothers')->insert([
            'rjo_dtl' => $last->rjo_dtl_max,
            'pact_dtl' => $pactDtl,
            'rj_no' => $rjNo,
            'other_id' => $otherId,
            'other_price' => $otherPrice,
        ]);
    }

    private function removepaketLainLainJasaMedis(int $rjpactDtl): void
    {
        DB::table('rstxn_rjothers')->where('pact_dtl', $rjpactDtl)->where('rj_no', $this->rjNo)->delete();
    }

    /* ===============================
     | PAKET OBAT — insert ke line table only
     =============================== */
    private function paketObatJasaMedis(string $pactId, int $rjNo, int $pactDtl): void
    {
        $items = DB::table('rsmst_actparproducts')
            ->join('immst_products', 'immst_products.product_id', 'rsmst_actparproducts.product_id')
            ->select('immst_products.product_id', 'immst_products.sales_price', 'rsmst_actparproducts.actprod_qty')
            ->where('pact_id', $pactId)
            ->orderBy('pact_id')
            ->get();

        foreach ($items as $item) {
            $this->insertObat($rjNo, $pactDtl, $item->product_id, $item->sales_price, $item->actprod_qty);
        }
    }

    private function insertObat(int $rjNo, int $pactDtl, string $productId, $price, $qty): void
    {
        $validator = Validator::make(
            [
                'productId' => $productId,
                'qty' => $qty,
                'productPrice' => $price,
                'pactDtl' => $pactDtl,
                'rjNo' => $rjNo,
            ],
            [
                'productId' => 'bail|required|exists:immst_products,product_id',
                'qty' => 'bail|required|numeric|min:1',
                'productPrice' => 'bail|required|numeric',
                'pactDtl' => 'bail|required|numeric',
                'rjNo' => 'bail|required|numeric',
            ],
            [
                'productId.required' => ':attribute wajib diisi.',
                'productId.exists' => ':attribute tidak ditemukan.',
                'qty.required' => ':attribute wajib diisi.',
                'qty.numeric' => ':attribute harus berupa angka.',
                'qty.min' => ':attribute minimal :min.',
                'productPrice.required' => ':attribute wajib diisi.',
                'productPrice.numeric' => ':attribute harus berupa angka.',
                'pactDtl.required' => ':attribute wajib diisi.',
                'pactDtl.numeric' => ':attribute harus berupa angka.',
                'rjNo.required' => ':attribute wajib diisi.',
                'rjNo.numeric' => ':attribute harus berupa angka.',
            ],
            [
                'productId' => 'Obat',
                'qty' => 'Qty',
                'productPrice' => 'Harga',
                'pactDtl' => 'Nomor baris jasa medis',
                'rjNo' => 'Nomor kunjungan',
            ],
        );

        if ($validator->fails()) {
            throw new \RuntimeException('Validasi paket obat gagal: ' . $validator->errors()->first());
        }

        $last = DB::table('rstxn_rjobats')->select(DB::raw('nvl(max(rjobat_dtl)+1,1) as rjobat_dtl_max'))->first();

        DB::table('rstxn_rjobats')->insert([
            'rjobat_dtl' => $last->rjobat_dtl_max,
            'pact_dtl' => $pactDtl,
            'rj_no' => $rjNo,
            'product_id' => $productId,
            'qty' => $qty,
            'price' => $price,
            'rj_carapakai' => 1,
            'rj_kapsul' => 1,
            'rj_takar' => 'Tablet',
            'catatan_khusus' => '-',
            'exp_date' => DB::raw("to_date('" . $this->rjDateStr . "','dd/mm/yyyy hh24:mi:ss')+30"),
            'etiket_status' => 0,
        ]);
    }

    private function removepaketObatJasaMedis(int $rjpactDtl): void
    {
        DB::table('rstxn_rjobats')->where('pact_dtl', $rjpactDtl)->where('rj_no', $this->rjNo)->delete();
    }

    /* ===============================
     | RESET FORM ENTRY
     =============================== */
    public function resetFormEntry(): void
    {
        $this->reset(['formEntryJasaMedis']);
        $this->resetValidation();
        $this->incrementVersion('modal-jasa-medis-rj');
    }
};
?>

<div class="space-y-4" wire:key="{{ $this->renderKey('modal-jasa-medis-rj', [$rjNo ?? 'new']) }}">

    {{-- LOCKED BANNER --}}
    @if ($isFormLocked)
        <div
            class="flex items-center gap-2 px-4 py-2.5 text-sm font-medium text-amber-700 bg-amber-50 border border-amber-200 rounded-xl dark:bg-amber-900/20 dark:border-amber-600 dark:text-amber-300">
            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                    d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
            </svg>
            Pasien sudah pulang — transaksi terkunci, tidak dapat diubah.
        </div>
    @endif

    {{-- Kiri: form entri · Kanan: daftar data --}}
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2 items-start">
        {{-- FORM INPUT --}}
        <div class="p-4 border border-hairline rounded-2xl dark:border-gray-700 bg-surface-soft dark:bg-gray-800/40" x-data
            x-on:focus-lov-jasa-medis.window="$nextTick(() => {
                const fokus = () => {
                    const el = $refs.lovJasaMedis?.querySelector('input');
                    if (!el || el === document.activeElement) return;
                    if (document.activeElement?.matches('input, select, textarea')) return;
                    el.focus();
                };
                fokus();
                setTimeout(fokus, 150);
            })"
            x-on:focus-input-tarif-jm.window="$nextTick(() => $refs.inputTarif?.focus())">

            @if ($isFormLocked)
                <p class="text-sm italic text-muted-soft dark:text-gray-600">Form input dinonaktifkan.</p>
            @elseif (empty($formEntryJasaMedis['jasaMedisId']))
                {{-- Enter saat kolom cari masih kosong = selesai di tab ini → lompat ke Obat. --}}
                <div x-ref="lovJasaMedis"
                    x-on:keydown.enter="if (!$event.target.value?.trim()) $dispatch('administrasi-rj-goto-tab', { tab: 'Obat', focus: 'focus-lov-obat-rj' })">
                    <livewire:lov.jasa-medis.lov-jasa-medis target="jasa-medis" label="Jasa Medis"
                        placeholder="Ketik kode/nama jasa medis..."
                        wire:key="lov-jmed-{{ $rjNo }}-{{ $renderVersions['modal-jasa-medis-rj'] ?? 0 }}" />
                </div>
            @else
                <div class="flex flex-wrap items-start gap-3">
                    <div class="w-28">
                        <x-input-label value="Kode" class="mb-1" />
                        <x-text-input wire:model="formEntryJasaMedis.jasaMedisId" :error="$errors->has('formEntryJasaMedis.jasaMedisId')" placeholder="Kode" disabled
                            class="w-full text-sm" />
                        @error('formEntryJasaMedis.jasaMedisId')
                            <x-input-error :messages="$message" class="mt-1" />
                        @enderror
                    </div>
                    <div class="flex-1">
                        <x-input-label value="Jasa Medis" class="mb-1" />
                        <x-text-input wire:model="formEntryJasaMedis.jasaMedisDesc" :error="$errors->has('formEntryJasaMedis.jasaMedisDesc')" placeholder="Jasa Medis" disabled
                            class="w-full text-sm" />
                        @error('formEntryJasaMedis.jasaMedisDesc')
                            <x-input-error :messages="$message" class="mt-1" />
                        @enderror
                    </div>
                    <div class="w-40" x-data x-init="$nextTick(() => { $refs.inputTarif?.focus(); $refs.inputTarif?.select(); })">
                        <x-input-label value="Tarif" class="mb-1" />
                        <x-text-input-number wire:model="formEntryJasaMedis.jasaMedisPrice" :error="$errors->has('formEntryJasaMedis.jasaMedisPrice')" placeholder="Tarif"
                            class="text-sm" x-ref="inputTarif"
                            x-on:keydown.enter.prevent="$el.blur(); $wire.insertJasaMedis().then(() => { $refs.inputTarif?.focus(); $refs.inputTarif?.select(); })" />
                        @error('formEntryJasaMedis.jasaMedisPrice')
                            <x-input-error :messages="$message" class="mt-1" />
                        @enderror
                    </div>
                    <div class="flex items-center gap-2 pt-6">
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

        {{-- TABEL DATA --}}
        <div class="overflow-hidden bg-canvas border border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left">
                    <thead
                        class="text-sm font-semibold tracking-wide text-left text-gray-600 uppercase dark:text-gray-300 bg-surface-soft dark:bg-gray-800/50">
                        <tr>
                            <th class="px-4 py-3">Kode</th>
                            <th class="px-4 py-3">Jasa Medis</th>
                            <th class="px-4 py-3 text-right">Tarif</th>
                            @if (!$isFormLocked)
                                <th class="w-20 px-4 py-3 text-center">Hapus</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-hairline-soft dark:divide-gray-800">
                        @forelse ($rjJasaMedis as $item)
                            <tr class="transition group hover:bg-surface-soft dark:hover:bg-gray-800/40">
                                <td class="px-4 py-1.5 font-mono text-sm text-muted dark:text-gray-400 whitespace-nowrap">
                                    {{ $item['JasaMedisId'] }}
                                </td>
                                <td class="px-4 py-1.5 text-ink dark:text-gray-200 whitespace-nowrap">
                                    {{ $item['JasaMedisDesc'] }}
                                </td>
                                <td
                                    class="px-4 py-1.5 font-semibold text-right text-ink dark:text-gray-200 whitespace-nowrap">
                                    Rp {{ number_format($item['JasaMedisPrice']) }}
                                </td>
                                @if (!$isFormLocked)
                                    <td class="px-4 py-1.5 text-center">
                                        <x-hapus-button action="removeJasaMedis({{ $item['rjpactDtl'] }})" title="Hapus Jasa Medis" message="Jasa medis ini akan dihapus. Lanjutkan?" />
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ $isFormLocked ? 3 : 4 }}"
                                    class="px-4 py-10 text-sm text-center text-muted-soft dark:text-gray-600">
                                    <svg class="w-8 h-8 mx-auto mb-2 opacity-40" fill="none" stroke="currentColor"
                                        viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                                            d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2" />
                                    </svg>
                                    Belum ada jasa medis
                                </td>
                            </tr>
                        @endforelse
                    </tbody>

                    @if (!empty($rjJasaMedis))
                        <tfoot class="border-t border-hairline bg-surface-soft dark:bg-gray-800/50 dark:border-gray-700">
                            <tr>
                                <td colspan="2"
                                    class="px-4 py-3 text-sm font-semibold text-muted dark:text-gray-400">Total</td>
                                <td class="px-4 py-3 text-sm font-bold text-right text-ink dark:text-white">
                                    Rp {{ number_format(collect($rjJasaMedis)->sum('JasaMedisPrice')) }}
                                </td>
                                @if (!$isFormLocked)
                                    <td></td>
                                @endif
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
        </div>
    </div>

</div>
