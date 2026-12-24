<?php
// resources/views/pages/transaksi/ugd/antrian-apotek-ugd/antrian-apotek-ugd.blade.php

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\WithPagination;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Session;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Txn\Ugd\JsonKunjunganUGDTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;

new class extends Component {
    use WithPagination, WithRenderVersioningTrait, JsonKunjunganUGDTrait;

    public array $renderVersions = [];
    protected array $renderAreas = ['antrian-apotek-toolbar'];

    // Filter dipersist per-tab (Session) supaya tak reset saat pindah tab di /transaksi/apotek.
    #[Session(key: 'apotek-ugd-searchKeyword')]
    public string $searchKeyword = '';
    #[Session(key: 'apotek-ugd-filterTanggal')]
    public string $filterTanggal = '';
    #[Session(key: 'apotek-ugd-filterTaskId7')]
    public string $filterTaskId7 = 'N'; // '' | 'Y' (sudah serah obat) | 'N' (belum, default)
    #[Session(key: 'apotek-ugd-filterKlaim')]
    public string $filterKlaim = ''; // '' | 'BPJS' | 'UMUM' — pakai klaim_status (JM dianggap BPJS)
    #[Session(key: 'apotek-ugd-filterDokter')]
    public string $filterDokter = '';
    #[Session(key: 'apotek-ugd-itemsPerPage')]
    public int $itemsPerPage = 10;
    public string $autoRefresh = 'Ya';

    public function mount(): void
    {
        $this->registerAreas($this->renderAreas);
        // Hanya default ke hari ini bila belum ada nilai tersimpan (Session) — jaga filter saat remount.
        $this->filterTanggal = $this->filterTanggal ?: Carbon::now()->format('d/m/Y');
    }

    public function updatedSearchKeyword(): void
    {
        $this->resetPage();
    }
    public function updatedFilterTanggal(): void
    {
        $this->resetPage();
    }
    public function updatedFilterDokter(): void
    {
        $this->resetPage();
        $this->incrementVersion('antrian-apotek-toolbar');
    }
    public function updatedFilterTaskId7(): void
    {
        $this->resetPage();
        $this->incrementVersion('antrian-apotek-toolbar');
    }
    public function updatedFilterKlaim(): void
    {
        $this->resetPage();
        $this->incrementVersion('antrian-apotek-toolbar');
    }
    public function updatedItemsPerPage(): void
    {
        $this->resetPage();
        $this->incrementVersion('antrian-apotek-toolbar');
    }

    public function resetFilters(): void
    {
        $this->reset(['searchKeyword', 'filterTaskId7', 'filterKlaim', 'filterDokter']);
        $this->filterTaskId7 = 'N';
        $this->filterTanggal = Carbon::now()->format('d/m/Y');
        $this->incrementVersion('antrian-apotek-toolbar');
        $this->resetPage();
    }

    public function openTelaah(int $hasEresep, string $rjNo): void
    {
        if (!$hasEresep) {
            $this->dispatch('toast', type: 'error', message: 'E-Resep tidak ditemukan untuk pasien ini.');
            return;
        }
        $this->dispatch('antrian-apotek.telaah-resep.open', rjNo: $rjNo);
    }

    /** Rekam medis kunjungan ini, baca saja (viewer + Cetak PDF, bukan form EMR). */
    #[Authorize('ugd.antrian-apotek.bukaRekamMedis')]
    public function openRekamMedis(string $rjNo): void
    {
        $this->dispatch('cetak-rekam-medis-ugd.open', rjNo: (int) $rjNo);
    }

    #[Authorize('ugd.antrian-apotek.bukaAdministrasi')]
    public function openAdministrasiPasien(string $rjNo): void
    {
        $this->dispatch('emr-ugd.administrasi.open', rjNo: $rjNo);
    }

    #[On('refresh-after-apotek.saved')]
    public function refreshAfterSaved(): void
    {
        $this->incrementVersion('antrian-apotek-toolbar');
        $this->resetPage();
    }

    private function dateRange(): array
    {
        try {
            $d = Carbon::createFromFormat('d/m/Y', trim($this->filterTanggal))->startOfDay();
        } catch (\Exception $e) {
            $d = now()->startOfDay();
        }
        return [$d, (clone $d)->endOfDay()];
    }

    #[Computed]
    public function rows()
    {
        [$start, $end] = $this->dateRange();

        // Kolom di sini = yang DITAMPILKAN daftar + yang dipakai filter/urut, tidak lebih.
        // CLOB JSON SENGAJA tetap ikut: filter taskId7 dan urutan antrean apotek (CITO,
        // noAntrian, taskId6) butuh NILAI dari JSON tiap baris, tak bisa disamakan dengan
        // aman lewat DBMS_LOB.INSTR. Tiap CLOB di-decode sekali saja (cache per rj_no).
        $query = DB::table('rstxn_ugdhdrs as h')
            ->join('rsmst_pasiens as p', 'p.reg_no', '=', 'h.reg_no')
            ->leftJoin('rsmst_doctors as d', 'd.dr_id', '=', 'h.dr_id')
            ->leftJoin('rsmst_klaimtypes as k', 'k.klaim_id', '=', 'h.klaim_id')
            ->select(['h.rj_no', DB::raw("to_char(h.rj_date,'dd/mm/yyyy hh24:mi') as rj_date_display"), 'h.reg_no', 'p.reg_name', 'p.sex', 'p.address', DB::raw("to_char(p.birth_date,'dd/mm/yyyy') as birth_date"), 'd.dr_name', 'h.klaim_id', 'h.shift', 'h.rj_status', 'h.vno_sep', 'k.klaim_desc', 'k.klaim_status'])
            ->whereBetween('h.rj_date', [$start, $end])
            ->where('h.klaim_id', '!=', 'KR');

        if ($this->filterDokter !== '') {
            $query->where('h.dr_id', $this->filterDokter);
        }

        // Filter Klaim BPJS / UMUM
        // BPJS = klaim_status='BPJS' (di rsmst_klaimtypes) ATAU klaim_id='JM' (JKN Mobile)
        // UMUM = bukan keduanya
        if ($this->filterKlaim === 'BPJS') {
            $query->where(function ($q) {
                $q->where('k.klaim_status', 'BPJS')->orWhere('h.klaim_id', 'JM');
            });
        } elseif ($this->filterKlaim === 'UMUM') {
            $query->where(function ($q) {
                $q->where(function ($w) {
                    $w->where('k.klaim_status', '!=', 'BPJS')->orWhereNull('k.klaim_status');
                })->where('h.klaim_id', '!=', 'JM');
            });
        }

        $search = trim($this->searchKeyword);
        if ($search !== '' && mb_strlen($search) >= 2) {
            $keyword = mb_strtoupper($search);
            $query->where(function ($subQuery) use ($keyword, $search) {
                if (ctype_digit($search)) {
                    $subQuery->orWhere('h.rj_no', 'like', "%{$search}%")->orWhere('h.reg_no', 'like', "%{$search}%");
                }
                $subQuery->orWhere(DB::raw('UPPER(p.reg_name)'), 'like', "%{$keyword}%")
                    ->orWhere(DB::raw('UPPER(h.reg_no)'), 'like', "%{$keyword}%")
                    ->orWhere(DB::raw('UPPER(d.dr_name)'), 'like', "%{$keyword}%");
                // Nomor panjang baru dicari mulai 7 karakter, supaya No RM / No transaksi tidak ikut cocok ke potongan nomor lain.
                if (mb_strlen($search) >= 7) {
                    $subQuery->orWhereRaw('UPPER(h.vno_sep) LIKE ?', ["%{$keyword}%"])
                        ->orWhereRaw('UPPER(h.nobooking) LIKE ?', ["%{$keyword}%"])
                        ->orWhere('p.nik_bpjs', 'like', "%{$keyword}%")
                        ->orWhere('p.nokartu_bpjs', 'like', "%{$keyword}%")
                        ->orWhere('p.no_jkn', 'like', "%{$keyword}%");
                }
            });
        }

        // Query besar TANPA CLOB (ORA-01555 saat kunjungan lain disimpan — kasus Pelayanan
        // RJ 2026-10-26). Filter & urutan antrean apotek butuh NILAI JSON tiap pasien
        // (CITO, noAntrian, jam taskId6/7), jadi JSON dibaca lewat statement terpisah per
        // potongan dan di-decode sekali; satu baris gagal tak menjatuhkan daftar.
        $all = $query->get();

        $jsonPerRjNo = array_map(fn($jsonRaw) => json_decode($jsonRaw ?: '{}', true) ?? [], $this->bacaJsonKunjunganUGD($all->pluck('rj_no')->all()));
        $jsonBaris = fn($row) => $jsonPerRjNo[$row->rj_no] ?? [];

        // Filter task_id7 (sudah serah obat / belum) — nested JSON, harus di PHP
        if ($this->filterTaskId7 !== '') {
            $wantHas = $this->filterTaskId7 === 'Y';
            $all = $all->filter(function ($row) use ($wantHas, $jsonBaris) {
                $json = $jsonBaris($row);
                $hasT7 = !empty($json['taskIdPelayanan']['taskId7']);
                return $wantHas ? $hasT7 : !$hasT7;
            });
        }

        // Sort 4-level:
        //   1. hasAntrian (0 = punya noAntrianApotek → atas, 1 = belum)
        //   2. noAntrian desc (terbesar dulu) — dalam group "ada antrian" (pakai -noAntrian)
        //   3. tanpaResep (0 = punya e-resep → atas, 1 = tanpa resep → bawah)
        //   4. taskId6 asc (timestamp resep dispatch ke apotek, FIFO; empty = last)
        // UGD tidak ada taskId5 (no "Keluar Poli" stage), jadi langsung taskId6.
        $sorted = $all
            ->sortBy(function ($row) use ($jsonBaris) {
                $json = $jsonBaris($row);
                $noAntrian = $json['noAntrianApotek']['noAntrian'] ?? 0;
                $hasAntrian = $noAntrian > 0 ? 0 : 1;

                // Tanpa resep (tidak ada e-resep biasa maupun racikan) → taruh di urutan bawah
                $tanpaResep = isset($json['eresep']) || isset($json['eresepRacikan']) ? 0 : 1;

                $taskId6 = $json['taskIdPelayanan']['taskId6'] ?? '';
                $taskId6Timestamp = $taskId6 !== '' ? strtotime(str_replace('/', '-', $taskId6)) : PHP_INT_MAX;

                // CITO (ditandai dokter di e-resep) → paling atas selama pasien masih antri (rj_status A)
                $citoAktif = ($json['eresepCito'] ?? '0') === '1' && ($row->rj_status ?? '') === 'A' ? 0 : 1;

                return [$citoAktif, $hasAntrian, -$noAntrian, $tanpaResep, $taskId6Timestamp];
            })
            ->values();

        $page = $this->getPage();
        $perPage = $this->itemsPerPage;
        $total = $sorted->count();
        $items = $sorted->slice(($page - 1) * $perPage, $perPage)->values();

        $paginator = new \Illuminate\Pagination\LengthAwarePaginator($items, $total, $perPage, $page, ['path' => \Illuminate\Pagination\Paginator::resolveCurrentPath()]);

        $paginator->getCollection()->transform(function ($row) use ($jsonBaris) {
            $json = $jsonBaris($row);

            $row->no_antrian_apotek = $json['noAntrianApotek']['noAntrian'] ?? 0;
            $row->has_eresep = isset($json['eresep']) ? 1 : 0;
            $row->has_eresep_racikan = isset($json['eresepRacikan']) ? 1 : 0;
            $row->eresep_count = $row->has_eresep + $row->has_eresep_racikan;
            $row->cito = ($json['eresepCito'] ?? '0') === '1';
            $row->cito_aktif = $row->cito && ($row->rj_status ?? '') === 'A';

            $row->telaah_resep_done = isset($json['telaahResep']['penanggungJawab']) && !empty($json['telaahResep']['penanggungJawab']);
            $row->telaah_obat_done = isset($json['telaahObat']['penanggungJawab']) && !empty($json['telaahObat']['penanggungJawab']);
            $row->telaah_resep_ttd = $json['telaahResep']['penanggungJawab']['userLog'] ?? null;
            $row->telaah_obat_ttd = $json['telaahObat']['penanggungJawab']['userLog'] ?? null;

            $row->task_id6 = preg_replace('/:\d{2}$/', '', $json['taskIdPelayanan']['taskId6'] ?? '') ?: null;
            $row->task_id7 = preg_replace('/:\d{2}$/', '', $json['taskIdPelayanan']['taskId7'] ?? '') ?: null;

            $row->status_resep = $json['statusResep']['status'] ?? null;
            $row->status_resep_label = match ($row->status_resep) {
                'DITUNGGU' => 'Ditunggu',
                'DITINGGAL' => 'Ditinggal',
                default => '-',
            };
            $row->status_resep_color = match ($row->status_resep) {
                'DITUNGGU' => 'success',
                'DITINGGAL' => 'warning',
                default => 'alternative',
            };

            $row->admin_user = isset($json['AdministrasiRj']) ? $json['AdministrasiRj']['userLog'] ?? '✔' : '-';

            $statusMap = ['A' => 'Antrian', 'L' => 'Selesai', 'F' => 'Batal', 'I' => 'Transfer Inap'];
            $statusVariant = ['A' => 'warning', 'L' => 'success', 'F' => 'danger', 'I' => 'brand'];
            $row->status_text = $statusMap[$row->rj_status] ?? '-';
            $row->status_variant = $statusVariant[$row->rj_status] ?? 'gray';

            return $row;
        });

        return $paginator;
    }

    #[Computed]
    public function dokterList()
    {
        [$start, $end] = $this->dateRange();

        return DB::table('rstxn_ugdhdrs')
            ->join('rsmst_doctors', 'rsmst_doctors.dr_id', '=', 'rstxn_ugdhdrs.dr_id')
            ->select('rstxn_ugdhdrs.dr_id', DB::raw('MAX(rsmst_doctors.dr_name) as dr_name'), DB::raw('COUNT(DISTINCT rstxn_ugdhdrs.rj_no) as total_pasien'))
            ->whereBetween('rstxn_ugdhdrs.rj_date', [$start, $end])
            ->where('rstxn_ugdhdrs.klaim_id', '!=', 'KR')
            ->groupBy('rstxn_ugdhdrs.dr_id')
            ->orderBy('dr_name')
            ->get();
    }

    public function cetakEresep(string $rjNo): void
    {
        $this->dispatch('cetak-eresep-ugd.open', rjNo: $rjNo);
    }

    /* Auto-Print Etiket pasien (silent) via sirus-print-agent — sama dengan Print Etiket di modal pendaftaran RJ;
       trigger sibling <cetak-etiket-auto> lewat event global ke printer "etiket". */
    public function autoPrintEtiket(string $regNo): void
    {
        if (trim($regNo) === '') {
            $this->dispatch('toast', type: 'error', message: 'No. RM pasien kosong.');
            return;
        }
        $this->dispatch('cetak-etiket-auto.print', regNo: $regNo);
    }
};
?>

