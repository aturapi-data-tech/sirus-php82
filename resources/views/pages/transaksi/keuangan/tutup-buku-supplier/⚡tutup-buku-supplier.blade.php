<?php

/**
 * Tutup Buku Hutang & DP Supplier — proses tahunan saldo awal per supplier.
 *
 * Menulis TKTXN_SALDOAWALHUTANGS[NON] tahun T+1 dari tahun T dengan rumus yang SAMA PERSIS
 * dengan tutup buku Forms 6i (App\Support\Keuangan\TutupBukuSupplier). Layar ini hanya
 * menampilkan angka; Proses / Batal kelima buku sekaligus ada di halaman induk Tutup Buku Tahunan.
 * Opname saldo DP tidak dimasukkan (tetap dihitung terpisah oleh SaldoDpSupplier).
 *
 * Hak keuangan.tutup-buku (Role Control). Tidak menyentuh saldo akun Neraca (tktxn_saldoawalakuns).
 */

use Livewire\Component;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use App\Support\Keuangan\SaldoDpSupplier;
use App\Support\Keuangan\TutupBukuSupplier;

new class extends Component {
    public string $jenis = SaldoDpSupplier::JENIS_PBF;
    /** Tahun yang ditutup, dipilih di halaman induk. */
    #[Locked]
    public int $tahun = 0;

    public function mount(int $tahun): void
    {
        abort_unless(auth()->user()?->can('keuangan.tutup-buku.lihat'), 403, 'Anda tidak memiliki akses ke Tutup Buku Supplier.');
        $this->tahun = $tahun;
    }

    public function updatedJenis(): void
    {
        $this->jenis = $this->jenis === SaldoDpSupplier::JENIS_NON_MEDIS ? SaldoDpSupplier::JENIS_NON_MEDIS : SaldoDpSupplier::JENIS_PBF;
        $this->muatUlangSaldoSupplier();
    }

    private function muatUlangSaldoSupplier(): void
    {
        unset($this->saldoSupplierRows, $this->ringkasan, $this->jumlahSaldoAwalTersimpan);
    }

    /** Jumlah baris saldo awal T+1 — lebih dari 0 berarti tahun ini sudah diproses. */
    #[Computed]
    public function jumlahSaldoAwalTersimpan(): int
    {
        return TutupBukuSupplier::jumlahSaldoAwalTersimpan($this->jenis, $this->tahun + 1);
    }

    /** Per supplier. Sudah diproses → '…Tampil' memuat saldo yang benar-benar tersimpan, bukan hitungan sekarang. */
    #[Computed]
    public function saldoSupplierRows(): array
    {
        $sudahDiproses = $this->jumlahSaldoAwalTersimpan > 0;

        return array_map(fn ($row) => $row + [
            'hutangTampil' => $sudahDiproses ? ($row['hutangTersimpan'] ?? 0.0) : $row['hutangHitung'],
            'dpTampil' => $sudahDiproses ? ($row['dpTersimpan'] ?? 0.0) : $row['dpHitung'],
        ], TutupBukuSupplier::hitungSaldoAwalSupplierBerikutnya($this->jenis, $this->tahun));
    }

    #[Computed]
    public function ringkasan(): array
    {
        $saldoSupplierRows = collect($this->saldoSupplierRows);

        return [
            'jumlahSupplier' => $saldoSupplierRows->count(),
            'totalHutang' => $saldoSupplierRows->sum('hutangTampil'),
            'totalDp' => $saldoSupplierRows->sum('dpTampil'),
            'jumlahBerbeda' => TutupBukuSupplier::jumlahSaldoBerbeda($this->saldoSupplierRows),
        ];
    }
};
?>

