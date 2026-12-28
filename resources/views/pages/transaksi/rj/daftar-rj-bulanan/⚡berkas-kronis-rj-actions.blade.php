<?php
// resources/views/pages/transaksi/rj/daftar-rj-bulanan/⚡berkas-kronis-rj-actions.blade.php
//
// Berkas KRONIS satu kunjungan RJ — DUA model, format berkas sama:
//   BARU = 1 kunjungan BPJS, obat dibagi BPJS + Kronis di Administrasi (status_kronis 'Y');
//   LAMA = kunjungan didaftar ulang dgn klaim berstatus KRONIS (mis. KR), seluruh obat kronis. Komponen TERPISAH dari Berkas BPJS (berkas-bpjs-rj-actions) — keputusan user, supaya
// berkas kronis benar-benar terpisah & mudah dirawat.
//
// Listen 'berkas-kronis.open'. Tabel sama (rstxn_rjuploadbpjses), slot 300–399:
//   300 = SEP (file sendiri, Generate dari data SEP kunjungan),
//   301 = Resep — Generate MEMANGGIL cetak E-Resep RJ (resep dokter utuh, tanpa dipilah); bila tak ada
//         e-resep → cetak Resep Iter RJ; keduanya kosong → upload manual,
//   302 = Kwitansi Obat Kronis — Generate MEMANGGIL cetak Kwitansi Obat RJ: BARU mode 'kronis'
//         (hasil pilah Administrasi), LAMA mode 'full' (semua obat KR = kronis), 303 = Lain-lain (upload).
// Komponen cetak tidak diubah: PDF-nya ditangkap dari respons unduhan lalu disimpan ke slot. Data kosong →
// toast, petugas upload manual. Berkas BPJS melewati slot ini.
// Gabung → <No SEP>-KRONIS.pdf (hanya slot 300–399).

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\WithFileUploads;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Carbon\Carbon;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;

