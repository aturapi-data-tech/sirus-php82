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

    // Kirim OTOMATIS lewat antrean Redis + Horizon — SATU saklar untuk semua langkah. Diatur di Sistem > Pengaturan
    // Integrasi > SATUSEHAT; .env SATUSEHAT_QUEUE_REDIS hanya cadangan sebelum grup itu disimpan.
    // true  = pemicu (mis. TaskId4 RJ) menaruh surat ke Redis, worker Horizon yang mengirim.
    // false = tidak ada antrean sama sekali (tak mencoba konek Redis); semua kirim lewat tombol manual di modal.
    // Bawaan false: server tanpa Redis tetap aman. Diubah dari layar = langsung berlaku. Diubah di .env =
    // config:clear (bila di-cache) + horizon:terminate.
    // Job selalu lewat koneksi `redis` (config/queue.php), sengaja tidak ikut QUEUE_CONNECTION (lokal = sync →
    // kirim jalan di dalam klik petugas dan membekukan layar).
    'antrean_redis' => (bool) env('SATUSEHAT_QUEUE_REDIS', false),

    // Organization BPJS Kesehatan di SATUSEHAT (payor Coverage). Bawaan = id di staging; id production belum dipastikan.
    'organisasi_bpjs' => env('SATUSEHAT_ORGANISASI_BPJS', '100071505'),

    // Modul Playbook yang masih "hanya tersedia di Environment Sandbox": langkahnya ditutup di luar staging
    // (App\Services\SatuSehat\Kirim\ModulSandbox). Kemenkes membukanya di production → HAPUS entrinya.
    'modul_sandbox' => [
        'klaim' => [
            'label' => 'Klaim BPJS Kesehatan',
            'dicek' => '21/12/2026',
            'langkah' => ['kepesertaan'],
        ],
    ],

];
