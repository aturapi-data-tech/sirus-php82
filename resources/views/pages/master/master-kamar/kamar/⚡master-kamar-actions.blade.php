<?php
// Kamar: TAMBAH kamar baru (modal), status aktif, hapus.
// Ubah data kamar (nama, kelas, tarif, mapping Aplicares/SIRS/SATUSEHAT) TIDAK lewat modal lagi —
// langsung di layar detail kamar: kamar/⚡detail-kamar.blade.php.

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use App\Support\CakupanLocationKamar;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;

new class extends Component {
    use WithRenderVersioningTrait;

    public array  $renderVersions = [];
    protected array $renderAreas = ['modal'];

    public array $formKamar = [
        'room_id'         => '',
        'room_name'       => '',
        'bangsal_id'      => '',
        'class_id'        => '',
        'aplic_kodekelas' => '',
        'sirs_id_tt'      => '',
        'sirs_id_t_tt'    => '',
        'room_price'      => '0',
        'perawatan_price' => '0',
        'common_service'  => '0',
        'active_status'   => '1',
        'room_uuid'       => '', // UUID Location SATUSEHAT (lokasi Encounter RI)
    ];

    public array $kelasList = [];

    public function mount(): void
    {
        $this->registerAreas(['modal']);
        $this->kelasList = DB::table('rsmst_class')
            ->select('class_id', 'class_desc')
            ->orderBy('class_id')
            ->get()
            ->map(fn($r) => (array) $r)
            ->toArray();
    }

    // =========================================================
    // KAMAR
    // =========================================================

    #[On('master.kamar.openCreateKamar')]
    #[Authorize('master.kamar.tambah')]
    public function openCreateKamar(string $bangsalId): void
    {
        $this->resetAll();
        $this->formKamar['bangsal_id'] = $bangsalId;
        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-kamar-kamar');
        $this->dispatch('focus-room-id');
    }

    #[On('master.kamar.toggleActiveRoom')]
    #[Authorize('master.kamar.ubah')]
    public function toggleActiveRoom(string $roomId): void
    {
        $cur = (string) DB::table('rsmst_rooms')->where('room_id', $roomId)->value('active_status');
        $next = $cur === '1' ? '0' : '1';
        DB::table('rsmst_rooms')->where('room_id', $roomId)->update(['active_status' => $next]);
        $this->dispatch('toast', type: 'success',
            message: 'Status kamar → ' . ($next === '1' ? 'Aktif' : 'Non Aktif'));
        CakupanLocationKamar::lupakan();
        $this->dispatch('master.kamar.saved', entity: 'kamar');
    }

    #[On('master.kamar.deleteKamar')]
    #[Authorize('master.kamar.hapus')]
    public function deleteKamar(string $roomId): void
    {
        try {
            $hasBeds = DB::table('rsmst_beds')->where('room_id', $roomId)->exists();
            if ($hasBeds) {
                $this->dispatch('toast', type: 'error', message: 'Kamar tidak bisa dihapus karena masih memiliki bed.');
                return;
            }

            $inUse = DB::table('rstxn_rihdrs')->where('room_id', $roomId)->exists();
            if ($inUse) {
                $this->dispatch('toast', type: 'error', message: 'Kamar tidak bisa dihapus karena masih dipakai pada transaksi RI.');
                return;
            }

            $deleted = DB::table('rsmst_rooms')->where('room_id', $roomId)->delete();
            if ($deleted === 0) {
                $this->dispatch('toast', type: 'error', message: 'Data kamar tidak ditemukan.');
                return;
            }

            $this->dispatch('toast', type: 'success', message: 'Kamar berhasil dihapus.');
            CakupanLocationKamar::lupakan();
            $this->dispatch('master.kamar.saved', entity: 'kamar');
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'ORA-02292')) {
                $this->dispatch('toast', type: 'error', message: 'Kamar tidak bisa dihapus karena masih dipakai di data lain.');
                return;
            }
            throw $e;
        }
    }


    protected function rules(): array
    {
        return [
            'formKamar.room_id'         => 'required|string|max:5|unique:rsmst_rooms,room_id',
            'formKamar.room_name'       => 'required|string|max:25',
            'formKamar.bangsal_id'      => 'required|string',
            'formKamar.class_id'        => 'required',
            'formKamar.aplic_kodekelas' => 'nullable|string|max:10',
            'formKamar.sirs_id_tt'      => 'nullable|string|max:5',
            'formKamar.sirs_id_t_tt'    => 'nullable|string|max:20',
            'formKamar.room_price'      => 'nullable|integer|min:0',
            'formKamar.perawatan_price' => 'nullable|integer|min:0',
            'formKamar.common_service'  => 'nullable|integer|min:0',
            'formKamar.active_status'   => 'required|string|max:3',
            'formKamar.room_uuid'       => 'nullable|string|max:100',
        ];
    }

    protected function messages(): array
    {
        return [
            'formKamar.room_id.required' => ':attribute wajib diisi.',
            'formKamar.room_id.max' => ':attribute maksimal :max karakter.',
            'formKamar.room_id.unique' => ':attribute sudah dipakai.',
            'formKamar.room_name.required' => ':attribute wajib diisi.',
            'formKamar.room_name.max' => ':attribute maksimal :max karakter.',
            'formKamar.bangsal_id.required' => ':attribute wajib diisi.',
            'formKamar.class_id.required' => ':attribute wajib diisi.',
            'formKamar.active_status.required' => ':attribute wajib diisi.',
            'formKamar.active_status.max' => ':attribute maksimal :max karakter.',
            'formKamar.aplic_kodekelas.max' => ':attribute maksimal :max karakter.',
            'formKamar.sirs_id_tt.max' => ':attribute maksimal :max karakter.',
            'formKamar.sirs_id_t_tt.max' => ':attribute maksimal :max karakter.',
            'formKamar.room_uuid.max' => ':attribute maksimal :max karakter.',
            'formKamar.room_price.integer' => ':attribute harus angka bulat.',
            'formKamar.room_price.min' => ':attribute minimal :min.',
            'formKamar.perawatan_price.integer' => ':attribute harus angka bulat.',
            'formKamar.perawatan_price.min' => ':attribute minimal :min.',
            'formKamar.common_service.integer' => ':attribute harus angka bulat.',
            'formKamar.common_service.min' => ':attribute minimal :min.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formKamar.room_id'         => 'ID Kamar',
            'formKamar.room_name'       => 'Nama Kamar',
            'formKamar.bangsal_id'      => 'Bangsal',
            'formKamar.class_id'        => 'Kelas',
            'formKamar.aplic_kodekelas' => 'Kode Aplicares BPJS',
            'formKamar.sirs_id_tt'      => 'SIRS id_tt',
            'formKamar.sirs_id_t_tt'    => 'SIRS id_t_tt',
            'formKamar.room_price'      => 'Tarif Kamar',
            'formKamar.perawatan_price' => 'Tarif Perawatan',
            'formKamar.common_service'  => 'Pelayanan Umum',
            'formKamar.active_status'   => 'Status',
            'formKamar.room_uuid' => 'UUID kamar',
        ];
    }

    public function save(): void
    {
        Gate::authorize('master.kamar.tambah');

        $this->validate();

        $payload = [
            'room_name'       => $this->formKamar['room_name'],
            'bangsal_id'      => $this->formKamar['bangsal_id'],
            'class_id'        => (int) $this->formKamar['class_id'],
            'aplic_kodekelas' => $this->formKamar['aplic_kodekelas'] ?: null,
            'sirs_id_tt'      => $this->formKamar['sirs_id_tt'] ?: null,
            'sirs_id_t_tt'    => $this->formKamar['sirs_id_t_tt'] ?: null,
            'room_price'      => (int) ($this->formKamar['room_price'] ?: 0),
            'perawatan_price' => (int) ($this->formKamar['perawatan_price'] ?: 0),
            'common_service'  => (int) ($this->formKamar['common_service'] ?: 0),
            'active_status'   => $this->formKamar['active_status'],
            'room_uuid'       => $this->formKamar['room_uuid'] ?: null,
        ];

        DB::table('rsmst_rooms')->insert(['room_id' => $this->formKamar['room_id'], ...$payload]);

        $this->dispatch('toast', type: 'success', message: 'Data kamar berhasil disimpan.');
        $this->closeModal();
        CakupanLocationKamar::lupakan();
        $this->dispatch('master.kamar.saved', entity: 'kamar');
    }

    public function closeModal(): void
    {
        $this->resetAll();
        $this->dispatch('close-modal', name: 'master-kamar-kamar');
        $this->resetVersion();
    }

    private function resetAll(): void
    {
        $this->formKamar = ['room_id' => '', 'room_name' => '', 'bangsal_id' => '', 'class_id' => '', 'aplic_kodekelas' => '', 'sirs_id_tt' => '', 'sirs_id_t_tt' => '', 'room_price' => '0', 'perawatan_price' => '0', 'common_service' => '0', 'active_status' => '1', 'room_uuid' => ''];
        $this->resetValidation();
    }
};
?>

