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

    public array $formBed = [
        'bed_no'   => '',
        'bed_desc' => '',
        'room_id'  => '',
    ];

    public function mount(): void
    {
        $this->registerAreas(['modal']);
    }

    // =========================================================
    // BED
    // =========================================================

    #[On('master.kamar.openCreateBed')]
    #[Authorize('master.kamar.tambah')]
    public function openCreateBed(string $roomId): void
    {
        $this->resetAll();
        $this->formMode          = 'create';
        $this->formBed['room_id'] = $roomId;
        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-kamar-bed');
        $this->dispatch('focus-bed-no');
    }

    #[On('master.kamar.openEditBed')]
    #[Authorize('master.kamar.ubah')]
    public function openEditBed(string $bedNo, string $roomId): void
    {
        $row = DB::table('rsmst_beds')->where('bed_no', $bedNo)->where('room_id', $roomId)->first();
        if (! $row) {
            return;
        }

        $this->resetAll();
        $this->formMode = 'edit';
        $this->formBed  = [
            'bed_no'   => (string) $row->bed_no,
            'bed_desc' => (string) ($row->bed_desc ?? ''),
            'room_id'  => (string) $row->room_id,
        ];

        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-kamar-bed');
        $this->dispatch('focus-bed-desc');
    }

    #[On('master.kamar.deleteBed')]
    #[Authorize('master.kamar.hapus')]
    public function deleteBed(string $bedNo, string $roomId): void
    {
        try {
            $deleted = DB::table('rsmst_beds')->where('bed_no', $bedNo)->where('room_id', $roomId)->delete();

            if ($deleted === 0) {
                $this->dispatch('toast', type: 'error', message: 'Data bed tidak ditemukan.');
                return;
            }

            $this->dispatch('toast', type: 'success', message: 'Bed berhasil dihapus.');
            $this->dispatch('master.kamar.saved', entity: 'bed', roomId: $roomId);
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'ORA-02292')) {
                $this->dispatch('toast', type: 'error', message: 'Bed tidak bisa dihapus karena masih dipakai di data lain.');
                return;
            }
            throw $e;
        }
    }


    /**
     * Celah ID record: kunci record tak boleh diubah dari klien — `save()` memakainya sebagai
     * WHERE update, jadi mengubahnya = menulis ke record LAIN. Array publik bisa diubah klien
     * di path mana pun walau tak ada inputnya, jadi dijaga di sini.
     *  - kunci saat edit ('bed_no'): ditolak bila bukan mode create (inputnya disabled saat edit)
     *  - kunci isian server ('room_id'): selalu ditolak
     */
    public function updatingFormBed($value, ?string $key = null): void
    {
        $kunciEdit = ['bed_no'];
        $kunciServer = ['room_id'];
        $dijaga = $this->formMode === 'create' ? $kunciServer : [...$kunciEdit, ...$kunciServer];
        if ($key === null) {
            // seluruh array diganti dari klien: tolak bila nilai kunci berubah
            foreach ($dijaga as $k) {
                abort_if((string) (($value[$k] ?? '')) !== (string) ($this->formBed[$k] ?? ''), 403, 'Kunci record tidak boleh diubah.');
            }
            return;
        }
        abort_if(in_array(explode('.', $key)[0], $dijaga, true), 403, 'Kunci record tidak boleh diubah.');
    }

    protected function rules(): array
    {
        return [
            'formBed.bed_no'   => 'required|string|max:5',
            'formBed.bed_desc' => 'nullable|string|max:50',
            'formBed.room_id'  => 'required|string',
        ];
    }

    protected function messages(): array
    {
        return [
            'formBed.bed_no.required' => ':attribute wajib diisi.',
            'formBed.bed_no.max' => ':attribute maksimal :max karakter.',
            'formBed.room_id.required' => ':attribute wajib diisi.',
            'formBed.bed_desc.max' => ':attribute maksimal :max karakter.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formBed.bed_no'   => 'No Bed',
            'formBed.bed_desc' => 'Keterangan Bed',
            'formBed.room_id'  => 'Kamar',
        ];
    }

    public function save(): void
    {
        Gate::authorize($this->formMode === 'create' ? 'master.kamar.tambah' : 'master.kamar.ubah');

        $this->validate();

        if ($this->formMode === 'create') {
            $exists = DB::table('rsmst_beds')
                ->where('bed_no', $this->formBed['bed_no'])
                ->where('room_id', $this->formBed['room_id'])
                ->exists();

            if ($exists) {
                $this->addError('formBed.bed_no', 'No Bed sudah ada di kamar ini.');
                return;
            }

            DB::table('rsmst_beds')->insert([
                'bed_no'   => $this->formBed['bed_no'],
                'bed_desc' => $this->formBed['bed_desc'] ?: null,
                'room_id'  => $this->formBed['room_id'],
            ]);
        } else {
            DB::table('rsmst_beds')
                ->where('bed_no', $this->formBed['bed_no'])
                ->where('room_id', $this->formBed['room_id'])
                ->update(['bed_desc' => $this->formBed['bed_desc'] ?: null]);
        }

        $roomId = $this->formBed['room_id'];

        $this->dispatch('toast', type: 'success', message: 'Data bed berhasil disimpan.');
        $this->closeModal();
        $this->dispatch('master.kamar.saved', entity: 'bed', roomId: $roomId);
    }

    public function closeModal(): void
    {
        $this->resetAll();
        $this->dispatch('close-modal', name: 'master-kamar-bed');
        $this->resetVersion();
    }

    private function resetAll(): void
    {
        $this->formBed = ['bed_no' => '', 'bed_desc' => '', 'room_id' => ''];
        $this->resetValidation();
    }
};
?>

