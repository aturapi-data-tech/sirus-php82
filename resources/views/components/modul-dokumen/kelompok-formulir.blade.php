@props([
    // Daftar formulir urut alur: [['key', 'label', 'fase', 'pengisi', 'ket', 'icon' (path SVG)], ...].
    // Formulir pertama langsung terbuka.
    'formulir' => [],
    // Alur yang disebut di panduan: "Urutan pengisian (…)".
    'alur' => '',
    // false = tanpa menu kiri: formulir dipilih dari komponen menu-dokumen, subTab milik pembungkus luar.
    'menu' => true,
])

{{-- Kelompok formulir dalam satu tab Modul Dokumen (Pelayanan Bedah RJ/UGD/RI, VK / Kebidanan UGD/RI):
       [menu formulir]  [fase · diisi oleh · keterangan ········ Panduan Pengisian]
       [    (kiri)   ]  [slot bawaan — satu panel per formulir                    ]
     Layar sempit: menu pindah ke atas. Lebar menu mengikuti label terpanjang (min 16rem).
     Slot bawaan = <div x-show="subTab === '{key}'"> berisi komponen formulirnya; subTab milik komponen ini.
     Slot "caraIsi" = butir <li> "Cara isi tiap form" di panduan. --}}
@php
    $keterangan = collect($formulir)->keyBy('key')->map(fn($satu) => ['fase' => $satu['fase'], 'pengisi' => $satu['pengisi'], 'ket' => $satu['ket']]);
@endphp

<div x-data="{ @if ($menu) subTab: @js($formulir[0]['key'] ?? ''), @endif panduanTerbuka: false, keterangan: @js($keterangan) }"
    {{ $attributes->class(['grid items-start grid-cols-1 gap-4', 'lg:grid-cols-[minmax(16rem,auto)_minmax(0,1fr)]' => $menu]) }}>

    {{-- ══ KIRI: MENU FORMULIR ══ --}}
    @if ($menu)
    <div class="flex flex-wrap gap-0.5 p-1.5 border rounded-2xl border-hairline bg-surface-soft lg:flex-col lg:flex-nowrap dark:bg-gray-800/60 dark:border-gray-700">
        @foreach ($formulir as $satu)
            <div class="lg:pb-0.5 lg:border-b border-hairline lg:last:pb-0 lg:last:border-b-0 dark:border-gray-700">
                <x-tab variant="pill" active-expr="subTab === '{{ $satu['key'] }}'" x-on:click="subTab = '{{ $satu['key'] }}'"
                    class="inline-flex items-center gap-2 min-h-10 text-left lg:w-full">
                    <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="{{ $satu['icon'] }}" />
                    </svg>
                    {{ $satu['label'] }}
                </x-tab>
            </div>
        @endforeach
    </div>
    @endif

    {{-- ══ KANAN: KETERANGAN, PANDUAN, FORMULIR TERPILIH ══ --}}
    <div class="min-w-0">
        {{-- Keterangan formulir terpilih + tombol Panduan, satu baris --}}
        <div class="flex items-center gap-2 py-1.5 pl-3 pr-1.5 mb-3 text-sm border rounded-lg bg-surface-soft border-hairline text-muted dark:bg-gray-800/60 dark:border-gray-700 dark:text-gray-400">
            <span class="font-semibold shrink-0 text-brand-700 dark:text-brand-300" x-text="keterangan[subTab]?.fase"></span>
            <span class="flex-1 min-w-0 truncate" x-bind:title="'Diisi oleh: ' + keterangan[subTab]?.pengisi + ' · ' + keterangan[subTab]?.ket">
                · Diisi oleh: <b class="text-body dark:text-gray-300" x-text="keterangan[subTab]?.pengisi"></b>
                · <span x-text="keterangan[subTab]?.ket"></span>
            </span>
            <button type="button" x-on:click="panduanTerbuka = !panduanTerbuka"
                class="inline-flex items-center gap-1.5 px-2.5 py-1 text-sm font-semibold text-blue-900 transition-colors border border-blue-200 rounded-lg shrink-0 bg-blue-50 hover:bg-blue-100 dark:bg-blue-900/20 dark:border-blue-700 dark:text-blue-200 dark:hover:bg-blue-900/30">
                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
                Panduan Pengisian
                <svg class="w-4 h-4 transition-transform shrink-0" x-bind:class="panduanTerbuka && 'rotate-180'" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
                </svg>
            </button>
        </div>

        {{-- Isi panduan --}}
        <div x-show="panduanTerbuka" x-collapse x-cloak>
            <div class="p-4 mb-3 space-y-3 border border-blue-200 rounded-2xl bg-blue-50 dark:bg-blue-900/20 dark:border-blue-700">
                <div>
                    <p class="mb-1.5 text-sm font-semibold text-ink dark:text-gray-200">Urutan pengisian ({{ $alur }}):</p>
                    <ol class="space-y-1 text-sm text-body dark:text-gray-300 list-decimal pl-5">
                        @foreach ($formulir as $satu)
                            <li>
                                <button type="button" x-on:click="subTab = '{{ $satu['key'] }}'; panduanTerbuka = false"
                                    class="font-medium text-blue-700 underline-offset-2 hover:underline dark:text-blue-300">{{ $satu['label'] }}</button>
                                <span class="text-muted dark:text-gray-400"> — {{ $satu['pengisi'] }} · <em>{{ $satu['fase'] }}</em>: {{ $satu['ket'] }}</span>
                            </li>
                        @endforeach
                    </ol>
                </div>
                @isset($caraIsi)
                    <div class="pt-2 border-t border-blue-200/60 dark:border-blue-700/60">
                        <p class="mb-1.5 text-sm font-semibold text-ink dark:text-gray-200">Cara isi tiap form:</p>
                        <ul class="space-y-1 text-sm text-body dark:text-gray-300 list-disc pl-5">
                            {{ $caraIsi }}
                        </ul>
                    </div>
                @endisset
            </div>
        </div>

        {{ $slot }}
    </div>
</div>
