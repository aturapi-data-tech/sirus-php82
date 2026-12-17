<?php
// resources/views/pages/transaksi/ugd/emr-ugd/pengeluaran-cairan/rm-pengeluaran-cairan-ugd-actions.blade.php
// Port Pengeluaran Cairan RI; struktur JSON-nya sama supaya Monitoring Harian UGD membacanya apa adanya.

use Livewire\Component;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use App\Support\Options\JenisCairanKeluarOptions;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Livewire\Attributes\On;

new class extends Component {
    use EmrUGDTrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public bool $isFormLocked = false;
    public ?int $rjNo = null;

    /**
     * IRISAN dokumen: hanya `observasi.pengeluaranCairan.pengeluaranCairan`.
     *
     * Dokumen `datadaftarugd_json` utuh sengaja TIDAK disimpan di properti publik — properti
     * publik ikut snapshot Livewire dan dikirim bolak-balik tiap request. Untuk MENYIMPAN,
     * dokumen utuh tetap dibaca ulang dari DB di dalam transaksi + lock.
     */
    public array $daftarPengeluaranCairan = [];

    /** Penanda dokumen sudah termuat; kosong lagi bila komponen ter-wipe saat EMR disimpan. */
    public ?string $regNoPasien = null;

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
        $this->regNoPasien = $data['regNo'] ?? null;
    }

    /** Pilihan Jenis Output: daftar baku + jenis lain yang sudah dicatat pada pasien ini. */
    private function pilihanJenisOutput(): array
    {
        return JenisCairanKeluarOptions::denganTercatat(array_column($this->daftarPengeluaranCairan, 'jenisOutput'));
    }

    /** Dipakai kartu di tab dan daftar di modal: terbaru di atas. */
    private function pengeluaranTerurut(): array
    {
        return collect($this->daftarPengeluaranCairan)
            ->sortByDesc(fn($pengeluaran) => strtotime(str_replace('/', '-', $pengeluaran['waktuPengeluaran'] ?? '')) ?: 0)
            ->values()
            ->all();
    }

    public function with(): array
    {
        return [
            'pilihanJenisOutput' => $this->pilihanJenisOutput(),
            'pengeluaranTerurut' => $this->pengeluaranTerurut(),
        ];
    }

    protected array $renderAreas = ['modal-pengeluaran-cairan-ugd'];

    public function mount(?int $rjNo = null): void
    {
        $this->registerAreas(['modal-pengeluaran-cairan-ugd']);

        if (filled($rjNo)) {
            $this->open($rjNo);
        }
    }

    /*
     | ── FORMULIR DI MODAL ──
     | Riwayat beserta aksinya (hapus, salin, dst.) ada di kartu tab EMR; modal penuh HANYA formulir.
     | Tombol kartu langsung membuka formulir kosong; Simpan = modal ditutup, entri baru tampil di kartu.
     */
    /** Isi modal baru dirender sesudah dibuka, supaya membuka EMR tetap ringan. */
    public bool $modalTerbuka = false;

    public function namaModal(): string
    {
        return 'pengeluaran-cairan-ugd-' . ($this->rjNo ?? 'init');
    }

    public function openModal(): void
    {
        if (empty($this->rjNo)) {
            return;
        }
        // Dibaca ulang dari DB: petugas lain bisa saja sudah menambah entri / EMR baru saja terkunci.
        $this->open($this->rjNo);
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'EMR terkunci — data tidak dapat diubah.');
            return;
        }
        $this->kosongkanFormulir();
        $this->bukaFormulir();
    }

    /** Menampilkan modal dengan isi formulir yang sudah disiapkan (kosong, edit, atau salinan). */
    private function bukaFormulir(): void
    {
        $this->modalTerbuka = true;
        $this->dispatch('open-modal', name: $this->namaModal());
    }

    /** Dipanggil sesudah simpan, peringatan "belum disimpan" & tombol Tutup; isian tersisa sengaja dibuang. */
    public function closeModal(): void
    {
        $this->kosongkanFormulir();
        $this->dispatch('close-modal', name: $this->namaModal());
    }

    private function kosongkanFormulir(): void
    {
        $this->reset(['formEntryPengeluaran']);
        $this->resetValidation();
        $this->setWaktuPengeluaran();
        $this->dispatch('pengeluaran-cairan-ugd-bersih');
    }

    /** Simpan EMR mem-morph induk; muat ulang HANYA bila komponen ini ikut ter-wipe. */
    #[On('refresh-after-ugd.saved')]
    public function reloadAfterUgdSaved(): void
    {
        if (empty($this->rjNo) || !empty($this->regNoPasien)) {
            return;
        }

        $this->open((int) $this->rjNo);
    }

    #[On('open-pengeluaran-cairan-ugd')]
    public function open(int $rjNo): void
    {
        if (empty($rjNo)) {
            return;
        }
        $this->rjNo = $rjNo;
        $this->resetForm();

        $data = $this->findDataUGD($rjNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data UGD tidak ditemukan.');
            return;
        }

        $this->muatDariDokumen($data);

        $this->isFormLocked = $this->checkEmrUGDStatus($rjNo);
        $this->setWaktuPengeluaran(); // set default waktu
        $this->incrementVersion('modal-pengeluaran-cairan-ugd');
    }

    public function setWaktuPengeluaran(): void
    {
        $this->formEntryPengeluaran['waktuPengeluaran'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
        $this->incrementVersion('modal-pengeluaran-cairan-ugd');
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

    #[On('save-rm-pengeluaran-cairan-ugd')]
    public function addPengeluaranCairan(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'EMR terkunci, data tidak dapat diubah.');
            return;
        }

        $this->formEntryPengeluaran['jenisOutput'] = JenisCairanKeluarOptions::seragamkan((string) ($this->formEntryPengeluaran['jenisOutput'] ?? ''), $this->pilihanJenisOutput());
        $this->formEntryPengeluaran['pemeriksa'] = auth()->user()->myuser_name ?? '';
        $this->validateWithToast();

        try {
            DB::transaction(function () {
                // 1. Lock row
                $this->lockUGDRow($this->rjNo);

                // 2. Baca data terkini setelah lock
                $data = $this->findDataUGD($this->rjNo);
                if (empty($data)) {
                    throw new \RuntimeException('Data UGD tidak ditemukan.');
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
                $this->updateJsonUGD($this->rjNo, $data);
                $this->muatDariDokumen($data);

                // 7. Audit log
                $this->appendAdminLogUGD((int) $this->rjNo, 'Tambah Pengeluaran Cairan UGD — ' . ($this->formEntryPengeluaran['jenisOutput'] ?? '-') . ' @ ' . ($this->formEntryPengeluaran['waktuPengeluaran'] ?? '-'), 'MR');
            });

            $this->closeModal(); // riwayat terbaru langsung terlihat di kartu tab EMR
            $this->dispatch('toast', type: 'success', message: 'Pengeluaran cairan berhasil ditambahkan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    public function removePengeluaranCairan(string $waktuPengeluaran): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'EMR terkunci, data tidak dapat diubah.');
            return;
        }

        try {
            DB::transaction(function () use ($waktuPengeluaran) {
                $this->lockUGDRow($this->rjNo);
                $data = $this->findDataUGD($this->rjNo);
                if (empty($data)) {
                    throw new \RuntimeException('Data UGD tidak ditemukan.');
                }

                $deletedRow = collect($data['observasi']['pengeluaranCairan']['pengeluaranCairan'] ?? [])
                    ->first(fn($r) => trim($r['waktuPengeluaran'] ?? '') === trim($waktuPengeluaran));

                $data['observasi']['pengeluaranCairan']['pengeluaranCairan'] = collect($data['observasi']['pengeluaranCairan']['pengeluaranCairan'] ?? [])
                    ->reject(fn($r) => trim($r['waktuPengeluaran'] ?? '') === trim($waktuPengeluaran))
                    ->values()
                    ->all();

                $this->updateJsonUGD($this->rjNo, $data);
                $this->muatDariDokumen($data);

                // Audit log
                $this->appendAdminLogUGD((int) $this->rjNo, 'Hapus Pengeluaran Cairan UGD — ' . ($deletedRow['jenisOutput'] ?? '-') . ' @ ' . $waktuPengeluaran, 'MR');
            });

            $this->incrementVersion('modal-pengeluaran-cairan-ugd');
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
        $this->regNoPasien = null;
        $this->reset(['formEntryPengeluaran']);
    }
};
?>

{{-- Kartu di tab = riwayat + aksinya; tombolnya membuka modal penuh yang HANYA berisi formulir.
     Isian di modal ditahan di sini supaya tidak menandai tab EMR "belum disimpan": simpannya di modal. --}}
<div x-on:input.stop x-on:change.stop>
    <x-modul-dokumen.kartu judul="Pengeluaran Cairan" :jumlah="count($daftarPengeluaranCairan)" satuan="catatan"
        tombol="Isi Pengeluaran" :nonaktif="blank($regNoPasien) || $isFormLocked">
        @if ($isFormLocked)
            <x-slot:badge><x-badge variant="danger" class="shrink-0 whitespace-nowrap">Read Only</x-badge></x-slot:badge>
        @endif
        <x-slot:deskripsi>Urine, muntah, darah, dan cairan lain yang keluar selama pasien di UGD.</x-slot:deskripsi>
        <div class="overflow-auto border max-h-96 rounded-2xl border-hairline bg-canvas dark:border-gray-700 dark:bg-gray-900">
            <table class="min-w-full text-sm">
                <thead>
                    <tr class="text-xs font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                        <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700 bg-surface-card dark:bg-gray-800 sticky top-0 z-10">Waktu / Pemeriksa</th>
                        <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700 bg-surface-card dark:bg-gray-800 sticky top-0 z-10">Jenis Output</th>
                        <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700 bg-surface-card dark:bg-gray-800 sticky top-0 z-10">Volume (ml)</th>
                        <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700 bg-surface-card dark:bg-gray-800 sticky top-0 z-10">Warna / Karakteristik</th>
                        <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700 bg-surface-card dark:bg-gray-800 sticky top-0 z-10">Keterangan</th>
                        @if (!$isFormLocked)
                            <th class="px-4 py-3 text-center whitespace-nowrap border-b border-hairline dark:border-gray-700 bg-surface-card dark:bg-gray-800 sticky top-0 z-10">Aksi</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @forelse ($pengeluaranTerurut as $pengeluaran)
                        <tr wire:key="pengeluaran-kartu-{{ $pengeluaran['waktuPengeluaran'] ?? $loop->index }}" class="align-top border-b border-hairline dark:border-gray-700">
                            <td class="px-4 py-3 whitespace-nowrap">
                                <div class="font-medium text-ink dark:text-gray-100">{{ $pengeluaran['waktuPengeluaran'] ?? '-' }}</div>
                                <div class="text-muted dark:text-gray-400">{{ $pengeluaran['pemeriksa'] ?? '-' }}</div>
                            </td>
                            <td class="px-4 py-3">{{ $pengeluaran['jenisOutput'] ?? '-' }}</td>
                            <td class="px-4 py-3 whitespace-nowrap">{{ $pengeluaran['volume'] ?? '-' }}</td>
                            <td class="px-4 py-3">{{ filled($pengeluaran['warnaKarakteristik'] ?? null) ? $pengeluaran['warnaKarakteristik'] : '-' }}</td>
                            <td class="px-4 py-3">{{ filled($pengeluaran['keterangan'] ?? null) ? $pengeluaran['keterangan'] : '-' }}</td>
                            @if (!$isFormLocked)
                                <td class="px-4 py-3">
                                    <div class="flex items-center justify-center gap-2">
                                        <x-hapus-button wire:click.prevent="removePengeluaranCairan('{{ $pengeluaran['waktuPengeluaran'] ?? '' }}')" confirm="Hapus data pengeluaran cairan ini?" />
                                    </div>
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $isFormLocked ? 5 : 6 }}" class="px-4 py-8 text-center text-muted dark:text-gray-400">Belum ada pengeluaran cairan.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-modul-dokumen.kartu>

    <x-modal :name="$this->namaModal()" size="full" height="full">
        @if ($modalTerbuka)
            <x-tabbed-dirty-modal-content :name="$this->namaModal()" :wireKey="$this->namaModal() . '-isi'" wrapperClass="flex flex-col min-h-full"
                :tabs="[['key' => 'formulir', 'label' => 'Pengeluaran Cairan', 'saveEvent' => 'save-rm-pengeluaran-cairan-ugd']]">

                {{-- Server memberi tahu formulir sudah tersimpan / dikosongkan → penanda "belum disimpan" dicabut --}}
                <div class="hidden" x-on:pengeluaran-cairan-ugd-bersih.window="markClean('formulir')"></div>

                <x-modul-dokumen.header judul="Pengeluaran Cairan"
                    ikon="M19 14l-7 7m0 0l-7-7m7 7V3"
                    jalur="UGD" :jumlah="count($daftarPengeluaranCairan)" :readOnly="$isFormLocked" tutupAlpine="tryClose()">
                    Isi satu pengeluaran, lalu Simpan.
                </x-modul-dokumen.header>

                <div class="px-4 pt-2">
                    <livewire:pages::transaksi.ugd.display-pasien-ugd.display-pasien-ugd :rjNo="$rjNo" wire:key="pengeluaran-cairan-display-pasien-{{ $rjNo }}" />
                </div>

                    <div class="flex-1 p-4" wire:key="{{ $this->renderKey('modal-pengeluaran-cairan-ugd', [$rjNo ?? 'new']) }}"
                        x-effect="if (show) setTimeout(() => [...$el.querySelectorAll('input:not([type=checkbox]):not([disabled]), select, textarea')].find(isian => isian.offsetParent)?.focus(), 150)"
                        x-on:input="markDirty('formulir')" x-on:change="markDirty('formulir')">
                        <x-border-form title="Pengeluaran Cairan">
                    {{-- Enter-chain (pola e-resep): waktu → jenisOutput → volume → warna → keterangan → simpan. --}}
                    <div class="flex flex-wrap items-start gap-2">

                        {{-- Waktu Pengeluaran (DEPAN) — auto-focus, Enter → jenisOutput --}}
                        <div class="w-56">
                            <x-input-label value="Waktu *" class="mb-1" />
                            <div class="flex items-center gap-1">
                                <x-text-input wire:model="formEntryPengeluaran.waktuPengeluaran" :error="$errors->has('formEntryPengeluaran.waktuPengeluaran')"
                                    placeholder="dd/mm/yyyy HH:ii:ss" class="flex-1" x-ref="pcWaktu"
                                    x-on:keydown.enter.prevent="document.getElementById('pengeluaran-jenis-output-ugd')?.focus()" />
                                <x-now-button wire:click.prevent="setWaktuPengeluaran" />
                            </div>
                            <x-input-error :messages="$errors->get('formEntryPengeluaran.waktuPengeluaran')" class="mt-1" />
                        </div>

                        {{-- Jenis Output — pilih dari daftar atau ketik jenis lain --}}
                        <div class="w-56">
                            <x-input-label value="Jenis Output *" class="mb-1" />
                            <x-combobox wireModel="formEntryPengeluaran.jenisOutput" :options="$pilihanJenisOutput"
                                placeholder="Pilih / ketik jenis" inputId="pengeluaran-jenis-output-ugd"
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
                        </x-border-form>
                    </div>

                <div class="sticky bottom-0 z-10 px-6 py-4 border-t bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
                    <div class="flex flex-wrap items-center justify-end gap-3">
                        <p class="mr-auto text-sm text-muted dark:text-gray-400">Enter pindah ke isian berikutnya; Enter di Keterangan menyimpan dan menutup.</p>
                        <x-secondary-button type="button" x-on:click="tryClose()"><x-ikon nama="batal" ukuran="w-5 h-5" /> Tutup</x-secondary-button>
                        <x-primary-button type="button" wire:click="addPengeluaranCairan" wire:target="addPengeluaranCairan"
                            wire:loading.attr="disabled" class="gap-1.5 min-w-[150px] justify-center"><x-ikon nama="simpan" ukuran="w-5 h-5" /> Simpan</x-primary-button>
                    </div>
                </div>
            </x-tabbed-dirty-modal-content>
        @endif
    </x-modal>
</div>