new class extends Component {
    use WithFileUploads, EmrRJTrait, MasterPasienTrait;

    private const SLOT_AWAL = 300;
    private const SLOT_AKHIR = 399;
    private const SLOT_SEP = 300;
    private const SLOT_RESEP = 301;
    private const SLOT_KWITANSI = 302;

    /** Slot yang punya tombol Generate. */
    public const SLOT_GENERATE = [300, 301, 302];

    private array $labels = [
        300 => 'SEP',
        301 => 'RESEP',
        302 => 'KWITANSI OBAT KRONIS',
        303 => 'LAIN-LAIN',
    ];

    public ?int $berkasRjNo = null;

    /** Kunjungan kronis model lama (klaim berstatus KRONIS, mis. KR) — kwitansi pakai mode 'full'. */
    public bool $modelLama = false;
    public array $berkasFiles = [];
    public $uploadFile = null;

    public string $viewFilePDF = '';
    public string $viewFileTitle = '';
    /** true = file berisi gambar (JPG) → <x-pratinjau-gambar>, selain itu <x-pratinjau-pdf>. */
    public bool $viewFileGambar = false;

    #[On('berkas-kronis.open')]
    #[Authorize('pintu.berkas-bpjs.open')]
    public function open(int $rjNo): void
    {
        $this->berkasRjNo = $rjNo;
        $this->modelLama = DB::table('rstxn_rjhdrs as h')
            ->join('rsmst_klaimtypes as k', 'k.klaim_id', '=', 'h.klaim_id')
            ->where('h.rj_no', $rjNo)
            ->where('k.klaim_status', 'KRONIS')
            ->exists();
        $this->refreshFiles();
        $this->dispatch('open-modal', name: 'berkas-kronis-modal');
    }

    public function closeModal(): void
    {
        $this->dispatch('close-modal', name: 'berkas-kronis-modal');
        $this->reset(['berkasRjNo', 'modelLama', 'berkasFiles', 'uploadFile', 'viewFilePDF', 'viewFileTitle', 'viewFileGambar']);
    }

    public function openViewPDF(?string $file, string $title = 'Lihat Berkas Kronis'): void
    {
        if (empty($file)) {
            $this->dispatch('toast', type: 'error', message: 'File tidak tersedia.');
            return;
        }
        $this->viewFilePDF = route('files.show', ['path' => 'mount/bpjs/' . $file]);
        $this->viewFileGambar = $this->berkasGambar($file);
        $this->viewFileTitle = $title;
        $this->dispatch('open-modal', name: 'view-berkas-kronis-pdf');
    }

    /** Berkas BPJS/Kronis selalu bernama .pdf walau isinya bisa JPG — cek magic bytes untuk memilih penampil. */
    private function berkasGambar(string $file): bool
    {
        foreach (['mount/bpjs/', 'upload/bpjs/'] as $prefix) {
            if (Storage::disk('local')->exists($prefix . $file)) {
                $fh = @fopen(Storage::disk('local')->path($prefix . $file), 'rb');
                $kepala = $fh ? (string) fread($fh, 4) : '';
                if ($fh) {
                    fclose($fh);
                }
                return $kepala !== '' && $kepala !== '%PDF';
            }
        }
        return false;
    }

    public function closeViewPDF(): void
    {
        $this->viewFilePDF = '';
        $this->viewFileGambar = false;
        $this->viewFileTitle = '';
        $this->dispatch('close-modal', name: 'view-berkas-kronis-pdf');
    }

    private function refreshFiles(): void
    {
        if (!$this->berkasRjNo) {
            $this->berkasFiles = [];
            return;
        }

        $bySlot = [];
        foreach ($this->labels as $slot => $label) {
            $bySlot[$slot] = ['label' => $label, 'file' => null];
        }

        $rows = DB::table('rstxn_rjuploadbpjses')
            ->where('rj_no', $this->berkasRjNo)
            ->whereBetween('seq_file', [self::SLOT_AWAL, self::SLOT_AKHIR])
            ->orderBy('seq_file')
            ->get(['seq_file', 'uploadbpjs']);

        foreach ($rows as $r) {
            $seq = (int) $r->seq_file;
            $bySlot[$seq] ??= ['label' => 'LAIN-LAIN (#' . $seq . ')', 'file' => null];
            $bySlot[$seq]['file'] = $r->uploadbpjs;
        }
        ksort($bySlot);
        $this->berkasFiles = $bySlot;
    }

    private function slotSah(int $slot): bool
    {
        return $slot >= self::SLOT_AWAL && $slot <= self::SLOT_AKHIR;
    }

    protected function rules(): array
    {
        return ['uploadFile' => 'required|file|mimes:pdf,jpg,jpeg|max:5120'];
    }

    protected function messages(): array
    {
        return [
            'uploadFile.required' => 'Pilih file dulu.',
            'uploadFile.mimes' => 'Format harus PDF atau JPG.',
            'uploadFile.max' => 'Ukuran maksimal 5 MB.',
            'uploadFile.file' => ':attribute harus berupa berkas.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'uploadFile' => 'Berkas',
        ];
    }

    /* ===============================
     | UPLOAD — klik Upload/Replace → pilih file → langsung tersimpan
     =============================== */
    public function uploadBerkasForSlot(int $slot): void
    {
        if (!$this->berkasRjNo || !$this->slotSah($slot)) {
            return;
        }

        $this->validate();

        try {
            $this->simpanBerkas($this->berkasRjNo, $slot, file_get_contents($this->uploadFile->getRealPath()));
            $this->uploadFile = null;
            $this->dispatch('toast', type: 'success', message: 'Berkas kronis berhasil di-upload: ' . ($this->labels[$slot] ?? $slot));
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal upload: ' . $e->getMessage());
        }
    }

    /* ===============================
     | GENERATE — 300 SEP, 301 Resep, 302 Kwitansi Obat Kronis. Data kosong → toast, upload manual.
     =============================== */
    public function generate(int $slot): void
    {
        if (!$this->berkasRjNo || !in_array($slot, self::SLOT_GENERATE, true)) {
            return;
        }
        if ($slot === self::SLOT_SEP) {
            $this->generateSep();
            return;
        }

        $rjNo = $this->berkasRjNo;
        try {
            set_time_limit(300);
            if ($slot === self::SLOT_RESEP) {
                // 1) E-resep dokter (cetak E-Resep tetap membuat PDF walau resep kosong — cek dulu isinya);
                // 2) bila tak ada → Resep Iter; 3) keduanya kosong → upload manual.
                $dataRJ = $this->findDataRJ($rjNo);
                $isi = (!empty($dataRJ['eresep']) || !empty($dataRJ['eresepRacikan']))
                    ? $this->pdfDariKomponenCetak('pages::components.rekam-medis.rj.cetak-eresep.cetak-eresep', [(string) $rjNo])
                    : $this->pdfDariKomponenCetak('pages::components.modul-dokumen.rj.resep-iter.cetak-resep-iter-rj', [$rjNo]);
                $kosong = 'Belum ada e-resep dokter maupun resep iter di kunjungan ini.';
            } else {
                $isi = $this->pdfDariKomponenCetak('pages::components.modul-dokumen.rj.kwitansi.cetak-kwitansi-rj-obat', [$rjNo, $this->modelLama ? 'full' : 'kronis']);
                $kosong = $this->modelLama
                    ? 'Tidak ada data obat di kunjungan ini.'
                    : 'Tidak ada obat kronis (hasil pilah Administrasi) di kunjungan ini.';
            }

            if ($isi === null) {
                $this->dispatch('toast', type: 'warning', message: $kosong . ' Silakan upload manual.');
                return;
            }

            $this->simpanBerkas($rjNo, $slot, $isi);
            $this->dispatch('toast', type: 'success', message: 'Berkas kronis ' . ($this->labels[$slot] ?? $slot) . ' berhasil di-generate & tersimpan.');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal generate: ' . $e->getMessage());
        }
    }

    /**
     * Pakai komponen cetak yang SUDAH ADA (tanpa mengubahnya): panggil open(), tangkap isi unduhan PDF-nya.
     * null = komponen tidak menghasilkan PDF (data kosong / tidak ditemukan).
     */
    private function pdfDariKomponenCetak(string $komponen, array $argumen): ?string
    {
        $respons = app('livewire')->new($komponen)->open(...$argumen);
        if (!$respons instanceof \Symfony\Component\HttpFoundation\StreamedResponse) {
            return null;
        }
        ob_start();
        try {
            $respons->sendContent();
        } finally {
            $isi = ob_get_clean();
        }
        return str_starts_with((string) $isi, '%PDF') ? $isi : null;
    }

    /* SEP — file sendiri di slot 300 (data SEP kunjungan yang sama dgn berkas BPJS). */
    private function generateSep(): void
    {
        if (!$this->berkasRjNo) {
            return;
        }
        $rjNo = $this->berkasRjNo;

        try {
            $dataRJ = $this->findDataRJ($rjNo);
            if (empty($dataRJ) || empty($dataRJ['sep']['noSep'])) {
                $this->dispatch('toast', type: 'error', message: 'Data SEP tidak ditemukan untuk RJ ini.');
                return;
            }
            // Kunjungan iter/KR kadang noSep berisi teks (mis. 'ITER 1X') tanpa data SEP BPJS → PDF kosong. Tolak.
            $noSep = strtoupper(preg_replace('/\s+/', '', (string) $dataRJ['sep']['noSep']));
            if (!preg_match('/^\d{4}R\d{7}V\d{6}$/', $noSep)) {
                $this->dispatch('toast', type: 'warning', message: 'SEP kunjungan ini bukan SEP BPJS yang sah (' . $dataRJ['sep']['noSep'] . '). Silakan upload manual.');
                return;
            }
            // No. SEP sah tapi detailnya tak tersimpan (SEP dibuat di luar SIRUS) → hasilnya SEP kosong. Tolak.
            if (empty($dataRJ['sep']['resSep'])) {
                $this->dispatch('toast', type: 'warning', message: 'Detail SEP ' . $noSep . ' tidak tersimpan di SIRUS (SEP dibuat di luar SIRUS). Silakan upload manual.');
                return;
            }

            $sep = $dataRJ['sep'];
            $reqSep = $sep['reqSep']['request']['t_sep'] ?? [];
            $resSep = $sep['resSep'] ?? [];

            $regNo = $dataRJ['regNo'] ?? '';
            $pasien = (!empty($regNo) ? $this->findDataMasterPasien($regNo) : [])['pasien'] ?? [];

            $identitasRs = DB::table('rsmst_identitases')->select('int_name', 'int_phone1', 'int_address', 'int_city')->first();

            $dokterDpjp = $resSep['dpjp']['nmDPJP'] ?? null;
            $kodeDpjpReq = $reqSep['dpjpLayan'] ?? $reqSep['skdp']['kodeDPJP'] ?? '';
            if (empty($dokterDpjp) && !empty($kodeDpjpReq)) {
                $dokterDpjp = DB::table('rsmst_doctors')->where('kd_dr_bpjs', $kodeDpjpReq)->value('dr_name');
            }
            if (empty($dokterDpjp)) {
                $dokterDpjp = $dataRJ['drDesc'] ?? '-';
            }

            $data = [
                'sep' => $sep,
                'reqSep' => $reqSep,
                'resSep' => $resSep,
                'dataTxn' => $dataRJ,
                'pasien' => $pasien,
                'jenis' => 'rj',
                'identitasRs' => $identitasRs,
                'namaRs' => $identitasRs->int_name ?? 'RSI MADINAH',
                'tglCetak' => Carbon::now(config('app.timezone'))->translatedFormat('d-m-Y H:i:s'),
                'dokterDpjp' => $dokterDpjp,
            ];

            set_time_limit(300);
            $pdf = Pdf::loadView('pages.components.modul-dokumen.bpjs.cetak-sep.cetak-sep-print', ['data' => $data])->setPaper('A5', 'landscape');

            $this->simpanBerkas($rjNo, self::SLOT_SEP, $pdf->output());
            $this->dispatch('toast', type: 'success', message: 'PDF SEP berkas kronis berhasil di-generate & tersimpan.');
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal generate SEP: ' . $e->getMessage());
        }
    }

    /** Simpan file ke upload/bpjs/ (folder & pola nama sama dgn Berkas BPJS) + insert/update baris slot. */
    private function simpanBerkas(int $rjNo, int $slot, string $isi): void
    {
        $folder = 'upload/bpjs';
        Storage::disk('local')->makeDirectory($folder);
        $filename = Carbon::now(config('app.timezone'))->format('dmYHis') . '.pdf';
        $filePath = $folder . '/' . $filename;

        $lama = DB::table('rstxn_rjuploadbpjses')->where('rj_no', $rjNo)->where('seq_file', $slot)->first();

        Storage::disk('local')->put($filePath, $isi);
        if (!Storage::disk('local')->exists($filePath)) {
            throw new \RuntimeException('Gagal menyimpan PDF ke storage.');
        }

        DB::transaction(function () use ($lama, $rjNo, $slot, $filename) {
            if ($lama) {
                $this->hapusFileFisik($lama->uploadbpjs);
                DB::table('rstxn_rjuploadbpjses')
                    ->where('rj_no', $rjNo)
                    ->where('seq_file', $slot)
                    ->update(['uploadbpjs' => $filename, 'jenis_file' => 'pdf']);
            } else {
                DB::table('rstxn_rjuploadbpjses')->insert([
                    'rj_no' => $rjNo,
                    'seq_file' => $slot,
                    'uploadbpjs' => $filename,
                    'jenis_file' => 'pdf',
                ]);
            }
        });

        $this->refreshFiles();
    }

    private function hapusFileFisik(?string $filename): void
    {
        if (empty($filename)) {
            return;
        }
        foreach (['bpjs/', 'upload/bpjs/'] as $folder) {
            if (Storage::disk('local')->exists($folder . $filename)) {
                Storage::disk('local')->delete($folder . $filename);
            }
        }
    }

    private function lokasiBerkas(string $filename): ?string
    {
        foreach (['mount/bpjs/', 'upload/bpjs/'] as $prefix) {
            if (Storage::disk('local')->exists($prefix . $filename)) {
                return Storage::disk('local')->path($prefix . $filename);
            }
        }
        return null;
    }

    /* ===============================
     | GABUNG slot kronis → 1 PDF <No SEP>-KRONIS.pdf (unduh saja, tidak disimpan)
     =============================== */
    public function gabungBerkas()
    {
        if (!$this->berkasRjNo) {
            return null;
        }

        $rjNo = $this->berkasRjNo;
        $this->refreshFiles();

        $tmpRel = 'tmp/kronis-merge-' . $rjNo . '-' . uniqid();
        Storage::disk('local')->makeDirectory($tmpRel);
        $tmpDir = Storage::disk('local')->path($tmpRel);
        $fileSementara = [];

        try {
            $daftarPdf = [];
            $dilewati = 0;

            foreach ($this->berkasFiles as $slot => $info) {
                if (empty($info['file'])) {
                    continue;
                }
                $sumber = $this->lokasiBerkas($info['file']);
                if (!$sumber) {
                    $dilewati++;
                    continue;
                }

                // Deteksi PDF lewat magic bytes — nama selalu .pdf walau isi bisa JPG.
                $fh = @fopen($sumber, 'rb');
                if (!$fh) {
                    $dilewati++;
                    continue;
                }
                $header = fread($fh, 4);
                fclose($fh);

                if ($header === '%PDF') {
                    $daftarPdf[] = $sumber;
                } else {
                    set_time_limit(120);
                    $mime = @mime_content_type($sumber) ?: 'image/jpeg';
                    $html = '<html><body style="margin:0;padding:0;text-align:center;">'
                        . '<img src="data:' . $mime . ';base64,' . base64_encode(file_get_contents($sumber)) . '" style="max-width:100%; height:auto;" />'
                        . '</body></html>';
                    $hasilKonversi = $tmpDir . '/conv_' . $slot . '.pdf';
                    file_put_contents($hasilKonversi, Pdf::loadHTML($html)->setPaper('A4')->output());
                    $daftarPdf[] = $hasilKonversi;
                    $fileSementara[] = $hasilKonversi;
                }
            }

            if (empty($daftarPdf)) {
                $this->dispatch('toast', type: 'warning', message: 'Belum ada berkas kronis untuk digabung.');
                return null;
            }

            $keluaran = $tmpDir . '/merged.pdf';
            $fileSementara[] = $keluaran;

            if (count($daftarPdf) === 1) {
                copy($daftarPdf[0], $keluaran);
            } else {
                $cmd = 'pdfunite ' . implode(' ', array_map('escapeshellarg', $daftarPdf)) . ' ' . escapeshellarg($keluaran) . ' 2>&1';
                exec($cmd, $cmdOutput, $exitCode);
                if ($exitCode !== 0 || !file_exists($keluaran)) {
                    throw new \RuntimeException('pdfunite gagal (exit ' . $exitCode . '): ' . implode(' | ', $cmdOutput));
                }
            }

            $isi = file_get_contents($keluaran);
            $pesan = 'Berhasil gabungkan ' . count($daftarPdf) . ' berkas kronis.' . ($dilewati > 0 ? ' (' . $dilewati . ' dilewati)' : '');
            $this->dispatch('toast', type: 'success', message: $pesan);

            // Nama = No. SEP + -KRONIS (beda dari berkas BPJS <No SEP>.pdf). Fallback rj_no.
            $noSep = $this->findDataRJ($rjNo)['sep']['noSep'] ?? null;
            $dasar = !empty($noSep) ? preg_replace('/[^A-Za-z0-9\-]/', '', $noSep) : (string) $rjNo;

            return response()->streamDownload(fn() => print($isi), $dasar . '-KRONIS.pdf', [
                'Content-Type' => 'application/pdf',
                'Content-Length' => strlen($isi),
            ]);
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal gabungkan: ' . $e->getMessage());
            return null;
        } finally {
            foreach ($fileSementara as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir);
        }
    }

    public function hapusBerkas(int $slot): void
    {
        if (!$this->berkasRjNo || !$this->slotSah($slot)) {
            return;
        }

        $baris = DB::table('rstxn_rjuploadbpjses')->where('rj_no', $this->berkasRjNo)->where('seq_file', $slot)->first();
        if (!$baris) {
            $this->dispatch('toast', type: 'warning', message: 'File tidak ditemukan.');
            return;
        }

        try {
            DB::transaction(function () use ($baris) {
                $this->hapusFileFisik($baris->uploadbpjs);
                DB::table('rstxn_rjuploadbpjses')->where('rj_no', $baris->rj_no)->where('seq_file', $baris->seq_file)->delete();
            });
            $this->refreshFiles();
            $this->dispatch('toast', type: 'success', message: 'Berkas kronis dihapus.');
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal hapus: ' . $e->getMessage());
        }
    }
};
?>

