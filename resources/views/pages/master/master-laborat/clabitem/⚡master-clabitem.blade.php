<?php

use Livewire\Component;
use Livewire\WithPagination;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Url;
use Illuminate\Support\Facades\DB;
use App\Support\CakupanLoincLab;

new class extends Component {
    use WithPagination;

    /* --- CLAB terpilih (dari event) --- */
    public ?string $selectedClabId = null;
    public string $selectedClabDesc = '';

    /* --- Filter --- */
    public string $searchItem = '';
    public int $itemsPerPage = 10;

    /** 'belum' = item tanpa LOINC lintas kategori, urut dari yang paling sering dipakai. */
    #[Url(as: 'loinc')]
    public string $filterLoinc = '';

    public function updatedFilterLoinc(): void
    {
        $this->resetPage('pageItem');
    }

    public function updatedSearchItem(): void
    {
        $this->resetPage('pageItem');
    }

    public function updatedItemsPerPage(): void
    {
        $this->resetPage('pageItem');
    }

    public function resetFilters(): void
    {
        $this->reset(['searchItem', 'filterLoinc']);
        $this->itemsPerPage = 10;
        $this->resetPage('pageItem');
    }

    /* --- Terima CLAB terpilih --- */
    #[On('clab.selected')]
    public function onClabSelected(string $clabId, string $clabDesc): void
    {
        $this->selectedClabId = $clabId;
        $this->selectedClabDesc = $clabDesc;
        $this->searchItem = '';
        $this->filterLoinc = '';
        $this->resetPage('pageItem');
    }

    /* --- Dispatch ke actions --- */
    #[Authorize('master.laborat.tambah')]
    public function openCreateClabitem(): void
    {
        if (!$this->selectedClabId) {
            return;
        }
        $this->dispatch('master.laborat.openCreateClabitem', clabId: $this->selectedClabId);
    }

    #[Authorize('master.laborat.ubah')]
    public function openEditClabitem(string $clabitemId, string $clabId, string $productId): void
    {
        $this->dispatch('master.laborat.openEditClabitem', clabitemId: $clabitemId, clabId: $clabId, productId: $productId);
    }

    #[Authorize('master.laborat.hapus')]
    public function requestDeleteClabitem(string $clabitemId, string $clabId, string $productId): void
    {
        $this->dispatch('master.laborat.deleteClabitem', clabitemId: $clabitemId, clabId: $clabId, productId: $productId);
    }

    /* --- Refresh setelah save/delete --- */
    #[On('master.laborat.saved')]
    public function afterSaved(string $entity): void
    {
        if ($entity === 'clabitem') {
            unset($this->computedPropertyCache);
            $this->resetPage('pageItem');
        }
    }

    /* --- Query CLABITEM --- */
    #[Computed]
    public function clabitems()
    {
        if (!$this->selectedClabId && $this->filterLoinc !== 'belum') {
            return null;
        }

        $q = DB::table('lbmst_clabitems')->select('clabitem_id', 'clabitem_desc', 'clab_id', 'product_id', 'is_group', 'clabitem_group', 'price', 'dosage', 'unit_desc', 'item_seq', 'item_code', 'normal_m', 'normal_f', 'low_limit_m', 'high_limit_m', 'low_limit_f', 'high_limit_f', 'low_limit_k', 'high_limit_k', 'critical_low_m', 'critical_high_m', 'critical_low_f', 'critical_high_f', 'critical_low_k', 'critical_high_k', 'unit_convert', 'lowhigh_status', 'hidden_status', 'status', 'loinc_code', 'loinc_display', 'nilai_kritis');
        $this->terapkanCakupan($q);

        if (trim($this->searchItem) !== '') {
            $kw = mb_strtoupper(trim($this->searchItem));
            $q->where(function ($sub) use ($kw) {
                $sub->whereRaw('UPPER(clabitem_desc) LIKE ?', ["%{$kw}%"])
                    ->orWhereRaw('UPPER(clabitem_id) LIKE ?', ["%{$kw}%"])
                    ->orWhereRaw('UPPER(item_code) LIKE ?', ["%{$kw}%"]);
            });
        }

        return $q->paginate($this->itemsPerPage, ['*'], 'pageItem');
    }

    /**
     * Rekap dihitung dari SEMUA item pada cakupan & pencarian aktif (bukan halaman yang tampil saja).
     * Nonaktif = status 'N'. Nilai lama '0'/'1' di kolom status adalah bawaan data lama — dipakai ratusan
     * ribu baris hasil — jadi tetap dihitung aktif. Hidden = hidden_status 'Y' (atau '1' data lama).
     */
    #[Computed]
    public function rekapItem(): array
    {
        if (!$this->selectedClabId && $this->filterLoinc !== 'belum') {
            return ['total' => 0, 'nonaktif' => 0, 'hidden' => 0];
        }

        $q = DB::table('lbmst_clabitems');
        $this->terapkanCakupan($q);
        if (trim($this->searchItem) !== '') {
            $kw = mb_strtoupper(trim($this->searchItem));
            $q->where(function ($sub) use ($kw) {
                $sub->whereRaw('UPPER(clabitem_desc) LIKE ?', ["%{$kw}%"])
                    ->orWhereRaw('UPPER(clabitem_id) LIKE ?', ["%{$kw}%"])
                    ->orWhereRaw('UPPER(item_code) LIKE ?', ["%{$kw}%"]);
            });
        }

        // Cakupan menambah ORDER BY & kolom jumlah_pakai — dibuang supaya hitungan agregat sah di Oracle.
        $row = $q->reorder()->select([])->selectRaw("COUNT(*) AS total, SUM(CASE WHEN status = 'N' THEN 1 ELSE 0 END) AS nonaktif, SUM(CASE WHEN hidden_status IN ('Y', '1') THEN 1 ELSE 0 END) AS hidden")->first();

        return ['total' => (int) ($row->total ?? 0), 'nonaktif' => (int) ($row->nonaktif ?? 0), 'hidden' => (int) ($row->hidden ?? 0)];
    }

    /** Mode biasa = item satu kategori; mode "belum LOINC" = lintas kategori, terbanyak dipakai dulu. */
    protected function terapkanCakupan($q): void
    {
        if ($this->filterLoinc === 'belum') {
            $q->leftJoin(DB::raw('(' . CakupanLoincLab::sqlPemakaian() . ') pakai'), 'pakai.clabitem_id_pakai', '=', 'lbmst_clabitems.clabitem_id')
                ->addSelect(DB::raw('NVL(pakai.jumlah_pakai, 0) AS jumlah_pakai'))
                ->whereRaw(CakupanLoincLab::syaratItem())
                ->whereRaw('TRIM(loinc_code) IS NULL')
                ->orderByRaw('NVL(pakai.jumlah_pakai, 0) DESC')
                ->orderBy('clabitem_desc');

            return;
        }

        $q->where('clab_id', $this->selectedClabId)->orderBy('item_seq')->orderBy('clabitem_desc');
    }
};
?>

