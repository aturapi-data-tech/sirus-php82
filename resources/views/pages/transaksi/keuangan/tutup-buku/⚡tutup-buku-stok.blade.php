<?php

/**
 * Tutup Buku — Saldo Stok (gudang & apotek medis, gudang non-medis) → TKTXN_SALDOAWALSTOCKS[NON] T+1.
 * Rumus = tutup buku Forms (App\Support\Keuangan\TutupBukuStok): saldo awal + mutasi ledger setahun,
 * semua produk master; HPP = harga beli master saat diproses.
 * Layar ini hanya menampilkan angka; Proses / Batal kelima buku sekaligus ada di halaman induk.
 * ±2.800 produk → tabel menampilkan maks. 500 baris, sisanya lewat pencarian.
 */

use Livewire\Component;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use App\Support\Keuangan\TutupBukuStok;

new class extends Component {
    private const MAKS_BARIS = 500;

    public string $jenis = TutupBukuStok::JENIS_MEDIS;
    /** Tahun yang ditutup, dipilih di halaman induk. */
    #[Locked]
    public int $tahun = 0;
    public string $cari = '';

    public function mount(int $tahun): void
    {
        abort_unless(auth()->user()?->can('keuangan.tutup-buku.lihat'), 403, 'Anda tidak memiliki akses ke Tutup Buku.');
        $this->tahun = $tahun;
    }

    public function updatedJenis(): void
    {
        $this->jenis = $this->jenis === TutupBukuStok::JENIS_NON_MEDIS ? TutupBukuStok::JENIS_NON_MEDIS : TutupBukuStok::JENIS_MEDIS;
        $this->muatUlangStokProduk();
    }

    private function muatUlangStokProduk(): void
    {
        unset($this->stokProdukRows, $this->ringkasan, $this->jumlahStokAwalTersimpan);
    }

    /** Jumlah baris saldo awal T+1 — lebih dari 0 berarti tahun ini sudah diproses. */
    #[Computed]
    public function jumlahStokAwalTersimpan(): int
    {
        return TutupBukuStok::jumlahStokAwalTersimpan($this->jenis, $this->tahun + 1);
    }

    /** Sudah diproses → '…Tampil' memuat qty yang benar-benar tersimpan, bukan hitungan sekarang. */
    #[Computed]
    public function stokProdukRows(): array
    {
        $sudahDiproses = $this->jumlahStokAwalTersimpan > 0;

        return array_map(fn ($row) => $row + [
            'stokGudangTampil' => $sudahDiproses ? ($row['stokGudangTersimpan'] ?? 0.0) : $row['stokGudangHitung'],
            'stokApotekTampil' => $sudahDiproses ? ($row['stokApotekTersimpan'] ?? 0.0) : $row['stokApotekHitung'],
        ], TutupBukuStok::hitungStokAwalBerikutnya($this->jenis, $this->tahun));
    }

    #[Computed]
    public function ringkasan(): array
    {
        $stokProdukRows = collect($this->stokProdukRows);

        return [
            'jumlahProduk' => $stokProdukRows->count(),
            'jumlahBerbeda' => TutupBukuStok::jumlahStokBerbeda($this->stokProdukRows),
            'nilaiGudang' => $stokProdukRows->sum(fn ($row) => $row['stokGudangTampil'] * $row['hpp']),
            'nilaiApotek' => $stokProdukRows->sum(fn ($row) => $row['stokApotekTampil'] * $row['hpp']),
        ];
    }

    /** Baris yang ditampilkan (filter + batas) — data lengkap tetap dipakai saat proses. */
    public function stokProdukTampilRows(): array
    {
        $kataKunci = mb_strtoupper(trim($this->cari));

        return collect($this->stokProdukRows)
            ->when($kataKunci !== '', fn ($stokProdukRows) => $stokProdukRows->filter(fn ($row) => str_contains(mb_strtoupper($row['namaProduk']), $kataKunci) || str_contains(mb_strtoupper($row['productId']), $kataKunci)))
            ->take(self::MAKS_BARIS)->values()->all();
    }
};
?>

