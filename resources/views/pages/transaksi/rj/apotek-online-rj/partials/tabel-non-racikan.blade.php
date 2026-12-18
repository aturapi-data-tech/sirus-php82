{{-- Tabel obat NON RACIKAN modal Apotek Online RJ. Butuh $kolomObat dari induk. --}}
<x-modul-dokumen.tabel-daftar :kolom="$kolomObat">
    @forelse ($formApotek['obat'] ?? [] as $indeksObat => $obat)
        <tbody wire:key="apotek-obat-obat-{{ $indeksObat }}">
            @include('pages::transaksi.rj.apotek-online-rj.partials.baris-obat', ['nodeAktif' => 'obat'])
        </tbody>
    @empty
        <x-modul-dokumen.baris-kosong :kolom="count($kolomObat)" pesan="Belum ada obat. Cari obat DPHO di atas." />
    @endforelse
</x-modul-dokumen.tabel-daftar>
