<?php

namespace App\Support\Casemix;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * GABUNG BERKAS MASSAL — KRONIS RAWAT JALAN, satu bulan.
 *
 * Dijalankan sebagai PROSES LATAR (php artisan casemix:gabung-berkas-kronis-rj), BUKAN di request web:
 * tidak menahan slot Apache/PHP yang melayani pengguna lain. Proses dijalankan dengan prioritas
 * rendah (nice 19 + ionice idle) dan jeda antar kunjungan supaya CPU, disk, dan SMB tetap longgar (jeda hanya setelah kunjungan yang berkasnya digabung).
 *
 * Hasil per bulan di storage/app/private/casemix/gabung-kronis-rj/<yyyymm>/:
 *   pdf/<No SEP>-KRONIS.pdf  — satu PDF per kunjungan (tidak digabung jadi satu PDF raksasa)
 *   daftar.csv               — semua kunjungan + jumlah berkas + keterangan (yang kosong ikut tercatat)
 *   <nama>.zip               — pdf/ + daftar.csv, untuk diunduh (tanpa kompresi: PDF sudah terkompresi)
 *   status.json              — progres, dibaca tab Casemix
 * Menjalankan ulang bulan yang sama menimpa hasil sebelumnya.
 *
 * Berkas yang diambil HANYA yang sudah ada di Berkas Kronis (rstxn_rjuploadbpjses slot 300–399, hasil upload
 * maupun Generate di modal), untuk kedua model. Proses massal TIDAK men-generate apa pun dan tidak mengambil
 * slot BPJS lain; kunjungan tanpa berkas kronis dilewati (hanya tercatat di daftar.csv).
 */
final class GabungKronisRjMassal
{
    private const FOLDER = 'casemix/gabung-kronis-rj';

    /** Jeda setelah tiap kunjungan yang digabung (mikrodetik) — memberi ruang layanan lain. */
    private const JEDA_US = 200_000;

    /** mm/yyyy → yyyymm; null bila format salah. */
    public static function kodePeriode(string $bulan): ?string
    {
        if (!preg_match('#^(0[1-9]|1[0-2])/(\d{4})$#', trim($bulan), $m)) {
            return null;
        }
        return $m[2] . $m[1];
    }

    public static function folderRel(string $periode): string
    {
        return self::FOLDER . '/' . $periode;
    }

    public static function status(string $periode): ?array
    {
        $path = self::folderRel($periode) . '/status.json';
        if (!Storage::disk('local')->exists($path)) {
            return null;
        }
        $status = json_decode((string) Storage::disk('local')->get($path), true);
        if (!is_array($status)) {
            return null;
        }
        // Proses mati di tengah jalan (server restart, di-kill) → jangan tampil "berjalan" selamanya.
        // pid 0 = baru dipicu, proses belum sempat mencatat pid-nya: beri tenggang 60 detik.
        $baruDipicu = (int) ($status['pid'] ?? 0) === 0 && time() - (int) ($status['dipicu'] ?? 0) < 60;
        if (($status['status'] ?? '') === 'berjalan' && !$baruDipicu && !self::prosesHidup((int) ($status['pid'] ?? 0))) {
            $status['status'] = 'gagal';
            $status['pesan'] = 'Proses berhenti sebelum selesai. Silakan jalankan ulang.';
        }
        return $status;
    }

    public static function sedangBerjalan(): ?string
    {
        foreach (Storage::disk('local')->directories(self::FOLDER) as $dir) {
            $periode = basename($dir);
            if ((self::status($periode)['status'] ?? '') === 'berjalan') {
                return $periode;
            }
        }
        return null;
    }

    private static function prosesHidup(int $pid): bool
    {
        return $pid > 0 && file_exists('/proc/' . $pid);
    }

