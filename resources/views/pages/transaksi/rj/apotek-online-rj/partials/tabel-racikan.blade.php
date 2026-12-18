{{-- Tabel obat RACIKAN modal Apotek Online RJ — hanya bahan racikan yang sub-tabnya aktif ($formEntriObat['noRacikan']).
     Indeks asli obatRacikan dipertahankan (wire:model & hapus memakai indeks itu). Permintaan racikan diubah di toolbar (partial racikan-aktif). Butuh $kolomObat dari induk. --}}
@php
    $noRacikanAktif = $formEntriObat['noRacikan'];
    $bahanRacikanAktif = array_filter($formApotek['obatRacikan'] ?? [], fn($bahan) => $bahan['noRacikan'] === $noRacikanAktif);
@endphp
<x-modul-dokumen.tabel-daftar :kolom="$kolomObat">
    @forelse ($bahanRacikanAktif as $indeksObat => $obat)
        <tbody wire:key="apotek-obat-obatRacikan-{{ $indeksObat }}">
            @include('pages::transaksi.rj.apotek-online-rj.partials.baris-obat', ['nodeAktif' => 'obatRacikan'])
        </tbody>
    @empty
        <x-modul-dokumen.baris-kosong :kolom="count($kolomObat)"
            :pesan="'Racikan ' . $noRacikanAktif . ' belum punya bahan. Isi Permintaan (bungkus) dan cari obat DPHO di atas, lalu Jml dan Signa.'" />
    @endforelse
</x-modul-dokumen.tabel-daftar>
