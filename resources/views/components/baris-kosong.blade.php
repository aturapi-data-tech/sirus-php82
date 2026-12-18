@props([
    // Jumlah kolom tabel (colspan). Boleh ekspresi: :kolom="count($kolomList)".
    'kolom' => 1,
    // Judul pesan (mis. "Belum ada data"). Kosong = isi slot yang jadi pesan utama.
    'pesan' => null,
    // true = jarak atas-bawah rapat (py-7) untuk tabel kecil di kartu/tab/modal; false = py-16 (halaman daftar).
    'rapat' => false,
])

{{-- Baris "data kosong" BAKU untuk @empty tabel (standar 2026-12-18, tampilan = daftar Pelayanan RJ):
     ikon kotak masuk abu + pesan (+ keterangan). SATU sumber — x-modul-dokumen.baris-kosong memakai ini.

         @empty
             <x-baris-kosong :kolom="6" pesan="Tidak ada data klaim">Tidak ada SEP apotek pada periode ini.</x-baris-kosong>
         @endforelse

     Slot = keterangan di bawah pesan; tanpa prop pesan, slot sendiri yang tampil sebagai pesan utama.
     JANGAN dipakai di cetakan PDF — di kertas cukup teks. --}}
@php
    $isiSlot = trim((string) $slot);
@endphp
<tr {{ $attributes }}>
    <td colspan="{{ $kolom }}" @class(['px-6', 'py-7' => $rapat, 'py-16' => !$rapat])>
        <div class="flex flex-col items-center justify-center gap-3 text-center">
            <svg class="w-12 h-12 text-muted-soft" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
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
    </td>
</tr>
