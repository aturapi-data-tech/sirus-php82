<?php
// resources/views/pages/transaksi/penunjang/radiologi/⚡upload-radiologi-bacaan-actions.blade.php
//
// Sibling action component — HASIL BACAAN saja (2 modal):
//   - rad-upload-pdf  : Upload PDF manual ke kolom rad_upload_pdf
//   - rad-generate    : Generate PDF dari narasi TinyMCE, simpan ke
//                       hasil_bacaan (CLOB) + render PDF ke rad_upload_pdf.
//
// Listener events dari halaman utama:
//   - radiologi.bacaan.upload.open   (source, dtlNo, refNo)
//   - radiologi.bacaan.generate.open (source, dtlNo, refNo)
//   - radiologi.ttd-perwakilan.open  (source, dtlNo, refNo) — TTD-E atas nama dokter radiolog
//
// Setelah save sukses, dispatch 'radiologi-refresh' ke parent.

use Livewire\Component;
use Livewire\Attributes\Locked;
use Livewire\WithFileUploads;
use Livewire\Attributes\On;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Authorize;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use App\Services\SatuSehat\AntreanSatuSehat;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Txn\Ri\EmrRITrait;

new class extends Component {
    use WithFileUploads, WithValidationToastTrait;
    // EMR traits utk lock{RJ,UGD,RI}Row + appendAdminLog{RJ,UGD,RI} (riwayat TTD-E ke log kunjungan induk).
    use EmrRJTrait, EmrUGDTrait, EmrRITrait;

    public string $selectedSource = '';
    #[Locked] // kunci record — tak boleh diubah dari klien (celah ID)
    public ?int $selectedDtl = null;
    #[Locked] // kunci record — tak boleh diubah dari klien (celah ID)
    public ?int $selectedRefNo = null;

    public $pdfFile = null;
    public string $hasilBacaan = '';
    public ?string $drRadiologi = null;
    public bool $sudahAdaBacaanTertulis = false;
    // Modal Hasil Bacaan pola Resume Medis: terkunci (sudah TTD-E) → mode Lihat, tanpa generate ulang.
    public bool $bacaanTerkunci = false;
    // Modal dibuka atas draft bacaan tersimpan (pola modul dokumen: banner "lanjut" + tombol Simpan Perubahan).
    public bool $lanjutDraftBacaan = false;
    public string $namaDokterTtd = '';
    public string $diwakilkanTtd = '';
    // true = dialog TTD-E dibuka dari modal Hasil Bacaan (pola lab: pilih dokter saat TTD-E, lalu PDF disusun).
    public bool $ttdUntukBacaan = false;
    // Tgl Bacaan (dd/mm/yyyy HH:mm:ss) — diisi di modal Hasil Bacaan / dialog TTD-E upload PDF; dulu sel daftar.
    public string $tglBacaan = '';

    /* ===============================
     | OPEN UPLOAD PDF (HASIL BACAAN) MODAL
     =============================== */
    #[On('radiologi.bacaan.upload.open')]
    #[Authorize('penunjang.radiologi.upload.ubah')]
    public function openUploadPdfModal(string $source, int $dtlNo, int $refNo): void
    {
        $this->selectedSource = $source;
        $this->selectedDtl = $dtlNo;
        $this->selectedRefNo = $refNo;
        $this->pdfFile = null;
        $this->resetValidation();
        if ($this->tolakBilaTerkunci()) {
            return;
        }
        $this->dispatch('open-modal', name: 'rad-upload-pdf');
    }

    public function closeUploadPdfModal(): void
    {
        $this->dispatch('close-modal', name: 'rad-upload-pdf');
        $this->reset(['selectedSource', 'selectedDtl', 'selectedRefNo', 'pdfFile']);
    }

    protected function rules(): array
    {
        return ['pdfFile' => 'required|file|mimes:pdf,jpg,jpeg|max:5120'];
    }

    protected function messages(): array
    {
        return [
            'pdfFile.required' => 'File wajib dipilih.',
            'pdfFile.mimes' => 'Format harus PDF atau JPG.',
            'pdfFile.max' => 'Ukuran maksimal 5 MB.',
            'pdfFile.file' => ':attribute harus berupa berkas.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'pdfFile' => 'Berkas',
        ];
    }

    #[Authorize('penunjang.radiologi.upload.ubah')]
    public function uploadPdf(): void
    {
        $this->validateWithToast();
        if ($this->tolakBilaTerkunci()) {
            return;
        }

        // Standar private disk: storage/app/private/radiologi-hasil/{dmYHis.pdf}
        $namespace = 'upload/penunjang/radiologi';

        try {
            // 1. Hapus PDF lama
            if ($this->selectedSource === 'RJ') {
                $existing = DB::table('rstxn_rjrads')->where('rad_dtl', $this->selectedDtl)->where('rj_no', $this->selectedRefNo)->value('rad_upload_pdf');
            } elseif ($this->selectedSource === 'UGD') {
                $existing = DB::table('rstxn_ugdrads')->where('rad_dtl', $this->selectedDtl)->where('rj_no', $this->selectedRefNo)->value('rad_upload_pdf');
            } else { // RI
                $existing = DB::table('rstxn_riradiologs')->where('rirad_no', $this->selectedDtl)->where('rihdr_no', $this->selectedRefNo)->value('rad_upload_pdf');
            }
            if (!empty($existing) && is_string($existing)) {
                if (str_contains($existing, '/') && Storage::disk('public')->exists($existing)) {
                    Storage::disk('public')->delete($existing);
                } elseif (Storage::disk('local')->exists($namespace . '/' . $existing)) {
                    Storage::disk('local')->delete($namespace . '/' . $existing);
                }
            }

            // 2. Simpan PDF baru ke private disk
            $filename = Carbon::now()->format('dmYHis') . '.pdf';
            $this->pdfFile->storeAs($namespace, $filename, 'local');

            // 3. Update DB — hanya nama file
            if ($this->selectedSource === 'RJ') {
                DB::table('rstxn_rjrads')->where('rad_dtl', $this->selectedDtl)->where('rj_no', $this->selectedRefNo)->update(['rad_upload_pdf' => $filename]);
            } elseif ($this->selectedSource === 'UGD') {
                DB::table('rstxn_ugdrads')->where('rad_dtl', $this->selectedDtl)->where('rj_no', $this->selectedRefNo)->update(['rad_upload_pdf' => $filename]);
            } else { // RI
                DB::table('rstxn_riradiologs')->where('rirad_no', $this->selectedDtl)->where('rihdr_no', $this->selectedRefNo)->update(['rad_upload_pdf' => $filename]);
            }

            $this->dispatch('toast', type: 'success', message: 'Hasil bacaan PDF berhasil di-upload.');
            // SATUSEHAT TIDAK ditaruh di sini: PDF belum ber-TTD-E (dokter & Tgl Bacaan kosong). Kiriman radiologi
            // ditaruh saat "TTD-E atas nama Dokter" (simpanTtdPerwakilan) / "TTD-E & Kunci" (generatePdf).
            $this->closeUploadPdfModal();
            $this->dispatch('radiologi-refresh');
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal upload: ' . $e->getMessage());
        }
    }

    /* ===============================
     | TTD-E PERWAKILAN — radiografer menandatangani atas nama dokter radiolog (pola Telaah apoteker).
     | dr_radiologi = NAMA (kebiasaan lama), dr_radiologi_id = kode (SATUSEHAT & cetak),
     | ttd_petugas_* = radiografer yang mewakilkan.
     =============================== */
    #[On('radiologi.ttd-perwakilan.open')]
    #[Authorize('penunjang.radiologi.upload.ubah')]
    public function bukaTtdPerwakilan(string $source, int $dtlNo, int $refNo): void
    {
        $this->selectedSource = $source;
        $this->selectedDtl = $dtlNo;
        $this->selectedRefNo = $refNo;
        $this->resetValidation();

        if ($this->tolakBilaTerkunci()) {
            return;
        }
        $row = $this->getSelectedRowFull();
        $this->tglBacaan = (string) ($row->tgl_bacaan ?? '');
        $this->drRadiologi = $this->kodeDokterRadiolog($row);
        $this->sudahAdaBacaanTertulis = $row && !empty($row->hasil_bacaan);
        if (empty($this->drRadiologi) && $this->dokterRadiologOptions->count() === 1) {
            $this->drRadiologi = (string) $this->dokterRadiologOptions->first()->dr_id;
        }

        $this->dispatch('open-modal', name: 'rad-ttd-perwakilan');
    }

    public function tutupTtdPerwakilan(): void
    {
        $this->dispatch('close-modal', name: 'rad-ttd-perwakilan');
        if ($this->ttdUntukBacaan) {
            $this->ttdUntukBacaan = false;
            return;
        }
        $this->reset(['selectedSource', 'selectedDtl', 'selectedRefNo', 'drRadiologi', 'sudahAdaBacaanTertulis', 'tglBacaan']);
    }

    /**
     * TTD-E & Kunci di modal Hasil Bacaan (pola Simpan Hasil lab): isi bacaan divalidasi dulu, lalu dialog
     * TTD-E dibuka untuk memilih dokter radiolog. Simpan di dialog → generatePdf() (PDF disusun sekali + kunci).
     */
    #[Authorize('penunjang.radiologi.upload.ubah')]
    public function mintaTtdBacaan(): void
    {
        $this->validateWithToast(
            ['hasilBacaan' => $this->aturanHasilBacaan()],
            ['hasilBacaan.required' => ':attribute wajib diisi.', 'hasilBacaan.max' => ':attribute maksimal :max karakter.'],
            ['hasilBacaan' => 'Hasil bacaan'],
        );
        $this->validasiTglBacaan(true);
        if ($this->tolakBilaTerkunci()) {
            return;
        }
        $this->resetValidation('drRadiologi');
        if (empty($this->drRadiologi) && $this->dokterRadiologOptions->count() === 1) {
            $this->drRadiologi = (string) $this->dokterRadiologOptions->first()->dr_id;
        }
        $this->sudahAdaBacaanTertulis = false;
        $this->ttdUntukBacaan = true;
        $this->dispatch('open-modal', name: 'rad-ttd-perwakilan');
    }

    #[Authorize('penunjang.radiologi.upload.ubah')]
    public function simpanTtdPerwakilan(): void
    {
        if ($this->ttdUntukBacaan) {
            $this->generatePdf();
            if (!$this->getErrorBag()->any() && empty($this->selectedDtl)) {
                // generatePdf sukses → modal Hasil Bacaan sudah ditutup & baris direset.
                $this->ttdUntukBacaan = false;
                $this->dispatch('close-modal', name: 'rad-ttd-perwakilan');
            }
            return;
        }

        if (!in_array($this->selectedSource, ['RJ', 'UGD', 'RI'], true) || empty($this->selectedDtl) || empty($this->selectedRefNo)) {
            $this->dispatch('toast', type: 'error', message: 'Data pemeriksaan tidak dikenali, buka ulang.');
            return;
        }

        $this->validateWithToast(
            ['drRadiologi' => 'required|string|max:20'],
            ['drRadiologi.required' => ':attribute wajib dipilih.', 'drRadiologi.max' => ':attribute maksimal :max karakter.'],
            ['drRadiologi' => 'Dokter radiolog'],
        );
        $this->validasiTglBacaan(true);

        $dokter = $this->dokterRadiologOptions->firstWhere('dr_id', $this->drRadiologi);
        if (!$dokter) {
            $this->addError('drRadiologi', 'Dokter radiolog tidak ada di daftar dokter Radiologi aktif.');
            return;
        }

        try {
            $this->simpanDokterRadiolog($dokter->dr_id, $dokter->dr_name, ['tgl_bacaan' => $this->nilaiTglBacaan()]);
            $this->dispatch('toast', type: 'success', message: "TTD-E tersimpan atas nama {$dokter->dr_name}.");
            $this->taruhKirimRadiologiSatuSehat();
            $this->tutupTtdPerwakilan();
            $this->dispatch('radiologi-refresh');
        } catch (\Throwable $exception) {
            $this->dispatch('toast', type: 'error', message: 'Gagal TTD-E: ' . $exception->getMessage());
        }
    }

    /**
     * Tulis dokter radiolog (nama + kode) + radiografer yang mewakilkan, plus kolom tambahan, ke tabel
     * sumbernya — dalam transaksi + lockForUpdate. TTD-E = KUNCI: baris yang sudah ber-dr_radiologi_id
     * ditolak (revisi hanya lewat Buka Kunci Manager ke atas). Riwayat → userLogs induk (kategori MR).
     */
    private function simpanDokterRadiolog(string $kodeDokter, string $namaDokter, array $kolomTambahan): void
    {
        DB::transaction(function () use ($kodeDokter, $namaDokter, $kolomTambahan) {
            $baris = $this->queryBarisTerpilih();
            $row = $baris?->lockForUpdate()->first(['dr_radiologi_id']);
            if (!$row) {
                throw new \RuntimeException('Data order tidak ditemukan.');
            }
            if (!empty($row->dr_radiologi_id)) {
                throw new \RuntimeException('Sudah TTD-E & terkunci. Revisi hanya lewat Buka Kunci oleh Manager ke atas.');
            }
            $this->queryBarisTerpilih()->update(array_merge($kolomTambahan, [
                'dr_radiologi' => $namaDokter,
                'dr_radiologi_id' => $kodeDokter,
                'ttd_petugas_nama' => auth()->user()->myuser_name,
                'ttd_petugas_kode' => auth()->user()->myuser_code,
                'ttd_petugas_waktu' => DB::raw('SYSDATE'),
            ]));
            $this->logTtdKeInduk("TTD-E Radiologi #{$this->selectedDtl} atas nama {$namaDokter}, diwakilkan " . auth()->user()->myuser_name
                . (array_key_exists('hasil_bacaan', $kolomTambahan) ? ' (Generate hasil bacaan)' : ''));
        });
    }

    /** Query baris order terpilih per sumber; null bila sumber tak dikenal. */
    private function queryBarisTerpilih()
    {
        if ($this->selectedSource === 'RJ') {
            return DB::table('rstxn_rjrads')->where('rad_dtl', $this->selectedDtl)->where('rj_no', $this->selectedRefNo);
        }
        if ($this->selectedSource === 'UGD') {
            return DB::table('rstxn_ugdrads')->where('rad_dtl', $this->selectedDtl)->where('rj_no', $this->selectedRefNo);
        }
        if ($this->selectedSource === 'RI') {
            return DB::table('rstxn_riradiologs')->where('rirad_no', $this->selectedDtl)->where('rihdr_no', $this->selectedRefNo);
        }

        return null;
    }

    /** true + toast bila order terpilih sudah TTD-E (terkunci). */
    private function tolakBilaTerkunci(): bool
    {
        $terkunci = !empty($this->queryBarisTerpilih()?->value('dr_radiologi_id'));
        if ($terkunci) {
            $this->dispatch('toast', type: 'warning', message: 'Sudah TTD-E & terkunci. Revisi hanya lewat Buka Kunci oleh Manager ke atas.');
        }

        return $terkunci;
    }

    /** Riwayat TTD-E → userLogs kunjungan induk (kategori MR). Panggil DI DALAM DB::transaction. */
    private function logTtdKeInduk(string $keterangan): void
    {
        $refNo = (int) $this->selectedRefNo;
        if ($this->selectedSource === 'RJ') {
            $this->lockRJRow($refNo);
            $this->appendAdminLogRJ($refNo, $keterangan, 'MR');
        }
        if ($this->selectedSource === 'UGD') {
            $this->lockUGDRow($refNo);
            $this->appendAdminLogUGD($refNo, $keterangan, 'MR');
        }
        if ($this->selectedSource === 'RI') {
            $this->lockRIRow($refNo);
            $this->appendAdminLogRI($refNo, $keterangan, 'MR');
        }
    }

    /* ===============================
     | OPEN GENERATE HASIL BACAAN MODAL
     =============================== */
    #[On('radiologi.bacaan.generate.open')]
    #[Authorize('penunjang.radiologi.upload.ubah')]
    public function openGenerateModal(string $source, int $dtlNo, int $refNo): void
    {
        $this->selectedSource = $source;
        $this->selectedDtl = $dtlNo;
        $this->selectedRefNo = $refNo;
        $this->resetValidation();

        $row = $this->getSelectedRowFull();
        $this->isiStatusTtdBacaan($row);
        $this->tglBacaan = (string) ($row->tgl_bacaan ?? '');
        $this->lanjutDraftBacaan = !$this->bacaanTerkunci && $row && !empty($row->hasil_bacaan);
        $this->hasilBacaan = $row && !empty($row->hasil_bacaan) ? (string) $row->hasil_bacaan : '';
        // Kode dokter di dr_radiologi_id (dr_radiologi tetap NAMA, kebiasaan lama). Baris lama yang sempat
        // menyimpan kode di dr_radiologi tetap dikenali; nama teks lama tak dicocokkan → pilih ulang.
        $this->drRadiologi = $this->kodeDokterRadiolog($row);

        // Auto-generate dokter radiolog yang betul: kalau belum terisi & hanya
        // ada 1 radiolog aktif, default ke dia (kasus RS 1 radiolog) supaya hasil
        // langsung memuat dokter yang benar tanpa harus dipilih manual.
        if (empty($this->drRadiologi)) {
            $opts = $this->dokterRadiologOptions;
            if ($opts->count() === 1) {
                $this->drRadiologi = (string) $opts->first()->dr_id;
            }
        }

        $this->dispatch('open-modal', name: 'rad-generate');
    }

    /** Status TTD-E baris terpilih untuk modal Hasil Bacaan (mode Lihat bila terkunci). */
    private function isiStatusTtdBacaan(?object $row): void
    {
        $this->bacaanTerkunci = $row && !empty($row->dr_radiologi_id);
        $this->namaDokterTtd = $this->bacaanTerkunci ? (string) $row->dr_radiologi : '';
        $this->diwakilkanTtd = $this->bacaanTerkunci && !empty($row->ttd_petugas_nama)
            ? trim($row->ttd_petugas_nama . ' · ' . ($row->ttd_petugas_waktu ?? '')) : '';
    }

    public function setTglBacaanSekarang(): void
    {
        $this->tglBacaan = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
        $this->resetValidation('tglBacaan');
    }

    /** Validasi Tgl Bacaan: wajib saat TTD-E (waktu hasil SATUSEHAT & cetak), boleh kosong saat Simpan Draft. */
    private function validasiTglBacaan(bool $wajib): void
    {
        $this->validateWithToast(
            ['tglBacaan' => [$wajib ? 'required' : 'nullable', 'date_format:d/m/Y H:i:s']],
            ['tglBacaan.required' => ':attribute wajib diisi.', 'tglBacaan.date_format' => ':attribute harus berformat dd/mm/yyyy HH:mm:ss.'],
            ['tglBacaan' => 'Tgl Bacaan'],
        );
    }

    /** Nilai kolom tgl_bacaan (DATE Oracle) dari isian; null bila kosong. */
    private function nilaiTglBacaan()
    {
        if (trim($this->tglBacaan) === '') {
            return null;
        }
        $tanggal = Carbon::createFromFormat('d/m/Y H:i:s', trim($this->tglBacaan));

        return DB::raw("TO_DATE('" . $tanggal->format('Y-m-d H:i:s') . "','YYYY-MM-DD HH24:MI:SS')");
    }

    private function aturanHasilBacaan(): array
    {
        return [
            'bail',
            'required',
            'string',
            'max:65000',
            function ($attribute, $value, $fail) {
                if (mb_strlen(trim(strip_tags((string) $value))) < 5) {
                    $fail('Hasil bacaan harus diisi (minimal 5 karakter teks).');
                }
            },
        ];
    }

    /**
     * Simpan Draft (pola Resume Medis): teks hasil bacaan disimpan TANPA PDF & TANPA TTD-E — boleh dicicil.
     * PDF baru disusun sekali saat TTD-E & Kunci.
     */
    #[Authorize('penunjang.radiologi.upload.ubah')]
    public function simpanDraftBacaan(): void
    {
        $this->validateWithToast(
            ['hasilBacaan' => $this->aturanHasilBacaan()],
            ['hasilBacaan.required' => ':attribute wajib diisi.', 'hasilBacaan.max' => ':attribute maksimal :max karakter.'],
            ['hasilBacaan' => 'Hasil bacaan'],
        );
        $this->validasiTglBacaan(false);

        try {
            DB::transaction(function () {
                $row = $this->queryBarisTerpilih()?->lockForUpdate()->first(['dr_radiologi_id']);
                if (!$row) {
                    throw new \RuntimeException('Data order tidak ditemukan.');
                }
                if (!empty($row->dr_radiologi_id)) {
                    throw new \RuntimeException('Sudah TTD-E & terkunci. Revisi hanya lewat Buka Kunci oleh Manager ke atas.');
                }
                $this->queryBarisTerpilih()->update(['hasil_bacaan' => $this->hasilBacaan, 'tgl_bacaan' => $this->nilaiTglBacaan()]);
                $this->logTtdKeInduk("Simpan Draft hasil bacaan Radiologi #{$this->selectedDtl} oleh " . auth()->user()->myuser_name);
            });
            $this->dispatch('toast', type: 'success', message: 'Draft hasil bacaan tersimpan (belum TTD-E).');
            $this->closeGenerateModal();
            $this->dispatch('radiologi-refresh');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal simpan draft: ' . $e->getMessage());
        }
    }

    /**
     * Buka Kunci (pola Resume Medis, tombol di footer modal) — hanya Manager ke atas
     * (penunjang.radiologi.upload.bukaKunci). dr_radiologi_id & ttd_petugas_* dicabut; teks & PDF tetap,
     * modal langsung kembali ke mode edit. Riwayat → userLogs induk (MR).
     */
    public function bukaKunciBacaan(): void
    {
        if (!auth()->user()?->can('penunjang.radiologi.upload.bukaKunci')) {
            $this->dispatch('toast', type: 'error', message: 'Buka kunci hanya untuk Manager ke atas.');
            return;
        }

        try {
            DB::transaction(function () {
                $row = $this->queryBarisTerpilih()?->lockForUpdate()->first(['dr_radiologi', 'dr_radiologi_id', 'ttd_petugas_nama']);
                if (!$row || empty($row->dr_radiologi_id)) {
                    throw new \RuntimeException('Order ini belum TTD-E, tidak ada yang perlu dibuka.');
                }
                $this->queryBarisTerpilih()->update(['dr_radiologi_id' => null, 'ttd_petugas_nama' => null, 'ttd_petugas_kode' => null, 'ttd_petugas_waktu' => null]);
                $this->logTtdKeInduk("Buka Kunci TTD-E Radiologi #{$this->selectedDtl} - TTD-E lama: {$row->dr_radiologi}, diwakilkan " . ($row->ttd_petugas_nama ?: '-') . ' - dibuka ' . auth()->user()->myuser_name);
            });
            $this->isiStatusTtdBacaan($this->getSelectedRowFull());
            $this->dispatch('toast', type: 'success', message: 'Kunci dibuka. Perbaiki hasil bacaan lalu TTD-E & Kunci ulang.');
            $this->dispatch('radiologi-refresh');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal buka kunci: ' . $e->getMessage());
        }
    }

    public function closeGenerateModal(): void
    {
        $this->dispatch('close-modal', name: 'rad-generate');
        $this->reset(['selectedSource', 'selectedDtl', 'selectedRefNo', 'hasilBacaan', 'drRadiologi', 'bacaanTerkunci', 'lanjutDraftBacaan', 'namaDokterTtd', 'diwakilkanTtd', 'tglBacaan']);
    }

    private function kodeDokterRadiolog(?object $row): ?string
    {
        if (!$row) {
            return null;
        }
        foreach ([$row->dr_radiologi_id ?? '', $row->dr_radiologi ?? ''] as $kandidat) {
            $kandidat = trim((string) $kandidat);
            if ($kandidat !== '' && DB::table('rsmst_doctors')->where('dr_id', $kandidat)->exists()) {
                return $kandidat;
            }
        }

        return null;
    }

    #[Computed]
    public function dokterRadiologOptions()
    {
        return DB::table('rsmst_doctors as d')
            ->join('rsmst_polis as p', 'd.poli_id', '=', 'p.poli_id')
            ->whereRaw("UPPER(p.poli_desc) LIKE '%RADIOLOG%'")
            ->where('d.active_status', '1')
            ->orderBy('d.dr_name', 'asc')
            ->get(['d.dr_id', 'd.dr_name']);
    }

    #[Authorize('penunjang.radiologi.upload.ubah')]
    public function generatePdf(): void
    {
        // validateWithToast: gagal → toast + re-throw (Livewire isi $errors utk @error inline)
        $this->validateWithToast(
            [
                'hasilBacaan' => $this->aturanHasilBacaan(),
                'drRadiologi' => 'required|string|max:20',
            ],
            [
                'hasilBacaan.required' => ':attribute wajib diisi.',
                'hasilBacaan.max' => ':attribute maksimal :max karakter.',
                'drRadiologi.required' => ':attribute wajib dipilih.',
                'drRadiologi.max' => ':attribute maksimal :max karakter.',
            ],
            [
                'hasilBacaan' => 'Hasil bacaan',
                'drRadiologi' => 'Dokter radiolog',
            ],
        );
        $this->validasiTglBacaan(true);

        $header = $this->buildPrintHeader();
        if (!$header) {
            $this->dispatch('toast', type: 'error', message: 'Data order tidak ditemukan.');
            return;
        }

        try {
            // 1. Simpan teks hasil_bacaan + dokter radiolog ke DB (source of truth):
            //    dr_radiologi = NAMA (kebiasaan lama), dr_radiologi_id = kode (SATUSEHAT & cetak).
            $namaDokterRadiolog = (string) (DB::table('rsmst_doctors')->where('dr_id', $this->drRadiologi)->value('dr_name') ?? '');
            if ($namaDokterRadiolog === '') {
                $this->dispatch('toast', type: 'error', message: 'Dokter radiolog tidak ditemukan di master dokter.');
                return;
            }
            //    Penyimpan dicatat sebagai radiografer yang mewakilkan (ttd_petugas_*).
            $this->simpanDokterRadiolog((string) $this->drRadiologi, $namaDokterRadiolog, ['hasil_bacaan' => $this->hasilBacaan, 'tgl_bacaan' => $this->nilaiTglBacaan()]);

            // 2. Render PDF dari template
            $header->hasil_bacaan = $this->hasilBacaan;
            $header->dr_radiologi = $namaDokterRadiolog;
            $header->dr_radiologi_id = $this->drRadiologi;
            $header->tgl_bacaan = $this->tglBacaan;
            $pdf = Pdf::loadView('pages.components.rekam-medis.penunjang.radiologi-display.radiologi-display-print', [
                'header' => $header,
            ])->setPaper('A4', 'portrait');

            // 3. Hapus PDF lama (kalau ada)
            $namespace = 'upload/penunjang/radiologi';
            if ($this->selectedSource === 'RJ') {
                $existing = DB::table('rstxn_rjrads')->where('rad_dtl', $this->selectedDtl)->where('rj_no', $this->selectedRefNo)->value('rad_upload_pdf');
            } elseif ($this->selectedSource === 'UGD') {
                $existing = DB::table('rstxn_ugdrads')->where('rad_dtl', $this->selectedDtl)->where('rj_no', $this->selectedRefNo)->value('rad_upload_pdf');
            } else { // RI
                $existing = DB::table('rstxn_riradiologs')->where('rirad_no', $this->selectedDtl)->where('rihdr_no', $this->selectedRefNo)->value('rad_upload_pdf');
            }
            if (!empty($existing) && is_string($existing)) {
                if (str_contains($existing, '/') && Storage::disk('public')->exists($existing)) {
                    Storage::disk('public')->delete($existing);
                } elseif (Storage::disk('local')->exists($namespace . '/' . $existing)) {
                    Storage::disk('local')->delete($namespace . '/' . $existing);
                }
            }

            // 4. Simpan PDF baru ke private disk
            $filename = Carbon::now()->format('dmYHis') . '.pdf';
            Storage::disk('local')->put($namespace . '/' . $filename, $pdf->output());

            // 5. Update DB — hanya nama file
            if ($this->selectedSource === 'RJ') {
                DB::table('rstxn_rjrads')->where('rad_dtl', $this->selectedDtl)->where('rj_no', $this->selectedRefNo)->update(['rad_upload_pdf' => $filename]);
            } elseif ($this->selectedSource === 'UGD') {
                DB::table('rstxn_ugdrads')->where('rad_dtl', $this->selectedDtl)->where('rj_no', $this->selectedRefNo)->update(['rad_upload_pdf' => $filename]);
            } else { // RI
                DB::table('rstxn_riradiologs')->where('rirad_no', $this->selectedDtl)->where('rihdr_no', $this->selectedRefNo)->update(['rad_upload_pdf' => $filename]);
            }

            $this->dispatch('toast', type: 'success', message: 'Hasil bacaan di-TTD-E & terkunci, PDF tersimpan.');
            $this->taruhKirimRadiologiSatuSehat();
            $this->closeGenerateModal();
            $this->dispatch('radiologi-refresh');
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal generate: ' . $e->getMessage());
        }
    }

    /**
     * SATUSEHAT otomatis (saklar SATUSEHAT_QUEUE_REDIS): bacaan radiologi tersimpan → kirim radiologi kunjungan RJ / UGD / RI.
     * Dipanggil SEBELUM modal ditutup (penutupan mengosongkan sumber & nomor kunjungan).
     */
    private function taruhKirimRadiologiSatuSehat(): void
    {
        if ($this->selectedSource === 'RJ'
            && !AntreanSatuSehat::jadwalkanPemicuRj((string) $this->selectedRefNo, 'bacaan-radiologi')) {
            $this->dispatch('toast', type: 'warning', message: 'Kirim otomatis radiologi ke SATUSEHAT tidak masuk antrean (Redis tidak terjangkau). Kirim lewat tombol SATUSEHAT di modal.', title: 'SATUSEHAT');
        }
        if ($this->selectedSource === 'UGD'
            && !AntreanSatuSehat::jadwalkanPemicuUgd((string) $this->selectedRefNo, 'bacaan-radiologi')) {
            $this->dispatch('toast', type: 'warning', message: 'Kirim otomatis radiologi ke SATUSEHAT tidak masuk antrean (Redis tidak terjangkau). Kirim lewat tombol SATUSEHAT di modal.', title: 'SATUSEHAT');
        }
        if ($this->selectedSource === 'RI'
            && !AntreanSatuSehat::jadwalkanPemicuRi((string) $this->selectedRefNo, 'bacaan-radiologi')) {
            $this->dispatch('toast', type: 'warning', message: 'Kirim otomatis radiologi ke SATUSEHAT tidak masuk antrean (Redis tidak terjangkau). Kirim lewat tombol SATUSEHAT di modal.', title: 'SATUSEHAT');
        }
    }

    /* ===============================
     | HELPERS — query data row utk pre-fill modal & build print header
     =============================== */
    private function getSelectedRowFull(): ?object
    {
        if ($this->selectedSource === 'RJ') {
            $row = DB::table('rstxn_rjrads')->where('rad_dtl', $this->selectedDtl)->where('rj_no', $this->selectedRefNo)->select(['rad_upload_pdf', 'rad_upload_pdf_foto', 'dr_radiologi', 'dr_radiologi_id', 'hasil_bacaan', 'ttd_petugas_nama', DB::raw("to_char(ttd_petugas_waktu,'dd/mm/yyyy hh24:mi:ss') as ttd_petugas_waktu"), DB::raw("to_char(tgl_bacaan,'dd/mm/yyyy hh24:mi:ss') as tgl_bacaan")])->first();
        } elseif ($this->selectedSource === 'UGD') {
            $row = DB::table('rstxn_ugdrads')->where('rad_dtl', $this->selectedDtl)->where('rj_no', $this->selectedRefNo)->select(['rad_upload_pdf', 'rad_upload_pdf_foto', 'dr_radiologi', 'dr_radiologi_id', 'hasil_bacaan', 'ttd_petugas_nama', DB::raw("to_char(ttd_petugas_waktu,'dd/mm/yyyy hh24:mi:ss') as ttd_petugas_waktu"), DB::raw("to_char(tgl_bacaan,'dd/mm/yyyy hh24:mi:ss') as tgl_bacaan")])->first();
        } elseif ($this->selectedSource === 'RI') {
            $row = DB::table('rstxn_riradiologs')->where('rirad_no', $this->selectedDtl)->where('rihdr_no', $this->selectedRefNo)->select(['rad_upload_pdf', 'rad_upload_pdf_foto', 'dr_radiologi', 'dr_radiologi_id', 'hasil_bacaan', 'ttd_petugas_nama', DB::raw("to_char(ttd_petugas_waktu,'dd/mm/yyyy hh24:mi:ss') as ttd_petugas_waktu"), DB::raw("to_char(tgl_bacaan,'dd/mm/yyyy hh24:mi:ss') as tgl_bacaan")])->first();
        } else {
            return null;
        }

        if ($row && is_resource($row->hasil_bacaan ?? null)) {
            $row->hasil_bacaan = stream_get_contents($row->hasil_bacaan);
        }
        return $row;
    }

    private function buildPrintHeader(): ?object
    {
        if ($this->selectedSource === 'RJ') {
            return DB::table('rstxn_rjrads as r')->join('rsmst_radiologis as m', 'r.rad_id', '=', 'm.rad_id')->join('rstxn_rjhdrs as h', 'r.rj_no', '=', 'h.rj_no')->leftJoin('rsmst_pasiens as p', 'h.reg_no', '=', 'p.reg_no')->where('r.rad_dtl', $this->selectedDtl)->where('r.rj_no', $this->selectedRefNo)->select('p.reg_no', 'p.reg_name', 'p.sex', DB::raw("to_char(p.birth_date,'dd/mm/yyyy') as birth_date"), 'p.birth_place', 'p.address', 'm.rad_desc', 'r.dr_pengirim', 'r.dr_radiologi', 'r.dr_radiologi_id', 'r.keterangan', 'r.waktu_entry', DB::raw("to_char(r.tgl_bacaan,'dd/mm/yyyy hh24:mi:ss') as tgl_bacaan"))->first();
        }
        if ($this->selectedSource === 'UGD') {
            return DB::table('rstxn_ugdrads as r')->join('rsmst_radiologis as m', 'r.rad_id', '=', 'm.rad_id')->join('rstxn_ugdhdrs as h', 'r.rj_no', '=', 'h.rj_no')->leftJoin('rsmst_pasiens as p', 'h.reg_no', '=', 'p.reg_no')->where('r.rad_dtl', $this->selectedDtl)->where('r.rj_no', $this->selectedRefNo)->select('p.reg_no', 'p.reg_name', 'p.sex', DB::raw("to_char(p.birth_date,'dd/mm/yyyy') as birth_date"), 'p.birth_place', 'p.address', 'm.rad_desc', 'r.dr_pengirim', 'r.dr_radiologi', 'r.dr_radiologi_id', 'r.keterangan', 'r.waktu_entry', DB::raw("to_char(r.tgl_bacaan,'dd/mm/yyyy hh24:mi:ss') as tgl_bacaan"))->first();
        }
        if ($this->selectedSource === 'RI') {
            return DB::table('rstxn_riradiologs as r')->join('rsmst_radiologis as m', 'r.rad_id', '=', 'm.rad_id')->join('rstxn_rihdrs as h', 'r.rihdr_no', '=', 'h.rihdr_no')->leftJoin('rsmst_pasiens as p', 'h.reg_no', '=', 'p.reg_no')->where('r.rirad_no', $this->selectedDtl)->where('r.rihdr_no', $this->selectedRefNo)->select('p.reg_no', 'p.reg_name', 'p.sex', DB::raw("to_char(p.birth_date,'dd/mm/yyyy') as birth_date"), 'p.birth_place', 'p.address', 'm.rad_desc', 'r.dr_pengirim', 'r.dr_radiologi', 'r.dr_radiologi_id', 'r.keterangan', 'r.waktu_entry', DB::raw("to_char(r.tgl_bacaan,'dd/mm/yyyy hh24:mi:ss') as tgl_bacaan"))->first();
        }
        return null;
    }

};
?>

