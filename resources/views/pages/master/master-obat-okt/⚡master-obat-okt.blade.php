<?php

/**
 * Master Obat OKT — daftar obat yang dipantau khusus (narkotika, psikotropika, OKT).
 *
 * Sumber: RSMST_OKTS (satu kolom PRODUCT_ID, PK + FK ke IMMST_PRODUCTS), tabel warisan
 * Oracle Dev 6i. Dipakai Kartu Stock OKT Gudang & Apotek (gudang.kartu-stock-okt / -okt-apt) dan view lama
 * TKVIEW_SALDOAWALSTOCKOKTS. Hanya tambah & hapus — tak ada kolom lain untuk diubah.
 */

use Livewire\Component;
use Livewire\WithPagination;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Illuminate\Support\Facades\DB;

new class extends Component {
    use WithPagination;

    public string $searchKeyword = '';
    public int    $itemsPerPage  = 25;

    public function updatedSearchKeyword(): void { $this->resetPage(); }
    public function updatedItemsPerPage(): void  { $this->resetPage(); }

    public function resetFilters(): void
    {
        $this->reset(['searchKeyword']);
        $this->itemsPerPage = 25;
        $this->resetPage();
    }

    #[Authorize('master.obat-okt.tambah')]
    public function openCreate(): void
    {
        $this->dispatch('master.obat-okt.openCreate');
    }

    #[Authorize('master.obat-okt.hapus')]
    public function requestDelete(string $productId): void
    {
        $this->dispatch('master.obat-okt.requestDelete', productId: $productId);
    }

    #[On('master.obat-okt.saved')]
    public function refreshAfterSaved(): void
    {
        unset($this->rows);
    }

    #[Computed]
    public function rows()
    {
        $query = DB::table('rsmst_okts as o')
            ->leftJoin('immst_products as p', 'o.product_id', '=', 'p.product_id')
            ->leftJoin('immst_catproducts as c', 'p.cat_id', '=', 'c.cat_id')
            ->select('o.product_id', 'p.product_name', 'p.active_status', 'c.cat_desc')
            ->orderBy('p.product_name');

        if (trim($this->searchKeyword) !== '') {
            $keyword = mb_strtoupper(trim($this->searchKeyword));
            $query->where(function ($subQuery) use ($keyword) {
                $subQuery->whereRaw('UPPER(o.product_id) LIKE ?', ["%{$keyword}%"])
                    ->orWhereRaw('UPPER(p.product_name) LIKE ?', ["%{$keyword}%"]);
            });
        }

        return $query->paginate($this->itemsPerPage);
    }
};
?>

<div>
    <x-page-title
        title="Master Obat OKT"
        subtitle="Daftar obat yang dipantau khusus (narkotika, psikotropika, obat keras tertentu) — dipakai Kartu Stock OKT. Sumber: rsmst_okts." />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-900">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-2 pb-6">

            <div class="sticky z-30 px-4 py-3 bg-surface-soft border-b border-hairline top-20 dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
                    <div class="w-full lg:max-w-md">
                        <x-input-label for="searchKeyword" value="Cari Obat OKT" class="sr-only" />
                        <x-text-input id="searchKeyword" type="text"
                            wire:model.live.debounce.300ms="searchKeyword"
                            placeholder="Cari kode/nama obat..." class="block w-full" />
                    </div>
                    <div class="flex items-center justify-end gap-2">
                        <div class="w-28">
                            <x-input-label for="itemsPerPage" value="Per halaman" class="sr-only" />
                            <x-select-input id="itemsPerPage" wire:model.live="itemsPerPage">
                                <option value="10">10</option>
                                <option value="25">25</option>
                                <option value="50">50</option>
                                <option value="100">100</option>
                            </x-select-input>
                        </div>
                        @can('master.obat-okt.tambah')
                        <x-primary-button type="button" wire:click="openCreate">
                            <x-ikon nama="tambah" />
                            Tambah Obat OKT
                        </x-primary-button>
                        @endcan
                        <x-toolbar-refresh-reset :label="null" />
                    </div>
                </div>
            </div>

            <div class="mt-4 flex flex-col flex-1 min-h-0 bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                    <table class="ds-table">
                        <thead class="sticky top-0 z-10">
                            <tr class="text-left">
                                <th class="w-32">Product ID</th>
                                <th>Nama Obat</th>
                                <th class="w-48">Golongan (Master Obat)</th>
                                <th class="ds-c w-28">Status</th>
                                <th class="ds-c w-28">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($this->rows as $row)
                                <tr wire:key="obat-okt-{{ $row->product_id }}">
                                    <td class="ds-td-token">{{ $row->product_id }}</td>
                                    <td class="ds-td-strong">{{ $row->product_name ?: '—' }}</td>
                                    <td class="px-6 py-4">{{ $row->cat_desc ?: '—' }}</td>
                                    <td class="ds-c px-6 py-4">
                                        @if ($row->active_status === '1')
                                            <x-badge variant="success">Aktif</x-badge>
                                        @else
                                            <x-badge variant="danger">Nonaktif</x-badge>
                                        @endif
                                    </td>
                                    <td class="ds-c px-6 py-4">
                                        <div class="flex justify-center gap-2">
                                            @can('master.obat-okt.hapus')
                                            <x-action-delete :action="'requestDelete(\'' . $row->product_id . '\')'"
                                                title="Hapus dari Daftar OKT"
                                                message="Keluarkan {{ $row->product_id }} ({{ $row->product_name }}) dari daftar obat OKT? Data obat di Master Obat tidak terhapus." />
                                            @endcan
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="px-6 py-10">
                                        <div class="flex flex-col items-center justify-center gap-3">
                                            <svg class="w-12 h-12 text-muted-soft" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M20 13V6a2 2 0 00-2-2H6a2 2 0 00-2 2v7m16 0v5a2 2 0 01-2 2H6a2 2 0 01-2-2v-5m16 0h-2.586a1 1 0 00-.707.293l-2.414 2.414a1 1 0 01-.707.293h-3.172a1 1 0 01-.707-.293l-2.414-2.414A1 1 0 006.586 13H4" /></svg>
                                            <p class="text-base font-medium text-muted dark:text-gray-400">Data obat OKT tidak ditemukan.</p>
                                        </div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="sticky bottom-0 z-10 px-4 py-3 bg-canvas border-t border-hairline rounded-b-2xl dark:bg-gray-900 dark:border-gray-700">
                    {{ $this->rows->links() }}
                </div>
            </div>

            <livewire:pages::master.master-obat-okt.master-obat-okt-actions wire:key="master-obat-okt-actions" />
        </div>
    </div>
</div>
