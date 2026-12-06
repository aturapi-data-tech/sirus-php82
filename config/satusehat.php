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

];
