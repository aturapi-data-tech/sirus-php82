<?php

/**
 * Tutup Buku Tahunan — satu menu, tiga tab (hak keuangan.tutup-buku di Role Control):
 *   - Saldo Akun (Kas & Neraca)  → TKTXN_SALDOAWALAKUNS        (⚡tutup-buku-akun)
 *   - Stok                       → TKTXN_SALDOAWALSTOCKS[NON]   (⚡tutup-buku-stok)
 *   - Hutang & DP Supplier       → TKTXN_SALDOAWALHUTANGS[NON]  (keuangan/tutup-buku-supplier)
 * Satu tombol Proses / Batal untuk semuanya (TutupBukuTahunan); tab hanya menampilkan angka.
 * Ketiganya meniru rumus tutup buku Forms 6i yang dibuktikan dari data (lihat kelas TutupBuku*).
 */

use Livewire\Component;
use Livewire\Attributes\Computed;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\QueryException;
use App\Support\Keuangan\TutupBukuTahunan;

new class extends Component {
    public string $tab = 'akun';
    /** Tahun yang ditutup — menghasilkan saldo awal tahun berikutnya. */
    public int $tahun = 0;
    /** Naik setiap Proses / Batal supaya tab memuat ulang angkanya. */
    public int $versi = 0;

    public function mount(): void
    {
        abort_unless(auth()->user()?->can('keuangan.tutup-buku.lihat'), 403, 'Anda tidak memiliki akses ke Tutup Buku.');
        $this->tahun = (int) Carbon::now()->year - 1;
    }

    public function updatedTahun(): void
    {
        $this->tahun = max(2020, min((int) $this->tahun, (int) Carbon::now()->year));
        unset($this->jumlahSaldoAwalTahunBerikutnya, $this->jumlahSaldoAwalDuaTahunLagi);
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, ['akun', 'stok', 'supplier'], true)) {
            $this->tab = $tab;
        }
    }

    /** Nama buku => jumlah baris saldo awal T+1. Ada satu baris saja = tahun ini sudah diproses. */
    #[Computed]
    public function jumlahSaldoAwalTahunBerikutnya(): array
    {
        return TutupBukuTahunan::jumlahPerBuku($this->tahun + 1);
    }

    /** Nama buku => jumlah baris saldo awal T+2. Bila ada, tahun ini tidak boleh dibatalkan. */
    #[Computed]
    public function jumlahSaldoAwalDuaTahunLagi(): array
    {
        return TutupBukuTahunan::jumlahPerBuku($this->tahun + 2);
    }

    public function proses(): void
    {
        $this->jalankanTutupBuku('proses');
    }

    public function batalTutupBuku(): void
    {
        $this->jalankanTutupBuku('batal');
    }

    /** $aksiTutupBuku: 'proses' | 'batal'; nilai lain ditolak match, tidak pernah jatuh ke batal. */
    private function jalankanTutupBuku(string $aksiTutupBuku): void
    {
        if (!auth()->user()?->can('keuangan.tutup-buku.ubah')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak memiliki akses untuk memproses atau membatalkan tutup buku.');
            return;
        }

        $konteksLog = ['aksi' => $aksiTutupBuku, 'tahun_ditutup' => $this->tahun, 'user' => auth()->user()?->myuser_code];
        set_time_limit(300); // kelima buku dihitung berurutan
        try {
            $jumlahPerBuku = match ($aksiTutupBuku) {
                'proses' => TutupBukuTahunan::proses($this->tahun),
                'batal' => TutupBukuTahunan::batal($this->tahun),
            };
        } catch (\DomainException $e) {
            unset($this->jumlahSaldoAwalTahunBerikutnya, $this->jumlahSaldoAwalDuaTahunLagi);
            $this->dispatch('toast', type: 'warning', message: $e->getMessage());
            return;
        } catch (QueryException $e) {
            Log::warning('Tutup buku tahunan gagal, tidak ada yang berubah', $konteksLog + ['pesan' => $e->getMessage()]);
            $this->dispatch('toast', type: 'error', message: "Tutup buku {$this->tahun} gagal, tidak ada yang berubah: " . $e->getMessage());
            return;
        }

        Log::info('Tutup buku tahunan', $konteksLog + ['baris' => $jumlahPerBuku]);
        unset($this->jumlahSaldoAwalTahunBerikutnya, $this->jumlahSaldoAwalDuaTahunLagi);
        $this->versi++;
        $teksJumlahBaris = number_format(array_sum($jumlahPerBuku), 0, ',', '.');
        $this->dispatch('toast', type: 'success', message: match ($aksiTutupBuku) {
            'proses' => "Tutup buku {$this->tahun} selesai: {$teksJumlahBaris} baris saldo awal " . ($this->tahun + 1) . ' tersimpan.',
            'batal' => "Tutup buku {$this->tahun} dibatalkan: {$teksJumlahBaris} baris saldo awal " . ($this->tahun + 1) . ' dihapus. Silakan proses ulang.',
        });
    }
};
?>

