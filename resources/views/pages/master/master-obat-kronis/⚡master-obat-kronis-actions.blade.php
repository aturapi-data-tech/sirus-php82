<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Locked;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;

new class extends Component {
    use WithRenderVersioningTrait;

    #[Locked]
    public string $formMode   = 'create';
    #[Locked] // kunci record — tak boleh diubah dari klien (celah ID)
    public string $originalId = '';
    public array  $renderVersions = [];
    protected array $renderAreas  = ['modal'];

    public array $form = [
        'product_id'       => '',
        'product_name'     => '',
        'maxqty'           => '',
        'tarif_klaim'      => '',
        'obat_kronis_bpjs' => '',
    ];

    public function mount(): void
    {
        $this->registerAreas(['modal']);
    }

    #[On('master.obat-kronis.openCreate')]
    #[Authorize('master.obat-kronis.tambah')]
    public function openCreate(): void
    {
        $this->resetForm();
        $this->formMode   = 'create';
        $this->originalId = '';
        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-obat-kronis-actions');
    }

    #[On('master.obat-kronis.openEdit')]
    #[Authorize('master.obat-kronis.ubah')]
    public function openEdit(string $productId): void
    {
        $row = DB::table('rsmst_listobatbpjses as k')
            ->leftJoin('immst_products as p', 'k.product_id', '=', 'p.product_id')
            ->select('k.product_id', 'k.maxqty', 'k.tarif_klaim', 'k.obat_kronis_bpjs', 'p.product_name')
            ->where('k.product_id', $productId)
            ->first();
        if (!$row) {
            $this->dispatch('toast', type: 'error', message: 'Data obat kronis tidak ditemukan.');
            return;
        }

        $this->resetForm();
        $this->formMode   = 'edit';
        $this->originalId = $productId;
        $this->form = [
            'product_id'       => (string) $row->product_id,
            'product_name'     => (string) ($row->product_name ?? ''),
            'maxqty'           => $row->maxqty !== null ? (string) (float) $row->maxqty : '',
            'tarif_klaim'      => $row->tarif_klaim !== null ? (string) (float) $row->tarif_klaim : '',
            'obat_kronis_bpjs' => (string) ($row->obat_kronis_bpjs ?? ''),
        ];

        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-obat-kronis-actions');
    }

    #[On('master.obat-kronis.requestDelete')]
    #[Authorize('master.obat-kronis.hapus')]
    public function deleteObatKronis(string $productId): void
    {
        $deleted = DB::table('rsmst_listobatbpjses')->where('product_id', $productId)->delete();
        if ($deleted === 0) {
            $this->dispatch('toast', type: 'error', message: 'Data obat kronis tidak ditemukan.');
            return;
        }
        $this->dispatch('toast', type: 'success', message: 'Obat kronis berhasil dihapus.');
        $this->dispatch('master.obat-kronis.saved');
    }

    /**
     * Listener LOV product — terima payload obat terpilih, isi product_id & product_name.
     */
    #[On('lov.selected.master-obat-kronis')]
    public function onProductSelected(string $target, array $payload): void
    {
        $this->form['product_id']   = (string) ($payload['product_id'] ?? '');
        $this->form['product_name'] = (string) ($payload['product_name'] ?? '');
        $this->resetValidation('form.product_id');
    }

    protected function rules(): array
    {
        return [
            'form.product_id' => [
                'required', 'string', 'max:50',
                Rule::exists('immst_products', 'product_id'),
                $this->formMode === 'create'
                    ? Rule::unique('rsmst_listobatbpjses', 'product_id')
                    : 'string',
            ],
            'form.maxqty'           => 'nullable|numeric|min:0|max:9999999.99',
            'form.tarif_klaim'      => 'nullable|numeric|min:0|max:9999999.99',
            'form.obat_kronis_bpjs' => 'nullable|string|max:1000',
        ];
    }

    protected function messages(): array
    {
        return [
            'form.product_id.required' => ':attribute wajib dipilih dari daftar.',
            'form.product_id.exists'   => ':attribute tidak ditemukan di master obat.',
            'form.product_id.unique'   => ':attribute sudah terdaftar sebagai obat kronis.',
            'form.maxqty.numeric'      => ':attribute harus berupa angka.',
            'form.maxqty.max' => ':attribute maksimal :max.',
            'form.maxqty.min' => ':attribute minimal :min.',
            'form.tarif_klaim.numeric' => ':attribute harus berupa angka.',
            'form.tarif_klaim.max' => ':attribute maksimal :max.',
            'form.tarif_klaim.min' => ':attribute minimal :min.',
            'form.obat_kronis_bpjs.max' => ':attribute maksimal 1000 karakter.',
            'form.product_id.max' => ':attribute maksimal :max karakter.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'form.product_id'       => 'Obat',
            'form.maxqty'           => 'Max Qty',
            'form.tarif_klaim'      => 'Tarif Klaim',
            'form.obat_kronis_bpjs' => 'Nama BPJS',
        ];
    }

    public function save(): void
    {
        Gate::authorize($this->formMode === 'create' ? 'master.obat-kronis.tambah' : 'master.obat-kronis.ubah');

        $this->validate();

        $payload = [
            'maxqty'           => $this->form['maxqty'] === '' ? null : (float) $this->form['maxqty'],
            'tarif_klaim'      => $this->form['tarif_klaim'] === '' ? null : (float) $this->form['tarif_klaim'],
            'obat_kronis_bpjs' => $this->form['obat_kronis_bpjs'] === '' ? null : $this->form['obat_kronis_bpjs'],
        ];

        if ($this->formMode === 'create') {
            DB::table('rsmst_listobatbpjses')->insert([
                'product_id' => $this->form['product_id'],
                ...$payload,
            ]);
        } else {
            DB::table('rsmst_listobatbpjses')->where('product_id', $this->originalId)->update($payload);
        }

        $this->dispatch('toast', type: 'success', message: 'Obat kronis berhasil disimpan.');
        $this->closeModal();
        $this->dispatch('master.obat-kronis.saved');
    }

    public function closeModal(): void
    {
        $this->resetForm();
        $this->dispatch('close-modal', name: 'master-obat-kronis-actions');
        $this->resetVersion();
    }

    private function resetForm(): void
    {
        $this->form = [
            'product_id'       => '',
            'product_name'     => '',
            'maxqty'           => '',
            'tarif_klaim'      => '',
            'obat_kronis_bpjs' => '',
        ];
        $this->resetValidation();
    }
};
?>

