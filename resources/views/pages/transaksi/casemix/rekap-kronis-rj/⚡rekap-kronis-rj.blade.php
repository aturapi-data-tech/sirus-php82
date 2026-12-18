<?php
// resources/views/pages/transaksi/casemix/rekap-kronis-rj/⚡rekap-kronis-rj.blade.php
// Rekap Obat Kronis Rawat Jalan — Casemix. Menampung DUA model kronis dalam satu daftar:
//   LAMA → kunjungan didaftarkan ulang dengan klaim berstatus KRONIS (rsmst_klaimtypes.klaim_status, mis. KR);
//          seluruh obat kunjungan = obat kronis.
//   BARU → satu kunjungan BPJS, apotek membagi qty obat (status_kronis 'Y' di header rstxn_rjhdrs,
//          per obat qty_bpjs = paket INA-CBG, qty_kronis = luar paket). Obat kronis = porsi qty_kronis.
// Hanya lihat + unduh CSV; belum menyentuh iDRG maupun piutang. Per kunjungan: Berkas Kronis &
// Apotek Online (klaim obat ke BPJS apotek-rest, modal apotek-online-rj-actions).

use Livewire\Component;
use Livewire\WithPagination;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Session;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Query\Builder;
use Carbon\Carbon;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Support\Casemix\KronisRj;
use App\Support\Casemix\GabungKronisRjMassal;
use App\Support\Casemix\GabungMassalLatar;
use App\Support\OracleLob;

