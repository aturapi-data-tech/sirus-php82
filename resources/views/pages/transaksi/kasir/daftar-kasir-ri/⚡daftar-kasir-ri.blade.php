<?php

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\WithPagination;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Session;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Ri\JsonKunjunganRITrait;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Support\Kamar\PemicuSinkronKamar;

new class extends Component {
    use WithPagination, WithRenderVersioningTrait, JsonKunjunganRITrait, EmrRITrait;

    public array $renderVersions = [];
    protected array $renderAreas = ['daftar-kasir-ri-toolbar'];

    #[Session(key: 'daftar-kasir-ri-searchKeyword')]
    public string $searchKeyword = '';
    #[Session(key: 'daftar-kasir-ri-filterStatus')]
    public string $filterStatus = 'I';
    #[Session(key: 'daftar-kasir-ri-filterBangsal')]
    public string $filterBangsal = '';
    /** '' | UMUM | BPJS — rsmst_klaimtypes.klaim_status */
    #[Session(key: 'daftar-kasir-ri-filterKlaim')]
    public string $filterKlaim = '';
    #[Session(key: 'daftar-kasir-ri-itemsPerPage')]
    public int $itemsPerPage = 10;

    public function mount(): void
    {
        $this->registerAreas($this->renderAreas);
    }

    public function updatedSearchKeyword(): void
    {
        $this->resetPage();
    }
    public function updatedFilterStatus(): void
    {
        $this->resetPage();
        $this->incrementVersion('daftar-kasir-ri-toolbar');
    }
    public function updatedFilterBangsal(): void
    {
        $this->resetPage();
        $this->incrementVersion('daftar-kasir-ri-toolbar');
    }
    public function updatedFilterKlaim(): void
    {
        $this->filterKlaim = in_array($this->filterKlaim, ['UMUM', 'BPJS'], true) ? $this->filterKlaim : '';
        $this->resetPage();
        $this->incrementVersion('daftar-kasir-ri-toolbar');
    }
    public function updatedItemsPerPage(): void
    {
        $this->resetPage();
        $this->incrementVersion('daftar-kasir-ri-toolbar');
    }

    public function resetFilters(): void
    {
        $this->reset(['searchKeyword', 'filterStatus', 'filterBangsal', 'filterKlaim']);
        $this->filterStatus = 'I';
        $this->incrementVersion('daftar-kasir-ri-toolbar');
        $this->resetPage();
    }

    #[Authorize('kasir.daftar-ri.bukaAdministrasi')]
    public function openAdministrasiPasien(string $riHdrNo): void
    {
        $this->dispatch('emr-ri.administrasi.open', riHdrNo: $riHdrNo);
    }

    /* -------------------------
     | Kembalikan Batal → Dirawat (F → I)
     | Kebalikan batalInap() di kasir-ri: status F → I, kamar terakhir dibuka lagi (end_date & day
     | dikosongkan seperti batalTglPulang — batal/Proses Tgl Pulang mengisinya; day 0 = kamar transit
     | manual tetap 0), lockstatus pasien 'RI'. exit_date header tak perlu: hanya diisi saat bayar pulang. Batal inap hanya boleh tanpa transaksi & bukan hasil
     | transfer, jadi tak ada biaya yang perlu dipulihkan. Ditolak bila bed lama sudah ditempati pasien
     | lain, atau pasien sedang aktif di jalur/admisi lain.
     * ------------------------- */
    public function kembalikanKeDirawat(string $riHdrNo): void
    {
        if (!auth()->user()?->can('ri.kembalikanBatal')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berhak mengembalikan inap batal.');
            return;
        }

        try {
            $sudahTask99 = false;
            DB::transaction(function () use ($riHdrNo, &$sudahTask99) {
                $this->lockRIRow((int) $riHdrNo);

                $hdr = DB::table('rstxn_rihdrs')->select('reg_no', 'ri_status')->where('rihdr_no', $riHdrNo)->first();
                if (!$hdr) {
                    throw new \RuntimeException('Data RI tidak ditemukan.');
                }
                if ($hdr->ri_status !== 'F') {
                    throw new \RuntimeException('Inap ini tidak berstatus Batal.');
                }

                // Pasien sedang aktif di admisi RI lain / jalur lain → jangan timpa.
                $riLain = DB::table('rstxn_rihdrs')
                    ->where('reg_no', $hdr->reg_no)
                    ->where('rihdr_no', '!=', $riHdrNo)
                    ->whereRaw("NVL(ri_status,'I') = 'I'")
                    ->value('rihdr_no');
                if ($riLain) {
                    throw new \RuntimeException("Pasien sedang dirawat di admisi lain (No. RI {$riLain}).");
                }
                $lockstatus = trim((string) DB::table('rsmst_pasiens')->where('reg_no', $hdr->reg_no)->lockForUpdate()->value('lockstatus'));
                if (in_array($lockstatus, ['RJ', 'UGD'], true)) {
                    throw new \RuntimeException("Pasien sedang dalam status {$lockstatus} — selesaikan kunjungan itu dulu.");
                }

                // Kamar terakhir: bed-nya tidak boleh sedang ditempati admisi lain.
                $kamar = DB::table('rsmst_trfrooms')->where('rihdr_no', $riHdrNo)->orderByDesc('trfr_no')->first(['trfr_no', 'room_id', 'bed_no', 'day']);
                if ($kamar) {
                    // Hanya admisi yang masih Dirawat — batal lama (Forms) tak pernah menutup kamarnya.
                    $penghuni = DB::table('rsmst_trfrooms as t')
                        ->join('rstxn_rihdrs as h', 'h.rihdr_no', '=', 't.rihdr_no')
                        ->where('t.room_id', $kamar->room_id)
                        ->where('t.bed_no', $kamar->bed_no)
                        ->where('t.rihdr_no', '!=', $riHdrNo)
                        ->whereNull('t.end_date')
                        ->whereRaw("NVL(h.ri_status,'I') = 'I'")
                        ->value('t.rihdr_no');
                    if ($penghuni) {
                        throw new \RuntimeException("Bed {$kamar->room_id}/{$kamar->bed_no} sudah ditempati pasien lain (No. RI {$penghuni}). Kosongkan / pindahkan dulu.");
                    }

                    DB::table('rsmst_trfrooms')->where('trfr_no', $kamar->trfr_no)->update([
                        'end_date' => null,
                        'day' => ($kamar->day !== null && (int) $kamar->day === 0) ? 0 : null,
                    ]);
                }

                DB::table('rstxn_rihdrs')->where('rihdr_no', $riHdrNo)->update(['ri_status' => 'I']);
                DB::table('rsmst_pasiens')->where('reg_no', $hdr->reg_no)->update(['lockstatus' => 'RI']);

                // Task 99 RI (batal kunjungan SATUSEHAT) tak ikut dikembalikan — sama dengan kasir UGD.
                $sudahTask99 = !empty($this->findDataRI((int) $riHdrNo)['taskIdPelayanan']['taskId99'] ?? null);

                $this->appendAdminLogRI((int) $riHdrNo, 'Kembalikan ke Dirawat (Batal F -> Dirawat I)' . ($kamar ? ", kamar {$kamar->room_id}/{$kamar->bed_no} dibuka lagi (hari " . ($kamar->day ?? '-') . ' -> berjalan)' : '') . ($sudahTask99 ? ' - Task 99 sudah tercatat, kunjungan tetap batal di SATUSEHAT' : ''));
            });

            // Bed terisi lagi → Aplicares/SIRS lewat antrean berjeda, tanpa toast.
            PemicuSinkronKamar::jadwalkanKamarKunjungan((string) $riHdrNo);
            $this->dispatch('toast', type: 'success', message: 'Inap dikembalikan ke status Dirawat.');
            if ($sudahTask99) {
                $this->dispatch('toast', type: 'warning', message: 'Task 99 (batal kunjungan) sudah tercatat — kunjungan tetap batal di SATUSEHAT, tidak dikirim lagi.');
            }
            $this->refreshAfterSaved();
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal mengembalikan: ' . $e->getMessage());
        }
    }

    #[On('refresh-after-ri.saved')]
    public function refreshAfterSaved(): void
    {
        $this->incrementVersion('daftar-kasir-ri-toolbar');
        $this->resetPage();
    }

    #[Computed]
    public function rows()
    {
        $query = DB::table('rsview_rihdrs as rv')
            ->leftJoin('rsmst_klaimtypes as kt', 'kt.klaim_id', '=', 'rv.klaim_id')
            ->select([
                'rv.rihdr_no',
                DB::raw("to_char(rv.entry_date,'dd/mm/yyyy hh24:mi') as entry_date_display"),
                DB::raw("to_char(rv.entry_date,'yyyymmddhh24miss') as entry_date_sort"),
                DB::raw("to_char(rv.exit_date,'dd/mm/yyyy hh24:mi') as exit_date_display"),
                // Lama rawat hari kalender (bukan hitungan hari kamar di Administrasi).
                DB::raw("CASE WHEN rv.exit_date IS NOT NULL THEN TRUNC(rv.exit_date) - TRUNC(rv.entry_date) END as lama_rawat"),
                'rv.reg_no',
                'rv.reg_name',
                'rv.sex',
                'rv.address',
                DB::raw("to_char(rv.birth_date,'dd/mm/yyyy') as birth_date"),
                'rv.dr_id',
                'rv.dr_name',
                'rv.klaim_id',
                'kt.klaim_status',
                'kt.klaim_desc',
                'rv.ri_status',
                'rv.vno_sep',
                'rv.bangsal_id',
                'rv.bangsal_name',
                'rv.room_id',
                'rv.room_name',
                // CLOB datadaftarri_json TIDAK di sini (ORA-01555/ORA-22924) — dibaca terpisah
                // hanya untuk baris halaman aktif lewat bacaJsonKunjunganRI().
            ]);

        // Urutan: Pulang → tanggal pulang terbaru di atas; Dirawat / Semua → tanggal masuk terbaru.
        // NULLS LAST: Oracle menaruh NULL di depan pada DESC — tanggal kosong jangan di atas.
        if ($this->filterStatus === 'P') {
            $query->orderByRaw('rv.exit_date DESC NULLS LAST');
        }
        $query->orderByRaw('rv.entry_date DESC NULLS LAST');

        if ($this->filterStatus !== '') {
            $query->where(DB::raw("NVL(rv.ri_status,'I')"), $this->filterStatus);
        }
        if ($this->filterBangsal !== '') {
            $query->where('rv.bangsal_id', $this->filterBangsal);
        }
        if (in_array($this->filterKlaim, ['UMUM', 'BPJS'], true)) {
            $query->where('kt.klaim_status', $this->filterKlaim);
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

        $paginator = $query->paginate($this->itemsPerPage);

        $jsonPerRiHdrNo = $this->bacaJsonKunjunganRI($paginator->getCollection()->pluck('rihdr_no')->all());

        $paginator->getCollection()->transform(function ($row) use ($jsonPerRiHdrNo) {
            $jsonRaw = $jsonPerRiHdrNo[$row->rihdr_no] ?? '';
            $json = json_decode($jsonRaw ?: '{}', true) ?? [];
            $row->no_sep = $json['sep']['noSep'] ?? ($row->vno_sep ?? null);
            $row->no_spri = $json['spri']['noSPRIBPJS'] ?? null;
            $row->admin_user = isset($json['AdministrasiRI']) ? $json['AdministrasiRI']['userLog'] ?? '✔' : '-';
            $row->leveling_dokter_list = $json['pengkajianAwalPasienRawatInap']['levelingDokter'] ?? [];

            $statusMap = ['I' => 'Dirawat', 'P' => 'Pulang', 'F' => 'Batal'];
            $statusVariant = ['I' => 'brand', 'P' => 'success', 'F' => 'danger'];
            $row->status_text = $statusMap[$row->ri_status] ?? 'RI';
            $row->status_variant = $statusVariant[$row->ri_status] ?? 'gray';

            return $row;
        });

        return $paginator;
    }

    #[Computed]
    public function bangsalList()
    {
        return DB::table('rsview_rihdrs')
            ->select('bangsal_id', DB::raw('MAX(bangsal_name) as bangsal_name'))
            ->where(DB::raw("NVL(ri_status,'I')"), 'I')
            ->whereNotNull('bangsal_id')
            ->groupBy('bangsal_id')
            ->orderBy('bangsal_name')
            ->get();
    }
};
?>

<div class="bg-canvas dark:bg-gray-800">

    <x-page-title
        title="Pasien Rawat Inap — Kasir"
        subtitle="Administrasi & Pembayaran per pasien rawat inap" />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-2 pb-6">

            {{-- TOOLBAR --}}
            <div class="sticky z-30 px-4 py-3 bg-surface-soft border-b border-hairline top-20 dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-end gap-3"
                    wire:key="{{ $this->renderKey('daftar-kasir-ri-toolbar', []) }}">

                    <div class="w-full sm:flex-1">
                        <x-input-label value="Pencarian" class="sr-only" />
                        <div class="relative mt-1">
                            <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                                <svg class="w-4 h-4 text-muted" fill="none" stroke="currentColor"
                                    viewBox="0 0 24 24" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round"
                                        d="M21 21l-4.35-4.35M11 19a8 8 0 100-16 8 8 0 000 16z" />
                                </svg>
                            </div>
                            <x-text-input wire:model.live.debounce.300ms="searchKeyword" type="text"
                                placeholder="Cari No RI / No RM / Nama / NIK / No BPJS / No SEP / Dokter..." class="block w-full pl-10" />
                        </div>
                    </div>

                    <div class="w-full sm:w-auto">
                        <x-input-label value="Status" />
                        <x-select-input wire:model.live="filterStatus" class="w-full mt-1 sm:w-40">
                            <option value="">Semua</option>
                            <option value="I">Dirawat</option>
                            <option value="P">Pulang</option>
                        </x-select-input>
                    </div>

                    <div class="w-full sm:w-auto">
                        <x-input-label value="Klaim" />
                        <x-select-input wire:model.live="filterKlaim" class="w-full mt-1 sm:w-32">
                            <option value="">Semua</option>
                            <option value="UMUM">Umum</option>
                            <option value="BPJS">BPJS</option>
                        </x-select-input>
                    </div>

                    <div class="w-full sm:w-auto">
                        <x-input-label value="Bangsal" />
                        <x-select-input wire:model.live="filterBangsal" class="w-full mt-1 sm:w-56">
                            <option value="">Semua Bangsal</option>
                            @foreach ($this->bangsalList as $b)
                                <option value="{{ $b->bangsal_id }}">{{ $b->bangsal_name }}</option>
                            @endforeach
                        </x-select-input>
                    </div>

                    <div class="w-full sm:w-auto">
                        <x-input-label value="Per Hal." />
                        <x-select-input wire:model.live="itemsPerPage" class="w-full mt-1 sm:w-28">
                            <option value="10">10</option>
                            <option value="25">25</option>
                            <option value="50">50</option>
                            <option value="100">100</option>
                        </x-select-input>
                    </div>

                    {{-- AKSI — Refresh + Reset standar di kanan sendiri --}}
                    <x-toolbar-refresh-reset class="ml-auto" />
                </div>
            </div>

            {{-- TABLE --}}
            <div class="mt-4 flex flex-col flex-1 min-h-0 bg-canvas border border-hairline dark:bg-gray-900 dark:border-gray-700 rounded-2xl">
                <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                    {{-- table-fixed: lebar kolom tidak ikut isi baris, teks panjang turun ke bawah.
                         Administrasi tanpa lebar = mengambil sisa ruang. --}}
                    <table class="w-full min-w-[1200px] table-fixed break-words text-sm text-left">
                        <thead class="sticky top-0 z-10 [&_th]:bg-surface-card dark:[&_th]:bg-gray-800">
                            <tr class="text-sm font-semibold tracking-wide text-left text-muted uppercase dark:text-gray-300">
                                <th class="w-[22%] px-6 py-3">Pasien</th>
                                <th class="w-[22%] px-6 py-3">Kamar / Dokter</th>
                                <th class="w-[18%] px-6 py-3">Status</th>
                                <th class="px-6 py-3">Administrasi</th>
                                <th class="w-[230px] px-6 py-3 text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-hairline dark:divide-gray-700">
                            @forelse ($this->rows as $row)
                                <tr wire:key="daftar-kasir-ri-{{ $row->reg_no ?? $loop->index }}" class="hover:bg-surface-soft dark:hover:bg-gray-800/40">
                                    {{-- PASIEN --}}
                                    <td class="px-6 py-4 space-y-1 align-top">
                                        <x-list.identitas-pasien
                                            :regNo="$row->reg_no"
                                            :nama="$row->reg_name"
                                            :sex="$row->sex"
                                            :tglLahir="$row->birth_date"
                                            :alamat="$row->address" />
                                    </td>

                                    {{-- KAMAR / DOKTER --}}
                                    <td class="px-6 py-4 space-y-1 align-top">
                                        <div class="text-sm font-semibold text-blue-600 dark:text-blue-400">
                                            {{ $row->bangsal_name ?? '-' }}
                                        </div>
                                        <div class="text-xs text-muted dark:text-gray-400">
                                            {{ $row->room_name ?? '-' }}
                                        </div>

                                        @if (!empty($row->leveling_dokter_list))
                                            <div class="pt-1 space-y-0.5">
                                                <div class="text-xs text-muted-soft">DPJP:</div>
                                                @foreach ($row->leveling_dokter_list as $dokterLeveling)
                                                    @if (!empty($dokterLeveling['drName']))
                                                        <div class="text-xs text-body dark:text-gray-200">
                                                            {{ $dokterLeveling['drName'] }}
                                                            @if (!empty($dokterLeveling['levelDokter']))
                                                                <span class="text-[10px] text-muted">
                                                                    ({{ $dokterLeveling['levelDokter'] === 'RawatGabung' ? 'Rawat Gabung' : $dokterLeveling['levelDokter'] }})
                                                                </span>
                                                            @endif
                                                        </div>
                                                    @endif
                                                @endforeach
                                            </div>
                                        @endif

                                        <div class="pt-1 text-[11px] italic text-muted dark:text-gray-400">
                                            Penerima: {{ $row->dr_name ?? '-' }}
                                        </div>
                                    </td>

                                    {{-- STATUS --}}
                                    <td class="px-6 py-4 space-y-2 align-top">
                                        <x-badge :variant="$row->status_variant">{{ $row->status_text }}</x-badge>
                                        <div>
                                            <x-list.klaim-badge :status="$row->klaim_status" :desc="$row->klaim_desc" :id="$row->klaim_id" />
                                        </div>
                                        <x-list.sep-spri :sep="$row->no_sep" :spri="$row->no_spri" />
                                    </td>

                                    {{-- ADMINISTRASI: tanggal masuk / pulang + lama rawat + penanda administrasi --}}
                                    <td class="px-6 py-4 space-y-1 align-top">
                                        <div class="text-sm text-muted dark:text-gray-400">
                                            Masuk: <span class="text-body dark:text-gray-200">{{ $row->entry_date_display }}</span>
                                        </div>
                                        @if (!empty($row->exit_date_display))
                                            <div class="text-sm text-muted dark:text-gray-400">
                                                Pulang: <span class="text-body dark:text-gray-200">{{ $row->exit_date_display }}</span>
                                                <span class="text-xs" title="Hari kalender masuk s.d. pulang">· {{ (int) $row->lama_rawat }} hari</span>
                                            </div>
                                        @endif
                                        <div class="text-xs text-muted dark:text-gray-500">
                                            <span class="font-medium {{ $row->admin_user !== '-' ? 'text-success dark:text-success' : 'text-muted-soft' }}">
                                                {{ $row->admin_user }}
                                            </span>
                                        </div>
                                    </td>

                                    {{-- AKSI --}}
                                    <td class="px-6 py-4 text-center align-top">
                                        {{-- Aksi kasir RI — menu titik-3 baku (sama dengan Kasir RJ/UGD), melayang agar baris terbawah tak terpotong --}}
                                        <x-dropdown width="w-[440px]" :melayang="true">
                                            <x-slot name="trigger">
                                                <x-secondary-button type="button" class="p-2.5">
                                                    <svg class="w-5 h-5" fill="currentColor" viewBox="0 0 20 20">
                                                        <path d="M6 10a2 2 0 11-4 0 2 2 0 014 0zM12 10a2 2 0 11-4 0 2 2 0 014 0zM16 12a2 2 0 100-4 2 2 0 000 4z" />
                                                    </svg>
                                                </x-secondary-button>
                                            </x-slot>

                                            <x-slot name="content">
                                                <div class="p-2 space-y-2">
                                                    <x-list.identitas-aksi :regNo="$row->reg_no" :nama="$row->reg_name" :sex="$row->sex"
                                                        jalur="Rawat Inap" />

                                                    <div class="grid grid-cols-2 gap-1 items-stretch">
                                                    @can('kasir.daftar-ri.bukaAdministrasi')
                                                    <x-dropdown-link href="#" wire:click.prevent="openAdministrasiPasien('{{ $row->rihdr_no }}')"
                                                        class="px-3 py-2 text-sm rounded-lg h-full bg-purple-50 hover:bg-purple-100 dark:bg-purple-900/20 dark:hover:bg-purple-900/40">
                                                        <div class="flex items-start gap-2">
                                                            <svg class="w-5 h-5 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                <path stroke-linecap="round" stroke-linejoin="round" d="M2 8h20v12a1 1 0 01-1 1H3a1 1 0 01-1-1V8zm0 0V6a1 1 0 011-1h18a1 1 0 011 1v2M12 14a2 2 0 100-4 2 2 0 000 4z" />
                                                            </svg>
                                                            <span class="min-w-0">
                                                                <span class="block font-semibold">Administrasi</span>
                                                                <span class="block text-xs font-normal text-muted dark:text-gray-400">Tagihan &amp; pembayaran</span>
                                                            </span>
                                                        </div>
                                                    </x-dropdown-link>
                                                    @endcan

                                                    {{-- Pindah Kamar — sama dengan Daftar RI; HANYA selama pasien dirawat --}}
                                                    @can('ri.pindahKamar')
                                                    @if (($row->ri_status ?? 'I') === 'I')
                                                    <x-dropdown-link href="#" wire:click.prevent="$dispatch('emr-ri.pindah-kamar.open', { riHdrNo: {{ $row->rihdr_no }} })"
                                                        class="px-3 py-2 text-sm rounded-lg h-full bg-orange-50 hover:bg-orange-100 dark:bg-orange-900/20 dark:hover:bg-orange-900/40">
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
                                                    @else
                                                    <div class="px-3 py-2 text-sm rounded-lg h-full bg-gray-50 text-muted-soft opacity-60 cursor-not-allowed dark:bg-gray-800/40" title="Hanya selama pasien dirawat">
                                                        <div class="flex items-start gap-2">
                                                            <svg class="w-5 h-5 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                <path stroke-linecap="round" stroke-linejoin="round" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4" />
                                                            </svg>
                                                            <span class="min-w-0">
                                                                <span class="block font-semibold">Pindah Kamar</span>
                                                                <span class="block text-xs font-normal text-muted dark:text-gray-400">Hanya selama pasien dirawat</span>
                                                            </span>
                                                        </div>
                                                    </div>
                                                    @endif
                                                    @endcan

                                                    {{-- Ubah Data Kunjungan (KLAIM saja) — HANYA selama pasien dirawat --}}
                                                    @can('ri.ubahDataKunjungan')
                                                    @if (($row->ri_status ?? 'I') === 'I')
                                                    <x-dropdown-link href="#" wire:click.prevent="$dispatch('open-ubah-data-kunjungan-ri', { riHdrNo: {{ $row->rihdr_no }} })"
                                                        class="px-3 py-2 text-sm rounded-lg h-full bg-amber-50 hover:bg-amber-100 dark:bg-amber-900/20 dark:hover:bg-amber-900/40">
                                                        <div class="flex items-start gap-2">
                                                            <svg class="w-5 h-5 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                <path stroke-linecap="round" stroke-linejoin="round" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                                                            </svg>
                                                            <span class="min-w-0">
                                                                <span class="block font-semibold">Ubah Data Kunjungan</span>
                                                                <span class="block text-xs font-normal text-muted dark:text-gray-400">Koreksi klaim</span>
                                                            </span>
                                                        </div>
                                                    </x-dropdown-link>
                                                    @else
                                                    <div class="px-3 py-2 text-sm rounded-lg h-full bg-gray-50 text-muted-soft opacity-60 cursor-not-allowed dark:bg-gray-800/40" title="Hanya selama pasien dirawat">
                                                        <div class="flex items-start gap-2">
                                                            <svg class="w-5 h-5 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                                                <path stroke-linecap="round" stroke-linejoin="round" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                                                            </svg>
                                                            <span class="min-w-0">
                                                                <span class="block font-semibold">Ubah Data Kunjungan</span>
                                                                <span class="block text-xs font-normal text-muted dark:text-gray-400">Hanya selama pasien dirawat</span>
                                                            </span>
                                                        </div>
                                                    </div>
                                                    @endif
                                                    @endcan
                                                    </div>
                                                </div>
                                            </x-slot>
                                        </x-dropdown>
                                        {{-- Inap Batal → kembalikan ke Dirawat (manager ke atas) — pola Kasir RJ/UGD --}}
                                        @if (($row->ri_status ?? 'I') === 'F')
                                            @can('ri.kembalikanBatal')
                                                <div class="mt-2">
                                                    <x-confirm-button variant="warning-soft" :action="'kembalikanKeDirawat(\'' . $row->rihdr_no . '\')'"
                                                        wire:key="kembalikan-batal-ri-{{ $row->rihdr_no }}" class="!px-3 !py-1.5 !text-xs"
                                                        title="Kembalikan ke Dirawat"
                                                        message="Kembalikan inap {{ $row->reg_name }} ({{ $row->reg_no }}) dari Batal ke Dirawat? Kamar terakhir dibuka lagi. Tindakan ini dicatat di log admin."
                                                        confirmText="Ya, kembalikan" cancelText="Batal">
                                                        <x-ikon nama="kembalikan" ukuran="w-3.5 h-3.5" />
                                                        Kembalikan ke Dirawat
                                                    </x-confirm-button>
                                                </div>
                                            @endcan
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
                                            <span>Tidak ada data pasien RI</span>
                                        </div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                {{-- PAGINATION --}}
                <div class="sticky bottom-0 z-10 px-4 py-3 bg-canvas border-t border-hairline rounded-b-2xl dark:bg-gray-900 dark:border-gray-700">
                    {{ $this->rows->links() }}
                </div>
            </div>

        </div>

        {{-- Modal Administrasi RI (shared dengan Daftar RI utama) --}}
        <livewire:pages::transaksi.ri.emr-ri.log-aktivitas.log-aktivitas-ri wire:key="log-aktivitas-ri" />
        <livewire:pages::transaksi.ri.administrasi-ri.administrasi-ri wire:key="daftar-kasir-ri-administrasi" />
        {{-- Pindah Kamar — dibuka dari tombol di tab Kamar Administrasi RI (event emr-ri.pindah-kamar.open) --}}
        <livewire:pages::transaksi.ri.administrasi-ri.pindah-kamar-ri wire:key="daftar-kasir-ri-pindah-kamar" />
        <livewire:pages::transaksi.kasir.daftar-kasir-ri.ubah-data-kunjungan-ri-actions wire:key="daftar-kasir-ri-ubah-data-kunjungan" />

    </div>
</div>
