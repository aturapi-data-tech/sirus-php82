<?php

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\WithPagination;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Session;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Support\OracleLob;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;

new class extends Component {
    use WithPagination, WithRenderVersioningTrait;

    public array $renderVersions = [];
    protected array $renderAreas = ['ri-resep-antrian-toolbar'];

    /* -------------------------
     | Filter & Pagination state
     * ------------------------- */
    // Filter dipersist per-tab (Session) supaya tak reset saat pindah tab di /transaksi/apotek.
    #[Session(key: 'apotek-ri-searchKeyword')]
    public string $searchKeyword = '';
    #[Session(key: 'apotek-ri-filterTanggal')]
    public string $filterTanggal = '';
    #[Session(key: 'apotek-ri-filterKlaim')]
    public string $filterKlaim = ''; // '' | 'BPJS' | 'UMUM' — pakai klaim_status (JM dianggap BPJS)
    #[Session(key: 'apotek-ri-filterDokter')]
    public string $filterDokter = '';
    #[Session(key: 'apotek-ri-itemsPerPage')]
    public int $itemsPerPage = 10;
    public string $autoRefresh = 'Ya';

    public function mount(): void
    {
        $this->registerAreas($this->renderAreas);
        // Hanya default ke hari ini bila belum ada nilai tersimpan (Session) — jaga filter saat remount.
        $this->filterTanggal = $this->filterTanggal ?: Carbon::now()->format('d/m/Y');
    }

    /* -------------------------
     | Updated hooks
     * ------------------------- */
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
        $this->incrementVersion('ri-resep-antrian-toolbar');
    }

    public function updatedFilterKlaim(): void
    {
        $this->resetPage();
        $this->incrementVersion('ri-resep-antrian-toolbar');
    }

    public function updatedItemsPerPage(): void
    {
        $this->resetPage();
        $this->incrementVersion('ri-resep-antrian-toolbar');
    }

    public function resetFilters(): void
    {
        $this->reset(['searchKeyword', 'filterKlaim', 'filterDokter']);
        $this->filterTanggal = Carbon::now()->format('d/m/Y');
        $this->incrementVersion('ri-resep-antrian-toolbar');
        $this->resetPage();
    }

    /* -------------------------
     | Dispatch ke child actions
     * ------------------------- */
    public function openTelaah(int $slsNo): void
    {
        $this->dispatch('ri-resep-antrian.telaah.open', slsNo: $slsNo);
    }

    #[Authorize('ri-resep.antrian.tambah')]
    public function openResepManual(): void
    {
        $this->dispatch('ri-resep-manual.open');
    }

    /** Rekam medis kunjungan ini, baca saja (viewer + Cetak PDF, bukan form EMR). */
    #[Authorize('ri-resep.antrian.bukaRekamMedis')]
    public function openRekamMedis(int $riHdrNo): void
    {
        $this->dispatch('cetak-rekam-medis-ri.open', riHdrNo: $riHdrNo);
    }

    #[Authorize('ri-resep.antrian.bukaAdministrasi')]
    public function openAdministrasi(int $slsNo, ?string $tab = null): void
    {
        $this->dispatch('ri-resep-administrasi.open', slsNo: $slsNo, tab: $tab);
    }

    /* -------------------------
     | Refresh setelah child save
     * ------------------------- */
    #[On('ri-resep-refresh-after-antrian.saved')]
    public function refreshAfterSaved(): void
    {
        $this->incrementVersion('ri-resep-antrian-toolbar');
        $this->resetPage();
    }

    #[On('refresh-after-kasir-ri.saved')]
    public function refreshAfterKasirSaved(): void
    {
        $this->incrementVersion('ri-resep-antrian-toolbar');
        $this->resetPage();
    }

    /* -------------------------
     | Date range helper
     * ------------------------- */
    private function dateRange(): array
    {
        try {
            $d = Carbon::createFromFormat('d/m/Y', trim($this->filterTanggal))->startOfDay();
        } catch (\Exception $e) {
            $d = now()->startOfDay();
        }
        return [$d, (clone $d)->endOfDay()];
    }

    /* -------------------------
     | Computed: main query
     * ------------------------- */
    #[Computed]
    public function rows()
    {
        [$start, $end] = $this->dateRange();

        $query = DB::table('imtxn_slshdrs as s')
            ->join('rsmst_pasiens as p', 'p.reg_no', '=', 's.reg_no')
            ->leftJoin('rsmst_doctors as d', 'd.dr_id', '=', 's.dr_id')
            ->join('rstxn_rihdrs as r', 'r.rihdr_no', '=', 's.rihdr_no')
            ->leftJoin('rsmst_klaimtypes as k', 'k.klaim_id', '=', 'r.klaim_id')
            ->select(['s.sls_no', DB::raw("to_char(s.sls_date,'dd/mm/yyyy hh24:mi') as sls_date_display"), 's.status', 's.rihdr_no', 's.reg_no', 'p.reg_name', 'p.sex', 'p.address', DB::raw("to_char(p.birth_date,'dd/mm/yyyy') as birth_date"), 's.no_antrian', 's.dr_id', 'd.dr_name', 's.shift', 'r.ri_status', 'r.klaim_id', 'k.klaim_desc', 'k.klaim_status', 'r.vno_sep', DB::raw("to_char(s.waktu_masuk_pelayanan,'dd/mm/yyyy hh24:mi') as waktu_masuk"), DB::raw("to_char(s.waktu_selesai_pelayanan,'dd/mm/yyyy hh24:mi') as waktu_selesai")])
            ->whereNotNull('s.rihdr_no')
            ->whereBetween('s.sls_date', [$start, $end]);

        if ($this->filterDokter !== '') {
            $query->where('s.dr_id', $this->filterDokter);
        }

        // Filter Klaim BPJS / UMUM (klaim diambil dari header RI: r.klaim_id)
        // BPJS = klaim_status='BPJS' (di rsmst_klaimtypes) ATAU klaim_id='JM' (JKN Mobile)
        // UMUM = bukan keduanya
        if ($this->filterKlaim === 'BPJS') {
            $query->where(function ($q) {
                $q->where('k.klaim_status', 'BPJS')->orWhere('r.klaim_id', 'JM');
            });
        } elseif ($this->filterKlaim === 'UMUM') {
            $query->where(function ($q) {
                $q->where(function ($w) {
                    $w->where('k.klaim_status', '!=', 'BPJS')->orWhereNull('k.klaim_status');
                })->where('r.klaim_id', '!=', 'JM');
            });
        }

        $search = trim($this->searchKeyword);
        if ($search !== '' && mb_strlen($search) >= 2) {
            $keyword = mb_strtoupper($search);
            $query->where(function ($subQuery) use ($keyword, $search) {
                if (ctype_digit($search)) {
                    $subQuery->orWhere('s.sls_no', 'like', "%{$search}%")->orWhere('s.reg_no', 'like', "%{$search}%");
                }
                $subQuery->orWhere(DB::raw('upper(p.reg_name)'), 'like', "%{$keyword}%")
                    ->orWhere(DB::raw('upper(s.reg_no)'), 'like', "%{$keyword}%")
                    ->orWhere(DB::raw('upper(d.dr_name)'), 'like', "%{$keyword}%");
                // Nomor panjang baru dicari mulai 7 karakter, supaya No RM / No transaksi tidak ikut cocok ke potongan nomor lain.
                if (mb_strlen($search) >= 7) {
                    $subQuery->orWhereRaw('UPPER((SELECT induk.vno_sep FROM rstxn_rihdrs induk WHERE induk.rihdr_no = s.rihdr_no)) LIKE ?', ["%{$keyword}%"])
                        ->orWhere('p.nik_bpjs', 'like', "%{$keyword}%")
                        ->orWhere('p.nokartu_bpjs', 'like', "%{$keyword}%")
                        ->orWhere('p.no_jkn', 'like', "%{$keyword}%");
                }
            });
        }

        // Sort 4-level:
        //   1. hasAntrian (0 = punya no_antrian → atas, 1 = belum)
        //   2. no_antrian desc (terbesar dulu) — dalam group "ada antrian" (pakai -noAntrian)
        //   3. tanpaResep (0 = punya e-resep → atas, 1 = tanpa resep → bawah)
        //   4. sls_date asc (timestamp resep dibuat, FIFO; empty = last)
        $all = $query->get();

        // CLOB datadaftarri_json TIDAK ikut query daftar (ORA-01555 saat kunjungan lain disimpan
        // menjatuhkan seluruh daftar) — dibaca terpisah lewat OracleLob::readMany (gagal = '').
        // Urutan (CITO/tanpa resep) butuh JSON semua baris, jadi dibaca untuk seluruh hasil.
        $jsonPerRihdrNo = OracleLob::readMany('rstxn_rihdrs', 'rihdr_no', $all->pluck('rihdr_no')->all(), 'datadaftarri_json');

        $sorted = $all
            ->sortBy(function ($row) use ($jsonPerRihdrNo) {
                $noAntrian = (int) ($row->no_antrian ?? 0);
                $hasAntrian = $noAntrian > 0 ? 0 : 1;

                // Tanpa resep (tidak ada e-resep utk slsNo ini) → taruh di urutan bawah.
                // CITO (ditandai dokter di e-resep) → paling atas selama belum selesai (status A).
                $hasEresep = 0;
                $cito = 0;
                try {
                    $data = ($jsonRaw = $jsonPerRihdrNo[$row->rihdr_no] ?? '') !== '' ? json_decode($jsonRaw, true) : null;
                    if (is_array($data)) {
                        foreach ($data['eresepHdr'] ?? [] as $entriResep) {
                            if ((int) ($entriResep['slsNo'] ?? 0) === (int) $row->sls_no) {
                                $cito = ($entriResep['cito'] ?? '0') === '1' ? 1 : 0;
                                $hasEresep = !empty($entriResep['eresep']) ? 1 : 0;
                                break;
                            }
                        }
                    }
                } catch (\Exception $e) {
                    // ignore — fallback tanpa resep
                }
                $tanpaResep = $hasEresep ? 0 : 1;
                $citoAktif = $cito && strtoupper($row->status ?? 'A') !== 'L' ? 0 : 1;

                $slsDate = $row->sls_date_display ?? '';
                $slsTimestamp = $slsDate !== '' ? strtotime(str_replace('/', '-', $slsDate)) : PHP_INT_MAX;

                return [$citoAktif, $hasAntrian, -$noAntrian, $tanpaResep, $slsTimestamp];
            })
            ->values();

        $page = $this->getPage();
        $perPage = $this->itemsPerPage;
        $total = $sorted->count();
        $items = $sorted->slice(($page - 1) * $perPage, $perPage)->values();

        $paginator = new \Illuminate\Pagination\LengthAwarePaginator($items, $total, $perPage, $page, ['path' => \Illuminate\Pagination\Paginator::resolveCurrentPath()]);

        $paginator->getCollection()->transform(function ($row) use ($jsonPerRihdrNo) {
            $row->no_antrian = (int) ($row->no_antrian ?? 0);

            // Ekstrak info per resep dari JSON RI matched by slsNo
            // - eresepHdr: data dokter (untuk resepNo, jenis racikan)
            // - apotekHdr: data apoteker (telaah, taskId)
            $eresepHdr = null;
            $apotekHdr = null;
            try {
                $data = ($jsonRaw = $jsonPerRihdrNo[$row->rihdr_no] ?? '') !== '' ? json_decode($jsonRaw, true) : null;
                if (is_array($data)) {
                    foreach ($data['eresepHdr'] ?? [] as $entriResep) {
                        if ((int) ($entriResep['slsNo'] ?? 0) === (int) $row->sls_no) {
                            $eresepHdr = $entriResep;
                            break;
                        }
                    }
                    foreach ($data['apotekHdr'] ?? [] as $entriApotek) {
                        if ((int) ($entriApotek['slsNo'] ?? 0) === (int) $row->sls_no) {
                            $apotekHdr = $entriApotek;
                            break;
                        }
                    }
                }
            } catch (\Exception $e) {
                // ignore — fallback null
            }

            // Resep info (dari eresepHdr — dokter)
            $row->resep_no = $eresepHdr['resepNo'] ?? null;
            // Tanpa pasangan eresepHdr = resep manual (dibuat apotek dari resep kertas, komponen resep-manual).
            $row->resep_manual = $eresepHdr === null;
            $row->cito = ($eresepHdr['cito'] ?? '0') === '1';
            $row->cito_aktif = $row->cito && strtoupper($row->status ?? 'A') !== 'L';
            $row->jenis_resep = !empty($eresepHdr['eresepRacikan']) ? 'racikan' : 'non racikan';
            $row->has_eresep = !empty($eresepHdr['eresep']) ? 1 : 0;
            $row->has_eresep_racikan = !empty($eresepHdr['eresepRacikan']) ? 1 : 0;

            // Telaah & taskId (dari apotekHdr — apoteker)
            $row->telaah_resep_done = isset($apotekHdr['telaahResep']['penanggungJawab']) && !empty($apotekHdr['telaahResep']['penanggungJawab']);
            $row->telaah_obat_done = isset($apotekHdr['telaahObat']['penanggungJawab']) && !empty($apotekHdr['telaahObat']['penanggungJawab']);
            $row->telaah_resep_ttd = $apotekHdr['telaahResep']['penanggungJawab']['userLog'] ?? null;
            $row->telaah_obat_ttd = $apotekHdr['telaahObat']['penanggungJawab']['userLog'] ?? null;

            $row->task_id6 = preg_replace('/:\d{2}$/', '', $apotekHdr['taskIdPelayanan']['taskId6'] ?? '') ?: null;
            $row->task_id7 = preg_replace('/:\d{2}$/', '', $apotekHdr['taskIdPelayanan']['taskId7'] ?? '') ?: null;

            // Status SLS badge
            $statusMap = ['A' => 'Antrian', 'L' => 'Selesai'];
            $statusVariant = ['A' => 'warning', 'L' => 'success'];
            $row->status_text = $statusMap[strtoupper($row->status ?? 'A')] ?? '-';
            $row->status_variant = $statusVariant[strtoupper($row->status ?? 'A')] ?? 'gray';

            // RI status — kode rstxn_rihdrs.ri_status: I Dirawat · P Pulang · F Batal
            $row->ri_status_text = match (strtoupper($row->ri_status ?? '')) {
                'I' => 'Dirawat',
                'P' => 'Sudah Pulang',
                'F' => 'Batal',
                default => $row->ri_status ?? '-',
            };
            $row->ri_status_variant = match (strtoupper($row->ri_status ?? '')) {
                'I' => 'brand',
                'P' => 'gray',
                'F' => 'danger',
                default => 'alternative',
            };

            return $row;
        });

        return $paginator;
    }

    /* -------------------------
     | Computed: dokter filter list
     * ------------------------- */
    #[Computed]
    public function dokterList()
    {
        [$start, $end] = $this->dateRange();

        return DB::table('imtxn_slshdrs as s')
            ->join('rsmst_doctors as d', 'd.dr_id', '=', 's.dr_id')
            ->select('s.dr_id', DB::raw('max(d.dr_name) as dr_name'), DB::raw('count(distinct s.sls_no) as total_resep'))
            ->whereNotNull('s.rihdr_no')
            ->whereBetween('s.sls_date', [$start, $end])
            ->groupBy('s.dr_id')
            ->orderBy('dr_name')
            ->get();
    }

    public function cetakEresep(int $slsNo): void
    {
        $this->dispatch('cetak-eresep-ri.open', slsNo: $slsNo);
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
        title="Antrian Apotek RI"
        subtitle="Telaah Resep & Pelayanan Kefarmasian Rawat Inap" />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-2 pb-6">

            {{-- TOOLBAR --}}
            <div
                class="sticky z-30 px-4 py-2.5 bg-surface-soft border-b border-hairline top-20 dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-end gap-3"
                    wire:key="{{ $this->renderKey('ri-resep-antrian-toolbar', []) }}">

                    {{-- SEARCH --}}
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
                                placeholder="Cari No SLS / No RM / Nama / NIK / No BPJS / No SEP / Dokter..." />
                        </div>
                    </div>

                    {{-- TANGGAL --}}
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

                    {{-- DOKTER --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Dokter" />
                        <x-select-input wire:model.live="filterDokter" class="w-full mt-1 sm:w-48">
                            <option value="">Semua Dokter</option>
                            @foreach ($this->dokterList as $dokter)
                                <option value="{{ $dokter->dr_id }}">
                                    {{ $dokter->dr_name }} ({{ $dokter->total_resep }})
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

                    {{-- AUTO REFRESH --}}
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

                    {{-- RIGHT ACTIONS — Refresh + Reset standar (komponen, seragam daftar-ri/antrian-kasir) --}}
                    <x-toolbar-refresh-reset class="ml-auto" />

                    {{-- Resep Manual — resep kertas dokter yang ditebus ke apotek (tidak menyentuh e-resep dokter) --}}
                    @can('ri-resep.antrian.tambah')
                        <x-primary-button type="button" wire:click="openResepManual" class="whitespace-nowrap">
                            <x-ikon nama="tambah" ukuran="w-5 h-5" class="mr-1" />
                            Resep Manual
                        </x-primary-button>
                    @endcan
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
                                <th class="px-4 py-3">Resep / Dokter</th>
                                <th class="px-4 py-3">Status Layanan</th>
                                <th class="px-4 py-3">Waktu Apotek</th>
                                <th class="px-4 py-3 text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($this->rows as $row)
                                <tr
                                    wire:key="ri-resep-antrian-row-{{ $row->sls_no }}"
                                    class="transition rounded-2xl shadow-sm ring-1 ring-hairline dark:ring-gray-700 hover:shadow-md
                                    {{ $row->cito_aktif
                                        ? 'bg-red-50 dark:bg-red-900/10 border-l-4 border-l-red-500 hover:bg-red-100 dark:hover:bg-red-900/20'
                                        : 'bg-canvas dark:bg-gray-900 hover:bg-surface-soft dark:hover:bg-gray-800 ' . ($row->no_antrian > 0 ? 'border-l-4 border-l-blue-500' : '') }}">

                                    {{-- ANTRIAN & PASIEN --}}
                                    <td class="px-4 py-5 align-top">
                                        <div class="flex items-start gap-3">
                                            <div
                                                class="flex flex-col items-center justify-center w-16 h-16 rounded-xl
                                                {{ $row->no_antrian > 0
                                                    ? 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300'
                                                    : 'bg-surface-soft text-muted-soft dark:bg-gray-700' }}">
                                                <span class="text-2xl font-bold leading-none">
                                                    {{ $row->no_antrian ?: '-' }}
                                                </span>
                                                <span class="text-[10px] font-medium mt-0.5 text-center leading-tight">
                                                    {{ $row->no_antrian > 0 ? 'apotek' : 'belum' }}
                                                </span>
                                            </div>
                                            <x-list.identitas-pasien class="min-w-0" :regNo="$row->reg_no"
                                                :nama="$row->reg_name" :sex="$row->sex" :tglLahir="$row->birth_date"
                                                :alamat="$row->address" :collapseUmur="false">
                                                @if ($row->no_antrian > 0)
                                                    <span
                                                        class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium
                                                        {{ $row->jenis_resep === 'racikan'
                                                            ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300'
                                                            : 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300' }}">
                                                        {{ ucfirst($row->jenis_resep) }}
                                                    </span>
                                                @endif
                                            </x-list.identitas-pasien>
                                        </div>
                                    </td>

                                    {{-- RESEP / DOKTER --}}
                                    <td class="px-4 py-5 space-y-1 align-top">
                                        <div class="text-sm font-mono font-semibold text-blue-600 dark:text-blue-400">
                                            SLS #{{ $row->sls_no }}
                                            @if ($row->resep_no)
                                                <span class="text-muted-soft">·</span>
                                                <span class="text-sm text-muted dark:text-gray-400">Resep
                                                    #{{ $row->resep_no }}</span>
                                            @endif
                                        </div>
                                        @if ($row->cito)
                                            <x-badge variant="danger" class="font-bold" title="Ditandai CITO oleh dokter — dahulukan">CITO</x-badge>
                                        @endif
                                        @if ($row->resep_manual)
                                            <x-badge variant="warning" title="Resep kertas dokter, obat dientri apotek — tanpa e-resep">Resep Manual</x-badge>
                                        @endif
                                        <div class="text-sm text-body dark:text-gray-300">
                                            {{ $row->dr_name ?? '-' }}
                                        </div>
                                        <x-list.klaim-badge :status="$row->klaim_status" :desc="$row->klaim_desc" :id="$row->klaim_id" />
                                        <x-badge :variant="$row->ri_status_variant">
                                            {{ $row->ri_status_text }}
                                        </x-badge>
                                        <div class="text-sm text-muted dark:text-gray-500">
                                            No RI: {{ $row->rihdr_no }}
                                        </div>
                                        <x-list.sep-spri :sep="$row->vno_sep" />
                                    </td>

                                    {{-- STATUS LAYANAN --}}
                                    <td class="px-4 py-5 space-y-2 align-top">
                                        <div class="text-sm text-muted dark:text-gray-400 whitespace-nowrap">
                                            {{ $row->sls_date_display }} | Shift {{ $row->shift ?? '-' }}
                                        </div>

                                        <x-badge :variant="$row->status_variant">
                                            {{ $row->status_text }}
                                        </x-badge>

                                        {{-- Resep manual tak punya telaah — indikator disembunyikan agar tak terkesan tertunda --}}
                                        <div @class(['space-y-1 text-sm', 'hidden' => $row->resep_manual])>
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
                                            <div class="flex items-center gap-1.5">
                                                <span
                                                    class="w-2 h-2 rounded-full {{ $row->task_id6 ? 'bg-emerald-500' : 'bg-gray-300' }}"></span>
                                                <span class="text-muted dark:text-gray-400 whitespace-nowrap">
                                                    Masuk Apotek:
                                                    <span
                                                        class="font-medium">{{ $row->task_id6 ?? ($row->waktu_masuk ?? '—') }}</span>
                                                </span>
                                            </div>
                                            <div class="flex items-center gap-1.5">
                                                <span
                                                    class="w-2 h-2 rounded-full {{ $row->task_id7 ? 'bg-violet-500' : 'bg-gray-300' }}"></span>
                                                <span class="text-muted dark:text-gray-400 whitespace-nowrap">
                                                    Keluar Apotek:
                                                    <span
                                                        class="font-medium">{{ $row->task_id7 ?? ($row->waktu_selesai ?? '—') }}</span>
                                                </span>
                                            </div>
                                        </div>
                                    </td>

                                    {{-- AKSI --}}
                                    <td class="px-4 py-5 align-top">
                                        <div class="flex flex-col gap-2">

                                            {{-- Baris 1: [grid TaskId6 TaskId7] | [Telaah] — susunan 2x2 menirukan tab UGD --}}
                                            <div class="grid grid-cols-2 gap-2">

                                            {{-- Masuk / Keluar Apotek (TaskID 6/7 components — pola UGD) --}}
                                            <div class="grid grid-cols-2 gap-1">
                                                @can('ri-resep.antrian.taskIdApotek')
                                                {{-- Tombol di sini; logika di komponen host task-id-apotek-actions (mount 1×).
                                                     wire:click="$dispatch(...)" = aksi Livewire (BUKAN Alpine) → host tangkap
                                                     via #[On]. Nol komponen Livewire per baris. Redup dari $row->task_id6/7. --}}
                                                <x-success-button type="button"
                                                    wire:click="$dispatch('task-id-apotek-proses-ri', { slsNo: {{ $row->sls_no }}, aksi: '6' })"
                                                    class="!px-4 {{ $row->task_id6 ? '!opacity-60' : '' }}"
                                                    title="{{ $row->task_id6 ? 'Sudah dijalankan, klik untuk update' : 'Klik untuk mencatat TaskId6 (Masuk Apotek)' }}">
                                                    <x-ikon nama="kirim" />
                                                    TaskId6
                                                </x-success-button>

                                                <x-primary-button type="button"
                                                    wire:click="$dispatch('task-id-apotek-proses-ri', { slsNo: {{ $row->sls_no }}, aksi: '7' })"
                                                    class="!px-4 !py-2 text-sm {{ $row->task_id7 ? '!opacity-60' : '' }}"
                                                    title="{{ $row->task_id7 ? 'Sudah dijalankan, klik untuk update' : 'Klik untuk mencatat TaskId7 (Keluar Apotek)' }}">
                                                    <x-ikon nama="kirim" />
                                                    TaskId7
                                                </x-primary-button>
                                                @endcan
                                            </div>

                                            {{-- Telaah Resep & Obat — resep manual tak punya e-resep untuk ditelaah (modal telaah membaca eresepHdr) --}}
                                            @if ($row->resep_manual)
                                                <div></div>
                                            @elseif ($row->telaah_resep_done && $row->telaah_obat_done)
                                                <x-secondary-button wire:click="openTelaah({{ $row->sls_no }})"
                                                    class="text-sm whitespace-nowrap justify-center !opacity-60"
                                                    title="Telaah Resep & Obat sudah ditelaah, klik untuk lihat detail">
                                                    <x-ikon nama="setujui" ukuran="w-3.5 h-3.5" class="mr-1" />
                                                    Telaah Resep &amp; Obat ✓
                                                </x-secondary-button>
                                            @else
                                                <x-secondary-button wire:click="openTelaah({{ $row->sls_no }})"
                                                    class="text-sm whitespace-nowrap justify-center !bg-teal-600 !text-white !border-teal-700 hover:!bg-teal-700 dark:!bg-teal-600 dark:!text-white dark:!border-teal-700 dark:hover:!bg-teal-700">
                                                    <x-ikon nama="setujui" ukuran="w-3.5 h-3.5" class="mr-1" />
                                                    Telaah Resep &amp; Obat
                                                </x-secondary-button>
                                            @endif
                                            </div>

                                            {{-- Baris 2: Cetak E-Resep | Administrasi (grid sejajar, urutan ala UGD).
                                                 Slot kiri diisi <div></div> kosong saat resep belum ada supaya
                                                 tombol Administrasi tetap berada di kolom kanan. --}}
                                            <div class="grid grid-cols-2 gap-2">
                                                @if ($row->has_eresep || $row->has_eresep_racikan)
                                                    <x-cetak-button wire:click="cetakEresep({{ $row->sls_no }})" label="Cetak E-Resep" />
                                                @else
                                                    <div></div>
                                                @endif

                                                {{-- Administrasi (Obat + Kasir) — purple seragam dengan RJ/UGD.
                                                     Dulu nota ter-post (status 'L') tampil sebagai tombol hijau
                                                     "Lihat / Cetak"; sekarang rupanya sama, hanya TAB TUJUAN yang
                                                     berbeda — 'kasir' bila sudah post, 'obat' bila belum. --}}
                                                @can('ri-resep.antrian.bukaAdministrasi')
                                                    <x-secondary-button
                                                        wire:click="openAdministrasi({{ $row->sls_no }}, '{{ $row->status === 'L' ? 'kasir' : 'obat' }}')"
                                                        class="text-sm whitespace-nowrap justify-center !bg-purple-600 !text-white !border-purple-700 hover:!bg-purple-700 dark:!bg-purple-600 dark:!text-white dark:!border-purple-700 dark:hover:!bg-purple-700"
                                                        title="{{ $row->status === 'L' ? 'Sudah diproses kasir — buka tab Kasir untuk lihat / cetak' : 'Buka administrasi obat' }}">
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
                                                @can('ri-resep.antrian.bukaRekamMedis')
                                                    <x-secondary-button type="button" wire:click="openRekamMedis({{ $row->rihdr_no }})"
                                                        wire:loading.attr="disabled" wire:target="openRekamMedis({{ $row->rihdr_no }})"
                                                        class="text-sm whitespace-nowrap justify-center"
                                                        title="Lihat rekam medis pasien (baca saja)">
                                                        <span wire:loading.remove wire:target="openRekamMedis({{ $row->rihdr_no }})"
                                                            class="flex items-center gap-1">
                                                            <x-ikon nama="lihat" />
                                                            Rekam Medis
                                                        </span>
                                                        <span wire:loading wire:target="openRekamMedis({{ $row->rihdr_no }})"
                                                            class="flex items-center gap-1">
                                                            <x-loading />
                                                            Memuat...
                                                        </span>
                                                    </x-secondary-button>
                                                @endcan

                                                {{-- Kelengkapan EMR (tab Medis + Pendaftaran & Administrasi) — apoteker termasuk PPA:
                                                     alergi/diagnosa/BB untuk telaah, status resep & obat di tagihan. --}}
                                                <x-secondary-button type="button"
                                                    x-on:click.stop="$dispatch('open-info-kelengkapan-emr-ri', { riHdrNo: {{ $row->rihdr_no }} })"
                                                    class="text-sm whitespace-nowrap justify-center"
                                                    title="Lihat kelengkapan & isi EMR serta administrasi kunjungan">
                                                    <span class="flex items-center gap-1">
                                                        <x-ikon nama="setujui" />
                                                        Kelengkapan EMR
                                                    </span>
                                                </x-secondary-button>
                                            </div>

                                        </div>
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
                                            <span>Tidak ada antrian apotek RI</span>
                                        </div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                {{-- PAGINATION --}}
                <div
                    class="sticky bottom-0 z-10 px-4 py-4 bg-canvas border-t border-hairline rounded-b-2xl dark:bg-gray-900 dark:border-gray-700">
                    {{ $this->rows->links() }}
                </div>
            </div>

        </div>{{-- end auto-refresh wrapper --}}

        {{-- Child action components --}}

        {{-- Host aksi Task ID apotek (berisi fungsi) — mount 1×. Tombol tiap baris
             dispatch 'task-id-apotek-proses-ri' ke sini via wire:click. --}}
        <livewire:pages::transaksi.ri-resep.task-id-pelayanan.task-id-apotek-actions
            wire:key="task-id-apotek-actions-ri-host" />

        <livewire:pages::transaksi.ri-resep.antrian-ri-resep.antrian-ri-resep-actions
            wire:key="ri-resep-antrian-actions" />

        {{-- Viewer Rekam Medis baca saja (listen 'cetak-rekam-medis-ri.open') --}}
        @can('ri-resep.antrian.bukaRekamMedis')
            <livewire:pages::components.rekam-medis.ri.cetak-rekam-medis.cetak-rekam-medis-open
                wire:key="antrian-apotek-ri-lihat-rekam-medis" />
        @endcan

        <livewire:pages::transaksi.ri-resep.administrasi-ri-resep.administrasi-ri-resep
            wire:key="ri-resep-administrasi-modal" />

        @can('ri-resep.antrian.tambah')
            <livewire:pages::transaksi.ri-resep.resep-manual.resep-manual wire:key="ri-resep-manual-modal" />
        @endcan

        {{-- PDF dispatcher (listen 'cetak-kwitansi-ri-obat.open') --}}
        <livewire:pages::components.modul-dokumen.ri.kwitansi.cetak-kwitansi-ri-obat
            wire:key="cetak-kwitansi-ri-obat" />

        {{-- PDF dispatcher etiket obat RI (listen 'cetak-etiket-obat-ri.open') --}}
        <livewire:pages::components.rekam-medis.ri.etiket-obat.cetak-etiket-obat
            wire:key="cetak-etiket-obat-ri" />

        {{-- PDF dispatcher cetak e-resep RI (listen 'cetak-eresep-ri.open') --}}
        <livewire:pages::components.rekam-medis.ri.cetak-eresep.cetak-eresep
            wire:key="cetak-eresep-ri" />

        {{-- Modal Kelengkapan EMR RI (listen 'open-info-kelengkapan-emr-ri') — sama dengan Daftar RI. --}}
        <livewire:pages::transaksi.ri.daftar-ri.info-kelengkapan-emr wire:key="info-kelengkapan-emr-ri" />

        {{-- Auto-print etiket pasien via print agent (listen 'cetak-etiket-auto.print') --}}
        <livewire:pages::components.rekam-medis.etiket.cetak-etiket-auto wire:key="cetak-etiket-auto-apotek-ri" />

    </div>
</div>
