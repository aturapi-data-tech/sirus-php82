<?php

/**
 * Tutup Buku — Saldo Akun (Kas & Neraca) → TKTXN_SALDOAWALAKUNS tahun T+1.
 * Rumus = tutup buku Forms (App\Support\Keuangan\TutupBukuAkun): akun neraca saldo awal + arus jurnal
 * setahun, L01 LABA (RUGI) sebagai penyeimbang. Hitungan per cabang jurnal (±5 dtk) — dijalankan lewat
 * tombol Hitung, hasilnya disimpan sebagai properti (≤ 50 baris), bukan dihitung tiap render.
 * Layar ini hanya menampilkan angka; Proses / Batal kelima buku sekaligus ada di halaman induk.
 */

use Livewire\Component;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use App\Support\Keuangan\TutupBukuAkun;

new class extends Component {
    /** Tahun yang ditutup, dipilih di halaman induk. */
    #[Locked]
    public int $tahun = 0;
    /** Hasil Hitung — kosong = belum dihitung untuk tahun ini. */
    public array $saldoAkunRows = [];
    public ?int $tahunDihitung = null;

    public function mount(int $tahun): void
    {
        abort_unless(auth()->user()?->can('keuangan.tutup-buku.lihat'), 403, 'Anda tidak memiliki akses ke Tutup Buku.');
        $this->tahun = $tahun;
    }

    /** Jumlah baris saldo awal T+1 — lebih dari 0 berarti tahun ini sudah diproses. */
    #[Computed]
    public function jumlahSaldoAwalTersimpan(): int
    {
        return TutupBukuAkun::jumlahSaldoAwalTersimpan($this->tahun + 1);
    }

    public function hitung(): void
    {
        unset($this->jumlahSaldoAwalTersimpan);
        $sudahDiproses = $this->jumlahSaldoAwalTersimpan > 0;
        // Sudah diproses → tampilkan saldo awal yang benar-benar tersimpan, bukan hitungan sekarang.
        $this->saldoAkunRows = array_map(
            fn ($row) => $row + ['saldoTampil' => $sudahDiproses ? ($row['saldoTersimpan'] ?? 0.0) : $row['saldoHitung']],
            TutupBukuAkun::hitungSaldoAwalAkunBerikutnya($this->tahun),
        );
        $this->tahunDihitung = $this->tahun;
    }

    public function ringkasan(): array
    {
        $saldoAkunRows = collect($this->saldoAkunRows);
        $totalDebit = $saldoAkunRows->where('sisiDebitKredit', 'D')->sum('saldoTampil');
        $totalKredit = $saldoAkunRows->where('sisiDebitKredit', 'K')->sum('saldoTampil');

        return [
            'jumlahAkun' => $saldoAkunRows->count(),
            'totalKas' => $saldoAkunRows->filter(fn ($row) => str_starts_with($row['accId'], '1.1A01'))->sum('saldoTampil'),
            'selisihDebitKredit' => $totalDebit - $totalKredit,
            'jumlahBerbeda' => TutupBukuAkun::jumlahSaldoBerbeda($this->saldoAkunRows),
        ];
    }
};
?>

