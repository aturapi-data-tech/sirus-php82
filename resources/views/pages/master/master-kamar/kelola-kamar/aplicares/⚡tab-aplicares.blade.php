<?php
// TAB APLICARES BPJS — tampilkan apa adanya data ruangan yang terdaftar di Aplicares (dimuat otomatis saat tab dibuka),
// plus aksi per baris (Samakan kapasitas, Hapus) & Hapus Semua. Sinkronkan dari Master Kamar DICABUT dari tab ini
// (2026-12-07, UX ditata ulang); App\Support\Kamar\RencanaSinkronKamar::aplicares() belum dipakai lagi.
// Salah satu tab halaman Master Kamar (bar tab di ../../⚡master-kamar.blade.php);
// satu tab = satu komponen = satu file, state & aksinya sendiri.
// Dipasang pembungkus ../../⚡master-kamar.blade.php hanya saat tabnya aktif (bingkai tinggi tetap dari sana).

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Computed;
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

    /* --- Filter toolbar (berlaku di layar saja; data API tetap utuh di $aplicaresData) --- */
    public string $searchKeyword = '';
    public string $filterKelas = '';
    public bool $hanyaSelisih = false;

    public function resetFilters(): void
    {
        $this->reset(['searchKeyword', 'filterKelas', 'hanyaSelisih']);
    }

    /** Pilih / lepas filter kelas dari chip rekap. */
    public function pilihKelas(string $kodeKelas): void
    {
        $this->filterKelas = $this->filterKelas === $kodeKelas ? '' : $kodeKelas;
    }

    /** Baris Aplicares dirapikan: kunci seragam + kapasitas lokal + penanda selisih. */
    #[Computed]
    public function ruangAplicares(): array
    {
        return collect($this->aplicaresData)->map(function ($ruangAplicares) {
            $kodeRuang = (string) ($ruangAplicares['koderuang'] ?? ($ruangAplicares['kode_ruang'] ?? ''));
            $kapasitasOnline = (int) ($ruangAplicares['kapasitas'] ?? 0);
            $kapasitasLokal = (int) ($this->bedCountLokal[$kodeRuang] ?? 0);

            return [
                'kodeRuang' => $kodeRuang,
                'kodeKelas' => (string) ($ruangAplicares['kodekelas'] ?? ($ruangAplicares['kode_kelas'] ?? '')),
                'namaRuang' => (string) ($ruangAplicares['namaruang'] ?? ($ruangAplicares['nama_ruang'] ?? '')),
                'kapasitas' => $kapasitasOnline,
                'kapasitasLokal' => $kapasitasLokal,
                'selisih' => $kodeRuang !== '' && $kapasitasOnline !== $kapasitasLokal,
                'tersedia' => $ruangAplicares['tersedia'] ?? null,
                'tersediaPria' => $ruangAplicares['tersediapria'] ?? null,
                'tersediaWanita' => $ruangAplicares['tersediawanita'] ?? null,
                'tersediaCampuran' => $ruangAplicares['tersediapriawanita'] ?? null,
            ];
        })->sortBy('namaRuang')->values()->all();
    }

    /** Baris yang tampil sesudah filter toolbar. */
    #[Computed]
    public function rows(): array
    {
        $keyword = mb_strtoupper(trim($this->searchKeyword));

        return collect($this->ruangAplicares)
            ->when($keyword !== '', fn ($rows) => $rows->filter(fn ($row) => str_contains(mb_strtoupper($row['namaRuang']), $keyword) || str_contains(mb_strtoupper($row['kodeRuang']), $keyword)))
            ->when($this->filterKelas !== '', fn ($rows) => $rows->where('kodeKelas', $this->filterKelas))
            ->when($this->hanyaSelisih, fn ($rows) => $rows->where('selisih', true))
            ->values()
            ->all();
    }

    /** Rekap seluruh data API (tidak ikut filter): total + per kelas + jumlah selisih. */
    #[Computed]
    public function rekap(): array
    {
        $semua = collect($this->ruangAplicares);

        return [
            'ruang' => $semua->count(),
            'kapasitas' => (int) $semua->sum('kapasitas'),
            'tersedia' => (int) $semua->sum(fn ($row) => (int) ($row['tersedia'] ?? 0)),
            'selisih' => $semua->where('selisih', true)->count(),
            'perKelas' => $semua->groupBy('kodeKelas')->map(fn ($rows) => [
                'ruang' => $rows->count(),
                'kapasitas' => (int) $rows->sum('kapasitas'),
                'tersedia' => (int) $rows->sum(fn ($row) => (int) ($row['tersedia'] ?? 0)),
            ])->sortKeys()->all(),
        ];
    }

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
            unset($this->ruangAplicares, $this->rows, $this->rekap);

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



