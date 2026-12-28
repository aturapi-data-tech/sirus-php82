<?php

namespace App\Console\Commands;

use App\Support\Pacs\BerkasAlat;
use Illuminate\Console\Command;
use Throwable;

class PacsAmbilFtp extends Command
{
    protected $signature = 'pacs:ambil-ftp';

    protected $description = 'Ambil PDF alat tanpa DICOM dari server FTP, bungkus menjadi DICOM, simpan ke Orthanc';

    public function handle(BerkasAlat $berkasAlat): int
    {
        try {
            $hasil = $berkasAlat->jalankan();
        } catch (Throwable $e) {
            report($e);
            $this->error('Ambil PDF alat gagal: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->info("Masuk PACS: {$hasil['cocok']}, belum cocok: {$hasil['belumCocok']}, tertunda: {$hasil['tertunda']}");

        return self::SUCCESS;
    }
}
