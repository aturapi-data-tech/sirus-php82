<?php

use Livewire\Component;
use Livewire\WithPagination;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;

new class extends Component {
    use WithPagination;

    public string $searchKeyword = '';
    public int $itemsPerPage = 10;

    /** Daftar accdoc_id yang sedang di-expand (tampilin paket di expand row). */
    public array $expanded = [];

    /** Cache paket per accdoc_id: ['accdoc_id' => ['others' => [...], 'products' => [...]]] */
    public array $paketCache = [];

    /* -------------------- PANEL TARIF PER KELAS (klik baris → panel kanan) -------------------- */
    public ?string $selectedAccdocId = null;
    public string $selectedAccdocDesc = '';

    /** Matrix kelas rawat × tarif jasa terpilih: ['id', 'class_id', 'class_desc', 'actd_price', 'actd_price_bpjs'] */
    public array $tarifKelas = [];

    /** Tarif dasar utk inline edit di tabel, key = accdoc_id: ['accdoc_price' => int, 'accdoc_price_bpjs' => int] */
    public array $hargaDasar = [];

    public function updatedSearchKeyword(): void
    {
        $this->resetPage();
    }

    public function updatedItemsPerPage(): void
    {
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->reset(['searchKeyword']);
        $this->itemsPerPage = 10;
        $this->resetPage();
    }

    public function toggleExpand(string $accdocId): void
    {
        if (in_array($accdocId, $this->expanded, true)) {
            $this->expanded = array_values(array_diff($this->expanded, [$accdocId]));
            return;
        }

        $this->expanded[] = $accdocId;
        $this->loadPaket($accdocId);
    }

    private function loadPaket(string $accdocId): void
    {
        $others = DB::table('rsmst_accdocothers as ap')
            ->leftJoin('rsmst_others as o', 'o.other_id', '=', 'ap.other_id')
            ->where('ap.accdoc_id', $accdocId)
            ->select('ap.other_id', 'o.other_desc', 'ap.accdother_price')
            ->orderBy('ap.other_id')
            ->get()
            ->map(fn($r) => (array) $r)
            ->toArray();

        $products = DB::table('rsmst_accdocproducts as ap')
            ->leftJoin('immst_products as p', 'p.product_id', '=', 'ap.product_id')
            ->where('ap.accdoc_id', $accdocId)
            ->select('ap.product_id', 'p.product_name', 'ap.accdprod_qty', 'p.sales_price')
            ->orderBy('ap.product_id')
            ->get()
            ->map(fn($r) => (array) $r)
            ->toArray();

        $this->paketCache[$accdocId] = ['others' => $others, 'products' => $products];
    }

    #[Authorize('master.jasa-dokter.tambah')]
    public function openCreate(): void
    {
        $this->dispatch('master.jasa-dokter.openCreate');
    }

    #[Authorize('master.jasa-dokter.ubah')]
    public function openEdit(string $accdocId): void
    {
        $this->dispatch('master.jasa-dokter.openEdit', accdocId: $accdocId);
    }

    #[Authorize('master.jasa-dokter.hapus')]
    public function requestDelete(string $accdocId): void
    {
        $this->dispatch('master.jasa-dokter.requestDelete', accdocId: $accdocId);
    }

    #[Authorize('master.jasa-dokter.ubah')]
    public function toggleActive(string $accdocId): void
    {
        $this->dispatch('master.jasa-dokter.toggleActive', accdocId: $accdocId);
    }

    #[On('master.jasa-dokter.saved')]
    public function refreshAfterSaved(): void
    {
        // Invalidate paket cache supaya expand-row reload data terbaru.
        $this->paketCache = [];
        $this->resetPage();

        // Sinkronkan panel tarif: jasa terpilih bisa saja di-rename / dihapus.
        if ($this->selectedAccdocId) {
            $row = DB::table('rsmst_accdocs')->where('accdoc_id', $this->selectedAccdocId)->first();
            if ($row) {
                $this->selectedAccdocDesc = (string) ($row->accdoc_desc ?? '');
                $this->loadTarifKelas();
            } else {
                $this->resetPanelTarif();
            }
        }
    }

    /* ===============================
     | PANEL TARIF PER KELAS (rsmst_actdclasses)
     | Klik baris jasa → panel kanan, pola master kamar.
     =============================== */
    public function selectJasa(string $accdocId, string $accdocDesc): void
    {
        $this->selectedAccdocId = $accdocId;
        $this->selectedAccdocDesc = $accdocDesc;
        $this->loadTarifKelas();
    }

    private function resetPanelTarif(): void
    {
        $this->selectedAccdocId = null;
        $this->selectedAccdocDesc = '';
        $this->tarifKelas = [];
    }

    private function loadTarifKelas(): void
    {
        if (!$this->selectedAccdocId) {
            $this->tarifKelas = [];
            return;
        }

        // Oracle treats '' as NULL — pakai whereNotNull saja.
        $kelas = DB::table('rsmst_class')->whereNotNull('class_desc')->orderBy('class_id')->select('class_id', 'class_desc')->get();

        $existing = DB::table('rsmst_actdclasses')->where('accdoc_id', $this->selectedAccdocId)->select('id', 'class_id', 'actd_price', 'actd_price_bpjs')->get()->keyBy('class_id');

        // Auto-entry: kelas yang belum punya baris diisi dari Tarif Umum/BPJS jasa lalu di-insert (baris yang sudah ada tidak ditimpa).
        $base = DB::table('rsmst_accdocs')->where('accdoc_id', $this->selectedAccdocId)->select('accdoc_price', 'accdoc_price_bpjs')->first();
        $basePrice = (int) ($base->accdoc_price ?? 0);
        $baseBpjs = (int) ($base->accdoc_price_bpjs ?? 0);
        $missing = $kelas->filter(fn($k) => !isset($existing[$k->class_id]));
        if ($missing->isNotEmpty() && ($basePrice > 0 || $baseBpjs > 0)) {
            DB::transaction(function () use ($missing, $basePrice, $baseBpjs) {
                $nextId = (int) (DB::table('rsmst_actdclasses')->max('id') ?? 0) + 1;
                foreach ($missing as $k) {
                    DB::table('rsmst_actdclasses')->insert([
                        'id' => $nextId,
                        'accdoc_id' => $this->selectedAccdocId,
                        'class_id' => (int) $k->class_id,
                        'actd_price' => $basePrice,
                        'actd_price_bpjs' => $baseBpjs,
                    ]);
                    $nextId++;
                }
            });
            $existing = DB::table('rsmst_actdclasses')->where('accdoc_id', $this->selectedAccdocId)->select('id', 'class_id', 'actd_price', 'actd_price_bpjs')->get()->keyBy('class_id');
        }

        $this->tarifKelas = $kelas
            ->map(function ($k) use ($existing) {
                $row = $existing[$k->class_id] ?? null;
                return [
                    'id' => $row->id ?? null,
                    'class_id' => (int) $k->class_id,
                    'class_desc' => (string) $k->class_desc,
                    'actd_price' => (int) ($row->actd_price ?? 0),
                    'actd_price_bpjs' => (int) ($row->actd_price_bpjs ?? 0),
                ];
            })
            ->values()
            ->toArray();
    }

    /** Upsert satu baris tarif kelas (pola rsmst_docvisits) — baris semua-nol dihapus. */
    private function persistTarifKelasRow(int $idx): void
    {
        $row = $this->tarifKelas[$idx];
        $allZero = (int) $row['actd_price'] === 0 && (int) $row['actd_price_bpjs'] === 0;

        $payloadKelas = [
            'actd_price' => (int) ($row['actd_price'] ?? 0),
            'actd_price_bpjs' => (int) ($row['actd_price_bpjs'] ?? 0),
        ];

        if ($row['id']) {
            if ($allZero) {
                DB::table('rsmst_actdclasses')->where('id', $row['id'])->delete();
                $this->tarifKelas[$idx]['id'] = null;
            } else {
                DB::table('rsmst_actdclasses')->where('id', $row['id'])->update($payloadKelas);
            }
        } elseif (!$allZero) {
            $nextId = (int) (DB::table('rsmst_actdclasses')->max('id') ?? 0) + 1;
            DB::table('rsmst_actdclasses')->insert([
                'id' => $nextId,
                'accdoc_id' => $this->selectedAccdocId,
                'class_id' => (int) $row['class_id'],
                ...$payloadKelas,
            ]);
            $this->tarifKelas[$idx]['id'] = $nextId;
        }
    }

    /** Auto-save saat blur/Enter di input panel (x-text-input-number sync via $wire.set). */
    public function updatedTarifKelas($value, string $key): void
    {
        Gate::authorize('master.jasa-dokter.ubah');

        $segments = explode('.', $key); // "{idx}.{field}"
        if (count($segments) !== 2) {
            return;
        }
        [$idx, $field] = $segments;
        $idx = (int) $idx;

        if (!$this->selectedAccdocId || !isset($this->tarifKelas[$idx]) || !in_array($field, ['actd_price', 'actd_price_bpjs'], true)) {
            return;
        }

        if (!is_numeric($value) || (int) $value < 0) {
            $this->dispatch('toast', type: 'error', message: 'Tarif harus berupa angka.');
            return;
        }

        try {
            $this->persistTarifKelasRow($idx);
            $this->dispatch('toast', type: 'success', message: 'Tarif kelas tersimpan.');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal simpan: ' . $e->getMessage());
        }
    }

    #[Authorize('master.jasa-dokter.ubah')]
    public function copyTarifKelasDariBaris(int $idxSource): void
    {
        if (!isset($this->tarifKelas[$idxSource])) {
            return;
        }
        $src = $this->tarifKelas[$idxSource];
        foreach ($this->tarifKelas as $i => $row) {
            if ($i === $idxSource) {
                continue;
            }
            $this->tarifKelas[$i]['actd_price'] = $src['actd_price'];
            $this->tarifKelas[$i]['actd_price_bpjs'] = $src['actd_price_bpjs'];
        }

        try {
            DB::transaction(function () {
                foreach (array_keys($this->tarifKelas) as $i) {
                    $this->persistTarifKelasRow($i);
                }
            });
            $this->dispatch('toast', type: 'success', message: 'Tarif disalin ke semua kelas & tersimpan.');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal simpan: ' . $e->getMessage());
        }
    }

    protected function rules(): array
    {
        return [
            'tarifKelas.*.actd_price' => ['nullable', 'numeric', 'min:0'],
            'tarifKelas.*.actd_price_bpjs' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    protected function messages(): array
    {
        return [
            'tarifKelas.*.actd_price.numeric' => ':attribute harus berupa angka.',
            'tarifKelas.*.actd_price.min' => ':attribute minimal :min.',
            'tarifKelas.*.actd_price_bpjs.numeric' => ':attribute harus berupa angka.',
            'tarifKelas.*.actd_price_bpjs.min' => ':attribute minimal :min.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'tarifKelas.*.actd_price' => 'Tarif Umum',
            'tarifKelas.*.actd_price_bpjs' => 'Tarif BPJS',
        ];
    }

    #[Authorize('master.jasa-dokter.ubah')]
    public function saveTarifKelas(): void
    {
        if (!$this->selectedAccdocId) {
            return;
        }

        $this->validate();

        try {
            DB::transaction(function () {
                foreach (array_keys($this->tarifKelas) as $i) {
                    $this->persistTarifKelasRow($i);
                }
            });

            $this->loadTarifKelas();
            $this->dispatch('toast', type: 'success', message: 'Tarif per kelas berhasil disimpan.');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal simpan: ' . $e->getMessage());
        }
    }

    /** Rekap Aktif dari SEMUA baris pada pencarian aktif (bukan halaman yang tampil). NULL = aktif, sama dengan LOV & tarif downtime. */
    #[Computed]
    public function jumlahAktif(): int
    {
        $query = DB::table('rsmst_accdocs')->whereRaw("NVL(active_status,'1') = '1'");
        $keyword = trim($this->searchKeyword);
        if ($keyword !== '') {
            $upper = mb_strtoupper($keyword);
            $query->where(function ($q) use ($upper) {
                $q->whereRaw('UPPER(accdoc_id) LIKE ?', ["%{$upper}%"])->orWhereRaw('UPPER(accdoc_desc) LIKE ?', ["%{$upper}%"]);
            });
        }

        return $query->count();
    }

    #[Computed]
    public function rows()
    {
        $query = DB::table('rsmst_accdocs')->select('accdoc_id', 'accdoc_desc', 'accdoc_price', 'accdoc_price_bpjs', 'active_status');

        $keyword = trim($this->searchKeyword);
        if ($keyword !== '') {
            $upper = mb_strtoupper($keyword);
            $query->where(function ($q) use ($upper) {
                $q->whereRaw('UPPER(accdoc_id) LIKE ?', ["%{$upper}%"])->orWhereRaw('UPPER(accdoc_desc) LIKE ?', ["%{$upper}%"]);
            });
        }

        $rows = $query->orderBy('accdoc_desc')->paginate($this->itemsPerPage);

        // Snapshot tarif dasar halaman ini utk inline edit (binding x-text-input-number).
        foreach ($rows->items() as $r) {
            $this->hargaDasar[$r->accdoc_id] = [
                'accdoc_price' => (int) ($r->accdoc_price ?? 0),
                'accdoc_price_bpjs' => (int) ($r->accdoc_price_bpjs ?? 0),
            ];
        }

        return $rows;
    }

    /**
     * Inline edit tarif dasar di tabel — auto-save saat blur
     * (x-text-input-number sync via $wire.set, bukan .live).
     */
    public function updatedHargaDasar($value, string $key): void
    {
        Gate::authorize('master.jasa-dokter.ubah');

        $segments = explode('.', $key);
        $field = array_pop($segments);
        $accdocId = implode('.', $segments);

        if (!in_array($field, ['accdoc_price', 'accdoc_price_bpjs'], true) || $accdocId === '') {
            return;
        }

        if (!is_numeric($value) || (int) $value < 0) {
            $this->dispatch('toast', type: 'error', message: 'Tarif harus berupa angka.');
            return;
        }

        DB::table('rsmst_accdocs')->where('accdoc_id', $accdocId)->update([$field => (int) $value]);
        $this->dispatch('toast', type: 'success', message: 'Tarif dasar tersimpan.');
    }

    public function formatRupiah($price): string
    {
        return 'Rp ' . number_format((int) ($price ?? 0), 0, ',', '.');
    }
};
?>

<div>
    <x-page-title
        title="Master Jasa Dokter"
        subtitle="Kelola tarif jasa dokter (Umum & BPJS) beserta paket bundling lain-lain dan obat." />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-900">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-2 pb-6">

            {{-- REKAP --}}
            @php
                $rekap = $this->rows;
                $totalRows = $rekap->total();
                $aktif = $this->jumlahAktif;
                $nonAktif = $totalRows - $aktif;
            @endphp

            {{-- TOOLBAR --}}
            <div class="sticky z-30 px-4 py-3 bg-surface-soft border-b border-hairline top-20 dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
                    <div class="flex flex-col gap-2 sm:flex-row sm:items-center w-full lg:max-w-2xl">
                        <div class="w-full sm:max-w-xs">
                            <x-input-label for="searchKeyword" value="Cari Jasa Dokter" class="sr-only" />
                            {{-- TANPA wire:key — key dinamis (now()) bikin input remount tiap render → fokus hilang saat ketik --}}
                            <x-text-input id="searchKeyword" type="text" wire:model.live.debounce.300ms="searchKeyword"
                                placeholder="Cari jasa dokter (kode / nama)..." class="block w-full" />
                        </div>
                        <div class="flex items-center gap-3 text-xs flex-wrap shrink-0">
                            <div class="flex items-center gap-1.5">
                                <span class="text-muted dark:text-gray-400">Total</span>
                                <span class="font-bold text-ink dark:text-gray-200">{{ $totalRows }}</span>
                            </div>
                            <span class="text-muted-soft dark:text-gray-600">|</span>
                            <div class="flex items-center gap-1.5">
                                <span class="inline-block w-2 h-2 rounded-full bg-emerald-500"></span>
                                <span class="text-muted dark:text-gray-400">Aktif</span>
                                <span class="font-bold text-emerald-600 dark:text-emerald-400">{{ $aktif }}</span>
                            </div>
                            <span class="text-muted-soft dark:text-gray-600">|</span>
                            <div class="flex items-center gap-1.5">
                                <span class="inline-block w-2 h-2 rounded-full bg-red-400"></span>
                                <span class="text-muted dark:text-gray-400">Non-Aktif</span>
                                <span class="font-bold text-red-500 dark:text-red-400">{{ $nonAktif }}</span>
                            </div>
                        </div>
                    </div>
                    <div class="flex items-center justify-end gap-2">
                        <div class="w-28">
                            <x-input-label for="itemsPerPage" value="Per halaman" class="sr-only" />
                            <x-select-input id="itemsPerPage" wire:model.live="itemsPerPage">
                                <option value="10">10</option>
                                <option value="20">20</option>
                                <option value="50">50</option>
                                <option value="100">100</option>
                            </x-select-input>
                        </div>
                        @can('master.jasa-dokter.tambah')
                        <x-primary-button type="button" wire:click="openCreate">
                            <x-ikon nama="tambah" />
                            Tambah Jasa Dokter
                        </x-primary-button>
                        @endcan
                        <x-toolbar-refresh-reset :label="null" />
                    </div>
                </div>
            </div>

            {{-- TABLE (kiri) + PANEL TARIF PER KELAS (kanan) — pola master kamar --}}
            <div class="mt-4 grid grid-cols-1 lg:grid-cols-5 gap-4 flex-1 min-h-0">
            <div class="lg:col-span-3 flex flex-col min-h-0 bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                    <table class="ds-table">
                        <thead class="sticky top-0 z-10">
                            <tr class="text-left">
                                <th class="w-8"></th>
                                <th>Kode / Nama</th>
                                <th class="!text-right">Tarif (Umum / BPJS)</th>
                                <th class="ds-c">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($this->rows as $row)
                                @php
                                    $isExpanded = in_array($row->accdoc_id, $expanded, true);
                                    $isSelected = $selectedAccdocId === (string) $row->accdoc_id;
                                @endphp

                                {{-- Klik baris → panel tarif per kelas di kanan --}}
                                <tr wire:key="jd-row-{{ $row->accdoc_id }}"
                                    wire:click="selectJasa('{{ $row->accdoc_id }}', '{{ addslashes($row->accdoc_desc) }}')"
                                    class="cursor-pointer transition {{ $isSelected ? 'bg-surface-strong dark:bg-gray-700/60' : '' }}">
                                    <td class="px-6 py-4 text-center" wire:click.stop>
                                        <button type="button" wire:click="toggleExpand('{{ $row->accdoc_id }}')"
                                            class="inline-flex items-center justify-center w-6 h-6 rounded text-muted hover:bg-surface-strong dark:hover:bg-gray-700 transition"
                                            title="Lihat paket">
                                            <svg class="w-4 h-4 transition-transform {{ $isExpanded ? 'rotate-90' : '' }}"
                                                fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                    d="M9 5l7 7-7 7" />
                                            </svg>
                                        </button>
                                    </td>
                                    <td class="px-6 py-4">
                                        <div class="font-medium text-ink dark:text-white">{{ $row->accdoc_desc }}</div>
                                        <div class="font-mono text-xs text-muted dark:text-gray-400">{{ $row->accdoc_id }}</div>
                                    </td>
                                    {{-- Tarif dasar (Umum + BPJS) digabung 1 kolom — inline edit, auto-save saat blur.
                                         Wrapper w-* — jangan andalkan w-* di komponen (kalah vs w-full bawaan). --}}
                                    <td class="px-6 py-4" wire:click.stop>
                                        <div class="ml-auto w-32 space-y-2">
                                            <div>
                                                <span class="block mb-0.5 text-xs text-muted dark:text-gray-400">Umum</span>
                                                <x-text-input-number wire:model="hargaDasar.{{ $row->accdoc_id }}.accdoc_price"
                                                    wire:key="hd-umum-{{ $row->accdoc_id }}" x-on:keydown.enter.prevent="$el.blur()" :disabled="auth()->user()->cannot('master.jasa-dokter.ubah')" />
                                            </div>
                                            <div>
                                                <span class="block mb-0.5 text-xs text-muted dark:text-gray-400">BPJS</span>
                                                <x-text-input-number wire:model="hargaDasar.{{ $row->accdoc_id }}.accdoc_price_bpjs"
                                                    wire:key="hd-bpjs-{{ $row->accdoc_id }}" x-on:keydown.enter.prevent="$el.blur()" :disabled="auth()->user()->cannot('master.jasa-dokter.ubah')" />
                                            </div>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4" wire:click.stop>
                                        <div class="flex flex-col items-center gap-2">
                                            @can('master.jasa-dokter.ubah')
                                            <x-toggle :current="(string) ($row->active_status ?? '1')" trueValue="1" falseValue="0"
                                                wireClick="toggleActive('{{ $row->accdoc_id }}')">
                                                {{ (string) ($row->active_status ?? '1') === '1' ? 'Aktif' : 'Tidak Aktif' }}
                                            </x-toggle>
                                            @else
                                            <x-badge :variant="(string) ($row->active_status ?? '1') === '1' ? 'success' : 'danger'">
                                                {{ (string) ($row->active_status ?? '1') === '1' ? 'Aktif' : 'Tidak Aktif' }}
                                            </x-badge>
                                            @endcan
                                            <div class="flex justify-center gap-2">
                                                @can('master.jasa-dokter.ubah')
                                                <x-action-edit wire:click="openEdit('{{ $row->accdoc_id }}')" />
                                                @endcan
                                                @can('master.jasa-dokter.hapus')
                                                <x-action-delete :action="'requestDelete(\'' . $row->accdoc_id . '\')'" title="Hapus Jasa Dokter"
                                                    message="Yakin hapus {{ $row->accdoc_desc }}? Paket-nya juga ikut terhapus." />
                                                @endcan
                                            </div>
                                        </div>
                                    </td>
                                </tr>

                                {{-- Expand row paket --}}
                                @if ($isExpanded)
                                    @php
                                        $paket = $paketCache[$row->accdoc_id] ?? ['others' => [], 'products' => []];
                                    @endphp
                                    <tr wire:key="jd-paket-{{ $row->accdoc_id }}" class="bg-surface-card dark:bg-gray-800/30">
                                        <td colspan="4" class="px-6 py-4 bg-surface-card dark:bg-gray-800/30">
                                            <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                                                {{-- Paket Lain-Lain --}}
                                                <div
                                                    class="bg-canvas border border-hairline dark:border-gray-700 dark:bg-gray-900 rounded-xl overflow-hidden">
                                                    <div
                                                        class="flex items-center justify-between px-4 py-2.5 border-b border-hairline dark:border-gray-700 bg-amber-50/50 dark:bg-amber-900/10">
                                                        <h4
                                                            class="text-xs font-semibold text-amber-700 dark:text-amber-300 uppercase tracking-wider">
                                                            Paket Lain-Lain
                                                        </h4>
                                                        <x-badge variant="gray">{{ count($paket['others']) }} item</x-badge>
                                                    </div>
                                                    <table class="w-full text-xs">
                                                        <thead class="bg-surface-card dark:bg-gray-800/50">
                                                            <tr class="text-left text-muted uppercase">
                                                                <th class="px-3 py-2 font-medium">Kode</th>
                                                                <th class="px-3 py-2 font-medium">Nama</th>
                                                                <th class="px-3 py-2 font-medium text-right">Harga</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody class="text-body divide-y divide-hairline-soft dark:divide-gray-800 dark:text-gray-400">
                                                            @forelse($paket['others'] as $other)
                                                                <tr wire:key="paket-dokter-other-{{ ($other['other_id'] ?? '') . '-' . $loop->index }}">
                                                                    <td
                                                                        class="px-3 py-2 font-mono text-xs text-muted">
                                                                        {{ $other['other_id'] }}
                                                                    </td>
                                                                    <td class="px-3 py-2">
                                                                        {{ $other['other_desc'] ?? '-' }}
                                                                    </td>
                                                                    <td class="px-3 py-2 text-right font-mono">
                                                                        {{ $this->formatRupiah($other['accdother_price'] ?? 0) }}
                                                                    </td>
                                                                </tr>
                                                            @empty
                                                                <tr>
                                                                    <td colspan="3"
                                                                        class="px-3 py-3 text-center text-muted italic">
                                                                        Belum ada paket lain-lain
                                                                    </td>
                                                                </tr>
                                                            @endforelse
                                                        </tbody>
                                                    </table>
                                                </div>

                                                {{-- Paket Obat --}}
                                                <div
                                                    class="bg-canvas border border-hairline dark:border-gray-700 dark:bg-gray-900 rounded-xl overflow-hidden">
                                                    <div
                                                        class="flex items-center justify-between px-4 py-2.5 border-b border-hairline dark:border-gray-700 bg-cyan-50/50 dark:bg-cyan-900/10">
                                                        <h4
                                                            class="text-xs font-semibold text-cyan-700 dark:text-cyan-300 uppercase tracking-wider">
                                                            Paket Obat
                                                        </h4>
                                                        <x-badge
                                                            variant="gray">{{ count($paket['products']) }} item</x-badge>
                                                    </div>
                                                    <table class="w-full text-xs">
                                                        <thead class="bg-surface-card dark:bg-gray-800/50">
                                                            <tr class="text-left text-muted uppercase">
                                                                <th class="px-3 py-2 font-medium">Kode</th>
                                                                <th class="px-3 py-2 font-medium">Produk</th>
                                                                <th class="px-3 py-2 font-medium text-right">Qty</th>
                                                                <th class="px-3 py-2 font-medium text-right">Harga
                                                                    Jual</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody class="text-body divide-y divide-hairline-soft dark:divide-gray-800 dark:text-gray-400">
                                                            @forelse($paket['products'] as $prod)
                                                                <tr>
                                                                    <td
                                                                        class="px-3 py-2 font-mono text-xs text-muted">
                                                                        {{ $prod['product_id'] }}
                                                                    </td>
                                                                    <td class="px-3 py-2">
                                                                        {{ $prod['product_name'] ?? '-' }}
                                                                    </td>
                                                                    <td class="px-3 py-2 text-right tabular-nums">
                                                                        {{ $prod['accdprod_qty'] ?? 1 }}
                                                                    </td>
                                                                    <td class="px-3 py-2 text-right font-mono">
                                                                        {{ $this->formatRupiah($prod['sales_price'] ?? 0) }}
                                                                    </td>
                                                                </tr>
                                                            @empty
                                                                <tr>
                                                                    <td colspan="4"
                                                                        class="px-3 py-3 text-center text-muted italic">
                                                                        Belum ada paket obat
                                                                    </td>
                                                                </tr>
                                                            @endforelse
                                                        </tbody>
                                                    </table>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                @endif
                            @empty
                                <tr>
                                    <td colspan="4" class="px-6 py-10 text-center text-muted dark:text-gray-400">
                                        Data jasa dokter belum ada.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                {{-- PAGINATION --}}
                <div
                    class="sticky bottom-0 z-10 px-4 py-3 bg-canvas border-t border-hairline rounded-b-2xl dark:bg-gray-900 dark:border-gray-700">
                    {{ $this->rows->links() }}
                </div>
            </div>

            {{-- PANEL TARIF PER KELAS (kanan) --}}
            <div class="lg:col-span-2 flex flex-col min-h-0 bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                <div class="px-4 py-3 border-b border-hairline dark:border-gray-700 rounded-t-2xl">
                    <h3 class="ds-title-sm">Tarif per Kelas Rawat</h3>
                    @if ($selectedAccdocId)
                        <div class="flex items-center justify-between gap-3 mt-1.5">
                            <div class="flex items-center gap-2 min-w-0">
                                <span class="px-1.5 py-0.5 text-xs font-mono font-semibold rounded bg-surface-strong/70 dark:bg-gray-700/60 text-muted dark:text-gray-300 shrink-0">{{ $selectedAccdocId }}</span>
                                <span class="text-sm font-semibold truncate text-ink dark:text-gray-200">{{ $selectedAccdocDesc }}</span>
                            </div>
                            <span class="text-caption text-muted dark:text-gray-400 shrink-0">
                                Tarif 0 = ikut tarif dasar
                            </span>
                        </div>
                    @endif
                </div>

                @if (!$selectedAccdocId)
                    <div class="flex flex-col items-center justify-center flex-1 py-12 text-muted-soft dark:text-gray-500">
                        <svg class="w-10 h-10 mb-3 opacity-40" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                                d="M9 7h6m0 10v-3m-3 3h.01M9 17h.01M9 14h.01M12 14h.01M15 11h.01M12 11h.01M9 11h.01M7 21h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z" />
                        </svg>
                        <p class="text-sm">Klik baris jasa dokter di sebelah kiri untuk kelola tarif per kelas.</p>
                    </div>
                @else
                    <div class="flex-1 min-h-0 overflow-y-auto p-4 space-y-3">

                        <div class="overflow-hidden border border-hairline dark:border-gray-700 rounded-xl">
                            <table class="w-full text-sm">
                                <thead class="bg-surface-card dark:bg-gray-800/50 text-xs text-muted uppercase">
                                    <tr class="text-left">
                                        <th class="px-3 py-2 font-medium">Kelas</th>
                                        <th class="px-3 py-2 font-medium">Umum</th>
                                        <th class="px-3 py-2 font-medium">BPJS</th>
                                        <th class="px-3 py-2 w-10 text-center font-medium" title="Salin tarif baris ke semua kelas lain">Copy</th>
                                    </tr>
                                </thead>
                                <tbody class="text-body divide-y divide-hairline-soft dark:divide-gray-800 dark:text-gray-400">
                                    @forelse ($tarifKelas as $idx => $rowKelas)
                                        <tr wire:key="tarif-kelas-{{ $selectedAccdocId }}-{{ $rowKelas['class_id'] }}">
                                            <td class="px-3 py-2 whitespace-nowrap">
                                                <div class="font-semibold text-ink dark:text-gray-200">{{ $rowKelas['class_desc'] }}</div>
                                                <div class="text-xs text-muted font-mono">ID: {{ $rowKelas['class_id'] }}</div>
                                            </td>
                                            <td class="px-2 py-2">
                                                <x-text-input-number wire:model="tarifKelas.{{ $idx }}.actd_price" x-on:keydown.enter.prevent="$el.blur()" :disabled="auth()->user()->cannot('master.jasa-dokter.ubah')" />
                                            </td>
                                            <td class="px-2 py-2">
                                                <x-text-input-number wire:model="tarifKelas.{{ $idx }}.actd_price_bpjs" x-on:keydown.enter.prevent="$el.blur()" :disabled="auth()->user()->cannot('master.jasa-dokter.ubah')" />
                                            </td>
                                            <td class="px-2 py-2 text-center">
                                                @can('master.jasa-dokter.ubah')
                                                <button type="button" wire:click="copyTarifKelasDariBaris({{ $idx }})"
                                                    wire:confirm="Salin tarif baris ini ke semua kelas lainnya?"
                                                    class="inline-flex items-center justify-center w-7 h-7 text-muted dark:text-gray-300 rounded-lg hover:bg-surface-soft dark:hover:bg-gray-700 transition"
                                                    title="Salin tarif baris ini ke semua kelas lain">
                                                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                            d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z" />
                                                    </svg>
                                                </button>
                                                @endcan
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="4" class="px-3 py-6 text-center text-xs text-muted italic">
                                                Data kelas belum tersedia.
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div class="sticky bottom-0 z-10 px-4 py-3 bg-canvas border-t border-hairline rounded-b-2xl dark:bg-gray-900 dark:border-gray-700 flex justify-end">
                        @can('master.jasa-dokter.ubah')
                        <x-primary-button type="button" wire:click="saveTarifKelas"
                            wire:loading.attr="disabled" wire:target="saveTarifKelas">
                            <span wire:loading.remove wire:target="saveTarifKelas" class="inline-flex items-center gap-2"><x-ikon nama="simpan" /> Simpan Tarif</span>
                            <span wire:loading wire:target="saveTarifKelas"><x-loading class="w-4 h-4" /> Menyimpan...</span>
                        </x-primary-button>
                        @endcan
                    </div>
                @endif
            </div>
            </div>

            {{-- Child actions component --}}
            <livewire:pages::master.master-jasa-dokter.jasa-dokter.master-jasa-dokter-actions
                wire:key="master-jd-actions" />
        </div>
    </div>
</div>
