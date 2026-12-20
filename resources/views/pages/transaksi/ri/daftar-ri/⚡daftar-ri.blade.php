<?php
// resources/views/pages/transaksi/ri/daftar-ri/daftar-ri.blade.php

use Livewire\Component;
use Livewire\WithPagination;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Txn\Ri\EmrCompletenessRITrait;
use App\Http\Traits\Txn\Ri\JsonKunjunganRITrait;
use App\Http\Traits\Txn\RujukanMasuk\RujukanMasukTrait;
use App\Support\Terminologi\B02EncounterDischargeDisposition;

new class extends Component {
    use WithPagination, WithRenderVersioningTrait, EmrCompletenessRITrait, JsonKunjunganRITrait, RujukanMasukTrait;

    public array $renderVersions = [];
    protected array $renderAreas = ['daftar-ri-toolbar'];

    public string $searchKeyword = '';
    public string $filterStatus = 'I';
    public string $filterDokter = '';
    public string $filterBangsal = '';
    public int $itemsPerPage = 10;

    public function mount(): void
    {
        $this->registerAreas($this->renderAreas);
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
        $this->incrementVersion('daftar-ri-toolbar');
    }
    public function updatedFilterDokter(): void
    {
        $this->resetPage();
        $this->incrementVersion('daftar-ri-toolbar');
    }
    public function updatedFilterBangsal(): void
    {
        $this->resetPage();
        $this->incrementVersion('daftar-ri-toolbar');
    }
    public function updatedItemsPerPage(): void
    {
        $this->resetPage();
        $this->incrementVersion('daftar-ri-toolbar');
    }

    public function resetFilters(): void
    {
        $this->reset(['searchKeyword', 'filterStatus', 'filterDokter', 'filterBangsal']);
        $this->filterStatus = 'I';
        $this->incrementVersion('daftar-ri-toolbar');
        $this->resetPage();
    }

    #[Authorize('ri.daftar.tambah')]
    public function openCreate(): void
    {
        $this->dispatch('daftar-ri.create.open');
    }

    /* -------------------------
     | Rujukan masuk rawat inap yang ditunggu
     * ------------------------- */
    /**
     * Lencana tombol Rujukan Masuk: permintaan RAWAT INAP yang sudah disetujui dan
     * pasiennya belum didaftarkan. Permintaan gawat darurat tampil di /ugd/daftar.
     */
    #[Computed]
    public function rujukanMasukDitunggu(): int
    {
        return $this->jumlahRujukanMasukDitunggu('ri');
    }

    /** Tabel janji rujukan belum dipasang (DDL belum jalan) → tombol disembunyikan. */
    #[Computed]
    public function tabelRujukanMasukSiap(): bool
    {
        return $this->checkTabelRujukanMasuk();
    }

    #[Authorize('ri.daftar.tambah')]
    public function openRujukanMasuk(): void
    {
        $this->dispatch('rujukan-masuk-disetujui.open');
    }
    #[Authorize('ri.daftar.ubah')]
    public function openEdit(string $riHdrNo): void
    {
        $this->dispatch('daftar-ri.edit.open', riHdrNo: $riHdrNo);
    }
    #[Authorize('ri.daftar.bukaRekamMedis')]
    public function openRekamMedis(string $riHdrNo): void
    {
        $this->dispatch('emr-ri.rekam-medis.open', riHdrNo: $riHdrNo);
    }
    #[Authorize('ri.daftar.bukaModulDokumen')]
    public function openModulDokumen(string $riHdrNo): void
    {
        $this->dispatch('emr-ri.modul-dokumen.open', riHdrNo: $riHdrNo);
    }
    #[Authorize('ri.daftar.bukaAdministrasi')]
    public function openAdministrasiPasien(string $riHdrNo): void
    {
        $this->dispatch('emr-ri.administrasi.open', riHdrNo: $riHdrNo);
    }
    #[Authorize('ri.pindahKamar')]
    public function openPindahKamar(string $riHdrNo): void
    {
        $this->dispatch('emr-ri.pindah-kamar.open', riHdrNo: $riHdrNo);
    }
    public function openRekonsiliasiObat(string $riHdrNo): void
    {
        $this->dispatch('rekonsiliasi-obat-ri.open', riHdrNo: $riHdrNo);
    }
    public function requestDelete(string $riHdrNo): void
    {
        $this->dispatch('toast', type: 'warning', message: 'Modul RI - Fitur Hapus dalam Pengembangan');
    }
    #[Authorize('idrg.kirim')]
    public function openIdrg(string $riHdrNo): void
    {
        $this->dispatch('daftar-ri.idrg.open', riHdrNo: $riHdrNo);
    }
    /** Coding SATUSEHAT (EMR RI FHIR) — kode SNOMED diisi sesudah pelayanan. */
    public function openCodingFhir(string $riHdrNo): void
    {
        $this->dispatch('coding-fhir-ri.open', riHdrNo: $riHdrNo);
    }
    public function openSatuSehat(string $riHdrNo): void
    {
        $this->dispatch('daftar-ri.satu-sehat.open', riHdrNo: $riHdrNo);
    }
    #[Authorize('ri.daftar.bukaBerkasBpjs')]
    public function openBerkasBpjs(int $rihdrNo): void
    {
        $this->dispatch('berkas-bpjs.open', rjNo: $rihdrNo);
    }
    public function openCekJumlahRecord(int $riHdrNo): void
    {
        $this->dispatch('daftar-ri.cek-jumlah-record.open', riHdrNo: $riHdrNo);
    }

    #[On('refresh-after-ri.saved')]
    public function refreshAfterSaved(): void
    {
        $this->incrementVersion('daftar-ri-toolbar');
        $this->resetPage();

        // Pendaftaran barusan mungkin memakai satu janji rujukan.
        unset($this->rujukanMasukDitunggu);
    }

    private function isDokterOrPerawat(): bool
    {
        return auth()
            ->user()
            ->hasAnyRole(['Dokter', 'Perawat']);
    }

    #[Computed]
    public function baseQuery()
    {
        $statusColumn = $this->isDokterOrPerawat() ? DB::raw("NVL(rv.ri_status,'I')") : DB::raw("NVL(rv.ri_status,'I')");

        // Kolom di sini = yang DITAMPILKAN daftar + yang dipakai filter/urut, tidak lebih.
        // Query ini mencakup seluruh populasi RI, jadi yang mahal (CLOB JSON, hitungan
        // lab/rad) TIDAK di sini — dihitung di rows() hanya untuk baris halaman aktif.
        // CLOB di query besar memicu ORA-01555 saat kunjungan lain sedang disimpan
        // (kasus Pelayanan RJ 2026-10-26).
        $query = DB::table('rsview_rihdrs as rv')
            ->leftJoin('rsmst_klaimtypes as kt', 'kt.klaim_id', '=', 'rv.klaim_id')
            ->select([
                'rv.rihdr_no',
                DB::raw("to_char(rv.entry_date,'dd/mm/yyyy hh24:mi:ss') as entry_date_display"),
                DB::raw("to_char(rv.entry_date,'yyyymmddhh24miss') as entry_date_sort"),
                DB::raw("to_char(rv.exit_date,'dd/mm/yyyy hh24:mi:ss') as exit_date_display"),
                'rv.reg_no',
                'rv.reg_name',
                'rv.sex',
                'rv.address',
                DB::raw("to_char(rv.birth_date,'dd/mm/yyyy') as birth_date"),
                'rv.dr_name',
                'rv.klaim_id',
                'kt.klaim_desc',
                'kt.klaim_status',
                'rv.ri_status',
                'rv.erm_status',
                'rv.vno_sep',
                'rv.bangsal_name',
                'rv.room_name',
            ])
            ->orderBy('entry_date_sort', 'desc');

        if ($this->filterStatus !== '') {
            $query->where($statusColumn, $this->filterStatus);
        }

        if ($this->filterBangsal !== '') {
            $query->where('rv.bangsal_id', $this->filterBangsal);
        }

        if ($this->filterDokter !== '') {
            // DPJP rawat gabung hanya ada di levelingDokter (JSON) → CLOB pasien dirawat
            // tetap dibaca semua, tapi lewat statement terpisah per potongan (bukan ikut
            // satu fetch besar) dan ambil ulang per baris bila gagal.
            $riHdrNoDirawat = DB::table('rsview_rihdrs')
                ->where(DB::raw("NVL(ri_status,'I')"), 'I')
                ->pluck('rihdr_no')
                ->all();

            $jsonPerRiHdrNo = $this->bacaJsonKunjunganRI($riHdrNoDirawat);

            $ids = collect($riHdrNoDirawat)
                ->filter(function ($riHdrNo) use ($jsonPerRiHdrNo) {
                    $jsonRaw = $jsonPerRiHdrNo[$riHdrNo] ?? '';
                    $json = json_decode($jsonRaw ?: '{}', true) ?? [];
                    foreach ($json['pengkajianAwalPasienRawatInap']['levelingDokter'] ?? [] as $dokterLeveling) {
                        if (($dokterLeveling['drId'] ?? '') === $this->filterDokter) {
                            return true;
                        }
                    }
                    return false;
                })
                ->values()
                ->toArray();

            $query->where(function ($q) use ($ids) {
                $q->where('rv.dr_id', $this->filterDokter)->orWhereIn('rv.rihdr_no', $ids);
            });
        }

        $search = trim($this->searchKeyword);
        if ($search !== '' && mb_strlen($search) >= 2) {
            $keyword = mb_strtoupper($search);
            $query->where(function ($subQuery) use ($search, $keyword) {
                if (ctype_digit($search)) {
                    $subQuery->orWhere('rv.rihdr_no', 'like', "%{$search}%")->orWhere('rv.reg_no', 'like', "%{$search}%");
                }
                $subQuery->orWhere(DB::raw('UPPER(rv.reg_no)'), 'like', "%{$keyword}%")
                    ->orWhere(DB::raw('UPPER(rv.reg_name)'), 'like', "%{$keyword}%")
                    ->orWhere(DB::raw('UPPER(rv.vno_sep)'), 'like', "%{$keyword}%")
                    ->orWhere(DB::raw('UPPER(rv.dr_name)'), 'like', "%{$keyword}%");
                // Nomor panjang baru dicari mulai 7 karakter, supaya No RM / No transaksi tidak ikut cocok ke potongan nomor lain.
                if (mb_strlen($search) >= 7) {
                    $subQuery->orWhereRaw(
                        'EXISTS (SELECT 1 FROM rsmst_pasiens p WHERE p.reg_no = rv.reg_no
                            AND (p.nik_bpjs LIKE ? OR p.nokartu_bpjs LIKE ? OR p.no_jkn LIKE ?))',
                        ["%{$keyword}%", "%{$keyword}%", "%{$keyword}%"],
                    );
                }
            });
        }

        return $query;
    }

    /**
     * Ambil penilaian risiko jatuh TERAKHIR dari penilaian.resikoJatuh[].
     * "Terakhir" = tglPenilaian paling baru (input manual, bisa diisi mundur —
     * urutan array tidak dijamin kronologis); fallback urutan input.
     * Return kosong jika kategori bukan Sedang/Tinggi → penanda tidak tampil.
     * Sengaja inline per komponen (bukan helper bersama) — struktur JSON tiap
     * modul bisa berubah sendiri-sendiri tanpa saling merusak.
     */
    private function hitungResikoJatuhTerakhir(array $dataEmr): array
    {
        $list = $dataEmr['penilaian']['resikoJatuh'] ?? [];
        $terakhir = null;
        $maxTimestamp = null;
        foreach (is_array($list) ? $list : [] as $entri) {
            try {
                $timestamp = Carbon::createFromFormat('d/m/Y H:i:s', trim($entri['tglPenilaian'] ?? ''))->getTimestamp();
            } catch (\Throwable) {
                $timestamp = null;
            }
            // >= : tanggal sama/tak terparse → entri yang diinput belakangan menang
            if ($terakhir === null || $timestamp === null || $maxTimestamp === null || $timestamp >= $maxTimestamp) {
                $terakhir = $entri;
                $maxTimestamp = $timestamp ?? $maxTimestamp;
            }
        }

        $kategori = $terakhir['resikoJatuh']['kategoriResiko'] ?? '';
        if (!in_array($kategori, ['Sedang', 'Tinggi'], true)) {
            return [];
        }

        return [
            'kategori' => $kategori,
            'metode' => $terakhir['resikoJatuh']['resikoJatuhMetode']['resikoJatuhMetode'] ?? '',
            'skor' => (string) ($terakhir['resikoJatuh']['resikoJatuhMetode']['resikoJatuhMetodeScore'] ?? ''),
            'tgl' => $terakhir['tglPenilaian'] ?? '',
        ];
    }

    /**
     * Ambil skrining risiko bunuh diri (C-SSRS) TERAKHIR dari penilaian.resikoBunuhDiri[].
     * Pola sama dgn hitungResikoJatuhTerakhir; return kosong jika kategori
     * bukan Rendah/Sedang/Tinggi → penanda tidak tampil.
     */
    private function hitungResikoBunuhDiriTerakhir(array $dataEmr): array
    {
        $list = $dataEmr['penilaian']['resikoBunuhDiri'] ?? [];
        $terakhir = null;
        $maxTimestamp = null;
        foreach (is_array($list) ? $list : [] as $entri) {
            try {
                $timestamp = Carbon::createFromFormat('d/m/Y H:i:s', trim($entri['tglPenilaian'] ?? ''))->getTimestamp();
            } catch (\Throwable) {
                $timestamp = null;
            }
            // >= : tanggal sama/tak terparse → entri yang diinput belakangan menang
            if ($terakhir === null || $timestamp === null || $maxTimestamp === null || $timestamp >= $maxTimestamp) {
                $terakhir = $entri;
                $maxTimestamp = $timestamp ?? $maxTimestamp;
            }
        }

        $kategori = $terakhir['kategoriResiko'] ?? '';
        if (!in_array($kategori, ['Rendah', 'Sedang', 'Tinggi'], true)) {
            return [];
        }

        return [
            'kategori' => $kategori,
            'skor' => (string) ($terakhir['skorKeparahan'] ?? ''),
            'tgl' => $terakhir['tglPenilaian'] ?? '',
        ];
    }

    /** Warna badge per keterangan keluar (kunci B02EncounterDischargeDisposition) — sama dengan daftar-ri-bulanan. */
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

    #[Computed]
    public function rows()
    {
        $paginator = $this->baseQuery()->paginate($this->itemsPerPage);

        $riHdrNoHalaman = $paginator->getCollection()->pluck('rihdr_no')->all();

        // CLOB JSON dibaca terpisah, hanya untuk baris halaman ini. Gagal sekaligus →
        // ambil ulang per baris; satu baris gagal tak menjatuhkan daftar.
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

        $paginator->getCollection()->transform(function ($row) use ($jsonPerRiHdrNo, $labPerRiHdrNo, $radPerRiHdrNo) {
            $jsonRaw = $jsonPerRiHdrNo[$row->rihdr_no] ?? '';
            $json = json_decode($jsonRaw ?: '{}', true) ?? [];

            // Keterangan keluar — sementara dari EMR Perencanaan "Tindak Lanjut / Rencana Pulang".
            $tindakLanjutKode = trim((string) ($json['perencanaan']['tindakLanjut']['tindakLanjut'] ?? ''));
            $row->ket_keluar = B02EncounterDischargeDisposition::label($tindakLanjutKode) ?: $tindakLanjutKode;

            // EMR completeness — weighted S15/O15/A15/P10/N5/C20/K20.
            // C (CPPT) & K (Askep) khas RI — bobot besar karena engine monitoring harian.
            // Logic ada di EmrCompletenessRITrait. Field "screening" boleh "Tidak ada".
            $pct = $this->calculateEmrPercentRI($json, $row->exit_date_display ?? null);
            $row->emr_percent = $pct['emr'];
            $row->eresep_percent = isset($json['eresep']) || isset($json['eresepRacikan']) ? 100 : 0;
            $row->lab_status = (int) ($labPerRiHdrNo[$row->rihdr_no] ?? 0);
            $row->rad_status = (int) ($radPerRiHdrNo[$row->rihdr_no] ?? 0);
            $row->no_sep = $json['sep']['noSep'] ?? ($row->vno_sep ?? null);
            $row->no_spri = $json['spri']['noSPRIBPJS'] ?? null;
            // Task 99 RI (batal kunjungan SATUSEHAT) — tombol Batal redup & badge.
            $row->task_id99 = $json['taskIdPelayanan']['taskId99'] ?? null;

            $row->leveling_dokter_list = $json['pengkajianAwalPasienRawatInap']['levelingDokter'] ?? [];

            // Penanda risiko jatuh (Sedang/Tinggi) — dari JSON yang sudah di-decode,
            // tanpa query tambahan. Kosong = tidak tampil.
            $row->resiko_jatuh = $this->hitungResikoJatuhTerakhir($json);

            // Penanda risiko bunuh diri C-SSRS (Rendah/Sedang/Tinggi)
            $row->resiko_bunuh_diri = $this->hitungResikoBunuhDiriTerakhir($json);

            $row->diagnosis = isset($json['diagnosis']) && is_array($json['diagnosis']) ? implode(' | ', array_column($json['diagnosis'], 'icdX')) : '-';
            $row->diagnosis_free_text = $json['diagnosisFreeText'] ?? '-';

            $row->rihdr_no_json = $json['riHdrNo'] ?? '-';
            $row->is_json_valid = (string) $row->rihdr_no === (string) $row->rihdr_no_json;
            $row->bg_check_json = $row->is_json_valid ? 'bg-green-100' : 'bg-red-100';

            /* EMR progress bar color — tanpa opacity modifier */
            $row->emr_bar_color = $row->emr_percent >= 80 ? 'bg-emerald-500' : ($row->emr_percent >= 50 ? 'bg-amber-400' : 'bg-rose-400');

            // Batal (ri_status='F') dinilai DULUAN & lepas dari peran: dokter/perawat pun
            // tak boleh masuk EMR record batal. Sebelumnya 'F' tak ada di statusMap → tampil
            // badge abu-abu "RI", tak bisa dibedakan dari record hidup, tombol tetap aktif.
            $row->is_batal = ($row->ri_status ?? '') === 'F';

            if ($row->is_batal) {
                $row->status_text = 'Batal';
                $row->status_variant = 'danger';
            } elseif ($this->isDokterOrPerawat()) {
                $statusMap = ['A' => 'Belum Dilayani', 'L' => 'Selesai'];
                $statusVariant = ['A' => 'warning', 'L' => 'success'];
                $row->status_text = $statusMap[$row->erm_status] ?? 'Pelayanan';
                $row->status_variant = $statusVariant[$row->erm_status] ?? 'gray';
            } else {
                $statusMap = ['I' => 'Dirawat', 'P' => 'Keluar Rumah Sakit'];
                $statusVariant = ['I' => 'brand', 'P' => 'success'];
                $row->status_text = $statusMap[$row->ri_status] ?? 'RI';
                $row->status_variant = $statusVariant[$row->ri_status] ?? 'gray';
                // Sudah keluar RS + Tindak Lanjut terisi → badge menampilkan keterangan keluarnya.
                if ($row->ri_status === 'P' && $row->ket_keluar !== '') {
                    $row->status_text = $row->ket_keluar;
                    $row->status_variant = $this->varianBadgeKetKeluar($tindakLanjutKode);
                }
            }

            return $row;
        });

        return $paginator;
    }

    #[Computed]
    public function dokterList()
    {
        return DB::table('rsview_rihdrs')->select('dr_id', DB::raw('MAX(dr_name) as dr_name'), DB::raw('COUNT(DISTINCT rihdr_no) as total_pasien'))->where(DB::raw("NVL(ri_status,'I')"), 'I')->groupBy('dr_id')->orderBy('dr_name')->get();
    }

    #[Computed]
    public function bangsalList()
    {
        return DB::table('rsview_rihdrs')->select('bangsal_id', DB::raw('MAX(bangsal_name) as bangsal_name'))->where(DB::raw("NVL(ri_status,'I')"), 'I')->whereNotNull('bangsal_id')->groupBy('bangsal_id')->orderBy('bangsal_name')->get();
    }

    public function cetakEtiket(string $regNo): void
    {
        $this->dispatch('cetak-etiket.open', regNo: $regNo);
    }
};
?>

