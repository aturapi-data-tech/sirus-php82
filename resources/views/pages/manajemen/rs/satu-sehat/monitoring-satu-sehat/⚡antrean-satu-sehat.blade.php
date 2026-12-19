<?php

use Livewire\Component;
use Livewire\WithPagination;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Url;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Jobs\RetryFailedJob;
use Carbon\Carbon;

/*
 * ANTREAN SATUSEHAT — tab di Monitoring Pengiriman SATUSEHAT, khusus Admin (Gate viewHorizon).
 * Pengganti tampilan /horizon dengan tema SIRUS: membaca repositori Horizon (Redis) langsung —
 * status worker, panjang antrean, job menunggu / selesai / gagal, dan Ulangi job gagal.
 * /horizon tetap ada (bawaan paket) sebagai cadangan untuk IT.
 */
new class extends Component {
    use WithPagination;

    /** gagal | menunggu | selesai */
    #[Url(as: 'daftar', history: true)]
    public string $jenisDaftar = 'gagal';

    private const PER_HALAMAN = 50;   // ukuran potongan bawaan repositori Horizon

    private const JENIS_DAFTAR = ['gagal', 'menunggu', 'selesai'];

    public function mount(): void
    {
        abort_unless(Gate::allows('viewHorizon'), 403);
    }

    public function updatedJenisDaftar(): void
    {
        $this->resetPage();
    }

    /** Dipakai x-toolbar-refresh-reset: kembali ke daftar Gagal halaman pertama. */
    public function resetFilters(): void
    {
        $this->jenisDaftar = 'gagal';
        $this->resetPage();
    }

    /** Taruh ulang job gagal ke antreannya (sama dengan tombol Retry di /horizon). */
    public function ulangi(string $jobId): void
    {
        if (!Gate::allows('viewHorizon')) {
            $this->dispatch('toast', type: 'error', message: 'Hanya Admin yang boleh mengulang job antrean.');
            return;
        }

        try {
            dispatch(new RetryFailedJob($jobId));
            $this->dispatch('toast', type: 'success', message: 'Job ditaruh ulang ke antrean.');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menaruh ulang: ' . mb_substr($e->getMessage(), 0, 150));
        }
    }

    /** Detik unix (string mikrodetik Horizon) → teks waktu lokal. */
    private function waktu(mixed $detik): string
    {
        if (blank($detik)) {
            return '-';
        }
        return Carbon::createFromTimestamp((float) $detik)->setTimezone(config('app.timezone'))->format('d/m/Y H:i:s');
    }

    /** Baris job Horizon → array tampilan. */
    private function bentukJob(object $job): array
    {
        $payload = json_decode($job->payload ?? '', true) ?: [];

        return [
            'id' => (string) $job->id,
            'nama' => class_basename($payload['displayName'] ?? ($job->name ?? '-')),
            'antrean' => (string) ($job->queue ?? '-'),
            'tags' => array_values(array_filter($payload['tags'] ?? [], fn ($tag) => $tag !== 'satusehat')),
            'percobaan' => (int) ($payload['attempts'] ?? 0),
            'masuk' => $this->waktu($payload['pushedAt'] ?? null),
            'selesai' => $this->waktu($job->completed_at ?? null),
            'gagal' => $this->waktu($job->failed_at ?? null),
            'pesanGagal' => trim(strtok(mb_convert_encoding((string) ($job->exception ?? ''), 'UTF-8'), "\n") ?: ''),
            'galatLengkap' => mb_substr(mb_convert_encoding((string) ($job->exception ?? ''), 'UTF-8'), 0, 4000),
            'sudahDiulang' => filled($job->retried_by ?? null) && json_decode($job->retried_by, true) !== [],
            'kedaluwarsa' => false,
        ];
    }

    /**
     * Repositori Horizon MEMBUANG id yang rinciannya (hash Redis) sudah hilang, padahal hitungannya tetap
     * memasukkannya → daftar kosong tapi "dari 58 data". Terjadi bila job menunggu lebih lama dari umur
     * rincian (trim.pending) sebelum dikerjakan, mis. Horizon mati (PROD 2026-12-19). Id dibaca sendiri dari
     * sorted set yang sama supaya baris seperti itu tetap tampil sebagai "rincian kedaluwarsa".
     */
    private function barisDenganKedaluwarsa(string $jenisDaftar, ?int $afterIndex, \Illuminate\Support\Collection $jobList): array
    {
        $jobPerId = $jobList->keyBy(fn ($job) => (string) $job->id);
        $kunciDaftar = ['menunggu' => 'pending_jobs', 'selesai' => 'completed_jobs', 'gagal' => 'failed_jobs'][$jenisDaftar];
        $awal = ($afterIndex ?? -1) + 1;
        try {
            $idList = Redis::connection('horizon')->zrange($kunciDaftar, $awal, $awal + self::PER_HALAMAN - 1);
        } catch (\Throwable) {
            $idList = $jobPerId->keys()->all();
        }

        return collect($idList)->map(fn ($id) => $jobPerId->has((string) $id) ? $this->bentukJob($jobPerId[(string) $id]) : [
            'id' => (string) $id, 'nama' => 'Rincian kedaluwarsa', 'antrean' => '-', 'tags' => [], 'percobaan' => 0,
            'masuk' => '-', 'selesai' => '-', 'gagal' => '-', 'pesanGagal' => '', 'galatLengkap' => '', 'sudahDiulang' => false,
            'kedaluwarsa' => true,
        ])->all();
    }

    public function with(): array
    {
        try {
            $jobRepository = app(JobRepository::class);
            $masterList = app(MasterSupervisorRepository::class)->all();

            $status = 'mati';
            if ($masterList) {
                $status = collect($masterList)->every(fn ($master) => $master->status === 'paused') ? 'dijeda' : 'jalan';
            }

            $jenisDaftar = in_array($this->jenisDaftar, self::JENIS_DAFTAR, true) ? $this->jenisDaftar : 'gagal';
            // Repositori Horizon memotong per 50 dari indeks tertentu → dibungkus paginator standar (links()).
            $halaman = max(1, (int) $this->getPage());
            $afterIndex = $halaman === 1 ? null : ($halaman - 1) * self::PER_HALAMAN - 1;
            $jobList = match ($jenisDaftar) {
                'menunggu' => $jobRepository->getPending($afterIndex),
                'selesai' => $jobRepository->getCompleted($afterIndex),
                'gagal' => $jobRepository->getFailed($afterIndex),
            };
            $total = match ($jenisDaftar) {
                'menunggu' => $jobRepository->countPending(),
                'selesai' => $jobRepository->countCompleted(),
                'gagal' => $jobRepository->countFailed(),
            };
            $barisList = $this->barisDenganKedaluwarsa($jenisDaftar, $afterIndex, collect($jobList));

            return [
                'redisAda' => true,
                'status' => $status,
                'jumlahProses' => (int) collect(app(SupervisorRepository::class)->all())->sum(fn ($supervisor) => collect($supervisor->processes)->sum()),
                'jobPerMenit' => (float) app(MetricsRepository::class)->jobsProcessedPerMinute(),
                'antreSatuSehat' => (int) Queue::connection('redis')->size('satusehat'),
                'jumlahMenunggu' => (int) $jobRepository->countPending(),
                'jumlahSelesai' => (int) $jobRepository->countCompleted(),
                'jumlahGagal' => (int) $jobRepository->countFailed(),
                'jobList' => new LengthAwarePaginator(
                    $barisList,
                    (int) $total, self::PER_HALAMAN, $halaman, ['pageName' => 'page'],
                ),
                'jamSimpanSelesai' => (int) round(config('horizon.trim.completed', 60)),
                'jamSimpanMenunggu' => (int) round(config('horizon.trim.pending', 60)),
                'hariSimpanGagal' => (int) round(config('horizon.trim.failed', 10080) / 1440),
                'pesanGalat' => '',
            ];
        } catch (\Throwable $e) {
            return ['redisAda' => false, 'pesanGalat' => mb_substr($e->getMessage(), 0, 200)];
        }
    }
};
?>

