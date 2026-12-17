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
    public string $formMode      = 'create';
    public array  $renderVersions = [];
    protected array $renderAreas = ['modal'];

    public array $formBangsal = [
        'bangsal_id'   => '',
        'bangsal_name' => '',
        'sl_codefrom'  => '',
        'bangsal_seq'  => '',
        'bed_bangsal'  => '',
    ];

    public function mount(): void
    {
        $this->registerAreas(['modal']);
    }

    // =========================================================
    // BANGSAL
    // =========================================================

    #[On('master.kamar.openCreateBangsal')]
    #[Authorize('master.kamar.tambah')]
    public function openCreateBangsal(): void
    {
        $this->resetAll();
        $this->formMode = 'create';
        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-kamar-bangsal');
        $this->dispatch('focus-bangsal-id');
    }

    #[On('master.kamar.openEditBangsal')]
    #[Authorize('master.kamar.ubah')]
    public function openEditBangsal(string $bangsalId): void
    {
        $row = DB::table('rsmst_bangsals')->where('bangsal_id', $bangsalId)->first();
        if (! $row) {
            return;
        }

        $this->resetAll();
        $this->formMode   = 'edit';
        $this->formBangsal = [
            'bangsal_id'   => (string) $row->bangsal_id,
            'bangsal_name' => (string) ($row->bangsal_name ?? ''),
            'sl_codefrom'  => (string) ($row->sl_codefrom ?? ''),
            'bangsal_seq'  => (string) ($row->bangsal_seq ?? ''),
            'bed_bangsal'  => (string) ($row->bed_bangsal ?? ''),
        ];

        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-kamar-bangsal');
        $this->dispatch('focus-bangsal-name');
    }

    #[On('master.kamar.deleteBangsal')]
    #[Authorize('master.kamar.hapus')]
    public function deleteBangsal(string $bangsalId): void
    {
        try {
            $hasRooms = DB::table('rsmst_rooms')->where('bangsal_id', $bangsalId)->exists();
            if ($hasRooms) {
                $this->dispatch('toast', type: 'error', message: 'Bangsal tidak bisa dihapus karena masih memiliki kamar.');
                return;
            }

            $deleted = DB::table('rsmst_bangsals')->where('bangsal_id', $bangsalId)->delete();
            if ($deleted === 0) {
                $this->dispatch('toast', type: 'error', message: 'Data bangsal tidak ditemukan.');
                return;
            }

            $this->dispatch('toast', type: 'success', message: 'Bangsal berhasil dihapus.');
            $this->dispatch('master.kamar.saved', entity: 'bangsal');
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'ORA-02292')) {
                $this->dispatch('toast', type: 'error', message: 'Bangsal tidak bisa dihapus karena masih dipakai di data lain.');
                return;
            }
            throw $e;
        }
    }


    /**
     * Celah ID record: kunci record tak boleh diubah dari klien — `save()` memakainya sebagai
     * WHERE update, jadi mengubahnya = menulis ke record LAIN. Array publik bisa diubah klien
     * di path mana pun walau tak ada inputnya, jadi dijaga di sini.
     *  - kunci saat edit ('bangsal_id'): ditolak bila bukan mode create (inputnya disabled saat edit)
     *  - kunci isian server (—): selalu ditolak
     */
    public function updatingFormBangsal($value, ?string $key = null): void
    {
        $kunciEdit = ['bangsal_id'];
        $kunciServer = [];
        $dijaga = $this->formMode === 'create' ? $kunciServer : [...$kunciEdit, ...$kunciServer];
        if ($key === null) {
            // seluruh array diganti dari klien: tolak bila nilai kunci berubah
            foreach ($dijaga as $k) {
                abort_if((string) (($value[$k] ?? '')) !== (string) ($this->formBangsal[$k] ?? ''), 403, 'Kunci record tidak boleh diubah.');
            }
            return;
        }
        abort_if(in_array(explode('.', $key)[0], $dijaga, true), 403, 'Kunci record tidak boleh diubah.');
    }

    protected function rules(): array
    {
        return [
            'formBangsal.bangsal_id'   => $this->formMode === 'create' ? 'required|string|max:5|unique:rsmst_bangsals,bangsal_id' : 'required|string|max:5',
            'formBangsal.bangsal_name' => 'required|string|max:25',
            'formBangsal.sl_codefrom'  => 'nullable|string|max:3',
            'formBangsal.bangsal_seq'  => 'nullable|integer|min:0',
            'formBangsal.bed_bangsal'  => 'nullable|integer|min:0',
        ];
    }

    protected function messages(): array
    {
        return [
            'formBangsal.bangsal_id.required' => ':attribute wajib diisi.',
            'formBangsal.bangsal_id.max' => ':attribute maksimal :max karakter.',
            'formBangsal.bangsal_id.unique' => ':attribute sudah dipakai.',
            'formBangsal.bangsal_name.required' => ':attribute wajib diisi.',
            'formBangsal.bangsal_name.max' => ':attribute maksimal :max karakter.',
            'formBangsal.sl_codefrom.max' => ':attribute maksimal :max karakter.',
            'formBangsal.bangsal_seq.integer' => ':attribute harus angka bulat.',
            'formBangsal.bangsal_seq.min' => ':attribute minimal :min.',
            'formBangsal.bed_bangsal.integer' => ':attribute harus angka bulat.',
            'formBangsal.bed_bangsal.min' => ':attribute minimal :min.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formBangsal.bangsal_id'   => 'ID Bangsal',
            'formBangsal.bangsal_name' => 'Nama Bangsal',
            'formBangsal.sl_codefrom'  => 'Kode SL',
            'formBangsal.bangsal_seq'  => 'Urutan',
            'formBangsal.bed_bangsal'  => 'Bed Bangsal',
        ];
    }

    public function save(): void
    {
        Gate::authorize($this->formMode === 'create' ? 'master.kamar.tambah' : 'master.kamar.ubah');

        $this->validate();

        $payload = [
            'bangsal_name' => $this->formBangsal['bangsal_name'],
            'sl_codefrom'  => $this->formBangsal['sl_codefrom'] ?: null,
            'bangsal_seq'  => $this->formBangsal['bangsal_seq'] !== '' ? (int) $this->formBangsal['bangsal_seq'] : null,
            'bed_bangsal'  => $this->formBangsal['bed_bangsal'] !== '' ? (int) $this->formBangsal['bed_bangsal'] : null,
        ];

        if ($this->formMode === 'create') {
            DB::table('rsmst_bangsals')->insert(['bangsal_id' => $this->formBangsal['bangsal_id'], ...$payload]);
        } else {
            DB::table('rsmst_bangsals')->where('bangsal_id', $this->formBangsal['bangsal_id'])->update($payload);
        }

        $this->dispatch('toast', type: 'success', message: 'Data bangsal berhasil disimpan.');
        $this->closeModal();
        $this->dispatch('master.kamar.saved', entity: 'bangsal');
    }

    public function closeModal(): void
    {
        $this->resetAll();
        $this->dispatch('close-modal', name: 'master-kamar-bangsal');
        $this->resetVersion();
    }

    private function resetAll(): void
    {
        $this->formBangsal = ['bangsal_id' => '', 'bangsal_name' => '', 'sl_codefrom' => '', 'bangsal_seq' => '', 'bed_bangsal' => ''];
        $this->resetValidation();
    }
};
?>

