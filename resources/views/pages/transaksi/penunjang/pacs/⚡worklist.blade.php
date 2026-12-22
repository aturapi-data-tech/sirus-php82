<?php

use App\Support\Pacs\FilterPeriode;
use App\Support\Pacs\StudiService;
use App\Support\Pacs\WorklistAlat;
use App\Support\Pacs\WorklistService;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;

/* Worklist radiologi — tampilan mengikuti Pelayanan RJ (kartu per baris). Satu baris = satu order.
   Mengirim gambar memakai StudiService yang sama dengan PACS - Daftar Studi. */
new class extends Component {
    use FilterPeriode, WithPagination;

    public const MODE_AWAL = 'harian';

    public string $searchKeyword = '';
    public string $filterSumber = '';
    public string $filterTahap = '';
    public int $itemsPerPage = 10;

    public function updated($properti): void
    {
        if (in_array($properti, ['searchKeyword', 'filterMode', 'filterBulan', 'filterTanggal', 'filterSumber', 'filterTahap', 'itemsPerPage'], true)) {
            $this->resetPage();
        }
    }

    public function resetFilters(): void
    {
        $this->reset('searchKeyword', 'filterSumber', 'filterTahap', 'itemsPerPage');
        $this->resetPeriode();
        $this->resetPage();
    }

    #[Computed]
    public function tabelAda(): bool
    {
        return StudiService::tabelTersedia();
    }

    #[Computed]
    public function rows()
    {
        // Tanggal belum lengkap diketik → kosong, bukan diam-diam menampilkan waktu lain.
        $periode = $this->periode();
        if (!$this->tabelAda || !$periode) {
            return new LengthAwarePaginator([], 0, 10);
        }

        return app(WorklistService::class)->halaman($periode[0], $periode[1], $this->filterSumber, $this->filterTahap,
            $this->searchKeyword, min(max($this->itemsPerPage, 5), 100));
    }

    #[Authorize('penunjang.pacs.studi.sinkron')]
    public function sinkron(StudiService $service, WorklistAlat $worklistAlat): void
    {
        try {
            $hasil = $service->sinkron();
            $alat = WorklistAlat::aktif() ? ' ' . $worklistAlat->sinkron()['tampil'] . ' order tampil di layar alat.' : '';
            $this->dispatch('toast', type: 'success', message: "Sinkron selesai: {$hasil['baru']} studi baru, {$hasil['diperbarui']} diperbarui.{$alat}");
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
    public function waktu(?string $nilai, string $format = 'd/m/Y H:i'): string
    {
        return blank($nilai) ? '' : Carbon::parse($nilai)->format($format);
    }
};
?>

<div>
    <x-page-title title="PACS - Worklist" subtitle="Order radiologi: foto, kirim gambar ke SATUSEHAT, dan bacaan" />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-0 pb-6">

            {{-- TOOLBAR --}}
            <div class="sticky z-30 px-4 pt-1 pb-2 bg-surface-soft border-b border-hairline top-16 dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-end gap-3">
                    <div class="w-full sm:flex-1 sm:min-w-[12rem]">
                        <x-input-label for="searchKeyword" value="Pencarian" class="sr-only" />
                        <x-text-input id="searchKeyword" type="text" wire:model.live.debounce.300ms="searchKeyword" class="block w-full mt-1"
                            placeholder="Cari nama, No. RM, pemeriksaan, atau Accession No..." />
                    </div>
                    <x-filter-periode :mode="$filterMode" labelBulan="Bulan Order" labelTanggal="Tanggal Order" />
                    <div class="w-full sm:w-auto">
                        <x-input-label for="filterSumber" value="Asal" />
                        <x-select-input id="filterSumber" wire:model.live="filterSumber" class="w-full mt-1 sm:w-36">
                            <option value="">Semua</option>
                            <option value="RJ">Rawat Jalan</option>
                            <option value="UGD">UGD</option>
                            <option value="RI">Rawat Inap</option>
                        </x-select-input>
                    </div>
                    <div class="w-full sm:w-auto">
                        <x-input-label for="filterTahap" value="Tahap" />
                        <x-select-input id="filterTahap" wire:model.live="filterTahap" class="w-full mt-1 sm:w-48">
                            <option value="">Semua</option>
                            <option value="tunggu">Menunggu gambar</option>
                            <option value="kirim">Gambar belum dikirim</option>
                            <option value="satusehat">Belum masuk SATUSEHAT</option>
                            <option value="baca">Belum dibaca</option>
                            <option value="selesai">Selesai</option>
                        </x-select-input>
                    </div>

                    <div class="flex items-center gap-2 ml-auto">
                        @can('penunjang.pacs.studi.sinkron')
                            <x-primary-button type="button" wire:click="sinkron" wire:loading.attr="disabled" wire:target="sinkron"
                                title="Ambil daftar gambar terbaru dari Orthanc dan perbarui daftar di layar alat">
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

            @if (!$this->tabelAda)
                <div class="px-4 py-3 mt-3 text-sm border rounded-lg bg-amber-50 border-amber-200 text-amber-800 dark:bg-amber-900/20 dark:border-amber-900/50 dark:text-amber-300">
                    <b>Tabel belum dibuat.</b> Jalankan <code>docs/ddl-pacs-studi.sql</code>.
                </div>
            @endif

            {{-- DAFTAR --}}
            <div class="mt-4 flex flex-col flex-1 min-h-0 bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                    <table class="w-full min-w-[1200px] break-words text-base -mt-3 border-separate border-spacing-y-3 table-fixed">
                        <thead class="sticky top-0 z-10 [&_th]:bg-surface-card dark:[&_th]:bg-gray-800">
                            <tr class="text-sm font-semibold tracking-wide text-left text-muted uppercase dark:text-gray-300">
                                <th class="px-6 py-3 w-[26%]">Pasien</th>
                                <th class="px-6 py-3 w-[24%]">Pemeriksaan</th>
                                <th class="px-6 py-3 w-[14%]">Status</th>
                                <th class="px-6 py-3 w-[19%]">Perjalanan Order</th>
                                <th class="px-6 py-3 w-[17%]">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($this->rows as $row)
                                @php
                                    $studi = $row->studi;
                                    $terkirim = $studi && $studi->router_status === 'T';
                                    $masuk = $terkirim && filled($studi->satusehat_date);
                                    $sudahTtd = filled($row->dr_radiologi_id);
                                    $batal = $row->status_kunjungan === 'F';
                                    // Gambar harus milik pasien yang sama; beda No. RM = salah pilih/ketik di alat.
                                    $rmBeda = $studi && trim((string) $studi->reg_no) !== trim((string) $row->reg_no);
                                    [$statusLabel, $statusVarian] = match (true) {
                                        $batal => ['Batal', 'danger'],
                                        $rmBeda => ['Periksa No. RM', 'danger'],
                                        $studi && $studi->router_status === 'G' => ['Gagal kirim gambar', 'danger'],
                                        $masuk && $sudahTtd => ['Selesai', 'success'],
                                        $masuk => ['Menunggu bacaan', 'info'],
                                        $terkirim => array_values(StudiService::status($studi)),
                                        (bool) $studi => ['Gambar belum dikirim', 'warning'],
                                        default => ['Menunggu gambar', 'gray'],
                                    };
                                    $tahapList = [
                                        ['Order', $this->waktu($row->waktu_order), 'bg-amber-500'],
                                        ['Foto', $studi ? ($this->waktu($studi->studi_date) ?: 'Ada') : '', 'bg-blue-500'],
                                        ['Kirim gambar', $terkirim ? $this->waktu($studi->router_date) : '', 'bg-emerald-500'],
                                        ['Masuk SATUSEHAT', $masuk ? $this->waktu($studi->satusehat_date) : '', 'bg-teal-500'],
                                        ['Bacaan', $sudahTtd ? ($this->waktu($row->tgl_bacaan) ?: 'TTD-E') : '', 'bg-violet-500'],
                                    ];
                                @endphp
                                <tr wire:key="worklist-{{ $row->src }}-{{ $row->dtl_no }}"
                                    class="transition rounded-2xl shadow-sm ring-1 ring-hairline dark:ring-gray-700
                                    {{ $batal || $rmBeda
                                        ? 'bg-error/5 dark:bg-red-900/10 hover:shadow-md hover:bg-error/10 dark:hover:bg-red-900/20 border-l-4 border-error'
                                        : ($masuk && $sudahTtd
                                            ? 'bg-emerald-50 dark:bg-emerald-900/10 hover:shadow-md hover:bg-brand-green/10 dark:hover:bg-emerald-900/20 border-l-4 border-emerald-500'
                                            : 'bg-canvas dark:bg-gray-900 hover:shadow-lg hover:bg-surface-soft dark:hover:bg-gray-800') }}">

                                    {{-- PASIEN --}}
                                    <td class="px-6 py-6 align-middle">
                                        <div class="flex items-center gap-4">
                                            <div class="flex flex-col items-center justify-center w-16 h-16 rounded-xl shrink-0 bg-brand-green/10 text-brand-green dark:bg-brand-lime/15 dark:text-brand-lime">
                                                <span class="text-2xl font-bold leading-none">{{ $this->rows->firstItem() + $loop->index }}</span>
                                                <span class="text-[9px] font-medium mt-0.5 text-center leading-tight">urutan</span>
                                            </div>
                                            <x-list.identitas-pasien :regNo="$row->reg_no" :nama="$row->reg_name" :sex="$row->sex"
                                                :tglLahir="$this->waktu($row->birth_date, 'd/m/Y')" :alamat="$row->address" />
                                        </div>
                                    </td>

                                    {{-- PEMERIKSAAN --}}
                                    <td class="px-6 py-6 space-y-1 align-middle">
                                        <div class="font-semibold leading-tight text-brand dark:text-emerald-400">{{ $row->rad_desc }}</div>
                                        <div class="text-sm leading-tight text-muted dark:text-gray-400">{{ $row->dr_pengirim ?: '-' }}</div>
                                        <div class="flex flex-wrap gap-2">
                                            <x-badge :variant="['RJ' => 'info', 'UGD' => 'danger', 'RI' => 'purple'][$row->src]">{{ ['RJ' => 'Rawat Jalan', 'UGD' => 'UGD', 'RI' => 'Rawat Inap'][$row->src] }}</x-badge>
                                            @if ($row->cito_status === '1')
                                                <x-badge variant="danger" title="Dahulukan pemeriksaan ini">CITO</x-badge>
                                            @endif
                                        </div>
                                        <div class="text-xs leading-tight text-body dark:text-gray-300">
                                            Accession No: <span class="font-mono font-medium">{{ $row->radnum_no ?: '-' }}</span>
                                        </div>
                                        @if (filled($row->klinis_desc))
                                            <div class="text-xs leading-tight text-body dark:text-gray-300">Klinis: <span class="font-medium">{{ $row->klinis_desc }}</span></div>
                                        @endif
                                    </td>

                                    {{-- STATUS --}}
                                    <td class="px-6 py-6 space-y-2 align-middle">
                                        <x-badge :variant="$statusVarian">{{ $statusLabel }}</x-badge>
                                        <div class="text-xs text-muted dark:text-gray-400">
                                            Order SATUSEHAT:
                                            <span class="font-medium {{ $row->satusehat ? 'text-success' : 'text-warning' }}">{{ $row->satusehat ? 'Terkirim' : 'Belum' }}</span>
                                        </div>
                                        @if ($studi)
                                            <div class="text-xs text-muted dark:text-gray-400">
                                                {{ $studi->modalitas ?? '?' }}, {{ $studi->jml_gambar }} gambar{{ $row->jml_studi > 1 ? " ({$row->jml_studi} kali foto)" : '' }}
                                            </div>
                                        @endif
                                        @if ($rmBeda)
                                            <div class="px-2 py-1 text-xs rounded-lg text-error bg-error/10">No. RM di gambar: {{ $studi->reg_no ?: 'kosong' }}</div>
                                        @elseif ($row->acsn === '')
                                            <div class="px-2 py-1 text-xs rounded-lg text-warning bg-warning/10">Nomor format lama, tidak bisa dicocokkan dengan gambar</div>
                                        @endif
                                    </td>

                                    {{-- PERJALANAN ORDER --}}
                                    <td class="px-6 py-6 align-middle">
                                        <div class="space-y-1 text-xs">
                                            @foreach ($tahapList as [$tahapLabel, $tahapWaktu, $tahapWarna])
                                                <div class="flex items-center gap-1.5">
                                                    <span class="w-2 h-2 rounded-full {{ $tahapWaktu !== '' ? $tahapWarna : 'bg-gray-300' }}"></span>
                                                    <span class="text-muted dark:text-gray-400">{{ $tahapLabel }}: <span class="font-medium">{{ $tahapWaktu ?: '—' }}</span></span>
                                                </div>
                                            @endforeach
                                            @if ($sudahTtd && filled($row->dr_radiologi))
                                                <div class="text-muted dark:text-gray-400">{{ $row->dr_radiologi }}</div>
                                            @endif
                                        </div>
                                    </td>

                                    {{-- ACTION --}}
                                    <td class="px-6 py-6 align-middle">
                                        @if ($studi)
                                            <div class="flex flex-col items-stretch w-36 gap-2">
                                                <a href="{{ route('pacs.viewer', ['path' => 'viewer', 'StudyInstanceUIDs' => $studi->study_uid]) }}" target="_blank" rel="noopener">
                                                    <x-ghost-button type="button" class="w-full"><x-ikon nama="lihat" /> Lihat</x-ghost-button>
                                                </a>
                                                @can('penunjang.pacs.studi.kirim')
                                                    @if ($terkirim && !$masuk && !$rmBeda)
                                                        <x-info-button type="button" class="w-full" wire:click="cekSatuSehat('{{ $studi->study_uid }}')" title="Tanyakan ke SATUSEHAT apakah gambarnya sudah masuk"
                                                            wire:loading.attr="disabled" wire:target="cekSatuSehat('{{ $studi->study_uid }}')">
                                                            <x-ikon nama="proses" /> Cek
                                                        </x-info-button>
                                                        <x-confirm-button variant="warning-soft" class="w-full" :action="'kirimUlangRouter(\'' . $studi->study_uid . '\')'"
                                                            title="Kirim ulang gambar?"
                                                            message="Gambar ini sudah diterima DICOM Router. Kirim ulang hanya bila gambarnya ternyata tidak masuk ke SATUSEHAT."
                                                            confirmText="Kirim ulang">
                                                            <x-ikon nama="kirim" /> Kirim ulang
                                                        </x-confirm-button>
                                                    @elseif (!$terkirim && !$batal && !$rmBeda)
                                                        <span title="{{ $row->satusehat ? '' : 'Order belum ada di SATUSEHAT, router tidak akan menemukan pasangannya' }}">
                                                            <x-outline-button type="button" class="w-full" wire:click="kirimRouter('{{ $studi->study_uid }}')"
                                                                wire:loading.attr="disabled" wire:target="kirimRouter('{{ $studi->study_uid }}')" :disabled="!$row->satusehat">
                                                                <x-ikon nama="kirim" /> Kirim
                                                            </x-outline-button>
                                                        </span>
                                                    @endif
                                                @endcan
                                            </div>
                                        @else
                                            <div class="text-xs font-medium text-muted dark:text-gray-400">{{ $batal ? 'Kunjungan batal' : 'Belum ada gambar' }}</div>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <x-baris-kosong :kolom="5" pesan="Tidak ada order radiologi">Ganti bulan, tanggal, atau tahap di atas.</x-baris-kosong>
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
</div>
