<?php

namespace App\Console\Commands;

use App\Support\Casemix\GabungKronisRjMassal;
use Illuminate\Console\Command;

/**
 * Gabung berkas kronis RJ satu bulan → satu PDF per kunjungan + daftar.csv, dikemas ZIP.
 * Biasanya dijalankan otomatis dari tab Casemix "Obat Kronis Rawat Jalan" (proses latar, prioritas rendah);
 * bisa juga manual dari terminal server, mis.:
 *   nice -n 19 php artisan casemix:gabung-berkas-kronis-rj 06/2026
 */
class GabungBerkasKronisRj extends Command
{
    protected $signature = 'casemix:gabung-berkas-kronis-rj
        {bulan : Bulan kunjungan, format mm/yyyy}
        {--model= : BARU | LAMA | kosong = semua}
        {--status=L : rj_status (L = Selesai), kosong = semua}
        {--oleh=terminal : Nama pemicu, untuk catatan}';

    protected $description = 'Gabung berkas kronis Rawat Jalan satu bulan (1 PDF per kunjungan) ke ZIP — proses latar';

    public function handle(): int
    {
        @ini_set('memory_limit', '512M');
        set_time_limit(0);

        $model = strtoupper((string) $this->option('model'));
        if (!in_array($model, ['', 'BARU', 'LAMA'], true)) {
            $this->error('--model harus BARU, LAMA, atau kosong.');
            return self::FAILURE;
        }

        try {
            $hasil = GabungKronisRjMassal::jalankan(
                (string) $this->argument('bulan'),
                $model,
                (string) $this->option('status'),
                (string) $this->option('oleh'),
                fn(array $s) => $s['diproses'] % 100 === 0 ? $this->line("{$s['diproses']}/{$s['total']}") : null,
            );
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->info("Selesai: {$hasil['total']} kunjungan, {$hasil['adaBerkas']} ada berkas, {$hasil['kosong']} kosong → {$hasil['zip']}");
        return self::SUCCESS;
    }
}
