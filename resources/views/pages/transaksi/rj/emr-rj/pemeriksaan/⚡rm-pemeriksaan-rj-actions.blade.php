<?php

use Livewire\Attributes\Authorize;
use Livewire\Component;
use App\Support\AnatomiPemeriksaan;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\On;
use Livewire\WithFileUploads;
use Illuminate\Support\Facades\Storage;
use App\Support\Options\PsikiatriOptions;

new class extends Component {
    use EmrRJTrait, WithRenderVersioningTrait, WithValidationToastTrait, WithFileUploads;

    // ── Upload Penunjang ──────────────────────────────────────────
    public $filePDF = null;
    public string $descPDF = '';
    public string $viewFilePDF = '';

    public bool $isFormLocked = false;
    public ?int $rjNo = null;
    /**
     * IRISAN dokumen: hanya cabang `pemeriksaan` — sekaligus model form
     * (jalur validasi & wire:model kini `pemeriksaan.*`).
     *
     * Dokumen `datadaftarpolirj_json` utuh tidak disimpan di properti publik — ikut snapshot
     * Livewire tiap request. Tiap penyimpanan tetap membaca ulang dokumen dari DB di dalam
     * transaksi + lock, lalu mem-patch key `pemeriksaan` saja.
     */
    public array $pemeriksaan = [];

    /** Skalar yang dipakai partial tab (mis. komponen display laborat/radiologi). */
    public string $regNoPasien = '';

    /** Panel Status Psikiatri terbuka otomatis — kunjungan di Poli Psikiatri. */
    public bool $psikiatriTerbuka = false;

    /** Penanda kunjungan sudah dimuat lewat open(). */
    public bool $dokumenTermuat = false;

    /** Jumlah order per jenis untuk chip tab Pelayanan Penunjang: lab, labLuar, radiologi, alat, operasi. */
    public array $jumlahPenunjangList = [];

    // radio
    public $suspekAkibatKerja;

    // renderVersions
    public array $renderVersions = [];

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->pemeriksaan = $data['pemeriksaan'] ?? $this->getDefaultPemeriksaan();
        $this->regNoPasien = (string) ($data['regNo'] ?? '');
    }
    protected array $renderAreas = ['modal-pemeriksaan-rj'];

    /* ===============================
     | MOUNT
     =============================== */
    /**
     * rjNo datang lewat PROP dari emr-rj (seksi lahir di dalam @if($rjNo)), bukan lagi lewat
     * event open-rm-pemeriksaan-rj: satu kali baca CLOB, tidak ada race urutan event.
     * Handler #[On] tetap dipertahankan untuk pemanggil dari luar modal.
     */
    public function mount(?int $rjNo = null): void
    {
        $this->registerAreas(['modal-pemeriksaan-rj']);

        if (filled($rjNo)) {
            $this->openPemeriksaan($rjNo);
        }
    }

    /* ===============================
     | RENDERING — pastikan pemeriksaan selalu lengkap sebelum render
     | Merge default ke data existing agar key seperti anatomi, tandaVital
     | dll selalu ada meskipun JSON hanya punya pemeriksaanPenunjang dari kirim lab
     =============================== */
    public function rendering(): void
    {
        $default = $this->getDefaultPemeriksaan();
        $this->pemeriksaan['anatomi'] = AnatomiPemeriksaan::rapikanKunci((array) ($this->pemeriksaan['anatomi'] ?? []));
        $this->pemeriksaan = array_replace_recursive($default, $this->pemeriksaan);
    }

    /* ===============================
     | OPEN REKAM MEDIS - PEMERIKSAAN
     =============================== */
    #[On('open-rm-pemeriksaan-rj')]
    public function openPemeriksaan($rjNo): void
    {
        if (empty($rjNo)) {
            return;
        }

        $this->rjNo = $rjNo;

        $this->resetForm();
        $this->resetValidation();

        // Ambil data kunjungan RJ
        $data = $this->findDataRJ($rjNo);

        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data Rawat Jalan tidak ditemukan.');
            return;
        }

        // Initialize pemeriksaan data jika belum ada
        $this->muatDariDokumen($data);
        $this->dokumenTermuat = true;
        $this->muatJumlahPenunjang($data);
        $this->psikiatriTerbuka = (string) ($data['poliId'] ?? '') == PsikiatriOptions::POLI_ID;

        // Sync suspekAkibatKerja ke property terpisah — default 'Tidak' jika belum diisi
        $this->suspekAkibatKerja = $this->pemeriksaan['suspekAkibatKerja']['suspekAkibatKerja'] ?? '' ?: 'Tidak';
        $this->pemeriksaan['suspekAkibatKerja'] ??= [
            'suspekAkibatKerja' => $this->suspekAkibatKerja,
            'keteranganSuspekAkibatKerja' => '',
            'suspekAkibatKerjaOptions' => [['suspekAkibatKerja' => 'Ya'], ['suspekAkibatKerja' => 'Tidak']],
        ];
        $this->pemeriksaan['suspekAkibatKerja']['suspekAkibatKerja'] = $this->suspekAkibatKerja;

        // 🔥 INCREMENT: Refresh seluruh modal pemeriksaan
        $this->incrementVersion('modal-pemeriksaan-rj');

        // Cek status lock
        if ($this->checkEmrRJStatus($rjNo)) {
            $this->isFormLocked = true;
        }
    }

    /* ===============================
     | GET DEFAULT PEMERIKSAAN STRUCTURE
     =============================== */
    private function getDefaultPemeriksaan(): array
    {
        return [
            'umumTab' => 'Umum',
            'tandaVital' => [
                'keadaanUmum' => '',
                'tingkatKesadaran' => '',
                'tingkatKesadaranOptions' => [['tingkatKesadaran' => 'Sadar Baik / Alert'], ['tingkatKesadaran' => 'Berespon Dengan Kata-Kata / Voice'], ['tingkatKesadaran' => 'Hanya Beresponse Jika Dirangsang Nyeri / Pain'], ['tingkatKesadaran' => 'Pasien Tidak Sadar / Unresponsive'], ['tingkatKesadaran' => 'Gelisah Atau Bingung'], ['tingkatKesadaran' => 'Acute Confusional States']],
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

            // Status Psikiatri — bentuk & opsi di App\Support\Options\PsikiatriOptions.
            'pemeriksaanPsikiatri' => PsikiatriOptions::defaultForm(),

            'anatomi' => collect(['kepala', 'mata', 'telinga', 'hidung', 'rambut', 'bibir', 'gigiGeligi', 'lidah', 'langitLangit', 'leher', 'tenggorokan', 'tonsil', 'dada', 'payudara', 'punggung', 'perut', 'genital', 'anus', 'lenganAtas', 'lenganBawah', 'jariTangan', 'kukuTangan', 'persendianTangan', 'tungkaiAtas', 'tungkaiBawah', 'jariKaki', 'kukuKaki', 'persendianKaki', 'faring'])
                ->mapWithKeys(
                    fn($part) => [
                        $part => [
                            'kelainan' => 'Tidak Diperiksa',
                            'kelainanOptions' => [['kelainan' => 'Tidak Diperiksa'], ['kelainan' => 'Tidak Ada Kelainan'], ['kelainan' => 'Ada']],
                            'desc' => '',
                        ],
                    ],
                )
                ->toArray(),

            'suspekAkibatKerja' => [
                'suspekAkibatKerja' => 'Tidak',
                'keteranganSuspekAkibatKerja' => '',
                'suspekAkibatKerjaOptions' => [['suspekAkibatKerja' => 'Ya'], ['suspekAkibatKerja' => 'Tidak']],
            ],

            'FisikujiFungsi' => [
                'FisikujiFungsi' => '',
            ],

            'eeg' => [
                'hasilPemeriksaan' => '',
                'hasilPemeriksaanSebelumnya' => '',
                'mriKepala' => '',
                'hasilPerekaman' => '',
                'kesimpulan' => '',
                'saran' => '',
            ],

            'emg' => [
                'keluhanPasien' => '',
                'pengobatan' => '',
                'td' => '',
                'rr' => '',
                'hr' => '',
                's' => '',
                'gcs' => '',
                'fkl' => '',
                'nprs' => '',
                'rclRctl' => '',
                'nnCr' => '',
                'nnCrLain' => '',
                'motorik' => '',
                'pergerakan' => '',
                'kekuatan' => '',
                'extremitasSuperior' => '',
                'extremitasInferior' => '',
                'tonus' => '',
                'refleksFisiologi' => '',
                'refleksPatologis' => '',
                'sensorik' => '',
                'otonom' => '',
                'emcEmgFindings' => '',
                'impresion' => '',
            ],

            'ravenTest' => [
                'skoring' => '',
                'presentil' => '',
                'interpretasi' => '',
                'anjuran' => '',
            ],

            'penunjang' => '',
            'uploadHasilPenunjang' => [],
        ];
    }

    /* ===============================
     | VALIDATION RULES
     =============================== */
    protected function rules(): array
    {
        return [
            // TANDA VITAL
            'pemeriksaan.tandaVital.waktuPemeriksaan' => 'date_format:d/m/Y H:i:s',
            'pemeriksaan.tandaVital.sistolik' => 'nullable|numeric',
            'pemeriksaan.tandaVital.distolik' => 'nullable|numeric',
            'pemeriksaan.tandaVital.frekuensiNadi' => 'required|numeric',
            'pemeriksaan.tandaVital.frekuensiNafas' => 'required|numeric',
            'pemeriksaan.tandaVital.suhu' => 'required|numeric',
            'pemeriksaan.tandaVital.spo2' => 'nullable|numeric|min:0|max:100',
            'pemeriksaan.tandaVital.gda' => 'nullable|numeric|min:0',

            // NUTRISI
            'pemeriksaan.nutrisi.bb' => 'required|numeric|min:0|max:300',
            'pemeriksaan.nutrisi.tb' => 'required|numeric|min:0|max:300',
            'pemeriksaan.nutrisi.imt' => 'required|numeric|min:0',
            'pemeriksaan.nutrisi.lk' => 'nullable|numeric|min:0|max:100',
            'pemeriksaan.nutrisi.lila' => 'nullable|numeric|min:0|max:100',
        ];
    }

    protected function messages(): array
    {
        return [
            // TANDA VITAL
            'pemeriksaan.tandaVital.waktuPemeriksaan.date_format' => ':attribute harus dalam format dd/mm/yyyy hh:mm:ss',
            'pemeriksaan.tandaVital.frekuensiNadi.required' => ':attribute wajib diisi',
            'pemeriksaan.tandaVital.frekuensiNadi.numeric' => ':attribute harus berupa angka',
            'pemeriksaan.tandaVital.frekuensiNafas.required' => ':attribute wajib diisi',
            'pemeriksaan.tandaVital.frekuensiNafas.numeric' => ':attribute harus berupa angka',
            'pemeriksaan.tandaVital.suhu.required' => ':attribute wajib diisi',
            'pemeriksaan.tandaVital.suhu.numeric' => ':attribute harus berupa angka',
            'pemeriksaan.tandaVital.sistolik.numeric' => ':attribute harus berupa angka',
            'pemeriksaan.tandaVital.distolik.numeric' => ':attribute harus berupa angka',
            'pemeriksaan.tandaVital.spo2.numeric' => ':attribute harus berupa angka',
            'pemeriksaan.tandaVital.spo2.min' => ':attribute tidak boleh kurang dari 0',
            'pemeriksaan.tandaVital.spo2.max' => ':attribute tidak boleh lebih dari 100',
            'pemeriksaan.tandaVital.gda.numeric' => ':attribute harus berupa angka',
            'pemeriksaan.tandaVital.gda.min' => ':attribute tidak boleh kurang dari 0',

            // NUTRISI
            'pemeriksaan.nutrisi.bb.required' => ':attribute wajib diisi',
            'pemeriksaan.nutrisi.bb.numeric' => ':attribute harus berupa angka',
            'pemeriksaan.nutrisi.bb.min' => ':attribute tidak boleh kurang dari 0 kg',
            'pemeriksaan.nutrisi.bb.max' => ':attribute tidak boleh lebih dari 300 kg',
            'pemeriksaan.nutrisi.tb.required' => ':attribute wajib diisi',
            'pemeriksaan.nutrisi.tb.numeric' => ':attribute harus berupa angka',
            'pemeriksaan.nutrisi.tb.min' => ':attribute tidak boleh kurang dari 0 cm',
            'pemeriksaan.nutrisi.tb.max' => ':attribute tidak boleh lebih dari 300 cm',
            'pemeriksaan.nutrisi.imt.required' => ':attribute wajib diisi',
            'pemeriksaan.nutrisi.imt.numeric' => ':attribute harus berupa angka',
            'pemeriksaan.nutrisi.imt.min' => ':attribute tidak boleh kurang dari 0',
            'pemeriksaan.nutrisi.lk.numeric' => ':attribute harus berupa angka',
            'pemeriksaan.nutrisi.lk.min' => ':attribute tidak boleh kurang dari 0 cm',
            'pemeriksaan.nutrisi.lk.max' => ':attribute tidak boleh lebih dari 100 cm',
            'pemeriksaan.nutrisi.lila.numeric' => ':attribute harus berupa angka',
            'pemeriksaan.nutrisi.lila.min' => ':attribute tidak boleh kurang dari 0 cm',
            'pemeriksaan.nutrisi.lila.max' => ':attribute tidak boleh lebih dari 100 cm',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'pemeriksaan.tandaVital.waktuPemeriksaan' => 'Waktu Pemeriksaan',
            'pemeriksaan.tandaVital.sistolik' => 'Sistolik',
            'pemeriksaan.tandaVital.distolik' => 'Distolik',
            'pemeriksaan.tandaVital.frekuensiNadi' => 'Frekuensi Nadi',
            'pemeriksaan.tandaVital.frekuensiNafas' => 'Frekuensi Nafas',
            'pemeriksaan.tandaVital.suhu' => 'Suhu',
            'pemeriksaan.tandaVital.spo2' => 'SpO2',
            'pemeriksaan.tandaVital.gda' => 'GDA',
            'pemeriksaan.nutrisi.bb' => 'Berat Badan',
            'pemeriksaan.nutrisi.tb' => 'Tinggi Badan',
            'pemeriksaan.nutrisi.imt' => 'Indeks Massa Tubuh',
            'pemeriksaan.nutrisi.lk' => 'Lingkar Kepala',
            'pemeriksaan.nutrisi.lila' => 'Lingkar Lengan Atas',
            'filePDF' => 'Berkas',
            'descPDF' => 'Keterangan',
        ];
    }

    /* ===============================
     | SAVE PEMERIKSAAN
     =============================== */
    #[On('save-rm-pemeriksaan-rj')]
    public function save(bool $silent = false): void
    {
        // 1. Read-only guard — selalu dengan toast
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form dalam mode read-only, tidak dapat menyimpan data.');
            return;
        }

        // 2. Guard: properti lokal belum ter-load
        if (!$this->dokumenTermuat) {
            $this->dispatch('toast', type: 'error', message: 'Data kunjungan tidak ditemukan, silakan buka ulang form.');
            return;
        }

        // 3. Validasi Livewire rules
        $this->validateWithToast();

        try {
            DB::transaction(function () {
                // 4. Lock row di DB (SELECT FOR UPDATE) — cegah race condition
                $this->lockRJRow($this->rjNo);

                // 5. Ambil data terkini dari DB (setelah lock)
                $data = $this->findDataRJ($this->rjNo) ?? [];

                // 6. Guard: data DB kosong — jangan overwrite JSON dengan array kosong
                if (empty($data)) {
                    $this->dispatch('toast', type: 'error', message: 'Data RJ tidak ditemukan, simpan dibatalkan.');
                    return;
                }

                // Tangkap status baru/lama sebelum overwrite (key pemeriksaan belum ada saat pertama disimpan)
                $isBaru = empty($data['pemeriksaan']);

                // 7. Set hanya key 'pemeriksaan' — key lain tidak tersentuh
                $data['pemeriksaan'] = $this->pemeriksaan;

                // 8. Persist + sync properti lokal
                $this->updateJsonRJ($this->rjNo, $data);
                $this->muatDariDokumen($data);

                // 9. Audit log
                $this->appendAdminLogRJ((int) $this->rjNo, ($isBaru ? 'Buat' : 'Update') . ' Pemeriksaan RJ — waktu pemeriksaan ' . ($data['pemeriksaan']['tandaVital']['waktuPemeriksaan'] ?? '-'), 'MR');
            });

            $this->afterSave('Pemeriksaan berhasil disimpan.', $silent);
        } catch (\RuntimeException $e) {
            // lockRJRow() throws RuntimeException jika row tidak ditemukan
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    /* ===============================
     | TERIMA DATA LABORAT DARI MODUL LAIN
     =============================== */
    #[On('laborat-kirim-penunjang')]
    public function terimaPenunjangLaborat(string $text): void
    {
        // 1. Read-only guard — selalu dengan toast
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form dalam mode read-only, tidak dapat menyimpan data.');
            return;
        }

        // 2. Guard: properti lokal belum ter-load
        if (!$this->dokumenTermuat) {
            $this->dispatch('toast', type: 'error', message: 'Data kunjungan tidak ditemukan, silakan buka ulang form.');
            return;
        }

        try {
            DB::transaction(function () use ($text) {
                // 3. Lock row dulu
                $this->lockRJRow($this->rjNo);

                // 4. Ambil data terkini dari DB (setelah lock)
                $data = $this->findDataRJ($this->rjNo) ?? [];

                if (empty($data)) {
                    $this->dispatch('toast', type: 'error', message: 'Data RJ tidak ditemukan, simpan dibatalkan.');
                    return;
                }

                // 5. Append ke penunjang yang sudah ada — tidak overwrite key lain
                $existing = $data['pemeriksaan']['penunjang'] ?? '';

                // Idempotency: skip kalau $text sudah ada di tail (handle double-fire)
                if (str_ends_with(rtrim($existing), trim($text))) {
                    $this->muatDariDokumen($data);
                    return;
                }

                $data['pemeriksaan']['penunjang'] = trim(($existing ? $existing . "\n" : '') . $text);

                // 6. Persist + sync
                $this->updateJsonRJ($this->rjNo, $data);
                $this->muatDariDokumen($data);

                // 7. Audit log
                $this->appendAdminLogRJ((int) $this->rjNo, 'Terima hasil laborat ke Penunjang Pemeriksaan RJ', 'MR');
            });

            $this->afterSave('Data laboratorium berhasil dikirim ke Penunjang.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal mengirim ke Penunjang: ' . $e->getMessage());
        }
    }

    /* ===============================
     | UPLOAD HASIL PENUNJANG
     =============================== */
    #[Authorize('rj.emr.uploadPenunjang')]
    public function uploadHasilPenunjang(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form terkunci, tidak dapat mengupload file.');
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
                // Lock row dulu
                $this->lockRJRow($this->rjNo);

                $data = $this->findDataRJ($this->rjNo) ?? [];

                if (empty($data)) {
                    $this->dispatch('toast', type: 'error', message: 'Data RJ tidak ditemukan.');
                    return;
                }

                // Standar: storeAs dengan filename dmYHis.{ext}, simpan filename only di JSON.
                // Folder fisik: storage/app/private/upload/penunjang/emr/uploadHasilPenunjang/
                $ext = $this->filePDF->getClientOriginalExtension();
                $filename = \Carbon\Carbon::now()->format('dmYHis') . '.' . $ext;
                $this->filePDF->storeAs('upload/penunjang/emr/uploadHasilPenunjang', $filename, 'local');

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

                $this->updateJsonRJ($this->rjNo, $data);
                $this->muatDariDokumen($data);

                // Audit log
                $this->appendAdminLogRJ((int) $this->rjNo, 'Upload hasil penunjang RJ — ' . $this->descPDF . ' (' . $filename . ')', 'MR');
            });

            $this->reset(['filePDF', 'descPDF']);
            $this->resetValidation(['filePDF', 'descPDF']);
            $this->incrementVersion('modal-pemeriksaan-rj');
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
    #[Authorize('rj.emr.uploadPenunjang')]
    public function deleteHasilPenunjang(string $file): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form terkunci, tidak dapat menghapus file.');
            return;
        }

        try {
            DB::transaction(function () use ($file) {
                // Lock row dulu
                $this->lockRJRow($this->rjNo);

                $data = $this->findDataRJ($this->rjNo) ?? [];

                if (empty($data)) {
                    $this->dispatch('toast', type: 'error', message: 'Data RJ tidak ditemukan.');
                    return;
                }

                // Ambil filename saja (lepas path lama bila ada), lalu hapus dari folder
                // sesuai setting kita: upload/penunjang/emr/uploadHasilPenunjang/.
                // Coba juga $file as-is untuk file legacy di lokasi lama yang belum dimigrasi.
                $filename = basename($file);
                $namespace = 'upload/penunjang/emr/uploadHasilPenunjang';
                $candidates = array_unique([
                    $namespace . '/' . $filename,
                    $file, // legacy as-is (mis. 'uploadHasilPenunjang/xxx.pdf' atau full path lama)
                ]);
                foreach ($candidates as $cand) {
                    if (Storage::disk('local')->exists($cand)) {
                        Storage::disk('local')->delete($cand);
                    }
                }

                // Tangkap keterangan file sebelum dihapus (untuk audit log)
                $removedFile = collect($data['pemeriksaan']['uploadHasilPenunjang'] ?? [])->firstWhere('file', $file);
                $removedFileLabel = trim(($removedFile['desc'] ?? '') . ' (' . basename($file) . ')');

                // Hapus dari array
                $data['pemeriksaan']['uploadHasilPenunjang'] = collect($data['pemeriksaan']['uploadHasilPenunjang'] ?? [])
                    ->filter(fn($item) => ($item['file'] ?? '') !== $file)
                    ->values()
                    ->toArray();

                $this->updateJsonRJ($this->rjNo, $data);
                $this->muatDariDokumen($data);

                // Audit log
                $this->appendAdminLogRJ((int) $this->rjNo, 'Hapus hasil penunjang RJ — ' . $removedFileLabel, 'MR');
            });

            $this->incrementVersion('modal-pemeriksaan-rj');
            $this->dispatch('toast', type: 'success', message: 'File berhasil dihapus.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghapus file: ' . $e->getMessage());
        }
    }

    /* ===============================
     | OPEN / CLOSE MODAL LIHAT PDF
     =============================== */
    #[Authorize('rj.emr.lihatUploadPenunjang')]
    public function openModalViewPenunjang(string $file): void
    {
        // Strategi: ambil filename saja dari value apapun (full path / filename only),
        // lalu rakit path sesuai setting kita. Coba mount/ → upload/ → legacy as-is.
        $disk = \Storage::disk('local');
        $filename = basename($file);
        $candidates = array_filter(
            array_unique([
                'mount/penunjang/emr/uploadHasilPenunjang/' . $filename, // canonical (SMB share)
                'upload/penunjang/emr/uploadHasilPenunjang/' . $filename, // cache lokal
                $file, // legacy as-is
            ]),
        );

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
     | SET PERAWAT PEMERIKSA
     =============================== */
    public function setPerawatPemeriksa(): void
    {
        if ($this->isFormLocked) {
            return;
        }

        if (auth()->user()->hasRole('Perawat')) {
            $this->pemeriksaan['tandaVital']['perawatPemeriksa'] = auth()->user()->myuser_name;
            $this->pemeriksaan['tandaVital']['perawatPemeriksaCode'] = auth()->user()->myuser_code;
            $this->incrementVersion('modal-pemeriksaan-rj');
        } else {
            $this->dispatch('toast', type: 'error', message: 'Hanya user dengan role Perawat yang dapat melakukan TTD-E.');
        }
    }

    /* ===============================
     | SET WAKTU PEMERIKSAAN
     =============================== */
    public function setWaktuPemeriksaan($time): void
    {
        if ($this->isFormLocked) {
            return;
        }

        $this->pemeriksaan['tandaVital']['waktuPemeriksaan'] = $time;
        $this->incrementVersion('modal-pemeriksaan-rj');
    }

    /* ===============================
     | REFRESH DARI EVENT MODUL LAIN
     | Tidak perlu lock — hanya baca + sync lokal
     =============================== */
    #[On('laborat-order-terkirim')]
    public function terimaLaboratOrder(): void
    {
        $data = $this->findDataRJ($this->rjNo);
        if ($data) {
            $this->pemeriksaan['pemeriksaanPenunjang'] = $data['pemeriksaan']['pemeriksaanPenunjang'] ?? [];
            $this->muatJumlahPenunjang($data);
        }
        $this->incrementVersion('modal-pemeriksaan-rj');
    }

    #[On('radiologi-order-terkirim')]
    public function terimaRadiologiOrder(): void
    {
        $data = $this->findDataRJ($this->rjNo);
        if ($data) {
            $this->pemeriksaan['pemeriksaanPenunjang'] = $data['pemeriksaan']['pemeriksaanPenunjang'] ?? [];
            $this->muatJumlahPenunjang($data);
        }
        $this->incrementVersion('modal-pemeriksaan-rj');
    }

    /** Chip Pelayanan Penunjang ikut berubah saat Lab Luar, Kamar Operasi, atau Pemeriksaan Alat menyimpan. */
    #[On('lab-luar-rj.updated')]
    #[On('kamar-operasi-rj.updated')]
    #[On('refresh-after-kamar-operasi.saved')]
    #[On('refresh-after-rj.saved')]
    public function perbaruiJumlahPenunjang(): void
    {
        if ($this->rjNo) {
            $this->muatJumlahPenunjang($this->findDataRJ($this->rjNo) ?: []);
        }
    }

    /** Hitung order per jenis (syarat sama dengan daftar masing-masing) untuk angka di chip. */
    private function muatJumlahPenunjang(array $dataKunjungan): void
    {
        $rjNo = (string) $this->rjNo;
        $this->jumlahPenunjangList = [
            'lab' => (int) DB::table('lbtxn_checkuphdrs as h')->where('h.ref_no', $rjNo)->where('h.status_rjri', 'RJ')
                ->whereExists(fn($subQuery) => $subQuery->select(DB::raw(1))->from('lbtxn_checkupdtls as d')
                    ->whereColumn('d.checkup_no', 'h.checkup_no')->whereNotNull('d.price'))
                ->count(),
            'labLuar' => (int) DB::table('lbtxn_checkupoutdtls as o')->join('lbtxn_checkuphdrs as h', 'o.checkup_no', '=', 'h.checkup_no')
                ->where('h.ref_no', $rjNo)->where('h.status_rjri', 'RJ')->where('h.checkup_status', '!=', 'F')->count(),
            'radiologi' => (int) DB::table('rstxn_rjrads')->where('rj_no', $rjNo)->count(),
            'alat' => count(array_filter((array) ($dataKunjungan['pemeriksaanAlat'] ?? []), fn($entri) => empty($entri['batal']))),
            'operasi' => (int) DB::table('rstxn_oks')->where('status_rjri', 'RJ')->where('ref_no', $rjNo)->count(),
        ];
    }

    /* ===============================
     | UPDATED HOOK
     =============================== */
    /**
     * Status Psikiatri: nyalakan/matikan satu opsi pilihan-ganda lewat x-toggle (Mode 2).
     * Dikirim INDEKS opsi, bukan teksnya — argumen string lewat wireClick ter-escape dua kali.
     */
    public function togglePilihanPsikiatri(string $field, int $indeks): void
    {
        if ($this->isFormLocked) {
            return;
        }

        $daftarOpsi =
            [
                'mood' => PsikiatriOptions::MOOD,
                'bentukPikir' => PsikiatriOptions::BENTUK_PIKIR,
                'isiPikir' => PsikiatriOptions::ISI_PIKIR,
                'arusPikir' => PsikiatriOptions::ARUS_PIKIR,
                'halusinasiJenis' => PsikiatriOptions::HALUSINASI,
            ][$field] ?? [];
        $opsi = $daftarOpsi[$indeks] ?? null;

        if ($opsi === null) {
            return;
        }

        $terpilih = (array) ($this->pemeriksaan['pemeriksaanPsikiatri'][$field] ?? []);
        $this->pemeriksaan['pemeriksaanPsikiatri'][$field] = in_array($opsi, $terpilih, true) ? array_values(array_diff($terpilih, [$opsi])) : [...$terpilih, $opsi];
    }

    public function updated($propertyName, $value): void
    {
        // Auto-hitung IMT saat BB atau TB berubah
        if (str_contains($propertyName, 'pemeriksaan.nutrisi.bb') || str_contains($propertyName, 'pemeriksaan.nutrisi.tb')) {
            $this->hitungIMT();
        }

        // Psikiatri: isian turunan dikosongkan bila induknya tak lagi berlaku.
        if ($propertyName === 'pemeriksaan.pemeriksaanPsikiatri.kesadaranStatus' && $value !== 'GCS') {
            $this->pemeriksaan['pemeriksaanPsikiatri']['kesadaranGcs'] = '';
        }
        if ($propertyName === 'pemeriksaan.pemeriksaanPsikiatri.halusinasi' && !$value) {
            $this->pemeriksaan['pemeriksaanPsikiatri']['halusinasiJenis'] = [];
        }

        // Sync radio button suspekAkibatKerja ke irisan pemeriksaan
        if ($propertyName === 'suspekAkibatKerja') {
            $this->suspekAkibatKerja = $value;
            $this->pemeriksaan['suspekAkibatKerja']['suspekAkibatKerja'] = $value;
        }
    }

    /* ===============================
     | CLOSE MODAL
     =============================== */
    public function closeModal(): void
    {
        $this->resetValidation();
        $this->resetForm();
        $this->dispatch('close-modal', name: 'rm-pemeriksaan-actions');
    }

    /* ===============================
     | HELPERS
     =============================== */
    private function hitungIMT(): void
    {
        $bb = (float) ($this->pemeriksaan['nutrisi']['bb'] ?? 0);
        $tb = (float) ($this->pemeriksaan['nutrisi']['tb'] ?? 0);
        $tbM = $tb / 100;

        $this->pemeriksaan['nutrisi']['imt'] = $tbM > 0 ? round($bb / ($tbM * $tbM), 2) : 0;
    }

    private function afterSave(string $message, bool $silent = false): void
    {
        $this->incrementVersion('modal-pemeriksaan-rj');
        $this->dispatch('refresh-after-rj.saved');

        // Silent saat dipanggil oleh save-all (mis. Simpan SKDP) → cegah toast bertumpuk.
        if (!$silent) {
            $this->dispatch('toast', type: 'success', message: $message);
        }
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->psikiatriTerbuka = false;
        $this->jumlahPenunjangList = [];
        $this->filePDF = null;
        $this->descPDF = '';
        $this->viewFilePDF = '';
    }
};

