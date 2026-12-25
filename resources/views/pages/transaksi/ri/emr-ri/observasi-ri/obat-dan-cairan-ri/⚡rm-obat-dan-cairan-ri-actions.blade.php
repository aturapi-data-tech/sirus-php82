<?php
// resources/views/pages/transaksi/ri/emr-ri/rm-obat-dan-cairan-ri-actions.blade.php

use Livewire\Component;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Services\SatuSehat\AntreanSatuSehat;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use App\Support\Options\PermintaanDarahOptions;
use App\Support\Options\CairanMasukOptions;

new class extends Component {
    use EmrRITrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public bool $isFormLocked = false;
    public ?int $riHdrNo = null;

    /**
     * IRISAN dokumen: hanya `observasi.obatDanCairan.pemberianObatDanCairan`.
     *
     * Dokumen `datadaftarri_json` utuh sengaja TIDAK disimpan di properti publik — properti
     * publik ikut snapshot Livewire dan dikirim bolak-balik tiap request, dan dokumen EMR RI
     * satu episode bisa ratusan KB (PayloadTooLargeException). Untuk MENYIMPAN, dokumen utuh
     * tetap dibaca ulang dari DB di dalam transaksi + lock (lihat addObatDanCairan()).
     */
    public array $daftarObatCairan = [];

    public array $renderVersions = [];

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->daftarObatCairan = $data['observasi']['obatDanCairan']['pemberianObatDanCairan'] ?? [];
    }
    protected array $renderAreas = ['modal-obat-cairan-ri'];

    // ── Form entry obat dan cairan ──
    // jenisPemberian: OBAT (obat/cairan dari LOV produk) | DARAH (transfusi) | ORAL / NGT (minum lewat mulut / cairan lewat selang, bukan obat). Entri lama tanpa kunci ini = obat.
    // volumeMasuk (cc, boleh kosong) + jalurMasuk (PARENTERAL/ORAL/NGT) = cairan masuk untuk balance (CairanMasukOptions).
    public array $obatDanCairan = [
        'jenisPemberian' => 'OBAT',
        'productId' => '',
        'namaObatAtauJenisCairan' => '',
        'jumlah' => '',
        'dosis' => '',
        'rute' => '',
        'keterangan' => '',
        'volumeMasuk' => '',
        'jalurMasuk' => 'PARENTERAL',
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
    public function mount(): void
    {
        $this->registerAreas(['modal-obat-cairan-ri']);
    }

    /* ===============================
     | LOV SELECTED — PRODUCT
     =============================== */
    #[On('lov.selected.obat-dan-cairan-ri')]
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
        $this->incrementVersion('modal-obat-cairan-ri');
    }

    private function adalahDarah(): bool
    {
        return ($this->obatDanCairan['jenisPemberian'] ?? 'OBAT') === 'DARAH';
    }

    private function adalahOralAtauNgt(): bool
    {
        return in_array($this->obatDanCairan['jenisPemberian'] ?? 'OBAT', ['ORAL', 'NGT'], true);
    }

    /** Ganti jenis pemberian → isian jenis sebelumnya dikosongkan, hanya waktu yang dibawa. */
    public function updatedObatDanCairan(mixed $nilai, ?string $kunci = null): void
    {
        if ($kunci !== 'jenisPemberian') {
            return;
        }

        $jenisPemberian = isset(CairanMasukOptions::JENIS_PEMBERIAN[$this->obatDanCairan['jenisPemberian'] ?? '']) ? $this->obatDanCairan['jenisPemberian'] : 'OBAT';
        $waktuPemberian = $this->obatDanCairan['waktuPemberian'] ?? '';
        $this->resetObatForm();
        $this->obatDanCairan['jenisPemberian'] = $jenisPemberian;
        // Oral / NGT: jalurnya = jenisnya sendiri (tanpa isian Jalur di form).
        $this->obatDanCairan['jalurMasuk'] = in_array($jenisPemberian, ['ORAL', 'NGT'], true) ? $jenisPemberian : 'PARENTERAL';
        $this->obatDanCairan['waktuPemberian'] = $waktuPemberian;
        $this->incrementVersion('modal-obat-cairan-ri');
    }

    /* ===============================
     | OPEN
     =============================== */
    #[On('open-rm-obat-dan-cairan-ri')]
    public function openObatDanCairan(int $riHdrNo): void
    {
        if (empty($riHdrNo)) {
            return;
        }

        $this->riHdrNo = $riHdrNo;
        $this->resetForm();
        $this->resetValidation();

        $data = $this->findDataRI($riHdrNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data RI tidak ditemukan.');
            return;
        }

        $this->muatDariDokumen($data);

        // Generate ID untuk data lama yang belum ada ID
        $this->generateIds();

        $this->isFormLocked = $this->checkEmrRIStatus($riHdrNo);

        // Set waktu default
        $this->setWaktuPemberian();

        $this->incrementVersion('modal-obat-cairan-ri');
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

        if ($this->adalahOralAtauNgt()) {
            return [
                'obatDanCairan.namaObatAtauJenisCairan' => 'required|max:100',
                'obatDanCairan.volumeMasuk' => 'required|numeric|min:1',
                'obatDanCairan.keterangan' => 'nullable|max:200',
                'obatDanCairan.waktuPemberian' => 'required|date_format:d/m/Y H:i:s',
                'obatDanCairan.pemeriksa' => 'required',
            ];
        }

        return [
            'obatDanCairan.namaObatAtauJenisCairan' => 'required',
            'obatDanCairan.jumlah' => 'required|numeric',
            // Volume kosong = tidak dihitung di balance (mis. tablet); diisi = jalur wajib.
            'obatDanCairan.volumeMasuk' => 'nullable|numeric|min:1',
            'obatDanCairan.jalurMasuk' => 'required_with:obatDanCairan.volumeMasuk|nullable|in:' . implode(',', array_keys(CairanMasukOptions::JALUR)),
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
            'obatDanCairan.volumeMasuk.required' => ':attribute wajib diisi.',
            'obatDanCairan.volumeMasuk.numeric' => ':attribute harus berupa angka.',
            'obatDanCairan.volumeMasuk.min' => ':attribute minimal :min cc.',
            'obatDanCairan.jalurMasuk.required' => ':attribute wajib dipilih.',
            'obatDanCairan.jalurMasuk.required_with' => ':attribute wajib dipilih bila volume diisi.',
            'obatDanCairan.jalurMasuk.in' => ':attribute tidak sesuai pilihan.',
            'obatDanCairan.keterangan.max' => ':attribute maksimal :max karakter.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'obatDanCairan.namaObatAtauJenisCairan' => match (true) {
                $this->adalahDarah() => 'Jenis darah',
                $this->adalahOralAtauNgt() => 'Jenis cairan',
                default => 'Nama obat / jenis cairan',
            },
            'obatDanCairan.volumeMasuk' => 'Volume masuk',
            'obatDanCairan.jalurMasuk' => 'Jalur masuk',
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
    #[On('save-rm-obat-dan-cairan-ri')]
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
                $this->lockRIRow($this->riHdrNo);

                // 2. Baca data terkini setelah lock
                $data = $this->findDataRI($this->riHdrNo);
                if (empty($data)) {
                    throw new \RuntimeException('Data RI tidak ditemukan, simpan dibatalkan.');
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
                $this->updateJsonRI($this->riHdrNo, $data);
                $this->muatDariDokumen($data);
                $this->generateIds();

                // 7. Audit log
                $this->appendAdminLogRI((int) $this->riHdrNo, 'Tambah Obat, Cairan & Darah — ' . ($this->obatDanCairan['namaObatAtauJenisCairan'] ?? '-') . ' @ ' . ($this->obatDanCairan['waktuPemberian'] ?? '-'), 'MR');
            });

            // 7. Reset form + notify — di luar transaksi
            $this->resetObatForm();
            $this->setWaktuPemberian();
            $this->incrementVersion('modal-obat-cairan-ri');
            $this->dispatch('refresh-after-ri.saved', tab: 'observasi', subTab: 'obat-cairan');
            $this->dispatch('observasi-ri.jumlah-berubah', subTab: 'obat-cairan', jumlah: count($this->daftarObatCairan));
            $this->dispatch('toast', type: 'success', message: 'Obat, Cairan & Darah berhasil ditambahkan.');
            $this->jadwalkanObservasiLanjutanSatuSehat();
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

    private function susunEntri(): array
    {
        $kunciDarah = array_flip(['golonganDarah', 'rhesus', 'nomorKantong', 'volumeDarah']);
        $volumeMasuk = trim((string) $this->obatDanCairan['volumeMasuk']);

        if ($this->adalahOralAtauNgt()) {
            // Bukan obat: kolom lama (jumlah, dosis, rute) tetap diisi supaya Rekam Medis membacanya tanpa cabang khusus.
            return array_merge(array_diff_key($this->obatDanCairan, $kunciDarah), [
                'productId' => '',
                'namaObatAtauJenisCairan' => trim((string) $this->obatDanCairan['namaObatAtauJenisCairan']),
                'volumeMasuk' => $volumeMasuk,
                'jalurMasuk' => $this->obatDanCairan['jenisPemberian'],
                'jumlah' => '1',
                'dosis' => $volumeMasuk . ' cc',
                'rute' => CairanMasukOptions::JALUR[$this->obatDanCairan['jenisPemberian']],
            ]);
        }

        if (!$this->adalahDarah()) {
            return array_merge(array_diff_key($this->obatDanCairan, $kunciDarah), [
                'volumeMasuk' => $volumeMasuk,
                'jalurMasuk' => $volumeMasuk === '' ? '' : $this->obatDanCairan['jalurMasuk'],
            ]);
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
            'volumeMasuk' => $volumeDarah,
            'jalurMasuk' => 'PARENTERAL',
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
                $this->lockRIRow($this->riHdrNo);

                // 2. Baca data terkini setelah lock
                $data = $this->findDataRI($this->riHdrNo);
                if (empty($data)) {
                    throw new \RuntimeException('Data RI tidak ditemukan.');
                }

                if (!isset($data['observasi']['obatDanCairan']['pemberianObatDanCairan'])) {
                    throw new \RuntimeException('Data obat, cairan & darah tidak ditemukan.');
                }

                // 3. Capture identitas entri sebelum dihapus (untuk log)
                $deletedRow = collect($data['observasi']['obatDanCairan']['pemberianObatDanCairan'])
                    ->firstWhere('waktuPemberian', $waktuPemberian);

                // 4. Hapus berdasarkan waktu pemberian
                $data['observasi']['obatDanCairan']['pemberianObatDanCairan'] = collect($data['observasi']['obatDanCairan']['pemberianObatDanCairan'])
                    ->reject(fn($row) => (string) ($row['waktuPemberian'] ?? '') === (string) $waktuPemberian)
                    ->values()
                    ->all();

                // 5. Simpan JSON
                $this->updateJsonRI($this->riHdrNo, $data);
                $this->muatDariDokumen($data);
                $this->generateIds();

                // 6. Audit log
                $this->appendAdminLogRI((int) $this->riHdrNo, 'Hapus Obat, Cairan & Darah — ' . ($deletedRow['namaObatAtauJenisCairan'] ?? '-') . ' @ ' . $waktuPemberian, 'MR');
            });

            // 5. Notify — di luar transaksi
            $this->incrementVersion('modal-obat-cairan-ri');
            $this->dispatch('refresh-after-ri.saved', tab: 'observasi', subTab: 'obat-cairan');
            $this->dispatch('observasi-ri.jumlah-berubah', subTab: 'obat-cairan', jumlah: count($this->daftarObatCairan));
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
            'volumeMasuk' => $row['volumeMasuk'] ?? '',
            'jalurMasuk' => ($row['jalurMasuk'] ?? '') ?: (in_array($row['jenisPemberian'] ?? '', ['ORAL', 'NGT'], true) ? $row['jenisPemberian'] : 'PARENTERAL'),
            'pemeriksa' => '',
        ]);

        // Waktu baru (hindari bentrok duplikasi waktu)
        $this->setWaktuPemberian();
        $this->resetValidation();
        $this->incrementVersion('modal-obat-cairan-ri');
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
        $this->reset(['obatDanCairan']);
    }
};
?>

