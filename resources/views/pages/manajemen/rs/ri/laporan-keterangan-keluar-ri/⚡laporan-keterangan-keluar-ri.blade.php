<?php
// resources/views/pages/manajemen/rs/ri/laporan-keterangan-keluar-ri/laporan-keterangan-keluar-ri.blade.php
// Laporan Pasien Rawat Inap per Keterangan Keluar — Bulanan / Tahunan (pola casemix), pengganti laporan Oracle Dev 6i
// "Laporan Pasien Rawat Inap Bulanan" (per Ket. Pulang: Sembuh / Pulang Paksa / Rujuk / Meninggal / ...).
// Sumber: rstxn_rihdrs.out_no → rsmst_outs (diisi Kasir RI saat pulang). Periode = tanggal pulang (exit_date),
// hanya ri_status 'P' (selaras Laporan Kunjungan RI). Diagnosa dari rstxn_ridtls ⋈ rsmst_mstdiags by diag_id
// (sumber sama dgn Coding SATUSEHAT RI; icdx kembar → jangan join by icdx), hanya untuk baris halaman aktif.

use Livewire\Component;
use Livewire\WithPagination;
use Livewire\Attributes\Computed;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

new class extends Component {
    use WithPagination;

    /** Penanda kolom untuk pasien pulang yang keterangan keluarnya belum diisi. */
    private const KET_KOSONG = '-';

    /** Mode periode (pola casemix): 'bulanan' (mm/yyyy) atau 'tahunan' (yyyy). */
    public string $filterMode = 'bulanan';
    public string $filterBulan = ''; // mm/yyyy
    public string $filterTahun = ''; // yyyy
    /** '' = semua, kode rsmst_outs.out_no, atau KET_KOSONG = belum diisi. */
    public string $filterKetKeluar = '';
    public string $keyword = '';
    public int $perPage = 25;

    public function mount(): void
    {
        $this->filterBulan = Carbon::now(config('app.timezone'))->format('m/Y');
        $this->filterTahun = Carbon::now(config('app.timezone'))->format('Y');
    }

    public function updatedFilterMode(): void
    {
        $this->resetPage();
    }

    public function updatedFilterTahun(): void
    {
        $this->resetPage();
    }

    public function updatedFilterBulan(): void
    {
        $this->resetPage();
    }

    public function updatedFilterKetKeluar(): void
    {
        $this->resetPage();
    }

    public function updatedKeyword(): void
    {
        $this->resetPage();
    }

    public function updatedPerPage(): void
    {
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->filterMode = 'bulanan';
        $this->filterBulan = Carbon::now(config('app.timezone'))->format('m/Y');
        $this->filterTahun = Carbon::now(config('app.timezone'))->format('Y');
        $this->filterKetKeluar = '';
        $this->keyword = '';
        $this->resetPage();
    }

    /** Klik angka rekap → daftar pasien tersaring ke keterangan itu; sel bulan (mode Tahunan) pindah ke mode Bulanan bulan itu. */
    public function pilihRekap(string $ketKeluar, int $bulan = 0): void
    {
        if ($bulan >= 1 && $bulan <= 12 && $this->filterMode === 'tahunan' && $this->periodeRange()) {
            $this->filterMode = 'bulanan';
            $this->filterBulan = sprintf('%02d/%s', $bulan, trim($this->filterTahun));
        }
        $this->filterKetKeluar = $ketKeluar;
        $this->resetPage();
    }

    /** [awal, akhir eksklusif] 'YYYY-MM-DD' + label, atau null bila isian periode tak valid. */
    private function periodeRange(): ?array
    {
        if ($this->filterMode === 'tahunan') {
            if (!preg_match('#^((19|20)\d{2})$#', trim($this->filterTahun), $cocok)) {
                return null;
            }
            $tahun = (int) $cocok[1];
            return [sprintf('%04d-01-01', $tahun), sprintf('%04d-01-01', $tahun + 1), 'Tahun ' . $tahun];
        }

        if (!preg_match('#^(\d{1,2})/((19|20)\d{2})$#', trim($this->filterBulan), $cocok)) {
            return null;
        }
        $bulan = (int) $cocok[1];
        $tahun = (int) $cocok[2];
        if ($bulan < 1 || $bulan > 12) {
            return null;
        }
        $awal = Carbon::create($tahun, $bulan, 1);
        return [$awal->format('Y-m-d'), $awal->copy()->addMonth()->format('Y-m-d'), $this->namaBulan($bulan) . ' ' . $tahun];
    }

    #[Computed]
    public function periodeValid(): bool
    {
        return $this->periodeRange() !== null;
    }

    #[Computed]
    public function periodeLabel(): string
    {
        return $this->periodeRange()[2] ?? '—';
    }

    #[Computed]
    public function ketKeluarList(): array
    {
        return DB::table('rsmst_outs')->orderBy('out_no')->get(['out_no', 'out_desc'])
            ->mapWithKeys(fn($row) => [(string) $row->out_no => trim((string) $row->out_desc)])
            ->all();
    }

    /** Pasien RI pulang dalam periode terpilih (tanpa CLOB). Tanggal = literal hasil regex periodeRange(). */
    private function queryPulangPeriode()
    {
        [$awal, $akhir] = $this->periodeRange();

        return DB::table('rstxn_rihdrs as h')
            ->where('h.ri_status', 'P')
            ->where('h.exit_date', '>=', DB::raw("TO_DATE('{$awal}','YYYY-MM-DD')"))
            ->where('h.exit_date', '<', DB::raw("TO_DATE('{$akhir}','YYYY-MM-DD')"));
    }

    /** Lama rawat (hari): tgl pulang − tgl masuk; pulang di hari yang sama dihitung 1 hari. */
    private function lamaRawatSql(): string
    {
        return 'GREATEST(TRUNC(h.exit_date) - TRUNC(h.entry_date), 1)';
    }

    /** Rekap: [bulan 1..12][kode] = jumlah (mode Bulanan = satu bulan saja), kode KET_KOSONG = belum diisi. */
    #[Computed]
    public function rekap(): array
    {
        if (!$this->periodeValid) {
            return [];
        }

        $rows = $this->queryPulangPeriode()
            ->selectRaw("TO_NUMBER(TO_CHAR(h.exit_date,'MM')) as bulan, NVL(TRIM(h.out_no), '" . self::KET_KOSONG . "') as kode, COUNT(*) as jumlah")
            ->groupByRaw("TO_NUMBER(TO_CHAR(h.exit_date,'MM')), NVL(TRIM(h.out_no), '" . self::KET_KOSONG . "')")
            ->get();

        $rekap = [];
        foreach ($rows as $row) {
            $rekap[(int) $row->bulan][(string) $row->kode] = (int) $row->jumlah;
        }
        return $rekap;
    }

    /** Kolom rekap: semua kode master + "belum diisi" bila ada datanya (dan kode tak dikenal master). */
    #[Computed]
    public function kolomRekap(): array
    {
        $kolom = $this->ketKeluarList;
        $kodeAda = collect($this->rekap)->flatMap(fn($perKode) => array_keys($perKode))->unique();
        foreach ($kodeAda as $kode) {
            if (!array_key_exists((string) $kode, $kolom)) {
                $kolom[(string) $kode] = $kode === self::KET_KOSONG ? '(Belum diisi)' : 'Kode ' . $kode;
            }
        }
        return $kolom;
    }

    /** Daftar pasien tersaring (dipakai daftar halaman + total lama rawat). */
    private function queryDaftar()
    {
        $query = $this->queryPulangPeriode()
            ->join('rsmst_pasiens as p', 'p.reg_no', '=', 'h.reg_no')
            ->leftJoin('rsmst_outs as o', 'o.out_no', '=', 'h.out_no');

        if ($this->filterKetKeluar === self::KET_KOSONG) {
            $query->whereRaw('TRIM(h.out_no) IS NULL');
        } elseif ($this->filterKetKeluar !== '') {
            $query->where('h.out_no', $this->filterKetKeluar);
        }

        $keyword = trim($this->keyword);
        if ($keyword !== '') {
            $keywordUpper = '%' . mb_strtoupper($keyword) . '%';
            $query->where(function ($subQuery) use ($keywordUpper) {
                $subQuery->whereRaw('UPPER(p.reg_name) LIKE ?', [$keywordUpper])
                    ->orWhereRaw('UPPER(h.reg_no) LIKE ?', [$keywordUpper]);
            });
        }

        return $query;
    }

    #[Computed]
    public function daftar()
    {
        if (!$this->periodeValid) {
            return null;
        }

        $halaman = $this->queryDaftar()
            ->select([
                'h.rihdr_no', 'h.reg_no', 'p.reg_name', 'p.sex', 'p.address',
                DB::raw("TO_CHAR(h.entry_date,'DD/MM/YYYY') as tgl_masuk"),
                DB::raw("TO_CHAR(h.exit_date,'DD/MM/YYYY') as tgl_pulang"),
                DB::raw('FLOOR(MONTHS_BETWEEN(TRUNC(h.entry_date), p.birth_date) / 12) as usia'),
                DB::raw($this->lamaRawatSql() . ' as lama_rawat'),
                DB::raw("NVL(TRIM(h.out_no), '" . self::KET_KOSONG . "') as kode_keluar"),
                'o.out_desc',
            ])
            ->orderBy('h.exit_date')
            ->orderBy('h.rihdr_no')
            ->paginate($this->perPage);

        $diagnosaPerRiHdrNo = $this->diagnosaPerKunjungan($halaman->pluck('rihdr_no')->all());
        $halaman->getCollection()->transform(function ($row) use ($diagnosaPerRiHdrNo) {
            $row->diagnosa = $diagnosaPerRiHdrNo[(string) $row->rihdr_no] ?? [];
            return $row;
        });

        return $halaman;
    }

    #[Computed]
    public function ringkasanDaftar(): array
    {
        if (!$this->periodeValid) {
            return ['pasien' => 0, 'lama_rawat' => 0];
        }

        $row = $this->queryDaftar()
            ->selectRaw('COUNT(*) as pasien, NVL(SUM(' . $this->lamaRawatSql() . '), 0) as lama_rawat')
            ->first();

        return ['pasien' => (int) ($row->pasien ?? 0), 'lama_rawat' => (int) ($row->lama_rawat ?? 0)];
    }

    /** @return array<rihdr_no, string[]> "ICD-10 Deskripsi" urut input (ridtl_dtl), untuk baris halaman aktif. */
    private function diagnosaPerKunjungan(array $riHdrNoList): array
    {
        if (empty($riHdrNoList)) {
            return [];
        }

        return DB::table('rstxn_ridtls as d')
            ->leftJoin('rsmst_mstdiags as m', 'm.diag_id', '=', 'd.diag_id')
            ->whereIn('d.rihdr_no', $riHdrNoList)
            ->orderBy('d.rihdr_no')
            ->orderBy('d.ridtl_dtl')
            ->get(['d.rihdr_no', 'd.diag_id', 'm.icdx', 'm.diag_desc'])
            ->groupBy(fn($row) => (string) $row->rihdr_no)
            ->map(fn($rows) => $rows
                ->map(fn($row) => trim((trim((string) $row->icdx) ?: trim((string) $row->diag_id)) . ' ' . trim((string) $row->diag_desc)))
                ->filter()
                ->values()
                ->all())
            ->all();
    }

    public function namaBulan(int $bulan): string
    {
        return ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'][$bulan] ?? '';
    }

    public function labelKetKeluar(string $kode): string
    {
        return $this->kolomRekap[$kode] ?? ($kode === self::KET_KOSONG ? '(Belum diisi)' : 'Kode ' . $kode);
    }
};
?>

