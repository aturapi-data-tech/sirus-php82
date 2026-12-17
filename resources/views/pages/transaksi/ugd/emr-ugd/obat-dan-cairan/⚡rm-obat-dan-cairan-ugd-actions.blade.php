<?php
// resources/views/pages/transaksi/ugd/emr-ugd/rm-obat-dan-cairan-ugd-actions.blade.php

use Livewire\Component;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use App\Support\Options\PermintaanDarahOptions;

new class extends Component {
    use EmrUGDTrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public bool $isFormLocked = false;
    public ?int $rjNo = null;

    /**
     * IRISAN dokumen: hanya `observasi.obatDanCairan.pemberianObatDanCairan`.
     *
     * Dokumen `datadaftarugd_json` utuh sengaja TIDAK disimpan di properti publik — properti
     * publik ikut snapshot Livewire dan dikirim bolak-balik tiap request. Untuk MENYIMPAN,
     * dokumen utuh tetap dibaca ulang dari DB di dalam transaksi + lock.
     */
    public array $daftarObatCairan = [];

    /**
     * Penanda dokumen sudah ter-muat: mengganti peran `dataDaftarUGD['regNo']` pada guard
     * reloadAfterUgdSaved() dan guard tampilan "Data UGD belum dimuat". Ikut ter-wipe saat
     * morph, persis seperti properti publik lainnya.
     */
    public ?string $regNoPasien = null;

    public array $renderVersions = [];

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->daftarObatCairan = $data['observasi']['obatDanCairan']['pemberianObatDanCairan'] ?? [];
        $this->regNoPasien = $data['regNo'] ?? null;
    }
    protected array $renderAreas = ['modal-obat-cairan-ugd'];

    // ── Form entry obat dan cairan ──
    // jenisPemberian: OBAT (obat/cairan dari LOV produk) | DARAH (transfusi). Entri lama tanpa kunci ini = obat.
    public array $obatDanCairan = [
        'jenisPemberian' => 'OBAT',
        'productId' => '',
        'namaObatAtauJenisCairan' => '',
        'jumlah' => '',
        'dosis' => '',
        'rute' => '',
        'keterangan' => '',
        'waktuPemberian' => '',
        'pemeriksa' => '',
        // khusus DARAH
        'golonganDarah' => '',
        'rhesus' => '',
        'nomorKantong' => '',
        'volumeDarah' => '',
    ];

    /* ===============================
     | MOUNT
     =============================== */
    /**
     * rjNo datang lewat PROP dari induk EMR UGD (seksi lahir di dalam @if($rjNo)),
     * bukan lagi lewat event open-rm-*: satu kali baca CLOB, tidak ada race urutan event.
     * Handler #[On] tetap dipertahankan untuk pemanggil dari luar modal.
     */
    public function mount(?int $rjNo = null): void
    {
        $this->registerAreas(['modal-obat-cairan-ugd']);

        if (filled($rjNo)) {
            $this->openObatDanCairan($rjNo);
        }
    }

    /* ===============================
     | LOV SELECTED — PRODUCT
     =============================== */
    #[On('lov.selected.obat-dan-cairan-ugd')]
    public function onProductSelected(?array $payload): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form dalam mode read-only.');
            return;
        }

        if (!$payload) {
            $this->obatDanCairan['productId'] = '';
            $this->obatDanCairan['namaObatAtauJenisCairan'] = '';
            return;
        }

        $this->obatDanCairan['productId'] = $payload['product_id'];
        $this->obatDanCairan['namaObatAtauJenisCairan'] = $payload['product_name'];
        $this->incrementVersion('modal-obat-cairan-ugd');
    }

    private function adalahDarah(): bool
    {
        return ($this->obatDanCairan['jenisPemberian'] ?? 'OBAT') === 'DARAH';
    }

    /** Ganti jenis pemberian → isian jenis sebelumnya dikosongkan, hanya waktu yang dibawa. */
    public function updatedObatDanCairan(mixed $nilai, ?string $kunci = null): void
    {
        if ($kunci !== 'jenisPemberian') {
            return;
        }

        $jenisPemberian = $this->adalahDarah() ? 'DARAH' : 'OBAT';
        $waktuPemberian = $this->obatDanCairan['waktuPemberian'] ?? '';
        $this->resetObatForm();
        $this->obatDanCairan['jenisPemberian'] = $jenisPemberian;
        $this->obatDanCairan['waktuPemberian'] = $waktuPemberian;
        $this->incrementVersion('modal-obat-cairan-ugd');
    }

    /* ===============================
     | OPEN
     =============================== */
    #[On('open-rm-obat-dan-cairan-ugd')]
    public function openObatDanCairan(int $rjNo): void
    {
        if (empty($rjNo)) {
            return;
        }

        $this->rjNo = $rjNo;
        $this->resetForm();
        $this->resetValidation();

        $data = $this->findDataUGD($rjNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data UGD tidak ditemukan.');
            return;
        }

        $this->muatDariDokumen($data);

        // Generate ID untuk data lama yang belum ada ID
        $this->generateIds();

        $this->isFormLocked = $this->checkEmrUGDStatus($rjNo);

        // Set waktu default
        $this->setWaktuPemberian();

        $this->incrementVersion('modal-obat-cairan-ugd');
    }

    /* ===============================
     | RELOAD SETELAH SIMPAN EMR GLOBAL
     | Simpan SOAP mem-morph parent EMR → komponen pasif (tak dapat event save) ikut
     | ter-wipe ("Data UGD belum dimuat"). Muat ulang HANYA bila memang ter-wipe
     | (regNoPasien hilang), supaya entri berjalan tak ke-reset.
     =============================== */
    #[On('refresh-after-ugd.saved')]
    public function reloadAfterUgdSaved(): void
    {
        if (empty($this->rjNo) || !empty($this->regNoPasien)) {
            return;
        }

        $this->openObatDanCairan((int) $this->rjNo);
    }

    /* ===============================
     | VALIDATION
     =============================== */
    protected function rules(): array
    {
        if ($this->adalahDarah()) {
            return [
                'obatDanCairan.namaObatAtauJenisCairan' => 'required|max:100',
                'obatDanCairan.golonganDarah' => 'required|in:' . implode(',', array_keys(PermintaanDarahOptions::GOLONGAN)),
                'obatDanCairan.rhesus' => 'required|in:' . implode(',', array_keys(PermintaanDarahOptions::RHESUS)),
                'obatDanCairan.nomorKantong' => 'required|max:50',
                'obatDanCairan.volumeDarah' => 'required|numeric|min:1',
                'obatDanCairan.waktuPemberian' => 'required|date_format:d/m/Y H:i:s',
                'obatDanCairan.pemeriksa' => 'required',
            ];
        }

        return [
            'obatDanCairan.namaObatAtauJenisCairan' => 'required',
            'obatDanCairan.jumlah' => 'required|numeric',
            'obatDanCairan.dosis' => 'required',
            'obatDanCairan.rute' => 'required',
            'obatDanCairan.keterangan' => 'required',
            'obatDanCairan.waktuPemberian' => 'required|date_format:d/m/Y H:i:s',
            'obatDanCairan.pemeriksa' => 'required',
        ];
    }

    protected function messages(): array
    {
        return [
            'obatDanCairan.namaObatAtauJenisCairan.required' => ':attribute wajib diisi.',
            'obatDanCairan.jumlah.required' => ':attribute wajib diisi.',
            'obatDanCairan.jumlah.numeric' => ':attribute harus berupa angka.',
            'obatDanCairan.dosis.required' => ':attribute wajib diisi.',
            'obatDanCairan.rute.required' => ':attribute wajib diisi.',
            'obatDanCairan.keterangan.required' => ':attribute wajib diisi.',
            'obatDanCairan.waktuPemberian.required' => ':attribute wajib diisi.',
            'obatDanCairan.waktuPemberian.date_format' => ':attribute harus format dd/mm/yyyy HH:ii:ss.',
            'obatDanCairan.pemeriksa.required' => ':attribute wajib diisi.',
            'obatDanCairan.namaObatAtauJenisCairan.max' => ':attribute maksimal :max karakter.',
            'obatDanCairan.golonganDarah.required' => ':attribute wajib dipilih.',
            'obatDanCairan.golonganDarah.in' => ':attribute tidak sesuai pilihan.',
            'obatDanCairan.rhesus.required' => ':attribute wajib dipilih.',
            'obatDanCairan.rhesus.in' => ':attribute tidak sesuai pilihan.',
            'obatDanCairan.nomorKantong.required' => ':attribute wajib diisi.',
            'obatDanCairan.nomorKantong.max' => ':attribute maksimal :max karakter.',
            'obatDanCairan.volumeDarah.required' => ':attribute wajib diisi.',
            'obatDanCairan.volumeDarah.numeric' => ':attribute harus berupa angka.',
            'obatDanCairan.volumeDarah.min' => ':attribute minimal :min cc.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'obatDanCairan.namaObatAtauJenisCairan' => $this->adalahDarah() ? 'Jenis darah' : 'Nama obat / jenis cairan',
            'obatDanCairan.jumlah' => 'Jumlah',
            'obatDanCairan.dosis' => 'Dosis',
            'obatDanCairan.rute' => 'Rute pemberian',
            'obatDanCairan.keterangan' => 'Keterangan',
            'obatDanCairan.waktuPemberian' => 'Waktu pemberian',
            'obatDanCairan.pemeriksa' => 'Pemberi',
            'obatDanCairan.golonganDarah' => 'Golongan darah',
            'obatDanCairan.rhesus' => 'Rhesus',
            'obatDanCairan.nomorKantong' => 'Nomor kantong',
            'obatDanCairan.volumeDarah' => 'Volume',
        ];
    }

    /* ===============================
     | ADD OBAT DAN CAIRAN
     =============================== */
    #[On('save-rm-obat-dan-cairan-ugd')]
    public function addObatDanCairan(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menyimpan.');
            return;
        }

        $this->obatDanCairan['pemeriksa'] = auth()->user()->myuser_name ?? '';
        $this->validateWithToast();
        $entriBaru = $this->susunEntri();

        try {
            DB::transaction(function () use ($entriBaru) {
                // 1. Lock row dulu
                $this->lockUGDRow($this->rjNo);

                // 2. Baca data terkini setelah lock
                $data = $this->findDataUGD($this->rjNo);
                if (empty($data)) {
                    throw new \RuntimeException('Data UGD tidak ditemukan, simpan dibatalkan.');
                }

                // 3. Inisialisasi struktur jika belum ada
                $data['observasi']['obatDanCairan'] ??= [
                    'pemberianObatDanCairanTab' => 'Pemberian Obat Dan Cairan',
                    'pemberianObatDanCairan' => [],
                ];
                $data['observasi']['obatDanCairan']['pemberianObatDanCairan'] ??= [];

                // 4. Cek duplikasi waktu
                $exists = collect($data['observasi']['obatDanCairan']['pemberianObatDanCairan'])->firstWhere('waktuPemberian', $this->obatDanCairan['waktuPemberian']);

                if ($exists) {
                    throw new \RuntimeException('Data pada waktu tersebut sudah ada.');
                }

                // 5. Tambah entry baru
                $data['observasi']['obatDanCairan']['pemberianObatDanCairan'][] = array_merge(['id' => uniqid('obat_')], $entriBaru);
                $data['observasi']['obatDanCairan']['pemberianObatDanCairan'] = array_values($data['observasi']['obatDanCairan']['pemberianObatDanCairan']);

                // 6. Simpan JSON
                $this->updateJsonUGD($this->rjNo, $data);
                $this->muatDariDokumen($data);
                $this->generateIds();

                // 7. Audit log (rekam medis)
                $this->appendAdminLogUGD((int) $this->rjNo, 'Tambah Obat, Cairan & Darah UGD: ' . $this->obatDanCairan['namaObatAtauJenisCairan'] . ' (' . $this->obatDanCairan['waktuPemberian'] . ')', 'MR');
            });

            // 7. Reset form + notify — di luar transaksi
            $this->resetObatForm();
            $this->setWaktuPemberian();
            $this->incrementVersion('modal-obat-cairan-ugd');
            $this->dispatch('toast', type: 'success', message: 'Obat, Cairan & Darah berhasil ditambahkan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    /**
     * Entri yang disimpan. Darah tetap mengisi kolom lama (jumlah, dosis, rute) supaya Rekam Medis dan
     * lembar Monitoring Harian membacanya tanpa cabang khusus; obat tidak membawa kolom darah.
     */
    private function susunEntri(): array
    {
        if (!$this->adalahDarah()) {
            return array_diff_key($this->obatDanCairan, array_flip(['golonganDarah', 'rhesus', 'nomorKantong', 'volumeDarah']));
        }

        $volumeDarah = trim((string) $this->obatDanCairan['volumeDarah']);

        return array_merge($this->obatDanCairan, [
            'productId' => '',
            'namaObatAtauJenisCairan' => trim((string) $this->obatDanCairan['namaObatAtauJenisCairan']),
            'nomorKantong' => trim((string) $this->obatDanCairan['nomorKantong']),
            'volumeDarah' => $volumeDarah,
            'jumlah' => '1',
            'dosis' => $volumeDarah . ' cc',
            'rute' => 'IV',
        ]);
    }

    /* ===============================
     | REMOVE OBAT DAN CAIRAN
     =============================== */
    public function removeObatDanCairan(string $waktuPemberian): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menghapus.');
            return;
        }

        try {
            DB::transaction(function () use ($waktuPemberian) {
                // 1. Lock row dulu
                $this->lockUGDRow($this->rjNo);

                // 2. Baca data terkini setelah lock
                $data = $this->findDataUGD($this->rjNo);
                if (empty($data)) {
                    throw new \RuntimeException('Data UGD tidak ditemukan.');
                }

                if (!isset($data['observasi']['obatDanCairan']['pemberianObatDanCairan'])) {
                    throw new \RuntimeException('Data obat, cairan & darah tidak ditemukan.');
                }

                // 3. Capture identifier (nama obat) sebelum dihapus untuk audit log
                $deleted = collect($data['observasi']['obatDanCairan']['pemberianObatDanCairan'])
                    ->firstWhere('waktuPemberian', $waktuPemberian);
                $namaObat = $deleted['namaObatAtauJenisCairan'] ?? '-';

                // 4. Hapus berdasarkan waktu pemberian
                $data['observasi']['obatDanCairan']['pemberianObatDanCairan'] = collect($data['observasi']['obatDanCairan']['pemberianObatDanCairan'])
                    ->reject(fn($row) => (string) ($row['waktuPemberian'] ?? '') === (string) $waktuPemberian)
                    ->values()
                    ->all();

                // 5. Simpan JSON
                $this->updateJsonUGD($this->rjNo, $data);
                $this->muatDariDokumen($data);
                $this->generateIds();

                // 6. Audit log (rekam medis)
                $this->appendAdminLogUGD((int) $this->rjNo, 'Hapus Obat, Cairan & Darah UGD: ' . $namaObat . ' (' . $waktuPemberian . ')', 'MR');
            });

            // 5. Notify — di luar transaksi
            $this->incrementVersion('modal-obat-cairan-ugd');
            $this->dispatch('toast', type: 'success', message: 'Obat, Cairan & Darah berhasil dihapus.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghapus: ' . $e->getMessage());
        }
    }

    /* ===============================
     | COPY OBAT DAN CAIRAN → FORM
     | Salin data baris ke form entri baru (pola copyCPPT). Waktu di-set ulang ke
     | sekarang agar tidak bentrok duplikasi, pemeriksa dikosongkan (diisi saat Simpan).
     =============================== */
    public function copyObatDanCairan(string $id): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menyalin.');
            return;
        }

        $row = collect($this->daftarObatCairan)
            ->first(fn($r) => (string) ($r['id'] ?? '') === (string) $id);

        if (!$row) {
            $this->dispatch('toast', type: 'error', message: 'Data obat, cairan & darah tidak ditemukan.');
            return;
        }

        $this->obatDanCairan = array_merge($this->obatDanCairan, [
            'jenisPemberian' => $row['jenisPemberian'] ?? 'OBAT',
            'golonganDarah' => $row['golonganDarah'] ?? '',
            'rhesus' => $row['rhesus'] ?? '',
            'volumeDarah' => $row['volumeDarah'] ?? '',
            'nomorKantong' => '', // beda kantong, beda nomor: selalu diisi ulang
            'productId' => $row['productId'] ?? '',
            'namaObatAtauJenisCairan' => $row['namaObatAtauJenisCairan'] ?? '',
            'jumlah' => $row['jumlah'] ?? '',
            'dosis' => $row['dosis'] ?? '',
            'rute' => $row['rute'] ?? '',
            'keterangan' => $row['keterangan'] ?? '',
            'pemeriksa' => '',
        ]);

        // Waktu baru (hindari bentrok duplikasi waktu)
        $this->setWaktuPemberian();
        $this->resetValidation();
        $this->incrementVersion('modal-obat-cairan-ugd');
        $this->dispatch('toast', type: 'success', message: 'Data disalin ke form. Sesuaikan lalu klik Tambah.');
    }

    /* ===============================
     | SET WAKTU
     =============================== */
    public function setWaktuPemberian(): void
    {
        $this->obatDanCairan['waktuPemberian'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
    }

    /* ===============================
     | HELPERS
     =============================== */
    private function resetObatForm(): void
    {
        $this->reset(['obatDanCairan']);
        $this->resetValidation();
    }

    private function generateIds(): void
    {
        foreach ($this->daftarObatCairan as &$item) {
            $item['id'] ??= uniqid('obat_');
        }
        unset($item);
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->daftarObatCairan = [];
        $this->regNoPasien = null;
        $this->reset(['obatDanCairan']);
    }
};
?>