<div class="flex flex-col h-full min-h-0">
    @if ($selectedClabId || $filterLoinc === 'belum')
        <div wire:loading.class="opacity-60" wire:target="onClabSelected" class="flex flex-col flex-1 min-h-0">

            {{-- Toolbar --}}
            <div
                class="sticky z-30 px-4 py-3 bg-surface-soft border-b border-hairline top-20 dark:bg-gray-900 dark:border-gray-700">
                <div class="flex items-center gap-2">
                    <div class="flex-1 min-w-0">
                        <x-text-input type="text" wire:model.live.debounce.300ms="searchItem"
                            placeholder="Cari pemeriksaan..." class="block w-full" />
                    </div>
                    <div class="flex items-center gap-2 shrink-0">
                        <div class="w-40">
                            <x-select-input wire:model.live="filterLoinc" aria-label="Filter LOINC">
                                <option value="">{{ $selectedClabId ? 'Kategori terpilih' : 'Pilih kategori' }}</option>
                                <option value="belum">Semua belum LOINC</option>
                            </x-select-input>
                        </div>
                        <div class="w-20">
                            <x-select-input wire:model.live="itemsPerPage" aria-label="Baris per halaman">
                                <option value="10">10</option>
                                <option value="15">15</option>
                                <option value="20">20</option>
                                <option value="50">50</option>
                            </x-select-input>
                        </div>
                        @if ($selectedClabId)
                            @can('master.laborat.tambah')
                            <x-primary-button type="button" wire:click="openCreateClabitem" class="whitespace-nowrap">
                                <x-ikon nama="tambah" />
                                Tambah Pemeriksaan
                            </x-primary-button>
                            @endcan
                        @endif
                        <x-toolbar-refresh-reset :label="null" />
                    </div>
                </div>
            </div>

            {{-- Rekap --}}
            @php
                $rekapItem = $this->rekapItem;
                $totalItem = $rekapItem['total'];
                $aktifItem = $totalItem - $rekapItem['nonaktif'];
                $hiddenItem = $rekapItem['hidden'];
            @endphp
            <div
                class="flex items-center gap-3 px-5 py-2 border-b border-gray-100 dark:border-gray-800 bg-gray-50/60 dark:bg-gray-800/40 text-xs flex-wrap">
                <div class="flex items-center gap-1.5">
                    <span class="text-gray-400 dark:text-gray-500">Total</span>
                    <span class="font-bold text-gray-700 dark:text-gray-200">{{ $totalItem }} item</span>
                </div>
                <span class="text-gray-200 dark:text-gray-700">&middot;</span>
                <div class="flex items-center gap-1.5">
                    <span class="inline-block w-2 h-2 rounded-full bg-emerald-500"></span>
                    <span class="text-gray-500 dark:text-gray-400">Aktif</span>
                    <span class="font-bold text-emerald-600 dark:text-emerald-400">{{ $aktifItem }}</span>
                </div>
                @if ($hiddenItem > 0)
                    <span class="text-gray-200 dark:text-gray-700">&middot;</span>
                    <div class="flex items-center gap-1.5">
                        <span class="inline-block w-2 h-2 rounded-full bg-gray-400"></span>
                        <span class="text-gray-500 dark:text-gray-400">Hidden</span>
                        <span class="font-bold text-gray-500 dark:text-gray-400">{{ $hiddenItem }}</span>
                    </div>
                @endif
            </div>

            {{-- Tabel CLABITEM --}}
            <div class="flex flex-col flex-1 min-h-0 bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                    <table class="ds-table">
                        <thead class="sticky top-0 z-10">
                            <tr class="text-left">
                                <th>
                                    Pemeriksaan
                                    <span class="font-normal text-brand dark:text-brand-lime ml-1">&mdash;
                                        {{ $selectedClabDesc }}</span>
                                </th>
                                <th>Mapping</th>
                                <th class="text-right">Tarif</th>
                                <th>Nilai Rujukan</th>
                                <th class="ds-c">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($this->clabitems as $item)
                                @php
                                    $isGroup = $item->is_group === '1' || $item->is_group === 'Y';
                                    $isHidden = in_array($item->hidden_status, ['Y', '1'], true);
                                    $isNonaktif = $item->status === 'N';
                                @endphp

                                @php
                                    $isChild = !empty($item->clabitem_group);
                                @endphp

                                <tr wire:key="clabitem-{{ $item->clabitem_id }}-{{ $item->product_id }}"
                                    class="transition
                                           {{ $isGroup ? 'bg-emerald-50 dark:bg-emerald-900/15 font-semibold border-l-4 border-l-emerald-400 dark:border-l-emerald-500' : '' }}
                                           {{ $isChild && !$isGroup ? 'bg-gray-50/50 dark:bg-gray-800/30' : '' }}
                                           {{ $isHidden ? 'opacity-40' : '' }}">

                                    {{-- ITEM --}}
                                    <td
                                        class="py-4 align-top space-y-1 {{ $isChild && !$isGroup ? 'pl-12 pr-6' : 'px-6' }}">
                                        <div class="flex items-center gap-2">
                                            @if ($isGroup)
                                                <x-badge variant="info">Paket</x-badge>
                                            @elseif ($isChild)
                                                <span class="text-gray-300 dark:text-gray-600 mr-1">&#x251C;</span>
                                            @endif
                                            <span
                                                class="{{ $isGroup ? 'text-emerald-700 dark:text-emerald-300' : 'font-medium text-ink dark:text-white' }}">
                                                {{ $item->clabitem_desc }}
                                            </span>
                                            @if ($isNonaktif)
                                                <x-badge variant="danger">Nonaktif</x-badge>
                                            @endif
                                        </div>
                                        <div class="flex items-center gap-3 text-xs dark:text-gray-400" style="color:var(--muted)">
                                            <span class="font-mono">{{ $item->clabitem_id }}</span>
                                            @if ($item->unit_desc)
                                                <span>{{ $item->unit_desc }}</span>
                                            @endif
                                            @if ($item->item_seq)
                                                <span>Seq: {{ $item->item_seq }}</span>
                                            @endif
                                            @if (($item->nilai_kritis ?? 'N') === 'Y')
                                                <span
                                                    class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-[10px] font-bold bg-rose-100 text-rose-700 dark:bg-rose-900/30 dark:text-rose-300"
                                                    title="Auto-alert nilai kritis aktif untuk item ini">
                                                    <span
                                                        class="w-1.5 h-1.5 rounded-full bg-rose-500 animate-pulse"></span>
                                                    Nilai Kritis
                                                </span>
                                            @endif
                                        </div>
                                        @if ($filterLoinc === 'belum')
                                            <div class="text-xs font-normal text-muted">
                                                Dipakai {{ number_format($item->jumlah_pakai ?? 0, 0, ',', '.') }}x dalam {{ CakupanLoincLab::HARI_PEMAKAIAN }} hari
                                            </div>
                                        @endif
                                    </td>

                                    {{-- MAPPING --}}
                                    <td class="px-6 py-4 align-top">
                                        <div class="space-y-1 text-xs">
                                            @if ($item->item_code)
                                                <div class="flex items-center gap-1.5">
                                                    <span
                                                        class="px-1.5 py-0.5 rounded font-mono text-[10px] font-bold bg-amber-50 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300">Mindray</span>
                                                    <span
                                                        class="font-mono text-gray-600 dark:text-gray-300">{{ $item->item_code }}</span>
                                                </div>
                                            @endif
                                            {{-- Paket & item tersembunyi tidak dihitung cakupan LOINC, jadi kosongnya bukan "Belum". --}}
                                            @if (trim($item->loinc_code ?? '') !== '')
                                                <div class="flex items-center gap-1.5">
                                                    <span
                                                        class="px-1.5 py-0.5 rounded font-mono text-[10px] font-bold bg-teal-50 text-teal-700 dark:bg-teal-900/30 dark:text-teal-300">LOINC</span>
                                                    <span
                                                        class="font-mono text-gray-600 dark:text-gray-300">{{ $item->loinc_code }}</span>
                                                </div>
                                                @if (filled($item->loinc_display))
                                                    <div class="font-normal text-muted dark:text-gray-400">{{ $item->loinc_display }}</div>
                                                @endif
                                            @elseif (!$isGroup && !in_array($item->hidden_status, ['Y', '1'], true))
                                                <div class="flex items-center gap-1.5">
                                                    <span
                                                        class="px-1.5 py-0.5 rounded font-mono text-[10px] font-bold bg-teal-50 text-teal-700 dark:bg-teal-900/30 dark:text-teal-300">LOINC</span>
                                                    <x-badge variant="danger">Belum</x-badge>
                                                </div>
                                            @endif
                                        </div>
                                    </td>

                                    {{-- TARIF --}}
                                    <td class="px-6 py-4 align-top text-right">
                                        <span class="font-mono font-semibold text-ink dark:text-gray-200">
                                            {{ number_format($item->price ?? 0, 0, ',', '.') }}
                                        </span>
                                    </td>

                                    {{-- NILAI NORMAL --}}
                                    <td class="px-6 py-4 align-top">
                                        <div class="space-y-0.5 text-xs">
                                            @if ($item->lowhigh_status === 'Y' || $item->lowhigh_status === '1')
                                                {{-- Mode low-high --}}
                                                @if ($item->low_limit_m !== null || $item->high_limit_m !== null)
                                                    <div class="text-gray-500 dark:text-gray-400">
                                                        <span class="font-semibold text-blue-700 dark:text-blue-300" title="Laki-laki">L</span>:
                                                        {{ $item->low_limit_m ?? '-' }} -
                                                        {{ $item->high_limit_m ?? '-' }}
                                                    </div>
                                                @endif
                                                @if ($item->low_limit_f !== null || $item->high_limit_f !== null)
                                                    <div class="text-gray-500 dark:text-gray-400">
                                                        <span class="font-semibold text-pink-700 dark:text-pink-300" title="Perempuan">P</span>:
                                                        {{ $item->low_limit_f ?? '-' }} -
                                                        {{ $item->high_limit_f ?? '-' }}
                                                    </div>
                                                @endif
                                                @if ($item->low_limit_k !== null || $item->high_limit_k !== null)
                                                    <div class="text-gray-500 dark:text-gray-400">
                                                        <span class="font-semibold text-green-700 dark:text-green-300" title="Anak">A</span>:
                                                        {{ $item->low_limit_k ?? '-' }} -
                                                        {{ $item->high_limit_k ?? '-' }}
                                                    </div>
                                                @endif

                                                @php
                                                    $hasCrit =
                                                        ($item->nilai_kritis ?? 'N') === 'Y' &&
                                                        ($item->critical_low_m !== null || $item->critical_high_m !== null ||
                                                            $item->critical_low_f !== null || $item->critical_high_f !== null ||
                                                            $item->critical_low_k !== null || $item->critical_high_k !== null);
                                                @endphp
                                                @if ($hasCrit)
                                                    <div class="mt-1 pt-1 border-t border-rose-100 dark:border-rose-900/30 space-y-0.5">
                                                        <div class="text-[10px] font-bold text-rose-600 dark:text-rose-400">KRITIS</div>
                                                        @if ($item->critical_low_m !== null || $item->critical_high_m !== null)
                                                            <div class="text-rose-500 dark:text-rose-300">
                                                                <span class="font-semibold text-blue-700 dark:text-blue-300" title="Laki-laki">L</span>:
                                                                {{ $item->critical_low_m ?? '-' }} - {{ $item->critical_high_m ?? '-' }}
                                                            </div>
                                                        @endif
                                                        @if ($item->critical_low_f !== null || $item->critical_high_f !== null)
                                                            <div class="text-rose-500 dark:text-rose-300">
                                                                <span class="font-semibold text-pink-700 dark:text-pink-300" title="Perempuan">P</span>:
                                                                {{ $item->critical_low_f ?? '-' }} - {{ $item->critical_high_f ?? '-' }}
                                                            </div>
                                                        @endif
                                                        @if ($item->critical_low_k !== null || $item->critical_high_k !== null)
                                                            <div class="text-rose-500 dark:text-rose-300">
                                                                <span class="font-semibold text-green-700 dark:text-green-300" title="Anak">A</span>:
                                                                {{ $item->critical_low_k ?? '-' }} - {{ $item->critical_high_k ?? '-' }}
                                                            </div>
                                                        @endif
                                                    </div>
                                                @endif
                                            @elseif ($item->lowhigh_status === 'K')
                                                {{-- Semikuantitatif (kategori): teks rujukan sama untuk L/P, dibuat dari kategori --}}
                                                <div class="text-gray-600 dark:text-gray-400">
                                                    <span class="font-semibold text-amber-700 dark:text-amber-400">Kategori</span>: {{ $item->normal_m ?? '-' }}
                                                </div>
                                            @else
                                                {{-- Mode teks --}}
                                                @if ($item->normal_m)
                                                    <div class="text-gray-500 dark:text-gray-400">
                                                        <span class="font-semibold text-blue-700 dark:text-blue-300" title="Laki-laki">L</span>: {{ $item->normal_m }}
                                                    </div>
                                                @endif
                                                @if ($item->normal_f)
                                                    <div class="text-gray-500 dark:text-gray-400">
                                                        <span class="font-semibold text-pink-700 dark:text-pink-300" title="Perempuan">P</span>: {{ $item->normal_f }}
                                                    </div>
                                                @endif
                                            @endif
                                        </div>
                                    </td>

                                    {{-- AKSI --}}
                                    <td class="ds-c px-6 py-4 align-top">
                                        <div class="flex justify-center gap-2">
                                            @can('master.laborat.ubah')
                                            <x-action-edit wire:click="openEditClabitem('{{ $item->clabitem_id }}', '{{ $item->clab_id }}', '{{ $item->product_id }}')" />
                                            @endcan
                                            @can('master.laborat.hapus')
                                            <x-action-delete :action="'requestDeleteClabitem(\'' .
                                                $item->clabitem_id .
                                                '\', \'' .
                                                $item->clab_id .
                                                '\', \'' .
                                                $item->product_id .
                                                '\')'" title="Hapus Item"
                                                message="Yakin hapus item {{ $item->clabitem_desc }}?" />
                                            @endcan
                                        </div>
                                    </td>
                                </tr>

                            @empty
                                <tr>
                                    <td colspan="5" class="px-6 py-10">
                                        <div class="flex flex-col items-center justify-center gap-3">
                                            <svg class="w-12 h-12 text-muted-soft" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M20 13V6a2 2 0 00-2-2H6a2 2 0 00-2 2v7m16 0v5a2 2 0 01-2 2H6a2 2 0 01-2-2v-5m16 0h-2.586a1 1 0 00-.707.293l-2.414 2.414a1 1 0 01-.707.293h-3.172a1 1 0 01-.707-.293l-2.414-2.414A1 1 0 006.586 13H4" /></svg>
                                            <p class="text-base font-medium text-muted dark:text-gray-400">Belum ada pemeriksaan untuk kategori ini.</p>
                                        </div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div
                    class="sticky bottom-0 z-10 px-4 py-3 bg-canvas border-t border-hairline rounded-b-2xl dark:bg-gray-900 dark:border-gray-700">
                    {{ $this->clabitems->links() }}
                </div>
            </div>

        </div>
    @else
        <div class="flex flex-col items-center justify-center py-12 text-gray-400 dark:text-gray-500">
            <svg class="w-10 h-10 mb-3 opacity-40" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                    d="M19.428 15.428a2 2 0 00-1.022-.547l-2.387-.477a6 6 0 00-3.86.517l-.318.158a6 6 0 01-3.86.517L6.05 15.21a2 2 0 00-1.806.547M8 4h8l-1 1v5.172a2 2 0 00.586 1.414l5 5c1.26 1.26.367 3.414-1.415 3.414H4.828c-1.782 0-2.674-2.154-1.414-3.414l5-5A2 2 0 009 10.172V5L8 4z" />
            </svg>
            <p class="text-sm">Pilih kategori lab di sebelah kiri untuk melihat daftar pemeriksaan.</p>
        </div>
    @endif
</div>
