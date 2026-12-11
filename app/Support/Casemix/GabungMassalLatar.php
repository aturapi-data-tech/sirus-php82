<?php

namespace App\Support\Casemix;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * MESIN GABUNG BERKAS MASSAL (satu bulan) — dipakai bersama:
 *   GabungKronisRjMassal (berkas kronis RJ) dan GabungBpjsRjMassal / GabungBpjsUgdMassal / GabungBpjsRiMassal (berkas BPJS).
 *
 * Dijalankan sebagai PROSES LATAR (php artisan casemix:gabung-berkas-*), BUKAN di request web:
 * tidak menahan slot Apache/PHP yang melayani pengguna lain. Proses dijalankan dengan prioritas
 * rendah (nice 19 + ionice idle) dan jeda setelah tiap kunjungan yang digabung supaya CPU, disk,
 * dan SMB tetap longgar. Satu proses sekaligus untuk seluruh RS, apa pun jenisnya.
 *
 * Hasil per bulan di storage/app/private/<folder jenis>/<yyyymm>/:
 *   pdf/<nama>.pdf  — satu PDF per kunjungan (dihapus sesudah masuk ZIP)
 *   daftar.csv      — semua kunjungan + jumlah berkas + keterangan (yang kosong ikut tercatat)
 *   <nama>.zip      — pdf/ + daftar.csv, untuk diunduh (tanpa kompresi: PDF sudah terkompresi)
 *   status.json     — progres, dibaca tab Casemix
 * Menjalankan ulang jenis + bulan yang sama menimpa hasil sebelumnya.
 */
final class GabungMassalLatar
{
    /** Jenis gabung → folder hasil dan nama untuk pesan. */
    private const JENIS = [
        'kronis-rj' => ['folder' => 'casemix/gabung-kronis-rj', 'nama' => 'Kronis RJ'],
        'bpjs-rj' => ['folder' => 'casemix/gabung-bpjs-rj', 'nama' => 'BPJS RJ'],
        'bpjs-ugd' => ['folder' => 'casemix/gabung-bpjs-ugd', 'nama' => 'BPJS UGD'],
        'bpjs-ri' => ['folder' => 'casemix/gabung-bpjs-ri', 'nama' => 'BPJS RI'],
    ];

    /** Jeda setelah tiap kunjungan yang digabung (mikrodetik) — memberi ruang layanan lain. */
    private const JEDA_US = 200_000;

    /** Ruang disk yang WAJIB tersisa untuk layanan lain (byte). Kurang dari ini → proses berhenti. */
    private const CADANGAN_DISK = 2 * 1024 * 1024 * 1024;

    /** mm/yyyy → yyyymm; null bila format salah. */
    public static function kodePeriode(string $bulan): ?string
    {
        if (!preg_match('#^(0[1-9]|1[0-2])/(\d{4})$#', trim($bulan), $cocok)) {
            return null;
        }
        return $cocok[2] . $cocok[1];
    }

    public static function folderRel(string $jenis, string $periode): string
    {
        $folder = self::JENIS[$jenis]['folder'] ?? throw new \InvalidArgumentException("Jenis gabung tidak dikenal: {$jenis}");
        return $folder . '/' . $periode;
    }

