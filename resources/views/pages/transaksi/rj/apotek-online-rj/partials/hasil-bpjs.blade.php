{{-- Tolakan BPJS saat Kirim + hasil Cek/Hapus di BPJS.
     Langkah Kirim yang BERHASIL (SEP terbaca, No. Resep, …) tidak ditampilkan — status per obat (Terkirim)
     dan No. SJP di kaki modal sudah cukup. Langkah yang GAGAL tetap tampil: itu pesan tolakan BPJS. --}}
@php
    $langkahGagal = array_values(array_filter($langkahKirim ?? [], fn($langkah) => !$langkah['ok']));
    $hasilCek = !$hasilBpjsGagal && str_starts_with($pesanHasilBpjs, 'Daftar obat');
    $angkaBpjs = fn($nilai) => is_numeric($nilai) ? rtrim(rtrim(number_format((float) $nilai, 2, ',', '.'), '0'), ',') : '-';
@endphp

@if ($langkahGagal !== [])
    <ul class="p-3 space-y-1 text-sm border rounded-lg border-error/30 bg-error/5 text-error dark:border-red-800">
        @foreach ($langkahGagal as $langkah)
            <li>✗ {{ $langkah['teks'] }}</li>
        @endforeach
    </ul>
@endif

@if ($pesanHasilBpjs !== '' && !$hasilCek)
    {{-- Hasil Hapus obat/resep, atau Cek yang ditolak --}}
    <p @class(['px-3 py-2 text-sm border rounded-lg',
        'text-error border-error/30 bg-error/5' => $hasilBpjsGagal,
        'text-success border-success/30 bg-success/5' => !$hasilBpjsGagal])>{{ $pesanHasilBpjs }}</p>
@endif

@if ($hasilCek)
    {{-- Cek di BPJS — obat yang benar-benar tercatat di BPJS untuk SJP ini --}}
    <div class="space-y-2">
        <div class="flex items-baseline justify-between">
            <h3 class="text-sm font-semibold text-ink dark:text-gray-100">Obat Tercatat di BPJS</h3>
            <span class="text-xs text-muted">SJP {{ $formApotek['noSjp'] ?? '-' }} · {{ count($daftarObatBpjs) }} obat</span>
        </div>
        <x-modul-dokumen.tabel-daftar :kolom="['Obat', 'Jml · Signa · Hari' => 'text-center', 'Permintaan' => 'text-center', 'Harga' => 'text-right']">
            @forelse ($daftarObatBpjs as $indeksBpjs => $obatBpjs)
                @php
                    $tipeObat = (string) ($obatBpjs['tipeobat'] ?? '');
                    $racikan = $tipeObat !== '' && $tipeObat !== 'N';
                @endphp
                <tbody wire:key="obat-bpjs-{{ $indeksBpjs }}">
                    <tr class="border-t border-hairline dark:border-gray-700">
                        <td class="px-4 py-3">
                            <div class="font-medium text-ink dark:text-gray-100">{{ $obatBpjs['namaobat'] ?? '-' }}</div>
                            <div class="text-xs text-muted">{{ $obatBpjs['kodeobat'] ?? '-' }} · {{ $racikan ? 'Racikan ' . $tipeObat : 'Non racikan' }}</div>
                        </td>
                        <td class="px-4 py-3 text-center whitespace-nowrap">
                            {{ $angkaBpjs($obatBpjs['jumlah'] ?? null) }} · {{ $angkaBpjs($obatBpjs['signa1'] ?? null) }} dd {{ $angkaBpjs($obatBpjs['signa2'] ?? null) }} · {{ $angkaBpjs($obatBpjs['hari'] ?? null) }} hr
                        </td>
                        <td class="px-4 py-3 text-center">{{ $racikan ? $angkaBpjs($obatBpjs['permintaan'] ?? null) . ' bks' : '-' }}</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">{{ is_numeric($obatBpjs['harga'] ?? null) ? 'Rp' . number_format((float) $obatBpjs['harga'], 0, ',', '.') : '-' }}</td>
                    </tr>
                </tbody>
            @empty
                <x-modul-dokumen.baris-kosong :kolom="4" pesan="Tidak ada obat tercatat di BPJS untuk SJP ini." />
            @endforelse
        </x-modul-dokumen.tabel-daftar>
    </div>
@endif
