<?php

use Livewire\Component;
use Livewire\WithPagination;
use Livewire\Attributes\Url;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use App\Jobs\SatuSehat\KirimLangkahRj;
use App\Services\SatuSehat\StatusKirimSatuSehat;
use Carbon\Carbon;

/*
 * STATUS KIRIM SATUSEHAT — tab di Monitoring Pengiriman SATUSEHAT.
 * Membaca RSTXN_SATUSEHAT_KIRIMS (DDL docs/ddl-satusehat-kirim.sql): hasil terakhir tiap langkah tiap
 * kunjungan, ditulis oleh layanan kirim (tombol modal + worker antrean). Daftar kerja kirim MANUAL
 * (keputusan user 2026-12-19: gagal data & surat hilang ditutup lewat tombol, tanpa penyapu terjadwal).
 * Tombol Kirim memanggil layanan yang SAMA dengan tombol di modal SATUSEHAT RJ.
 */
new class extends Component {
    use WithPagination;

    /** perlu (GAGAL + MENUNGGU) | GAGAL | MENUNGGU | BERHASIL | semua */
    #[Url(as: 'status', history: true)]
    public string $filterStatus = 'perlu';

    #[Url(as: 'q', history: true)]
    public string $searchKeyword = '';

    #[Url(as: 'from', history: true)]
    public string $dateFrom = '';

    #[Url(as: 'to', history: true)]
    public string $dateTo = '';

    public int $itemsPerPage = 25;

    private const FILTER_STATUS = ['perlu', 'GAGAL', 'MENUNGGU', 'BERHASIL', 'semua'];

    public function mount(): void
    {
        if (empty($this->dateFrom)) {
            $this->dateFrom = now()->subDays(6)->format('d/m/Y');
        }
        if (empty($this->dateTo)) {
            $this->dateTo = now()->format('d/m/Y');
        }
    }

    public function updating($name): void
    {
        if (in_array($name, ['filterStatus', 'searchKeyword', 'dateFrom', 'dateTo', 'itemsPerPage'], true)) {
            $this->resetPage();
        }
    }

    public function resetFilters(): void
    {
        $this->reset(['searchKeyword']);
        $this->filterStatus = 'perlu';
        $this->dateFrom = now()->subDays(6)->format('d/m/Y');
        $this->dateTo = now()->format('d/m/Y');
        $this->resetPage();
    }

    /** Isian dd/mm/yyyy → Carbon; tak valid / setengah diketik → hari ini. */
    private function tanggalQuery(string $isian): Carbon
    {
        $isian = trim($isian);
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $isian, $bagian) && checkdate((int) $bagian[2], (int) $bagian[1], (int) $bagian[3])) {
            return Carbon::create((int) $bagian[3], (int) $bagian[2], (int) $bagian[1])->startOfDay();
        }
        return now()->startOfDay();
    }

    private function tabelTerpasang(): bool
    {
        try {
            return (int) DB::selectOne("SELECT COUNT(*) AS jumlah FROM user_tables WHERE table_name = 'RSTXN_SATUSEHAT_KIRIMS'")->jumlah > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Kirim ulang satu langkah — jalur sama dengan tombol modal (layanan + kunci + status). */
    public function kirimUlang(string $jalur, int $noKunjungan, string $langkah): void
    {
        if ($jalur !== 'RJ') {
            $this->dispatch('toast', type: 'error', message: "Jalur {$jalur} belum didukung kirim dari halaman ini.");
            return;
        }
        if (!Gate::allows('rj.satusehat.kirim')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak punya hak Kirim SATUSEHAT Rawat Jalan.');
            return;
        }
        $definisi = KirimLangkahRj::LANGKAH[$langkah] ?? null;
        if ($definisi === null) {
            $this->dispatch('toast', type: 'error', message: "Langkah '{$langkah}' tidak dikenal.");
            return;
        }

        $hasil = app($definisi['kelas'])->{$definisi['method']}((string) $noKunjungan);
        $this->dispatch('toast', type: $hasil->tipe, message: "RJ {$noKunjungan} · {$langkah}: {$hasil->pesan}");
    }

    public function with(): array
    {
        if (!$this->tabelTerpasang()) {
            return ['tabelAda' => false, 'rows' => collect(), 'rekap' => []];
        }

        $dari = $this->tanggalQuery($this->dateFrom);
        $sampai = $this->tanggalQuery($this->dateTo)->addDay();

        $dasar = DB::table(StatusKirimSatuSehat::TABEL . ' as sk')
            ->where('sk.waktu_terakhir', '>=', $dari)
            ->where('sk.waktu_terakhir', '<', $sampai);

        // Rekap per status (mengabaikan filter status & pencarian) untuk pil ringkasan.
        $rekap = (clone $dasar)
            ->selectRaw('sk.status, sk.jenis_gagal, COUNT(*) AS jumlah')
            ->groupBy('sk.status', 'sk.jenis_gagal')
            ->get()
            ->reduce(function (array $hitung, $row) {
                $kunci = $row->status === StatusKirimSatuSehat::GAGAL ? 'GAGAL_' . ($row->jenis_gagal ?: 'DATA') : $row->status;
                $hitung[$kunci] = ($hitung[$kunci] ?? 0) + (int) $row->jumlah;
                return $hitung;
            }, []);

        $query = (clone $dasar)
            ->leftJoin('rstxn_rjhdrs as rh', function ($join) {
                // Konstanta di JOIN ditulis literal, bukan binding (yajra menyusun ulang urutan join).
                $join->on('rh.rj_no', '=', 'sk.no_kunjungan')->on('sk.jalur', '=', DB::raw("'RJ'"));
            })
            ->leftJoin('rsmst_pasiens as ps', 'ps.reg_no', '=', 'rh.reg_no')
            ->leftJoin('rsmst_polis as pl', 'pl.poli_id', '=', 'rh.poli_id')
            ->select(
                'sk.jalur', 'sk.no_kunjungan', 'sk.langkah', 'sk.status', 'sk.jenis_gagal', 'sk.pesan',
                'sk.percobaan', 'sk.sumber', 'sk.user_name',
                DB::raw("to_char(sk.waktu_terakhir, 'DD/MM/YYYY HH24:MI') as waktu_terakhir_str"),
                DB::raw("to_char(sk.ulang_berikut, 'DD/MM HH24:MI') as ulang_berikut_str"),
                DB::raw("to_char(rh.rj_date, 'DD/MM/YYYY HH24:MI') as tgl_kunjungan_str"),
                'rh.reg_no', 'ps.reg_name', 'ps.patient_uuid', 'pl.poli_desc',
            );

        $filterStatus = in_array($this->filterStatus, self::FILTER_STATUS, true) ? $this->filterStatus : 'perlu';
        if ($filterStatus === 'perlu') {
            $query->whereIn('sk.status', [StatusKirimSatuSehat::GAGAL, StatusKirimSatuSehat::MENUNGGU]);
        }
        if (in_array($filterStatus, [StatusKirimSatuSehat::GAGAL, StatusKirimSatuSehat::MENUNGGU, StatusKirimSatuSehat::BERHASIL], true)) {
            $query->where('sk.status', $filterStatus);
        }

        if (filled(trim($this->searchKeyword))) {
            $keyword = '%' . mb_strtoupper(trim($this->searchKeyword)) . '%';
            $query->where(function ($subQuery) use ($keyword) {
                $subQuery->whereRaw('UPPER(ps.reg_name) LIKE ?', [$keyword])
                    ->orWhereRaw('UPPER(rh.reg_no) LIKE ?', [$keyword])
                    ->orWhereRaw('TO_CHAR(sk.no_kunjungan) LIKE ?', [$keyword])
                    ->orWhereRaw('UPPER(sk.pesan) LIKE ?', [$keyword]);
            });
        }

        return [
            'tabelAda' => true,
            'rows' => $query->orderByDesc('sk.waktu_terakhir')->paginate($this->itemsPerPage),
            'rekap' => $rekap,
        ];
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
                        <option value="BERHASIL">Berhasil</option>
                        <option value="semua">Semua</option>
                    </x-select-input>
                </div>

                @foreach ([['dateFrom', 'Dari Tgl'], ['dateTo', 'Sampai Tgl']] as [$properti, $label])
                    <div class="w-full sm:w-auto">
                        <x-input-label :value="$label" />
                        <div class="relative mt-1">
                            <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                                <svg class="w-4 h-4 text-body" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                </svg>
                            </div>
                            <x-text-input type="text" wire:model.live="{{ $properti }}" placeholder="dd/mm/yyyy" class="block w-full pl-10 sm:w-40" />
                        </div>
                    </div>
                @endforeach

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
                    ['MENUNGGU', 'Menunggu ulang', 'info'],
                    ['BERHASIL', 'Berhasil', 'success'],
                ] as [$kunci, $label, $varian])
                    <x-badge :variant="$varian">{{ $label }} <span class="ml-1 font-bold">{{ number_format($rekap[$kunci] ?? 0) }}</span></x-badge>
                @endforeach
                <span class="text-xs text-muted dark:text-gray-400">
                    Gagal data tidak dicoba ulang otomatis: betulkan datanya (IHS pasien/dokter/poli di master) lalu klik Kirim.
                    Menunggu = antrean mencoba lagi sendiri.
                </span>
            </div>
        </div>

        {{-- TABLE WRAPPER — pola Pelayanan RJ: kartu tinggi penuh, thead menempel, baris kartu --}}
        <div class="flex flex-col flex-1 min-h-0 mt-4 border shadow-sm bg-canvas border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
            <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                <table class="w-full min-w-[1100px] text-base -mt-3 border-separate border-spacing-y-3 table-fixed">
                    <thead class="sticky top-0 z-10 [&_th]:bg-surface-card dark:[&_th]:bg-gray-800">
                        <tr class="text-sm font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                            <th class="px-6 py-3 w-[15%]">Kunjungan</th>
                            <th class="px-6 py-3 w-[19%]">Pasien</th>
                            <th class="px-6 py-3 w-[11%]">Langkah</th>
                            <th class="px-6 py-3 w-[31%]">Status / Pesan</th>
                            <th class="px-6 py-3 w-[14%]">Kirim Terakhir</th>
                            <th class="px-6 py-3 w-[10%] text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rows as $row)
                            <tr wire:key="status-kirim-{{ $row->jalur }}-{{ $row->no_kunjungan }}-{{ $row->langkah }}"
                                class="transition shadow-sm rounded-2xl ring-1 ring-hairline bg-canvas hover:shadow-lg hover:bg-surface-soft dark:ring-gray-700 dark:bg-gray-900 dark:hover:bg-gray-800">
                                <td class="px-6 py-4 align-top">
                                    <div class="font-mono text-sm text-ink dark:text-gray-100">{{ $row->jalur }} {{ $row->no_kunjungan }}</div>
                                    <div class="font-mono text-sm text-muted dark:text-gray-400">{{ $row->tgl_kunjungan_str ?? '-' }}</div>
                                    <div class="text-sm text-muted dark:text-gray-400">{{ $row->poli_desc ?? '' }}</div>
                                </td>
                                <td class="px-6 py-4 align-top">
                                    <div class="font-semibold text-brand-green dark:text-brand-lime">{{ $row->reg_name ?? '-' }}</div>
                                    <div class="font-mono text-sm text-muted dark:text-gray-400">{{ $row->reg_no ?? '-' }}</div>
                                    @if (blank($row->patient_uuid))
                                        <x-badge variant="danger" class="mt-1">IHS pasien kosong</x-badge>
                                    @endif
                                </td>
                                <td class="px-6 py-4 font-mono text-sm align-top text-ink dark:text-gray-100">{{ $row->langkah }}</td>
                                <td class="px-6 py-4 align-top">
                                    @if ($row->status === 'BERHASIL')
                                        <x-badge variant="success">Berhasil</x-badge>
                                    @elseif ($row->status === 'MENUNGGU')
                                        <x-badge variant="info">Menunggu ulang {{ $row->ulang_berikut_str }}</x-badge>
                                    @elseif ($row->jenis_gagal === 'SEMENTARA')
                                        <x-badge variant="warning">Gagal sementara</x-badge>
                                    @else
                                        <x-badge variant="danger">Gagal data</x-badge>
                                    @endif
                                    <div class="mt-1 text-sm break-words text-body dark:text-gray-300">{{ $row->pesan }}</div>
                                </td>
                                <td class="px-6 py-4 align-top">
                                    <div class="font-mono text-sm text-muted dark:text-gray-400">{{ $row->waktu_terakhir_str }}</div>
                                    <div class="text-sm text-muted dark:text-gray-400">
                                        {{ $row->sumber === 'MANUAL' ? 'Manual' . (filled($row->user_name) ? ' · ' . $row->user_name : '') : 'Otomatis' }}
                                    </div>
                                    <div class="text-sm text-muted dark:text-gray-400">{{ (int) $row->percobaan }}× tercatat</div>
                                </td>
                                <td class="px-6 py-4 text-center align-top">
                                    @if ($row->status !== 'BERHASIL' && $row->jalur === 'RJ')
                                        @can('rj.satusehat.kirim')
                                            <x-primary-button type="button" class="!bg-teal-600 hover:!bg-teal-700"
                                                wire:click="kirimUlang('{{ $row->jalur }}', {{ (int) $row->no_kunjungan }}, '{{ $row->langkah }}')"
                                                wire:loading.attr="disabled" wire:target="kirimUlang">
                                                <x-ikon nama="kirim" /> Kirim
                                            </x-primary-button>
                                        @endcan
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <x-baris-kosong :kolom="6" pesan="Tidak ada catatan kirim pada filter ini." />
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
