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

    public string $filterTanggal = ''; // dd/mm/yyyy
    public string $filterPoli = '';
    public string $filterKlaim = ''; // '' | BPJS | UMUM

    public function mount(): void
    {
        $this->filterTanggal = Carbon::now()->format('d/m/Y');
    }

    public function resetFilters(): void
    {
        $this->reset(['filterPoli', 'filterKlaim']);
        $this->filterTanggal = Carbon::now()->format('d/m/Y');
    }

    public function geserTanggal(int $jumlahHari): void
    {
        $tanggal = $this->tanggal() ?? Carbon::now();
        $this->filterTanggal = $tanggal->addDays($jumlahHari <=> 0)->format('d/m/Y');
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

        $jadwalList = $this->jadwalPerDokter($tanggal);
        $kunjunganList = $this->kunjunganPerDokter($tanggal);

        return $jadwalList
            ->keys()
            ->merge($kunjunganList->keys())
            ->unique()
            ->map(fn($kunci) => $this->susunBaris($kunci, $jadwalList->get($kunci), $kunjunganList->get($kunci, collect())))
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

    private function susunBaris(string $kunci, ?Collection $jadwalList, Collection $kunjunganList): array
    {
        $identitas = $jadwalList?->first() ?? $kunjunganList->first();
        $dihitungList = $kunjunganList->where('dihitung', true);
        $kuota = $jadwalList ? (int) $jadwalList->sum('kuota') : null;
        $jumlahPasien = $kunjunganList->count();
        $detikTerpakai = $this->detikTerpakai($dihitungList);

        return [
            'kunci' => $kunci,
            'poliDesc' => $identitas->poli_desc ?? '-',
            'drName' => $identitas->dr_name ?? '-',
            'jamPraktek' => $jadwalList?->map(fn($row) => substr((string) $row->mulai_praktek, 0, 5) . '–' . substr((string) $row->selesai_praktek, 0, 5))->all() ?? [],
            'kuota' => $kuota,
            'jumlahPasien' => $jumlahPasien,
            'persenKuota' => $kuota ? (int) round(($jumlahPasien / $kuota) * 100) : null,
            'jumlahSelesai' => $kunjunganList->whereNotNull('lamaDetik')->count(),
            'jumlahDihitung' => $dihitungList->count(),
            'pasienPertama' => $dihitungList->min('masukPoli')?->format('H:i'),
            'pasienTerakhir' => $dihitungList->max('keluarPoli')?->format('H:i'),
            'rataDetik' => $dihitungList->avg('lamaDetik'),
            'detikTerpakai' => $detikTerpakai ?: null,
            'detikPerPasien' => $dihitungList->count() ? $detikTerpakai / $dihitungList->count() : null,
            'kunjunganList' => $kunjunganList->sortBy(fn($row) => $row->masukPoli?->getTimestamp() ?? PHP_INT_MAX)->values(),
        ];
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
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-2 pb-6">

            {{-- TOOLBAR --}}
            <div class="sticky z-30 px-4 py-3 border-b bg-surface-soft border-hairline top-20 dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-end gap-3">
                    <div>
                        <x-input-label value="Tanggal" />
                        <div class="flex items-center gap-1 mt-1">
                            <x-secondary-button type="button" wire:click="geserTanggal(-1)" title="Hari sebelumnya">
                                <x-ikon nama="sebelumnya" />
                            </x-secondary-button>
                            <div class="w-36">
                                <x-text-input type="text" wire:model.live.debounce.500ms="filterTanggal"
                                    class="block w-full text-center" placeholder="dd/mm/yyyy" maxlength="10" />
                            </div>
                            <x-secondary-button type="button" wire:click="geserTanggal(1)" title="Hari berikutnya">
                                <x-ikon nama="berikutnya" />
                            </x-secondary-button>
                        </div>
                    </div>

                    <div class="w-full sm:w-52">
                        <x-input-label value="Poli" />
                        <x-select-input wire:model.live="filterPoli" class="block w-full mt-1">
                            <option value="">Semua Poli</option>
                            @foreach ($this->poliList as $poli)
                                <option value="{{ $poli->poli_id }}">{{ $poli->poli_desc }}</option>
                            @endforeach
                        </x-select-input>
                    </div>

                    <div class="w-full sm:w-36">
                        <x-input-label value="Klaim" />
                        <x-select-input wire:model.live="filterKlaim" class="block w-full mt-1">
                            <option value="">Semua</option>
                            <option value="BPJS">BPJS</option>
                            <option value="UMUM">Umum</option>
                        </x-select-input>
                    </div>

                    <div class="flex items-center gap-3 ml-auto">
                        <span wire:loading class="text-sm text-muted"><x-loading /> Memuat...</span>
                        <x-secondary-button type="button" wire:click="resetFilters" class="whitespace-nowrap">
                            <x-ikon nama="kembalikan" /> Reset
                        </x-secondary-button>
                    </div>
                </div>
            </div>

            {{-- RINGKASAN --}}
            @php $ringkasan = $this->ringkasan; @endphp
            <div class="grid grid-cols-2 gap-3 mt-3 lg:grid-cols-4">
                <div class="p-3 border bg-canvas border-hairline rounded-xl dark:border-gray-700 dark:bg-gray-900">
                    <div class="text-xs uppercase text-muted">Dokter melayani</div>
                    <div class="mt-1 text-xl font-bold text-ink dark:text-gray-100">{{ $ringkasan['dokterMelayani'] }}</div>
                    <div class="text-xs text-muted">{{ $ringkasan['dokterTerjadwal'] }} terjadwal</div>
                </div>
                <div class="p-3 border bg-canvas border-hairline rounded-xl dark:border-gray-700 dark:bg-gray-900">
                    <div class="text-xs uppercase text-muted">Jumlah pasien</div>
                    <div class="mt-1 text-xl font-bold text-ink dark:text-gray-100">{{ $ringkasan['jumlahPasien'] }}</div>
                    <div class="text-xs text-muted">tanpa batal &amp; tanpa pengambilan obat kronis/iter (KR)</div>
                </div>
                <div class="p-3 border bg-canvas border-hairline rounded-xl dark:border-gray-700 dark:bg-gray-900">
                    <div class="text-xs uppercase text-muted">Kuota terisi</div>
                    <div class="mt-1 text-xl font-bold text-ink dark:text-gray-100">
                        {{ $ringkasan['persenKuota'] === null ? '—' : $ringkasan['persenKuota'] . '%' }}
                    </div>
                    <div class="text-xs text-muted">kuota {{ $ringkasan['kuota'] }} · {{ $ringkasan['melebihiKuota'] }} dokter melebihi kuota</div>
                </div>
                <div class="p-3 border bg-canvas border-hairline rounded-xl dark:border-gray-700 dark:bg-gray-900">
                    <div class="text-xs uppercase text-muted">Rata-rata lama di poli</div>
                    <div class="mt-1 text-xl font-bold text-ink dark:text-gray-100">{{ $this->formatLama($ringkasan['rataDetik']) }}</div>
                    <div class="text-xs text-muted">dari {{ $ringkasan['jumlahDihitung'] }} pasien yang waktunya lengkap</div>
                </div>
            </div>

            {{-- TABEL --}}
            <div class="flex flex-col flex-1 min-h-0 mt-3 border shadow-sm bg-canvas border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                <div class="px-4 py-2 text-sm font-semibold border-b border-hairline text-body dark:border-gray-700 dark:text-gray-200">
                    {{ $this->labelTanggal ?? 'Tanggal belum lengkap, contoh: 08/07/2026' }}
                </div>

                <div class="flex-1 min-h-0 overflow-auto">
                    <table class="min-w-full text-sm">
                        <thead class="sticky top-0 z-10 bg-surface-card dark:bg-gray-800">
                            <tr class="text-sm font-semibold tracking-wide text-left text-gray-600 uppercase dark:text-gray-300">
                                <th class="w-10 px-3 py-3"></th>
                                <th class="px-3 py-3">Dokter / Poli</th>
                                <th class="px-3 py-3 whitespace-nowrap">Jadwal</th>
                                <th class="px-3 py-3 text-right whitespace-nowrap">Pasien / Kuota</th>
                                <th class="px-3 py-3 text-center whitespace-nowrap">Terisi</th>
                                <th class="px-3 py-3 whitespace-nowrap">Pelayanan</th>
                                <th class="px-3 py-3 text-right whitespace-nowrap">Lama di Poli</th>
                                <th class="px-3 py-3 text-right whitespace-nowrap">Waktu per Pasien</th>
                            </tr>
                        </thead>

                        @forelse ($this->rows as $row)
                            <tbody wire:key="dokter-{{ $filterTanggal }}-{{ $row['kunci'] }}" x-data="{ open: false }"
                                class="border-t border-hairline-soft dark:border-gray-800">
                                <tr @click="open = !open" class="cursor-pointer hover:bg-surface-soft dark:hover:bg-gray-800/50">
                                    <td class="px-3 py-3 align-top text-muted">
                                        <svg class="w-4 h-4 transition-transform" :class="open ? 'rotate-90' : ''" fill="none"
                                            stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                                        </svg>
                                    </td>
                                    <td class="px-3 py-3 align-top">
                                        <div class="font-semibold text-ink dark:text-gray-100">{{ $row['drName'] }}</div>
                                        <div class="text-muted">{{ $row['poliDesc'] }}</div>
                                    </td>
                                    <td class="px-3 py-3 align-top whitespace-nowrap text-body dark:text-gray-300">
                                        @forelse ($row['jamPraktek'] as $jamPraktek)
                                            <div>{{ $jamPraktek }}</div>
                                        @empty
                                            <span class="text-muted">Tidak ada jadwal</span>
                                        @endforelse
                                    </td>
                                    <td class="px-3 py-3 text-right align-top whitespace-nowrap tabular-nums">
                                        <span class="text-base font-bold text-ink dark:text-gray-100">{{ $row['jumlahPasien'] }}</span>
                                        <span class="text-muted">/ {{ $row['kuota'] ?? '—' }}</span>
                                    </td>
                                    <td class="px-3 py-3 text-center align-top whitespace-nowrap">
                                        @if ($row['persenKuota'] === null)
                                            <span class="text-muted">—</span>
                                        @else
                                            <x-badge :variant="$row['jumlahPasien'] > $row['kuota'] ? 'danger' : ($row['jumlahPasien'] ? 'success' : 'gray')">{{ $row['persenKuota'] }}%</x-badge>
                                            @if ($row['jumlahPasien'] > $row['kuota'])
                                                <div class="mt-1 text-xs text-red-600 dark:text-red-400">lebih {{ $row['jumlahPasien'] - $row['kuota'] }}</div>
                                            @endif
                                        @endif
                                    </td>
                                    <td class="px-3 py-3 align-top whitespace-nowrap text-body dark:text-gray-300">
                                        @if ($row['pasienPertama'])
                                            <div>{{ $row['pasienPertama'] }}–{{ $row['pasienTerakhir'] }}</div>
                                        @endif
                                        <div class="text-xs text-muted">{{ $row['jumlahSelesai'] }} keluar poli</div>
                                    </td>
                                    <td class="px-3 py-3 text-right align-top whitespace-nowrap">
                                        <div class="font-semibold text-ink dark:text-gray-100">{{ $this->formatLama($row['rataDetik']) }}</div>
                                        @if ($row['jumlahSelesai'] > $row['jumlahDihitung'])
                                            <div class="text-xs text-muted">{{ $row['jumlahSelesai'] - $row['jumlahDihitung'] }} tidak dihitung</div>
                                        @endif
                                    </td>
                                    <td class="px-3 py-3 text-right align-top whitespace-nowrap">
                                        <div class="font-semibold text-ink dark:text-gray-100">{{ $this->formatLama($row['detikPerPasien']) }}</div>
                                        @if ($row['detikTerpakai'])
                                            <div class="text-xs text-muted">poli terpakai {{ $this->formatLama($row['detikTerpakai']) }}</div>
                                        @endif
                                    </td>
                                </tr>

                                {{-- RINCIAN PASIEN --}}
                                <tr x-show="open" x-cloak>
                                    <td></td>
                                    <td colspan="7" class="px-3 pb-4">
                                        @if ($row['kunjunganList']->isEmpty())
                                            <p class="text-muted">Tidak ada pasien pada tanggal ini.</p>
                                        @else
                                            <table class="w-full border rounded-lg border-hairline dark:border-gray-700">
                                                <thead class="bg-surface-soft dark:bg-gray-800">
                                                    <tr class="text-xs font-semibold text-left uppercase text-muted">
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
                    <p><span class="font-semibold">Waktu per Pasien</span>: lama poli terpakai (selama ada pasien di dalam) dibagi jumlah pasien, perkiraan waktu dokter untuk satu pasien.</p>
                    <p><span class="font-semibold">Kuota</span> diambil dari jadwal dokter yang berlaku sekarang; dokter dengan dua sesi dijumlah.</p>
                </div>
            </div>
        </div>
    </div>
</div>
