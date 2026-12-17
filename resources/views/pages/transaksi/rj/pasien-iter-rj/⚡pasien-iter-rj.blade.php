<?php

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Session;
use Livewire\WithPagination;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Support\ResepIter;

/**
 * Daftar Pasien Iter Rawat Jalan — resep asli ber-iter beserta riwayat pengambilan ulangannya.
 * Masuk daftar sesudah kasir memposting (rj_status 'L'). Pengambilan tidak dibatasi jumlah iter;
 * daftar hanya menampilkan sudah diambil berapa kali (App\Support\ResepIter).
 * Bisa diambil = pengambilan terakhir + JARAK_HARI; masa aktif = resep asal + jumlah iter x HARI_AKTIF_PER_ITER.
 * Tombol Salin membuat kunjungan pengambilan berikutnya (pasien-iter-rj-actions).
 */
new class extends Component {
    use WithPagination, WithRenderVersioningTrait;

    /** Resep asli yang lebih lama dari ini tidak ditampilkan. */
    private const BULAN_KE_BELAKANG = 12;

    public array $renderVersions = [];
    protected array $renderAreas = ['pasien-iter-toolbar'];

    // Filter disimpan per sesi supaya tidak kembali ke awal saat pindah tab di /apotek.
    #[Session(key: 'pasien-iter-rj-searchKeyword')]
    public string $searchKeyword = '';
    #[Session(key: 'pasien-iter-rj-filterBulan')]
    public string $filterBulan = ''; // mm/yyyy — bisa diambil sampai akhir bulan ini
    #[Session(key: 'pasien-iter-rj-filterPoli')]
    public string $filterPoli = '';
    #[Session(key: 'pasien-iter-rj-filterRiwayat')]
    public string $filterRiwayat = ''; // '' (semua) | 'belum' | 'sudah' pernah diambil ulang
    #[Session(key: 'pasien-iter-rj-filterMasaAktif')]
    public string $filterMasaAktif = 'aktif'; // 'aktif' | 'lewat' | '' (semua)
    #[Session(key: 'pasien-iter-rj-itemsPerPage')]
    public int $itemsPerPage = 10;

    public function mount(): void
    {
        $this->registerAreas($this->renderAreas);
        $this->filterBulan = $this->filterBulan ?: Carbon::now()->format('m/Y');
    }

    public function updatedSearchKeyword(): void
    {
        $this->resetPage();
    }

    public function updatedFilterBulan(): void
    {
        $this->resetPage();
    }

    public function updatedFilterPoli(): void
    {
        $this->resetPage();
    }

    public function updatedFilterRiwayat(): void
    {
        $this->resetPage();
    }

    public function updatedFilterMasaAktif(): void
    {
        $this->resetPage();
    }

    public function updatedItemsPerPage(): void
    {
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->reset(['searchKeyword', 'filterPoli', 'filterRiwayat', 'filterMasaAktif']);
        $this->filterBulan = Carbon::now()->format('m/Y');
        $this->incrementVersion('pasien-iter-toolbar');
        $this->resetPage();
    }

    #[Authorize('rj.pasien-iter.tambah')]
    public function openSalin(int $rjNoAsal): void
    {
        $this->dispatch('pasien-iter-rj.salin.open', rjNoAsal: $rjNoAsal);
    }

    /** Daftar dihitung ulang sesudah Salin, posting kasir, atau batal. */
    #[On('refresh-after-pasien-iter.saved')]
    #[On('administrasi-rj.updated')]
    public function refreshAfterSaved(): void
    {
        unset($this->rows);
    }

    #[Computed]
    public function siap(): bool
    {
        return ResepIter::siap();
    }

    private function akhirBulanFilter(): Carbon
    {
        try {
            return Carbon::createFromFormat('!m/Y', trim($this->filterBulan))->endOfMonth();
        } catch (\Exception $e) {
            return Carbon::now()->endOfMonth();
        }
    }

    /**
     * Satu baris = satu resep asli ber-iter. Hitungan ulangan dibuat di sub-query supaya bisa
     * disaring & diurutkan; tanggal "bisa diambil" = pengambilan terakhir + JARAK_HARI.
     * Hanya klaim BPJS / Kronis: kunjungan ulangannya ditagihkan sebagai klaim Kronis (KR).
     */
    private function resepBerIter(): Builder
    {
        return DB::table('rstxn_rjhdrs as h')
            ->join('rsmst_klaimtypes as k', 'k.klaim_id', '=', 'h.klaim_id')
            ->selectRaw("
                h.rj_no, h.rj_date, h.reg_no, h.poli_id, h.dr_id, h.vno_sep,
                (select count(*) from rstxn_rjobats o where o.rj_no = h.rj_no and o.status_iter = 'Y' and o.iter_qty > 0) as jumlah_obat_iter,
                (select nvl(max(o.iter_qty), 0) from rstxn_rjobats o where o.rj_no = h.rj_no and o.status_iter = 'Y') as iter_terbanyak,
                (select count(*) from rstxn_rjhdrs u where u.rj_no_iter_asal = h.rj_no and u.rj_status = 'L') as jumlah_ulangan,
                (select count(*) from rstxn_rjhdrs u where u.rj_no_iter_asal = h.rj_no and nvl(u.rj_status, 'A') = 'A') as ulangan_berjalan,
                (select max(u.rj_date) from rstxn_rjhdrs u where u.rj_no_iter_asal = h.rj_no and u.rj_status = 'L') as ulangan_terakhir
            ")
            ->where('h.status_iter', 'Y')
            ->where('h.rj_status', 'L')
            ->whereNull('h.rj_no_iter_asal')
            ->whereIn('k.klaim_status', ['BPJS', 'KRONIS'])
            ->where('h.rj_date', '>=', Carbon::now()->subMonths(self::BULAN_KE_BELAKANG)->startOfDay());
    }

    #[Computed]
    public function rows()
    {
        $bisaDiambil = 'trunc(nvl(r.ulangan_terakhir, r.rj_date)) + ' . ResepIter::JARAK_HARI;
        $aktifSampai = 'trunc(r.rj_date) + r.iter_terbanyak * ' . ResepIter::HARI_AKTIF_PER_ITER;

        $query = DB::query()
            ->fromSub($this->resepBerIter(), 'r')
            ->join('rsmst_pasiens as p', 'p.reg_no', '=', 'r.reg_no')
            ->leftJoin('rsmst_polis as po', 'po.poli_id', '=', 'r.poli_id')
            ->leftJoin('rsmst_doctors as d', 'd.dr_id', '=', 'r.dr_id')
            ->select([
                'r.rj_no', 'r.reg_no', 'r.vno_sep', 'r.jumlah_obat_iter', 'r.iter_terbanyak', 'r.jumlah_ulangan', 'r.ulangan_berjalan',
                DB::raw("to_char(r.rj_date, 'dd/mm/yyyy') as tanggal_resep"),
                DB::raw("to_char(nvl(r.ulangan_terakhir, r.rj_date), 'dd/mm/yyyy') as tanggal_ambil_terakhir"),
                DB::raw("({$bisaDiambil}) - trunc(sysdate) as selisih_hari"),
                DB::raw("to_char({$aktifSampai}, 'dd/mm/yyyy') as tanggal_aktif_sampai"),
                DB::raw("case when {$aktifSampai} < trunc(sysdate) then 1 else 0 end as masa_aktif_lewat"),
                'p.reg_name', 'p.sex', 'p.address', DB::raw("to_char(p.birth_date, 'dd/mm/yyyy') as birth_date"),
                'po.poli_desc', 'd.dr_name',
            ])
            ->where('r.jumlah_obat_iter', '>', 0);

        $search = trim($this->searchKeyword);
        $sedangMencari = mb_strlen($search) >= 2;

        // Saat mencari pasien, bulan & masa aktif diabaikan: yang datang lebih awal / terlambat tetap ketemu.
        // Tanpa pencarian, ulangan yang masih antri atau baru diambil hari ini tetap tampil.
        if (!$sedangMencari) {
            $akhirBulan = $this->akhirBulanFilter()->format('Y-m-d');
            $query->where(function ($subQuery) use ($bisaDiambil, $aktifSampai, $akhirBulan) {
                $subQuery->where('r.ulangan_berjalan', '>', 0)
                    ->orWhereRaw('trunc(r.ulangan_terakhir) = trunc(sysdate)')
                    ->orWhere(function ($terjadwal) use ($bisaDiambil, $aktifSampai, $akhirBulan) {
                        $terjadwal->whereRaw("{$bisaDiambil} <= to_date(?, 'yyyy-mm-dd')", [$akhirBulan]);
                        if ($this->filterMasaAktif === 'aktif') {
                            $terjadwal->whereRaw("{$aktifSampai} >= trunc(sysdate)");
                        } elseif ($this->filterMasaAktif === 'lewat') {
                            $terjadwal->whereRaw("{$aktifSampai} < trunc(sysdate)");
                        }
                    });
            });
        }

        if ($this->filterRiwayat === 'belum') {
            $query->where('r.jumlah_ulangan', 0);
        } elseif ($this->filterRiwayat === 'sudah') {
            $query->where('r.jumlah_ulangan', '>', 0);
        }

        if (ctype_digit($this->filterPoli)) {
            $query->where('r.poli_id', $this->filterPoli);
        }

        if ($sedangMencari) {
            $keyword = mb_strtoupper($search);
            $query->where(function ($subQuery) use ($keyword) {
                $subQuery->whereRaw('UPPER(p.reg_name) LIKE ?', ["%{$keyword}%"])
                    ->orWhereRaw('UPPER(r.reg_no) LIKE ?', ["%{$keyword}%"])
                    ->orWhereRaw('UPPER(r.vno_sep) LIKE ?', ["%{$keyword}%"]);
            });
        }

        $paginator = $query->orderByRaw('case when r.ulangan_berjalan > 0 then 0 else 1 end')
            ->orderByRaw($bisaDiambil)
            ->orderBy('r.rj_no')
            ->paginate($this->itemsPerPage);

        return $this->lengkapiRincian($paginator);
    }

    /** Nama obat & riwayat pengambilan hanya dibaca untuk baris di halaman ini. */
    private function lengkapiRincian($paginator)
    {
        $rjNoHalaman = $paginator->getCollection()->pluck('rj_no')->all();

        $obatPerResep = DB::table('rstxn_rjobats as o')
            ->join('immst_products as pr', 'pr.product_id', '=', 'o.product_id')
            ->whereIn('o.rj_no', $rjNoHalaman)
            ->where('o.status_iter', 'Y')
            ->where('o.iter_qty', '>', 0)
            ->orderBy('o.rjobat_dtl')
            ->get(['o.rj_no', 'pr.product_name', 'o.iter_qty'])
            ->groupBy('rj_no');

        $ulanganPerResep = DB::table('rstxn_rjhdrs')
            ->whereIn('rj_no_iter_asal', $rjNoHalaman)
            ->whereRaw("nvl(rj_status, 'A') <> 'F'")
            ->orderBy('rj_no')
            ->get(['rj_no', 'rj_no_iter_asal', 'rj_status', DB::raw("to_char(rj_date, 'dd/mm/yyyy') as tanggal_ambil")])
            ->groupBy('rj_no_iter_asal');

        $paginator->getCollection()->transform(function ($row) use ($obatPerResep, $ulanganPerResep) {
            $row->obat = $obatPerResep->get($row->rj_no, collect());
            // Yang masih antri belum tentu jadi diambil: ditampilkan terpisah, tidak ikut bernomor.
            [$row->ulangan, $row->ulangan_antri] = $ulanganPerResep->get($row->rj_no, collect())
                ->partition(fn($kunjungan) => $kunjungan->rj_status === 'L');

            // Hanya pemberitahuan: pengambilan tidak dikunci oleh jumlah iter.
            $jumlahObatHabis = $row->obat->filter(fn($obat) => (int) $obat->iter_qty <= (int) $row->jumlah_ulangan)->count();
            $row->pesan_iter_habis = match (true) {
                $jumlahObatHabis === 0 => null,
                $jumlahObatHabis < $row->obat->count() => 'Iter sebagian obat habis',
                default => 'Iter sudah habis',
            };

            $row->estimasi = ResepIter::estimasiPengambilan(
                $row->tanggal_ambil_terakhir,
                (int) $row->jumlah_ulangan,
                (int) $row->iter_terbanyak,
            );

            $selisihHari = (int) $row->selisih_hari;
            [$row->waktu_label, $row->waktu_variant] = match (true) {
                $selisihHari > 0 => ["Kurang {$selisihHari} hari", 'gray'],
                $selisihHari === 0 => ['Sudah waktunya', 'success'],
                default => ['Lewat ' . abs($selisihHari) . ' hari', 'warning'],
            };

            return $row;
        });

        return $paginator;
    }

    #[Computed]
    public function poliList()
    {
        return DB::query()
            ->fromSub($this->resepBerIter(), 'r')
            ->join('rsmst_polis as po', 'po.poli_id', '=', 'r.poli_id')
            ->distinct()
            ->orderBy('po.poli_desc')
            ->get(['po.poli_id', 'po.poli_desc']);
    }
};
?>

<div>
    <x-page-title
        title="Pasien Iter"
        subtitle="Resep iter rawat jalan beserta riwayat pengambilannya" />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-2 pb-6">

            @if (!$this->siap)
                <div class="p-6 mt-4 text-sm text-center border border-dashed border-gray-300 rounded-xl text-muted bg-canvas dark:border-gray-600 dark:bg-gray-900 dark:text-gray-400">
                    Daftar Pasien Iter belum bisa dipakai di server ini: kolom resep asal belum dibuat.
                    Hubungi bagian IT untuk menjalankan berkas
                    <span class="font-mono">2026_12_17_alter_rstxn_rjhdrs_add_rj_no_iter_asal.sql</span>.
                </div>
            @else
                {{-- TOOLBAR --}}
                <div class="sticky z-30 px-4 py-2.5 bg-surface-soft border-b border-hairline top-20 dark:bg-gray-900 dark:border-gray-700">
                    <div class="flex flex-wrap items-end gap-3" wire:key="{{ $this->renderKey('pasien-iter-toolbar', []) }}">

                        {{-- PENCARIAN --}}
                        <div class="w-full sm:flex-1">
                            <x-input-label value="Pencarian" class="sr-only" />
                            <div class="relative mt-1">
                                <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                                    <x-ikon nama="cari" class="text-muted" />
                                </div>
                                <x-text-input wire:model.live.debounce.300ms="searchKeyword" class="block w-full pl-10"
                                    placeholder="Cari No RM / Nama / No SEP..." />
                            </div>
                        </div>

                        {{-- ESTIMASI S.D. BULAN --}}
                        <div class="w-full sm:w-auto">
                            <x-input-label value="Estimasi s.d. Bulan" />
                            <div class="mt-1 sm:w-44">
                                <x-text-input type="text" wire:model.live.debounce.500ms="filterBulan" class="block w-full"
                                    placeholder="mm/yyyy" maxlength="7" />
                            </div>
                        </div>

                        {{-- POLI --}}
                        <div class="w-full sm:w-auto">
                            <x-input-label value="Poli" />
                            <div class="mt-1 sm:w-52">
                                <x-select-input wire:model.live="filterPoli" class="w-full">
                                    <option value="">Semua Poli</option>
                                    @foreach ($this->poliList as $poli)
                                        <option value="{{ $poli->poli_id }}">{{ $poli->poli_desc }}</option>
                                    @endforeach
                                </x-select-input>
                            </div>
                        </div>

                        {{-- MASA AKTIF RESEP --}}
                        <div class="w-full sm:w-auto">
                            <x-input-label value="Masa Aktif" />
                            <div class="mt-1 sm:w-40">
                                <x-select-input wire:model.live="filterMasaAktif" class="w-full">
                                    <option value="aktif">Masih aktif</option>
                                    <option value="lewat">Sudah lewat</option>
                                    <option value="">Semua</option>
                                </x-select-input>
                            </div>
                        </div>

                        {{-- RIWAYAT PENGAMBILAN --}}
                        <div class="w-full sm:w-auto">
                            <x-input-label value="Pengambilan" />
                            <div class="mt-1 sm:w-40">
                                <x-select-input wire:model.live="filterRiwayat" class="w-full">
                                    <option value="">Semua</option>
                                    <option value="belum">Belum pernah</option>
                                    <option value="sudah">Sudah pernah</option>
                                </x-select-input>
                            </div>
                        </div>

                        {{-- PER HALAMAN --}}
                        <div class="w-full sm:w-auto">
                            <x-input-label value="Per Halaman" />
                            <div class="mt-1 sm:w-24">
                                <x-select-input wire:model.live="itemsPerPage" class="w-full">
                                    <option value="10">10</option>
                                    <option value="20">20</option>
                                    <option value="50">50</option>
                                </x-select-input>
                            </div>
                        </div>

                        <x-toolbar-refresh-reset class="ml-auto" />
                    </div>
                </div>

                {{-- TABEL --}}
                <div class="flex flex-col flex-1 min-h-0 mt-4 bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                    <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                        <table class="min-w-full text-base -mt-2 border-separate border-spacing-y-2">
                            <thead class="sticky top-0 z-10 [&_th]:bg-surface-card dark:[&_th]:bg-gray-800">
                                <tr class="text-sm font-semibold tracking-wide text-left text-muted uppercase dark:text-gray-300">
                                    <th class="px-4 py-3">Pasien</th>
                                    <th class="px-4 py-3">Poli / Dokter</th>
                                    <th class="px-4 py-3">Resep Asal</th>
                                    <th class="px-4 py-3">Riwayat Pengambilan</th>
                                    <th class="px-4 py-3">Masa Aktif</th>
                                    <th class="px-4 py-3 text-center">Aksi</th>
                                </tr>
                            </thead>

                            <tbody>
                                @forelse ($this->rows as $row)
                                    <tr wire:key="pasien-iter-rj-row-{{ $row->rj_no }}"
                                        class="transition bg-canvas dark:bg-gray-900 hover:shadow-md hover:bg-surface-soft dark:hover:bg-gray-800 rounded-2xl shadow-sm ring-1 ring-hairline dark:ring-gray-700">

                                        {{-- PASIEN --}}
                                        <td class="px-4 py-4 align-top">
                                            <x-list.identitas-pasien class="min-w-0" :regNo="$row->reg_no"
                                                :nama="$row->reg_name" :sex="$row->sex" :tglLahir="$row->birth_date"
                                                :alamat="$row->address" :collapseUmur="false" />
                                        </td>

                                        {{-- POLI / DOKTER --}}
                                        <td class="px-4 py-4 space-y-1 align-top">
                                            <div class="text-sm font-semibold text-success dark:text-success">{{ $row->poli_desc ?? '-' }}</div>
                                            <div class="text-sm text-body dark:text-gray-300">{{ $row->dr_name ?? '-' }}</div>
                                            <x-list.sep-spri :sep="$row->vno_sep" />
                                        </td>

                                        {{-- RESEP ASAL --}}
                                        <td class="px-4 py-4 space-y-1 align-top">
                                            <div class="text-sm font-semibold text-ink dark:text-gray-100">{{ $row->tanggal_resep }}</div>
                                            <ul class="space-y-0.5 text-sm text-body dark:text-gray-300">
                                                @foreach ($row->obat as $obat)
                                                    <li>{{ $obat->product_name }} <span class="text-muted dark:text-gray-400">(iter {{ (int) $obat->iter_qty }}x)</span></li>
                                                @endforeach
                                            </ul>
                                            <div class="text-sm text-muted dark:text-gray-400">No RJ: {{ $row->rj_no }}</div>
                                        </td>

                                        {{-- RIWAYAT PENGAMBILAN --}}
                                        <td class="px-4 py-4 space-y-1 align-top">
                                            <x-badge :variant="(int) $row->jumlah_ulangan > 0 ? 'brand' : 'gray'" class="whitespace-nowrap">
                                                {{ (int) $row->jumlah_ulangan > 0 ? 'Sudah diambil ' . (int) $row->jumlah_ulangan . ' kali' : 'Belum pernah diambil' }}
                                            </x-badge>
                                            @if ($row->pesan_iter_habis)
                                                <x-badge variant="warning" class="whitespace-nowrap">{{ $row->pesan_iter_habis }}</x-badge>
                                            @endif
                                            @foreach ($row->ulangan as $kunjunganUlangan)
                                                <div class="text-sm whitespace-nowrap text-body dark:text-gray-300">
                                                    Iter ke-{{ $loop->iteration }}: {{ $kunjunganUlangan->tanggal_ambil }}
                                                </div>
                                            @endforeach
                                            @foreach ($row->ulangan_antri as $kunjunganAntri)
                                                <div class="text-sm font-semibold whitespace-nowrap text-warning-deep dark:text-amber-300">
                                                    Antri: {{ $kunjunganAntri->tanggal_ambil }} (belum dihitung)
                                                </div>
                                            @endforeach
                                        </td>

                                        {{-- MASA AKTIF & ESTIMASI TIAP ITER --}}
                                        <td class="px-4 py-4 space-y-1 align-top">
                                            <div class="text-sm font-semibold whitespace-nowrap text-ink dark:text-gray-100">s.d. {{ $row->tanggal_aktif_sampai }}</div>
                                            @if ((int) $row->masa_aktif_lewat === 1)
                                                <x-badge variant="warning" class="whitespace-nowrap">Masa iter sudah lewat</x-badge>
                                            @endif
                                            @foreach ($row->estimasi as $iterKe => $tanggalEstimasi)
                                                <div class="text-sm whitespace-nowrap text-body dark:text-gray-300">
                                                    Estimasi iter ke-{{ $iterKe }}: {{ $tanggalEstimasi }}
                                                    @if ($loop->first)
                                                        <x-badge :variant="$row->waktu_variant">{{ $row->waktu_label }}</x-badge>
                                                    @endif
                                                </div>
                                            @endforeach
                                        </td>

                                        {{-- AKSI --}}
                                        <td class="px-4 py-4 align-top">
                                            @can('rj.pasien-iter.tambah')
                                                <x-primary-button type="button" wire:click="openSalin({{ $row->rj_no }})"
                                                    wire:loading.attr="disabled" wire:target="openSalin({{ $row->rj_no }})"
                                                    class="justify-center w-full gap-1 whitespace-nowrap">
                                                    <x-ikon nama="salin" />
                                                    Salin
                                                </x-primary-button>
                                            @endcan
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="6" class="px-6 py-16 text-center text-muted dark:text-gray-400">
                                            Tidak ada pasien iter untuk pilihan ini.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    <div class="sticky bottom-0 z-10 px-4 py-4 bg-canvas border-t border-hairline rounded-b-2xl dark:bg-gray-900 dark:border-gray-700">
                        {{ $this->rows->links() }}
                    </div>
                </div>
            @endif
        </div>

        @if ($this->siap)
            @can('rj.pasien-iter.tambah')
                <livewire:pages::transaksi.rj.pasien-iter-rj.pasien-iter-rj-actions wire:key="pasien-iter-rj-actions" />
            @endcan
            <livewire:pages::transaksi.rj.emr-rj.log-aktivitas.log-aktivitas-rj wire:key="pasien-iter-log-aktivitas-rj" />
            <livewire:pages::transaksi.rj.administrasi-rj.administrasi-rj wire:key="pasien-iter-administrasi-rj" />
        @endif
    </div>
</div>
