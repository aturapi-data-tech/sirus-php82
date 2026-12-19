@props([
    // Nama x-modal (dibuka/ditutup lewat WithTtdTelaahPerwakilanTrait::namaModalTtdPerwakilan()).
    'nama',
    // 'RJ' | 'UGD' | 'RI' — badge jalur di header.
    'jalur',
    // Daftar dari WithTtdTelaahPerwakilanTrait::daftarApotekerPerwakilan(): [{kode, nama}].
    'daftarApoteker' => [],
    // Bagian yang SUDAH di-TTD → tombolnya disembunyikan.
    'sudahTtdResep' => false,
    'sudahTtdObat' => false,
])

{{-- TTD-E PERWAKILAN telaah resep/obat — modal standar modul dokumen. Dipakai Antrian Apotek RJ, UGD,
     Resep RI. Stempel atas nama apoteker terpilih; penekan tombol dicatat di diwakilkanOleh. --}}
<x-modal :name="$nama" size="lg" focusable>
    <div class="flex flex-col">
        <x-modul-dokumen.header judul="TTD-E Telaah atas nama Apoteker" :jalur="$jalur" tutup="tutupTtdPerwakilan"
            ikon="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z">
            Stempel tercatat atas nama apoteker yang dipilih; nama Anda dicatat sebagai yang mewakilkan.
        </x-modul-dokumen.header>

        <div class="px-6 py-5 space-y-4">
            <div>
                <x-input-label value="Apoteker" />
                <div class="mt-1">
                    <x-select-input wire:model="kodeApotekerPerwakilan" class="w-full" :error="$errors->has('kodeApotekerPerwakilan')">
                        <option value="">— Pilih apoteker —</option>
                        @foreach ($daftarApoteker as $apoteker)
                            <option value="{{ $apoteker['kode'] }}">{{ $apoteker['nama'] }}</option>
                        @endforeach
                    </x-select-input>
                </div>
                <x-input-error :messages="$errors->get('kodeApotekerPerwakilan')" class="mt-1" />
            </div>
            @if ($jalur === 'RJ')
                <p class="text-xs text-muted dark:text-gray-400">
                    Telaah Resep yang sudah di-TTD otomatis dikirim ke SATUSEHAT atas nama apoteker ini.
                </p>
            @endif
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3 px-6 py-4 border-t border-hairline bg-surface-soft dark:border-gray-700 dark:bg-gray-900">
            <x-secondary-button wire:click="tutupTtdPerwakilan"><x-ikon nama="batal" /> Batal</x-secondary-button>
            <div class="flex flex-wrap gap-2">
                @unless ($sudahTtdResep)
                    <x-success-button wire:click="ttdTelaahPerwakilan('resep')" wire:loading.attr="disabled">
                        <x-ikon nama="ttd" /> TTD-E Telaah Resep
                    </x-success-button>
                @endunless
                @unless ($sudahTtdObat)
                    <x-primary-button wire:click="ttdTelaahPerwakilan('obat')" wire:loading.attr="disabled">
                        <x-ikon nama="ttd" /> TTD-E Telaah Obat &amp; Selesai
                    </x-primary-button>
                @endunless
            </div>
        </div>
    </div>
</x-modal>
