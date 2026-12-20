<?php
// resources/views/pages/transaksi/ri/emr-ri/rm-pengeluaran-cairan-ri-actions.blade.php

use Livewire\Component;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Services\SatuSehat\AntreanSatuSehat;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use App\Support\Options\JenisCairanKeluarOptions;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Livewire\Attributes\On;

new class extends Component {
    use EmrRITrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public bool $isFormLocked = false;
    public ?int $riHdrNo = null;

    /**
     * IRISAN dokumen: hanya `observasi.pengeluaranCairan.pengeluaranCairan`.
     *
     * Dokumen `datadaftarri_json` utuh sengaja TIDAK disimpan di properti publik — properti
     * publik ikut snapshot Livewire dan dikirim bolak-balik tiap request. Untuk MENYIMPAN,
     * dokumen utuh tetap dibaca ulang dari DB di dalam transaksi + lock.
     */
    public array $daftarPengeluaranCairan = [];

    public array $formEntryPengeluaran = [
        'waktuPengeluaran' => '',
        'jenisOutput' => '',
        'volume' => '',
        'warnaKarakteristik' => '',
        'keterangan' => '',
        'pemeriksa' => '',
    ];

    public array $renderVersions = [];

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->daftarPengeluaranCairan = $data['observasi']['pengeluaranCairan']['pengeluaranCairan'] ?? [];
    }

    /** Pilihan Jenis Output: daftar baku + jenis lain yang sudah dicatat pada pasien ini. */
    private function pilihanJenisOutput(): array
    {
        return JenisCairanKeluarOptions::denganTercatat(array_column($this->daftarPengeluaranCairan, 'jenisOutput'));
    }

    public function with(): array
    {
        return ['pilihanJenisOutput' => $this->pilihanJenisOutput()];
    }

    protected array $renderAreas = ['modal-pengeluaran-cairan-ri'];

    public function mount(): void
    {
        $this->registerAreas(['modal-pengeluaran-cairan-ri']);
    }

    #[On('open-pengeluaran-cairan-ri')]
    public function open(int $riHdrNo): void
    {
        if (empty($riHdrNo)) {
            return;
        }
        $this->riHdrNo = $riHdrNo;
        $this->resetForm();

        $data = $this->findDataRI($riHdrNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data RI tidak ditemukan.');
            return;
        }

        $this->muatDariDokumen($data);

        $this->isFormLocked = $this->checkEmrRIStatus($riHdrNo);
        $this->setWaktuPengeluaran(); // set default waktu
        $this->incrementVersion('modal-pengeluaran-cairan-ri');
    }

    public function setWaktuPengeluaran(): void
    {
        $this->formEntryPengeluaran['waktuPengeluaran'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
        $this->incrementVersion('modal-pengeluaran-cairan-ri');
    }

    protected function rules(): array
    {
        return [
            'formEntryPengeluaran.waktuPengeluaran' => 'required|date_format:d/m/Y H:i:s',
            'formEntryPengeluaran.jenisOutput' => 'required',
            'formEntryPengeluaran.volume' => 'required|numeric',
        ];
    }

    protected function messages(): array
    {
        return [
            'formEntryPengeluaran.waktuPengeluaran.required' => ':attribute wajib diisi.',
            'formEntryPengeluaran.waktuPengeluaran.date_format' => ':attribute harus format dd/mm/yyyy hh:mm:ss.',
            'formEntryPengeluaran.jenisOutput.required' => ':attribute wajib diisi.',
            'formEntryPengeluaran.volume.required' => ':attribute wajib diisi.',
            'formEntryPengeluaran.volume.numeric' => ':attribute harus berupa angka.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formEntryPengeluaran.waktuPengeluaran' => 'Waktu Pengeluaran',
            'formEntryPengeluaran.jenisOutput' => 'Jenis Output',
            'formEntryPengeluaran.volume' => 'Volume',
        ];
    }

    #[On('save-rm-pengeluaran-cairan-ri')]
    public function addPengeluaranCairan(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang.');
            return;
        }

        $this->formEntryPengeluaran['jenisOutput'] = JenisCairanKeluarOptions::seragamkan((string) ($this->formEntryPengeluaran['jenisOutput'] ?? ''), $this->pilihanJenisOutput());
        $this->formEntryPengeluaran['pemeriksa'] = auth()->user()->myuser_name ?? '';
        $this->validateWithToast();

        try {
            DB::transaction(function () {
                // 1. Lock row
                $this->lockRIRow($this->riHdrNo);

                // 2. Baca data terkini setelah lock
                $data = $this->findDataRI($this->riHdrNo);
                if (empty($data)) {
                    throw new \RuntimeException('Data RI tidak ditemukan.');
                }

                // 3. Inisialisasi struktur jika perlu
                $data['observasi']['pengeluaranCairan']['pengeluaranCairan'] ??= [];

                // 4. Cek duplikasi waktu
                $exists = collect($data['observasi']['pengeluaranCairan']['pengeluaranCairan'])->contains('waktuPengeluaran', $this->formEntryPengeluaran['waktuPengeluaran']);
                if ($exists) {
                    throw new \RuntimeException('Waktu pengeluaran sudah ada.');
                }

                // 5. Tambah data
                $data['observasi']['pengeluaranCairan']['pengeluaranCairan'][] = array_merge($this->formEntryPengeluaran, [
                    'volume' => (float) $this->formEntryPengeluaran['volume'],
                ]);

                // 6. Simpan JSON
                $this->updateJsonRI($this->riHdrNo, $data);
                $this->muatDariDokumen($data);

                // 7. Audit log
                $this->appendAdminLogRI((int) $this->riHdrNo, 'Tambah Pengeluaran Cairan — ' . ($this->formEntryPengeluaran['jenisOutput'] ?? '-') . ' @ ' . ($this->formEntryPengeluaran['waktuPengeluaran'] ?? '-'), 'MR');
            });

            $this->reset(['formEntryPengeluaran']);
            $this->setWaktuPengeluaran(); // set ulang waktu setelah reset
            $this->incrementVersion('modal-pengeluaran-cairan-ri');
            $this->dispatch('refresh-after-ri.saved', tab: 'observasi', subTab: 'pengeluaran');
            $this->dispatch('observasi-ri.jumlah-berubah', subTab: 'pengeluaran', jumlah: count($this->daftarPengeluaranCairan));
            $this->dispatch('toast', type: 'success', message: 'Pengeluaran cairan berhasil ditambahkan.');
            $this->jadwalkanObservasiLanjutanSatuSehat();
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    /**
     * SATUSEHAT otomatis (saklar SATUSEHAT_QUEUE_REDIS): baris baru Observasi Lanjutan (obat/cairan, oksigen, pengeluaran) → langkah observasi-lanjutan RI. Jeda 120 dtk: perubahan beruntun
     * terkumpul jadi satu kiriman (langkah hanya mengirim yang belum terkirim / berubah). Hanya bila Encounter RI
     * sudah terkirim — sebelum itu ikut sapuan pemicu Kasir Pulang RI (jadwalkanPemicuRi 'pasien-pulang').
     */
    private function jadwalkanObservasiLanjutanSatuSehat(): void
    {
        $encounterSatuSehatRiAda = !empty($this->findDataRI($this->riHdrNo)['satusehat']['encounterId'] ?? null);
        if ($encounterSatuSehatRiAda && !AntreanSatuSehat::jadwalkanKirimRi((string) $this->riHdrNo, 'observasi-lanjutan', 120)) {
            $this->dispatch('toast', type: 'warning', message: 'Kirim otomatis SATUSEHAT tidak masuk antrean (Redis tidak terjangkau). Kirim lewat tombol SATUSEHAT di modal.', title: 'SATUSEHAT');
        }
    }

    public function removePengeluaranCairan(string $waktuPengeluaran): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang.');
            return;
        }

        try {
            DB::transaction(function () use ($waktuPengeluaran) {
                $this->lockRIRow($this->riHdrNo);
                $data = $this->findDataRI($this->riHdrNo);
                if (empty($data)) {
                    throw new \RuntimeException('Data RI tidak ditemukan.');
                }

                $deletedRow = collect($data['observasi']['pengeluaranCairan']['pengeluaranCairan'] ?? [])
                    ->first(fn($r) => trim($r['waktuPengeluaran'] ?? '') === trim($waktuPengeluaran));

                $data['observasi']['pengeluaranCairan']['pengeluaranCairan'] = collect($data['observasi']['pengeluaranCairan']['pengeluaranCairan'] ?? [])
                    ->reject(fn($r) => trim($r['waktuPengeluaran'] ?? '') === trim($waktuPengeluaran))
                    ->values()
                    ->all();

                $this->updateJsonRI($this->riHdrNo, $data);
                $this->muatDariDokumen($data);

                // Audit log
                $this->appendAdminLogRI((int) $this->riHdrNo, 'Hapus Pengeluaran Cairan — ' . ($deletedRow['jenisOutput'] ?? '-') . ' @ ' . $waktuPengeluaran, 'MR');
            });

            $this->incrementVersion('modal-pengeluaran-cairan-ri');
            $this->dispatch('refresh-after-ri.saved', tab: 'observasi', subTab: 'pengeluaran');
            $this->dispatch('observasi-ri.jumlah-berubah', subTab: 'pengeluaran', jumlah: count($this->daftarPengeluaranCairan));
            $this->dispatch('toast', type: 'success', message: 'Pengeluaran cairan berhasil dihapus.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghapus: ' . $e->getMessage());
        }
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->daftarPengeluaranCairan = [];
        $this->reset(['formEntryPengeluaran']);
    }
};
?>

