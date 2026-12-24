@props([
    'mode',                       // nilai $filterMode: 'bulanan' | 'harian' ('semua' bila dipakai)
    'labelBulan' => 'Bulan',
    'labelTanggal' => 'Tanggal',
    'semua' => false,             // tampilkan juga pilihan Semua (tanpa batas waktu)
])

{{-- Filter Bulanan / Harian untuk toolbar daftar & rekap — SATU tampilan untuk semua halaman.
     Komponen pemakai wajib punya properti $filterMode, $filterBulan (mm/yyyy), $filterTanggal (dd/mm/yyyy). --}}
<div class="w-full sm:w-auto">
    <x-input-label value="Mode" />
    <div class="inline-flex mt-1 rounded-lg overflow-hidden border border-gray-300 dark:border-gray-600">
        @foreach (['bulanan' => 'Bulanan', 'harian' => 'Harian'] + ($semua ? ['semua' => 'Semua'] : []) as $kode => $nama)
            <button type="button" wire:click="$set('filterMode', '{{ $kode }}')" aria-pressed="{{ $mode === $kode ? 'true' : 'false' }}"
                class="px-3 py-1.5 text-xs font-medium transition-colors {{ $loop->first ? '' : 'border-l border-gray-300 dark:border-gray-600' }}
                    {{ $mode === $kode ? 'bg-brand text-white dark:bg-brand-lime dark:text-gray-900' : 'bg-canvas text-muted hover:bg-surface-soft dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-gray-700' }}">
                {{ $nama }}
            </button>
        @endforeach
    </div>
</div>

@if ($mode === 'bulanan')
    <div class="w-full sm:w-auto" wire:key="periode-bulan">
        <x-input-label :value="$labelBulan" />
        <div class="relative mt-1">
            <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                <svg class="w-4 h-4 text-body" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                </svg>
            </div>
            <x-text-input type="text" wire:model.live.debounce.500ms="filterBulan" class="block w-full pl-10 sm:w-36" placeholder="mm/yyyy" maxlength="7" />
        </div>
    </div>
@elseif ($mode === 'harian')
    <div class="w-full sm:w-auto" wire:key="periode-tanggal">
        <x-input-label :value="$labelTanggal" />
        <div class="relative mt-1">
            <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                <svg class="w-4 h-4 text-body" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                </svg>
            </div>
            <x-text-input type="text" wire:model.live.debounce.500ms="filterTanggal" class="block w-full pl-10 sm:w-44" placeholder="dd/mm/yyyy" maxlength="10" />
        </div>
    </div>
@endif
