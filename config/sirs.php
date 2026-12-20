<?php

/*
| SIRS Online Kemenkes. Kode WAJIB membaca lewat config('sirs.*'), bukan env():
| env() di luar config/ bernilai null bila `php artisan config:cache` dijalankan.
*/
return [

    'url' => env('SIRS_URL'),
    'rs_id' => env('SIRS_RS_ID'),
    'pass' => env('SIRS_PASS'),
    // Kirim tempat tidur otomatis lewat antrean saat kamar pasien RI berubah (PemicuSinkronKamar).
    'sinkron_otomatis' => (bool) env('SIRS_SINKRON_OTOMATIS', false),

];
