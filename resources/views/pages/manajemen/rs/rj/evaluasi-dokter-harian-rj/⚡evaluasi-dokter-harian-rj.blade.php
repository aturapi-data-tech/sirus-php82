<?php

use Livewire\Component;
use Livewire\Attributes\Computed;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Support\OracleLob;

/**
 * Evaluasi harian pelayanan dokter RJ: lama pasien di poli (task 4 masuk → task 5 keluar),
 * jumlah pasien per dokter, dan perbandingannya dengan kuota jadwal (scmst_scpolis).
 *
 * Yang dihitung pasien: kunjungan tidak batal dan bukan klaim KR (ambil obat kronis/iter,
 * tidak bertemu dokter) — sama dengan hitungan kuota di pendaftaran RJ.
 */
new class extends Component {
    /** Di bawah ini task 4 & 5 dianggap diklik berurutan, bukan lama pelayanan. */
    private const DETIK_MINIMAL = 60;

    /** Batas outlier, sama dengan Laporan Task ID (4 jam). */
    private const DETIK_MAKSIMAL = 14400;

    /** Selisih dengan jam jadwal sampai sekian detik masih dianggap sesuai jadwal (15 menit). */
    private const DETIK_TOLERANSI_JADWAL = 900;

    public string $searchKeyword = ''; // nama dokter / poli
    public string $filterTanggal = ''; // dd/mm/yyyy
    public string $filterPoli = '';
    public string $filterKlaim = ''; // '' | BPJS | UMUM

    public function mount(): void
    {
        $this->filterTanggal = Carbon::now()->format('d/m/Y');
    }

    public function resetFilters(): void
    {
        $this->reset(['searchKeyword', 'filterPoli', 'filterKlaim']);
        $this->filterTanggal = Carbon::now()->format('d/m/Y');
    }

    /** null = isian belum berupa tanggal yang sah (mis. sedang diketik). */
    private function tanggal(): ?Carbon
    {
        $isian = trim($this->filterTanggal);

        return Carbon::hasFormat($isian, 'd/m/Y') ? Carbon::createFromFormat('d/m/Y', $isian)->startOfDay() : null;
    }

    #[Computed]
    public function poliList(): Collection
    {
        return DB::table('rsmst_polis')->select('poli_id', 'poli_desc')->orderBy('poli_desc')->get();
    }

    #[Computed]
    public function labelTanggal(): ?string
    {
        return $this->tanggal()?->locale('id')->translatedFormat('l, d F Y');
    }

    /** Satu baris per dokter per poli: gabungan jadwal hari itu dan kunjungan hari itu. */
    #[Computed]
    public function rows(): Collection
    {
        $tanggal = $this->tanggal();
        if (!$tanggal) {
            return collect();
        }

        $keyword = mb_strtoupper(trim($this->searchKeyword));
        $jadwalList = $this->jadwalPerDokter($tanggal);
        $kunjunganList = $this->kunjunganPerDokter($tanggal);

        return $jadwalList
            ->keys()
            ->merge($kunjunganList->keys())
            ->unique()
            ->map(fn($kunci) => $this->susunBaris($kunci, $jadwalList->get($kunci), $kunjunganList->get($kunci, collect()), $tanggal))
            ->filter(fn($row) => $keyword === '' || str_contains(mb_strtoupper($row['drName'] . ' ' . $row['poliDesc']), $keyword))
            ->sortBy([['poliDesc', 'asc'], ['drName', 'asc']])
            ->values();
    }

    /** Dokter dengan dua sesi di hari yang sama: kuotanya dijumlah, jamnya ditulis semua. */
    private function jadwalPerDokter(Carbon $tanggal): Collection
    {
        return DB::table('scview_scpolis')
            ->where('sc_poli_status_', '1')
            ->where('day_id', (string) $tanggal->dayOfWeekIso)
            ->when($this->filterPoli !== '', fn($query) => $query->where('poli_id', $this->filterPoli))
            ->select(['poli_id', 'poli_desc', 'dr_id', 'dr_name', 'kuota', 'mulai_praktek', 'selesai_praktek'])
            ->orderBy('mulai_praktek')
            ->get()
            ->groupBy(fn($row) => $row->poli_id . '|' . $row->dr_id);
    }

    private function kunjunganPerDokter(Carbon $tanggal): Collection
    {
        $rows = DB::table('rstxn_rjhdrs as h')
            ->join('rsmst_pasiens as p', 'p.reg_no', '=', 'h.reg_no')
            ->leftJoin('rsmst_polis as po', 'po.poli_id', '=', 'h.poli_id')
            ->leftJoin('rsmst_doctors as d', 'd.dr_id', '=', 'h.dr_id')
            ->leftJoin('rsmst_klaimtypes as k', 'k.klaim_id', '=', 'h.klaim_id')
            ->whereRaw("h.rj_date >= to_date(?, 'yyyy-mm-dd') and h.rj_date < to_date(?, 'yyyy-mm-dd') + 1", [$tanggal->format('Y-m-d'), $tanggal->format('Y-m-d')])
            ->where('h.rj_status', '!=', 'F')
            ->whereRaw("nvl(h.klaim_id, '-') != 'KR'")
            ->when($this->filterPoli !== '', fn($query) => $query->where('h.poli_id', $this->filterPoli))
            ->when($this->filterKlaim === 'BPJS', fn($query) => $query->whereRaw("(k.klaim_status = 'BPJS' or h.klaim_id = 'JM')"))
            ->when($this->filterKlaim === 'UMUM', fn($query) => $query->whereRaw("nvl(k.klaim_status, '-') != 'BPJS' and nvl(h.klaim_id, '-') != 'JM'"))
            ->select(['h.rj_no', 'h.reg_no', 'p.reg_name', 'h.no_antrian', 'h.poli_id', 'po.poli_desc', 'h.dr_id', 'd.dr_name', 'k.klaim_desc', 'h.datadaftarpolirj_json'])
            ->orderBy('h.no_antrian')
            ->get();

        return $rows
            ->map(function ($row) {
                $dokumen = json_decode(OracleLob::read($row->datadaftarpolirj_json, 'rstxn_rjhdrs', 'rj_no', $row->rj_no, 'datadaftarpolirj_json') ?: '{}', true) ?: [];
                unset($row->datadaftarpolirj_json);

                $row->masukPoli = $this->bacaWaktu($dokumen['taskIdPelayanan']['taskId4'] ?? null);
                $row->keluarPoli = $this->bacaWaktu($dokumen['taskIdPelayanan']['taskId5'] ?? null);
                $row->lamaDetik = $row->masukPoli && $row->keluarPoli ? $row->keluarPoli->getTimestamp() - $row->masukPoli->getTimestamp() : null;
                $row->dihitung = $row->lamaDetik !== null && $row->lamaDetik >= self::DETIK_MINIMAL && $row->lamaDetik <= self::DETIK_MAKSIMAL;

                return $row;
            })
            ->groupBy(fn($row) => $row->poli_id . '|' . $row->dr_id);
    }

    private function bacaWaktu(?string $waktu): ?Carbon
    {
        $waktu = trim((string) $waktu);

        return Carbon::hasFormat($waktu, 'd/m/Y H:i:s') ? Carbon::createFromFormat('d/m/Y H:i:s', $waktu) : null;
    }

    private function susunBaris(string $kunci, ?Collection $jadwalList, Collection $kunjunganList, Carbon $tanggal): array
    {
        $identitas = $jadwalList?->first() ?? $kunjunganList->first();
        $dihitungList = $kunjunganList->where('dihitung', true);
        $kuota = $jadwalList ? (int) $jadwalList->sum('kuota') : null;
        $jumlahPasien = $kunjunganList->count();
        $jumlahSelesai = $kunjunganList->whereNotNull('lamaDetik')->count();
        $detikTerpakai = $this->detikTerpakai($dihitungList);
        // Kurang dari separuh waktunya bisa dipakai → waktu per pasien tidak mewakili dokter itu.
        $waktuMewakili = $dihitungList->isNotEmpty() && $dihitungList->count() * 2 >= $jumlahSelesai;

        $pasienPertama = $dihitungList->min('masukPoli');
        $pasienTerakhir = $dihitungList->max('keluarPoli');
        // Jadwal hari ini belum lewat → pasien terakhir belum tentu yang terakhir.
        $masihPraktek = $jadwalList && Carbon::now()->lt($this->waktuJadwal($tanggal, $jadwalList->max('selesai_praktek')));

        return [
            'kunci' => $kunci,
            'poliDesc' => $identitas->poli_desc ?? '-',
            'drName' => $identitas->dr_name ?? '-',
            'sesiList' => $jadwalList?->map(fn($row) => [
                'jam' => substr((string) $row->mulai_praktek, 0, 5) . '–' . substr((string) $row->selesai_praktek, 0, 5),
                'kuota' => (int) $row->kuota,
            ])->all() ?? [],
            'kuota' => $kuota,
            'jumlahPasien' => $jumlahPasien,
            'persenKuota' => $kuota ? (int) round(($jumlahPasien / $kuota) * 100) : null,
            'jumlahSelesai' => $jumlahSelesai,
            'jumlahDihitung' => $dihitungList->count(),
            'pasienPertama' => $pasienPertama?->format('H:i'),
            'pasienTerakhir' => $pasienTerakhir?->format('H:i'),
            'selisihMulai' => $this->selisihJadwal($pasienPertama, $jadwalList, 'mulai_praktek', $tanggal),
            'selisihSelesai' => $masihPraktek ? null : $this->selisihJadwal($pasienTerakhir, $jadwalList, 'selesai_praktek', $tanggal),
            'rataDetik' => $dihitungList->avg('lamaDetik'),
            'detikTerpakai' => $waktuMewakili ? $detikTerpakai : null,
            'detikPerPasien' => $waktuMewakili ? $detikTerpakai / $dihitungList->count() : null,
            'kunjunganList' => $kunjunganList->sortBy(fn($row) => $row->masukPoli?->getTimestamp() ?? PHP_INT_MAX)->values(),
        ];
    }

    private function waktuJadwal(Carbon $tanggal, ?string $jam): Carbon
    {
        return $tanggal->copy()->setTimeFromTimeString($jam ?: '00:00:00');
    }

    /**
     * Selisih waktu nyata dengan jadwal dalam detik: negatif = lebih awal, positif = lebih lambat.
     * Dokter dengan dua sesi dibandingkan dengan sesi yang jamnya paling dekat.
     */
    private function selisihJadwal(?Carbon $waktu, ?Collection $jadwalList, string $kolomJam, Carbon $tanggal): ?int
    {
        if (!$waktu || !$jadwalList) {
            return null;
        }

        return $jadwalList
            ->filter(fn($row) => filled($row->{$kolomJam}))
            ->map(fn($row) => $waktu->getTimestamp() - $this->waktuJadwal($tanggal, $row->{$kolomJam})->getTimestamp())
            ->sortBy(fn($selisih) => abs($selisih))
            ->first();
    }

    /** Kalimat selisih jadwal untuk satu ujung pelayanan; null = tidak bisa dibandingkan. */
    public function keteranganJadwal(string $ujung, ?int $selisih): ?array
    {
        if ($selisih === null) {
            return null;
        }

        $lama = $this->formatLama(abs($selisih));
        $isMulai = $ujung === 'mulai';

        return match (true) {
            abs($selisih) <= self::DETIK_TOLERANSI_JADWAL => ['teks' => ucfirst($ujung) . ' sesuai jadwal', 'warna' => 'text-emerald-700 dark:text-emerald-300'],
            $selisih < 0 => ['teks' => ucfirst($ujung) . " {$lama} lebih awal", 'warna' => 'text-muted'],
            default => [
                'teks' => $isMulai ? "Mulai terlambat {$lama}" : "Selesai lewat {$lama}",
                'warna' => $isMulai ? 'text-red-600 dark:text-red-400' : 'text-amber-700 dark:text-amber-300',
            ],
        };
    }

    /**
     * Lama poli terpakai: gabungan rentang masuk–keluar semua pasien, jeda tanpa pasien tidak ikut.
     * Dibagi jumlah pasien = perkiraan waktu dokter per pasien. Task 4 dan 5 sering diklik untuk
     * banyak pasien sekaligus, sehingga rata-rata Task 4 → 5 memuat waktu menunggu di dalam poli;
     * gabungan rentang tidak menghitung waktu yang sama dua kali.
     */
    private function detikTerpakai(Collection $dihitungList): int
    {
        $detikTerpakai = 0;
        $batasTerhitung = 0;

        foreach ($dihitungList->sortBy(fn($row) => $row->masukPoli->getTimestamp()) as $kunjungan) {
            $mulai = max($kunjungan->masukPoli->getTimestamp(), $batasTerhitung);
            $selesai = $kunjungan->keluarPoli->getTimestamp();

            if ($selesai > $mulai) {
                $detikTerpakai += $selesai - $mulai;
                $batasTerhitung = $selesai;
            }
        }

        return $detikTerpakai;
    }

    #[Computed]
    public function ringkasan(): array
    {
        $rows = $this->rows;
        $berkuota = $rows->filter(fn($row) => $row['kuota']);
        $jumlahDihitung = $rows->sum('jumlahDihitung');
        $kuota = $berkuota->sum('kuota');

        return [
            'dokterMelayani' => $rows->where('jumlahPasien', '>', 0)->count(),
            'dokterTerjadwal' => $rows->whereNotNull('kuota')->count(),
            'jumlahPasien' => $rows->sum('jumlahPasien'),
            'kuota' => $kuota,
            // Pasien dokter tanpa jadwal tidak ikut, karena kuotanya memang tidak ada.
            'persenKuota' => $kuota ? (int) round(($berkuota->sum('jumlahPasien') / $kuota) * 100) : null,
            'melebihiKuota' => $berkuota->filter(fn($row) => $row['jumlahPasien'] > $row['kuota'])->count(),
            'rataDetik' => $jumlahDihitung ? $rows->sum(fn($row) => $row['rataDetik'] * $row['jumlahDihitung']) / $jumlahDihitung : null,
            'jumlahDihitung' => $jumlahDihitung,
        ];
    }

    public function formatLama(int|float|null $detik): string
    {
        if ($detik === null) {
            return '—';
        }

        $menit = (int) round($detik / 60);

        return match (true) {
            $detik < 60 => (int) round($detik) . ' dtk',
            $menit >= 60 => intdiv($menit, 60) . ' jam ' . $menit % 60 . ' mnt',
            default => $menit . ' mnt',
        };
    }

    public function catatanLama(object $kunjungan): string
    {
        return match (true) {
            !$kunjungan->masukPoli => 'Belum masuk poli',
            !$kunjungan->keluarPoli => 'Belum keluar poli',
            $kunjungan->lamaDetik < 0 => 'Urutan waktu terbalik, tidak dihitung',
            $kunjungan->lamaDetik < self::DETIK_MINIMAL => 'Kurang dari 1 menit, tidak dihitung',
            $kunjungan->lamaDetik > self::DETIK_MAKSIMAL => 'Lebih dari 4 jam, tidak dihitung',
            default => '',
        };
    }
};
?>

