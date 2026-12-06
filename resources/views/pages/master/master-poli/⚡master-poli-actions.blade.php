<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Locked;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use App\Support\CakupanLocationPoli;

// Deklarasi Render Versioning Trait //
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
// Registrasi Location SATUSEHAT (mendaftarkan poli → poli_uuid; dipakai Encounter UGD/RJ).
use App\Http\Traits\SATUSEHAT\LocationTrait;

new class extends Component {
    use WithRenderVersioningTrait, LocationTrait;
    #[Locked]
    public string $formMode = 'create'; // create|edit
    public string $originalPoliId = '';
    public array $renderVersions = [];
    protected array $renderAreas = ['modal']; // ← area ini tidak untuk poli

    // Array dengan struktur yang diminta
    public array $formPoli = [
        'poliId' => '',
        'poliName' => '',
        'bpjsPoliCode' => null,
        'poliUuid' => null,
        'isSpecialist' => '0',
    ];

    #[On('master.poli.openCreate')]
    #[Authorize('master.poli.tambah')]
    public function openCreate(): void
    {
        $this->resetFormFields();
        $this->formMode = 'create';
        $this->originalPoliId = '';
        $this->resetValidation();
        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-poli-actions');
        $this->dispatch('focus-poli-id'); // ← ID Dokter kosong saat create
    }

    #[On('master.poli.openEdit')]
    #[Authorize('master.poli.ubah')]
    public function openEdit(string $poliId): void
    {
        $row = DB::table('rsmst_polis')->where('poli_id', $poliId)->first();
        if (!$row) {
            return;
        }

        $this->resetFormFields();
        $this->formMode = 'edit';
        $this->originalPoliId = $poliId;

        $this->fillFormFromRow($row);

        $this->incrementVersion('modal');

        $this->dispatch('open-modal', name: 'master-poli-actions');
        $this->dispatch('focus-poli-name'); // ← ID sudah ada saat edit, langsung ke nama
    }

    protected function resetFormFields(): void
    {
        $this->formPoli = [
            'poliId' => '',
            'poliName' => '',
            'bpjsPoliCode' => null,
            'poliUuid' => null,
            'isSpecialist' => '0',
        ];

        $this->resetValidation();
    }

    protected function fillFormFromRow(object $row): void
    {
        $this->formPoli = [
            'poliId' => (string) $row->poli_id,
            'poliName' => (string) ($row->poli_desc ?? ''),
            'bpjsPoliCode' => $row->kd_poli_bpjs,
            'poliUuid' => $row->poli_uuid,
            'isSpecialist' => (string) ($row->spesialis_status ?? '0'),
        ];
    }

    protected function rules(): array
    {
        return [
            'formPoli.poliId' => $this->formMode === 'create' ? 'required|numeric|unique:rsmst_polis,poli_id' : 'required|numeric|unique:rsmst_polis,poli_id,' . $this->formPoli['poliId'] . ',poli_id',

            'formPoli.poliName' => 'required|string|max:255',
            'formPoli.bpjsPoliCode' => 'nullable|string|max:50',
            'formPoli.poliUuid' => 'nullable|string|max:100',
            'formPoli.isSpecialist' => 'required|in:0,1',
        ];
    }

    protected function messages(): array
    {
        return [
            'formPoli.poliId.required' => ':attribute wajib diisi.',
            'formPoli.poliId.numeric' => ':attribute harus berupa angka.',
            'formPoli.poliId.unique' => ':attribute sudah digunakan, silakan pilih ID lain.',

            'formPoli.poliName.required' => ':attribute wajib diisi.',
            'formPoli.poliName.max' => ':attribute maksimal :max karakter.',

            'formPoli.bpjsPoliCode.max' => ':attribute maksimal :max karakter.',

            'formPoli.poliUuid.max' => ':attribute maksimal :max karakter.',

            'formPoli.isSpecialist.required' => ':attribute wajib dipilih.',
            'formPoli.isSpecialist.in' => ':attribute tidak valid.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formPoli.poliId' => 'ID Poli',
            'formPoli.poliName' => 'Nama Poli',
            'formPoli.bpjsPoliCode' => 'Kode Poli BPJS',
            'formPoli.poliUuid' => 'UUID Poli',
            'formPoli.isSpecialist' => 'Status Poli',
        ];
    }


    /**
     * Celah ID record: kunci record tak boleh diubah dari klien — `save()` memakainya sebagai
     * WHERE update, jadi mengubahnya = menulis ke record LAIN. Array publik bisa diubah klien
     * di path mana pun walau tak ada inputnya, jadi dijaga di sini.
     *  - kunci saat edit ('poliId'): ditolak bila bukan mode create (inputnya disabled saat edit)
     *  - kunci isian server (—): selalu ditolak
     */
    public function updatingFormPoli($value, ?string $key = null): void
    {
        $kunciEdit = ['poliId'];
        $kunciServer = [];
        $dijaga = $this->formMode === 'create' ? $kunciServer : [...$kunciEdit, ...$kunciServer];
        if ($key === null) {
            // seluruh array diganti dari klien: tolak bila nilai kunci berubah
            foreach ($dijaga as $k) {
                abort_if((string) (($value[$k] ?? '')) !== (string) ($this->formPoli[$k] ?? ''), 403, 'Kunci record tidak boleh diubah.');
            }
            return;
        }
        abort_if(in_array(explode('.', $key)[0], $dijaga, true), 403, 'Kunci record tidak boleh diubah.');
    }

    public function save(): void
    {
        Gate::authorize($this->formMode === 'create' ? 'master.poli.tambah' : 'master.poli.ubah');

        $this->validate();

        $payload = [
            'poli_desc' => $this->formPoli['poliName'],
            'kd_poli_bpjs' => $this->formPoli['bpjsPoliCode'],
            'poli_uuid' => $this->formPoli['poliUuid'],
            'spesialis_status' => $this->formPoli['isSpecialist'],
        ];

        if ($this->formMode === 'create') {
            DB::table('rsmst_polis')->insert([
                'poli_id' => $this->formPoli['poliId'],
                ...$payload,
            ]);
        } else {
            DB::table('rsmst_polis')->where('poli_id', $this->formPoli['poliId'])->update($payload);
        }

        $this->dispatch('toast', type: 'success', message: 'Data poli berhasil disimpan.');
        $this->closeModal();

        CakupanLocationPoli::lupakan();
        $this->dispatch('master.poli.saved');
    }

    /**
     * Daftarkan poli sebagai Location di SATUSEHAT → dapat poli_uuid.
     * Idempoten: cari dulu by identifier (poli_id); kalau belum ada baru createLocation.
     * Untuk poli UGD/IGD, poli_uuid ini dipakai sebagai lokasi Encounter UGD.
     */
    #[Authorize('master.poli.ubah')]
    public function daftarkanUuidPoli(): void
    {
        $poliId = trim((string) ($this->formPoli['poliId'] ?? ''));
        $poliName = trim((string) ($this->formPoli['poliName'] ?? ''));

        if ($poliId === '' || $poliName === '') {
            $this->dispatch('toast', type: 'warning', message: 'Isi Poli ID & Nama Poli dulu sebelum daftarkan UUID.');
            return;
        }

        try {
            $this->initializeSatuSehat();
            $orgId = $this->organizationId ?: config('satusehat.organization_id');

            // 1. Cari Location existing (idempoten) by identifier bisnis = poli_id.
            $search = $this->searchLocation(['identifier' => "http://sys-ids.kemkes.go.id/location/{$orgId}|{$poliId}"]);
            $foundUuid = collect($search['entry'] ?? [])->pluck('resource.id')->first();

            $uuid = $foundUuid;
            if (empty($uuid)) {
                // 2. Belum ada → buat Location baru.
                $res = $this->createLocation([
                    'name' => $poliName,
                    'description' => 'Poli ' . $poliName,
                    'identifier' => $poliId,
                    'physical_type_code' => 'ro',
                    'physical_type_display' => 'Room',
                    'organization_id' => $orgId,
                ]);
                $uuid = $res['id'] ?? null;
            }

            if (empty($uuid)) {
                $this->dispatch('toast', type: 'error', message: 'Gagal mendapatkan UUID Location dari SATUSEHAT.');
                return;
            }

            // 3. Set ke form; kalau poli sudah tersimpan (edit) langsung persist ke DB.
            $this->formPoli['poliUuid'] = $uuid;
            if ($this->formMode === 'edit') {
                DB::table('rsmst_polis')->where('poli_id', $poliId)->update(['poli_uuid' => $uuid]);
            }

            $this->dispatch('toast', type: 'success',
                message: ($foundUuid ? 'UUID Location ditemukan' : 'Location baru dibuat') . ": {$uuid}");
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Daftar UUID Poli gagal: ' . $e->getMessage());
        }
    }

    public function closeModal(): void
    {
        $this->resetFormFields();
        $this->dispatch('close-modal', name: 'master-poli-actions');
        $this->resetVersion();
    }

    #[On('master.poli.requestDelete')]
    #[Authorize('master.poli.hapus')]
    public function deleteFromGrid(string $poliId): void
    {
        try {
            $isUsed = DB::table('rstxn_rjhdrs')->where('poli_id', $poliId)->exists();

            if ($isUsed) {
                $this->dispatch('toast', type: 'error', message: 'Data poli sudah dipakai pada transaksi Rawat Jalan.');
                return;
            }

            $deleted = DB::table('rsmst_polis')->where('poli_id', $poliId)->delete();

            if ($deleted === 0) {
                $this->dispatch('toast', type: 'error', message: 'Data poli tidak ditemukan.');
                return;
            }

            $this->dispatch('toast', type: 'success', message: 'Data poli berhasil dihapus.');
            CakupanLocationPoli::lupakan();
            $this->dispatch('master.poli.saved');
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'ORA-02292')) {
                $this->dispatch('toast', type: 'error', message: 'Poli tidak bisa dihapus karena masih dipakai di data lain.');
                return;
            }

            throw $e;
        }
    }

    public function mount(): void
    {
        $this->registerAreas(['modal']);
    }
};
?>

