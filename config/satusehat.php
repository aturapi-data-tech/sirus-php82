<?php

/*
| Koneksi SATUSEHAT (Kemkes). Kode WAJIB membaca lewat config('satusehat.*'), bukan env():
| env() di luar config/ bernilai null bila `php artisan config:cache` dijalankan.
*/
return [

    'auth_url' => env('SATUSEHAT_AUTH_URL'),
    'base_url' => env('SATUSEHAT_BASE_URL'),
    'client_id' => env('SATUSEHAT_CLIENT_ID'),
    'secret_id' => env('SATUSEHAT_SECRET_ID'),
    'organization_id' => env('SATUSEHAT_ORGANIZATION_ID'),
    'organization_name' => env('SATUSEHAT_ORGANIZATION_NAME'),
    'igd_location_id' => env('SATUSEHAT_IGD_LOCATION_ID'),
    // Rekam Medis Nasional (SSRME).
    'ssrme_url' => env('SATUSEHAT_SSRME_URL', ''),

    // Pengiriman OTOMATIS lewat antrean (Redis + Horizon), per langkah. Bawaan MATI:
    // mati = pengiriman hanya lewat tombol di modal, persis seperti sebelum ada antrean.
    // Diatur dari Sistem → Pengaturan Integrasi; worker membaca ulang tiap job (tanpa restart).
    'otomatis' => [
        'encounter_rj' => (bool) env('SATUSEHAT_OTOMATIS_ENCOUNTER_RJ', false),
    ],
    // Koneksi antrean untuk job SATUSEHAT — sengaja tidak ikut QUEUE_CONNECTION (lokal = sync:
    // job sync berjalan di dalam klik petugas dan membekukan layar saat SATUSEHAT lambat).
    'antrean_koneksi' => env('SATUSEHAT_QUEUE_CONNECTION', 'redis'),

];
