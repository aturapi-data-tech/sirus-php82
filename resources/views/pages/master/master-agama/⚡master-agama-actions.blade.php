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
    public int    $originalId = 0;
    public array  $renderVersions = [];
    protected array $renderAreas  = ['modal'];

    public array $form = [
        'rel_id'   => '',
        'rel_desc' => '',
    ];

    public function mount(): void
    {
        $this->registerAreas(['modal']);
    }

    // ─── Open Create ──────────────────────────────────────────────────────────
    #[On('master.agama.openCreate')]
    #[Authorize('master.agama.tambah')]
    public function openCreate(): void
    {
        $this->resetForm();
        $this->formMode   = 'create';
        $this->originalId = 0;
        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-agama-actions');
        $this->dispatch('focus-rel-id');
    }

    // ─── Open Edit ────────────────────────────────────────────────────────────
    #[On('master.agama.openEdit')]
    #[Authorize('master.agama.ubah')]
    public function openEdit(int $relId): void
    {
        $row = DB::table('rsmst_religions')->where('rel_id', $relId)->first();
        if (!$row) return;

        $this->resetForm();
        $this->formMode   = 'edit';
        $this->originalId = $relId;
        $this->form = [
            'rel_id'   => (string) $row->rel_id,
            'rel_desc' => (string) ($row->rel_desc ?? ''),
        ];

        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-agama-actions');
        $this->dispatch('focus-rel-desc');
    }

    // ─── Delete ───────────────────────────────────────────────────────────────
    #[On('master.agama.requestDelete')]
    #[Authorize('master.agama.hapus')]
    public function deleteAgama(int $relId): void
    {
        try {
            $deleted = DB::table('rsmst_religions')->where('rel_id', $relId)->delete();
            if ($deleted === 0) {
                $this->dispatch('toast', type: 'error', message: 'Data agama tidak ditemukan.');
                return;
            }

            $this->dispatch('toast', type: 'success', message: 'Agama berhasil dihapus.');
            $this->dispatch('master.agama.saved');
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'ORA-02292')) {
                $this->dispatch('toast', type: 'error', message: 'Agama tidak bisa dihapus karena masih dipakai di data pasien.');
                return;
            }
            throw $e;
        }
    }

    protected function rules(): array
    {
        return [
            'form.rel_id'   => $this->formMode === 'create'
                ? 'required|integer|min:1|max:99|unique:rsmst_religions,rel_id'
                : 'required|integer',
            'form.rel_desc' => 'required|string|max:15',
        ];
    }

    protected function messages(): array
    {
        return [
            'form.rel_id.required' => ':attribute wajib diisi.',
            'form.rel_id.integer'  => ':attribute harus berupa angka.',
            'form.rel_id.min'      => ':attribute minimal 1.',
            'form.rel_id.max'      => ':attribute maksimal 99.',
            'form.rel_id.unique'   => ':attribute sudah digunakan.',
            'form.rel_desc.required' => ':attribute wajib diisi.',
            'form.rel_desc.max'      => ':attribute maksimal 15 karakter.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'form.rel_id'   => 'ID Agama',
            'form.rel_desc' => 'Nama Agama',
        ];
    }

    // ─── Save ─────────────────────────────────────────────────────────────────
    public function save(): void
    {
        Gate::authorize($this->formMode === 'create' ? 'master.agama.tambah' : 'master.agama.ubah');

        $this->validate();

        $payload = ['rel_desc' => mb_strtoupper($this->form['rel_desc'])];

        if ($this->formMode === 'create') {
            DB::table('rsmst_religions')->insert(['rel_id' => (int) $this->form['rel_id'], ...$payload]);
        } else {
            DB::table('rsmst_religions')->where('rel_id', $this->originalId)->update($payload);
        }

        $this->dispatch('toast', type: 'success', message: 'Data agama berhasil disimpan.');
        $this->closeModal();
        $this->dispatch('master.agama.saved');
    }

    // ─── Close ────────────────────────────────────────────────────────────────
    public function closeModal(): void
    {
        $this->resetForm();
        $this->dispatch('close-modal', name: 'master-agama-actions');
        $this->resetVersion();
    }

    private function resetForm(): void
    {
        $this->form = ['rel_id' => '', 'rel_desc' => ''];
        $this->resetValidation();
    }
};
?>

<div>
    <x-modal name="master-agama-actions" size="full" height="full" focusable>
        <x-dirty-modal-content
            name="master-agama-actions"
            event="master.agama.saved"
            label="Agama"
            :wireKey="$this->renderKey('modal', [$formMode, $originalId])">

            {{-- HEADER --}}
            <x-modul-dokumen.header :judul="$formMode === 'edit' ? 'Ubah Data Agama' : 'Tambah Data Agama'"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                tutupAlpine="tryClose()">
                Lengkapi informasi agama pasien.
                <x-slot:badge>
                    <x-badge :variant="$formMode === 'edit' ? 'warning' : 'success'">
                        {{ $formMode === 'edit' ? 'Mode: Edit' : 'Mode: Tambah' }}
                    </x-badge>
                </x-slot:badge>
            </x-modul-dokumen.header>

            {{-- BODY --}}
            <div class="flex-1 px-4 py-4 bg-surface-soft dark:bg-gray-950/20" x-enter-chain
                 x-data
                 x-on:focus-rel-id.window="$nextTick(() => setTimeout(() => $refs.inputRelId?.focus(), 150))"
                 x-on:focus-rel-desc.window="$nextTick(() => setTimeout(() => $refs.inputRelDesc?.focus(), 150))">

                <x-border-form title="Data Agama">
                    <div class="space-y-4">
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                            <div>
                                <x-input-label value="ID Agama" />
                                <x-text-input wire:model.live="form.rel_id" x-ref="inputRelId"
                                    type="number" min="1" max="99"
                                    :disabled="$formMode === 'edit'"
                                    :error="$errors->has('form.rel_id')"
                                    class="w-full mt-1"
                                    x-on:keydown.enter.prevent="$refs.inputRelDesc?.focus()" />
                                <x-input-error :messages="$errors->get('form.rel_id')" class="mt-1" />
                            </div>
                            <div class="sm:col-span-2">
                                <x-input-label value="Nama Agama" />
                                <x-text-input wire:model.live="form.rel_desc" x-ref="inputRelDesc"
                                    maxlength="15"
                                    :error="$errors->has('form.rel_desc')"
                                    class="w-full mt-1 uppercase"
                                    x-on:keydown.enter.prevent="$wire.save()" />
                                <x-input-error :messages="$errors->get('form.rel_desc')" class="mt-1" />
                            </div>
                        </div>
                    </div>
                </x-border-form>
            </div>

            {{-- FOOTER --}}
            <div class="sticky bottom-0 z-10 px-6 py-4 mt-auto bg-surface-soft border-t border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex items-center justify-between gap-3">
                    <div class="text-xs text-muted dark:text-gray-400">
                        <kbd class="px-1.5 py-0.5 text-xs font-semibold bg-surface-card border border-hairline rounded dark:bg-gray-800 dark:border-gray-600">Enter</kbd>
                        <span class="mx-0.5">di field terakhir untuk simpan</span>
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
