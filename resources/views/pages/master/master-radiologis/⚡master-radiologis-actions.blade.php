<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Locked;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Database\QueryException;
use App\Support\CakupanLoincRadiologi;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;

new class extends Component {
    use WithRenderVersioningTrait;

    #[Locked]
    public string $formMode = 'create'; // create|edit
    public array $renderVersions = [];
    protected array $renderAreas = ['modal'];

    // Primary Key
    public ?string $radId = null;
    
    // Informasi Dasar
    public string $radDesc = '';
    public string $radPrice = '';
    
    // Status
    public string $activeStatus = '1'; // default aktif
    
    // Informasi Waktu (JD = Jam Dokter, JM = Jam Mulai?)
    public ?string $radJd = null;
    public ?string $radJm = null;

    // LOINC (Satu Sehat)
    public string $loincCode = '';
    public string $loincDisplay = '';
        public function mount(): void
    {
        $this->registerAreas(['modal']);
    }

    // ==================== OPEN CREATE MODAL ====================
    #[On('master.radiologis.openCreate')]
    #[Authorize('master.radiologis.tambah')]
    public function openCreate(): void
    {
        $this->resetFormFields();
        $this->formMode = 'create';
        $this->resetValidation();
        $this->incrementVersion('modal');

        $this->dispatch('open-modal', name: 'master-radiologis-actions');
    }

    // ==================== OPEN EDIT MODAL ====================
    #[On('master.radiologis.openEdit')]
    #[Authorize('master.radiologis.ubah')]
    public function openEdit(string $radId): void
    {
        $row = DB::table('rsmst_radiologis')->where('rad_id', $radId)->first();
        if (!$row) {
            $this->dispatch('toast', type: 'error', message: 'Data radiologis tidak ditemukan.');
            return;
        }

        $this->resetFormFields();
        $this->formMode = 'edit';
        $this->fillFormFromRow($row);
        $this->resetValidation();
         $this->incrementVersion('modal');

        $this->dispatch('open-modal', name: 'master-radiologis-actions');
    }

    // ==================== CLOSE MODAL ====================
    public function closeModal(): void
    {
        $this->resetValidation();
        $this->dispatch('close-modal', name: 'master-radiologis-actions');
    }

    // ==================== RESET FORM FIELDS ====================
    protected function resetFormFields(): void
    {
        $this->reset(['radId', 'radDesc', 'radPrice', 'radJd', 'radJm', 'loincCode', 'loincDisplay']);
        $this->activeStatus = '1'; // default aktif
        $this->resetVersion();
    }

    // ==================== FILL FORM FROM ROW ====================
    protected function fillFormFromRow(object $row): void
    {
        $this->radId = (string) $row->rad_id;
        $this->radDesc = (string) ($row->rad_desc ?? '');
        $this->radPrice = (string) ($row->rad_price ?? '0');
        $this->activeStatus = (string) ($row->active_status ?? '1');
        $this->radJd = $row->rad_jd;
        $this->radJm = $row->rad_jm;
        $this->loincCode = (string) ($row->loinc_code ?? '');
        $this->loincDisplay = (string) ($row->loinc_display ?? '');
    }

    // ==================== LOAD DROPDOWN OPTIONS ====================
    // (Jika diperlukan di masa depan)
    
    // ==================== VALIDATION RULES ====================
    protected function rules(): array
    {
        return [
            'radId' => [
                'required', 
                'numeric', 
                $this->formMode === 'create' 
                    ? Rule::unique('rsmst_radiologis', 'rad_id') 
                    : Rule::unique('rsmst_radiologis', 'rad_id')->ignore($this->radId, 'rad_id')
            ],
            'radDesc' => ['required', 'string', 'max:255'],
            'radPrice' => ['required', 'numeric', 'min:0'],
            'activeStatus' => ['required', Rule::in(['0', '1'])],
            'radJd' => ['nullable', 'string', 'max:50'],
            'radJm' => ['nullable', 'string', 'max:50'],
            'loincCode' => ['nullable', 'string', 'max:20'],
            'loincDisplay' => ['nullable', 'string', 'max:200'],
        ];
    }

    // ==================== CUSTOM VALIDATION MESSAGES ====================
    protected function messages(): array
    {
        return [
            'radId.required' => ':attribute wajib diisi.',
            'radId.numeric' => ':attribute harus berupa angka.',
            'radId.unique' => ':attribute sudah digunakan, silakan pilih ID lain.',

            'radDesc.required' => ':attribute wajib diisi.',
            'radDesc.max' => ':attribute maksimal :max karakter.',

            'radPrice.required' => ':attribute wajib diisi.',
            'radPrice.numeric' => ':attribute harus berupa angka.',
            'radPrice.min' => ':attribute tidak boleh kurang dari 0.',

            'activeStatus.required' => ':attribute wajib dipilih.',
            'activeStatus.in' => ':attribute tidak valid.',

            'radJd.max' => ':attribute maksimal :max karakter.',
            'radJm.max' => ':attribute maksimal :max karakter.',
            'loincCode.max' => ':attribute maksimal :max karakter.',
            'loincDisplay.max' => ':attribute maksimal :max karakter.',
        ];
    }

    // ==================== VALIDATION ATTRIBUTES ====================
    protected function validationAttributes(): array
    {
        return [
            'radId' => 'ID Radiologis',
            'radDesc' => 'Nama Tindakan',
            'radPrice' => 'Harga',
            'activeStatus' => 'Status Aktif',
            'radJd' => 'Jam Dokter',
            'radJm' => 'Jam Mulai',
            'loincCode' => 'Kode LOINC',
            'loincDisplay' => 'Nama LOINC',
        ];
    }

    // ==================== SAVE DATA ====================
    public function save(): void
    {
        Gate::authorize($this->formMode === 'create' ? 'master.radiologis.tambah' : 'master.radiologis.ubah');

        $data = $this->validate();

        $payload = [
            'rad_desc' => $data['radDesc'],
            'rad_price' => $data['radPrice'],
            'active_status' => $data['activeStatus'],
            'rad_jd' => $data['radJd'],
            'rad_jm' => $data['radJm'],
            'loinc_code' => $data['loincCode'] ?: null,
            'loinc_display' => $data['loincDisplay'] ?: null,
        ];

        try {
            if ($this->formMode === 'create') {
                DB::table('rsmst_radiologis')->insert([
                    'rad_id' => $data['radId'],
                    ...$payload,
                ]);
            } else {
                DB::table('rsmst_radiologis')->where('rad_id', $data['radId'])->update($payload);
            }

            $this->dispatch('toast', type: 'success', message: 'Data radiologis berhasil disimpan.');
            $this->closeModal();

            CakupanLoincRadiologi::lupakan();
            $this->dispatch('master.radiologis.saved');
        } catch (QueryException $e) {
            $this->dispatch('toast', type: 'error', message: 'Terjadi kesalahan database: ' . $e->getMessage());
        }
    }

    /* =========================
     | LOV — LOINC (Satu Sehat)
     * ========================= */
    #[On('lov.selected.loincRad')]
    public function onLoincRadSelected(string $target, ?array $payload): void
    {
        $this->loincCode = $payload['loinc_code'] ?? '';
        $this->loincDisplay = $payload['display'] ?? '';
    }

    #[On('lov.cleared.loincRad')]
    public function onLoincRadCleared(string $target): void
    {
        $this->loincCode = '';
        $this->loincDisplay = '';
    }

    /**
     * Cek kode LOINC ke daftar resmi SATUSEHAT.
     *
     * Dicocokkan ke rsmst_loinc_codes, yang diisi dari lampiran terminologi
     * radiologi SATUSEHAT — BUKAN ditembakkan ke API mereka: base fhir-r4 tidak
     * melayani operasi terminologi (dibalas "invalid ID '$lookup'"), dan Kemkes
     * tidak mendokumentasikan endpoint $lookup / $validate-code mana pun.
     *
     * LOV sendiri mencari ke tx.fhir.org, yang katalognya lebih luas daripada
     * daftar SATUSEHAT — kode bisa sah sebagai LOINC tapi tidak diakui SATUSEHAT.
     * Itulah yang dijaring tombol ini.
     */
    public function cekLoincKeSatuSehat(): void
    {
        $kode = trim($this->loincCode);

        if ($kode === '') {
            $this->dispatch('toast', type: 'info', message: 'Isi kode LOINC dulu sebelum dicek.');
            return;
        }

        $baris = DB::table('rsmst_loinc_codes')->where('loinc_code', $kode)->first();

        if (! $baris) {
            $this->dispatch('toast', type: 'error',
                message: "Kode {$kode} tidak ada di daftar resmi SATUSEHAT — kemungkinan besar ditolak saat kirim.");
            return;
        }

        $nama = trim((string) ($baris->display_id ?? '')) ?: trim((string) ($baris->display ?? ''));

        $this->dispatch('toast', type: 'success',
            message: "Kode {$kode} terdaftar di SATUSEHAT: {$nama}");
    }

    // ==================== TOGGLE STATUS AKTIF ====================
    #[On('master.radiologis.toggleActive')]
    #[Authorize('master.radiologis.ubah')]
    public function toggleActive(string $radId): void
    {
        $cur = (string) DB::table('rsmst_radiologis')->where('rad_id', $radId)->value('active_status');
        $next = $cur === '1' ? '0' : '1';
        DB::table('rsmst_radiologis')->where('rad_id', $radId)->update(['active_status' => $next]);
        $this->dispatch('toast', type: 'success',
            message: 'Status radiologis → ' . ($next === '1' ? 'Aktif' : 'Tidak Aktif'));
        CakupanLoincRadiologi::lupakan();
        $this->dispatch('master.radiologis.saved');
    }

    // ==================== DELETE DATA ====================
    #[On('master.radiologis.requestDelete')]
    #[Authorize('master.radiologis.hapus')]
    public function deleteFromGrid(string $radId): void
    {
        try {
            // Dipakai di order radiologi RJ / UGD / RI? (rstxn_rjhdrs TIDAK punya kolom rad_id — dulu ORA-00904 → 500)
            $isUsed = DB::table('rstxn_rjrads')->where('rad_id', $radId)->exists()
                || DB::table('rstxn_ugdrads')->where('rad_id', $radId)->exists()
                || DB::table('rstxn_riradiologs')->where('rad_id', $radId)->exists();

            if ($isUsed) {
                $this->dispatch('toast', type: 'error', message: 'Data radiologis sudah dipakai pada transaksi (RJ/UGD/RI) — nonaktifkan saja.');
                return;
            }

            $deleted = DB::table('rsmst_radiologis')->where('rad_id', $radId)->delete();

            if ($deleted === 0) {
                $this->dispatch('toast', type: 'error', message: 'Data radiologis tidak ditemukan.');
                return;
            }

            $this->dispatch('toast', type: 'success', message: 'Data radiologis berhasil dihapus.');
            CakupanLoincRadiologi::lupakan();
            $this->dispatch('master.radiologis.saved');
        } catch (QueryException $e) {
            // Handle Oracle foreign key constraint error
            if (str_contains($e->getMessage(), 'ORA-02292')) {
                $this->dispatch('toast', type: 'error', message: 'Radiologis tidak bisa dihapus karena masih dipakai di data lain.');
                return;
            }

            throw $e;
        }
    }
};
?>


