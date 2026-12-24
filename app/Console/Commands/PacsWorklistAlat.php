<?php

namespace App\Console\Commands;

use App\Support\Pacs\WorklistAlat;
use Illuminate\Console\Command;
use Throwable;

class PacsWorklistAlat extends Command
{
    protected $signature = 'pacs:worklist-alat';

    protected $description = 'Samakan worklist di Orthanc (layar alat rontgen/USG) dengan order yang belum difoto';

    public function handle(WorklistAlat $worklistAlat): int
    {
        try {
            $hasil = $worklistAlat->sinkron();
        } catch (Throwable $e) {
            $this->error('Worklist alat gagal: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->info("Tampil di alat: {$hasil['tampil']}, ditulis: {$hasil['ditulis']}, dihapus: {$hasil['dihapus']}");

        return self::SUCCESS;
    }
}
