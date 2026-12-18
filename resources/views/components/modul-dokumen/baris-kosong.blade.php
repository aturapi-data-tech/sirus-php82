@props([
    // Jumlah kolom tabel (colspan).
    'kolom' => 1,
    'pesan' => 'Belum ada data',
])

{{-- Baris "belum ada data" tabel daftar modul dokumen — dipakai di @empty. Membungkus <tbody> sendiri karena
     x-modul-dokumen.tabel-daftar memakai <tbody> per entri. Tampilan = x-baris-kosong versi rapat (py-7)
     supaya kartu di tab muat tanpa scroll; tabel biasa langsung pakai <x-baris-kosong>. --}}
<tbody>
    <x-baris-kosong :kolom="$kolom" :pesan="$pesan" :rapat="true" />
</tbody>