?>

<div>
    {{-- CONTAINER UTAMA --}}
    <div class="flex flex-col w-full" wire:key="{{ $this->renderKey('modal-pemeriksaan-rj', [$rjNo ?? 'new']) }}">

        {{-- BODY --}}
        <div class="w-full mx-auto">
            <div
                class="w-full p-4 space-y-6 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">

                @if (!empty($pemeriksaan))
                    <div class="w-full mb-1">
                        <div class="grid grid-cols-1">
                            <div id="TransaksiRawatJalan" class="px-2">
                                <div x-data="{ activeTab: 'Umum' }">

                                    {{-- TAB NAVIGATION --}}
                                    <x-scrollable-tabs class="px-2 border-b border-hairline dark:border-gray-700">
                                        <div class="flex flex-nowrap gap-2 -mb-px">

                                            {{-- UMUM --}}
                                            <x-tab variant="underline"
                                                active-expr="activeTab === '{{ $pemeriksaan['umumTab'] ?? 'Umum' }}'"
                                                x-on:click="activeTab = '{{ $pemeriksaan['umumTab'] ?? 'Umum' }}'">
                                                {{ $pemeriksaan['umumTab'] ?? 'Umum' }}
                                            </x-tab>

                                            {{-- ANATOMI — hidden untuk role Dokter --}}
                                            @unlessrole('Dokter')
                                                <x-tab variant="underline" active-expr="activeTab === 'Anatomi'"
                                                    x-on:click="activeTab = 'Anatomi'">
                                                    Anatomi
                                                </x-tab>
                                            @endunlessrole

                                            {{-- PELAYANAN PENUNJANG --}}
                                            <x-tab variant="underline" active-expr="activeTab === 'PenunjangHasil'"
                                                x-on:click="activeTab = 'PenunjangHasil'">
                                                Pelayanan Penunjang
                                            </x-tab>

                                            {{-- UPLOAD PENUNJANG — hidden untuk role Dokter --}}
                                            @unlessrole('Dokter')
                                                <x-tab variant="underline"
                                                    active-expr="activeTab === 'UploadPenunjangHasil'"
                                                    x-on:click="activeTab = 'UploadPenunjangHasil'">
                                                    Upload Penunjang
                                                </x-tab>
                                            @endunlessrole

                                            {{-- HASIL PENUNJANG (semua kunjungan) --}}
                                            <x-tab variant="underline" active-expr="activeTab === 'HasilPenunjang'"
                                                x-on:click="activeTab = 'HasilPenunjang'"
                                                class="inline-flex items-center gap-2">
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

                                    {{-- TAB CONTENTS --}}
                                    <div class="p-2 rounded-lg bg-canvas mt-4 dark:bg-gray-800"
                                        x-show.transition.in.opacity.duration.600="activeTab === '{{ $pemeriksaan['umumTab'] ?? 'Umum' }}'">
                                        @include('pages.transaksi.rj.emr-rj.pemeriksaan.tabs.umum-tab')
                                    </div>

                                    <div class="p-2 rounded-lg bg-canvas mt-4 dark:bg-gray-800"
                                        x-show.transition.in.opacity.duration.600="activeTab === 'Fisik'">
                                        @include('pages.transaksi.rj.emr-rj.pemeriksaan.tabs.fisik-tab')
                                    </div>

                                    @unlessrole('Dokter')
                                        <div class="p-2 rounded-lg bg-canvas mt-4 dark:bg-gray-800"
                                            x-show.transition.in.opacity.duration.600="activeTab === 'Anatomi'">
                                            @include('pages.transaksi.rj.emr-rj.pemeriksaan.tabs.anatomi-tab')
                                        </div>
                                    @endunlessrole

                                    <div class="p-2 rounded-lg bg-canvas mt-4 dark:bg-gray-800"
                                        x-show.transition.in.opacity.duration.600="activeTab === 'UjiFungsi'">
                                        @include('pages.transaksi.rj.emr-rj.pemeriksaan.tabs.uji-fungsi-tab')
                                    </div>

                                    <div class="p-2 rounded-lg bg-canvas mt-4 dark:bg-gray-800"
                                        x-show.transition.in.opacity.duration.600="activeTab === 'Penunjang'">
                                        @include('pages.transaksi.rj.emr-rj.pemeriksaan.tabs.penunjang-tab')
                                    </div>

                                    <div class="p-2 rounded-lg bg-surface-soft dark:bg-gray-800"
                                        x-show.transition.in.opacity.duration.600="activeTab === 'PenunjangHasil'">
                                        @include('pages.transaksi.rj.emr-rj.pemeriksaan.tabs.pelayanan-penunjang-tab')
                                    </div>

                                    @unlessrole('Dokter')
                                        <div class="p-2 rounded-lg bg-surface-soft dark:bg-gray-800"
                                            x-show.transition.in.opacity.duration.600="activeTab === 'UploadPenunjangHasil'">
                                            @include('pages.transaksi.rj.emr-rj.pemeriksaan.tabs.upload-pelayanan-penunjang-tab')
                                        </div>
                                    @endunlessrole

                                    <div class="p-2 rounded-lg bg-surface-soft dark:bg-gray-800"
                                        x-show.transition.in.opacity.duration.600="activeTab === 'HasilPenunjang'">
                                        @include('pages.transaksi.rj.emr-rj.pemeriksaan.tabs.hasil-penunjang-tab')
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
