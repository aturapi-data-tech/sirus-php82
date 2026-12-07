<?php
// TAB APLICARES BPJS — tampilkan apa adanya data ruangan yang terdaftar di Aplicares (dimuat otomatis saat tab dibuka),
// plus aksi per baris (Samakan kapasitas, Hapus) & Hapus Semua. Sinkronkan dari Master Kamar DICABUT dari tab ini
// (2026-12-07, UX ditata ulang); App\Support\Kamar\RencanaSinkronKamar::aplicares() belum dipakai lagi.
// Salah satu tab halaman Master Kamar (bar tab di ../../⚡master-kamar.blade.php);
// satu tab = satu komponen = satu file, state & aksinya sendiri.
// Dipasang pembungkus ../../⚡master-kamar.blade.php hanya saat tabnya aktif (bingkai tinggi tetap dari sana).

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\BPJS\AplicaresTrait;
use App\Support\Kamar\TempatTidurKamar;

new class extends Component {
    use AplicaresTrait;

    /* --- Data Terdaftar Aplicares (Section 3 tab Aplicares) --- */
    public bool   $loadingAplicares     = false;
    public string $aplicaresError       = '';
    public array  $aplicaresData        = [];
    public int    $aplicTotal           = 0;
    public bool   $sudahTarikAplicares  = false;
    /** map room_id => jumlah bed lokal, untuk deteksi mismatch kapasitas Aplicares */
    public array  $bedCountLokal        = [];

    /** Nama kelas Aplicares untuk kode (KL1 → Kelas I); kosong bila kode tak dikenal. */
    public function labelKelasAplicares(?string $kodeKelas): string
    {
        return TempatTidurKamar::LABEL_KELAS_APLICARES[strtoupper(trim((string) ($kodeKelas ?? '')))] ?? '';
    }

    /** Dipanggil wire:init saat tab dibuka — data API langsung tampil tanpa klik. */
    public function muatAwal(): void
    {
        if (!$this->sudahTarikAplicares) {
            $this->muatDaftarKamarTerdaftarAplicares(false);
        }
    }

    /* ═══════════════════════════════════════════════════════════════════
       DATA TERDAFTAR APLICARES (Section 3, tab Aplicares)
       Dipindah dari ⚡aplicares-actions.blade.php saat refactor unified.
       ═══════════════════════════════════════════════════════════════════ */
    public function muatDaftarKamarTerdaftarAplicares(bool $denganToast = true): void
    {
        $this->loadingAplicares = true;
        $this->aplicaresError   = '';

        try {
            // Tarik SEMUA halaman (maks 100 per panggilan; start = baris ke-, mulai 1) — pemetaan butuh daftar lengkap.
            $semua = [];
            $total = 0;
            for ($start = 1, $putaran = 0; $putaran < 20; $start += 100, $putaran++) {
                $respons  = $this->ketersediaanKamarRS($start, 100)->getOriginalContent();
                $body = $respons['response'] ?? [];
                $list = $body['list'] ?? ($body['data'] ?? []);
                $total = (int) ($body['total'] ?? 0);
                if (!is_array($list) || $list === []) {
                    break;
                }
                foreach ($list as $baris) {
                    // Kunci Aplicares = (kodekelas, koderuang): satu ruang bisa terdaftar di dua kelas (duplikat) — jangan digabung.
                    $kunci = ($baris['kodekelas'] ?? ($baris['kode_kelas'] ?? '')) . '|' . ($baris['koderuang'] ?? ($baris['kode_ruang'] ?? ''));
                    $semua[$kunci !== '|' ? $kunci : count($semua)] = $baris;
                }
                if (count($list) < 100 || count($semua) >= $total) {
                    break;
                }
            }
            $this->aplicaresData = array_values($semua);
            $this->aplicTotal    = max($total, count($this->aplicaresData));

            $this->bedCountLokal = DB::table('rsmst_beds')
                ->selectRaw('room_id, COUNT(*) AS jumlah_bed')
                ->groupBy('room_id')
                ->pluck('jumlah_bed', 'room_id')
                ->toArray();

            $jumlah = count($this->aplicaresData);
            if (!$denganToast) {
                // muat otomatis saat tab dibuka — tabel sudah cukup sebagai umpan balik
            } elseif ($jumlah === 0) {
                $this->dispatch('toast', type: 'info', message: 'Berhasil menarik data, tapi belum ada kamar yang terdaftar di Aplicares BPJS.');
            } else {
                $this->dispatch('toast', type: 'success', message: "Berhasil menarik {$jumlah} data kamar dari Aplicares.");
            }
        } catch (\Throwable $error) {
            $this->aplicaresError = $error->getMessage();
            $this->dispatch('toast', type: 'error', message: 'Gagal menarik data Aplicares: ' . $error->getMessage());
        }

        $this->sudahTarikAplicares = true;
        $this->loadingAplicares    = false;
    }

    #[Authorize('master.kamar.ubah')]
    public function hapusKamarDariAplicares(string $kodekelas, string $koderuang): void
    {
        try {
            $respons  = $this->hapusRuangan($kodekelas, $koderuang)->getOriginalContent();
            $code = $respons['metadata']['code'] ?? 500;
            $pesan  = $respons['metadata']['message'] ?? '-';

            if ($code == 1) {
                $this->dispatch('toast', type: 'success', message: "Ruangan {$koderuang} berhasil dihapus dari Aplicares.");
                $this->muatDaftarKamarTerdaftarAplicares();
            } else {
                $this->dispatch('toast', type: 'error', message: "Gagal hapus: {$pesan}");
            }
        } catch (\Throwable $error) {
            $this->dispatch('toast', type: 'error', message: 'Error: ' . $error->getMessage());
        }
    }

    /** Hapus SEMUA ruangan dari Aplicares BPJS — loop toleran, tidak stop saat ada yang gagal */
    #[Authorize('master.kamar.ubah')]
    public function hapusSemuaDariAplicares(): void
    {
        if (empty($this->aplicaresData)) {
            $this->dispatch('toast', type: 'warning', message: 'Tidak ada data untuk dihapus.');
            return;
        }

        $ok = 0; $fail = 0; $gagalList = [];
        foreach ($this->aplicaresData as $ruangAplicares) {
            $koderuang = (string) ($ruangAplicares['koderuang'] ?? ($ruangAplicares['kode_ruang'] ?? ''));
            $kodekelas = (string) ($ruangAplicares['kodekelas'] ?? ($ruangAplicares['kode_kelas'] ?? ''));
            if ($koderuang === '' || $kodekelas === '') { $fail++; continue; }

            try {
                $respons  = $this->hapusRuangan($kodekelas, $koderuang)->getOriginalContent();
                $code = $respons['metadata']['code'] ?? 500;
                if ($code == 1) { $ok++; } else { $fail++; $gagalList[] = $koderuang; }
            } catch (\Throwable $error) {
                $fail++; $gagalList[] = $koderuang;
            }
        }

        $total = $ok + $fail;
        $pesan   = "Hapus massal Aplicares selesai: {$ok} berhasil, {$fail} gagal (dari {$total} ruangan).";
        if ($gagalList) {
            $pesan .= ' Gagal: ' . implode(', ', array_slice($gagalList, 0, 5)) . (count($gagalList) > 5 ? '…' : '');
        }
        $this->dispatch('toast', type: $fail === 0 ? 'success' : ($ok === 0 ? 'error' : 'warning'), message: $pesan);
        $this->muatDaftarKamarTerdaftarAplicares();
    }

    /** Samakan kapasitas online Aplicares dengan bed count lokal (rsmst_beds = source of truth) */
    #[Authorize('master.kamar.ubah')]
    public function samakanKapasitasAplicares(string $kodekelas, string $koderuang): void
    {
        $bedLokal = (int) ($this->bedCountLokal[$koderuang] ?? 0);

        $online = collect($this->aplicaresData)->first(fn($ruangAplicares) =>
            (string) ($ruangAplicares['koderuang'] ?? ($ruangAplicares['kode_ruang'] ?? '')) === $koderuang
        );
        if (!$online) {
            $this->dispatch('toast', type: 'error', message: 'Data online tidak ditemukan, tarik ulang dulu.');
            return;
        }

        $terpakai = (int) DB::table('rstxn_rihdrs')
            ->where('room_id', $koderuang)
            ->where('ri_status', 'I')
            ->count();
        $tersedia = max(0, $bedLokal - $terpakai);

        $payload = [
            'kodekelas'          => $kodekelas,
            'koderuang'          => $koderuang,
            'namaruang'          => $online['namaruang'] ?? ($online['nama_ruang'] ?? ''),
            'kapasitas'          => $bedLokal,
            'tersedia'           => $tersedia,
            'tersediapria'       => 0,
            'tersediawanita'     => 0,
            'tersediapriawanita' => $tersedia,
        ];

        try {
            $respons  = $this->updateKetersediaanTempatTidur($payload)->getOriginalContent();
            $code = $respons['metadata']['code'] ?? 500;
            $pesan  = $respons['metadata']['message'] ?? '-';

            if ($code == 1) {
                $this->dispatch('toast', type: 'success', message: "Kapasitas {$koderuang} disamakan: {$bedLokal} bed ({$tersedia} tersedia).");
                $this->muatDaftarKamarTerdaftarAplicares();
            } else {
                $this->dispatch('toast', type: 'error', message: "Gagal samakan: {$pesan}");
            }
        } catch (\Throwable $error) {
            $this->dispatch('toast', type: 'error', message: 'Error: ' . $error->getMessage());
        }
    }

};
?>