<div class="space-y-4">
    {{-- Toolbar --}}
    <div class="flex flex-wrap items-end gap-4 p-4 border shadow-sm bg-canvas border-hairline rounded-2xl dark:bg-gray-900 dark:border-gray-700">
        <div class="pb-2 text-sm text-muted dark:text-gray-400">→ saldo awal akun <strong class="text-ink dark:text-gray-100">{{ $tahun + 1 }}</strong></div>
        <x-secondary-button type="button" wire:click="hitung" class="h-11" wire:loading.attr="disabled" wire:target="hitung">
            <span wire:loading.remove wire:target="hitung" class="inline-flex items-center gap-2"><x-ikon nama="cari" /> Hitung</span>
            <span wire:loading wire:target="hitung"><x-loading /> Menghitung jurnal setahun...</span>
        </x-secondary-button>
    </div>

    @php $ringkasanSaldoAkun = $tahunDihitung === $tahun ? $this->ringkasan() : null; @endphp
    @if ($this->jumlahSaldoAwalTersimpan > 0 && $ringkasanSaldoAkun !== null && $ringkasanSaldoAkun['jumlahBerbeda'] > 0)
        <div class="px-4 py-2 text-sm border rounded-xl text-amber-800 bg-amber-50 border-amber-200 dark:text-amber-200 dark:bg-amber-900/20 dark:border-amber-700">
            Data berubah sesudah diproses: hitungan sekarang tidak sama dengan yang tersimpan pada
            {{ number_format($ringkasanSaldoAkun['jumlahBerbeda'], 0, ',', '.') }} akun. Batal lalu Proses ulang untuk memperbarui.
        </div>
    @endif

    @if ($tahunDihitung !== $tahun)
        <div class="px-6 py-12 text-sm text-center border border-dashed rounded-2xl text-muted border-hairline bg-canvas dark:bg-gray-900 dark:border-gray-700 dark:text-gray-400">
            Klik <strong>Hitung</strong> untuk menghitung saldo awal akun {{ $tahun + 1 }} dari jurnal tahun {{ $tahun }} (± 5 detik). Hitung belum menulis apa pun.
        </div>
    @else
        <div class="flex flex-wrap items-baseline px-5 py-2.5 text-sm border gap-x-6 gap-y-1 border-hairline rounded-xl bg-canvas dark:bg-gray-900 dark:border-gray-700">
            <span class="text-muted dark:text-gray-400">Akun <span class="ml-1 font-medium text-ink dark:text-gray-100">{{ $ringkasanSaldoAkun['jumlahAkun'] }}</span></span>
            <span class="text-muted dark:text-gray-400">Σ Kas &amp; Bank awal {{ $tahun + 1 }} <span class="ml-1 font-mono font-medium text-ink dark:text-gray-100">Rp {{ number_format($ringkasanSaldoAkun['totalKas'], 0, ',', '.') }}</span></span>
            <span class="text-muted dark:text-gray-400" title="Σ akun D − Σ akun K. L01 dibuat sebagai penyeimbang sehingga angka ini sama dengan tahun sebelumnya.">Σ D − Σ K <span class="ml-1 font-mono font-medium text-ink dark:text-gray-100">{{ number_format($ringkasanSaldoAkun['selisihDebitKredit'], 0, ',', '.') }}</span></span>
        </div>

        <div class="overflow-auto border shadow-sm max-h-[60vh] bg-canvas border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
            <table class="w-full min-w-full text-sm">
                <thead class="sticky top-0 z-10 text-left text-muted bg-surface-soft dark:bg-gray-800 dark:text-gray-300">
                    <tr class="text-xs font-semibold tracking-wide uppercase">
                        <th class="px-4 py-2">Akun</th>
                        <th class="px-3 py-2 text-center">D/K</th>
                        <th class="px-3 py-2 text-right">Awal {{ $tahun }}</th>
                        <th class="px-3 py-2 text-right">Debit {{ $tahun }}</th>
                        <th class="px-3 py-2 text-right">Kredit {{ $tahun }}</th>
                        <th class="px-3 py-2 text-right">Awal {{ $tahun + 1 }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y text-body divide-hairline dark:divide-gray-700 dark:text-gray-200">
                    @foreach ($saldoAkunRows as $row)
                        <tr wire:key="tb-akun-{{ $row['accId'] }}" class="hover:bg-surface-soft dark:hover:bg-gray-800/60 {{ $row['akunPenyeimbang'] ? 'bg-violet-50/60 dark:bg-violet-900/10' : '' }}">
                            <td class="px-4 py-2">
                                <span class="font-mono text-xs text-muted dark:text-gray-400">{{ $row['accId'] }}</span>
                                <span class="ml-1 text-ink dark:text-gray-100">{{ $row['namaAkun'] }}</span>
                                @if ($row['akunPenyeimbang'])
                                    <div class="text-xs text-violet-700 dark:text-violet-300">Penyeimbang — menyerap laba/rugi tahun {{ $tahun }}</div>
                                @endif
                            </td>
                            <td class="px-3 py-2 text-center">{{ $row['sisiDebitKredit'] }}</td>
                            <td class="px-3 py-2 font-mono text-right whitespace-nowrap">{{ number_format($row['saldoAwal'], 0, ',', '.') }}</td>
                            <td class="px-3 py-2 font-mono text-right whitespace-nowrap">{{ number_format($row['debit'], 0, ',', '.') }}</td>
                            <td class="px-3 py-2 font-mono text-right whitespace-nowrap">{{ number_format($row['kredit'], 0, ',', '.') }}</td>
                            <td class="px-3 py-2 font-mono font-semibold text-right whitespace-nowrap">
                                {{ number_format($row['saldoTampil'], 0, ',', '.') }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
