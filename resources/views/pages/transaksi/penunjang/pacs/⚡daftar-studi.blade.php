<?php

use App\Support\Pacs\BerkasAlat;
use App\Support\Pacs\FilterPeriode;
use App\Support\Pacs\StudiService;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/* Arsip semua gambar di Orthanc, termasuk yang tidak punya order. Tampilan sama dengan PACS - Worklist. */
new class extends Component {
    use FilterPeriode, WithPagination;

    public const MODE_AWAL = 'bulanan';

    public const STATUS_ROUTER = [
        'B' => 'Belum dikirim',
        'T' => 'Belum masuk SATUSEHAT',
        'S' => 'Masuk SATUSEHAT',
        'G' => 'Gagal kirim',
    ];

    #[Url(as: 'q', except: '')]
    public string $searchKeyword = '';

    #[Url(as: 'router', except: '')]
    public string $filterRouter = '';

    public int $itemsPerPage = 10;

    public function updated($properti): void
    {
        if (in_array($properti, ['searchKeyword', 'filterMode', 'filterBulan', 'filterTanggal', 'filterRouter', 'itemsPerPage'], true)) {
            $this->resetPage();
        }
    }

    public function resetFilters(): void
    {
        $this->reset('searchKeyword', 'filterRouter', 'itemsPerPage');
        $this->resetPeriode();
        $this->resetPage();
    }

    #[Computed]
    public function tabelAda(): bool
    {
        return StudiService::tabelTersedia();
    }

    /** PDF alat FTP yang menunggu nomor dari petugas. */
    #[Computed]
    public function jumlahBelumCocok(): int
    {
        return BerkasAlat::siap() ? DB::table('rstxn_pacs_berkas')->where('status', BerkasAlat::BELUM_COCOK)->count() : 0;
    }

    /** Berkas dicocokkan / diabaikan di modal → jumlah & daftar studi ikut baru. */
    #[On('pacs.berkas-belum-cocok.berubah')]
    public function segarkanBerkas(): void
    {
        unset($this->jumlahBelumCocok, $this->rows);
    }

    #[Computed]
    public function rows()
    {
        $keyword = mb_strtoupper(trim($this->searchKeyword));
        $periode = $this->periode();
        $semua = $this->filterMode === 'semua';

        // Tanggal belum lengkap diketik → kosong, bukan diam-diam menampilkan waktu lain.
        if (!$this->tabelAda || (!$semua && !$periode)) {
            return new LengthAwarePaginator([], 0, 10);
        }

        return DB::table('rstxn_pacs_studis')
            ->when($keyword !== '', fn($query) => $query->where(fn($query) => $query
                ->whereRaw('UPPER(reg_name) LIKE ?', ["%{$keyword}%"])
                ->orWhereRaw('UPPER(reg_no) LIKE ?', ["%{$keyword}%"])
                ->orWhereRaw('UPPER(accession_no) LIKE ?', ["%{$keyword}%"])))
            ->when(!$semua, fn($query) => $query->where('studi_date', '>=', $periode[0])->where('studi_date', '<', $periode[1]))
            ->when(in_array($this->filterRouter, ['B', 'G'], true), fn($query) => $query->where('router_status', $this->filterRouter))
            ->when($this->filterRouter === 'T', fn($query) => $query->where('router_status', 'T')->whereNull('satusehat_date'))
            ->when($this->filterRouter === 'S', fn($query) => $query->where('router_status', 'T')->whereNotNull('satusehat_date'))
            ->orderByRaw('studi_date DESC NULLS LAST, study_uid')
            ->paginate(min(max($this->itemsPerPage, 5), 100));
    }

    #[Authorize('penunjang.pacs.studi.sinkron')]
    public function sinkron(StudiService $service): void
    {
        try {
            $hasil = $service->sinkron();
            $this->dispatch('toast', type: 'success', message: "Sinkron selesai: {$hasil['baru']} studi baru, {$hasil['diperbarui']} diperbarui.");
        } catch (\Throwable $e) {
            report($e);
            $this->dispatch('toast', type: 'error', message: 'Orthanc tidak bisa dihubungi. Periksa di Sistem > Pengaturan Integrasi.');
        }
    }

    #[Authorize('penunjang.pacs.studi.kirim')]
    public function kirimRouter(string $studyUid, StudiService $service): void
    {
        $this->laporKirim($service->kirimKeRouter($studyUid, auth()->user()?->myuser_name));
    }

    #[Authorize('penunjang.pacs.studi.kirim')]
    public function kirimUlangRouter(string $studyUid, StudiService $service): void
    {
        $this->laporKirim($service->kirimKeRouter($studyUid, auth()->user()?->myuser_name, ulang: true));
    }

    #[Authorize('penunjang.pacs.studi.kirim')]
    public function cekSatuSehat(string $studyUid, StudiService $service): void
    {
        $hasil = $service->cekSatuSehat($studyUid);
        $this->dispatch('toast', type: $hasil['masuk'] ? 'success' : ($hasil['galat'] ? 'error' : 'info'), message: $hasil['pesan']);
    }

    private function laporKirim(array $hasil): void
    {
        $this->dispatch('toast', type: $hasil['berhasil'] ? 'success' : 'error', message: $hasil['pesan']);
    }

    /** Waktu dari Oracle (Y-m-d H:i:s) untuk ditampilkan; kosong → ''. */
    public function waktu(?string $nilai): string
    {
        return blank($nilai) ? '' : Carbon::parse($nilai)->format('d/m/Y H:i');
    }

    public function urlViewer(string $studyUid): string
    {
        return route('pacs.viewer', ['path' => 'viewer', 'StudyInstanceUIDs' => $studyUid]);
    }
};
?>

