@props([
    // Judul bingkai (hijau kapital, lewat x-border-form). Tulis karakter asli, bukan entity HTML.
    'judul' => '',
    // Satu kalimat: dokumen apa yang dibuka.
    'deskripsi' => '',
    // Event Livewire pembuka dokumen + parameternya, mis. 'emr-ugd.modul-dokumen.open', ['rjNo' => 1, 'tab' => 'surat-kematian'].
    'event' => '',
    'parameter' => [],
    // Alternatif event: ekspresi Alpine, untuk dokumen yang berupa TAB di EMR induk (SKDP RI →
    // "requestSwitchTab('skdp')" milik x-data emr-ri-isi, terjangkau karena DOM-nya bersarang).
    'klikAlpine' => null,
    'tombol' => 'Buka Formulir',
    'nonaktif' => false,
])

{{-- Pintasan dari Tindak Lanjut ke dokumen yang sudah ada (Permintaan Rawat Inap, Surat Kematian,
     Pulang APS, SKDP RI, …). Tidak memasang ulang komponen dokumennya — hanya membuka dokumen
     yang sama lewat event pembukanya (Modul Dokumen ber-tab), supaya tak ada dua salinan modal
     bernama sama. Bingkai sama dengan kartu rujukan di Tindak Lanjut. --}}
<x-border-form :title="$judul" padding="p-3">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <p class="text-sm text-body dark:text-gray-300">{{ $deskripsi }}</p>
        {{-- Objek parameter ditulis literal ber-kutip tunggal (pola emr-*-isi: wire:click="$dispatch(…, { rjNo: '…' })");
             di-escape SEKALI oleh {{ }} — jangan tambah e(), nanti ganda. --}}
        @php $objekParameter = collect($parameter)->map(fn($nilai, $kunci) => $kunci . ": '" . addslashes((string) $nilai) . "'")->implode(', '); @endphp
        @if ($klikAlpine)
            <x-primary-button type="button" :disabled="$nonaktif" class="gap-2" x-on:click="{{ $klikAlpine }}">
                <x-ikon nama="dokumen" /> {{ $tombol }}
            </x-primary-button>
        @else
            <x-primary-button type="button" :disabled="$nonaktif" class="gap-2"
                wire:click="$dispatch('{{ $event }}', { {{ $objekParameter }} })">
                <x-ikon nama="dokumen" /> {{ $tombol }}
            </x-primary-button>
        @endif
    </div>
</x-border-form>
