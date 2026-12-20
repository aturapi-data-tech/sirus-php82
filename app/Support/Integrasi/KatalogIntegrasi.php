<?php

namespace App\Support\Integrasi;

/**
 * KATALOG PENGATURAN INTEGRASI — daftar kunci config yang BOLEH diatur dari layar Sistem → Pengaturan Integrasi
 * (tabel RSMST_INTEGRASIS, menimpa .env). Kunci di luar katalog ditolak, jadi layar tak bisa dipakai mengubah
 * config lain (APP_KEY, koneksi DB SIRUS, dll.). Pola sama dengan SIKLIK (SKMST_INTEGRASIS).
 *
 * Menambah aplikasi luar baru: tambah grup di sini. Kunci = kunci config() yang SUDAH dibaca kodenya lewat
 * config() — bukan env() (nilai tabel tak terbaca oleh env()). Nama env hanya keterangan "dari .env" dan
 * sumber perintah integrasi:impor-env.
 *
 * SENGAJA TIDAK di sini: API SIKEU / SIAP / Mobile JKN (services.*) — host & secret-nya menentukan rute yang
 * didaftarkan di bootstrap/app.php, dan rute itu bisa di-cache (route:cache); tetap di .env.
 *
 * Tipe: teks | url | angka | bool | rahasia (terenkripsi, tak pernah dikirim ke browser).
 */