<div>
    <x-modal name="master-kamar-bangsal" size="md" height="auto" focusable>
        <x-dirty-modal-content
            name="master-kamar-bangsal"
            event="master.kamar.saved"
            label="Bangsal"
            :wireKey="$this->renderKey('modal', [$formMode])"
            wrapperClass="flex flex-col min-h-0">

            {{-- HEADER --}}
            <x-modul-dokumen.header :judul="$formMode === 'edit' ? 'Ubah Data Bangsal' : 'Tambah Data Bangsal'"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                tutupAlpine="tryClose()">
                Lengkapi data berikut lalu klik Simpan.
                <x-slot:badge>
                    <x-badge :variant="$formMode === 'edit' ? 'warning' : 'success'">
                        {{ $formMode === 'edit' ? 'Mode: Edit' : 'Mode: Tambah' }}
                    </x-badge>
                </x-slot:badge>
            </x-modul-dokumen.header>

            {{-- BODY --}}
            <div class="flex-1 px-4 py-4 bg-surface-soft dark:bg-gray-950/20" x-enter-chain>
                <x-border-form title="Data Bangsal" class="max-w-xl"
                    x-data
                    x-on:focus-bangsal-id.window="$nextTick(() => setTimeout(() => $refs.inputBangsalId?.focus(), 150))"
                    x-on:focus-bangsal-name.window="$nextTick(() => setTimeout(() => $refs.inputBangsalName?.focus(), 150))">
                    <div class="space-y-5">
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <x-input-label value="ID Bangsal" />
                                <x-text-input wire:model.live="formBangsal.bangsal_id" x-ref="inputBangsalId"
                                    :disabled="$formMode === 'edit'" maxlength="5" :error="$errors->has('formBangsal.bangsal_id')"
                                    class="w-full mt-1 uppercase"
                                    x-on:keydown.enter.prevent="$refs.inputBangsalName?.focus()" />
                                <x-input-error :messages="$errors->get('formBangsal.bangsal_id')" class="mt-1" />
                            </div>
                            <div>
                                <x-input-label value="Urutan (Seq)" />
                                <x-text-input wire:model.live="formBangsal.bangsal_seq" type="number" min="0"
                                    :error="$errors->has('formBangsal.bangsal_seq')" class="w-full mt-1" />
                                <x-input-error :messages="$errors->get('formBangsal.bangsal_seq')" class="mt-1" />
                            </div>
                        </div>

                        <div>
                            <x-input-label value="Nama Bangsal" />
                            <x-text-input wire:model.live="formBangsal.bangsal_name" x-ref="inputBangsalName"
                                maxlength="25" :error="$errors->has('formBangsal.bangsal_name')" class="w-full mt-1"
                                x-on:keydown.enter.prevent="$refs.inputSlCode?.focus()" />
                            <x-input-error :messages="$errors->get('formBangsal.bangsal_name')" class="mt-1" />
                        </div>

                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <x-input-label value="Kode SL" />
                                <x-text-input wire:model.live="formBangsal.sl_codefrom" x-ref="inputSlCode"
                                    maxlength="3" :error="$errors->has('formBangsal.sl_codefrom')" class="w-full mt-1 uppercase"
                                    x-on:keydown.enter.prevent="$refs.inputBedBangsal?.focus()" />
                                <x-input-error :messages="$errors->get('formBangsal.sl_codefrom')" class="mt-1" />
                            </div>
                            <div>
                                <x-input-label value="Bed Bangsal" />
                                <x-text-input wire:model.live="formBangsal.bed_bangsal" x-ref="inputBedBangsal"
                                    type="number" min="0" :error="$errors->has('formBangsal.bed_bangsal')" class="w-full mt-1"
                                    x-on:keydown.enter.prevent="$wire.save()" />
                                <x-input-error :messages="$errors->get('formBangsal.bed_bangsal')" class="mt-1" />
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
                        <span class="mx-0.5">untuk berpindah field,</span>
                        <kbd class="px-1.5 py-0.5 text-xs font-semibold bg-surface-card border border-hairline rounded dark:bg-gray-800 dark:border-gray-600">Enter</kbd>
                        <span class="hidden sm:inline"> di field terakhir untuk simpan</span>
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
