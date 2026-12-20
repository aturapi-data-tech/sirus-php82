<?php

use Livewire\Component;
use Livewire\WithPagination;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Carbon\Carbon;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Txn\Rj\EmrCompletenessRJTrait;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Http\Traits\Txn\Rj\JsonKunjunganRJTrait;

new class extends Component {
    use WithPagination, WithRenderVersioningTrait, EmrCompletenessRJTrait, EmrRJTrait, MasterPasienTrait, JsonKunjunganRJTrait;

    public array $renderVersions = [];
    protected array $renderAreas = ['daftar-rj-toolbar'];

    /* -------------------------
     | Filter & Pagination state
     * ------------------------- */
    // Daftar RJ = view PENDAFTARAN (Mr/Admin/Sup Tu). Filter Status pakai rj_status.
    // Pelayanan EMR (Dokter/Perawat) dipisah ke /rawat-jalan/pelayanan.
    public string $searchKeyword = '';
    public string $filterTanggal = '';
    public string $filterStatus = 'A'; // rj_status: A=Antrian, L=Selesai, F=Batal, I=Transfer UGD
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
        $this->incrementVersion('daftar-rj-toolbar');
    }

    public function updatedFilterKlaim(): void
    {
        $this->resetPage();
        $this->incrementVersion('daftar-rj-toolbar');
    }

    public function updatedFilterPoli(): void
    {
        $this->resetPage();
        $this->incrementVersion('daftar-rj-toolbar');
    }

    public function updatedFilterDokter(): void
    {
        $this->resetPage();
        $this->incrementVersion('daftar-rj-toolbar');
    }

    public function updatedItemsPerPage(): void
    {
        $this->resetPage();
        $this->incrementVersion('daftar-rj-toolbar');
    }

    /* -------------------------
     | Reset filters
     * ------------------------- */
    public function resetFilters(): void
    {
        $this->reset(['searchKeyword', 'filterStatus', 'filterKlaim', 'filterPoli', 'filterDokter']);
        $this->filterStatus = 'A';
        $this->filterTanggal = Carbon::now()->format('d/m/Y');
        $this->incrementVersion('daftar-rj-toolbar');
        $this->resetPage();
    }

    /* -------------------------
     | Child modal triggers
     * ------------------------- */
    #[Authorize('rj.daftar.tambah')]
    public function openCreate(): void
    {
        $this->dispatch('daftar-rj.create.open');
    }

    #[Authorize('rj.daftar.ubah')]
    public function openEdit(string $rjNo): void
    {
        $this->dispatch('daftar-rj.edit.open', rjNo: $rjNo);
    }

    public function openSatuSehat(string $rjNo): void
    {
        $this->dispatch('daftar-rj.satu-sehat.open', rjNo: $rjNo);
    }

    /** Coding SATUSEHAT (EMR RJ FHIR) — kode SNOMED diisi sesudah pelayanan. */
    public function openCodingFhir(string $rjNo): void
    {
        $this->dispatch('coding-fhir-rj.open', rjNo: $rjNo);
    }

    /** Modul Dokumen dari daftar pendaftaran — admisi langsung ke tab General Consent. */
    #[Authorize('rj.daftar.bukaModulDokumen')]
    public function openModulDokumen(int $rjNo): void
    {
        $this->dispatch('emr-rj.modul-dokumen.open', rjNo: $rjNo, tab: 'general-consent');
    }


    /* -------------------------
     | Generate berkas BPJS inline (langsung dari list, tanpa modal)
     | Hanya 3 dokumen auto-generate: SEP (slot 1), Rekam Medis (slot 3), SKDP (slot 4).
     | Pola sama dengan komponen berkas-bpjs-rj-actions, di-parameter per rj_no.
     | Slot lain (GROUPING/LAIN-LAIN/Lab/Radiologi) tetap lewat modal Berkas BPJS.
     * ------------------------- */
    #[Authorize('rj.daftar.bukaBerkasBpjs')]
    public function generateSep(int $rjNo): void
    {
        try {
            $dataRJ = $this->findDataRJ($rjNo);
            if (empty($dataRJ) || empty($dataRJ['sep']['noSep'])) {
                $this->dispatch('toast', type: 'error', message: 'Data SEP tidak ditemukan untuk RJ ini.');
                return;
            }

            $sep = $dataRJ['sep'];
            $reqSep = $sep['reqSep']['request']['t_sep'] ?? [];
            $resSep = $sep['resSep'] ?? [];

            $regNo = $dataRJ['regNo'] ?? '';
            $pasienData = !empty($regNo) ? $this->findDataMasterPasien($regNo) : [];
            $pasien = $pasienData['pasien'] ?? [];

            $identitasRs = DB::table('rsmst_identitases')->select('int_name', 'int_phone1', 'int_address', 'int_city')->first();

            $dokterDpjp = $resSep['dpjp']['nmDPJP'] ?? null;
            $kodeDpjpReq = $reqSep['dpjpLayan'] ?? $reqSep['skdp']['kodeDPJP'] ?? '';
            if (empty($dokterDpjp) && !empty($kodeDpjpReq)) {
                $dokterDpjp = DB::table('rsmst_doctors')->where('kd_dr_bpjs', $kodeDpjpReq)->value('dr_name');
            }
            if (empty($dokterDpjp)) {
                $dokterDpjp = $dataRJ['drDesc'] ?? '-';
            }

            $data = [
                'sep' => $sep,
                'reqSep' => $reqSep,
                'resSep' => $resSep,
                'dataTxn' => $dataRJ,
                'pasien' => $pasien,
                'jenis' => 'rj',
                'identitasRs' => $identitasRs,
                'namaRs' => $identitasRs->int_name ?? 'RSI MADINAH',
                'tglCetak' => Carbon::now(config('app.timezone'))->translatedFormat('d-m-Y H:i:s'),
                'dokterDpjp' => $dokterDpjp,
            ];

            set_time_limit(300);
            $pdf = Pdf::loadView('pages.components.modul-dokumen.bpjs.cetak-sep.cetak-sep-print', ['data' => $data])
                ->setPaper('A5', 'landscape');

            $this->saveBerkasBpjs($rjNo, 1, $pdf->output());
            $this->dispatch('toast', type: 'success', message: 'PDF SEP berhasil di-generate & tersimpan.');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal generate SEP: ' . $e->getMessage());
        }
    }

    #[Authorize('rj.daftar.bukaBerkasBpjs')]

    public function generateRm(int $rjNo): void
    {
        try {
            $dataRJ = $this->findDataRJ($rjNo);
            if (empty($dataRJ)) {
                $this->dispatch('toast', type: 'error', message: 'Data Rawat Jalan tidak ditemukan.');
                return;
            }

            $pasienData = $this->findDataMasterPasien($dataRJ['regNo'] ?? '');
            if (empty($pasienData)) {
                $this->dispatch('toast', type: 'error', message: 'Data pasien tidak ditemukan.');
                return;
            }

            $pasien = $pasienData['pasien'];
            if (!empty($pasien['tglLahir'])) {
                $pasien['thn'] = Carbon::createFromFormat('d/m/Y', $pasien['tglLahir'])
                    ->diff(Carbon::now(config('app.timezone')))
                    ->format('%y Thn, %m Bln %d Hr');
            }

            $dokter = DB::table('rsmst_doctors')->where('dr_id', $dataRJ['drId'] ?? '')->select('dr_name')->first();

            $data = array_merge($pasien, [
                'dataDaftarTxn' => $dataRJ,
                'namaDokter' => $dokter->dr_name ?? null,
                'tglCetak' => $dataRJ['rjDate'] ?? Carbon::now()->format('d/m/Y'),
            ]);

            set_time_limit(300);
            $pdf = Pdf::loadView('pages.components.rekam-medis.rj.cetak-rekam-medis.cetak-rekam-medis-print', ['data' => $data])
                ->setPaper('A4');

            $this->saveBerkasBpjs($rjNo, 3, $pdf->output());
            $this->dispatch('toast', type: 'success', message: 'PDF Rekam Medis berhasil di-generate & tersimpan.');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal generate RM: ' . $e->getMessage());
        }
    }

    #[Authorize('rj.daftar.bukaBerkasBpjs')]

    public function generateSkdp(int $rjNo): void
    {
        try {
            $dataRJ = $this->findDataRJ($rjNo);
            if (empty($dataRJ) || empty($dataRJ['kontrol']['tglKontrol'])) {
                $this->dispatch('toast', type: 'error', message: 'Data surat kontrol (SKDP) belum tersedia.');
                return;
            }

            $kontrol = $dataRJ['kontrol'];
            $sep = $dataRJ['sep'] ?? [];

            $regNo = $dataRJ['regNo'] ?? '';
            $pasienData = !empty($regNo) ? $this->findDataMasterPasien($regNo) : [];
            $pasien = $pasienData['pasien'] ?? [];

            if (!empty($pasien['tglLahir'])) {
                try {
                    $pasien['tglLahirFormatted'] = Carbon::createFromFormat('d/m/Y', $pasien['tglLahir'])->translatedFormat('j F Y');
                } catch (\Throwable) {
                    $pasien['tglLahirFormatted'] = $pasien['tglLahir'];
                }
            }
            if (!empty($kontrol['tglKontrol'])) {
                try {
                    $kontrol['tglKontrolFormatted'] = Carbon::createFromFormat('d/m/Y', $kontrol['tglKontrol'])->translatedFormat('j F Y');
                } catch (\Throwable) {
                    $kontrol['tglKontrolFormatted'] = $kontrol['tglKontrol'];
                }
            }

            $resSep = $sep['resSep'] ?? [];
            $reqSep = $sep['reqSep']['request']['t_sep'] ?? [];
            $diagnosa = $resSep['diagnosa'] ?? ($reqSep['diagAwal'] ?? '-');

            $identitasRs = DB::table('rsmst_identitases')->select('int_name')->first();

            $data = [
                'kontrol' => $kontrol,
                'pasien' => $pasien,
                'dataTxn' => $dataRJ,
                'diagnosa' => $diagnosa,
                'jenis' => 'rj',
                'namaRs' => $identitasRs->int_name ?? 'RSI MADINAH',
                'tglCetak' => Carbon::now(config('app.timezone'))->translatedFormat('d-m-Y H:i:s'),
            ];

            set_time_limit(300);
            $pdf = Pdf::loadView('pages.components.modul-dokumen.bpjs.cetak-skdp.cetak-skdp-print', ['data' => $data])
                ->setPaper('A5', 'landscape');

            $this->saveBerkasBpjs($rjNo, 4, $pdf->output());
            $this->dispatch('toast', type: 'success', message: 'PDF SKDP berhasil di-generate & tersimpan.');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal generate SKDP: ' . $e->getMessage());
        }
    }

    /**
     * Simpan PDF content ke disk('local') folder upload/bpjs/ dan
     * insert/update record rstxn_rjuploadbpjses. Mirror helper di
     * komponen berkas-bpjs-rj-actions.
     */
    private function saveBerkasBpjs(int $rjNo, int $seqFile, string $pdfContent): void
    {
        $namespace = 'upload/bpjs';
        Storage::disk('local')->makeDirectory($namespace);
        $filename = Carbon::now(config('app.timezone'))->format('dmYHis') . '.pdf';
        $filePath = $namespace . '/' . $filename;

        $cekFile = DB::table('rstxn_rjuploadbpjses')
            ->where('rj_no', $rjNo)
            ->where('seq_file', $seqFile)
            ->first();

        Storage::disk('local')->put($filePath, $pdfContent);

        if (!Storage::disk('local')->exists($filePath)) {
            throw new \RuntimeException('Gagal menyimpan PDF ke storage.');
        }

        DB::transaction(function () use ($cekFile, $rjNo, $seqFile, $filename, $namespace) {
            if ($cekFile) {
                if (!empty($cekFile->uploadbpjs)) {
                    // Backward-compat: legacy file di bpjs/, baru di upload/bpjs/. Coba hapus dari kedua.
                    if (Storage::disk('local')->exists('bpjs/' . $cekFile->uploadbpjs)) {
                        Storage::disk('local')->delete('bpjs/' . $cekFile->uploadbpjs);
                    }
                    if (Storage::disk('local')->exists($namespace . '/' . $cekFile->uploadbpjs)) {
                        Storage::disk('local')->delete($namespace . '/' . $cekFile->uploadbpjs);
                    }
                }
                DB::table('rstxn_rjuploadbpjses')
                    ->where('rj_no', $rjNo)
                    ->where('seq_file', $seqFile)
                    ->update(['uploadbpjs' => $filename, 'jenis_file' => 'pdf']);
            } else {
                DB::table('rstxn_rjuploadbpjses')->insert([
                    'rj_no' => $rjNo,
                    'seq_file' => $seqFile,
                    'uploadbpjs' => $filename,
                    'jenis_file' => 'pdf',
                ]);
            }
        });
    }

    public function requestDelete(string $rjNo): void
    {
        $this->dispatch('toast', type: 'warning', message: 'Modul Rawat Jalan - Dalam Pengembangan');
    }

    /* -------------------------
     | Refresh after child save
     * ------------------------- */
    #[On('refresh-after-rj.saved')]
    public function refreshAfterSaved(): void
    {
        $this->incrementVersion('daftar-rj-toolbar');
        $this->resetPage();
    }

    /* -------------------------
     | Computed queries — Daftar RJ (Pendaftaran): status pakai rj_status
     * ------------------------- */
    #[Computed]
    public function baseQuery()
    {
        [$start, $end] = $this->dateRange();

        $statusColumn = DB::raw("NVL(h.rj_status, 'A')");

        // Kolom di sini = yang DITAMPILKAN daftar + yang dipakai filter/urut, tidak lebih.
        // Paginate tetap menyortir seluruh pasien di tanggal itu, jadi yang mahal (CLOB
        // JSON, hitungan lab/rad) TIDAK di sini — dihitung di rows() hanya untuk baris
        // halaman aktif. CLOB di query ini dulu memicu ORA-01555 saat kunjungan lain
        // sedang disimpan (kasus Pelayanan RJ 2026-10-26).
        $query = DB::table('rstxn_rjhdrs as h')
            ->join('rsmst_pasiens as p', 'p.reg_no', '=', 'h.reg_no')
            ->leftJoin('rsmst_polis as po', 'po.poli_id', '=', 'h.poli_id')
            ->leftJoin('rsmst_doctors as d', 'd.dr_id', '=', 'h.dr_id')
            ->leftJoin('rsmst_klaimtypes as k', 'k.klaim_id', '=', 'h.klaim_id')
            ->select(['h.rj_no', 'h.nobooking', DB::raw("to_char(h.rj_date,'dd/mm/yyyy hh24:mi:ss') as rj_date_display"), 'h.reg_no', 'p.reg_name', 'p.sex', 'p.address', DB::raw("to_char(p.birth_date,'dd/mm/yyyy') as birth_date"), 'h.no_antrian', 'po.poli_desc', 'd.dr_name', 'h.klaim_id', 'h.shift', 'h.rj_status', 'h.vno_sep', 'k.klaim_desc', 'k.klaim_status'])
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

    /* -------------------------
     | Query pending bookings (terpisah, tidak UNION)
     * ------------------------- */
    private function queryPendingBookings(string $search): \Illuminate\Support\Collection
    {
        if (!in_array($this->filterStatus, ['A', ''])) {
            return collect();
        }

        // Guard filterTanggal kosong/format invalid — fallback ke hari ini
        try {
            $tanggalPeriksa = Carbon::createFromFormat('d/m/Y', trim($this->filterTanggal))->format('Y-m-d');
        } catch (\Exception $e) {
            $tanggalPeriksa = now()->format('Y-m-d');
        }

        $query = DB::table('referensi_mobilejkn_bpjs as b')
            ->leftJoin('rsmst_pasiens as p', DB::raw('UPPER(p.reg_no)'), '=', DB::raw('UPPER(b.norm)'))
            ->leftJoin('rsmst_polis as pol', 'pol.kd_poli_bpjs', '=', 'b.kodepoli')
            ->leftJoin('rsmst_doctors as d', 'd.kd_dr_bpjs', '=', 'b.kodedokter')
            ->select(['b.nobooking as rj_no', DB::raw("TO_CHAR(TO_DATE(b.tanggalperiksa,'yyyy-mm-dd'),'dd/mm/yyyy') || ' ' || SUBSTR(b.jampraktek,1,5) || ':00' as rj_date_display"), DB::raw('UPPER(b.norm) as reg_no'), 'p.reg_name', 'p.sex', 'p.address', DB::raw("TO_CHAR(p.birth_date,'dd/mm/yyyy') AS birth_date"), 'b.angkaantrean as no_antrian', 'b.nomorantrean', 'pol.poli_desc', 'd.dr_name'])
            ->where('b.tanggalperiksa', $tanggalPeriksa)
            ->where('b.status', 'Belum');

        if ($this->filterDokter !== '') {
            $kdDrBpjs = DB::table('rsmst_doctors')->where('dr_id', $this->filterDokter)->value('kd_dr_bpjs');
            $kdDrBpjs ? $query->where('b.kodedokter', $kdDrBpjs) : $query->whereRaw('1=0');
        }
        if ($this->filterPoli !== '') {
            $kdPoliBpjs = DB::table('rsmst_polis')->where('poli_id', $this->filterPoli)->value('kd_poli_bpjs');
            $kdPoliBpjs ? $query->where('b.kodepoli', $kdPoliBpjs) : $query->whereRaw('1=0');
        }
        if ($search !== '' && mb_strlen($search) >= 2) {
            $keyword = mb_strtoupper($search);
            $query->where(function ($subQuery) use ($keyword) {
                $subQuery->where(DB::raw('UPPER(b.nobooking)'), 'like', "%{$keyword}%")
                    ->orWhere(DB::raw('UPPER(b.norm)'), 'like', "%{$keyword}%")
                    ->orWhere(DB::raw('UPPER(p.reg_name)'), 'like', "%{$keyword}%")
                    ->orWhere('b.nik', 'like', "%{$keyword}%")
                    ->orWhere('b.nomorkartu', 'like', "%{$keyword}%");
            });
        }

        return $query->orderBy(DB::raw('TO_NUMBER(b.angkaantrean)'), 'asc')->get();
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
        // DB-level paginate baseQuery — transform hanya page aktif (~10 row), bukan ratusan.
        // Pola sama dgn daftar-rj-bulanan/rows(). Pending booking (MJKN) di-append
        // hanya di page 1 supaya tidak mengganggu page count.
        $paginator = $this->baseQuery()->paginate($this->itemsPerPage);

        $rjNoHalaman = $paginator->getCollection()->pluck('rj_no')->all();

        // CLOB JSON dibaca terpisah, hanya untuk baris halaman ini. Gagal sekaligus →
        // transformRjRow mengambil ulang per baris; satu baris gagal tak menjatuhkan daftar.
        $jsonPerRjNo = $this->bacaJsonKunjunganRJ($rjNoHalaman);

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

        $rjRows = $paginator->getCollection()->map(function ($row) use ($jsonPerRjNo, $labPerRjNo, $radPerRjNo) {
            $row->lab_status = (int) ($labPerRjNo[$row->rj_no] ?? 0);
            $row->rad_status = (int) ($radPerRjNo[$row->rj_no] ?? 0);

            return $this->transformRjRow($row, $jsonPerRjNo);
        });

        // ── FITUR "Menunggu Checkin" (pending booking MJKN) DINONAKTIFKAN SEMENTARA ──
        // Jangan dihapus — method queryPendingBookings()/transformPendingRow() tetap ada.
        // Aktifkan lagi dengan meng-uncomment blok di bawah.
        /*
        if ($paginator->currentPage() === 1) {
            $pendingRows = $this->queryPendingBookings(trim($this->searchKeyword))->map(fn($row) => $this->transformPendingRow($row));

            // Sort merge: dr_name DESC → no_antrian ASC (sama dgn behavior lama)
            $rjRows = $rjRows
                ->merge($pendingRows)
                ->sort(function ($a, $b) {
                    $drCmp = strcmp($b->dr_name ?? '', $a->dr_name ?? '');
                    if ($drCmp !== 0) {
                        return $drCmp;
                    }
                    return (int) ($a->no_antrian ?? 0) - (int) ($b->no_antrian ?? 0);
                })
                ->values();
        }
        */

        // Status berkas BPJS (semua slot) untuk badge di list.
        $rjNos = $rjRows->pluck('rj_no')->filter()->values()->all();
        if (!empty($rjNos)) {
            $berkas = DB::table('rstxn_rjuploadbpjses')
                ->select('rj_no', 'seq_file')
                ->whereIn('rj_no', $rjNos)
                ->whereNotNull('uploadbpjs')
                ->get()
                ->groupBy('rj_no');

            $rjRows->each(function ($row) use ($berkas) {
                $row->berkas_uploaded = collect($berkas[$row->rj_no] ?? [])->pluck('seq_file')->map(fn($seqFile) => (int) $seqFile)->all();
            });
        }

        $paginator->setCollection($rjRows);
        return $paginator;
    }

    private function transformRjRow($row, array $jsonPerRjNo)
    {
        $row->is_booking_pending = false;
        $row->berkas_uploaded = []; // seq_file berkas BPJS yang sudah di-upload

        // Locator basi (ORA-01555/ORA-22924) → helper mengambil ulang per baris.
        $jsonRaw = $jsonPerRjNo[$row->rj_no] ?? '';
        $json = json_decode($jsonRaw ?: '{}', true) ?? [];

        // EMR completeness — weighted S15/O20/A25/P30/N10 (kode SNOMED keluhan utama ikut S; kode alergi terpisah). Logic ada di EmrCompletenessRJTrait.
        $pct = $this->calculateEmrPercentRJ($json);
        $row->emr_percent = $pct['emr'];
        $row->eresep_percent = isset($json['eresep']) || isset($json['eresepRacikan']) ? 100 : 0;
        $row->task_id3 = $json['taskIdPelayanan']['taskId3'] ?? null;
        $row->task_id4 = $json['taskIdPelayanan']['taskId4'] ?? null;
        $row->task_id5 = $json['taskIdPelayanan']['taskId5'] ?? null;
        $row->task_id99 = $json['taskIdPelayanan']['taskId99'] ?? null;

        // Keputusan skrining awal RJ — hanya tampilkan jika perlu eskalasi (IGD / Disegerakan).
        $row->screening_keputusan = $json['screening']['keputusan'] ?? null;

        if (isset($json['sep']['reqSep']['request']['t_sep']['rujukan']['tglRujukan'])) {
            $tglRujukan = Carbon::parse($json['sep']['reqSep']['request']['t_sep']['rujukan']['tglRujukan']);
            $batas = $tglRujukan->copy()->addMonths(3);
            $sisaHari = (int) now()->diffInDays($batas, false);
            $row->masa_rujukan = 'Masa berlaku Rujukan <br>' . $tglRujukan->format('d/m/Y') . ' s/d ' . $batas->format('d/m/Y') . '<br>Sisa : ' . $sisaHari . ' hari';
        } else {
            $row->masa_rujukan = null;
        }

        $row->admin_user = isset($json['AdministrasiRj']) ? $json['AdministrasiRj']['userLog'] ?? '✔' : '-';
        $row->tindak_lanjut = $json['perencanaan']['tindakLanjut']['tindakLanjut'] ?? '-';
        $row->tindak_lanjut_detail = $json['perencanaan']['tindakLanjut'] ?? null;
        $row->tgl_kontrol = $json['kontrol']['tglKontrol'] ?? '-';
        $row->no_skdp_bpjs = $json['kontrol']['noSKDPBPJS'] ?? '-';
        $row->kontrol_detail = $json['kontrol'] ?? null;

        // SATUSEHAT — status kirim PER-RESOURCE (blok json 'satusehat').
        // Tiap resource punya penanda tersendiri; nilai bisa scalar (encounterId,
        // allergyId, ...) atau array (conditionIds, observationIds, ...).
        $ss = $json['satusehat'] ?? [];
        $ssFilled = fn($v) => is_array($v) ? count($v) > 0 : !empty($v);
        $row->satusehat_items = [
            ['label' => 'Encounter',           'full' => 'Encounter (kunjungan)',            'sent' => $ssFilled($ss['encounterId'] ?? null)],
            ['label' => 'Condition',           'full' => 'Condition (diagnosa ICD-10)',      'sent' => $ssFilled($ss['conditionIds'] ?? null)],
            ['label' => 'Observation',         'full' => 'Observation (vital/lab)',          'sent' => $ssFilled($ss['observationIds'] ?? null)],
            ['label' => 'Procedure',           'full' => 'Procedure (tindakan ICD-9)',       'sent' => $ssFilled($ss['procedureIds'] ?? null)],
            ['label' => 'Medication Request',  'full' => 'Medication Request (resep)',       'sent' => $ssFilled($ss['medicationRequestIds'] ?? null)],
            ['label' => 'Chief Complaint',     'full' => 'Chief Complaint (keluhan utama)',  'sent' => $ssFilled($ss['chiefComplaintId'] ?? null)],
            ['label' => 'Allergy Intolerance', 'full' => 'Allergy Intolerance',             'sent' => $ssFilled($ss['allergyId'] ?? null) || $ssFilled($ss['allergyIds'] ?? null)],
            ['label' => 'Medication Dispense', 'full' => 'Medication Dispense (obat pulang)', 'sent' => $ssFilled($ss['medicationDispenseIds'] ?? null)],
            ['label' => 'Penunjang Lab',       'full' => 'Penunjang Lab',                    'sent' => $ssFilled($ss['labServiceRequestIds'] ?? null) || $ssFilled($ss['labDiagnosticReportIds'] ?? null)],
            ['label' => 'Penunjang Radiologi', 'full' => 'Penunjang Radiologi',             'sent' => $ssFilled($ss['radServiceRequestIds'] ?? null) || $ssFilled($ss['radDiagnosticReportIds'] ?? null)],
            ['label' => 'Clinical Impression', 'full' => 'Clinical Impression',             'sent' => $ssFilled($ss['clinicalImpressionId'] ?? null)],
        ];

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

        // Status berdasarkan urutan Task ID (3=Pendaftaran, 4=Masuk Poli, 5=Keluar Poli, 6=Menunggu Resep, 7=Terima Resep)
        // BATAL HANYA DARI rj_status='F' (batalKunjungan di kasir-rj). taskId99 SENGAJA tidak
        // ikut dinilai: itu laporan batal ke antrean BPJS dan tidak menyentuh status transaksi.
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
    }

    private function transformPendingRow($row)
    {
        $row->is_booking_pending = true;
        $row->no_antrian = (int) $row->no_antrian;
        $row->emr_percent = 0;
        $row->eresep_percent = 0;
        $row->task_id3 = null;
        $row->task_id4 = null;
        $row->task_id5 = null;
        $row->task_id99 = null;
        $row->masa_rujukan = null;
        $row->admin_user = '-';
        $row->tindak_lanjut = '-';
        $row->tindak_lanjut_detail = null;
        $row->tgl_kontrol = '-';
        $row->no_skdp_bpjs = '-';
        $row->kontrol_detail = null;
        $row->diagnosis = '-';
        $row->diagnosis_free_text = '-';
        $row->procedure = '-';
        $row->procedure_free_text = '-';
        $row->status_resep = null;
        $row->status_resep_label = '-';
        $row->status_resep_color = 'gray';
        $row->no_booking = $row->rj_no;
        $row->rj_no_json = '-';
        $row->is_json_valid = true;
        $row->bg_check_json = '';
        $row->status_text = 'Menunggu Checkin';
        $row->status_variant = 'warning';
        $row->klaim_id = 'JM';
        $row->klaim_desc = 'JKN Mobile';
        $row->klaim_status = 'BPJS';
        $row->vno_sep = '-';
        $row->rj_status = 'PENDING';
        $row->lab_status = 0;
        $row->rad_status = 0;
        $row->shift = '-';
        $row->rj_date_display = $row->rj_date_display ?? '-';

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
        // NOTE: dokterList HANYA depend pada range tanggal — "semua dokter yang
        // praktek di periode tersebut". Filter lain (status, klaim, searchKeyword)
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
            ->whereBetween('rstxn_rjhdrs.rj_date', [$start, $end])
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

    /* Auto-print via local print agent (sirus-print-agent.exe) di PC user.
       Trigger sibling component <cetak-etiket-auto> yang generate PDF →
       encode base64 → JS fetch ke http://localhost:9999 → silent print
       ke printer "etiket". */
    public function autoPrintEtiket(string $regNo): void
    {
        $this->dispatch('cetak-etiket-auto.print', regNo: $regNo);
    }

    // cetakEtiket() & scanWajahFrista() dipindah ke ⚡daftar-rj-actions.blade.php
    // (footer modal, di sebelah tombol Master Pasien). Sibling component
    // <cetak-etiket> & <scan-wajah-frista> tetap di-embed di page ini & menerima
    // event global yang di-dispatch dari komponen actions.
};
?>

{{-- ✅ wire:key di level paling atas — seluruh halaman re-render saat filter berubah --}}
{{-- Child components aman karena punya static wire:key masing-masing              --}}
<div>
    <x-page-title
        title="Daftar Rawat Jalan"
        subtitle="Kelola pendaftaran pasien rawat jalan" />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-0 pb-6">

            {{-- TOOLBAR --}}
            <div
                class="sticky z-30 px-4 py-3 bg-surface-soft border-b border-hairline top-20 dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-end gap-3" wire:key="{{ $this->renderKey('daftar-rj-toolbar', []) }}">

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

                    {{-- FILTER STATUS — rj_status (pendaftaran) --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Status" />
                        <x-select-input wire:model.live="filterStatus" class="w-full mt-1 sm:w-36">
                            <option value="">Semua</option>
                            <option value="A">Antrian</option>
                            <option value="L">Selesai</option>
                            <option value="F">Batal</option>
                            <option value="I">Transfer UGD</option>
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
                        <x-select-input wire:model.live="filterDokter" class="w-full mt-1 sm:w-48">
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

                        {{-- Pendaftaran Rawat Jalan — Mr, Admin, Supervisor Tu --}}
                        @can('rj.daftar.tambah')
                            <x-primary-button type="button" wire:click="openCreate" class="whitespace-nowrap">
                                <x-ikon nama="tambah" ukuran="w-5 h-5" class="mr-1" />
                                Pendaftaran Rawat Jalan
                            </x-primary-button>
                        @endcan
                    </div>

                </div>
            </div>

            {{-- TABLE WRAPPER --}}
            <div
                class="mt-4 flex flex-col flex-1 min-h-0 bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900">

                <div
                    class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                    <table class="w-full min-w-[1200px] break-words -mt-2 text-sm border-separate border-spacing-y-2 table-fixed">

                        <thead class="sticky top-0 z-10">
                            <tr
                                class="text-xs font-semibold tracking-wide text-left text-muted uppercase dark:text-gray-300">
                                <th class="px-6 py-3 w-[24%] bg-surface-card dark:bg-gray-800">Pasien</th>
                                <th class="px-6 py-3 w-[20%] bg-surface-card dark:bg-gray-800">Poli</th>
                                <th class="px-6 py-3 w-[16%] bg-surface-card dark:bg-gray-800">Status Layanan</th>
                                <th class="px-6 py-3 w-[18%] bg-surface-card dark:bg-gray-800">Tindak Lanjut</th>
                                <th class="px-6 py-3 w-[22%] text-center bg-surface-card dark:bg-gray-800">Action</th>
                            </tr>
                        </thead>

                        <tbody>
                            @forelse($this->rows as $row)
                                <tr wire:key="rj-row-{{ $row->rj_no }}" x-data="{ expanded: false }" style="position: relative;"
                                    class="transition rounded-2xl shadow-sm ring-1 ring-hairline dark:ring-gray-700
                                    {{-- Status warna token standar: booking=warning · batal=error · ada SEP=success · default=canvas --}}
                                    {{ $row->is_booking_pending
                                        ? 'bg-canvas dark:bg-gray-900 hover:shadow-md hover:bg-warning/10 dark:hover:bg-amber-900/10 border-l-4 border-warning'
                                        : ($row->status_text === 'Batal'
                                            ? 'bg-error/5 dark:bg-red-900/10 hover:shadow-md hover:bg-error/10 dark:hover:bg-red-900/20 border-l-4 border-error'
                                            : (!empty($row->vno_sep) && $row->vno_sep !== '-'
                                                ? 'bg-success/10 dark:bg-gray-800 hover:shadow-lg hover:bg-success/20 dark:hover:bg-gray-700'
                                                : 'bg-canvas dark:bg-gray-900 hover:shadow-lg hover:bg-surface-soft dark:hover:bg-gray-800')) }}">

                                    {{-- PASIEN --}}
                                    <td class="px-2 pt-2 pb-7 space-y-2 align-middle">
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
                                    </td>

                                    {{-- POLI --}}
                                    <td class="px-2 pt-2 pb-7 space-y-0.5 align-middle">
                                        <div class="font-semibold text-brand dark:text-emerald-400 leading-tight">
                                            {{ $row->poli_desc ?? '-' }}
                                        </div>
                                        <div class="text-sm text-muted dark:text-gray-400 leading-tight">
                                            {{ $row->dr_name ?? '-' }}
                                        </div>
                                        <div class="leading-tight">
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
                                        <div x-show="expanded" x-collapse class="space-y-0.5">
                                            <div class="text-xs text-muted dark:text-gray-500 leading-tight">
                                                {{ $row->rj_date_display ?? '-' }} | Shift : {{ $row->shift ?? '-' }}
                                            </div>
                                            @if ($row->klaim_status === 'BPJS' || $row->klaim_id === 'JM')
                                                <div class="text-xs text-body dark:text-gray-400 leading-tight">
                                                    No Booking: {{ $row->no_booking ?? '-' }}
                                                </div>
                                            @endif
                                        </div>
                                    </td>

                                    {{-- STATUS LAYANAN --}}
                                    <td class="px-2 pt-2 pb-7 space-y-2 align-middle">
                                        <x-badge :variant="$row->status_variant">
                                            {{ $row->status_text }}
                                        </x-badge>

                                        @if (!$row->is_booking_pending)
                                            {{-- EMR progress + EMR/E-Resep % — selalu tampil supaya MR bisa cek kelengkapan tanpa expand --}}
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

                                            <div x-show="expanded" x-collapse class="space-y-2">
                                                @if ($row->status_resep)
                                                    <x-badge :variant="$row->status_resep_color">
                                                        Status Resep: {{ $row->status_resep_label }}
                                                    </x-badge>
                                                @endif
                                            </div>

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
                                                <div x-show="expanded" x-collapse
                                                    class="px-2 py-1 text-xs text-warning rounded-lg bg-warning/10 dark:bg-warning/20">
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
                                    <td class="px-2 pt-2 pb-7 space-y-0.5 align-middle">
                                        @if ($row->admin_user && $row->admin_user !== '-')
                                            <div class="text-xs text-muted dark:text-gray-400 leading-tight">
                                                Administrasi :
                                                <span class="font-semibold text-ink dark:text-gray-200">
                                                    {{ $row->admin_user }}
                                                </span>
                                            </div>
                                        @endif

                                        {{-- Berkas BPJS — HANYA pasien BPJS (klaim_status BPJS / klaim_id JM).
                                             Generate inline per jenis (SEP / RM / SKDP) tanpa modal.
                                             Belum upload = tampil PRIMARY (isi hijau, eye-catching) biar menonjol;
                                             sudah upload = SECONDARY (muted/outline, klik = generate ulang).
                                             Slot lain (GROUPING/LAIN-LAIN/Lab/Radiologi) tetap lewat modul Casemix. --}}
                                        @php
                                            // Berkas BPJS berlaku utk klaim BPJS & KRONIS (program rujuk balik BPJS, punya SEP)
                                            // serta JKN Mobile (klaim_id JM). KRONIS klaim_status-nya 'KRONIS', bukan 'BPJS'.
                                            $isBpjs = in_array($row->klaim_status ?? null, ['BPJS', 'KRONIS'], true) || ($row->klaim_id ?? null) === 'JM';
                                            $berkasTerupload = $row->berkas_uploaded ?? [];
                                        @endphp
                                        @if ($isBpjs)
                                            @can('rj.daftar.bukaBerkasBpjs')
                                                @php
                                                    $berkasInline = [
                                                        1 => ['label' => 'SEP', 'method' => 'generateSep'],
                                                        3 => ['label' => 'REKAM MEDIS', 'method' => 'generateRm'],
                                                        4 => ['label' => 'SKDP', 'method' => 'generateSkdp'],
                                                    ];
                                                @endphp
                                                <div class="flex flex-wrap items-center gap-1 mt-1">
                                                    @foreach ($berkasInline as $seqFile => $cfg)
                                                        @php
                                                            $sudahUpload = in_array($seqFile, $berkasTerupload, true);
                                                            $callBerkas = $cfg['method'] . '(' . $row->rj_no . ')';
                                                        @endphp
                                                        <button type="button" wire:click="{{ $callBerkas }}"
                                                            wire:loading.attr="disabled" wire:target="{{ $callBerkas }}"
                                                            title="{{ $sudahUpload ? $cfg['label'] . ' sudah di-upload — klik untuk generate ulang' : 'Belum di-upload — klik untuk generate & upload ' . $cfg['label'] }}"
                                                            class="inline-flex items-center gap-1 px-2 py-0.5 rounded-lg border text-[10px] font-semibold transition disabled:opacity-50 {{ $sudahUpload ? 'bg-surface-elevated text-body border-hairline hover:bg-surface-soft hover:text-ink dark:bg-surface-dark-elevated dark:text-gray-200 dark:border-gray-700 dark:hover:bg-gray-700' : 'bg-brand-green text-white border-brand-green hover:bg-brand-green/90 dark:bg-brand-lime dark:text-gray-900 dark:border-brand-lime dark:hover:bg-brand-lime/90' }}">
                                                            <span wire:loading.remove wire:target="{{ $callBerkas }}" class="contents">
                                                                @if ($sudahUpload)
                                                                    {{-- check — sudah ter-upload --}}
                                                                    <svg class="w-2.5 h-2.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>
                                                                @else
                                                                    {{-- upload (arrow-up-tray, Flowbite) — belum di-upload, klik untuk generate & upload --}}
                                                                    <svg class="w-2.5 h-2.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M7.5 7.5 12 3m0 0 4.5 4.5M12 3v13.5" /></svg>
                                                                @endif
                                                            </span>
                                                            <svg wire:loading wire:target="{{ $callBerkas }}" class="w-2.5 h-2.5 shrink-0 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" /><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" /></svg>
                                                            {{ $cfg['label'] }}
                                                        </button>
                                                    @endforeach
                                                </div>
                                            @else
                                                @php
                                                    $berkasLabels = [1 => 'SEP', 2 => 'GROUPING', 3 => 'REKAM MEDIS', 4 => 'SKDP', 5 => 'LAIN-LAIN'];
                                                @endphp
                                                @if (!empty($berkasTerupload))
                                                    <div class="flex flex-wrap items-center gap-1 mt-1" title="Berkas BPJS sudah di-upload">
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
                                            @endcan
                                        @endif

                                        <div x-show="expanded" x-collapse class="space-y-0.5">
                                            <div class="flex flex-wrap gap-1 py-0.5">
                                                @if ($row->task_id3)
                                                    <x-badge variant="success">T3 {{ $row->task_id3 }}</x-badge>
                                                @endif
                                                @if ($row->task_id4)
                                                    <x-badge variant="brand">T4 {{ $row->task_id4 }}</x-badge>
                                                @endif
                                                @if ($row->task_id5)
                                                    <x-badge variant="warning">T5 {{ $row->task_id5 }}</x-badge>
                                                @endif
                                            </div>

                                            @if ($row->tindak_lanjut && $row->tindak_lanjut !== '-')
                                                <div class="text-xs text-body dark:text-gray-400 leading-tight">
                                                    Tindak Lanjut : {{ $row->tindak_lanjut }}
                                                </div>
                                            @endif

                                            @if (($row->tindak_lanjut_detail['tindakLanjut'] ?? null) === 'Kontrol')
                                                @if (!empty($row->tgl_kontrol) && $row->tgl_kontrol !== '-')
                                                    <div
                                                        class="text-xs text-body dark:text-gray-300 leading-tight">
                                                        Tanggal Kontrol : {{ $row->tgl_kontrol }}
                                                    </div>
                                                @endif

                                                @if ($row->no_skdp_bpjs && $row->no_skdp_bpjs != '-')
                                                    <div
                                                        class="text-xs text-muted dark:text-gray-400 leading-tight">
                                                        No SKDP BPJS: {{ $row->no_skdp_bpjs }}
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
                                    <td class="px-2 pt-2 pb-7 align-middle">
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
                                        @else
                                            <div class="flex flex-col items-start gap-2">

                                                {{-- Baris atas: kebab (titik-3) di kiri, chip Satu Sehat mengisi sisa ke kanan --}}
                                                <div class="flex items-start gap-2 w-full">

                                                {{-- Etiket & Scan Wajah dipindah ke footer modal Daftar RJ
                                                     (⚡daftar-rj-actions.blade.php), di sebelah tombol Master Pasien. --}}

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

                                                {{-- Dropdown Aksi (titik-tiga) --}}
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

                                                            {{-- GRID 2 KOLOM --}}
                                                            <div class="grid grid-cols-2 gap-1 items-stretch">
                                                                @can('rj.daftar.ubah')
                                                                    <x-dropdown-link href="#"
                                                                        wire:click.prevent="openEdit('{{ $row->rj_no }}')"
                                                                        class="px-3 py-2 text-sm rounded-lg h-full bg-blue-50 hover:bg-blue-100 dark:bg-blue-900/20 dark:hover:bg-blue-900/40">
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

                                                                {{-- Modul Dokumen — admisi (Mr/Tu) mengisi General Consent saat pendaftaran; buka langsung ke tab itu --}}
                                                                @can('rj.daftar.bukaModulDokumen')
                                                                    <x-dropdown-link href="#"
                                                                        wire:click.prevent="openModulDokumen({{ $row->rj_no }})"
                                                                        class="px-3 py-2 text-sm rounded-lg h-full bg-yellow-50 hover:bg-yellow-100 dark:bg-yellow-900/20 dark:hover:bg-yellow-900/40">
                                                                        <div class="flex items-start gap-2">
                                                                            <svg class="w-5 h-5 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                                                            </svg>
                                                                            <span class="min-w-0">
                                                                                <span class="block font-semibold">Modul Dokumen</span>
                                                                                <span class="block text-xs font-normal text-muted dark:text-gray-400">General Consent &amp; formulir RJ</span>
                                                                            </span>
                                                                        </div>
                                                                    </x-dropdown-link>
                                                                @endcan

                                                                @can('rj.daftar.bukaDiagnosa')
                                                                    <x-dropdown-link href="#"
                                                                        x-on:click.prevent="$dispatch('daftar-rj.diagnosa.open', { rjNo: {{ $row->rj_no }} })"
                                                                        class="px-3 py-2 text-sm rounded-lg h-full bg-indigo-50 hover:bg-indigo-100 dark:bg-indigo-900/30 dark:hover:bg-indigo-900/40">
                                                                        <div class="flex items-start gap-2">
                                                                            <svg class="w-5 h-5 mt-0.5 shrink-0 text-indigo-700" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                                                            </svg>
                                                                            <span class="min-w-0">
                                                                                <span class="block font-semibold">Diagnosa</span>
                                                                                <span class="block text-xs font-normal text-muted dark:text-gray-400">ICD-10 (EMR khusus diagnosa)</span>
                                                                            </span>
                                                                        </div>
                                                                    </x-dropdown-link>
                                                                @endcan

                                                                @can('rj.daftar.bukaRiwayatKontrol')
                                                                    <x-dropdown-link href="#"
                                                                        x-on:click.prevent="$dispatch('riwayat-kontrol.open', { regNo: '{{ $row->reg_no }}', regName: '{{ addslashes($row->reg_name) }}' })"
                                                                        class="px-3 py-2 text-sm rounded-lg h-full bg-cyan-50 hover:bg-cyan-100 dark:bg-cyan-900/30 dark:hover:bg-cyan-900/40">
                                                                        <div class="flex items-start gap-2">
                                                                            <svg class="w-5 h-5 mt-0.5 shrink-0 text-cyan-700" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                                <path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                                                            </svg>
                                                                            <span class="min-w-0">
                                                                                <span class="block font-semibold">Riwayat Kontrol</span>
                                                                                <span class="block text-xs font-normal text-muted dark:text-gray-400">Jadwal SKDP RJ/RI</span>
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

                                                                @can('rj.satusehat.kirim')
                                                                    <x-dropdown-link href="#"
                                                                        wire:click.prevent="openSatuSehat('{{ $row->rj_no }}')"
                                                                        class="px-3 py-2 text-sm rounded-lg h-full bg-teal-50 hover:bg-teal-100 dark:bg-teal-900/20 dark:hover:bg-teal-900/40">
                                                                        <div class="flex items-start gap-2">
                                                                            <svg class="w-5 h-5 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                                <path stroke-linecap="round" stroke-linejoin="round" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12" />
                                                                            </svg>
                                                                            <span class="min-w-0">
                                                                                <span class="block font-semibold">Kirim Satu Sehat</span>
                                                                                <span class="block text-xs font-normal text-muted dark:text-gray-400">FHIR — RJ (Rawat Jalan)</span>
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
                                                                    wire:click.prevent="requestDelete('{{ $row->rj_no }}')"
                                                                    class="w-full px-3 py-2 text-sm font-semibold text-red-600 rounded-lg bg-red-50 hover:bg-red-100 dark:bg-red-900/30 dark:text-red-400 dark:hover:bg-red-900/50">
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
                                                            @can('rj.daftar.batalTaskId99')
                                                            @php
                                                                $pesanKonfirmasiTask99 = $row->task_id99
                                                                ? "Task 99 untuk {$row->reg_name} sudah tercatat ({$row->task_id99}). Jalankan lagi? Pembatalan ke BPJS tidak dikirim ulang bila sudah sukses."
                                                                : "Batalkan antrean {$row->reg_name} (RJ {$row->rj_no})? Dilaporkan ke antrean BPJS dan Encounter SATUSEHAT yang sudah terkirim ikut dibatalkan — TIDAK bisa dikembalikan.";
                                                            @endphp
                                                                <div class="my-1 border-t border-hairline dark:border-gray-700"></div>
                                                                <x-dropdown-link href="#"
                                                                    x-on:click.prevent="$dispatch('task-id-batal-konfirmasi-rj', { no: {{ $row->rj_no }}, pesan: {{ \Illuminate\Support\Js::from($pesanKonfirmasiTask99) }} })"
                                                                    class="w-full px-3 py-2 text-sm rounded-lg bg-red-50 hover:bg-red-100 dark:bg-red-900/20 dark:hover:bg-red-900/30 {{ $row->task_id99 ? 'opacity-60' : '' }}">
                                                                    <div class="flex items-start gap-2 text-red-700 dark:text-red-400">
                                                                        <span class="mt-0.5 shrink-0"><x-ikon nama="batalkan" ukuran="w-5 h-5" /></span>
                                                                        <span class="min-w-0">
                                                                            <span class="block font-semibold">Batal Antrean (Task 99)</span>
                                                                            <span class="block text-xs font-normal text-muted dark:text-gray-400">Lapor BPJS + SATUSEHAT · tak bisa dikembalikan</span>
                                                                        </span>
                                                                    </div>
                                                                </x-dropdown-link>
                                                            @endcan
                                                        </div>
                                                    </x-slot>
                                                </x-dropdown>

                                                {{-- SATU SEHAT — status kirim PER-RESOURCE, di kanan tombol titik-3.
                                                     Abu-abu = belum dikirim, hijau/brand = sudah. Klik chip mana pun = buka modal Kirim Satu Sehat. --}}
                                                @can('rj.satusehat.kirim')
                                                    <div class="flex-1 min-w-0">
                                                        <x-input-label value="Satu Sehat" class="mb-1 text-[10px] uppercase tracking-wide text-muted" />
                                                    <div class="flex flex-wrap items-center gap-1">
                                                        @foreach ($row->satusehat_items as $ssItem)
                                                            <button type="button" wire:click="openSatuSehat('{{ $row->rj_no }}')"
                                                                title="{{ $ssItem['full'] }} — {{ $ssItem['sent'] ? 'sudah dikirim' : 'belum dikirim' }} (klik untuk kelola)"
                                                                class="inline-flex items-center gap-0.5 px-1.5 py-0.5 rounded border text-[9px] font-semibold leading-none transition {{ $ssItem['sent'] ? 'bg-brand-green/10 text-brand-green border-brand-green/30 dark:bg-brand-lime/15 dark:text-brand-lime dark:border-brand-lime/30' : 'bg-surface-soft text-muted-soft border-hairline hover:bg-surface-strong hover:text-body dark:bg-gray-800 dark:text-gray-500 dark:border-gray-700 dark:hover:bg-gray-700' }}">
                                                                @if ($ssItem['sent'])
                                                                    <svg class="w-2 h-2 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="4"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>
                                                                @endif
                                                                {{ $ssItem['label'] }}
                                                            </button>
                                                        @endforeach
                                                    </div>
                                                    </div>
                                                @endcan
                                                </div>{{-- /baris atas tombol aksi sejajar --}}


                                            </div>
                                        @endif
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

            {{-- Sibling components — pendaftaran: Create/Edit + Satu Sehat (Mr/Admin) + Cetak Etiket + Info Kelengkapan EMR --}}

            {{-- Host aksi Batal antrian (task-id-99) — mount 1×. Tombol Batal tiap baris
                 dispatch 'task-id-batal-proses-rj' ke sini via wire:click. --}}
            @can('rj.daftar.batalTaskId99')
                <livewire:pages::transaksi.rj.task-id-pelayanan.task-id-99
                    wire:key="task-id-99-rj-host" />
            @endcan

            <livewire:pages::transaksi.rj.daftar-rj.daftar-rj-actions wire:key="daftar-rj-actions" />
            <livewire:pages::transaksi.rj.daftar-rj.satu-sehat-rj-actions wire:key="satu-sehat-rj-actions" />
            @can('rj.emr.codingFhir')
                <livewire:pages::transaksi.rj.coding-fhir-rj.coding-fhir-rj wire:key="coding-fhir-rj" />
            @endcan
            <livewire:pages::components.rekam-medis.etiket.cetak-etiket wire:key="cetak-etiket-pasien" />
            <livewire:pages::components.rekam-medis.etiket.cetak-etiket-auto wire:key="cetak-etiket-auto-pasien" />
            <livewire:pages::components.rekam-medis.frista.scan-wajah-frista wire:key="scan-wajah-frista" />
            <livewire:pages::transaksi.rj.daftar-rj.info-kelengkapan-emr wire:key="info-kelengkapan-emr-rj" />
            {{-- Modal Riwayat Jadwal Kontrol per pasien (listen: riwayat-kontrol.open) --}}
            <livewire:pages::components.rekam-medis.riwayat-kontrol-pasien.riwayat-kontrol-pasien wire:key="riwayat-kontrol-pasien-rj" />

            {{-- EMR RJ khusus Diagnosa — komponen modal terpisah (listen: daftar-rj.diagnosa.open) --}}
            <livewire:pages::transaksi.rj.daftar-rj.diagnosa-rj-actions wire:key="diagnosa-rj-actions" />

            {{-- Modul Dokumen RJ (General Consent dll.) — admisi mengisi dari daftar (listen: emr-rj.modul-dokumen.open) --}}
            <livewire:pages::transaksi.rj.emr-rj.modul-dokumen.modul-dokumen-rj wire:key="modul-dokumen-rj" />

        </div>
    </div>
</div>