<div class="flex flex-col flex-1 min-h-0" wire:init="muatAwal">
    @php
        $rekap = $this->rekap;
        $rows = $this->rows;
        $bolehUbah = auth()->user()->can('master.kamar.ubah');
        $targetMuat = 'muatAwal,muatDaftarKamarTerdaftarAplicares,hapusSemuaDariAplicares';
    @endphp

    {{-- ══ TOOLBAR (pola standar list: cari · filter · aksi · refresh/reset) ══ --}}
    <div class="px-4 py-3 border-b bg-surface-soft border-hairline dark:bg-gray-900 dark:border-gray-700 shrink-0">
        <div class="flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
            <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                <div class="w-full sm:w-72">
                    <x-text-input type="text" wire:model.live.debounce.300ms="searchKeyword" placeholder="Cari kode / nama ruang..." class="block w-full" />
                </div>
                <div class="w-full sm:w-56">
                    <x-select-input wire:model.live="filterKelas">
                        <option value="">Semua kelas</option>
                        @foreach (array_keys($rekap['perKelas']) as $kodeKelas)
                            @php $labelKelas = $this->labelKelasAplicares($kodeKelas); @endphp
                            <option value="{{ $kodeKelas }}">{{ $kodeKelas !== '' ? $kodeKelas : '-' }}{{ $labelKelas !== '' ? ' — ' . $labelKelas : '' }}</option>
                        @endforeach
                    </x-select-input>
                </div>
                <label class="inline-flex items-center gap-2 text-sm cursor-pointer text-body dark:text-gray-300 whitespace-nowrap">
                    <input type="checkbox" wire:model.live="hanyaSelisih" class="rounded border-hairline text-brand focus:ring-brand dark:border-gray-600 dark:bg-gray-800" />
                    Hanya selisih kapasitas
                </label>
            </div>
            <div class="flex items-center justify-end gap-2">
                @if (!empty($aplicaresData) && $bolehUbah)
                    <x-confirm-button variant="danger" action="hapusSemuaDariAplicares()" title="Hapus Semua dari Aplicares"
                        :message="'Yakin hapus SEMUA ' . count($aplicaresData) . ' ruangan dari Aplicares BPJS? Aksi ini TIDAK BISA DIBATALKAN — semua data ketersediaan kamar di sisi BPJS akan dihapus dan perlu didaftarkan ulang.'"
                        confirmText="Ya, hapus semua" cancelText="Batal">
                        <x-ikon nama="hapus" />
                        Hapus Semua
                    </x-confirm-button>
                @endif
                <x-secondary-button type="button" wire:click="muatDaftarKamarTerdaftarAplicares" wire:loading.attr="disabled" wire:target="{{ $targetMuat }}"
                    title="Tarik ulang data dari API Aplicares BPJS">
                    <x-loading size="xs" wire:loading wire:target="{{ $targetMuat }}" />
                    <x-ikon nama="muat-ulang" wire:loading.remove wire:target="{{ $targetMuat }}" />
                    Tarik Ulang dari BPJS
                </x-secondary-button>
                <x-toolbar-refresh-reset :label="null" />
            </div>
        </div>
    </div>

    {{-- ══ REKAP (pola strip rekap daftar kamar; chip kelas & selisih bisa diklik = filter) ══ --}}
    @if ($rekap['ruang'] > 0)
        <div class="flex flex-wrap items-center gap-4 px-5 py-2 text-xs border-b border-hairline bg-surface-soft dark:border-gray-800 dark:bg-gray-800/40 shrink-0">
            <div class="flex items-center gap-2">
                <span class="px-1.5 py-0.5 rounded bg-surface-card dark:bg-gray-700/60 font-semibold text-[10px] uppercase tracking-wider text-muted dark:text-gray-300">Aplicares</span>
                <span class="text-muted dark:text-gray-400">Ruang</span>
                <span class="font-bold text-ink dark:text-gray-200">{{ $rekap['ruang'] }}</span>
                <span class="text-hairline dark:text-gray-600">|</span>
                <span class="text-muted dark:text-gray-400">Kapasitas</span>
                <span class="font-bold text-ink dark:text-gray-200">{{ $rekap['kapasitas'] }}</span>
                <span class="text-hairline dark:text-gray-600">|</span>
                <span class="inline-block w-2 h-2 rounded-full bg-success"></span>
                <span class="text-muted dark:text-gray-400">Tersedia</span>
                <span class="font-bold text-success dark:text-emerald-400">{{ $rekap['tersedia'] }}</span>
                @if ($rekap['selisih'] > 0)
                    <span class="text-hairline dark:text-gray-600">|</span>
                    <button type="button" wire:click="$toggle('hanyaSelisih')" title="Tampilkan hanya ruang yang kapasitasnya beda dengan jumlah bed master kamar"
                        class="inline-flex items-center gap-1.5 px-1.5 py-0.5 rounded {{ $hanyaSelisih ? 'bg-amber-500 text-white' : 'text-amber-700 hover:bg-amber-50 dark:text-amber-400 dark:hover:bg-amber-900/20' }}">
                        <span class="inline-block w-2 h-2 rounded-full bg-amber-500 {{ $hanyaSelisih ? 'bg-white' : '' }}"></span>
                        Selisih kapasitas <span class="font-bold">{{ $rekap['selisih'] }}</span>
                    </button>
                @endif
            </div>
            <span class="hidden w-px h-4 sm:inline-block bg-hairline dark:bg-gray-600"></span>
            <div class="flex flex-wrap items-center gap-1.5">
                <span class="px-1.5 py-0.5 rounded bg-surface-card dark:bg-gray-700/60 font-semibold text-[10px] uppercase tracking-wider text-muted dark:text-gray-300">Per Kelas</span>
                @foreach ($rekap['perKelas'] as $kodeKelas => $rekapKelas)
                    @php $kelasAktif = $filterKelas !== '' && $filterKelas === (string) $kodeKelas; @endphp
                    <button type="button" wire:click="pilihKelas('{{ $kodeKelas }}')" wire:key="chip-kelas-{{ $kodeKelas }}"
                        title="{{ $this->labelKelasAplicares((string) $kodeKelas) ?: $kodeKelas }} — {{ $rekapKelas['ruang'] }} ruang, kapasitas {{ $rekapKelas['kapasitas'] }}, tersedia {{ $rekapKelas['tersedia'] }}"
                        class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full border transition {{ $kelasAktif ? 'bg-blue-600 border-blue-600 text-white' : 'border-blue-200 bg-canvas text-blue-700 hover:bg-blue-50 dark:border-blue-800 dark:bg-gray-800 dark:text-blue-300 dark:hover:bg-blue-900/20' }}">
                        <span class="font-mono font-bold">{{ $kodeKelas !== '' ? $kodeKelas : '-' }}</span>
                        <span class="{{ $kelasAktif ? 'text-white/80' : 'text-muted dark:text-gray-400' }}">{{ $rekapKelas['ruang'] }} · {{ $rekapKelas['tersedia'] }}/{{ $rekapKelas['kapasitas'] }}</span>
                    </button>
                @endforeach
            </div>
        </div>
    @endif

    {{-- ══ GALAT API ══ --}}
    @if ($aplicaresError)
        <div class="px-5 py-4 border-l-4 border-red-500 bg-red-50 dark:bg-red-900/20 shrink-0">
            <div class="text-sm font-semibold text-red-700 dark:text-red-300">Gagal menarik data dari Aplicares</div>
            <div class="mt-1 text-xs text-red-700 break-words dark:text-red-400">{{ $aplicaresError }}</div>
            <div class="mt-2 text-xs text-red-700 dark:text-red-400">Cek koneksi ke API BPJS / kredensial, lalu klik <strong>Tarik Ulang dari BPJS</strong>.</div>
        </div>
    @endif

    {{-- ══ TABEL ══ --}}
    <div class="flex-1 min-h-0 overflow-auto">
        <div wire:loading.flex wire:target="{{ $targetMuat }}" class="flex-col items-center justify-center h-full gap-2 py-16 text-sm text-muted-soft">
            <x-loading size="md" />
            Memuat data dari Aplicares…
        </div>
        <table class="ds-table" wire:loading.remove wire:target="{{ $targetMuat }}">
            <thead class="sticky top-0 z-10">
                <tr class="text-left">
                    <th>Ruang</th>
                    <th>Kelas</th>
                    <th class="ds-c">Kapasitas</th>
                    <th class="ds-c">Tersedia</th>
                    <th class="ds-c">Pria</th>
                    <th class="ds-c">Wanita</th>
                    <th class="ds-c">Campuran</th>
                    @if ($bolehUbah)
                        <th class="ds-c">Aksi</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $row)
                    @php $labelKelas = $this->labelKelasAplicares($row['kodeKelas']); @endphp
                    <tr wire:key="aplicares-{{ $row['kodeKelas'] }}-{{ $row['kodeRuang'] ?: $loop->index }}" class="{{ $row['selisih'] ? 'bg-amber-50/60 dark:bg-amber-900/10' : '' }}">
                        <td>
                            <div class="font-semibold text-ink dark:text-white">{{ $row['namaRuang'] !== '' ? $row['namaRuang'] : '-' }}</div>
                            <div class="mt-0.5 text-xs font-mono text-muted dark:text-gray-400">{{ $row['kodeRuang'] !== '' ? $row['kodeRuang'] : '-' }}</div>
                        </td>
                        <td>
                            <span class="px-2 py-0.5 rounded-full text-xs font-mono bg-blue-50 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300 whitespace-nowrap">
                                {{ $row['kodeKelas'] !== '' ? $row['kodeKelas'] : '-' }}{{ $labelKelas !== '' ? ' — ' . $labelKelas : '' }}
                            </span>
                        </td>
                        <td class="ds-c font-mono font-semibold">
                            @if ($row['selisih'])
                                <span class="inline-flex items-center gap-1" title="Aplicares: {{ $row['kapasitas'] }} · Bed di master kamar: {{ $row['kapasitasLokal'] }}">
                                    <span class="text-amber-700 dark:text-amber-400">{{ $row['kapasitas'] }}</span>
                                    <span class="text-muted-soft">/</span>
                                    <span class="text-body dark:text-gray-200">{{ $row['kapasitasLokal'] }}</span>
                                    <svg class="w-3.5 h-3.5 text-amber-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>
                                </span>
                            @else
                                {{ $row['kapasitas'] }}
                            @endif
                        </td>
                        <td class="ds-c font-mono font-semibold text-success dark:text-emerald-400">{{ $row['tersedia'] ?? '-' }}</td>
                        <td class="ds-c font-mono">{{ $row['tersediaPria'] ?? '-' }}</td>
                        <td class="ds-c font-mono">{{ $row['tersediaWanita'] ?? '-' }}</td>
                        <td class="ds-c font-mono">{{ $row['tersediaCampuran'] ?? '-' }}</td>
                        @if ($bolehUbah)
                            <td class="ds-c">
                                <div class="flex items-center justify-center gap-1.5">
                                    @if ($row['selisih'])
                                        <x-confirm-button variant="secondary"
                                            :action="'samakanKapasitasAplicares(\'' . $row['kodeKelas'] . '\', \'' . $row['kodeRuang'] . '\')'"
                                            title="Samakan Kapasitas"
                                            :message="'Samakan kapasitas ruangan ' . $row['kodeRuang'] . ' di Aplicares dari ' . $row['kapasitas'] . ' menjadi ' . $row['kapasitasLokal'] . ' (jumlah bed master kamar)?'"
                                            confirmText="Ya, samakan" cancelText="Batal">
                                            <x-ikon nama="muat-ulang" />
                                            Samakan
                                        </x-confirm-button>
                                    @endif
                                    <x-confirm-button variant="danger-soft"
                                        :action="'hapusKamarDariAplicares(\'' . $row['kodeKelas'] . '\', \'' . $row['kodeRuang'] . '\')'"
                                        title="Hapus dari Aplicares"
                                        :message="'Hapus ruangan ' . $row['kodeRuang'] . ' (' . $row['kodeKelas'] . ') dari Aplicares BPJS?'"
                                        confirmText="Ya, hapus" cancelText="Batal">
                                        <x-ikon nama="hapus" />
                                        Hapus
                                    </x-confirm-button>
                                </div>
                            </td>
                        @endif
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $bolehUbah ? 8 : 7 }}" class="px-6 py-16 text-center text-muted dark:text-gray-400">
                            @if (!$sudahTarikAplicares)
                                Memuat data dari Aplicares…
                            @elseif ($aplicaresError !== '')
                                Data belum bisa ditampilkan.
                            @elseif (empty($aplicaresData))
                                Belum ada ruangan yang terdaftar di Aplicares BPJS.
                            @else
                                Tidak ada ruang yang cocok dengan filter.
                            @endif
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{-- ══ KAKI ══ --}}
    @if (!empty($aplicaresData))
        <div class="px-4 py-2 text-xs border-t bg-canvas border-hairline text-muted dark:bg-gray-900 dark:border-gray-700 dark:text-gray-400 shrink-0">
            Menampilkan {{ count($rows) }} dari {{ count($aplicaresData) }} ruang terdaftar di Aplicares BPJS
        </div>
    @endif
</div>