<div>
    <x-modal name="master-obat-kronis-actions" size="full" height="full" focusable>
        <x-dirty-modal-content
            name="master-obat-kronis-actions"
            event="master.obat-kronis.saved"
            label="Obat Kronis"
            :wireKey="$this->renderKey('modal', [$formMode, $originalId])">

            <x-modul-dokumen.header
                :judul="$formMode === 'edit' ? 'Ubah Obat Kronis BPJS' : 'Tambah Obat Kronis BPJS'"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                tutupAlpine="tryClose()">
                Obat kronis BPJS — max qty per resep & tarif klaim. Pilih obat dari master obat.
                <x-slot:badge>
                    <x-badge :variant="$formMode === 'edit' ? 'warning' : 'success'">
                        {{ $formMode === 'edit' ? 'Mode: Edit' : 'Mode: Tambah' }}
                    </x-badge>
                </x-slot:badge>
            </x-modul-dokumen.header>

            <div class="flex-1 px-4 py-4 bg-surface-soft dark:bg-gray-950/20" x-enter-chain>
                <x-border-form title="Data Obat Kronis BPJS">
                    <div class="space-y-4">
                        {{-- Pilih obat: LOV (mode tambah) atau readonly (mode edit) --}}
                        @if ($formMode === 'create')
                            <div>
                                <livewire:lov.product.lov-product
                                    target="master-obat-kronis"
                                    label="Obat (cari dari master obat)"
                                    placeholder="Ketik nama/kode/kandungan obat..."
                                    wire:key="lov-master-obat-kronis-{{ $renderVersions['modal'] ?? 0 }}" />
                                <x-input-error :messages="$errors->get('form.product_id')" class="mt-1" />
                                @if ($form['product_id'] !== '')
                                    <p class="mt-2 text-xs text-gray-600 dark:text-gray-400">
                                        Terpilih: <span class="font-mono">{{ $form['product_id'] }}</span>
                                        — {{ $form['product_name'] }}
                                    </p>
                                @endif
                            </div>
                        @else
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                <div>
                                    <x-input-label value="Product ID" />
                                    <x-text-input wire:model="form.product_id" disabled
                                        class="w-full mt-1 font-mono" />
                                </div>
                                <div class="sm:col-span-2">
                                    <x-input-label value="Nama Obat" />
                                    <x-text-input wire:model="form.product_name" disabled class="w-full mt-1" />
                                </div>
                            </div>
                        @endif

                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <x-input-label value="Max Qty (per resep)" />
                                <x-text-input type="number" step="0.01" min="0"
                                    wire:model.live="form.maxqty"
                                    :error="$errors->has('form.maxqty')"
                                    class="w-full mt-1" />
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                    Kosongkan jika tidak ada batasan.
                                </p>
                                <x-input-error :messages="$errors->get('form.maxqty')" class="mt-1" />
                            </div>
                            <div>
                                <x-input-label value="Tarif Klaim" />
                                <x-text-input type="number" step="0.01" min="0"
                                    wire:model.live="form.tarif_klaim"
                                    :error="$errors->has('form.tarif_klaim')"
                                    class="w-full mt-1" />
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                    Tarif klaim BPJS per unit obat.
                                </p>
                                <x-input-error :messages="$errors->get('form.tarif_klaim')" class="mt-1" />
                            </div>
                        </div>

                        <div>
                            <x-input-label value="Nama BPJS (Obat Kronis BPJS)" />
                            <x-textarea wire:model.live="form.obat_kronis_bpjs"
                                maxlength="1000" rows="2"
                                class="mt-1" />
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                Nama obat versi BPJS (opsional). Maks 1000 karakter.
                            </p>
                            <x-input-error :messages="$errors->get('form.obat_kronis_bpjs')" class="mt-1" />
                        </div>
                    </div>
                </x-border-form>
            </div>

            <div class="sticky bottom-0 z-10 px-6 py-4 mt-auto bg-surface-soft border-t border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex justify-end gap-2">
                    <x-secondary-button type="button" x-on:click="tryClose()"><x-ikon nama="batal" /> Batal</x-secondary-button>
                    <x-primary-button type="button" wire:click="save" wire:loading.attr="disabled">
                        <span wire:loading.remove class="inline-flex items-center gap-2"><x-ikon nama="simpan" /> Simpan</span>
                        <span wire:loading>Saving...</span>
                    </x-primary-button>
                </div>
            </div>

        </x-dirty-modal-content>
    </x-modal>
</div>
