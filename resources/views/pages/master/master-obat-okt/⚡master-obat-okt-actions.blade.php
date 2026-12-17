<?php

/**
 * Aksi Master Obat OKT: Tambah (pilih obat lewat LOV) & Hapus baris RSMST_OKTS.
 * Pola sama dengan master-obat-kronis-actions, tanpa mode ubah (tabel satu kolom).
 */

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;

new class extends Component {
    use WithRenderVersioningTrait;

    public array $renderVersions = [];
    protected array $renderAreas = ['modal'];

    public array $form = [
        'product_id'   => '',
        'product_name' => '',
    ];

    public function mount(): void
    {
        $this->registerAreas(['modal']);
    }

    protected function rules(): array
    {
        return [
            'form.product_id' => [
                'required', 'string', 'max:50',
                Rule::exists('immst_products', 'product_id'),
                Rule::unique('rsmst_okts', 'product_id'),
            ],
        ];
    }

    protected function messages(): array
    {
        return [
            'form.product_id.required' => ':attribute wajib dipilih dari daftar.',
            'form.product_id.exists'   => ':attribute tidak ditemukan di master obat.',
            'form.product_id.unique'   => ':attribute sudah terdaftar sebagai obat OKT.',
            'form.product_id.max' => ':attribute maksimal :max karakter.',
        ];
    }

    protected function validationAttributes(): array
    {
        return ['form.product_id' => 'Obat'];
    }

    #[On('master.obat-okt.openCreate')]
    #[Authorize('master.obat-okt.tambah')]
    public function openCreate(): void
    {
        $this->resetForm();
        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-obat-okt-actions');
    }

    #[On('master.obat-okt.requestDelete')]
    #[Authorize('master.obat-okt.hapus')]
    public function deleteObatOkt(string $productId): void
    {
        $deleted = DB::table('rsmst_okts')->where('product_id', $productId)->delete();
        if ($deleted === 0) {
            $this->dispatch('toast', type: 'error', message: 'Data obat OKT tidak ditemukan.');
            return;
        }
        $this->dispatch('toast', type: 'success', message: "Obat {$productId} dikeluarkan dari daftar OKT.");
        $this->dispatch('master.obat-okt.saved');
    }

    /** Listener LOV product — payload obat terpilih (pola master-obat-kronis). */
    #[On('lov.selected.master-obat-okt')]
    public function onProductSelected(string $target, array $payload): void
    {
        $this->form['product_id']   = (string) ($payload['product_id'] ?? '');
        $this->form['product_name'] = (string) ($payload['product_name'] ?? '');
        $this->resetValidation('form.product_id');
    }

    #[Authorize('master.obat-okt.tambah')]
    public function save(): void
    {
        $this->validate();

        DB::table('rsmst_okts')->insert(['product_id' => $this->form['product_id']]);

        $this->dispatch('toast', type: 'success', message: 'Obat OKT berhasil ditambahkan.');
        $this->closeModal();
        $this->dispatch('master.obat-okt.saved');
    }

    public function closeModal(): void
    {
        $this->resetForm();
        $this->dispatch('close-modal', name: 'master-obat-okt-actions');
        $this->resetVersion();
    }

    private function resetForm(): void
    {
        $this->form = ['product_id' => '', 'product_name' => ''];
        $this->resetValidation();
    }
};
?>

<div>
    <x-modal name="master-obat-okt-actions" size="full" height="full" focusable>
        <x-dirty-modal-content
            name="master-obat-okt-actions"
            event="master.obat-okt.saved"
            label="Obat OKT"
            :wireKey="$this->renderKey('modal')">

            <x-modul-dokumen.header
                judul="Tambah Obat OKT"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                tutupAlpine="tryClose()">
                Pilih obat dari master obat untuk dimasukkan ke daftar OKT (tampil di Kartu Stock OKT).
                <x-slot:badge>
                    <x-badge variant="success">Mode: Tambah</x-badge>
                </x-slot:badge>
            </x-modul-dokumen.header>

            <div class="flex-1 px-4 py-4 bg-surface-soft dark:bg-gray-950/20" x-enter-chain>
                <x-border-form title="Data Obat OKT">
                    <div class="space-y-4">
                        <div>
                            <livewire:lov.product.lov-product
                                target="master-obat-okt"
                                label="Obat (cari dari master obat)"
                                placeholder="Ketik nama/kode/kandungan obat..."
                                wire:key="lov-master-obat-okt-{{ $renderVersions['modal'] ?? 0 }}" />
                            <x-input-error :messages="$errors->get('form.product_id')" class="mt-1" />
                            @if ($form['product_id'] !== '')
                                <p class="mt-2 text-xs text-gray-600 dark:text-gray-400">
                                    Terpilih: <span class="font-mono">{{ $form['product_id'] }}</span>
                                    — {{ $form['product_name'] }}
                                </p>
                            @endif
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
