<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Locked;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;

new class extends Component {
    use WithRenderVersioningTrait;

    #[Locked]
    public string $formMode = 'create';
    #[Locked] // kunci record — tak boleh diubah dari klien (celah ID)
    public string $originalCode = '';
    public array $renderVersions = [];
    protected array $renderAreas = ['modal'];

    public array $form = [
        'sl_code' => '',
        'sl_name' => '',
        'stock_status' => '1',
        'active_status' => '1',
        'medis' => '1',
        'nonmedis' => '0',
    ];

    public function mount(): void
    {
        $this->registerAreas(['modal']);
    }

    #[On('master.stocklocations.openCreate')]
    #[Authorize('master.stocklocations.tambah')]
    public function openCreate(): void
    {
        $this->resetForm();
        $this->formMode = 'create';
        $this->originalCode = '';
        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-stocklocations-actions');
        $this->dispatch('focus-sl-code');
    }

    #[On('master.stocklocations.openEdit')]
    #[Authorize('master.stocklocations.ubah')]
    public function openEdit(string $slCode): void
    {
        $row = DB::table('immst_stocklocations')->where('sl_code', $slCode)->first();
        if (!$row) {
            $this->dispatch('toast', type: 'error', message: 'Data lokasi tidak ditemukan.');
            return;
        }

        $this->resetForm();
        $this->formMode = 'edit';
        $this->originalCode = $slCode;
        $this->form = [
            'sl_code' => (string) $row->sl_code,
            'sl_name' => (string) ($row->sl_name ?? ''),
            'stock_status' => (string) ($row->stock_status ?? '0'),
            'active_status' => (string) ($row->active_status ?? '0'),
            'medis' => (string) ($row->medis ?? '0'),
            'nonmedis' => (string) ($row->nonmedis ?? '0'),
        ];

        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-stocklocations-actions');
        $this->dispatch('focus-sl-name');
    }

    #[On('master.stocklocations.requestDelete')]
    #[Authorize('master.stocklocations.hapus')]
    public function deleteRow(string $slCode): void
    {
        try {
            $deleted = DB::table('immst_stocklocations')->where('sl_code', $slCode)->delete();
            if ($deleted === 0) {
                $this->dispatch('toast', type: 'error', message: 'Data lokasi tidak ditemukan.');
                return;
            }

            $this->dispatch('toast', type: 'success', message: 'Lokasi stok berhasil dihapus.');
            $this->dispatch('master.stocklocations.saved');
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'ORA-02292')) {
                $this->dispatch('toast', type: 'error',
                    message: 'Lokasi tidak bisa dihapus karena masih dipakai di transaksi.');
                return;
            }
            throw $e;
        }
    }

    protected function rules(): array
    {
        $codeRule = $this->formMode === 'create'
            ? ['required', 'string', 'max:10', 'unique:immst_stocklocations,sl_code']
            : ['required', 'string', 'max:10'];

        $rules = [
            'form.sl_code' => $codeRule,
            'form.sl_name' => ['required', 'string', 'max:50'],
            'form.stock_status' => ['required', 'in:0,1'],
            'form.active_status' => ['required', 'in:0,1'],
            'form.medis' => ['required', 'in:0,1'],
            'form.nonmedis' => ['required', 'in:0,1'],
        ];

        return $rules;
    }

    protected function messages(): array
    {
        return [
            'form.sl_code.required' => 'Kode Lokasi wajib diisi.',
            'form.sl_code.max' => 'Kode Lokasi maksimal 10 karakter.',
            'form.sl_code.unique' => 'Kode Lokasi sudah digunakan.',
            'form.sl_name.required' => ':attribute wajib diisi.',
            'form.sl_name.max' => ':attribute maksimal 50 karakter.',
            'form.stock_status.required' => ':attribute wajib diisi.',
            'form.stock_status.in' => ':attribute tidak valid.',
            'form.active_status.required' => ':attribute wajib diisi.',
            'form.active_status.in' => ':attribute tidak valid.',
            'form.medis.required' => ':attribute wajib diisi.',
            'form.medis.in' => ':attribute tidak valid.',
            'form.nonmedis.required' => ':attribute wajib diisi.',
            'form.nonmedis.in' => ':attribute tidak valid.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'form.sl_code' => 'Kode Lokasi',
            'form.sl_name' => 'Nama Lokasi',
            'form.stock_status' => 'Status Stok',
            'form.active_status' => 'Status Aktif',
            'form.medis' => 'Tipe Medis',
            'form.nonmedis' => 'Tipe Non-Medis',
        ];
    }

    public function save(): void
    {
        Gate::authorize($this->formMode === 'create' ? 'master.stocklocations.tambah' : 'master.stocklocations.ubah');

        $this->validate();

        if ($this->form['medis'] !== '1' && $this->form['nonmedis'] !== '1') {
            $this->addError('form.medis', 'Pilih minimal salah satu: Medis atau Non-Medis.');
            return;
        }

        $payload = [
            'sl_name' => mb_strtoupper($this->form['sl_name']),
            'stock_status' => $this->form['stock_status'],
            'active_status' => $this->form['active_status'],
            'medis' => $this->form['medis'],
            'nonmedis' => $this->form['nonmedis'],
        ];

        if ($this->formMode === 'create') {
            DB::table('immst_stocklocations')->insert([
                'sl_code' => mb_strtoupper($this->form['sl_code']),
                ...$payload,
            ]);
        } else {
            DB::table('immst_stocklocations')
                ->where('sl_code', $this->originalCode)
                ->update($payload);
        }

        $this->dispatch('toast', type: 'success', message: 'Data lokasi stok berhasil disimpan.');
        $this->closeModal();
        $this->dispatch('master.stocklocations.saved');
    }

    public function closeModal(): void
    {
        $this->resetForm();
        $this->dispatch('close-modal', name: 'master-stocklocations-actions');
        $this->resetVersion();
    }

    private function resetForm(): void
    {
        $this->form = [
            'sl_code' => '',
            'sl_name' => '',
            'stock_status' => '1',
            'active_status' => '1',
            'medis' => '1',
            'nonmedis' => '0',
        ];
        $this->resetValidation();
    }
};
?>

