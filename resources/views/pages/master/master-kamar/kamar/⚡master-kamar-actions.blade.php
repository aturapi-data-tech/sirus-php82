<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Locked;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use App\Support\CakupanLocationKamar;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\BPJS\AplicaresTrait;
use App\Http\Traits\SIRS\SirsTrait;
use App\Support\Kamar\TempatTidurKamar;
use App\Http\Traits\SATUSEHAT\LocationTrait;

new class extends Component {
    use WithRenderVersioningTrait, AplicaresTrait, SirsTrait, LocationTrait;

    // Label tipe TT SIRS: App\Support\Kamar\TempatTidurKamar::LABEL_TIPE_SIRS (satu sumber).

    public function sirsTtLabelOf(?string $id): string
    {
        return TempatTidurKamar::LABEL_TIPE_SIRS[(string) ($id ?? '')] ?? '';
    }

    #[Locked]
    public string $formMode      = 'create';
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

    // ─── Aplicares ────────────────────────────────────────────
    public string $kodekelas    = '';
    public array  $aplicList    = [];
    public bool   $loadingAplic = false;
    public string $aplicError   = '';

    // ─── SIRS ─────────────────────────────────────────────────
    public string $idTt        = '';
    public string $idTTt       = '';
    public array  $sirsList    = [];
    public bool   $loadingSirs = false;
    public string $sirsError   = '';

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
        $this->formMode              = 'create';
        $this->formKamar['bangsal_id'] = $bangsalId;
        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-kamar-kamar');
        $this->dispatch('focus-room-id');
    }

    #[On('master.kamar.openEditKamar')]
    #[Authorize('master.kamar.ubah')]
    public function openEditKamar(string $roomId): void
    {
        $row = DB::table('rsmst_rooms')->where('room_id', $roomId)->first();
        if (! $row) {
            return;
        }

        $this->resetAll();
        $this->formMode  = 'edit';
        $this->formKamar = [
            'room_id'         => (string) $row->room_id,
            'room_name'       => (string) ($row->room_name ?? ''),
            'bangsal_id'      => (string) ($row->bangsal_id ?? ''),
            'class_id'        => (string) ($row->class_id ?? ''),
            'aplic_kodekelas' => (string) ($row->aplic_kodekelas ?? ''),
            'sirs_id_tt'      => (string) ($row->sirs_id_tt ?? ''),
            'sirs_id_t_tt'    => (string) ($row->sirs_id_t_tt ?? ''),
            'room_price'      => (string) ($row->room_price ?? '0'),
            'perawatan_price' => (string) ($row->perawatan_price ?? '0'),
            'common_service'  => (string) ($row->common_service ?? '0'),
            'active_status'   => (string) ($row->active_status ?? '1'),
            'room_uuid'       => (string) ($row->room_uuid ?? ''),
        ];

        $this->kodekelas = (string) ($row->aplic_kodekelas ?? '');
        $this->idTt      = (string) ($row->sirs_id_tt ?? '');
        $this->idTTt     = (string) ($row->sirs_id_t_tt ?? '');

        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-kamar-kamar');
        $this->dispatch('focus-room-name');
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


    /**
     * Celah ID record: kunci record tak boleh diubah dari klien — `save()` memakainya sebagai
     * WHERE update, jadi mengubahnya = menulis ke record LAIN. Array publik bisa diubah klien
     * di path mana pun walau tak ada inputnya, jadi dijaga di sini.
     *  - kunci saat edit ('room_id'): ditolak bila bukan mode create (inputnya disabled saat edit)
     *  - kunci isian server (—): selalu ditolak
     */
    public function updatingFormKamar($value, ?string $key = null): void
    {
        $kunciEdit = ['room_id'];
        $kunciServer = [];
        $dijaga = $this->formMode === 'create' ? $kunciServer : [...$kunciEdit, ...$kunciServer];
        if ($key === null) {
            // seluruh array diganti dari klien: tolak bila nilai kunci berubah
            foreach ($dijaga as $k) {
                abort_if((string) (($value[$k] ?? '')) !== (string) ($this->formKamar[$k] ?? ''), 403, 'Kunci record tidak boleh diubah.');
            }
            return;
        }
        abort_if(in_array(explode('.', $key)[0], $dijaga, true), 403, 'Kunci record tidak boleh diubah.');
    }

    public function save(): void
    {
        Gate::authorize($this->formMode === 'create' ? 'master.kamar.tambah' : 'master.kamar.ubah');

        $this->validate(
            [
                'formKamar.room_id'         => $this->formMode === 'create' ? 'required|string|max:5|unique:rsmst_rooms,room_id' : 'required|string|max:5',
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
            ],
            [],
            [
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
            ],
        );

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

        if ($this->formMode === 'create') {
            DB::table('rsmst_rooms')->insert(['room_id' => $this->formKamar['room_id'], ...$payload]);
        } else {
            DB::table('rsmst_rooms')->where('room_id', $this->formKamar['room_id'])->update($payload);
        }

        $this->dispatch('toast', type: 'success', message: 'Data kamar berhasil disimpan.');
        $this->closeModal();
        CakupanLocationKamar::lupakan();
        $this->dispatch('master.kamar.saved', entity: 'kamar');
    }

    // ─── SATUSEHAT Location (room_uuid) ───────────────────────
    /**
     * Daftarkan kamar sebagai Location di SATUSEHAT → dapat room_uuid.
     * Idempoten: cari dulu by identifier bisnis (room_id); kalau belum ada baru createLocation.
     * room_uuid ini dipakai sebagai lokasi Encounter Rawat Inap (analog poli_uuid di RJ/UGD).
     */
    #[Authorize('master.kamar.ubah')]
    public function daftarkanUuidKamar(): void
    {
        $roomId   = trim((string) ($this->formKamar['room_id'] ?? ''));
        $roomName = trim((string) ($this->formKamar['room_name'] ?? ''));

        if ($roomId === '' || $roomName === '') {
            $this->dispatch('toast', type: 'warning', message: 'Isi ID & Nama Kamar dulu sebelum daftarkan UUID.');
            return;
        }

        try {
            $this->initializeSatuSehat();
            $orgId = $this->organizationId ?: config('satusehat.organization_id');

            // 1. Cari Location existing (idempoten) by identifier bisnis = room_id.
            $search    = $this->searchLocation(['identifier' => "http://sys-ids.kemkes.go.id/location/{$orgId}|{$roomId}"]);
            $foundUuid = collect($search['entry'] ?? [])->pluck('resource.id')->first();

            $uuid = $foundUuid;
            if (empty($uuid)) {
                // 2. Belum ada → buat Location baru (physical type: bed).
                $res = $this->createLocation([
                    'name'                  => $roomName,
                    'description'           => 'Kamar Rawat Inap ' . $roomName,
                    'identifier'            => $roomId,
                    'physical_type_code'    => 'bd',
                    'physical_type_display' => 'Bed',
                    'organization_id'       => $orgId,
                ]);
                $uuid = $res['id'] ?? null;
            }

            if (empty($uuid)) {
                $this->dispatch('toast', type: 'error', message: 'Gagal mendapatkan UUID Location dari SATUSEHAT.');
                return;
            }

            // 3. Set ke form; kalau kamar sudah tersimpan (edit) langsung persist ke DB.
            $this->formKamar['room_uuid'] = $uuid;
            if ($this->formMode === 'edit') {
                DB::table('rsmst_rooms')->where('room_id', $roomId)->update(['room_uuid' => $uuid]);
            }

            $this->dispatch('toast', type: 'success',
                message: ($foundUuid ? 'UUID Location ditemukan' : 'Location baru dibuat') . ": {$uuid}");
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Daftar UUID Kamar gagal: ' . $e->getMessage());
        }
    }

    // ─── Aplicares ────────────────────────────────────────────
    public function fetchAplic(): void
    {
        $this->aplicList    = [];
        $this->aplicError   = '';
        $this->loadingAplic = true;

        try {
            $res  = $this->referensiKamar()->getOriginalContent();
            $list = $res['response']['list'] ?? ($res['list'] ?? ($res['data'] ?? []));
            $this->aplicList = is_array($list) && ! empty($list) ? array_values($list) : [];
            if (empty($this->aplicList)) {
                $this->aplicError = 'Respons kosong dari Aplicares.';
            }
        } catch (\Throwable $e) {
            $this->aplicError = $e->getMessage();
        }

        $this->loadingAplic = false;
    }

    public function pilihAplic(string $kode): void
    {
        $this->kodekelas                    = $kode;
        $this->formKamar['aplic_kodekelas'] = $kode;
        $this->aplicList                    = [];
    }

    // ─── SIRS ─────────────────────────────────────────────────
    public function fetchSirs(): void
    {
        $this->sirsList    = [];
        $this->sirsError   = '';
        $this->loadingSirs = true;

        try {
            $res  = $this->sirsRefTempaTidur()->getOriginalContent();
            $list = $res['tempat_tidur'] ?? ($res['response'] ?? ($res['data'] ?? []));
            $this->sirsList = is_array($list) && ! empty($list) ? array_values($list) : [];
            if (empty($this->sirsList)) {
                $this->sirsError = 'Respons kosong dari SIRS.';
            }
        } catch (\Throwable $e) {
            $this->sirsError = $e->getMessage();
        }

        $this->loadingSirs = false;
    }

    public function pilihSirs(string $idTt): void
    {
        $this->idTt                    = $idTt;
        $this->formKamar['sirs_id_tt'] = $idTt;
        $this->sirsList                = [];
    }

    public function closeModal(): void
    {
        $this->resetAll();
        $this->dispatch('close-modal', name: 'master-kamar-kamar');
        $this->resetVersion();
    }

    private function resetAll(): void
    {
        $this->formKamar   = ['room_id' => '', 'room_name' => '', 'bangsal_id' => '', 'class_id' => '', 'aplic_kodekelas' => '', 'sirs_id_tt' => '', 'sirs_id_t_tt' => '', 'room_price' => '0', 'perawatan_price' => '0', 'common_service' => '0', 'active_status' => '1'];
        $this->kodekelas   = '';
        $this->aplicList   = [];
        $this->aplicError  = '';
        $this->idTt        = '';
        $this->idTTt       = '';
        $this->sirsList    = [];
        $this->sirsError   = '';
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
            :wireKey="$this->renderKey('modal', [$formMode])">

            {{-- HEADER --}}
            <x-modul-dokumen.header :judul="$formMode === 'edit' ? 'Ubah Data Kamar' : 'Tambah Data Kamar'"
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
                <div class="{{ $formMode === 'edit' ? 'max-w-5xl' : 'max-w-2xl' }}"
                    x-data
                    x-on:focus-room-id.window="$nextTick(() => setTimeout(() => $refs.inputRoomId?.focus(), 150))"
                    x-on:focus-room-name.window="$nextTick(() => setTimeout(() => $refs.inputRoomName?.focus(), 150))">

                    <div class="p-5 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700
                               {{ $formMode === 'edit' ? '' : 'space-y-5' }}">

                        @if ($formMode === 'edit')
                            {{-- ── EDIT: 2 kolom kiri info, kanan mapping API ── --}}
                            <div class="grid grid-cols-2 gap-6 divide-x divide-gray-100 dark:divide-gray-700">

                                {{-- KIRI: info dasar + tarif --}}
                                <div class="space-y-4">
                                    <div class="grid grid-cols-2 gap-4">
                                        <div>
                                            <x-input-label value="ID Kamar" />
                                            <x-text-input wire:model.live="formKamar.room_id" x-ref="inputRoomId"
                                                disabled maxlength="5" :error="$errors->has('formKamar.room_id')"
                                                class="w-full mt-1 uppercase" />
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
                                            maxlength="25" :error="$errors->has('formKamar.room_name')" class="w-full mt-1" />
                                        <x-input-error :messages="$errors->get('formKamar.room_name')" class="mt-1" />
                                    </div>

                                    <div>
                                        <x-input-label value="Kelas" />
                                        <x-select-input wire:model.live="formKamar.class_id" class="w-full mt-1">
                                            <option value="">— Pilih Kelas —</option>
                                            @foreach ($kelasList as $kelas)
                                                <option value="{{ $kelas['class_id'] }}">{{ $kelas['class_desc'] }}</option>
                                            @endforeach
                                        </x-select-input>
                                        <x-input-error :messages="$errors->get('formKamar.class_id')" class="mt-1" />
                                    </div>

                                    <div class="border-t border-hairline-soft dark:border-gray-700 pt-4 grid grid-cols-3 gap-3">
                                        <div>
                                            <x-input-label value="Tarif Kamar" />
                                            <x-text-input-number wire:model="formKamar.room_price" class="mt-1 w-full" x-ref="inputRoomPrice" />
                                            <x-input-error :messages="$errors->get('formKamar.room_price')" class="mt-1" />
                                        </div>
                                        <div>
                                            <x-input-label value="Tarif Perawatan" />
                                            <x-text-input-number wire:model="formKamar.perawatan_price" class="mt-1 w-full" x-ref="inputPerawatan" />
                                            <x-input-error :messages="$errors->get('formKamar.perawatan_price')" class="mt-1" />
                                        </div>
                                        <div>
                                            <x-input-label value="Pelayanan Umum" />
                                            <x-text-input-number wire:model="formKamar.common_service" class="mt-1 w-full" x-ref="inputCommon" />
                                            <x-input-error :messages="$errors->get('formKamar.common_service')" class="mt-1" />
                                        </div>
                                    </div>

                                    {{-- ── SATUSEHAT Location (room_uuid) ── --}}
                                    <div class="border-t border-hairline-soft dark:border-gray-700 pt-4">
                                        <p class="text-xs font-semibold text-muted-soft dark:text-gray-500 uppercase tracking-wide mb-1">
                                            Location SATUSEHAT
                                        </p>
                                        <p class="text-[11px] text-muted-soft dark:text-gray-500 mb-2">
                                            Opsional — daftarkan kamar sebagai <span class="font-mono">Location</span> di SATUSEHAT.
                                            UUID ini dipakai sebagai lokasi <span class="font-mono">Encounter</span> Rawat Inap.
                                        </p>
                                        <x-input-label value="Room UUID (Location)" />
                                        <div class="flex gap-2 mt-1">
                                            <x-text-input wire:model="formKamar.room_uuid"
                                                class="w-full font-mono text-xs bg-surface-soft dark:bg-gray-800/60"
                                                placeholder="Belum terdaftar…" readonly />
                                            <x-primary-button type="button" wire:click="daftarkanUuidKamar"
                                                wire:loading.attr="disabled" wire:target="daftarkanUuidKamar" class="!px-3 shrink-0 !bg-teal-600 hover:!bg-teal-700"
                                                title="Daftarkan kamar sebagai Location SATUSEHAT">
                                                <x-loading size="xs" wire:loading wire:target="daftarkanUuidKamar" />
                                                <span wire:loading.remove wire:target="daftarkanUuidKamar" class="inline-flex items-center gap-2"><x-ikon nama="setujui" /> Daftarkan</span>
                                                <span wire:loading wire:target="daftarkanUuidKamar">Memproses…</span>
                                            </x-primary-button>
                                        </div>
                                        <x-input-error :messages="$errors->get('formKamar.room_uuid')" class="mt-1" />
                                    </div>
                                </div>

                                {{-- KANAN: mapping Aplicares + SIRS --}}
                                <div class="pl-6 space-y-5">

                                    {{-- ── Aplicares ── --}}
                                    <div>
                                        <p class="text-xs font-semibold text-muted-soft dark:text-gray-500 uppercase tracking-wide mb-3">
                                            Mapping Aplicares BPJS
                                        </p>
                                        <x-input-label value="Kode Kelas BPJS (Aplicares)" />
                                        <p class="text-[11px] text-muted-soft dark:text-gray-500 mb-1">
                                            Pilih kode kelas BPJS yang tersedia di Aplicares untuk dikaitkan dengan kamar ini.
                                        </p>
                                        <div class="flex gap-2 mt-1">
                                            <x-text-input wire:model.live="kodekelas" maxlength="10"
                                                class="w-full uppercase bg-surface-soft dark:bg-gray-800/60"
                                                placeholder="Pilih dari daftar di bawah…" readonly />
                                            <x-secondary-button wire:click="fetchAplic" wire:loading.attr="disabled" wire:target="fetchAplic" class="shrink-0">
                                                <x-loading size="xs" wire:loading wire:target="fetchAplic" />
                                                <x-ikon nama="muat-ulang" ukuran="w-3.5 h-3.5" class="mr-1" wire:loading.remove wire:target="fetchAplic" />
                                                Tarik Data Aplicares
                                            </x-secondary-button>
                                        </div>
                                        @if ($aplicError)
                                            <p class="mt-1 text-xs text-red-500">{{ $aplicError }}</p>
                                        @endif
                                        @if (! empty($aplicList))
                                            <div class="mt-2 rounded-lg border border-blue-200 dark:border-blue-700 bg-canvas dark:bg-gray-800 shadow-sm
                                                        divide-y divide-gray-100 dark:divide-gray-700 max-h-36 overflow-y-auto">
                                                @forelse ($aplicList as $item)
                                                    <x-ghost-button wire:click="pilihAplic('{{ $item['kodekelas'] ?? '' }}')"
                                                        class="w-full !justify-between !rounded-none !px-3 !py-2 !text-xs
                                                               !text-body dark:!text-gray-200 hover:!bg-blue-50 dark:hover:!bg-blue-900/20">
                                                        <span class="font-mono font-bold text-blue-700 dark:text-blue-300">{{ $item['kodekelas'] ?? '-' }}</span>
                                                        <span class="text-muted dark:text-gray-400">{{ $item['namakelas'] ?? '' }}</span>
                                                    </x-ghost-button>
                                                @empty
                                                    <p class="px-3 py-2 text-xs text-muted-soft italic">Data tidak ditemukan.</p>
                                                @endforelse
                                            </div>
                                        @endif

                                        <p class="mt-2 text-[11px] text-muted dark:text-gray-400">
                                            Pilih kode lalu <strong>Simpan</strong>. Pengiriman ke Aplicares lewat <strong>Kelola Aplicares · SIRS · SATUSEHAT → Sinkronkan dari Master Kamar</strong>.
                                        </p>
                                    </div>

                                    {{-- ── SIRS ── --}}
                                    <div class="border-t border-hairline-soft dark:border-gray-700 pt-4">
                                        <p class="text-xs font-semibold text-muted-soft dark:text-gray-500 uppercase tracking-wide mb-3">
                                            Mapping SIRS Kemenkes
                                        </p>
                                        <div class="grid grid-cols-2 gap-4 items-end">
                                            <div>
                                                <x-input-label value="Tipe Tempat Tidur SIRS" />
                                                <p class="text-[11px] text-muted-soft dark:text-gray-500 mb-1">
                                                    Pilih tipe tempat tidur dari referensi SIRS Kemenkes.
                                                </p>
                                                <div class="flex gap-2 mt-1">
                                                    <x-text-input wire:model.live="idTt" maxlength="5"
                                                        class="w-full bg-surface-soft dark:bg-gray-800/60"
                                                        placeholder="Pilih dari daftar di bawah…" readonly />
                                                    <x-secondary-button wire:click="fetchSirs" wire:loading.attr="disabled" wire:target="fetchSirs" class="shrink-0">
                                                        <x-loading size="xs" wire:loading wire:target="fetchSirs" />
                                                        <x-ikon nama="muat-ulang" ukuran="w-3.5 h-3.5" class="mr-1" wire:loading.remove wire:target="fetchSirs" />
                                                        Tarik Data SIRS
                                                    </x-secondary-button>
                                                </div>
                                                @if ($idTt && $this->sirsTtLabelOf($idTt))
                                                    <p class="mt-1 text-xs font-medium text-green-700 dark:text-green-400">
                                                        <span class="font-mono">{{ $idTt }}</span> — {{ $this->sirsTtLabelOf($idTt) }}
                                                    </p>
                                                @elseif ($idTt)
                                                    <p class="mt-1 text-[11px] italic text-amber-600 dark:text-amber-400">
                                                        id_tt <span class="font-mono">{{ $idTt }}</span> tidak dikenal di referensi SIRS.
                                                    </p>
                                                @endif
                                                @if ($sirsError)
                                                    <p class="mt-1 text-xs text-red-500">{{ $sirsError }}</p>
                                                @endif
                                                @if (! empty($sirsList))
                                                    <div class="mt-2 rounded-lg border border-green-200 dark:border-green-700 bg-canvas dark:bg-gray-800 shadow-sm
                                                                divide-y divide-gray-100 dark:divide-gray-700 max-h-36 overflow-y-auto">
                                                        @forelse ($sirsList as $item)
                                                            <x-ghost-button wire:click="pilihSirs('{{ $item['kode_tt'] ?? '' }}')"
                                                                class="w-full !justify-between !rounded-none !px-3 !py-2 !text-xs
                                                                       !text-body dark:!text-gray-200 hover:!bg-green-50 dark:hover:!bg-green-900/20">
                                                                <span class="font-mono font-bold text-green-700 dark:text-green-300">{{ $item['kode_tt'] ?? '-' }}</span>
                                                                <span class="text-muted dark:text-gray-400">{{ $item['nama_tt'] ?? '-' }}</span>
                                                            </x-ghost-button>
                                                        @empty
                                                            <p class="px-3 py-2 text-xs text-muted-soft italic">Data tidak ditemukan.</p>
                                                        @endforelse
                                                    </div>
                                                @endif
                                            </div>
                                            <div>
                                                <x-input-label value="ID Record SIRS (id_t_tt)" />
                                                <p class="text-[11px] text-muted-soft dark:text-gray-500 mb-1">
                                                    Terisi otomatis saat Sinkronkan SIRS (satu baris SIRS per kamar).
                                                </p>
                                                <x-text-input :value="$idTTt" maxlength="20"
                                                    class="w-full font-mono bg-surface-soft dark:bg-gray-800/60"
                                                    readonly placeholder="Otomatis terisi saat sinkron…" />
                                            </div>
                                        </div>

                                        <p class="mt-2 text-[11px] text-muted dark:text-gray-400">
                                            Pilih kode lalu <strong>Simpan</strong>. Pengiriman ke SIRS lewat <strong>Kelola Aplicares · SIRS · SATUSEHAT → Sinkronkan dari Master Kamar</strong>.
                                        </p>
                                    </div>

                                </div>{{-- end kanan --}}
                            </div>{{-- end grid 2 col --}}

                        @else
                            {{-- ── CREATE: 1 kolom biasa ── --}}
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
                        @endif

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
