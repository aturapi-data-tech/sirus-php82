<?php

use Livewire\Component;
use Livewire\WithPagination;
use Livewire\Attributes\Url;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use App\Services\SatuSehat\Kirim\DaftarLangkahKirim;
use App\Services\SatuSehat\Kirim\LokasiIsianLangkah;
use App\Services\SatuSehat\Kirim\MesinKirim;
use App\Services\SatuSehat\StatusKirimSatuSehat;
use Carbon\Carbon;

/*
 * STATUS KIRIM SATUSEHAT — tab di Monitoring Pengiriman SATUSEHAT.
 * Membaca RSTXN_SATUSEHAT_KIRIMS (DDL docs/ddl-satusehat-kirim.sql): hasil terakhir tiap langkah tiap
 * kunjungan, ditulis oleh layanan kirim (tombol modal + worker antrean). Daftar kerja kirim MANUAL
 * (keputusan user 2026-12-19: gagal data & surat hilang ditutup lewat tombol, tanpa penyapu terjadwal).
 * Tombol Kirim memanggil layanan yang SAMA dengan tombol di modal SATUSEHAT RJ / UGD / RI.
 */
new class extends Component {
    use WithPagination;

    /** perlu (GAGAL + MENUNGGU) | GAGAL | MENUNGGU | DILEWATI | BERHASIL | semua */
    #[Url(as: 'status', history: true)]
    public string $filterStatus = 'perlu';

    /** '' = semua | kunci StatusKirimSatuSehat::LABEL_PENYEBAB. Hanya berlaku untuk status gagal / menunggu. */
    #[Url(as: 'sebab', history: true)]
    public string $filterPenyebab = '';

    #[Url(as: 'q', history: true)]
    public string $searchKeyword = '';

    /** harian | bulanan — pola Casemix; bawaan harian (hari ini). Tanggal = waktu kirim terakhir. */
    #[Url(as: 'mode', history: true)]
    public string $filterMode = 'harian';

    #[Url(as: 'tgl', history: true)]
    public string $filterTanggal = ''; // dd/mm/yyyy

    #[Url(as: 'bln', history: true)]
    public string $filterBulan = ''; // mm/yyyy

    public int $itemsPerPage = 25;

    private const FILTER_STATUS = ['perlu', 'GAGAL', 'MENUNGGU', 'DILEWATI', 'BERHASIL', 'semua'];

    public function mount(): void
    {
        $this->filterTanggal = $this->filterTanggal ?: now()->format('d/m/Y');
        $this->filterBulan = $this->filterBulan ?: now()->format('m/Y');
    }

    public function updating($name): void
    {
        if (in_array($name, ['filterStatus', 'filterPenyebab', 'searchKeyword', 'filterMode', 'filterTanggal', 'filterBulan', 'itemsPerPage'], true)) {
            $this->resetPage();
        }
    }

    private const STATUS_BERPENYEBAB = ['perlu', 'GAGAL', 'MENUNGGU'];

    /** Penyebab hanya ada pada baris gagal / menunggu: pilihan status yang tak cocok disesuaikan, bukan menghasilkan daftar kosong. */
    public function updatedFilterPenyebab(): void
    {
        if ($this->filterPenyebab !== '' && !in_array($this->filterStatus, self::STATUS_BERPENYEBAB, true)) {
            $this->filterStatus = 'perlu';
        }
    }

    public function updatedFilterStatus(): void
    {
        if (!in_array($this->filterStatus, self::STATUS_BERPENYEBAB, true)) {
            $this->filterPenyebab = '';
        }
    }

    public function resetFilters(): void
    {
        $this->reset(['searchKeyword', 'filterPenyebab']);
        $this->filterStatus = 'perlu';
        $this->filterMode = 'harian';
        $this->filterTanggal = now()->format('d/m/Y');
        $this->filterBulan = now()->format('m/Y');
        $this->resetPage();
    }

    /**
     * Rentang waktu kirim terakhir: harian = satu hari, bulanan = satu bulan (akhir eksklusif).
     * Isian tak valid / setengah diketik → hari ini / bulan ini.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function rentangTanggal(): array
    {
        if ($this->filterMode === 'bulanan') {
            $isianBulan = trim($this->filterBulan);
            $awalBulan = preg_match('#^(\d{1,2})/(\d{4})$#', $isianBulan, $bagianBulan) && (int) $bagianBulan[1] >= 1 && (int) $bagianBulan[1] <= 12
                ? Carbon::create((int) $bagianBulan[2], (int) $bagianBulan[1], 1)->startOfDay()
                : now()->startOfMonth();

            return [$awalBulan, $awalBulan->copy()->addMonth()];
        }

        $isianTanggal = trim($this->filterTanggal);
        $awalHari = preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $isianTanggal, $bagianTanggal) && checkdate((int) $bagianTanggal[2], (int) $bagianTanggal[1], (int) $bagianTanggal[3])
            ? Carbon::create((int) $bagianTanggal[3], (int) $bagianTanggal[2], (int) $bagianTanggal[1])->startOfDay()
            : now()->startOfDay();

        return [$awalHari, $awalHari->copy()->addDay()];
    }

    private function tabelTerpasang(): bool
    {
        try {
            return (int) DB::selectOne("SELECT COUNT(*) AS jumlah FROM user_tables WHERE table_name = 'RSTXN_SATUSEHAT_KIRIMS'")->jumlah > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Hak kirim per jalur yang sudah memakai model langkah. */
    private const HAK_KIRIM_PER_JALUR = ['RJ' => 'rj.satusehat.kirim', 'UGD' => 'ugd.satusehat.kirim', 'RI' => 'ri.satusehat.kirim'];

    private const LABEL_JALUR = ['RJ' => 'Rawat Jalan', 'UGD' => 'UGD', 'RI' => 'Rawat Inap'];

    /** Kirim ulang satu langkah — jalur sama dengan tombol modal (layanan + kunci + status). */
    public function kirimUlang(string $jalur, int $noKunjungan, string $langkahKirim): void
    {
        if (!isset(self::HAK_KIRIM_PER_JALUR[$jalur])) {
            $this->dispatch('toast', type: 'error', message: "Jalur {$jalur} belum didukung kirim dari halaman ini.");
            return;
        }
        if (!Gate::allows(self::HAK_KIRIM_PER_JALUR[$jalur])) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak punya hak Kirim SATUSEHAT ' . self::LABEL_JALUR[$jalur] . '.');
            return;
        }
        if (!DaftarLangkahKirim::ada($jalur, $langkahKirim)) {
            $this->dispatch('toast', type: 'error', message: "Langkah '{$langkahKirim}' tidak dikenal.");
            return;
        }

        $hasilKirim = app(MesinKirim::class)->jalankan($jalur, $langkahKirim, (string) $noKunjungan, kirimManual: true);   // tombol petugas = kirim manual
        $judulLangkah = DaftarLangkahKirim::buat($jalur, $langkahKirim)->judul();
        $this->dispatch('toast', type: $hasilKirim->tipe, message: "{$jalur} {$noKunjungan} · {$judulLangkah}: {$hasilKirim->pesan}");
    }

    public function with(): array
    {
        if (!$this->tabelTerpasang()) {
            return ['tabelAda' => false, 'rows' => collect(), 'rekap' => [], 'jumlahPerPenyebab' => []];
        }

        [$dari, $sampai] = $this->rentangTanggal();

        $dasar = DB::table(StatusKirimSatuSehat::TABEL . ' as sk')
            ->where('sk.waktu_terakhir', '>=', $dari)
            ->where('sk.waktu_terakhir', '<', $sampai);

        // Rekap per status & penyebab (mengabaikan filter status, penyebab & pencarian) untuk pil ringkasan dan pilihan penyebab.
        $sqlPenyebab = StatusKirimSatuSehat::sqlPenyebab('sk');
        $rekapPenyebabList = (clone $dasar)
            ->selectRaw("sk.status_kirim, sk.jenis_gagal, {$sqlPenyebab} AS penyebab, COUNT(*) AS jumlah")
            ->groupByRaw("sk.status_kirim, sk.jenis_gagal, {$sqlPenyebab}")
            ->get();

        $rekap = [];
        $jumlahPerPenyebab = [];
        foreach ($rekapPenyebabList as $row) {
            $gagal = $row->status_kirim === StatusKirimSatuSehat::GAGAL;
            $kunci = match (true) {
                $gagal && $row->penyebab === 'tertahan' => 'TERTAHAN',
                $gagal => 'GAGAL_' . ($row->jenis_gagal ?: 'DATA'),
                default => $row->status_kirim,
            };
            $rekap[$kunci] = ($rekap[$kunci] ?? 0) + (int) $row->jumlah;
            if ($gagal || $row->status_kirim === StatusKirimSatuSehat::MENUNGGU) {
                $jumlahPerPenyebab[$row->penyebab] = ($jumlahPerPenyebab[$row->penyebab] ?? 0) + (int) $row->jumlah;
            }
        }

        $query = (clone $dasar)
            ->leftJoin('rstxn_rjhdrs as rh', function ($join) {
                // Konstanta di JOIN ditulis literal, bukan binding (yajra menyusun ulang urutan join).
                $join->on('rh.rj_no', '=', 'sk.no_kunjungan')->on('sk.jalur', '=', DB::raw("'RJ'"));
            })
            ->leftJoin('rstxn_ugdhdrs as uh', function ($join) {
                $join->on('uh.rj_no', '=', 'sk.no_kunjungan')->on('sk.jalur', '=', DB::raw("'UGD'"));
            })
            ->leftJoin('rstxn_rihdrs as rih', function ($join) {
                $join->on('rih.rihdr_no', '=', 'sk.no_kunjungan')->on('sk.jalur', '=', DB::raw("'RI'"));
            })
            ->leftJoin('rsmst_pasiens as ps', 'ps.reg_no', '=', DB::raw('COALESCE(rh.reg_no, uh.reg_no, rih.reg_no)'))
            ->leftJoin('rsmst_polis as pl', 'pl.poli_id', '=', 'rh.poli_id')
            ->leftJoin('rsmst_doctors as dr', 'dr.dr_id', '=', DB::raw('COALESCE(rh.dr_id, uh.dr_id, rih.dr_id)'))
            ->leftJoin('rsmst_klaimtypes as kl', 'kl.klaim_id', '=', DB::raw('COALESCE(rh.klaim_id, uh.klaim_id, rih.klaim_id)'))
            ->leftJoin('rsmst_rooms as rm', 'rm.room_id', '=', 'rih.room_id')
            ->leftJoin('rsmst_bangsals as bg', 'bg.bangsal_id', '=', 'rm.bangsal_id')
            ->select(
                'sk.jalur', 'sk.no_kunjungan', 'sk.langkah', 'sk.status_kirim', 'sk.jenis_gagal', 'sk.pesan',
                'sk.percobaan', 'sk.sumber', 'sk.user_name',
                DB::raw("to_char(sk.waktu_terakhir, 'DD/MM/YYYY HH24:MI') as waktu_terakhir_str"),
                DB::raw("to_char(sk.ulang_berikut, 'DD/MM HH24:MI') as ulang_berikut_str"),
                DB::raw("to_char(COALESCE(rh.rj_date, uh.rj_date, rih.entry_date), 'DD/MM/YYYY HH24:MI') as tgl_kunjungan_str"),
                DB::raw('COALESCE(rh.reg_no, uh.reg_no, rih.reg_no) as reg_no'), 'ps.reg_name', 'ps.patient_uuid', 'pl.poli_desc',
                'ps.sex', 'ps.address', DB::raw("to_char(ps.birth_date,'dd/mm/yyyy') as birth_date"),
                'dr.dr_name', DB::raw('COALESCE(rh.klaim_id, uh.klaim_id, rih.klaim_id) as klaim_id'), 'kl.klaim_desc', 'kl.klaim_status',
                'bg.bangsal_name', 'rm.room_name', DB::raw("{$sqlPenyebab} AS penyebab"),
            );

        $filterStatus = in_array($this->filterStatus, self::FILTER_STATUS, true) ? $this->filterStatus : 'perlu';
        if ($filterStatus === 'perlu') {
            $query->whereIn('sk.status_kirim', [StatusKirimSatuSehat::GAGAL, StatusKirimSatuSehat::MENUNGGU]);
        }
        if (in_array($filterStatus, [StatusKirimSatuSehat::GAGAL, StatusKirimSatuSehat::MENUNGGU, StatusKirimSatuSehat::DILEWATI, StatusKirimSatuSehat::BERHASIL], true)) {
            $query->where('sk.status_kirim', $filterStatus);
        }

        if (isset(StatusKirimSatuSehat::LABEL_PENYEBAB[$this->filterPenyebab]) && in_array($filterStatus, self::STATUS_BERPENYEBAB, true)) {
            $query->whereRaw("{$sqlPenyebab} = '{$this->filterPenyebab}'"); // kunci dari daftar tetap, bukan ketikan
        }

        if (filled(trim($this->searchKeyword))) {
            $keyword = '%' . mb_strtoupper(trim($this->searchKeyword)) . '%';
            $query->where(function ($subQuery) use ($keyword) {
                $subQuery->whereRaw('UPPER(ps.reg_name) LIKE ?', [$keyword])
                    ->orWhereRaw('UPPER(COALESCE(rh.reg_no, uh.reg_no, rih.reg_no)) LIKE ?', [$keyword])
                    ->orWhereRaw('TO_CHAR(sk.no_kunjungan) LIKE ?', [$keyword])
                    ->orWhereRaw('UPPER(sk.pesan) LIKE ?', [$keyword]);
            });
        }

        $rows = $query->orderByDesc('sk.waktu_terakhir')->paginate($this->itemsPerPage);

        return [
            'tabelAda' => true,
            'rows' => $rows,
            'rekap' => $rekap,
            'jumlahPerPenyebab' => $jumlahPerPenyebab,
            'infoPerLangkah' => $this->infoPerLangkah($rows->items()),
            'encounterPerKunjungan' => $this->encounterPerKunjungan($rows->items()),
        ];
    }

    /** "Selesaikan Encounter dulu" (Resume Medis) tidak termasuk: di sana Encounter-nya sudah ada, hanya belum ditutup. */
    public function tertahanEncounter(object $row): bool
    {
        return in_array($row->status_kirim, [StatusKirimSatuSehat::GAGAL, StatusKirimSatuSehat::MENUNGGU], true)
            && $row->penyebab === 'tertahan'
            && !str_starts_with($row->pesan, 'Kirim Resep')
            && !str_starts_with($row->pesan, 'Selesaikan');
    }

    /**
     * Hasil langkah Encounter untuk baris halaman aktif yang tertahan menunggunya, supaya sebab aslinya
     * terbaca tanpa mencari baris Encounter-nya.
     *
     * @return array<string, object{status_kirim: string, pesan: ?string}>
     */
    private function encounterPerKunjungan(array $barisStatusList): array
    {
        $noKunjunganPerJalur = collect($barisStatusList)
            ->filter(fn($row) => $this->tertahanEncounter($row))
            ->groupBy('jalur')
            ->map(fn($rowsJalur) => $rowsJalur->pluck('no_kunjungan')->unique()->values()->all());

        $encounterPerKunjungan = [];
        foreach ($noKunjunganPerJalur as $jalur => $noKunjunganList) {
            $encounterList = DB::table(StatusKirimSatuSehat::TABEL)
                ->where('jalur', $jalur)
                ->where('langkah', 'encounter')
                ->whereIn('no_kunjungan', $noKunjunganList)
                ->get(['no_kunjungan', 'status_kirim', 'pesan']);
            foreach ($encounterList as $encounter) {
                $encounterPerKunjungan["{$jalur}|{$encounter->no_kunjungan}"] = $encounter;
            }
        }

        return $encounterPerKunjungan;
    }

    /**
     * Judul, isi, dan tempat mengisi tiap langkah yang tampil di halaman aktif. Langkah yang sudah tak terdaftar
     * (catatan lama) tidak ikut → tabel menampilkan nama mentahnya.
     *
     * @return array<string, array{judul: string, keterangan: string, lokasi: string}>
     */
    private function infoPerLangkah(array $barisStatusList): array
    {
        $infoPerLangkah = [];
        foreach ($barisStatusList as $barisStatus) {
            $kunciLangkah = "{$barisStatus->jalur}|{$barisStatus->langkah}";
            if (isset($infoPerLangkah[$kunciLangkah]) || !DaftarLangkahKirim::ada($barisStatus->jalur, $barisStatus->langkah)) {
                continue;
            }
            $langkah = DaftarLangkahKirim::buat($barisStatus->jalur, $barisStatus->langkah);
            $infoPerLangkah[$kunciLangkah] = [
                'judul' => $langkah->judul(),
                'keterangan' => $langkah->keterangan(),
                'lokasi' => LokasiIsianLangkah::cari($barisStatus->jalur, $barisStatus->langkah),
            ];
        }

        return $infoPerLangkah;
    }
};
?>