    public static function status(string $jenis, string $periode): ?array
    {
        $path = self::folderRel($jenis, $periode) . '/status.json';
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

    /** Path ZIP (relatif disk local) yang siap diunduh, null bila belum selesai / filenya tidak ada. */
    public static function zipSiapUnduh(string $jenis, string $periode): ?string
    {
        $status = self::status($jenis, $periode);
        if (($status['status'] ?? '') !== 'selesai' || empty($status['zip'])) {
            return null;
        }
        $path = self::folderRel($jenis, $periode) . '/' . basename($status['zip']);
        return Storage::disk('local')->exists($path) ? $path : null;
    }

    /** Keterangan proses yang sedang berjalan (jenis apa pun), null bila tidak ada. */
    private static function sedangBerjalan(): ?string
    {
        foreach (self::JENIS as $jenis => $info) {
            foreach (Storage::disk('local')->directories($info['folder']) as $folder) {
                $periode = basename($folder);
                if ((self::status($jenis, $periode)['status'] ?? '') === 'berjalan') {
                    return $info['nama'] . ' ' . substr($periode, 4, 2) . '/' . substr($periode, 0, 4);
                }
            }
        }
        return null;
    }

    private static function prosesHidup(int $pid): bool
    {
        return $pid > 0 && file_exists('/proc/' . $pid);
    }

    /**
     * Jalankan perintah artisan di latar (lepas dari request web).
     *
     * @param  string   $perintah nama perintah artisan
     * @param  string[] $argumen  argumen mentah (di-escape di sini)
     * @param  array    $catatan  isian status.json yang khas pemanggil (saringan, oleh, …)
     * @return string|null pesan error, null bila berhasil dimulai
     */
    public static function mulai(string $jenis, string $bulan, string $perintah, array $argumen, array $catatan): ?string
    {
        $periode = self::kodePeriode($bulan);
        if (!$periode) {
            return 'Bulan harus berformat mm/yyyy.';
        }
        if ($berjalan = self::sedangBerjalan()) {
            return 'Masih ada proses gabung berjalan (' . $berjalan . '). Tunggu selesai dulu.';
        }

        // Status awal ditulis di sini supaya tombol langsung terkunci walau proses belum sempat start.
        self::tulisStatus($jenis, $periode, self::statusAwal($bulan, $catatan, 0, 'Menyiapkan…') + ['dipicu' => time()]);

        $php = (new PhpExecutableFinder())->find(false) ?: 'php';
        $artisan = escapeshellarg(base_path('artisan'));
        $log = escapeshellarg(Storage::disk('local')->path(self::folderRel($jenis, $periode) . '/proses.log'));
        $argumenAman = implode(' ', array_map('escapeshellarg', $argumen));
        $nice = is_executable('/usr/bin/ionice') ? 'nice -n 19 ionice -c3' : 'nice -n 19';

        // nohup + setsid: lepas dari proses Apache/PHP-FPM; `echo $!` = pid php (setsid/nice/ionice exec berantai).
        $cmd = "nohup setsid {$nice} " . escapeshellarg($php) . " {$artisan} {$perintah} {$argumenAman} > {$log} 2>&1 < /dev/null & echo $!";
        $proses = Process::fromShellCommandline($cmd, base_path());
        $proses->setTimeout(10);
        $proses->run();

        if (!$proses->isSuccessful()) {
            self::tulisStatus($jenis, $periode, ['status' => 'gagal', 'pesan' => 'Gagal memulai proses: ' . trim($proses->getErrorOutput())] + self::status($jenis, $periode));
            return 'Gagal memulai proses latar.';
        }

        // Catat pid segera (kalau proses belum menulis status sendiri) — penanda proses hidup & kunci.
        $pid = (int) trim($proses->getOutput());
        $status = self::status($jenis, $periode);
        if ($pid > 0 && $status && (int) ($status['pid'] ?? 0) === 0) {
            $status['pid'] = $pid;
            self::tulisStatus($jenis, $periode, $status);
        }
        return null;
    }

    private static function statusAwal(string $bulan, array $catatan, int $pid, string $pesan): array
    {
        return [
            'status' => 'berjalan', 'pid' => $pid, 'bulan' => $bulan,
            'mulai' => Carbon::now()->format('d/m/Y H:i:s'), 'selesai' => null,
            'total' => 0, 'diproses' => 0, 'adaBerkas' => 0, 'kosong' => 0, 'pesan' => $pesan, 'zip' => null,
        ] + $catatan;
    }

    private static function tulisStatus(string $jenis, string $periode, array $status): void
    {
        Storage::disk('local')->put(self::folderRel($jenis, $periode) . '/status.json', json_encode($status, JSON_PRETTY_PRINT));
    }

    /**
     * Kerja utamanya — dipanggil dari artisan command (proses latar).
     *
     * @param  callable(): Collection        $ambilKunjungan daftar kunjungan; tiap row wajib punya vno_sep & waktu_kunjungan
     * @param  callable(object): iterable    $ambilBerkas    nama-nama berkas satu kunjungan, urut sesuai halaman
     * @param  array<string, callable>       $kolomDaftar    judul kolom daftar.csv => pengambil nilainya dari row
     */
    public static function jalankan(
        string $jenis,
        string $bulan,
        array $catatan,
        callable $ambilKunjungan,
        callable $ambilBerkas,
        array $kolomDaftar,
        string $akhiranPdf,
        string $pesanTanpaBerkas,
        string $namaZip,
        ?callable $lapor = null,
    ): array {
        $periode = self::kodePeriode($bulan) ?? throw new \InvalidArgumentException('Bulan harus mm/yyyy.');
        $disk = Storage::disk('local');
        $folderRel = self::folderRel($jenis, $periode);
        $pdfRel = $folderRel . '/pdf';
        $tmpRel = $folderRel . '/tmp';

        // Hasil lama dibuang (kecuali status & log proses ini).
        $disk->deleteDirectory($pdfRel);
        $disk->deleteDirectory($tmpRel);
        foreach ($disk->files($folderRel) as $file) {
            if (str_ends_with($file, '.zip') || str_ends_with($file, '.csv')) {
                $disk->delete($file);
            }
        }
        $disk->makeDirectory($pdfRel);
        $disk->makeDirectory($tmpRel);

        $status = self::statusAwal($bulan, $catatan, getmypid(), 'Membaca daftar kunjungan…');
        self::tulisStatus($jenis, $periode, $status);

        try {
            $rows = $ambilKunjungan();

            $status['total'] = $rows->count();
            $status['pesan'] = 'Menggabungkan berkas…';
            self::tulisStatus($jenis, $periode, $status);

            $csv = fopen($disk->path($folderRel . '/daftar.csv'), 'w');
            fwrite($csv, "\xEF\xBB\xBF");
            fputcsv($csv, ['No', ...array_keys($kolomDaftar), 'Nama File', 'Jumlah Berkas', 'Keterangan'], ';');

            $namaDipakai = [];
            $ukuranPdf = 0;
            $tmpDir = $disk->path($tmpRel);

            foreach ($rows as $index => $row) {
                $sumber = [];
                $hilang = 0;
                $terdaftar = 0;
                foreach ($ambilBerkas($row) as $file) {
                    $terdaftar++;
                    $path = self::lokasiBerkas((string) $file);
                    $path ? $sumber[] = $path : $hilang++;
                }

                $namaFile = '';
                $jumlah = 0;
                $keterangan = [];
                if ($terdaftar === 0) {
                    $keterangan[] = $pesanTanpaBerkas;
                } else {
                    $namaFile = self::namaFile($row, $akhiranPdf, $namaDipakai);
                    $pathPdf = $disk->path($pdfRel . '/' . $namaFile);
                    try {
                        $jumlah = GabungPdf::keFile($sumber, $pathPdf, $tmpDir);
                    } catch (\Throwable $e) {
                        $keterangan[] = 'Gagal gabung: ' . $e->getMessage();
                        @unlink($pathPdf); // sisa hasil rusak jangan ikut ke ZIP
                    }
                    if ($jumlah === 0) {
                        $namaFile = '';
                    } else {
                        $ukuranPdf += (int) filesize($pathPdf);
                        self::pastikanRuangDisk($disk->path($folderRel), $ukuranPdf);
                    }
                    if ($hilang > 0) {
                        $keterangan[] = $hilang . ' file tidak ditemukan di server';
                    }
                }

                $jumlah > 0 ? $status['adaBerkas']++ : $status['kosong']++;
                fputcsv($csv, [
                    $index + 1,
                    ...array_map(fn(callable $ambilNilai) => $ambilNilai($row), array_values($kolomDaftar)),
                    $namaFile, $jumlah, implode('; ', $keterangan) ?: 'OK',
                ], ';');

                $status['diproses'] = $index + 1;
                // Tulis status tiap 10 kunjungan (tidak tiap row) — cukup untuk progres di layar.
                if (($index + 1) % 10 === 0) {
                    self::tulisStatus($jenis, $periode, $status);
                }
                if ($lapor) {
                    $lapor($status);
                }
                // Jeda hanya setelah kunjungan yang benar-benar dibaca/digabung (tanpa berkas cuma 1 query ringan).
                if (!empty($sumber)) {
                    usleep(self::JEDA_US);
                }
            }
            fclose($csv);

            $status['pesan'] = 'Membuat ZIP…';
            self::tulisStatus($jenis, $periode, $status);

            $zip = new \ZipArchive();
            if ($zip->open($disk->path($folderRel . '/' . $namaZip), \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Gagal membuat ZIP.');
            }
            $zip->addFile($disk->path($folderRel . '/daftar.csv'), 'daftar.csv');
            foreach ($disk->files($pdfRel) as $file) {
                $nama = 'pdf/' . basename($file);
                $zip->addFile($disk->path($file), $nama);
                $zip->setCompressionName($nama, \ZipArchive::CM_STORE);
            }
            if ($zip->close() !== true) {
                throw new \RuntimeException('Gagal menulis ZIP ke disk.');
            }

            // PDF satuan sudah masuk ZIP — hapus supaya disk tidak dobel.
            $disk->deleteDirectory($pdfRel);
            $disk->deleteDirectory($tmpRel);

            $status['status'] = 'selesai';
            $status['zip'] = $namaZip;
            $status['ukuran'] = filesize($disk->path($folderRel . '/' . $namaZip));
            $status['selesai'] = Carbon::now()->format('d/m/Y H:i:s');
            $status['pesan'] = 'Selesai.';
            self::tulisStatus($jenis, $periode, $status);
        } catch (\Throwable $e) {
            // Buang hasil setengah jadi dulu — kalau gagalnya karena disk penuh, ruangnya langsung kembali.
            $disk->deleteDirectory($pdfRel);
            $disk->deleteDirectory($tmpRel);
            $disk->delete($folderRel . '/' . $namaZip);

            $status['status'] = 'gagal';
            $status['selesai'] = Carbon::now()->format('d/m/Y H:i:s');
            $status['pesan'] = 'Gagal: ' . $e->getMessage();
            self::tulisStatus($jenis, $periode, $status);
            throw $e;
        }

        return $status;
    }

    /** ZIP butuh ruang sebesar semua PDF yang sudah dibuat, ditambah cadangan untuk layanan lain. */
    private static function pastikanRuangDisk(string $folder, int $ukuranPdf): void
    {
        $sisa = @disk_free_space($folder);
        if ($sisa !== false && $sisa < $ukuranPdf + self::CADANGAN_DISK) {
            throw new \RuntimeException('Ruang disk server tidak cukup (sisa ' . round($sisa / 1024 ** 3, 1) . ' GB). Proses dihentikan supaya layanan lain aman.');
        }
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

    /** <No SEP><akhiran>.pdf; SEP tak sah (mis. 'ITER 1X') → <waktu kunjungan ddmmyyyyhh24miss><akhiran>.pdf.
     *  Nama kembar diberi -2, -3, … Tanpa nomor transaksi maupun No. RM — keputusan user 2026-12-11 (sama dgn nama unduhan). */
    private static function namaFile(object $row, string $akhiran, array &$dipakai): string
    {
        $sep = strtoupper(preg_replace('/\s+/', '', (string) $row->vno_sep));
        $dasar = preg_match('/^\d{4}R\d{7}V\d{6}$/', $sep)
            ? $sep
            : (string) $row->waktu_kunjungan;
        $nama = $dasar . $akhiran . '.pdf';
        for ($urutan = 2; isset($dipakai[$nama]); $urutan++) {
            $nama = $dasar . '-' . $urutan . $akhiran . '.pdf';
        }
        $dipakai[$nama] = true;
        return $nama;
    }
}