<div>
    <x-modal name="master-stocklocations-actions" size="full" height="full" focusable>
        <x-dirty-modal-content
            name="master-stocklocations-actions"
            event="master.stocklocations.saved"
            label="Lokasi Stok"
            :wireKey="$this->renderKey('modal', [$formMode, $originalCode])">

            {{-- HEADER --}}
            <x-modul-dokumen.header
                :judul="$formMode === 'edit' ? 'Ubah Lokasi Stok' : 'Tambah Lokasi Stok'"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                tutupAlpine="tryClose()">
                Definisikan kode lokasi, tipe (medis / non-medis), dan status aktif.
                <x-slot:badge>
                    <x-badge :variant="$formMode === 'edit' ? 'warning' : 'success'">
                        {{ $formMode === 'edit' ? 'Mode: Edit' : 'Mode: Tambah' }}
                    </x-badge>
                </x-slot:badge>
            </x-modul-dokumen.header>

            {{-- BODY --}}
            <div class="flex-1 px-4 py-4 bg-surface-soft dark:bg-gray-950/20" x-enter-chain x-data
                x-on:focus-sl-code.window="$nextTick(() => setTimeout(() => $refs.inputSlCode?.focus(), 150))"
                x-on:focus-sl-name.window="$nextTick(() => setTimeout(() => $refs.inputSlName?.focus(), 150))">

                <x-border-form title="Identitas Lokasi">
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                        <div>
                            <x-input-label value="Kode Lokasi" />
                            <x-text-input wire:model.live="form.sl_code" x-ref="inputSlCode" type="text" maxlength="10"
                                :disabled="$formMode === 'edit'" :error="$errors->has('form.sl_code')"
                                class="w-full mt-1 font-mono uppercase"
                                placeholder="01, 02, dst." x-on:keydown.enter.prevent="$refs.inputSlName?.focus()" />
                            <x-input-error :messages="$errors->get('form.sl_code')" class="mt-1" />
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                Maks 10 karakter. Tidak bisa diubah setelah disimpan.
                            </p>
                        </div>
                        <div class="sm:col-span-2">
                            <x-input-label value="Nama Lokasi" />
                            <x-text-input wire:model.live="form.sl_name" x-ref="inputSlName" type="text" maxlength="50"
                                :error="$errors->has('form.sl_name')" class="w-full mt-1 uppercase"
                                placeholder="cth. RUANG OK, APOTEK, GUDANG MEDIS"
                                x-on:keydown.enter.prevent="$wire.save()" />
                            <x-input-error :messages="$errors->get('form.sl_name')" class="mt-1" />
                        </div>
                    </div>
                </x-border-form>

                <x-border-form title="Tipe Lokasi" class="mt-4">
                    <p class="mb-3 text-xs text-gray-500 dark:text-gray-400">
                        Lokasi boleh dipakai untuk obat medis, barang non-medis, atau keduanya.
                    </p>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="flex items-start gap-3 p-3 border border-gray-200 rounded-xl dark:border-gray-700">
                            <div class="mt-0.5">
                                <x-toggle wire:model.live="form.medis" trueValue="1" falseValue="0" />
                            </div>
                            <div>
                                <div class="font-semibold text-gray-900 dark:text-gray-100">Medis</div>
                                <div class="text-xs text-gray-500 dark:text-gray-400">
                                    Menyimpan obat & alkes (stok di tabel <code>immst_products</code>).
                                </div>
                            </div>
                        </div>
                        <div class="flex items-start gap-3 p-3 border border-gray-200 rounded-xl dark:border-gray-700">
                            <div class="mt-0.5">
                                <x-toggle wire:model.live="form.nonmedis" trueValue="1" falseValue="0" />
                            </div>
                            <div>
                                <div class="font-semibold text-gray-900 dark:text-gray-100">Non-Medis</div>
                                <div class="text-xs text-gray-500 dark:text-gray-400">
                                    Menyimpan barang non-medis (ATK, RT, dll.).
                                </div>
                            </div>
                        </div>
                    </div>
                    <x-input-error :messages="$errors->get('form.medis')" class="mt-2" />
                </x-border-form>

                <x-border-form title="Status" class="mt-4">
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="flex items-start gap-3 p-3 border border-gray-200 rounded-xl dark:border-gray-700">
                            <div class="mt-0.5">
                                <x-toggle wire:model.live="form.stock_status" trueValue="1" falseValue="0" />
                            </div>
                            <div>
                                <div class="font-semibold text-gray-900 dark:text-gray-100">Status Stok Aktif</div>
                                <div class="text-xs text-gray-500 dark:text-gray-400">
                                    Lokasi ini mengelola saldo stok (bisa jadi sumber / tujuan transfer).
                                </div>
                            </div>
                        </div>
                        <div class="flex items-start gap-3 p-3 border border-gray-200 rounded-xl dark:border-gray-700">
                            <div class="mt-0.5">
                                <x-toggle wire:model.live="form.active_status" trueValue="1" falseValue="0" />
                            </div>
                            <div>
                                <div class="font-semibold text-gray-900 dark:text-gray-100">Master Aktif</div>
                                <div class="text-xs text-gray-500 dark:text-gray-400">
                                    Master ini tampil di pilihan / dropdown. Non-aktifkan untuk soft-disable.
                                </div>
                            </div>
                        </div>
                    </div>
                </x-border-form>
            </div>

            {{-- FOOTER --}}
            <div
                class="sticky bottom-0 z-10 px-6 py-4 mt-auto bg-surface-soft border-t border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex items-center justify-between gap-3">
                    <div class="text-xs text-muted dark:text-gray-400">
                        <kbd
                            class="px-1.5 py-0.5 text-xs font-semibold bg-surface-card border border-hairline rounded dark:bg-gray-800 dark:border-gray-600">Enter</kbd>
                        <span class="mx-0.5">di field Nama untuk simpan</span>
                    </div>
                    <div class="flex justify-end gap-2">
                        <x-secondary-button type="button" x-on:click="tryClose()"><x-ikon nama="batal" /> Batal</x-secondary-button>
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
