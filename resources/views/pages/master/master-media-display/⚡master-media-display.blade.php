<?php

use Livewire\Component;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Support\MediaDisplay;

new class extends Component {
    /*
     * Backoffice playlist video & foto yang diputar berulang menurut URUTAN di panel media
     * layar antrian TV (x-display.panel-media). Halaman ini sekaligus menampilkan pratinjau playlist
     * yang sedang tayang. Tabel & aturan tayang: App\Support\MediaDisplay, docs/ddl-media-display.sql.
     * Daftarnya pendek (puluhan baris) → tanpa paginasi.
     */

    public string $searchKeyword = '';

    public function resetFilters(): void
    {
        $this->reset(['searchKeyword']);
    }

    #[Authorize('master.media-display.tambah')]
    public function openCreate(): void
    {
        $this->dispatch('master.media-display.openCreate');
    }

    #[Authorize('master.media-display.ubah')]
    public function openEdit(int $mediaNo): void
    {
        $this->dispatch('master.media-display.openEdit', mediaNo: $mediaNo);
    }

    #[Authorize('master.media-display.hapus')]
    public function requestDelete(int $mediaNo): void
    {
        $this->dispatch('master.media-display.requestDelete', mediaNo: $mediaNo);
    }

    #[Authorize('master.media-display.ubah')]
    public function ubahStatusTayang(int $mediaNo): void
    {
        $row = DB::table(MediaDisplay::TABEL)->where('media_no', $mediaNo)->select('active_status')->first();
        if (!$row) {
            $this->dispatch('toast', type: 'error', message: 'Media tidak ditemukan.');
            return;
        }

        $statusBaru = (string) $row->active_status === '1' ? '0' : '1';
        DB::table(MediaDisplay::TABEL)->where('media_no', $mediaNo)->update([
            'active_status' => $statusBaru,
            'updated_date' => Carbon::now(config('app.timezone')),
            'updated_by' => auth()->user()?->myuser_name,
        ]);

        $this->dispatch('toast', type: 'success', message: $statusBaru === '1' ? 'Media ditayangkan.' : 'Media disembunyikan dari layar.');
    }

    #[On('master.media-display.saved')]
    public function refreshAfterSaved(): void
    {
        unset($this->rows);
    }

    #[Computed]
    public function tabelAda(): bool
    {
        return MediaDisplay::tabelAda();
    }

    /** Playlist yang sedang tayang (sama dengan yang diputar layar antrian) untuk pratinjau. */
    #[Computed]
    public function playlistTayang(): array
    {
        return MediaDisplay::playlist();
    }

    #[Computed]
    public function rows()
    {
        if (!$this->tabelAda) {
            return collect();
        }

        $query = DB::table(MediaDisplay::TABEL)
            ->select('media_no', 'judul', 'jenis', 'nama_asli', 'ukuran_byte', 'durasi_detik', 'urutan',
                'tgl_mulai', 'tgl_selesai', 'active_status', 'updated_date', 'updated_by', 'created_by')
            ->orderBy('urutan')
            ->orderBy('media_no');

        if (trim($this->searchKeyword) !== '') {
            $keyword = mb_strtoupper(trim($this->searchKeyword));
            $query->whereRaw('UPPER(judul) LIKE ?', ["%{$keyword}%"]);
        }

        $hariIni = Carbon::now(config('app.timezone'))->startOfDay();

        return $query->get()->map(function ($row) use ($hariIni) {
            $tglMulai = $row->tgl_mulai ? Carbon::parse($row->tgl_mulai) : null;
            $tglSelesai = $row->tgl_selesai ? Carbon::parse($row->tgl_selesai) : null;

            $row->statusTayang = match (true) {
                (string) $row->active_status !== '1' => 'NONAKTIF',
                $tglMulai !== null && $tglMulai->gt($hariIni) => 'TERJADWAL',
                $tglSelesai !== null && $tglSelesai->lt($hariIni) => 'BERAKHIR',
                default => 'TAYANG',
            };
            $row->masaTayang = ($tglMulai || $tglSelesai)
                ? ($tglMulai?->format('d/m/Y') ?? '…') . ' s/d ' . ($tglSelesai?->format('d/m/Y') ?? '…')
                : 'Tanpa batas';
            $row->urlPratinjau = route('master.media-display.berkas', ['mediaNo' => (int) $row->media_no])
                . '?v=' . ($row->updated_date ? Carbon::parse($row->updated_date)->format('YmdHis') : '0');

            return $row;
        });
    }
};
?>