<div>
    <x-modal name="master-kamar-kamar" size="full" height="full" focusable>
        <x-dirty-modal-content
            name="master-kamar-kamar"
            event="master.kamar.saved"
            label="Kamar"
            :wireKey="$this->renderKey('modal', [])">

            {{-- HEADER --}}
            <x-modul-dokumen.header judul="Tambah Data Kamar"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                tutupAlpine="tryClose()">
                Lengkapi data berikut lalu klik Simpan.
                <x-slot:badge>
                    <x-badge variant="success">Mode: Tambah</x-badge>
                </x-slot:badge>
            </x-modul-dokumen.header>

            {{-- BODY --}}
            <div class="flex-1 px-4 py-4 bg-surface-soft dark:bg-gray-950/20" x-enter-chain>
                <div class="max-w-2xl"
                    x-data
                    x-on:focus-room-id.window="$nextTick(() => setTimeout(() => $refs.inputRoomId?.focus(), 150))">

                    <div class="p-5 space-y-5 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">

                            {{-- ── TAMBAH KAMAR: 1 kolom; mapping & UUID diisi nanti di layar detail kamar ── --}}
                            <div class="space-y-4">
                                <div class="grid grid-cols-2 gap-4">
                                    <div>
                                        <x-input-label value="ID Kamar" />
                                        <x-text-input wire:model.live="formKamar.room_id" x-ref="inputRoomId"
                                            maxlength="5" :error="$errors->has('formKamar.room_id')" class="w-full mt-1 uppercase"
                                            x-on:keydown.enter.prevent="$refs.inputRoomName?.focus()" />
                                        <x-input-error :messages="$errors->get('formKamar.room_id')" class="mt-1" />
                                    </div>
                                    <div>
                                        <x-input-label value="Status" />
                                        <x-select-input wire:model.live="formKamar.active_status" class="w-full mt-1">
                                            <option value="1">Aktif</option>
                                            <option value="0">Non Aktif</option>
                                        </x-select-input>
                                    </div>
                                </div>
                                <div>
                                    <x-input-label value="Nama Kamar" />
                                    <x-text-input wire:model.live="formKamar.room_name" x-ref="inputRoomName"
                                        maxlength="25" :error="$errors->has('formKamar.room_name')" class="w-full mt-1"
                                        x-on:keydown.enter.prevent="$refs.inputClassId?.focus()" />
                                    <x-input-error :messages="$errors->get('formKamar.room_name')" class="mt-1" />
                                </div>
                                <div>
                                    <x-input-label value="Kelas" />
                                    <x-select-input wire:model.live="formKamar.class_id" x-ref="inputClassId"
                                        :error="$errors->has('formKamar.class_id')" class="w-full mt-1">
                                        <option value="">— Pilih Kelas —</option>
                                        @foreach ($kelasList as $kelas)
                                            <option value="{{ $kelas['class_id'] }}">{{ $kelas['class_desc'] }}</option>
                                        @endforeach
                                    </x-select-input>
                                    <x-input-error :messages="$errors->get('formKamar.class_id')" class="mt-1" />
                                </div>
                                <div class="grid grid-cols-3 gap-3">
                                    <div>
                                        <x-input-label value="Tarif Kamar" />
                                        <x-text-input-number wire:model="formKamar.room_price" class="mt-1 w-full"
                                            x-ref="inputRoomPrice"
                                            x-on:keydown.enter.prevent="$refs.inputPerawatan?.focus()" />
                                        <x-input-error :messages="$errors->get('formKamar.room_price')" class="mt-1" />
                                    </div>
                                    <div>
                                        <x-input-label value="Tarif Perawatan" />
                                        <x-text-input-number wire:model="formKamar.perawatan_price" class="mt-1 w-full"
                                            x-ref="inputPerawatan"
                                            x-on:keydown.enter.prevent="$refs.inputCommon?.focus()" />
                                        <x-input-error :messages="$errors->get('formKamar.perawatan_price')" class="mt-1" />
                                    </div>
                                    <div>
                                        <x-input-label value="Pelayanan Umum" />
                                        <x-text-input-number wire:model="formKamar.common_service" class="mt-1 w-full"
                                            x-ref="inputCommon"
                                            x-on:keydown.enter.prevent="$el.blur(); $wire.save()" />
                                        <x-input-error :messages="$errors->get('formKamar.common_service')" class="mt-1" />
                                    </div>
                                </div>
                            </div>

                    </div>
                </div>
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
