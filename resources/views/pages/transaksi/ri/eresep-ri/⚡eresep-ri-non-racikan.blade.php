<?php

use Livewire\Attributes\Authorize;
use Livewire\Component;
use Livewire\Attributes\On;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

new class extends Component {
    use EmrRITrait, WithRenderVersioningTrait;

    public bool $isFormLocked = false;
    public ?int $riHdrNo = null;
    public int $resepIndex = 0;
    /**
     * IRISAN dokumen: hanya cabang `eresepHdr` (daftar lembar resep RI) — sekaligus model
     * form. Indeks lembar (`$resepIndex`) tetap seperti semula, jadi jalur wire:model hanya
     * kehilangan awalan dokumennya.
     */
    public array $eresepHdr = [];
    public array $formEresep = [];
    public array $signaCatatanOptions = [];

    public array $renderVersions = [];

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->eresepHdr = $data['eresepHdr'] ?? [];
    }
    protected array $renderAreas = ['eresep-non-racikan-ri'];

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(): void
    {
        $this->registerAreas(['eresep-non-racikan-ri']);
        $this->loadSignaCatatanOptions();
        $this->findData($this->riHdrNo);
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
     | FIND DATA
     =============================== */
    protected function findData(?int $riHdrNo): void
    {
        if (empty($riHdrNo)) return;

        if ($this->checkRIStatus($riHdrNo)) {
            $this->isFormLocked = true;
        }

        $data = $this->findDataRI($riHdrNo);

        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data rawat inap tidak ditemukan.');
            return;
        }

        $this->muatDariDokumen($data);
        $this->eresepHdr[$this->resepIndex]['eresep'] ??= [];
    }

    /* ===============================
     | SYNC JSON (dipanggil dalam transaksi yang sudah punya lockRIRow)
     =============================== */
    private function syncJson(): void
    {
        $data = $this->findDataRI($this->riHdrNo) ?? [];
        if (empty($data)) throw new \RuntimeException('Data RI tidak ditemukan, simpan dibatalkan.');

        // Patch hanya eresep di resepIndex ini
        $data['eresepHdr'][$this->resepIndex]['eresep'] =
            $this->eresepHdr[$this->resepIndex]['eresep'] ?? [];

        $this->updateJsonRI($this->riHdrNo, $data);
        $this->muatDariDokumen($data);
    }

    /* ===============================
     | LOV SELECTED
     =============================== */
    #[On('lov.selected.eresepRiObatNonRacikan')]
    public function onLovSelected(string $target, array $payload): void
    {
        $this->formEresep = [
            'productId'       => $payload['product_id'],
            'productName'     => $payload['product_name'],
            'jenisKeterangan' => 'NonRacikan',
            'signaX'          => '',
            'signaHari'       => '',
            'qty'             => '',
            'productPrice'    => (float) ($payload['sales_price'] ?? 0),
            'catatanKhusus'   => '',
        ];

        $this->incrementVersion('eresep-non-racikan-ri');
    }

    protected function rules(): array
    {
        return [
            'formEresep.productId'    => 'required',
            'formEresep.productName'  => 'required',
            'formEresep.signaX'       => 'required',
            'formEresep.signaHari'    => 'required',
            'formEresep.qty'          => 'required|integer|min:1|max:999',
            'formEresep.productPrice' => 'required|numeric',
            'formEresep.catatanKhusus' => 'nullable|string|max:100',
        ];
    }

    protected function messages(): array
    {
        return [
            'formEresep.productId.required'   => ':attribute belum dipilih.',
            'formEresep.catatanKhusus.max' => ':attribute maksimal 100 karakter.',
            'formEresep.signaX.required'      => ':attribute wajib diisi.',
            'formEresep.signaHari.required'   => ':attribute wajib diisi.',
            'formEresep.qty.required'         => ':attribute wajib diisi.',
            'formEresep.qty.integer' => ':attribute harus angka bulat.',
            'formEresep.qty.min' => ':attribute minimal :min.',
            'formEresep.qty.max' => ':attribute maksimal :max.',
            'formEresep.productPrice.required' => ':attribute wajib diisi.',
            'formEresep.productPrice.numeric' => ':attribute harus berupa angka.',
            'formEresep.productName.required' => ':attribute wajib diisi.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formEresep.productName' => 'Nama obat',
            'formEresep.qty' => 'Jumlah',
            'formEresep.productPrice' => 'Harga',
            'formEresep.productId' => 'Obat',
            'formEresep.catatanKhusus' => 'Catatan Khusus',
            'formEresep.signaX' => 'Signa',
            'formEresep.signaHari' => 'Hari',
        ];
    }

    /* ===============================
     | INSERT PRODUCT
     =============================== */
    #[Authorize('ri.emr.tulisEresep')]
    public function insertProduct(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form terkunci.');
            return;
        }

        $this->validate();

        try {
            DB::transaction(function () {
                $this->lockRIRow($this->riHdrNo);

                $this->eresepHdr[$this->resepIndex]['eresep'][] = [
                    'productId'       => $this->formEresep['productId'],
                    'productName'     => $this->formEresep['productName'],
                    'jenisKeterangan' => 'NonRacikan',
                    'signaX'          => $this->formEresep['signaX'],
                    'signaHari'       => $this->formEresep['signaHari'],
                    'qty'             => $this->formEresep['qty'],
                    'productPrice'    => $this->formEresep['productPrice'],
                    'catatanKhusus'   => $this->formEresep['catatanKhusus'] ?? '',
                    'riObatDtl'       => (string) Str::uuid(),
                    'riHdrNo'         => $this->riHdrNo,
                    'resepIndex'      => $this->resepIndex,
                ];

                $this->syncJson();
            });

            $this->reset('formEresep');
            $this->incrementVersion('eresep-non-racikan-ri');
            $this->dispatch('toast', type: 'success', message: 'Obat berhasil ditambahkan.');
            $this->dispatch('eresep-ri.data-updated');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    /* ===============================
     | UPDATE PRODUCT (inline edit di tabel)
     =============================== */
    public function updateProduct(string $riObatDtl, mixed $qty, string $signaX, string $signaHari, ?string $catatanKhusus): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form terkunci.');
            return;
        }

        $validator = validator(compact('qty', 'signaX', 'signaHari', 'catatanKhusus'), [
            'qty'           => 'required|integer|min:1|max:999',
            'signaX'        => 'required',
            'signaHari'     => 'required',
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
            DB::transaction(function () use ($riObatDtl, $qty, $signaX, $signaHari, $catatanKhusus) {
                $this->lockRIRow($this->riHdrNo);

                foreach ($this->eresepHdr[$this->resepIndex]['eresep'] as &$item) {
                    if (($item['riObatDtl'] ?? null) === $riObatDtl) {
                        $item['qty']           = $qty;
                        $item['signaX']        = $signaX;
                        $item['signaHari']     = $signaHari;
                        $item['catatanKhusus'] = $catatanKhusus ?? '';
                        break;
                    }
                }
                unset($item);

                $this->syncJson();
            });

            $this->incrementVersion('eresep-non-racikan-ri');
            $this->dispatch('toast', type: 'success', message: 'Obat diperbarui.');
            $this->dispatch('eresep-ri.data-updated');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal memperbarui: ' . $e->getMessage());
        }
    }

    /* ===============================
     | REMOVE PRODUCT
     =============================== */
    #[Authorize('ri.emr.tulisEresep')]
    public function removeProduct(string $riObatDtl): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form terkunci.');
            return;
        }

        try {
            DB::transaction(function () use ($riObatDtl) {
                $this->lockRIRow($this->riHdrNo);

                $obatExists = collect($this->eresepHdr[$this->resepIndex]['eresep'] ?? [])
                    ->contains('riObatDtl', $riObatDtl);

                if (!$obatExists) {
                    throw new \RuntimeException("Obat tidak ditemukan.");
                }

                $this->eresepHdr[$this->resepIndex]['eresep'] =
                    collect($this->eresepHdr[$this->resepIndex]['eresep'] ?? [])
                        ->where('riObatDtl', '!=', $riObatDtl)
                        ->values()
                        ->toArray();

                $this->syncJson();
            });

            $this->incrementVersion('eresep-non-racikan-ri');
            $this->dispatch('toast', type: 'success', message: 'Obat berhasil dihapus.');
            $this->dispatch('eresep-ri.data-updated');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghapus: ' . $e->getMessage());
        }
    }

    /* ===============================
     | RESET FORM DRAFT
     =============================== */
    public function resetFormEresep(): void
    {
        $this->reset('formEresep');
        $this->incrementVersion('eresep-non-racikan-ri');
    }

    /* ===============================
     | HELPERS
     =============================== */
    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->eresepHdr = [];
        $this->formEresep   = [];
    }
};
?>