<div class="flex flex-col flex-1 min-h-0">
    @if (!$tabelAda)
        <div class="p-4 mt-2 text-sm border rounded-xl text-amber-800 border-amber-200 bg-amber-50 dark:bg-amber-900/20 dark:text-amber-300 dark:border-amber-900/50">
            Tabel <span class="font-mono">RSTXN_SATUSEHAT_KIRIMS</span> belum dipasang di database ini — hasil kirim
            belum tercatat. Jalankan <span class="font-mono">docs/ddl-satusehat-kirim.sql</span>.
        </div>
    @else
        {{-- TOOLBAR — pola Pelayanan RJ: cari (sisa ruang) · filter · aksi kanan --}}
        <div class="px-4 pt-2 pb-2 border-b bg-surface-soft border-hairline dark:bg-gray-900 dark:border-gray-700">
            <div class="flex flex-wrap items-end gap-3">
                <div class="w-full sm:flex-1 sm:min-w-[12rem]">
                    <x-input-label value="Pencarian" class="sr-only" />
                    <div class="relative mt-1">
                        <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                            <svg class="w-4 h-4 text-body" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                            </svg>
                        </div>
                        <x-text-input wire:model.live.debounce.300ms="searchKeyword" class="block w-full pl-10"
                            placeholder="Cari Nama / No RM / No Kunjungan / isi pesan (mis. IHS)..." />
                    </div>
                </div>

                <div class="w-full sm:w-auto">
                    <x-input-label value="Status" />
                    <x-select-input wire:model.live="filterStatus" class="w-full mt-1 sm:w-44">
                        <option value="perlu">Perlu tindakan</option>
                        <option value="GAGAL">Gagal</option>
                        <option value="MENUNGGU">Menunggu ulang</option>
                        <option value="DILEWATI">Dilewati</option>
                        <option value="BERHASIL">Berhasil</option>
                        <option value="semua">Semua</option>
                    </x-select-input>
                </div>

                <div class="w-full sm:w-auto">
                    <x-input-label value="Penyebab" />
                    <x-select-input wire:model.live="filterPenyebab" class="w-full mt-1 sm:w-72">
                        <option value="">Semua penyebab</option>
                        @foreach (StatusKirimSatuSehat::LABEL_PENYEBAB as $kunciPenyebab => $labelPenyebab)
                            <option value="{{ $kunciPenyebab }}">{{ $labelPenyebab }} ({{ number_format($jumlahPerPenyebab[$kunciPenyebab] ?? 0) }})</option>
                        @endforeach
                    </x-select-input>
                </div>

                {{-- MODE: Harian / Bulanan — pola Casemix (rekap-idrg-rj) --}}
                <div class="w-full sm:w-auto">
                    <x-input-label value="Mode" />
                    <div class="inline-flex mt-1 overflow-hidden border border-gray-300 rounded-lg dark:border-gray-600">
                        <button type="button" wire:click="$set('filterMode', 'harian')"
                            class="px-3 py-1.5 text-xs font-medium transition-colors
                                {{ $filterMode === 'harian' ? 'bg-brand text-white dark:bg-brand-lime dark:text-gray-900' : 'bg-canvas text-muted hover:bg-surface-soft dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-gray-700' }}">
                            Harian
                        </button>
                        <button type="button" wire:click="$set('filterMode', 'bulanan')"
                            class="px-3 py-1.5 text-xs font-medium transition-colors border-l border-gray-300 dark:border-gray-600
                                {{ $filterMode === 'bulanan' ? 'bg-brand text-white dark:bg-brand-lime dark:text-gray-900' : 'bg-canvas text-muted hover:bg-surface-soft dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-gray-700' }}">
                            Bulanan
                        </button>
                    </div>
                </div>

                {{-- TANGGAL / BULAN kirim terakhir --}}
                @if ($filterMode === 'bulanan')
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Bulan Kirim" />
                        <div class="relative mt-1">
                            <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                                <svg class="w-4 h-4 text-body" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                </svg>
                            </div>
                            <x-text-input type="text" wire:model.live.debounce.500ms="filterBulan" placeholder="mm/yyyy" maxlength="7" class="block w-full pl-10 sm:w-36" />
                        </div>
                    </div>
                @else
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Tanggal Kirim" />
                        <div class="relative mt-1">
                            <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                                <svg class="w-4 h-4 text-body" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                </svg>
                            </div>
                            <x-text-input type="text" wire:model.live.debounce.500ms="filterTanggal" placeholder="dd/mm/yyyy" maxlength="10" class="block w-full pl-10 sm:w-40" />
                        </div>
                    </div>
                @endif

                <div class="flex items-center gap-2 ml-auto">
                    <x-toolbar-refresh-reset :label="null" />
                    <div class="w-20">
                        <x-select-input wire:model.live="itemsPerPage" class="text-sm" title="Per halaman">
                            <option value="25">25</option>
                            <option value="50">50</option>
                            <option value="100">100</option>
                        </x-select-input>
                    </div>
                </div>
            </div>

            {{-- RINGKASAN — hitungan per status pada rentang tanggal --}}
            <div class="flex flex-wrap items-center gap-2 mt-2 text-sm">
                @foreach ([
                    ['GAGAL_DATA', 'Gagal data', 'danger'],
                    ['GAGAL_SEMENTARA', 'Gagal sementara', 'warning'],
                    ['TERTAHAN', 'Tertahan', 'info'],
                    ['MENUNGGU', 'Menunggu ulang', 'info'],
                    ['DILEWATI', 'Dilewati', 'gray'],
                    ['BERHASIL', 'Berhasil', 'success'],
                ] as [$kunci, $label, $varian])
                    <x-badge :variant="$varian">{{ $label }} <span class="ml-1 font-bold">{{ number_format($rekap[$kunci] ?? 0) }}</span></x-badge>
                @endforeach
                <span class="text-xs text-muted dark:text-gray-400">
                    Gagal data tidak dicoba ulang otomatis: betulkan datanya (IHS pasien/dokter/poli di master) lalu klik Kirim.
                    Tertahan = menunggu Encounter / Resep berhasil dulu, sesudah itu klik Kirim.
                    Menunggu = antrean mencoba lagi sendiri.
                    Dilewati = tidak ada yang dikirim karena data opsionalnya kosong / belum di-coding — bukan terkirim.
                </span>
            </div>
        </div>

        {{-- TABLE WRAPPER — pola Pelayanan RJ: kartu tinggi penuh, thead menempel, baris kartu --}}
        <div class="flex flex-col flex-1 min-h-0 mt-4 border shadow-sm bg-canvas border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
            <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                <table class="w-full min-w-[1200px] text-sm -mt-2 border-separate border-spacing-y-2 table-fixed">
                    <thead class="sticky top-0 z-10 [&_th]:bg-surface-card dark:[&_th]:bg-gray-800">
                        <tr class="text-xs font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                            <th class="px-4 py-3 w-[22%]">Pasien</th>
                            <th class="px-4 py-3 w-[18%]">Layanan</th>
                            <th class="px-4 py-3 w-[38%]">Langkah / Status</th>
                            <th class="px-4 py-3 w-[13%]">Kirim Terakhir</th>
                            <th class="px-4 py-3 w-[9%] text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rows as $row)
                            <tr wire:key="status-kirim-{{ $row->jalur }}-{{ $row->no_kunjungan }}-{{ $row->langkah }}"
                                class="transition shadow-sm rounded-2xl ring-1 ring-hairline bg-canvas hover:shadow-lg hover:bg-surface-soft dark:ring-gray-700 dark:bg-gray-900 dark:hover:bg-gray-800">
                                {{-- PASIEN — pola Pelayanan RJ/UGD/RI --}}
                                <td class="px-4 py-3 align-top">
                                    <x-list.identitas-pasien :regNo="$row->reg_no" :nama="$row->reg_name" :sex="$row->sex"
                                        :tglLahir="$row->birth_date" :alamat="$row->address" />
                                    @if (blank($row->patient_uuid) && filled($row->reg_no))
                                        <x-badge variant="danger" class="mt-1">IHS pasien kosong</x-badge>
                                    @endif
                                </td>
                                {{-- LAYANAN — poli (RJ) / dokter (UGD) / bangsal-kamar (RI) · dokter · klaim · tanggal --}}
                                <td class="px-4 py-3 space-y-0.5 align-top">
                                    @if ($row->jalur === 'RJ')
                                        <div class="font-semibold leading-tight text-brand dark:text-emerald-400">{{ $row->poli_desc ?? '-' }}</div>
                                    @elseif ($row->jalur === 'RI')
                                        <div class="font-semibold leading-tight text-blue-600 dark:text-blue-400">{{ $row->bangsal_name ?? '-' }}</div>
                                        <div class="leading-tight text-ink dark:text-gray-200">{{ $row->room_name ?? '-' }}</div>
                                    @endif
                                    <div class="leading-tight {{ $row->jalur === 'UGD' ? 'font-semibold text-brand dark:text-emerald-400' : 'text-muted dark:text-gray-400' }}">{{ $row->dr_name ?? '-' }}</div>
                                    @if (filled($row->klaim_id))
                                        <div class="leading-tight"><x-list.klaim-badge :status="$row->klaim_status" :desc="$row->klaim_desc" :id="$row->klaim_id" /></div>
                                    @endif
                                    <div class="font-mono text-xs leading-tight text-muted dark:text-gray-500">{{ $row->jalur }} {{ $row->no_kunjungan }} · {{ $row->tgl_kunjungan_str ?? '-' }}</div>
                                </td>
                                {{-- LANGKAH + STATUS — satu kolom: nama langkah & badge sebaris, pesan di bawahnya --}}
                                <td class="px-4 py-3 align-top">
                                    <div class="flex flex-wrap items-center gap-2">
                                    @php $infoLangkah = $infoPerLangkah["{$row->jalur}|{$row->langkah}"] ?? null; @endphp
                                    <span class="text-sm font-semibold text-ink dark:text-gray-100">{{ $infoLangkah['judul'] ?? $row->langkah }}</span>
                                    @if ($row->status_kirim === 'BERHASIL')
                                        <x-badge variant="success">Berhasil</x-badge>
                                    @elseif ($row->status_kirim === 'MENUNGGU')
                                        <x-badge variant="info">Menunggu ulang {{ $row->ulang_berikut_str }}</x-badge>
                                    @elseif ($row->status_kirim === 'DILEWATI')
                                        <x-badge variant="gray">Dilewati</x-badge>
                                    @elseif ($row->penyebab === 'tertahan')
                                        <x-badge variant="info">Tertahan</x-badge>
                                    @elseif ($row->jenis_gagal === 'SEMENTARA')
                                        <x-badge variant="warning">Gagal sementara</x-badge>
                                    @else
                                        <x-badge variant="danger">Gagal data</x-badge>
                                    @endif
                                    </div>
                                    {{-- Isi langkah & tempat mengisinya — supaya jelas baris mana di EMR yang harus dibetulkan --}}
                                    @if ($infoLangkah !== null)
                                        <div class="mt-0.5 text-xs text-muted dark:text-gray-400">{{ $infoLangkah['keterangan'] }}</div>
                                        @if ($infoLangkah['lokasi'] !== '')
                                            <div class="mt-0.5 text-xs text-muted dark:text-gray-400"><span class="font-semibold">Diisi di:</span> {{ $infoLangkah['lokasi'] }}</div>
                                        @endif
                                    @endif
                                    <div class="mt-1 text-sm break-words text-body dark:text-gray-300">{{ $row->pesan }}</div>
                                    @php $encounterPenahan = $this->tertahanEncounter($row) ? ($encounterPerKunjungan["{$row->jalur}|{$row->no_kunjungan}"] ?? null) : null; @endphp
                                    @if ($encounterPenahan !== null)
                                        <div class="mt-0.5 text-xs break-words text-muted dark:text-gray-400">
                                            @if ($encounterPenahan->status_kirim === 'BERHASIL')
                                                <span class="font-semibold">Encounter sudah terkirim</span>, langkah ini tinggal dikirim.
                                            @else
                                                <span class="font-semibold">Encounter belum terkirim:</span> {{ $encounterPenahan->pesan }}
                                            @endif
                                        </div>
                                    @endif
                                </td>
                                <td class="px-4 py-3 align-top">
                                    <div class="font-mono text-sm text-muted dark:text-gray-400">{{ $row->waktu_terakhir_str }}</div>
                                    <div class="text-sm text-muted dark:text-gray-400">
                                        {{ $row->sumber === 'MANUAL' ? 'Manual' . (filled($row->user_name) ? ' · ' . $row->user_name : '') : 'Otomatis' }}
                                    </div>
                                    <div class="text-sm text-muted dark:text-gray-400">{{ (int) $row->percobaan }}× tercatat</div>
                                </td>
                                <td class="px-4 py-3 text-center align-top">
                                    @if ($row->status_kirim !== 'BERHASIL')
                                        {{-- Hak per jalur: rj/ugd/ri.satusehat.kirim. Target loading memuat parameter baris: hanya tombol yang diklik yang berputar --}}
                                        @can(strtolower($row->jalur) . '.satusehat.kirim')
                                            @php $aksiKirim = "kirimUlang('{$row->jalur}', " . (int) $row->no_kunjungan . ", '{$row->langkah}')"; @endphp
                                            <x-primary-button type="button" class="!bg-teal-600 hover:!bg-teal-700"
                                                wire:click="{!! $aksiKirim !!}" wire:loading.attr="disabled" wire:target="{!! $aksiKirim !!}">
                                                <span wire:loading.remove wire:target="{!! $aksiKirim !!}"><x-ikon nama="kirim" /></span>
                                                <span wire:loading wire:target="{!! $aksiKirim !!}"><x-loading /></span>
                                                Kirim
                                            </x-primary-button>
                                        @endcan
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <x-baris-kosong :kolom="5" pesan="Tidak ada catatan kirim pada filter ini." />
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="sticky bottom-0 z-10 px-4 py-3 border-t bg-canvas border-hairline rounded-b-2xl dark:bg-gray-900 dark:border-gray-700">
                {{ $rows->links() }}
            </div>
        </div>
    @endif
</div>
