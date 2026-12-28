<?php

use Livewire\Component;
use Livewire\WithPagination;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Illuminate\Support\Facades\DB;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Support\Pacs\AlatPacs;
use App\Support\Pacs\BerkasAlat;
use App\Support\Pacs\OrthancClient;
use App\Support\Pacs\WorklistAlat;

/*
 * Master Alat PACS: satu tempat setelan semua alat yang hasilnya masuk PACS (RSMST_PACS_ALATS, docs/ddl-pacs-alat.sql).
 * Cara Kirim DICOM = langsung ke Orthanc; FTP = PDF diambil SIRUS dari folder alat (BerkasAlat), tidak didaftarkan.
 * Untuk alat DICOM:
 * Simpan hanya menulis ke tabel; petugas menekan Daftarkan per alat (DicomModalities Orthanc, nama sirus-alat-{id}),
 * baru sesudah itu Tes (C-ECHO) bisa dipakai. Cabut melepasnya lagi.
 */
new class extends Component {
    use WithPagination;

    public string $searchKeyword = '';
    public int $itemsPerPage = 10;

    public function updatedSearchKeyword(): void
    {
        $this->resetPage();
    }

    public function updatedItemsPerPage(): void
    {
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->reset(['searchKeyword']);
        $this->itemsPerPage = 10;
        $this->resetPage();
    }

    #[Authorize('master.pacs-alat.tambah')]
    public function openCreate(): void
    {
        $this->dispatch('master.pacs-alat.openCreate');
    }

    #[Authorize('master.pacs-alat.ubah')]
    public function openEdit(int $alatId): void
    {
        $this->dispatch('master.pacs-alat.openEdit', alatId: $alatId);
    }

    #[Authorize('master.pacs-alat.ubah')]
    public function openPemeriksaan(int $alatId): void
    {
        $this->dispatch('master.pacs-alat.openPemeriksaan', alatId: $alatId);
    }

    #[Authorize('master.pacs-alat.hapus')]
    public function requestDelete(int $alatId): void
    {
        $this->dispatch('master.pacs-alat.requestDelete', alatId: $alatId);
    }

    #[Authorize('master.pacs-alat.ubah')]
    public function toggleActive(int $alatId): void
    {
        $this->dispatch('master.pacs-alat.toggleActive', alatId: $alatId);
    }

    #[On('master.pacs-alat.saved')]
    public function refreshAfterSaved(): void
    {
        $this->resetPage();
    }

    /** Pasang ulang alat yang sudah terdaftar (mis. sesudah Orthanc restart); alat yang belum didaftarkan tidak ikut. */
    #[Authorize('master.pacs-alat.ubah')]
    public function pasangUlangDiOrthanc(WorklistAlat $worklistAlat): void
    {
        try {
            $hasil = $worklistAlat->sinkronModalitas();
            $this->dispatch('toast', type: 'success', message: "Orthanc sudah sama dengan alat terdaftar: {$hasil['didaftarkan']} dipasang ulang, {$hasil['dihapus']} sisa dicabut.");
        } catch (\Throwable $e) {
            report($e);
            $this->dispatch('toast', type: 'error', message: 'Orthanc tidak bisa dihubungi. Cek Pengaturan Integrasi > PACS Orthanc.');
        }
    }

    /** Pasang satu alat di Orthanc. Bila alamat alat salah, Orthanc tetap menerima; kebenarannya dicek lewat Tes. */
    #[Authorize('master.pacs-alat.ubah')]
    public function daftarkanAlat(int $alatId, WorklistAlat $worklistAlat): void
    {
        try {
            $alat = $worklistAlat->daftarkanAlat($alatId);
        } catch (\InvalidArgumentException $e) {
            $this->dispatch('toast', type: 'warning', message: 'Alat tidak ditemukan, tidak aktif, atau bukan alat DICOM.');
            return;
        } catch (\Throwable $e) {
            report($e);
            $this->dispatch('toast', type: 'error', message: 'Orthanc tidak bisa dihubungi. Cek Pengaturan Integrasi > PACS Orthanc.');
            return;
        }
        $this->samakanWorklist($worklistAlat);
        $this->dispatch('toast', type: 'success', message: "{$alat->alat_name} terdaftar di Orthanc. Tekan Tes untuk memastikan alat terjangkau.");
    }

    #[Authorize('master.pacs-alat.ubah')]
    public function cabutAlat(int $alatId, WorklistAlat $worklistAlat): void
    {
        $tercabut = $worklistAlat->cabutAlat($alatId);
        $this->samakanWorklist($worklistAlat);
        $this->dispatch('toast', type: $tercabut ? 'success' : 'warning', message: $tercabut
            ? 'Alat dicabut dari Orthanc dan tidak menerima worklist lagi.'
            : 'Alat ditandai belum terdaftar, tetapi Orthanc tidak bisa dihubungi; sisanya dicabut saat Pasang Ulang di Orthanc.');
    }

    /** Worklist yang menyala ikut disamakan supaya alat baru langsung mendapat order dan alat tercabut kosong. */
    private function samakanWorklist(WorklistAlat $worklistAlat): void
    {
        if (WorklistAlat::aktif()) {
            try {
                $worklistAlat->sinkron();
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /** Alat FTP: foldernya ada dan terbaca. Alat DICOM: C-ECHO dari Orthanc, memastikan Orthanc bisa menjangkau alat. Tidak mengirim data pasien. */
    #[Authorize('master.pacs-alat.lihat')]
    public function tesAlat(int $alatId, WorklistAlat $worklistAlat, OrthancClient $orthanc, BerkasAlat $berkasAlat): void
    {
        $alat = DB::table('rsmst_pacs_alats')->where('alat_id', $alatId)->first();
        if ($alat && AlatPacs::kirimFtp($alat)) {
            try {
                $jumlah = $berkasAlat->jumlahMenunggu((string) $alat->folder_ftp);
                $this->dispatch('toast', type: 'success', message: "Folder {$alat->folder_ftp} terbaca, {$jumlah} PDF menunggu diambil.");
            } catch (\DomainException $e) {
                $this->dispatch('toast', type: 'error', message: $e->getMessage());
            } catch (\Throwable $e) {
                report($e);
                $this->dispatch('toast', type: 'error', message: 'Server FTP tidak bisa dibuka. Cek Pengaturan Integrasi > FTP Alat.');
            }
            return;
        }
        if (!$alat || (string) $alat->active_status !== '1' || (string) $alat->terdaftar_orthanc !== '1') {
            $this->dispatch('toast', type: 'warning', message: 'Daftarkan alat dulu; hanya alat aktif yang terdaftar bisa dites.');
            return;
        }
        try {
            $worklistAlat->sinkronModalitas();
            $orthanc->echo(AlatPacs::namaDiOrthanc($alatId));
            $this->dispatch('toast', type: 'success', message: "{$alat->alat_name} menjawab Echo dari Orthanc.");
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: "{$alat->alat_name} tidak menjawab Echo. Cek alat menyala, IP {$alat->ip_alat}, port {$alat->port_alat}, dan AE Title {$alat->ae_title}.");
        }
    }

    #[Computed]
    public function tabelSiap(): bool
    {
        return AlatPacs::siap();
    }

    /** @return array<int, string> alat_id => nama pemeriksaan aktifnya, hanya untuk halaman ini */
    #[Computed]
    public function pemeriksaanPerAlat(): array
    {
        if (!AlatPacs::pemeriksaanSiap()) {
            return [];
        }

        return DB::table('rsmst_pacs_alat_pemeriksaans')->whereIn('alat_id', collect($this->rows->items())->pluck('alat_id')->all())
            ->where('active_status', '1')->orderBy('pemeriksaan_name')->get(['alat_id', 'pemeriksaan_name'])
            ->groupBy('alat_id')->map(fn($pemeriksaanList) => $pemeriksaanList->pluck('pemeriksaan_name')->implode(', '))->all();
    }

    #[Computed]
    public function rows()
    {
        if (!$this->tabelSiap) {
            return new LengthAwarePaginator([], 0, $this->itemsPerPage);
        }
        $searchKeyword = trim($this->searchKeyword);

        return DB::table('rsmst_pacs_alats as a')
            ->leftJoin('rsmst_polis as p', 'a.poli_id', '=', 'p.poli_id')
            ->select('a.alat_id', 'a.alat_name', 'a.cara_kirim', 'a.folder_ftp', 'a.ae_title', 'a.ip_alat', 'a.port_alat', 'a.modalitas', 'a.lokasi', 'a.poli_id', 'a.active_status', 'a.terdaftar_orthanc', 'p.poli_desc')
            ->when($searchKeyword !== '', function ($query) use ($searchKeyword) {
                $pola = '%' . mb_strtoupper($searchKeyword) . '%';
                $query->where(fn($subQuery) => $subQuery->whereRaw('UPPER(a.alat_name) LIKE ?', [$pola])
                    ->orWhereRaw('UPPER(a.ae_title) LIKE ?', [$pola])
                    ->orWhereRaw('a.ip_alat LIKE ?', [$pola])
                    ->orWhereRaw('UPPER(a.folder_ftp) LIKE ?', [$pola])
                    ->orWhereRaw('UPPER(p.poli_desc) LIKE ?', [$pola]));
            })
            ->orderBy('a.lokasi')->orderBy('a.alat_name')
            ->paginate($this->itemsPerPage);
    }
};
?>

<div>
    <x-page-title title="Master Alat PACS"
        subtitle="Setelan semua alat yang hasilnya masuk PACS: DICOM langsung (rontgen, CT, USG) atau PDF lewat FTP (alat tanpa DICOM)" />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-900">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-2 pb-6">

            {{-- ==================== TOOLBAR ==================== --}}
            <div class="sticky z-30 px-4 py-3 bg-surface-soft border-b border-hairline top-20 dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-col gap-3 lg:flex-row lg:items-center">
                    <div class="flex-1 w-full min-w-0">
                        <x-input-label for="searchKeyword" value="Cari Alat" class="sr-only" />
                        <x-text-input id="searchKeyword" type="text" wire:model.live.debounce.300ms="searchKeyword"
                            placeholder="Cari nama alat, AE Title, IP, folder, atau poli..." class="block w-full" />
                    </div>

                    <div class="flex flex-wrap items-center justify-end gap-2 whitespace-nowrap lg:flex-nowrap shrink-0">
                        <div class="w-28">
                            <x-input-label for="itemsPerPage" value="Per halaman" class="sr-only" />
                            <x-select-input id="itemsPerPage" wire:model.live="itemsPerPage">
                                <option value="10">10</option>
                                <option value="20">20</option>
                                <option value="50">50</option>
                            </x-select-input>
                        </div>

                        @can('master.pacs-alat.ubah')
                            <x-outline-button type="button" wire:click="pasangUlangDiOrthanc" wire:loading.attr="disabled"
                                wire:target="pasangUlangDiOrthanc" :disabled="!$this->tabelSiap"
                                title="Pasang lagi semua alat terdaftar, mis. sesudah Orthanc restart">
                                <x-ikon nama="muat-ulang" />
                                Pasang Ulang di Orthanc
                            </x-outline-button>
                        @endcan

                        @can('master.pacs-alat.tambah')
                            <x-primary-button type="button" wire:click="openCreate" :disabled="!$this->tabelSiap">
                                <x-ikon nama="tambah" />
                                Tambah Alat
                            </x-primary-button>
                        @endcan
                        <x-toolbar-refresh-reset :label="null" />
                    </div>
                </div>

                <p class="mt-2 text-xs text-muted dark:text-gray-400">
                    Alat penerima <strong>Radiologi</strong> mendapat order radiologi RJ, UGD, dan RI. Alat penerima <strong>Pemeriksaan Alat</strong>
                    mendapat nomor A... dari EMR RJ (bisa disaring per poli), UGD, dan RI. Alat baru disimpan dulu, lalu
                    <strong>Daftarkan</strong> ke Orthanc dan <strong>Tes</strong>; hanya alat aktif yang terdaftar menerima worklist.
                    Alat <strong>FTP</strong> tidak didaftarkan: SIRUS mengambil PDF dari foldernya tiap menit. Worklist:
                    <x-badge :variant="WorklistAlat::aktif() ? 'success' : 'gray'">{{ WorklistAlat::aktif() ? 'Aktif' : 'Mati' }}</x-badge>
                    (saklar di Pengaturan Integrasi > PACS Orthanc).
                </p>
            </div>

            @unless ($this->tabelSiap)
                <div class="p-4 mt-4 text-sm border rounded-xl border-amber-200 bg-amber-50 text-amber-900 dark:text-yellow-200">
                    Tabel RSMST_PACS_ALATS belum dipasang atau belum versi terbaru. Server baru: jalankan <code>docs/ddl-pacs-alat.sql</code>;
                    tabel sudah ada: <code>docs/ddl-pacs-alat-cara-kirim.sql</code>. Lalu muat ulang halaman ini.
                </div>
            @endunless

            {{-- ==================== TABLE ==================== --}}
            <div class="mt-4 flex flex-col flex-1 min-h-0 bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                    <table class="ds-table">
                        <thead class="sticky top-0 z-10">
                            <tr class="text-left">
                                <th>Nama Alat</th>
                                <th>Cara Kirim</th>
                                <th>AE Title &amp; Alamat</th>
                                <th>Modalitas</th>
                                <th>Menerima Order</th>
                                <th>Status</th>
                                <th>Orthanc</th>
                                <th class="ds-c">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($this->rows as $row)
                                <tr wire:key="pacs-alat-row-{{ $row->alat_id }}">
                                    <td class="ds-td-strong">{{ $row->alat_name }}</td>
                                    @php($kirimFtp = AlatPacs::kirimFtp($row))
                                    <td class="px-6 py-4">{{ AlatPacs::CARA_KIRIM[$row->cara_kirim] ?? $row->cara_kirim }}</td>
                                    <td class="px-6 py-4 font-mono text-sm">
                                        @if ($kirimFtp)
                                            <div>folder {{ $row->folder_ftp }}</div>
                                        @else
                                            <div class="font-semibold">{{ $row->ae_title }}</div>
                                            <div>{{ $row->ip_alat }}:{{ $row->port_alat }}</div>
                                        @endif
                                    </td>
                                    <td class="px-6 py-4">{{ AlatPacs::MODALITAS[$row->modalitas] ?? $row->modalitas }}</td>
                                    <td class="px-6 py-4">
                                        <div>{{ AlatPacs::ringkasanOrder($row) }}</div>
                                        @if (AlatPacs::terimaPemeriksaanAlat($row))
                                            <div class="text-sm text-muted">{{ $this->pemeriksaanPerAlat[$row->alat_id] ?? 'Belum ada pemeriksaan' }}</div>
                                        @endif
                                    </td>
                                    <td class="px-6 py-4">
                                        @can('master.pacs-alat.ubah')
                                            <x-toggle :current="(string) $row->active_status" trueValue="1" falseValue="0"
                                                wireClick="toggleActive({{ $row->alat_id }})">
                                                {{ (string) $row->active_status === '1' ? 'Aktif' : 'Tidak Aktif' }}
                                            </x-toggle>
                                        @else
                                            <x-badge :variant="(string) $row->active_status === '1' ? 'success' : 'danger'">
                                                {{ (string) $row->active_status === '1' ? 'Aktif' : 'Tidak Aktif' }}
                                            </x-badge>
                                        @endcan
                                    </td>
                                    @php($terdaftar = (string) $row->terdaftar_orthanc === '1')
                                    <td class="px-6 py-4">
                                        @if ($kirimFtp)
                                            <span class="text-sm text-muted">Tidak perlu</span>
                                        @else
                                            <x-badge :variant="$terdaftar ? 'success' : 'gray'">{{ $terdaftar ? 'Terdaftar' : 'Belum didaftarkan' }}</x-badge>
                                        @endif
                                    </td>
                                    <td class="ds-c px-6 py-4">
                                        <div class="flex items-center justify-center gap-2">
                                            @can('master.pacs-alat.ubah')
                                                @if ($terdaftar)
                                                    <x-confirm-button variant="secondary" :action="'cabutAlat(' . $row->alat_id . ')'"
                                                        title="Cabut dari Orthanc" message="Cabut {{ $row->alat_name }} dari Orthanc? Alat tidak menerima worklist lagi sampai didaftarkan ulang."
                                                        confirmText="Ya, cabut" cancelText="Batal">
                                                        Cabut
                                                    </x-confirm-button>
                                                @elseif (!$kirimFtp && (string) $row->active_status === '1')
                                                    <x-primary-button type="button" wire:click="daftarkanAlat({{ $row->alat_id }})"
                                                        wire:loading.attr="disabled" wire:target="daftarkanAlat({{ $row->alat_id }})">
                                                        <x-ikon nama="kirim" />
                                                        Daftarkan
                                                    </x-primary-button>
                                                @endif
                                            @endcan
                                            <x-outline-button type="button" wire:click="tesAlat({{ $row->alat_id }})" :disabled="!$terdaftar && !$kirimFtp"
                                                wire:loading.attr="disabled" wire:target="tesAlat({{ $row->alat_id }})"
                                                title="{{ $kirimFtp ? 'Cek folder alat ini di server FTP' : ($terdaftar ? 'Echo dari Orthanc ke alat ini' : 'Daftarkan dulu ke Orthanc') }}">
                                                <x-ikon nama="proses" />
                                                Tes
                                            </x-outline-button>
                                            @can('master.pacs-alat.ubah')
                                                @if (AlatPacs::terimaPemeriksaanAlat($row))
                                                    <x-secondary-button type="button" wire:click="openPemeriksaan({{ $row->alat_id }})" class="px-2.5 py-1.5 text-sm">
                                                        <x-ikon nama="lihat" />
                                                        Pemeriksaan
                                                    </x-secondary-button>
                                                @endif
                                                <x-action-edit wire:click="openEdit({{ $row->alat_id }})" />
                                            @endcan
                                            @can('master.pacs-alat.hapus')
                                                <x-action-delete :action="'requestDelete(' . $row->alat_id . ')'"
                                                    title="Hapus Alat" message="Yakin hapus alat {{ $row->alat_name }}?{{ $kirimFtp ? '' : ' Alat ini juga dihapus dari Orthanc.' }}" />
                                            @endcan
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="8" class="px-6 py-10 text-center text-muted dark:text-gray-400">
                                        Belum ada alat. Klik "Tambah Alat", lalu pilih Cara Kirim-nya.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <div class="sticky bottom-0 z-10 px-4 py-3 bg-canvas border-t border-hairline rounded-b-2xl dark:bg-gray-900 dark:border-gray-700">
                    {{ $this->rows->links() }}
                </div>
            </div>

            <livewire:pages::master.master-pacs-alat.master-pacs-alat-actions wire:key="master-pacs-alat-actions" />
            <livewire:pages::master.master-pacs-alat.master-pacs-alat-pemeriksaan wire:key="master-pacs-alat-pemeriksaan" />
        </div>
    </div>
</div>