<div>
    <div class="p-2 rounded-lg bg-surface-soft">
        <div class="px-4">
            <div wire:key="{{ $this->renderKey('eresep-non-racikan-ri', [$riHdrNo ?? 'new', $resepIndex]) }}">

                @php
                    $hasTTDResep = !empty($eresepHdr[$resepIndex]['tandaTanganDokter']['dokterPeresep'] ?? null);
                    $isResepEditable = !$isFormLocked && !$hasTTDResep;
                @endphp

                @can('ri.emr.tulisEresep')
                    @if ($isResepEditable)
                        <div x-data>

                            {{-- LOV Obat --}}
                            @if (!$formEresep)
                                <div class="mt-2"
                                    x-init="$nextTick(() => $el.querySelector('input:not([disabled])')?.focus())">
                                    <livewire:lov.product.lov-product target="eresepRiObatNonRacikan"
                                        label="Nama Obat" :readonly="$isFormLocked" />
                                </div>
                            @endif

                            {{-- Form Input --}}
                            @if ($formEresep)
                                <div class="flex items-end w-full gap-1 mt-2">

                                    {{-- Nama obat (readonly) --}}
                                    <div class="flex-[3]">
                                        <x-input-label :value="__('Nama Obat')" :required="true" />
                                        <x-text-input class="w-full mt-1" :disabled="true"
                                            wire:model="formEresep.productName" />
                                    </div>

                                    {{-- Qty --}}
                                    <div class="flex-[1]">
                                        <x-input-label :value="__('Jml')" :required="true" />
                                        <x-text-input placeholder="Jml" class="w-full mt-1" :disabled="$isFormLocked"
                                            wire:model.live="formEresep.qty" x-ref="qty"
                                            x-init="$nextTick(() => $el.focus())"
                                            x-on:keydown.enter.prevent="$refs.signaX.focus()" />
                                    </div>

                                    {{-- Signa X --}}
                                    <div class="flex-[1]">
                                        <x-input-label :value="__('Signa')" />
                                        <x-text-input placeholder="Signa1" class="w-full mt-1"
                                            :disabled="$isFormLocked" wire:model="formEresep.signaX" x-ref="signaX"
                                            x-on:keydown.enter.prevent="$refs.signaHari.focus()" />
                                    </div>

                                    <div class="pb-2 shrink-0"><span class="text-sm">dd</span></div>

                                    {{-- Signa Hari --}}
                                    <div class="flex-[1]">
                                        <x-input-label :value="__('*')" />
                                        <x-text-input placeholder="Signa2" class="w-full mt-1"
                                            :disabled="$isFormLocked" wire:model="formEresep.signaHari"
                                            x-ref="signaHari"
                                            x-on:keydown.enter.prevent="document.getElementById('formEresep.catatanKhusus')?.focus()" />
                                    </div>

                                    {{-- Catatan Khusus --}}
                                    <div class="flex-[3]">
                                        <x-input-label :value="__('Catatan Khusus')" />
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

                                    {{-- Hapus draft --}}
                                    <div class="ml-auto shrink-0">
                                        <x-input-label value="" />
                                        <x-outline-button type="button"
                                            wire:click.prevent="resetFormEresep"
                                            wire:loading.attr="disabled"
                                            class="mt-1 !text-red-600 !bg-red-50 !border-red-200 hover:!bg-red-100 hover:!text-red-700 hover:!border-red-300 dark:!text-red-400 dark:!bg-red-900/20 dark:!border-red-800/30 dark:hover:!bg-red-900/30 dark:hover:!text-red-300"
                                            title="Hapus draft">
                                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                    d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                            </svg>
                                        </x-outline-button>
                                    </div>
                                </div>

                                {{-- Errors --}}
                                <div class="flex w-full gap-1 text-xs">
                                    <div class="flex-[3]">
                                        <x-input-error :messages="$errors->get('formEresep.productName')" />
                                    </div>
                                    <div class="flex-[1]">
                                        <x-input-error :messages="$errors->get('formEresep.qty')" />
                                    </div>
                                    <div class="flex-[1]">
                                        <x-input-error :messages="$errors->get('formEresep.signaX')" />
                                    </div>
                                    <div class="shrink-0"></div>
                                    <div class="flex-[1]">
                                        <x-input-error :messages="$errors->get('formEresep.signaHari')" />
                                    </div>
                                    <div class="flex-[3]">
                                        <x-input-error :messages="$errors->get('formEresep.catatanKhusus')" />
                                    </div>
                                    <div class="ml-auto shrink-0"></div>
                                </div>
                            @endif

                        </div>
                    @endif
                @endcan

                {{-- Tabel Obat Non Racikan --}}
                <div class="flex flex-col my-2">
                    <div class="overflow-x-auto rounded-lg">
                        <div class="inline-block min-w-full align-middle">
                            <div class="overflow-hidden shadow sm:rounded-lg">
                                <table class="w-full text-sm text-left text-body table-auto dark:text-gray-300">
                                    <thead class="text-xs font-bold text-ink uppercase border-b border-gray-300 bg-gray-200 dark:bg-gray-700 dark:text-gray-100 dark:border-gray-600">
                                        <tr>
                                            <th class="hidden">Jenis</th>
                                            <th class="px-4 py-3 text-center">Nama Obat</th>
                                            <th class="w-20 px-4 py-3 text-center">Jumlah</th>
                                            <th class="px-4 py-3 text-center">Signa</th>
                                            <th class="w-8 px-4 py-3 text-center">Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody class="bg-canvas dark:bg-gray-900">
                                        @foreach ($eresepHdr[$resepIndex]['eresep'] ?? [] as $key => $eresep)
                                            <tr wire:key="eresep-ri-non-racikan-{{ $resepIndex }}-{{ $key }}"
                                                class="border-b border-hairline dark:border-gray-700 hover:bg-surface-soft dark:hover:bg-gray-800/40 group" x-data>
                                                <td class="hidden">
                                                    {{ $eresep['jenisKeterangan'] ?? 'NonRacikan' }}
                                                </td>
                                                <td class="px-4 py-3 font-semibold text-ink dark:text-gray-100">{{ $eresep['productName'] }}</td>
                                                <td class="w-20 px-4 py-3">
                                                    <x-text-input placeholder="Jml" :disabled="!$isResepEditable"
                                                        id="eresep-ri-qty-{{ $resepIndex }}-{{ $key }}"
                                                        wire:model="eresepHdr.{{ $resepIndex }}.eresep.{{ $key }}.qty"
                                                        x-ref="qty{{ $key }}"
                                                        x-on:keydown.enter.prevent="$refs.signaX{{ $key }}.focus()" />
                                                </td>
                                                <td class="px-4 py-3">
                                                    <div class="flex items-center gap-1">
                                                        <div class="w-16 shrink-0">
                                                            <x-text-input placeholder="Signa1"
                                                                :disabled="!$isResepEditable"
                                                                wire:model="eresepHdr.{{ $resepIndex }}.eresep.{{ $key }}.signaX"
                                                                x-ref="signaX{{ $key }}"
                                                                x-on:keydown.enter.prevent="$refs.signaHari{{ $key }}.focus()" />
                                                        </div>
                                                        <span class="text-sm text-muted shrink-0">dd</span>
                                                        <div class="w-16 shrink-0">
                                                            <x-text-input placeholder="Signa2"
                                                                :disabled="!$isResepEditable"
                                                                wire:model="eresepHdr.{{ $resepIndex }}.eresep.{{ $key }}.signaHari"
                                                                x-ref="signaHari{{ $key }}"
                                                                x-on:keydown.enter.prevent="document.getElementById('eresep-ri-catatan-{{ $resepIndex }}-{{ $key }}')?.focus()" />
                                                        </div>
                                                        <div class="flex-1">
                                                            <x-catatan-signa-combobox
                                                                wireModel="eresepHdr.{{ $resepIndex }}.eresep.{{ $key }}.catatanKhusus"
                                                                :options="$signaCatatanOptions"
                                                                :disabled="!$isResepEditable"
                                                                inputId="eresep-ri-catatan-{{ $resepIndex }}-{{ $key }}"
                                                                placeholder="Catatan Khusus"
                                                                :maxlength="100"
                                                                enterAction="$wire.updateProduct(
                                                                    '{{ $eresep['riObatDtl'] }}',
                                                                    $wire.eresepHdr[{{ $resepIndex }}].eresep[{{ $key }}].qty,
                                                                    $wire.eresepHdr[{{ $resepIndex }}].eresep[{{ $key }}].signaX,
                                                                    $wire.eresepHdr[{{ $resepIndex }}].eresep[{{ $key }}].signaHari,
                                                                    $wire.eresepHdr[{{ $resepIndex }}].eresep[{{ $key }}].catatanKhusus
                                                                );
                                                                $nextTick(() => document.getElementById('eresep-ri-qty-{{ $resepIndex }}-{{ $key }}')?.focus())" />
                                                        </div>
                                                    </div>
                                                </td>
                                                <td class="px-4 py-3 text-center">
                                                    @can('ri.emr.tulisEresep')
                                                        @if ($isResepEditable)
                                                            <x-hapus-button wire:click.prevent="removeProduct('{{ $eresep['riObatDtl'] }}')" confirm="Hapus obat ini?" title="Hapus obat" />
                                                        @endif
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

            </div>{{-- end wire:key --}}
        </div>
    </div>
</div>
