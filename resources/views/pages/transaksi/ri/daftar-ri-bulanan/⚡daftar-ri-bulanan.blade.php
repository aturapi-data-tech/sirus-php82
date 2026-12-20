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
use App\Http\Traits\Txn\Ri\EmrCompletenessRITrait;
use App\Http\Traits\Txn\Ri\JsonKunjunganRITrait;
use App\Support\Casemix\GabungBpjsRiMassal;
use App\Support\Casemix\GabungMassalLatar;
use App\Support\Casemix\UnduhCsv;
use App\Support\Terminologi\B02EncounterDischargeDisposition;

new class extends Component {
    use WithPagination, WithRenderVersioningTrait, EmrCompletenessRITrait, JsonKunjunganRITrait;

    /*
     | Daftar Pasien Bulanan RI — read-only untuk casemix/admin/tu.
     | Filter bulan berdasarkan EXIT_DATE (tanggal pulang) — sesuai
     | reporting BPJS yang dihitung saat pasien discharge.
     | Aksi tersisa per row: Kirim iDRG, Berkas BPJS.
     */

    public array $renderVersions = [];
    protected array $renderAreas = ['daftar-ri-bulanan-toolbar'];

    /** Nama berkas per slot — dipakai kolom unduhan; sama dengan badge di daftar. */
    private const LABEL_BERKAS = [1 => 'SEP', 2 => 'GROUPING', 3 => 'REKAM MEDIS', 4 => 'SKDP', 5 => 'LAIN-LAIN'];

    // Filter dipersist per-tab (Session) supaya tak reset saat pindah tab di /transaksi/casemix
    // (komponen anak di-unmount/remount oleh @if tab). Key di-namespace 'daftar-ri-bulanan-*'.
    #[Session(key: 'daftar-ri-bulanan-searchKeyword')]
    public string $searchKeyword = '';
    #[Session(key: 'daftar-ri-bulanan-filterMode')]
    public string $filterMode = 'bulanan'; // 'bulanan' | 'harian'
    #[Session(key: 'daftar-ri-bulanan-filterBulan')]
    public string $filterBulan = ''; // m/Y — dipakai mode bulanan
    #[Session(key: 'daftar-ri-bulanan-filterTanggal')]
    public string $filterTanggal = ''; // d/m/Y — dipakai mode harian
    #[Session(key: 'daftar-ri-bulanan-filterStatus')]
    public string $filterStatus = 'P'; // default: Pulang (RI status code untuk selesai)
    #[Session(key: 'daftar-ri-bulanan-filterKlaim')]
    public string $filterKlaim = 'BPJS'; // default: BPJS | '' | 'UMUM'
    #[Session(key: 'daftar-ri-bulanan-filterDokter')]
    public string $filterDokter = '';
    #[Session(key: 'daftar-ri-bulanan-itemsPerPage')]
    public int $itemsPerPage = 25;

    public function mount(): void
    {
        $this->registerAreas($this->renderAreas);
        // Hanya default bila belum ada nilai tersimpan (Session) — jaga filter saat remount.
        $this->filterBulan = $this->filterBulan ?: Carbon::now()->format('m/Y');
        $this->filterTanggal = $this->filterTanggal ?: Carbon::now()->format('d/m/Y');
    }

    public function updatedSearchKeyword(): void
    {
        // Tidak incrementVersion — wire:key remount toolbar di tengah ketik bikin
        // search input kehilangan focus, backspace berikutnya memicu browser back.
        $this->resetPage();
    }
    public function updatedFilterMode(): void { $this->resetPage(); $this->incrementVersion('daftar-ri-bulanan-toolbar'); }
    public function updatedFilterTanggal(): void { $this->resetPage(); $this->incrementVersion('daftar-ri-bulanan-toolbar'); }
    public function updatedFilterBulan(): void { $this->resetPage(); $this->incrementVersion('daftar-ri-bulanan-toolbar'); }
    public function updatedFilterStatus(): void { $this->resetPage(); $this->incrementVersion('daftar-ri-bulanan-toolbar'); }
    public function updatedFilterKlaim(): void { $this->resetPage(); $this->incrementVersion('daftar-ri-bulanan-toolbar'); }
    public function updatedFilterDokter(): void { $this->resetPage(); $this->incrementVersion('daftar-ri-bulanan-toolbar'); }
    public function updatedItemsPerPage(): void { $this->resetPage(); $this->incrementVersion('daftar-ri-bulanan-toolbar'); }

    public function resetFilters(): void
    {
        $this->reset(['searchKeyword', 'filterStatus', 'filterKlaim', 'filterDokter']);
        $this->filterMode = 'bulanan';
        $this->filterBulan = Carbon::now()->format('m/Y');
        $this->filterTanggal = Carbon::now()->format('d/m/Y');
        $this->incrementVersion('daftar-ri-bulanan-toolbar');
        $this->resetPage();
    }

    #[Authorize('idrg.kirim')]
    public function openIdrg(string $rihdrNo): void
    {
        $this->dispatch('daftar-ri.idrg.open', riHdrNo: $rihdrNo);
    }

    #[Authorize('ri.daftar-bulanan.bukaBerkasBpjs')]
    public function openBerkasBpjs(int $rihdrNo): void
    {
        $this->dispatch('berkas-bpjs.open', rjNo: $rihdrNo);
    }

    // Rekam Medis — modal EMR yang sama dengan Daftar RI (emr-coding-ri, dipasang di bawah).
    #[Authorize('ri.daftar-bulanan.bukaRekamMedis')]
    public function openRekamMedis(string $riHdrNo): void
    {
        $this->dispatch('emr-ri.rekam-medis.open', riHdrNo: $riHdrNo);
    }

    // Buka modal Administrasi dalam mode view-only — Casemix verifikasi tagihan vs klaim.
    // Hanya dipakai dari bulanan (mutasi data dilarang dari bulanan).
    #[Authorize('ri.daftar-bulanan.bukaAdministrasi')]
    public function openAdministrasi(int $rihdrNo): void
    {
        $this->dispatch('emr-ri.administrasi.open', riHdrNo: $rihdrNo, readOnly: true);
    }

    /* ===============================
     | GABUNG BERKAS MASSAL — proses latar (App\Support\Casemix\GabungBpjsRiMassal), tidak membebani
     | request web. Panel di layar membaca status.json lewat polling Alpine ke method #[Renderless].
     =============================== */
    #[Authorize('ri.daftar-bulanan.bukaBerkasBpjs')]
    #[Renderless]
    public function mulaiGabungMassal(): void
    {
        if ($this->filterMode !== 'bulanan') {
            $this->dispatch('toast', type: 'warning', message: 'Gabung berkas massal hanya per bulan — pilih mode Bulanan.');
            return;
        }
        $user = auth()->user();
        $error = GabungBpjsRiMassal::mulai($this->filterBulan, $this->filterKlaim, $this->filterStatus, (string) ($user->myuser_name ?? $user->name ?? $user->id));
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
        return $periode ? GabungBpjsRiMassal::status($periode) : null;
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
        $namaBerkas = 'daftar-ri-casemix-' . str_replace('/', '-', $periode) . '-export-' . $sekarang->format('Ymd-His') . '.csv';

        return UnduhCsv::kirim(
            $namaBerkas,
            ['No', 'Tgl Masuk', 'Tgl Pulang', 'No Pelayanan', 'No RM', 'Nama Pasien', 'Klaim', 'No SEP', 'No SPRI', 'Bangsal', 'Kamar', 'DPJP', 'Dokter Penerima', 'Status / Keterangan Keluar', 'Diagnosa', 'Diagnosa (Teks)', 'EMR (%)', ...array_values(self::LABEL_BERKAS), 'Jumlah Berkas'],
            $this->rowsUnduhan($rows),
        );
    }

    private function rowsUnduhan(Collection $rows): \Generator
    {
        $nomor = 0;
        foreach ($rows->chunk(200) as $rowsBagian) {
            $nomorKunjungan = $rowsBagian->pluck('rihdr_no')->all();
            $jsonPerKunjungan = $this->bacaJsonKunjunganRI($nomorKunjungan);
            $slotPerKunjungan = DB::table('rstxn_riuploadbpjses')
                ->select('rihdr_no', 'seq_file')
                ->whereIn('rihdr_no', $nomorKunjungan)
                ->whereNotNull('uploadbpjs')
                ->get()
                ->groupBy('rihdr_no');

            foreach ($rowsBagian as $row) {
                $row = $this->transformRow($row, $jsonPerKunjungan);
                $slotTerisi = collect($slotPerKunjungan[$row->rihdr_no] ?? [])->pluck('seq_file')->map(fn($seqFile) => (int) $seqFile)->all();

                yield [
                    ++$nomor,
                    $row->entry_date_display,
                    $row->exit_date_display,
                    $row->nobooking,
                    $row->reg_no,
                    $row->reg_name,
                    $row->klaim_desc,
                    $row->no_sep,
                    $row->no_spri,
                    $row->bangsal_name,
                    $row->room_name ?? $row->room_id,
                    collect($row->leveling_dokter_list)->pluck('drName')->filter()->implode(', '),
                    $row->dr_name,
                    $row->status_text,
                    $row->diagnosis,
                    $row->diagnosis_free_text,
                    $row->emr_percent,
                    ...array_map(fn(int $slot) => in_array($slot, $slotTerisi, true) ? 'Ada' : '', array_keys(self::LABEL_BERKAS)),
                    count($slotTerisi),
                ];
            }
        }
    }

    private function dateRange(): array
    {
        // RI filter berdasarkan exit_date (tgl pulang) — harian = 1 hari, bulanan = 1 bulan.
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
        $paginator = $this->baseQuery()->paginate($this->itemsPerPage);

        $riHdrNoHalaman = $paginator->getCollection()->pluck('rihdr_no')->all();

        // CLOB JSON dibaca terpisah, hanya untuk baris halaman ini. Gagal sekaligus →
        // transformRow mengambil ulang per baris; satu baris gagal tak menjatuhkan daftar.
        $jsonPerRiHdrNo = $this->bacaJsonKunjunganRI($riHdrNoHalaman);

        $labPerRiHdrNo = DB::table('lbtxn_checkuphdrs')
            ->whereIn('ref_no', $riHdrNoHalaman)
            ->where('status_rjri', 'RI')
            ->where('checkup_status', '!=', 'B')
            ->groupBy('ref_no')
            ->selectRaw('ref_no, COUNT(*) as jumlah')
            ->pluck('jumlah', 'ref_no')
            ->all();

        $radPerRiHdrNo = DB::table('rstxn_riradiologs')
            ->whereIn('rihdr_no', $riHdrNoHalaman)
            ->groupBy('rihdr_no')
            ->selectRaw('rihdr_no, COUNT(*) as jumlah')
            ->pluck('jumlah', 'rihdr_no')
            ->all();

        $paginator->setCollection(
            $paginator->getCollection()->map(function ($row) use ($jsonPerRiHdrNo, $labPerRiHdrNo, $radPerRiHdrNo) {
                $row->lab_status = (int) ($labPerRiHdrNo[$row->rihdr_no] ?? 0);
                $row->rad_status = (int) ($radPerRiHdrNo[$row->rihdr_no] ?? 0);

                return $this->transformRow($row, $jsonPerRiHdrNo);
            })
        );

        // Status berkas BPJS (semua slot) untuk review — bagian dokumen bulanan. RI = key rihdr_no.
        $riNos = $paginator->getCollection()->pluck('rihdr_no')->filter()->values()->all();
        if (!empty($riNos)) {
            $berkas = DB::table('rstxn_riuploadbpjses')
                ->select('rihdr_no', 'seq_file')
                ->whereIn('rihdr_no', $riNos)
                ->whereNotNull('uploadbpjs')
                ->get()
                ->groupBy('rihdr_no');

            $paginator->getCollection()->each(function ($row) use ($berkas) {
                $row->berkas_uploaded = collect($berkas[$row->rihdr_no] ?? [])->pluck('seq_file')->map(fn($seqFile) => (int) $seqFile)->all();
            });
        }

        return $paginator;
    }

    #[Computed]
    public function baseQuery()
    {
        [$start, $end] = $this->dateRange();

        // Kolom di sini = yang DITAMPILKAN daftar + yang dipakai filter/urut, tidak lebih.
        // Paginate tetap menyortir seluruh kunjungan sebulan, jadi yang mahal (CLOB JSON,
        // hitungan lab/rad) TIDAK di sini — dihitung di rows() hanya untuk baris halaman
        // aktif. CLOB di query besar memicu ORA-01555 saat kunjungan lain sedang disimpan
        // (kasus Pelayanan RJ 2026-10-26).
        $query = DB::table('rstxn_rihdrs as h')
            ->leftJoin('rsmst_pasiens as p', 'p.reg_no', '=', 'h.reg_no')
            ->leftJoin('rsmst_doctors as d', 'd.dr_id', '=', 'h.dr_id')
            ->leftJoin('rsmst_klaimtypes as k', 'k.klaim_id', '=', 'h.klaim_id')
            ->leftJoin('rsmst_rooms as r', 'r.room_id', '=', 'h.room_id')
            ->leftJoin('rsmst_bangsals as b', 'b.bangsal_id', '=', 'r.bangsal_id')
            ->select([
                'h.rihdr_no', 'h.nobooking',
                DB::raw("to_char(h.entry_date,'dd/mm/yyyy hh24:mi:ss') as entry_date_display"),
                DB::raw("to_char(h.exit_date,'dd/mm/yyyy hh24:mi:ss') as exit_date_display"),
                'h.reg_no', 'p.reg_name', 'p.sex', 'p.address',
                DB::raw("to_char(p.birth_date,'dd/mm/yyyy') as birth_date"),
                'd.dr_name',
                'h.klaim_id', 'k.klaim_desc', 'k.klaim_status',
                'h.ri_status', 'h.vno_sep',
                'b.bangsal_name', 'h.room_id', 'r.room_name',
            ])
            ->whereBetween('h.exit_date', [$start, $end]);

        if ($this->filterStatus !== '') {
            $query->where('h.ri_status', $this->filterStatus);
        }

        // Filter Klaim BPJS / UMUM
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

        if ($this->filterDokter !== '') {
            $query->where('h.dr_id', $this->filterDokter);
        }

        $search = trim($this->searchKeyword);
        if ($search !== '' && mb_strlen($search) >= 2) {
            $keyword = mb_strtoupper($search);
            $query->where(function ($subQuery) use ($search, $keyword) {
                if (ctype_digit($search)) {
                    $subQuery->orWhere('h.rihdr_no', 'like', "%{$search}%")->orWhere('h.reg_no', 'like', "%{$search}%");
                }
                $subQuery->orWhere(DB::raw('UPPER(h.rihdr_no)'), 'like', "%{$keyword}%")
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

        return $query->orderByDesc('h.exit_date');
    }

    /** Warna badge per keterangan keluar (kunci B02EncounterDischargeDisposition) — sama dengan daftar-ri (harian). */
    private function varianBadgeKetKeluar(string $tindakLanjutKode): string
    {
        return match ($tindakLanjutKode) {
            '371827001' => 'success', // Pulang Sehat
            '266707007' => 'warning', // Pulang dengan Permintaan Sendiri
            '306206005' => 'info', // Pulang Pindah / Rujuk
            '371828006' => 'purple', // Pulang Tanpa Perbaikan
            '419099009' => 'danger', // Meninggal
            default => 'gray', // Lain-lain / kode lama
        };
    }

    private function transformRow($row, array $jsonPerRiHdrNo)
    {
        // Locator basi (ORA-01555/ORA-22924) → helper mengambil ulang per baris.
        $jsonRaw = $jsonPerRiHdrNo[$row->rihdr_no] ?? '';
        $json = json_decode($jsonRaw ?: '{}', true) ?? [];
        $row->nobooking ??= $json['noBooking'] ?? null; // perawatan lama: nomornya baru ada di JSON
        $row->berkas_uploaded = []; // seq_file berkas BPJS yang sudah di-upload (utk review)

        // Keterangan keluar — sementara dari EMR Perencanaan "Tindak Lanjut / Rencana Pulang".
        $tindakLanjutKode = trim((string) ($json['perencanaan']['tindakLanjut']['tindakLanjut'] ?? ''));
        $row->ket_keluar = B02EncounterDischargeDisposition::label($tindakLanjutKode) ?: $tindakLanjutKode;

        $row->diagnosis = isset($json['diagnosis']) && is_array($json['diagnosis']) ? implode('# ', array_column($json['diagnosis'], 'icdX')) : '-';
        $row->diagnosis_free_text = $json['diagnosisFreeText'] ?? '-';

        // EMR completeness + meta — disamakan dengan daftar-ri (harian)
        $pct = $this->calculateEmrPercentRI($json, $row->exit_date_display ?? null);
        $row->emr_percent = $pct['emr'];
        $row->eresep_percent = isset($json['eresep']) || isset($json['eresepRacikan']) ? 100 : 0;
        $row->emr_bar_color = $row->emr_percent >= 80 ? 'bg-emerald-500' : ($row->emr_percent >= 50 ? 'bg-amber-400' : 'bg-rose-400');

        $row->no_sep     = $json['sep']['noSep'] ?? ($row->vno_sep ?? null);
        $row->no_spri    = $json['spri']['noSPRIBPJS'] ?? null;
        $row->leveling_dokter_list = $json['pengkajianAwalPasienRawatInap']['levelingDokter'] ?? [];

        $row->status_text = ['I' => 'Dirawat', 'P' => 'Keluar Rumah Sakit', 'F' => 'Batal'][$row->ri_status] ?? 'RI';
        $row->status_variant = ['I' => 'brand', 'P' => 'success', 'F' => 'danger'][$row->ri_status] ?? 'gray';
        // Sudah keluar RS + Tindak Lanjut terisi → badge menampilkan keterangan keluarnya.
        if ($row->ri_status === 'P' && $row->ket_keluar !== '') {
            $row->status_text = $row->ket_keluar;
            $row->status_variant = $this->varianBadgeKetKeluar($tindakLanjutKode);
        }

        return $row;
    }

    #[Computed]
    public function dokterList()
    {
        [$start, $end] = $this->dateRange();
        return DB::table('rstxn_rihdrs as h')
            ->join('rsmst_doctors as d', 'd.dr_id', '=', 'h.dr_id')
            ->select('h.dr_id', DB::raw('MAX(d.dr_name) as dr_name'), DB::raw('COUNT(DISTINCT h.rihdr_no) as total_pasien'))
            ->whereBetween('h.exit_date', [$start, $end])
            ->groupBy('h.dr_id')
            ->orderBy('dr_name')
            ->get();
    }
};
?>

<div>
    <x-page-title
        title="Daftar Pasien RI — Casemix"
        subtitle="Filter tanggal pulang: Bulanan (mm/yyyy) / Harian (dd/mm/yyyy). Cari: No RI / RM / Nama / SEP." />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-2 pb-6">

            {{-- TOOLBAR --}}
            <div
                class="sticky z-30 px-4 py-3 bg-surface-soft border-b border-hairline top-20 dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-end gap-3 lg:flex-nowrap lg:gap-2">

                    {{-- SEARCH — sama dgn Daftar Bulanan RJ/UGD: tanpa label tampil, ikon kaca pembesar --}}
                    <div class="w-full sm:flex-1 sm:min-w-0">
                        <x-input-label value="Pencarian" class="sr-only" />
                        <div class="relative mt-1">
                            <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                                <svg class="w-4 h-4 text-body" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                </svg>
                            </div>
                            <x-text-input wire:model.live.debounce.300ms="searchKeyword" class="block w-full pl-10"
                                placeholder="Cari No Pelayanan / No RI / No RM / Nama / NIK / No BPJS / No SEP..." />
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

                    @if ($filterMode === 'bulanan')
                        <div class="w-full sm:w-auto">
                            <x-input-label value="Bulan Pulang" />
                            <x-text-input type="text" wire:model.live.debounce.500ms="filterBulan"
                                class="block w-full mt-1 sm:w-36" placeholder="mm/yyyy" maxlength="7" />
                        </div>
                    @else
                        <div class="w-full sm:w-auto">
                            <x-input-label value="Tanggal Pulang" />
                            <x-text-input type="text" wire:model.live.debounce.500ms="filterTanggal"
                                class="block w-full mt-1 sm:w-44" placeholder="dd/mm/yyyy" maxlength="10" />
                        </div>
                    @endif

                    <div class="w-full sm:w-auto">
                        <x-input-label value="Status" />
                        <x-select-input wire:model.live="filterStatus" class="w-full mt-1 sm:w-28">
                            <option value="">Semua</option>
                            <option value="I">Dirawat</option>
                            <option value="P">Pulang</option>
                            <option value="F">Batal</option>
                        </x-select-input>
                    </div>

                    <div class="w-full sm:w-auto">
                        <x-input-label value="Klaim" />
                        <x-select-input wire:model.live="filterKlaim" class="w-full mt-1 sm:w-28">
                            <option value="">Semua</option>
                            <option value="BPJS">BPJS</option>
                            <option value="UMUM">UMUM</option>
                        </x-select-input>
                    </div>

                    <div class="w-full sm:w-auto">
                        <x-input-label value="Dokter (DPJP)" />
                        <x-select-input wire:model.live="filterDokter" class="w-full mt-1 sm:w-40">
                            <option value="">Semua</option>
                            @foreach ($this->dokterList as $dr)
                                <option value="{{ $dr->dr_id }}">{{ $dr->dr_name }} ({{ $dr->total_pasien }})</option>
                            @endforeach
                        </x-select-input>
                    </div>

                    {{-- RIGHT ACTIONS — standar sama dgn Daftar Bulanan RJ/UGD: Refresh + Reset + Per Halaman --}}
                    <div class="flex items-end gap-2 ml-auto shrink-0">
                        {{-- Ikon saja (hemat lebar baris filter); keterangan di tooltip --}}
                        <x-outline-button type="button" wire:click="unduhExcel" wire:loading.attr="disabled" wire:target="unduhExcel"
                            class="!px-3" title="Unduh Excel — daftar kunjungan sesuai filter (CSV)" aria-label="Unduh Excel">
                            <x-ikon nama="unduh" wire:loading.class="animate-pulse" wire:target="unduhExcel" />
                        </x-outline-button>

                        @if ($filterMode === 'bulanan' && GabungMassalLatar::kodePeriode($filterBulan))
                            @can('ri.daftar-bulanan.bukaBerkasBpjs')
                                <span title="Gabung Berkas Massal {{ $filterBulan }} — satu PDF per kunjungan, dikemas ZIP">
                                    <x-confirm-button variant="outline" action="mulaiGabungMassal()" title="Gabung Berkas Massal BPJS RI"
                                        message="Gabungkan berkas BPJS seluruh pasien pulang {{ $filterBulan }} sesuai filter Status & Klaim (filter Dokter dan pencarian tidak dipakai)? Proses berjalan di latar dengan prioritas rendah (tidak mengganggu layanan) dan menimpa hasil sebelumnya bulan ini."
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

            {{-- TABLE --}}
            <div class="mt-4 flex flex-col flex-1 min-h-0 bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900"
                wire:key="{{ $this->renderKey('daftar-ri-bulanan-toolbar') }}">
                {{-- GABUNG BERKAS MASSAL (per bulan, proses latar) — tombol mulai ada di toolbar (ikon) --}}
                @if ($filterMode === 'bulanan' && ($periodeGabung = GabungMassalLatar::kodePeriode($filterBulan)))
                    @can('ri.daftar-bulanan.bukaBerkasBpjs')
                        <x-casemix.panel-gabung-massal :bulan="$filterBulan" :kunci="'ri-' . $periodeGabung" class="rounded-t-2xl"
                            :status="$this->statusGabungMassal()" :urlUnduh="route('casemix.berkas-bpjs.unduh-gabung', ['ri', $periodeGabung])" />
                    @endcan
                @endif

                <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                    {{-- table-fixed: lebar kolom tidak ikut isi baris, teks panjang turun ke bawah.
                         Status Layanan tanpa lebar = mengambil sisa ruang. --}}
                    <table class="w-full min-w-[1200px] table-fixed break-words text-sm -mt-3 border-separate border-spacing-y-3">
                        <thead class="sticky top-0 z-10 [&_th]:bg-surface-card dark:[&_th]:bg-gray-800">
                            <tr class="text-sm font-semibold tracking-wide text-left text-muted uppercase dark:text-gray-300">
                                <th class="w-[24%] px-6 py-3">Pasien</th>
                                <th class="w-[36%] px-6 py-3">Bangsal / Dokter</th>
                                <th class="px-6 py-3">Status Layanan</th>
                                <th class="w-[130px] px-6 py-3 text-center">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($this->rows as $row)
                                <tr wire:key="daftar-ri-bulanan-{{ $row->rihdr_no ?? $loop->index }}"
                                    class="transition bg-canvas dark:bg-gray-900
                                           rounded-2xl shadow-sm ring-1 ring-hairline dark:ring-gray-700
                                           hover:shadow-lg hover:bg-surface-soft dark:hover:bg-gray-800/50">

                                    {{-- PASIEN — sama dengan daftar-ri (harian) --}}
                                    <td class="px-6 py-6 space-y-2 align-top">
                                        <div class="flex items-start gap-4">
                                            <x-list.identitas-pasien class="min-w-0"
                                                :regNo="$row->reg_no"
                                                :nama="$row->reg_name"
                                                :sex="$row->sex"
                                                :tglLahir="$row->birth_date"
                                                :alamat="$row->address" />
                                        </div>
                                    </td>

                                    {{-- KAMAR / DOKTER — split 2 sub-kolom sama dengan daftar-ri (harian) --}}
                                    <td class="px-6 py-6 align-top">
                                        <div class="grid grid-cols-2 gap-x-4">

                                            {{-- Sub-kiri: Bangsal / Room / DPJP / Penerima --}}
                                            <div class="space-y-2">
                                                <div class="font-semibold text-blue-600 dark:text-blue-400">
                                                    {{ $row->bangsal_name ?? '-' }}
                                                </div>
                                                <div class="text-base text-ink dark:text-gray-200">
                                                    {{ $row->room_name ?? $row->room_id ?? '-' }}
                                                </div>
                                                @if (!empty($row->leveling_dokter_list))
                                                    <div class="space-y-0.5">
                                                        <div class="text-xs text-muted-soft">DPJP:</div>
                                                        @foreach ($row->leveling_dokter_list as $dokterLeveling)
                                                            @if (!empty($dokterLeveling['drName']))
                                                                <div class="text-base text-body dark:text-gray-200">
                                                                    {{ $dokterLeveling['drName'] }}
                                                                    @if (!empty($dokterLeveling['levelDokter']))
                                                                        <span class="text-xs text-muted">
                                                                            ({{ $dokterLeveling['levelDokter'] === 'RawatGabung' ? 'Rawat Gabung' : $dokterLeveling['levelDokter'] }})
                                                                        </span>
                                                                    @endif
                                                                </div>
                                                            @endif
                                                        @endforeach
                                                    </div>
                                                @endif
                                                <div class="text-xs italic text-muted dark:text-gray-400">
                                                    Penerima: {{ $row->dr_name ?? '-' }}
                                                </div>
                                            </div>

                                            {{-- Sub-kanan: Klaim / SEP / SPRI / Lab+Rad --}}
                                            <div class="space-y-2">
                                                <x-list.klaim-badge :status="$row->klaim_status" :desc="$row->klaim_desc" :id="$row->klaim_id" />

                                                <x-list.sep-spri :sep="$row->no_sep" :spri="$row->no_spri" />

                                                @if ($row->lab_status > 0 || $row->rad_status > 0)
                                                    <div class="flex gap-2 flex-wrap">
                                                        @if ($row->lab_status > 0)
                                                            <x-badge variant="brand">Laborat: {{ $row->lab_status }}</x-badge>
                                                        @endif
                                                        @if ($row->rad_status > 0)
                                                            <x-badge variant="warning">Radiologi: {{ $row->rad_status }}</x-badge>
                                                        @endif
                                                    </div>
                                                @endif
                                            </div>

                                        </div>
                                    </td>

                                    {{-- STATUS LAYANAN — sama dengan daftar-ri (harian) --}}
                                    <td class="px-6 py-6 space-y-2 align-top">
                                        <div class="text-sm text-body dark:text-gray-400 space-y-0.5">
                                            <div>
                                                <span class="text-muted">No. Pelayanan:</span>
                                                <span class="font-mono">{{ $row->nobooking ?: '-' }}</span>
                                            </div>
                                            <div>
                                                <span class="text-muted">Masuk:</span>
                                                {{ $row->entry_date_display ?? '-' }}
                                            </div>
                                            @if (!empty($row->exit_date_display))
                                                <div>
                                                    <span class="text-muted">Keluar:</span>
                                                    {{ $row->exit_date_display }}                                                </div>
                                            @endif
                                        </div>

                                        <x-badge :variant="$row->status_variant">{{ $row->status_text }}</x-badge>

                                        {{-- Progress bar EMR --}}
                                        <div class="w-full h-1.5 bg-surface-strong rounded-full dark:bg-gray-700">
                                            <div class="h-1.5 rounded-full transition-all duration-500 {{ $row->emr_bar_color }}"
                                                style="width: {{ $row->emr_percent ?? 0 }}%">
                                            </div>
                                        </div>

                                        <div class="grid grid-cols-2 gap-2">
                                            <div class="text-xs text-body dark:text-gray-400">
                                                EMR: {{ $row->emr_percent ?? 0 }}%
                                            </div>
                                            <div class="text-xs text-body dark:text-gray-400">
                                                E-Resep: {{ $row->eresep_percent ?? 0 }}%
                                            </div>
                                        </div>

                                        @if ($row->diagnosis !== '-')
                                            <div class="text-xs text-muted dark:text-gray-400">
                                                <span class="font-semibold">Diagnosa:</span><br>
                                                {{ $row->diagnosis }}
                                                @if ($row->diagnosis_free_text !== '-')
                                                    / {{ $row->diagnosis_free_text }}
                                                @endif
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
                                    </td>

                                    {{-- ACTION --}}
                                    <td class="px-6 py-6 align-top">
                                        <div class="flex items-center gap-4">

                                            {{-- Dropdown Aksi --}}
                                            <x-dropdown position="left" width="w-[500px]" :melayang="true">
                                                <x-slot name="trigger">
                                                    <x-secondary-button type="button" class="p-2.5">
                                                        <svg class="w-5 h-5" fill="currentColor" viewBox="0 0 20 20">
                                                            <path
                                                                d="M6 10a2 2 0 11-4 0 2 2 0 014 0zM12 10a2 2 0 11-4 0 2 2 0 014 0zM16 12a2 2 0 100-4 2 2 0 000 4z" />
                                                        </svg>
                                                    </x-secondary-button>
                                                </x-slot>

                                                <x-slot name="content">
                                                    <div class="p-2 space-y-2">

                                                        {{-- Kepala menu: pasien yang dituju aksi-aksi di bawah ini --}}
                                                        <x-list.identitas-aksi :regNo="$row->reg_no" :nama="$row->reg_name" :sex="$row->sex"
                                                            jalur="Rawat Inap" />

                                                        {{-- GRID 2 KOLOM --}}
                                                        <div class="grid grid-cols-2 gap-1 items-stretch">
                                                        @can('ri.daftar-bulanan.bukaRekamMedis')
                                                            <x-dropdown-link href="#"
                                                                wire:click.prevent="openRekamMedis('{{ $row->rihdr_no }}')"
                                                                class="px-3 py-2 text-sm rounded-lg h-full bg-green-50 hover:bg-green-100 dark:bg-green-900/20 dark:hover:bg-green-900/40">
                                                                <div class="flex items-start gap-2">
                                                                    <svg class="w-5 h-5 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01" />
                                                                    </svg>
                                                                    <span class="min-w-0">
                                                                        <span class="block font-semibold">Rekam Medis RI</span>
                                                                        <span class="block text-xs font-normal text-muted dark:text-gray-400">EMR &amp; rekam medis</span>
                                                                    </span>
                                                                </div>
                                                            </x-dropdown-link>
                                                        @endcan

                                                        @can('ri.daftar-bulanan.bukaAdministrasi')
                                                            @if ($row->ri_status === 'P')
                                                            <x-dropdown-link href="#"
                                                                wire:click.prevent="openAdministrasi({{ $row->rihdr_no }})"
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

                                                        @can('ri.daftar-bulanan.bukaBerkasBpjs')
                                                            <x-dropdown-link href="#"
                                                                wire:click.prevent="openBerkasBpjs({{ $row->rihdr_no }})"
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
                                                            @if (($row->klaim_status === 'BPJS' || $row->klaim_id === 'JM') && $row->ri_status === 'P')
                                                            <x-dropdown-link href="#"
                                                                wire:click.prevent="openIdrg('{{ $row->rihdr_no }}')"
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
                                    <td colspan="4" class="px-6 py-16">
                                        <div class="flex flex-col items-center justify-center gap-3">
                                            <svg class="w-12 h-12 text-muted-soft" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M20 13V6a2 2 0 00-2-2H6a2 2 0 00-2 2v7m16 0v5a2 2 0 01-2 2H6a2 2 0 01-2-2v-5m16 0h-2.586a1 1 0 00-.707.293l-2.414 2.414a1 1 0 01-.707.293h-3.172a1 1 0 01-.707-.293l-2.414-2.414A1 1 0 006.586 13H4" /></svg>
                                            <p class="text-base font-medium text-muted dark:text-gray-400">Tidak ada pasien RI yang pulang di bulan ini.</p>
                                        </div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <div class="sticky bottom-0 z-10 px-4 py-3 bg-canvas border-t border-hairline-soft rounded-b-2xl dark:bg-gray-900 dark:border-gray-700">
                    {{ $this->rows->links() }}
                </div>
            </div>

            {{-- Sibling action components --}}
            <livewire:pages::transaksi.ri.daftar-ri.idrg-ri-actions wire:key="idrg-ri-actions" />
            <livewire:pages::transaksi.ri.emr-ri.log-aktivitas.log-aktivitas-ri wire:key="log-aktivitas-ri" />
            <livewire:pages::transaksi.ri.daftar-ri-bulanan.berkas-bpjs-ri-actions wire:key="berkas-bpjs-ri-actions" />
            {{-- Rekam Medis: modal EMR + Coding SATUSEHAT RI sama dengan Daftar RI (listen 'emr-ri.rekam-medis.open');
                 Modul Dokumen ikut dipasang karena tombolnya ada di footer EMR. --}}
            <livewire:pages::transaksi.ri.emr-coding-ri.emr-coding-ri wire:key="emr-coding-ri" />
            {{-- Sesudah emr-coding: tombol Administrasi di dalam Rekam Medis membuka modal ini — keduanya z-50, yang belakangan di DOM tampil di atas. --}}
            <livewire:pages::transaksi.ri.administrasi-ri.administrasi-ri wire:key="administrasi-ri-readonly" />
            <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.modul-dokumen-ri wire:key="modul-dokumen-ri" />

        </div>
    </div>
</div>