<div>
    <x-modal name="berkas-kronis-modal" size="full" height="full" focusable>
        <div class="flex flex-col min-h-full">
            <x-modul-dokumen.header judul="Berkas Kronis" ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z">
                No. RJ: <span class="font-mono font-medium">{{ $berkasRjNo ?? '-' }}</span>
                · {{ $modelLama ? 'Model lama (klaim KR)' : 'Model baru (split BPJS)' }}
            </x-modul-dokumen.header>

            <div class="flex-1 px-6 py-5">
                <p class="mb-3 text-sm text-muted dark:text-gray-400">
                    Berkas klaim obat kronis (luar paket INA-CBG) — terpisah dari Berkas BPJS, termasuk SEP-nya.
                </p>
                <table class="w-full text-sm">
                    <thead class="text-xs font-semibold uppercase text-muted bg-surface-soft dark:bg-gray-800/50">
                        <tr>
                            <th class="w-12 px-3 py-2 text-left">Slot</th>
                            <th class="px-3 py-2 text-left">Jenis Berkas</th>
                            <th class="px-3 py-2 text-left">File</th>
                            <th class="px-3 py-2 text-center w-64">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-hairline-soft dark:divide-gray-800">
                        @foreach ($berkasFiles as $slot => $info)
                            <tr wire:key="berkas-kronis-{{ $slot }}">
                                <td class="px-3 py-2 font-mono text-xs text-muted">{{ $slot }}</td>
                                <td class="px-3 py-2 font-medium text-body dark:text-gray-300">{{ $info['label'] ?? '-' }}</td>
                                <td class="px-3 py-2 font-mono text-xs text-muted dark:text-gray-400">{{ $info['file'] ?? '—' }}</td>
                                <td class="px-3 py-2 whitespace-nowrap">
                                    <div class="flex items-center justify-end gap-1.5">
                                        {{-- Input file tersembunyi per slot: tombol Upload/Replace membuka pemilih file,
                                             selesai upload sementara → uploadBerkasForSlot($slot) langsung menyimpan. --}}
                                        <input type="file" wire:model="uploadFile" x-ref="uploadKronis{{ $slot }}"
                                            accept="application/pdf,image/jpeg" class="hidden"
                                            x-on:livewire-upload-finish="$wire.uploadBerkasForSlot({{ $slot }})">

                                        @if (!empty($info['file']))
                                            <x-outline-button type="button"
                                                wire:click="openViewPDF({{ json_encode($info['file']) }}, {{ json_encode(($info['label'] ?? 'Berkas') . ' (Kronis)') }})"><x-ikon nama="lihat" /> Lihat</x-outline-button>
                                        @endif

                                        @if (in_array($slot, $this::SLOT_GENERATE, true))
                                            <x-info-button type="button" wire:click="generate({{ $slot }})"
                                                wire:loading.attr="disabled" wire:target="generate({{ $slot }})" class="text-xs"
                                                title="Buat otomatis dari data kunjungan; bila datanya kosong, upload manual">
                                                <span wire:loading.remove wire:target="generate({{ $slot }})" class="inline-flex items-center gap-2"><x-ikon nama="proses" ukuran="w-3.5 h-3.5" /> Generate</span>
                                                <span wire:loading wire:target="generate({{ $slot }})">...</span>
                                            </x-info-button>
                                        @endif

                                        @if (!empty($info['file']))
                                            <x-secondary-button type="button" x-on:click="$refs.uploadKronis{{ $slot }}.click()"
                                                wire:loading.attr="disabled" wire:target="uploadBerkasForSlot,uploadFile" class="text-xs">
                                                <span wire:loading.remove wire:target="uploadBerkasForSlot,uploadFile" class="inline-flex items-center gap-2"><x-ikon nama="unggah" ukuran="w-3.5 h-3.5" /> Replace</span>
                                                <span wire:loading wire:target="uploadBerkasForSlot,uploadFile">...</span>
                                            </x-secondary-button>
                                            <x-hapus-button action="hapusBerkas({{ $slot }})" title="Hapus Berkas Kronis"
                                                message="Berkas kronis {{ $info['label'] }} akan dihapus. Lanjutkan?" />
                                        @else
                                            <x-primary-button type="button" x-on:click="$refs.uploadKronis{{ $slot }}.click()"
                                                wire:loading.attr="disabled" wire:target="uploadBerkasForSlot,uploadFile" class="text-xs">
                                                <span wire:loading.remove wire:target="uploadBerkasForSlot,uploadFile" class="inline-flex items-center gap-2"><x-ikon nama="unggah" ukuran="w-3.5 h-3.5" /> Upload</span>
                                                <span wire:loading wire:target="uploadBerkasForSlot,uploadFile">...</span>
                                            </x-primary-button>
                                        @endif
                                    </div>
                                    @error('uploadFile')
                                        <p class="mt-1 text-xs text-right text-red-500">{{ $message }}</p>
                                    @enderror
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <p class="mt-3 text-xs text-muted">Format PDF atau JPG, maks 5 MB.</p>
            </div>

            <div class="flex items-center justify-between gap-2 px-6 py-3 border-t border-hairline dark:border-gray-700 bg-surface-soft dark:bg-gray-900/40">
                <x-info-button type="button" wire:click="gabungBerkas" wire:loading.attr="disabled" wire:target="gabungBerkas">
                    <span wire:loading.remove wire:target="gabungBerkas" class="inline-flex items-center gap-2"><x-ikon nama="gabung" /> Gabung Berkas Kronis</span>
                    <span wire:loading wire:target="gabungBerkas">Menggabungkan...</span>
                </x-info-button>
                <x-secondary-button type="button" wire:click="closeModal"><x-ikon nama="batal" /> Tutup</x-secondary-button>
            </div>
        </div>
    </x-modal>

    {{-- Lihat PDF (modal di atas modal berkas kronis) --}}
    <x-modal name="view-berkas-kronis-pdf" size="full" height="full" focusable>
        <div class="flex flex-col h-full" wire:key="view-berkas-kronis-{{ $viewFilePDF }}">
            <x-modul-dokumen.header :judul="$viewFileTitle ?: 'Lihat Berkas Kronis'" ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" tutup="closeViewPDF" />
            {{-- Penampil seragam dgn Penunjang: pdf.js (zoom/putar/cetak/unduh) atau gambar untuk berkas JPG. --}}
            <div class="flex-1 min-h-0 bg-surface-soft dark:bg-gray-950">
                @if ($viewFilePDF && $viewFileGambar)
                    <x-pratinjau-gambar :src="$viewFilePDF" />
                @elseif ($viewFilePDF)
                    <x-pratinjau-pdf :src="$viewFilePDF" />
                @endif
            </div>
        </div>
    </x-modal>
</div>
