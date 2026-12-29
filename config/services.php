<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // Portal DINKES Tulungagung (kirim kunjungan RJ).
    'dinkes_tulungagung' => [
        'url' => env('DINKESTULUNGAGUNG_URL'),
        'xusername' => env('DINKESTULUNGAGUNG_XUSERNAME'),
        'xpassword' => env('DINKESTULUNGAGUNG_XPASSWORD'),
    ],

    // PACS Orthanc (ImagingStudy radiologi).
    'orthanc' => [
        'url' => env('ORTHANC_URL', 'http://localhost:8042'),
        'user' => env('ORTHANC_USER', 'sirus'),
        'password' => env('ORTHANC_PASSWORD', ''),
        // Server viewer OHIF di luar Orthanc (berkas viewer saja, data tetap dari url di atas). Kosong = OHIF bawaan Orthanc.
        'ohif_url' => env('ORTHANC_OHIF_URL'),
        // Worklist di layar alat (App\Support\Pacs\WorklistAlat). Butuh plugin worklist aktif di Orthanc.
        // Alat tujuannya (AE Title, modalitas, lokasi) di Master Alat PACS (App\Support\Pacs\AlatPacs).
        'worklist_aktif' => (bool) env('ORTHANC_WORKLIST_AKTIF', false),
    ],

    // Server FTP penampung PDF alat tanpa DICOM (App\Support\Pacs\BerkasAlat). Folder tiap alat di Master Alat PACS.
    'ftp_alat' => [
        'host' => env('FTP_ALAT_HOST', ''),
        'port' => (int) env('FTP_ALAT_PORT', 21),
        'user' => env('FTP_ALAT_USER', ''),
        'password' => env('FTP_ALAT_PASSWORD', ''),
        'folder' => env('FTP_ALAT_FOLDER', '/'),
        'aktif' => (bool) env('FTP_ALAT_AKTIF', false),
    ],

    // DICOM Router SATUSEHAT: nama node-nya di DicomModalities Orthanc. Orthanc yang mengirim, bukan SIRUS.
    'dicom_router' => [
        'modality' => env('DICOM_ROUTER_MODALITY', 'satusehat-router'),
        'timeout' => (int) env('DICOM_ROUTER_TIMEOUT', 300),
    ],

    // Host API Mobile JKN (tanpa http:// dan port), mis. apijkn.rsimadinah.id.
    // Kosong = route API Mobile JKN tidak dimuat.
    'mobile_jkn' => [
        'host' => env('MOBILE_JKN_HOST'),
        // Rahasia JWT /auth Mobile JKN. Kosong = kunci lama di kode (sementara, untuk migrasi).
        'jwt_secret' => env('MOBILE_JKN_JWT_SECRET'),
    ],

    // API SIAP (penggajian) — baca saja; aktif hanya bila jwt_secret terisi (≥ 32 karakter).
    'siap' => [
        // Host khusus API SIAP (tanpa http:// dan port). Kosong = /api/siap dilayani di host SIRUS biasa
        // (tetap ditolak di host Mobile JKN). Diisi = hanya host ini; halaman web SIRUS ditutup di host itu.
        'host' => env('SIAP_API_HOST'),
        // Akun API = user di tabel users SIRUS dengan role ini (dibuat lewat `php artisan siap-api:akun`).
        'role' => env('SIAP_API_ROLE', 'Api Siap'),
        'jwt_secret' => env('SIAP_API_JWT_SECRET'),
        'token_ttl' => (int) env('SIAP_API_TOKEN_TTL', 3600),
        'ip_whitelist' => env('SIAP_API_IP_WHITELIST', ''),
    ],

    // API SIKEU (aplikasi keuangan: cutoff & pembanding versi jurnal) — baca saja; aktif hanya bila jwt_secret terisi (≥ 32 karakter).
    // SIKEU_API_HOST terisi → hanya di host itu (pola SIAP); kosong → host SIRUS biasa (ditolak di host Mobile JKN).
    'sikeu' => [
        // Host khusus API SIKEU (tanpa http:// dan port). Kosong = /api/sikeu dilayani di host SIRUS biasa
        'host' => env('SIKEU_API_HOST'),
        // Akun API = user di tabel users SIRUS dengan role ini (dibuat lewat `php artisan sikeu-api:akun`).
        'role' => env('SIKEU_API_ROLE', 'Api Sikeu'),
        'jwt_secret' => env('SIKEU_API_JWT_SECRET'),
        'token_ttl' => (int) env('SIKEU_API_TOKEN_TTL', 3600),
        'ip_whitelist' => env('SIKEU_API_IP_WHITELIST', ''),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