    /**
     * Jalankan proses latar (lepas dari request web). Satu proses sekaligus untuk seluruh RS.
     * @return string|null pesan error, null bila berhasil dimulai
     */
    public static function mulai(string $bulan, string $model, string $rjStatus, string $oleh): ?string
    {
        $periode = self::kodePeriode($bulan);
        if (!$periode) {
            return 'Bulan harus berformat mm/yyyy.';
        }
        if ($berjalan = self::sedangBerjalan()) {
            return 'Masih ada proses gabung berjalan (periode ' . substr($berjalan, 4, 2) . '/' . substr($berjalan, 0, 4) . '). Tunggu selesai dulu.';
        }

        // Status awal ditulis di sini supaya tombol langsung terkunci walau proses belum sempat start.
        self::tulisStatus($periode, [
            'status' => 'berjalan', 'pid' => 0, 'bulan' => $bulan, 'model' => $model, 'rjStatus' => $rjStatus,
            'oleh' => $oleh, 'mulai' => Carbon::now()->format('d/m/Y H:i:s'), 'selesai' => null, 'dipicu' => time(),
            'total' => 0, 'diproses' => 0, 'adaBerkas' => 0, 'kosong' => 0, 'pesan' => 'Menyiapkan…', 'zip' => null,
        ]);

        $php = (new PhpExecutableFinder())->find(false) ?: 'php';
        $artisan = escapeshellarg(base_path('artisan'));
        $log = escapeshellarg(Storage::disk('local')->path(self::folderRel($periode) . '/proses.log'));
        $argumen = implode(' ', array_map('escapeshellarg', [$bulan, '--model=' . $model, '--status=' . $rjStatus, '--oleh=' . $oleh]));
        $nice = is_executable('/usr/bin/ionice') ? 'nice -n 19 ionice -c3' : 'nice -n 19';

        // nohup + setsid: lepas dari proses Apache/PHP-FPM; `echo $!` = pid php (setsid/nice/ionice exec berantai).
        $cmd = "nohup setsid {$nice} " . escapeshellarg($php) . " {$artisan} casemix:gabung-berkas-kronis-rj {$argumen} > {$log} 2>&1 < /dev/null & echo $!";
        $proses = Process::fromShellCommandline($cmd, base_path());
        $proses->setTimeout(10);
        $proses->run();

        if (!$proses->isSuccessful()) {
            self::tulisStatus($periode, ['status' => 'gagal', 'pesan' => 'Gagal memulai proses: ' . trim($proses->getErrorOutput())] + self::status($periode));
            return 'Gagal memulai proses latar.';
        }

        // Catat pid segera (kalau proses belum menulis status sendiri) — penanda proses hidup & kunci.
        $pid = (int) trim($proses->getOutput());
        $status = self::status($periode);
        if ($pid > 0 && $status && (int) ($status['pid'] ?? 0) === 0) {
            $status['pid'] = $pid;
            self::tulisStatus($periode, $status);
        }
        return null;
    }

    private static function tulisStatus(string $periode, array $status): void
    {
        Storage::disk('local')->put(self::folderRel($periode) . '/status.json', json_encode($status, JSON_PRETTY_PRINT));
    }