<div>
    @php
        $kolom = $this->kolomRekap;
        $rekap = $this->rekap;
        $totalPerKode = [];
        foreach ($kolom as $kode => $label) {
            $totalPerKode[$kode] = collect($rekap)->sum(fn($perKode) => $perKode[$kode] ?? 0);
        }
        $totalPeriode = array_sum($totalPerKode);
        $modeTahunan = $filterMode === 'tahunan';
        $periodeLabel = $this->periodeLabel;
        $angka = fn($nilai) => number_format((float) $nilai);
    @endphp

    <x-page-title title="Laporan Pasien Rawat Inap per Keterangan Keluar"
        subtitle="Pasien Rawat Inap yang pulang menurut keterangan keluar (Sembuh, Pulang Paksa, Rujuk, Meninggal, dan lainnya) — rekap per bulan atau per tahun beserta daftar pasiennya." />

    <div class="w-full min-h-[calc(100vh-5rem)] bg-surface-soft dark:bg-gray-800">
        <div class="px-6 pt-2 pb-6">

            {{-- TOOLBAR (pola casemix) --}}
            <div class="sticky z-30 px-4 py-3 border-b bg-surface-soft border-hairline top-20 dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-end gap-3">

                    {{-- SEARCH --}}
                    <div class="w-full sm:flex-1">
                        <x-input-label value="Pencarian" class="sr-only" />
                        <div class="relative mt-1">
                            <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                                <svg class="w-4 h-4 text-body" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                </svg>
                            </div>
                            <x-text-input wire:model.live.debounce.400ms="keyword" class="block w-full pl-10"
                                placeholder="Cari No RM / Nama Pasien..." />
                        </div>
                    </div>

                    {{-- MODE FILTER: Bulanan / Tahunan --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Mode" />
                        <div class="inline-flex mt-1 overflow-hidden border border-gray-300 rounded-lg dark:border-gray-600">
                            <button type="button" wire:click="$set('filterMode', 'bulanan')"
                                class="px-3 py-1.5 text-xs font-medium transition-colors
                                    {{ $filterMode === 'bulanan' ? 'bg-brand text-white dark:bg-brand-lime dark:text-gray-900' : 'bg-canvas text-muted hover:bg-surface-soft dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-gray-700' }}">
                                Bulanan
                            </button>
                            <button type="button" wire:click="$set('filterMode', 'tahunan')"
                                class="px-3 py-1.5 text-xs font-medium transition-colors border-l border-gray-300 dark:border-gray-600
                                    {{ $filterMode === 'tahunan' ? 'bg-brand text-white dark:bg-brand-lime dark:text-gray-900' : 'bg-canvas text-muted hover:bg-surface-soft dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-gray-700' }}">
                                Tahunan
                            </button>
                        </div>
                    </div>

                    {{-- FILTER BULAN / TAHUN (Tgl Pulang) --}}
                    @if ($filterMode === 'bulanan')
                        <div class="w-full sm:w-auto">
                            <x-input-label value="Bulan (Tgl Pulang)" />
                            <div class="relative mt-1">
                                <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                                    <svg class="w-4 h-4 text-body" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                    </svg>
                                </div>
                                <x-text-input type="text" wire:model.live.debounce.500ms="filterBulan"
                                    class="block w-full pl-10 sm:w-40" placeholder="mm/yyyy" maxlength="7" />
                            </div>
                        </div>
                    @else
                        <div class="w-full sm:w-auto">
                            <x-input-label value="Tahun (Tgl Pulang)" />
                            <div class="relative mt-1">
                                <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                                    <svg class="w-4 h-4 text-body" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                    </svg>
                                </div>
                                <x-text-input type="text" wire:model.live.debounce.500ms="filterTahun"
                                    class="block w-full pl-10 sm:w-32" placeholder="yyyy" maxlength="4" />
                            </div>
                        </div>
                    @endif

                    {{-- FILTER KETERANGAN KELUAR --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Keterangan Keluar" />
                        <x-select-input wire:model.live="filterKetKeluar" class="w-full mt-1 sm:w-60">
                            <option value="">Semua</option>
                            @foreach ($kolom as $kode => $label)
                                <option value="{{ $kode }}">{{ $kode === '-' ? '' : $kode . ' · ' }}{{ $label }}</option>
                            @endforeach
                        </x-select-input>
                    </div>

                    {{-- RIGHT ACTIONS --}}
                    <div class="flex items-end gap-2 ml-auto">
                        <x-toolbar-refresh-reset :label="null" />
                        <div class="w-20">
                            <x-select-input wire:model.live="perPage" class="text-sm" title="Per halaman">
                                <option value="25">25</option>
                                <option value="50">50</option>
                                <option value="100">100</option>
                            </x-select-input>
                        </div>
                    </div>
                </div>
            </div>

            @if (!$this->periodeValid)
                <div class="flex items-center gap-3 p-4 mt-4 text-sm border rounded-2xl bg-amber-50 border-amber-200 text-amber-800 dark:bg-amber-900/20 dark:border-amber-700 dark:text-amber-200">
                    <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" /></svg>
                    {{ $modeTahunan ? 'Isi tahun dengan 4 angka, misalnya ' . now()->format('Y') : 'Isi bulan dengan format mm/yyyy, misalnya ' . now()->format('m/Y') }}.
                </div>
            @else
                {{-- REKAP --}}
                <div class="mt-4 overflow-hidden border bg-canvas border-hairline rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                    <div class="flex flex-wrap items-baseline justify-between gap-2 px-4 py-3 border-b border-hairline dark:border-gray-700">
                        <h3 class="text-base font-semibold text-ink dark:text-gray-100">Rekap Keterangan Keluar — {{ $periodeLabel }}</h3>
                        <p class="text-xs text-muted dark:text-gray-400">
                            Klik angka untuk menampilkan daftar pasiennya di bawah{{ $modeTahunan ? ' (angka per bulan membuka mode Bulanan bulan itu)' : '' }}.
                        </p>
                    </div>

                    @if ($modeTahunan)
                        {{-- Tahunan: bulan × keterangan keluar --}}
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead class="text-xs uppercase bg-surface-soft text-muted dark:bg-gray-800 dark:text-gray-400">
                                    <tr>
                                        <th class="px-3 py-2 text-left border-b border-hairline dark:border-gray-700">Bulan</th>
                                        @foreach ($kolom as $kode => $label)
                                            <th class="px-3 py-2 text-right border-b border-hairline dark:border-gray-700">
                                                <span class="block font-mono normal-case text-muted-soft">{{ $kode === '-' ? '' : $kode }}</span>{{ $label }}
                                            </th>
                                        @endforeach
                                        <th class="px-3 py-2 text-right border-b border-hairline dark:border-gray-700">Total</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-hairline dark:divide-gray-700">
                                    @foreach (range(1, 12) as $bulan)
                                        @php $totalBulan = array_sum($rekap[$bulan] ?? []); @endphp
                                        <tr>
                                            <td class="px-3 py-1.5 text-body dark:text-gray-300">{{ $this->namaBulan($bulan) }}</td>
                                            @foreach ($kolom as $kode => $label)
                                                @php $jumlah = $rekap[$bulan][$kode] ?? 0; @endphp
                                                <td class="px-3 py-1.5 text-right tabular-nums">
                                                    @if ($jumlah > 0)
                                                        <button type="button" wire:click="pilihRekap('{{ $kode }}', {{ $bulan }})"
                                                            class="font-medium text-ink hover:underline dark:text-gray-100">{{ $angka($jumlah) }}</button>
                                                    @else
                                                        <span class="text-muted-soft">0</span>
                                                    @endif
                                                </td>
                                            @endforeach
                                            <td class="px-3 py-1.5 text-right font-semibold tabular-nums text-ink dark:text-gray-100">
                                                @if ($totalBulan > 0)
                                                    <button type="button" wire:click="pilihRekap('', {{ $bulan }})" class="hover:underline">{{ $angka($totalBulan) }}</button>
                                                @else
                                                    <span class="font-normal text-muted-soft">0</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                                <tfoot class="font-semibold border-t-2 bg-surface-soft border-hairline dark:bg-gray-800 dark:border-gray-600">
                                    <tr>
                                        <td class="px-3 py-2 text-ink dark:text-gray-100">Total</td>
                                        @foreach ($kolom as $kode => $label)
                                            <td class="px-3 py-2 text-right tabular-nums text-ink dark:text-gray-100">
                                                @if ($totalPerKode[$kode] > 0)
                                                    <button type="button" wire:click="pilihRekap('{{ $kode }}')" class="hover:underline">{{ $angka($totalPerKode[$kode]) }}</button>
                                                @else
                                                    <span class="font-normal text-muted-soft">0</span>
                                                @endif
                                            </td>
                                        @endforeach
                                        <td class="px-3 py-2 text-right tabular-nums text-ink dark:text-gray-100">{{ $angka($totalPeriode) }}</td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    @else
                        {{-- Bulanan: Kode · Keterangan Keluar · Jumlah (bentuk laporan lama) --}}
                        <div class="overflow-x-auto">
                            <table class="w-full max-w-2xl text-sm">
                                <thead class="text-xs uppercase bg-surface-soft text-muted dark:bg-gray-800 dark:text-gray-400">
                                    <tr>
                                        <th class="w-20 px-3 py-2 text-left border-b border-hairline dark:border-gray-700">Kode</th>
                                        <th class="px-3 py-2 text-left border-b border-hairline dark:border-gray-700">Keterangan Keluar</th>
                                        <th class="w-28 px-3 py-2 text-right border-b border-hairline dark:border-gray-700">Jumlah</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-hairline dark:divide-gray-700">
                                    @foreach ($kolom as $kode => $label)
                                        <tr @class(['bg-brand-green/5 dark:bg-brand-lime/5' => $filterKetKeluar === (string) $kode])>
                                            <td class="px-3 py-1.5 font-mono text-muted">{{ $kode === '-' ? '' : $kode }}</td>
                                            <td class="px-3 py-1.5 text-body dark:text-gray-300">{{ $label }}</td>
                                            <td class="px-3 py-1.5 text-right tabular-nums">
                                                @if ($totalPerKode[$kode] > 0)
                                                    <button type="button" wire:click="pilihRekap('{{ $kode }}')"
                                                        class="font-medium text-ink hover:underline dark:text-gray-100">{{ $angka($totalPerKode[$kode]) }}</button>
                                                @else
                                                    <span class="text-muted-soft">0</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                                <tfoot class="font-semibold border-t-2 bg-surface-soft border-hairline dark:bg-gray-800 dark:border-gray-600">
                                    <tr>
                                        <td colspan="2" class="px-3 py-2 text-right text-ink dark:text-gray-100">Total</td>
                                        <td class="px-3 py-2 text-right tabular-nums text-ink dark:text-gray-100">
                                            <button type="button" wire:click="pilihRekap('')" class="hover:underline">{{ $angka($totalPeriode) }}</button>
                                        </td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    @endif
                </div>

                {{-- DAFTAR PASIEN --}}
                @php
                    $ringkasan = $this->ringkasanDaftar;
                    $daftar = $this->daftar;
                    $judulDaftar = ($filterKetKeluar === '' ? 'Semua Keterangan' : $this->labelKetKeluar($filterKetKeluar)) . ' · ' . $periodeLabel;
                @endphp
                <div class="mt-4 overflow-hidden border bg-canvas border-hairline rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                    <div class="flex flex-wrap items-baseline justify-between gap-2 px-4 py-3 border-b border-hairline dark:border-gray-700">
                        <h3 class="text-base font-semibold text-ink dark:text-gray-100">Daftar Pasien — {{ $judulDaftar }}</h3>
                        <p class="text-sm text-body dark:text-gray-300">
                            {{ $angka($ringkasan['pasien']) }} pasien · Total lama perawatan
                            <span class="font-semibold text-ink dark:text-gray-100">{{ $angka($ringkasan['lama_rawat']) }} hari</span>
                        </p>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="text-xs uppercase bg-surface-soft text-muted dark:bg-gray-800 dark:text-gray-400">
                                <tr>
                                    <th class="px-3 py-2 text-right">No</th>
                                    <th class="px-3 py-2 text-left">Tgl Masuk</th>
                                    <th class="px-3 py-2 text-left">Tgl Pulang</th>
                                    <th class="px-3 py-2 text-left">No. RM</th>
                                    <th class="px-3 py-2 text-left">Nama Pasien</th>
                                    <th class="px-3 py-2 text-center">L/P</th>
                                    <th class="px-3 py-2 text-left">Alamat</th>
                                    <th class="px-3 py-2 text-right">Usia</th>
                                    <th class="px-3 py-2 text-right">Lama Rawat</th>
                                    <th class="px-3 py-2 text-left">Ket. Keluar</th>
                                    <th class="px-3 py-2 text-left">Diagnosa</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-hairline dark:divide-gray-700">
                                @forelse ($daftar as $row)
                                    <tr class="align-top">
                                        <td class="px-3 py-1.5 text-right tabular-nums text-muted">{{ $daftar->firstItem() + $loop->index }}</td>
                                        <td class="px-3 py-1.5 whitespace-nowrap tabular-nums">{{ $row->tgl_masuk ?? '-' }}</td>
                                        <td class="px-3 py-1.5 whitespace-nowrap tabular-nums">{{ $row->tgl_pulang ?? '-' }}</td>
                                        <td class="px-3 py-1.5 font-mono whitespace-nowrap">{{ $row->reg_no }}</td>
                                        <td class="px-3 py-1.5 font-medium text-ink dark:text-gray-100">{{ $row->reg_name }}</td>
                                        <td class="px-3 py-1.5 text-center">{{ in_array($row->sex, ['L', 'P'], true) ? $row->sex : '-' }}</td>
                                        <td class="px-3 py-1.5 text-body dark:text-gray-300">{{ trim((string) $row->address) ?: '-' }}</td>
                                        <td class="px-3 py-1.5 text-right tabular-nums">{{ $row->usia !== null ? (int) $row->usia : '-' }}</td>
                                        <td class="px-3 py-1.5 text-right tabular-nums">{{ $row->lama_rawat !== null ? (int) $row->lama_rawat : '-' }}</td>
                                        <td class="px-3 py-1.5 whitespace-nowrap">
                                            @if ($row->kode_keluar === '-')
                                                <x-badge variant="warning">Belum diisi</x-badge>
                                            @else
                                                {{ trim((string) $row->out_desc) ?: 'Kode ' . $row->kode_keluar }}
                                            @endif
                                        </td>
                                        <td class="px-3 py-1.5 text-body dark:text-gray-300">
                                            @forelse ($row->diagnosa as $diagnosa)
                                                <div @class(['font-medium text-ink dark:text-gray-100' => $loop->first])>{{ $diagnosa }}</div>
                                            @empty
                                                <span class="text-muted-soft">Belum dikoding</span>
                                            @endforelse
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="11" class="px-6 py-10 text-center text-muted dark:text-gray-400">Tidak ada pasien pulang untuk saringan ini.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    @if ($daftar->hasPages())
                        <div class="px-4 py-3 border-t border-hairline dark:border-gray-700">
                            {{ $daftar->links() }}
                        </div>
                    @endif
                </div>

                <details class="mt-4 overflow-hidden border group rounded-2xl bg-blue-50 border-blue-200 dark:bg-blue-900/20 dark:border-blue-700">
                    <summary class="flex items-center gap-2 px-4 py-3 text-sm font-semibold transition-colors list-none cursor-pointer text-blue-900 hover:bg-blue-100 dark:text-blue-200 dark:hover:bg-blue-900/30">
                        <svg class="w-4 h-4 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                        Cara Hitung
                        <svg class="w-4 h-4 ml-auto text-blue-600 transition-transform group-open:rotate-180" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" /></svg>
                    </summary>
                    <p class="px-4 pb-4 text-sm text-blue-900 dark:text-blue-200">
                        Periode berdasarkan <strong>tanggal pulang</strong>; hanya pasien berstatus pulang (rawat inap batal
                    tidak dihitung). Keterangan keluar diambil dari isian Kasir Rawat Inap saat pasien dipulangkan.
                    Lama rawat = tanggal pulang − tanggal masuk (pulang di hari yang sama dihitung 1 hari). Usia dihitung
                    pada tanggal masuk. Diagnosa = ICD-10 yang dikoding di EMR Rawat Inap, urut sesuai
                    input (yang pertama ditebalkan); "Belum dikoding" = pasien belum punya diagnosa ICD-10.
                    </p>
                </details>
            @endif
        </div>
    </div>
</div>