<div>
    <x-modal name="master-radiologis-actions" size="full" height="full" focusable>
        <x-dirty-modal-content
            name="master-radiologis-actions"
            event="master.radiologis.saved"
            label="Radiologi"
            :wireKey="$this->renderKey('modal', [$formMode, $formMode === 'edit' ? $radId : 'new'])">

            {{-- ==================== HEADER ==================== --}}
            <x-modul-dokumen.header
                :judul="$formMode === 'edit' ? 'Ubah Data Radiologis' : 'Tambah Data Radiologis'"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                tutupAlpine="tryClose()">
                Lengkapi informasi tindakan radiologi untuk kebutuhan aplikasi.
                <x-slot:badge>
                    <x-badge :variant="$formMode === 'edit' ? 'warning' : 'success'">
                        {{ $formMode === 'edit' ? 'Mode: Edit' : 'Mode: Tambah' }}
                    </x-badge>
                </x-slot:badge>
            </x-modul-dokumen.header>

            {{-- ==================== BODY ==================== --}}
            <div class="flex-1 px-4 py-4 bg-surface-soft dark:bg-gray-950/20" x-enter-chain>
                <div class="max-w-4xl">
                    <x-border-form title="Data Radiologis">
                        <div class="space-y-5">
                            {{-- Baris 1: ID Radiologis & Status Aktif --}}
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                {{-- RAD ID --}}
                                <div>
                                    <x-input-label value="ID Radiologis" />
                                    <x-text-input wire:model.live="radId" :disabled="$formMode === 'edit'"
                                        :error="$errors->has('radId')" class="w-full mt-1" />
                                    <x-input-error :messages="$errors->get('radId')" class="mt-1" />
                                </div>

                                {{-- Status Aktif --}}
                                <div>
                                    <x-input-label value="Status Aktif" />
                                    <x-select-input wire:model.live="activeStatus" :error="$errors->has('activeStatus')"
                                        class="w-full mt-1">
                                        <option value="1">Aktif</option>
                                        <option value="0">Tidak Aktif</option>
                                    </x-select-input>
                                    <x-input-error :messages="$errors->get('activeStatus')" class="mt-1" />
                                </div>
                            </div>

                            {{-- Nama Tindakan Radiologi --}}
                            <div>
                                <x-input-label value="Nama Tindakan" />
                                <x-text-input wire:model.live="radDesc" :error="$errors->has('radDesc')"
                                    class="w-full mt-1" placeholder="Contoh: Foto Thorax, CT Scan Kepala, MRI Lumbal" />
                                <x-input-error :messages="$errors->get('radDesc')" class="mt-1" />
                            </div>

                            {{-- Harga --}}
                            <div>
                                <x-input-label value="Harga" />
                                <x-text-input-number wire:model="radPrice" :error="$errors->has('radPrice')"
                                    class="w-full mt-1" />
                                <x-input-error :messages="$errors->get('radPrice')" class="mt-1" />
                            </div>

                            {{-- Baris 2: RAD JD & RAD JM --}}
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                {{-- RAD JD --}}
                                <div>
                                    <x-input-label value="Jasa Dokter (RAD JD)" />
                                    <x-text-input-number wire:model="radJd" :error="$errors->has('radJd')"
                                        class="w-full mt-1" />
                                    <x-input-error :messages="$errors->get('radJd')" class="mt-1" />
                                </div>

                                {{-- RAD JM --}}
                                <div>
                                    <x-input-label value="Jasa Medis (RAD JM)" />
                                    <x-text-input-number wire:model="radJm" :error="$errors->has('radJm')"
                                        class="w-full mt-1" />
                                    <x-input-error :messages="$errors->get('radJm')" class="mt-1" />
                                </div>
                            </div>

                            {{-- Kode LOINC (Satu Sehat) --}}
                            <div>
                                <livewire:lov.loinc.lov-loinc target="loincRad" label="Kode LOINC (Satu Sehat)"
                                    placeholder="Ketik nama pemeriksaan / kode LOINC..." :initialLoincCode="$loincCode ?: null"
                                    :disabled="false" wire:key="lov-loinc-rad-{{ $renderVersions['modal'] ?? 0 }}" />
                                <x-input-error :messages="$errors->get('loincCode')" class="mt-1" />

                                {{-- Cek ke server terminologi SATUSEHAT (bukan tx.fhir.org yang dipakai LOV) --}}
                                <div class="flex flex-wrap items-center gap-2 mt-2">
                                    <x-outline-button type="button" wire:click="cekLoincKeSatuSehat"
                                        :disabled="trim($loincCode) === ''" wire:loading.attr="disabled"
                                        wire:target="cekLoincKeSatuSehat">
                                        <span wire:loading.remove wire:target="cekLoincKeSatuSehat" class="inline-flex items-center gap-2"><x-ikon nama="cari" /> Cek ke Satu
                                            Sehat</span>
                                        <span wire:loading wire:target="cekLoincKeSatuSehat">Mengecek...</span>
                                    </x-outline-button>
                                </div>

                                <p class="mt-1 text-xs text-gray-400 dark:text-gray-500">LOV mencari kode dari
                                    database lokal atau tx.fhir.org. Tombol cek memastikan kodenya ada di daftar resmi
                                    terminologi radiologi Satu Sehat sebelum dipakai mengirim.</p>
                            </div>
                        </div>
                    </x-border-form>
                </div>
            </div>

            {{-- ==================== FOOTER ==================== --}}
            <div
                class="sticky bottom-0 z-10 px-6 py-4 mt-auto bg-surface-soft border-t border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex items-center justify-between gap-3">
                    <div class="text-xs text-muted dark:text-gray-400">
                        Pastikan data sudah benar sebelum menyimpan.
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