<div>
    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 gap-4 px-6 pt-2 pb-6">

            {{-- Toolbar --}}
            <div class="flex flex-wrap items-end gap-4 p-4 border shadow-sm bg-canvas border-hairline rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                <div>
                    <x-input-label value="Jenis Supplier" />
                    <x-tabs variant="pill" class="mt-1">
                        <x-tab :active="$jenis === 'pbf'" wire:click="$set('jenis', 'pbf')">PBF (Obat)</x-tab>
                        <x-tab :active="$jenis === 'non-medis'" wire:click="$set('jenis', 'non-medis')">Non-Medis</x-tab>
                    </x-tabs>
                </div>
                <div class="pb-2 text-sm text-muted dark:text-gray-400">
                    → menghasilkan <strong class="text-ink dark:text-gray-100">saldo awal {{ $tahun + 1 }}</strong>
                </div>
            </div>

            @php $ringkasanSupplier = $this->ringkasan; @endphp
            @if ($this->jumlahSaldoAwalTersimpan > 0 && $ringkasanSupplier['jumlahBerbeda'] > 0)
                <div class="px-4 py-2 text-sm border rounded-xl text-amber-800 bg-amber-50 border-amber-200 dark:text-amber-200 dark:bg-amber-900/20 dark:border-amber-700">
                    Data berubah sesudah diproses: hitungan sekarang tidak sama dengan yang tersimpan pada
                    {{ number_format($ringkasanSupplier['jumlahBerbeda'], 0, ',', '.') }} supplier. Batal lalu Proses ulang untuk memperbarui.
                </div>
            @endif

            {{-- Panduan --}}
            <div x-data="{ open: false }"
                class="overflow-hidden border shrink-0 rounded-2xl bg-blue-50 border-blue-200 dark:bg-blue-900/20 dark:border-blue-700">
                <button type="button" @click="open = !open"
                    class="flex items-center justify-between w-full px-3 py-2 text-sm font-semibold text-blue-900 transition-colors hover:bg-blue-100 dark:text-blue-200 dark:hover:bg-blue-900/30">
                    <span class="flex items-center gap-2">
                        <svg class="w-4 h-4 text-blue-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                        Cara Pakai — Tutup Buku Hutang &amp; DP Supplier
                    </span>
                    <svg class="w-4 h-4 text-blue-600 transition-transform" :class="open ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                    </svg>
                </button>
                <div x-show="open" x-collapse class="px-3 pb-3 text-xs text-blue-900 dark:text-blue-200">
                    <ul class="ml-4 space-y-1 list-disc">
                        <li>Angka di sini ikut ditulis saat <strong>Proses Tutup Buku</strong> di atas dijalankan.</li>
                        <li><strong>Hutang</strong> awal baru = hutang awal + pembelian (nota Hutang/Lunas, setelah diskon, PPN, materai) − pembayaran (kas + DP).</li>
                        <li><strong>DP</strong> awal baru = DP awal + setor DP − DP terpakai. Opname saldo DP tidak dimasukkan — tetap dihitung terpisah.</li>
                        <li>Rumusnya sama persis dengan tutup buku Forms, jadi hasilnya sama walau dijalankan dari Forms atau dari sini.</li>
                        <li>Hanya saldo per supplier. Saldo akun Neraca ada di tab Saldo Akun.</li>
                    </ul>
                </div>
            </div>

            {{-- Ringkasan --}}
            <div class="flex flex-wrap items-baseline px-5 py-2.5 text-sm border gap-x-6 gap-y-1 border-hairline rounded-xl bg-canvas dark:bg-gray-900 dark:border-gray-700">
                <span class="text-muted dark:text-gray-400">Supplier <span class="ml-1 font-medium text-ink dark:text-gray-100">{{ $ringkasanSupplier['jumlahSupplier'] }}</span></span>
                <span class="text-muted dark:text-gray-400">Σ Hutang awal {{ $tahun + 1 }} <span class="ml-1 font-mono font-medium text-ink dark:text-gray-100">Rp {{ number_format($ringkasanSupplier['totalHutang'], 0, ',', '.') }}</span></span>
                <span class="text-muted dark:text-gray-400">Σ DP awal {{ $tahun + 1 }} <span class="ml-1 font-mono font-medium text-ink dark:text-gray-100">Rp {{ number_format($ringkasanSupplier['totalDp'], 0, ',', '.') }}</span></span>
            </div>

            {{-- Tabel --}}
            <div class="flex flex-col flex-1 min-h-0 border shadow-sm bg-canvas border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                <div class="flex-1 min-h-0 overflow-auto">
                    <table class="w-full min-w-full text-sm">
                        <thead class="sticky top-0 z-10 text-left text-muted bg-surface-soft dark:bg-gray-800 dark:text-gray-300">
                            <tr class="text-xs font-semibold tracking-wide uppercase">
                                <th rowspan="2" class="px-4 py-2 align-bottom">Supplier</th>
                                <th colspan="4" class="px-4 py-2 text-center border-l border-hairline dark:border-gray-700">Hutang</th>
                                <th colspan="4" class="px-4 py-2 text-center border-l border-hairline dark:border-gray-700">DP (Uang Muka)</th>
                            </tr>
                            <tr class="text-xs font-semibold tracking-wide uppercase">
                                <th class="px-3 py-2 text-right border-l border-hairline dark:border-gray-700">Awal {{ $tahun }}</th>
                                <th class="px-3 py-2 text-right">+ Beli</th>
                                <th class="px-3 py-2 text-right">− Bayar</th>
                                <th class="px-3 py-2 text-right">Awal {{ $tahun + 1 }}</th>
                                <th class="px-3 py-2 text-right border-l border-hairline dark:border-gray-700">Awal {{ $tahun }}</th>
                                <th class="px-3 py-2 text-right">+ Setor</th>
                                <th class="px-3 py-2 text-right">− Pakai</th>
                                <th class="px-3 py-2 text-right">Awal {{ $tahun + 1 }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y text-body divide-hairline dark:divide-gray-700 dark:text-gray-200">
                            @forelse ($this->saldoSupplierRows as $row)
                                <tr wire:key="tutup-buku-{{ $row['suppId'] }}" class="hover:bg-surface-soft dark:hover:bg-gray-800/60">
                                    <td class="px-4 py-2">
                                        <div class="font-medium text-ink dark:text-gray-100">{{ $row['namaSupplier'] }}</div>
                                        <div class="font-mono text-xs text-muted dark:text-gray-400">{{ $row['suppId'] }}</div>
                                    </td>
                                    <td class="px-3 py-2 font-mono text-right whitespace-nowrap border-l border-hairline dark:border-gray-700">{{ number_format($row['hutangAwal'], 0, ',', '.') }}</td>
                                    <td class="px-3 py-2 font-mono text-right whitespace-nowrap">{{ number_format($row['beli'], 0, ',', '.') }}</td>
                                    <td class="px-3 py-2 font-mono text-right whitespace-nowrap">{{ number_format($row['bayar'], 0, ',', '.') }}</td>
                                    <td class="px-3 py-2 font-mono font-semibold text-right whitespace-nowrap">
                                        {{ number_format($row['hutangTampil'], 0, ',', '.') }}
                                    </td>
                                    <td class="px-3 py-2 font-mono text-right whitespace-nowrap border-l border-hairline dark:border-gray-700">{{ number_format($row['dpAwal'], 0, ',', '.') }}</td>
                                    <td class="px-3 py-2 font-mono text-right whitespace-nowrap">{{ number_format($row['setor'], 0, ',', '.') }}</td>
                                    <td class="px-3 py-2 font-mono text-right whitespace-nowrap">{{ number_format($row['pakaiDp'], 0, ',', '.') }}</td>
                                    <td class="px-3 py-2 font-mono font-semibold text-right whitespace-nowrap">
                                        {{ number_format($row['dpTampil'], 0, ',', '.') }}
                                    </td>
                                </tr>
                            @empty
                                <x-baris-kosong :kolom="9">
                                    Tidak ada supplier dengan saldo / transaksi di tahun {{ $tahun }}.
                                </x-baris-kosong>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
