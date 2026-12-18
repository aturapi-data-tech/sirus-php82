{{-- Riwayat obat peserta dari BPJS (tombol "Riwayat Obat Peserta" di kaki modal). Obat yang juga ada di daftar kirim
     ditandai: BPJS menolak obat sama yang masih dalam masa pakai ("Obat Beirisan dengan pemakaian obat"). --}}
@if ($riwayatObatPeserta !== [])
    @php
        $kodeDphoDaftarKirim = array_column(array_merge($formApotek['obat'] ?? [], $formApotek['obatRacikan'] ?? []), 'kodeDpho');
        $angkaRiwayat = fn($nilai) => is_numeric($nilai) ? rtrim(rtrim(number_format((float) $nilai, 2, ',', '.'), '0'), ',') : '-';
    @endphp
    <div class="mt-4 space-y-2">
        <div class="flex items-baseline justify-between">
            <h3 class="text-sm font-semibold text-ink dark:text-gray-100">Riwayat Obat Peserta di BPJS</h3>
            <span class="text-xs text-muted">{{ $riwayatObatPeserta['periode'] }} · {{ count($riwayatObatPeserta['rows']) }} obat</span>
        </div>
        <x-modul-dokumen.tabel-daftar :kolom="['Tgl Pelayanan', 'Resep', 'Obat', 'Jumlah' => 'text-center']">
            @forelse ($riwayatObatPeserta['rows'] as $indeksRiwayat => $row)
                @php $adaDiDaftarKirim = in_array((string) ($row['kodeobat'] ?? ''), $kodeDphoDaftarKirim, true); @endphp
                <tbody wire:key="riwayat-obat-{{ $indeksRiwayat }}">
                    <tr class="border-t border-hairline dark:border-gray-700">
                        <td class="px-4 py-3 font-mono whitespace-nowrap">{{ $row['tglpelayanan'] ?? '-' }}</td>
                        <td class="px-4 py-3">
                            <div class="font-medium text-ink dark:text-gray-100">No. {{ $row['noresep'] ?? '-' }}</div>
                            <div class="font-mono text-xs text-muted">SJP {{ $row['nosjp'] ?? '-' }}</div>
                        </td>
                        <td class="px-4 py-3">
                            <div class="font-medium text-ink dark:text-gray-100">{{ $row['namaobat'] ?? '-' }}</div>
                            <div class="text-xs text-muted">
                                {{ $row['kodeobat'] ?? '-' }}
                                @if ($adaDiDaftarKirim)
                                    <x-badge variant="warning" class="ml-1">Ada di daftar kirim</x-badge>
                                @endif
                            </div>
                        </td>
                        <td class="px-4 py-3 text-center">{{ $angkaRiwayat($row['jmlobat'] ?? null) }}</td>
                    </tr>
                </tbody>
            @empty
                <x-modul-dokumen.baris-kosong :kolom="4" pesan="Tidak ada riwayat obat peserta di BPJS pada periode ini." />
            @endforelse
        </x-modul-dokumen.tabel-daftar>
        @if (array_filter($riwayatObatPeserta['rows'], fn($row) => in_array((string) ($row['kodeobat'] ?? ''), $kodeDphoDaftarKirim, true)))
            <p class="text-sm text-warning-deep dark:text-amber-300">
                Obat bertanda <b>Ada di daftar kirim</b> sudah pernah diklaim. Bila masih dalam masa pakai (tgl pelayanan + jumlah hari),
                BPJS akan menolaknya — ganti obat atau kirim setelah masa pakai habis.
            </p>
        @endif
    </div>
@endif