<div>
    {{-- ============================================ --}}
    {{-- MODAL: GENERATE HASIL BACAAN                 --}}
    {{-- Pola sama dgn resume-medis-ri: TinyMCE + flex h-full + sticky footer.
         Beda: defaultnya kosong (tidak ada pre-fill template — beda dgn resume
         medis yang auto-fill dari pengkajian). Editor support table untuk
         tabel pengukuran (mis. ukuran fraktur, dimensi tumor). --}}
    {{-- ============================================ --}}
    <x-modal name="rad-generate" size="full" height="full" focusable>
        <div class="flex flex-col h-full">

            {{-- Header --}}
            <x-modul-dokumen.header judul="Hasil Bacaan & TTD-E" :jalur="$selectedSource ?: null" tutup="closeGenerateModal"
                ikon="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />

            {{-- Body — scrollable --}}
            <div class="flex-1 px-6 py-5 space-y-4 overflow-y-auto">
                @if ($bacaanTerkunci)
                    <x-modul-dokumen.banner jenis="lihat" />
                    <p class="text-sm">
                        <span class="text-muted dark:text-gray-400">Tgl Bacaan:</span>
                        <span class="font-medium text-ink dark:text-gray-200">{{ $tglBacaan !== '' ? $tglBacaan : '-' }}</span>
                    </p>
                    <div>
                        <x-input-label value="Hasil Bacaan" />
                        <div class="p-4 mt-1 text-sm border rounded-xl border-hairline bg-canvas text-body dark:bg-gray-900 dark:border-gray-700 dark:text-gray-200">
                            {!! $hasilBacaan !== '' ? $hasilBacaan : '<p>-</p>' !!}
                        </div>
                    </div>
                    {{-- TTD-E di bawah hasil bacaan (sama dengan kotak TTD-E lab di bawah tabel hasil) --}}
                    <div class="p-3 space-y-1.5 border rounded-xl border-hairline bg-surface-soft dark:border-gray-700 dark:bg-gray-800/40">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-xs font-medium text-muted dark:text-gray-400">TTD-E Dokter Radiolog</span>
                            <span class="inline-flex items-center gap-1 text-xs text-amber-700 dark:text-amber-400"><x-ikon nama="kunci" ukuran="w-3.5 h-3.5" /> Terkunci</span>
                        </div>
                        <p class="text-sm"><x-modul-dokumen.status-ttd :nama="$namaDokterTtd" /></p>
                        @if ($diwakilkanTtd !== '')
                            <p class="text-xs text-muted dark:text-gray-400">diwakilkan {{ $diwakilkanTtd }}</p>
                        @endif
                    </div>
                @else
                @if ($lanjutDraftBacaan)
                        <x-modul-dokumen.banner jenis="lanjut" />
                    @endif
                @endif
                @unless ($bacaanTerkunci)
                    <div>
                        <x-input-label value="Tgl Bacaan" required />
                        <div class="mt-1 flex items-center gap-1.5 max-w-sm">
                            <div class="flex-1">
                                <x-text-input wire:model="tglBacaan" placeholder="dd/mm/yyyy HH:mm:ss" class="w-full" :error="$errors->has('tglBacaan')" />
                            </div>
                            <x-now-button wire:click="setTglBacaanSekarang" title="Set Tgl Bacaan ke sekarang" />
                        </div>
                        <x-input-error :messages="$errors->get('tglBacaan')" class="mt-1" />
                    </div>
                @endunless
                <div @class(['hidden' => $bacaanTerkunci])>
                    <x-input-label value="Hasil Bacaan" required />
                    <x-tinymce-editor
                        name="hasilBacaan"
                        placeholder="Tulis hasil bacaan radiologi… (defaultnya kosong, isi manual)"
                        height="500"
                        modal-event="rad-generate"
                        flush-event="rad-generate.flush"
                        class="mt-1"
                    />
                    @error('hasilBacaan')
                        <p class="mt-1 text-xs text-red-500">{{ $message }}</p>
                    @enderror
                    <p class="mt-1 text-xs text-muted">Toolbar Word-style + <strong>Table</strong> support (untuk tabel pengukuran fraktur/tumor/dimensi). Disimpan sebagai HTML ke kolom <code>hasil_bacaan</code>.</p>
                </div>
            </div>

            {{-- Footer — tata letak x-modul-dokumen.footer (tulis tangan: butuh Simpan Draft + flush TinyMCE) --}}
            <div class="sticky bottom-0 z-10 px-6 py-4 border-t shrink-0 bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p @class(['flex items-center gap-1.5 text-sm', 'text-sky-600 dark:text-sky-400' => $bacaanTerkunci, 'text-muted dark:text-gray-400' => !$bacaanTerkunci])>
                        @if ($bacaanTerkunci)
                            <x-ikon nama="lihat" />
                        @else
                            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                        @endif
                        <span>{{ $bacaanTerkunci ? 'Mode lihat — data terkunci, tidak dapat diubah.' : 'Simpan = tanpa PDF & TTD. TTD-E & Kunci = pilih dokter, PDF disusun sekali.' }}</span>
                    </p>
                    <div class="flex flex-wrap items-center justify-end gap-3 ml-auto">
                        <x-secondary-button type="button" wire:click="closeGenerateModal"><x-ikon nama="batal" ukuran="w-5 h-5" /> Tutup</x-secondary-button>
                        @if ($bacaanTerkunci)
                            @can('penunjang.radiologi.upload.bukaKunci')
                                <x-confirm-button variant="warning-soft" action="bukaKunciBacaan()" title="Buka Kunci TTD-E Radiologi"
                                    message="Buka kunci TTD-E ini? Dokter radiolog & perwakilan dicabut, hasil bacaan bisa direvisi lalu di-TTD-E ulang. Dicatat di log kunjungan."
                                    confirmText="Ya, buka kunci" cancelText="Batal">
                                    <x-ikon nama="buka-kunci" /> Buka Kunci
                                </x-confirm-button>
                            @endcan
                        @else
                            <x-secondary-button type="button"
                                x-on:click="window.dispatchEvent(new Event('rad-generate.flush')); $nextTick(() => $wire.simpanDraftBacaan())"
                                wire:loading.attr="disabled" wire:target="simpanDraftBacaan">
                                <span wire:loading.remove wire:target="simpanDraftBacaan" class="inline-flex items-center gap-1.5"><x-ikon nama="simpan" ukuran="w-5 h-5" /> {{ $lanjutDraftBacaan ? 'Simpan Perubahan' : 'Simpan Draft' }}</span>
                                <span wire:loading wire:target="simpanDraftBacaan"><x-loading class="w-4 h-4" /> Menyimpan...</span>
                            </x-secondary-button>
                            <x-primary-button type="button" class="gap-2 min-w-[160px] justify-center"
                                x-on:click="window.dispatchEvent(new Event('rad-generate.flush')); $nextTick(() => $wire.mintaTtdBacaan())"
                                wire:loading.attr="disabled" wire:target="mintaTtdBacaan">
                                <x-ikon nama="ttd" ukuran="w-5 h-5" /> TTD-E &amp; Kunci
                            </x-primary-button>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </x-modal>

    {{-- ============================================ --}}
    {{-- MODAL: UPLOAD PDF HASIL BACAAN               --}}
    {{-- ============================================ --}}
    <x-modal name="rad-upload-pdf" size="lg" focusable>
        <div>
            <x-modul-dokumen.header judul="Upload Hasil Bacaan Radiologi" ikon="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" tutup="closeUploadPdfModal">
                Format PDF atau JPG, maks 5 MB.
                @if (!empty($selectedSource) && !empty($selectedRefNo))
                    · <span class="font-mono">Sumber: <span class="font-semibold">{{ $selectedSource }}</span>
                    · Ref: <span class="font-semibold">{{ $selectedRefNo }}</span>
                    · Dtl: <span class="font-semibold">{{ $selectedDtl }}</span></span>
                @endif
            </x-modul-dokumen.header>
            <div class="px-6 py-5 space-y-4">
                <x-file-upload
                    name="pdfFile"
                    label="File PDF"
                    accept="application/pdf,image/jpeg"
                    required
                />
            </div>
            <div class="flex items-center justify-end gap-2 px-6 py-3 border-t border-hairline dark:border-gray-700 bg-surface-soft dark:bg-gray-900/40">
                <x-secondary-button type="button" wire:click="closeUploadPdfModal"><x-ikon nama="batal" /> Batal</x-secondary-button>
                <x-primary-button type="button" wire:click="uploadPdf" wire:loading.attr="disabled" wire:target="uploadPdf,pdfFile">
                    <span wire:loading.remove wire:target="uploadPdf" class="inline-flex items-center gap-2"><x-ikon nama="unggah" /> Upload</span>
                    <span wire:loading wire:target="uploadPdf"><x-loading /> Uploading...</span>
                </x-primary-button>
            </div>
        </div>
    </x-modal>

    {{-- ═══ MODAL: TTD-E atas nama Dokter Radiolog (perwakilan) ═══ --}}
    <x-modal name="rad-ttd-perwakilan" size="lg" focusable>
        <div>
            <x-modul-dokumen.header judul="TTD-E Dokter Radiolog" :jalur="$selectedSource" tutup="tutupTtdPerwakilan"
                ikon="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />

            <div class="p-6 space-y-4">
                <x-modul-dokumen.banner jenis="terkunci">
                    Setelah TTD-E, hasil terkunci. Revisi hanya lewat Buka Kunci oleh Manager ke atas.
                </x-modul-dokumen.banner>
                <div>
                    <x-input-label value="Dokter Radiolog" required />
                    <div class="mt-1">
                        <x-select-input wire:model="drRadiologi" class="w-full" :error="$errors->has('drRadiologi')">
                            <option value="">— Pilih dokter radiolog —</option>
                            @foreach ($this->dokterRadiologOptions as $dokterRadiolog)
                                <option value="{{ $dokterRadiolog->dr_id }}">{{ $dokterRadiolog->dr_name }}</option>
                            @endforeach
                        </x-select-input>
                    </div>
                    <x-input-error :messages="$errors->get('drRadiologi')" class="mt-1" />
                </div>
                @unless ($ttdUntukBacaan)
                    <div>
                            <x-input-label value="Tgl Bacaan" required />
                            <div class="mt-1 flex items-center gap-1.5 max-w-sm">
                                <div class="flex-1">
                                    <x-text-input wire:model="tglBacaan" placeholder="dd/mm/yyyy HH:mm:ss" class="w-full" :error="$errors->has('tglBacaan')" />
                                </div>
                                <x-now-button wire:click="setTglBacaanSekarang" title="Set Tgl Bacaan ke sekarang" />
                            </div>
                            <x-input-error :messages="$errors->get('tglBacaan')" class="mt-1" />
                        </div>
                @endunless
                <p class="text-sm">
                    <span class="text-muted dark:text-gray-400">Diwakilkan oleh:</span>
                    <span class="font-medium text-ink dark:text-gray-200">{{ auth()->user()->myuser_name ?? '-' }}</span>
                </p>
                @if ($selectedSource === 'RJ')
                    <p class="text-xs text-muted dark:text-gray-400">
                        Hasil radiologi dikirim ke SATUSEHAT atas nama dokter radiolog ini (Practitioner dari master dokter).
                    </p>
                @endif
                @if ($sudahAdaBacaanTertulis)
                    <p class="text-xs text-amber-700 dark:text-amber-400">
                        Hasil bacaan sudah ditulis. Bila dokter diganti, buka <span class="font-semibold">Edit</span> hasil bacaan lalu Generate &amp; Simpan agar PDF memuat dokter yang baru.
                    </p>
                @endif

                <div class="flex justify-end gap-2 pt-4 border-t border-hairline-soft dark:border-gray-800">
                    <x-secondary-button type="button" wire:click="tutupTtdPerwakilan"><x-ikon nama="batal" /> Batal</x-secondary-button>
                    <x-primary-button type="button" wire:click="simpanTtdPerwakilan" wire:loading.attr="disabled" wire:target="simpanTtdPerwakilan">
                        <span wire:loading.remove wire:target="simpanTtdPerwakilan" class="flex items-center gap-1.5"><x-ikon nama="ttd" /> {{ $ttdUntukBacaan ? 'TTD-E & Kunci' : 'TTD-E & Simpan' }}</span>
                        <span wire:loading wire:target="simpanTtdPerwakilan" class="flex items-center gap-1.5"><x-loading /> Menyimpan...</span>
                    </x-primary-button>
                </div>
            </div>
        </div>
    </x-modal>
</div>
