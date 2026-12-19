<?php

use Livewire\Component;
use Livewire\WithPagination;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Services\SatuSehat\Kirim\Rj\LabRj;
use App\Services\SatuSehat\Kirim\Ugd\LabUgd;

new class extends Component {
    use WithPagination, WithRenderVersioningTrait;

    public array $renderVersions = [];
    protected array $renderAreas = ['daftar-lab-toolbar'];

    /* -------------------------
     | Filter & Pagination state
     * ------------------------- */
    public string $searchKeyword = '';
    public string $filterTanggal = '';
    public string $filterStatus = '';
    public string $filterLayanan = '';
    public int $itemsPerPage = 10;

    public function mount(): void
    {
        $this->registerAreas($this->renderAreas);
        $this->filterTanggal = Carbon::now()->format('d/m/Y');
    }

    public function updatedSearchKeyword(): void
    {
        // Tidak incrementVersion — wire:key remount toolbar di tengah ketik bikin
        // search input kehilangan focus, backspace berikutnya memicu browser back.
        $this->resetPage();
    }

    public function updatedFilterStatus(): void
    {
        $this->resetPage();
        $this->incrementVersion('daftar-lab-toolbar');
    }

    public function updatedFilterLayanan(): void
    {
        $this->resetPage();
        $this->incrementVersion('daftar-lab-toolbar');
    }

    public function updatedItemsPerPage(): void
    {
        $this->resetPage();
        $this->incrementVersion('daftar-lab-toolbar');
    }

    /* -------------------------
     | Reset filters
     * ------------------------- */
    public function resetFilters(): void
    {
        $this->reset(['searchKeyword', 'filterStatus', 'filterLayanan']);
        $this->filterTanggal = Carbon::now()->format('d/m/Y');
        $this->incrementVersion('daftar-lab-toolbar');
        $this->resetPage();
    }

    /* -------------------------
     | Open Detail (actions modal)
     * ------------------------- */
    public function openDetail($checkupNo): void
    {
        $this->dispatch('lab-actions.open', checkupNo: (string) $checkupNo);
    }

    /* -------------------------
     | Refresh after save
     * ------------------------- */
    #[On('refresh-after-lab.saved')]
    public function refreshAfterSaved(): void
    {
        $this->incrementVersion('daftar-lab-toolbar');
        $this->resetPage();
    }

    /* -------------------------
     | Date range helper
     * ------------------------- */
    private function dateRange(): array
    {
        try {
            $tanggal = Carbon::createFromFormat('d/m/Y', trim($this->filterTanggal))->startOfDay();
        } catch (\Exception $exception) {
            $tanggal = now()->startOfDay();
        }
        return [$tanggal, (clone $tanggal)->endOfDay()];
    }

    /* -------------------------
     | Base Query — RSVIEW_CHECKUPS
     * ------------------------- */
    #[Computed]
    public function baseQuery()
    {
        [$start, $end] = $this->dateRange();

        $query = DB::table('rsview_checkups')
            ->select(
                'checkup_no',
                DB::raw("to_char(checkup_date,'dd/mm/yyyy hh24:mi:ss') as checkup_date_display"),
                'reg_no',
                'reg_name',
                'sex',
                DB::raw("to_char(birth_date,'dd/mm/yyyy') as birth_date"),
                'address',
                'checkup_status',
                'checkup_rjri',
                DB::raw("(
                    SELECT string_agg(clabitem_desc)
                    FROM lbtxn_checkupdtls a
                    JOIN lbmst_clabitems b ON a.clabitem_id = b.clabitem_id
                    WHERE a.checkup_no = rsview_checkups.checkup_no
                    AND a.price IS NOT NULL
                ) AS checkup_dtl_pasien"),
                DB::raw("(
                    SELECT k.klinis_desc
                    FROM lbtxn_checkuphdrs k
                    WHERE k.checkup_no = rsview_checkups.checkup_no
                ) AS klinis_desc"),
                // Penanda CITO dari header order (diisi saat order dikirim dari EMR).
                DB::raw("(
                    SELECT k.cito_status
                    FROM lbtxn_checkuphdrs k
                    WHERE k.checkup_no = rsview_checkups.checkup_no
                ) AS cito_status"),
                // Status transaksi INDUK (RJ/UGD/RI) — resolve per source dari header induk.
                DB::raw("(
                    SELECT CASE UPPER(h.status_rjri)
                        WHEN 'RJ'  THEN (SELECT rj_status FROM rstxn_rjhdrs  WHERE rj_no    = h.ref_no)
                        WHEN 'UGD' THEN (SELECT rj_status FROM rstxn_ugdhdrs WHERE rj_no    = h.ref_no)
                        WHEN 'RI'  THEN (SELECT ri_status FROM rstxn_rihdrs  WHERE rihdr_no = h.ref_no)
                    END
                    FROM lbtxn_checkuphdrs h WHERE h.checkup_no = rsview_checkups.checkup_no
                ) AS parent_status"),
            )
            ->whereBetween('checkup_date', [$start, $end])
            ->orderBy('checkup_no', 'desc');

        if ($this->filterStatus !== '') {
            $query->where('checkup_status', $this->filterStatus);
        }

        if ($this->filterLayanan !== '') {
            $query->where('checkup_rjri', $this->filterLayanan);
        }

        $search = trim($this->searchKeyword);
        if ($search !== '' && mb_strlen($search) >= 2) {
            $keyword = mb_strtoupper($search);
            $query->where(function ($subQuery) use ($search, $keyword) {
                if (ctype_digit($search)) {
                    $subQuery->orWhere('checkup_no', 'like', "%{$search}%")
                      ->orWhere('reg_no', 'like', "%{$search}%");
                }
                $subQuery->orWhere(DB::raw('UPPER(reg_name)'), 'like', "%{$keyword}%");
                $subQuery->orWhereRaw('UPPER(rsview_checkups.reg_no) LIKE ?', ["%{$keyword}%"]);
                // Nomor panjang baru dicari mulai 7 karakter, supaya No RM / No transaksi tidak ikut cocok ke potongan nomor lain.
                if (mb_strlen($search) >= 7) {
                    $subQuery->orWhereRaw(
                        "EXISTS (SELECT 1 FROM lbtxn_checkuphdrs induk_lab WHERE induk_lab.checkup_no = rsview_checkups.checkup_no
                            AND UPPER(CASE UPPER(induk_lab.status_rjri)
                                WHEN 'RJ'  THEN (SELECT vno_sep FROM rstxn_rjhdrs  WHERE rj_no    = induk_lab.ref_no)
                                WHEN 'UGD' THEN (SELECT vno_sep FROM rstxn_ugdhdrs WHERE rj_no    = induk_lab.ref_no)
                                WHEN 'RI'  THEN (SELECT vno_sep FROM rstxn_rihdrs  WHERE rihdr_no = induk_lab.ref_no)
                            END) LIKE ?)",
                        ["%{$keyword}%"],
                    );
                    $subQuery->orWhereRaw(
                        'EXISTS (SELECT 1 FROM rsmst_pasiens p WHERE p.reg_no = rsview_checkups.reg_no
                            AND (p.nik_bpjs LIKE ? OR p.nokartu_bpjs LIKE ? OR p.no_jkn LIKE ?))',
                        ["%{$keyword}%", "%{$keyword}%", "%{$keyword}%"],
                    );
                }
            });
        }

        return $query;
    }

    /* -------------------------
     | Rows with Pagination
     * ------------------------- */
    #[Computed]
    public function rows()
    {
        return $this->baseQuery()->paginate($this->itemsPerPage);
    }

    /**
     * Status SATUSEHAT paket lab RJ & UGD di halaman aktif (checkup_no → kode/label/keterangan).
     * checkup_no unik lintas jalur, jadi hasil kedua jalur cukup digabung. RI belum memakai model langkah.
     * Gagal membaca (JSON rusak, DB sibuk) → kosong: daftar tetap tampil tanpa badge.
     */
    #[Computed]
    public function statusSatuSehatList(): array
    {
        $nomorPaketPerJalur = collect($this->rows->items())
            ->groupBy(fn($row) => strtoupper((string) ($row->checkup_rjri ?? '')))
            ->map(fn($rowsJalur) => $rowsJalur->pluck('checkup_no')->all());
        try {
            return app(LabRj::class)->statusPaketList($nomorPaketPerJalur->get('RJ', []))
                + app(LabUgd::class)->statusPaketList($nomorPaketPerJalur->get('UGD', []));
        } catch (\Throwable $e) {
            report($e);
            return [];
        }
    }

};
?>

