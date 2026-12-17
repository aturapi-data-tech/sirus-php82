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
    public string $formMode   = 'create';
    #[Locked] // kunci record — tak boleh diubah dari klien (celah ID)
    public string $originalId = '';
    public array  $renderVersions = [];
    protected array $renderAreas  = ['modal'];

    public array $form = [
        'acc_id'        => '',
        'acc_name'      => '',
        'active_status' => '1',
        'kas_status'    => '0',
        'gra_id'        => '',
        'acc_dk_status' => 'D',
    ];

    public function mount(): void
    {
        $this->registerAreas(['modal']);
    }

    #[On('master.akun.openCreate')]
    #[Authorize('master.akun.tambah')]
    public function openCreate(): void
    {
        $this->resetForm();
        $this->formMode   = 'create';
        $this->originalId = '';
        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-akun-actions');
    }

    #[On('master.akun.openEdit')]
    #[Authorize('master.akun.ubah')]
    public function openEdit(string $accId): void
    {
        $row = DB::table('acmst_accounts')->where('acc_id', $accId)->first();
        if (!$row) return;

        $this->resetForm();
        $this->formMode   = 'edit';
        $this->originalId = $accId;
        $this->form = [
            'acc_id'        => (string) $row->acc_id,
            'acc_name'      => (string) ($row->acc_name ?? ''),
            'active_status' => (string) ($row->active_status ?? '1'),
            'kas_status'    => (string) ($row->kas_status ?? '0'),
            'gra_id'        => (string) ($row->gra_id ?? ''),
            'acc_dk_status' => (string) ($row->acc_dk_status ?? 'D'),
        ];

        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-akun-actions');
    }

    #[On('lov.selected.akun-gra')]
    public function onGroupSelected(string $target, ?array $payload): void
    {
        $this->form['gra_id']        = (string) ($payload['gra_id'] ?? '');
        // Auto-fill D/K dari group bila kosong
        if (empty($this->form['acc_dk_status']) && !empty($payload['dk_status'])) {
            $this->form['acc_dk_status'] = (string) $payload['dk_status'];
        }
    }

    #[On('master.akun.requestDelete')]
    #[Authorize('master.akun.hapus')]
    public function deleteAkun(string $accId): void
    {
        try {
            $deleted = DB::table('acmst_accounts')->where('acc_id', $accId)->delete();
            if ($deleted === 0) {
                $this->dispatch('toast', type: 'error', message: 'Akun tidak ditemukan.');
                return;
            }
            $this->dispatch('toast', type: 'success', message: 'Akun berhasil dihapus.');
            $this->dispatch('master.akun.saved');
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'ORA-02292')) {
                $this->dispatch('toast', type: 'error',
                    message: 'Akun masih dipakai (cara bayar / saldo / transaksi). Non-aktifkan saja.');
                return;
            }
            throw $e;
        }
    }

    protected function rules(): array
    {
        return [
            'form.acc_id'        => $this->formMode === 'create'
                ? 'required|string|max:25|regex:/^[A-Z0-9_.-]+$/|unique:acmst_accounts,acc_id'
                : 'required|string',
            'form.acc_name'      => 'required|string|max:100',
            'form.active_status' => 'required|in:0,1',
            'form.kas_status'    => 'required|in:0,1',
            'form.gra_id'        => 'required|string|max:25|exists:tkacc_gr_accountses,gra_id',
            'form.acc_dk_status' => 'required|in:D,K',
        ];
    }

    protected function messages(): array
    {
        return [
            'form.acc_id.required' => ':attribute wajib diisi.',
            'form.acc_id.regex'    => 'ID hanya boleh huruf besar/angka/underscore/dot/dash.',
            'form.acc_id.unique'   => ':attribute sudah digunakan.',
            'form.acc_id.max' => ':attribute maksimal :max karakter.',
            'form.gra_id.required' => ':attribute wajib dipilih.',
            'form.gra_id.exists'   => ':attribute tidak valid.',
            'form.gra_id.max' => ':attribute maksimal :max karakter.',
            'form.acc_dk_status.in' => 'Debit/Kredit hanya D atau K.',
            'form.acc_dk_status.required' => ':attribute wajib diisi.',
            'form.acc_name.max' => ':attribute maksimal :max karakter.',
            'form.acc_name.required' => ':attribute wajib diisi.',
            'form.active_status.required' => ':attribute wajib diisi.',
            'form.active_status.in' => ':attribute tidak valid.',
            'form.kas_status.required' => ':attribute wajib diisi.',
            'form.kas_status.in' => ':attribute tidak valid.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'form.acc_id'        => 'ID Akun',
            'form.acc_name'      => 'Deskripsi',
            'form.gra_id'        => 'Group Akun',
            'form.kas_status'    => 'Tipe Kas',
            'form.acc_dk_status' => 'Debit/Kredit',
            'form.active_status' => 'Status aktif',
        ];
    }

    public function save(): void
    {
        Gate::authorize($this->formMode === 'create' ? 'master.akun.tambah' : 'master.akun.ubah');

        $this->validate();

        $payload = [
            'acc_name'      => mb_strtoupper($this->form['acc_name']),
            'active_status' => $this->form['active_status'],
            'kas_status'    => $this->form['kas_status'],
            'gra_id'        => $this->form['gra_id'],
            'acc_dk_status' => $this->form['acc_dk_status'],
        ];

        if ($this->formMode === 'create') {
            DB::table('acmst_accounts')->insert([
                'acc_id' => mb_strtoupper($this->form['acc_id']),
                ...$payload,
            ]);
        } else {
            DB::table('acmst_accounts')->where('acc_id', $this->originalId)->update($payload);
        }

        $this->dispatch('toast', type: 'success', message: 'Akun berhasil disimpan.');
        $this->closeModal();
        $this->dispatch('master.akun.saved');
    }

    public function closeModal(): void
    {
        $this->resetForm();
        $this->dispatch('close-modal', name: 'master-akun-actions');
        $this->resetVersion();
    }

    private function resetForm(): void
    {
        $this->form = [
            'acc_id' => '', 'acc_name' => '', 'active_status' => '1',
            'kas_status' => '0', 'gra_id' => '', 'acc_dk_status' => 'D',
        ];
        $this->resetValidation();
    }
};
?>

