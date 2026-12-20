<?php

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\WithPagination;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Session;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Txn\Ugd\JsonKunjunganUGDTrait;
use App\Support\Casemix\GabungBpjsUgdMassal;
use App\Support\Casemix\GabungMassalLatar;
use App\Support\Casemix\UnduhCsv;

new class extends Component {
    use WithPagination, WithRenderVersioningTrait, JsonKunjunganUGDTrait;

    public array $renderVersions = [];
    protected array $renderAreas = ['daftar-ugd-bulanan-toolbar'];

    /** Nama berkas per slot — dipakai kolom unduhan; sama dengan badge di daftar. */
    private const LABEL_BERKAS = [1 => 'SEP', 2 => 'GROUPING', 3 => 'REKAM MEDIS', 4 => 'SKDP', 5 => 'LAIN-LAIN'];

    /* -------------------------
     | Filter & Pagination state
     * ------------------------- */
    // Filter dipersist per-tab (Session) supaya tak reset saat pindah tab di /transaksi/casemix
    // (komponen anak di-unmount/remount oleh @if tab). Key di-namespace 'daftar-ugd-bulanan-*'.
    #[Session(key: 'daftar-ugd-bulanan-searchKeyword')]
    public string $searchKeyword = '';
    #[Session(key: 'daftar-ugd-bulanan-filterMode')]
    public string $filterMode = 'bulanan'; // 'bulanan' | 'harian'
    #[Session(key: 'daftar-ugd-bulanan-filterBulan')]
    public string $filterBulan = ''; // format m/Y (mm/yyyy) — dipakai mode bulanan
    #[Session(key: 'daftar-ugd-bulanan-filterTanggal')]
    public string $filterTanggal = ''; // format d/m/Y (dd/mm/yyyy) — dipakai mode harian
    #[Session(key: 'daftar-ugd-bulanan-filterStatus')]
    public string $filterStatus = 'L'; // default: Selesai
    #[Session(key: 'daftar-ugd-bulanan-filterKlaim')]
    public string $filterKlaim = 'BPJS'; // default: BPJS | '' | 'UMUM'
    #[Session(key: 'daftar-ugd-bulanan-filterPoli')]
    public string $filterPoli = '';
    #[Session(key: 'daftar-ugd-bulanan-filterDokter')]
    public string $filterDokter = '';
    #[Session(key: 'daftar-ugd-bulanan-itemsPerPage')]
    public int $itemsPerPage = 25;

    public function mount(): void
    {
        $this->registerAreas($this->renderAreas);
        // Hanya default bila belum ada nilai tersimpan (Session) — jaga filter saat remount.
        $this->filterBulan = $this->filterBulan ?: Carbon::now()->format('m/Y');
        $this->filterTanggal = $this->filterTanggal ?: Carbon::now()->format('d/m/Y');
    }

    public function updatedFilterMode(): void
    {
        $this->resetPage();
        $this->incrementVersion('daftar-ugd-bulanan-toolbar');
    }

    public function updatedFilterTanggal(): void
    {
        $this->resetPage();
        $this->incrementVersion('daftar-ugd-bulanan-toolbar');
    }

    public function updatedFilterBulan(): void
    {
        $this->resetPage();
        $this->incrementVersion('daftar-ugd-bulanan-toolbar');
    }

    public function updatedFilterKlaim(): void
    {
        $this->resetPage();
        $this->incrementVersion('daftar-ugd-bulanan-toolbar');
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
        $this->incrementVersion('daftar-ugd-bulanan-toolbar');
    }

    public function updatedFilterPoli(): void
    {
        $this->resetPage();
        $this->incrementVersion('daftar-ugd-bulanan-toolbar');
    }

    public function updatedFilterDokter(): void
    {
        $this->resetPage();
        $this->incrementVersion('daftar-ugd-bulanan-toolbar');
    }

    public function updatedItemsPerPage(): void
    {
        $this->resetPage();
        $this->incrementVersion('daftar-ugd-bulanan-toolbar');
    }

    /* -------------------------
     | Reset filters
     * ------------------------- */
    public function resetFilters(): void
    {
        $this->reset(['searchKeyword', 'filterStatus', 'filterKlaim', 'filterPoli', 'filterDokter']);
        $this->filterMode = 'bulanan';
        $this->filterBulan = Carbon::now()->format('m/Y');
        $this->filterTanggal = Carbon::now()->format('d/m/Y');
        $this->incrementVersion('daftar-ugd-bulanan-toolbar');
        $this->resetPage();
    }

    /* -------------------------
     | Child modal triggers
     * ------------------------- */
    /*
     | NOTE: Modul ini untuk casemix/admin/tu — fokus ke administrasi BPJS &
     | iDRG/INACBG. Aksi yang aktif: Rekam Medis (modal EMR sama dgn Pelayanan),
     | Kirim iDRG, Administrasi (view-only), Berkas BPJS, Hapus.
     | Aksi pelayanan harian lain (Task ID, Satu Sehat)
     | dan aksi mutasi data (Create, Edit) sengaja dihilangkan dari scope
     | bulanan. Administrasi DIBUKA tapi force read-only (lihat
     | openAdministrasi() — dispatch readOnly:true) supaya Casemix bisa
     | verifikasi tagihan vs klaim tanpa risiko ubah data.
     */
    private function openCreate(): void
    {
        $this->dispatch('daftar-ugd.create.open');
    }

    #[Authorize('idrg.kirim')]
    public function openIdrg(string $rjNo): void
    {
        $this->dispatch('daftar-ugd.idrg.open', rjNo: $rjNo);
    }

    // Rekam Medis — modal EMR yang sama dengan Pelayanan UGD (emr-coding-ugd, dipasang di bawah).
    #[Authorize('ugd.daftar-bulanan.bukaRekamMedis')]
    public function openRekamMedis(int $rjNo): void
    {
        $this->dispatch('emr-ugd.rekam-medis.open', rjNo: $rjNo);
    }

    // Buka modal Administrasi dalam mode view-only — Casemix verifikasi tagihan vs klaim.
    // Hanya dipakai dari bulanan (lihat catatan modul di atas — mutasi data dilarang dari bulanan).
    #[Authorize('ugd.daftar-bulanan.bukaAdministrasi')]
    public function openAdministrasi(int $rjNo): void
    {
        $this->dispatch('emr-ugd.administrasi.open', rjNo: $rjNo, readOnly: true);
    }

    /* -------------------------
     | Berkas BPJS — dispatch ke sibling daftar-ugd-bulanan-actions
     * ------------------------- */
    #[Authorize('ugd.daftar-bulanan.bukaBerkasBpjs')]
    public function openBerkasBpjs(int $rjNo): void
    {
        $this->dispatch('berkas-bpjs.open', rjNo: $rjNo);
    }

    /* ===============================
     | GABUNG BERKAS MASSAL — proses latar (App\Support\Casemix\GabungBpjsUgdMassal), tidak membebani
     | request web. Panel di layar membaca status.json lewat polling Alpine ke method #[Renderless].
     =============================== */
    #[Authorize('ugd.daftar-bulanan.bukaBerkasBpjs')]
    #[Renderless]
    public function mulaiGabungMassal(): void
    {
        if ($this->filterMode !== 'bulanan') {
            $this->dispatch('toast', type: 'warning', message: 'Gabung berkas massal hanya per bulan — pilih mode Bulanan.');
            return;
        }
        $user = auth()->user();
        $error = GabungBpjsUgdMassal::mulai($this->filterBulan, $this->filterKlaim, $this->filterStatus, (string) ($user->myuser_name ?? $user->name ?? $user->id));
        if ($error) {
            $this->dispatch('toast', type: 'error', message: $error);
        } else {
            $this->dispatch('toast', type: 'success', message: 'Gabung berkas massal ' . $this->filterBulan . ' dimulai di latar. Halaman boleh ditinggal.');
        }
        $this->dispatch('gabung-massal-status', status: $this->statusGabungMassal());
    }

    #[Renderless]
    public function statusGabungMassal(): ?array
    {
        $periode = GabungMassalLatar::kodePeriode($this->filterBulan);
        return $periode ? GabungBpjsUgdMassal::status($periode) : null;
    }

    /**
     * Unduh daftar siap-Excel (CSV): satu row per kunjungan, SELURUH hasil filter (bukan hanya halaman ini).
     * CLOB JSON (diagnosa dll.) dibaca bertahap per 200 kunjungan — jangan dimasukkan ke query besar (ORA-01555).
     */
    public function unduhExcel(): mixed
    {
        $rows = $this->baseQuery()->get();
        if ($rows->isEmpty()) {
            $this->dispatch('toast', type: 'warning', message: 'Tidak ada data untuk diunduh.');
            return null;
        }
        set_time_limit(300);

        $sekarang = Carbon::now(config('app.timezone'));
        $periode = $this->filterMode === 'harian' ? trim($this->filterTanggal) : trim($this->filterBulan);
        $namaBerkas = 'daftar-ugd-casemix-' . str_replace('/', '-', $periode) . '-export-' . $sekarang->format('Ymd-His') . '.csv';

        return UnduhCsv::kirim(
            $namaBerkas,
            ['No', 'Tgl Kunjungan', 'No Pelayanan', 'No RM', 'Nama Pasien', 'Klaim', 'No SEP', 'Poli', 'Dokter', 'Status', 'Diagnosa', 'Diagnosa (Teks)', 'Procedure', 'Procedure (Teks)', 'Administrasi', ...array_values(self::LABEL_BERKAS), 'Jumlah Berkas'],
            $this->rowsUnduhan($rows),
        );
    }

    private function rowsUnduhan(Collection $rows): \Generator
    {
        $nomor = 0;
        foreach ($rows->chunk(200) as $rowsBagian) {
            $nomorKunjungan = $rowsBagian->pluck('rj_no')->all();
            $jsonPerKunjungan = $this->bacaJsonKunjunganUGD($nomorKunjungan);
            $slotPerKunjungan = DB::table('rstxn_ugduploadbpjses')
                ->select('rj_no', 'seq_file')
                ->whereIn('rj_no', $nomorKunjungan)
                ->whereNotNull('uploadbpjs')
                ->get()
                ->groupBy('rj_no');

            foreach ($rowsBagian as $row) {
                $row = $this->transformRow($row, $jsonPerKunjungan);
                $slotTerisi = collect($slotPerKunjungan[$row->rj_no] ?? [])->pluck('seq_file')->map(fn($seqFile) => (int) $seqFile)->all();

                yield [
                    ++$nomor,
                    $row->rj_date_display,
                    $row->nobooking,
                    $row->reg_no,
                    $row->reg_name,
                    $row->klaim_desc,
                    $row->vno_sep,
                    $row->poli_desc,
                    $row->dr_name,
                    $row->status_text,
                    $row->diagnosis,
                    $row->diagnosis_free_text,
                    $row->procedure,
                    $row->procedure_free_text,
                    $row->admin_user,
                    ...array_map(fn(int $slot) => in_array($slot, $slotTerisi, true) ? 'Ada' : '', array_keys(self::LABEL_BERKAS)),
                    count($slotTerisi),
                ];
            }
        }
    }

    /* -------------------------
     | Refresh after child save
     * ------------------------- */
    #[On('refresh-after-rj.saved')]
    public function refreshAfterSaved(): void
    {
        $this->incrementVersion('daftar-ugd-bulanan-toolbar');
        $this->resetPage();
    }

    /* -------------------------
     | Computed queries
     * ------------------------- */
    #[Computed]
    public function baseQuery()
    {
        [$start, $end] = $this->dateRange();

        $statusColumn = DB::raw("NVL(h.rj_status, 'A')");

        // Kolom di sini = yang DITAMPILKAN daftar + yang dipakai filter/urut, tidak lebih.
        // Paginate tetap menyortir seluruh kunjungan di rentang itu, jadi yang mahal (CLOB
        // JSON, hitungan lab/rad) TIDAK di sini — dihitung di rows() hanya untuk baris
        // halaman aktif. CLOB di query besar memicu ORA-01555 saat kunjungan lain sedang
        // disimpan (kasus Pelayanan RJ 2026-10-26).
        $query = DB::table('rstxn_ugdhdrs as h')
            ->join('rsmst_pasiens as p', 'p.reg_no', '=', 'h.reg_no')
            ->leftJoin('rsmst_polis as po', 'po.poli_id', '=', 'h.poli_id')
            ->leftJoin('rsmst_doctors as d', 'd.dr_id', '=', 'h.dr_id')
            ->leftJoin('rsmst_klaimtypes as k', 'k.klaim_id', '=', 'h.klaim_id')
            ->select(['h.rj_no', 'h.nobooking', DB::raw("to_char(h.rj_date,'dd/mm/yyyy hh24:mi:ss') as rj_date_display"), 'h.reg_no', 'p.reg_name', 'p.sex', 'p.address', DB::raw("to_char(p.birth_date,'dd/mm/yyyy') as birth_date"), 'po.poli_desc', 'd.dr_name', 'h.klaim_id', 'h.rj_status', 'h.vno_sep', 'k.klaim_desc', 'k.klaim_status'])
            ->whereBetween('h.rj_date', [$start, $end])
            ->orderBy('d.dr_name', 'desc')
            ->orderBy('h.rj_date', 'desc')
            ->orderBy('h.no_antrian', 'asc');

        if ($this->filterStatus !== '') {
            $query->where($statusColumn, $this->filterStatus);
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

        if ($this->filterPoli !== '') {
            $query->where('h.poli_id', $this->filterPoli);
        }

        if ($this->filterDokter !== '') {
            $query->where('h.dr_id', $this->filterDokter);
        }

        $search = trim($this->searchKeyword);
        if ($search !== '' && mb_strlen($search) >= 2) {
            $keyword = mb_strtoupper($search);
            $query->where(function ($subQuery) use ($search, $keyword) {
                if (ctype_digit($search)) {
                    $subQuery->orWhere('h.rj_no', 'like', "%{$search}%")->orWhere('h.reg_no', 'like', "%{$search}%");
                }
                $subQuery->orWhere(DB::raw('UPPER(h.rj_no)'), 'like', "%{$keyword}%")
                    ->orWhere(DB::raw('UPPER(h.reg_no)'), 'like', "%{$keyword}%")
                    ->orWhere(DB::raw('UPPER(p.reg_name)'), 'like', "%{$keyword}%")
                    ->orWhere(DB::raw('UPPER(h.vno_sep)'), 'like', "%{$keyword}%")
                    ->orWhere(DB::raw('UPPER(h.nobooking)'), 'like', "%{$keyword}%");
                // Nomor panjang baru dicari mulai 7 karakter, supaya No RM / No transaksi tidak ikut cocok ke potongan nomor lain.
                if (mb_strlen($search) >= 7) {
                    $subQuery->orWhere('p.nik_bpjs', 'like', "%{$keyword}%")
                        ->orWhere('p.nokartu_bpjs', 'like', "%{$keyword}%")
                        ->orWhere('p.no_jkn', 'like', "%{$keyword}%");
                }
            });
        }

        return $query;
    }

    private function dateRange(): array
    {
        // Mode 'harian' → range satu hari (startOfDay..endOfDay)
        // Mode 'bulanan' → range satu bulan (startOfMonth..endOfMonth)
        if ($this->filterMode === 'harian') {
            try {
                $d = Carbon::createFromFormat('d/m/Y', trim($this->filterTanggal))->startOfDay();
            } catch (\Exception $e) {
                $d = Carbon::now()->startOfDay();
            }
            return [$d, (clone $d)->endOfDay()];
        }

        try {
            $d = Carbon::createFromFormat('m/Y', trim($this->filterBulan))->startOfMonth();
        } catch (\Exception $e) {
            $d = Carbon::now()->startOfMonth();
        }
        return [$d, (clone $d)->endOfMonth()];
    }

    #[Computed]
    public function rows()
    {
        // Paginate DB-level — JSON decode hanya untuk page aktif (~10 row),
        // bukan seluruh record bulan itu.
        $paginator = $this->baseQuery()->paginate($this->itemsPerPage);

        $rjNoHalaman = $paginator->getCollection()->pluck('rj_no')->all();

        // CLOB JSON dibaca terpisah, hanya untuk baris halaman ini. Gagal sekaligus →
        // transformRow mengambil ulang per baris; satu baris gagal tak menjatuhkan daftar.
        $jsonPerRjNo = $this->bacaJsonKunjunganUGD($rjNoHalaman);

        $labPerRjNo = DB::table('lbtxn_checkuphdrs')
            ->whereIn('ref_no', $rjNoHalaman)
            ->where('status_rjri', 'UGD')
            ->where('checkup_status', '!=', 'B')
            ->groupBy('ref_no')
            ->selectRaw('ref_no, COUNT(*) as jumlah')
            ->pluck('jumlah', 'ref_no')
            ->all();

        $radPerRjNo = DB::table('rstxn_ugdrads')
            ->whereIn('rj_no', $rjNoHalaman)
            ->groupBy('rj_no')
            ->selectRaw('rj_no, COUNT(*) as jumlah')
            ->pluck('jumlah', 'rj_no')
            ->all();

        $paginator->setCollection(
            $paginator->getCollection()->map(function ($row) use ($jsonPerRjNo, $labPerRjNo, $radPerRjNo) {
                $row->lab_status = (int) ($labPerRjNo[$row->rj_no] ?? 0);
                $row->rad_status = (int) ($radPerRjNo[$row->rj_no] ?? 0);

                return $this->transformRow($row, $jsonPerRjNo);
            })
        );

        // Status berkas BPJS (semua slot) untuk review — bagian dokumen bulanan.
        $rjNos = $paginator->getCollection()->pluck('rj_no')->filter()->values()->all();
        if (!empty($rjNos)) {
            $berkas = DB::table('rstxn_ugduploadbpjses')
                ->select('rj_no', 'seq_file')
                ->whereIn('rj_no', $rjNos)
                ->whereNotNull('uploadbpjs')
                ->get()
                ->groupBy('rj_no');

            $paginator->getCollection()->each(function ($row) use ($berkas) {
                $row->berkas_uploaded = collect($berkas[$row->rj_no] ?? [])->pluck('seq_file')->map(fn($seqFile) => (int) $seqFile)->all();
            });
        }

        return $paginator;
    }

    private function transformRow($row, array $jsonPerRjNo)
    {
        // Locator basi (ORA-01555/ORA-22924) → helper mengambil ulang per baris.
        $jsonRaw = $jsonPerRjNo[$row->rj_no] ?? '';
        $json = json_decode($jsonRaw ?: '{}', true) ?? [];
        $row->berkas_uploaded = []; // seq_file berkas BPJS yang sudah di-upload (utk review)

        $row->admin_user = isset($json['AdministrasiRj']) ? $json['AdministrasiRj']['userLog'] ?? '✔' : '-';
        $row->administrasi_detail = $json['AdministrasiRj'] ?? null;

        $row->diagnosis = isset($json['diagnosis']) && is_array($json['diagnosis']) ? implode('# ', array_column($json['diagnosis'], 'icdX')) : '-';
        $row->diagnosis_free_text = $json['diagnosisFreeText'] ?? '-';
        $row->procedure = isset($json['procedure']) && is_array($json['procedure']) ? implode('# ', array_column($json['procedure'], 'procedureId')) : '-';
        $row->procedure_free_text = $json['procedureFreeText'] ?? '-';

        $row->status_text = ['A' => 'Antrian', 'L' => 'Selesai', 'F' => 'Batal', 'I' => 'Transfer Inap'][$row->rj_status] ?? 'Pelayanan';
        $row->status_variant = ['A' => 'warning', 'L' => 'success', 'F' => 'danger', 'I' => 'brand'][$row->rj_status] ?? 'gray';

        return $row;
    }

    /* -------------------------
     | Master data for filters
     * ------------------------- */
    #[Computed]
    public function poliList()
    {
        return DB::table('rsmst_polis')->select('poli_id', 'poli_desc', 'spesialis_status')->orderBy('poli_desc')->get();
    }

    #[Computed]
    public function dokterList()
    {
        // NOTE: dokterList HANYA depend pada range bulan — "semua dokter yang
        // praktek di bulan tersebut". Filter lain (status, klaim, poli, searchKeyword)
        // sengaja TIDAK dipakai supaya opsi dropdown stabil: user bisa pindah-pindah
        // status/klaim tanpa kehilangan dokter yang sudah dipilih, meskipun query
        // utama jadi kosong.
        [$start, $end] = $this->dateRange();
        return DB::table('rstxn_ugdhdrs')
            ->select(
                'rstxn_ugdhdrs.dr_id',
                DB::raw('MAX(rsmst_doctors.dr_name) as dr_name'),
                'rstxn_ugdhdrs.poli_id',
                DB::raw('MAX(rsmst_polis.poli_desc) as poli_desc'),
                DB::raw('COUNT(DISTINCT rstxn_ugdhdrs.rj_no) as total_pasien'),
            )
            ->join('rsmst_doctors', 'rsmst_doctors.dr_id', '=', 'rstxn_ugdhdrs.dr_id')
            ->join('rsmst_polis', 'rsmst_polis.poli_id', '=', 'rstxn_ugdhdrs.poli_id')
            ->whereBetween('rstxn_ugdhdrs.rj_date', [$start, $end])
            ->groupBy('rstxn_ugdhdrs.dr_id', 'rstxn_ugdhdrs.poli_id')
            ->orderBy('poli_desc')
            ->orderBy('dr_name')
            ->get();
    }

    #[Computed]
    public function klaimList()
    {
        return DB::table('rsmst_klaims')->select('klaim_id', 'klaim_name')->where('active_status', '1')->orderBy('klaim_name')->get();
    }

    public function cetakEtiket(string $regNo): void
    {
        $this->dispatch('cetak-etiket.open', regNo: $regNo);
    }
};
?>

{{-- ✅ wire:key di level paling atas — seluruh halaman re-render saat filter berubah --}}
{{-- Child components aman karena punya static wire:key masing-masing              --}}
<div>
    <x-page-title
        title="Daftar Pasien UGD — Casemix"
        subtitle="Filter Bulanan (mm/yyyy) atau Harian (dd/mm/yyyy). Pencarian: No UGD / No RM / Nama / No SEP." />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-2 pb-6">

            {{-- TOOLBAR --}}
            <div
                class="sticky z-30 px-4 py-3 bg-surface-soft border-b border-hairline top-20 dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-end gap-3 lg:flex-nowrap lg:gap-2" wire:key="{{ $this->renderKey('daftar-ugd-bulanan-toolbar', []) }}">

                    {{-- SEARCH --}}
                    <div class="w-full sm:flex-1 sm:min-w-0">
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
                                placeholder="Cari No Pelayanan / No UGD / No RM / Nama / NIK / No BPJS / No SEP..." />
                        </div>
                    </div>

                    {{-- MODE FILTER: Bulanan / Harian --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Mode" />
                        <div class="inline-flex mt-1 rounded-lg overflow-hidden border border-gray-300 dark:border-gray-600">
                            <button type="button" wire:click="$set('filterMode', 'bulanan')"
                                class="px-3 py-1.5 text-xs font-medium transition-colors
                                    {{ $filterMode === 'bulanan' ? 'bg-brand text-white dark:bg-brand-lime dark:text-gray-900' : 'bg-canvas text-muted hover:bg-surface-soft dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-gray-700' }}">
                                Bulanan
                            </button>
                            <button type="button" wire:click="$set('filterMode', 'harian')"
                                class="px-3 py-1.5 text-xs font-medium transition-colors border-l border-gray-300 dark:border-gray-600
                                    {{ $filterMode === 'harian' ? 'bg-brand text-white dark:bg-brand-lime dark:text-gray-900' : 'bg-canvas text-muted hover:bg-surface-soft dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-gray-700' }}">
                                Harian
                            </button>
                        </div>
                    </div>

                    {{-- FILTER BULAN (mm/yyyy) atau TANGGAL (dd/mm/yyyy) --}}
                    @if ($filterMode === 'bulanan')
                        <div class="w-full sm:w-auto">
                            <x-input-label value="Bulan" />
                            <div class="relative mt-1">
                                <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                                    <svg class="w-4 h-4 text-body" fill="none" stroke="currentColor"
                                        viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                    </svg>
                                </div>
                                <x-text-input type="text" wire:model.live.debounce.500ms="filterBulan"
                                    class="block w-full pl-10 sm:w-36" placeholder="mm/yyyy" maxlength="7" />
                            </div>
                        </div>
                    @else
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
                                <x-text-input type="text" wire:model.live.debounce.500ms="filterTanggal"
                                    class="block w-full pl-10 sm:w-44" placeholder="dd/mm/yyyy" maxlength="10" />
                            </div>
                        </div>
                    @endif

                    {{-- FILTER STATUS — opsi berbeda berdasarkan role --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Status" />
                        <x-select-input wire:model.live="filterStatus" class="w-full mt-1 sm:w-28">
                            <option value="">Semua</option>
                            <option value="A">Antrian</option>
                            <option value="L">Selesai</option>
                            <option value="F">Batal</option>
                            <option value="I">Transfer Inap</option>
                        </x-select-input>
                    </div>

                    {{-- FILTER KLAIM (BPJS / UMUM) --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Klaim" />
                        <x-select-input wire:model.live="filterKlaim" class="w-full mt-1 sm:w-28">
                            <option value="">Semua</option>
                            <option value="BPJS">BPJS</option>
                            <option value="UMUM">UMUM</option>
                        </x-select-input>
                    </div>

                    {{-- FILTER DOKTER --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Dokter" />
                        <x-select-input wire:model.live="filterDokter" class="w-full mt-1 sm:w-40">
                            <option value="">Semua Dokter</option>
                            @foreach ($this->dokterList as $dokter)
                                <option value="{{ $dokter->dr_id }}">{{ $dokter->dr_name }}</option>
                            @endforeach
                        </x-select-input>
                    </div>

                    {{-- RIGHT ACTIONS --}}
                    <div class="flex items-end gap-2 ml-auto shrink-0">
                        {{-- Tombol standar Refresh + Reset (komponen; tanpa label kolom) --}}
                        {{-- Ikon saja (hemat lebar baris filter); keterangan di tooltip --}}
                        <x-outline-button type="button" wire:click="unduhExcel" wire:loading.attr="disabled" wire:target="unduhExcel"
                            class="!px-3" title="Unduh Excel — daftar kunjungan sesuai filter (CSV)" aria-label="Unduh Excel">
                            <x-ikon nama="unduh" wire:loading.class="animate-pulse" wire:target="unduhExcel" />
                        </x-outline-button>

                        @if ($filterMode === 'bulanan' && GabungMassalLatar::kodePeriode($filterBulan))
                            @can('ugd.daftar-bulanan.bukaBerkasBpjs')
                                <span title="Gabung Berkas Massal {{ $filterBulan }} — satu PDF per kunjungan, dikemas ZIP">
                                    <x-confirm-button variant="outline" action="mulaiGabungMassal()" title="Gabung Berkas Massal BPJS UGD"
                                        message="Gabungkan berkas BPJS seluruh kunjungan {{ $filterBulan }} sesuai filter Status & Klaim (filter Dokter dan pencarian tidak dipakai)? Proses berjalan di latar dengan prioritas rendah (tidak mengganggu layanan) dan menimpa hasil sebelumnya bulan ini."
                                        confirmText="Ya, Mulai" class="!px-3" aria-label="Gabung Berkas Massal">
                                        <x-ikon nama="gabung" />
                                    </x-confirm-button>
                                </span>
                            @endcan
                        @endif

                        <x-toolbar-refresh-reset :label="null" />

                        <div class="w-20">
                            <x-select-input wire:model.live="itemsPerPage">
                                <option value="5">5</option>
                                <option value="10">10</option>
                                <option value="15">15</option>
                                <option value="20">20</option>
                                <option value="25">25</option>
                                <option value="50">50</option>
                                <option value="100">100</option>
                            </x-select-input>
                        </div>

                        {{-- Create disabled: modul ini read-only untuk casemix/admin/tu --}}
                    </div>

                </div>
            </div>

            {{-- TABLE WRAPPER --}}
            <div
                class="mt-4 flex flex-col flex-1 min-h-0 bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900">

                {{-- GABUNG BERKAS MASSAL (per bulan, proses latar) — tombol mulai ada di toolbar (ikon) --}}
                @if ($filterMode === 'bulanan' && ($periodeGabung = GabungMassalLatar::kodePeriode($filterBulan)))
                    @can('ugd.daftar-bulanan.bukaBerkasBpjs')
                        <x-casemix.panel-gabung-massal :bulan="$filterBulan" :kunci="'ugd-' . $periodeGabung" class="rounded-t-2xl"
                            :status="$this->statusGabungMassal()" :urlUnduh="route('casemix.berkas-bpjs.unduh-gabung', ['ugd', $periodeGabung])" />
                    @endcan
                @endif

                <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                    {{-- table-fixed: lebar kolom tidak ikut isi baris, teks panjang turun ke bawah.
                         Status Layanan tanpa lebar = mengambil sisa ruang. --}}
                    <table class="w-full min-w-[1200px] table-fixed break-words text-sm">

                        <thead class="sticky top-0 z-10 [&_th]:bg-surface-card dark:[&_th]:bg-gray-800">
                            <tr
                                class="text-sm font-semibold tracking-wide text-left text-muted uppercase dark:text-gray-300">
                                <th class="w-[22%] px-6 py-3">Pasien</th>
                                <th class="w-[20%] px-6 py-3">Poli</th>
                                <th class="px-6 py-3">Status Layanan</th>
                                <th class="w-[14%] px-6 py-3">Tindak Lanjut</th>
                                <th class="w-[230px] px-6 py-3 text-center">Action</th>
                            </tr>
                        </thead>

                        <tbody class="divide-y divide-hairline dark:divide-gray-700">
                            @forelse($this->rows as $row)
                                <tr wire:key="daftar-ugd-bulanan-{{ $row->rj_no ?? $loop->index }}" class="transition hover:bg-surface-soft dark:hover:bg-gray-800/50">

                                    {{-- PASIEN --}}
                                    <td class="px-6 py-6 space-y-3 align-top">
                                        <div class="space-y-1">
                                            <x-list.identitas-pasien :regNo="$row->reg_no" :nama="$row->reg_name"
                                                :sex="$row->sex" :tglLahir="$row->birth_date"
                                                :alamat="$row->address" :collapseUmur="false" />
                                        </div>
                                    </td>

                                    {{-- POLI --}}
                                    <td class="px-6 py-6 space-y-2 align-top">
                                        <div class="text-sm font-semibold text-brand dark:text-emerald-400">
                                            {{ $row->poli_desc ?? '-' }}
                                        </div>
                                        <div class="text-sm text-muted dark:text-gray-400">
                                            {{ $row->dr_name ?? '-' }}
                                        </div>
                                        <div>
                                            <x-list.klaim-badge :status="$row->klaim_status" :desc="$row->klaim_desc" :id="$row->klaim_id" />
                                        </div>
                                        <x-list.sep-spri :sep="$row->vno_sep" />
                                        <div class="flex flex-wrap gap-2">
                                            @if ($row->lab_status)
                                                <x-badge variant="alternative">Laborat</x-badge>
                                            @endif
                                            @if ($row->rad_status)
                                                <x-badge variant="brand">Radiologi</x-badge>
                                            @endif
                                        </div>
                                    </td>

                                    {{-- STATUS LAYANAN --}}
                                    <td class="px-6 py-6 space-y-2 align-top">
                                        <div class="text-sm text-muted dark:text-gray-400">
                                            No. Pelayanan: <span class="font-mono text-body dark:text-gray-200">{{ $row->nobooking ?: '-' }}</span>
                                        </div>
                                        <div class="flex items-center gap-3">
                                            <span class="text-sm text-body dark:text-gray-400">
                                                {{ $row->rj_date_display ?? '-' }}
                                            </span>
                                            <x-badge :variant="$row->status_variant">
                                                {{ $row->status_text }}
                                            </x-badge>
                                        </div>

                                        <div class="grid grid-cols-2 gap-3 pt-1">
                                            <div class="text-xs text-muted dark:text-gray-400">
                                                <span class="font-semibold">Diagnosa:</span><br>
                                                {{ $row->diagnosis }} / {{ $row->diagnosis_free_text }}
                                            </div>

                                            <div class="text-xs text-muted dark:text-gray-400">
                                                <span class="font-semibold">Procedure:</span><br>
                                                {{ $row->procedure }} / {{ $row->procedure_free_text }}
                                            </div>
                                        </div>
                                    </td>

                                    {{-- TINDAK LANJUT --}}
                                    <td class="px-6 py-6 space-y-2 align-top">
                                        @if ($row->admin_user && $row->admin_user !== '-')
                                            <div class="text-sm text-muted dark:text-gray-400">
                                                Administrasi :
                                                <span class="font-semibold text-ink dark:text-gray-200">
                                                    {{ $row->admin_user }}
                                                </span>
                                            </div>
                                        @endif

                                        @if (!empty($row->administrasi_detail['userLogDate']))
                                            <div class="text-xs text-body dark:text-gray-400">
                                                Waktu administrasi: {{ $row->administrasi_detail['userLogDate'] }}
                                            </div>
                                        @endif

                                        {{-- Berkas BPJS ter-upload — badge per jenis (semua slot) --}}
                                        @php
                                            $berkasLabels = [1 => 'SEP', 2 => 'GROUPING', 3 => 'REKAM MEDIS', 4 => 'SKDP', 5 => 'LAIN-LAIN'];
                                            $berkasTerupload = $row->berkas_uploaded ?? [];
                                        @endphp
                                        @if (!empty($berkasTerupload))
                                            <div class="flex flex-wrap items-center gap-1 mt-2" title="Berkas BPJS sudah di-upload">
                                                @foreach ($berkasLabels as $seqFile => $labelBerkas)
                                                    @if (in_array($seqFile, $berkasTerupload, true))
                                                        <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded border text-[10px] font-semibold bg-brand-green/10 text-brand-green border-brand-green/30 dark:bg-brand-lime/15 dark:text-brand-lime dark:border-brand-lime/30">
                                                            <svg class="w-2.5 h-2.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>
                                                            {{ $labelBerkas }}
                                                        </span>
                                                    @endif
                                                @endforeach
                                            </div>
                                        @endif

                                        {{-- Tindak Lanjut + No SKDP BPJS sengaja di-hide di Casemix Daftar Bulanan
                                             — info tsb tidak relevan untuk alur casemix. --}}
                                    </td>

                                    {{-- ACTION --}}
                                    <td class="px-6 py-6 align-top">
                                        <div class="flex items-center gap-4">

                                            {{-- Cetak Etiket --}}
                                                <x-cetak-button wire:click="cetakEtiket('{{ $row->reg_no }}')" label="Etiket" />

                                                {{-- Dropdown Aksi --}}
                                                <x-dropdown position="left" width="w-[500px]" :melayang="true">
                                                    <x-slot name="trigger">
                                                        <x-secondary-button type="button" class="p-2.5">
                                                            <svg class="w-5 h-5" fill="currentColor"
                                                                viewBox="0 0 20 20">
                                                                <path
                                                                    d="M6 10a2 2 0 11-4 0 2 2 0 014 0zM12 10a2 2 0 11-4 0 2 2 0 014 0zM16 12a2 2 0 100-4 2 2 0 000 4z" />
                                                            </svg>
                                                        </x-secondary-button>
                                                    </x-slot>

                                                    <x-slot name="content">
                                                        <div class="p-2 space-y-2">

                                                            {{-- Kepala menu: pasien yang dituju aksi-aksi di bawah ini --}}
                                                            <x-list.identitas-aksi :regNo="$row->reg_no" :nama="$row->reg_name" :sex="$row->sex"
                                                                jalur="UGD" />

                                                            {{-- GRID 2 KOLOM --}}
                                                            <div class="grid grid-cols-2 gap-1 items-stretch">
                                                            @can('ugd.daftar-bulanan.bukaRekamMedis')
                                                                <x-dropdown-link href="#"
                                                                    wire:click.prevent="openRekamMedis({{ $row->rj_no }})"
                                                                    class="px-3 py-2 text-sm rounded-lg h-full bg-green-50 hover:bg-green-100 dark:bg-green-900/20 dark:hover:bg-green-900/40">
                                                                    <div class="flex items-start gap-2">
                                                                        <svg class="w-5 h-5 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01" />
                                                                        </svg>
                                                                        <span class="min-w-0">
                                                                            <span class="block font-semibold">Rekam Medis</span>
                                                                            <span class="block text-xs font-normal text-muted dark:text-gray-400">Pasien</span>
                                                                        </span>
                                                                    </div>
                                                                </x-dropdown-link>
                                                            @endcan

                                                            @can('ugd.daftar-bulanan.bukaAdministrasi')
                                                                @if ($row->rj_status === 'L')
                                                                <x-dropdown-link href="#"
                                                                    wire:click.prevent="openAdministrasi({{ $row->rj_no }})"
                                                                    class="px-3 py-2 text-sm rounded-lg h-full bg-sky-50 hover:bg-sky-100 dark:bg-sky-900/30 dark:hover:bg-sky-900/40">
                                                                    <div class="flex items-start gap-2">
                                                                        <svg class="w-5 h-5 mt-0.5 shrink-0 text-sky-700" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 17v-2a4 4 0 014-4h6m0 0l-3-3m3 3l-3 3M3 6a2 2 0 012-2h6l2 2h6a2 2 0 012 2v8a2 2 0 01-2 2H5a2 2 0 01-2-2V6z" />
                                                                        </svg>
                                                                        <span class="min-w-0">
                                                                            <span class="block font-semibold">Administrasi</span>
                                                                            <span class="block text-xs font-normal text-muted dark:text-gray-400">Lihat Tagihan (Read-only)</span>
                                                                        </span>
                                                                    </div>
                                                                </x-dropdown-link>
                                                                @endif
                                                            @endcan

                                                            @can('ugd.daftar-bulanan.bukaBerkasBpjs')
                                                                <x-dropdown-link href="#"
                                                                    wire:click.prevent="openBerkasBpjs({{ $row->rj_no }})"
                                                                    class="px-3 py-2 text-sm rounded-lg h-full bg-amber-50 hover:bg-amber-100 dark:bg-amber-900/30 dark:hover:bg-amber-900/40">
                                                                    <div class="flex items-start gap-2">
                                                                        <svg class="w-5 h-5 mt-0.5 shrink-0 text-amber-700" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                                                        </svg>
                                                                        <span class="min-w-0">
                                                                            <span class="block font-semibold">Berkas BPJS</span>
                                                                            <span class="block text-xs font-normal text-muted dark:text-gray-400">SEP / Klaim / RM / SKDP / Lain</span>
                                                                        </span>
                                                                    </div>
                                                                </x-dropdown-link>
                                                            @endcan

                                                            @can('idrg.kirim')
                                                                @if (($row->klaim_status === 'BPJS' || $row->klaim_id === 'JM') && $row->rj_status === 'L')
                                                                <x-dropdown-link href="#"
                                                                    wire:click.prevent="openIdrg('{{ $row->rj_no }}')"
                                                                    class="px-3 py-2 text-sm rounded-lg h-full bg-brand/5 hover:bg-brand/10 dark:bg-brand-lime/10 dark:hover:bg-brand-lime/20">
                                                                    <div class="flex items-start gap-2">
                                                                        <svg class="w-5 h-5 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                                                        </svg>
                                                                        <span class="min-w-0">
                                                                            <span class="block font-semibold">Kirim iDRG / INACBG</span>
                                                                            <span class="block text-xs font-normal text-muted dark:text-gray-400">E-Klaim Kemenkes</span>
                                                                        </span>
                                                                    </div>
                                                                </x-dropdown-link>
                                                                @endif
                                                            @endcan
                                                        </div>
                                                    </x-slot>
                                                </x-dropdown>

                                        </div>
                                    </td>

                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="px-6 py-16">
                                        <div class="flex flex-col items-center justify-center gap-3">
                                            <svg class="w-12 h-12 text-muted-soft" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M20 13V6a2 2 0 00-2-2H6a2 2 0 00-2 2v7m16 0v5a2 2 0 01-2 2H6a2 2 0 01-2-2v-5m16 0h-2.586a1 1 0 00-.707.293l-2.414 2.414a1 1 0 01-.707.293h-3.172a1 1 0 01-.707-.293l-2.414-2.414A1 1 0 006.586 13H4" /></svg>
                                            <p class="text-base font-medium text-muted dark:text-gray-400">Belum ada data</p>
                                        </div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>

                    </table>
                </div>

                {{-- PAGINATION --}}
                <div
                    class="sticky bottom-0 z-10 px-4 py-3 bg-canvas border-t border-hairline rounded-b-2xl dark:bg-gray-900 dark:border-gray-700">
                    {{ $this->rows->links() }}
                </div>

            </div>

            {{-- Sibling action components — listen event dispatch dari main --}}
            <livewire:pages::transaksi.ugd.daftar-ugd.idrg-ugd-actions wire:key="idrg-ugd-actions" />
            <livewire:pages::transaksi.ugd.emr-ugd.log-aktivitas.log-aktivitas-ugd wire:key="log-aktivitas-ugd" />
            {{-- Rekam Medis: modal EMR + Coding SATUSEHAT UGD sama dengan Pelayanan UGD (listen 'emr-ugd.rekam-medis.open');
                 Modul Dokumen ikut dipasang karena tombolnya ada di footer EMR. --}}
            <livewire:pages::transaksi.ugd.emr-coding-ugd.emr-coding-ugd wire:key="emr-coding-ugd" />
            {{-- Sesudah emr-coding: tombol Administrasi di dalam Rekam Medis membuka modal ini — keduanya z-50, yang belakangan di DOM tampil di atas. --}}
            <livewire:pages::transaksi.ugd.administrasi-ugd.administrasi-ugd wire:key="administrasi-ugd-readonly" />
            <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.modul-dokumen-ugd wire:key="modul-dokumen-ugd" />
            <livewire:pages::transaksi.ugd.daftar-ugd-bulanan.berkas-bpjs-ugd-actions
                wire:key="berkas-bpjs-ugd-actions" />

        </div>
    </div>
</div>