<div>
    <div class="flex flex-col w-full" wire:key="{{ $this->renderKey('modal-obat-cairan-ugd', [$rjNo ?? 'new']) }}">
        <div
            class="w-full p-4 space-y-6 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">

            @if ($isFormLocked)
                <div
                    class="flex items-center gap-2 px-4 py-2.5 text-base font-medium text-amber-700 bg-amber-50 border border-amber-200 rounded-xl dark:bg-amber-900/20 dark:border-amber-600 dark:text-amber-300">
                    <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                    </svg>
                    EMR terkunci — data tidak dapat diubah.
                </div>
            @endif

            @if (filled($regNoPasien))

                {{-- FORM INPUT --}}
                @if (!$isFormLocked)
                    <div
                        class="p-4 border border-hairline rounded-2xl dark:border-gray-700 bg-surface-soft dark:bg-gray-800/40">

                        {{-- Jenis pemberian: mati = obat/cairan (LOV produk), nyala = darah. Darah TIDAK ada di master obat. --}}
                        <div class="mb-3">
                            <x-toggle wire:model.live="obatDanCairan.jenisPemberian" trueValue="DARAH" falseValue="OBAT" label="Transfusi Darah" />
                        </div>

                        @if (($obatDanCairan['jenisPemberian'] ?? 'OBAT') === 'DARAH')
                            {{-- Form darah. Enter-chain: waktu → jenis → golongan → rhesus → nomor kantong → volume → keterangan → simpan.
                                 Satu entri = satu kantong. --}}
                            <div class="flex flex-wrap items-start gap-2" wire:key="td-form-{{ $rjNo }}">
                                <div class="w-56">
                                    <x-input-label value="Waktu *" class="mb-1" />
                                    <div class="flex items-center gap-1">
                                        <x-text-input wire:model="obatDanCairan.waktuPemberian" :error="$errors->has('obatDanCairan.waktuPemberian')"
                                            placeholder="dd/mm/yyyy hh:mm:ss" class="flex-1" x-init="$nextTick(() => $el.focus())"
                                            x-on:keydown.enter.prevent="document.getElementById('jenis-darah-ugd')?.focus()" />
                                        <x-now-button wire:click.prevent="setWaktuPemberian" />
                                    </div>
                                    <x-input-error :messages="$errors->get('obatDanCairan.waktuPemberian')" class="mt-1" />
                                </div>

                                <div class="flex-[2] min-w-[240px]">
                                    <x-input-label value="Jenis Darah *" class="mb-1" />
                                    <x-combobox wireModel="obatDanCairan.namaObatAtauJenisCairan" :options="PermintaanDarahOptions::JENIS_DIBERIKAN"
                                        placeholder="Pilih / ketik jenis darah" inputId="jenis-darah-ugd" enterAction="$refs.tdGolongan.focus()"
                                        maxlength="100" judulDaftar="jenis darah" :error="$errors->has('obatDanCairan.namaObatAtauJenisCairan')" />
                                    <x-input-error :messages="$errors->get('obatDanCairan.namaObatAtauJenisCairan')" class="mt-1" />
                                </div>

                                <div class="w-28">
                                    <x-input-label value="Golongan *" class="mb-1" />
                                    <x-select-input wire:model="obatDanCairan.golonganDarah" :error="$errors->has('obatDanCairan.golonganDarah')"
                                        x-ref="tdGolongan" x-on:keydown.enter.prevent="$refs.tdRhesus.focus()">
                                        <option value="">-</option>
                                        @foreach (PermintaanDarahOptions::GOLONGAN as $nilai => $label)
                                            <option value="{{ $nilai }}">{{ $label }}</option>
                                        @endforeach
                                    </x-select-input>
                                    <x-input-error :messages="$errors->get('obatDanCairan.golonganDarah')" class="mt-1" />
                                </div>

                                <div class="w-36">
                                    <x-input-label value="Rhesus *" class="mb-1" />
                                    <x-select-input wire:model="obatDanCairan.rhesus" :error="$errors->has('obatDanCairan.rhesus')"
                                        x-ref="tdRhesus" x-on:keydown.enter.prevent="$refs.tdKantong.focus()">
                                        <option value="">-</option>
                                        @foreach (PermintaanDarahOptions::RHESUS as $nilai => $label)
                                            <option value="{{ $nilai }}">{{ $label }}</option>
                                        @endforeach
                                    </x-select-input>
                                    <x-input-error :messages="$errors->get('obatDanCairan.rhesus')" class="mt-1" />
                                </div>

                                <div class="w-44">
                                    <x-input-label value="Nomor Kantong *" class="mb-1" />
                                    <x-text-input wire:model="obatDanCairan.nomorKantong" :error="$errors->has('obatDanCairan.nomorKantong')"
                                        placeholder="Nomor kantong" maxlength="50" class="w-full" x-ref="tdKantong"
                                        x-on:keydown.enter.prevent="$refs.tdVolume.focus()" />
                                    <x-input-error :messages="$errors->get('obatDanCairan.nomorKantong')" class="mt-1" />
                                </div>

                                <div class="w-28">
                                    <x-input-label value="Volume (cc) *" class="mb-1" />
                                    <x-text-input type="number" min="1" step="any" wire:model="obatDanCairan.volumeDarah" :error="$errors->has('obatDanCairan.volumeDarah')"
                                        placeholder="cc" class="w-full" x-ref="tdVolume" x-on:keydown.enter.prevent="$refs.tdKeterangan.focus()" />
                                    <x-input-error :messages="$errors->get('obatDanCairan.volumeDarah')" class="mt-1" />
                                </div>

                                <div class="flex-[1] min-w-[150px]">
                                    <x-input-label value="Keterangan" class="mb-1" />
                                    <x-text-input wire:model="obatDanCairan.keterangan" :error="$errors->has('obatDanCairan.keterangan')"
                                        placeholder="Keterangan..." class="w-full" x-ref="tdKeterangan"
                                        x-on:keydown.enter.prevent="$el.blur(); $wire.addObatDanCairan()" />
                                    <x-input-error :messages="$errors->get('obatDanCairan.keterangan')" class="mt-1" />
                                </div>
                            </div>
                            <p class="mt-2 text-xs text-muted dark:text-gray-400">
                                Satu entri untuk satu kantong. Tekan <span class="px-1.5 py-0.5 font-semibold rounded border border-hairline bg-canvas text-body dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200">Enter</span>
                                di Keterangan untuk menyimpan.
                            </p>
                        @endif

                        {{-- LOV Fase 1: SELALU dirender, cuma disembunyikan (hidden) saat Fase 2.
                             INTI FIX: komponen nested (LOV) TIDAK di-insert/remove lewat morph saat fase
                             berganti — itu yang bikin LOV gagal mount (setelah Tambah) atau grid tak muncul
                             (setelah Simpan EMR). Grid Fase 2 di bawah tetap kondisional (HTML biasa → morph
                             aman menambah/menghapusnya). --}}
                        <div @class(['hidden' => !empty($obatDanCairan['productId']) || ($obatDanCairan['jenisPemberian'] ?? 'OBAT') === 'DARAH'])>
                            <livewire:lov.product.lov-product target="obat-dan-cairan-ugd"
                                label="Nama Obat / Jenis Cairan" placeholder="Ketik nama/kode obat atau cairan..."
                                wire:key="lov-obat-cairan-ugd-{{ $rjNo }}-{{ $renderVersions['modal-obat-cairan-ugd'] ?? 0 }}" />
                        </div>

                        @if (!empty($obatDanCairan['productId']) && ($obatDanCairan['jenisPemberian'] ?? 'OBAT') !== 'DARAH')
                            {{-- Fase 2: form isian (HTML biasa, morph aman menambah/menghapus). Enter-chain seperti RI:
                                 waktu → jumlah → dosis → rute → keterangan → simpan. Kolom pendek berlebar tetap;
                                 sisanya 2:1 untuk nama obat (terpanjang 31 huruf) dan keterangan. --}}
                            <div class="flex flex-wrap items-start gap-2" wire:key="oc-fase2-{{ $rjNo }}">

                                {{-- Waktu Pemberian (DEPAN) — auto-focus, Enter → jumlah --}}
                                <div wire:key="oc-f2-waktu" class="w-56">
                                    <x-input-label value="Waktu *" class="mb-1" />
                                    <div class="flex items-center gap-1">
                                        <x-text-input wire:model="obatDanCairan.waktuPemberian" :error="$errors->has('obatDanCairan.waktuPemberian')"
                                            placeholder="dd/mm/yyyy hh:mm:ss" class="grow" x-ref="ocWaktu"
                                            x-init="$nextTick(() => $el.focus())"
                                            x-on:keydown.enter.prevent="$refs.ocJumlah?.focus()" />
                                        <x-now-button wire:click.prevent="setWaktuPemberian" />
                                    </div>
                                    <x-input-error :messages="$errors->get('obatDanCairan.waktuPemberian')" class="mt-1" />
                                </div>

                                {{-- Nama Obat (disabled) + tombol Ganti --}}
                                <div wire:key="oc-f2-nama" class="flex-[2] min-w-[280px]">
                                    <x-input-label value="Nama Obat / Jenis Cairan *" class="mb-1" />
                                    <div class="flex items-center gap-2">
                                        <x-text-input wire:model="obatDanCairan.namaObatAtauJenisCairan" :error="$errors->has('obatDanCairan.namaObatAtauJenisCairan')" disabled
                                            title="{{ $obatDanCairan['namaObatAtauJenisCairan'] }}" class="grow" />
                                        <x-secondary-button type="button"
                                            wire:click="$set('obatDanCairan.productId', '')"
                                            class="px-2 text-xs whitespace-nowrap shrink-0">
                                            <x-ikon nama="ubah" ukuran="w-3.5 h-3.5" />
                                            Ganti
                                        </x-secondary-button>
                                    </div>
                                    <x-input-error :messages="$errors->get('obatDanCairan.namaObatAtauJenisCairan')" class="mt-1" />
                                </div>

                                {{-- Jumlah --}}
                                <div wire:key="oc-f2-jumlah" class="w-20">
                                    <x-input-label value="Jumlah *" class="mb-1" />
                                    <x-text-input wire:model="obatDanCairan.jumlah" :error="$errors->has('obatDanCairan.jumlah')" placeholder="Jumlah"
                                        class="w-full" x-ref="ocJumlah"
                                        x-on:keydown.enter.prevent="$refs.ocDosis?.focus()" />
                                    <x-input-error :messages="$errors->get('obatDanCairan.jumlah')" class="mt-1" />
                                </div>

                                {{-- Dosis --}}
                                <div wire:key="oc-f2-dosis" class="w-28">
                                    <x-input-label value="Dosis *" class="mb-1" />
                                    <x-text-input wire:model="obatDanCairan.dosis" :error="$errors->has('obatDanCairan.dosis')" placeholder="Dosis" class="w-full"
                                        x-ref="ocDosis" x-on:keydown.enter.prevent="$refs.ocRute?.focus()" />
                                    <x-input-error :messages="$errors->get('obatDanCairan.dosis')" class="mt-1" />
                                </div>

                                {{-- Rute --}}
                                <div wire:key="oc-f2-rute" class="w-28">
                                    <x-input-label value="Rute *" class="mb-1" />
                                    <x-text-input wire:model="obatDanCairan.rute" :error="$errors->has('obatDanCairan.rute')" placeholder="IV / PO"
                                        class="w-full" x-ref="ocRute"
                                        x-on:keydown.enter.prevent="$refs.ocKeterangan?.focus()" />
                                    <x-input-error :messages="$errors->get('obatDanCairan.rute')" class="mt-1" />
                                </div>

                                {{-- Keterangan — field terakhir, Enter = simpan --}}
                                <div wire:key="oc-f2-ket" class="flex-[1] min-w-[150px]">
                                    <x-input-label value="Keterangan *" class="mb-1" />
                                    <x-text-input wire:model="obatDanCairan.keterangan" :error="$errors->has('obatDanCairan.keterangan')"
                                        placeholder="Keterangan..." class="w-full" x-ref="ocKeterangan"
                                        x-on:keydown.enter.prevent="$el.blur(); $wire.addObatDanCairan()" />
                                    <x-input-error :messages="$errors->get('obatDanCairan.keterangan')" class="mt-1" />
                                </div>

                            </div>
                            {{-- Petunjuk Enter: form ini tanpa tombol simpan, dan Simpan di kaki EMR tidak menyimpannya --}}
                            <p class="mt-2 text-xs text-muted dark:text-gray-400">
                                Tekan <span class="px-1.5 py-0.5 font-semibold rounded border border-hairline bg-canvas text-body dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200">Enter</span>
                                di Keterangan untuk menyimpan.
                            </p>
                        @endif
                    </div>
                @endif

                {{-- TABEL DATA --}}
                @php
                    $daftarObat = $daftarObatCairan;
                    $sortedObat = collect($daftarObat)
                        ->sortByDesc(
                            fn($item) => \Carbon\Carbon::createFromFormat(
                                'd/m/Y H:i:s',
                                $item['waktuPemberian'] ?? '01/01/2000 00:00:00',
                            )->timestamp,
                        )
                        ->values();
                @endphp

                <div
                    class="overflow-hidden bg-canvas border border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                    <div
                        class="flex items-center justify-between px-4 py-3 border-b border-hairline dark:border-gray-700">
                        <h3 class="text-base font-semibold text-body dark:text-gray-300">Daftar Pemberian Obat,
                            Cairan &amp; Darah</h3>
                        <x-badge variant="gray">{{ count($daftarObat) }} item</x-badge>
                    </div>
                    <div class="overflow-x-auto rounded-2xl border border-hairline dark:border-gray-700">
                        <table class="min-w-full text-sm">
                            <thead class="bg-surface-card dark:bg-gray-800">
                                <tr class="text-xs font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">No</th>
                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Waktu / Pemberi</th>
                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Nama Obat / Cairan / Darah</th>
                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700 text-center">Jumlah</th>
                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Dosis</th>
                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Rute</th>
                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Keterangan</th>
                                    @if (!$isFormLocked)
                                        <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700 text-center w-28">Aksi</th>
                                    @endif
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($sortedObat as $item)
                                    <tr wire:key="obat-{{ $item['id'] ?? $item['waktuPemberian'] }}"
                                        class="border-b border-hairline dark:border-gray-700 hover:bg-surface-soft dark:hover:bg-gray-800/60">
                                        <td class="px-4 py-3 text-muted dark:text-gray-400">{{ $loop->iteration }}
                                        </td>
                                        <td class="px-4 py-3 whitespace-nowrap">
                                            <div class="text-sm font-medium text-ink dark:text-gray-100">
                                                {{ $item['waktuPemberian'] ?? '-' }}</div>
                                            <div class="text-sm text-muted-soft">{{ $item['pemeriksa'] ?? '-' }}</div>
                                        </td>
                                        <td
                                            class="px-4 py-3 font-medium text-ink dark:text-gray-200 whitespace-nowrap">
                                            {{ $item['namaObatAtauJenisCairan'] ?? '-' }}
                                            @if (($item['jenisPemberian'] ?? '') === 'DARAH')
                                                <div class="text-xs font-normal text-muted dark:text-gray-400">
                                                    Gol. {{ $item['golonganDarah'] ?? '-' }}{{ $item['rhesus'] ?? '' }} · Kantong {{ $item['nomorKantong'] ?? '-' }}
                                                </div>
                                            @endif
                                        </td>
                                        <td class="px-4 py-3 text-center text-body dark:text-gray-300">
                                            {{ $item['jumlah'] ?? '-' }}</td>
                                        <td class="px-4 py-3 text-body dark:text-gray-300 whitespace-nowrap">
                                            {{ $item['dosis'] ?? '-' }}</td>
                                        <td class="px-4 py-3 text-body dark:text-gray-300 whitespace-nowrap">
                                            {{ $item['rute'] ?? '-' }}</td>
                                        <td class="px-4 py-3 text-body dark:text-gray-300">
                                            {{ $item['keterangan'] ?? '-' }}</td>
                                        @if (!$isFormLocked)
                                            <td class="px-4 py-3">
                                                <div class="flex items-center justify-center gap-2">
                                                    <x-outline-button type="button"
                                                        wire:click.prevent="copyObatDanCairan('{{ $item['id'] ?? '' }}')"
                                                        wire:loading.attr="disabled"
                                                        class="!text-blue-600 !bg-blue-50 !border-blue-200 hover:!bg-blue-100 hover:!text-blue-700 hover:!border-blue-300 dark:!text-blue-400 dark:!bg-blue-900/20 dark:!border-blue-800/30 dark:hover:!bg-blue-900/30 dark:hover:!text-blue-300"
                                                        title="Salin ke form">
                                                        <svg class="w-5 h-5" fill="none" stroke="currentColor"
                                                            viewBox="0 0 24 24">
                                                            <path stroke-linecap="round" stroke-linejoin="round"
                                                                stroke-width="2"
                                                                d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z" />
                                                        </svg>
                                                    </x-outline-button>
                                                    <x-hapus-button wire:click.prevent="removeObatDanCairan('{{ $item['waktuPemberian'] }}')" confirm="Hapus data obat, cairan & darah ini?" />
                                                </div>
                                            </td>
                                        @endif
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="{{ $isFormLocked ? 7 : 8 }}"
                                            class="px-4 py-8 text-center text-muted-soft">
                                            <svg class="w-8 h-8 mx-auto mb-2 opacity-40" fill="none"
                                                stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round"
                                                    stroke-width="1.5"
                                                    d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                            </svg>
                                            Belum ada data pemberian obat, cairan &amp; darah
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            @else
                <div class="flex flex-col items-center justify-center py-16 text-gray-300 dark:text-gray-600">
                    <svg class="w-10 h-10 mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                            d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                    </svg>
                    <p class="text-base font-medium">Data UGD belum dimuat</p>
                </div>
            @endif

        </div>
    </div>
</div>