    /** Kerja utamanya — dipanggil dari artisan command (proses latar). */
    public static function jalankan(string $bulan, string $model, string $rjStatus, string $oleh, ?callable $lapor = null): array
    {
        $periode = self::kodePeriode($bulan) ?? throw new \InvalidArgumentException('Bulan harus mm/yyyy.');
        $disk = Storage::disk('local');
        $folderRel = self::folderRel($periode);
        $pdfRel = $folderRel . '/pdf';
        $tmpRel = $folderRel . '/tmp';

        // Hasil lama dibuang (kecuali status & log proses ini).
        $disk->deleteDirectory($pdfRel);
        $disk->deleteDirectory($tmpRel);
        foreach ($disk->files($folderRel) as $f) {
            if (str_ends_with($f, '.zip') || str_ends_with($f, '.csv')) {
                $disk->delete($f);
            }
        }
        $disk->makeDirectory($pdfRel);
        $disk->makeDirectory($tmpRel);

        $status = [
            'status' => 'berjalan', 'pid' => getmypid(), 'bulan' => $bulan, 'model' => $model, 'rjStatus' => $rjStatus,
            'oleh' => $oleh, 'mulai' => Carbon::now()->format('d/m/Y H:i:s'), 'selesai' => null,
            'total' => 0, 'diproses' => 0, 'adaBerkas' => 0, 'kosong' => 0, 'pesan' => 'Membaca daftar kunjungan…', 'zip' => null,
        ];
        self::tulisStatus($periode, $status);

        try {
            $awal = Carbon::createFromFormat('m/Y', $bulan)->startOfMonth();
            $query = DB::table('rstxn_rjhdrs as h')
                ->leftJoin('rsmst_pasiens as p', 'p.reg_no', '=', 'h.reg_no')
                ->leftJoin('rsmst_klaimtypes as k', 'k.klaim_id', '=', 'h.klaim_id')
                ->whereBetween('h.rj_date', [$awal, (clone $awal)->endOfMonth()])
                ->whereRaw($model === 'BARU' ? KronisRj::SYARAT_BARU : ($model === 'LAMA' ? KronisRj::SYARAT_LAMA : KronisRj::syaratSemua()))
                ->select([
                    'h.rj_no', 'h.reg_no', 'p.reg_name', 'h.vno_sep', 'h.klaim_id',
                    DB::raw("to_char(h.rj_date,'dd/mm/yyyy') as tgl"),
                    DB::raw("to_char(h.rj_date,'ddmmyyyyhh24miss') as waktu_kunjungan"),
                    DB::raw("CASE WHEN " . KronisRj::SYARAT_LAMA . " THEN 'LAMA' ELSE 'BARU' END as model_kronis"),
                ])
                ->orderBy('h.rj_date')
                ->orderBy('h.rj_no');
            if ($rjStatus !== '') {
                $query->where('h.rj_status', $rjStatus);
            }
            $kunjungan = $query->get();

            $status['total'] = $kunjungan->count();
            $status['pesan'] = 'Menggabungkan berkas…';
            self::tulisStatus($periode, $status);

            $csv = fopen($disk->path($folderRel . '/daftar.csv'), 'w');
            fwrite($csv, "\xEF\xBB\xBF");
            fputcsv($csv, ['No', 'No RJ', 'Tgl Kunjungan', 'No RM', 'Nama Pasien', 'Model', 'Klaim', 'No SEP', 'Nama File', 'Jumlah Berkas', 'Keterangan'], ';');

            $namaDipakai = [];
            $tmpDir = $disk->path($tmpRel);

            foreach ($kunjungan as $i => $k) {
                $rjNo = (int) $k->rj_no;
                $barisBerkas = DB::table('rstxn_rjuploadbpjses')
                    ->where('rj_no', $rjNo)
                    ->whereBetween('seq_file', [KronisRj::SLOT_KRONIS_AWAL, KronisRj::SLOT_KRONIS_AKHIR])
                    ->orderBy('seq_file')
                    ->pluck('uploadbpjs');

                $sumber = [];
                $hilang = 0;
                foreach ($barisBerkas as $file) {
                    $path = self::lokasiBerkas((string) $file);
                    $path ? $sumber[] = $path : $hilang++;
                }

                $namaFile = '';
                $jumlah = 0;
                $keterangan = [];
                if (empty($barisBerkas->all())) {
                    $keterangan[] = 'Belum ada berkas kronis (dilewati)';
                } else {
                    $namaFile = self::namaFile($k, $namaDipakai);
                    try {
                        $jumlah = GabungPdf::keFile($sumber, $disk->path($pdfRel . '/' . $namaFile), $tmpDir);
                    } catch (\Throwable $e) {
                        $keterangan[] = 'Gagal gabung: ' . $e->getMessage();
                    }
                    if ($jumlah === 0) {
                        $namaFile = '';
                    }
                    if ($hilang > 0) {
                        $keterangan[] = $hilang . ' file tidak ditemukan di server';
                    }
                }

                $jumlah > 0 ? $status['adaBerkas']++ : $status['kosong']++;
                fputcsv($csv, [
                    $i + 1, $rjNo, $k->tgl, $k->reg_no, $k->reg_name, $k->model_kronis, $k->klaim_id,
                    $k->vno_sep, $namaFile, $jumlah, implode('; ', $keterangan) ?: 'OK',
                ], ';');

                $status['diproses'] = $i + 1;
                // Tulis status tiap 10 kunjungan (tidak tiap baris) — cukup untuk progres di layar.
                if (($i + 1) % 10 === 0) {
                    self::tulisStatus($periode, $status);
                }
                if ($lapor) {
                    $lapor($status);
                }
                // Jeda hanya setelah kunjungan yang benar-benar dibaca/digabung (kunjungan tanpa berkas cuma 1 query ringan).
                if (!empty($sumber)) {
                    usleep(self::JEDA_US);
                }
            }
            fclose($csv);

            $status['pesan'] = 'Membuat ZIP…';
            self::tulisStatus($periode, $status);

            $namaZip = 'Berkas-Kronis-RJ-' . $periode . ($model !== '' ? '-' . $model : '') . '.zip';
            $zip = new \ZipArchive();
            if ($zip->open($disk->path($folderRel . '/' . $namaZip), \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Gagal membuat ZIP.');
            }
            $zip->addFile($disk->path($folderRel . '/daftar.csv'), 'daftar.csv');
            foreach ($disk->files($pdfRel) as $f) {
                $nama = 'pdf/' . basename($f);
                $zip->addFile($disk->path($f), $nama);
                $zip->setCompressionName($nama, \ZipArchive::CM_STORE);
            }
            $zip->close();

            // PDF satuan sudah masuk ZIP — hapus supaya disk tidak dobel.
            $disk->deleteDirectory($pdfRel);
            $disk->deleteDirectory($tmpRel);

            $status['status'] = 'selesai';
            $status['zip'] = $namaZip;
            $status['ukuran'] = filesize($disk->path($folderRel . '/' . $namaZip));
            $status['selesai'] = Carbon::now()->format('d/m/Y H:i:s');
            $status['pesan'] = 'Selesai.';
            self::tulisStatus($periode, $status);
        } catch (\Throwable $e) {
            $status['status'] = 'gagal';
            $status['selesai'] = Carbon::now()->format('d/m/Y H:i:s');
            $status['pesan'] = 'Gagal: ' . $e->getMessage();
            self::tulisStatus($periode, $status);
            $disk->deleteDirectory($tmpRel);
            throw $e;
        }

        return $status;
    }

    private static function lokasiBerkas(string $filename): ?string
    {
        if ($filename === '' || basename($filename) !== $filename) {
            return null;
        }
        foreach (['mount/bpjs/', 'upload/bpjs/'] as $prefix) {
            if (Storage::disk('local')->exists($prefix . $filename)) {
                return Storage::disk('local')->path($prefix . $filename);
            }
        }
        return null;
    }

    /** <No SEP>-KRONIS.pdf; SEP tak sah (mis. 'ITER 1X') → <waktu kunjungan ddmmyyyyhh24miss>-KRONIS.pdf.
     *  Nama kembar diberi -2, -3, … Tanpa No. RJ maupun No. RM — keputusan user 2026-12-11 (sama dgn nama unduhan). */
    private static function namaFile(object $k, array &$dipakai): string
    {
        $sep = strtoupper(preg_replace('/\s+/', '', (string) $k->vno_sep));
        $dasar = preg_match('/^\d{4}R\d{7}V\d{6}$/', $sep)
            ? $sep
            : (string) $k->waktu_kunjungan;
        $nama = $dasar . '-KRONIS.pdf';
        for ($urutan = 2; isset($dipakai[$nama]); $urutan++) {
            $nama = $dasar . '-' . $urutan . '-KRONIS.pdf';
        }
        $dipakai[$nama] = true;
        return $nama;
    }
}
