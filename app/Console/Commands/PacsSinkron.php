<?php

namespace App\Console\Commands;

use App\Support\Pacs\StudiService;
use Illuminate\Console\Command;
use Throwable;

class PacsSinkron extends Command
{
    protected $signature = 'pacs:sinkron';

    protected $description = 'Sinkronkan daftar studi dari Orthanc ke Oracle';

    public function handle(StudiService $service): int
    {
        try {
            $hasil = $service->sinkron();
        } catch (Throwable $e) {
            $this->error('Sinkron gagal: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->info("Studi baru: {$hasil['baru']}, diperbarui: {$hasil['diperbarui']}");

        return self::SUCCESS;
    }
}