<div>
    <x-modal name="master-akun-actions" size="full" height="full" focusable>
        <x-dirty-modal-content
            name="master-akun-actions"
            event="master.akun.saved"
            label="Akun"
            :wireKey="$this->renderKey('modal', [$formMode, $originalId])">

            <x-modul-dokumen.header :judul="$formMode === 'edit' ? 'Ubah Akun' : 'Tambah Akun'"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                tutupAlpine="tryClose()">
                Chart of accounts. Tipe <em>Kas</em> dipakai oleh kasir & cara bayar.
                <x-slot:badge>
                    <x-badge :variant="$formMode === 'edit' ? 'warning' : 'success'">
                        {{ $formMode === 'edit' ? 'Mode: Edit' : 'Mode: Tambah' }}
                    </x-badge>
                </x-slot:badge>
            </x-modul-dokumen.header>

            <div class="flex-1 px-4 py-4 bg-surface-soft dark:bg-gray-950/20" x-enter-chain>
                <x-border-form title="Data Akun">
                    <div class="space-y-4">
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                            <div>
                                <x-input-label value="ID" :required="true" />
                                <x-text-input wire:model.live="form.acc_id"
                                    maxlength="25" :disabled="$formMode === 'edit'"
                                    :error="$errors->has('form.acc_id')"
                                    class="w-full mt-1 uppercase" />
                                <x-input-error :messages="$errors->get('form.acc_id')" class="mt-1" />
                            </div>
                            <div class="sm:col-span-2">
                                <x-input-label value="Deskripsi" :required="true" />
                                <x-text-input wire:model.live="form.acc_name"
                                    maxlength="100"
                                    :error="$errors->has('form.acc_name')"
                                    class="w-full mt-1 uppercase" />
                                <x-input-error :messages="$errors->get('form.acc_name')" class="mt-1" />
                            </div>
                        </div>

                        <div>
                            <livewire:lov.group-akun.lov-group-akun
                                target="akun-gra"
                                label="Group Akun"
                                placeholder="Cari group akun..."
                                :initialGraId="$form['gra_id'] ?? null"
                                wire:key="lov-gra-akun-{{ $originalId ?? 'new' }}-{{ $renderVersions['modal'] ?? 0 }}" />
                            <x-input-error :messages="$errors->get('form.gra_id')" class="mt-1" />
                        </div>

                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                            <div>
                                <x-input-label value="Debit / Kredit" :required="true" />
                                <x-select-input wire:model.live="form.acc_dk_status" class="w-full mt-1">
                                    <option value="D">D — Debit</option>
                                    <option value="K">K — Kredit</option>
                                </x-select-input>
                                <x-input-error :messages="$errors->get('form.acc_dk_status')" class="mt-1" />
                            </div>
                            <div>
                                <x-input-label value="Tipe Akun" :required="true" />
                                <x-select-input wire:model.live="form.kas_status" class="w-full mt-1">
                                    <option value="0">Akun Biasa</option>
                                    <option value="1">Akun Kas</option>
                                </x-select-input>
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                    "Akun Kas" muncul di LOV kasir & cara bayar.
                                </p>
                                <x-input-error :messages="$errors->get('form.kas_status')" class="mt-1" />
                            </div>
                            <div>
                                <x-input-label value="Status" :required="true" />
                                <x-select-input wire:model.live="form.active_status" class="w-full mt-1">
                                    <option value="1">Aktif</option>
                                    <option value="0">Non-aktif</option>
                                </x-select-input>
                                <x-input-error :messages="$errors->get('form.active_status')" class="mt-1" />
                            </div>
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
