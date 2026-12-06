<?php

/*
| Bridging E-Klaim iDRG / INA-CBG. Kode WAJIB membaca lewat config('idrg.*'), bukan env():
| env() di luar config/ bernilai null bila `php artisan config:cache` dijalankan.
*/
return [

    'ws_url' => env('IDRG_WS_URL'),
    'key' => env('IDRG_KEY'),
    'debug' => env('IDRG_DEBUG', false),
    'kode_tarif' => env('IDRG_KODE_TARIF', 'DS'),
    'payor_id' => env('IDRG_PAYOR_ID', '3'),
    'payor_cd' => env('IDRG_PAYOR_CD', 'JKN'),

];
