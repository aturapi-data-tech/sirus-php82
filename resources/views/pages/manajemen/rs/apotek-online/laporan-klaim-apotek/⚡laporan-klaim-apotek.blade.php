<?php
// ╔══════════════════════════════════════════════════════════════════════╗
// ║  LAPORAN KLAIM APOTEK ONLINE — monitoring rekap klaim obat ke BPJS    ║
// ╚══════════════════════════════════════════════════════════════════════╝
//
// Route: /manajemen/rs/apotek-online/laporan-klaim
//
// Meniru pola Evaluasi Rujukan Keluar: rentang periode MANUAL + tombol "Tarik
// Data" (tidak auto-fire — tiap tarik = 1 panggilan BPJS, dan kuota staging bisa
// habis). Sumber: ApotekTrait::apotek_monitoring_klaim(bulan, tahun, jenis, status)
// yang mengembalikan rekap siap pakai + listsep per SEP apotek.
//
// Selama CID belum aktif, BPJS membalas "Consumer ID is expired!" — ditampilkan
// apa adanya sebagai pesan gangguan, bukan tampak rusak.

use Livewire\Component;
use Livewire\Attributes\Session;
use Carbon\Carbon;
use App\Http\Traits\BPJS\ApotekTrait;

new class extends Component {
    use ApotekTrait;

    #[Session(key: 'lapKlaimApotek.periode')]
    public string $periode = ''; // mm/yyyy

    #[Session(key: 'lapKlaimApotek.jenisObat')]
    public string $jenisObat = '0'; // 0 semua · 1 PRB · 2 Kronis · 3 Kemoterapi

    #[Session(key: 'lapKlaimApotek.status')]
    public string $status = '1'; // 1 belum diverifikasi · 2 sudah verifikasi

    public string $cari = '';

    /** Hasil tarik. */
    public array $rekap = [];       // jumlahdata, totalbiayapengajuan, totalbiayasetuju
    public array $listSep = [];     // rincian per SEP
    public bool $sudahTarik = false;
    public string $infoTarik = '';

    private array $jenisLabel = ['0' => 'Semua', '1' => 'Obat PRB', '2' => 'Obat Kronis Belum Stabil', '3' => 'Obat Kemoterapi'];
    private array $statusLabel = ['1' => 'Belum Diverifikasi', '2' => 'Sudah Diverifikasi'];

    public function mount(): void
    {
        if ($this->periode === '') {
            $this->periode = now()->format('m/Y');
        }
    }

    public function resetFilters(): void
    {
        $this->periode = now()->format('m/Y');
        $this->jenisObat = '0';
        $this->status = '1';
        $this->cari = '';
        $this->kosongkanHasil();
    }

    private function kosongkanHasil(): void
    {
        $this->rekap = [];
        $this->listSep = [];
        $this->sudahTarik = false;
        $this->infoTarik = '';
    }

    /**
     * Tarik rekap klaim dari BPJS. MANUAL, seperti Evaluasi Rujukan Keluar —
     * tak boleh auto-fire tiap render.
     */
    public function tarikData(): void
    {
        try {
            $tanggalPeriode = Carbon::createFromFormat('m/Y', trim($this->periode));
        } catch (\Throwable) {
            $this->dispatch('toast', type: 'error', message: 'Periode harus format mm/yyyy.');
            return;
        }

        $bulan = (int) $tanggalPeriode->format('m');
        $tahun = $tanggalPeriode->format('Y');

        $balasanKlaim = $this->apotek_monitoring_klaim($bulan, $tahun, $this->jenisObat, $this->status);
        $isiBalasan = $balasanKlaim->getData(true);
        $kodeBalasan = $isiBalasan['metadata']['code'] ?? null;

        if ((string) $kodeBalasan !== '200') {
            $this->kosongkanHasil();
            $this->sudahTarik = true;
            $this->infoTarik = 'BPJS: ' . ($isiBalasan['metadata']['message'] ?? 'gangguan tanpa keterangan');
            $this->dispatch('toast', type: 'error', message: $this->infoTarik);
            return;
        }

        $rekap = $isiBalasan['response']['rekap'] ?? [];
        $this->rekap = [
            'jumlahdata' => (int) ($rekap['jumlahdata'] ?? 0),
            'totalbiayapengajuan' => (float) ($rekap['totalbiayapengajuan'] ?? 0),
            'totalbiayasetuju' => (float) ($rekap['totalbiayasetuju'] ?? 0),
        ];
        $this->listSep = array_values(array_filter($rekap['listsep'] ?? [], 'is_array'));
        $this->sudahTarik = true;
        $this->infoTarik = $this->rekap['jumlahdata'] . ' SEP apotek pada '
            . $this->jenisLabel[$this->jenisObat] . ' · ' . $this->statusLabel[$this->status] . '.';
    }

    /** Baris tampil sesudah filter pencarian di memori (data sudah di tangan). */
    public function klaimTampil(): array
    {
        $keyword = trim(mb_strtolower($this->cari));
        if ($keyword === '') {
            return $this->listSep;
        }

        return array_values(array_filter($this->listSep, function ($klaim) use ($keyword) {
            $teksPencarian = mb_strtolower(implode(' ', [
                $klaim['namapeserta'] ?? '', $klaim['nokartu'] ?? '',
                $klaim['noresep'] ?? '', $klaim['nosepapotek'] ?? '', $klaim['nosepaasal'] ?? '',
            ]));
            return str_contains($teksPencarian, $keyword);
        }));
    }

    /** Unduh CSV — pola sama Evaluasi Rujukan Keluar (streamDownload, pemisah ;). */
    public function unduhCsv()
    {
        if (!$this->sudahTarik || $this->listSep === []) {
            $this->dispatch('toast', type: 'info', message: 'Tarik data dulu sebelum mengunduh.');
            return;
        }

        $klaimList = $this->klaimTampil();
        $rekap = $this->rekap;
        $periode = $this->periode;
        $jenis = $this->jenisLabel[$this->jenisObat];
        $statusTeks = $this->statusLabel[$this->status];
        $nama = 'klaim-apotek-' . str_replace('/', '-', $periode) . '.csv';

        return response()->streamDownload(function () use ($klaimList, $rekap, $periode, $jenis, $statusTeks) {
            $berkasCsv = fopen('php://output', 'w');
            fwrite($berkasCsv, "\xEF\xBB\xBF"); // BOM agar Excel membaca UTF-8
            $tulis = fn(array $isiBaris) => fputcsv($berkasCsv, $isiBaris, ';');
            $kosong = fn() => fputcsv($berkasCsv, [], ';');

            $tulis(['Laporan Klaim Apotek Online']);
            $tulis(['Periode', $periode, 'Jenis', $jenis, 'Status', $statusTeks]);
            $tulis(['Jumlah SEP', $rekap['jumlahdata'] ?? 0]);
            $tulis(['Total Biaya Pengajuan', $rekap['totalbiayapengajuan'] ?? 0]);
            $tulis(['Total Biaya Disetujui', $rekap['totalbiayasetuju'] ?? 0]);
            $kosong();
            $tulis(['No SEP Apotek', 'No SEP Asal', 'No Kartu', 'Nama Peserta', 'No Resep', 'Jenis Obat', 'Tgl Pelayanan', 'Biaya Pengajuan', 'Biaya Disetujui']);
            foreach ($klaimList as $klaim) {
                $tulis([
                    $klaim['nosepapotek'] ?? '', $klaim['nosepaasal'] ?? '', $klaim['nokartu'] ?? '',
                    $klaim['namapeserta'] ?? '', $klaim['noresep'] ?? '', $klaim['jnsobat'] ?? '',
                    $klaim['tglpelayanan'] ?? '', $klaim['biayapengajuan'] ?? 0, $klaim['biayasetuju'] ?? 0,
                ]);
            }
            fclose($berkasCsv);
        }, $nama, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
};
?>

<div>
    <x-page-title title="Laporan Klaim Apotek Online"
        subtitle="Rekap klaim obat PRB / kronis / kemoterapi ke BPJS per periode — sumber Apotek Online (apotek-rest)" />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-0 pb-6">

            {{-- TOOLBAR — pola Pelayanan RJ: cari (sisa ruang) · filter · aksi kanan --}}
            <div class="sticky z-30 px-4 pt-1 pb-2 border-b bg-surface-soft border-hairline top-16 dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-end gap-3">

                    {{-- CARI — menyaring hasil tarikan di memori (tanpa panggil BPJS lagi) --}}
                    <div class="w-full sm:flex-1 sm:min-w-[12rem]">
                        <x-input-label value="Pencarian" class="sr-only" />
                        <div class="relative mt-1">
                            <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                                <svg class="w-4 h-4 text-body" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                </svg>
                            </div>
                            <x-text-input wire:model.live.debounce.300ms="cari" class="block w-full pl-10"
                                placeholder="Cari Nama / No Kartu / No Resep / No SEP..." />
                        </div>
                    </div>

                    <div class="w-full sm:w-auto">
                        <x-input-label value="Periode" />
                        <div class="relative mt-1">
                            <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                                <svg class="w-4 h-4 text-body" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                </svg>
                            </div>
                            <x-text-input type="text" wire:model="periode" placeholder="mm/yyyy" maxlength="7"
                                class="block w-full pl-10 sm:w-32" />
                        </div>
                    </div>

                    <div class="w-full sm:w-auto">
                        <x-input-label value="Jenis Obat" />
                        <x-select-input wire:model="jenisObat" class="w-full mt-1 sm:w-56">
                            <option value="0">Semua</option>
                            <option value="1">Obat PRB</option>
                            <option value="2">Obat Kronis Belum Stabil</option>
                            <option value="3">Obat Kemoterapi</option>
                        </x-select-input>
                    </div>

                    <div class="w-full sm:w-auto">
                        <x-input-label value="Status" />
                        <x-select-input wire:model="status" class="w-full mt-1 sm:w-44">
                            <option value="1">Belum Diverifikasi</option>
                            <option value="2">Sudah Diverifikasi</option>
                        </x-select-input>
                    </div>

                    {{-- AKSI KANAN — Tarik Data manual (tiap tarik = 1 panggilan BPJS) --}}
                    <div class="flex items-center gap-2 ml-auto">
                        <x-primary-button type="button" wire:click="tarikData" wire:loading.attr="disabled"
                            wire:target="tarikData" title="Tarik rekap klaim dari BPJS Apotek Online">
                            <span wire:loading.remove wire:target="tarikData" class="inline-flex items-center gap-1.5">
                                <x-ikon nama="muat-ulang" /> Tarik Data
                            </span>
                            <span wire:loading wire:target="tarikData" class="inline-flex items-center gap-1.5">
                                <x-loading /> Menarik...
                            </span>
                        </x-primary-button>
                        <x-secondary-button type="button" wire:click="unduhCsv" :disabled="$listSep === []"
                            title="Unduh hasil tarikan (sesuai pencarian) sebagai CSV">
                            <x-ikon nama="unduh" /> Unduh CSV
                        </x-secondary-button>
                        <x-toolbar-refresh-reset :label="null" />
                    </div>
                </div>

                {{-- Ringkasan hasil tarikan: jumlah & total, atau pesan BPJS --}}
                @if ($infoTarik !== '')
                    <div class="flex flex-wrap items-center gap-2 mt-2 text-sm">
                        @if ($sudahTarik && $rekap)
                            <x-badge variant="brand">{{ number_format($rekap['jumlahdata']) }} SEP apotek</x-badge>
                            <x-badge variant="info">Pengajuan Rp{{ number_format($rekap['totalbiayapengajuan'], 0, ',', '.') }}</x-badge>
                            <x-badge variant="success">Disetujui Rp{{ number_format($rekap['totalbiayasetuju'], 0, ',', '.') }}</x-badge>
                            @if ($status === '1')
                                <span class="text-xs text-muted dark:text-gray-400">Rp0 disetujui wajar pada status "Belum Diverifikasi".</span>
                            @endif
                        @else
                            <span class="{{ str_starts_with($infoTarik, 'BPJS:') ? 'text-error-deep dark:text-red-300' : 'text-muted dark:text-gray-400' }}">{{ $infoTarik }}</span>
                        @endif
                    </div>
                @endif
            </div>

            {{-- TABLE WRAPPER — pola Pelayanan RJ: kartu tinggi penuh, thead menempel, baris kartu --}}
            <div class="flex flex-col flex-1 min-h-0 mt-4 border shadow-sm bg-canvas border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                    <table class="w-full min-w-[1000px] text-base -mt-3 border-separate border-spacing-y-3 table-fixed">
                        <thead class="sticky top-0 z-10 [&_th]:bg-surface-card dark:[&_th]:bg-gray-800">
                            <tr class="text-sm font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                                <th class="px-6 py-3 w-[26%]">Peserta</th>
                                <th class="px-6 py-3 w-[24%]">SEP Apotek / Asal</th>
                                <th class="px-6 py-3 w-[10%]">Resep</th>
                                <th class="px-6 py-3 w-[16%]">Jenis / Tgl</th>
                                <th class="px-6 py-3 w-[12%] text-right">Pengajuan</th>
                                <th class="px-6 py-3 w-[12%] text-right">Disetujui</th>
                            </tr>
                        </thead>
                        <tbody>
                            @if ($sudahTarik)
                                @forelse ($this->klaimTampil() as $klaim)
                                    <tr wire:key="klaim-apotek-{{ $klaim['nosepapotek'] ?? $loop->index }}"
                                        class="transition shadow-sm rounded-2xl ring-1 ring-hairline bg-canvas hover:shadow-lg hover:bg-surface-soft dark:ring-gray-700 dark:bg-gray-900 dark:hover:bg-gray-800">
                                        <td class="px-6 py-4 align-middle">
                                            <div class="font-semibold text-brand-green dark:text-brand-lime">{{ $klaim['namapeserta'] ?? '-' }}</div>
                                            <div class="font-mono text-sm text-muted dark:text-gray-400">{{ $klaim['nokartu'] ?? '-' }}</div>
                                        </td>
                                        <td class="px-6 py-4 font-mono text-sm align-middle">
                                            <div class="text-ink dark:text-gray-200">{{ $klaim['nosepapotek'] ?? '-' }}</div>
                                            <div class="text-muted dark:text-gray-400">← {{ $klaim['nosepaasal'] ?? '-' }}</div>
                                        </td>
                                        <td class="px-6 py-4 font-mono align-middle text-ink dark:text-gray-200">{{ $klaim['noresep'] ?? '-' }}</td>
                                        <td class="px-6 py-4 align-middle">
                                            <div class="text-ink dark:text-gray-200">{{ $klaim['jnsobat'] ?? '-' }}</div>
                                            <div class="text-sm text-muted dark:text-gray-400">{{ $klaim['tglpelayanan'] ?? '-' }}</div>
                                        </td>
                                        <td class="px-6 py-4 font-mono text-right align-middle text-ink dark:text-gray-200">
                                            Rp{{ number_format((float) ($klaim['biayapengajuan'] ?? 0), 0, ',', '.') }}
                                        </td>
                                        <td class="px-6 py-4 font-mono text-right align-middle {{ (float) ($klaim['biayasetuju'] ?? 0) > 0 ? 'text-emerald-700 dark:text-emerald-300' : 'text-muted dark:text-gray-400' }}">
                                            Rp{{ number_format((float) ($klaim['biayasetuju'] ?? 0), 0, ',', '.') }}
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="6" class="px-6 py-16 text-center">
                                            <p class="text-base font-medium text-muted dark:text-gray-400">
                                                {{ $listSep === [] ? 'Tidak ada data klaim' : 'Tidak ada SEP apotek yang cocok' }}
                                            </p>
                                            <p class="mt-1 text-sm text-muted dark:text-gray-400">
                                                {{ $listSep === [] ? 'Tidak ada SEP apotek pada periode & filter ini.' : 'Ubah kata pencarian.' }}
                                            </p>
                                        </td>
                                    </tr>
                                @endforelse
                            @else
                                <tr>
                                    <td colspan="6" class="px-6 py-16 text-center">
                                        <p class="text-base font-medium text-muted dark:text-gray-400">Belum ditarik</p>
                                        <p class="mt-1 text-sm text-muted dark:text-gray-400">Atur periode & filter, lalu tekan <strong>Tarik Data</strong>.</p>
                                    </td>
                                </tr>
                            @endif
                        </tbody>
                    </table>
                </div>
            </div>

        </div>
    </div>
</div>
