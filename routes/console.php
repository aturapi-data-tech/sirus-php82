<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Daftar Studi PACS ikut isi Orthanc. Butuh cron `php artisan schedule:run`; tanpa cron pakai tombol Sinkron di layar.
Schedule::command('pacs:sinkron')->everyFiveMinutes()->withoutOverlapping()->when(fn() => filled(config('services.orthanc.password')));
// Order yang belum difoto → layar alat rontgen/USG. Saklarnya di Pengaturan Integrasi > PACS Orthanc.
Schedule::command('pacs:worklist-alat')->everyMinute()->withoutOverlapping(5)->when(fn() => App\Support\Pacs\WorklistAlat::aktif() && filled(config('services.orthanc.password')));
// PDF alat tanpa DICOM (EKG, ...) dari server FTP → Orthanc. Saklarnya di Pengaturan Integrasi > FTP Alat.
Schedule::command('pacs:ambil-ftp')->everyMinute()->withoutOverlapping(10)->when(fn() => App\Support\Pacs\BerkasAlat::aktif() && filled(config('services.orthanc.password')));
Schedule::command('pacs:cek-satusehat')->everyFiveMinutes()->withoutOverlapping()->when(fn() => filled(config('services.orthanc.password')) && filled(config('satusehat.client_id')));