final class KatalogIntegrasi
{
    /**
     * @return array<string, array{judul: string, ket: string, tes?: string, lupakanCache?: array<int, string>, kolom: array<string, array{label: string, env: string, tipe: string, ket?: string}>}>
     */
    public static function grup(): array
    {
        $bpjs = fn (string $awal, string $env) => [
            "{$awal}.url" => ['label' => 'Base URL', 'env' => "{$env}_URL", 'tipe' => 'url'],
            "{$awal}.cons_id" => ['label' => 'Cons ID', 'env' => "{$env}_CONS_ID", 'tipe' => 'teks'],
            "{$awal}.secret_key" => ['label' => 'Secret Key', 'env' => "{$env}_SECRET_KEY", 'tipe' => 'rahasia'],
            "{$awal}.user_key" => ['label' => 'User Key', 'env' => "{$env}_USER_KEY", 'tipe' => 'rahasia'],
        ];

        return [
            'vclaim' => [
                'judul' => 'BPJS VClaim',
                'ket' => 'SEP, rujukan, surat kontrol, cek peserta.',
                'kolom' => $bpjs('bpjs.vclaim', 'VCLAIM'),
            ],
            'antrian' => [
                'judul' => 'BPJS Antrean RS',
                'ket' => 'Tambah antrean & taskId waktu layanan ke Mobile JKN.',
                'kolom' => $bpjs('bpjs.antrian', 'ANTRIAN') + [
                    'bpjs.antrian.disallow_sameday' => ['label' => 'Tolak ambil antrean hari yang sama', 'env' => 'ANTRIAN_DISALLOW_SAMEDAY', 'tipe' => 'bool',
                        'ket' => 'Mobile JKN tidak boleh mendaftar untuk hari ini.'],
                ],
            ],
            'aplicares' => [
                'judul' => 'BPJS Aplicares',
                'ket' => 'Ketersediaan tempat tidur.',
                'kolom' => $bpjs('bpjs.aplicares', 'APLICARES') + [
                    'bpjs.aplicares.ppkrs' => ['label' => 'Kode PPK RS', 'env' => 'APLICARES_PPKRS', 'tipe' => 'teks'],
                    'bpjs.aplicares.sinkron_otomatis' => ['label' => 'Kirim otomatis saat kamar berubah', 'env' => 'APLICARES_SINKRON_OTOMATIS', 'tipe' => 'bool',
                        'ket' => 'Pindah kamar, daftar, pulang & batal RI → ketersediaan TT dikirim lewat antrean ±10 menit kemudian. Galat hanya di log.'],
                ],
            ],
            'icare' => [
                'judul' => 'BPJS i-Care',
                'ket' => 'Riwayat pelayanan peserta JKN.',
                'kolom' => $bpjs('bpjs.icare', 'ICARE'),
            ],
            'sisrute' => [
                'judul' => 'BPJS SISRUTE (Rujukan Kompetensi)',
                'ket' => 'Rujukan kompetensi RJ ke poli RS lain (vclaim-sisrute-rest).',
                'kolom' => $bpjs('bpjs.sisrute', 'SISRUTE') + [
                    'bpjs.sisrute.kdppk' => ['label' => 'Kode PPK', 'env' => 'SISRUTE_KDPPK', 'tipe' => 'teks'],
                ],
            ],
            'jaringan_bpjs' => [
                'judul' => 'Jaringan BPJS',
                'ket' => 'Proxy keluar (IP whitelist BPJS) & batas waktu untuk semua layanan BPJS — dibaca App\\Support\\Bpjs\\BpjsHttp.',
                'kolom' => [
                    'bpjs.proxy_aktif' => ['label' => 'Pakai proxy', 'env' => 'BPJS_PROXY_AKTIF', 'tipe' => 'bool'],
                    'bpjs.proxy_url' => ['label' => 'URL proxy', 'env' => 'BPJS_PROXY_URL', 'tipe' => 'rahasia',
                        'ket' => 'Memuat user:password Squid, mis. http://user:pass@ip:3128.'],
                    'bpjs.ip_whitelist' => ['label' => 'IP yang di-whitelist BPJS', 'env' => 'BPJS_IP_WHITELIST', 'tipe' => 'teks'],
                    'bpjs.timeout' => ['label' => 'Timeout (detik)', 'env' => 'BPJS_HTTP_TIMEOUT', 'tipe' => 'angka'],
                    'bpjs.connect_timeout' => ['label' => 'Connect timeout (detik)', 'env' => 'BPJS_HTTP_CONNECT_TIMEOUT', 'tipe' => 'angka'],
                ],
            ],
            'apotek' => [
                'judul' => 'BPJS Apotek Online',
                'ket' => 'Klaim obat PRB / kronis / kemoterapi (apotek-rest). Cons ID bisa berbeda dari VClaim.',
                'kolom' => $bpjs('bpjs.apotek', 'APOTEK') + [
                    'bpjs.apotek.kdppk' => ['label' => 'Kode PPK Apotek', 'env' => 'APOTEK_KDPPK', 'tipe' => 'teks'],
                ],
            ],
            'satusehat' => [
                'judul' => 'SATUSEHAT',
                'ket' => 'Kirim Encounter, Condition, Observation, dll. ke Kemenkes. Token akses ikut dibuang saat disimpan.',
                'lupakanCache' => ['satusehat_access_token'],
                'kolom' => [
                    'satusehat.auth_url' => ['label' => 'Auth URL', 'env' => 'SATUSEHAT_AUTH_URL', 'tipe' => 'url'],
                    'satusehat.base_url' => ['label' => 'Base URL', 'env' => 'SATUSEHAT_BASE_URL', 'tipe' => 'url'],
                    'satusehat.client_id' => ['label' => 'Client ID', 'env' => 'SATUSEHAT_CLIENT_ID', 'tipe' => 'teks'],
                    'satusehat.secret_id' => ['label' => 'Client Secret', 'env' => 'SATUSEHAT_SECRET_ID', 'tipe' => 'rahasia'],
                    'satusehat.organization_id' => ['label' => 'Organization ID', 'env' => 'SATUSEHAT_ORGANIZATION_ID', 'tipe' => 'teks'],
                    'satusehat.organization_name' => ['label' => 'Nama Organisasi', 'env' => 'SATUSEHAT_ORGANIZATION_NAME', 'tipe' => 'teks'],
                    'satusehat.igd_location_id' => ['label' => 'Location ID IGD', 'env' => 'SATUSEHAT_IGD_LOCATION_ID', 'tipe' => 'teks',
                        'ket' => 'Kosong = UUID lokasi IGD bawaan di kode.'],
                    'satusehat.ssrme_url' => ['label' => 'URL Rekam Medis Nasional (SSRME)', 'env' => 'SATUSEHAT_SSRME_URL', 'tipe' => 'url'],
                    'satusehat.antrean_redis' => ['label' => 'Kirim otomatis', 'env' => 'SATUSEHAT_QUEUE_REDIS', 'tipe' => 'bool',
                        'ket' => 'Satu saklar untuk semua kiriman otomatis SATUSEHAT; butuh Redis dan Horizon menyala. Mati = kirim lewat tombol, dan yang terlewat selama mati tidak menyusul sendiri.'],
                ],
            ],
            'idrg' => [
                'judul' => 'E-Klaim iDRG / INA-CBG',
                'ket' => 'Web service E-Klaim Kemenkes (grouping & kirim klaim).',
                'kolom' => [
                    'idrg.ws_url' => ['label' => 'URL Web Service', 'env' => 'IDRG_WS_URL', 'tipe' => 'url'],
                    'idrg.key' => ['label' => 'Encryption Key', 'env' => 'IDRG_KEY', 'tipe' => 'rahasia'],
                    'idrg.kode_tarif' => ['label' => 'Kode Tarif', 'env' => 'IDRG_KODE_TARIF', 'tipe' => 'teks'],
                    'idrg.payor_id' => ['label' => 'Payor ID', 'env' => 'IDRG_PAYOR_ID', 'tipe' => 'teks'],
                    'idrg.payor_cd' => ['label' => 'Payor Code', 'env' => 'IDRG_PAYOR_CD', 'tipe' => 'teks'],
                    'idrg.debug' => ['label' => 'Mode debug', 'env' => 'IDRG_DEBUG', 'tipe' => 'bool',
                        'ket' => 'Kirim/terima tanpa enkripsi — hanya untuk uji.'],
                ],
            ],
            'sirs' => [
                'judul' => 'SIRS Online Kemenkes',
                'ket' => 'Laporan fasyankes, SDM, APD, antrian, SHK.',
                'kolom' => [
                    'sirs.url' => ['label' => 'Base URL', 'env' => 'SIRS_URL', 'tipe' => 'url'],
                    'sirs.rs_id' => ['label' => 'Kode RS (x-rs-id)', 'env' => 'SIRS_RS_ID', 'tipe' => 'teks'],
                    'sirs.pass' => ['label' => 'Password (x-pass)', 'env' => 'SIRS_PASS', 'tipe' => 'rahasia'],
                    'sirs.sinkron_otomatis' => ['label' => 'Kirim TT otomatis saat kamar berubah', 'env' => 'SIRS_SINKRON_OTOMATIS', 'tipe' => 'bool',
                        'ket' => 'Pindah kamar, daftar, pulang & batal RI → tempat tidur dikirim lewat antrean ±10 menit kemudian. Galat hanya di log.'],
                ],
            ],
            'dinkes' => [
                'judul' => 'Portal DINKES Tulungagung',
                'ket' => 'Kirim kunjungan RJ ke Satu Data Kesehatan.',
                'kolom' => [
                    'services.dinkes_tulungagung.url' => ['label' => 'URL', 'env' => 'DINKESTULUNGAGUNG_URL', 'tipe' => 'url'],
                    'services.dinkes_tulungagung.xusername' => ['label' => 'Username', 'env' => 'DINKESTULUNGAGUNG_XUSERNAME', 'tipe' => 'teks'],
                    'services.dinkes_tulungagung.xpassword' => ['label' => 'Password', 'env' => 'DINKESTULUNGAGUNG_XPASSWORD', 'tipe' => 'rahasia'],
                ],
            ],
            'orthanc' => [
                'judul' => 'PACS Orthanc',
                'ket' => 'Server gambar radiologi (ImagingStudy SATUSEHAT).',
                'tes' => 'orthanc',
                'kolom' => [
                    'services.orthanc.url' => ['label' => 'URL', 'env' => 'ORTHANC_URL', 'tipe' => 'url'],
                    'services.orthanc.user' => ['label' => 'Username', 'env' => 'ORTHANC_USER', 'tipe' => 'teks'],
                    'services.orthanc.password' => ['label' => 'Password', 'env' => 'ORTHANC_PASSWORD', 'tipe' => 'rahasia'],
                    'services.orthanc.ohif_url' => ['label' => 'Alamat OHIF', 'env' => 'ORTHANC_OHIF_URL', 'tipe' => 'url',
                        'ket' => 'Tampilan gambar saja (tombol Lihat). Kosong = OHIF bawaan Orthanc. Isi alamat server tanpa /ohif, mis. http://ip-server:8051. Gambar tetap diambil dari URL Orthanc.'],
                    'services.orthanc.worklist_aktif' => ['label' => 'Tampilkan order di layar alat (worklist)', 'env' => 'ORTHANC_WORKLIST_AKTIF', 'tipe' => 'bool',
                        'ket' => 'Order yang belum difoto dikirim ke Orthanc tiap menit, supaya petugas tinggal memilih pasien di alat. Alat penerimanya diatur di Master Alat PACS. Plugin worklist Orthanc harus aktif.'],
                ],
            ],
            'ftp_alat' => [
                'judul' => 'FTP Alat',
                'ket' => 'Server penampung PDF dari alat tanpa DICOM (mis. EKG). SIRUS mengambilnya, membungkusnya jadi DICOM, lalu menyimpannya di Orthanc. Folder tiap alat diatur di Master Alat PACS.',
                'tes' => 'ftp_alat',
                'kolom' => [
                    'services.ftp_alat.host' => ['label' => 'Alamat server', 'env' => 'FTP_ALAT_HOST', 'tipe' => 'teks'],
                    'services.ftp_alat.port' => ['label' => 'Port', 'env' => 'FTP_ALAT_PORT', 'tipe' => 'angka'],
                    'services.ftp_alat.user' => ['label' => 'Username', 'env' => 'FTP_ALAT_USER', 'tipe' => 'teks', 'ket' => 'Akun SIRUS yang bisa membaca semua folder alat, bukan akun alat.'],
                    'services.ftp_alat.password' => ['label' => 'Password', 'env' => 'FTP_ALAT_PASSWORD', 'tipe' => 'rahasia'],
                    'services.ftp_alat.folder' => ['label' => 'Folder induk', 'env' => 'FTP_ALAT_FOLDER', 'tipe' => 'teks', 'ket' => 'Isi / bila akun langsung masuk ke folder yang berisi folder-folder alat.'],
                    'services.ftp_alat.aktif' => ['label' => 'Ambil PDF otomatis', 'env' => 'FTP_ALAT_AKTIF', 'tipe' => 'bool', 'ket' => 'PDF diambil tiap menit. Butuh penjadwal (cron) SIRUS.'],
                ],
            ],
            'dicom_router' => [
                'judul' => 'DICOM Router SATUSEHAT',
                'ket' => 'Penerus gambar radiologi ke SATUSEHAT. Alamat router dan kredensial SATUSEHAT-nya diatur di server (Orthanc dan router.conf), bukan di sini.',
                'tes' => 'dicom_router',
                'kolom' => [
                    'services.dicom_router.modality' => ['label' => 'Nama router di Orthanc', 'env' => 'DICOM_ROUTER_MODALITY', 'tipe' => 'teks', 'ket' => 'Harus sama dengan nama di DicomModalities Orthanc.'],
                    'services.dicom_router.timeout' => ['label' => 'Batas waktu kirim (detik)', 'env' => 'DICOM_ROUTER_TIMEOUT', 'tipe' => 'angka'],
                ],
            ],
            'mindray' => [
                'judul' => 'Mindray (alat laboratorium)',
                'ket' => 'Database Oracle alat Mindray — hasil lab ditarik dari sini di Pemeriksaan Laboratorium.',
                'tes' => 'mindray',
                'kolom' => [
                    'database.connections.oracle_mindray.host' => ['label' => 'Host', 'env' => 'MINDRAY_DB_HOST', 'tipe' => 'teks'],
                    'database.connections.oracle_mindray.port' => ['label' => 'Port', 'env' => 'MINDRAY_DB_PORT', 'tipe' => 'angka'],
                    'database.connections.oracle_mindray.service_name' => ['label' => 'Service name', 'env' => 'MINDRAY_DB_SERVICE_NAME', 'tipe' => 'teks'],
                    'database.connections.oracle_mindray.database' => ['label' => 'Database (SID)', 'env' => 'MINDRAY_DB_DATABASE', 'tipe' => 'teks'],
                    'database.connections.oracle_mindray.username' => ['label' => 'Username', 'env' => 'MINDRAY_DB_USERNAME', 'tipe' => 'teks'],
                    'database.connections.oracle_mindray.password' => ['label' => 'Password', 'env' => 'MINDRAY_DB_PASSWORD', 'tipe' => 'rahasia'],
                ],
            ],
        ];
    }

    /** @return array<string, array{label: string, env: string, tipe: string, grup: string}> kunci => definisi */
    public static function kolom(): array
    {
        static $semua = null;
        if ($semua === null) {
            $semua = [];
            foreach (self::grup() as $kodeGrup => $grup) {
                foreach ($grup['kolom'] as $kunci => $def) {
                    $semua[$kunci] = $def + ['grup' => $kodeGrup];
                }
            }
        }

        return $semua;
    }

    public static function dikenal(string $kunci): bool
    {
        return isset(self::kolom()[$kunci]);
    }
}