<div>
    <x-page-title
        title="Antrian Apotek UGD"
        subtitle="Telaah Resep & Pelayanan Kefarmasian Unit Gawat Darurat" />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-2 pb-6">

            {{-- TOOLBAR --}}
            <div
                class="sticky z-30 px-4 py-2.5 bg-surface-soft border-b border-hairline top-20 dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-end gap-3"
                    wire:key="{{ $this->renderKey('antrian-apotek-toolbar', []) }}">

                    <div class="w-full sm:flex-1">
                        <x-input-label value="Pencarian" class="sr-only" />
                        <div class="relative mt-1">
                            <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                                <svg class="w-4 h-4 text-muted" fill="none" stroke="currentColor"
                                    viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                </svg>
                            </div>
                            <x-text-input wire:model.live.debounce.300ms="searchKeyword" class="block w-full pl-10"
                                placeholder="Cari No UGD / No RM / Nama / NIK / No BPJS / No SEP / No Booking / Dokter..." />
                        </div>
                    </div>

                    <div class="w-full sm:w-auto">
                        <x-input-label value="Tanggal" />
                        <div class="relative mt-1">
                            <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                                <svg class="w-4 h-4 text-muted" fill="none" stroke="currentColor"
                                    viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                </svg>
                            </div>
                            <x-text-input type="text" wire:model.live="filterTanggal"
                                class="block w-full pl-10 sm:w-40" placeholder="dd/mm/yyyy" />
                        </div>
                    </div>

                    {{-- OBAT DISERAHKAN (task_id7) --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Obat Diserahkan" />
                        <x-select-input wire:model.live="filterTaskId7" class="w-full mt-1 sm:w-48">
                            <option value="">Semua</option>
                            <option value="N">Belum Diserahkan</option>
                            <option value="Y">Sudah Diserahkan</option>
                        </x-select-input>
                    </div>

                    <div class="w-full sm:w-auto">
                        <x-input-label value="Dokter" />
                        <x-select-input wire:model.live="filterDokter" class="w-full mt-1 sm:w-48">
                            <option value="">Semua Dokter</option>
                            @foreach ($this->dokterList as $dokter)
                                <option value="{{ $dokter->dr_id }}">
                                    {{ $dokter->dr_name }} ({{ $dokter->total_pasien }})
                                </option>
                            @endforeach
                        </x-select-input>
                    </div>

                    {{-- KLAIM — BPJS / UMUM --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Klaim" />
                        <x-select-input wire:model.live="filterKlaim" class="w-full mt-1 sm:w-32">
                            <option value="">Semua</option>
                            <option value="BPJS">BPJS</option>
                            <option value="UMUM">UMUM</option>
                        </x-select-input>
                    </div>

                    <div class="w-full sm:w-auto">
                        <x-input-label value="Auto Refresh" />
                        <x-select-input wire:model.live="autoRefresh" class="w-full mt-1 sm:w-28">
                            <option value="Ya">Ya (30s)</option>
                            <option value="Tidak">Tidak</option>
                        </x-select-input>
                    </div>

                    {{-- PER HALAMAN --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Per Halaman" />
                        <x-select-input wire:model.live="itemsPerPage" class="w-full mt-1 sm:w-24">
                            <option value="5">5</option>
                            <option value="10">10</option>
                            <option value="15">15</option>
                            <option value="20">20</option>
                            <option value="50">50</option>
                        </x-select-input>
                    </div>

                    {{-- Refresh + Reset standar (komponen, seragam daftar-ugd/antrian-kasir) --}}
                    <x-toolbar-refresh-reset class="ml-auto" />

                </div>
                <div class="mt-1 text-sm text-muted">
                    Data Terakhir: {{ now()->format('d/m/Y H:i:s') }}
                </div>
            </div>

            {{-- AUTO REFRESH WRAPPER --}}
            @if ($autoRefresh === 'Ya')
                <div wire:poll.30s class="mt-4 flex flex-col flex-1 min-h-0">
                @else
                    <div class="mt-4 flex flex-col flex-1 min-h-0">
            @endif

            {{-- TABLE --}}
            <div class="flex flex-col flex-1 min-h-0 bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                    <table class="min-w-full text-base -mt-2 border-separate border-spacing-y-2">

                        <thead class="sticky top-0 z-10 [&_th]:bg-surface-card dark:[&_th]:bg-gray-800">
                            <tr
                                class="text-sm font-semibold tracking-wide text-left text-muted uppercase dark:text-gray-300">
                                <th class="px-4 py-3">Antrian &amp; Pasien</th>
                                <th class="px-4 py-3">Dokter</th>
                                <th class="px-4 py-3">Status Layanan</th>
                                <th class="px-4 py-3">Waktu Apotek</th>
                                <th class="px-4 py-3 text-center">Aksi</th>
                            </tr>
                        </thead>

                        <tbody>
                            @forelse ($this->rows as $row)
                                <tr
                                    wire:key="antrian-apotek-ugd-row-{{ $row->rj_no }}"
                                    class="transition rounded-2xl shadow-sm ring-1 ring-hairline dark:ring-gray-700 hover:shadow-md
                                    {{ $row->cito_aktif
                                        ? 'bg-red-50 dark:bg-red-900/10 border-l-4 border-l-red-500 hover:bg-red-100 dark:hover:bg-red-900/20'
                                        : 'bg-canvas dark:bg-gray-900 hover:bg-surface-soft dark:hover:bg-gray-800 ' . ($row->no_antrian_apotek > 0 ? 'border-l-4 border-l-emerald-500' : '') }}">

                                    {{-- ANTRIAN & PASIEN — tile nomor antrian apotek (pola sama dgn RJ/RI;
                                         sebelumnya UGD tidak menampilkan nomor sama sekali padahal sudah dihitung) --}}
                                    <td class="px-4 py-5 align-top">
                                        <div class="flex items-start gap-3">
                                            {{-- Nomor antrian apotek --}}
                                            <div
                                                class="flex flex-col items-center justify-center w-16 h-16 rounded-xl
                                                {{ $row->no_antrian_apotek > 0
                                                    ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300'
                                                    : 'bg-surface-soft text-muted-soft dark:bg-gray-700' }}">
                                                <span class="text-2xl font-bold leading-none">
                                                    {{ $row->no_antrian_apotek ?: '-' }}
                                                </span>
                                                <span class="text-[10px] font-medium mt-0.5 text-center leading-tight">
                                                    {{ $row->no_antrian_apotek > 0 ? 'apotek' : 'belum' }}
                                                </span>
                                            </div>

                                            <div class="space-y-1 min-w-0">
                                                <x-list.identitas-pasien :regNo="$row->reg_no" :nama="$row->reg_name"
                                                    :sex="$row->sex" :tglLahir="$row->birth_date"
                                                    :alamat="$row->address" :collapseUmur="false">
                                                    {{-- Badge jenis resep DIHAPUS: menduplikasi badge "Racikan"
                                                         di kolom Status Layanan (sebelah E-Resep), yang lebih tepat
                                                         karena hanya muncul saat memang ada resep racikan. --}}
                                                </x-list.identitas-pasien>
                                            </div>
                                        </div>
                                    </td>

                                    {{-- DOKTER --}}
                                    <td class="px-4 py-5 space-y-1 align-top">
                                        <div class="text-sm font-semibold text-success dark:text-success">
                                            {{ $row->dr_name ?? '-' }}
                                        </div>
                                        {{-- Susunan menirukan tab RJ: badge klaim satu baris,
                                             SEP turun ke baris sendiri. Sebelumnya keduanya
                                             dijejalkan dalam satu baris flex — nomor SEP yang
                                             panjang memaksa kolom melebar ke samping, sehingga
                                             komposisi lebar kolom tab UGD tidak sama dengan RJ. --}}
                                        <div class="flex flex-wrap items-center gap-1">
                                            <x-list.klaim-badge :status="$row->klaim_status" :desc="$row->klaim_desc" :id="$row->klaim_id" />
                                        </div>
                                        <x-list.sep-spri :sep="$row->vno_sep" />
                                        <div class="text-sm text-muted dark:text-gray-500">
                                            No UGD: {{ $row->rj_no }}
                                        </div>
                                    </td>

                                    {{-- STATUS LAYANAN --}}
                                    <td class="px-4 py-5 space-y-2 align-top">
                                        <div class="text-sm text-muted dark:text-gray-400 whitespace-nowrap">
                                            {{ $row->rj_date_display }} | Shift {{ $row->shift ?? '-' }}
                                        </div>
                                        <x-badge :variant="$row->status_variant">{{ $row->status_text }}</x-badge>
                                        <div class="flex gap-1.5">
                                            @if ($row->eresep_count)
                                                <span
                                                    class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-medium bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300">
                                                    <svg class="w-3 h-3" fill="currentColor" viewBox="0 0 20 20">
                                                        <path fill-rule="evenodd"
                                                            d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z"
                                                            clip-rule="evenodd" />
                                                    </svg>
                                                    E-Resep
                                                </span>
                                            @else
                                                <span
                                                    class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium bg-red-100 text-red-600 dark:bg-red-900/30 dark:text-red-400">
                                                    Tanpa Resep
                                                </span>
                                            @endif
                                            @if ($row->has_eresep_racikan)
                                                <span
                                                    class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300">
                                                    Racikan
                                                </span>
                                            @endif
                                            @if ($row->cito)
                                                <x-badge variant="danger" class="font-bold" title="Ditandai CITO oleh dokter — dahulukan">CITO</x-badge>
                                            @endif
                                        </div>
                                        @if ($row->status_resep)
                                            <x-badge :variant="$row->status_resep_color">{{ $row->status_resep_label }}</x-badge>
                                        @endif
                                        <div class="space-y-1 text-sm">
                                            <div class="flex items-center gap-1.5">
                                                <span
                                                    class="w-2 h-2 rounded-full {{ $row->telaah_resep_done ? 'bg-emerald-500' : 'bg-gray-300' }}"></span>
                                                <span
                                                    class="{{ $row->telaah_resep_done ? 'text-success dark:text-success' : 'text-muted' }}">
                                                    Telaah Resep
                                                    @if ($row->telaah_resep_ttd)
                                                        &mdash; {{ $row->telaah_resep_ttd }}
                                                    @endif
                                                </span>
                                            </div>
                                            <div class="flex items-center gap-1.5">
                                                <span
                                                    class="w-2 h-2 rounded-full {{ $row->telaah_obat_done ? 'bg-emerald-500' : 'bg-gray-300' }}"></span>
                                                <span
                                                    class="{{ $row->telaah_obat_done ? 'text-success dark:text-success' : 'text-muted' }}">
                                                    Telaah Obat
                                                    @if ($row->telaah_obat_ttd)
                                                        &mdash; {{ $row->telaah_obat_ttd }}
                                                    @endif
                                                </span>
                                            </div>
                                        </div>
                                    </td>

                                    {{-- WAKTU APOTEK --}}
                                    <td class="px-4 py-5 space-y-2 align-top">
                                        <div class="text-sm space-y-1">
                                            @php
                                                $rjLabel = match ($row->rj_status) {
                                                    'A' => 'Belum Bayar',
                                                    'L' => 'Selesai Pembayaran',
                                                    'I' => 'Transfer Inap',
                                                    'F' => 'Batal',
                                                    default => null,
                                                };
                                                $rjTextColor = match ($row->rj_status) {
                                                    'A' => 'text-amber-600 dark:text-amber-400',
                                                    'L' => 'text-success dark:text-success',
                                                    'I' => 'text-blue-600 dark:text-blue-400',
                                                    'F' => 'text-red-600 dark:text-red-400',
                                                    default => 'text-muted-soft',
                                                };
                                            @endphp
                                            @if ($rjLabel)
                                                <div class="text-sm text-muted dark:text-gray-500">
                                                    Kasir:
                                                    <span class="font-medium {{ $rjTextColor }}">{{ $rjLabel }}</span>
                                                </div>
                                            @endif
                                            <div class="flex items-center gap-1.5">
                                                <span
                                                    class="w-2 h-2 rounded-full {{ $row->task_id6 ? 'bg-emerald-500' : 'bg-gray-300' }}"></span>
                                                <span class="text-muted dark:text-gray-400 whitespace-nowrap">
                                                    Masuk Apotek: <span
                                                        class="font-medium">{{ $row->task_id6 ?? '—' }}</span>
                                                </span>
                                            </div>
                                            <div class="flex items-center gap-1.5">
                                                <span
                                                    class="w-2 h-2 rounded-full {{ $row->task_id7 ? 'bg-violet-500' : 'bg-gray-300' }}"></span>
                                                <span class="text-muted dark:text-gray-400 whitespace-nowrap">
                                                    Keluar Apotek: <span
                                                        class="font-medium">{{ $row->task_id7 ?? '—' }}</span>
                                                </span>
                                            </div>
                                        </div>
                                        <div class="text-sm text-muted dark:text-gray-500">
                                            Administrasi:
                                            <span
                                                class="font-medium {{ $row->admin_user !== '-' ? 'text-success dark:text-success' : 'text-muted-soft' }}">
                                                {{ $row->admin_user }}
                                            </span>
                                        </div>
                                    </td>

                                    {{-- AKSI --}}
                                    <td class="px-4 py-5 align-top">
                                        @if ($row->status_text === 'Batal')
                                            {{-- Batal: actions tidak diakses, konfirmasi ke Pendaftaran --}}
                                            <div class="flex flex-col items-center gap-2 p-3 text-center border border-red-200 rounded-lg bg-red-50 dark:bg-red-900/10 dark:border-red-800">
                                                <div class="text-red-500 dark:text-red-400">
                                                    <svg class="w-8 h-8 mx-auto" fill="none" stroke="currentColor"
                                                        viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round"
                                                            stroke-width="1.5"
                                                            d="M12 9v2m0 4h.01M5.07 19h13.86c1.54 0 2.5-1.67 1.73-3L13.73 4a2 2 0 00-3.46 0L3.34 16c-.77 1.33.19 3 1.73 3z" />
                                                    </svg>
                                                </div>
                                                <span class="text-sm font-semibold text-red-600 dark:text-red-400">
                                                    Pasien Batal
                                                </span>
                                                <span class="text-sm text-muted dark:text-gray-400">
                                                    Konfirmasi ke<br>Pendaftaran
                                                </span>
                                            </div>
                                        @else
                                        <div class="flex flex-col gap-2">

                                            {{-- Row 1: [grid T6 T7] | [Telaah] --}}
                                            <div class="grid grid-cols-2 gap-2">
                                                {{-- Group T6+T7 (sub-grid 2 kolom) --}}
                                                <div class="grid grid-cols-2 gap-1">
                                                    @can('ugd.antrian-apotek.taskIdApotek')
                                                    {{-- Tombol di sini; logika di komponen host task-id-apotek-actions (mount 1×).
                                                         wire:click="$dispatch(...)" = aksi Livewire (BUKAN Alpine) → host tangkap
                                                         via #[On]. Nol komponen Livewire per baris. Redup dari $row->task_id6/7. --}}
                                                    <x-success-button type="button"
                                                        wire:click="$dispatch('task-id-apotek-proses-ugd', { rjNo: {{ $row->rj_no }}, aksi: '6' })"
                                                        class="!px-4 !py-2 text-sm {{ $row->task_id6 ? '!opacity-60' : '' }}"
                                                        title="{{ $row->task_id6 ? 'Sudah dijalankan, klik untuk update' : 'Klik untuk mencatat TaskId6 (Masuk Apotek)' }}">
                                                        <x-ikon nama="kirim" />
                                                        TaskId6
                                                    </x-success-button>

                                                    <x-primary-button type="button"
                                                        wire:click="$dispatch('task-id-apotek-proses-ugd', { rjNo: {{ $row->rj_no }}, aksi: '7' })"
                                                        class="!px-4 !py-2 text-sm {{ $row->task_id7 ? '!opacity-60' : '' }}"
                                                        title="{{ $row->task_id7 ? 'Sudah dijalankan, klik untuk update' : 'Klik untuk mencatat TaskId7 (Keluar Apotek)' }}">
                                                        <x-ikon nama="kirim" />
                                                        TaskId7
                                                    </x-primary-button>
                                                    @endcan
                                                </div>

                                                {{-- Telaah --}}
                                                @if ($row->telaah_resep_done && $row->telaah_obat_done)
                                                    <x-secondary-button
                                                        wire:click="openTelaah({{ $row->eresep_count }}, '{{ $row->rj_no }}')"
                                                        class="text-sm whitespace-nowrap justify-center !opacity-60"
                                                        title="Telaah Resep & Obat sudah ditelaah, klik untuk lihat detail">
                                                        <x-ikon nama="setujui" ukuran="w-3.5 h-3.5" class="mr-1" />
                                                        Telaah Resep &amp; Obat ✓
                                                    </x-secondary-button>
                                                @else
                                                    <x-secondary-button
                                                        wire:click="openTelaah({{ $row->eresep_count }}, '{{ $row->rj_no }}')"
                                                        class="text-sm whitespace-nowrap justify-center !bg-teal-600 !text-white !border-teal-700 hover:!bg-teal-700 dark:!bg-teal-600 dark:!text-white dark:!border-teal-700 dark:hover:!bg-teal-700">
                                                        <x-ikon nama="setujui" ukuran="w-3.5 h-3.5" class="mr-1" />
                                                        Telaah Resep &amp; Obat
                                                    </x-secondary-button>
                                                @endif
                                            </div>

                                            {{-- Row 2: Cetak E-Resep | Administrasi (grid sejajar) --}}
                                            <div class="grid grid-cols-2 gap-2">
                                                @if ($row->has_eresep || $row->has_eresep_racikan)
                                                    <x-cetak-button wire:click="cetakEresep('{{ $row->rj_no }}')" label="Cetak E-Resep" />
                                                @else
                                                    <div></div>
                                                @endif

                                                @can('ugd.antrian-apotek.bukaAdministrasi')
                                                    <x-secondary-button
                                                        wire:click="openAdministrasiPasien('{{ $row->rj_no }}')"
                                                        class="text-sm whitespace-nowrap justify-center !bg-purple-600 !text-white !border-purple-700 hover:!bg-purple-700 dark:!bg-purple-600 dark:!text-white dark:!border-purple-700 dark:hover:!bg-purple-700">
                                                        <x-ikon nama="pembayaran" ukuran="w-3.5 h-3.5" class="mr-1" />
                                                        Administrasi
                                                    </x-secondary-button>
                                                @endcan

                                                {{-- Print Etiket pasien via sirus-print-agent (silent, langsung ke printer "etiket") — sama dgn modal pendaftaran RJ --}}
                                                <x-secondary-button type="button" wire:click="autoPrintEtiket('{{ $row->reg_no }}')"
                                                    wire:loading.attr="disabled" wire:target="autoPrintEtiket('{{ $row->reg_no }}')"
                                                    class="text-sm whitespace-nowrap justify-center"
                                                    title="Cetak langsung (silent) via local print agent ke printer 'etiket'">
                                                    <span wire:loading.remove wire:target="autoPrintEtiket('{{ $row->reg_no }}')"
                                                        class="flex items-center gap-1">
                                                        <x-ikon nama="cetak" />
                                                        Print Etiket
                                                    </span>
                                                    <span wire:loading wire:target="autoPrintEtiket('{{ $row->reg_no }}')"
                                                        class="flex items-center gap-1">
                                                        <x-loading />
                                                        Mencetak...
                                                    </span>
                                                </x-secondary-button>

                                                {{-- Rekam Medis kunjungan ini — baca saja --}}
                                                @can('ugd.antrian-apotek.bukaRekamMedis')
                                                    <x-secondary-button type="button" wire:click="openRekamMedis('{{ $row->rj_no }}')"
                                                        wire:loading.attr="disabled" wire:target="openRekamMedis('{{ $row->rj_no }}')"
                                                        class="text-sm whitespace-nowrap justify-center"
                                                        title="Lihat rekam medis pasien (baca saja)">
                                                        <span wire:loading.remove wire:target="openRekamMedis('{{ $row->rj_no }}')"
                                                            class="flex items-center gap-1">
                                                            <x-ikon nama="lihat" />
                                                            Rekam Medis
                                                        </span>
                                                        <span wire:loading wire:target="openRekamMedis('{{ $row->rj_no }}')"
                                                            class="flex items-center gap-1">
                                                            <x-loading />
                                                            Memuat...
                                                        </span>
                                                    </x-secondary-button>
                                                @endcan

                                                {{-- Kelengkapan EMR (tab Medis + Pendaftaran & Administrasi) — apoteker termasuk PPA:
                                                     alergi/diagnosa/BB untuk telaah, status resep & obat di tagihan. --}}
                                                <x-secondary-button type="button"
                                                    x-on:click.stop="$dispatch('open-info-kelengkapan-emr-ugd', { rjNo: {{ $row->rj_no }} })"
                                                    class="text-sm whitespace-nowrap justify-center"
                                                    title="Lihat kelengkapan & isi EMR serta administrasi kunjungan">
                                                    <span class="flex items-center gap-1">
                                                        <x-ikon nama="setujui" />
                                                        Kelengkapan EMR
                                                    </span>
                                                </x-secondary-button>
                                            </div>

                                        </div>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5"
                                        class="px-6 py-16 text-center text-muted dark:text-gray-400">
                                        <div class="flex flex-col items-center gap-2">
                                            <svg class="w-10 h-10 text-gray-300" fill="none" stroke="currentColor"
                                                viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round"
                                                    stroke-width="1.5"
                                                    d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2" />
                                            </svg>
                                            <span>Tidak ada data antrian apotek UGD</span>
                                        </div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>

                    <livewire:pages::components.rekam-medis.ugd.cetak-eresep.cetak-eresep
                        wire:key="cetak-eresep-ugd" />

        {{-- Auto-print etiket pasien via print agent (listen 'cetak-etiket-auto.print') --}}
        <livewire:pages::components.rekam-medis.etiket.cetak-etiket-auto wire:key="cetak-etiket-auto-apotek-ugd" />
                </div>

                <div
                    class="sticky bottom-0 z-10 px-4 py-4 bg-canvas border-t border-hairline rounded-b-2xl dark:bg-gray-900 dark:border-gray-700">
                    {{ $this->rows->links() }}
                </div>
            </div>

        </div>{{-- end auto-refresh wrapper --}}

        {{-- Host aksi Task ID apotek (berisi fungsi) — mount 1×. Tombol tiap baris
             dispatch 'task-id-apotek-proses-ugd' ke sini via wire:click. --}}
        <livewire:pages::transaksi.ugd.task-id-pelayanan.task-id-apotek-actions
            wire:key="task-id-apotek-actions-ugd-host" />

        <livewire:pages::transaksi.ugd.antrian-apotek-ugd.antrian-apotek-ugd-actions
            wire:key="antrian-apotek-ugd-actions" />

        {{-- Viewer Rekam Medis baca saja (listen 'cetak-rekam-medis-ugd.open') --}}
        @can('ugd.antrian-apotek.bukaRekamMedis')
            <livewire:pages::components.rekam-medis.ugd.cetak-rekam-medis.cetak-rekam-medis-open
                wire:key="antrian-apotek-ugd-lihat-rekam-medis" />
        @endcan

        {{-- Modal Kelengkapan EMR UGD (listen 'open-info-kelengkapan-emr-ugd') — sama dengan Daftar & Pelayanan UGD. --}}
        <livewire:pages::transaksi.ugd.daftar-ugd.info-kelengkapan-emr wire:key="info-kelengkapan-emr-ugd" />

        <livewire:pages::transaksi.ugd.emr-ugd.log-aktivitas.log-aktivitas-ugd wire:key="log-aktivitas-ugd" />
        <livewire:pages::transaksi.ugd.administrasi-ugd.administrasi-ugd wire:key="administrasi-ugd-actions" />

    </div>
</div>
</div>