<div class="space-y-4">
    <div class="flex flex-wrap items-end gap-4 p-4 border shadow-sm bg-canvas border-hairline rounded-2xl dark:bg-gray-900 dark:border-gray-700">
        <div>
            <x-input-label value="Jenis" />
            <x-tabs variant="pill" class="mt-1">
                <x-tab :active="$jenis === 'medis'" wire:click="$set('jenis', 'medis')">Medis (Gudang + Apotek)</x-tab>
                <x-tab :active="$jenis === 'non-medis'" wire:click="$set('jenis', 'non-medis')">Non-Medis</x-tab>
            </x-tabs>
        </div>
        <div class="pb-2 text-sm text-muted dark:text-gray-400">→ saldo awal stok <strong class="text-ink dark:text-gray-100">{{ $tahun + 1 }}</strong></div>
        <div class="w-56 shrink-0">
            <x-input-label value="Cari produk" />
            <x-text-input type="text" wire:model.live.debounce.400ms="cari" placeholder="Nama / kode..." class="mt-1 text-sm" />
        </div>
    </div>

    @php $ringkasanStok = $this->ringkasan; $stokProdukTampilRows = $this->stokProdukTampilRows(); @endphp
    @if ($this->jumlahStokAwalTersimpan > 0 && $ringkasanStok['jumlahBerbeda'] > 0)
        <div class="px-4 py-2 text-sm border rounded-xl text-amber-800 bg-amber-50 border-amber-200 dark:text-amber-200 dark:bg-amber-900/20 dark:border-amber-700">
            Data berubah sesudah diproses: hitungan sekarang tidak sama dengan yang tersimpan pada
            {{ number_format($ringkasanStok['jumlahBerbeda'], 0, ',', '.') }} produk. Batal lalu Proses ulang untuk memperbarui.
        </div>
    @endif

    <div class="flex flex-wrap items-baseline px-5 py-2.5 text-sm border gap-x-6 gap-y-1 border-hairline rounded-xl bg-canvas dark:bg-gray-900 dark:border-gray-700">
        <span class="text-muted dark:text-gray-400">Produk <span class="ml-1 font-medium text-ink dark:text-gray-100">{{ number_format($ringkasanStok['jumlahProduk'], 0, ',', '.') }}</span></span>
        <span class="text-muted dark:text-gray-400">Nilai gudang awal {{ $tahun + 1 }} <span class="ml-1 font-mono font-medium text-ink dark:text-gray-100">Rp {{ number_format($ringkasanStok['nilaiGudang'], 0, ',', '.') }}</span></span>
        @if ($jenis === 'medis')
            <span class="text-muted dark:text-gray-400">Nilai apotek <span class="ml-1 font-mono font-medium text-ink dark:text-gray-100">Rp {{ number_format($ringkasanStok['nilaiApotek'], 0, ',', '.') }}</span></span>
        @endif
    </div>

    <div class="overflow-auto border shadow-sm max-h-[60vh] bg-canvas border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
        <table class="w-full min-w-full text-sm">
            <thead class="sticky top-0 z-10 text-left text-muted bg-surface-soft dark:bg-gray-800 dark:text-gray-300">
                <tr class="text-xs font-semibold tracking-wide uppercase">
                    <th rowspan="2" class="px-4 py-2 align-bottom">Produk</th>
                    <th colspan="3" class="px-3 py-2 text-center border-l border-hairline dark:border-gray-700">Gudang</th>
                    @if ($jenis === 'medis')
                        <th colspan="3" class="px-3 py-2 text-center border-l border-hairline dark:border-gray-700">Apotek</th>
                    @endif
                    <th rowspan="2" class="px-3 py-2 text-right align-bottom border-l border-hairline dark:border-gray-700">HPP</th>
                </tr>
                <tr class="text-xs font-semibold tracking-wide uppercase">
                    <th class="px-3 py-2 text-right border-l border-hairline dark:border-gray-700">Awal</th>
                    <th class="px-3 py-2 text-right">± Mutasi</th>
                    <th class="px-3 py-2 text-right">Awal {{ $tahun + 1 }}</th>
                    @if ($jenis === 'medis')
                        <th class="px-3 py-2 text-right border-l border-hairline dark:border-gray-700">Awal</th>
                        <th class="px-3 py-2 text-right">± Mutasi</th>
                        <th class="px-3 py-2 text-right">Awal {{ $tahun + 1 }}</th>
                    @endif
                </tr>
            </thead>
            <tbody class="divide-y text-body divide-hairline dark:divide-gray-700 dark:text-gray-200">
                @forelse ($stokProdukTampilRows as $row)
                    <tr wire:key="tb-stok-{{ $row['productId'] }}" class="hover:bg-surface-soft dark:hover:bg-gray-800/60">
                        <td class="px-4 py-2">
                            <div class="text-ink dark:text-gray-100">{{ $row['namaProduk'] }}</div>
                            <div class="font-mono text-xs text-muted dark:text-gray-400">{{ $row['productId'] }}{{ $row['aktif'] ? '' : ' · nonaktif' }}</div>
                        </td>
                        <td class="px-3 py-2 font-mono text-right border-l border-hairline dark:border-gray-700">{{ number_format($row['stokGudangAwal'], 0, ',', '.') }}</td>
                        <td class="px-3 py-2 font-mono text-right">{{ number_format($row['mutasiGudang'], 0, ',', '.') }}</td>
                        <td class="px-3 py-2 font-mono font-semibold text-right">
                            {{ number_format($row['stokGudangTampil'], 0, ',', '.') }}
                        </td>
                        @if ($jenis === 'medis')
                            <td class="px-3 py-2 font-mono text-right border-l border-hairline dark:border-gray-700">{{ number_format($row['stokApotekAwal'], 0, ',', '.') }}</td>
                            <td class="px-3 py-2 font-mono text-right">{{ number_format($row['mutasiApotek'], 0, ',', '.') }}</td>
                            <td class="px-3 py-2 font-mono font-semibold text-right">
                                {{ number_format($row['stokApotekTampil'], 0, ',', '.') }}
                            </td>
                        @endif
                        <td class="px-3 py-2 font-mono text-right border-l border-hairline dark:border-gray-700">{{ number_format($row['hpp'], 0, ',', '.') }}</td>
                    </tr>
                @empty
                    <x-baris-kosong :kolom="$jenis === 'medis' ? 8 : 5">
                        Tidak ada produk.
                    </x-baris-kosong>
                @endforelse
            </tbody>
        </table>
        @if (count($stokProdukTampilRows) >= 500)
            <div class="px-4 py-2 text-xs text-muted dark:text-gray-400">Ditampilkan 500 baris pertama — pakai pencarian untuk produk lain. Proses tetap mencakup semua produk.</div>
        @endif
    </div>
</div>
