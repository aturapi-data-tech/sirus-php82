<?php
// resources/views/pages/transaksi/ugd/eresep-ugd/eresep-ugd-non-racikan.blade.php

use Livewire\Attributes\Authorize;
use Livewire\Component;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;

new class extends Component {
    use EmrUGDTrait, WithRenderVersioningTrait;

    public bool $isFormLocked = false;
    public ?int $rjNo = null;
    /**
     * IRISAN dokumen: hanya cabang `eresep` — sekaligus model form
     * (`wire:model="eresep.<i>.qty"`, diakses Alpine lewat `$wire.eresep[<i>]`).
     */
    public array $eresep = [];

    /** Penanda kunjungan sudah dimuat. */
    public bool $dokumenTermuat = false;
    public array $formEresep = [];
    public array $signaCatatanOptions = [];

    public array $renderVersions = [];
    protected array $renderAreas = ['eresep-non-racikan-ugd'];

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(): void
    {
        $this->registerAreas(['eresep-non-racikan-ugd']);
        $this->loadSignaCatatanOptions();
        $this->loadData($this->rjNo);
    }

    protected function loadSignaCatatanOptions(): void
    {
        $this->signaCatatanOptions = DB::table('rsmst_signa_catatans')
            ->where('active_status', '1')
            ->orderBy('catatan')
            ->pluck('catatan')
            ->toArray();
    }

    /* ===============================
     | OPEN
     =============================== */
    #[On('open-eresep-non-racikan-ugd')]
    public function openEresep(int $rjNo): void
    {
        if (empty($rjNo)) {
            return;
        }

        $this->rjNo = $rjNo;
        $this->resetForm();
        $this->resetValidation();
        $this->loadData($rjNo);
        $this->incrementVersion('eresep-non-racikan-ugd');
    }

    /* ===============================
     | LOAD DATA
     =============================== */
    protected function loadData($rjNo): void
    {
        if ($this->checkUGDStatus($rjNo)) {
            $this->isFormLocked = true;
        }

        $data = $this->findDataUGD($rjNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data kunjungan tidak ditemukan.');
            return;
        }

        $this->eresep = $data['eresep'] ?? [];
        $this->dokumenTermuat = true;
    }

    /* ===============================
     | SYNC ERESEP JSON — private helper
     | Dipanggil dari dalam transaksi yang sudah ada lockUGDRow()-nya.
     =============================== */
    private function syncEresepJson(): void
    {
        $data = $this->findDataUGD($this->rjNo);

        if (empty($data)) {
            throw new \RuntimeException('Data UGD tidak ditemukan, simpan dibatalkan.');
        }

        $data['eresep'] = $this->eresep;

        $this->updateJsonUGD($this->rjNo, $data);
    }

    /* ===============================
     | SAVE (explicit / event)
     =============================== */
    public function save(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form dalam mode read-only.');
            return;
        }

        try {
            DB::transaction(function () {
                $this->lockUGDRow($this->rjNo);
                $this->syncEresepJson();
            });

            $this->incrementVersion('eresep-non-racikan-ugd');
            // Silent: simpan eresep konfirmasinya via saveAllEreseptoTerapi (tutup modal), samakan RJ.
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    /* ===============================
     | LOV SELECTED
     =============================== */
    #[On('lov.selected.eresepUgdObatNonRacikan')]
    public function eresepUgdObatNonRacikan(string $target, array $payload): void
    {
        $this->addProduct($payload['product_id'], $payload['product_name'], (float) ($payload['sales_price'] ?? 0));
    }

    #[Authorize('ugd.emr.tulisEresep')]

    public function addProduct(string $productId, string $productName, float $salesPrice): void
    {
        $this->formEresep = [
            'productId' => $productId,
            'productName' => $productName,
            'jenisKeterangan' => 'NonRacikan',
            'signaX' => '',
            'signaHari' => '',
            'qty' => '',
            'productPrice' => $salesPrice,
            'catatanKhusus' => '',
        ];
        $this->incrementVersion('eresep-non-racikan-ugd');
    }

    protected function rules(): array
    {
        return [
            'formEresep.productId' => 'required',
            'formEresep.productName' => 'required',
            'formEresep.signaX' => 'required',
            'formEresep.signaHari' => 'required',
            'formEresep.qty' => 'required|integer|min:1|max:999',
            'formEresep.productPrice' => 'required|numeric',
            'formEresep.catatanKhusus' => 'nullable|string|max:100',
        ];
    }

    protected function messages(): array
    {
        return [
            'formEresep.catatanKhusus.max' => ':attribute maksimal 100 karakter.',
            'formEresep.signaX.required' => ':attribute wajib diisi.',
            'formEresep.signaHari.required' => ':attribute wajib diisi.',
            'formEresep.qty.required' => ':attribute wajib diisi.',
            'formEresep.qty.integer' => ':attribute harus angka bulat.',
            'formEresep.qty.min' => ':attribute minimal :min.',
            'formEresep.qty.max' => ':attribute maksimal :max.',
            'formEresep.productId.required' => ':attribute wajib diisi.',
            'formEresep.productName.required' => ':attribute wajib diisi.',
            'formEresep.productPrice.required' => ':attribute wajib diisi.',
            'formEresep.productPrice.numeric' => ':attribute harus berupa angka.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formEresep.productId' => 'Obat',
            'formEresep.productName' => 'Nama obat',
            'formEresep.qty' => 'Jumlah',
            'formEresep.productPrice' => 'Harga',
            'formEresep.catatanKhusus' => 'Catatan Khusus',
            'formEresep.signaX' => 'Signa',
            'formEresep.signaHari' => 'Hari',
        ];
    }

    /* ===============================
     | INSERT PRODUCT
     =============================== */
    #[Authorize('ugd.emr.tulisEresep')]
    public function insertProduct(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form terkunci.');
            return;
        }

        $this->validate();

        try {
            DB::transaction(function () {
                // 1. Lock row dulu
                $this->lockUGDRow($this->rjNo);

                // 2. Insert ke tabel obat
                $lastDtl = DB::table('rstxn_ugdobats')->select(DB::raw('nvl(max(rjobat_dtl)+1,1) as rjobat_dtl_max'))->first()->rjobat_dtl_max;
                $takar = DB::table('immst_products')->where('product_id', $this->formEresep['productId'])->value('takar') ?? 'Tablet';

                DB::table('rstxn_ugdobats')->insert([
                    'rjobat_dtl' => $lastDtl,
                    'rj_no' => $this->rjNo,
                    'product_id' => $this->formEresep['productId'],
                    'qty' => $this->formEresep['qty'],
                    'price' => $this->formEresep['productPrice'],
                    'ugd_carapakai' => $this->formEresep['signaX'],
                    'ugd_kapsul' => $this->formEresep['signaHari'],
                    'ugd_takar' => $takar,
                    'catatan_khusus' => $this->formEresep['catatanKhusus'],
                    'ugd_ket' => $this->formEresep['catatanKhusus'],
                    'exp_date' => now()->addDays(30),
                    'etiket_status' => 1,
                ]);

                // 3. Append ke array lokal
                $this->eresep[] = [
                    'productId' => $this->formEresep['productId'],
                    'productName' => $this->formEresep['productName'],
                    'jenisKeterangan' => 'NonRacikan',
                    'signaX' => $this->formEresep['signaX'],
                    'signaHari' => $this->formEresep['signaHari'],
                    'qty' => $this->formEresep['qty'],
                    'productPrice' => $this->formEresep['productPrice'],
                    'catatanKhusus' => $this->formEresep['catatanKhusus'],
                    'rjObatDtl' => $lastDtl,
                    'rjNo' => $this->rjNo,
                ];

                // 4. Sync JSON — row sudah di-lock
                $this->syncEresepJson();
            });

            // 5. Notify + reset — di luar transaksi
            $this->afterSave('Obat berhasil ditambahkan.');
            $this->reset('formEresep');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    /* ===============================
     | UPDATE PRODUCT
     =============================== */
    public function updateProduct(int $rjobatDtl, mixed $qty, string $signaX, string $signaHari, ?string $catatanKhusus): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form terkunci.');
            return;
        }

        $validator = validator(compact('qty', 'signaX', 'signaHari', 'catatanKhusus'), [
            'qty' => 'required|integer|min:1|max:999',
            'signaX' => 'required',
            'signaHari' => 'required',
            'catatanKhusus' => 'nullable|string|max:100',
        ], [
            'catatanKhusus.max' => ':attribute maksimal 100 karakter.',
            'qty.required' => ':attribute wajib diisi.',
            'qty.integer' => ':attribute harus angka bulat.',
            'qty.min' => ':attribute minimal :min.',
            'qty.max' => ':attribute maksimal :max.',
            'signaX.required' => ':attribute wajib diisi.',
            'signaHari.required' => ':attribute wajib diisi.',
        ], [
            'qty' => 'Qty',
            'signaX' => 'Signa x',
            'signaHari' => 'Signa hari',
            'catatanKhusus' => 'Catatan Khusus',
        ]);

        if ($validator->fails()) {
            $this->dispatch('toast', type: 'error', message: $validator->errors()->first());
            return;
        }

        try {
            DB::transaction(function () use ($rjobatDtl, $qty, $signaX, $signaHari, $catatanKhusus) {
                // 1. Lock row dulu
                $this->lockUGDRow($this->rjNo);

                // 2. Update tabel obat
                DB::table('rstxn_ugdobats')
                    ->where('rjobat_dtl', $rjobatDtl)
                    ->where('rj_no', $this->rjNo)
                    ->update([
                        'qty' => $qty,
                        'ugd_carapakai' => $signaX,
                        'ugd_kapsul' => $signaHari,
                        'catatan_khusus' => $catatanKhusus,
                        'ugd_ket' => $catatanKhusus,
                    ]);

                // 3. Update array lokal
                foreach ($this->eresep as &$item) {
                    if (($item['rjObatDtl'] ?? null) == $rjobatDtl) {
                        $item['qty'] = $qty;
                        $item['signaX'] = $signaX;
                        $item['signaHari'] = $signaHari;
                        $item['catatanKhusus'] = $catatanKhusus;
                        break;
                    }
                }
                unset($item);

                // 4. Sync JSON — row sudah di-lock
                $this->syncEresepJson();
            });

            $this->afterSave('Obat diperbarui.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal memperbarui: ' . $e->getMessage());
        }
    }

    /* ===============================
     | REMOVE PRODUCT
     =============================== */
    #[Authorize('ugd.emr.tulisEresep')]
    public function removeProduct(int $rjObatDtl): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form terkunci.');
            return;
        }

        try {
            DB::transaction(function () use ($rjObatDtl) {
                // 1. Lock row dulu
                $this->lockUGDRow($this->rjNo);

                // 2. Cek keberadaan
                $exists = collect($this->eresep ?? [])->contains('rjObatDtl', $rjObatDtl);
                if (!$exists) {
                    throw new \RuntimeException("Obat dengan ID {$rjObatDtl} tidak ditemukan.");
                }

                // 3. Hapus dari tabel
                DB::table('rstxn_ugdobats')->where('rjobat_dtl', $rjObatDtl)->where('rj_no', $this->rjNo)->delete();

                // 4. Hapus dari array lokal
                $this->eresep = collect($this->eresep ?? [])
                    ->where('rjObatDtl', '!=', $rjObatDtl)
                    ->values()
                    ->toArray();

                // 5. Sync JSON — row sudah di-lock
                $this->syncEresepJson();
            });

            $this->afterSave('Obat berhasil dihapus.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghapus: ' . $e->getMessage());
        }
    }

    /* ===============================
     | HELPERS
     =============================== */
    public function resetFormEresep(): void
    {
        $this->reset('formEresep');
        $this->incrementVersion('eresep-non-racikan-ugd');
    }

    private function afterSave(string $message): void
    {
        $this->incrementVersion('eresep-non-racikan-ugd');
        $this->dispatch('toast', type: 'success', message: $message);
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->eresep = [];
        $this->dokumenTermuat = false;
        $this->formEresep = [];
    }
};
?>