<div>
    <x-modal name="master-poli-actions" size="full" height="full" focusable>
        <x-dirty-modal-content
            name="master-poli-actions"
            event="master.poli.saved"
            label="Poli"
            :wireKey="$this->renderKey('modal', [$formMode, $originalPoliId])">

            {{-- HEADER --}}
            <x-modul-dokumen.header
                :judul="$formMode === 'edit' ? 'Ubah Data Poli' : 'Tambah Data Poli'"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                tutupAlpine="tryClose()">
                Lengkapi informasi poli untuk kebutuhan aplikasi.
                <x-slot:badge>
                    <x-badge :variant="$formMode === 'edit' ? 'warning' : 'success'">
                        {{ $formMode === 'edit' ? 'Mode: Edit' : 'Mode: Tambah' }}
                    </x-badge>
                </x-slot:badge>
            </x-modul-dokumen.header>

            {{-- BODY --}}
            <div class="flex-1 px-4 py-4 bg-surface-soft dark:bg-gray-950/20" x-enter-chain>
                <div class="max-w-4xl">
                    {{-- x-data: tangkap focus event dari PHP --}}
                    <x-border-form title="Data Poli"
                        x-data
                        x-on:focus-poli-id.window="$nextTick(() => setTimeout(() => $refs.inputPoliId?.focus(), 150))"
                        x-on:focus-poli-name.window="$nextTick(() => setTimeout(() => $refs.inputPoliName?.focus(), 150))">
                        <div class="space-y-5">
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">

                                {{-- Poli ID --}}
                                <div>
                                    <x-input-label value="Poli ID" />
                                    <x-text-input wire:model.live="formPoli.poliId" x-ref="inputPoliId"
                                        :disabled="$formMode === 'edit'" :error="$errors->has('formPoli.poliId')"
                                        class="w-full mt-1" x-on:keydown.enter.prevent="$refs.inputPoliName?.focus()" />
                                    <x-input-error :messages="$errors->get('formPoli.poliId')" class="mt-1" />
                                </div>

                                {{-- Status --}}
                                <div>
                                    <x-input-label value="Status" />
                                    <x-select-input wire:model.live="formPoli.isSpecialist"
                                        :error="$errors->has('formPoli.isSpecialist')" class="w-full mt-1">
                                        <option value="0">Non Spesialis</option>
                                        <option value="1">Spesialis</option>
                                    </x-select-input>
                                    <x-input-error :messages="$errors->get('formPoli.isSpecialist')" class="mt-1" />
                                </div>
                            </div>

                            {{-- Nama Poli --}}
                            <div>
                                <x-input-label value="Nama Poli" />
                                <x-text-input wire:model.live="formPoli.poliName" x-ref="inputPoliName"
                                    :error="$errors->has('formPoli.poliName')" class="w-full mt-1"
                                    x-on:keydown.enter.prevent="$refs.inputBpjsPoliCode?.focus()" />
                                <x-input-error :messages="$errors->get('formPoli.poliName')" class="mt-1" />
                            </div>

                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                {{-- Kode BPJS --}}
                                <div>
                                    <x-input-label value="Kode Poli BPJS" />
                                    <x-text-input wire:model.live="formPoli.bpjsPoliCode" x-ref="inputBpjsPoliCode"
                                        :error="$errors->has('formPoli.bpjsPoliCode')" class="w-full mt-1"
                                        x-on:keydown.enter.prevent="$refs.inputPoliUuid?.focus()" />
                                    <p class="mt-1 text-[11px] text-gray-500 dark:text-gray-400">
                                        Opsional — isi jika poli terhubung ke referensi BPJS.
                                    </p>
                                    <x-input-error :messages="$errors->get('formPoli.bpjsPoliCode')" class="mt-1" />
                                </div>

                                {{-- UUID (Location SATUSEHAT) --}}
                                <div>
                                    <x-input-label value="UUID" />
                                    <div class="flex items-start gap-2 mt-1">
                                        <x-text-input wire:model.live="formPoli.poliUuid" x-ref="inputPoliUuid"
                                            :error="$errors->has('formPoli.poliUuid')" class="flex-1"
                                            placeholder="Klik Daftarkan untuk ambil dari SATUSEHAT"
                                            x-on:keydown.enter.prevent="$wire.save()" />
                                        <x-primary-button type="button"
                                            wire:click.prevent="daftarkanUuidPoli"
                                            wire:loading.attr="disabled" wire:target="daftarkanUuidPoli"
                                            title="Daftarkan poli sebagai Location SATUSEHAT (khususnya poli UGD/IGD)"
                                            class="!px-3 shrink-0 !bg-teal-600 hover:!bg-teal-700">
                                            <span wire:loading.remove wire:target="daftarkanUuidPoli" class="inline-flex items-center gap-2"><x-ikon nama="setujui" /> Daftarkan UUID</span>
                                            <span wire:loading wire:target="daftarkanUuidPoli"><x-loading /></span>
                                        </x-primary-button>
                                    </div>
                                    <p class="mt-1 text-[11px] text-gray-500 dark:text-gray-400">
                                        Opsional — daftarkan poli sebagai <span class="font-mono">Location</span> di SATUSEHAT.
                                        Wajib untuk poli <span class="font-semibold">UGD/IGD</span> agar Encounter UGD bisa dikirim.
                                    </p>
                                    <x-input-error :messages="$errors->get('formPoli.poliUuid')" class="mt-1" />
                                </div>
                            </div>

                        </div>
                    </x-border-form>
                </div>
            </div>

            {{-- FOOTER --}}
            <div
                class="sticky bottom-0 z-10 px-6 py-4 mt-auto bg-surface-soft border-t border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex items-center justify-between gap-3">
                    <div class="text-xs text-muted dark:text-gray-400">
                        <span class="hidden sm:inline">Tekan </span>
                        <kbd
                            class="px-1.5 py-0.5 text-xs font-semibold bg-surface-card border border-hairline rounded dark:bg-gray-800 dark:border-gray-600">Enter</kbd>
                        <span class="mx-0.5">untuk berpindah field,</span>
                        <kbd
                            class="px-1.5 py-0.5 text-xs font-semibold bg-surface-card border border-hairline rounded dark:bg-gray-800 dark:border-gray-600">Enter</kbd>
                        <span class="hidden sm:inline"> di field terakhir untuk menyimpan</span>
                    </div>

                    <div class="flex justify-end gap-2">
                        <x-secondary-button type="button" x-on:click="tryClose()">
                            <x-ikon nama="batal" />
                            Batal
                        </x-secondary-button>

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