<div>
    <x-page-title title="PACS - Daftar Studi" subtitle="Arsip gambar radiologi: cari, lihat, dan kirim ke SATUSEHAT" />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-900">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-2 pb-6">

            @if (!$this->tabelAda)
                <div class="px-4 py-3 mb-3 text-sm border rounded-lg bg-amber-50 border-amber-200 text-amber-800 dark:bg-amber-900/20 dark:border-amber-900/50 dark:text-amber-300">
                    <b>Tabel belum dibuat.</b> Jalankan <code>docs/ddl-pacs-studi.sql</code>.
                </div>
            @endif

            {{-- TOOLBAR --}}
            <div class="sticky z-30 px-4 pt-1 pb-2 bg-surface-soft border-b border-hairline top-16 dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-end gap-3">
                    <div class="w-full sm:flex-1 sm:min-w-[12rem]">
                        <x-input-label for="searchKeyword" value="Pencarian" class="sr-only" />
                        <x-text-input id="searchKeyword" type="text" wire:model.live.debounce.300ms="searchKeyword" class="block w-full mt-1"
                            placeholder="Cari nama, No. RM, atau Accession No..." />
                    </div>
                    <x-filter-periode :mode="$filterMode" labelBulan="Bulan Foto" labelTanggal="Tanggal Foto" semua />
                    <div class="w-full sm:w-auto">
                        <x-input-label for="filterRouter" value="Status kirim" />
                        <x-select-input id="filterRouter" wire:model.live="filterRouter" class="w-full mt-1 sm:w-48">
                            <option value="">Semua</option>
                            @foreach ($this::STATUS_ROUTER as $kode => $label)
                                <option value="{{ $kode }}">{{ $label }}</option>
                            @endforeach
                        </x-select-input>
                    </div>

                    <div class="flex items-center gap-2 ml-auto">
                        @can('penunjang.pacs.studi.sinkron')
                            @if (BerkasAlat::aktif() || $this->jumlahBelumCocok > 0)
                                <x-outline-button type="button" wire:click="$dispatch('pacs.berkas-belum-cocok.open')"
                                    title="PDF dari alat FTP yang nomornya tidak terbaca">
                                    Berkas Belum Cocok
                                    <x-badge :variant="$this->jumlahBelumCocok > 0 ? 'warning' : 'gray'">{{ $this->jumlahBelumCocok }}</x-badge>
                                </x-outline-button>
                            @endif
                            <x-primary-button type="button" wire:click="sinkron" wire:loading.attr="disabled" wire:target="sinkron"
                                title="Ambil daftar gambar terbaru dari Orthanc">
                                <x-ikon nama="proses" wire:loading.class="animate-spin" wire:target="sinkron" /> Sinkron
                            </x-primary-button>
                        @endcan
                        <x-toolbar-refresh-reset :label="null" />
                        <div class="w-20">
                            <x-select-input wire:model.live="itemsPerPage" class="text-sm" title="Per halaman">
                                @foreach ([5, 10, 20, 50, 100] as $jumlah)
                                    <option value="{{ $jumlah }}">{{ $jumlah }}</option>
                                @endforeach
                            </x-select-input>
                        </div>
                    </div>
                </div>
            </div>

            {{-- DAFTAR --}}
            <div class="mt-4 flex flex-col flex-1 min-h-0 bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                    <table class="w-full min-w-[1200px] break-words text-base -mt-3 border-separate border-spacing-y-3 table-fixed">
                        <thead class="sticky top-0 z-10 [&_th]:bg-surface-card dark:[&_th]:bg-gray-800">
                            <tr class="text-sm font-semibold tracking-wide text-left text-muted uppercase dark:text-gray-300">
                                <th class="px-6 py-3 w-[26%]">Pasien</th>
                                <th class="px-6 py-3 w-[24%]">Pemeriksaan</th>
                                <th class="px-6 py-3 w-[14%]">Status</th>
                                <th class="px-6 py-3 w-[19%]">Perjalanan Gambar</th>
                                <th class="px-6 py-3 w-[17%]">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($this->rows as $row)
                                @php
                                    $status = StudiService::status($row);
                                    $terkirim = $row->router_status === 'T';
                                    $masuk = $terkirim && filled($row->satusehat_date);
                                    $tahapList = [
                                        ['Foto', $this->waktu($row->studi_date), 'bg-blue-500'],
                                        ['Kirim gambar', $terkirim ? $this->waktu($row->router_date) : '', 'bg-emerald-500'],
                                        ['Masuk SATUSEHAT', $masuk ? $this->waktu($row->satusehat_date) : '', 'bg-teal-500'],
                                    ];
                                @endphp
                                <tr wire:key="studi-row-{{ $row->study_uid }}"
                                    class="transition rounded-2xl shadow-sm ring-1 ring-hairline dark:ring-gray-700
                                    {{ $row->router_status === 'G'
                                        ? 'bg-error/5 dark:bg-red-900/10 hover:shadow-md hover:bg-error/10 dark:hover:bg-red-900/20 border-l-4 border-error'
                                        : ($masuk
                                            ? 'bg-emerald-50 dark:bg-emerald-900/10 hover:shadow-md hover:bg-brand-green/10 dark:hover:bg-emerald-900/20 border-l-4 border-emerald-500'
                                            : 'bg-canvas dark:bg-gray-900 hover:shadow-lg hover:bg-surface-soft dark:hover:bg-gray-800') }}">

                                    {{-- PASIEN: identitas yang tertulis di gambar, bukan dari master pasien --}}
                                    <td class="px-6 py-6 align-middle">
                                        <div class="flex items-center gap-4">
                                            <div class="flex flex-col items-center justify-center w-16 h-16 rounded-xl shrink-0 bg-brand-green/10 text-brand-green dark:bg-brand-lime/15 dark:text-brand-lime">
                                                <span class="text-2xl font-bold leading-none">{{ $this->rows->firstItem() + $loop->index }}</span>
                                                <span class="text-[9px] font-medium mt-0.5 text-center leading-tight">urutan</span>
                                            </div>
                                            <div class="leading-tight">
                                                <div class="text-base font-medium text-body dark:text-gray-300">{{ $row->reg_no ?? '-' }}</div>
                                                <div class="text-lg font-semibold text-brand dark:text-white">{{ $row->reg_name ?? '-' }}</div>
                                            </div>
                                        </div>
                                    </td>

                                    {{-- PEMERIKSAAN --}}
                                    <td class="px-6 py-6 space-y-1 align-middle">
                                        <div class="font-semibold leading-tight text-brand dark:text-emerald-400">{{ $row->studi_desc ?: '-' }}</div>
                                        <x-badge variant="info">{{ $row->modalitas ?? '?' }}</x-badge>
                                        <div class="text-xs leading-tight text-body dark:text-gray-300">
                                            Accession No: <span class="font-mono font-medium">{{ $row->accession_no ?: '-' }}</span>
                                        </div>
                                    </td>

                                    {{-- STATUS --}}
                                    <td class="px-6 py-6 space-y-2 align-middle" title="{{ $row->imagingstudy_id ? 'ImagingStudy ' . $row->imagingstudy_id : '' }}">
                                        <x-badge :variant="$status['variant']">{{ $status['label'] }}</x-badge>
                                        <div class="text-xs text-muted dark:text-gray-400">{{ $row->jml_gambar }} gambar</div>
                                    </td>

                                    {{-- PERJALANAN GAMBAR --}}
                                    <td class="px-6 py-6 align-middle">
                                        <div class="space-y-1 text-xs">
                                            @foreach ($tahapList as [$tahapLabel, $tahapWaktu, $tahapWarna])
                                                <div class="flex items-center gap-1.5">
                                                    <span class="w-2 h-2 rounded-full {{ $tahapWaktu !== '' ? $tahapWarna : 'bg-gray-300' }}"></span>
                                                    <span class="text-muted dark:text-gray-400">{{ $tahapLabel }}: <span class="font-medium">{{ $tahapWaktu ?: '—' }}</span></span>
                                                </div>
                                            @endforeach
                                        </div>
                                    </td>

                                    {{-- ACTION --}}
                                    <td class="px-6 py-6 align-middle">
                                        <div class="flex flex-col items-stretch w-36 gap-2">
                                            <a href="{{ $this->urlViewer($row->study_uid) }}" target="_blank" rel="noopener">
                                                <x-ghost-button type="button" class="w-full"><x-ikon nama="lihat" /> Lihat</x-ghost-button>
                                            </a>
                                            @can('penunjang.pacs.studi.kirim')
                                                @if ($row->router_status === 'T' && blank($row->satusehat_date))
                                                    <x-info-button type="button" class="w-full" wire:click="cekSatuSehat('{{ $row->study_uid }}')" title="Tanyakan ke SATUSEHAT apakah gambarnya sudah masuk"
                                                        wire:loading.attr="disabled" wire:target="cekSatuSehat('{{ $row->study_uid }}')">
                                                        <x-ikon nama="proses" /> Cek
                                                    </x-info-button>
                                                    <x-confirm-button variant="warning-soft" class="w-full" :action="'kirimUlangRouter(\'' . $row->study_uid . '\')'"
                                                        title="Kirim ulang gambar?"
                                                        message="Gambar ini sudah diterima DICOM Router. Kirim ulang hanya bila gambarnya ternyata tidak masuk ke SATUSEHAT."
                                                        confirmText="Kirim ulang">
                                                        <x-ikon nama="kirim" /> Kirim ulang
                                                    </x-confirm-button>
                                                @elseif ($row->router_status !== 'T')
                                                <span title="{{ blank($row->accession_no) ? 'Accession Number kosong, tidak bisa dikirim' : '' }}">
                                                    <x-outline-button type="button" class="w-full" wire:click="kirimRouter('{{ $row->study_uid }}')"
                                                        wire:loading.attr="disabled" wire:target="kirimRouter('{{ $row->study_uid }}')"
                                                        :disabled="blank($row->accession_no)">
                                                        <x-ikon nama="kirim" /> Kirim
                                                    </x-outline-button>
                                                </span>
                                                @endif
                                            @endcan
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <x-baris-kosong :kolom="5" pesan="Tidak ada gambar">Ganti bulan, tanggal, atau status di atas.</x-baris-kosong>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <div class="sticky bottom-0 z-10 px-4 py-3 border-t bg-canvas border-hairline rounded-b-2xl dark:bg-gray-900 dark:border-gray-700">
                    {{ $this->rows->links() }}
                </div>
            </div>
        </div>
    </div>

    @can('penunjang.pacs.studi.sinkron')
        <livewire:pages::transaksi.penunjang.pacs.berkas-belum-cocok wire:key="pacs-berkas-belum-cocok" />
    @endcan
</div>
