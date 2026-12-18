@props([
    // Jumlah kolom tabel (colspan). Boleh ekspresi: :kolom="count($kolomList)".
    'kolom' => 1,
    // Judul pesan (mis. "Belum ada data"). Kosong = isi slot yang jadi pesan utama.
    'pesan' => null,
    // true = jarak atas-bawah rapat (py-7) untuk tabel kecil di kartu/tab/modal; false = py-16 (halaman daftar).
    'rapat' => false,
])

{{-- Baris "data kosong" BAKU untuk @empty tabel (standar 2026-12-18, tampilan = daftar Pelayanan RJ):
     ikon kotak masuk abu + pesan (+ keterangan). Isi = x-pesan-kosong (satu sumber); x-modul-dokumen.baris-kosong memakai ini.

         @empty
             <x-baris-kosong :kolom="6" pesan="Tidak ada data klaim">Tidak ada SEP apotek pada periode ini.</x-baris-kosong>
         @endforelse

     Slot = keterangan di bawah pesan; tanpa prop pesan, slot sendiri yang tampil sebagai pesan utama.
     JANGAN dipakai di cetakan PDF — di kertas cukup teks. --}}
<tr {{ $attributes }}>
    {{-- Jarak atas-bawah dari td (py-7 / py-16), isi = x-pesan-kosong tanpa padding sendiri. --}}
    <td colspan="{{ $kolom }}" @class(['px-6', 'py-7' => $rapat, 'py-16' => !$rapat])>
        <x-pesan-kosong :pesan="$pesan" class="!p-0">{{ $slot }}</x-pesan-kosong>
    </td>
</tr>