<div>
    <x-page-title title="Tutup Buku Tahunan"
        subtitle="Saldo awal tahun berikutnya — akun (Kas & Neraca), stok, serta hutang & DP supplier" />

    <div class="px-6 pt-2 pb-6 space-y-4 bg-surface-soft dark:bg-gray-800 min-h-[calc(100vh-5rem)]">
        @php
            $jumlahSaldoAwalTahunBerikutnya = $this->jumlahSaldoAwalTahunBerikutnya;
            $sudahDiproses = array_sum($jumlahSaldoAwalTahunBerikutnya) > 0;
            $bukuKosong = implode(', ', array_keys($jumlahSaldoAwalTahunBerikutnya, 0, true));
            $alasanTolakBatal = $sudahDiproses ? TutupBukuTahunan::alasanTolakBatal($tahun, $jumlahSaldoAwalTahunBerikutnya, $this->jumlahSaldoAwalDuaTahunLagi) : null;
            $teksJumlahBaris = number_format(array_sum($jumlahSaldoAwalTahunBerikutnya), 0, ',', '.');
        @endphp
        <div class="flex flex-wrap items-center gap-6 px-5 py-4 border shadow-sm rounded-2xl {{ $sudahDiproses ? 'bg-emerald-50 border-emerald-200 dark:bg-emerald-900/20 dark:border-emerald-700' : 'bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700' }}">
            <div class="w-36 shrink-0">
                <x-input-label value="Tahun yang ditutup" />
                <x-select-input wire:model.live="tahun" class="mt-1">
                    @for ($tahunPilihan = (int) now()->year; $tahunPilihan >= 2020; $tahunPilihan--)
                        <option value="{{ $tahunPilihan }}">{{ $tahunPilihan }}</option>
                    @endfor
                </x-select-input>
            </div>
            <div class="flex-1 min-w-0 text-sm text-body dark:text-gray-300">
                @if ($sudahDiproses)
                    <div class="text-2xl font-semibold text-emerald-800 dark:text-emerald-300">Sudah diproses</div>
                    <div>Saldo awal {{ $tahun + 1 }} tersimpan: @foreach ($jumlahSaldoAwalTahunBerikutnya as $namaBuku => $jumlahBaris){{ $loop->first ? '' : ' · ' }}{{ $namaBuku }} {{ number_format($jumlahBaris, 0, ',', '.') }}@endforeach baris.</div>
                    @if ($bukuKosong !== '')
                        <div class="mt-1 font-medium text-amber-800 dark:text-amber-200">Masih kosong: {{ $bukuKosong }}. Bila seharusnya berisi, Batal lalu Proses ulang.</div>
                    @endif
                    @if ($alasanTolakBatal)
                        <div class="mt-1">{{ $alasanTolakBatal }}</div>
                    @endif
                @else
                    <div class="text-2xl font-semibold text-ink dark:text-gray-100">Belum diproses</div>
                    <div>Satu kali Proses menulis saldo awal {{ $tahun + 1 }} untuk {{ implode(', ', array_keys($jumlahSaldoAwalTahunBerikutnya)) }}.</div>
                @endif
            </div>
            @can('keuangan.tutup-buku.ubah')
                {{-- wire:key wajib beda per keadaan: tanpa itu Alpine memakai aksi tombol lama (Batal menjalankan Proses). --}}
                @if ($sudahDiproses)
                    <div wire:key="tutup-buku-batal">
                        <x-confirm-button variant="danger" action="batalTutupBuku()" :disabled="$alasanTolakBatal !== null"
                            :title="'Batal Tutup Buku ' . $tahun"
                            :message="$teksJumlahBaris . ' baris saldo awal ' . ($tahun + 1) . ' (akun, stok, hutang & DP supplier) akan dihapus, termasuk koreksi manual saldo awal ' . ($tahun + 1) . '. Transaksi tidak disentuh. HPP stok ikut terhapus; proses ulang memakai harga beli master terbaru, sehingga HPP di Laba Rugi dan Neraca ' . ($tahun + 1) . ' bisa berubah. Segera proses ulang: sampai itu dilakukan, kas, neraca, dan stok ' . ($tahun + 1) . ' tanpa saldo awal, jadi jangan stock opname dulu.'"
                            confirmText="Ya, hapus saldo awal" cancelText="Tidak jadi">
                            <x-ikon nama="batalkan" /> Batal Tutup Buku {{ $tahun }}
                        </x-confirm-button>
                    </div>
                @else
                    <div wire:key="tutup-buku-proses">
                        <x-confirm-button variant="primary" action="proses()" :title="'Proses Tutup Buku ' . $tahun"
                            :message="'Saldo awal ' . ($tahun + 1) . ' untuk akun, stok, serta hutang & DP supplier ditulis sekaligus dari hitungan tahun ' . $tahun . '. HPP stok memakai harga beli master saat ini. Proses memakan waktu beberapa saat.'"
                            confirmText="Ya, proses">
                            <x-ikon nama="proses" /> Proses Tutup Buku {{ $tahun }}
                        </x-confirm-button>
                    </div>
                @endif
            @endcan
        </div>

        @if ($tahun >= (int) now()->year)
            <div class="px-4 py-2 text-sm border rounded-xl text-amber-800 bg-amber-50 border-amber-200 dark:text-amber-200 dark:bg-amber-900/20 dark:border-amber-700">
                Tahun {{ $tahun }} belum berakhir — angka masih akan berubah. Boleh diproses, tetapi setelah 31 Desember harus Batal lalu Proses ulang.
            </div>
        @endif

        <x-tabs variant="underline" class="flex-wrap">
            <x-tab :active="$tab === 'akun'" color="emerald" wire:click="setTab('akun')">Saldo Akun (Kas &amp; Neraca)</x-tab>
            <x-tab :active="$tab === 'stok'" color="blue" wire:click="setTab('stok')">Stok</x-tab>
            <x-tab :active="$tab === 'supplier'" color="purple" wire:click="setTab('supplier')">Hutang &amp; DP Supplier</x-tab>
        </x-tabs>

        {{-- Panduan --}}
        <div x-data="{ open: false }" class="overflow-hidden border rounded-2xl bg-blue-50 border-blue-200 dark:bg-blue-900/20 dark:border-blue-700">
            <button type="button" @click="open = !open"
                class="flex items-center justify-between w-full px-3 py-2 text-sm font-semibold text-blue-900 transition-colors hover:bg-blue-100 dark:text-blue-200 dark:hover:bg-blue-900/30">
                <span class="flex items-center gap-2">
                    <svg class="w-4 h-4 text-blue-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                    Cara Pakai — Tutup Buku Tahunan
                </span>
                <svg class="w-4 h-4 text-blue-600 transition-transform" :class="open ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" /></svg>
            </button>
            <div x-show="open" x-collapse class="px-3 pb-3 text-xs text-blue-900 dark:text-blue-200">
                <ul class="ml-4 space-y-1 list-disc">
                    <li>Jalankan awal Januari untuk tahun yang baru berakhir. Satu kali <strong>Proses</strong> mencakup Saldo Akun, Stok, serta Hutang &amp; DP Supplier; tab di bawah hanya untuk melihat angkanya.</li>
                    <li>Rumus ketiganya sama dengan tutup buku Forms 6i (dibuktikan dari data 2023–2026), jadi hasilnya tidak bentrok bila sebagian masih ditutup dari Forms.</li>
                    <li><strong>Saldo Akun</strong>: akun neraca = saldo awal + debit − kredit setahun (akun K: + kredit − debit). <strong>L01 Laba (Rugi)</strong> menjadi penyeimbang sehingga Σ D − Σ K sama dengan tahun sebelumnya. KAS tahun depan = saldo akhir Cek Saldo Kas 31 Desember.</li>
                    <li><strong>Stok</strong>: semua produk master, saldo awal + mutasi kartu stok setahun (gudang, apotek, non-medis). HPP = harga beli master saat diproses; Batal lalu Proses ulang memakai harga master terbaru.</li>
                    <li><strong>Proses</strong> menulis saldo awal tahun berikutnya sekaligus; bila satu bagian gagal, tidak ada yang ditulis. Ditolak bila saldo awal itu sudah ada, termasuk yang diisi manual lewat Saldo Kas.</li>
                    <li>Ada kesalahan? <strong>Batal Tutup Buku</strong> (semua saldo awal tahun berikutnya dihapus, koreksi manual ikut hilang, isinya dicatat di log), perbaiki transaksinya, lalu <strong>Proses</strong> ulang. Transaksi tidak disentuh.</li>
                    <li>Batal ditolak bila saldo awal tahun sesudahnya sudah ada: batalkan dulu dari tahun yang paling akhir.</li>
                    <li>Catatan: jurnal web memuat kas non-medis yang tidak ada di Forms, sehingga saldo akun hasil web bisa berbeda dari Forms sebesar transaksi itu.</li>
                </ul>
            </div>
        </div>

        @if ($tab === 'akun')
            <livewire:pages::transaksi.keuangan.tutup-buku.tutup-buku-akun :tahun="$tahun" wire:key="tb-akun-{{ $tahun }}-{{ $versi }}" />
        @elseif ($tab === 'stok')
            <livewire:pages::transaksi.keuangan.tutup-buku.tutup-buku-stok :tahun="$tahun" wire:key="tb-stok-{{ $tahun }}-{{ $versi }}" />
        @else
            <livewire:pages::transaksi.keuangan.tutup-buku-supplier.tutup-buku-supplier :tahun="$tahun" wire:key="tb-supplier-{{ $tahun }}-{{ $versi }}" />
        @endif
    </div>
</div>