<div>
    <div class="p-2 rounded-lg bg-surface-soft">
        <div class="px-4">
            <div wire:key="{{ $this->renderKey('eresep-non-racikan-ugd', [$rjNo ?? 'new']) }}">

                @can('ugd.emr.tulisEresep')
                    <div x-data>
                        @if (!$formEresep)
                            <div class="mt-2">
                                <livewire:lov.product.lov-product target="eresepUgdObatNonRacikan" label="Nama Obat"
                                    :initialProductId="$formEresep['productId'] ?? null" :readonly="$isFormLocked" />
                            </div>
                        @endif

                        @if ($formEresep)
                            <div class="flex items-end w-full gap-1 mt-2">
                                <div class="flex-[3]">
                                    <x-input-label value="Nama Obat" :required="true" />
                                    <x-text-input class="w-full mt-1" :disabled="true"
                                        wire:model="formEresep.productName" />
                                </div>
                                <div class="flex-[1]">
                                    <x-input-label value="Jml" :required="true" />
                                    <x-text-input placeholder="Jml" class="w-full mt-1" :disabled="$isFormLocked"
                                        wire:model.live="formEresep.qty" x-ref="qty" x-init="$nextTick(() => $el.focus())"
                                        x-on:keydown.enter.prevent="$refs.signaX.focus()" />
                                </div>
                                <div class="flex-[1]">
                                    <x-input-label value="Signa" />
                                    <x-text-input placeholder="Signa1" class="w-full mt-1" :disabled="$isFormLocked"
                                        wire:model="formEresep.signaX" x-ref="signaX"
                                        x-on:keydown.enter.prevent="$refs.signaHari.focus()" />
                                </div>
                                <div class="pb-2 shrink-0"><span class="text-sm">dd</span></div>
                                <div class="flex-[1]">
                                    <x-input-label value="*" />
                                    <x-text-input placeholder="Signa2" class="w-full mt-1" :disabled="$isFormLocked"
                                        wire:model="formEresep.signaHari" x-ref="signaHari"
                                        x-on:keydown.enter.prevent="document.getElementById('formEresep.catatanKhusus')?.focus()" />
                                </div>
                                <div class="flex-[3]">
                                    <x-input-label value="Catatan Khusus" />
                                    <div class="mt-1">
                                        <x-catatan-signa-combobox
                                            wireModel="formEresep.catatanKhusus"
                                            :options="$signaCatatanOptions"
                                            :disabled="$isFormLocked"
                                            inputId="formEresep.catatanKhusus"
                                            placeholder="Catatan Khusus"
                                            :maxlength="100"
                                            enterAction="$wire.insertProduct()" />
                                    </div>
                                </div>
                                <div class="ml-auto shrink-0">
                                    <x-input-label value="" />
                                    <x-outline-button type="button"
                                        wire:click.prevent="resetFormEresep"
                                        wire:loading.attr="disabled"
                                        :disabled="$isFormLocked"
                                        class="mt-1 !text-red-600 !bg-red-50 !border-red-200 hover:!bg-red-100 hover:!text-red-700 hover:!border-red-300 dark:!text-red-400 dark:!bg-red-900/20 dark:!border-red-800/30 dark:hover:!bg-red-900/30 dark:hover:!text-red-300"
                                        title="Hapus draft">
                                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                        </svg>
                                    </x-outline-button>
                                </div>
                            </div>
                            <div class="flex w-full gap-1 text-xs">
                                <div class="flex-[3]"><x-input-error :messages="$errors->get('formEresep.productName')" /></div>
                                <div class="flex-[1]"><x-input-error :messages="$errors->get('formEresep.qty')" /></div>
                                <div class="flex-[1]"><x-input-error :messages="$errors->get('formEresep.signaX')" /></div>
                                <div class="shrink-0"></div>
                                <div class="flex-[1]"><x-input-error :messages="$errors->get('formEresep.signaHari')" /></div>
                                <div class="flex-[3]"><x-input-error :messages="$errors->get('formEresep.catatanKhusus')" /></div>
                                <div class="ml-auto shrink-0"></div>
                            </div>
                        @endif
                    </div>
                @endcan

                <div class="flex flex-col my-2">
                    <div class="overflow-x-auto rounded-lg">
                        <div class="inline-block min-w-full align-middle">
                            <div class="overflow-hidden shadow sm:rounded-lg">
                                <table class="w-full text-sm text-left text-body table-auto dark:text-gray-300">
                                    <thead class="text-xs font-bold text-ink uppercase border-b border-gray-300 bg-gray-200 dark:bg-gray-700 dark:text-gray-100 dark:border-gray-600">
                                        <tr>
                                            <th class="hidden">NonRacikan</th>
                                            <th class="px-4 py-3 text-center">Obat</th>
                                            <th class="w-20 px-4 py-3 text-center">Jumlah</th>
                                            <th class="px-4 py-3 text-center">Signa</th>
                                            <th class="w-8 px-4 py-3 text-center">Action</th>
                                        </tr>
                                    </thead>
                                    <tbody class="bg-canvas dark:bg-gray-900">
                                        @foreach ($eresep ?? [] as $key => $eresep)
                                            <tr wire:key="eresep-ugd-non-racikan-{{ $key }}"
                                                class="border-b border-hairline dark:border-gray-700 hover:bg-surface-soft dark:hover:bg-gray-800/40 group" x-data>
                                                <td class="hidden">
                                                    {{ $eresep['jenisKeterangan'] }}</td>
                                                <td class="px-4 py-3 font-semibold text-ink dark:text-gray-100">{{ $eresep['productName'] }}</td>
                                                <td class="w-20 px-4 py-3">
                                                    <x-text-input placeholder="Jml" :disabled="$isFormLocked"
                                                        id="eresep-ugd-qty-{{ $key }}"
                                                        wire:model="eresep.{{ $key }}.qty"
                                                        x-ref="qty{{ $key }}"
                                                        x-on:keydown.enter.prevent="$refs.signaX{{ $key }}.focus()" />
                                                </td>
                                                <td class="px-4 py-3">
                                                    <div class="flex items-center gap-1">
                                                        <div class="w-16 shrink-0">
                                                            <x-text-input placeholder="Signa1" :disabled="$isFormLocked"
                                                                wire:model="eresep.{{ $key }}.signaX"
                                                                x-ref="signaX{{ $key }}"
                                                                x-on:keydown.enter.prevent="$refs.signaHari{{ $key }}.focus()" />
                                                        </div>
                                                        <span class="text-sm text-muted shrink-0">dd</span>
                                                        <div class="w-16 shrink-0">
                                                            <x-text-input placeholder="Signa2" :disabled="$isFormLocked"
                                                                wire:model="eresep.{{ $key }}.signaHari"
                                                                x-ref="signaHari{{ $key }}"
                                                                x-on:keydown.enter.prevent="document.getElementById('eresep-ugd-catatan-{{ $key }}')?.focus()" />
                                                        </div>
                                                        <div class="flex-1">
                                                            <x-catatan-signa-combobox
                                                                wireModel="eresep.{{ $key }}.catatanKhusus"
                                                                :options="$signaCatatanOptions"
                                                                :disabled="$isFormLocked"
                                                                inputId="eresep-ugd-catatan-{{ $key }}"
                                                                placeholder="Catatan Khusus"
                                                                :maxlength="100"
                                                                enterAction="$wire.updateProduct(
                                                                    '{{ $eresep['rjObatDtl'] }}',
                                                                    $wire.eresep[{{ $key }}].qty,
                                                                    $wire.eresep[{{ $key }}].signaX,
                                                                    $wire.eresep[{{ $key }}].signaHari,
                                                                    $wire.eresep[{{ $key }}].catatanKhusus
                                                                );
                                                                $nextTick(() => document.getElementById('eresep-ugd-qty-{{ $key }}')?.focus())" />
                                                        </div>
                                                    </div>
                                                </td>
                                                <td class="px-4 py-3 text-center">
                                                    @can('ugd.emr.tulisEresep')
                                                        <x-hapus-button wire:click.prevent="removeProduct('{{ $eresep['rjObatDtl'] }}')" :disabled="$isFormLocked" confirm="Hapus obat ini?" title="Hapus obat" />
                                                    @endcan
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
