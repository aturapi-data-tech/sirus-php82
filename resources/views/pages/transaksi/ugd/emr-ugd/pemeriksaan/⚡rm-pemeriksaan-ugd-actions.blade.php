<?php

use Livewire\Attributes\Authorize;
use Livewire\Component;
use App\Support\AnatomiPemeriksaan;
use Livewire\Attributes\On;
use Livewire\WithFileUploads;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Carbon\Carbon;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;

new class extends Component {
    use EmrUGDTrait, WithRenderVersioningTrait, WithValidationToastTrait, WithFileUploads;

    public bool $isFormLocked = false;
    public ?int $rjNo = null;
    /**
     * IRISAN dokumen: hanya cabang `pemeriksaan` — sekaligus model form
     * (jalur validasi & wire:model kini `pemeriksaan.*`).
     */
    public array $pemeriksaan = [];

    /** No. RM pasien — dipakai partial tab untuk display lab/radiologi (pengganti $dataDaftarUGD['regNo']). */
    public string $regNoPasien = '';

    /** Penanda kunjungan sudah dimuat lewat open(). */
    public bool $dokumenTermuat = false;

    /** Jumlah order per jenis untuk chip tab Pelayanan Penunjang: lab, labLuar, radiologi, alat, operasi. */
    public array $jumlahPenunjangList = [];

    // ── Upload Penunjang ──
    public $filePDF = null;
    public string $descPDF = '';
    public string $viewFilePDF = '';

    public $suspekAkibatKerja;

    public array $renderVersions = [];

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->pemeriksaan = $data['pemeriksaan'] ?? $this->getDefaultPemeriksaan();
        $this->regNoPasien = (string) ($data['regNo'] ?? '');
    }
    protected array $renderAreas = ['modal-pemeriksaan-ugd'];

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
        $this->registerAreas(['modal-pemeriksaan-ugd']);

        if (filled($rjNo)) {
            $this->openPemeriksaan($rjNo);
        }
    }

    public function rendering(): void
    {
        $default = $this->getDefaultPemeriksaan();
        $this->pemeriksaan['anatomi'] = AnatomiPemeriksaan::rapikanKunci((array) ($this->pemeriksaan['anatomi'] ?? []));
        $this->pemeriksaan = array_replace_recursive($default, $this->pemeriksaan);
    }

    /* ===============================
     | OPEN
     =============================== */
    #[On('open-rm-pemeriksaan-ugd')]
    public function openPemeriksaan($rjNo): void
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
        $this->dokumenTermuat = true;
        $this->muatJumlahPenunjang($data);

        // Default 'Tidak' jika belum diisi
        $this->suspekAkibatKerja = $this->pemeriksaan['suspekAkibatKerja']['suspekAkibatKerja'] ?? '' ?: 'Tidak';
        $this->pemeriksaan['suspekAkibatKerja'] ??= [
            'suspekAkibatKerja' => $this->suspekAkibatKerja,
            'keteranganSuspekAkibatKerja' => '',
            'suspekAkibatKerjaOptions' => [['suspekAkibatKerja' => 'Ya'], ['suspekAkibatKerja' => 'Tidak']],
        ];
        $this->pemeriksaan['suspekAkibatKerja']['suspekAkibatKerja'] = $this->suspekAkibatKerja;

        $this->isFormLocked = $this->checkEmrUGDStatus($rjNo);
        $this->incrementVersion('modal-pemeriksaan-ugd');
        $this->dispatch('open-modal', name: 'rm-pemeriksaan-ugd-actions');
    }

    /* ===============================
     | CLOSE
     =============================== */
    public function closeModal(): void
    {
        $this->resetValidation();
        $this->resetForm();
        $this->dispatch('close-modal', name: 'rm-pemeriksaan-ugd-actions');
    }

    /* ===============================
     | VALIDATION
     =============================== */
    protected function rules(): array
    {
        $pre = 'pemeriksaan';
        return [
            "{$pre}.tandaVital.waktuPemeriksaan" => 'date_format:d/m/Y H:i:s',
            "{$pre}.tandaVital.sistolik" => 'nullable|numeric',
            "{$pre}.tandaVital.distolik" => 'nullable|numeric',
            "{$pre}.tandaVital.frekuensiNadi" => 'required|numeric',
            "{$pre}.tandaVital.frekuensiNafas" => 'required|numeric',
            "{$pre}.tandaVital.suhu" => 'required|numeric',
            "{$pre}.tandaVital.spo2" => 'nullable|numeric|min:0|max:100',
            "{$pre}.tandaVital.gda" => 'nullable|numeric|min:0',
            "{$pre}.tandaVital.e" => 'nullable|integer|min:1|max:4',
            "{$pre}.tandaVital.v" => 'nullable|integer|min:1|max:5',
            "{$pre}.tandaVital.m" => 'nullable|integer|min:1|max:6',
            "{$pre}.nutrisi.bb" => 'required|numeric|min:0|max:300',
            "{$pre}.nutrisi.tb" => 'required|numeric|min:0|max:300',
            "{$pre}.nutrisi.imt" => 'required|numeric|min:0',
            "{$pre}.nutrisi.lk" => 'nullable|numeric|min:0|max:100',
            "{$pre}.nutrisi.lila" => 'nullable|numeric|min:0|max:100',
        ];
    }

    protected function messages(): array
    {
        $pre = 'pemeriksaan';
        return [
            "{$pre}.tandaVital.waktuPemeriksaan.date_format" => ':attribute harus dalam format dd/mm/yyyy hh:mm:ss',
            "{$pre}.tandaVital.frekuensiNadi.required" => ':attribute wajib diisi',
            "{$pre}.tandaVital.frekuensiNadi.numeric" => ':attribute harus berupa angka',
            "{$pre}.tandaVital.frekuensiNafas.required" => ':attribute wajib diisi',
            "{$pre}.tandaVital.frekuensiNafas.numeric" => ':attribute harus berupa angka',
            "{$pre}.tandaVital.suhu.required" => ':attribute wajib diisi',
            "{$pre}.tandaVital.suhu.numeric" => ':attribute harus berupa angka',
            "{$pre}.tandaVital.sistolik.numeric" => ':attribute harus berupa angka',
            "{$pre}.tandaVital.distolik.numeric" => ':attribute harus berupa angka',
            "{$pre}.tandaVital.spo2.numeric" => ':attribute harus berupa angka',
            "{$pre}.tandaVital.spo2.min" => ':attribute tidak boleh kurang dari 0',
            "{$pre}.tandaVital.spo2.max" => ':attribute tidak boleh lebih dari 100',
            "{$pre}.tandaVital.gda.numeric" => ':attribute harus berupa angka',
            "{$pre}.tandaVital.gda.min" => ':attribute tidak boleh kurang dari 0',
            "{$pre}.tandaVital.e.integer" => ':attribute harus angka bulat',
            "{$pre}.tandaVital.e.min" => ':attribute tidak boleh kurang dari :min',
            "{$pre}.tandaVital.e.max" => ':attribute tidak boleh lebih dari :max',
            "{$pre}.tandaVital.v.integer" => ':attribute harus angka bulat',
            "{$pre}.tandaVital.v.min" => ':attribute tidak boleh kurang dari :min',
            "{$pre}.tandaVital.v.max" => ':attribute tidak boleh lebih dari :max',
            "{$pre}.tandaVital.m.integer" => ':attribute harus angka bulat',
            "{$pre}.tandaVital.m.min" => ':attribute tidak boleh kurang dari :min',
            "{$pre}.tandaVital.m.max" => ':attribute tidak boleh lebih dari :max',
            "{$pre}.nutrisi.bb.required" => ':attribute wajib diisi',
            "{$pre}.nutrisi.bb.numeric" => ':attribute harus berupa angka',
            "{$pre}.nutrisi.bb.min" => ':attribute tidak boleh kurang dari 0 kg',
            "{$pre}.nutrisi.bb.max" => ':attribute tidak boleh lebih dari 300 kg',
            "{$pre}.nutrisi.tb.required" => ':attribute wajib diisi',
            "{$pre}.nutrisi.tb.numeric" => ':attribute harus berupa angka',
            "{$pre}.nutrisi.tb.min" => ':attribute tidak boleh kurang dari 0 cm',
            "{$pre}.nutrisi.tb.max" => ':attribute tidak boleh lebih dari 300 cm',
            "{$pre}.nutrisi.imt.required" => ':attribute wajib diisi',
            "{$pre}.nutrisi.imt.numeric" => ':attribute harus berupa angka',
            "{$pre}.nutrisi.imt.min" => ':attribute tidak boleh kurang dari 0',
            "{$pre}.nutrisi.lk.numeric" => ':attribute harus berupa angka',
            "{$pre}.nutrisi.lk.min" => ':attribute tidak boleh kurang dari 0 cm',
            "{$pre}.nutrisi.lk.max" => ':attribute tidak boleh lebih dari 100 cm',
            "{$pre}.nutrisi.lila.numeric" => ':attribute harus berupa angka',
            "{$pre}.nutrisi.lila.min" => ':attribute tidak boleh kurang dari 0 cm',
            "{$pre}.nutrisi.lila.max" => ':attribute tidak boleh lebih dari 100 cm',
        ];
    }

    protected function validationAttributes(): array
    {
        $pre = 'pemeriksaan';
        return [
            "{$pre}.tandaVital.waktuPemeriksaan" => 'Waktu Pemeriksaan',
            "{$pre}.tandaVital.sistolik" => 'Sistolik',
            "{$pre}.tandaVital.distolik" => 'Distolik',
            "{$pre}.tandaVital.frekuensiNadi" => 'Frekuensi Nadi',
            "{$pre}.tandaVital.frekuensiNafas" => 'Frekuensi Nafas',
            "{$pre}.tandaVital.suhu" => 'Suhu',
            "{$pre}.tandaVital.spo2" => 'SpO2',
            "{$pre}.tandaVital.gda" => 'GDA',
            "{$pre}.tandaVital.e" => 'GCS Eye',
            "{$pre}.tandaVital.v" => 'GCS Verbal',
            "{$pre}.tandaVital.m" => 'GCS Motor',
            "{$pre}.nutrisi.bb" => 'Berat Badan',
            "{$pre}.nutrisi.tb" => 'Tinggi Badan',
            "{$pre}.nutrisi.imt" => 'Indeks Massa Tubuh',
            "{$pre}.nutrisi.lk" => 'Lingkar Kepala',
            "{$pre}.nutrisi.lila" => 'Lingkar Lengan Atas',
            'filePDF' => 'Berkas',
            'descPDF' => 'Keterangan',
        ];
    }

    /* ===============================
     | SAVE
     =============================== */
    #[On('save-rm-pemeriksaan-ugd')]
    public function save(bool $silent = false): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menyimpan.');
            return;
        }

        $this->validateWithToast();

        try {
            DB::transaction(function () {
                // 1. Lock row dulu
                $this->lockUGDRow($this->rjNo);

                // 2. Baca data terkini setelah lock
                $data = $this->findDataUGD($this->rjNo) ?? [];

                if (empty($data)) {
                    throw new \RuntimeException('Data UGD tidak ditemukan, simpan dibatalkan.');
                }

                // Tangkap status sebelum overwrite (untuk verb log Buat/Update)
                $isBaru = empty($data['pemeriksaan']);

                // 3. Patch hanya key pemeriksaan
                $data['pemeriksaan'] = $this->pemeriksaan;

                $this->updateJsonUGD($this->rjNo, $data);
                $this->muatDariDokumen($data);

                // Audit log
                $this->appendAdminLogUGD((int) $this->rjNo, ($isBaru ? 'Buat' : 'Update') . ' Pemeriksaan UGD — waktu pemeriksaan ' . ($data['pemeriksaan']['tandaVital']['waktuPemeriksaan'] ?? '-'), 'MR');
            });

            // 4. Notify — di luar transaksi
            $this->afterSave('Pemeriksaan berhasil disimpan.', $silent);
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    /* ===============================
     | UPLOAD HASIL PENUNJANG
     =============================== */
    #[Authorize('ugd.emr.uploadPenunjang')]
    public function uploadHasilPenunjang(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form terkunci, tidak dapat upload.');
            return;
        }

        $this->validateWithToast(
            [
                'filePDF' => 'required|file|mimes:pdf,jpg,jpeg|max:5120',
                'descPDF' => 'required|string|max:255',
            ],
            [
                'filePDF.required' => 'File wajib dipilih.',
                'filePDF.mimes' => 'Format harus PDF atau JPG.',
                'filePDF.max' => 'Ukuran file maksimal 5 MB.',
                'filePDF.file' => ':attribute harus berupa berkas.',
                'descPDF.required' => ':attribute wajib diisi.',
                'descPDF.max' => ':attribute maksimal 255 karakter.',
            ],
        );

        try {
            DB::transaction(function () {
                // 1. Lock row dulu
                $this->lockUGDRow($this->rjNo);

                // 2. Baca data terkini setelah lock
                $data = $this->findDataUGD($this->rjNo) ?? [];

                if (empty($data)) {
                    throw new \RuntimeException('Data UGD tidak ditemukan.');
                }

                // 3. Simpan file ke storage
                // Standar: storeAs dengan filename dmYHis.{ext}, simpan filename only di JSON.
                $ext = $this->filePDF->getClientOriginalExtension();
                $filename = Carbon::now()->format('dmYHis') . '.' . $ext;
                $this->filePDF->storeAs('upload/penunjang/emr/uploadHasilPenunjang', $filename, 'local');

                // 4. Append ke array penunjang
                $data['pemeriksaan']['uploadHasilPenunjang'][] = [
                    'file' => $filename,
                    'desc' => $this->descPDF,
                    'tglUpload' => now()->timezone(config('app.timezone'))->format('d/m/Y H:i:s'),
                    'penanggungJawab' => [
                        'userLog' => auth()->user()->myuser_name,
                        'userLogDate' => now()->timezone(config('app.timezone'))->format('d/m/Y H:i:s'),
                        'userLogCode' => auth()->user()->myuser_code,
                    ],
                ];

                $this->updateJsonUGD($this->rjNo, $data);
                $this->muatDariDokumen($data);

                // Audit log
                $this->appendAdminLogUGD((int) $this->rjNo, 'Upload Hasil Penunjang UGD — ' . $this->descPDF, 'MR');
            });

            // 5. Reset + notify — di luar transaksi
            $this->reset(['filePDF', 'descPDF']);
            $this->resetValidation(['filePDF', 'descPDF']);
            $this->incrementVersion('modal-pemeriksaan-ugd');
            $this->dispatch('toast', type: 'success', message: 'File penunjang berhasil diupload.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal upload: ' . $e->getMessage());
        }
    }

    /* ===============================
     | DELETE HASIL PENUNJANG
     =============================== */
    #[Authorize('ugd.emr.uploadPenunjang')]
    public function deleteHasilPenunjang(string $file): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form terkunci, tidak dapat menghapus.');
            return;
        }

        try {
            DB::transaction(function () use ($file) {
                // 1. Lock row dulu
                $this->lockUGDRow($this->rjNo);

                // 2. Baca data terkini setelah lock
                $data = $this->findDataUGD($this->rjNo) ?? [];

                if (empty($data)) {
                    throw new \RuntimeException('Data UGD tidak ditemukan.');
                }

                // 3. Ambil filename saja dari value apapun, hapus dari setting upload kita.
                $filename = basename($file);
                $candidates = array_unique([
                    'upload/penunjang/emr/uploadHasilPenunjang/' . $filename,
                    $file, // legacy as-is
                ]);
                foreach ($candidates as $cand) {
                    if (Storage::disk('local')->exists($cand)) {
                        Storage::disk('local')->delete($cand);
                    }
                }

                // Tangkap keterangan entri sebelum dihapus
                $delRow = collect($data['pemeriksaan']['uploadHasilPenunjang'] ?? [])->firstWhere('file', $file);
                $ketLog = $delRow['desc'] ?? ($delRow['tglUpload'] ?? basename($file));

                // 4. Hapus dari array
                $data['pemeriksaan']['uploadHasilPenunjang'] = collect($data['pemeriksaan']['uploadHasilPenunjang'] ?? [])
                    ->filter(fn($item) => ($item['file'] ?? '') !== $file)
                    ->values()
                    ->toArray();

                $this->updateJsonUGD($this->rjNo, $data);
                $this->muatDariDokumen($data);

                // 5. Audit log
                $this->appendAdminLogUGD((int) $this->rjNo, 'Hapus Hasil Penunjang UGD — ' . $ketLog, 'MR');
            });

            // 6. Notify — di luar transaksi
            $this->incrementVersion('modal-pemeriksaan-ugd');
            $this->dispatch('toast', type: 'success', message: 'File berhasil dihapus.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghapus file: ' . $e->getMessage());
        }
    }

    /* ===============================
     | VIEW PENUNJANG PDF
     =============================== */
    #[Authorize('ugd.emr.lihatUploadPenunjang')]
    public function openModalViewPenunjang(string $file): void
    {
        // Strategi: ambil filename saja, rakit path sesuai setting (mount → upload → legacy).
        $disk = \Storage::disk('local');
        $filename = basename($file);
        $candidates = array_filter(array_unique(['mount/penunjang/emr/uploadHasilPenunjang/' . $filename, 'upload/penunjang/emr/uploadHasilPenunjang/' . $filename, $file]));

        $fullPath = null;
        foreach ($candidates as $cand) {
            if ($disk->exists($cand)) {
                $fullPath = $disk->path($cand);
                break;
            }
        }

        if (!$fullPath) {
            $this->dispatch('toast', type: 'error', message: 'File tidak ditemukan di server.');
            return;
        }

        // Mime dari isi file — upload menerima PDF & JPG; dipaksa application/pdf membuat JPG tampil kosong.
        $jenisFile = mime_content_type($fullPath) ?: 'application/pdf';
        $this->viewFilePDF = 'data:' . $jenisFile . ';base64,' . base64_encode(file_get_contents($fullPath));
        $this->dispatch('open-modal', name: 'view-penunjang-pdf');
    }

    public function closeModalViewPenunjang(): void
    {
        $this->viewFilePDF = '';
        $this->dispatch('close-modal', name: 'view-penunjang-pdf');
    }

    /* ===============================
     | TTD PERAWAT PEMERIKSA
     =============================== */
    public function setPerawatPemeriksa(): void
    {
        if ($this->isFormLocked) {
            return;
        }

        if (
            !auth()
                ->user()
                ->hasAnyRole(['Perawat', 'Dokter', 'Admin'])
        ) {
            $this->dispatch('toast', type: 'error', message: 'Hanya Perawat / Dokter / Admin yang dapat melakukan TTD-E.');
            return;
        }

        $this->pemeriksaan['tandaVital']['perawatPemeriksa'] = auth()->user()->myuser_name;
        $this->pemeriksaan['tandaVital']['perawatPemeriksaCode'] = auth()->user()->myuser_code;
        $this->incrementVersion('modal-pemeriksaan-ugd');
    }

    public function setWaktuPemeriksaan(string $time): void
    {
        if (!$this->isFormLocked) {
            $this->pemeriksaan['tandaVital']['waktuPemeriksaan'] = $time;
            $this->incrementVersion('modal-pemeriksaan-ugd');
        }
    }

    /* ===============================
     | LABORAT / RADIOLOGI LISTENERS
     =============================== */
    #[On('laborat-kirim-penunjang')]
    public function terimaPenunjangLaborat(string $text): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menyimpan.');
            return;
        }

        try {
            DB::transaction(function () use ($text) {
                // Lock row dulu
                $this->lockUGDRow($this->rjNo);

                $data = $this->findDataUGD($this->rjNo) ?? [];
                if (empty($data)) {
                    throw new \RuntimeException('Data UGD tidak ditemukan.');
                }

                $existing = $data['pemeriksaan']['penunjang'] ?? '';

                // Idempotency: skip kalau $text sudah ada di tail (handle double-fire)
                if (str_ends_with(rtrim($existing), trim($text))) {
                    $this->muatDariDokumen($data);
                    return;
                }

                $data['pemeriksaan']['penunjang'] = trim(($existing ? $existing . "\n" : '') . $text);

                $this->updateJsonUGD($this->rjNo, $data);
                $this->muatDariDokumen($data);

                // Audit log
                $this->appendAdminLogUGD((int) $this->rjNo, 'Terima Hasil Laborat ke Penunjang UGD', 'MR');
            });

            // Notify + increment — di luar transaksi
            $this->incrementVersion('modal-pemeriksaan-ugd');
            $this->dispatch('toast', type: 'success', message: 'Data laboratorium berhasil dikirim ke Penunjang.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    #[On('laborat-order-terkirim')]
    public function terimaLaboratOrder(): void
    {
        $data = $this->findDataUGD($this->rjNo);
        if ($data) {
            $this->pemeriksaan['pemeriksaanPenunjang'] = $data['pemeriksaan']['pemeriksaanPenunjang'] ?? [];
            $this->muatJumlahPenunjang($data);
        }
        $this->incrementVersion('modal-pemeriksaan-ugd');
    }

    #[On('radiologi-order-terkirim')]
    public function terimaRadiologiOrder(): void
    {
        $data = $this->findDataUGD($this->rjNo);
        if ($data) {
            $this->pemeriksaan['pemeriksaanPenunjang'] = $data['pemeriksaan']['pemeriksaanPenunjang'] ?? [];
            $this->muatJumlahPenunjang($data);
        }
        $this->incrementVersion('modal-pemeriksaan-ugd');
    }

    /** Chip Pelayanan Penunjang ikut berubah saat Lab Luar, Kamar Operasi, atau Pemeriksaan Alat menyimpan. */
    #[On('lab-luar-ugd.updated')]
    #[On('kamar-operasi-ugd.updated')]
    #[On('refresh-after-kamar-operasi.saved')]
    #[On('refresh-after-ugd.saved')]
    public function perbaruiJumlahPenunjang(): void
    {
        if ($this->rjNo) {
            $this->muatJumlahPenunjang($this->findDataUGD($this->rjNo) ?: []);
        }
    }

    /** Hitung order per jenis (syarat sama dengan daftar masing-masing) untuk angka di chip. */
    private function muatJumlahPenunjang(array $dataKunjungan): void
    {
        $rjNo = (string) $this->rjNo;
        $this->jumlahPenunjangList = [
            'lab' => (int) DB::table('lbtxn_checkuphdrs as h')->where('h.ref_no', $rjNo)->where('h.status_rjri', 'UGD')
                ->whereExists(fn($subQuery) => $subQuery->select(DB::raw(1))->from('lbtxn_checkupdtls as d')
                    ->whereColumn('d.checkup_no', 'h.checkup_no')->whereNotNull('d.price'))
                ->count(),
            'labLuar' => (int) DB::table('lbtxn_checkupoutdtls as o')->join('lbtxn_checkuphdrs as h', 'o.checkup_no', '=', 'h.checkup_no')
                ->where('h.ref_no', $rjNo)->where('h.status_rjri', 'UGD')->where('h.checkup_status', '!=', 'F')->count(),
            'radiologi' => (int) DB::table('rstxn_ugdrads')->where('rj_no', $rjNo)->count(),
            'alat' => count(array_filter((array) ($dataKunjungan['pemeriksaanAlat'] ?? []), fn($entri) => empty($entri['batal']))),
            'operasi' => (int) DB::table('rstxn_oks')->where('status_rjri', 'UGD')->where('ref_no', $rjNo)->count(),
        ];
    }

    /* ===============================
     | UPDATED HOOKS
     =============================== */
    public function updated(string $propertyName, mixed $value): void
    {
        if (str_contains($propertyName, 'pemeriksaan.nutrisi.bb') || str_contains($propertyName, 'pemeriksaan.nutrisi.tb')) {
            $this->hitungIMT();
        }

        if (in_array($propertyName, [
            'pemeriksaan.tandaVital.e',
            'pemeriksaan.tandaVital.v',
            'pemeriksaan.tandaVital.m',
        ], true)) {
            $this->hitungGCS();
        }

        if ($propertyName === 'suspekAkibatKerja') {
            $this->suspekAkibatKerja = $value;
            $this->pemeriksaan['suspekAkibatKerja']['suspekAkibatKerja'] = $value;
        }
    }

    private function hitungGCS(): void
    {
        $tv = &$this->pemeriksaan['tandaVital'];
        $e = (int) ($tv['e'] ?? 0);
        $v = (int) ($tv['v'] ?? 0);
        $m = (int) ($tv['m'] ?? 0);
        $tv['gcs'] = ($e && $v && $m) ? ($e + $v + $m) : '';
    }

    /* ===============================
     | DEFAULT STRUCTURES
     =============================== */
    private function getDefaultPemeriksaan(): array
    {
        return [
            'umumTab' => 'Umum',
            'tandaVital' => [
                'keadaanUmum' => '',
                'tingkatKesadaran' => '',
                'tingkatKesadaranOptions' => [['tingkatKesadaran' => 'Sadar Baik / Alert'], ['tingkatKesadaran' => 'Berespon Dengan Kata-Kata / Voice'], ['tingkatKesadaran' => 'Hanya Beresponse Jika Dirangsang Nyeri / Pain'], ['tingkatKesadaran' => 'Pasien Tidak Sadar / Unresponsive'], ['tingkatKesadaran' => 'Gelisah Atau Bingung'], ['tingkatKesadaran' => 'Acute Confusional States']],
                'jalanNafas' => [
                    'jalanNafas' => '',
                    'jalanNafasOptions' => [
                        ['jalanNafas' => 'Paten'],
                        ['jalanNafas' => 'Wheezing'],
                        ['jalanNafas' => 'Stridor'],
                        ['jalanNafas' => 'Gurgling'],
                        ['jalanNafas' => 'Obstruksi Partial'],
                        ['jalanNafas' => 'Obstruksi Total'],
                    ],
                ],
                'pernafasan' => [
                    'pernafasan' => '',
                    'pernafasanOptions' => [
                        ['pernafasan' => 'Normal'],
                        ['pernafasan' => 'Sesak'],
                        ['pernafasan' => 'Takipneu'],
                        ['pernafasan' => 'Bradipneu'],
                        ['pernafasan' => 'Kusmaul'],
                        ['pernafasan' => 'Retraktif'],
                        ['pernafasan' => 'Dangkal'],
                        ['pernafasan' => 'Mengi'],
                        ['pernafasan' => 'Henti Nafas'],
                    ],
                ],
                'gerakDada' => [
                    'gerakDada' => '',
                    'gerakDadaOptions' => [
                        ['gerakDada' => 'Simetris'],
                        ['gerakDada' => 'Asimetris'],
                    ],
                ],
                'sirkulasi' => [
                    'sirkulasi' => '',
                    'sirkulasiOptions' => [
                        ['sirkulasi' => 'Normal'],
                        ['sirkulasi' => 'Takikardia'],
                        ['sirkulasi' => 'Nadi Teraba Lemah'],
                        ['sirkulasi' => 'Akral Dingin'],
                        ['sirkulasi' => 'Pucat'],
                        ['sirkulasi' => 'CRT >2 detik'],
                        ['sirkulasi' => 'Hipotensi'],
                        ['sirkulasi' => 'Sianosis'],
                        ['sirkulasi' => 'Berkeringat'],
                        ['sirkulasi' => 'Jaundice'],
                        ['sirkulasi' => 'Henti Jantung'],
                    ],
                ],
                'disability' => [
                    'disability' => '',
                    'disabilityOptions' => [
                        ['disability' => 'Composmentis'],
                        ['disability' => 'Apatis'],
                        ['disability' => 'Somnolen'],
                        ['disability' => 'Sopor'],
                        ['disability' => 'Coma'],
                    ],
                ],
                'e' => '',
                'v' => '',
                'm' => '',
                'gcs' => '',
                'sistolik' => '',
                'distolik' => '',
                'frekuensiNafas' => '',
                'frekuensiNadi' => '',
                'suhu' => '',
                'spo2' => '',
                'gda' => '',
                'waktuPemeriksaan' => '',
            ],
            'nutrisi' => [
                'bb' => '',
                'tb' => '',
                'imt' => '',
                'lk' => '',
                'lila' => '',
            ],
            'fungsional' => [
                'alatBantu' => '',
                'prothesa' => '',
                'cacatTubuh' => '',
            ],
            'fisik' => '',
            'anatomi' => $this->defaultAnatomi(),
            'suspekAkibatKerja' => [
                'suspekAkibatKerja' => 'Tidak',
                'keteranganSuspekAkibatKerja' => '',
                'suspekAkibatKerjaOptions' => [['suspekAkibatKerja' => 'Ya'], ['suspekAkibatKerja' => 'Tidak']],
            ],
            'FisikujiFungsi' => ['FisikujiFungsi' => ''],
            'penunjang' => '',
            'uploadHasilPenunjang' => [],
        ];
    }

    private function defaultAnatomi(): array
    {
        $parts = ['kepala', 'mata', 'telinga', 'hidung', 'rambut', 'bibir', 'gigiGeligi', 'lidah', 'langitLangit', 'leher', 'tenggorokan', 'tonsil', 'dada', 'payudara', 'punggung', 'perut', 'genital', 'anus', 'lenganAtas', 'lenganBawah', 'jariTangan', 'kukuTangan', 'persendianTangan', 'tungkaiAtas', 'tungkaiBawah', 'jariKaki', 'kukuKaki', 'persendianKaki', 'faring'];

        $opts = [['kelainan' => 'Tidak Diperiksa'], ['kelainan' => 'Tidak Ada Kelainan'], ['kelainan' => 'Ada']];

        return collect($parts)
            ->mapWithKeys(
                fn($p) => [
                    $p => ['kelainan' => 'Tidak Diperiksa', 'kelainanOptions' => $opts, 'desc' => ''],
                ],
            )
            ->all();
    }

    /* ===============================
     | HELPERS
     =============================== */
    private function hitungIMT(): void
    {
        $bb = (float) ($this->pemeriksaan['nutrisi']['bb'] ?? 0);
        $tb = (float) ($this->pemeriksaan['nutrisi']['tb'] ?? 0);
        $tbM = $tb / 100;

        $this->pemeriksaan['nutrisi']['imt'] = $tbM > 0
            ? round($bb / ($tbM * $tbM), 2)
            : 0;
    }

    private function afterSave(string $message, bool $silent = false): void
    {
        $this->incrementVersion('modal-pemeriksaan-ugd');
        $this->dispatch('refresh-after-ugd.saved');

        // Silent saat save-all (mis. tombol E-Resep) → cegah toast bertumpuk.
        if (! $silent) {
            $this->dispatch('toast', type: 'success', message: $message);
        }
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->jumlahPenunjangList = [];
        $this->filePDF = null;
        $this->descPDF = '';
        $this->viewFilePDF = '';
    }
};
?>

<div>
    <div class="flex flex-col w-full" wire:key="{{ $this->renderKey('modal-pemeriksaan-ugd', [$rjNo ?? 'new']) }}">
        <div class="w-full mx-auto">
            <div
                class="w-full p-4 space-y-6 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">

                @if (!empty($pemeriksaan))
                    <div class="w-full mb-1">
                        <div class="grid grid-cols-1">
                            <div class="px-2">
                                <div x-data="{ activeTab: 'Umum' }">

                                    {{-- TAB NAVIGATION --}}
                                    <x-scrollable-tabs class="px-2 border-b border-hairline dark:border-gray-700">
                                        <div class="flex flex-nowrap gap-2 -mb-px">

                                            <x-tab variant="underline"
                                                active-expr="activeTab === '{{ $pemeriksaan['umumTab'] ?? 'Umum' }}'"
                                                x-on:click="activeTab = '{{ $pemeriksaan['umumTab'] ?? 'Umum' }}'">
                                                {{ $pemeriksaan['umumTab'] ?? 'Umum' }}
                                            </x-tab>

                                            <x-tab variant="underline" active-expr="activeTab === 'Anatomi'"
                                                x-on:click="activeTab = 'Anatomi'">
                                                Anatomi
                                            </x-tab>

                                            <x-tab variant="underline" active-expr="activeTab === 'PenunjangHasil'"
                                                x-on:click="activeTab = 'PenunjangHasil'">
                                                Pelayanan Penunjang
                                            </x-tab>

                                            <x-tab variant="underline" active-expr="activeTab === 'UploadPenunjangHasil'"
                                                x-on:click="activeTab = 'UploadPenunjangHasil'">
                                                Upload Penunjang
                                            </x-tab>

                                            <x-tab variant="underline" active-expr="activeTab === 'HasilPenunjang'"
                                                x-on:click="activeTab = 'HasilPenunjang'" class="inline-flex items-center gap-2">
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor"
                                                    viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round"
                                                        stroke-width="2"
                                                        d="M12 10v6m0 0l-3-3m3 3l3-3M3 17V7a2 2 0 012-2h6l2 2h6a2 2 0 012 2v8a2 2 0 01-2 2H5a2 2 0 01-2-2z" />
                                                </svg>
                                                Hasil Penunjang
                                            </x-tab>

                                        </div>
                                    </x-scrollable-tabs>

                                    {{-- UMUM --}}
                                    <div class="p-2 rounded-lg bg-canvas mt-4 dark:bg-gray-800"
                                        x-show.transition.in.opacity.duration.600="activeTab === '{{ $pemeriksaan['umumTab'] ?? 'Umum' }}'">
                                        @include('pages.transaksi.ugd.emr-ugd.pemeriksaan.tabs.umum-tab')
                                    </div>

                                    {{-- ANATOMI --}}
                                    <div class="p-2 rounded-lg bg-canvas mt-4 dark:bg-gray-800"
                                        x-show.transition.in.opacity.duration.600="activeTab === 'Anatomi'">
                                        @include('pages.transaksi.ugd.emr-ugd.pemeriksaan.tabs.anatomi-tab')
                                    </div>

                                    {{-- PELAYANAN PENUNJANG --}}
                                    <div class="p-2 rounded-lg bg-canvas mt-4 dark:bg-gray-800"
                                        x-show.transition.in.opacity.duration.600="activeTab === 'PenunjangHasil'">
                                        @include('pages.transaksi.ugd.emr-ugd.pemeriksaan.tabs.pelayanan-penunjang-tab')
                                    </div>

                                    {{-- UPLOAD PENUNJANG --}}
                                    <div class="p-2 rounded-lg bg-canvas mt-4 dark:bg-gray-800"
                                        x-show.transition.in.opacity.duration.600="activeTab === 'UploadPenunjangHasil'">
                                        @include('pages.transaksi.ugd.emr-ugd.pemeriksaan.tabs.upload-pelayanan-penunjang-tab')
                                    </div>

                                    {{-- HASIL PENUNJANG --}}
                                    <div class="p-2 rounded-lg bg-canvas mt-4 dark:bg-gray-800"
                                        x-show.transition.in.opacity.duration.600="activeTab === 'HasilPenunjang'">
                                        @include('pages.transaksi.ugd.emr-ugd.pemeriksaan.tabs.hasil-penunjang-tab')
                                    </div>

                                </div>
                            </div>
                        </div>
                    </div>
                @endif

            </div>
        </div>
    </div>
</div>
