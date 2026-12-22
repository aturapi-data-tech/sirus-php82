<?php

use Livewire\Component;
use Livewire\WithPagination;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Url;
use Illuminate\Support\Facades\DB;
use App\Support\CakupanKfa;
use App\Support\Options\TakarObatOptions;

new class extends Component {
    use WithPagination;

    /* -------------------------
     | Filter & Pagination State
     * ------------------------- */
    public string $searchKeyword = '';
    public int $itemsPerPage = 10;

    /** 'belum' = obat aktif tanpa kode KFA, urut dari yang paling sering diresepkan. */
    #[Url(as: 'kfa')]
    public string $filterKfa = '';

    /** 'kosong' = obat (bukan alkes) yang Takar-nya belum diisi; selain itu = nama Takar; '' = semua. */
    #[Url(as: 'takar')]
    public string $filterTakar = '';

    /** '1' = aktif saja (bawaan), '0' = tidak aktif saja, '' = semua status. */
    #[Url(as: 'status')]
    public string $filterStatus = '1';

    /* -------------------------
     | Update Search Keyword
             * Fungsi: Reset halaman saat keyword berubah
     * ------------------------- */
    public function updatedSearchKeyword(): void
    {
        $this->resetPage();
    }

    /* -------------------------
     | Update Items Per Page
             * Fungsi: Reset halaman saat jumlah item per halaman berubah
     * ------------------------- */
    public function updatedItemsPerPage(): void
    {
        $this->resetPage();
    }

    public function updatedFilterKfa(): void
    {
        $this->resetPage();
    }

    public function updatedFilterTakar(): void
    {
        $this->resetPage();
    }

    public function updatedFilterStatus(): void
    {
        $this->resetPage();
    }

    /* -------------------------
     | Reset Filters
             * Fungsi: Reset keyword pencarian & per-halaman ke default
     * ------------------------- */
    public function resetFilters(): void
    {
        $this->reset(['searchKeyword', 'filterKfa', 'filterTakar', 'filterStatus']);
        $this->itemsPerPage = 10;
        $this->resetPage();
    }

    /* -------------------------
     | Open Create Modal
             * Fungsi: Trigger modal create di child component
     * ------------------------- */
    #[Authorize('master.obat.tambah')]
    public function openCreate(): void
    {
        $this->dispatch('master.obat.openCreate');
    }

    /* -------------------------
     | Open Edit Modal
             * Fungsi: Trigger modal edit di child component
     * ------------------------- */
    #[Authorize('master.obat.ubah')]
    public function openEdit(string $productId): void
    {
        $this->dispatch('master.obat.openEdit', productId: $productId);
    }

    /* -------------------------
     | Request Delete
             * Fungsi: Delegate proses delete ke child component (actions)
     * ------------------------- */
    #[Authorize('master.obat.hapus')]
    public function requestDelete(string $productId): void
    {
        $this->dispatch('master.obat.requestDelete', productId: $productId);
    }

    /* -------------------------
     | Refresh After Saved
             * Fungsi: Refresh grid setelah data disimpan dari child component
     * ------------------------- */
    #[On('master.obat.saved')]
    public function refreshAfterSaved(): void
    {
        // resetPage kadang tidak trigger kalau sudah di page 1 → paksa refresh
        $this->resetPage();
    }

    /* -------------------------
     | Base Query
             * Fungsi: Query builder dasar dengan filter search
     * ------------------------- */
    #[Computed]
    public function baseQuery()
    {
        $searchKeyword = trim($this->searchKeyword);

        $queryBuilder = DB::table('immst_products as p')
            ->leftJoin('immst_uoms as u', 'p.uom_id', '=', 'u.uom_id')
            ->leftJoin('immst_catproducts as c', 'p.cat_id', '=', 'c.cat_id')
            ->leftJoin('immst_groupproducts as g', 'p.grp_id', '=', 'g.grp_id')
            ->leftJoin('immst_suppliers as s', 'p.supp_id', '=', 's.supp_id')
            ->select(
                // Semua kolom dari immst_products
                'p.product_id',
                'p.product_name',
                'p.kode',
                'p.uom_id',
                'p.cat_id',
                'p.grp_id',
                'p.supp_id',
                'p.cost_price',
                'p.sales_price',
                'p.stock',
                'p.product_id_satusehat',
                'p.takar',
                'p.active_status',

                // Nama dari tabel relasi (untuk display)
                'u.uom_desc as uom_name',
                'c.cat_desc as cat_name',
                'g.grp_name',
                's.supp_name',
            );

        if ($this->filterKfa === 'belum') {
            $queryBuilder
                ->leftJoin(DB::raw('(' . CakupanKfa::sqlPemakaian() . ') pakai'), 'pakai.product_id_pakai', '=', 'p.product_id')
                ->addSelect(DB::raw('NVL(pakai.jumlah_pakai, 0) AS jumlah_pakai'))
                ->where('p.active_status', '1')
                ->whereIn('p.cat_id', CakupanKfa::KATEGORI_OBAT)
                ->whereRaw('TRIM(p.product_id_satusehat) IS NULL')
                ->orderByRaw('NVL(pakai.jumlah_pakai, 0) DESC');
        }

        // Takar menentukan bentuk obat yang dikirim ke SATUSEHAT; kosong = terkirim sebagai Tablet.
        if ($this->filterTakar === 'kosong') {
            $queryBuilder->whereIn('p.cat_id', CakupanKfa::KATEGORI_OBAT)->whereRaw('TRIM(p.takar) IS NULL');
        } elseif ($this->filterTakar !== '') {
            $queryBuilder->where('p.takar', $this->filterTakar);
        }

        // active_status '1'/'0'; NULL lama dianggap tidak aktif, sama dengan pemakai lain (where = '1').
        if ($this->filterStatus === '1') {
            $queryBuilder->where('p.active_status', '1');
        } elseif ($this->filterStatus === '0') {
            $queryBuilder->whereRaw("NVL(p.active_status, '0') <> '1'");
        }

        $queryBuilder->orderBy('p.product_name', 'asc');

        // Filter berdasarkan keyword pencarian
        if ($searchKeyword !== '') {
            $uppercaseKeyword = mb_strtoupper($searchKeyword);

            $queryBuilder->where(function ($subQuery) use ($uppercaseKeyword, $searchKeyword) {
                // Jika keyword adalah angka, cari di product_id
                if (ctype_digit($searchKeyword)) {
                    $subQuery->orWhere('p.product_id', $searchKeyword);
                }

                // Cari di semua kolom text
                $subQuery
                    ->orWhereRaw('UPPER(p.product_name) LIKE ?', ["%{$uppercaseKeyword}%"])
                    ->orWhereRaw('UPPER(p.kode) LIKE ?', ["%{$uppercaseKeyword}%"])
                    ->orWhereRaw('UPPER(u.uom_desc) LIKE ?', ["%{$uppercaseKeyword}%"])
                    ->orWhereRaw('UPPER(c.cat_desc) LIKE ?', ["%{$uppercaseKeyword}%"])
                    ->orWhereRaw('UPPER(s.supp_name) LIKE ?', ["%{$uppercaseKeyword}%"])
                    ->orWhereRaw('UPPER(g.grp_name) LIKE ?', ["%{$uppercaseKeyword}%"]);
            });
        }

        return $queryBuilder;
    }

    /* -------------------------
     | Rows (Paginated Data)
             * Fungsi: Data obat dengan pagination
     * ------------------------- */
    #[Computed]
    public function rows()
    {
        return $this->baseQuery()->paginate($this->itemsPerPage);
    }
};
?>

