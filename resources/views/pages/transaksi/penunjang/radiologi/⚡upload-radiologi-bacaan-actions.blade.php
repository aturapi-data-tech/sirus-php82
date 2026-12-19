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

new class extends Component {
    use WithFileUploads, WithValidationToastTrait;

    public string $selectedSource = '';
    #[Locked] // kunci record — tak boleh diubah dari klien (celah ID)
    public ?int $selectedDtl = null;
    #[Locked] // kunci record — tak boleh diubah dari klien (celah ID)
    public ?int $selectedRefNo = null;

    public $pdfFile = null;
    public string $hasilBacaan = '';
    public ?string $drRadiologi = null;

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
            $this->taruhKirimRadiologiSatuSehat();
            $this->closeUploadPdfModal();
            $this->dispatch('radiologi-refresh');
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal upload: ' . $e->getMessage());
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
        $this->hasilBacaan = $row && !empty($row->hasil_bacaan) ? (string) $row->hasil_bacaan : '';
        $this->drRadiologi = $row && !empty($row->dr_radiologi) ? (string) $row->dr_radiologi : null;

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

    public function closeGenerateModal(): void
    {
        $this->dispatch('close-modal', name: 'rad-generate');
        $this->reset(['selectedSource', 'selectedDtl', 'selectedRefNo', 'hasilBacaan', 'drRadiologi']);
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
                'hasilBacaan' => [
                    'bail',
                    'required',
                    'string',
                    'max:65000',
                    function ($attribute, $value, $fail) {
                        if (mb_strlen(trim(strip_tags((string) $value))) < 5) {
                            $fail('Hasil bacaan harus diisi (minimal 5 karakter teks).');
                        }
                    },
                ],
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

        $header = $this->buildPrintHeader();
        if (!$header) {
            $this->dispatch('toast', type: 'error', message: 'Data order tidak ditemukan.');
            return;
        }

        try {
            // 1. Simpan teks hasil_bacaan + dr_radiologi ke DB (source of truth)
            $payload = [
                'hasil_bacaan' => $this->hasilBacaan,
                'dr_radiologi' => $this->drRadiologi,
            ];
            if ($this->selectedSource === 'RJ') {
                DB::table('rstxn_rjrads')->where('rad_dtl', $this->selectedDtl)->where('rj_no', $this->selectedRefNo)->update($payload);
            } elseif ($this->selectedSource === 'UGD') {
                DB::table('rstxn_ugdrads')->where('rad_dtl', $this->selectedDtl)->where('rj_no', $this->selectedRefNo)->update($payload);
            } else { // RI
                DB::table('rstxn_riradiologs')->where('rirad_no', $this->selectedDtl)->where('rihdr_no', $this->selectedRefNo)->update($payload);
            }

            // 2. Render PDF dari template
            $header->hasil_bacaan = $this->hasilBacaan;
            $header->dr_radiologi = $this->drRadiologi;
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

            $this->dispatch('toast', type: 'success', message: 'Hasil bacaan ter-generate & PDF tersimpan.');
            $this->taruhKirimRadiologiSatuSehat();
            $this->closeGenerateModal();
            $this->dispatch('radiologi-refresh');
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal generate: ' . $e->getMessage());
        }
    }

    /**
     * SATUSEHAT otomatis (saklar SATUSEHAT_QUEUE_REDIS): bacaan radiologi tersimpan → kirim radiologi kunjungan RJ.
     * Dipanggil SEBELUM modal ditutup (penutupan mengosongkan sumber & nomor kunjungan). UGD/RI belum memakai
     * model langkah — tetap lewat kartu modal.
     */
    private function taruhKirimRadiologiSatuSehat(): void
    {
        if ($this->selectedSource !== 'RJ') {
            return;
        }
        if (!AntreanSatuSehat::jadwalkanPemicuRj((string) $this->selectedRefNo, 'bacaan-radiologi')) {
            $this->dispatch('toast', type: 'warning', message: 'Kirim otomatis radiologi ke SATUSEHAT tidak masuk antrean (Redis tidak terjangkau). Kirim lewat tombol SATUSEHAT di modal.', title: 'SATUSEHAT');
        }
    }

    /* ===============================
     | HELPERS — query data row utk pre-fill modal & build print header
     =============================== */
    private function getSelectedRowFull(): ?object
    {
        if ($this->selectedSource === 'RJ') {
            $row = DB::table('rstxn_rjrads')->where('rad_dtl', $this->selectedDtl)->where('rj_no', $this->selectedRefNo)->select(['rad_upload_pdf', 'rad_upload_pdf_foto', 'dr_radiologi', 'hasil_bacaan'])->first();
        } elseif ($this->selectedSource === 'UGD') {
            $row = DB::table('rstxn_ugdrads')->where('rad_dtl', $this->selectedDtl)->where('rj_no', $this->selectedRefNo)->select(['rad_upload_pdf', 'rad_upload_pdf_foto', 'dr_radiologi', 'hasil_bacaan'])->first();
        } elseif ($this->selectedSource === 'RI') {
            $row = DB::table('rstxn_riradiologs')->where('rirad_no', $this->selectedDtl)->where('rihdr_no', $this->selectedRefNo)->select(['rad_upload_pdf', 'rad_upload_pdf_foto', 'dr_radiologi', 'hasil_bacaan'])->first();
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
            return DB::table('rstxn_rjrads as r')->join('rsmst_radiologis as m', 'r.rad_id', '=', 'm.rad_id')->join('rstxn_rjhdrs as h', 'r.rj_no', '=', 'h.rj_no')->leftJoin('rsmst_pasiens as p', 'h.reg_no', '=', 'p.reg_no')->where('r.rad_dtl', $this->selectedDtl)->where('r.rj_no', $this->selectedRefNo)->select('p.reg_no', 'p.reg_name', 'p.sex', DB::raw("to_char(p.birth_date,'dd/mm/yyyy') as birth_date"), 'p.birth_place', 'p.address', 'm.rad_desc', 'r.dr_pengirim', 'r.dr_radiologi', 'r.keterangan', 'r.waktu_entry', DB::raw("to_char(r.tgl_bacaan,'dd/mm/yyyy hh24:mi:ss') as tgl_bacaan"))->first();
        }
        if ($this->selectedSource === 'UGD') {
            return DB::table('rstxn_ugdrads as r')->join('rsmst_radiologis as m', 'r.rad_id', '=', 'm.rad_id')->join('rstxn_ugdhdrs as h', 'r.rj_no', '=', 'h.rj_no')->leftJoin('rsmst_pasiens as p', 'h.reg_no', '=', 'p.reg_no')->where('r.rad_dtl', $this->selectedDtl)->where('r.rj_no', $this->selectedRefNo)->select('p.reg_no', 'p.reg_name', 'p.sex', DB::raw("to_char(p.birth_date,'dd/mm/yyyy') as birth_date"), 'p.birth_place', 'p.address', 'm.rad_desc', 'r.dr_pengirim', 'r.dr_radiologi', 'r.keterangan', 'r.waktu_entry', DB::raw("to_char(r.tgl_bacaan,'dd/mm/yyyy hh24:mi:ss') as tgl_bacaan"))->first();
        }
        if ($this->selectedSource === 'RI') {
            return DB::table('rstxn_riradiologs as r')->join('rsmst_radiologis as m', 'r.rad_id', '=', 'm.rad_id')->join('rstxn_rihdrs as h', 'r.rihdr_no', '=', 'h.rihdr_no')->leftJoin('rsmst_pasiens as p', 'h.reg_no', '=', 'p.reg_no')->where('r.rirad_no', $this->selectedDtl)->where('r.rihdr_no', $this->selectedRefNo)->select('p.reg_no', 'p.reg_name', 'p.sex', DB::raw("to_char(p.birth_date,'dd/mm/yyyy') as birth_date"), 'p.birth_place', 'p.address', 'm.rad_desc', 'r.dr_pengirim', 'r.dr_radiologi', 'r.keterangan', 'r.waktu_entry', DB::raw("to_char(r.tgl_bacaan,'dd/mm/yyyy hh24:mi:ss') as tgl_bacaan"))->first();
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
            <x-modul-dokumen.header judul="Tulis Hasil Bacaan Radiologi" ikon="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" tutup="closeGenerateModal">
                Isi narasi hasil bacaan, pilih dokter radiolog yang menandatangani, lalu klik <strong>Generate &amp; Simpan</strong> — PDF otomatis tersusun dan tersimpan ke kolom Hasil Bacaan.
                @if (!empty($selectedSource) && !empty($selectedRefNo))
                    · <span class="font-mono">Sumber: <span class="font-semibold">{{ $selectedSource }}</span>
                    · Ref: <span class="font-semibold">{{ $selectedRefNo }}</span>
                    · Dtl: <span class="font-semibold">{{ $selectedDtl }}</span></span>
                @endif
            </x-modul-dokumen.header>

            {{-- Body — scrollable --}}
            <div class="flex-1 px-6 py-5 space-y-4 overflow-y-auto">
                <div>
                    <x-input-label value="Dokter Radiolog (TTD)" required />
                    <select wire:model="drRadiologi"
                        class="block w-full mt-1 text-sm border-gray-300 rounded-md shadow-sm focus:border-brand-green focus:ring-brand-green dark:bg-gray-800 dark:border-gray-600">
                        <option value="">— Pilih Dokter —</option>
                        @foreach ($this->dokterRadiologOptions as $d)
                            <option value="{{ $d->dr_id }}">{{ $d->dr_name }}</option>
                        @endforeach
                    </select>
                    @error('drRadiologi')
                        <p class="mt-1 text-xs text-red-500">{{ $message }}</p>
                    @enderror
                </div>
                <div>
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

            {{-- Footer — sticky bottom --}}
            <div class="sticky bottom-0 z-10 flex items-center justify-end gap-2 px-6 py-3 border-t border-hairline bg-canvas dark:bg-gray-900 dark:border-gray-700 shrink-0">
                <x-secondary-button type="button" wire:click="closeGenerateModal"><x-ikon nama="batal" /> Batal</x-secondary-button>
                <x-primary-button type="button"
                    x-on:click="window.dispatchEvent(new Event('rad-generate.flush')); $nextTick(() => $wire.generatePdf())"
                    wire:loading.attr="disabled" wire:target="generatePdf">
                    <span wire:loading.remove wire:target="generatePdf" class="inline-flex items-center gap-2"><x-ikon nama="proses" /> Generate &amp; Simpan</span>
                    <span wire:loading wire:target="generatePdf"><x-loading /> Generating...</span>
                </x-primary-button>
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
</div>