<div>

    <x-page-title
        title="Media Display TV"
        subtitle="Video & foto yang diputar berulang di layar TV publik" />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-900">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-2 pb-6">

            {{-- TOOLBAR --}}
            <div class="sticky z-30 px-4 py-3 bg-surface-soft border-b border-hairline top-20 dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">

                    <div class="w-full lg:max-w-md">
                        <x-input-label for="searchKeyword" value="Cari Media" class="sr-only" />
                        <x-text-input id="searchKeyword" type="text"
                            wire:model.live.debounce.300ms="searchKeyword"
                            placeholder="Cari judul media..."
                            class="block w-full" />
                    </div>

                    <div class="flex items-center justify-end gap-2">
                        @can('master.media-display.tambah')
                            <x-primary-button type="button" wire:click="openCreate" :disabled="!$this->tabelAda">
                                <x-ikon nama="unggah" />
                                Unggah Media Baru
                            </x-primary-button>
                        @endcan
                        <x-toolbar-refresh-reset :label="null" />
                    </div>
                </div>
            </div>

            @unless ($this->tabelAda)
                <div class="p-4 mt-4 text-sm border rounded-lg bg-warning-tint border-warning/30 text-warning-deep">
                    Tabel <strong>RSMST_MEDIA_DISPLAYS</strong> belum dibuat di database ini.
                    Jalankan <code class="font-mono">docs/ddl-media-display.sql</code> terlebih dahulu.
                </div>
            @endunless

            {{-- Layar lebar (2xl): tabel kiri · pratinjau kanan. Di bawahnya: pratinjau + keterangan di atas tabel. --}}
            <div class="flex flex-col flex-1 min-h-0 gap-4 mt-4 2xl:flex-row">

            {{-- TABLE --}}
            <div class="flex flex-col flex-1 min-w-0 min-h-0 bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-2xl">
                    <table class="ds-table">
                        <thead class="sticky top-0 z-10">
                            <tr>
                                <th class="ds-c">Urutan</th>
                                <th>Pratinjau</th>
                                <th>Judul</th>
                                <th>Jenis</th>
                                <th>Durasi</th>
                                <th>Masa Tayang</th>
                                <th>Status</th>
                                <th class="ds-c">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($this->rows as $row)
                                <tr wire:key="media-display-{{ $row->media_no }}">
                                    <td class="ds-c ds-td-token">{{ $row->urutan }}</td>
                                    <td>
                                        <div class="w-32 overflow-hidden bg-black rounded-md aspect-video">
                                            @if ($row->jenis === 'VIDEO')
                                                <video src="{{ $row->urlPratinjau }}#t=1" preload="metadata" muted
                                                    class="object-contain w-full h-full"></video>
                                            @else
                                                <img src="{{ $row->urlPratinjau }}" alt="" loading="lazy"
                                                    class="object-contain w-full h-full">
                                            @endif
                                        </div>
                                    </td>
                                    <td>
                                        <div class="ds-td-strong">{{ $row->judul }}</div>
                                        <div class="text-xs text-muted dark:text-gray-400">
                                            {{ $row->nama_asli ?? '-' }} · {{ MediaDisplay::ukuranTerbaca($row->ukuran_byte ? (int) $row->ukuran_byte : null) }}
                                        </div>
                                        <div class="text-xs text-muted dark:text-gray-400">oleh {{ $row->updated_by ?? $row->created_by ?? '-' }}</div>
                                    </td>
                                    <td>
                                        <x-badge :variant="$row->jenis === 'VIDEO' ? 'purple' : 'info'">{{ $row->jenis }}</x-badge>
                                    </td>
                                    <td class="tabular-nums">
                                        {{ $row->jenis === 'VIDEO' ? 'Sampai habis' : ($row->durasi_detik ?: MediaDisplay::DURASI_FOTO_BAWAAN) . ' detik' }}
                                    </td>
                                    <td class="text-sm tabular-nums">{{ $row->masaTayang }}</td>
                                    <td>
                                        <x-badge :variant="match ($row->statusTayang) { 'TAYANG' => 'success', 'TERJADWAL' => 'warning', default => 'gray' }">
                                            {{ match ($row->statusTayang) { 'TAYANG' => 'Tayang', 'TERJADWAL' => 'Terjadwal', 'BERAKHIR' => 'Berakhir', default => 'Disembunyikan' } }}
                                        </x-badge>
                                    </td>
                                    <td class="ds-c">
                                        <div class="flex justify-center gap-2">
                                            @can('master.media-display.ubah')
                                                <x-secondary-button type="button" class="px-2.5 py-1.5 text-sm"
                                                    wire:click="ubahStatusTayang({{ $row->media_no }})">
                                                    @if ((string) $row->active_status === '1')
                                                        <x-ikon nama="hentikan" /> Sembunyikan
                                                    @else
                                                        <x-ikon nama="setujui" /> Tayangkan
                                                    @endif
                                                </x-secondary-button>
                                                <x-action-edit wire:click="openEdit({{ $row->media_no }})" />
                                            @endcan
                                            @can('master.media-display.hapus')
                                                <x-action-delete :action="'requestDelete(' . $row->media_no . ')'"
                                                    title="Hapus Media" message="Yakin hapus media ini? Berkasnya ikut terhapus dari server." />
                                            @endcan
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="8" class="px-6 py-10">
                                        <div class="flex flex-col items-center justify-center gap-3">
                                            <svg class="w-12 h-12 text-muted-soft" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 10.5l4.72-4.72a.75.75 0 011.28.53v11.38a.75.75 0 01-1.28.53l-4.72-4.72M4.5 18.75h9a2.25 2.25 0 002.25-2.25v-9a2.25 2.25 0 00-2.25-2.25h-9A2.25 2.25 0 002.25 7.5v9a2.25 2.25 0 002.25 2.25z" /></svg>
                                            <p class="text-base font-medium text-muted dark:text-gray-400">Belum ada media. Unggah video atau foto untuk mulai.</p>
                                        </div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- PRATINJAU: playlist yang sedang tayang, diputar persis seperti di panel layar antrian --}}
            <div class="flex flex-col order-first gap-3 shrink-0 md:flex-row md:items-start 2xl:order-last 2xl:flex-col 2xl:items-stretch 2xl:w-[32rem]">
                <div class="p-4 bg-canvas border border-hairline shadow-sm rounded-2xl md:w-[24rem] 2xl:w-auto dark:border-gray-700 dark:bg-gray-900">
                    <div class="flex items-center justify-between mb-2">
                        <h3 class="text-sm font-semibold text-ink dark:text-gray-100">Pratinjau yang sedang tayang</h3>
                        <x-badge variant="success">{{ count($this->playlistTayang) }} media</x-badge>
                    </div>
                    {{-- wire:key ikut isi playlist → pemutar dibuat ulang setiap kali playlist berubah (simpan/sembunyikan/hapus) --}}
                    <div wire:key="pratinjau-media-{{ md5(json_encode($this->playlistTayang)) }}">
                        <x-display.pemutar-media :playlist="$this->playlistTayang" :bisu="true" class="w-full rounded-lg aspect-video" />
                    </div>
                </div>
                <div class="flex-1 p-3 text-sm border rounded-lg bg-info-tint border-info/30 text-info-deep">
                    Media <strong>Tayang</strong> diputar bergantian di panel kanan layar antrian TV (Antrian Poli RJ,
                    Jadwal Poli, Antrian Apotek RJ/UGD/RI) menurut kolom Urutan, lalu kembali ke awal. Video diputar
                    sampai habis, foto tampil sesuai durasinya. Layar TV mengambil daftar terbaru tiap 1 menit.
                    Tambahkan <code class="font-mono">?media=0</code> di alamat layar untuk menyembunyikan panel di TV tertentu.
                </div>
            </div>

            </div>

            <livewire:pages::master.master-media-display.master-media-display-actions wire:key="master-media-display-actions" />

        </div>
    </div>
</div>
