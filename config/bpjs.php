<?php

/*
| Kredensial & alamat layanan BPJS. Kode WAJIB membaca lewat config('bpjs.*'), bukan env():
| env() di luar config/ bernilai null bila `php artisan config:cache` dijalankan.
*/
return [

    // Jalur keluar BPJS lewat forward proxy VPS ter-whitelist (App\Support\Bpjs\BpjsHttp).
    // Saklar BPJS_PROXY_AKTIF bawaan false = langsung (produksi). Sementara hanya dipakai ApotekTrait
    // di branch feat/apotek-online (uji dev BPJS); trait lain menyusul bersama feat/rujukan-antar-rs.
    'proxy_aktif' => filter_var(env('BPJS_PROXY_AKTIF', false), FILTER_VALIDATE_BOOL),
    'proxy_url' => env('BPJS_PROXY_URL'),
    'ip_whitelist' => env('BPJS_IP_WHITELIST'),
    'timeout' => (int) env('BPJS_HTTP_TIMEOUT', 8),
    'connect_timeout' => (int) env('BPJS_HTTP_CONNECT_TIMEOUT', 3),

    // VClaim (SEP, rujukan, surat kontrol, peserta).
    'vclaim' => [
        'url' => env('VCLAIM_URL'),
        'cons_id' => env('VCLAIM_CONS_ID'),
        'secret_key' => env('VCLAIM_SECRET_KEY'),
        'user_key' => env('VCLAIM_USER_KEY'),
    ],

    // Antrean RS (Mobile JKN / taskId).
    'antrian' => [
        'url' => env('ANTRIAN_URL'),
        'cons_id' => env('ANTRIAN_CONS_ID'),
        'secret_key' => env('ANTRIAN_SECRET_KEY'),
        'user_key' => env('ANTRIAN_USER_KEY'),
        'disallow_sameday' => env('ANTRIAN_DISALLOW_SAMEDAY', true),
    ],

    // Aplicares (ketersediaan tempat tidur).
    'aplicares' => [
        'url' => env('APLICARES_URL'),
        'cons_id' => env('APLICARES_CONS_ID'),
        'secret_key' => env('APLICARES_SECRET_KEY'),
        'user_key' => env('APLICARES_USER_KEY'),
        'ppkrs' => env('APLICARES_PPKRS'),
        // Kirim ketersediaan TT otomatis lewat antrean saat kamar pasien RI berubah (PemicuSinkronKamar).
        'sinkron_otomatis' => (bool) env('APLICARES_SINKRON_OTOMATIS', false),
    ],

    // SISRUTE BPJS (vclaim-sisrute-rest) — rujukan kompetensi RJ ke poli RS lain.
    'sisrute' => [
        'url' => env('SISRUTE_URL'),
        'cons_id' => env('SISRUTE_CONS_ID'),
        'secret_key' => env('SISRUTE_SECRET_KEY'),
        'user_key' => env('SISRUTE_USER_KEY'),
        'kdppk' => env('SISRUTE_KDPPK'),
        // Lewat proxy VPS yang IP-nya terdaftar di BPJS. Sementara hanya SISRUTE yang membaca setelan ini.
        'proxy_aktif' => filter_var(env('BPJS_PROXY_AKTIF', false), FILTER_VALIDATE_BOOL),
        'proxy_url' => env('BPJS_PROXY_URL'),
    ],

    // i-Care JKN (riwayat pelayanan peserta).
    'icare' => [
        'url' => env('ICARE_URL'),
        'cons_id' => env('ICARE_CONS_ID'),
        'secret_key' => env('ICARE_SECRET_KEY'),
        'user_key' => env('ICARE_USER_KEY'),
    ],

    // Apotek Online (apotek-rest: klaim obat PRB / kronis / kemoterapi). Cons-id apotek bisa didaftarkan
    // TERPISAH dari VClaim. kdppk = kode faskes apotek BPJS (referensi setting, daftar resep).
    'apotek' => [
        'url' => env('APOTEK_URL'),
        'cons_id' => env('APOTEK_CONS_ID'),
        'secret_key' => env('APOTEK_SECRET_KEY'),
        'user_key' => env('APOTEK_USER_KEY'),
        'kdppk' => env('APOTEK_KDPPK'),
    ],

];
