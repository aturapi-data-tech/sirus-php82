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
    <div>
        <x-modul-dokumen.header judul="TTD-E Telaah atas nama Apoteker" :jalur="$jalur" tutup="tutupTtdPerwakilan"
            ikon="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z">
            Stempel tercatat atas nama apoteker yang dipilih; nama Anda dicatat sebagai yang mewakilkan.
        </x-modul-dokumen.header>

        <div class="p-6 space-y-4">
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
            <p class="text-sm">
                <span class="text-muted dark:text-gray-400">Diwakilkan oleh:</span>
                <span class="font-medium text-ink dark:text-gray-200">{{ auth()->user()->myuser_name ?? '-' }}</span>
            </p>
            @if ($jalur === 'RJ')
                <p class="text-xs text-muted dark:text-gray-400">
                    Telaah Resep yang sudah di-TTD otomatis dikirim ke SATUSEHAT atas nama apoteker ini.
                </p>
            @endif

            <div class="flex flex-wrap justify-end gap-2 pt-4 border-t border-hairline-soft dark:border-gray-800">
                <x-secondary-button type="button" wire:click="tutupTtdPerwakilan"><x-ikon nama="batal" /> Batal</x-secondary-button>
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