<div>
    <x-page-title
        title="Transaksi Laboratorium"
        subtitle="Input hasil pemeriksaan laboratorium" />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-2 pb-6">

            {{-- TOOLBAR --}}
            <div
                class="sticky z-30 px-4 py-3 bg-surface-soft border-b border-hairline top-20 dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-end gap-3"
                    wire:key="{{ $this->renderKey('daftar-lab-toolbar', []) }}">

                    {{-- SEARCH --}}
                    <div class="w-full sm:flex-1">
                        <x-input-label value="Pencarian" class="sr-only" />
                        <div class="relative mt-1">
                            <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                                <svg class="w-4 h-4 text-body" fill="none" stroke="currentColor"
                                    viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                </svg>
                            </div>
                            <x-text-input wire:model.live.debounce.300ms="searchKeyword" class="block w-full pl-10"
                                placeholder="Cari No Checkup / No RM / Nama / NIK / No BPJS / No SEP..." />
                        </div>
                    </div>

                    {{-- FILTER TANGGAL --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Tanggal" />
                        <div class="relative mt-1">
                            <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                                <svg class="w-4 h-4 text-body" fill="none" stroke="currentColor"
                                    viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                </svg>
                            </div>
                            <x-text-input type="text" wire:model.live="filterTanggal"
                                class="block w-full pl-10 sm:w-40" placeholder="dd/mm/yyyy" />
                        </div>
                    </div>

                    {{-- FILTER STATUS --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Status" />
                        <x-select-input wire:model.live="filterStatus" class="w-full mt-1 sm:w-36">
                            <option value="">Semua</option>
                            <option value="P">Terdaftar</option>
                            <option value="C">Proses</option>
                            <option value="H">Selesai</option>
                            <option value="F">Batal</option>
                        </x-select-input>
                    </div>

                    {{-- FILTER LAYANAN --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Layanan" />
                        <x-select-input wire:model.live="filterLayanan" class="w-full mt-1 sm:w-36">
                            <option value="">Semua</option>
                            <option value="RJ">Rawat Jalan</option>
                            <option value="UGD">UGD</option>
                            <option value="RI">Rawat Inap</option>
                        </x-select-input>
                    </div>

                    {{-- RIGHT ACTIONS --}}
                    <div class="flex items-center gap-2 ml-auto">
                        {{-- Tambah pemeriksaan dari sisi lab (ruangan tidak mengirim order) --}}
                        @can('penunjang.laborat.tambah')
                        <x-primary-button type="button"
                            wire:click="$dispatch('laborat.tambah.open', { source: '{{ $filterLayanan ?: 'RJ' }}' })">
                            <span class="flex items-center gap-1.5">
                                <x-ikon nama="tambah" />
                                Tambah Pemeriksaan
                            </span>
                        </x-primary-button>
                        @endcan

                        {{-- Tombol standar Refresh + Reset (komponen; tanpa label kolom) --}}
                        <x-toolbar-refresh-reset :label="null" />

                        <div class="w-28">
                            <x-select-input wire:model.live="itemsPerPage">
                                <option value="5">5</option>
                                <option value="10">10</option>
                                <option value="15">15</option>
                                <option value="20">20</option>
                                <option value="50">50</option>
                                <option value="100">100</option>
                            </x-select-input>
                        </div>
                    </div>

                </div>
            </div>

            {{-- TABLE --}}
            <div
                class="mt-4 flex flex-col flex-1 min-h-0 bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900">

                <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                    <table class="min-w-full text-base -mt-3 border-separate border-spacing-y-3">

                        <thead class="sticky top-0 z-10 [&_th]:bg-surface-card dark:[&_th]:bg-gray-800">
                            <tr
                                class="text-sm font-semibold tracking-wide text-left text-muted uppercase dark:text-gray-300">
                                <th class="px-6 py-3">No</th>
                                <th class="px-6 py-3">Pasien</th>
                                <th class="px-6 py-3">Tanggal / Layanan</th>
                                <th class="px-6 py-3">Item Pemeriksaan</th>
                                <th class="px-6 py-3">Status</th>
                                <th class="px-6 py-3 text-center">Aksi</th>
                            </tr>
                        </thead>

                        <tbody>
                            @forelse($this->rows as $index => $row)
                                @php
                                    $statusCode = $row->checkup_status ?? '';
                                    $statusText = match ($statusCode) {
                                        'H' => 'Selesai',
                                        'C' => 'Proses',
                                        'P' => 'Terdaftar',
                                        'F' => 'Batal',
                                        default => '-',
                                    };
                                    $statusVariant = match ($statusCode) {
                                        'H' => 'success',
                                        'C' => 'warning',
                                        'F' => 'danger',
                                        default => 'gray',
                                    };

                                    $layanan = strtoupper($row->checkup_rjri ?? '');
                                    // Warna layanan — samakan dengan display rekam medis (display-pasien): +border.
                                    $layananColor = match($layanan) {
                                        'RJ' => 'bg-blue-100 text-blue-700 border-blue-200',
                                        'UGD' => 'bg-red-100 text-red-700 border-red-200',
                                        'RI' => 'bg-purple-100 text-purple-700 border-purple-200',
                                        default => 'bg-surface-soft text-muted border-hairline',
                                    };
                                    $layananLabel = match ($layanan) {
                                        'RJ' => 'Rawat Jalan',
                                        'UGD' => 'Unit Gawat Darurat',
                                        'RI' => 'Rawat Inap',
                                        default => $layanan ?: '-',
                                    };

                                    // Status transaksi INDUK — warna DISAMAKAN dengan display-pasien (rekam medis):
                                    // RJ/UGD A=warning L=success F=error I=blue; RI I=brand(Dirawat) P=amber(Pulang) L=muted F=error.
                                    $statusInduk = strtoupper($row->parent_status ?? '');
                                    $statusIndukMuted = 'bg-surface-soft text-muted border-hairline';
                                    [$parentLabel, $parentClass] = match (true) {
                                        $statusInduk === '' => ['-', $statusIndukMuted],
                                        $layanan === 'RJ'  && $statusInduk === 'A' => ['Aktif', 'bg-warning/10 text-warning border-warning/30'],
                                        $layanan === 'RJ'  && $statusInduk === 'L' => ['Selesai', 'bg-success/10 text-success border-success/30'],
                                        $layanan === 'RJ'  && $statusInduk === 'F' => ['Batal', 'bg-error/10 text-error border-error/30'],
                                        $layanan === 'RJ'  && $statusInduk === 'I' => ['Transfer UGD', 'bg-blue-100 text-blue-700 border-blue-200'],
                                        $layanan === 'UGD' && $statusInduk === 'A' => ['Aktif', 'bg-warning/10 text-warning border-warning/30'],
                                        $layanan === 'UGD' && $statusInduk === 'L' => ['Selesai', 'bg-success/10 text-success border-success/30'],
                                        $layanan === 'UGD' && $statusInduk === 'F' => ['Batal', 'bg-error/10 text-error border-error/30'],
                                        $layanan === 'UGD' && $statusInduk === 'I' => ['Transfer Rawat Inap', 'bg-blue-100 text-blue-700 border-blue-200'],
                                        $layanan === 'RI'  && $statusInduk === 'I' => ['Dirawat', 'bg-brand/10 text-brand border-brand/30'],
                                        $layanan === 'RI'  && $statusInduk === 'P' => ['Pulang', 'bg-amber-100 text-amber-700 border-amber-200'],
                                        $layanan === 'RI'  && $statusInduk === 'L' => ['Pulang', $statusIndukMuted],
                                        $layanan === 'RI'  && $statusInduk === 'F' => ['Batal', 'bg-error/10 text-error border-error/30'],
                                        default => [$statusInduk, $statusIndukMuted],
                                    };
                                @endphp

                                @php
                                    // CITO = order ditandai segera dari EMR. Baris disorot merah
                                    // selama pemeriksaan belum selesai/batal (status P/C).
                                    $isCito = ($row->cito_status ?? null) === '1';
                                    $citoAktif = $isCito && in_array($row->checkup_status, ['P', 'C'], true);
                                    // Batal (lab sendiri F / kunjungan induk F): baris & aksi mengikuti pola Pelayanan RJ.
                                    $isBatal = $statusCode === 'F' || $statusInduk === 'F';
                                @endphp

                                <tr wire:key="daftar-laborat-{{ $row->checkup_no ?? $index }}"
                                    class="transition rounded-2xl shadow-sm ring-1 ring-hairline dark:ring-gray-700 hover:shadow-lg
                                        {{ $isBatal
                                            ? 'bg-error/5 dark:bg-red-900/10 hover:shadow-md hover:bg-error/10 dark:hover:bg-red-900/20 border-l-4 border-error'
                                            : ($citoAktif
                                                ? 'bg-red-50 dark:bg-red-900/10 border-l-4 border-red-500 hover:bg-red-100 dark:hover:bg-red-900/20'
                                                : 'bg-canvas dark:bg-gray-900 hover:bg-surface-soft dark:hover:bg-gray-800') }}">

                                    {{-- NO --}}
                                    <td class="px-6 py-4 align-top">
                                        <div class="text-sm font-mono text-muted">
                                            {{ $this->rows->firstItem() + $index }}
                                        </div>
                                    </td>

                                    {{-- PASIEN --}}
                                    <td class="px-6 py-4 space-y-1 align-top">
                                        <x-list.identitas-pasien :regNo="$row->reg_no" :nama="$row->reg_name" :sex="$row->sex" :tglLahir="$row->birth_date" :alamat="$row->address" :collapseUmur="false" />
                                    </td>

                                    {{-- TANGGAL / LAYANAN --}}
                                    <td class="px-6 py-4 space-y-2 align-top">
                                        {{-- No pemeriksaan — paling atas; gaya sama dengan No RM (reg_no) --}}
                                        <div class="text-base font-medium text-body dark:text-gray-300">
                                            No: {{ $row->checkup_no }}
                                        </div>
                                        {{-- Layanan (nama lengkap) + status transaksi induk, sebelahan --}}
                                        <div class="flex flex-wrap items-center gap-2">
                                            @if ($isCito)
                                                <span
                                                    class="inline-flex items-center gap-1 px-2.5 py-0.5 text-xs font-bold text-red-700 bg-red-100 border border-red-300 rounded-full dark:bg-red-900/30 dark:border-red-500 dark:text-red-200"
                                                    title="Order CITO — dahulukan pemeriksaan ini">
                                                    <svg class="w-3 h-3" fill="none" stroke="currentColor"
                                                        viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round"
                                                            stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z" />
                                                    </svg>
                                                    CITO
                                                </span>
                                            @endif
                                            <span class="inline-flex px-2.5 py-0.5 text-xs font-semibold border rounded-full {{ $layananColor }}">
                                                {{ $layananLabel }}
                                            </span>
                                            <span class="inline-flex px-2.5 py-0.5 text-xs font-semibold border rounded-full {{ $parentClass }}">
                                                {{ $parentLabel }}
                                            </span>
                                        </div>
                                        {{-- Tanggal --}}
                                        <div class="font-mono text-sm text-body dark:text-gray-300">
                                            {{ $row->checkup_date_display ?? '-' }}
                                        </div>
                                    </td>

                                    {{-- ITEM PEMERIKSAAN --}}
                                    <td class="px-6 py-4 align-top space-y-1">
                                        <div class="text-sm text-muted dark:text-gray-400 max-w-xs truncate"
                                            title="{{ $row->checkup_dtl_pasien ?? '' }}">
                                            {{ $row->checkup_dtl_pasien ?? '-' }}
                                        </div>
                                        @if (!empty($row->klinis_desc))
                                            <div class="text-sm max-w-xs">
                                                <span class="text-muted">Klinis:</span>
                                                <span class="ml-1 font-medium text-amber-700 dark:text-amber-400"
                                                    title="{{ $row->klinis_desc }}">{{ $row->klinis_desc }}</span>
                                            </div>
                                        @endif
                                    </td>

                                    {{-- STATUS --}}
                                    <td class="px-6 py-4 align-top">
                                        <x-badge :variant="$statusVariant">
                                            {{ $statusText }}
                                        </x-badge>
                                        @php
                                            $statusSatuSehat = $this->statusSatuSehatList[trim((string) $row->checkup_no)] ?? null;
                                            $varianSatuSehat = match ($statusSatuSehat['kode'] ?? '') {
                                                'terkirim', 'dikoreksi' => 'success',
                                                'perluKoreksi', 'perluBatal' => 'warning',
                                                'menungguTtd' => 'info',
                                                default => 'gray',
                                            };
                                        @endphp
                                        @if ($statusSatuSehat)
                                            <div class="mt-2" title="{{ $statusSatuSehat['keterangan'] }}">
                                                <div class="text-xs text-muted dark:text-gray-400">SATUSEHAT</div>
                                                <x-badge :variant="$varianSatuSehat">
                                                    {{ $statusSatuSehat['label'] }}
                                                </x-badge>
                                            </div>
                                        @endif
                                    </td>

                                    {{-- AKSI --}}
                                    <td class="px-6 py-4 text-center align-top">
                                        @if ($isBatal)
                                            {{-- Batal: aksi tidak diakses — ikon & teks sama dengan Pelayanan RJ --}}
                                            <div class="flex flex-col items-center gap-2 text-center">
                                                <div class="text-red-500 dark:text-red-400">
                                                    <svg class="w-8 h-8 mx-auto" fill="none" stroke="currentColor"
                                                        viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round"
                                                            stroke-width="1.5"
                                                            d="M10 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2m7-2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                    </svg>
                                                </div>
                                                <span class="text-xs text-red-600 dark:text-red-400 font-semibold">
                                                    {{ $statusCode === 'F' ? 'Pemeriksaan Batal' : 'Pasien Batal' }}
                                                </span>
                                                <span class="text-xs text-muted dark:text-gray-400">
                                                    @if ($statusCode === 'F')
                                                        Tidak ada<br>proses lanjutan
                                                    @else
                                                        Konfirmasi ke<br>Pendaftaran
                                                    @endif
                                                </span>
                                            </div>
                                        @else
                                        <x-primary-button type="button"
                                            wire:click="openDetail('{{ $row->checkup_no }}')"
                                            wire:loading.attr="disabled"
                                            wire:target="openDetail('{{ $row->checkup_no }}')">
                                            <span wire:loading.remove
                                                wire:target="openDetail('{{ $row->checkup_no }}')"
                                                class="flex items-center gap-1.5">
                                                <x-ikon nama="ubah" />
                                                Detail Pemeriksaan
                                            </span>
                                            <span wire:loading
                                                wire:target="openDetail('{{ $row->checkup_no }}')"
                                                class="flex items-center gap-1.5">
                                                <x-loading /> Memuat...
                                            </span>
                                        </x-primary-button>
                                        @endif
                                    </td>

                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="px-6 py-12 text-center text-muted-soft">
                                        <svg class="w-10 h-10 mx-auto mb-2 text-gray-300" fill="none"
                                            stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2" />
                                        </svg>
                                        <p class="text-sm">Tidak ada data pemeriksaan ditemukan</p>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>

                    </table>
                </div>

                {{-- PAGINATION --}}
                @if ($this->rows->hasPages())
                    <div class="px-6 py-3 border-t border-hairline dark:border-gray-700">
                        {{ $this->rows->links() }}
                    </div>
                @endif

            </div>

        </div>
    </div>

    {{-- CHILD: Lab Actions Modal --}}
    <livewire:pages::transaksi.penunjang.laborat.daftar-laborat-actions wire:key="lab-actions-modal" />

    {{-- Tambah pemeriksaan lab (self-entry, setara fitur tambah radiologi) --}}
    <livewire:pages::transaksi.penunjang.laborat.daftar-laborat-tambah-actions wire:key="lab-tambah-actions" />

    {{-- Sibling cetak etiket identitas pasien (di-trigger via global event dari modal actions) --}}
    <livewire:pages::components.rekam-medis.etiket.cetak-etiket wire:key="cetak-etiket-lab" />
    <livewire:pages::components.rekam-medis.etiket.cetak-etiket-auto wire:key="cetak-etiket-auto-lab" />
</div>
