<?php

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\WithPagination;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Txn\Rj\EmrCompletenessRJTrait;
use App\Http\Traits\Txn\Rj\JsonKunjunganRJTrait;

new class extends Component {
    use WithPagination, WithRenderVersioningTrait, EmrCompletenessRJTrait, JsonKunjunganRJTrait;

    public array $renderVersions = [];
    protected array $renderAreas = ['pelayanan-rj-toolbar'];

    /* -------------------------
     | Filter & Pagination state
     | Pelayanan RJ: fokus EMR (erm_status), tidak ada filter Klaim / Status RJ
     * ------------------------- */
    public string $searchKeyword = '';
    public string $filterTanggal = '';
    public string $filterStatus = 'A'; // erm_status: A=Belum Dilayani, L=Selesai
    public string $filterKlaim = ''; // '' | 'BPJS' | 'UMUM' — pakai klaim_status di rsmst_klaimtypes (JM dianggap BPJS)
    public string $filterPoli = '';
    public string $filterDokter = '';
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
        $this->incrementVersion('pelayanan-rj-toolbar');
    }

    public function updatedFilterKlaim(): void
    {
        $this->resetPage();
        $this->incrementVersion('pelayanan-rj-toolbar');
    }

    public function updatedFilterPoli(): void
    {
        $this->resetPage();
        $this->incrementVersion('pelayanan-rj-toolbar');
    }

    public function updatedFilterDokter(): void
    {
        $this->resetPage();
        $this->incrementVersion('pelayanan-rj-toolbar');
    }

    public function updatedItemsPerPage(): void
    {
        $this->resetPage();
        $this->incrementVersion('pelayanan-rj-toolbar');
    }

    /* -------------------------
     | Reset filters
     * ------------------------- */
    public function resetFilters(): void
    {
        $this->reset(['searchKeyword', 'filterStatus', 'filterKlaim', 'filterPoli', 'filterDokter']);
        $this->filterStatus = 'A';
        $this->filterTanggal = Carbon::now()->format('d/m/Y');
        $this->incrementVersion('pelayanan-rj-toolbar');
        $this->resetPage();
    }

    /* -------------------------
     | Child modal triggers — pelayanan-only
     * ------------------------- */
    #[Authorize('rj.pelayanan.bukaRekamMedis')]
    public function openRekamMedis(string $rjNo): void
    {
        $this->dispatch('emr-rj.rekam-medis.open', rjNo: $rjNo);
    }

    /** Coding SATUSEHAT (EMR RJ FHIR) — kode SNOMED diisi sesudah pelayanan. */
    public function openCodingFhir(string $rjNo): void
    {
        $this->dispatch('coding-fhir-rj.open', rjNo: $rjNo);
    }

    #[Authorize('rj.pelayanan.bukaModulDokumen')]
    public function openModulDokumen(int $rjNo): void
    {
        $this->dispatch('emr-rj.modul-dokumen.open', rjNo: $rjNo);
    }

    #[Authorize('rj.pelayanan.bukaAdministrasi')]
    public function openAdministrasiPasien(string $rjNo): void
    {
        $this->dispatch('emr-rj.administrasi.open', rjNo: $rjNo);
    }

    /* -------------------------
     | Refresh after child save
     * ------------------------- */
    #[On('refresh-after-rj.saved')]
    public function refreshAfterSaved(): void
    {
        $this->incrementVersion('pelayanan-rj-toolbar');
        $this->resetPage();
    }

    /**
     * Ambil skrining risiko bunuh diri (C-SSRS) TERAKHIR dari penilaian.resikoBunuhDiri[].
     * "Terakhir" = tglPenilaian paling baru (input manual, bisa diisi mundur —
     * urutan array tidak dijamin kronologis); fallback urutan input.
     * Return kosong jika kategori bukan Rendah/Sedang/Tinggi → penanda tidak tampil.
     * Sengaja inline per komponen (bukan helper bersama) — struktur JSON tiap
     * modul bisa berubah sendiri-sendiri tanpa saling merusak.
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

    /* -------------------------
     | Computed queries — Pelayanan RJ: status pakai erm_status (EMR)
     * ------------------------- */
    #[Computed]
    public function baseQuery()
    {
        [$start, $end] = $this->dateRange();

        $statusColumn = DB::raw("NVL(h.erm_status, 'A')");

        // Kolom di sini = yang DITAMPILKAN daftar + yang dipakai filter/urut, tidak lebih.
        // Query ini mencakup seluruh pasien di tanggal itu, jadi yang mahal (CLOB JSON,
        // hitungan lab/rad/PRMRJ) TIDAK di sini — dihitung di rows() hanya untuk baris
        // halaman aktif.
        $query = DB::table('rstxn_rjhdrs as h')
            ->join('rsmst_pasiens as p', 'p.reg_no', '=', 'h.reg_no')
            ->leftJoin('rsmst_polis as po', 'po.poli_id', '=', 'h.poli_id')
            ->leftJoin('rsmst_doctors as d', 'd.dr_id', '=', 'h.dr_id')
            ->leftJoin('rsmst_klaimtypes as k', 'k.klaim_id', '=', 'h.klaim_id')
            ->select(['h.rj_no', 'h.nobooking', DB::raw("to_char(h.rj_date,'dd/mm/yyyy hh24:mi:ss') as rj_date_display"), 'h.reg_no', 'p.reg_name', 'p.sex', 'p.address', DB::raw("to_char(p.birth_date,'dd/mm/yyyy') as birth_date"), 'h.no_antrian', 'po.poli_desc', 'd.dr_name', 'h.klaim_id', 'h.shift', 'h.rj_status', 'h.erm_status', 'h.vno_sep', 'k.klaim_desc', 'k.klaim_status'])
            ->whereBetween('h.rj_date', [$start, $end])
            ->where('h.klaim_id', '!=', 'KR') // Kronis (ambil obat) bukan kunjungan pelayanan — seragam dgn apotek/kasir/daftar-rj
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
            $query->where(function ($subQuery) {
                $subQuery->where('k.klaim_status', 'BPJS')->orWhere('h.klaim_id', 'JM');
            });
        } elseif ($this->filterKlaim === 'UMUM') {
            $query->where(function ($subQuery) {
                $subQuery->where(function ($subQueryKlaim) {
                    $subQueryKlaim->where('k.klaim_status', '!=', 'BPJS')->orWhereNull('k.klaim_status');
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
                    ->orWhere(DB::raw('UPPER(p.reg_name)'), 'like', "%{$keyword}%");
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

        return $query;
    }

    /**
     * Tabel PRMRJ terpasang? Memakai KUNCI CACHE YANG SAMA dengan
     * PrmrjTrait::checkPrmrjTable() supaya dua tempat ini tak pernah berbeda
     * pendapat, tanpa harus menarik seluruh trait ke komponen daftar ini
     * (trait-nya besar dan berisiko bentrok nama method).
     */
    private function prmrjTabelAda(): bool
    {
        return \Illuminate\Support\Facades\Cache::remember('prmrj.tabel.ada', 300, function () {
            try {
                DB::table('rstxn_prmrjs')->limit(1)->exists();

                return true;
            } catch (\Throwable) {
                return false;
            }
        });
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
        // Pelayanan RJ: tidak include pending booking — dokter hanya lihat pasien
        // yang sudah checkin (rstxn_rjhdrs). Pending booking ada di daftar-rj (pendaftaran).
        // PERF: ambil header dulu (locator CLOB, body BELUM dibaca via OCI = murah),
        // sort + slice ke halaman aktif, BARU baca CLOB + decode JSON hanya untuk baris
        // yang benar-benar tampil. Hindari N× baca CLOB utk seluruh pasien hari
        // itu padahal hanya ~itemsPerPage yang dirender. Urutan & count identik dgn
        // sebelumnya (sort dr_name desc lalu no_antrian int asc).
        $all = $this->baseQuery()
            ->get()
            ->sort(function ($a, $b) {
                $drCmp = strcmp($b->dr_name ?? '', $a->dr_name ?? '');
                if ($drCmp !== 0) {
                    return $drCmp;
                }
                return (int) ($a->no_antrian ?? 0) - (int) ($b->no_antrian ?? 0);
            })
            ->values();

        $page = \Illuminate\Pagination\Paginator::resolveCurrentPage();
        $perPage = $this->itemsPerPage;

        $pageRows = $all->slice(($page - 1) * $perPage, $perPage)->values();

        // CLOB JSON SENGAJA tidak ikut query daftar: query itu mencakup seluruh pasien
        // hari itu, dan bila satu kunjungan sedang di-UPDATE (simpan Surat Kontrol/SKDP)
        // versi LOB lamanya bisa hilang → ORA-01555 di oci_fetch_array, seluruh daftar
        // mati (2026-10-26). Di sini dibaca terpisah, hanya untuk baris halaman aktif.
        $jsonPerRjNo = $this->bacaJsonKunjunganRJ($pageRows->pluck('rj_no')->all());

        $rjNoHalaman = $pageRows->pluck('rj_no')->all();

        $labPerRjNo = DB::table('lbtxn_checkuphdrs')
            ->whereIn('ref_no', $rjNoHalaman)
            ->where('status_rjri', 'RJ')
            ->where('checkup_status', '!=', 'B')
            ->groupBy('ref_no')
            ->selectRaw('ref_no, COUNT(*) as jumlah')
            ->pluck('jumlah', 'ref_no')
            ->all();

        $radPerRjNo = DB::table('rstxn_rjrads')
            ->whereIn('rj_no', $rjNoHalaman)
            ->groupBy('rj_no')
            ->selectRaw('rj_no, COUNT(*) as jumlah')
            ->pluck('jumlah', 'rj_no')
            ->all();

        // PRMRJ bertumpu pada reg_no — "pasien ini punya PRMRJ" (tautan ke kunjungan ada
        // di dalam CLOB, Oracle di sini tak punya JSON_VALUE). Tabelnya bisa belum
        // terpasang di sebagian lingkungan → hanya ditanya bila ada.
        $prmrjPerRegNo = $this->prmrjTabelAda()
            ? DB::table('rstxn_prmrjs')
                ->whereIn('reg_no', $pageRows->pluck('reg_no')->unique()->values()->all())
                ->groupBy('reg_no')
                ->selectRaw('reg_no, COUNT(DISTINCT prmrj_no) as jumlah')
                ->pluck('jumlah', 'reg_no')
                ->all()
            : [];

        $pageRows = $pageRows
            ->map(function ($row) use ($jsonPerRjNo, $labPerRjNo, $radPerRjNo, $prmrjPerRegNo) {
                $row->is_booking_pending = false;
                $row->lab_status = (int) ($labPerRjNo[$row->rj_no] ?? 0);
                $row->rad_status = (int) ($radPerRjNo[$row->rj_no] ?? 0);
                $row->prmrj_status = (int) ($prmrjPerRegNo[$row->reg_no] ?? 0);

                // Locator basi (ORA-01555/ORA-22924) → helper mengambil ulang per baris;
                // satu baris gagal tidak menjatuhkan daftar.
                $jsonRaw = $jsonPerRjNo[$row->rj_no] ?? '';
                $json = json_decode($jsonRaw ?: '{}', true) ?? [];

                // EMR completeness — weighted S15/O20/A25/P30/N10 (kode SNOMED keluhan utama ikut S; kode alergi terpisah). Logic ada di EmrCompletenessRJTrait.
                // Field "screening" (alergi, RPD) dianggap terisi kalau non-empty (termasuk "Tidak ada"),
                // sesuai praktik klinis — dokter wajib explicit isi negatif, jangan dibiarkan kosong.
                $pct = $this->calculateEmrPercentRJ($json);
                $row->emr_percent = $pct['emr'];
                $row->eresep_percent = isset($json['eresep']) || isset($json['eresepRacikan']) ? 100 : 0;
                $row->task_id4 = $json['taskIdPelayanan']['taskId4'] ?? null;
                $row->task_id5 = $json['taskIdPelayanan']['taskId5'] ?? null;
                $row->task_id6 = $json['taskIdPelayanan']['taskId6'] ?? null;
                $row->task_id7 = $json['taskIdPelayanan']['taskId7'] ?? null;

                // Keputusan skrining awal RJ — hanya tampilkan jika perlu eskalasi (IGD / Disegerakan).
                $row->screening_keputusan = $json['screening']['keputusan'] ?? null;

                /* Penanda risiko bunuh diri C-SSRS (Rendah/Sedang/Tinggi) — dari JSON
                   yang sudah di-decode, tanpa query tambahan. Kosong = tidak tampil. */
                $row->resiko_bunuh_diri = $this->hitungResikoBunuhDiriTerakhir($json);

                if (isset($json['sep']['reqSep']['request']['t_sep']['rujukan']['tglRujukan'])) {
                    $tglRujukan = Carbon::parse($json['sep']['reqSep']['request']['t_sep']['rujukan']['tglRujukan']);
                    $batas = $tglRujukan->copy()->addMonths(3);
                    // Sisa dihitung dari TANGGAL KUNJUNGAN (bukan hari ini) — data tanggal lampau tidak jadi minus.
                    $tglKunjungan = filled($row->rj_date_display ?? null) ? Carbon::createFromFormat('d/m/Y H:i:s', $row->rj_date_display)->startOfDay() : now()->startOfDay();
                    $sisaHari = (int) $tglKunjungan->diffInDays($batas, false);
                    $row->masa_rujukan = 'Masa berlaku Rujukan <br>' . $tglRujukan->format('d/m/Y') . ' s/d ' . $batas->format('d/m/Y') . '<br>Sisa : ' . $sisaHari . ' hari';
                } else {
                    $row->masa_rujukan = null;
                }

                // Keterangan masuk BPJS (jenis kunjungan saat pendaftaran) — label sama dgn kunjunganOptions di daftar-rj-actions.
                $kunjunganId = (string) ($json['kunjunganId'] ?? '');
                $kunjunganLabel = match ($kunjunganId) {
                    '1' => 'Rujukan FKTP',
                    '2' => 'Rujukan Internal',
                    '3' => 'Kontrol',
                    '4' => 'Rujukan Antar RS',
                    default => null,
                };
                if ($kunjunganLabel) {
                    $sub = match ($kunjunganId) {
                        '2' => $json['internal12Desc'] ?? null,
                        '3' => $json['kontrol12Desc'] ?? null,
                        default => null,
                    };
                    if (!empty($json['postInap'])) {
                        $sub = trim(($sub ? $sub . ' · ' : '') . 'Post Inap');
                    }
                    $kunjunganLabel .= ($sub && $sub !== '-') ? ' (' . $sub . ')' : '';
                }
                $row->kunjungan_bpjs = $kunjunganLabel;

                $row->admin_user = isset($json['AdministrasiRj']) ? $json['AdministrasiRj']['userLog'] ?? '✔' : '—';
                $row->tindak_lanjut = $json['perencanaan']['tindakLanjut']['tindakLanjut'] ?? '-';
                $row->tindak_lanjut_detail = $json['perencanaan']['tindakLanjut'] ?? null;
                $row->tgl_kontrol = $json['kontrol']['tglKontrol'] ?? '-';
                $row->no_skdp_bpjs = $json['kontrol']['noSKDPBPJS'] ?? '-';
                $row->kontrol_detail = $json['kontrol'] ?? null;

                $row->diagnosis = isset($json['diagnosis']) && is_array($json['diagnosis']) ? implode('# ', array_column($json['diagnosis'], 'icdX')) : '-';
                $row->diagnosis_free_text = $json['diagnosisFreeText'] ?? '-';
                $row->procedure = isset($json['procedure']) && is_array($json['procedure']) ? implode('# ', array_column($json['procedure'], 'procedureId')) : '-';
                $row->procedure_free_text = $json['procedureFreeText'] ?? '-';

                $row->status_resep = $json['statusResep']['status'] ?? null;
                $row->status_resep_label = $row->status_resep === 'DITUNGGU' ? 'Ditunggu' : ($row->status_resep === 'DITINGGAL' ? 'Ditinggal' : '-');
                $row->status_resep_color = $row->status_resep === 'DITUNGGU' ? 'green' : ($row->status_resep === 'DITINGGAL' ? 'yellow' : 'gray');
                $row->no_booking = $row->nobooking ?? ($json['noBooking'] ?? '-');
                $row->rj_no_json = $json['rjNo'] ?? '-';
                $row->is_json_valid = $row->rj_no == $row->rj_no_json;
                $row->bg_check_json = $row->is_json_valid ? 'bg-green-100' : 'bg-red-100';

                // Status berdasarkan urutan Task ID (4=Masuk Poli, 5=Keluar Poli, 6=Menunggu Resep, 7=Terima Resep)
                // BATAL HANYA DARI rj_status='F' (batalKunjungan di kasir-rj). taskId99 SENGAJA
                // tidak ikut dinilai: itu laporan batal ke antrean BPJS dan tidak menyentuh
                // status transaksi — lihat komentar batalKunjungan() di kasir-rj.
                $tasks = $json['taskIdPelayanan'] ?? [];
                if ($row->rj_status === 'F') {
                    $row->status_text = 'Batal';
                    $row->status_variant = 'danger';
                } elseif (!empty($tasks['taskId7'])) {
                    $row->status_text = 'Pasien Menerima Resep';
                    $row->status_variant = 'success';
                } elseif (!empty($tasks['taskId6'])) {
                    $row->status_text = 'Menunggu Resep';
                    $row->status_variant = 'warning';
                } elseif (!empty($tasks['taskId5'])) {
                    $row->status_text = 'Keluar Poli';
                    $row->status_variant = 'brand';
                } elseif (!empty($tasks['taskId4'])) {
                    $row->status_text = 'Masuk Poli';
                    $row->status_variant = 'warning';
                } elseif (!empty($tasks['taskId3'])) {
                    $row->status_text = 'Pendaftaran';
                    $row->status_variant = 'alternative';
                } else {
                    $row->status_text = 'Belum Dilayani';
                    $row->status_variant = 'gray';
                }

                return $row;
            });

        return new \Illuminate\Pagination\LengthAwarePaginator($pageRows, $all->count(), $perPage, $page, ['path' => request()->url()]);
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
        // NOTE: dokterList HANYA depend pada filterTanggal — "semua dokter yang
        // praktek pada tanggal tersebut". Filter lain (status, klaim, searchKeyword)
        // sengaja TIDAK dipakai supaya opsi dropdown stabil: user bisa pindah-pindah
        // status/klaim tanpa kehilangan dokter yang sudah dipilih, meskipun query
        // utama jadi kosong.
        [$start, $end] = $this->dateRange();

        return DB::table('rstxn_rjhdrs')
            ->select(
                'rstxn_rjhdrs.dr_id',
                DB::raw('MAX(rsmst_doctors.dr_name) as dr_name'),
                'rstxn_rjhdrs.poli_id',
                DB::raw('MAX(rsmst_polis.poli_desc) as poli_desc'),
                DB::raw('COUNT(DISTINCT rstxn_rjhdrs.rj_no) as total_pasien'),
            )
            ->join('rsmst_doctors', 'rsmst_doctors.dr_id', '=', 'rstxn_rjhdrs.dr_id')
            ->join('rsmst_polis', 'rsmst_polis.poli_id', '=', 'rstxn_rjhdrs.poli_id')
            // whereBetween (sargable) menggantikan to_char(rj_date)= yang mematikan index tanggal.
            ->whereBetween('rstxn_rjhdrs.rj_date', [$start, $end])
            ->where('rstxn_rjhdrs.klaim_id', '!=', 'KR') // exclude Kronis — konsisten dgn query utama
            ->groupBy('rstxn_rjhdrs.dr_id', 'rstxn_rjhdrs.poli_id')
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

    /* Auto-print via local print agent (sirus-print-agent.exe) di PC user.
       Trigger sibling component <cetak-etiket-auto> yang generate PDF →
       encode base64 → JS fetch ke http://localhost:9999 → silent print
       ke printer "etiket". */
    public function autoPrintEtiket(string $regNo): void
    {
        $this->dispatch('cetak-etiket-auto.print', regNo: $regNo);
    }

};
?>

{{-- ✅ wire:key di level paling atas — seluruh halaman re-render saat filter berubah --}}
{{-- Child components aman karena punya static wire:key masing-masing              --}}
<div>
    <x-page-title
        title="Pelayanan Rawat Jalan"
        subtitle="Kelola pelayanan poli & EMR pasien rawat jalan" />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-0 pb-6">

            {{-- TOOLBAR --}}
            <div
                class="sticky z-30 px-4 pt-1 pb-2 bg-surface-soft border-b border-hairline top-16 dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-end gap-3" wire:key="{{ $this->renderKey('pelayanan-rj-toolbar', []) }}">

                    {{-- SEARCH — flex-1, isi sisa ruang setelah filter lain --}}
                    <div class="w-full sm:flex-1 sm:min-w-[12rem]">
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
                                placeholder="Cari No RJ / No RM / Nama / NIK / No BPJS / No SEP / No Booking..." />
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

                    {{-- FILTER STATUS — erm_status --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Status" />
                        <x-select-input wire:model.live="filterStatus" class="w-full mt-1 sm:w-44">
                            <option value="">Semua</option>
                            <option value="A">Belum Dilayani</option>
                            <option value="L">Selesai</option>
                        </x-select-input>
                    </div>

                    {{-- FILTER KLAIM — BPJS / UMUM --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Klaim" />
                        <x-select-input wire:model.live="filterKlaim" class="w-full mt-1 sm:w-32">
                            <option value="">Semua</option>
                            <option value="BPJS">BPJS</option>
                            <option value="UMUM">UMUM</option>
                        </x-select-input>
                    </div>

                    {{-- FILTER DOKTER --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Dokter" />
                        <x-select-input wire:model.live="filterDokter" class="w-full mt-1 sm:w-56">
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

                        <div class="w-20">
                            <x-select-input wire:model.live="itemsPerPage" class="text-sm" title="Per halaman">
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

            {{-- TABLE WRAPPER --}}
            <div
                class="mt-4 flex flex-col flex-1 min-h-0 bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900">

                <div
                    class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                    <table class="w-full min-w-[1200px] break-words text-base -mt-3 border-separate border-spacing-y-3 table-fixed">

                        <thead class="sticky top-0 z-10 [&_th]:bg-surface-card dark:[&_th]:bg-gray-800">
                            <tr
                                class="text-sm font-semibold tracking-wide text-left text-muted uppercase dark:text-gray-300">
                                <th class="px-6 py-3 w-[26%]">Pasien</th>
                                <th class="px-6 py-3 w-[20%]">Poli</th>
                                <th class="px-6 py-3 w-[19%]">Status Layanan</th>
                                <th class="px-6 py-3 w-[18%]">Tindak Lanjut</th>
                                <th class="px-6 py-3 w-[17%] text-center">Action</th>
                            </tr>
                        </thead>

                        <tbody>
                            @php $canDetailKunjungan = auth()->user()?->can('rj.detailKunjungan') ?? false; @endphp
                            @forelse($this->rows as $row)
                                <tr wire:key="pelayanan-rj-row-{{ $row->rj_no }}" x-data="{ expanded: false }"
                                    style="position: relative;"
                                    class="transition rounded-2xl shadow-sm ring-1 ring-hairline dark:ring-gray-700
                                    {{ $row->is_booking_pending
                                        ? 'bg-amber-50 dark:bg-amber-900/10 hover:shadow-md hover:bg-amber-100 dark:hover:bg-amber-900/20 border-l-4 border-amber-400'
                                        : ($row->status_text === 'Batal'
                                            ? 'bg-error/5 dark:bg-red-900/10 hover:shadow-md hover:bg-error/10 dark:hover:bg-red-900/20 border-l-4 border-error'
                                            : ($row->erm_status === 'L'
                                                ? 'bg-emerald-50 dark:bg-emerald-900/10 hover:shadow-md hover:bg-brand-green/10 dark:hover:bg-emerald-900/20 border-l-4 border-emerald-500'
                                                : 'bg-canvas dark:bg-gray-900 hover:shadow-lg hover:bg-surface-soft dark:hover:bg-gray-800')) }}">

                                    {{-- PASIEN --}}
                                    <td class="px-6 py-6 space-y-3 align-middle">
                                        {{-- Toggle Detail chevron — absolute, bottom-center row (di dalam card) --}}
                                        <button type="button" x-on:click="expanded = !expanded"
                                            class="absolute z-10 inline-flex items-center justify-center w-7 h-7 text-muted transition bg-canvas border border-hairline rounded-full shadow-sm hover:text-brand-green hover:bg-brand-green/10 dark:bg-gray-900 dark:border-gray-700 dark:hover:bg-emerald-900/30 dark:hover:text-brand-lime"
                                            style="left: 50%; bottom: 4px; transform: translateX(-50%);"
                                            :title="expanded ? 'Sembunyikan detail' : 'Tampilkan detail'">
                                            <svg class="w-4 h-4 transition-transform"
                                                :class="expanded ? 'rotate-180' : ''" fill="none"
                                                stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5">
                                                <path stroke-linecap="round" stroke-linejoin="round"
                                                    d="M19 9l-7 7-7-7" />
                                            </svg>
                                        </button>

                                        <div class="flex items-center gap-4">
                                            <div
                                                class="flex flex-col items-center justify-center w-16 h-16 rounded-xl bg-brand-green/10 text-brand-green dark:bg-brand-lime/15 dark:text-brand-lime">
                                                <span class="text-2xl font-bold leading-none">
                                                    {{ $row->no_antrian ?: '-' }}
                                                </span>
                                                <span class="text-[9px] font-medium mt-0.5 text-center leading-tight">
                                                    antrian
                                                </span>
                                            </div>
                                            <x-list.identitas-pasien :regNo="$row->reg_no" :nama="$row->reg_name" :sex="$row->sex"
                                                :tglLahir="$row->birth_date" :alamat="$row->address"
                                                :collapseUmur="false" />
                                        </div>

                                        {{-- Penanda hasil skrining awal — hanya jika eskalasi (Rujuk IGD / Disegerakan) --}}
                                        @if (in_array($row->screening_keputusan ?? null, ['IGD', 'Disegerakan'], true))
                                            <div>
                                                <x-badge :variant="$row->screening_keputusan === 'IGD' ? 'danger' : 'warning'" class="gap-1"
                                                    title="Hasil skrining awal rawat jalan">
                                                    <svg class="w-3.5 h-3.5 shrink-0" fill="currentColor"
                                                        viewBox="0 0 20 20">
                                                        <path fill-rule="evenodd"
                                                            d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z"
                                                            clip-rule="evenodd" />
                                                    </svg>
                                                    Skrining: {{ $row->screening_keputusan === 'IGD' ? 'Rujuk IGD' : 'Disegerakan' }}
                                                </x-badge>
                                            </div>
                                        @endif

                                        {{-- Penanda risiko bunuh diri (C-SSRS) — tampil utk kategori Rendah/Sedang/Tinggi --}}
                                        @if (!empty($row->resiko_bunuh_diri))
                                            <div>
                                                <x-badge :variant="$row->resiko_bunuh_diri['kategori'] === 'Tinggi' ? 'danger' : 'warning'" class="gap-1"
                                                    title="Skrining C-SSRS terakhir{{ $row->resiko_bunuh_diri['tgl'] ? ' ' . $row->resiko_bunuh_diri['tgl'] : '' }}{{ $row->resiko_bunuh_diri['skor'] !== '' ? ' (skor keparahan ' . $row->resiko_bunuh_diri['skor'] . ')' : '' }}">
                                                    <svg class="w-3.5 h-3.5 shrink-0" fill="currentColor"
                                                        viewBox="0 0 20 20">
                                                        <path fill-rule="evenodd"
                                                            d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z"
                                                            clip-rule="evenodd" />
                                                    </svg>
                                                    Risiko Bunuh Diri {{ $row->resiko_bunuh_diri['kategori'] }}
                                                </x-badge>
                                            </div>
                                        @endif

                                        {{-- Penanda PRMRJ — pasien sudah punya Profil Ringkas Medis RJ.
                                             Sengaja DI LUAR blok expanded: gunanya justru supaya terbaca
                                             sekilas tanpa membuka detail baris. Hitungannya per pasien,
                                             bukan per kunjungan — lihat komentar subquery-nya. --}}
                                        @if ($row->prmrj_status)
                                            <div>
                                                <x-badge variant="purple" class="gap-1"
                                                    title="Pasien sudah punya Profil Ringkas Medis Rawat Jalan{{ $row->prmrj_status > 1 ? ' — ' . $row->prmrj_status . ' lembar' : '' }}">
                                                    <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor"
                                                        viewBox="0 0 24 24" stroke-width="2">
                                                        <path stroke-linecap="round" stroke-linejoin="round"
                                                            d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                                    </svg>
                                                    PRMRJ{{ $row->prmrj_status > 1 ? ' (' . $row->prmrj_status . ')' : '' }}
                                                </x-badge>
                                            </div>
                                        @endif
                                    </td>

                                    {{-- POLI --}}
                                    <td class="px-6 py-6 space-y-0.5 align-middle">
                                        <div class="font-semibold text-brand dark:text-emerald-400 leading-tight">
                                            {{ $row->poli_desc ?? '-' }}
                                        </div>
                                        <div class="text-sm text-muted dark:text-gray-400 leading-tight">
                                            {{ $row->dr_name ?? '-' }}
                                        </div>
                                        <div class="mt-0.5">
                                            <x-list.klaim-badge :status="$row->klaim_status" :desc="$row->klaim_desc" :id="$row->klaim_id" />
                                        </div>
                                        {{-- Laborat/Radiologi selalu tampil, tidak menunggu expand --}}
                                        @if ($row->lab_status || $row->rad_status)
                                            <div class="flex flex-wrap gap-2">
                                                @if ($row->lab_status)
                                                    <x-badge variant="info">Laborat</x-badge>
                                                @endif
                                                @if ($row->rad_status)
                                                    <x-badge variant="purple">Radiologi</x-badge>
                                                @endif
                                            </div>
                                        @endif
                                        <div class="text-xs text-body dark:text-gray-300 leading-tight">
                                            {{ $row->rj_date_display ?? '-' }} | Shift : {{ $row->shift ?? '-' }}
                                        </div>
                                        @if (filled($row->no_booking) && $row->no_booking !== '-')
                                            <div class="text-xs text-body dark:text-gray-300 leading-tight">
                                                Kode Booking: <span class="font-mono font-medium">{{ $row->no_booking }}</span>
                                            </div>
                                        @endif
                                        {{-- Jenis masuk — hanya untuk pasien BPJS (klaim_status=BPJS atau klaim_id=JM/JKN Mobile) --}}
                                        @if (($row->klaim_status === 'BPJS' || $row->klaim_id === 'JM') && $row->kunjungan_bpjs)
                                            <div class="text-xs text-body dark:text-gray-300 leading-tight">
                                                Masuk: <span class="font-medium">{{ $row->kunjungan_bpjs }}</span>
                                            </div>
                                        @endif
                                        {{-- Data kunjungan lengkap (booking, referensi, SEP, kontrol) di modal ⚡info-kunjungan-rj
                                             supaya grid tidak penuh. --}}
                                        {{-- Detail Kunjungan: manager ke atas saja (Gate rj.detailKunjungan / AksiRole::RJ_DETAIL_KUNJUNGAN). --}}
                                        @if (!$row->is_booking_pending && $canDetailKunjungan)
                                            <button type="button"
                                                x-on:click.stop="$dispatch('open-info-kunjungan-rj', { rjNo: {{ $row->rj_no }} })"
                                                class="inline-flex items-center gap-1 text-xs font-medium text-brand-green hover:underline dark:text-brand-lime"
                                                title="Lihat detail kunjungan lengkap">
                                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                </svg>
                                                Detail Kunjungan
                                            </button>
                                        @endif
                                    </td>

                                    {{-- STATUS LAYANAN --}}
                                    <td class="px-6 py-6 space-y-2 align-middle">
                                        <x-badge :variant="$row->status_variant">
                                            {{ $row->status_text }}
                                        </x-badge>

                                        @if (!$row->is_booking_pending)
                                            {{-- EMR progress + EMR/E-Resep % — tampil di collapsed (dokter/perawat butuh at-a-glance) --}}
                                            <div class="w-full h-1.5 bg-surface-strong rounded-full dark:bg-gray-700">
                                                <div class="h-1.5 rounded-full transition-all duration-500
                                                    {{ $row->emr_percent >= 80
                                                        ? 'bg-success dark:bg-success'
                                                        : ($row->emr_percent >= 50
                                                            ? 'bg-warning dark:bg-warning'
                                                            : 'bg-error dark:bg-error') }}"
                                                    style="width: {{ $row->emr_percent ?? 0 }}%">
                                                </div>
                                            </div>

                                            <div class="grid grid-cols-2 gap-2">
                                                <div
                                                    class="flex items-center gap-1 text-xs text-body dark:text-gray-400">
                                                    <span>EMR : {{ $row->emr_percent ?? 0 }}%</span>
                                                    <button type="button"
                                                        x-on:click.stop="$dispatch('open-info-kelengkapan-emr-rj', { rjNo: {{ $row->rj_no }} })"
                                                        class="inline-flex items-center justify-center w-4 h-4 text-muted-soft transition rounded-full hover:text-brand-green hover:bg-brand-green/10 dark:hover:bg-brand-lime/15 dark:hover:text-brand-lime"
                                                        title="Lihat status & kriteria kelengkapan EMR">
                                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor"
                                                            viewBox="0 0 24 24" stroke-width="2">
                                                            <path stroke-linecap="round" stroke-linejoin="round"
                                                                d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                        </svg>
                                                    </button>
                                                </div>
                                                <div class="text-xs text-body dark:text-gray-400">
                                                    E-Resep : {{ $row->eresep_percent ?? 0 }}%
                                                </div>
                                            </div>

                                            @if ($row->status_resep)
                                                <x-badge :variant="$row->status_resep_color">
                                                    Status Resep: {{ $row->status_resep_label }}
                                                </x-badge>
                                            @endif

                                            {{-- <div class="text-xs text-muted dark:text-gray-400">
                                                <span class="font-semibold">Diagnosa:</span><br>
                                                {{ $row->diagnosis }} / {{ $row->diagnosis_free_text }}
                                            </div> --}}

                                            {{-- @if ($row->procedure !== '-' || $row->procedure_free_text !== '-')
                                                <div class="text-xs text-muted dark:text-gray-400">
                                                    <span class="font-semibold">Procedure:</span><br>
                                                    {{ $row->procedure }} / {{ $row->procedure_free_text }}
                                                </div>
                                            @endif --}}

                                            <x-list.sep-spri :sep="$row->vno_sep" />

                                            @if (!empty($row->masa_rujukan))
                                                <div class="px-2 py-1 text-xs text-warning rounded-lg bg-warning/10 dark:bg-warning/20">
                                                    {!! $row->masa_rujukan !!}
                                                </div>
                                            @endif
                                            {{-- <div
                                                class="text-xs p-1 rounded {{ $row->bg_check_json }} dark:bg-opacity-20">
                                                <span class="font-semibold">Validasi Data:</span><br>
                                                RJ No: {{ $row->rj_no }} / {{ $row->rj_no_json }}
                                                @if (!$row->is_json_valid)
                                                    <span class="text-red-600 dark:text-red-400">(Tidak Sinkron)</span>
                                                @endif
                                            </div> --}}
                                        @else
                                            {{-- Pending booking — hanya info no booking --}}
                                            <div class="text-xs text-warning font-mono mt-1">
                                                No Booking: {{ $row->rj_no }}
                                            </div>
                                        @endif
                                    </td>

                                    {{-- TINDAK LANJUT --}}
                                    <td class="px-6 py-6 space-y-2 align-middle">
                                        <div class="text-xs space-y-1">
                                            <div class="flex items-center gap-1.5">
                                                <span
                                                    class="w-2 h-2 rounded-full {{ $row->task_id4 ? 'bg-amber-500' : 'bg-gray-300' }}"></span>
                                                <span class="text-muted dark:text-gray-400">
                                                    Masuk Poli:
                                                    <span class="font-medium">{{ $row->task_id4 ?: '—' }}</span>
                                                </span>
                                            </div>
                                            <div class="flex items-center gap-1.5">
                                                <span
                                                    class="w-2 h-2 rounded-full {{ $row->task_id5 ? 'bg-blue-500' : 'bg-gray-300' }}"></span>
                                                <span class="text-muted dark:text-gray-400">
                                                    Keluar Poli:
                                                    <span class="font-medium">{{ $row->task_id5 ?: '—' }}</span>
                                                </span>
                                            </div>
                                            <div class="flex items-center gap-1.5">
                                                <span
                                                    class="w-2 h-2 rounded-full {{ $row->task_id6 ? 'bg-emerald-500' : 'bg-gray-300' }}"></span>
                                                <span class="text-muted dark:text-gray-400">
                                                    Masuk Apotek:
                                                    <span class="font-medium">{{ $row->task_id6 ?: '—' }}</span>
                                                </span>
                                            </div>
                                            <div class="flex items-center gap-1.5">
                                                <span
                                                    class="w-2 h-2 rounded-full {{ $row->task_id7 ? 'bg-violet-500' : 'bg-gray-300' }}"></span>
                                                <span class="text-muted dark:text-gray-400">
                                                    Keluar Apotek:
                                                    <span class="font-medium">{{ $row->task_id7 ?: '—' }}</span>
                                                </span>
                                            </div>
                                        </div>

                                        <div class="text-xs text-muted dark:text-gray-500">
                                            Administrasi:
                                            <span
                                                class="font-medium {{ $row->admin_user !== '—' ? 'text-success dark:text-success' : 'text-muted-soft' }}">
                                                {{ $row->admin_user }}
                                            </span>
                                        </div>
                                        @php
                                            $rjLabel = match ($row->rj_status) {
                                                'A' => 'Menunggu Pembayaran',
                                                'L' => 'Selesai Pembayaran',
                                                'I' => 'Transfer UGD',
                                                'F' => 'Batal',
                                                default => null,
                                            };
                                            $rjTextColor = match ($row->rj_status) {
                                                'A' => 'text-slate-500 dark:text-slate-400',
                                                'L' => 'text-success dark:text-success',
                                                'I' => 'text-blue-600 dark:text-blue-400',
                                                'F' => 'text-red-600 dark:text-red-400',
                                                default => 'text-muted-soft',
                                            };
                                        @endphp
                                        @if ($rjLabel)
                                            <div class="text-xs text-muted dark:text-gray-500">
                                                Kasir:
                                                <span
                                                    class="font-medium {{ $rjTextColor }}">{{ $rjLabel }}</span>
                                            </div>
                                        @endif

                                        {{-- Tindak lanjut (keterangan keluar) & No SKDP sengaja DI LUAR blok expanded:
                                             petugas perlu langsung melihatnya tanpa membuka detail. --}}
                                        @if ($row->tindak_lanjut && $row->tindak_lanjut !== '-')
                                            <div class="text-xs text-body dark:text-gray-300 leading-tight">
                                                Tindak Lanjut: <span class="font-medium">{{ $row->tindak_lanjut }}</span>
                                                @if (filled($row->tindak_lanjut_detail['keteranganTindakLanjut'] ?? null))
                                                    — {{ $row->tindak_lanjut_detail['keteranganTindakLanjut'] }}
                                                @endif
                                            </div>
                                        @endif

                                        @if ($row->no_skdp_bpjs && $row->no_skdp_bpjs != '-')
                                            <div class="text-xs text-body dark:text-gray-300 leading-tight">
                                                No SKDP BPJS: <span class="font-medium">{{ $row->no_skdp_bpjs }}</span>
                                            </div>
                                        @endif

                                        <div x-show="expanded" x-collapse class="space-y-0.5">

                                            @if (($row->tindak_lanjut_detail['tindakLanjut'] ?? null) === 'Kontrol')
                                                @if (!empty($row->tgl_kontrol) && $row->tgl_kontrol !== '-')
                                                    <div
                                                        class="text-xs text-body dark:text-gray-300 leading-tight">
                                                        Tanggal Kontrol : {{ $row->tgl_kontrol }}
                                                    </div>
                                                @endif

                                                @if ($row->kontrol_detail)
                                                    <div
                                                        class="text-xs text-body dark:text-gray-400 leading-tight">
                                                        Poli Kontrol:
                                                        {{ $row->kontrol_detail['poliKontrolDesc'] ?? ($row->kontrol_detail['poliKontrol'] ?? '-') }}<br>
                                                        Dokter Kontrol:
                                                        {{ $row->kontrol_detail['drKontrolDesc'] ?? ($row->kontrol_detail['drKontrol'] ?? '-') }}
                                                    </div>
                                                @endif
                                            @endif
                                        </div>
                                    </td>

                                    {{-- ACTION --}}
                                    <td class="px-6 py-6 align-middle">
                                        @if ($row->is_booking_pending)
                                            {{-- Pending: hanya info, belum bisa diakses --}}
                                            <div class="flex flex-col items-center gap-2 text-center">
                                                <div class="text-amber-500 dark:text-amber-400">
                                                    <svg class="w-8 h-8 mx-auto" fill="none" stroke="currentColor"
                                                        viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round"
                                                            stroke-width="1.5"
                                                            d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                    </svg>
                                                </div>
                                                <span class="text-xs text-amber-600 dark:text-amber-400 font-medium">
                                                    Belum Checkin
                                                </span>
                                                <span x-show="expanded" x-collapse class="text-xs text-muted-soft">
                                                    Aksi tersedia<br>setelah checkin
                                                </span>
                                            </div>
                                        @elseif ($row->status_text === 'Batal')
                                            {{-- Batal: actions tidak diakses, konfirmasi ke Pendaftaran --}}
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
                                                    Pasien Batal
                                                </span>
                                                <span class="text-xs text-muted dark:text-gray-400">
                                                    Konfirmasi ke<br>Pendaftaran
                                                </span>
                                            </div>
                                        @else
                                            <div class="flex items-center gap-4">

                                                {{-- Cetak Etiket (download PDF) --}}
                                                <x-cetak-button wire:click="cetakEtiket('{{ $row->reg_no }}')" label="Etiket" />

                                                {{-- Auto-Print Etiket via sirus-print-agent (silent, ke printer "etiket") --}}
                                                {{-- <x-primary-button wire:click="autoPrintEtiket('{{ $row->reg_no }}')"
                                                    wire:loading.attr="disabled" wire:target="autoPrintEtiket"
                                                    title="Auto-print silent via local print agent ke printer 'etiket'">
                                                    <span wire:loading.remove wire:target="autoPrintEtiket"
                                                        class="flex items-center gap-1">
                                                        <svg class="w-4 h-4" fill="none" stroke="currentColor"
                                                            viewBox="0 0 24 24" stroke-width="2">
                                                            <path stroke-linecap="round" stroke-linejoin="round"
                                                                d="M13 10V3L4 14h7v7l9-11h-7z" />
                                                        </svg>
                                                        Auto-Print
                                                    </span>
                                                    <span wire:loading wire:target="autoPrintEtiket"
                                                        class="flex items-center gap-1">
                                                        <x-loading />
                                                        Mencetak...
                                                    </span>
                                                </x-primary-button> --}}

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
                                                                jalur="Rawat Jalan" />

                                                            {{-- Task ID 4/5 + Get — Perawat saja (Admin otomatis via super-user).
                                                                 Tombol di sini; logika di komponen host task-id-poli-actions (mount 1×).
                                                                 wire:click="$dispatch(...)" = aksi Livewire (BUKAN Alpine) → host tangkap
                                                                 via #[On]. Nol komponen Livewire per baris. Redup dari $row->task_id4/5. --}}
                                                            @can('rj.pelayanan.taskIdPoli')
                                                                <div class="flex space-x-1">
                                                                    <x-info-button type="button"
                                                                        wire:click="$dispatch('task-id-poli-proses', { rjNo: {{ $row->rj_no }}, aksi: '4' })"
                                                                        class="!px-4 !py-2 text-sm {{ $row->task_id4 ? '!opacity-60' : '' }}"
                                                                        title="{{ $row->task_id4 ? 'Sudah dijalankan, klik untuk update' : 'Klik untuk mencatat TaskId4 (Masuk Poli)' }}">
                                                                        <x-ikon nama="kirim" />
                                                                        TaskId4
                                                                    </x-info-button>

                                                                    <x-warning-button type="button"
                                                                        wire:click="$dispatch('task-id-poli-proses', { rjNo: {{ $row->rj_no }}, aksi: '5' })"
                                                                        class="!px-4 !py-2 text-sm {{ $row->task_id5 ? '!opacity-60' : '' }}"
                                                                        title="{{ $row->task_id5 ? 'Sudah dijalankan, klik untuk update' : 'Klik untuk mencatat TaskId5 (Keluar Poli)' }}">
                                                                        <x-ikon nama="kirim" />
                                                                        TaskId5
                                                                    </x-warning-button>

                                                                    <x-primary-button type="button"
                                                                        wire:click="$dispatch('task-id-poli-proses', { rjNo: {{ $row->rj_no }}, aksi: 'antrean' })"
                                                                        class="!px-4 !py-2 text-sm"
                                                                        title="Banding waktu task SIRUS dengan yang tercatat di Antrean BPJS">
                                                                        <x-ikon nama="kirim" />
                                                                        TaskId Antrean
                                                                    </x-primary-button>
                                                                </div>
                                                            @endcan

                                                            {{-- GRID 2 KOLOM --}}
                                                            <div class="grid grid-cols-2 gap-1 items-stretch">
                                                                @can('rj.pelayanan.bukaRekamMedis')
                                                                    <x-dropdown-link href="#"
                                                                        wire:click.prevent="openRekamMedis('{{ $row->rj_no }}')"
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

                                                                @can('rj.pelayanan.bukaPengkajianMedis')
                                                                    <x-dropdown-link href="#"
                                                                        x-on:click.prevent="$dispatch('pelayanan-rj.pengkajian-medis.open', { rjNo: {{ $row->rj_no }} })"
                                                                        class="px-3 py-2 text-sm rounded-lg h-full bg-emerald-50 hover:bg-emerald-100 dark:bg-emerald-900/30 dark:hover:bg-emerald-900/40">
                                                                        <div class="flex items-start gap-2">
                                                                            <svg class="w-5 h-5 mt-0.5 shrink-0 text-emerald-700" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                                            </svg>
                                                                            <span class="min-w-0">
                                                                                <span class="block font-semibold">Pengkajian Medis</span>
                                                                                <span class="block text-xs font-normal text-muted dark:text-gray-400">Review &amp; Pakai Ulang</span>
                                                                            </span>
                                                                        </div>
                                                                    </x-dropdown-link>
                                                                @endcan

                                                                @can('rj.pelayanan.bukaPrmrj')
                                                                    <x-dropdown-link href="#"
                                                                        x-on:click.prevent="$dispatch('pelayanan-rj.prmrj.open', { rjNo: {{ $row->rj_no }} })"
                                                                        class="px-3 py-2 text-sm rounded-lg h-full bg-sky-50 hover:bg-sky-100 dark:bg-sky-900/30 dark:hover:bg-sky-900/40">
                                                                        <div class="flex items-start gap-2">
                                                                            <svg class="w-5 h-5 mt-0.5 shrink-0 text-sky-700" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                                                            </svg>
                                                                            <span class="min-w-0">
                                                                                <span class="block font-semibold">Profil Ringkas Medis</span>
                                                                                <span class="block text-xs font-normal text-muted dark:text-gray-400">PRMRJ</span>
                                                                            </span>
                                                                        </div>
                                                                    </x-dropdown-link>
                                                                @endcan

                                                                @can('rj.pelayanan.bukaModulDokumen')
                                                                    <x-dropdown-link href="#"
                                                                        wire:click.prevent="openModulDokumen('{{ $row->rj_no }}')"
                                                                        class="px-3 py-2 text-sm rounded-lg h-full bg-yellow-50 hover:bg-yellow-100 dark:bg-yellow-900/20 dark:hover:bg-yellow-900/40">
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

                                                                @can('rj.pelayanan.bukaAdministrasi')
                                                                    <x-dropdown-link href="#"
                                                                        wire:click.prevent="openAdministrasiPasien('{{ $row->rj_no }}')"
                                                                        class="px-3 py-2 text-sm rounded-lg h-full bg-purple-50 hover:bg-purple-100 dark:bg-purple-900/20 dark:hover:bg-purple-900/40">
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

                                                                @can('rj.pelayanan.bukaTransferUgd')
                                                                    @php
                                                                        $canTransferUgd = $row->rj_status === 'A';
                                                                        $trfUgdClass = $canTransferUgd
                                                                            ? 'bg-teal-50 hover:bg-teal-100 dark:bg-teal-900/20 dark:hover:bg-teal-900/40'
                                                                            : 'opacity-50 cursor-not-allowed pointer-events-none bg-surface-soft dark:bg-gray-800 text-muted-soft';
                                                                    @endphp
                                                                    <x-dropdown-link href="#"
                                                                        wire:click.prevent="$dispatch('open-transfer-rj-ke-ugd', { rjNo: {{ $row->rj_no }} })"
                                                                        title="{{ $canTransferUgd ? 'Transfer pasien ke UGD' : 'Hanya bisa saat status Antrian' }}"
                                                                        class="px-3 py-2 text-sm rounded-lg h-full {{ $trfUgdClass }}">
                                                                        <div class="flex items-start gap-2">
                                                                            <svg class="w-5 h-5 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                                <path stroke-linecap="round" stroke-linejoin="round" d="M13 7l5 5m0 0l-5 5m5-5H6" />
                                                                            </svg>
                                                                            <span class="min-w-0">
                                                                                <span class="block font-semibold">Transfer ke UGD</span>
                                                                                <span class="block text-xs font-normal text-muted dark:text-gray-400">Unit Gawat Darurat</span>
                                                                            </span>
                                                                        </div>
                                                                    </x-dropdown-link>
                                                                @endcan

                                                                @can('rj.emr.codingFhir')
                                                                    <x-dropdown-link href="#"
                                                                        wire:click.prevent="openCodingFhir('{{ $row->rj_no }}')"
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
                                                            </div>

                                                        </div>
                                                    </x-slot>
                                                </x-dropdown>

                                            </div>
                                        @endif
                                    </td>

                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="px-6 py-16">
                                        <div class="flex flex-col items-center justify-center gap-3">
                                            <svg class="w-12 h-12 text-muted-soft" fill="none" stroke="currentColor"
                                                viewBox="0 0 24 24" stroke-width="1.5">
                                                <path stroke-linecap="round" stroke-linejoin="round"
                                                    d="M20 13V6a2 2 0 00-2-2H6a2 2 0 00-2 2v7m16 0v5a2 2 0 01-2 2H6a2 2 0 01-2-2v-5m16 0h-2.586a1 1 0 00-.707.293l-2.414 2.414a1 1 0 01-.707.293h-3.172a1 1 0 01-.707-.293l-2.414-2.414A1 1 0 006.586 13H4" />
                                            </svg>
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

            {{-- Sibling components — pelayanan-only: EMR + Modul Dokumen + Administrasi + Cetak Etiket --}}
            {{-- EMR RJ + Coding SATUSEHAT RJ: satu modal bertab (mendengar 'emr-rj.rekam-medis.open' & 'coding-fhir-rj.open') --}}
            <livewire:pages::transaksi.rj.emr-coding-rj.emr-coding-rj wire:key="emr-coding-rj" />
            <livewire:pages::transaksi.rj.emr-rj.modul-dokumen.modul-dokumen-rj wire:key="modul-dokumen-rj" />
            <livewire:pages::transaksi.rj.emr-rj.log-aktivitas.log-aktivitas-rj wire:key="log-aktivitas-rj" />
            <livewire:pages::transaksi.rj.administrasi-rj.administrasi-rj wire:key="administrasi-rj-actions" />
            <livewire:pages::transaksi.rj.administrasi-rj.transfer-rj-ke-ugd-actions wire:key="transfer-rj-ke-ugd-actions" />
            <livewire:pages::components.rekam-medis.etiket.cetak-etiket wire:key="cetak-etiket-pasien" />
            <livewire:pages::components.rekam-medis.etiket.cetak-etiket-auto wire:key="cetak-etiket-auto-pasien" />
            <livewire:pages::transaksi.rj.daftar-rj.info-kelengkapan-emr wire:key="info-kelengkapan-emr-rj" />
            @can('rj.detailKunjungan')
                <livewire:pages::transaksi.rj.pelayanan-rj.info-kunjungan-rj wire:key="info-kunjungan-rj" />
            @endcan
            <livewire:pages::transaksi.rj.pelayanan-rj.pengkajian-medis-rj-actions wire:key="pengkajian-medis-rj-actions" />
            <livewire:pages::transaksi.rj.pelayanan-rj.prmrj-rj-actions wire:key="prmrj-rj-actions" />

            {{-- Viewer rekam medis — dipasang SEKALI di halaman ini untuk semua pemanggil:
                 tabel review & panel rekam-medis-display di modal Pengkajian Medis
                 (dipasang dengan :pasangViewer="false", jadi tak memasang viewer sendiri)
                 serta PRMRJ. Jangan pasang lagi di komponen anak — dua pendengar untuk
                 event yang sama = modal ganda. Ditaruh sesudah komponen di atas: modalnya
                 ber-z-50, yang lebih belakang di DOM tampil di depan. --}}
            <livewire:pages::components.rekam-medis.rj.cetak-rekam-medis.cetak-rekam-medis-open
                wire:key="pengkajian-medis-rj-lihat-rekam-medis" />
            <livewire:pages::components.rekam-medis.rj.cetak-rekam-medis.cetak-rekam-medis-rj-v1
                wire:key="pelayanan-rj.rekam-medis.cetak-rekam-medis-rj-v1" />
            <livewire:pages::components.rekam-medis.rj.cetak-rekam-medis.cetak-rekam-medis-rj-fisio
                wire:key="pelayanan-rj.rekam-medis.cetak-rekam-medis-rj-fisio" />
            <livewire:pages::components.rekam-medis.ugd.cetak-rekam-medis.cetak-rekam-medis-open
                wire:key="pelayanan-rj.rekam-medis.cetak-rekam-medis-ugd-open" />
            <livewire:pages::components.rekam-medis.ugd.cetak-rekam-medis.cetak-rekam-medis-ugd-v1
                wire:key="pelayanan-rj.rekam-medis.cetak-rekam-medis-ugd-v1" />
            <livewire:pages::components.rekam-medis.ri.cetak-rekam-medis.cetak-rekam-medis-open
                wire:key="pelayanan-rj.rekam-medis.cetak-rekam-medis-ri-open" />
            <livewire:pages::components.rekam-medis.ugd.dokumen-view.surat-kematian-riwayat-ugd
                wire:key="pelayanan-rj.rekam-medis.surat-kematian-riwayat-ugd" />
            <livewire:pages::components.rekam-medis.ri.dokumen-view.surat-kematian-riwayat-ri
                wire:key="pelayanan-rj.rekam-medis.surat-kematian-riwayat-ri" />

            {{-- Host aksi Task ID poli (berisi fungsi) — mount 1×. Tombol tiap baris
                 dispatch 'task-id-poli-proses' ke sini via wire:click. --}}
            @can('rj.pelayanan.taskIdPoli')
                <livewire:pages::transaksi.rj.task-id-pelayanan.task-id-poli-actions wire:key="task-id-poli-actions-host" />
            @endcan

        </div>
    </div>
</div>
