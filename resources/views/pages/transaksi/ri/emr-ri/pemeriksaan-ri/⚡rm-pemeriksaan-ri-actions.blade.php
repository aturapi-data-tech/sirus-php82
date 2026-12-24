<?php
// resources/views/pages/transaksi/ri/emr-ri/pemeriksaan-ri/rm-pemeriksaan-ri-actions.blade.php

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\On;
use Livewire\WithFileUploads;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Carbon\Carbon;

new class extends Component {
    use EmrRITrait, WithRenderVersioningTrait, WithValidationToastTrait, WithFileUploads;

    public bool $isFormLocked = false;
    public ?string $riHdrNo = null;
    /** IRISAN dokumen: cabang `pemeriksaan` + nomor RM untuk komponen display penunjang. */
    public array $pemeriksaan = [];
    public string $regNoPasien = '';

    /** Jumlah order per jenis untuk chip Order Penunjang: lab, labLuar, radiologi, alat, operasi. */
    public array $jumlahPenunjangList = [];

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-pemeriksaan-ri'];

    public $filePDF = null;
    public string $descPDF = '';
    public string $viewFilePDF = '';

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->regNoPasien = (string) ($data['regNo'] ?? '');
        $this->pemeriksaan = $data['pemeriksaan'] ?? [
            'pemeriksaanPenunjang' => ['lab' => [], 'rad' => []],
            'uploadHasilPenunjang' => [],
        ];
    }

    /**
     * riHdrNo datang lewat PROP dari induk (anak lahir di dalam @if($riHdrNo)), bukan lagi
     * lewat event open-rm-*: satu kali baca CLOB, tidak ada race urutan event.
     * Handler #[On] tetap dipertahankan untuk reloadEvent tab & pemanggil lain.
     */
    public function mount(?string $riHdrNo = null): void
    {
        $this->registerAreas(['modal-pemeriksaan-ri']);

        if (filled($riHdrNo)) {
            $this->open($riHdrNo);
        }
    }

    #[On('open-rm-pemeriksaan-ri')]
    public function open(string $riHdrNo): void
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
        $this->muatJumlahPenunjang($data);

        $this->isFormLocked = $this->checkEmrRIStatus($riHdrNo); // ← trait

        $this->dispatch('open-rm-laboratorium-ri', $riHdrNo);
        $this->dispatch('open-rm-radiologi-ri', $riHdrNo);

        $this->incrementVersion('modal-pemeriksaan-ri');
    }

    protected function rules(): array
    {
        return [
            'filePDF' => 'required|file|mimes:pdf,jpg,jpeg|max:5120',
            'descPDF' => 'required|string|max:255',
        ];
    }

    protected function messages(): array
    {
        return [
            'filePDF.required' => 'File wajib dipilih.',
            'filePDF.mimes' => 'Format harus PDF atau JPG.',
            'filePDF.max' => 'Ukuran maksimal 5 MB.',
            'filePDF.file' => ':attribute harus berupa berkas.',
            'descPDF.required' => ':attribute wajib diisi.',
            'descPDF.max' => ':attribute maksimal :max karakter.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'filePDF' => 'Berkas',
            'descPDF' => 'Keterangan',
        ];
    }

    #[Authorize('ri.emr.uploadPenunjang')]

    public function uploadHasilPenunjang(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form terkunci.');
            return;
        }

        $this->validateWithToast();

        try {
            // Standar: storeAs dengan filename dmYHis.{ext}, simpan filename only di JSON.
            $ext = $this->filePDF->getClientOriginalExtension();
            $filename = Carbon::now()->format('dmYHis') . '.' . $ext;
            $this->filePDF->storeAs('upload/penunjang/emr/uploadHasilPenunjang', $filename, 'local');

            DB::transaction(function () use ($filename) {
                $this->lockRIRow($this->riHdrNo);

                $fresh = $this->findDataRI($this->riHdrNo) ?: [];
                $fresh['pemeriksaan']['uploadHasilPenunjang'][] = [
                    'file' => $filename,
                    'desc' => $this->descPDF,
                    'tglUpload' => Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s'),
                    'penanggungJawab' => [
                        'userLog' => auth()->user()->myuser_name,
                        'userLogCode' => auth()->user()->myuser_code,
                        'userLogDate' => Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s'),
                    ],
                ];
                $this->updateJsonRI($this->riHdrNo, $fresh);
                $this->muatDariDokumen($fresh);

                $this->appendAdminLogRI((int) $this->riHdrNo, 'Upload Hasil Penunjang — ' . $this->descPDF, 'MR');
            });

            $this->reset(['filePDF', 'descPDF']);
            $this->resetValidation(['filePDF', 'descPDF']);
            $this->afterSave('File berhasil diupload.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal upload: ' . $e->getMessage());
        }
    }

    #[Authorize('ri.emr.uploadPenunjang')]

    public function deleteHasilPenunjang(string $file): void
    {
        if ($this->isFormLocked) {
            return;
        }

        // Ambil filename saja dari value apapun, hapus dari setting upload kita.
        $filename = basename($file);
        $candidates = array_unique([
            'upload/penunjang/emr/uploadHasilPenunjang/' . $filename,
            $file, // legacy as-is
        ]);
        foreach ($candidates as $cand) {
            Storage::disk('local')->exists($cand) && Storage::disk('local')->delete($cand);
        }

        try {
            DB::transaction(function () use ($file) {
                $this->lockRIRow($this->riHdrNo);

                $fresh = $this->findDataRI($this->riHdrNo) ?: [];
                $deletedRow = collect($fresh['pemeriksaan']['uploadHasilPenunjang'] ?? [])
                    ->firstWhere('file', $file);
                $fresh['pemeriksaan']['uploadHasilPenunjang'] = collect($fresh['pemeriksaan']['uploadHasilPenunjang'] ?? [])
                    ->filter(fn($i) => ($i['file'] ?? '') !== $file)
                    ->values()
                    ->toArray();
                $this->updateJsonRI($this->riHdrNo, $fresh);
                $this->muatDariDokumen($fresh);

                $this->appendAdminLogRI((int) $this->riHdrNo, 'Hapus Hasil Penunjang — ' . ($deletedRow['desc'] ?? basename($file)), 'MR');
            });

            $this->afterSave('File berhasil dihapus.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal hapus: ' . $e->getMessage());
        }
    }

    #[Authorize('ri.emr.bukaHasilPenunjang')]
    public function openModalViewPenunjang(string $file): void
    {
        // Strategi: ambil filename saja, rakit path sesuai setting (mount → upload → legacy).
        $disk = \Storage::disk('local');
        $filename = basename($file);
        $candidates = array_filter(array_unique([
            'mount/penunjang/emr/uploadHasilPenunjang/' . $filename,
            'upload/penunjang/emr/uploadHasilPenunjang/' . $filename,
            $file,
        ]));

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
        $this->dispatch('open-modal', name: 'view-penunjang-pdf-ri');
    }

    public function closeModalViewPenunjang(): void
    {
        $this->viewFilePDF = '';
        $this->dispatch('close-modal', name: 'view-penunjang-pdf-ri');
    }

    /** Chip Pelayanan Penunjang ikut berubah saat Lab Luar, Kamar Operasi, atau Pemeriksaan Alat menyimpan. */
    #[On('lab-luar-ri.updated')]
    #[On('kamar-operasi-ri.updated')]
    #[On('refresh-after-kamar-operasi.saved')]
    #[On('laborat-order-terkirim')]
    #[On('radiologi-order-terkirim')]
    #[On('refresh-after-ri.saved')]
    public function perbaruiJumlahPenunjang(): void
    {
        if ($this->riHdrNo) {
            $this->muatJumlahPenunjang($this->findDataRI($this->riHdrNo) ?: []);
        }
    }

    /** Hitung order per jenis (syarat sama dengan daftar masing-masing) untuk angka di chip. */
    private function muatJumlahPenunjang(array $dataKunjungan): void
    {
        $riHdrNo = (string) $this->riHdrNo;
        $this->jumlahPenunjangList = [
            'lab' => (int) DB::table('lbtxn_checkuphdrs as h')->where('h.ref_no', $riHdrNo)->where('h.status_rjri', 'RI')
                ->whereExists(fn($subQuery) => $subQuery->select(DB::raw(1))->from('lbtxn_checkupdtls as d')
                    ->whereColumn('d.checkup_no', 'h.checkup_no')->whereNotNull('d.price'))
                ->count(),
            'labLuar' => (int) DB::table('lbtxn_checkupoutdtls as o')->join('lbtxn_checkuphdrs as h', 'o.checkup_no', '=', 'h.checkup_no')
                ->where('h.ref_no', $riHdrNo)->where('h.status_rjri', 'RI')->where('h.checkup_status', '!=', 'F')->count(),
            'radiologi' => (int) DB::table('rstxn_riradiologs')->where('rihdr_no', $riHdrNo)->count(),
            'alat' => count(array_filter((array) ($dataKunjungan['pemeriksaanAlat'] ?? []), fn($entri) => empty($entri['batal']))),
            'operasi' => (int) DB::table('rstxn_oks')->where('status_rjri', 'RI')->where('ref_no', $riHdrNo)->count(),
        ];
    }

    private function afterSave(string $msg): void
    {
        $this->incrementVersion('modal-pemeriksaan-ri');
        $this->dispatch('refresh-after-ri.saved', tab: 'pemeriksaan');
        $this->dispatch('toast', type: 'success', message: $msg);
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->jumlahPenunjangList = [];
        $this->filePDF = null;
        $this->descPDF = $this->viewFilePDF = '';
    }

};
?>

