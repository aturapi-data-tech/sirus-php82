@props([
    // Nama method Livewire penyimpan baris, boleh beserta argumennya: "tambahKultur('kulturHasil')".
    // WAJIB mengembalikan true bila tersimpan.
    'simpan' => 'tambahBaris',
    // Nama method Livewire pengosong isian (tombol ×).
    'batal' => 'batalBaris',
    // Slot opsional: mengganti teks petunjuk di bawah isian.
    'petunjuk' => null,
    // Slot opsional: isian selebar kotak di bawah kolom-kolom, mis. deretan toggle.
    'lanjutan' => null,
])

{{-- KOTAK ISIAN baris di atas tabel (pola Administrasi): Enter = kolom berikutnya, Enter di kolom terakhir = langsung
     tersimpan lalu kursor kembali ke kolom pertama. Seluruh perilakunya ada di berkas ini, bukan di app.js / app.css.

     Pemanggil mengisi kolom-kolomnya (tiap kolom satu <div> berlabel) dan susunan lebarnya lewat class, sisakan
     satu kolom "auto" di akhir untuk tombol ×:
       <x-modul-dokumen.kotak-entri simpan="tambahBaris" batal="batalBaris" wire:key="..." class="grid-cols-2 ...">
     Di dalam kolom tersedia fokus(nomor) untuk memindah kursor, mis. setelah tombol jam ditekan. --}}
<div x-data="{
    menyimpan: false,

    kolom() {
        return [...this.$root.querySelectorAll('input:not([type=hidden]), select, textarea')].filter(
            (isian) => isian.offsetParent && !isian.disabled && !isian.readOnly,
        );
    },

    fokus(nomor) {
        const isian = this.kolom()[nomor];
        isian?.focus();
        isian?.select?.();
    },

    // Roda mouse & panah atas/bawah mengubah isi kolom angka diam-diam (kosong menjadi -1), jadi ditahan.
    jagaAngka(event) {
        if (event.target.type === 'number' && event.target === document.activeElement) event.preventDefault();
    },

    enter(event) {
        if (!event.target.matches('input, select, textarea')) return;
        // Shift + Enter di kolom panjang = baris baru, bukan simpan.
        if (event.shiftKey && event.target.matches('textarea')) return;
        event.preventDefault();
        const kolom = this.kolom();
        const posisi = kolom.indexOf(event.target);
        // Deretan toggle (x-toggle-alpine) dianggap satu kolom terakhir: Spasi = nyala / mati, Tab = berikutnya, Enter = simpan.
        if (posisi < kolom.length - 1 && event.target.type !== 'checkbox') {
            // Ditunda satu langkah: kolom berpilihan (x-combobox) memindah kursor ke dirinya sendiri setelah memilih.
            this.$nextTick(() => this.fokus(posisi + 1));
            return;
        }
        this.simpan();
    },

    async simpan() {
        if (this.menyimpan) return;
        this.menyimpan = true;
        const terakhir = document.activeElement;
        terakhir?.blur();
        try {
            const tersimpan = await this.$wire.{{ str_contains($simpan, '(') ? $simpan : $simpan . '()' }};
            // Tunggu tampilan selesai diperbarui Livewire sebelum memindah kursor.
            await new Promise((selesai) => setTimeout(selesai, 100));
            const kosongPertama = !this.kolom()[0]?.value;
            if (tersimpan || kosongPertama) this.fokus(0);
            else terakhir?.focus();
        } finally {
            this.menyimpan = false;
        }
    },
}"
    x-on:keydown.enter="enter($event)" x-on:keydown.up="jagaAngka($event)" x-on:keydown.down="jagaAngka($event)"
    x-on:wheel="jagaAngka($event)"
    {{ $attributes->class([
        'grid items-start gap-3 p-3 border rounded-2xl border-hairline bg-surface-soft dark:bg-gray-800/40 dark:border-gray-700',
        // Panah kecil bawaan browser di kolom angka disembunyikan agar angkanya tidak terpotong.
        '[&_input[type=number]]:[appearance:textfield] [&_input::-webkit-inner-spin-button]:appearance-none [&_input::-webkit-outer-spin-button]:appearance-none',
    ]) }}>
    {{ $slot }}

    <div>
        {{-- Label kosong: tombol sejajar kotak isian, bukan labelnya --}}
        <x-input-label class="invisible" value="Aksi" />
        <x-icon-button color="gray" type="button" wire:click="{{ $batal }}" x-on:click="fokus(0)"
            x-bind:disabled="menyimpan" title="Kosongkan isian" class="mt-1 !p-2.5">
            <span x-show="!menyimpan"><x-ikon nama="batal" /></span>
            <span x-show="menyimpan" x-cloak><x-loading class="w-4 h-4" /></span>
        </x-icon-button>
    </div>

    @if ($lanjutan)
        <div {{ $lanjutan->attributes->class(['col-span-full']) }}>{{ $lanjutan }}</div>
    @endif

    <p class="col-span-full text-xs text-muted-soft">
        @if ($petunjuk)
            {{ $petunjuk }}
        @else
            <strong>Enter</strong> = pindah kolom. <strong>Enter</strong> di kolom terakhir = langsung tersimpan beserta nama petugasnya.
        @endif
    </p>
</div>
