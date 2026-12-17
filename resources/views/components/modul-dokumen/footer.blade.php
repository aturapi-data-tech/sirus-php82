@props([
    // Hanya lihat: entri terkunci ($viewOnly) atau EMR terkunci ($isFormLocked) — tanpa tombol simpan.
    'lihat' => false,
    // Sedang melanjutkan entri tersimpan ($editingKey) — label simpan jadi "Simpan Perubahan".
    'mengedit' => false,
    // Method Livewire tombol simpan — string kosong "" = tombolnya tidak ada (null jatuh ke default).
    'simpan' => 'saveDraft',
    // Label tombol simpan. null = "Simpan Perubahan" / "Simpan Draft" menurut prop mengedit.
    'labelSimpan' => null,
    // Method Livewire "Kembali ke Daftar", pengganti tombol Tutup (Resep Manual, Pengkajian Medis RJ).
    'kembali' => null,
])

{{-- Footer modal modul dokumen (docs/modul-dokumen-ri-pattern.md §2a/§2b) — saudara area isi ber-flex-1,
     sticky bottom-0. Modal hanya berisi formulir (daftar entri + aksinya ada di kartu tab):
       [ⓘ petunjuk modul | Mode lihat …] ··· [Tutup] [Simpan]
     Slot bawaan = petunjuk. Tutup = tryClose() milik x-tabbed-dirty-modal-content: bertanya dulu bila ada
     isian belum disimpan. --}}
<div {{ $attributes->merge(['class' => 'sticky bottom-0 z-10 px-6 py-4 border-t bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700']) }}>
    <div class="flex flex-wrap items-center justify-between gap-3">
        @if ($lihat)
            <p class="flex items-center gap-1.5 text-sm text-sky-600 dark:text-sky-400">
                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                </svg>
                <span>Mode lihat — data terkunci, tidak dapat diubah.</span>
            </p>
        @elseif (trim(strip_tags((string) $slot)) !== '')
            <p class="flex items-center gap-1.5 text-sm text-muted dark:text-gray-400">
                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                <span>{{ $slot }}</span>
            </p>
        @else
            <span></span>
        @endif

        <div class="flex flex-wrap items-center justify-end gap-3">
            @if ($kembali)
                <x-secondary-button type="button" wire:click="{{ $kembali }}"><x-ikon nama="kembali" ukuran="w-5 h-5" /> Kembali ke Daftar</x-secondary-button>
            @else
                <x-secondary-button type="button" x-on:click="tryClose()"><x-ikon nama="batal" ukuran="w-5 h-5" /> Tutup</x-secondary-button>
            @endif

            @if (!$lihat && $simpan)
                <x-primary-button wire:click.prevent="{{ $simpan }}" wire:loading.attr="disabled"
                    wire:target="{{ $simpan }}" class="gap-2 min-w-[160px] justify-center">
                    <span wire:loading.remove wire:target="{{ $simpan }}" class="flex items-center gap-1.5">
                        <x-ikon nama="simpan" ukuran="w-5 h-5" />
                        {{ $labelSimpan ?? ($mengedit ? 'Simpan Perubahan' : 'Simpan Draft') }}
                    </span>
                    <span wire:loading wire:target="{{ $simpan }}"><x-loading class="w-4 h-4" /> Menyimpan...</span>
                </x-primary-button>
            @endif
        </div>
    </div>
</div>