<div class="flex flex-col flex-1 min-h-0" wire:poll.15s>
    @if (!$redisAda)
        <div class="p-4 mt-2 text-sm border rounded-xl text-amber-800 border-amber-200 bg-amber-50 dark:bg-amber-900/20 dark:text-amber-300 dark:border-amber-900/50">
            Redis tidak terjangkau — antrean otomatis tidak berjalan; kiriman tetap bisa lewat tombol manual.
            <span class="block mt-1 font-mono text-xs">{{ $pesanGalat }}</span>
        </div>
    @else
        {{-- TOOLBAR — pola Pelayanan RJ: pilihan daftar kiri · halaman & aksi kanan --}}
        <div class="px-4 pt-2 pb-2 border-b bg-surface-soft border-hairline dark:bg-gray-900 dark:border-gray-700">
            <div class="flex flex-wrap items-end gap-3">
                <div class="w-full sm:w-auto">
                    <x-input-label value="Daftar" />
                    <x-tabs variant="pill" class="mt-1">
                        <x-tab :active="$jenisDaftar === 'gagal'" wire:click="$set('jenisDaftar', 'gagal')">Gagal ({{ number_format($jumlahGagal) }})</x-tab>
                        <x-tab :active="$jenisDaftar === 'menunggu'" wire:click="$set('jenisDaftar', 'menunggu')">Menunggu ({{ number_format($jumlahMenunggu) }})</x-tab>
                        <x-tab :active="$jenisDaftar === 'selesai'" wire:click="$set('jenisDaftar', 'selesai')">Selesai ({{ number_format($jumlahSelesai) }})</x-tab>
                    </x-tabs>
                </div>

                <div class="flex items-center gap-2 ml-auto">
                    <x-toolbar-refresh-reset :label="null" />
                </div>
            </div>

            {{-- RINGKASAN — keadaan worker & antrean sebagai badge --}}
            <div class="flex flex-wrap items-center gap-2 mt-2 text-sm">
                <x-badge :variant="$status === 'jalan' ? 'success' : 'danger'">Worker {{ $status === 'jalan' ? 'berjalan' : ($status === 'dijeda' ? 'dijeda' : 'mati') }}</x-badge>
                <x-badge variant="gray">Proses aktif <span class="ml-1 font-bold">{{ number_format($jumlahProses) }}</span></x-badge>
                <x-badge variant="gray">Job/menit <span class="ml-1 font-bold">{{ number_format($jobPerMenit, 1) }}</span></x-badge>
                <x-badge :variant="$antreSatuSehat > 0 && $status !== 'jalan' ? 'warning' : 'gray'">Antre di Redis <span class="ml-1 font-bold">{{ number_format($antreSatuSehat) }}</span></x-badge>
                <span class="text-xs text-muted dark:text-gray-400">
                    @if ($status === 'mati')
                        Worker tidak berjalan — surat menumpuk dan belum dikirim. Di server: <span class="font-mono">php artisan horizon</span> (produksi lewat supervisor/systemd).
                    @else
                        Diperbarui tiap 15 detik · selesai disimpan {{ $jamSimpanSelesai }} menit, gagal {{ $hariSimpanGagal }} hari.
                    @endif
                </span>
            </div>
        </div>

        {{-- TABLE WRAPPER — pola Pelayanan RJ: kartu tinggi penuh, thead menempel, baris kartu --}}
        <div class="flex flex-col flex-1 min-h-0 mt-4 border shadow-sm bg-canvas border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
            <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                <table class="w-full min-w-[1000px] text-base -mt-3 border-separate border-spacing-y-3 table-fixed">
                    <thead class="sticky top-0 z-10 [&_th]:bg-surface-card dark:[&_th]:bg-gray-800">
                        <tr class="text-sm font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                            <th class="px-6 py-3 w-[20%]">Job</th>
                            <th class="px-6 py-3 w-[18%]">Kunjungan / Langkah</th>
                            <th class="px-6 py-3 w-[18%]">Waktu</th>
                            <th class="px-6 py-3 {{ $jenisDaftar === 'gagal' ? 'w-[32%]' : 'w-[44%]' }}">{{ $jenisDaftar === 'gagal' ? 'Galat' : 'Keterangan' }}</th>
                            @if ($jenisDaftar === 'gagal')
                                <th class="px-6 py-3 w-[12%] text-center">Aksi</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($jobList as $row)
                            <tr wire:key="antrean-{{ $jenisDaftar }}-{{ $row['id'] }}"
                                class="transition shadow-sm rounded-2xl ring-1 ring-hairline bg-canvas hover:shadow-lg hover:bg-surface-soft dark:ring-gray-700 dark:bg-gray-900 dark:hover:bg-gray-800">
                                <td class="px-6 py-4 align-top">
                                    <div class="font-semibold text-ink dark:text-gray-100">{{ $row['nama'] }}</div>
                                    <div class="font-mono text-sm text-muted dark:text-gray-400">antrean {{ $row['antrean'] }} · percobaan {{ $row['percobaan'] }}</div>
                                </td>
                                <td class="px-6 py-4 align-top">
                                    <div class="flex flex-wrap gap-1">
                                        @forelse ($row['tags'] as $tag)
                                            <x-badge variant="gray">{{ $tag }}</x-badge>
                                        @empty
                                            <span class="text-sm text-muted dark:text-gray-400">-</span>
                                        @endforelse
                                    </div>
                                </td>
                                <td class="px-6 py-4 font-mono text-sm align-top text-muted dark:text-gray-400">
                                    <div>masuk {{ $row['masuk'] }}</div>
                                    @if ($jenisDaftar === 'selesai')
                                        <div>selesai {{ $row['selesai'] }}</div>
                                    @endif
                                    @if ($jenisDaftar === 'gagal')
                                        <div>gagal {{ $row['gagal'] }}</div>
                                    @endif
                                </td>
                                <td class="px-6 py-4 align-top">
                                    @if ($row['kedaluwarsa'])
                                        <span class="text-sm text-muted dark:text-gray-400">Rincian job sudah terhapus dari Redis — job menunggu lebih dari {{ $jamSimpanMenunggu }} menit sebelum dikerjakan (worker mati?). Hasil kirimnya lihat tab Status Kirim.</span>
                                    @elseif ($jenisDaftar === 'gagal')
                                        <div x-data="{ buka: false }">
                                            <div class="text-sm break-words text-body dark:text-gray-300">{{ $row['pesanGagal'] ?: '-' }}</div>
                                            <button type="button" class="mt-1 text-sm font-medium text-blue-700 hover:underline dark:text-blue-400" x-on:click="buka = !buka"
                                                x-text="buka ? 'Tutup rincian' : 'Rincian galat'"></button>
                                            <pre x-show="buka" x-cloak class="p-2 mt-1 overflow-auto text-xs whitespace-pre-wrap rounded-lg max-h-64 bg-surface-soft text-body dark:bg-gray-800 dark:text-gray-300">{{ $row['galatLengkap'] }}</pre>
                                            @if ($row['sudahDiulang'])
                                                <x-badge variant="info">sudah diulang</x-badge>
                                            @endif
                                        </div>
                                    @elseif ($jenisDaftar === 'menunggu')
                                        <span class="text-sm text-muted dark:text-gray-400">menunggu dikerjakan worker</span>
                                    @else
                                        <span class="text-sm text-muted dark:text-gray-400">selesai dikerjakan — hasil kirim di tab Status Kirim</span>
                                    @endif
                                </td>
                                @if ($jenisDaftar === 'gagal')
                                    <td class="px-6 py-4 text-center align-top">
                                        @unless ($row['kedaluwarsa'])
                                            <x-secondary-button type="button" wire:click="ulangi('{{ $row['id'] }}')" wire:loading.attr="disabled" wire:target="ulangi">
                                                <x-ikon nama="kembalikan" /> Ulangi
                                            </x-secondary-button>
                                        @endunless
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <x-baris-kosong :kolom="$jenisDaftar === 'gagal' ? 5 : 4" pesan="Tidak ada job pada daftar ini." />
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="sticky bottom-0 z-10 px-4 py-3 border-t bg-canvas border-hairline rounded-b-2xl dark:bg-gray-900 dark:border-gray-700">
                {{ $jobList->links() }}
            </div>
        </div>
    @endif
</div>
