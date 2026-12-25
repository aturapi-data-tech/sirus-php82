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
use App\Support\Options\CairanMasukOptions;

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

    /*
     | ── FORMULIR DI MODAL ──
     | Riwayat beserta aksinya (hapus, salin, dst.) ada di kartu tab EMR; modal penuh HANYA formulir.
     | Tombol kartu langsung membuka formulir kosong; Simpan = modal ditutup, entri baru tampil di kartu.
     */
    /** Isi modal baru dirender sesudah dibuka, supaya membuka EMR tetap ringan. */
    public bool $modalTerbuka = false;

    public function namaModal(): string
    {
        return 'obat-dan-cairan-ugd-' . ($this->rjNo ?? 'init');
    }

    public function openModal(): void
    {
        if (empty($this->rjNo)) {
            return;
        }
        // Dibaca ulang dari DB: petugas lain bisa saja sudah menambah entri / EMR baru saja terkunci.
        $this->openObatDanCairan($this->rjNo);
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
        $this->resetObatForm();
        $this->setWaktuPemberian();
        $this->incrementVersion('modal-obat-cairan-ugd');
        $this->dispatch('obat-dan-cairan-ugd-bersih');
    }

    /** Dipakai kartu di tab dan daftar di modal: terbaru di atas. */
    private function pemberianTerurut(): array
    {
        return collect($this->daftarObatCairan)
            ->sortByDesc(fn($pemberian) => strtotime(str_replace('/', '-', $pemberian['waktuPemberian'] ?? '')) ?: 0)
            ->values()
            ->all();
    }

    public function with(): array
    {
        return ['pemberianTerurut' => $this->pemberianTerurut()];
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
            $this->closeModal(); // riwayat terbaru langsung terlihat di kartu tab EMR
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
            'volumeMasuk' => $row['volumeMasuk'] ?? '',
            'jalurMasuk' => ($row['jalurMasuk'] ?? '') ?: (in_array($row['jenisPemberian'] ?? '', ['ORAL', 'NGT'], true) ? $row['jenisPemberian'] : 'PARENTERAL'),
            'pemeriksa' => '',
        ]);

        // Waktu baru (hindari bentrok duplikasi waktu)
        $this->setWaktuPemberian();
        $this->resetValidation();
        $this->incrementVersion('modal-obat-cairan-ugd');
        $this->bukaFormulir();
        $this->dispatch('toast', type: 'success', message: 'Data disalin ke form. Sesuaikan lalu Simpan.');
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

{{-- Kartu di tab = riwayat + aksinya; tombolnya membuka modal penuh yang HANYA berisi formulir.
     Isian di modal ditahan di sini supaya tidak menandai tab EMR "belum disimpan": simpannya di modal. --}}