<div>
    <div class="flex flex-col w-full"
        wire:key="{{ $this->renderKey('modal-pengeluaran-cairan-ri', [$riHdrNo ?? 'new']) }}">
        <div
            class="w-full p-4 space-y-6 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">

            @if ($isFormLocked)
                <div
                    class="flex items-center gap-2 px-4 py-2.5 text-sm font-medium text-amber-700 bg-amber-50 border border-amber-200 rounded-xl dark:bg-amber-900/20 dark:border-amber-600 dark:text-amber-300">
                    <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                    </svg>
                    EMR terkunci — data tidak dapat diubah.
                </div>
            @endif


            {{-- FORM INPUT --}}
            @if (!$isFormLocked)
                <div class="p-4 border border-hairline rounded-2xl dark:border-gray-700 bg-surface-soft dark:bg-gray-800/40">
                    {{-- Enter-chain (pola e-resep): waktu → jenisOutput → volume → warna → keterangan → simpan. --}}
                    <div class="flex flex-wrap items-start gap-2">

                        {{-- Waktu Pengeluaran (DEPAN) — auto-focus, Enter → jenisOutput --}}
                        <div class="w-56">
                            <x-input-label value="Waktu *" class="mb-1" />
                            <div class="flex items-center gap-1">
                                <x-text-input wire:model="formEntryPengeluaran.waktuPengeluaran" :error="$errors->has('formEntryPengeluaran.waktuPengeluaran')"
                                    placeholder="dd/mm/yyyy HH:ii:ss" class="flex-1" x-ref="pcWaktu"
                                    x-init="$nextTick(() => $el.focus())"
                                    x-on:keydown.enter.prevent="document.getElementById('pengeluaran-jenis-output-ri')?.focus()" />
                                <x-now-button wire:click.prevent="setWaktuPengeluaran" />
                            </div>
                            <x-input-error :messages="$errors->get('formEntryPengeluaran.waktuPengeluaran')" class="mt-1" />
                        </div>

                        {{-- Jenis Output — pilih dari daftar atau ketik jenis lain --}}
                        <div class="w-56">
                            <x-input-label value="Jenis Output *" class="mb-1" />
                            <x-combobox wireModel="formEntryPengeluaran.jenisOutput" :options="$pilihanJenisOutput"
                                placeholder="Pilih / ketik jenis" inputId="pengeluaran-jenis-output-ri"
                                enterAction="$refs.pcVolume.focus()" maxlength="50" judulDaftar="jenis output"
                                :error="$errors->has('formEntryPengeluaran.jenisOutput')" />
                            <x-input-error :messages="$errors->get('formEntryPengeluaran.jenisOutput')" class="mt-1" />
                        </div>

                        {{-- Volume (native number, desimal aman) --}}
                        <div class="w-24">
                            <x-input-label value="Volume (ml) *" class="mb-1" />
                            <x-text-input wire:model="formEntryPengeluaran.volume" :error="$errors->has('formEntryPengeluaran.volume')" type="number" step="any"
                                placeholder="0" class="w-full" x-ref="pcVolume"
                                x-on:keydown.enter.prevent="$refs.pcWarna.focus()" />
                            <x-input-error :messages="$errors->get('formEntryPengeluaran.volume')" class="mt-1" />
                        </div>

                        {{-- Warna / Karakteristik --}}
                        <div class="flex-1 min-w-[150px]">
                            <x-input-label value="Warna / Karakteristik" class="mb-1" />
                            <x-text-input wire:model="formEntryPengeluaran.warnaKarakteristik" :error="$errors->has('formEntryPengeluaran.warnaKarakteristik')"
                                placeholder="Kuning jernih, berdarah, dll" class="w-full" x-ref="pcWarna"
                                x-on:keydown.enter.prevent="$refs.pcKeterangan.focus()" />
                            <x-input-error :messages="$errors->get('formEntryPengeluaran.warnaKarakteristik')" class="mt-1" />
                        </div>

                        {{-- Keterangan — field terakhir, Enter = simpan (pola #3: blur dulu) --}}
                        <div class="flex-1 min-w-[150px]">
                            <x-input-label value="Keterangan" class="mb-1" />
                            <x-text-input wire:model="formEntryPengeluaran.keterangan" :error="$errors->has('formEntryPengeluaran.keterangan')" placeholder="Catatan tambahan..."
                                class="w-full" x-ref="pcKeterangan"
                                x-on:keydown.enter.prevent="$el.blur(); $wire.addPengeluaranCairan()" />
                            <x-input-error :messages="$errors->get('formEntryPengeluaran.keterangan')" class="mt-1" />
                        </div>


                    </div>
                </div>
            @endif

            {{-- TABEL DATA --}}
            @php
                $daftarPengeluaran = $daftarPengeluaranCairan;
                $sortedPengeluaran = collect($daftarPengeluaran)
                    ->sortByDesc(
                        fn($item) => Carbon::createFromFormat(
                            'd/m/Y H:i:s',
                            $item['waktuPengeluaran'] ?? '01/01/2000 00:00:00',
                        )->timestamp,
                    )
                    ->values();
            @endphp

            <div
                class="overflow-hidden bg-canvas border border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                <div class="flex items-center justify-between px-4 py-3 border-b border-hairline dark:border-gray-700">
                    <h3 class="text-sm font-semibold text-body dark:text-gray-300">Riwayat Pengeluaran Cairan
                    </h3>
                    <x-badge variant="gray">{{ count($daftarPengeluaran) }} item</x-badge>
                </div>
                <div class="overflow-x-auto rounded-2xl border border-hairline dark:border-gray-700">
                    <table class="min-w-full text-sm">
                        <thead class="bg-surface-card dark:bg-gray-800">
                            <tr class="text-xs font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">No</th>
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Waktu</th>
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Jenis Output</th>
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700 text-center">Volume (ml)</th>
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Warna/Karakteristik</th>
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Keterangan</th>
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Pemeriksa</th>
                                @if (!$isFormLocked)
                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700 text-center w-20">Hapus</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($sortedPengeluaran as $item)
                                <tr wire:key="pc-{{ $item['waktuPengeluaran'] ?? '' }}"
                                    class="border-b border-hairline dark:border-gray-700 hover:bg-surface-soft dark:hover:bg-gray-800/60">
                                    <td class="px-4 py-3 text-muted dark:text-gray-400">{{ $loop->iteration }}
                                    </td>
                                    <td class="px-4 py-3 font-mono whitespace-nowrap">
                                        {{ $item['waktuPengeluaran'] ?? '-' }}</td>
                                    <td class="px-4 py-3">{{ $item['jenisOutput'] ?? '-' }}</td>
                                    <td class="px-4 py-3 text-center">{{ $item['volume'] ?? '-' }}</td>
                                    <td class="px-4 py-3">{{ $item['warnaKarakteristik'] ?? '-' }}</td>
                                    <td class="px-4 py-3">{{ $item['keterangan'] ?? '-' }}</td>
                                    <td class="px-4 py-3">{{ $item['pemeriksa'] ?? '-' }}</td>
                                    @if (!$isFormLocked)
                                        <td class="px-4 py-3 text-center">
                                            <x-hapus-button wire:click.prevent="removePengeluaranCairan('{{ $item['waktuPengeluaran'] }}')" confirm="Hapus data pengeluaran cairan ini?" />
                                        </td>
                                    @endif
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="{{ $isFormLocked ? 7 : 8 }}"
                                        class="px-4 py-8 text-center text-muted-soft">
                                        <svg class="w-8 h-8 mx-auto mb-2 opacity-40" fill="none"
                                            stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                                                d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                        </svg>
                                        Belum ada data pengeluaran cairan
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

        </div>
    </div>
</div>
