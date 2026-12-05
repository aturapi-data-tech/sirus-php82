{{--
    Tabel riwayat pembayaran SATU nota — dipakai bersama oleh modal Proses Pembayaran
    dan jendela Riwayat (tombol "Riwayat" di kartu nota, termasuk nota LUNAS lewat piutang).
    Variabel dari komponen pembayaran-piutang-actions: $riwayatBayar, $notaDipilih.
    Aksi cetakRiwayat / hapusRiwayat dijalankan komponen itu (keduanya membaca ulang DB).
--}}
<table class="w-full text-sm">
    <thead class="sticky top-0 z-10 text-left text-muted bg-surface-soft dark:bg-gray-800 dark:text-gray-300">
        <tr>
            <th class="px-4 py-2 font-semibold">Nota</th>
            <th class="px-4 py-2 font-semibold">Tanggal</th>
            <th class="px-4 py-2 font-semibold">Akun Kas</th>
            <th class="px-4 py-2 font-semibold">Kasir</th>
            <th class="px-4 py-2 font-semibold text-right">Nominal</th>
            <th class="w-24 px-4 py-2 font-semibold text-center">Aksi</th>
        </tr>
    </thead>
    <tbody class="divide-y divide-hairline dark:divide-gray-700">
        @forelse ($riwayatBayar as $indeks => $row)
            <tr wire:key="riwayat-bayar-{{ $row['sumber'] }}-{{ $row['id'] }}">
                <td class="px-4 py-2 whitespace-nowrap">
                    <span class="font-mono">{{ $row['jalur'] }} {{ $row['no'] }}</span>
                    @if ($row['label'])
                        <div class="text-xs text-muted dark:text-gray-400">{{ $row['label'] }}</div>
                    @endif
                </td>
                <td class="px-4 py-2 whitespace-nowrap">
                    <div class="text-muted dark:text-gray-400">{{ $row['tgl'] }}</div>
                    <div class="text-xs text-muted dark:text-gray-400">Shift {{ $row['shift'] ?: '-' }}</div>
                </td>
                <td class="px-4 py-2">
                    <div class="text-ink dark:text-gray-200">{{ $row['accName'] ?: '-' }}</div>
                    <div class="font-mono text-xs text-muted dark:text-gray-400">{{ $row['accId'] ?: '-' }}</div>
                </td>
                <td class="px-4 py-2 text-muted dark:text-gray-400">{{ $row['kasir'] ?: '-' }}</td>
                <td class="px-4 py-2 font-mono text-right text-ink dark:text-gray-200 whitespace-nowrap">
                    Rp {{ number_format($row['nominal']) }}
                </td>
                <td class="px-4 py-2">
                    <div class="flex items-center justify-center gap-1">
                        <x-cetak-button wire:click="cetakRiwayat('{{ $row['sumber'] }}', {{ $row['id'] }})"
                            title="Cetak ulang kwitansi pembayaran ini" />
                        @if ($row['bolehHapus'] ?? false)
                            {{-- Peringatan dampak arus kas — model hapus baris (bukan koreksi) --}}
                            <x-hapus-button action="hapusRiwayat('{{ $row['sumber'] }}', {{ $row['id'] }})"
                                title="Hapus Pembayaran (salah bayar)"
                                :message="'Hapus pembayaran Rp ' . number_format($row['nominal']) . ' tanggal ' . $row['tgl'] . ' (shift ' . ($row['shift'] ?: '-') . ', ' . ($row['accName'] ?: $row['accId']) . ')? PERHATIAN: baris kas DIHAPUS — saldo kas pada tanggal & shift tersebut (Cek Saldo Kas, operan shift, buku besar) ikut BERUBAH MUNDUR. Pastikan uangnya memang sudah dikembalikan / tidak diterima. Nota kembali menjadi piutang.'"
                                confirmText="Ya, hapus pembayaran" />
                        @endif
                    </div>
                </td>
            </tr>
        @empty
            <tr>
                <td colspan="6" class="px-4 py-6 text-sm text-center text-muted-soft dark:text-gray-500">
                    {{ $notaDipilih ? 'Belum ada pembayaran untuk nota ini' : 'Klik salah satu nota di atas untuk melihat riwayat pembayarannya.' }}
                </td>
            </tr>
        @endforelse
    </tbody>
    @if (!empty($riwayatBayar))
        <tfoot class="border-t border-hairline bg-surface-soft dark:bg-gray-800/50 dark:border-gray-700">
            <tr>
                <td colspan="4" class="px-4 py-2 font-semibold text-muted dark:text-gray-400">Total sudah dibayar</td>
                <td class="px-4 py-2 font-mono font-bold text-right text-brand-green dark:text-brand-lime whitespace-nowrap">
                    Rp {{ number_format(collect($riwayatBayar)->sum('nominal')) }}
                </td>
                <td></td>
            </tr>
        </tfoot>
    @endif
</table>