<div x-on:input.stop x-on:change.stop>
    <x-modul-dokumen.kartu judul="Pemberian Obat, Cairan & Darah" :jumlah="count($daftarObatCairan)" satuan="pemberian"
        tombol="Isi Pemberian" :nonaktif="blank($regNoPasien) || $isFormLocked">
        @if ($isFormLocked)
            <x-slot:badge><x-badge variant="danger" class="shrink-0 whitespace-nowrap">Read Only</x-badge></x-slot:badge>
        @endif
        <x-slot:deskripsi>Obat, cairan infus, dan transfusi darah yang diberikan selama pasien di UGD.</x-slot:deskripsi>
        <div class="overflow-auto border max-h-96 rounded-2xl border-hairline bg-canvas dark:border-gray-700 dark:bg-gray-900">
            <table class="min-w-full text-sm">
                <thead>
                    <tr class="text-xs font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                        <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700 bg-surface-card dark:bg-gray-800 sticky top-0 z-10">Waktu / Pemberi</th>
                        <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700 bg-surface-card dark:bg-gray-800 sticky top-0 z-10">Nama Obat / Cairan / Darah</th>
                        <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700 bg-surface-card dark:bg-gray-800 sticky top-0 z-10">Jumlah</th>
                        <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700 bg-surface-card dark:bg-gray-800 sticky top-0 z-10">Dosis / Rute</th>
                        <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700 bg-surface-card dark:bg-gray-800 sticky top-0 z-10">Cairan Masuk</th>
                        <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700 bg-surface-card dark:bg-gray-800 sticky top-0 z-10">Keterangan</th>
                        @if (!$isFormLocked)
                            <th class="px-4 py-3 text-center whitespace-nowrap border-b border-hairline dark:border-gray-700 bg-surface-card dark:bg-gray-800 sticky top-0 z-10">Aksi</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @forelse ($pemberianTerurut as $pemberian)
                        <tr wire:key="pemberian-kartu-{{ $pemberian['id'] ?? $loop->index }}" class="align-top border-b border-hairline dark:border-gray-700">
                            <td class="px-4 py-3 whitespace-nowrap">
                                <div class="font-medium text-ink dark:text-gray-100">{{ $pemberian['waktuPemberian'] ?? '-' }}</div>
                                <div class="text-muted dark:text-gray-400">{{ $pemberian['pemeriksa'] ?? '-' }}</div>
                            </td>
                            <td class="px-4 py-3">
                                <div class="font-medium text-ink dark:text-gray-200">{{ $pemberian['namaObatAtauJenisCairan'] ?? '-' }}</div>
                                @if (($pemberian['jenisPemberian'] ?? '') === 'DARAH')
                                    <div class="text-xs text-muted dark:text-gray-400">
                                        Gol. {{ $pemberian['golonganDarah'] ?? '-' }}{{ $pemberian['rhesus'] ?? '' }} · Kantong {{ $pemberian['nomorKantong'] ?? '-' }}
                                    </div>
                                @endif
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">{{ $pemberian['jumlah'] ?? '-' }}</td>
                            <td class="px-4 py-3">{{ $pemberian['dosis'] ?? '-' }} / {{ $pemberian['rute'] ?? '-' }}</td>
                            <td class="px-4 py-3 whitespace-nowrap">{{ CairanMasukOptions::ringkasan($pemberian) }}</td>
                            <td class="px-4 py-3">{{ filled($pemberian['keterangan'] ?? null) ? $pemberian['keterangan'] : '-' }}</td>
                            @if (!$isFormLocked)
                                <td class="px-4 py-3">
                                    <div class="flex items-center justify-center gap-2">
                                        <x-outline-button type="button"
                                            wire:click.prevent="copyObatDanCairan('{{ $pemberian['id'] ?? '' }}')"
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
                                        <x-hapus-button wire:click.prevent="removeObatDanCairan('{{ $pemberian['waktuPemberian'] ?? '' }}')" confirm="Hapus data obat, cairan & darah ini?" />
                                    </div>
                                </td>
                            @endif
                        </tr>
                    @empty
                        <x-baris-kosong :kolom="$isFormLocked ? 6 : 7" :rapat="true" pesan="Belum ada pemberian obat, cairan, atau darah." />
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-modul-dokumen.kartu>

    <x-modal :name="$this->namaModal()" size="full" height="full">
        @if ($modalTerbuka)
            <x-tabbed-dirty-modal-content :name="$this->namaModal()" :wireKey="$this->namaModal() . '-isi'" wrapperClass="flex flex-col min-h-full"
                :tabs="[['key' => 'formulir', 'label' => 'Pemberian Obat, Cairan & Darah', 'saveEvent' => 'save-rm-obat-dan-cairan-ugd']]">

                {{-- Server memberi tahu formulir sudah tersimpan / dikosongkan → penanda "belum disimpan" dicabut --}}
                <div class="hidden" x-on:obat-dan-cairan-ugd-bersih.window="markClean('formulir')"></div>

                <x-modul-dokumen.header judul="Pemberian Obat, Cairan & Darah"
                    ikon="M19.428 15.428a2 2 0 00-1.022-.547l-2.387-.477a6 6 0 00-3.86.517l-.318.158a6 6 0 01-3.86.517L6.05 15.21a2 2 0 00-1.806.547M8 4h8l-1 1v5.172a2 2 0 00.586 1.414l5 5c1.26 1.26.367 3.414-1.415 3.414H4.828c-1.782 0-2.674-2.154-1.414-3.414l5-5A2 2 0 009 10.172V5L8 4z"
                    jalur="UGD" :jumlah="count($daftarObatCairan)" :readOnly="$isFormLocked" tutupAlpine="tryClose()">
                    Isi satu pemberian, lalu Simpan.
                </x-modul-dokumen.header>

                <div class="px-4 pt-2">
                    <livewire:pages::transaksi.ugd.display-pasien-ugd.display-pasien-ugd :rjNo="$rjNo" wire:key="obat-dan-cairan-display-pasien-{{ $rjNo }}" />
                </div>

                    <div class="flex-1 p-4" wire:key="{{ $this->renderKey('modal-obat-cairan-ugd', [$rjNo ?? 'new']) }}"
                        x-effect="if (show) setTimeout(() => [...$el.querySelectorAll('input:not([type=checkbox]):not([disabled]), select, textarea')].find(isian => isian.offsetParent)?.focus(), 150)"
                        x-on:input="markDirty('formulir')" x-on:change="markDirty('formulir')">
                        <x-border-form title="Pemberian Obat, Cairan & Darah">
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
                            <div class="flex flex-wrap items-start gap-2" wire:key="td-form-{{ $rjNo }}">
                                <div class="w-56">
                                    <x-input-label value="Waktu *" class="mb-1" />
                                    <div class="flex items-center gap-1">
                                        <x-text-input wire:model="obatDanCairan.waktuPemberian" :error="$errors->has('obatDanCairan.waktuPemberian')"
                                            placeholder="dd/mm/yyyy hh:mm:ss" class="flex-1"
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

                        @if (in_array($obatDanCairan['jenisPemberian'] ?? 'OBAT', ['ORAL', 'NGT'], true))
                            {{-- Form Oral / NGT-Sonde (jalur = jenis yang dipilih). Enter-chain: waktu → jenis cairan → volume → keterangan → simpan. --}}
                            <div class="flex flex-wrap items-start gap-2" wire:key="mn-form-{{ $rjNo }}">
                                <div class="w-56">
                                    <x-input-label value="Waktu *" class="mb-1" />
                                    <div class="flex items-center gap-1">
                                        <x-text-input wire:model="obatDanCairan.waktuPemberian" :error="$errors->has('obatDanCairan.waktuPemberian')"
                                            placeholder="dd/mm/yyyy hh:mm:ss" class="flex-1"
                                            x-on:keydown.enter.prevent="document.getElementById('jenis-cairan-ugd')?.focus()" />
                                        <x-now-button wire:click.prevent="setWaktuPemberian" />
                                    </div>
                                    <x-input-error :messages="$errors->get('obatDanCairan.waktuPemberian')" class="mt-1" />
                                </div>

                                <div class="flex-[2] min-w-[240px]">
                                    <x-input-label value="Jenis Cairan *" class="mb-1" />
                                    <x-combobox wireModel="obatDanCairan.namaObatAtauJenisCairan" :options="CairanMasukOptions::JENIS_CAIRAN_ORAL_NGT"
                                        :placeholder="($obatDanCairan['jenisPemberian'] ?? '') === 'NGT' ? 'Pilih / ketik: diet cair, susu, bilasan NGT' : 'Pilih / ketik: air putih, susu, teh'" inputId="jenis-cairan-ugd" enterAction="$refs.mnVolume.focus()"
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
                        @endif

                        {{-- LOV Fase 1: SELALU dirender, cuma disembunyikan (hidden) saat Fase 2.
                             INTI FIX: komponen nested (LOV) TIDAK di-insert/remove lewat morph saat fase
                             berganti — itu yang bikin LOV gagal mount (setelah Tambah) atau grid tak muncul
                             (setelah Simpan EMR). Grid Fase 2 di bawah tetap kondisional (HTML biasa → morph
                             aman menambah/menghapusnya). --}}
                        <div @class(['hidden' => !empty($obatDanCairan['productId']) || ($obatDanCairan['jenisPemberian'] ?? 'OBAT') !== 'OBAT'])>
                            <livewire:lov.product.lov-product target="obat-dan-cairan-ugd"
                                label="Nama Obat / Jenis Cairan" placeholder="Ketik nama/kode obat atau cairan..."
                                wire:key="lov-obat-cairan-ugd-{{ $rjNo }}-{{ $renderVersions['modal-obat-cairan-ugd'] ?? 0 }}" />
                        </div>

                        @if (!empty($obatDanCairan['productId']) && ($obatDanCairan['jenisPemberian'] ?? 'OBAT') === 'OBAT')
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
                                        x-on:keydown.enter.prevent="$refs.ocJalur?.focus()" />
                                    <x-input-error :messages="$errors->get('obatDanCairan.rute')" class="mt-1" />
                                </div>

                                {{-- Jalur + Volume masuk: dihitung di balance cairan. Volume kosong = tidak dihitung (mis. tablet). --}}
                                <div wire:key="oc-f2-jalur" class="w-36">
                                    <x-input-label value="Jalur" class="mb-1" />
                                    <x-select-input wire:model="obatDanCairan.jalurMasuk" :error="$errors->has('obatDanCairan.jalurMasuk')"
                                        x-ref="ocJalur" x-on:keydown.enter.prevent="$refs.ocVolume?.focus()">
                                        @foreach (CairanMasukOptions::JALUR as $nilai => $label)
                                            <option value="{{ $nilai }}">{{ $label }}</option>
                                        @endforeach
                                    </x-select-input>
                                    <x-input-error :messages="$errors->get('obatDanCairan.jalurMasuk')" class="mt-1" />
                                </div>

                                <div wire:key="oc-f2-volume" class="w-28">
                                    <x-input-label value="Volume (cc)" class="mb-1" />
                                    <x-text-input type="number" min="1" step="any" wire:model="obatDanCairan.volumeMasuk" :error="$errors->has('obatDanCairan.volumeMasuk')"
                                        placeholder="Kosong = tidak dihitung" title="Kosongkan untuk tablet/injeksi kecil: tidak dihitung di balance cairan"
                                        class="w-full" x-ref="ocVolume" x-on:keydown.enter.prevent="$refs.ocKeterangan?.focus()" />
                                    <x-input-error :messages="$errors->get('obatDanCairan.volumeMasuk')" class="mt-1" />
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
                        @endif
                        </x-border-form>
                    </div>

                <div class="sticky bottom-0 z-10 px-6 py-4 border-t bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
                    <div class="flex flex-wrap items-center justify-end gap-3">
                        <p class="mr-auto text-sm text-muted dark:text-gray-400">Enter pindah ke isian berikutnya; Enter di Keterangan menyimpan dan menutup.</p>
                        <x-secondary-button type="button" x-on:click="tryClose()"><x-ikon nama="batal" ukuran="w-5 h-5" /> Tutup</x-secondary-button>
                        <x-primary-button type="button" wire:click="addObatDanCairan" wire:target="addObatDanCairan"
                            wire:loading.attr="disabled" class="gap-1.5 min-w-[150px] justify-center"><x-ikon nama="simpan" ukuran="w-5 h-5" /> Simpan</x-primary-button>
                    </div>
                </div>
            </x-tabbed-dirty-modal-content>
        @endif
    </x-modal>
</div>