<div class="flex flex-col flex-1 overflow-hidden" wire:init="muatAwal">

    {{-- Data ruangan terdaftar di Aplicares BPJS (dimuat otomatis saat tab dibuka) --}}
    <div class="flex-1 overflow-hidden flex flex-col">
        {{-- Toolbar: Ambil Data + Hapus Semua --}}
        <div class="flex items-center justify-between px-5 py-3 border-b border-hairline-soft dark:border-gray-800 shrink-0">
            <div>
                <div class="text-sm font-semibold text-body dark:text-gray-200">Ruangan Terdaftar di Aplicares BPJS</div>
                <div class="text-xs text-muted dark:text-gray-400">Data apa adanya dari API Aplicares. Kapasitas kuning = beda dengan jumlah bed di master kamar.</div>
            </div>
            <div class="flex items-center gap-2">
                @if (!empty($aplicaresData) && auth()->user()->can('master.kamar.ubah'))
                    <x-confirm-button variant="danger"
                        action="hapusSemuaDariAplicares()"
                        title="Hapus Semua dari Aplicares"
                        :message="'Yakin hapus SEMUA ' . count($aplicaresData) . ' ruangan dari Aplicares BPJS? Aksi ini TIDAK BISA DIBATALKAN — semua data ketersediaan kamar di sisi BPJS akan dihapus dan perlu didaftarkan ulang.'"
                        confirmText="Ya, hapus semua" cancelText="Batal"
                        class="text-xs">
                        <x-ikon nama="hapus" ukuran="w-3 h-3" class="mr-1" />
                        Hapus Semua ({{ count($aplicaresData) }})
                    </x-confirm-button>
                @endif
                <x-secondary-button wire:click="muatDaftarKamarTerdaftarAplicares" wire:loading.attr="disabled" wire:target="muatAwal,muatDaftarKamarTerdaftarAplicares,hapusSemuaDariAplicares">
                    <x-loading size="xs" wire:loading wire:target="muatAwal,muatDaftarKamarTerdaftarAplicares,hapusSemuaDariAplicares" class="mr-1" />
                    <x-ikon nama="muat-ulang" ukuran="w-3 h-3" class="mr-1" wire:loading.remove wire:target="muatAwal,muatDaftarKamarTerdaftarAplicares,hapusSemuaDariAplicares" />
                    <span wire:loading.remove wire:target="muatAwal,muatDaftarKamarTerdaftarAplicares,hapusSemuaDariAplicares">
                        {{ empty($aplicaresData) ? 'Ambil Data Aplicares' : 'Perbarui Data' }}
                    </span>
                    <span wire:loading wire:target="muatAwal,muatDaftarKamarTerdaftarAplicares">Mengambil data…</span>
                    <span wire:loading wire:target="hapusSemuaDariAplicares">Menghapus semua…</span>
                </x-secondary-button>
            </div>
        </div>

        @if ($aplicaresError)
            <div class="px-5 py-4 bg-red-50 dark:bg-red-900/20 shrink-0 border-l-4 border-red-500">
                <div class="flex items-start gap-3">
                    <svg class="w-5 h-5 text-red-500 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                    <div class="flex-1 min-w-0">
                        <div class="text-sm font-semibold text-red-700 dark:text-red-300">Gagal menarik data dari Aplicares</div>
                        <div class="mt-1 text-xs text-red-600 dark:text-red-400 break-words">{{ $aplicaresError }}</div>
                        <div class="mt-2 text-xs text-red-500/80 dark:text-red-400/80">Cek koneksi ke API BPJS, kredensial, atau coba klik <strong>Ambil Data Aplicares</strong> lagi.</div>
                    </div>
                </div>
            </div>
        @else
            {{-- Loading --}}
            <div wire:loading wire:target="muatAwal,muatDaftarKamarTerdaftarAplicares" class="flex-1 flex flex-col items-center justify-center text-sm text-muted-soft">
                <x-loading size="md" class="block mb-2" />
                Memuat data dari Aplicares…
            </div>

            {{-- Rekap per kelas + Mismatch badge --}}
            @if (!empty($aplicaresData))
                @php
                    $aplRekap = collect($aplicaresData)
                        ->groupBy(fn($ruangAplicares) => $ruangAplicares['kodekelas'] ?? ($ruangAplicares['kode_kelas'] ?? '-'))
                        ->map(fn($ruangPerKelas) => [
                            'jumlah_ruang'    => $ruangPerKelas->count(),
                            'total_kapasitas' => $ruangPerKelas->sum('kapasitas'),
                            'total_tersedia'  => $ruangPerKelas->sum('tersedia'),
                        ]);
                    $aplTotalRuang     = collect($aplicaresData)->count();
                    $aplTotalKapasitas = collect($aplicaresData)->sum('kapasitas');
                    $aplTotalTersedia  = collect($aplicaresData)->sum('tersedia');
                    $aplMismatchCount  = collect($aplicaresData)->filter(function ($ruangAplicares) {
                        $kodeRuang = (string) ($ruangAplicares['koderuang'] ?? ($ruangAplicares['kode_ruang'] ?? ''));
                        $online = (int) ($ruangAplicares['kapasitas'] ?? 0);
                        $lokal  = (int) ($this->bedCountLokal[$kodeRuang] ?? 0);
                        return $kodeRuang !== '' && $online !== $lokal;
                    })->count();
                @endphp
                <div wire:loading.remove wire:target="muatAwal,muatDaftarKamarTerdaftarAplicares"
                    class="px-5 py-2.5 border-b border-blue-100 dark:border-blue-900/40 bg-blue-50/60 dark:bg-blue-900/10 shrink-0 flex flex-wrap gap-3 items-center">
                    <span class="text-[11px] font-semibold text-blue-600 dark:text-blue-400 self-center mr-1">Rekap per Kelas:</span>
                    @foreach ($aplRekap as $kode => $ruangAplicares)
                        <div class="flex items-center gap-1.5 bg-canvas dark:bg-gray-800 border border-blue-200 dark:border-blue-800 rounded-lg px-2.5 py-1 text-[11px]">
                            <span class="font-mono font-bold text-blue-700 dark:text-blue-300">{{ $kode }}</span>
                            <span class="text-gray-300 dark:text-gray-600">·</span>
                            <span class="text-muted dark:text-gray-400">{{ $ruangAplicares['jumlah_ruang'] }} ruang</span>
                            <span class="text-gray-300 dark:text-gray-600">·</span>
                            <span class="text-body dark:text-gray-200">Kap: <span class="font-semibold">{{ $ruangAplicares['total_kapasitas'] }}</span></span>
                            <span class="text-gray-300 dark:text-gray-600">·</span>
                            <span class="text-emerald-600 dark:text-emerald-400">Tersedia: <span class="font-semibold">{{ $ruangAplicares['total_tersedia'] }}</span></span>
                        </div>
                    @endforeach
                    <div class="ml-auto flex items-center gap-2">
                        @if ($aplMismatchCount > 0)
                            <div class="flex items-center gap-1.5 bg-amber-500 dark:bg-amber-600 rounded-lg px-2.5 py-1 text-[11px] text-white font-semibold" title="Kamar yang kapasitas online-nya beda dengan jumlah bed lokal">
                                <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>
                                <span>{{ $aplMismatchCount }} Selisih Kapasitas</span>
                            </div>
                        @endif
                        <div class="flex items-center gap-1.5 bg-blue-600 dark:bg-blue-700 rounded-lg px-2.5 py-1 text-[11px] text-white font-semibold">
                            <span>Total:</span>
                            <span>{{ $aplTotalRuang }} ruang</span>
                            <span class="opacity-60">·</span>
                            <span>Kap: {{ $aplTotalKapasitas }}</span>
                            <span class="opacity-60">·</span>
                            <span>Tersedia: {{ $aplTotalTersedia }}</span>
                        </div>
                    </div>
                </div>
            @endif

            {{-- Tabel --}}
            @php
                $aplicaresDataSorted = collect($aplicaresData)
                    ->sortBy(fn($ruangAplicares) => $ruangAplicares['namaruang'] ?? ($ruangAplicares['nama_ruang'] ?? ''))
                    ->values()
                    ->all();
            @endphp
            <div wire:loading.remove wire:target="muatAwal,muatDaftarKamarTerdaftarAplicares" class="flex-1 overflow-auto">
                <table class="min-w-full text-sm">
                    <thead class="sticky top-0 z-10 bg-surface-card dark:bg-gray-800 text-xs uppercase text-muted dark:text-gray-400">
                        <tr>
                            <th class="px-5 py-3 text-left font-semibold">Kode Ruang</th>
                            <th class="px-5 py-3 text-left font-semibold">Nama Ruang</th>
                            <th class="px-5 py-3 text-center font-semibold">Kelas</th>
                            <th class="px-5 py-3 text-center font-semibold">Kapasitas</th>
                            <th class="px-5 py-3 text-center font-semibold">Tersedia</th>
                            <th class="px-5 py-3 text-center font-semibold">Pria</th>
                            <th class="px-5 py-3 text-center font-semibold">Wanita</th>
                            <th class="px-5 py-3 text-center font-semibold">Campuran</th>
                            <th class="px-5 py-3 text-center font-semibold">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-700 text-muted dark:text-gray-400">
                        @forelse ($aplicaresDataSorted as $aplic)
                            @php
                                $koderuang       = $aplic['koderuang'] ?? ($aplic['kode_ruang'] ?? '');
                                $kodekelas       = $aplic['kodekelas'] ?? ($aplic['kode_kelas'] ?? '');
                                $kapasitasOnline = (int) ($aplic['kapasitas'] ?? 0);
                                $kapasitasLokal  = (int) ($this->bedCountLokal[$koderuang] ?? 0);
                                $isMismatch      = $koderuang !== '' && $kapasitasOnline !== $kapasitasLokal;
                            @endphp
                            <tr wire:key="aplicares-{{ $koderuang ?: $loop->index }}" class="hover:bg-surface-soft dark:hover:bg-gray-800/50 transition {{ $isMismatch ? 'bg-amber-50/40 dark:bg-amber-900/10' : '' }}">
                                <td class="px-5 py-3 font-mono font-semibold">{{ $koderuang ?: '-' }}</td>
                                <td class="px-5 py-3">{{ $aplic['namaruang'] ?? ($aplic['nama_ruang'] ?? '-') }}</td>
                                <td class="px-5 py-3 text-center">
                                    @php $labelKelas = $this->labelKelasAplicares($kodekelas); @endphp
                                    <span class="px-2 py-0.5 rounded-full text-xs font-mono bg-blue-50 text-blue-600 dark:bg-blue-900/30 dark:text-blue-400 whitespace-nowrap">
                                        {{ $kodekelas ?: '-' }}{{ $labelKelas !== '' ? ' — ' . $labelKelas : '' }}
                                    </span>
                                </td>
                                <td class="px-5 py-3 text-center font-mono font-semibold">
                                    @if ($isMismatch)
                                        <div class="inline-flex items-center gap-1.5" title="Online: {{ $kapasitasOnline }} · Lokal (rsmst_beds): {{ $kapasitasLokal }}">
                                            <span class="text-amber-600 dark:text-amber-400">{{ $kapasitasOnline }}</span>
                                            <span class="text-muted-soft">/</span>
                                            <span class="text-body dark:text-gray-200">{{ $kapasitasLokal }}</span>
                                            <svg class="w-3.5 h-3.5 text-amber-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>
                                        </div>
                                    @else
                                        {{ $kapasitasOnline }}
                                    @endif
                                </td>
                                <td class="px-5 py-3 text-center font-mono font-semibold text-emerald-600 dark:text-emerald-400">{{ $aplic['tersedia'] ?? '-' }}</td>
                                <td class="px-5 py-3 text-center font-mono text-muted dark:text-gray-400">{{ $aplic['tersediapria'] ?? '-' }}</td>
                                <td class="px-5 py-3 text-center font-mono text-muted dark:text-gray-400">{{ $aplic['tersediawanita'] ?? '-' }}</td>
                                <td class="px-5 py-3 text-center font-mono text-muted dark:text-gray-400">{{ $aplic['tersediapriawanita'] ?? '-' }}</td>
                                <td class="px-5 py-3 text-center">
                                    <div class="flex items-center justify-center gap-1.5">
                                        @can('master.kamar.ubah')
                                        @if ($isMismatch)
                                            <x-confirm-button variant="secondary"
                                                :action="'samakanKapasitasAplicares(\'' . $kodekelas . '\', \'' . $koderuang . '\')'"
                                                title="Samakan Kapasitas"
                                                :message="'Samakan kapasitas ruangan ' . $koderuang . ' di Aplicares dari ' . $kapasitasOnline . ' menjadi ' . $kapasitasLokal . ' (sesuai rsmst_beds)?'"
                                                confirmText="Ya, samakan" cancelText="Batal">
                                                <x-ikon nama="muat-ulang" ukuran="w-3 h-3" />
                                                Samakan
                                            </x-confirm-button>
                                        @endif
                                        <x-confirm-button variant="danger-soft"
                                            :action="'hapusKamarDariAplicares(\'' . $kodekelas . '\', \'' . $koderuang . '\')'"
                                            title="Hapus Aplicares"
                                            :message="'Hapus ruangan ' . $koderuang . ' (' . $kodekelas . ') dari Aplicares BPJS?'"
                                            confirmText="Ya, hapus" cancelText="Batal"
                                            class="text-xs">
                                            <x-ikon nama="hapus" ukuran="w-3 h-3" />
                                            Hapus
                                        </x-confirm-button>
                                        @endcan
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="px-5 py-16">
                                    @if ($sudahTarikAplicares)
                                        <div class="flex flex-col items-center gap-2 text-center">
                                            <svg class="w-8 h-8 text-amber-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                                            </svg>
                                            <div class="text-sm font-semibold text-amber-700 dark:text-amber-400">Data tidak tersedia</div>
                                            <p class="text-xs text-muted dark:text-gray-400 max-w-md">
                                                Berhasil terhubung ke Aplicares BPJS, tapi belum ada kamar yang terdaftar di sisi BPJS.
                                            </p>
                                        </div>
                                    @else
                                        <div class="flex flex-col items-center gap-2 text-center text-muted-soft dark:text-gray-500 italic text-sm">
                                            Memuat data dari Aplicares…
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if (!empty($aplicaresData))
                <div wire:loading.remove wire:target="muatAwal,muatDaftarKamarTerdaftarAplicares"
                    class="px-5 py-2 border-t border-hairline-soft dark:border-gray-800 text-xs text-muted-soft dark:text-gray-500 shrink-0">
                    {{ count($aplicaresData) }} data ruangan
                </div>
            @endif
        @endif
    </div>
</div>
