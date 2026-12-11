<?php

namespace App\Console\Commands;

use App\Support\Casemix\GabungBpjsRiMassal;
use App\Support\Casemix\GabungBpjsRjMassal;
use App\Support\Casemix\GabungBpjsUgdMassal;
use Illuminate\Console\Command;

/**
 * Gabung berkas BPJS RJ/UGD/RI satu bulan → satu PDF per kunjungan + daftar.csv, dikemas ZIP.
 * Biasanya dijalankan otomatis dari tab Casemix Rawat Jalan / UGD / Rawat Inap (proses latar, prioritas
 * rendah); bisa juga manual dari terminal server, mis.:
 *   nice -n 19 php artisan casemix:gabung-berkas-bpjs ri 06/2026 --status=P
 */
class GabungBerkasBpjs extends Command
{
    protected $signature = 'casemix:gabung-berkas-bpjs
        {layanan : rj | ugd | ri}
        {bulan : Bulan kunjungan (RI = bulan pulang), format mm/yyyy}
        {--klaim=BPJS : BPJS | UMUM | kosong = semua}
        {--status= : rj_status / ri_status (L = Selesai, RI P = Pulang), kosong = semua}
        {--oleh=terminal : Nama pemicu, untuk catatan}';

    protected $description = 'Gabung berkas BPJS RJ/UGD/RI satu bulan (1 PDF per kunjungan) ke ZIP — proses latar';

    public function handle(): int
    {
        @ini_set('memory_limit', '512M');
        set_time_limit(0);

        $penggabung = match (strtolower((string) $this->argument('layanan'))) {
            'rj' => GabungBpjsRjMassal::class,
            'ugd' => GabungBpjsUgdMassal::class,
            'ri' => GabungBpjsRiMassal::class,
            default => null,
        };
        if ($penggabung === null) {
            $this->error('Layanan harus rj, ugd, atau ri.');
            return self::FAILURE;
        }
        $klaim = strtoupper((string) $this->option('klaim'));
        if (!in_array($klaim, ['', 'BPJS', 'UMUM'], true)) {
            $this->error('--klaim harus BPJS, UMUM, atau kosong.');
            return self::FAILURE;
        }

        try {
            $hasil = $penggabung::jalankan(
                (string) $this->argument('bulan'),
                $klaim,
                (string) $this->option('status'),
                (string) $this->option('oleh'),
                fn(array $status) => $status['diproses'] % 100 === 0 ? $this->line("{$status['diproses']}/{$status['total']}") : null,
            );
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->info("Selesai: {$hasil['total']} kunjungan, {$hasil['adaBerkas']} ada berkas, {$hasil['kosong']} kosong → {$hasil['zip']}");
        return self::SUCCESS;
    }
}
