@props([
    // Judul pesan (mis. "Belum ada resep"). Kosong = isi slot yang jadi pesan utama.
    'pesan' => null,
    // true = jarak rapat (py-6, ikon w-10) untuk panel kecil di kartu/tab/modal; false = py-12 (area besar).
    'rapat' => false,
])

{{-- Tampilan "data kosong" BAKU (standar 2026-12-18, = daftar Pelayanan RJ): ikon kotak masuk abu + pesan
     (+ keterangan). Dipakai untuk daftar/panel/grid yang kosong; tabel memakai <x-baris-kosong>, yang
     membungkus komponen ini. Atribut lain (mis. class="col-span-full" di grid, wire:key) diteruskan.

         @empty
             <x-pesan-kosong :rapat="true" pesan="Belum ada resep" />
             <x-pesan-kosong pesan="Belum ada item dipilih">Klik item di kiri untuk memilih.</x-pesan-kosong>
         @endforelse

     BUKAN untuk pengganti nilai di sel/isian ("-", "Belum diisi" → x-rm.doc-empty) dan BUKAN untuk cetakan PDF. --}}
@php
    $isiSlot = trim((string) $slot);
@endphp
<div {{ $attributes->class(['flex flex-col items-center justify-center gap-3 px-6 text-center', 'py-6' => $rapat, 'py-12' => !$rapat]) }}>
    <svg @class(['text-muted-soft shrink-0', 'w-10 h-10' => $rapat, 'w-12 h-12' => !$rapat]) fill="none" stroke="currentColor"
        viewBox="0 0 24 24" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
            d="M20 13V6a2 2 0 00-2-2H6a2 2 0 00-2 2v7m16 0v5a2 2 0 01-2 2H6a2 2 0 01-2-2v-5m16 0h-2.586a1 1 0 00-.707.293l-2.414 2.414a1 1 0 01-.707.293h-3.172a1 1 0 01-.707-.293l-2.414-2.414A1 1 0 006.586 13H4" />
    </svg>
    @if (filled($pesan))
        <p class="text-base font-medium text-muted dark:text-gray-400">{{ $pesan }}</p>
    @endif
    @if ($isiSlot !== '')
        <div @class([
            'text-muted dark:text-gray-400',
            'text-sm' => filled($pesan),
            'text-base font-medium' => !filled($pesan),
        ])>{{ $slot }}</div>
    @endif
</div>