<div wire:key="{{ $this->renderKey('modal-pemeriksaan-ri', [$riHdrNo ?? 'new']) }}" x-data="{ activeTab: 'order' }">

    @if ($isFormLocked)
        <div
            class="flex items-center gap-2 px-4 py-2.5 mb-3 rounded-lg
                    bg-amber-50 border border-amber-200 text-amber-800
                    dark:bg-amber-900/20 dark:border-amber-700 dark:text-amber-300 text-sm">
            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                    d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" />
            </svg>
            Pasien sudah pulang — form dalam mode <strong>read-only</strong>.
        </div>
    @endif

    {{-- ── TAB UTAMA ── --}}
    <div class="border-b border-hairline dark:border-gray-700 mb-4">
        <div class="flex flex-wrap gap-2 -mb-px">
            <x-tab variant="underline" active-expr="activeTab === 'order'"
                x-on:click="activeTab = 'order'" class="inline-flex items-center gap-2">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                </svg>
                Order Penunjang
            </x-tab>
            <x-tab variant="underline" active-expr="activeTab === 'upload'"
                x-on:click="activeTab = 'upload'" class="inline-flex items-center gap-2">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                </svg>
                Upload Penunjang
            </x-tab>
            <x-tab variant="underline" active-expr="activeTab === 'hasil'"
                x-on:click="activeTab = 'hasil'" class="inline-flex items-center gap-2">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2" />
                </svg>
                Hasil Penunjang
            </x-tab>
        </div>
    </div>

    {{-- ════════════ TAB 1 — ORDER PENUNJANG ════════════ --}}
    {{-- Tombol order & modal ada di dalam child component masing-masing --}}
    @php
        // Gizi: hanya baca hasil penunjang, tidak boleh order lab/radiologi
        $orderDisabled = $isFormLocked || auth()->user()->hasRole('Gizi');
    @endphp
    {{-- Pelayanan Penunjang: chip per jenis (satu tampil per waktu). Semua komponen tetap dirender (x-show), jadi
         isi tidak hilang saat pindah chip. Angka = jumlah order (jumlahPenunjangList di rm-pemeriksaan-ri-actions).
         Chip awal = jenis pertama yang berisi, atau Laboratorium; pilihan diingat per kunjungan (sessionStorage) karena
         isi modal dirender ulang tiap versi naik (order lab/rad). --}}
    @php($jenisPenunjangAwal = collect(['lab', 'labLuar', 'radiologi', 'alat', 'operasi'])->first(fn($jenis) => ($jumlahPenunjangList[$jenis] ?? 0) > 0) ?? 'lab')
    <div x-show="activeTab === 'order'" x-transition.opacity.duration.200ms class="space-y-3"
        x-data="{ jenisPenunjang: sessionStorage.getItem('jenisPenunjang-ri-{{ $riHdrNo }}') || @js($jenisPenunjangAwal) }"
        x-effect="sessionStorage.setItem('jenisPenunjang-ri-{{ $riHdrNo }}', jenisPenunjang)">
        <x-tabs variant="chip">
            @foreach (['lab' => 'Lab', 'labLuar' => 'Lab Luar', 'radiologi' => 'Radiologi', 'alat' => 'Alat', 'operasi' => 'Operasi'] as $jenisPenunjang => $labelPenunjang)
                <x-tab active-expr="jenisPenunjang === '{{ $jenisPenunjang }}'" x-on:click="jenisPenunjang = '{{ $jenisPenunjang }}'">
                    {{ $labelPenunjang }}
                    <span @class([
                        'ml-1.5 inline-flex items-center justify-center min-w-5 px-1.5 text-xs font-semibold rounded-full',
                        'bg-brand-green text-white dark:bg-brand-lime dark:text-gray-900' => ($jumlahPenunjangList[$jenisPenunjang] ?? 0) > 0,
                        'bg-gray-200 text-gray-600 dark:bg-gray-700 dark:text-gray-300' => ($jumlahPenunjangList[$jenisPenunjang] ?? 0) === 0,
                    ])>{{ $jumlahPenunjangList[$jenisPenunjang] ?? 0 }}</span>
                </x-tab>
            @endforeach
        </x-tabs>

        <div x-show="jenisPenunjang === 'lab'" x-cloak class="p-4 bg-canvas border border-hairline rounded-xl shadow-sm dark:bg-gray-900 dark:border-gray-700">
            <livewire:pages::transaksi.ri.emr-ri.pemeriksaan-ri.penunjang.laborat.rm-laborat-ri-actions
                :riHdrNo="$riHdrNo" :disabled="$orderDisabled" wire:key="lab-order-ri-{{ $riHdrNo }}" />

            <div class="mt-3">
                <livewire:pages::transaksi.ri.emr-ri.pemeriksaan-ri.penunjang.laborat.rm-daftar-laborat-ri
                    :riHdrNo="$riHdrNo" wire:key="daftar-lab-ri-{{ $riHdrNo }}" />
            </div>
        </div>

        <div x-show="jenisPenunjang === 'labLuar'" x-cloak class="p-4 bg-canvas border border-hairline rounded-xl shadow-sm dark:bg-gray-900 dark:border-gray-700">
            <livewire:pages::transaksi.ri.emr-ri.pemeriksaan-ri.penunjang.laborat.rm-laborat-luar-ri-actions
                :riHdrNo="$riHdrNo" :disabled="$orderDisabled" wire:key="lab-luar-order-ri-{{ $riHdrNo }}" />

            <div class="mt-3">
                <livewire:pages::transaksi.ri.emr-ri.pemeriksaan-ri.penunjang.laborat.rm-daftar-laborat-luar-ri
                    :riHdrNo="$riHdrNo" wire:key="daftar-lab-luar-ri-{{ $riHdrNo }}" />
            </div>
        </div>

        <div x-show="jenisPenunjang === 'radiologi'" x-cloak class="p-4 bg-canvas border border-hairline rounded-xl shadow-sm dark:bg-gray-900 dark:border-gray-700">
            <livewire:pages::transaksi.ri.emr-ri.pemeriksaan-ri.penunjang.radiologi.rm-radiologi-ri-actions
                :riHdrNo="$riHdrNo" :disabled="$orderDisabled" wire:key="rad-order-ri-{{ $riHdrNo }}" />

            <div class="mt-3">
                <livewire:pages::transaksi.ri.emr-ri.pemeriksaan-ri.penunjang.radiologi.rm-daftar-radiologi-ri
                    :riHdrNo="$riHdrNo" wire:key="daftar-rad-ri-{{ $riHdrNo }}" />
            </div>
        </div>

        <div x-show="jenisPenunjang === 'alat'" x-cloak class="p-4 bg-canvas border border-hairline rounded-xl shadow-sm dark:bg-gray-900 dark:border-gray-700">
            <livewire:pages::transaksi.ri.emr-ri.pemeriksaan-ri.penunjang.alat.rm-pemeriksaan-alat-ri
                :riHdrNo="$riHdrNo" :disabled="$orderDisabled" wire:key="pemeriksaan-alat-ri-{{ $riHdrNo }}" />
        </div>

        <div x-show="jenisPenunjang === 'operasi'" x-cloak class="p-4 bg-canvas border border-hairline rounded-xl shadow-sm dark:bg-gray-900 dark:border-gray-700">
            <livewire:pages::transaksi.ri.emr-ri.pemeriksaan-ri.penunjang.kamar-operasi.rm-kamar-operasi-ri-actions
                :riHdrNo="$riHdrNo" :disabled="$orderDisabled" wire:key="ok-order-ri-{{ $riHdrNo }}" />

            <div class="mt-3">
                <livewire:pages::transaksi.ri.emr-ri.pemeriksaan-ri.penunjang.kamar-operasi.rm-daftar-kamar-operasi-ri
                    :riHdrNo="$riHdrNo" wire:key="daftar-ok-ri-{{ $riHdrNo }}" />
            </div>
        </div>

    </div>

    {{-- ════════════ TAB 2 — UPLOAD PENUNJANG ════════════ --}}
    <div x-show="activeTab === 'upload'" x-transition.opacity.duration.200ms class="space-y-4">

        @can('ri.emr.uploadPenunjang')
            <div class="p-4 bg-canvas border border-hairline rounded-xl shadow-sm dark:bg-gray-900 dark:border-gray-700">
                <h3 class="mb-3 text-sm font-semibold text-body dark:text-gray-300">Upload Hasil Penunjang</h3>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">

                    <x-file-upload
                        name="filePDF"
                        label="File (PDF/JPG)"
                        accept="application/pdf,image/jpeg"
                        :disabled="$isFormLocked"
                        loading-style="bar"
                    />

                    <div>
                        <x-input-label value="Keterangan" />
                        <x-text-input wire:model.live.debounce.400ms="descPDF" placeholder="Keterangan hasil penunjang..."
                            maxlength="255" :disabled="$isFormLocked" class="mt-1 block w-full" />
                        <x-input-error :messages="$errors->get('descPDF')" class="mt-1" />
                    </div>

                    <div class="flex items-end">
                        <div wire:loading wire:target="uploadHasilPenunjang,filePDF" class="w-full">
                            <x-primary-button disabled class="w-full justify-center">
                                <svg class="w-4 h-4 animate-spin mr-2" fill="none" viewBox="0 0 24 24">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor"
                                        stroke-width="4" />
                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8z" />
                                </svg>
                                Mengupload...
                            </x-primary-button>
                        </div>
                        <div wire:loading.remove wire:target="uploadHasilPenunjang,filePDF" class="w-full">
                            <x-primary-button type="button" wire:click="uploadHasilPenunjang" :disabled="$isFormLocked"
                                class="w-full justify-center">
                                <x-ikon nama="unggah" />
                                Upload Penunjang
                            </x-primary-button>
                        </div>
                    </div>

                </div>
            </div>
        @endcan

        <div
            class="overflow-x-auto rounded-2xl border border-hairline bg-canvas dark:border-gray-700 dark:bg-gray-900">
            <table class="min-w-full text-sm">
                <thead class="bg-surface-card dark:bg-gray-800">
                    <tr class="text-xs font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                        <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700 w-44">Tgl Upload</th>
                        <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Keterangan</th>
                        <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700 w-28 text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse (array_reverse($pemeriksaan['uploadHasilPenunjang'] ?? []) as $item)
                        <tr class="border-b border-hairline dark:border-gray-700 hover:bg-surface-soft dark:hover:bg-gray-800/60">
                            <td class="px-4 py-3 whitespace-nowrap text-body dark:text-gray-300">
                                {{ $item['tglUpload'] ?? '-' }}</td>
                            <td class="px-4 py-3 text-body dark:text-gray-300">{{ $item['desc'] ?? '-' }}</td>
                            <td class="px-4 py-3">
                                <div class="flex items-center justify-center gap-2">
                                    @can('ri.emr.bukaHasilPenunjang')
                                        <x-icon-button wire:click="openModalViewPenunjang('{{ $item['file'] ?? '' }}')"
                                            title="Lihat PDF">
                                            <svg class="w-4 h-4" fill="currentColor" viewBox="0 0 24 24">
                                                <path fill-rule="evenodd"
                                                    d="M5 6a1 1 0 0 1 1-1h12a1 1 0 1 1 0 2H6a1 1 0 0 1-1-1Zm0 12a1 1 0 0 1 1-1h12a1 1 0 1 1 0 2H6a1 1 0 0 1-1-1Zm1.65-9.76A1 1 0 0 0 5 9v6a1 1 0 0 0 1.65.76l3.5-3a1 1 0 0 0 0-1.52l-3.5-3ZM12 10a1 1 0 0 1 1-1h5a1 1 0 1 1 0 2h-5a1 1 0 0 1-1-1Zm0 4a1 1 0 0 1 1-1h5a1 1 0 1 1 0 2h-5a1 1 0 0 1-1-1Z"
                                                    clip-rule="evenodd" />
                                            </svg>
                                        </x-icon-button>
                                    @endcan
                                    @can('ri.emr.uploadPenunjang')
                                        <x-confirm-button variant="danger" :action="'deleteHasilPenunjang(\'' . ($item['file'] ?? '') . '\')'" title="Hapus File"
                                            message="Yakin ingin menghapus file {{ $item['desc'] ?? '' }}?"
                                            confirmText="Ya, hapus" cancelText="Batal" :disabled="$isFormLocked">
                                            <svg class="w-4 h-4" fill="currentColor" viewBox="0 0 18 20">
                                                <path
                                                    d="M17 4h-4V2a2 2 0 0 0-2-2H7a2 2 0 0 0-2 2v2H1a1 1 0 0 0 0 2h1v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V6h1a1 1 0 1 0 0-2ZM7 2h4v2H7V2Zm1 14a1 1 0 1 1-2 0V8a1 1 0 0 1 2 0v8Zm4 0a1 1 0 0 1-2 0V8a1 1 0 0 1 2 0v8Z" />
                                            </svg>
                                        </x-confirm-button>
                                    @endcan
                                </div>
                            </td>
                        </tr>
                    @empty
                        <x-baris-kosong :kolom="3" :rapat="true" pesan="Belum ada file penunjang yang diupload." />
                    @endforelse
                </tbody>
            </table>
        </div>

    </div>{{-- end tab upload --}}

    {{-- ════════════ TAB 3 — HASIL PENUNJANG ════════════ --}}
    <div x-show="activeTab === 'hasil'" x-transition.opacity.duration.200ms x-data="{ subTab: 'laboratorium' }">

        <div class="border-b border-hairline dark:border-gray-700 mb-4">
            <div class="flex flex-wrap gap-2 -mb-px">
                <x-tab variant="underline" active-expr="subTab === 'laboratorium'"
                    x-on:click="subTab = 'laboratorium'" class="inline-flex items-center gap-2">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M19.428 15.428a2 2 0 00-1.022-.547l-2.387-.477a6 6 0 00-3.86.517l-.318.158a6 6 0 01-3.86.517L6.05 15.21a2 2 0 00-1.806.547M8 4h8l-1 1v5.172a2 2 0 00.586 1.414l5 5c1.26 1.26.367 3.414-1.415 3.414H4.828c-1.78 0-2.674-2.154-1.414-3.414l5-5A2 2 0 009 10.172V5L8 4z" />
                    </svg>
                    Laboratorium
                </x-tab>
                <x-tab variant="underline" active-expr="subTab === 'radiologi'"
                    x-on:click="subTab = 'radiologi'" class="inline-flex items-center gap-2">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M7 4v16M17 4v16M3 8h4m10 0h4M3 12h18M3 16h4m10 0h4M4 20h16a1 1 0 001-1V5a1 1 0 00-1-1H4a1 1 0 00-1 1v14a1 1 0 001 1z" />
                    </svg>
                    Radiologi
                </x-tab>
                <x-tab variant="underline" active-expr="subTab === 'alat'"
                    x-on:click="subTab = 'alat'" class="inline-flex items-center gap-2">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                    </svg>
                    Pemeriksaan Alat
                </x-tab>
                <x-tab variant="underline" active-expr="subTab === 'upload'"
                    x-on:click="subTab = 'upload'" class="inline-flex items-center gap-2">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                    </svg>
                    Upload Penunjang
                </x-tab>
                <x-tab variant="underline" active-expr="subTab === 'berkas-luar'"
                    x-on:click="subTab = 'berkas-luar'" class="inline-flex items-center gap-2">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12" />
                    </svg>
                    Berkas Scan Luar
                </x-tab>
            </div>
        </div>

        <div x-show="subTab === 'laboratorium'" x-cloak class="space-y-4">
            <livewire:pages::components.rekam-medis.penunjang.laboratorium-display.laboratorium-display
                :regNo="$regNoPasien" wire:key="emr-ri.laboratorium-display-{{ $regNoPasien ?: 'new' }}" />

            <livewire:pages::components.rekam-medis.penunjang.lab-luar-display.lab-luar-display
                :regNo="$regNoPasien"
                wire:key="emr-ri.lab-luar-display-{{ $regNoPasien ?: 'new' }}" />
        </div>

        <div x-show="subTab === 'radiologi'" x-cloak>
            <livewire:pages::components.rekam-medis.penunjang.radiologi-display.radiologi-display :regNo="$regNoPasien"
                wire:key="emr-ri.radiologi-display-{{ $regNoPasien ?: 'new' }}" />
        </div>

        {{-- USG / echo / EKG yang dikerjakan & dibaca dokter sendiri (nomor A1001) — riwayat lintas kunjungan RJ/UGD/RI --}}
        <div x-show="subTab === 'alat'" x-cloak>
            <livewire:pages::components.rekam-medis.penunjang.pemeriksaan-alat-display.pemeriksaan-alat-display
                :regNo="$regNoPasien" wire:key="emr-ri.pemeriksaan-alat-display-{{ $regNoPasien ?: 'new' }}" />
        </div>

        <div x-show="subTab === 'upload'" x-cloak>
            <livewire:pages::components.rekam-medis.penunjang.upload-penunjang-display.upload-penunjang-display
                :regNo="$regNoPasien" wire:key="emr-ri.upload-penunjang-display-{{ $regNoPasien ?: 'new' }}" />
        </div>

        {{-- Berkas Scan Luar (diupload di Modul Dokumen) — riwayat lintas kunjungan RJ/UGD/RI --}}
        <div x-show="subTab === 'berkas-luar'" x-cloak>
            <livewire:pages::components.rekam-medis.berkas-luar-display.berkas-luar-display
                :regNo="$regNoPasien" wire:key="emr-ri.berkas-luar-display-{{ $regNoPasien ?: 'new' }}" />
        </div>

    </div>{{-- end tab hasil --}}

    {{-- ════════════ MODAL LIHAT PDF ════════════ --}}
    <x-modal name="view-penunjang-pdf-ri" size="full" height="full" focusable>
        <div class="flex flex-col h-[calc(100vh-4rem)]" wire:key="view-penunjang-pdf-ri-{{ $viewFilePDF }}">

            <x-modul-dokumen.header judul="Hasil Penunjang"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                tutup="closeModalViewPenunjang">
                Preview file PDF hasil penunjang pasien
            </x-modul-dokumen.header>

            <div class="flex-1 min-h-0 bg-surface-soft dark:bg-gray-950">
                @if ($viewFilePDF && (str_starts_with($viewFilePDF, 'data:image/') || preg_match('/\.(jpe?g|png)$/i', $viewFilePDF)))
                    {{-- JPG: zoom + rotasi; iframe menaruh gambar di pojok kiri atas ukuran asli --}}
                    <x-pratinjau-gambar :src="$viewFilePDF" />
                @elseif ($viewFilePDF)
                    <x-pratinjau-pdf :src="$viewFilePDF" />
                @endif
            </div>

            <div class="shrink-0 px-6 py-4 bg-canvas border-t border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex items-center justify-between gap-3">
                    <p class="text-sm text-muted dark:text-gray-400">File dibuka dalam mode preview — tidak dapat
                        diedit.</p>
                    <x-secondary-button type="button" wire:click="closeModalViewPenunjang"><x-ikon nama="batal" /> Tutup</x-secondary-button>
                </div>
            </div>

        </div>
    </x-modal>

</div>{{-- end single root --}}