<div>
    <x-page-title title="Evaluasi Pelayanan Dokter Harian RJ"
        subtitle="Lama pasien di poli (Task 4 masuk → Task 5 keluar), jumlah pasien per dokter, dan kuota jadwal" />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-0 pb-6">

            {{-- TOOLBAR — susunan baku Pelayanan RJ --}}
            <div class="sticky z-30 px-4 pt-1 pb-2 bg-surface-soft border-b border-hairline top-16 dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-end gap-3">

                    {{-- SEARCH --}}
                    <div class="w-full sm:flex-1 sm:min-w-[12rem]">
                        <x-input-label value="Pencarian" class="sr-only" />
                        <div class="relative mt-1">
                            <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                                <x-ikon nama="cari" class="text-body" />
                            </div>
                            <x-text-input wire:model.live.debounce.300ms="searchKeyword" class="block w-full pl-10"
                                placeholder="Cari nama dokter / poli..." />
                        </div>
                    </div>

                    {{-- FILTER TANGGAL --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Tanggal" />
                        <div class="relative mt-1">
                            <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                                <svg class="w-4 h-4 text-body" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                </svg>
                            </div>
                            <x-text-input type="text" wire:model.live.debounce.500ms="filterTanggal"
                                class="block w-full pl-10 sm:w-40" placeholder="dd/mm/yyyy" maxlength="10" />
                        </div>
                    </div>

                    {{-- FILTER KLAIM --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Klaim" />
                        <x-select-input wire:model.live="filterKlaim" class="w-full mt-1 sm:w-32">
                            <option value="">Semua</option>
                            <option value="BPJS">BPJS</option>
                            <option value="UMUM">UMUM</option>
                        </x-select-input>
                    </div>

                    {{-- FILTER POLI --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Poli" />
                        <x-select-input wire:model.live="filterPoli" class="w-full mt-1 sm:w-56">
                            <option value="">Semua Poli</option>
                            @foreach ($this->poliList as $poli)
                                <option value="{{ $poli->poli_id }}">{{ $poli->poli_desc }}</option>
                            @endforeach
                        </x-select-input>
                    </div>

                    {{-- RIGHT ACTIONS --}}
                    <div class="flex items-center gap-2 ml-auto">
                        <x-toolbar-refresh-reset :label="null" />
                    </div>
                </div>
            </div>

            {{-- TABEL --}}
            <div class="flex flex-col flex-1 min-h-0 mt-3 border shadow-sm bg-canvas border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                {{-- TANGGAL + RINGKASAN satu baris --}}
                @php $ringkasan = $this->ringkasan; @endphp
                <div class="flex flex-wrap items-center justify-between px-4 py-2 text-sm border-b gap-x-6 gap-y-1 border-hairline text-muted dark:border-gray-700">
                    <span class="font-semibold text-body dark:text-gray-200">{{ $this->labelTanggal ?? 'Tanggal belum lengkap, contoh: 08/07/2026' }}</span>
                    <div class="flex flex-wrap items-center gap-x-5 gap-y-1">
                        <span title="{{ $ringkasan['dokterTerjadwal'] }} dokter terjadwal">
                            Dokter <span class="font-semibold text-ink dark:text-gray-100">{{ $ringkasan['dokterMelayani'] }}</span>
                        </span>
                        <span title="Tanpa batal dan tanpa pengambilan obat kronis/iter (KR)">
                            Pasien <span class="font-semibold text-ink dark:text-gray-100">{{ $ringkasan['jumlahPasien'] }}</span>
                        </span>
                        <span title="Hanya pasien dari dokter yang punya jadwal hari itu">
                            Kuota {{ $ringkasan['kuota'] }} terisi <span class="font-semibold text-ink dark:text-gray-100">{{ $ringkasan['persenKuota'] === null ? '—' : $ringkasan['persenKuota'] . '%' }}</span>
                        </span>
                        @if ($ringkasan['melebihiKuota'])
                            <span class="text-red-600 dark:text-red-400">{{ $ringkasan['melebihiKuota'] }} dokter melebihi kuota</span>
                        @endif
                        <span title="Dari {{ $ringkasan['jumlahDihitung'] }} pasien yang waktunya lengkap">
                            Rata-rata di poli <span class="font-semibold text-ink dark:text-gray-100">{{ $this->formatLama($ringkasan['rataDetik']) }}</span>
                        </span>
                    </div>
                </div>

                <div class="flex-1 min-h-0 overflow-auto">
                    <table class="min-w-full text-base">
                        <thead class="sticky top-0 z-10 bg-surface-card dark:bg-gray-800">
                            <tr class="text-sm font-semibold tracking-wide text-left text-gray-600 uppercase dark:text-gray-300">
                                <th class="w-10 px-4 py-3"></th>
                                <th class="px-4 py-3">Dokter / Poli</th>
                                <th class="px-4 py-3 whitespace-nowrap">Jadwal</th>
                                <th class="px-4 py-3 text-right whitespace-nowrap">Pasien / Kuota</th>
                                <th class="px-4 py-3 text-center whitespace-nowrap">Terisi</th>
                                <th class="px-4 py-3 whitespace-nowrap">Pelayanan vs Jadwal</th>
                                <th class="px-4 py-3 text-right whitespace-nowrap">Lama di Poli</th>
                                <th class="px-4 py-3 text-right whitespace-nowrap">Waktu per Pasien</th>
                            </tr>
                        </thead>

                        @forelse ($this->rows as $row)
                            <tbody wire:key="dokter-{{ $filterTanggal }}-{{ $row['kunci'] }}" x-data="{ open: false }"
                                class="border-t border-hairline-soft dark:border-gray-800">
                                <tr @click="open = !open" class="cursor-pointer hover:bg-surface-soft dark:hover:bg-gray-800/50">
                                    <td class="px-4 py-4 align-top text-muted">
                                        <svg class="w-4 h-4 transition-transform" :class="open ? 'rotate-90' : ''" fill="none"
                                            stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                                        </svg>
                                    </td>
                                    <td class="px-4 py-4 align-top">
                                        <div class="text-lg font-semibold text-brand dark:text-white">{{ $row['drName'] }}</div>
                                        <div class="text-muted">{{ $row['poliDesc'] }}</div>
                                    </td>
                                    <td class="px-4 py-4 align-top whitespace-nowrap text-body dark:text-gray-300">
                                        @forelse ($row['sesiList'] as $sesi)
                                            <div>{{ $sesi['jam'] }} <span class="text-sm text-muted">· kuota {{ $sesi['kuota'] }}</span></div>
                                        @empty
                                            <span class="text-muted">Tidak ada jadwal</span>
                                        @endforelse
                                    </td>
                                    <td class="px-4 py-4 text-right align-top whitespace-nowrap tabular-nums">
                                        <span class="text-lg font-bold text-ink dark:text-gray-100">{{ $row['jumlahPasien'] }}</span>
                                        <span class="text-muted">/ {{ $row['kuota'] ?? '—' }}</span>
                                    </td>
                                    <td class="px-4 py-4 text-center align-top whitespace-nowrap">
                                        @if ($row['persenKuota'] === null)
                                            <span class="text-muted">—</span>
                                        @else
                                            <x-badge :variant="$row['jumlahPasien'] > $row['kuota'] ? 'danger' : ($row['jumlahPasien'] ? 'success' : 'gray')">{{ $row['persenKuota'] }}%</x-badge>
                                            @if ($row['jumlahPasien'] > $row['kuota'])
                                                <div class="mt-1 text-sm text-red-600 dark:text-red-400">lebih {{ $row['jumlahPasien'] - $row['kuota'] }}</div>
                                            @endif
                                        @endif
                                    </td>
                                    <td class="px-4 py-4 align-top whitespace-nowrap text-body dark:text-gray-300">
                                        @if ($row['pasienPertama'])
                                            <div>{{ $row['pasienPertama'] }}–{{ $row['pasienTerakhir'] }} <span class="text-sm text-muted">· {{ $row['jumlahSelesai'] }} dilayani</span></div>
                                            @foreach (array_filter([$this->keteranganJadwal('mulai', $row['selisihMulai']), $this->keteranganJadwal('selesai', $row['selisihSelesai'])]) as $keterangan)
                                                <div class="text-sm {{ $keterangan['warna'] }}">{{ $keterangan['teks'] }}</div>
                                            @endforeach
                                        @else
                                            <span class="text-sm text-muted">{{ $row['jumlahSelesai'] }} dilayani</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-4 text-right align-top whitespace-nowrap">
                                        <div class="font-semibold text-ink dark:text-gray-100">{{ $this->formatLama($row['rataDetik']) }}</div>
                                        @if ($row['jumlahSelesai'] > $row['jumlahDihitung'])
                                            <div class="text-sm text-muted">{{ $row['jumlahSelesai'] - $row['jumlahDihitung'] }} tidak dihitung</div>
                                        @endif
                                    </td>
                                    <td class="px-4 py-4 text-right align-top whitespace-nowrap">
                                        <div class="font-semibold text-ink dark:text-gray-100">{{ $this->formatLama($row['detikPerPasien']) }}</div>
                                        @if ($row['detikTerpakai'])
                                            <div class="text-sm text-muted">poli terpakai {{ $this->formatLama($row['detikTerpakai']) }}</div>
                                        @elseif ($row['jumlahSelesai'])
                                            <div class="text-sm text-muted">data waktu kurang</div>
                                        @endif
                                    </td>
                                </tr>

                                {{-- RINCIAN PASIEN --}}
                                <tr x-show="open" x-cloak>
                                    <td></td>
                                    <td colspan="7" class="px-4 pb-4">
                                        @if ($row['kunjunganList']->isEmpty())
                                            <p class="text-muted">Tidak ada pasien pada tanggal ini.</p>
                                        @else
                                            <table class="w-full text-sm border rounded-lg border-hairline dark:border-gray-700">
                                                <thead class="bg-surface-soft dark:bg-gray-800">
                                                    <tr class="text-sm font-semibold text-left uppercase text-muted">
                                                        <th class="px-3 py-2">Antrian</th>
                                                        <th class="px-3 py-2">Pasien</th>
                                                        <th class="px-3 py-2">Klaim</th>
                                                        <th class="px-3 py-2">Masuk Poli</th>
                                                        <th class="px-3 py-2">Keluar Poli</th>
                                                        <th class="px-3 py-2 text-right">Lama</th>
                                                        <th class="px-3 py-2">Catatan</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    @foreach ($row['kunjunganList'] as $kunjungan)
                                                        <tr class="border-t border-hairline-soft dark:border-gray-800">
                                                            <td class="px-3 py-1.5 tabular-nums">{{ $kunjungan->no_antrian ?? '-' }}</td>
                                                            <td class="px-3 py-1.5">{{ $kunjungan->reg_name }} <span class="text-muted">{{ $kunjungan->reg_no }}</span></td>
                                                            <td class="px-3 py-1.5">{{ $kunjungan->klaim_desc ?? '-' }}</td>
                                                            <td class="px-3 py-1.5 tabular-nums">{{ $kunjungan->masukPoli?->format('H:i:s') ?? '—' }}</td>
                                                            <td class="px-3 py-1.5 tabular-nums">{{ $kunjungan->keluarPoli?->format('H:i:s') ?? '—' }}</td>
                                                            <td class="px-3 py-1.5 text-right whitespace-nowrap">{{ $this->formatLama($kunjungan->lamaDetik) }}</td>
                                                            <td class="px-3 py-1.5 text-muted">{{ $this->catatanLama($kunjungan) }}</td>
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        @endif
                                    </td>
                                </tr>
                            </tbody>
                        @empty
                            <tbody>
                                <tr>
                                    <td colspan="8" class="py-16 text-center text-muted">Tidak ada jadwal maupun pasien pada tanggal ini.</td>
                                </tr>
                            </tbody>
                        @endforelse
                    </table>
                </div>

                <div class="px-4 py-2 space-y-1 text-xs border-t border-hairline text-muted dark:border-gray-700">
                    <p><span class="font-semibold">Lama di Poli</span>: rata-rata Task 4 → Task 5. Termasuk waktu menunggu di dalam poli bila beberapa pasien dimasukkan bersamaan. Di bawah 1 menit dan di atas 4 jam tidak dihitung.</p>
                    <p><span class="font-semibold">Waktu per Pasien</span>: lama poli terpakai (selama ada pasien di dalam) dibagi jumlah pasien, perkiraan waktu dokter untuk satu pasien. Kosong bila lebih dari separuh pasiennya tidak dihitung.</p>
                    <p><span class="font-semibold">Pelayanan vs Jadwal</span>: pasien pertama masuk poli dan pasien terakhir keluar poli, dibanding jam jadwal. Selisih sampai 15 menit dianggap sesuai. Dilayani = sudah masuk dan keluar poli.</p>
                    <p><span class="font-semibold">Kuota</span> diambil dari jadwal dokter yang berlaku sekarang; dokter dengan dua sesi dijumlah.</p>
                </div>
            </div>
        </div>
    </div>
</div>