<div>
    <x-modal name="master-kamar-bed" size="md" height="auto" focusable>
        <x-dirty-modal-content
            name="master-kamar-bed"
            event="master.kamar.saved"
            label="Tempat Tidur"
            :wireKey="$this->renderKey('modal', [$formMode])"
            wrapperClass="flex flex-col min-h-0">

            {{-- HEADER --}}
            <x-modul-dokumen.header :judul="$formMode === 'edit' ? 'Ubah Data Bed' : 'Tambah Data Bed'"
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
                <x-border-form title="Data Bed" class="max-w-xl"
                    x-data
                    x-on:focus-bed-no.window="$nextTick(() => setTimeout(() => $refs.inputBedNo?.focus(), 150))"
                    x-on:focus-bed-desc.window="$nextTick(() => setTimeout(() => $refs.inputBedDesc?.focus(), 150))">
                    <div class="space-y-5">
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <x-input-label value="No Bed" />
                                <x-text-input wire:model.live="formBed.bed_no" x-ref="inputBedNo"
                                    :disabled="$formMode === 'edit'" maxlength="5" :error="$errors->has('formBed.bed_no')"
                                    class="w-full mt-1 uppercase"
                                    x-on:keydown.enter.prevent="$refs.inputBedDesc?.focus()" />
                                <x-input-error :messages="$errors->get('formBed.bed_no')" class="mt-1" />
                            </div>
                            <div>
                                <x-input-label value="Kamar" />
                                <x-text-input :value="$formBed['room_id']" disabled
                                    class="w-full mt-1 bg-gray-50 dark:bg-gray-800" />
                            </div>
                        </div>

                        <div>
                            <x-input-label value="Keterangan Bed" />
                            <x-text-input wire:model.live="formBed.bed_desc" x-ref="inputBedDesc" maxlength="50"
                                :error="$errors->has('formBed.bed_desc')" class="w-full mt-1"
                                x-on:keydown.enter.prevent="$wire.save()" />
                            <p class="mt-1 text-[11px] text-gray-500 dark:text-gray-400">Opsional — misal: "Bed A", "Bed Pojok", dll.</p>
                            <x-input-error :messages="$errors->get('formBed.bed_desc')" class="mt-1" />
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