new class extends Component {
    use WithPagination, WithRenderVersioningTrait;

    public array $renderVersions = [];
    protected array $renderAreas = ['rekap-kronis-rj-toolbar'];

    /* Dipersist per-tab (Session) — komponen di-unmount saat pindah tab di /casemix. */
    #[Session(key: 'rekap-kronis-rj-searchKeyword')]
    public string $searchKeyword = '';
    #[Session(key: 'rekap-kronis-rj-filterMode')]
    public string $filterMode = 'bulanan'; // 'bulanan' | 'harian'
    #[Session(key: 'rekap-kronis-rj-filterBulan')]
    public string $filterBulan = ''; // mm/yyyy
    #[Session(key: 'rekap-kronis-rj-filterTanggal')]
    public string $filterTanggal = ''; // dd/mm/yyyy
    #[Session(key: 'rekap-kronis-rj-filterStatus')]
    public string $filterStatus = 'L'; // default: Selesai
    #[Session(key: 'rekap-kronis-rj-filterModel')]
    public string $filterModel = ''; // '' semua | 'BARU' | 'LAMA'
    #[Session(key: 'rekap-kronis-rj-filterDokter')]
    public string $filterDokter = '';
    #[Session(key: 'rekap-kronis-rj-itemsPerPage')]
    public int $itemsPerPage = 25;

    /** Syarat model kronis — sumber tunggal di App\Support\Casemix\KronisRj (dipakai juga Gabung Berkas Massal). */
    private const SYARAT_LAMA = KronisRj::SYARAT_LAMA;
    private const SYARAT_BARU = KronisRj::SYARAT_BARU;

    public function mount(): void
    {
        $this->registerAreas($this->renderAreas);
        $this->filterBulan = $this->filterBulan ?: Carbon::now()->format('m/Y');
        $this->filterTanggal = $this->filterTanggal ?: Carbon::now()->format('d/m/Y');
    }

    public function updatedFilterMode(): void { $this->segarkan(); }
    public function updatedFilterBulan(): void { $this->segarkan(); }
    public function updatedFilterTanggal(): void { $this->segarkan(); }
    public function updatedFilterStatus(): void { $this->segarkan(); }
    public function updatedFilterModel(): void { $this->segarkan(); }
    public function updatedFilterDokter(): void { $this->segarkan(); }
    public function updatedItemsPerPage(): void { $this->segarkan(); }
    public function updatedSearchKeyword(): void { $this->resetPage(); }

    private function segarkan(): void
    {
        $this->resetPage();
        $this->incrementVersion('rekap-kronis-rj-toolbar');
    }

    public function resetFilters(): void
    {
        $this->reset(['searchKeyword', 'filterStatus', 'filterModel', 'filterDokter']);
        $this->filterMode = 'bulanan';
        $this->filterBulan = Carbon::now()->format('m/Y');
        $this->filterTanggal = Carbon::now()->format('d/m/Y');
        $this->segarkan();
    }

    private function dateRange(): array
    {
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

    /** Header kunjungan kronis sesuai filter — dipakai daftar, ringkasan, dan unduhan. */
    private function headerQuery(): Builder
    {
        [$start, $end] = $this->dateRange();

        $query = DB::table('rstxn_rjhdrs as h')
            ->leftJoin('rsmst_pasiens as p', 'p.reg_no', '=', 'h.reg_no')
            ->leftJoin('rsmst_polis as po', 'po.poli_id', '=', 'h.poli_id')
            ->leftJoin('rsmst_doctors as d', 'd.dr_id', '=', 'h.dr_id')
            ->leftJoin('rsmst_klaimtypes as k', 'k.klaim_id', '=', 'h.klaim_id')
            ->whereBetween('h.rj_date', [$start, $end]);

        if ($this->filterModel === 'LAMA') {
            $query->whereRaw(self::SYARAT_LAMA);
        } elseif ($this->filterModel === 'BARU') {
            $query->whereRaw(self::SYARAT_BARU);
        } else {
            $query->whereRaw('(' . self::SYARAT_LAMA . ' OR ' . self::SYARAT_BARU . ')');
        }

        if ($this->filterStatus !== '') {
            $query->where('h.rj_status', $this->filterStatus);
        }
        if ($this->filterDokter !== '') {
            $query->where('h.dr_id', $this->filterDokter);
        }

        $search = trim($this->searchKeyword);
        if (mb_strlen($search) >= 2) {
            $kw = mb_strtoupper($search);
            $query->where(function ($q) use ($kw) {
                $q->orWhere(DB::raw('UPPER(h.rj_no)'), 'like', "%{$kw}%")
                    ->orWhere(DB::raw('UPPER(h.reg_no)'), 'like', "%{$kw}%")
                    ->orWhere(DB::raw('UPPER(p.reg_name)'), 'like', "%{$kw}%")
                    ->orWhere(DB::raw('UPPER(h.vno_sep)'), 'like', "%{$kw}%")
                    ->orWhere(DB::raw('UPPER(h.nobooking)'), 'like', "%{$kw}%");
            });
        }

        return $query;
    }

    /** Nilai obat kronis satu baris obat: LAMA = seluruh qty, BARU = qty_kronis bila status_kronis 'Y'. */
    private function ekspresiNilaiKronis(): string
    {
        return 'CASE WHEN ' . self::SYARAT_LAMA . " THEN NVL(o.qty, 0) * NVL(o.price, 0)
                     WHEN NVL(o.status_kronis, 'N') = 'Y' THEN NVL(o.qty_kronis, 0) * NVL(o.price, 0)
                     ELSE 0 END";
    }

    #[Computed]
    public function rows()
    {
        $paginator = $this->headerQuery()
            ->select([
                'h.rj_no', 'h.nobooking', 'h.reg_no', 'p.reg_name', 'p.sex', 'p.address',
                DB::raw("to_char(p.birth_date,'dd/mm/yyyy') as birth_date"),
                DB::raw("to_char(h.rj_date,'dd/mm/yyyy') as rj_date_display"),
                'h.vno_sep', 'h.rj_status', 'po.poli_desc', 'd.dr_name', 'k.klaim_desc',
                DB::raw('CASE WHEN ' . self::SYARAT_LAMA . " THEN 'LAMA' ELSE 'BARU' END as model_kronis"),
            ])
            ->orderByDesc('h.rj_date')
            ->orderByDesc('h.rj_no')
            ->paginate($this->itemsPerPage);

        // Rincian obat — hanya untuk kunjungan di halaman aktif.
        $rjNoList = collect($paginator->items())->pluck('rj_no')->all();
        $obatPerKunjungan = empty($rjNoList)
            ? collect()
            : DB::table('rstxn_rjobats as o')
                ->leftJoin('immst_products as m', 'm.product_id', '=', 'o.product_id')
                ->whereIn('o.rj_no', $rjNoList)
                ->orderBy('o.rjobat_dtl')
                ->get(['o.rj_no', 'm.product_name', 'o.qty', 'o.price', 'o.status_kronis', 'o.qty_kronis', 'o.qty_bpjs'])
                ->groupBy('rj_no');

        // Status Apotek Online dari node JSON — hanya untuk halaman aktif (penandaMany: aman ORA-22924).
        // 2 = sudah punya No. SJP, 1 = draf tersimpan, 0 = belum.
        $penandaApotek = empty($rjNoList) ? [] : OracleLob::penandaMany('rstxn_rjhdrs', 'rj_no', $rjNoList, [
            'apotek_online' => 'CASE WHEN ' . OracleLob::sqlKunciTerisi('datadaftarpolirj_json', 'noSjp') . " THEN 2
                                     WHEN DBMS_LOB.INSTR(datadaftarpolirj_json, '\"apotekOnline\"') > 0 THEN 1 ELSE 0 END",
        ]);

        $paginator->getCollection()->transform(function ($row) use ($obatPerKunjungan, $penandaApotek) {
            $lama = $row->model_kronis === 'LAMA';
            $obatKronis = [];
            $nilaiBpjs = 0;

            foreach ($obatPerKunjungan->get($row->rj_no, collect()) as $o) {
                $harga = (float) ($o->price ?? 0);
                $split = ($o->status_kronis ?? 'N') === 'Y';
                $qtyKronis = $lama ? (float) $o->qty : ($split ? (float) $o->qty_kronis : 0);
                $qtyBpjs = $lama ? 0 : ($split ? (float) $o->qty_bpjs : (float) $o->qty);

                $nilaiBpjs += $qtyBpjs * $harga;
                if ($qtyKronis > 0) {
                    $obatKronis[] = ['nama' => $o->product_name ?? '-', 'qty' => $qtyKronis, 'harga' => $harga, 'nilai' => $qtyKronis * $harga];
                }
            }

            $row->statusApotekOnline = $penandaApotek[$row->rj_no]['apotek_online'] ?? 0;
            $row->obatKronis = $obatKronis;
            $row->nilaiKronis = array_sum(array_column($obatKronis, 'nilai'));
            $row->nilaiBpjs = $nilaiBpjs;
            return $row;
        });

        return $paginator;
    }

    /* ===============================
     | GABUNG BERKAS MASSAL — proses latar (App\Support\Casemix\GabungKronisRjMassal), tidak membebani
     | request web. Panel di layar membaca status.json lewat polling Alpine ke method #[Renderless]
     | (tanpa render ulang daftar / ringkasan).
     =============================== */
    #[Authorize('rj.daftar-bulanan.bukaBerkasBpjs')]
    #[Renderless]
    public function mulaiGabungMassal(): void
    {
        if ($this->filterMode !== 'bulanan') {
            $this->dispatch('toast', type: 'warning', message: 'Gabung berkas massal hanya per bulan — pilih mode Bulanan.');
            return;
        }
        $user = auth()->user();
        $error = GabungKronisRjMassal::mulai($this->filterBulan, $this->filterModel, $this->filterStatus, (string) ($user->myuser_name ?? $user->name ?? $user->id));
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
        return $periode ? GabungKronisRjMassal::status($periode) : null;
    }

    /** Buka Berkas Kronis (slot 300–399) — model BARU maupun LAMA (KR), format berkas sama. */
    #[Authorize('rj.daftar-bulanan.bukaBerkasBpjs')]
    public function openBerkas(int $rjNo): void
    {
        $this->dispatch('berkas-kronis.open', rjNo: $rjNo);
    }

    /** Buka modal Apotek Online — klaim obat kronis kunjungan ini ke BPJS. */
    #[Authorize('casemix.kronis-rj.kirimApotekOnline')]
    public function openApotekOnline(int $rjNo): void
    {
        $this->dispatch('apotek-online-rj.daftarkan', rjNo: (string) $rjNo);
    }

    /** Modal Apotek Online menyimpan → status tombol di baris ikut segar. */
    #[On('apotek-online-rj.refresh')]
    public function segarkanApotekOnline(): void
    {
        unset($this->rows);
    }

    /** Ringkasan seluruh hasil filter (bukan hanya halaman ini). */
    #[Computed]
    public function ringkasan(): array
    {
        $kunjungan = $this->headerQuery()
            ->selectRaw('COUNT(*) as jumlah, SUM(CASE WHEN ' . self::SYARAT_LAMA . ' THEN 1 ELSE 0 END) as jumlah_lama')
            ->first();

        $nilai = $this->headerQuery()
            ->join('rstxn_rjobats as o', 'o.rj_no', '=', 'h.rj_no')
            ->selectRaw('NVL(SUM(' . $this->ekspresiNilaiKronis() . '), 0) as nilai_kronis')
            ->value('nilai_kronis');

        $jumlah = (int) ($kunjungan->jumlah ?? 0);
        $jumlahLama = (int) ($kunjungan->jumlah_lama ?? 0);

        return [
            'jumlah' => $jumlah,
            'lama' => $jumlahLama,
            'baru' => $jumlah - $jumlahLama,
            'nilai' => (int) round((float) $nilai),
        ];
    }

    #[Computed]
    public function dokterList()
    {
        [$start, $end] = $this->dateRange();
        return DB::table('rstxn_rjhdrs as h')
            ->join('rsmst_doctors as d', 'd.dr_id', '=', 'h.dr_id')
            ->leftJoin('rsmst_klaimtypes as k', 'k.klaim_id', '=', 'h.klaim_id')
            ->whereBetween('h.rj_date', [$start, $end])
            ->whereRaw('(' . self::SYARAT_LAMA . ' OR ' . self::SYARAT_BARU . ')')
            ->select('h.dr_id', 'd.dr_name')->distinct()
            ->orderBy('d.dr_name')->get();
    }

    /**
     * Unduh CSV siap-Excel (pola piutang-pasien: BOM UTF-8 + pemisah ';'), satu baris per obat kronis.
     * LAMA = semua obat kunjungan; BARU = hanya porsi qty_kronis.
     */
    public function unduhExcel(): mixed
    {
        if ($this->ringkasan['jumlah'] === 0) {
            $this->dispatch('toast', type: 'warning', message: 'Tidak ada kunjungan kronis untuk diunduh.');
            return null;
        }

        $sekarang = Carbon::now(config('app.timezone'));
        $tglExport = $sekarang->format('d/m/Y H:i:s');
        $periode = $this->filterMode === 'harian' ? trim($this->filterTanggal) : trim($this->filterBulan);
        $namaBerkas = 'rekap-kronis-rj-' . str_replace('/', '-', $periode) . '-export-' . $sekarang->format('Ymd-His') . '.csv';

        $barisList = $this->headerQuery()
            ->join('rstxn_rjobats as o', 'o.rj_no', '=', 'h.rj_no')
            ->leftJoin('immst_products as m', 'm.product_id', '=', 'o.product_id')
            ->whereRaw('(' . self::SYARAT_LAMA . " OR (NVL(o.status_kronis, 'N') = 'Y' AND NVL(o.qty_kronis, 0) > 0))")
            ->select([
                'h.rj_no', 'h.reg_no', 'p.reg_name', 'h.vno_sep', 'po.poli_desc', 'd.dr_name', 'k.klaim_desc', 'm.product_name', 'o.price',
                DB::raw("to_char(h.rj_date,'dd/mm/yyyy') as rj_date_display"),
                DB::raw('CASE WHEN ' . self::SYARAT_LAMA . " THEN 'LAMA' ELSE 'BARU' END as model_kronis"),
                DB::raw('CASE WHEN ' . self::SYARAT_LAMA . ' THEN NVL(o.qty, 0) ELSE NVL(o.qty_kronis, 0) END as qty_kronis_efektif'),
            ])
            ->orderBy('h.rj_date')
            ->orderBy('h.rj_no')
            ->orderBy('o.rjobat_dtl')
            ->get();

        return response()->streamDownload(function () use ($barisList, $tglExport, $periode) {
            $keluaran = fopen('php://output', 'w');
            fwrite($keluaran, "\xEF\xBB\xBF"); // BOM UTF-8 — tanpa ini Excel membaca sebagai ANSI

            fputcsv($keluaran, ['Tgl Export', 'Periode', 'Model', 'No RJ', 'Tgl RJ', 'No RM', 'Nama Pasien', 'Klaim', 'No SEP', 'Poli', 'Dokter', 'Obat', 'Qty Kronis', 'Harga', 'Nilai Kronis'], ';');

            foreach ($barisList as $baris) {
                $qty = (float) $baris->qty_kronis_efektif;
                $harga = (float) ($baris->price ?? 0);
                fputcsv($keluaran, [
                    $tglExport,
                    $periode,
                    $baris->model_kronis === 'LAMA' ? 'Lama (klaim KR)' : 'Baru (split BPJS)',
                    $baris->rj_no,
                    $baris->rj_date_display,
                    $baris->reg_no,
                    $baris->reg_name,
                    $baris->klaim_desc ?? '',
                    $baris->vno_sep ?? '',
                    $baris->poli_desc ?? '',
                    $baris->dr_name ?? '',
                    $baris->product_name ?? '',
                    $qty,
                    (int) round($harga),
                    (int) round($qty * $harga),
                ], ';');
            }
            fclose($keluaran);
        }, $namaBerkas, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}; ?>

<div>
    <x-page-title title="Rekap Obat Kronis Rawat Jalan — Casemix"
        subtitle="Model lama (didaftar ulang klaim Kronis/KR) dan model baru (kunjungan BPJS dengan obat dibagi BPJS + Kronis di apotek)." />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-2 pb-6">

            {{-- TOOLBAR --}}
            <div class="sticky z-30 px-4 py-3 bg-surface-soft border-b border-hairline top-20 dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-end gap-3 lg:flex-nowrap lg:gap-2" wire:key="{{ $this->renderKey('rekap-kronis-rj-toolbar', []) }}">

                    {{-- SEARCH --}}
                    <div class="w-full sm:flex-1 sm:min-w-0">
                        <x-input-label value="Pencarian" class="sr-only" />
                        <div class="relative mt-1">
                            <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                                <svg class="w-4 h-4 text-body" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                </svg>
                            </div>
                            <x-text-input wire:model.live.debounce.300ms="searchKeyword" class="block w-full pl-10"
                                placeholder="Cari No Pelayanan / No RJ / No RM / Nama Pasien / No SEP..." />
                        </div>
                    </div>

                    {{-- MODE FILTER: Bulanan / Harian --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Mode" />
                        <div class="inline-flex mt-1 overflow-hidden border border-gray-300 rounded-lg dark:border-gray-600">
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

                    {{-- FILTER BULAN / TANGGAL (Tgl Kunjungan) --}}
                    @if ($filterMode === 'bulanan')
                        <div class="w-full sm:w-36 shrink-0">
                            <x-input-label value="Bulan Kunjungan" />
                            <div class="mt-1">
                                <x-text-input type="text" wire:model.live.debounce.500ms="filterBulan" placeholder="mm/yyyy" maxlength="7" />
                            </div>
                        </div>
                    @else
                        <div class="w-full sm:w-44">
                            <x-input-label value="Tanggal Kunjungan" />
                            <div class="mt-1">
                                <x-text-input type="text" wire:model.live.debounce.500ms="filterTanggal" placeholder="dd/mm/yyyy" maxlength="10" />
                            </div>
                        </div>
                    @endif

                    {{-- FILTER MODEL KRONIS --}}
                    <div class="w-full sm:w-40 shrink-0">
                        <x-input-label value="Model Kronis" />
                        <div class="mt-1">
                            <x-select-input wire:model.live="filterModel">
                                <option value="">Semua</option>
                                <option value="BARU">Baru (split BPJS)</option>
                                <option value="LAMA">Lama (klaim KR)</option>
                            </x-select-input>
                        </div>
                    </div>

                    {{-- FILTER STATUS — rj_status --}}
                    <div class="w-full sm:w-28 shrink-0">
                        <x-input-label value="Status" />
                        <div class="mt-1">
                            <x-select-input wire:model.live="filterStatus">
                                <option value="">Semua</option>
                                <option value="A">Antrian</option>
                                <option value="L">Selesai</option>
                                <option value="F">Batal</option>
                                <option value="I">Transfer UGD</option>
                            </x-select-input>
                        </div>
                    </div>

                    {{-- FILTER DOKTER --}}
                    <div class="w-full sm:w-40 shrink-0">
                        <x-input-label value="Dokter" />
                        <div class="mt-1">
                            <x-select-input wire:model.live="filterDokter">
                                <option value="">Semua Dokter</option>
                                @foreach ($this->dokterList as $dokter)
                                    <option value="{{ $dokter->dr_id }}">{{ $dokter->dr_name }}</option>
                                @endforeach
                            </x-select-input>
                        </div>
                    </div>

                    {{-- RIGHT ACTIONS --}}
                    <div class="flex items-end gap-2 ml-auto shrink-0">
                        {{-- Ikon saja (hemat lebar baris filter); keterangan di tooltip --}}
                        <x-outline-button type="button" wire:click="unduhExcel" wire:loading.attr="disabled" wire:target="unduhExcel"
                            class="!px-3" title="Unduh Excel — rincian obat kronis sesuai filter (CSV)" aria-label="Unduh Excel">
                            <x-ikon nama="unduh" wire:loading.class="animate-pulse" wire:target="unduhExcel" />
                        </x-outline-button>

                        @if ($filterMode === 'bulanan' && GabungMassalLatar::kodePeriode($filterBulan))
                            @can('rj.daftar-bulanan.bukaBerkasBpjs')
                                <span title="Gabung Berkas Massal {{ $filterBulan }} — satu PDF per kunjungan, dikemas ZIP">
                                    <x-confirm-button variant="outline" action="mulaiGabungMassal()" title="Gabung Berkas Massal Kronis"
                                        message="Gabungkan berkas kronis seluruh kunjungan {{ $filterBulan }} sesuai filter Model & Status? Proses berjalan di latar dengan prioritas rendah (tidak mengganggu layanan) dan menimpa hasil sebelumnya bulan ini."
                                        confirmText="Ya, Mulai" class="!px-3" aria-label="Gabung Berkas Massal">
                                        <x-ikon nama="gabung" />
                                    </x-confirm-button>
                                </span>
                            @endcan
                        @endif

                        <x-toolbar-refresh-reset :label="null" />

                        <div class="w-20">
                            <x-select-input wire:model.live="itemsPerPage">
                                <option value="10">10</option>
                                <option value="25">25</option>
                                <option value="50">50</option>
                                <option value="100">100</option>
                            </x-select-input>
                        </div>
                    </div>

                </div>
            </div>

            {{-- TABLE WRAPPER --}}
            <div class="flex flex-col flex-1 min-h-0 mt-4 border shadow-sm bg-canvas border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">

                {{-- GABUNG BERKAS MASSAL (per bulan, proses latar) — tombol mulai ada di toolbar (ikon);
                     panel ini hanya tampil bila sudah pernah dijalankan: progres / Unduh ZIP / gagal. --}}
                @if ($filterMode === 'bulanan' && ($periodeGabung = GabungMassalLatar::kodePeriode($filterBulan)))
                    @can('rj.daftar-bulanan.bukaBerkasBpjs')
                        <x-casemix.panel-gabung-massal :bulan="$filterBulan" :kunci="'kronis-rj-' . $periodeGabung"
                            :status="$this->statusGabungMassal()" :urlUnduh="route('casemix.kronis-rj.unduh-gabung', $periodeGabung)" />
                    @endcan
                @endif

                {{-- RINGKASAN (seluruh hasil filter) --}}
                <div class="flex flex-wrap gap-6 px-6 py-3 text-sm border-b border-hairline dark:border-gray-700">
                    <span class="text-muted dark:text-gray-300">Kunjungan kronis: <b>{{ number_format($this->ringkasan['jumlah'], 0, ',', '.') }}</b></span>
                    <span class="text-muted dark:text-gray-300">Model baru: <b>{{ number_format($this->ringkasan['baru'], 0, ',', '.') }}</b></span>
                    <span class="text-muted dark:text-gray-300">Model lama: <b>{{ number_format($this->ringkasan['lama'], 0, ',', '.') }}</b></span>
                    <span class="text-muted dark:text-gray-300">Total Nilai Obat Kronis:
                        <b class="text-brand dark:text-brand-lime">Rp {{ number_format($this->ringkasan['nilai'], 0, ',', '.') }}</b>
                    </span>
                </div>

                <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto">
                    {{-- table-fixed: lebar kolom tidak ikut isi baris, teks panjang turun ke bawah.
                         Obat Kronis tanpa lebar = mengambil sisa ruang. --}}
                    <table class="w-full min-w-[1200px] table-fixed break-words text-sm">
                        <thead class="sticky top-0 z-10 [&_th]:bg-surface-card dark:[&_th]:bg-gray-800">
                            <tr class="text-sm font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                                <th class="w-[18%] px-4 py-3">Pasien</th>
                                <th class="w-[25%] px-4 py-3">Kunjungan</th>
                                <th class="px-4 py-3">Obat Kronis</th>
                                <th class="w-[230px] px-4 py-3 text-right">Nilai</th>
                                <th class="w-[210px] px-4 py-3 text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-hairline dark:divide-gray-700">
                            @forelse ($this->rows as $row)
                                <tr class="align-top transition hover:bg-surface-soft dark:hover:bg-gray-800/50" wire:key="rekap-kronis-{{ $row->rj_no }}">
                                    <td class="px-4 py-3">
                                        <x-list.identitas-pasien :regNo="$row->reg_no" :nama="$row->reg_name" :sex="$row->sex"
                                            :tglLahir="$row->birth_date" :alamat="$row->address" />
                                    </td>
                                    <td class="px-4 py-3 space-y-1">
                                        @if ($row->model_kronis === 'LAMA')
                                            <x-badge variant="warning" title="Pasien didaftar ulang dengan klaim Kronis — seluruh obat kunjungan dihitung kronis">Model Lama · {{ $row->klaim_desc ?? 'KR' }}</x-badge>
                                        @else
                                            <x-badge variant="success" title="Kunjungan BPJS, obat dibagi BPJS (paket) + Kronis (luar paket) di apotek">Model Baru · Split BPJS</x-badge>
                                        @endif
                                        <div class="text-body dark:text-gray-300">No. Pelayanan <span class="font-mono">{{ $row->nobooking ?: '-' }}</span></div>
                                        <div class="text-body dark:text-gray-300">Tgl RJ {{ $row->rj_date_display }} · No RJ <span class="font-mono">{{ $row->rj_no }}</span></div>
                                        <div class="text-body dark:text-gray-300">{{ $row->poli_desc ?? '-' }} · {{ $row->dr_name ?? '-' }}</div>
                                        <div class="text-muted dark:text-gray-400">SEP <span class="font-mono">{{ $row->vno_sep ?: '-' }}</span></div>
                                    </td>
                                    <td class="px-4 py-3">
                                        @forelse ($row->obatKronis as $obat)
                                            <div class="flex justify-between gap-4">
                                                <span class="text-ink dark:text-gray-100">{{ $obat['nama'] }}</span>
                                                <span class="whitespace-nowrap text-muted dark:text-gray-400">
                                                    {{ rtrim(rtrim(number_format($obat['qty'], 2, '.', ''), '0'), '.') }} × {{ number_format($obat['harga'], 0, ',', '.') }}
                                                </span>
                                            </div>
                                        @empty
                                            <span class="italic text-muted-soft">Belum ada obat kronis</span>
                                        @endforelse
                                    </td>
                                    <td class="px-4 py-3 text-right whitespace-nowrap">
                                        <div class="font-semibold text-ink dark:text-gray-100">Kronis Rp {{ number_format($row->nilaiKronis, 0, ',', '.') }}</div>
                                        @if ($row->model_kronis === 'BARU')
                                            <div class="text-xs text-muted dark:text-gray-400">Obat BPJS (paket) Rp {{ number_format($row->nilaiBpjs, 0, ',', '.') }}</div>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-center">
                                        @can('rj.daftar-bulanan.bukaBerkasBpjs')
                                            <x-secondary-button type="button" wire:click="openBerkas({{ $row->rj_no }})"
                                                wire:loading.attr="disabled" wire:target="openBerkas({{ $row->rj_no }})"
                                                class="whitespace-nowrap" title="Berkas klaim kronis kunjungan ini">
                                                <x-ikon nama="dokumen" class="mr-1" /> Berkas Kronis
                                            </x-secondary-button>
                                        @endcan
                                        @can('casemix.kronis-rj.kirimApotekOnline')
                                            @php
                                                [$labelApotek, $varianApotek] = match ((int) $row->statusApotekOnline) {
                                                    2 => ['Apotek Online · Terdaftar', 'info'],
                                                    1 => ['Apotek Online (draf)', 'secondary'],
                                                    default => ['Apotek Online', 'secondary'],
                                                };
                                            @endphp
                                            <div class="mt-2">
                                                @if ($varianApotek === 'info')
                                                    <x-info-button type="button" wire:click="openApotekOnline({{ $row->rj_no }})"
                                                        wire:loading.attr="disabled" wire:target="openApotekOnline({{ $row->rj_no }})"
                                                        class="whitespace-nowrap" title="Sudah terdaftar di Apotek Online BPJS">
                                                        <x-ikon nama="kirim" class="mr-1" /> {{ $labelApotek }}
                                                    </x-info-button>
                                                @else
                                                    <x-secondary-button type="button" wire:click="openApotekOnline({{ $row->rj_no }})"
                                                        wire:loading.attr="disabled" wire:target="openApotekOnline({{ $row->rj_no }})"
                                                        class="whitespace-nowrap" title="Klaim obat kunjungan ini ke Apotek Online BPJS">
                                                        <x-ikon nama="kirim" class="mr-1" /> {{ $labelApotek }}
                                                    </x-secondary-button>
                                                @endif
                                            </div>
                                        @endcan
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="px-6 py-16 text-base font-medium text-center text-muted dark:text-gray-400">
                                        Belum ada kunjungan kronis pada periode ini
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                {{-- PAGINATION --}}
                <div class="sticky bottom-0 z-10 px-4 py-3 border-t bg-canvas border-hairline rounded-b-2xl dark:bg-gray-900 dark:border-gray-700">
                    {{ $this->rows->links() }}
                </div>

            </div>
        </div>
    </div>

    {{-- Modal Berkas Kronis — dipasang sekali, untuk model baru & lama (KR). --}}
    <livewire:pages::transaksi.rj.daftar-rj-bulanan.berkas-kronis-rj-actions wire:key="berkas-kronis-rj-actions-tab-kronis" />

    {{-- Modal Apotek Online — dipasang sekali; dibuka per kunjungan dari kolom Aksi. --}}
    <livewire:pages::transaksi.rj.apotek-online-rj.apotek-online-rj-actions wire:key="apotek-online-rj-actions-tab-kronis" />
</div>
