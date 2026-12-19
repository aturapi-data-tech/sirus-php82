<?php
// resources/views/pages/transaksi/ri/emr-ri/observasi-ri/pemakaian-oksigen-ri/rm-pemakaian-oksigen-ri-actions.blade.php

use Livewire\Component;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Services\SatuSehat\AntreanSatuSehat;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Carbon\Carbon;
use Livewire\Attributes\On;

new class extends Component {
    use EmrRITrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public bool $isFormLocked = false;
    public ?int $riHdrNo = null;

    /**
     * IRISAN dokumen: hanya `observasi.pemakaianOksigen.pemakaianOksigenData`.
     *
     * Dokumen `datadaftarri_json` utuh sengaja TIDAK disimpan di properti publik — properti
     * publik ikut snapshot Livewire dan dikirim bolak-balik tiap request. Untuk MENYIMPAN,
     * dokumen utuh tetap dibaca ulang dari DB di dalam transaksi + lock.
     */
    public array $daftarPemakaianOksigen = [];

    public array $formEntryOksigen = [
        'jenisAlatOksigen' => 'Nasal Kanul',
        'jenisAlatOksigenDetail' => '',
        'dosisOksigen' => '1-2 L/menit',
        'dosisOksigenDetail' => '',
        'modelPenggunaan' => 'Kontinu',
        'durasiPenggunaan' => '',
        'tanggalWaktuMulai' => '',
        'tanggalWaktuSelesai' => '',
    ];

    public array $renderVersions = [];

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->daftarPemakaianOksigen = $data['observasi']['pemakaianOksigen']['pemakaianOksigenData'] ?? [];
    }
    protected array $renderAreas = ['modal-pemakaian-oksigen-ri'];

    public function mount(): void
    {
        $this->registerAreas(['modal-pemakaian-oksigen-ri']);
    }

    #[On('open-pemakaian-oksigen-ri')]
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
        $this->setWaktuMulaiOksigen();
        $this->incrementVersion('modal-pemakaian-oksigen-ri');
    }

    public function setWaktuMulaiOksigen(): void
    {
        $this->formEntryOksigen['tanggalWaktuMulai'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
        $this->incrementVersion('modal-pemakaian-oksigen-ri');
    }

    public function setWaktuSelesaiOksigen(): void
    {
        $this->formEntryOksigen['tanggalWaktuSelesai'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
        $this->incrementVersion('modal-pemakaian-oksigen-ri');
    }

    protected function rules(): array
    {
        return [
            'formEntryOksigen.jenisAlatOksigen' => 'required|in:Nasal Kanul,Masker Sederhana,Ventilator Non-Invasif,Lainnya',
            'formEntryOksigen.jenisAlatOksigenDetail' => 'required_if:formEntryOksigen.jenisAlatOksigen,Lainnya',
            'formEntryOksigen.dosisOksigen' => 'required|in:1-2 L/menit,3-4 L/menit,2-6 L/menit (Nasal Kanul),5-10 L/menit (Masker),Lainnya',
            'formEntryOksigen.dosisOksigenDetail' => 'required_if:formEntryOksigen.dosisOksigen,Lainnya',
            'formEntryOksigen.modelPenggunaan' => 'nullable|in:Kontinu,Intermiten',
            'formEntryOksigen.durasiPenggunaan' => 'nullable|string',
            'formEntryOksigen.tanggalWaktuMulai' => 'required|date_format:d/m/Y H:i:s',
            'formEntryOksigen.tanggalWaktuSelesai' => 'nullable|date_format:d/m/Y H:i:s|after:formEntryOksigen.tanggalWaktuMulai',
        ];
    }

    protected function messages(): array
    {
        return [
            'formEntryOksigen.jenisAlatOksigen.required' => ':attribute wajib diisi.',
            'formEntryOksigen.jenisAlatOksigen.in' => ':attribute tidak valid.',
            'formEntryOksigen.dosisOksigen.required' => ':attribute wajib diisi.',
            'formEntryOksigen.dosisOksigen.in' => ':attribute tidak valid.',
            'formEntryOksigen.tanggalWaktuMulai.required' => ':attribute wajib diisi.',
            'formEntryOksigen.tanggalWaktuMulai.date_format' => 'Format :attribute harus dd/mm/yyyy HH:ii:ss.',
            'formEntryOksigen.modelPenggunaan.in' => ':attribute tidak valid.',
            'formEntryOksigen.jenisAlatOksigenDetail.required_if' => 'Detail :attribute wajib diisi kalau pilih Lainnya.',
            'formEntryOksigen.dosisOksigenDetail.required_if' => 'Detail :attribute wajib diisi kalau pilih Lainnya.',
            'formEntryOksigen.tanggalWaktuSelesai.date_format' => 'Format :attribute harus dd/mm/yyyy HH:ii:ss.',
            'formEntryOksigen.tanggalWaktuSelesai.after' => 'Waktu Selesai harus setelah Waktu Mulai.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formEntryOksigen.jenisAlatOksigen' => 'Jenis alat oksigen',
            'formEntryOksigen.jenisAlatOksigenDetail' => 'Detail alat oksigen',
            'formEntryOksigen.dosisOksigen' => 'Dosis oksigen',
            'formEntryOksigen.dosisOksigenDetail' => 'Detail dosis oksigen',
            'formEntryOksigen.modelPenggunaan' => 'Model penggunaan',
            'formEntryOksigen.tanggalWaktuMulai' => 'Waktu mulai',
            'formEntryOksigen.tanggalWaktuSelesai' => 'Waktu selesai',
        ];
    }

    #[On('save-rm-pemakaian-oksigen-ri')]
    public function addPemakaianOksigen(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang.');
            return;
        }

        $this->formEntryOksigen['pemeriksa'] = auth()->user()->myuser_name ?? '';
        $this->validateWithToast();

        try {
            DB::transaction(function () {
                $this->lockRIRow($this->riHdrNo);
                $data = $this->findDataRI($this->riHdrNo);
                if (empty($data)) {
                    throw new \RuntimeException('Data RI tidak ditemukan.');
                }

                $data['observasi']['pemakaianOksigen']['pemakaianOksigenData'] ??= [];

                $exists = collect($data['observasi']['pemakaianOksigen']['pemakaianOksigenData'])->contains('tanggalWaktuMulai', $this->formEntryOksigen['tanggalWaktuMulai']);
                if ($exists) {
                    throw new \RuntimeException('Waktu mulai sudah ada.');
                }

                // Auto-compute durasi kalau Waktu Selesai diisi (entry backdate / kemarin → tadi)
                $waktuSelesai = $this->formEntryOksigen['tanggalWaktuSelesai'] ?: null;
                $durasi = $this->formEntryOksigen['durasiPenggunaan'] ?? '';
                if ($waktuSelesai) {
                    $mulai = Carbon::createFromFormat('d/m/Y H:i:s', $this->formEntryOksigen['tanggalWaktuMulai'], config('app.timezone'));
                    $selesai = Carbon::createFromFormat('d/m/Y H:i:s', $waktuSelesai, config('app.timezone'));
                    $totalMinutes = $mulai->diffInMinutes($selesai);
                    $durasi = intdiv($totalMinutes, 60) . ' jam ' . str_pad((string) ($totalMinutes % 60), 2, '0', STR_PAD_LEFT) . ' menit';
                }

                $data['observasi']['pemakaianOksigen']['pemakaianOksigenData'][] = array_merge($this->formEntryOksigen, [
                    'pemeriksa' => auth()->user()->myuser_name,
                    'tanggalWaktuSelesai' => $waktuSelesai,
                    'durasiPenggunaan' => $durasi,
                ]);

                $this->updateJsonRI($this->riHdrNo, $data);
                $this->muatDariDokumen($data);

                // Audit log
                $this->appendAdminLogRI((int) $this->riHdrNo, 'Tambah Pemakaian Oksigen — mulai ' . ($this->formEntryOksigen['tanggalWaktuMulai'] ?? '-'), 'MR');
            });

            $this->reset(['formEntryOksigen']);
            $this->setWaktuMulaiOksigen();
            $this->incrementVersion('modal-pemakaian-oksigen-ri');
            $this->dispatch('refresh-after-ri.saved', tab: 'observasi', subTab: 'oksigen');
            $this->dispatch('observasi-ri.jumlah-berubah', subTab: 'oksigen', jumlah: count($this->daftarPemakaianOksigen));
            $this->dispatch('toast', type: 'success', message: 'Pemakaian oksigen berhasil ditambahkan.');
            $this->jadwalkanObservasiLanjutanSatuSehat();
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    /**
     * Update waktu selesai untuk item pemakaian oksigen by waktuMulai (key).
     * Auto-compute durasi: "X jam Y menit" dari diff waktuMulai → waktuSelesai.
     *
     * Pakai waktuMulai sebagai key (bukan index) karena array sudah di-sort di render,
     * jadi index visual berbeda dari index storage.
     */
    public function updateTanggalWaktuSelesai(string $waktuMulai, string $waktuSelesai): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang.');
            return;
        }

        // Validasi format & after constraint
        $validator = Validator::make(
            ['waktuMulai' => $waktuMulai, 'waktuSelesai' => $waktuSelesai],
            [
                'waktuMulai' => 'required|date_format:d/m/Y H:i:s',
                'waktuSelesai' => 'required|date_format:d/m/Y H:i:s|after:waktuMulai',
            ],
            [
                'waktuMulai.required' => ':attribute tidak ditemukan.',
                'waktuMulai.date_format' => 'Format waktu mulai tidak valid.',
                'waktuSelesai.required' => ':attribute wajib diisi.',
                'waktuSelesai.date_format' => 'Format waktu selesai harus dd/mm/yyyy HH:ii:ss.',
                'waktuSelesai.after' => ':attribute harus setelah waktu mulai.',
            ],
            [
                'waktuMulai' => 'Waktu mulai',
                'waktuSelesai' => 'Waktu selesai',
            ],
        );

        if ($validator->fails()) {
            $this->dispatch('toast', type: 'error', message: $validator->errors()->first());
            return;
        }

        try {
            DB::transaction(function () use ($waktuMulai, $waktuSelesai) {
                $this->lockRIRow($this->riHdrNo);
                $data = $this->findDataRI($this->riHdrNo);
                if (empty($data)) {
                    throw new \RuntimeException('Data RI tidak ditemukan.');
                }

                $list = $data['observasi']['pemakaianOksigen']['pemakaianOksigenData'] ?? [];
                $found = false;

                // Hitung durasi otomatis — "X jam YY menit"
                $mulai = Carbon::createFromFormat('d/m/Y H:i:s', $waktuMulai, config('app.timezone'));
                $selesai = Carbon::createFromFormat('d/m/Y H:i:s', $waktuSelesai, config('app.timezone'));
                $totalMinutes = $mulai->diffInMinutes($selesai);
                $durasi = intdiv($totalMinutes, 60) . ' jam ' . str_pad((string) ($totalMinutes % 60), 2, '0', STR_PAD_LEFT) . ' menit';

                foreach ($list as &$row) {
                    if (trim((string) ($row['tanggalWaktuMulai'] ?? '')) === trim($waktuMulai)) {
                        $row['tanggalWaktuSelesai'] = $waktuSelesai;
                        $row['durasiPenggunaan'] = $durasi;
                        $found = true;
                        break;
                    }
                }
                unset($row);

                if (!$found) {
                    throw new \RuntimeException('Item dengan waktu mulai tersebut tidak ditemukan.');
                }

                $data['observasi']['pemakaianOksigen']['pemakaianOksigenData'] = array_values($list);
                $this->updateJsonRI($this->riHdrNo, $data);
                $this->muatDariDokumen($data);

                // Audit log
                $this->appendAdminLogRI((int) $this->riHdrNo, 'Update selesai Pemakaian Oksigen — ' . $waktuSelesai, 'MR');
            });

            $this->incrementVersion('modal-pemakaian-oksigen-ri');
            $this->dispatch('refresh-after-ri.saved', tab: 'observasi', subTab: 'oksigen');
            $this->dispatch('toast', type: 'success', message: 'Waktu selesai & durasi diperbarui.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal memperbarui: ' . $e->getMessage());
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

    public function removePemakaianOksigen(string $waktuMulai): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang.');
            return;
        }

        try {
            DB::transaction(function () use ($waktuMulai) {
                $this->lockRIRow($this->riHdrNo);
                $data = $this->findDataRI($this->riHdrNo);
                if (empty($data)) {
                    throw new \RuntimeException('Data RI tidak ditemukan.');
                }

                $data['observasi']['pemakaianOksigen']['pemakaianOksigenData'] = collect($data['observasi']['pemakaianOksigen']['pemakaianOksigenData'] ?? [])
                    ->reject(fn($r) => trim($r['tanggalWaktuMulai'] ?? '') === trim($waktuMulai))
                    ->values()
                    ->all();

                $this->updateJsonRI($this->riHdrNo, $data);
                $this->muatDariDokumen($data);

                // Audit log
                $this->appendAdminLogRI((int) $this->riHdrNo, 'Hapus Pemakaian Oksigen — mulai ' . $waktuMulai, 'MR');
            });

            $this->incrementVersion('modal-pemakaian-oksigen-ri');
            $this->dispatch('refresh-after-ri.saved', tab: 'observasi', subTab: 'oksigen');
            $this->dispatch('observasi-ri.jumlah-berubah', subTab: 'oksigen', jumlah: count($this->daftarPemakaianOksigen));
            $this->dispatch('toast', type: 'success', message: 'Pemakaian oksigen berhasil dihapus.');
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
        $this->daftarPemakaianOksigen = [];
        $this->reset(['formEntryOksigen']);
    }
};
?>

<div>
    <div class="flex flex-col w-full"
        wire:key="{{ $this->renderKey('modal-pemakaian-oksigen-ri', [$riHdrNo ?? 'new']) }}">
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
                    {{-- Enter-chain (pola e-resep): waktuMulai → jenisAlat → dosis → model → waktuSelesai → simpan.
                         Field detail "Lainnya" (kondisional) di luar rantai — pakai Tab bila perlu. --}}
                    <div class="grid grid-cols-12 gap-3">

                        {{-- Waktu Mulai (DEPAN) — auto-focus, Enter → jenis alat --}}
                        <div class="col-span-3">
                            <x-input-label value="Waktu Mulai *" class="mb-1" />
                            <div class="flex items-center gap-1">
                                <x-text-input wire:model="formEntryOksigen.tanggalWaktuMulai" :error="$errors->has('formEntryOksigen.tanggalWaktuMulai')"
                                    placeholder="dd/mm/yyyy HH:ii:ss" class="flex-1" x-ref="poWaktuMulai"
                                    x-init="$nextTick(() => $el.focus())"
                                    x-on:keydown.enter.prevent="$refs.poJenis.focus()" />
                                <x-now-button wire:click.prevent="setWaktuMulaiOksigen" />
                            </div>
                            <x-input-error :messages="$errors->get('formEntryOksigen.tanggalWaktuMulai')" class="mt-1" />
                        </div>

                        {{-- Jenis Alat Oksigen --}}
                        <div class="col-span-2">
                            <x-input-label value="Jenis Alat *" class="mb-1" />
                            <x-select-input wire:model="formEntryOksigen.jenisAlatOksigen" :error="$errors->has('formEntryOksigen.jenisAlatOksigen')" class="w-full"
                                x-ref="poJenis" x-on:keydown.enter.prevent="$refs.poDosis.focus()">
                                <option value="Nasal Kanul">Nasal Kanul</option>
                                <option value="Masker Sederhana">Masker Sederhana</option>
                                <option value="Ventilator Non-Invasif">Ventilator Non-Invasif</option>
                                <option value="Lainnya">Lainnya</option>
                            </x-select-input>
                            <x-input-error :messages="$errors->get('formEntryOksigen.jenisAlatOksigen')" class="mt-1" />
                        </div>

                        {{-- Detail Jenis Alat (jika Lainnya) --}}
                        @if ($formEntryOksigen['jenisAlatOksigen'] === 'Lainnya')
                            <div class="col-span-2">
                                <x-input-label value="Detail Alat" class="mb-1" />
                                <x-text-input wire:model="formEntryOksigen.jenisAlatOksigenDetail" :error="$errors->has('formEntryOksigen.jenisAlatOksigenDetail')"
                                    placeholder="Sebutkan..." class="w-full" />
                                <x-input-error :messages="$errors->get('formEntryOksigen.jenisAlatOksigenDetail')" class="mt-1" />
                            </div>
                        @endif

                        {{-- Dosis Oksigen --}}
                        <div class="col-span-2">
                            <x-input-label value="Dosis *" class="mb-1" />
                            <x-select-input wire:model="formEntryOksigen.dosisOksigen" :error="$errors->has('formEntryOksigen.dosisOksigen')" class="w-full"
                                x-ref="poDosis" x-on:keydown.enter.prevent="$refs.poModel.focus()">
                                <option value="1-2 L/menit">1-2 L/menit</option>
                                <option value="3-4 L/menit">3-4 L/menit</option>
                                <option value="2-6 L/menit (Nasal Kanul)">2-6 L/menit (Nasal Kanul)</option>
                                <option value="5-10 L/menit (Masker)">5-10 L/menit (Masker)</option>
                                <option value="Lainnya">Lainnya</option>
                            </x-select-input>
                            <x-input-error :messages="$errors->get('formEntryOksigen.dosisOksigen')" class="mt-1" />
                        </div>

                        {{-- Detail Dosis (jika Lainnya) --}}
                        @if ($formEntryOksigen['dosisOksigen'] === 'Lainnya')
                            <div class="col-span-2">
                                <x-input-label value="Detail Dosis" class="mb-1" />
                                <x-text-input wire:model="formEntryOksigen.dosisOksigenDetail" :error="$errors->has('formEntryOksigen.dosisOksigenDetail')"
                                    placeholder="cth: 6 L/menit" class="w-full" />
                                <x-input-error :messages="$errors->get('formEntryOksigen.dosisOksigenDetail')" class="mt-1" />
                            </div>
                        @endif

                        {{-- Model Penggunaan --}}
                        <div class="col-span-1">
                            <x-input-label value="Model" class="mb-1" />
                            <x-select-input wire:model="formEntryOksigen.modelPenggunaan" :error="$errors->has('formEntryOksigen.modelPenggunaan')" class="w-full"
                                x-ref="poModel" x-on:keydown.enter.prevent="$refs.poWaktuSelesai.focus()">
                                <option value="Kontinu">Kontinu</option>
                                <option value="Intermiten">Intermiten</option>
                            </x-select-input>
                            <x-input-error :messages="$errors->get('formEntryOksigen.modelPenggunaan')" class="mt-1" />
                        </div>

                        {{-- Durasi: auto-compute dari Waktu Mulai → Waktu Selesai, tidak perlu input manual --}}

                        {{-- Waktu Selesai (opsional) — field terakhir, Enter = simpan (pola #3: blur dulu) --}}
                        <div class="col-span-3">
                            <x-input-label value="Waktu Selesai" class="mb-1" />
                            <div class="flex items-center gap-1">
                                <x-text-input wire:model="formEntryOksigen.tanggalWaktuSelesai" :error="$errors->has('formEntryOksigen.tanggalWaktuSelesai')"
                                    placeholder="dd/mm/yyyy HH:ii:ss" class="flex-1" x-ref="poWaktuSelesai"
                                    x-on:keydown.enter.prevent="$el.blur(); $wire.addPemakaianOksigen()" />
                                <x-now-button wire:click.prevent="setWaktuSelesaiOksigen" />
                            </div>
                            <x-input-error :messages="$errors->get('formEntryOksigen.tanggalWaktuSelesai')" class="mt-1" />
                        </div>


                    </div>
                </div>
            @endif

            {{-- TABEL DATA --}}
            @php
                $daftarOksigen = $daftarPemakaianOksigen;
                $sortedOksigen = collect($daftarOksigen)
                    ->sortByDesc(
                        fn($item) => Carbon::createFromFormat(
                            'd/m/Y H:i:s',
                            $item['tanggalWaktuMulai'] ?? '01/01/2000 00:00:00',
                        )->timestamp,
                    )
                    ->values();

                // Normalizer durasi: kalau kosong atau format lama ("X,YY jam"), recompute dari mulai+selesai
                $formatDurasi = function (array $item): string {
                    $raw = trim((string) ($item['durasiPenggunaan'] ?? ''));
                    if (preg_match('/^\d+\s+jam\s+\d+\s+menit$/', $raw)) {
                        return $raw;
                    }
                    $mulai = $item['tanggalWaktuMulai'] ?? '';
                    $selesai = $item['tanggalWaktuSelesai'] ?? '';
                    if ($mulai && $selesai) {
                        try {
                            $m = Carbon::createFromFormat('d/m/Y H:i:s', $mulai, config('app.timezone'));
                            $s = Carbon::createFromFormat('d/m/Y H:i:s', $selesai, config('app.timezone'));
                            $t = $m->diffInMinutes($s);
                            return intdiv($t, 60) . ' jam ' . str_pad((string) ($t % 60), 2, '0', STR_PAD_LEFT) . ' menit';
                        } catch (\Throwable $e) {
                            // fall through ke raw
                        }
                    }
                    return $raw ?: '-';
                };
            @endphp

            <div
                class="overflow-hidden bg-canvas border border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                <div class="flex items-center justify-between px-4 py-3 border-b border-hairline dark:border-gray-700">
                    <h3 class="text-sm font-semibold text-body dark:text-gray-300">Riwayat Pemakaian Oksigen</h3>
                    <x-badge variant="gray">{{ count($daftarOksigen) }} item</x-badge>
                </div>
                <div class="overflow-x-auto rounded-2xl border border-hairline dark:border-gray-700">
                    <table class="min-w-full text-sm">
                        <thead class="bg-surface-card dark:bg-gray-800">
                            <tr class="text-xs font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">No</th>
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Waktu Mulai</th>
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Waktu Selesai</th>
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Jenis Alat</th>
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Dosis</th>
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Model</th>
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Durasi</th>
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Pemeriksa</th>
                                @if (!$isFormLocked)
                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700 text-center w-20">Hapus</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($sortedOksigen as $item)
                                @php
                                    $itemMulai = $item['tanggalWaktuMulai'] ?? '';
                                    $itemSelesai = $item['tanggalWaktuSelesai'] ?? '';
                                    $editKey = 'o2edit-' . md5($itemMulai);
                                @endphp
                                <tr wire:key="o2-{{ $itemMulai }}"
                                    class="border-b border-hairline dark:border-gray-700 hover:bg-surface-soft dark:hover:bg-gray-800/60"
                                    x-data="{ editing: false, val: '{{ $itemSelesai }}' }">
                                    <td class="px-4 py-3 text-muted dark:text-gray-400">{{ $loop->iteration }}
                                    </td>
                                    <td class="px-4 py-3 font-mono whitespace-nowrap">
                                        {{ $itemMulai ?: '-' }}</td>
                                    <td class="px-4 py-3 font-mono whitespace-nowrap">
                                        @if (!$isFormLocked && empty($itemSelesai))
                                            <div class="flex items-center gap-1">
                                                <input type="text" x-model="val"
                                                    placeholder="dd/mm/yyyy HH:ii:ss"
                                                    class="w-44 px-2 py-1 text-xs border rounded font-mono
                                                        border-hairline dark:border-gray-700 dark:bg-gray-800" />
                                                <button type="button"
                                                    x-on:click="
                                                        const d = new Date();
                                                        const pad = n => String(n).padStart(2, '0');
                                                        val = `${pad(d.getDate())}/${pad(d.getMonth()+1)}/${d.getFullYear()} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
                                                    "
                                                    class="px-2 py-1 text-[10px] rounded bg-gray-200 hover:bg-gray-300 dark:bg-gray-700 dark:hover:bg-gray-600"
                                                    title="Isi waktu sekarang">Now</button>
                                                <button type="button"
                                                    x-on:click="$wire.updateTanggalWaktuSelesai('{{ $itemMulai }}', val)"
                                                    class="px-2 py-1 text-[10px] rounded bg-emerald-600 hover:bg-emerald-700 text-white"
                                                    title="Simpan waktu selesai & hitung durasi">Set</button>
                                            </div>
                                        @elseif (!$isFormLocked && !empty($itemSelesai))
                                            <div class="flex items-center gap-1">
                                                <span x-show="!editing">{{ $itemSelesai }}</span>
                                                <input x-show="editing" type="text" x-model="val"
                                                    placeholder="dd/mm/yyyy HH:ii:ss"
                                                    class="w-44 px-2 py-1 text-xs border rounded font-mono
                                                        border-hairline dark:border-gray-700 dark:bg-gray-800" />
                                                <button type="button" x-show="!editing"
                                                    x-on:click="editing = true"
                                                    class="px-2 py-1 text-[10px] rounded bg-gray-200 hover:bg-gray-300 dark:bg-gray-700 dark:hover:bg-gray-600"
                                                    title="Ubah waktu selesai">Edit</button>
                                                <button type="button" x-show="editing"
                                                    x-on:click="$wire.updateTanggalWaktuSelesai('{{ $itemMulai }}', val); editing = false"
                                                    class="px-2 py-1 text-[10px] rounded bg-emerald-600 hover:bg-emerald-700 text-white">Set</button>
                                                <button type="button" x-show="editing"
                                                    x-on:click="editing = false; val = '{{ $itemSelesai }}'"
                                                    class="px-2 py-1 text-[10px] rounded bg-gray-200 hover:bg-gray-300 dark:bg-gray-700 dark:hover:bg-gray-600">Batal</button>
                                            </div>
                                        @else
                                            {{ $itemSelesai ?: '-' }}
                                        @endif
                                    </td>
                                    <td class="px-4 py-3">
                                        {{ $item['jenisAlatOksigen'] ?? '-' }}
                                        @if (($item['jenisAlatOksigen'] ?? '') === 'Lainnya' && !empty($item['jenisAlatOksigenDetail']))
                                            <span
                                                class="text-xs text-muted">({{ $item['jenisAlatOksigenDetail'] }})</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3">
                                        {{ $item['dosisOksigen'] ?? '-' }}
                                        @if (($item['dosisOksigen'] ?? '') === 'Lainnya' && !empty($item['dosisOksigenDetail']))
                                            <span
                                                class="text-xs text-muted">({{ $item['dosisOksigenDetail'] }})</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3">{{ $item['modelPenggunaan'] ?? '-' }}</td>
                                    <td class="px-4 py-3">{{ $formatDurasi($item) }}</td>
                                    <td class="px-4 py-3">{{ $item['pemeriksa'] ?? '-' }}</td>
                                    @if (!$isFormLocked)
                                        <td class="px-4 py-3 text-center">
                                            <x-hapus-button wire:click.prevent="removePemakaianOksigen('{{ $item['tanggalWaktuMulai'] }}')" confirm="Hapus data pemakaian oksigen ini?" />
                                        </td>
                                    @endif
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="{{ $isFormLocked ? 8 : 9 }}"
                                        class="px-4 py-8 text-center text-muted-soft">
                                        <svg class="w-8 h-8 mx-auto mb-2 opacity-40" fill="none"
                                            stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                                                d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                        </svg>
                                        Belum ada data pemakaian oksigen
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