<div>
    {{-- Custom Scrollbar Style --}}
    <style>
        .scroll-container {
            scroll-behavior: smooth;
        }

        .scroll-container::-webkit-scrollbar {
            height: 8px;
            width: 8px;
        }

        .scroll-container::-webkit-scrollbar-track {
            background: #f1f1f1;
            border-radius: 4px;
        }

        .scroll-container::-webkit-scrollbar-thumb {
            background: #888;
            border-radius: 4px;
        }

        .scroll-container::-webkit-scrollbar-thumb:hover {
            background: #555;
        }

        .dark .scroll-container::-webkit-scrollbar-track {
            background: #374151;
        }

        .dark .scroll-container::-webkit-scrollbar-thumb {
            background: #6b7280;
        }

        .dark .scroll-container::-webkit-scrollbar-thumb:hover {
            background: #9ca3af;
        }
    </style>

    {{-- HEADER --}}
    <x-page-title
        title="Master Obat"
        subtitle="Kelola data obat & produk untuk aplikasi" />

    {{-- CONTENT --}}
    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-900">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-2 pb-6">

            {{-- TOOLBAR: Search + Filter + Action --}}
            <div
                class="sticky z-30 px-4 py-3 bg-surface-soft border-b border-hairline top-20 dark:bg-gray-900 dark:border-gray-700">

                <div class="flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
                    {{-- SEARCH --}}
                    <div class="w-full lg:max-w-md">
                        <x-input-label for="searchKeyword" value="Cari Obat" class="sr-only" />
                        <x-text-input id="searchKeyword" type="text" wire:model.live.debounce.300ms="searchKeyword"
                            placeholder="Cari obat..." class="block w-full" />
                    </div>

                    {{-- RIGHT ACTIONS --}}
                    <div class="flex items-center justify-end gap-2">
                        {{-- Filter status aktif --}}
                        <div class="w-40">
                            <x-input-label for="filterStatus" value="Filter Status" class="sr-only" />
                            <x-select-input id="filterStatus" wire:model.live="filterStatus">
                                <option value="1">Aktif</option>
                                <option value="0">Tidak aktif</option>
                                <option value="">Semua status</option>
                            </x-select-input>
                        </div>

                        {{-- Filter cakupan KFA --}}
                        <div class="w-56">
                            <x-input-label for="filterKfa" value="Filter KFA" class="sr-only" />
                            <x-select-input id="filterKfa" wire:model.live="filterKfa">
                                <option value="">Semua produk</option>
                                <option value="belum">Obat aktif belum KFA</option>
                            </x-select-input>
                        </div>

                        {{-- Filter Takar --}}
                        <div class="w-48">
                            <x-input-label for="filterTakar" value="Filter Takar" class="sr-only" />
                            <x-select-input id="filterTakar" wire:model.live="filterTakar">
                                <option value="">Semua takar</option>
                                <option value="kosong">Takar belum diisi</option>
                                @foreach (TakarObatOptions::daftar() as $opsiTakar)
                                    <option value="{{ $opsiTakar }}">{{ $opsiTakar }}</option>
                                @endforeach
                            </x-select-input>
                        </div>

                        {{-- Per Page Selector --}}
                        <div class="w-28">
                            <x-input-label for="itemsPerPage" value="Per halaman" class="sr-only" />
                            <x-select-input id="itemsPerPage" wire:model.live="itemsPerPage">
                                <option value="5">5</option>
                                <option value="7">7</option>
                                <option value="10">10</option>
                                <option value="15">15</option>
                                <option value="20">20</option>
                                <option value="100">100</option>
                            </x-select-input>
                        </div>

                        {{-- Tambah Obat Button --}}
                        @can('master.obat.tambah')
                        <x-primary-button type="button" wire:click="openCreate">
                            <x-ikon nama="tambah" />
                            Tambah Data Obat Baru
                        </x-primary-button>
                        @endcan

                        <x-toolbar-refresh-reset :label="null" />
                    </div>
                </div>
            </div>


            {{-- TABLE WRAPPER: card --}}
            <div
                class="mt-4 flex flex-col flex-1 min-h-0 bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900">

                {{-- TABLE SCROLL AREA --}}
                <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                    <table class="ds-table">
                        {{-- TABLE HEAD --}}
                        <thead class="sticky top-0 z-10">
                            <tr class="text-left">
                                <th class="min-w-[60px]">No</th>
                                <th class="min-w-[260px]">Produk</th>
                                <th class="min-w-[120px]">Kode KFA</th>
                                <th class="min-w-[100px]">Satuan</th>
                                <th class="min-w-[120px]">Takar</th>
                                <th class="min-w-[150px]">Kategori</th>
                                <th class="min-w-[180px]">Supplier</th>
                                <th class="text-right min-w-[140px]">Harga</th>
                                <th class="ds-c min-w-[120px]">Aksi</th>
                            </tr>
                        </thead>

                        {{-- TABLE BODY --}}
                        <tbody>
                            @forelse($this->rows as $row)
                                <tr wire:key="obat-row-{{ $row->product_id }}">

                                    <td class="ds-td-token">
                                        {{ ($this->rows->currentPage() - 1) * $this->rows->perPage() + $loop->iteration }}
                                    </td>

                                    <td class="px-6 py-4">
                                        <div class="font-medium text-gray-900 dark:text-white">
                                            {{ $row->product_name }}
                                            @if (($row->active_status ?? '') !== '1')
                                                <x-badge variant="danger">Tidak Aktif</x-badge>
                                            @endif
                                        </div>
                                        <div class="font-mono text-xs" style="color:var(--muted)">
                                            {{ $row->product_id }}@if (!empty($row->kode)) · {{ $row->kode }}@endif
                                        </div>
                                        @if ($filterKfa === 'belum')
                                            <div class="mt-1 text-xs" style="color:var(--muted)">
                                                Diresepkan {{ number_format($row->jumlah_pakai ?? 0, 0, ',', '.') }}x dalam {{ CakupanKfa::HARI_PEMAKAIAN }} hari
                                            </div>
                                        @endif
                                    </td>
                                    <td class="px-6 py-4">
                                        {{-- Alkes dkk tidak dihitung cakupan KFA, jadi kosongnya bukan "Belum". --}}
                                        @if (trim($row->product_id_satusehat ?? '') !== '')
                                            <span class="ds-td-token">{{ $row->product_id_satusehat }}</span>
                                        @elseif (in_array((string) $row->cat_id, CakupanKfa::KATEGORI_OBAT, true))
                                            <x-badge variant="danger">Belum</x-badge>
                                        @else
                                            <span style="color:var(--muted)">-</span>
                                        @endif
                                    </td>
                                    <td class="px-6 py-4">{{ $row->uom_name ?? '-' }}</td>
                                    <td class="px-6 py-4">
                                        @if (trim($row->takar ?? '') !== '')
                                            {{ $row->takar }}
                                        @elseif (in_array((string) $row->cat_id, CakupanKfa::KATEGORI_OBAT, true))
                                            <x-badge variant="danger">Belum</x-badge>
                                        @else
                                            <span class="text-muted dark:text-gray-400">-</span>
                                        @endif
                                    </td>
                                    <td class="px-6 py-4">
                                        <div>{{ $row->cat_name ?? '-' }}</div>
                                        @if (!empty($row->grp_name))
                                            <div class="text-xs" style="color:var(--muted)">{{ $row->grp_name }}</div>
                                        @endif
                                    </td>
                                    <td class="px-6 py-4">{{ $row->supp_name ?? '-' }}</td>
                                    <td class="px-6 py-4 text-right">
                                        <div class="font-medium text-gray-900 dark:text-white"><span class="text-xs font-normal" style="color:var(--muted)">Harga Jual:</span> Rp {{ number_format($row->sales_price ?? 0, 0, ',', '.') }}</div>
                                        <div class="text-xs" style="color:var(--muted)">Harga Beli: Rp {{ number_format($row->cost_price ?? 0, 0, ',', '.') }}</div>
                                        @if ((float) ($row->cost_price ?? 0) > 0 && (float) ($row->sales_price ?? 0) > 0)
                                            <div @class([
                                                'text-xs font-medium',
                                                'text-success-deep dark:text-green-300' => $row->sales_price > $row->cost_price,
                                                'text-error-deep dark:text-red-300' => $row->sales_price < $row->cost_price,
                                            ]) style="{{ $row->sales_price == $row->cost_price ? 'color:var(--muted)' : '' }}">
                                                {{ number_format(($row->sales_price - $row->cost_price) / $row->cost_price * 100, 1, ',', '.') }}% dari harga beli
                                            </div>
                                        @endif
                                    </td>

                                    <td class="ds-c px-6 py-4">
                                        <div class="flex justify-center gap-2">
                                            @can('master.obat.ubah')
                                            <x-action-edit wire:click="openEdit('{{ $row->product_id }}')" />
                                            @endcan
                                            @can('master.obat.hapus')
                                            <x-action-delete :action="'requestDelete(\'' . $row->product_id . '\')'"
                                                title="Hapus Obat"
                                                message="Yakin hapus data obat {{ $row->product_name }}?" />
                                            @endcan
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="9" class="px-6 py-10 text-center" style="color:var(--muted)">
                                        <div class="flex flex-col items-center justify-center gap-2">
                                            <svg class="w-12 h-12 text-gray-300 dark:text-gray-600" fill="none"
                                                stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                                                    d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                            </svg>
                                            <span>Data obat belum ada.</span>
                                        </div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

            </div>
            {{-- PAGINATION STICKY di bawah card --}}
            <div
                class="sticky bottom-0 z-10 px-4 py-3 bg-canvas border-t border-hairline rounded-b-2xl dark:bg-gray-900 dark:border-gray-700">
                {{ $this->rows->links() }}
            </div>
        </div>

        {{-- Child actions component (modal CRUD) --}}
        <livewire:pages::master.master-obat.master-obat-actions wire:key="master-obat-actions" />
    </div>
</div>
</div>