<div>
    <x-page-title
        title="Daftar Rawat Inap"
        subtitle="Kelola pendaftaran dan pelayanan pasien Rawat Inap" />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-2 pb-6">

            {{-- TOOLBAR --}}
            <div
                class="sticky z-30 px-4 py-3 bg-surface-soft border-b border-hairline top-20 dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-end gap-3" wire:key="{{ $this->renderKey('daftar-ri-toolbar', []) }}">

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
                                placeholder="Cari No RI / No RM / Nama / NIK / No BPJS / No SEP / Dokter..." />
                        </div>
                    </div>

                    {{-- FILTER STATUS --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Status" />
                        <x-select-input wire:model.live="filterStatus" class="w-full mt-1 sm:w-44">
                            <option value="">Semua</option>
                            <option value="I">Dirawat</option>
                            <option value="P">Pulang</option>
                            {{-- Batal (F) tak punya opsi sendiri sebelumnya, padahal ikut terbawa
                                 di "Semua" — jadi record batal muncul tanpa bisa dicari sengaja. --}}
                            <option value="F">Batal</option>
                        </x-select-input>
                    </div>

                    {{-- FILTER BANGSAL --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Bangsal" />
                        <x-select-input wire:model.live="filterBangsal" class="w-full mt-1 sm:w-44">
                            <option value="">Semua Bangsal</option>
                            @foreach ($this->bangsalList as $bangsal)
                                <option value="{{ $bangsal->bangsal_id }}">{{ $bangsal->bangsal_name }}</option>
                            @endforeach
                        </x-select-input>
                    </div>

                    {{-- FILTER DOKTER --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Dokter" />
                        <x-select-input wire:model.live="filterDokter" class="w-full mt-1 sm:w-52">
                            <option value="">Semua Dokter</option>
                            @foreach ($this->dokterList as $dokter)
                                <option value="{{ $dokter->dr_id }}">{{ $dokter->dr_name }}</option>
                            @endforeach
                        </x-select-input>
                    </div>

                    {{-- RIGHT ACTIONS --}}
                    <div class="flex items-center gap-2 ml-auto">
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

                        {{-- Pendaftaran Rawat Inap — Mr, Admin, Supervisor Tu --}}
                        @can('ri.daftar.tambah')
                            {{-- Pasien rujukan rawat inap yang sudah disetujui dan ditunggu kedatangannya. --}}
                            @if ($this->tabelRujukanMasukSiap)
                                <x-outline-button type="button" wire:click="openRujukanMasuk"
                                    class="whitespace-nowrap">
                                    <svg class="w-5 h-5 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                                        stroke-width="2">
                                        <path stroke-linecap="round" stroke-linejoin="round"
                                            d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                    </svg>
                                    Rujukan Masuk
                                    @if ($this->rujukanMasukDitunggu > 0)
                                        <span
                                            class="inline-flex items-center justify-center w-6 h-6 ml-2 text-xs font-bold text-white rounded-full bg-brand-green dark:bg-brand-lime dark:text-gray-900">{{ $this->rujukanMasukDitunggu }}</span>
                                    @endif
                                </x-outline-button>
                            @endif

                            <x-primary-button type="button" wire:click="openCreate" class="whitespace-nowrap">
                                <x-ikon nama="tambah" ukuran="w-5 h-5" class="mr-1" />
                                Pendaftaran Rawat Inap
                            </x-primary-button>
                        @endcan
                    </div>

                </div>
            </div>

            {{-- TABLE --}}
            <div
                class="mt-4 flex flex-col flex-1 min-h-0 bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900">

                <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                    {{-- table-fixed + lebar kolom di <th>: lebar kolom TIDAK lagi ikut isi baris (dulu diagnosa panjang
                         melebarkan Status Layanan & memeras Kamar/Dokter sampai nama dokter pecah per kata). --}}
                    <table class="w-full min-w-[1150px] table-fixed text-base -mt-3 border-separate border-spacing-y-3">

                        <thead class="sticky top-0 z-10 [&_th]:bg-surface-card dark:[&_th]:bg-gray-800">
                            <tr
                                class="text-sm font-semibold tracking-wide text-left text-muted uppercase dark:text-gray-300">
                                <th class="w-[20%] px-6 py-3">Pasien</th>
                                <th class="w-[33%] px-6 py-3">Kamar / Dokter</th>
                                <th class="w-[29%] px-6 py-3">Status Layanan</th>
                                <th class="w-[240px] px-6 py-3 text-center">Action</th>
                            </tr>
                        </thead>

                        <tbody>
                            @forelse ($this->rows as $row)
                                <tr class="transition bg-canvas dark:bg-gray-900
                                       rounded-2xl shadow-sm ring-1 ring-hairline dark:ring-gray-700
                                       hover:shadow-lg hover:bg-surface-soft dark:hover:bg-gray-800"
                                    wire:key="ri-row-{{ $row->rihdr_no }}">

                                    {{-- PASIEN --}}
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

                                    {{-- KAMAR / DOKTER (split 2 sub-kolom: kiri Kamar+DPJP, kanan Klaim+SEP+SPRI+Lab+Rad) --}}
                                    <td class="px-6 py-6 align-top">
                                        <div class="grid grid-cols-2 gap-x-4">

                                            {{-- ── Sub-kiri: Bangsal / Room / DPJP / Penerima ── --}}
                                            <div class="space-y-2">
                                                <div class="font-semibold text-blue-600 dark:text-blue-400">
                                                    {{ $row->bangsal_name ?? '-' }}
                                                </div>
                                                <div class="text-base text-ink dark:text-gray-200">
                                                    {{ $row->room_name ?? '-' }}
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

                                            {{-- ── Sub-kanan: Klaim / Risiko Jatuh / SEP / SPRI / Lab+Rad ── --}}
                                            <div class="space-y-2">
                                                <x-list.klaim-badge :status="$row->klaim_status" :desc="$row->klaim_desc" :id="$row->klaim_id" />

                                                @if (!empty($row->resiko_jatuh))
                                                    <x-badge :variant="$row->resiko_jatuh['kategori'] === 'Tinggi' ? 'danger' : 'warning'" class="gap-1"
                                                        title="Penilaian terakhir{{ $row->resiko_jatuh['tgl'] ? ' ' . $row->resiko_jatuh['tgl'] : '' }}{{ $row->resiko_jatuh['metode'] ? ' — ' . $row->resiko_jatuh['metode'] : '' }}{{ $row->resiko_jatuh['skor'] !== '' ? ' (skor ' . $row->resiko_jatuh['skor'] . ')' : '' }}">
                                                        <svg class="w-3.5 h-3.5 shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                                            <path fill-rule="evenodd"
                                                                d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z"
                                                                clip-rule="evenodd" />
                                                        </svg>
                                                        Risiko Jatuh {{ $row->resiko_jatuh['kategori'] }}
                                                    </x-badge>
                                                @endif

                                                @if (!empty($row->resiko_bunuh_diri))
                                                    <x-badge :variant="$row->resiko_bunuh_diri['kategori'] === 'Tinggi' ? 'danger' : 'warning'" class="gap-1"
                                                        title="Skrining C-SSRS terakhir{{ $row->resiko_bunuh_diri['tgl'] ? ' ' . $row->resiko_bunuh_diri['tgl'] : '' }}{{ $row->resiko_bunuh_diri['skor'] !== '' ? ' (skor keparahan ' . $row->resiko_bunuh_diri['skor'] . ')' : '' }}">
                                                        <svg class="w-3.5 h-3.5 shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                                            <path fill-rule="evenodd"
                                                                d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z"
                                                                clip-rule="evenodd" />
                                                        </svg>
                                                        Risiko Bunuh Diri {{ $row->resiko_bunuh_diri['kategori'] }}
                                                    </x-badge>
                                                @endif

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

                                    {{-- STATUS LAYANAN --}}
                                    <td class="px-6 py-6 space-y-2 align-top">
                                        <div class="text-sm text-body dark:text-gray-400 space-y-0.5 whitespace-nowrap">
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
                                        @if ($row->task_id99)
                                            <x-badge variant="warning">Batal Task 99 {{ $row->task_id99 }}</x-badge>
                                        @endif

                                        {{-- Progress bar — warna solid tanpa opacity modifier --}}
                                        <div class="w-full h-1.5 bg-surface-strong rounded-full dark:bg-gray-700">
                                            <div class="h-1.5 rounded-full transition-all duration-500 {{ $row->emr_bar_color }}"
                                                style="width: {{ $row->emr_percent ?? 0 }}%">
                                            </div>
                                        </div>

                                        <div class="grid grid-cols-2 gap-2">
                                            <div class="flex items-center gap-1 text-xs text-body dark:text-gray-400">
                                                <span>EMR: {{ $row->emr_percent ?? 0 }}%</span>
                                                {{-- Tombol info kelengkapan EMR — buka modal panduan + status pasien ini --}}
                                                <button type="button"
                                                    x-on:click.stop="$dispatch('open-info-kelengkapan-emr-ri', { riHdrNo: {{ $row->rihdr_no }} })"
                                                    class="inline-flex items-center justify-center w-4 h-4 text-muted-soft transition rounded-full hover:text-brand-green hover:bg-brand-green/10 dark:hover:bg-brand-lime/15 dark:hover:text-brand-lime"
                                                    title="Lihat status & kriteria kelengkapan EMR">
                                                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                        <path stroke-linecap="round" stroke-linejoin="round"
                                                            d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                    </svg>
                                                </button>
                                            </div>
                                            <div class="text-xs text-body dark:text-gray-400">
                                                E-Resep: {{ $row->eresep_percent ?? 0 }}%
                                            </div>
                                        </div>

                                        @if ($row->diagnosis !== '-')
                                            @php
                                                $teksDiagnosa = $row->diagnosis . ($row->diagnosis_free_text !== '-' ? ' / ' . $row->diagnosis_free_text : '');
                                            @endphp
                                            {{-- Diagnosa panjang: 2 baris + Selengkapnya. Pakai <details> bawaan HTML, BUKAN
                                                 toggle Alpine per baris — island x-data di list yang di-morph Livewire bisa
                                                 lepas scope & bikin hang (kasus Pelayanan RJ 2026-08-11). --}}
                                            @if (mb_strlen($teksDiagnosa) > 110)
                                                <details class="text-xs group text-muted dark:text-gray-400">
                                                    <summary class="list-none cursor-pointer [&::-webkit-details-marker]:hidden">
                                                        <span class="font-semibold">Diagnosa:</span>
                                                        <span class="break-words line-clamp-2 group-open:line-clamp-none">{{ $teksDiagnosa }}</span>
                                                        <span class="font-medium text-brand-green dark:text-brand-lime hover:underline group-open:hidden">Selengkapnya</span>
                                                        <span class="hidden font-medium text-brand-green dark:text-brand-lime hover:underline group-open:inline">Ringkas</span>
                                                    </summary>
                                                </details>
                                            @else
                                                <div class="text-xs break-words text-muted dark:text-gray-400">
                                                    <span class="font-semibold">Diagnosa:</span><br>
                                                    {{ $teksDiagnosa }}
                                                </div>
                                            @endif
                                        @endif

                                        {{-- Validasi JSON — sementara di-comment, kalau perlu debug bisa di-uncomment
                                        <div class="text-xs p-1 rounded {{ $row->bg_check_json }}">
                                            <span class="font-semibold">Validasi JSON:</span>
                                            RI No: {{ $row->rihdr_no }} / {{ $row->rihdr_no_json }}
                                            @if (!$row->is_json_valid)
                                                <span class="text-red-600 dark:text-red-400">(Tidak Sinkron)</span>
                                            @endif
                                        </div>
                                        --}}
                                    </td>

                                    {{-- ACTION --}}
                                    <td class="px-6 py-6 align-top">
                                        @if ($row->is_batal)
                                            {{-- Batal: actions tidak diakses, konfirmasi ke Pendaftaran.
                                                 Pola sama dgn ⚡pelayanan-rj / ⚡pelayanan-ugd — mencegah petugas
                                                 salah entry (administrasi/EMR) ke record yang sudah dibatalkan. --}}
                                            <div class="flex flex-col items-center gap-2 text-center">
                                                <div class="text-red-500 dark:text-red-400">
                                                    <svg class="w-8 h-8 mx-auto" fill="none" stroke="currentColor"
                                                        viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round"
                                                            stroke-width="1.5"
                                                            d="M10 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2m7-2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                    </svg>
                                                </div>
                                                <span class="text-xs font-semibold text-red-600 dark:text-red-400">
                                                    Pasien Batal
                                                </span>
                                                <span class="text-xs text-muted dark:text-gray-400">
                                                    Konfirmasi ke<br>Pendaftaran
                                                </span>
                                            </div>
                                        @else
                                        <div class="flex items-center gap-3">

                                            <x-cetak-button wire:click="cetakEtiket('{{ $row->reg_no }}')" label="Etiket" />


                                            <x-dropdown position="left" width="w-[440px]" :melayang="true">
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

                                                        <div class="grid grid-cols-2 gap-1 items-stretch">
                                                        @can('ri.daftar.ubah')
                                                            <x-dropdown-link href="#"
                                                                wire:click.prevent="openEdit('{{ $row->rihdr_no }}')"
                                                                class="px-3 py-2 text-sm rounded-lg h-full bg-blue-50 hover:bg-blue-100 dark:bg-blue-900/20">
                                                                <div class="flex items-start gap-2">
                                                                    <svg class="w-5 h-5 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.232 5.232l3.536 3.536M9 13l6.536-6.536a2.5 2.5 0 113.536 3.536L12.536 16.536a4 4 0 01-1.414.95L7 19l1.514-4.122A4 4 0 019 13z" />
                                                                    </svg>
                                                                    <span class="min-w-0">
                                                                        <span class="block font-semibold">Pendaftaran Ubah</span>
                                                                        <span class="block text-xs font-normal text-muted dark:text-gray-400">Ubah data pendaftaran</span>
                                                                    </span>
                                                                </div>
                                                            </x-dropdown-link>
                                                        @endcan

                                                        @can('ri.daftar.bukaRekamMedis')
                                                            <x-dropdown-link href="#"
                                                                wire:click.prevent="openRekamMedis('{{ $row->rihdr_no }}')"
                                                                class="px-3 py-2 text-sm rounded-lg h-full bg-green-50 hover:bg-green-100 dark:bg-green-900/20">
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

                                                        {{-- Modul Dokumen — admisi (Mr/Tu) mengisi General Consent saat pendaftaran (host default tab generalConsent) --}}
                                                        @can('ri.daftar.bukaModulDokumen')
                                                            <x-dropdown-link href="#"
                                                                wire:click.prevent="openModulDokumen('{{ $row->rihdr_no }}')"
                                                                class="px-3 py-2 text-sm rounded-lg h-full bg-yellow-50 hover:bg-yellow-100 dark:bg-yellow-900/20">
                                                                <div class="flex items-start gap-2">
                                                                    <svg class="w-5 h-5 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                                                    </svg>
                                                                    <span class="min-w-0">
                                                                        <span class="block font-semibold">Modul Dokumen</span>
                                                                        <span class="block text-xs font-normal text-muted dark:text-gray-400">Formulir &amp; Consent Pasien</span>
                                                                    </span>
                                                                </div>
                                                            </x-dropdown-link>
                                                        @endcan

                                                        @can('ri.emr.rekonsiliasiObat')
                                                            <x-dropdown-link href="#"
                                                                wire:click.prevent="openRekonsiliasiObat('{{ $row->rihdr_no }}')"
                                                                class="px-3 py-2 text-sm rounded-lg h-full bg-cyan-50 hover:bg-cyan-100 dark:bg-cyan-900/20">
                                                                <div class="flex items-start gap-2">
                                                                    <svg class="w-5 h-5 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10" />
                                                                    </svg>
                                                                    <span class="min-w-0">
                                                                        <span class="block font-semibold">Rekonsiliasi Obat</span>
                                                                        <span class="block text-xs font-normal text-muted dark:text-gray-400">Obat Bawaan Pasien</span>
                                                                    </span>
                                                                </div>
                                                            </x-dropdown-link>
                                                        @endcan

                                                        @can('ri.daftar.bukaAdministrasi')
                                                            <x-dropdown-link href="#"
                                                                wire:click.prevent="openAdministrasiPasien('{{ $row->rihdr_no }}')"
                                                                class="px-3 py-2 text-sm rounded-lg h-full bg-purple-50 hover:bg-purple-100 dark:bg-purple-900/20">
                                                                <div class="flex items-start gap-2">
                                                                    <svg class="w-5 h-5 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M2 8h20v12a1 1 0 01-1 1H3a1 1 0 01-1-1V8zm0 0V6a1 1 0 011-1h18a1 1 0 011 1v2M12 14a2 2 0 100-4 2 2 0 000 4z" />
                                                                    </svg>
                                                                    <span class="min-w-0">
                                                                        <span class="block font-semibold">Administrasi</span>
                                                                        <span class="block text-xs font-normal text-muted dark:text-gray-400">Tarif &amp; biaya pasien</span>
                                                                    </span>
                                                                </div>
                                                            </x-dropdown-link>
                                                        @endcan

                                                        @can('ri.pindahKamar')
                                                            <x-dropdown-link href="#"
                                                                wire:click.prevent="openPindahKamar('{{ $row->rihdr_no }}')"
                                                                class="px-3 py-2 text-sm rounded-lg h-full bg-orange-50 hover:bg-orange-100 dark:bg-orange-900/20">
                                                                <div class="flex items-start gap-2">
                                                                    <svg class="w-5 h-5 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4" />
                                                                    </svg>
                                                                    <span class="min-w-0">
                                                                        <span class="block font-semibold">Pindah Kamar</span>
                                                                        <span class="block text-xs font-normal text-muted dark:text-gray-400">{{ $row->room_name ?? '-' }}</span>
                                                                    </span>
                                                                </div>
                                                            </x-dropdown-link>
                                                        @endcan

                                                        @can('ri.daftar.bukaBerkasBpjs')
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
                                                                    <svg class="w-5 h-5 mt-0.5 shrink-0 text-brand dark:text-brand-lime" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                                                    </svg>
                                                                    <span class="min-w-0">
                                                                        <span class="block font-semibold text-brand dark:text-brand-lime">Kirim iDRG / INACBG</span>
                                                                        <span class="block text-xs font-normal text-muted dark:text-gray-400">E-Klaim Kemenkes</span>
                                                                    </span>
                                                                </div>
                                                            </x-dropdown-link>
                                                            @endif
                                                        @endcan

                                                        @can('ri.emr.codingFhir')
                                                            <x-dropdown-link href="#"
                                                                wire:click.prevent="openCodingFhir('{{ $row->rihdr_no }}')"
                                                                class="px-3 py-2 text-sm rounded-lg h-full bg-brand-green/5 hover:bg-brand-green/10 dark:bg-brand-green/10">
                                                                <div class="flex items-start gap-2">
                                                                    <svg class="w-5 h-5 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4" />
                                                                    </svg>
                                                                    <span class="min-w-0">
                                                                        <span class="block font-semibold">Coding SATUSEHAT</span>
                                                                        <span class="block text-xs font-normal text-muted dark:text-gray-400">Kode SNOMED sesudah pelayanan</span>
                                                                    </span>
                                                                </div>
                                                            </x-dropdown-link>
                                                        @endcan

                                                        @can('ri.satusehat.kirim')
                                                            <x-dropdown-link href="#"
                                                                wire:click.prevent="openSatuSehat('{{ $row->rihdr_no }}')"
                                                                class="px-3 py-2 text-sm rounded-lg h-full bg-teal-50 hover:bg-teal-100 dark:bg-teal-900/20 dark:hover:bg-teal-900/40">
                                                                <div class="flex items-start gap-2">
                                                                    <svg class="w-5 h-5 mt-0.5 shrink-0 text-teal-600 dark:text-teal-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12" />
                                                                    </svg>
                                                                    <span class="min-w-0">
                                                                        <span class="block font-semibold">Kirim Satu Sehat</span>
                                                                        <span class="block text-xs font-normal text-muted dark:text-gray-400">Encounter RI (IMP) &amp; resource</span>
                                                                    </span>
                                                                </div>
                                                            </x-dropdown-link>
                                                        @endcan

                                                        {{-- Cek Jumlah Record & Reset per tab Administrasi — manager ke atas (AksiRole::RI_RESET_ADMINISTRASI) --}}
                                                        @can('ri.resetAdministrasi')
                                                            <x-dropdown-link href="#"
                                                                wire:click.prevent="openCekJumlahRecord({{ $row->rihdr_no }})"
                                                                class="px-3 py-2 text-sm rounded-lg h-full bg-gray-50 hover:bg-gray-100 dark:bg-gray-800/40 dark:hover:bg-gray-800">
                                                                <div class="flex items-start gap-2">
                                                                    <svg class="w-5 h-5 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M4 7v10c0 2 3.6 4 8 4s8-2 8-4V7M4 7c0 2 3.6 4 8 4s8-2 8-4M4 7c0-2 3.6-4 8-4s8 2 8 4m-16 5c0 2 3.6 4 8 4s8-2 8-4" />
                                                                    </svg>
                                                                    <span class="min-w-0">
                                                                        <span class="block font-semibold">Cek Jumlah Record</span>
                                                                        <span class="block text-xs font-normal text-muted dark:text-gray-400">Total record &amp; reset tiap tab Administrasi</span>
                                                                    </span>
                                                                </div>
                                                            </x-dropdown-link>
                                                        @endcan
                                                        </div>

                                                        {{-- Tombol Hapus DINONAKTIFKAN (dikomentari, permintaan user 2026-10-28) — divider + Hapus untuk
                                                             Admin, Manager Medis, Manager Umum. Hapus tanda komentar ini untuk memunculkan kembali.
                                                        <div
                                                            class="my-1 border-t border-hairline dark:border-gray-700">
                                                        </div>

                                                        @hasanyrole(['Admin', 'Manager Medis', 'Manager Umum'])
                                                            <x-dropdown-link href="#"
                                                                wire:click.prevent="requestDelete('{{ $row->rihdr_no }}')"
                                                                class="w-full px-3 py-2 text-sm font-semibold text-red-600 rounded-lg bg-red-50 hover:bg-red-100 dark:bg-red-900/30 dark:text-red-400">
                                                                <div class="flex items-center justify-center gap-2">
                                                                    <svg class="w-5 h-5" fill="none"
                                                                        stroke="currentColor" viewBox="0 0 24 24"
                                                                        stroke-width="2">
                                                                        <path stroke-linecap="round"
                                                                            stroke-linejoin="round"
                                                                            d="M6 7h12M9 7V5a3 3 0 016 0v2m-9 0l1 12h8l1-12" />
                                                                    </svg>
                                                                    <span>Hapus</span>
                                                                </div>
                                                            </x-dropdown-link>
                                                        @endhasanyrole
                                                        --}}

                                                        {{-- Batal Task 99 — paling bawah menu, dipisah garis, khusus Admin: jauh dari tombol harian supaya tak
                                                             terklik. Dialog konfirmasi ada di host task-id-99 (x-konfirmasi-batal-task99), karena dialog
                                                             x-confirm-button ikut tersembunyi saat menu titik-3 menutup. Redup bila Task 99 sudah tercatat. --}}
                                                        @can('ri.daftar.batalTaskId99')
                                                        @php
                                                            $pesanKonfirmasiTask99Ri = $row->task_id99
                                                            ? "Task 99 untuk {$row->reg_name} sudah tercatat ({$row->task_id99}). Jalankan lagi?"
                                                            : "Batalkan kunjungan RI {$row->reg_name} (RI {$row->rihdr_no})? Encounter SATUSEHAT yang sudah terkirim ikut dibatalkan — TIDAK bisa dikembalikan.";
                                                        @endphp
                                                            <div class="my-1 border-t border-hairline dark:border-gray-700"></div>
                                                            <x-dropdown-link href="#"
                                                                x-on:click.prevent="$dispatch('task-id-batal-konfirmasi-ri', { no: {{ $row->rihdr_no }}, pesan: {{ \Illuminate\Support\Js::from($pesanKonfirmasiTask99Ri) }} })"
                                                                class="w-full px-3 py-2 text-sm rounded-lg bg-red-50 hover:bg-red-100 dark:bg-red-900/20 dark:hover:bg-red-900/30 {{ $row->task_id99 ? 'opacity-60' : '' }}">
                                                                <div class="flex items-start gap-2 text-red-700 dark:text-red-400">
                                                                    <span class="mt-0.5 shrink-0"><x-ikon nama="batalkan" ukuran="w-5 h-5" /></span>
                                                                    <span class="min-w-0">
                                                                        <span class="block font-semibold">Batal Kunjungan (Task 99)</span>
                                                                        <span class="block text-xs font-normal text-muted dark:text-gray-400">Encounter SATUSEHAT ikut batal · tak bisa dikembalikan</span>
                                                                    </span>
                                                                </div>
                                                            </x-dropdown-link>
                                                        @endcan
                                                    </div>
                                                </x-slot>
                                            </x-dropdown>

                                        </div>
                                        @endif
                                    </td>

                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="px-6 py-16">
                                        <div class="flex flex-col items-center justify-center gap-3">
                                            <svg class="w-12 h-12 text-muted-soft" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M20 13V6a2 2 0 00-2-2H6a2 2 0 00-2 2v7m16 0v5a2 2 0 01-2 2H6a2 2 0 01-2-2v-5m16 0h-2.586a1 1 0 00-.707.293l-2.414 2.414a1 1 0 01-.707.293h-3.172a1 1 0 01-.707-.293l-2.414-2.414A1 1 0 006.586 13H4" /></svg>
                                            <p class="text-base font-medium text-muted dark:text-gray-400">Belum ada data Rawat Inap</p>
                                        </div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>

                    </table>
                </div>

                {{-- PAGINATION --}}
                <div
                    class="sticky bottom-0 z-10 px-4 py-3 bg-canvas border-t border-hairline rounded-b-2xl
                            dark:bg-gray-900 dark:border-gray-700">
                    {{ $this->rows->links() }}
                </div>

            </div>

            {{-- Child components --}}
            {{-- Host aksi Batal kunjungan (task-id-99 RI) — mount 1×. --}}
            @can('ri.daftar.batalTaskId99')
                <livewire:pages::transaksi.ri.task-id-pelayanan.task-id-99 wire:key="task-id-99-ri-host" />
            @endcan
            <livewire:pages::transaksi.ri.daftar-ri.daftar-ri-actions wire:key="daftar-ri-actions" />

            {{-- Daftar tunggu rujukan masuk RAWAT INAP (listen: rujukan-masuk-disetujui.open).
                 Di luar toolbar sticky supaya modalnya tidak tertimbun navbar. --}}
            @can('ri.daftar.tambah')
                <livewire:pages::transaksi.rujukan.rujukan-masuk.rujukan-masuk-disetujui pintu="ri"
                    wire:key="rujukan-masuk-disetujui-ri" />
            @endcan
            {{-- EMR RI + Coding SATUSEHAT RI: satu modal bertab (mendengar 'emr-ri.rekam-medis.open' & 'coding-fhir-ri.open') --}}
            <livewire:pages::transaksi.ri.emr-coding-ri.emr-coding-ri wire:key="emr-coding-ri" />
            <livewire:pages::transaksi.ri.administrasi-ri.administrasi-ri wire:key="administrasi-ri-actions" />
            <livewire:pages::transaksi.ri.administrasi-ri.pindah-kamar-ri wire:key="pindah-kamar-ri" />

            {{-- Modal Rekonsiliasi Obat (Farmasi) — listen ke event rekonsiliasi-obat-ri.open --}}
            <livewire:pages::transaksi.ri.rekonsiliasi-obat-ri.rekonsiliasi-obat-ri wire:key="rekonsiliasi-obat-ri" />

            {{-- iDRG/INACBG Modal (sibling, listen ke event daftar-ri.idrg.open) --}}
            <livewire:pages::transaksi.ri.daftar-ri.idrg-ri-actions wire:key="idrg-ri-actions" />
            <livewire:pages::transaksi.ri.daftar-ri.satu-sehat-ri-actions wire:key="satu-sehat-ri-actions" />
            <livewire:pages::transaksi.ri.daftar-ri.cek-jumlah-record-ri-actions wire:key="cek-jumlah-record-ri-actions" />
            <livewire:pages::transaksi.ri.daftar-ri-bulanan.berkas-bpjs-ri-actions wire:key="berkas-bpjs-ri-actions" />

            <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.modul-dokumen-ri wire:key="modul-dokumen-ri" />
            <livewire:pages::transaksi.ri.emr-ri.log-aktivitas.log-aktivitas-ri wire:key="log-aktivitas-ri" />
            <livewire:pages::components.rekam-medis.etiket.cetak-etiket wire:key="cetak-etiket-ri" />

            {{-- Modal panduan kriteria kelengkapan EMR RI (dibuka dari tombol info ⓘ samping label "EMR: x%") --}}
            <livewire:pages::transaksi.ri.daftar-ri.info-kelengkapan-emr wire:key="info-kelengkapan-emr-ri" />

        </div>
    </div>
</div>
