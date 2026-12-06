<?php

use Livewire\Component;
use Livewire\WithPagination;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use App\Support\CakupanLocationKamar;

new class extends Component {
    use WithPagination;

    /* --- Lapis 2 & 3 halaman Master Kamar (lapis 1 = daftar bangsal di master-bangsal).
           Posisi (bangsal / kamar / filter Location) dipegang induk lewat URL; komponen ini dipasang ulang
           tiap bangsal / filter berganti (wire:key), memberi tahu induk lewat event master.kamar.navigasi. --- */
    public ?string $selectedBangsalId = null;
    public string $selectedBangsalName = '';

    /* --- Filter Kamar --- */
    public string $searchKamar = '';
    public int $itemsPerPageKamar = 10;

    /** 'belum' = kamar aktif tanpa Location lintas bangsal, urut dari yang paling sering dipakai. */
    public string $filterLocation = '';

    /* --- Kamar terpilih (lapis 3: tarif + bed) --- */
    public ?string $selectedRoomId = null;
    public string $selectedRoomName = '';
    public array $beds = [];

    /** Tarif kamar utk inline edit, key = room_id: room_price/perawatan_price/common_service */
    public array $hargaDasar = [];

    public function updatedSearchKamar(): void
    {
        $this->resetPage('pageKamar');
    }

    public function updatedItemsPerPageKamar(): void
    {
        $this->resetPage('pageKamar');
    }

    public function resetFilters(): void
    {
        $this->reset(['searchKamar']);
        $this->itemsPerPageKamar = 10;
        $this->resetPage('pageKamar');
    }

    public function mount(?string $bangsalId = null, string $filterLocation = '', ?string $roomId = null): void
    {
        $this->filterLocation = $filterLocation === 'belum' ? 'belum' : '';
        if ($this->filterLocation === '' && $bangsalId) {
            $this->selectedBangsalId = $bangsalId;
            $this->selectedBangsalName = (string) DB::table('rsmst_bangsals')->where('bangsal_id', $bangsalId)->value('bangsal_name');
        }
        if ($roomId) {
            $this->selectRoom($roomId, false);
        }
    }

    /* --- Navigasi antar lapis (posisi disimpan induk di URL) --- */
    private function beritahuNavigasi(): void
    {
        $this->dispatch('master.kamar.navigasi', bangsalId: $this->selectedBangsalId, location: $this->filterLocation, roomId: $this->selectedRoomId);
    }

    public function kembaliKeKamar(): void
    {
        $this->resetSelectedRoom();
        $this->beritahuNavigasi();
    }

    public function kembaliKeBangsal(): void
    {
        $this->dispatch('master.kamar.navigasi', bangsalId: null, location: '', roomId: null);
    }

    private function resetSelectedRoom(): void
    {
        $this->selectedRoomId = null;
        $this->selectedRoomName = '';
        $this->beds = [];
    }

    /* --- Pilih kamar → lapis 3 (tarif + bed) --- */
    public function selectRoom(string $roomId, bool $beritahu = true): void
    {
        $query = DB::table('rsmst_rooms')->select('room_id', 'room_name', 'room_price', 'perawatan_price', 'common_service')->where('room_id', $roomId);
        if ($this->selectedBangsalId) {
            $query->where('bangsal_id', $this->selectedBangsalId);
        }
        $room = $query->first();
        if (!$room) {
            $this->resetSelectedRoom();
            return;
        }
        $this->selectedRoomId = $room->room_id;
        $this->selectedRoomName = $room->room_name;
        // Snapshot tarif utk inline edit (binding x-text-input-number).
        $this->hargaDasar = [$room->room_id => [
            'room_price' => (int) ($room->room_price ?? 0),
            'perawatan_price' => (int) ($room->perawatan_price ?? 0),
            'common_service' => (int) ($room->common_service ?? 0),
        ]];
        $this->loadBeds();
        unset($this->selectedRoom);
        if ($beritahu) {
            $this->beritahuNavigasi();
        }
    }

    private function loadBeds(): void
    {
        if (!$this->selectedRoomId) {
            $this->beds = [];
            return;
        }
        $this->beds = DB::table('rsmst_beds')
            ->select('bed_no', 'bed_desc')
            ->where('room_id', $this->selectedRoomId)
            ->orderBy('bed_no')
            ->get()
            ->map(fn($b) => (array) $b)
            ->toArray();
    }

    /* --- Dispatch ke actions --- */
    #[Authorize('master.kamar.tambah')]
    public function openCreateKamar(): void
    {
        if (!$this->selectedBangsalId) {
            return;
        }
        $this->dispatch('master.kamar.openCreateKamar', bangsalId: $this->selectedBangsalId);
    }

    #[Authorize('master.kamar.ubah')]
    public function openEditKamar(string $id): void
    {
        $this->dispatch('master.kamar.openEditKamar', roomId: $id);
    }

    #[Authorize('master.kamar.hapus')]
    public function requestDeleteKamar(string $id): void
    {
        $this->dispatch('master.kamar.deleteKamar', roomId: $id);
    }

    #[Authorize('master.kamar.tambah')]
    public function openCreateBed(string $roomId): void
    {
        $this->dispatch('master.kamar.openCreateBed', roomId: $roomId);
    }

    #[Authorize('master.kamar.ubah')]
    public function openEditBed(string $bedNo, string $roomId): void
    {
        $this->dispatch('master.kamar.openEditBed', bedNo: $bedNo, roomId: $roomId);
    }

    #[Authorize('master.kamar.hapus')]
    public function requestDeleteBed(string $bedNo, string $roomId): void
    {
        $this->dispatch('master.kamar.deleteBed', bedNo: $bedNo, roomId: $roomId);
    }

    /* --- Refresh setelah save/delete --- */
    #[On('master.kamar.saved')]
    public function afterSaved(string $entity, string $roomId = ''): void
    {
        if ($entity === 'kamar') {
            unset($this->computedPropertyCache);
            $this->resetPage('pageKamar');
            // Kamar terpilih berubah → segarkan; terhapus → kembali ke daftar kamar
            if ($this->selectedRoomId) {
                $idSebelumnya = $this->selectedRoomId;
                $this->selectRoom($idSebelumnya, false);
                if ($this->selectedRoomId === null) {
                    $this->beritahuNavigasi();
                }
            }
        }
        if ($entity === 'bed' && $roomId) {
            if ($roomId === $this->selectedRoomId) {
                $this->loadBeds();
            }
            unset($this->computedPropertyCache);
        }
    }

    /* --- Query Kamar --- */
    #[Computed]
    public function rooms()
    {
        if (!$this->selectedBangsalId && $this->filterLocation !== 'belum') {
            return null;
        }

        // Kolom butuh migrasi 2026_07_14_100000: di DB yang belum menjalankannya daftar kamar tetap harus terbuka.
        $punyaRoomUuid = Schema::hasColumn('rsmst_rooms', 'room_uuid');
        $kolomRoomUuid = $punyaRoomUuid ? 'r.room_uuid' : 'NULL';

        $q = DB::table(DB::raw('rsmst_rooms r'))
            ->selectRaw(
                "
                r.room_id,
                r.room_name,
                {$kolomRoomUuid} AS room_uuid,
                r.class_id,
                c.class_desc,
                b.bangsal_name,
                r.aplic_kodekelas,
                r.sirs_id_tt,
                r.sirs_id_t_tt,
                r.room_price,
                r.perawatan_price,
                r.common_service,
                r.active_status,
                COUNT(bd.bed_no) AS jumlah_bed
            ",
            )
            ->leftJoin(DB::raw('rsmst_class c'), 'r.class_id', '=', 'c.class_id')
            ->leftJoin(DB::raw('rsmst_bangsals b'), 'r.bangsal_id', '=', 'b.bangsal_id')
            ->leftJoin(DB::raw('rsmst_beds bd'), 'r.room_id', '=', 'bd.room_id')
            ->groupBy('r.room_id', 'r.room_name', 'r.class_id', 'c.class_desc', 'b.bangsal_name', 'r.aplic_kodekelas', 'r.sirs_id_tt', 'r.sirs_id_t_tt', 'r.room_price', 'r.perawatan_price', 'r.common_service', 'r.active_status')
            ->orderByDesc('r.active_status')
            ->orderBy('r.room_name');

        if ($punyaRoomUuid) {
            $q->groupBy('r.room_uuid');
        }

        if ($this->filterLocation === 'belum') {
            $q->reorder()
                ->leftJoin(DB::raw('(' . CakupanLocationKamar::sqlPemakaian() . ') pakai'), 'pakai.room_id_pakai', '=', 'r.room_id')
                ->addSelect(DB::raw('NVL(pakai.jumlah_pakai, 0) AS jumlah_pakai'))
                ->groupBy('pakai.jumlah_pakai')
                ->where('r.active_status', '1')
                ->whereRaw('TRIM(r.room_name) IS NOT NULL')
                ->when($punyaRoomUuid, fn($subQuery) => $subQuery->whereRaw('TRIM(r.room_uuid) IS NULL'))
                ->orderByRaw('NVL(pakai.jumlah_pakai, 0) DESC')
                ->orderBy('r.room_name');
        } else {
            $q->where('r.bangsal_id', $this->selectedBangsalId);
        }

        if (trim($this->searchKamar) !== '') {
            $kw = mb_strtoupper(trim($this->searchKamar));
            $q->where(function ($sub) use ($kw) {
                $sub->whereRaw('UPPER(r.room_name) LIKE ?', ["%{$kw}%"])->orWhereRaw('UPPER(r.room_id)   LIKE ?', ["%{$kw}%"]);
            });
        }

        return $q->paginate($this->itemsPerPageKamar, ['*'], 'pageKamar');
    }

    /** Data kamar terpilih (lapis 3) — langsung dari DB, tidak bergantung halaman daftar kamar. */
    #[Computed]
    public function selectedRoom()
    {
        if (!$this->selectedRoomId) {
            return null;
        }
        $kolomRoomUuid = Schema::hasColumn('rsmst_rooms', 'room_uuid') ? 'r.room_uuid' : 'NULL';

        return DB::table(DB::raw('rsmst_rooms r'))
            ->leftJoin(DB::raw('rsmst_class c'), 'r.class_id', '=', 'c.class_id')
            ->leftJoin(DB::raw('rsmst_bangsals b'), 'r.bangsal_id', '=', 'b.bangsal_id')
            ->where('r.room_id', $this->selectedRoomId)
            ->selectRaw("r.room_id, r.room_name, r.class_id, c.class_desc, b.bangsal_name, r.aplic_kodekelas, r.sirs_id_tt, r.sirs_id_t_tt,
                r.active_status, {$kolomRoomUuid} AS room_uuid")
            ->first();
    }

    /**
     * Inline edit tarif kamar — auto-save saat blur/Enter
     * (x-text-input-number sync via $wire.set, bukan .live).
     */
    public function updatedHargaDasar($value, string $key): void
    {
        Gate::authorize('master.kamar.ubah');

        $segments = explode('.', $key);
        $field = array_pop($segments);
        $roomId = implode('.', $segments);

        if (!in_array($field, ['room_price', 'perawatan_price', 'common_service'], true) || $roomId === '') {
            return;
        }

        if (!is_numeric($value) || (int) $value < 0) {
            $this->dispatch('toast', type: 'error', message: 'Tarif harus berupa angka.');
            return;
        }

        DB::table('rsmst_rooms')->where('room_id', $roomId)->update([$field => (int) $value]);
        $this->dispatch('toast', type: 'success', message: 'Tarif kamar tersimpan.');
    }

    /* --- Toggle Status Aktif kamar (delegate ke actions) --- */
    #[Authorize('master.kamar.ubah')]
    public function toggleActiveRoom(string $roomId): void
    {
        $this->dispatch('master.kamar.toggleActiveRoom', roomId: $roomId);
    }
};
?>

<div class="flex flex-col flex-1 min-h-0">
    {{-- ── Breadcrumb lapis ── --}}
    <div class="flex flex-wrap items-center gap-2 mb-3 text-sm">
        <x-ghost-button wire:click="kembaliKeBangsal" class="!px-2 !py-1 !text-sm">Master Kamar</x-ghost-button>
        <span class="text-muted-soft">›</span>
        @if ($filterLocation === 'belum')
            @if ($selectedRoomId)
                <x-ghost-button wire:click="kembaliKeKamar" class="!px-2 !py-1 !text-sm">Kamar belum Location</x-ghost-button>
            @else
                <span class="px-2 font-semibold text-ink dark:text-white">Kamar belum Location</span>
            @endif
        @elseif ($selectedRoomId)
            <x-ghost-button wire:click="kembaliKeKamar" class="!px-2 !py-1 !text-sm">{{ $selectedBangsalName }}</x-ghost-button>
        @else
            <span class="px-2 font-semibold text-ink dark:text-white">{{ $selectedBangsalName }}</span>
        @endif
        @if ($selectedRoomId)
            <span class="text-muted-soft">›</span>
            <span class="px-2 font-semibold text-ink dark:text-white">{{ $selectedRoomName }}</span>
        @endif
        <div class="ml-auto">
            <x-secondary-button wire:click="{{ $selectedRoomId ? 'kembaliKeKamar' : 'kembaliKeBangsal' }}">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" /></svg>
                {{ $selectedRoomId ? 'Kembali ke Kamar' : 'Kembali ke Bangsal' }}
            </x-secondary-button>
        </div>
    </div>

    @if ($selectedRoomId && $this->selectedRoom)
        {{-- ══════════ LAPIS 3: DETAIL KAMAR (tarif + tempat tidur) ══════════ --}}
        @php $kamarTerpilih = $this->selectedRoom; @endphp
        <div class="flex flex-col flex-1 min-h-0 overflow-y-auto bg-canvas border shadow-sm border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
            <div class="flex flex-wrap items-start justify-between gap-3 px-6 py-5 border-b border-hairline dark:border-gray-700">
                <div class="min-w-0">
                    <div class="text-2xl font-semibold leading-tight text-ink dark:text-white">{{ $kamarTerpilih->room_name }}</div>
                    <div class="flex flex-wrap items-center gap-2 mt-1.5 text-xs text-muted dark:text-gray-400">
                        <span class="font-mono">{{ $kamarTerpilih->room_id }}</span>
                        <span>{{ $kamarTerpilih->bangsal_name }}</span>
                        <span>{{ $kamarTerpilih->class_desc ?? 'Kelas ' . $kamarTerpilih->class_id }}</span>
                        @include('pages.master.master-kamar.kamar.kode-integrasi-kamar', ['room' => $kamarTerpilih])
                    </div>
                </div>
                <div class="flex items-center gap-2 shrink-0">
                    @can('master.kamar.ubah')
                        <x-toggle :current="(string) $kamarTerpilih->active_status" trueValue="1" falseValue="0"
                            wireClick="toggleActiveRoom('{{ $kamarTerpilih->room_id }}')">
                            {{ (string) $kamarTerpilih->active_status === '1' ? 'Aktif' : 'Non Aktif' }}
                        </x-toggle>
                        <x-action-edit wire:click="openEditKamar('{{ $kamarTerpilih->room_id }}')" />
                    @else
                        <x-badge :variant="(string) $kamarTerpilih->active_status === '1' ? 'success' : 'gray'">{{ (string) $kamarTerpilih->active_status === '1' ? 'Aktif' : 'Non Aktif' }}</x-badge>
                    @endcan
                    @can('master.kamar.hapus')
                        <x-action-delete :action="'requestDeleteKamar(\'' . $kamarTerpilih->room_id . '\')'"
                            title="Hapus Kamar" message="Yakin hapus kamar {{ $kamarTerpilih->room_name }}?" />
                    @endcan
                </div>
            </div>

            <div class="grid grid-cols-1 gap-6 p-6 lg:grid-cols-2">
                {{-- Tarif (inline edit, auto-save blur/Enter) --}}
                <div class="p-5 border rounded-xl border-hairline dark:border-gray-700">
                    <div class="mb-4 ds-caption-up">Tarif Kamar</div>
                    <div class="space-y-4">
                        @foreach (['room_price' => 'Kamar', 'perawatan_price' => 'Perawatan', 'common_service' => 'Pelayanan Umum'] as $kolomTarif => $labelTarif)
                            <div class="grid items-center grid-cols-3 gap-3">
                                <div class="text-sm text-muted dark:text-gray-400">{{ $labelTarif }}</div>
                                <div class="col-span-2">
                                    <x-text-input-number wire:model="hargaDasar.{{ $kamarTerpilih->room_id }}.{{ $kolomTarif }}"
                                        wire:key="hd-{{ $kolomTarif }}-{{ $kamarTerpilih->room_id }}" x-on:keydown.enter.prevent="$el.blur()" class="w-full"
                                        :disabled="auth()->user()->cannot('master.kamar.ubah')" />
                                </div>
                            </div>
                        @endforeach
                    </div>
                    <p class="mt-3 text-[11px] text-muted-soft dark:text-gray-500">Tersimpan otomatis saat pindah kolom atau Enter.</p>
                </div>

                {{-- Tempat Tidur --}}
                <div class="p-5 border rounded-xl border-hairline dark:border-gray-700">
                    <div class="flex items-center justify-between mb-4">
                        <div class="ds-caption-up">Tempat Tidur ({{ count($beds) }})</div>
                        @can('master.kamar.tambah')
                            <x-primary-button type="button" wire:click="openCreateBed('{{ $kamarTerpilih->room_id }}')">
                                <x-ikon nama="tambah" />
                                Tambah Bed
                            </x-primary-button>
                        @endcan
                    </div>
                    @if (empty($beds))
                        <p class="text-sm italic text-muted">Belum ada tempat tidur di kamar ini.</p>
                    @else
                        <div class="divide-y divide-gray-100 dark:divide-gray-700">
                            @foreach ($beds as $bed)
                                <div wire:key="bed-{{ $bed['bed_no'] }}" class="flex items-center justify-between gap-3 py-2.5">
                                    <div class="flex items-center gap-2 text-sm">
                                        <svg class="w-4 h-4 text-brand-green dark:text-brand-lime shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 12h14M5 12c0-2.761 2.686-5 6-5s6 2.239 6 5M5 12c0 2.761 2.686 5 6 5s6-2.239 6-5" />
                                        </svg>
                                        <span class="font-mono font-bold text-ink dark:text-gray-200">{{ $bed['bed_no'] }}</span>
                                        @if (!empty($bed['bed_desc']))
                                            <span class="text-muted dark:text-gray-400">{{ $bed['bed_desc'] }}</span>
                                        @endif
                                    </div>
                                    <div class="flex items-center gap-2">
                                        @can('master.kamar.ubah')
                                            <x-action-edit wire:click="openEditBed('{{ $bed['bed_no'] }}', '{{ $kamarTerpilih->room_id }}')" />
                                        @endcan
                                        @can('master.kamar.hapus')
                                            <x-action-delete :action="'requestDeleteBed(\'' . $bed['bed_no'] . '\', \'' . $kamarTerpilih->room_id . '\')'"
                                                title="Hapus Bed" :message="'Hapus bed ' . $bed['bed_no'] . '?'" />
                                        @endcan
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
        </div>
    @else
        {{-- ══════════ LAPIS 2: DAFTAR KAMAR (layar penuh) ══════════ --}}
        <div class="flex flex-col flex-1 min-h-0">
            {{-- Toolbar Kamar --}}
            <div class="px-4 py-3 border-b bg-surface-soft border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
                    <div class="w-full lg:max-w-xs">
                        <x-text-input type="text" wire:model.live.debounce.300ms="searchKamar"
                            placeholder="Cari kamar..." class="block w-full" />
                    </div>
                    <div class="flex items-center justify-end gap-2">
                        <div class="w-28">
                            <x-select-input wire:model.live="itemsPerPageKamar">
                                <option value="5">5</option>
                                <option value="10">10</option>
                                <option value="15">15</option>
                                <option value="20">20</option>
                            </x-select-input>
                        </div>
                        @if ($selectedBangsalId)
                            @can('master.kamar.tambah')
                                <x-primary-button type="button" wire:click="openCreateKamar">
                                    <x-ikon nama="tambah" />
                                    Tambah Data Kamar Baru
                                </x-primary-button>
                            @endcan
                        @endif
                        <x-toolbar-refresh-reset :label="null" />
                    </div>
                </div>
            </div>

            {{-- Rekap Kamar --}}
            @php
                $rekapRooms    = $this->rooms;
                $itemsAktif    = collect($rekapRooms->items())->where('active_status', '1');
                $itemsNonAktif = collect($rekapRooms->items())->where('active_status', '0');
            @endphp
            <div class="flex flex-wrap items-center gap-4 px-5 py-2 text-xs border-b border-hairline bg-surface-soft dark:border-gray-800 dark:bg-gray-800/40">
                <div class="flex items-center gap-2">
                    <span class="px-1.5 py-0.5 rounded bg-surface-card dark:bg-gray-700/60 font-semibold text-[10px] uppercase tracking-wider text-muted dark:text-gray-300">Kamar</span>
                    <span class="text-muted dark:text-gray-400">Total</span>
                    <span class="font-bold text-ink dark:text-gray-200">{{ $rekapRooms->total() }}</span>
                    <span class="text-hairline dark:text-gray-600">|</span>
                    <span class="inline-block w-2 h-2 rounded-full bg-success"></span>
                    <span class="text-muted dark:text-gray-400">Aktif</span>
                    <span class="font-bold text-success dark:text-emerald-400">{{ $itemsAktif->count() }}</span>
                    <span class="text-hairline dark:text-gray-600">|</span>
                    <span class="inline-block w-2 h-2 rounded-full bg-error"></span>
                    <span class="text-muted dark:text-gray-400">Non-Aktif</span>
                    <span class="font-bold text-error dark:text-red-400">{{ $itemsNonAktif->count() }}</span>
                </div>
                <span class="hidden w-px h-4 sm:inline-block bg-hairline dark:bg-gray-600"></span>
                <div class="flex items-center gap-2">
                    <span class="px-1.5 py-0.5 rounded bg-surface-card dark:bg-gray-700/60 font-semibold text-[10px] uppercase tracking-wider text-muted dark:text-gray-300">Tempat Tidur</span>
                    <span class="inline-block w-2 h-2 rounded-full bg-success"></span>
                    <span class="text-muted dark:text-gray-400">Aktif</span>
                    <span class="font-bold text-success dark:text-emerald-400">{{ (int) $itemsAktif->sum('jumlah_bed') }}</span>
                    <span class="text-hairline dark:text-gray-600">|</span>
                    <span class="inline-block w-2 h-2 rounded-full bg-error"></span>
                    <span class="text-muted dark:text-gray-400">Non-Aktif</span>
                    <span class="font-bold text-error dark:text-red-400">{{ (int) $itemsNonAktif->sum('jumlah_bed') }}</span>
                </div>
            </div>

            <div class="flex flex-col flex-1 min-h-0 mt-3 bg-canvas border shadow-sm border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                <div class="flex-1 min-h-0 overflow-auto rounded-t-2xl">
                    <table class="ds-table">
                        <thead class="sticky top-0 z-10">
                            <tr class="text-left">
                                <th>Kamar</th>
                                @if ($filterLocation === 'belum')
                                    <th>Bangsal</th>
                                @endif
                                <th>Kelas</th>
                                <th>Kode BPJS · SIRS · Location</th>
                                <th class="ds-c">Bed</th>
                                <th class="ds-c">Status</th>
                                <th class="ds-c">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($this->rooms as $room)
                                @php $isActive = (string) $room->active_status === '1'; @endphp
                                <tr wire:key="room-{{ $room->room_id }}" wire:click="selectRoom('{{ $room->room_id }}')"
                                    class="cursor-pointer transition {{ $isActive ? 'hover:bg-surface-soft dark:hover:bg-gray-800/60' : 'bg-red-50/60 dark:bg-red-900/15 hover:bg-red-100/60 dark:hover:bg-red-900/25' }}">
                                    <td>
                                        <div class="text-base font-semibold text-ink dark:text-white">{{ $room->room_name }}</div>
                                        <div class="mt-0.5 text-xs text-muted dark:text-gray-400">
                                            <span class="font-mono">{{ $room->room_id }}</span>
                                            @if ($filterLocation === 'belum')
                                                · {{ number_format($room->jumlah_pakai ?? 0, 0, ',', '.') }} masuk rawat dalam {{ CakupanLocationKamar::HARI_PEMAKAIAN }} hari
                                            @endif
                                        </div>
                                    </td>
                                    @if ($filterLocation === 'belum')
                                        <td class="text-sm">{{ $room->bangsal_name }}</td>
                                    @endif
                                    <td class="text-sm">{{ $room->class_desc ?? 'Kelas ' . $room->class_id }}</td>
                                    <td>
                                        <div class="flex flex-wrap items-center gap-1.5 text-xs">
                                            @include('pages.master.master-kamar.kamar.kode-integrasi-kamar', ['room' => $room])
                                        </div>
                                    </td>
                                    <td class="ds-c"><x-badge variant="info">{{ $room->jumlah_bed }} Bed</x-badge></td>
                                    <td class="ds-c" wire:click.stop>
                                        @can('master.kamar.ubah')
                                            <x-toggle :current="(string) $room->active_status" trueValue="1" falseValue="0"
                                                wireClick="toggleActiveRoom('{{ $room->room_id }}')">
                                                {{ $isActive ? 'Aktif' : 'Non Aktif' }}
                                            </x-toggle>
                                        @else
                                            <x-badge :variant="$isActive ? 'success' : 'gray'">{{ $isActive ? 'Aktif' : 'Non Aktif' }}</x-badge>
                                        @endcan
                                    </td>
                                    <td class="ds-c" wire:click.stop>
                                        <div class="flex justify-center gap-2">
                                            @can('master.kamar.ubah')
                                                <x-action-edit wire:click="openEditKamar('{{ $room->room_id }}')" />
                                            @endcan
                                            @can('master.kamar.hapus')
                                                <x-action-delete :action="'requestDeleteKamar(\'' . $room->room_id . '\')'"
                                                    title="Hapus Kamar" message="Yakin hapus kamar {{ $room->room_name }}?" />
                                            @endcan
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="px-6 py-10">
                                        <div class="flex flex-col items-center justify-center gap-3">
                                            <svg class="w-12 h-12 text-muted-soft" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M20 13V6a2 2 0 00-2-2H6a2 2 0 00-2 2v7m16 0v5a2 2 0 01-2 2H6a2 2 0 01-2-2v-5m16 0h-2.586a1 1 0 00-.707.293l-2.414 2.414a1 1 0 01-.707.293h-3.172a1 1 0 01-.707-.293l-2.414-2.414A1 1 0 006.586 13H4" /></svg>
                                            <p class="text-base font-medium text-muted dark:text-gray-400">
                                                {{ $filterLocation === 'belum' ? 'Semua kamar aktif sudah punya Location.' : 'Tidak ada kamar untuk bangsal ini.' }}
                                            </p>
                                        </div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="sticky bottom-0 z-10 px-4 py-3 border-t bg-canvas border-hairline rounded-b-2xl dark:bg-gray-900 dark:border-gray-700">
                    {{ $this->rooms->links() }}
                </div>
            </div>
        </div>
    @endif
</div>