<div>
    <div class="flex flex-col w-full" wire:key="{{ $this->renderKey('modal-obat-cairan-ri', [$riHdrNo ?? 'new']) }}">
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

                    {{-- Jenis pemberian: Obat/Cairan (LOV Master Obat), Transfusi Darah, atau Minum/Sonde (bukan obat). --}}
                    <div class="w-72 mb-3">
                        <x-input-label value="Jenis Pemberian" class="mb-1" />
                        <x-select-input wire:model.live="obatDanCairan.jenisPemberian">
                            @foreach (CairanMasukOptions::JENIS_PEMBERIAN as $nilai => $label)
                                <option value="{{ $nilai }}">{{ $label }}</option>
                            @endforeach
                        </x-select-input>
                    </div>

                    @if (($obatDanCairan['jenisPemberian'] ?? 'OBAT') === 'DARAH')
                        {{-- Form darah. Enter-chain: waktu → jenis → golongan → rhesus → nomor kantong → volume → keterangan → simpan.
                             Satu entri = satu kantong. --}}
                        <div class="flex flex-wrap items-start gap-2" wire:key="td-form-{{ $riHdrNo }}">
                            <div class="w-56">
                                <x-input-label value="Waktu *" class="mb-1" />
                                <div class="flex items-center gap-1">
                                    <x-text-input wire:model="obatDanCairan.waktuPemberian" :error="$errors->has('obatDanCairan.waktuPemberian')"
                                        placeholder="dd/mm/yyyy hh:mm:ss" class="flex-1" x-init="$nextTick(() => $el.focus())"
                                        x-on:keydown.enter.prevent="document.getElementById('jenis-darah-ri')?.focus()" />
                                    <x-now-button wire:click.prevent="setWaktuPemberian" />
                                </div>
                                <x-input-error :messages="$errors->get('obatDanCairan.waktuPemberian')" class="mt-1" />
                            </div>

                            <div class="flex-[2] min-w-[240px]">
                                <x-input-label value="Jenis Darah *" class="mb-1" />
                                <x-combobox wireModel="obatDanCairan.namaObatAtauJenisCairan" :options="PermintaanDarahOptions::JENIS_DIBERIKAN"
                                    placeholder="Pilih / ketik jenis darah" inputId="jenis-darah-ri" enterAction="$refs.tdGolongan.focus()"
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
                    @elseif (in_array($obatDanCairan['jenisPemberian'] ?? 'OBAT', ['ORAL', 'NGT'], true))
                        {{-- Form Oral / NGT-Sonde (jalur = jenis yang dipilih). Enter-chain: waktu → jenis cairan → volume → keterangan → simpan. --}}
                        <div class="flex flex-wrap items-start gap-2" wire:key="mn-form-{{ $riHdrNo }}">
                            <div class="w-56">
                                <x-input-label value="Waktu *" class="mb-1" />
                                <div class="flex items-center gap-1">
                                    <x-text-input wire:model="obatDanCairan.waktuPemberian" :error="$errors->has('obatDanCairan.waktuPemberian')"
                                        placeholder="dd/mm/yyyy hh:mm:ss" class="flex-1" x-init="$nextTick(() => $el.focus())"
                                        x-on:keydown.enter.prevent="document.getElementById('jenis-cairan-ri')?.focus()" />
                                    <x-now-button wire:click.prevent="setWaktuPemberian" />
                                </div>
                                <x-input-error :messages="$errors->get('obatDanCairan.waktuPemberian')" class="mt-1" />
                            </div>

                            <div class="flex-[2] min-w-[240px]">
                                <x-input-label value="Jenis Cairan *" class="mb-1" />
                                <x-combobox wireModel="obatDanCairan.namaObatAtauJenisCairan" :options="CairanMasukOptions::JENIS_CAIRAN_ORAL_NGT"
                                    :placeholder="($obatDanCairan['jenisPemberian'] ?? '') === 'NGT' ? 'Pilih / ketik: diet cair, susu, bilasan NGT' : 'Pilih / ketik: air putih, susu, teh'" inputId="jenis-cairan-ri" enterAction="$refs.mnVolume.focus()"
                                    maxlength="100" judulDaftar="jenis cairan" :error="$errors->has('obatDanCairan.namaObatAtauJenisCairan')" />
                                <x-input-error :messages="$errors->get('obatDanCairan.namaObatAtauJenisCairan')" class="mt-1" />
                            </div>

                            <div class="w-28">
                                <x-input-label value="Volume (cc) *" class="mb-1" />
                                <x-text-input type="number" min="1" step="any" wire:model="obatDanCairan.volumeMasuk" :error="$errors->has('obatDanCairan.volumeMasuk')"
                                    placeholder="cc" class="w-full" x-ref="mnVolume" x-on:keydown.enter.prevent="$refs.mnKeterangan.focus()" />
                                <x-input-error :messages="$errors->get('obatDanCairan.volumeMasuk')" class="mt-1" />
                            </div>

                            <div class="flex-[1] min-w-[150px]">
                                <x-input-label value="Keterangan" class="mb-1" />
                                <x-text-input wire:model="obatDanCairan.keterangan" :error="$errors->has('obatDanCairan.keterangan')"
                                    placeholder="Keterangan..." maxlength="200" class="w-full" x-ref="mnKeterangan"
                                    x-on:keydown.enter.prevent="$el.blur(); $wire.addObatDanCairan()" />
                                <x-input-error :messages="$errors->get('obatDanCairan.keterangan')" class="mt-1" />
                            </div>
                        </div>
                        <p class="mt-2 text-xs text-muted dark:text-gray-400">
                            {{ ($obatDanCairan['jenisPemberian'] ?? '') === 'NGT' ? 'Cairan lewat selang NGT/OGT/sonde: diet cair, susu, air bilasan.' : 'Cairan yang diminum lewat mulut: air, susu, kuah.' }} Volume ikut dihitung di balance cairan.
                        </p>
                    @elseif (empty($obatDanCairan['productId']))
                        {{-- Fase 1: pilih obat via LOV --}}
                        <livewire:lov.product.lov-product target="obat-dan-cairan-ri" label="Nama Obat / Jenis Cairan"
                            placeholder="Ketik nama/kode obat atau cairan..."
                            wire:key="lov-obat-cairan-ri-{{ $riHdrNo }}-{{ $renderVersions['modal-obat-cairan-ri'] ?? 0 }}" />
                    @else
                        {{-- Fase 2: form isian 1 baris.
                             Enter-chain (pola e-resep): waktu → jumlah → dosis → rute → keterangan → simpan.
                             Kolom pendek berlebar tetap; sisanya 2:1 untuk nama obat (terpanjang 31 huruf) dan keterangan. --}}
                        <div class="flex flex-wrap items-start gap-2">
                            {{-- Waktu Pemberian (DEPAN) — auto-focus, Enter → jumlah --}}
                            <div class="w-56">
                                <x-input-label value="Waktu *" class="mb-1" />
                                <div class="flex items-center gap-1">
                                    <x-text-input wire:model="obatDanCairan.waktuPemberian" :error="$errors->has('obatDanCairan.waktuPemberian')"
                                        placeholder="dd/mm/yyyy HH:ii:ss" class="flex-1" x-ref="ocWaktu"
                                        x-init="$nextTick(() => $el.focus())"
                                        x-on:keydown.enter.prevent="$refs.ocJumlah.focus()" />
                                    <x-now-button wire:click.prevent="setWaktuPemberian" />
                                </div>
                                <x-input-error :messages="$errors->get('obatDanCairan.waktuPemberian')" class="mt-1" />
                            </div>

                            {{-- Nama Obat (disabled) + tombol Ganti --}}
                            <div class="flex-[2] min-w-[280px]">
                                <x-input-label value="Nama Obat / Jenis Cairan *" class="mb-1" />
                                <div class="flex items-center gap-2">
                                    <x-text-input wire:model="obatDanCairan.namaObatAtauJenisCairan" :error="$errors->has('obatDanCairan.namaObatAtauJenisCairan')" disabled
                                        title="{{ $obatDanCairan['namaObatAtauJenisCairan'] }}" class="flex-1" />
                                    <x-secondary-button type="button" wire:click="$set('obatDanCairan.productId', '')"
                                        class="text-xs whitespace-nowrap shrink-0">
                                        <x-ikon nama="ubah" ukuran="w-3.5 h-3.5" />
                                        Ganti
                                    </x-secondary-button>
                                </div>
                                <x-input-error :messages="$errors->get('obatDanCairan.namaObatAtauJenisCairan')" class="mt-1" />
                            </div>

                            {{-- Jumlah --}}
                            <div class="w-20">
                                <x-input-label value="Jumlah *" class="mb-1" />
                                <x-text-input wire:model="obatDanCairan.jumlah" :error="$errors->has('obatDanCairan.jumlah')" placeholder="Jumlah" class="w-full"
                                    x-ref="ocJumlah" x-on:keydown.enter.prevent="$refs.ocDosis.focus()" />
                                <x-input-error :messages="$errors->get('obatDanCairan.jumlah')" class="mt-1" />
                            </div>

                            {{-- Dosis --}}
                            <div class="w-28">
                                <x-input-label value="Dosis *" class="mb-1" />
                                <x-text-input wire:model="obatDanCairan.dosis" :error="$errors->has('obatDanCairan.dosis')" placeholder="Dosis" class="w-full"
                                    x-ref="ocDosis" x-on:keydown.enter.prevent="$refs.ocRute.focus()" />
                                <x-input-error :messages="$errors->get('obatDanCairan.dosis')" class="mt-1" />
                            </div>

                            {{-- Rute --}}
                            <div class="w-28">
                                <x-input-label value="Rute *" class="mb-1" />
                                <x-text-input wire:model="obatDanCairan.rute" :error="$errors->has('obatDanCairan.rute')" placeholder="IV / PO"
                                    class="w-full" x-ref="ocRute"
                                    x-on:keydown.enter.prevent="$refs.ocJalur.focus()" />
                                <x-input-error :messages="$errors->get('obatDanCairan.rute')" class="mt-1" />
                            </div>

                            {{-- Jalur + Volume masuk: dihitung di balance cairan. Volume kosong = tidak dihitung (mis. tablet). --}}
                            <div class="w-36">
                                <x-input-label value="Jalur" class="mb-1" />
                                <x-select-input wire:model="obatDanCairan.jalurMasuk" :error="$errors->has('obatDanCairan.jalurMasuk')"
                                    x-ref="ocJalur" x-on:keydown.enter.prevent="$refs.ocVolume?.focus()">
                                    @foreach (CairanMasukOptions::JALUR as $nilai => $label)
                                        <option value="{{ $nilai }}">{{ $label }}</option>
                                    @endforeach
                                </x-select-input>
                                <x-input-error :messages="$errors->get('obatDanCairan.jalurMasuk')" class="mt-1" />
                            </div>

                            <div class="w-28">
                                <x-input-label value="Volume (cc)" class="mb-1" />
                                <x-text-input type="number" min="1" step="any" wire:model="obatDanCairan.volumeMasuk" :error="$errors->has('obatDanCairan.volumeMasuk')"
                                    placeholder="Kosong = tidak dihitung" title="Kosongkan untuk tablet/injeksi kecil: tidak dihitung di balance cairan"
                                    class="w-full" x-ref="ocVolume" x-on:keydown.enter.prevent="$refs.ocKeterangan?.focus()" />
                                <x-input-error :messages="$errors->get('obatDanCairan.volumeMasuk')" class="mt-1" />
                            </div>

                            {{-- Keterangan — field terakhir, Enter = simpan (pola #3: blur dulu) --}}
                            <div class="flex-[1] min-w-[150px]">
                                <x-input-label value="Keterangan *" class="mb-1" />
                                <x-text-input wire:model="obatDanCairan.keterangan" :error="$errors->has('obatDanCairan.keterangan')"
                                    placeholder="Keterangan..." class="w-full" x-ref="ocKeterangan"
                                    x-on:keydown.enter.prevent="$el.blur(); $wire.addObatDanCairan()" />
                                <x-input-error :messages="$errors->get('obatDanCairan.keterangan')" class="mt-1" />
                            </div>

                        </div>
                    @endif
                </div>
            @endif

            {{-- TABEL DATA --}}
            @php
                $daftarObat = $daftarObatCairan;
                $sortedObat = collect($daftarObat)
                    ->sortByDesc(
                        fn($item) => Carbon::createFromFormat(
                            'd/m/Y H:i:s',
                            $item['waktuPemberian'] ?? '01/01/2000 00:00:00',
                        )->timestamp,
                    )
                    ->values();
            @endphp

            <div
                class="overflow-hidden bg-canvas border border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                <div class="flex items-center justify-between px-4 py-3 border-b border-hairline dark:border-gray-700">
                    <h3 class="text-sm font-semibold text-body dark:text-gray-300">Daftar Pemberian Obat,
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
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Cairan Masuk</th>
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
                                        <div class="text-xs font-medium text-ink dark:text-gray-100">
                                            {{ $item['waktuPemberian'] ?? '-' }}</div>
                                        <div class="text-xs text-muted-soft">{{ $item['pemeriksa'] ?? '-' }}</div>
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
                                    <td class="px-4 py-3 text-body dark:text-gray-300 whitespace-nowrap">
                                        {{ CairanMasukOptions::ringkasan($item) }}</td>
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
                                    <td colspan="{{ $isFormLocked ? 8 : 9 }}"
                                        class="px-4 py-8 text-center text-muted-soft">
                                        <svg class="w-8 h-8 mx-auto mb-2 opacity-40" fill="none"
                                            stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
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

        </div>
    </div>
</div>
