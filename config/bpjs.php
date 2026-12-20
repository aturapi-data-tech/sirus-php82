<?php

/*
|--------------------------------------------------------------------------
| BPJS Kesehatan — jalur keluar (egress) untuk SEMUA panggilan API BPJS
|--------------------------------------------------------------------------
| Kebijakan BPJS (Formulir Pengajuan Akses Bridging SIM, Sep 2026): API hanya
| melayani permintaan dari IP publik yang di-whitelist. IP yang didaftarkan
| adalah IP VPS (bukan IP kantor RS), sehingga seluruh lalu lintas ke BPJS
| dari aplikasi ini harus KELUAR lewat VPS itu — lewat forward proxy (Squid).
|
| Dipakai oleh App\Support\Bpjs\BpjsHttp — satu-satunya pembuat PendingRequest
| untuk trait VClaim, Antrean, Aplicares, iCare, SISRUTE, dan Apotek Online.
| SATUSEHAT dan layanan lain TIDAK lewat sini.
|
| Semua nilai dari .env agar tiap lingkungan (dev/prod) mengatur sendiri.
|
| Kredensial (per layanan di bawah) & alamat layanan BPJS. Kode WAJIB membaca lewat config('bpjs.*'), bukan env():
| env() di luar config/ bernilai null bila `php artisan config:cache` dijalankan.
*/
return [
    // SAKLAR: true = panggilan BPJS keluar lewat proxy_url; false (bawaan) = langsung seperti sebelum
    // ada kebijakan whitelist. Dibuat terpisah dari URL supaya produksi bisa menyimpan URL proxy sejak
    // awal tanpa memakainya, lalu dinyalakan dengan satu baris saat BPJS mulai menegakkan whitelist.
    'proxy_aktif' => filter_var(env('BPJS_PROXY_AKTIF', false), FILTER_VALIDATE_BOOL),

    // URL forward proxy, mis. http://user:pass@38.103.170.232:3128 . Dipakai hanya bila proxy_aktif = true.
    'proxy_url' => env('BPJS_PROXY_URL'),

    // IP publik yang didaftarkan ke BPJS — dipakai `php artisan bpjs:cek-proxy` untuk
    // memastikan IP keluar benar-benar IP itu.
    'ip_whitelist' => env('BPJS_IP_WHITELIST'),

    // Batas waktu panggilan BPJS (detik). Panggilan sinkron tanpa batas = layar membeku
    // saat BPJS gangguan; jangan dinaikkan tanpa alasan.
    'timeout' => (int) env('BPJS_HTTP_TIMEOUT', 8),
    'connect_timeout' => (int) env('BPJS_HTTP_CONNECT_TIMEOUT', 3),

    // Layanan penunjuk IP publik untuk bpjs:cek-proxy.
    'ip_echo_url' => env('BPJS_IP_ECHO_URL', 'https://api.ipify.org?format=json'),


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
