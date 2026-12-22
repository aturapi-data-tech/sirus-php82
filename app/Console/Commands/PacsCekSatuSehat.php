<?php

namespace App\Console\Commands;

use App\Support\Pacs\StudiService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PacsCekSatuSehat extends Command
{
    protected $signature = 'pacs:cek-satusehat';

    protected $description = 'Periksa apakah gambar yang diterima DICOM Router sudah masuk SATUSEHAT';

    public function handle(StudiService $service): int
    {
        // Lebih dari 7 hari tidak dicek otomatis lagi; petugas masih bisa menekan tombol Cek.
        $studyUidList = DB::table('rstxn_pacs_studis')->where('router_status', 'T')->whereNull('satusehat_date')
            ->where('router_date', '>=', now()->subDays(7))->orderByDesc('router_date')->limit(50)->pluck('study_uid');
        $masuk = 0;
        $gagal = 0;
        foreach ($studyUidList as $studyUid) {
            $hasil = $service->cekSatuSehat($studyUid);
            $masuk += (int) $hasil['masuk'];
            $gagal += (int) $hasil['galat'];
        }
        $this->info("Dicek: {$studyUidList->count()}, masuk SATUSEHAT: {$masuk}, gagal dicek: {$gagal}");

        return $gagal > 0 ? self::FAILURE : self::SUCCESS;
    }
}
