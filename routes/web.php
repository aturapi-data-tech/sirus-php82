<?php

use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;



Route::livewire('/', 'welcome')->name('home');

// Display publik (TV antrian) — tanpa auth supaya bisa dibuka di layar tunggu pasien.
Route::livewire('/display/antrian-apotek-rj', 'pages::display.antrian-apotek-rj.antrian-apotek-rj')
    ->name('display.antrian-apotek-rj');
Route::livewire('/display/antrian-apotek-ugd', 'pages::display.antrian-apotek-ugd.antrian-apotek-ugd')
    ->name('display.antrian-apotek-ugd');
Route::livewire('/display/antrian-apotek-ri', 'pages::display.antrian-apotek-ri.antrian-apotek-ri')
    ->name('display.antrian-apotek-ri');
Route::livewire('/display/jadwal-poli', 'pages::display.jadwal-poli.jadwal-poli')
    ->name('display.jadwal-poli');
Route::livewire('/display/antrian-poli-rj', 'pages::display.antrian-poli-rj.antrian-poli-rj')
    ->name('display.antrian-poli-rj');
// Media Display (video & foto, dikelola di /master/media-display) tampil sebagai panel di layar antrian.
// Aturan: App\Support\MediaDisplay.
// Daftar media tayang (JSON) — diambil pemutar <x-display.pemutar-media> tiap 60 detik.
Route::get('/display/media/daftar', fn() => response()->json(\App\Support\MediaDisplay::playlist())
    ->header('Cache-Control', 'no-store'))->name('display.media.daftar');
// Berkas media untuk layar publik — HANYA media yang sedang tayang. response()->file mendukung Range (video bisa di-seek).
Route::get('/display/media/berkas/{mediaNo}', function (int $mediaNo) {
    $berkas = \App\Support\MediaDisplay::pathBerkasTayang($mediaNo);
    abort_if($berkas === null, 404, 'Media tidak ditemukan.');

    return response()->file($berkas['path'], [
        'Content-Type' => $berkas['mime'],
        'Cache-Control' => 'public, max-age=86400',
    ]);
})->whereNumber('mediaNo')->name('display.media.berkas');

// Rekam medis oleh pasien — PUBLIK tanpa login. Permintaan (NIK + tgl lahir + WA) disetujui Manager Medis
// di casemix.akses-rekam-medis-pasien; link aktif 10 menit setelah dibuka. Aturan: App\Support\AksesRekamMedisPasien.
// Pendaftaran Mandiri pasien UMUM (booking poli spesialis tanpa login, alur meniru Mobile JKN;
// check-in oleh petugas di Booking RJ). Belum ditautkan dari home. Aturan: App\Support\BookingMandiriUmum.
Route::livewire('/pendaftaran-mandiri', 'pages::pendaftaran-mandiri.pendaftaran-mandiri')
    ->name('pendaftaran-mandiri');

Route::livewire('/rekam-medis-saya', 'pages::rekam-medis-saya.permintaan-akses.permintaan-akses')
    ->name('rekam-medis-saya');
Route::livewire('/rekam-medis-saya/{token}', 'pages::rekam-medis-saya.lihat-rekam-medis.lihat-rekam-medis')
    ->where('token', '[0-9a-f]{64}')
    ->name('rekam-medis-saya.lihat');
// Berkas radiologi (bacaan/foto) untuk pasien — HANYA selama link AKTIF di browser yang membukanya, dan hanya
// pemeriksaan milik pasien pemilik link. Tidak memakai files.show (butuh login petugas). Setiap buka dicatat di log.
Route::get('/rekam-medis-saya/{token}/berkas/{layanan}/{txnNoDtl}/{jenis}', function (string $token, string $layanan, string $txnNoDtl, string $jenis) {
    $rowAkses = \App\Support\AksesRekamMedisPasien::rowAksesDariToken($token);
    abort_unless(\App\Support\AksesRekamMedisPasien::keadaanAkses($rowAkses) === 'AKTIF', 403, 'Link tidak aktif.');

    $berkas = \App\Support\AksesRekamMedisPasien::berkasRadiologi((string) $rowAkses->reg_no, $layanan, $txnNoDtl, $jenis);
    abort_if($berkas === null, 404, 'Berkas tidak ditemukan.');

    \App\Support\AksesRekamMedisPasien::catatLog(\App\Support\AksesRekamMedisPasien::LOG_BERKAS_DIBUKA, [
        'akses_no' => $rowAkses->akses_no,
        'reg_no' => $rowAkses->reg_no,
        'keterangan' => ($jenis === 'foto' ? 'Foto' : 'Bacaan') . ' radiologi: ' . $berkas['pemeriksaan'] . ' (' . $layanan . ' ' . $txnNoDtl . ')',
    ]);

    return \Illuminate\Support\Facades\Storage::disk($berkas['disk'])->response($berkas['path'], $berkas['namaFile'], [
        'Cache-Control' => 'no-store, private',
        'X-Robots-Tag' => 'noindex, nofollow',
    ], 'inline');
})->where(['token' => '[0-9a-f]{64}', 'layanan' => 'RJ|UGD|RI', 'txnNoDtl' => '[0-9]+', 'jenis' => 'bacaan|foto'])
    ->name('rekam-medis-saya.berkas');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::livewire('/dashboard', 'dashboard')->name('dashboard');
});
// Route::middleware(['auth', 'verified'])->group(function () {
//     Route::livewire('/master/poli', 'pages::master.poli.index')
//         ->name('master.poli');
// });


// akses.halaman: URL dijaga sesuai centang Lihat di Role Control (App\Support\AksesHalaman)
Route::middleware(['auth', 'akses.halaman'])->group(function () {
    // BANTUAN — tutorial pengguna (isi: docs/tutorial/NN-*.md, App\Support\Tutorial\Tutorial; pola siklik-php82)
    Route::livewire('/bantuan/tutorial/{bagian?}', 'pages::bantuan.tutorial.tutorial')
        ->where('bagian', '\d{2}-[a-z0-9-]+')
        ->name('bantuan.tutorial');

    // Halaman acuan standarisasi UI (design system internal)
    Route::livewire('/panduan-dev', 'pages::panduan-dev.panduan-dev')
        ->name('panduan-dev');

    // Tutorial standarisasi koding modul master (docs/standar-master-module.md versi web)
    Route::livewire('/panduan-dev/koding-master', 'pages::panduan-dev.koding-master.koding-master')
        ->name('panduan-dev.koding-master');

    // Tutorial standarisasi koding modul transaksi (RJ/UGD/RI: pendaftaran-pelayanan-kasir + EMR/dokumen/administrasi)
    Route::livewire('/panduan-dev/koding-transaksi', 'pages::panduan-dev.koding-transaksi.koding-transaksi')
        ->name('panduan-dev.koding-transaksi');

    // Tutorial standarisasi pengiriman data SATUSEHAT (FHIR R4: auth, transport, IHS,
    // urutan resource, standarisasi per-resource, peta dashboard) — docs/satusehat-api.md versi web
    Route::livewire('/panduan-dev/koding-satusehat', 'pages::panduan-dev.koding-satusehat.koding-satusehat')
        ->name('panduan-dev.koding-satusehat');

    // Tutorial konsep administrasi/kasir RJ/UGD/RI sampai pulang + transfer & model batal
    Route::livewire('/panduan-dev/koding-administrasi', 'pages::panduan-dev.koding-administrasi.koding-administrasi')
        ->name('panduan-dev.koding-administrasi');

    // Tutorial standar struktur folder & penamaan berkas (app/ + resources/views/):
    // prefix ⚡, suffix peran & jalur, batas Trait vs Support, prefix URL, 7 pemeriksa
    // — docs/standar-struktur-folder.md versi web
    Route::livewire('/panduan-dev/koding-struktur', 'pages::panduan-dev.koding-struktur.koding-struktur')
        ->name('panduan-dev.koding-struktur');

    // Katalog skill repo (.claude/skills/*) — versi web dari docs/skills-index.md
    Route::livewire('/panduan-dev/koding-skill', 'pages::panduan-dev.koding-skill.koding-skill')
        ->name('panduan-dev.koding-skill');

    // Tutorial alur pelayanan pasien (pendaftaran → EMR → apotek → kasir) per jalur RJ/UGD/RI
    Route::livewire('/panduan-dev/alur-pelayanan', 'pages::panduan-dev.alur-pelayanan.alur-pelayanan')
        ->name('panduan-dev.alur-pelayanan');

    // Tutorial pengkodean formulir rekam medis (RM-KK.NN) — kode ditulis langsung di blade cetak;
    // Daftar Induk (nama di halaman ini, view & revisi disisir dari blade); aturan kode, revisi
    Route::livewire('/panduan-dev/koding-formulir-rm', 'pages::panduan-dev.koding-formulir-rm.koding-formulir-rm')
        ->name('panduan-dev.koding-formulir-rm');

    // Tutorial Rujukan Berbasis Kompetensi (SRBK) — alur dua jalur + FAQ permasalahan
    Route::livewire('/panduan-dev/rujukan-kompetensi', 'pages::panduan-dev.rujukan-kompetensi.rujukan-kompetensi')
        ->name('panduan-dev.rujukan-kompetensi');

    // Tutorial whitelist IP BPJS — forward proxy Squid di VPS + BpjsHttp, dari nol sampai produksi
    Route::livewire('/panduan-dev/bpjs-proxy', 'pages::panduan-dev.bpjs-proxy.bpjs-proxy')
        ->name('panduan-dev.bpjs-proxy');
    // Panduan API Mobile JKN (Antrean Online BPJS) — cara kerja endpoint, host API terpisah,
    // operasional petugas & penanganan masalah — docs/mobile-jkn-api.md versi web
    Route::livewire('/panduan-dev/mobile-jkn', 'pages::panduan-dev.mobile-jkn.mobile-jkn')
        ->name('panduan-dev.mobile-jkn');
    // Apotek Online BPJS (apotek-rest): katalog 18 endpoint, alur klaim, & jebakannya
    Route::livewire('/panduan-dev/apotek-online', 'pages::panduan-dev.apotek-online.apotek-online')
        ->name('panduan-dev.apotek-online');

    // Panduan API SIAP (bridging penggajian, SIRUS sebagai server) — akun & JWT, endpoint, pengaman,
    // setup, uji, penanganan masalah — docs/siap-api.md versi web. Versi client ada di SIAP.
    Route::livewire('/panduan-dev/siap-api', 'pages::panduan-dev.siap-api.siap-api')
        ->name('panduan-dev.siap-api');

    // ===========================================
    // DOWN TIME — FORMULIR MANUAL WAKTU HENTI SIMRS
    // ===========================================
    // Katalog formulir manual (EMR RJ, Administrasi RJ, Kasir RJ, Apotek RJ, Umum/IT)
    // + unduh PDF per formulir / bundel per area untuk sosialisasi.
    Route::livewire('/downtime/formulir-manual', 'pages::downtime.formulir-manual.formulir-manual')
        ->name('downtime.formulir-manual');

    // Daftar tarif (price list) acuan pengisian nominal di formulir manual —
    // kamar, visite/konsul, jasa medis & dokter, penunjang, obat, lain-lain.
    Route::livewire('/downtime/daftar-tarif', 'pages::downtime.daftar-tarif.daftar-tarif')
        ->name('downtime.daftar-tarif');

    // Perekaman formulir DT-01 SESUDAH layanan pulih (kebalikan dari cetakan
    // kosong di /downtime/formulir-manual). Akreditasi MRMIK 13.1.
    Route::livewire('/downtime/pelaporan', 'pages::downtime.pelaporan-downtime.pelaporan-downtime')
        ->name('downtime.pelaporan');

    Route::livewire('/master/poli', 'pages::master.master-poli.master-poli')
        ->name('master.poli');

    Route::livewire('/master/mapping-satusehat', 'pages::master.master-mapping-satusehat.master-mapping-satusehat')
        ->name('master.mapping-satusehat');

    Route::livewire('/master/karyawan', 'pages::master.master-karyawan.master-karyawan')
        ->name('master.karyawan');

    // Karyawan HR (hrmst_employees) — sumber LOV crew Kamar Operasi & pra-induksi
    Route::livewire('/master/karyawan-hr', 'pages::master.master-karyawan-hr.master-karyawan-hr')
        ->name('master.karyawan-hr');

    // ===========================================
    // MASTER - SETUP JADWAL PELAYANAN DOKTER BPJS
    // ===========================================
    Route::livewire('/master/setup-jadwal-bpjs', 'pages::master.setup-jadwal-bpjs.setup-jadwal-bpjs')
        ->name('master.setup-jadwal-bpjs');

    Route::livewire('/master/dokter', 'pages::master.master-dokter.master-dokter')
        ->name('master.dokter');

    Route::livewire('/master/pasien', 'pages::master.master-pasien.master-pasien')
        ->name('master.pasien');

    Route::livewire('/master/obat', 'pages::master.master-obat.master-obat')
        ->name('master.obat');

    Route::livewire('/master/obat-kronis', 'pages::master.master-obat-kronis.master-obat-kronis')
        ->name('master.obat-kronis');

    Route::livewire('/master/obat-okt', 'pages::master.master-obat-okt.master-obat-okt')
        ->name('master.obat-okt');

    Route::livewire('/master/signa-catatan', 'pages::master.master-signa-catatan.master-signa-catatan')
        ->name('master.signa-catatan');

    Route::livewire('/master/interaksi-obat', 'pages::master.master-interaksi-obat.interaksi-obat-hdr.master-interaksi-obat-hdr')
        ->name('master.interaksi-obat');

    Route::livewire('/master/stocklocations', 'pages::master.master-stocklocations.master-stocklocations')
        ->name('master.stocklocations');

    Route::livewire('/master/diagnosa', 'pages::master.master-diagnosa.master-diagnosa')
        ->name('master.diagnosa');

    Route::livewire('/master/kamar', 'pages::master.master-kamar.master-kamar')
        ->name('master.kamar');

    Route::livewire('/master/laborat', 'pages::master.master-laborat.clab.master-clab')
        ->name('master.laborat');

    Route::livewire('/master/kelas', 'pages::master.master-kelas-rawat.master-kelas-rawat')
        ->name('master.kelas');

    Route::livewire('/master/agama', 'pages::master.master-agama.master-agama')
        ->name('master.agama');

    Route::livewire('/master/others', 'pages::master.master-others.master-others')
        ->name('master.others');

    Route::livewire('/master/ews', 'pages::master.master-ews.master-ews')
        ->name('master.ews');

    Route::livewire('/master/automatic-stop-order', 'pages::master.master-automatic-stop-order.master-automatic-stop-order')
        ->name('master.automatic-stop-order');

    Route::livewire('/master/jasa-medis', 'pages::master.master-jasa-medis.jasa-medis.master-jasa-medis')
        ->name('master.jasa-medis');

    Route::livewire('/master/jasa-dokter', 'pages::master.master-jasa-dokter.jasa-dokter.master-jasa-dokter')
        ->name('master.jasa-dokter');

    Route::livewire('/master/radiologis', 'pages::master.master-radiologis.master-radiologis')
        ->name('master.radiologis');

    // Alat DICOM penerima worklist; tiap simpan disamakan ke DicomModalities Orthanc.
    Route::livewire('/master/pacs-alat', 'pages::master.master-pacs-alat.master-pacs-alat')
        ->name('master.pacs-alat');

    Route::livewire('/master/diag-keperawatan', 'pages::master.master-diag-keperawatan.master-diag-keperawatan')
        ->name('master.diag-keperawatan');

    // ===========================================
    // MASTER IDENTITAS RS (kop cetakan + setelan transaksi)
    // ===========================================
    Route::livewire('/master/identitas', 'pages::master.master-identitas.master-identitas')
        ->name('master.identitas');

    // Playlist video & foto untuk panel media di layar antrian TV publik
    Route::livewire('/master/media-display', 'pages::master.master-media-display.master-media-display')
        ->name('master.media-display');
    // Pratinjau berkas di backoffice — semua media (termasuk nonaktif), berbeda dgn display.media.berkas yang publik.
    Route::get('/master/media-display/berkas/{mediaNo}', function (int $mediaNo) {
        $row = \Illuminate\Support\Facades\DB::table(\App\Support\MediaDisplay::TABEL)
            ->where('media_no', $mediaNo)->select('nama_berkas', 'mime_type')->first();
        abort_if(!$row || !\App\Support\MediaDisplay::namaBerkasValid((string) $row->nama_berkas), 404, 'Media tidak ditemukan.');

        $relatif = \App\Support\MediaDisplay::FOLDER_UPLOAD . '/' . $row->nama_berkas;
        abort_unless(\Illuminate\Support\Facades\Storage::disk('local')->exists($relatif), 404, 'Berkas tidak ditemukan.');

        return response()->file(\Illuminate\Support\Facades\Storage::disk('local')->path($relatif), [
            'Content-Type' => (string) ($row->mime_type ?: 'application/octet-stream'),
        ]);
    })->whereNumber('mediaNo')->name('master.media-display.berkas');

    // ===========================================
    // MASTER TERMINOLOGI SATUSEHAT (LOINC & SNOMED CT)
    // ===========================================
    Route::livewire('/master/loinc', 'pages::master.master-loinc.master-loinc')
        ->name('master.loinc');

    Route::livewire('/master/snomed', 'pages::master.master-snomed.master-snomed')
        ->name('master.snomed');

    // ===========================================
    // RAWAT JALAN (RJ) - DAFTAR RAWAT JALAN (Pendaftaran)
    // ===========================================
    Route::livewire('/rj/daftar', 'pages::transaksi.rj.daftar-rj.daftar-rj')
        ->name('rj.daftar');

    // Jadwal Kontrol Pasien (SKDP RJ+RI) — pendaftaran geser tanggal kontrol + update BPJS
    Route::livewire('/kontrol/jadwal-kontrol', 'pages::transaksi.kontrol.jadwal-kontrol.jadwal-kontrol')
        ->name('kontrol.jadwal-kontrol');

    // ===========================================
    // RAWAT JALAN (RJ) - PELAYANAN POLI (Dokter/Perawat)
    // ===========================================
    Route::livewire('/rj/pelayanan', 'pages::transaksi.rj.pelayanan-rj.pelayanan-rj')
        ->name('rj.pelayanan');

    // ===========================================
    // RAWAT JALAN (RJ) - DAFTAR PASIEN BULANAN
    // ===========================================
    Route::livewire('/rj/daftar-bulanan', 'pages::transaksi.rj.daftar-rj-bulanan.daftar-rj-bulanan')
        ->name('rj.daftar-bulanan');

    // ===========================================
    // FILES — Serve private file (auth required)
    // ===========================================
    // Arsitektur file storage:
    //   1. Laravel WRITE upload ke 'upload/...' (storage lokal sementara)
    //   2. External program sync 'upload/...' → '\\fileserver\share' (offload file besar)
    //   3. SMB share di-mount ke 'mount/...' (read-only dari Laravel)
    //   4. View Lihat: baca dari 'mount/...' (utama), fallback 'upload/...' bila
    //      program sync belum jalan / file masih di cache lokal.
    //
    // Path bisa nested (mis. mount/penunjang/radiologi/foto/xxx.pdf) — catch-all {path}.
    // Whitelist = prefix yang diizinkan untuk akses publik via route ini.
    Route::get('/files/{path}', function (string $path) {
        // Whitelist pakai 'mount/...' sebagai canonical (sumber data terbaru di share).
        $allowedPrefixes = [
            'mount/bpjs',                       // Berkas BPJS (SEP/grouping/RM/SKDP/lain-lain)
            'mount/penunjang/radiologi',        // Foto + hasil bacaan radiologi (1 folder)
            'mount/penunjang/lab-luar',         // Hasil lab luar (PDF/JPG)
            'mount/penunjang/emr/uploadHasilPenunjang', // Hasil penunjang dari EMR RJ/UGD/RI
            'mount/dokumen/emr/uploadBerkasLuar',       // Berkas scan luar dari Modul Dokumen RJ/UGD/RI
        ];

        $matched = null;
        foreach ($allowedPrefixes as $prefix) {
            if (str_starts_with($path, $prefix . '/')) {
                $matched = $prefix;
                break;
            }
        }
        if ($matched === null) {
            abort(403, 'Path tidak diizinkan.');
        }

        $filename = basename($path);
        if (!preg_match('/^[A-Za-z0-9._-]+$/', $filename)) {
            abort(403, 'Nama file tidak valid.');
        }

        $disk = \Illuminate\Support\Facades\Storage::disk('local');

        // Coba baca dari mount/... (canonical, file di share). Kalau tidak ada,
        // fallback ke upload/... (cache lokal — file belum di-sync external program).
        $mountPath = $matched . '/' . $filename;
        $uploadPath = preg_replace('#^mount/#', 'upload/', $matched, 1) . '/' . $filename;

        if ($disk->exists($mountPath)) {
            return $disk->response($mountPath);
        }
        if ($disk->exists($uploadPath)) {
            return $disk->response($uploadPath);
        }
        abort(404, 'Berkas tidak ditemukan.');
    })->name('files.show')->where('path', '[A-Za-z0-9._\-/]+');

    // ===========================================
    // RAWAT JALAN (RJ) - BOOKING RJ (Mobile JKN)
    // ===========================================
    Route::livewire('/rj/booking', 'pages::transaksi.rj.booking-rj.booking-rj')
        ->name('rj.booking');

    // ===========================================
    // TRANSAKSI RJ - ANTRIAN APOTEK
    // ===========================================
    Route::livewire('/rj/antrian-apotek', 'pages::transaksi.rj.antrian-apotek-rj.antrian-apotek-rj')
        ->name('rj.antrian-apotek');

    // Apotek Online BPJS — klaim per kunjungan dibuka dari Casemix → Obat Kronis RJ (tombol Apotek Online)
    Route::livewire('/apotek-online/referensi', 'pages::transaksi.rj.apotek-online-referensi.apotek-online-referensi')
        ->name('apotek-online.referensi');

    // ===========================================
    // TRANSAKSI RJ - PASIEN ITER (resep iter & riwayat pengambilannya; juga tab di /apotek)
    // ===========================================
    Route::livewire('/rj/pasien-iter', 'pages::transaksi.rj.pasien-iter-rj.pasien-iter-rj')
        ->name('rj.pasien-iter');

    // ===========================================
    // TRANSAKSI RJ - ANTRIAN KASIR (clone Apotek RJ)
    // ===========================================
    Route::livewire('/rj/antrian-kasir', 'pages::transaksi.rj.antrian-kasir-rj.antrian-kasir-rj')
        ->name('rj.antrian-kasir');


    // ===========================================
    // UGD - DAFTAR UGD (Pendaftaran)
    // ===========================================
    Route::livewire('/ugd/daftar', 'pages::transaksi.ugd.daftar-ugd.daftar-ugd')
        ->name('ugd.daftar');

    // ===========================================
    // UGD - PELAYANAN UGD (Dokter/Perawat — EMR)
    // ===========================================
    Route::livewire('/ugd/pelayanan', 'pages::transaksi.ugd.pelayanan-ugd.pelayanan-ugd')
        ->name('ugd.pelayanan');

    Route::livewire('/ugd/daftar-bulanan', 'pages::transaksi.ugd.daftar-ugd-bulanan.daftar-ugd-bulanan')
        ->name('ugd.daftar-bulanan');


    // ===========================================
    // TRANSAKSI UGD - ANTRIAN APOTEK
    // ===========================================
    Route::livewire('/ugd/antrian-apotek', 'pages::transaksi.ugd.antrian-apotek-ugd.antrian-apotek-ugd')
        ->name('ugd.antrian-apotek');

    // ===========================================
    // TRANSAKSI UGD - ANTRIAN KASIR (clone Apotek UGD)
    // ===========================================
    Route::livewire('/ugd/antrian-kasir', 'pages::transaksi.ugd.antrian-kasir-ugd.antrian-kasir-ugd')
        ->name('ugd.antrian-kasir');


    // ===========================================
    // TRANSAKSI APOTEK - GABUNGAN RJ + UGD + RI (tab)
    // ===========================================
    Route::livewire('/apotek', 'pages::transaksi.apotek.apotek')
        ->name('apotek');

    // ===========================================
    // TRANSAKSI KASIR - GABUNGAN RJ + UGD + RI (tab) — clone Apotek
    // ===========================================
    Route::livewire('/kasir', 'pages::transaksi.kasir.kasir')
        ->name('kasir');

    // ===========================================
    // TRANSAKSI CASEMIX - GABUNGAN Bulanan RJ + UGD + RI (tab)
    // ===========================================
    Route::livewire('/casemix', 'pages::transaksi.casemix.casemix')
        ->name('casemix');

    // Obat Kronis RJ sebagai halaman sendiri — untuk Apoteker, yang tidak punya hak tab Casemix lain.
    Route::livewire('/casemix/kronis-rj', 'pages::transaksi.casemix.rekap-kronis-rj.rekap-kronis-rj')
        ->name('casemix.kronis-rj');

    // Persetujuan permintaan pasien melihat rekam medisnya (halaman publik /rekam-medis-saya).
    Route::livewire('/casemix/akses-rekam-medis-pasien', 'pages::transaksi.casemix.akses-rekam-medis-pasien.akses-rekam-medis-pasien')
        ->name('casemix.akses-rekam-medis-pasien');

    // Unduh hasil Gabung Berkas Massal Kronis RJ (ZIP, dibuat proses latar casemix:gabung-berkas-kronis-rj).
    Route::get('/casemix/kronis-rj/gabung-massal/{periode}', function (string $periode) {
        \Illuminate\Support\Facades\Gate::authorize('rj.daftar-bulanan.bukaBerkasBpjs');
        abort_unless(preg_match('/^\d{6}$/', $periode) === 1, 404);
        $path = \App\Support\Casemix\GabungMassalLatar::zipSiapUnduh(\App\Support\Casemix\GabungKronisRjMassal::JENIS, $periode);
        abort_if($path === null, 404, 'Hasil gabung belum tersedia.');
        return \Illuminate\Support\Facades\Storage::disk('local')->download($path, basename($path));
    })->name('casemix.kronis-rj.unduh-gabung');

    // Unduh hasil Gabung Berkas Massal BPJS RJ/UGD/RI (ZIP, dibuat proses latar casemix:gabung-berkas-bpjs).
    Route::get('/casemix/berkas-bpjs/gabung-massal/{layanan}/{periode}', function (string $layanan, string $periode) {
        abort_unless(in_array($layanan, ['rj', 'ugd', 'ri'], true), 404);
        \Illuminate\Support\Facades\Gate::authorize($layanan . '.daftar-bulanan.bukaBerkasBpjs');
        abort_unless(preg_match('/^\d{6}$/', $periode) === 1, 404);
        $path = \App\Support\Casemix\GabungMassalLatar::zipSiapUnduh('bpjs-' . $layanan, $periode);
        abort_if($path === null, 404, 'Hasil gabung belum tersedia.');
        return \Illuminate\Support\Facades\Storage::disk('local')->download($path, basename($path));
    })->name('casemix.berkas-bpjs.unduh-gabung');

    // ===========================================
    // DINKESTA — Satu Data Kesehatan Tulungagung (kewajiban daerah, di luar Casemix)
    // ===========================================
    Route::livewire('/dinkesta/kirim-rj', 'pages::transaksi.dinkesta.kirim-dinkesta-rj.kirim-dinkesta-rj')
        ->name('dinkesta.kirim-rj');

    // Direct route — Antrian Apotek RI (tanpa wrapper tab)
    Route::livewire('/ri-resep/antrian', 'pages::transaksi.ri-resep.antrian-ri-resep.antrian-ri-resep')
        ->name('ri-resep.antrian');

    // PTO — Pemantauan Terapi Obat (program apoteker, baca e-resep RI)
    Route::livewire('/ri/pto', 'pages::transaksi.ri.pto.pto')
        ->name('ri.pto');

    // Direct route — Antrian Kasir RI (clone Apotek RI)
    Route::livewire('/kasir/antrian-ri', 'pages::transaksi.kasir.antrian-kasir-ri.antrian-kasir-ri')
        ->name('kasir.antrian-ri');

    // Direct route — Daftar Pasien RI Kasir (per rihdr, action: Administrasi saja)
    Route::livewire('/kasir/daftar-ri', 'pages::transaksi.kasir.daftar-kasir-ri.daftar-kasir-ri')
        ->name('kasir.daftar-ri');


    // ===========================================
    // RI - DAFTAR RI
    // ===========================================
    Route::livewire('/ri/daftar', 'pages::transaksi.ri.daftar-ri.daftar-ri')
        ->name('ri.daftar');

    // Pelayanan RI — EMR ruangan (dipecah dari Daftar RI 2026-12-24, pola RJ/UGD)
    Route::livewire('/ri/pelayanan', 'pages::transaksi.ri.pelayanan-ri.pelayanan-ri')
        ->name('ri.pelayanan');

    Route::livewire('/ri/daftar-bulanan', 'pages::transaksi.ri.daftar-ri-bulanan.daftar-ri-bulanan')
        ->name('ri.daftar-bulanan');

    // Kontrol Klaim RI — pasien yang sedang dirawat (salinan Daftar RI, status dikunci 'I')
    Route::livewire('/ri/kontrol-klaim', 'pages::transaksi.ri.kontrol-klaim-ri.kontrol-klaim-ri')
        ->name('ri.kontrol-klaim');

    // Gizi Rawat Inap — worklist unit gizi (program diet harian + rekap porsi)
    Route::livewire('/ri/gizi', 'pages::transaksi.ri.gizi-ri.gizi-ri')
        ->name('ri.gizi');

    // ===========================================
    // RI — UPDATE TEMPAT TIDUR (Aplicares + SIRS)
    // ===========================================
    Route::livewire('/ri/update-tt', 'pages::transaksi.ri.update-tt-ri.update-tt-ri')
        ->name('ri.update-tt');
    // ===========================================
    // RUJUKAN — PERSETUJUAN RUJUKAN MASUK (SRBK sisi faskes tujuan)
    // ===========================================
    // RS lain mengirim Task referral-approval-request dengan owner = RS kita;
    // layar ini menyetujui/menolaknya (Ranap & Gawat Darurat). Rujukan rawat jalan
    // diorkestrasi BPJS, jadi tidak lewat sini.
    Route::livewire('/rujukan/masuk', 'pages::transaksi.rujukan.rujukan-masuk.rujukan-masuk')
        ->name('rujukan.masuk');

    // ===========================================
    // RUJUKAN — PEMANTAUAN RUJUKAN KELUAR (SRBK sisi faskes perujuk)
    // ===========================================
    // Kebalikan layar di atas: Task yang requester-nya RS kita, dipantau sampai
    // RS tujuan menjawab accepted/rejected. Hanya jalur FHIR (RJ→IGD/Ranap, UGD, RI);
    // rujukan RJ→poli lewat BPJS tidak membentuk Task, jadi tidak tampil di sini.
    Route::livewire('/rujukan/keluar', 'pages::transaksi.rujukan.rujukan-keluar.rujukan-keluar')
        ->name('rujukan.keluar');

    // ===========================================
    // OPERASI - JADWAL OPERASI
    // ===========================================
    Route::livewire('/operasi/jadwal-operasi', 'pages::operasi.jadwal-operasi.jadwal-operasi')
        ->name('operasi.jadwal-operasi');

    // ===========================================
    // KEUANGAN - PENERIMAAN KAS TU
    // ===========================================
    Route::livewire('/keuangan/penerimaan-kas-tu', 'pages::transaksi.keuangan.penerimaan-kas-tu.penerimaan-kas-tu')
        ->name('keuangan.penerimaan-kas-tu');

    // ===========================================
    // KEUANGAN - PENGELUARAN KAS TU
    // ===========================================
    Route::livewire('/keuangan/pengeluaran-kas-tu', 'pages::transaksi.keuangan.pengeluaran-kas-tu.pengeluaran-kas-tu')
        ->name('keuangan.pengeluaran-kas-tu');

    // ===========================================
    // KEUANGAN - ANALISA PERPUTARAN OBAT (fast/slow/dead moving)
    // ===========================================
    Route::livewire('/keuangan/analisa-perputaran-obat', 'pages::transaksi.keuangan.analisa-perputaran-obat.analisa-perputaran-obat')
        ->name('keuangan.analisa-perputaran-obat');

    // ===========================================
    // KEUANGAN - PIUTANG PASIEN (2 konsep, 2 komponen)
    //   1. Klaim BPJS  : bundel per bulan, tab RJ/UGD/RI
    //   2. Per pasien  : umumnya pasien umum, alokasi FIFO
    // ===========================================
    Route::livewire('/keuangan/pembayaran-piutang-bpjs', 'pages::transaksi.keuangan.pembayaran-piutang.pembayaran-piutang-bpjs')
        ->name('keuangan.pembayaran-piutang-bpjs');

    Route::livewire('/keuangan/pembayaran-piutang-pasien', 'pages::transaksi.keuangan.pembayaran-piutang.pembayaran-piutang-pasien')
        ->name('keuangan.pembayaran-piutang-pasien');

    // ===========================================
    // KEUANGAN - PEMBAYARAN HUTANG PBF (medis)
    // ===========================================
    Route::livewire('/keuangan/pembayaran-hutang-pbf', 'pages::transaksi.keuangan.pembayaran-hutang-pbf.pembayaran-hutang-pbf')
        ->name('keuangan.pembayaran-hutang-pbf');

    // ===========================================
    // KEUANGAN - PEMBAYARAN HUTANG NON-MEDIS
    // ===========================================
    Route::livewire('/keuangan/pembayaran-hutang-non-medis', 'pages::transaksi.keuangan.pembayaran-hutang-non-medis.pembayaran-hutang-non-medis')
        ->name('keuangan.pembayaran-hutang-non-medis');

    // ===========================================
    // KEUANGAN - TOPUP SUPPLIER PBF (medis)
    // ===========================================
    Route::livewire('/keuangan/topup-supplier-pbf', 'pages::transaksi.keuangan.topup-supplier-pbf.topup-supplier-pbf')
        ->name('keuangan.topup-supplier-pbf');

    // ===========================================
    // KEUANGAN - TOPUP SUPPLIER NON-MEDIS
    // ===========================================
    Route::livewire('/keuangan/topup-supplier-non-medis', 'pages::transaksi.keuangan.topup-supplier-non-medis.topup-supplier-non-medis')
        ->name('keuangan.topup-supplier-non-medis');

    // ===========================================
    // KEUANGAN - KARTU DP SUPPLIER (saldo + mutasi + opname, pola kartu stok — khusus Admin)
    // ===========================================
    Route::livewire('/keuangan/kartu-dp-supplier', 'pages::transaksi.keuangan.kartu-dp-supplier.kartu-dp-supplier')
        ->name('keuangan.kartu-dp-supplier');

    // ===========================================
    // KEUANGAN - TUTUP BUKU TAHUNAN (akun, stok, supplier — khusus Admin)
    // ===========================================
    Route::livewire('/keuangan/tutup-buku', 'pages::transaksi.keuangan.tutup-buku.tutup-buku')
        ->name('keuangan.tutup-buku');

    // Alamat lama; sekarang hanya tab di Tutup Buku Tahunan
    Route::redirect('/keuangan/tutup-buku-supplier', '/keuangan/tutup-buku')
        ->name('keuangan.tutup-buku-supplier');

    // ===========================================
    // KEUANGAN - SALDO KAS
    // ===========================================
    Route::livewire('/keuangan/saldo-kas', 'pages::transaksi.keuangan.saldo-kas.saldo-kas')
        ->name('keuangan.saldo-kas');

    // ===========================================
    // KEUANGAN - BUKU BESAR
    // ===========================================
    Route::livewire('/keuangan/buku-besar', 'pages::transaksi.keuangan.buku-besar.buku-besar')
        ->name('keuangan.buku-besar');

    // ===========================================
    // KEUANGAN - LAPORAN LABA RUGI
    // ===========================================
    Route::livewire('/keuangan/laba-rugi', 'pages::transaksi.keuangan.laba-rugi.laba-rugi')
        ->name('keuangan.laba-rugi');

    // ===========================================
    // KEUANGAN - LAPORAN NERACA
    // ===========================================
    Route::livewire('/keuangan/neraca', 'pages::transaksi.keuangan.neraca.neraca')
        ->name('keuangan.neraca');

    // ===========================================
    // MASTER AKUNTANSI - GROUP AKUN
    // ===========================================
    Route::livewire('/master/group-akun', 'pages::master.master-akuntansi.master-group-akun.master-group-akun')
        ->name('master.group-akun');

    // ===========================================
    // MASTER AKUNTANSI - AKUN
    // ===========================================
    Route::livewire('/master/akun', 'pages::master.master-akuntansi.master-akun.master-akun')
        ->name('master.akun');

    // ===========================================
    // MASTER AKUNTANSI - KONFIGURASI AKUN TRANSAKSI
    // ===========================================
    Route::livewire('/master/konf-akun-trans', 'pages::master.master-akuntansi.master-konf-akun-trans.master-konf-akun-trans')
        ->name('master.konf-akun-trans');

    // ===========================================
    // GUDANG - PENERIMAAN MEDIS
    // ===========================================
    Route::livewire('/gudang/penerimaan-medis', 'pages::transaksi.gudang.penerimaan-medis.penerimaan-medis')
        ->name('gudang.penerimaan-medis');

    Route::livewire('/gudang/transfer-stock', 'pages::transaksi.gudang.transfer-stock.transfer-stock')
        ->name('gudang.transfer-stock');

    Route::livewire('/gudang/transfer-stock-non', 'pages::transaksi.gudang.transfer-stock-non.transfer-stock-non')
        ->name('gudang.transfer-stock-non');

    // ===========================================
    // GUDANG - PENERIMAAN NON-MEDIS
    // ===========================================
    Route::livewire('/gudang/penerimaan-non-medis', 'pages::transaksi.gudang.penerimaan-non-medis.penerimaan-non-medis')
        ->name('gudang.penerimaan-non-medis');

    // ===========================================
    // GUDANG - KARTU STOCK GUDANG (warehouse)
    // ===========================================
    Route::livewire('/gudang/kartu-stock', 'pages::transaksi.gudang.kartu-stock.kartu-stock')
        ->name('gudang.kartu-stock');

    // ===========================================
    // GUDANG - KARTU STOCK APOTEK
    // ===========================================
    Route::livewire('/gudang/kartu-stock-apt', 'pages::transaksi.gudang.kartu-stock-apt.kartu-stock-apt')
        ->name('gudang.kartu-stock-apt');

    // ===========================================
    // GUDANG - KARTU STOCK OKT (komponen Kartu Stock Gudang / Apotek, disaring ke rsmst_okts)
    // ===========================================
    Route::livewire('/gudang/kartu-stock-okt', 'pages::transaksi.gudang.kartu-stock.kartu-stock')
        ->name('gudang.kartu-stock-okt');

    Route::livewire('/gudang/kartu-stock-okt-apt', 'pages::transaksi.gudang.kartu-stock-apt.kartu-stock-apt')
        ->name('gudang.kartu-stock-okt-apt');

    // ===========================================
    // GUDANG - KARTU STOCK NON-MEDIS
    // ===========================================
    Route::livewire('/gudang/kartu-stock-non', 'pages::transaksi.gudang.kartu-stock-non.kartu-stock-non')
        ->name('gudang.kartu-stock-non');

    // ===========================================
    // TRANSAKSI PENUNJANG - LABORATORIUM
    // ===========================================
    Route::livewire('/penunjang/laborat', 'pages::transaksi.penunjang.laborat.daftar-laborat')
        ->name('penunjang.laborat');

    Route::livewire('/penunjang/laborat/lab-luar', 'pages::transaksi.penunjang.laborat.lab-luar.lab-luar')
        ->name('penunjang.laborat.lab-luar');

    Route::livewire('/penunjang/radiologi/upload', 'pages::transaksi.penunjang.radiologi.upload-radiologi')
        ->name('penunjang.radiologi.upload');

    // PACS: daftar studi + viewer OHIF lewat login SIRUS (password Orthanc tetap di server).
    // Alamat viewer harus /ohif dan /dicom-web karena OHIF memakai path relatif itu.
    Route::livewire('/penunjang/pacs/worklist', 'pages::transaksi.penunjang.pacs.worklist')
        ->name('penunjang.pacs.worklist');
    Route::livewire('/penunjang/pacs/studi', 'pages::transaksi.penunjang.pacs.daftar-studi')
        ->name('penunjang.pacs.studi');
    Route::get('/ohif/{path?}', [\App\Http\Controllers\ViewerPacsController::class, 'ohif'])
        ->where('path', '[A-Za-z0-9._/@~-]*')
        ->name('pacs.viewer');
    Route::get('/dicom-web/{path}', [\App\Http\Controllers\ViewerPacsController::class, 'dicomWeb'])
        ->where('path', 'studies(/[A-Za-z0-9._/-]*)?')
        ->name('pacs.viewer.data');

    // ===========================================
    // TRANSAKSI PENUNJANG - KAMAR OPERASI
    // ===========================================
    Route::livewire('/penunjang/kamar-operasi', 'pages::transaksi.penunjang.kamar-operasi.daftar-kamar-operasi')
        ->name('penunjang.kamar-operasi');

    // ===========================================
    // SISTEM - PEMANTAUAN RUANG SERVER (Akreditasi MRMIK 2.2)
    // Dua model: suhu & kelembaban, dan akses keluar-masuk.
    // ===========================================
    Route::livewire('/sistem/pemantauan-suhu-ruang-server', 'pages::sistem.pemantauan-suhu-ruang-server.pemantauan-suhu-ruang-server')
        ->name('sistem.pemantauan-suhu-ruang-server');
    Route::livewire('/sistem/pemantauan-akses-ruang-server', 'pages::sistem.pemantauan-akses-ruang-server.pemantauan-akses-ruang-server')
        ->name('sistem.pemantauan-akses-ruang-server');

    // ===========================================
    // DATABASE MONITOR - MONITORING DASHBOARD
    // ===========================================
    Route::livewire('/database-monitor/monitoring-dashboard', 'pages::database-monitor.monitoring-dashboard.monitoring-dashboard')
        ->name('database-monitor.monitoring-dashboard');

    // ===========================================
    // DATABASE MONITOR - MONITORING MOUNT CONTROL
    // ===========================================
    Route::livewire('/database-monitor/monitoring-mount-control', 'pages::database-monitor.monitoring-mount-control.monitoring-mount-control')
        ->name('database-monitor.monitoring-mount-control');

    // ===========================================
    // DATABASE MONITOR - USER CONTROL
    // ===========================================
    Route::livewire('/database-monitor/user-control', 'pages::database-monitor.user-control.user-control')
        ->name('database-monitor.user-control');

    // ===========================================
    // DATABASE MONITOR - USER ONLINE
    // ===========================================
    Route::livewire('/database-monitor/user-online', 'pages::database-monitor.user-online.user-online')
        ->name('database-monitor.user-online');

    // ===========================================
    // DATABASE MONITOR - ROLE CONTROL
    // ===========================================
    Route::livewire('/database-monitor/role-control', 'pages::database-monitor.role-control.role-control')
        ->name('database-monitor.role-control');

    // ===========================================
    // DATABASE MONITOR - PENGATURAN INTEGRASI (BPJS, SATUSEHAT, iDRG, SIRS, ... — tabel RSMST_INTEGRASIS menimpa .env)
    // ===========================================
    Route::livewire('/database-monitor/integrasi', 'pages::database-monitor.integrasi.integrasi')
        ->name('database-monitor.integrasi');

    // ===========================================
    // DASHBOARD MANAJEMEN
    // ===========================================
    Route::livewire('/manajemen/rs/satu-sehat/monitoring-satu-sehat', 'pages::manajemen.rs.satu-sehat.monitoring-satu-sehat.monitoring-satu-sehat')
        ->name('manajemen.rs.satu-sehat.monitoring-satu-sehat');

    Route::livewire('/manajemen/rs/satu-sehat/batal-layanan-satu-sehat', 'pages::manajemen.rs.satu-sehat.batal-layanan-satu-sehat.batal-layanan-satu-sehat')
        ->name('manajemen.rs.satu-sehat.batal-layanan-satu-sehat');

    Route::livewire('/manajemen/rs/vclaim/laporan-rujukan-keluar', 'pages::manajemen.rs.vclaim.laporan-rujukan-keluar.laporan-rujukan-keluar')
        ->name('manajemen.rs.vclaim.laporan-rujukan-keluar');

    Route::livewire('/manajemen/rs/vclaim/laporan-rujukan-masuk', 'pages::manajemen.rs.vclaim.laporan-rujukan-masuk.laporan-rujukan-masuk')
        ->name('manajemen.rs.vclaim.laporan-rujukan-masuk');

    Route::livewire('/manajemen/rs/rekam-medis/arsip-modul-dokumen', 'pages::manajemen.rs.rekam-medis.arsip-modul-dokumen.arsip-modul-dokumen')
        ->name('manajemen.rs.rekam-medis.arsip-modul-dokumen');

    // Monitoring klaim Apotek Online BPJS — rekap per periode (apotek_monitoring_klaim)
    Route::livewire('/manajemen/rs/apotek-online/laporan-klaim', 'pages::manajemen.rs.apotek-online.laporan-klaim-apotek.laporan-klaim-apotek')
        ->name('manajemen.rs.apotek-online.laporan-klaim');

    Route::livewire('/manajemen/laporan-diagnosa/hitung-diagnosa', 'pages::manajemen.laporan-diagnosa.hitung-diagnosa.hitung-diagnosa')
        ->name('manajemen.laporan-diagnosa.hitung-diagnosa');

    Route::livewire('/database-monitor/log-bpjs', 'pages::database-monitor.log-bpjs.log-bpjs')
        ->name('database-monitor.log-bpjs');

    Route::livewire('/database-monitor/log-cetak', 'pages::database-monitor.log-cetak.log-cetak')
        ->name('database-monitor.log-cetak');

    Route::livewire('/database-monitor/log-akses-rekam-medis-pasien', 'pages::database-monitor.log-akses-rekam-medis-pasien.log-akses-rekam-medis-pasien')
        ->name('database-monitor.log-akses-rekam-medis-pasien');

    Route::livewire('/database-monitor/monitor-server', 'pages::database-monitor.monitor-server.monitor-server')
        ->name('database-monitor.monitor-server');

    Route::livewire('/manajemen/rs/tu/pendapatan-jasa-dokter', 'pages::manajemen.rs.tu.pendapatan-jasa-dokter.pendapatan-jasa-dokter')
        ->name('manajemen.rs.tu.pendapatan-jasa-dokter');

    Route::livewire('/manajemen/rs/tu/pendapatan-jasa-medis', 'pages::manajemen.rs.tu.pendapatan-jasa-medis.pendapatan-jasa-medis')
        ->name('manajemen.rs.tu.pendapatan-jasa-medis');

    Route::livewire('/manajemen/rs/tu/pendapatan-jasa-karyawan', 'pages::manajemen.rs.tu.pendapatan-jasa-karyawan.pendapatan-jasa-karyawan')
        ->name('manajemen.rs.tu.pendapatan-jasa-karyawan');

    Route::livewire('/manajemen/rs/tu/pendapatan-rs', 'pages::manajemen.rs.tu.pendapatan-rs.pendapatan-rs')
        ->name('manajemen.rs.tu.pendapatan-rs');

    Route::livewire('/manajemen/rs/tu/piutang-pasien', 'pages::manajemen.rs.tu.piutang-pasien.piutang-pasien')
        ->name('manajemen.rs.tu.piutang-pasien');

    Route::livewire('/manajemen/rs/tu/laporan-operasi', 'pages::manajemen.rs.tu.laporan-operasi.laporan-operasi')
        ->name('manajemen.rs.tu.laporan-operasi');

    // Menggantikan Slip Gaji Dokter (/manajemen/rs/tu/gaji-dokter) sejak penggajian dokter diproses di SIAP, 2026-11.
    Route::livewire('/manajemen/rs/tu/monitoring-jasa-dokter', 'pages::manajemen.rs.tu.monitoring-jasa-dokter.monitoring-jasa-dokter')
        ->name('manajemen.rs.tu.monitoring-jasa-dokter');

    Route::livewire('/manajemen/mutasi-obat', 'pages::manajemen.mutasi-obat.mutasi-obat')
        ->name('manajemen.mutasi-obat');

    Route::livewire('/manajemen/transfer-antar-ruangan', 'pages::manajemen.transfer-antar-ruangan.transfer-antar-ruangan')
        ->name('manajemen.transfer-antar-ruangan');

    Route::livewire('/manajemen/rs/rj/laporan-task-id-rj', 'pages::manajemen.rs.rj.laporan-task-id-rj.laporan-task-id-rj')
        ->name('manajemen.rs.rj.laporan-task-id-rj');

    Route::livewire('/manajemen/rs/rj/evaluasi-dokter-rj', 'pages::manajemen.rs.rj.evaluasi-dokter-rj.evaluasi-dokter-rj')
        ->name('manajemen.rs.rj.evaluasi-dokter-rj');

    Route::livewire('/manajemen/rs/ugd/laporan-task-id-ugd', 'pages::manajemen.rs.ugd.laporan-task-id-ugd.laporan-task-id-ugd')
        ->name('manajemen.rs.ugd.laporan-task-id-ugd');

    Route::livewire('/manajemen/rs/rj/laporan-kunjungan-rj', 'pages::manajemen.rs.rj.laporan-kunjungan-rj.laporan-kunjungan-rj')
        ->name('manajemen.rs.rj.laporan-kunjungan-rj');

    Route::livewire('/manajemen/rs/rj/laporan-hak-kelas-rj', 'pages::manajemen.rs.rj.laporan-hak-kelas-rj.laporan-hak-kelas-rj')
        ->name('manajemen.rs.rj.laporan-hak-kelas-rj');

    Route::livewire('/manajemen/rs/ugd/laporan-hak-kelas-ugd', 'pages::manajemen.rs.ugd.laporan-hak-kelas-ugd.laporan-hak-kelas-ugd')
        ->name('manajemen.rs.ugd.laporan-hak-kelas-ugd');

    Route::livewire('/manajemen/rs/ri/laporan-hak-kelas-ri', 'pages::manajemen.rs.ri.laporan-hak-kelas-ri.laporan-hak-kelas-ri')
        ->name('manajemen.rs.ri.laporan-hak-kelas-ri');

    Route::livewire('/manajemen/rs/ri/laporan-keterangan-keluar-ri', 'pages::manajemen.rs.ri.laporan-keterangan-keluar-ri.laporan-keterangan-keluar-ri')
        ->name('manajemen.rs.ri.laporan-keterangan-keluar-ri');

    Route::livewire('/manajemen/rs/ugd/laporan-kunjungan-ugd', 'pages::manajemen.rs.ugd.laporan-kunjungan-ugd.laporan-kunjungan-ugd')
        ->name('manajemen.rs.ugd.laporan-kunjungan-ugd');

    Route::livewire('/manajemen/rs/ri/laporan-kunjungan-ri', 'pages::manajemen.rs.ri.laporan-kunjungan-ri.laporan-kunjungan-ri')
        ->name('manajemen.rs.ri.laporan-kunjungan-ri');

    Route::livewire('/manajemen/rs/ri/laporan-surveilans-hais', 'pages::manajemen.rs.ri.laporan-surveilans-hais.laporan-surveilans-hais')
        ->name('manajemen.rs.ri.laporan-surveilans-hais');

    Route::livewire('/manajemen/sirs/ri/laporan-rl-3-2-rawat-inap', 'pages::manajemen.sirs.ri.laporan-rl-3-2-rawat-inap.laporan-rl-3-2-rawat-inap')
        ->name('manajemen.sirs.ri.laporan-rl-3-2-rawat-inap');

    Route::livewire('/manajemen/sirs/ugd/laporan-rl-3-3-rawat-darurat', 'pages::manajemen.sirs.ugd.laporan-rl-3-3-rawat-darurat.laporan-rl-3-3-rawat-darurat')
        ->name('manajemen.sirs.ugd.laporan-rl-3-3-rawat-darurat');

    Route::livewire('/manajemen/sirs/rj/laporan-rl-3-4-pengunjung', 'pages::manajemen.sirs.rj.laporan-rl-3-4-pengunjung.laporan-rl-3-4-pengunjung')
        ->name('manajemen.sirs.rj.laporan-rl-3-4-pengunjung');

    Route::livewire('/manajemen/sirs/rj/laporan-rl-3-5-kunjungan', 'pages::manajemen.sirs.rj.laporan-rl-3-5-kunjungan.laporan-rl-3-5-kunjungan')
        ->name('manajemen.sirs.rj.laporan-rl-3-5-kunjungan');

    Route::livewire('/manajemen/sirs/penunjang/laporan-rl-3-8-laboratorium', 'pages::manajemen.sirs.penunjang.laporan-rl-3-8-laboratorium.laporan-rl-3-8-laboratorium')
        ->name('manajemen.sirs.penunjang.laporan-rl-3-8-laboratorium');

    Route::livewire('/manajemen/sirs/penunjang/laporan-rl-3-9-radiologi', 'pages::manajemen.sirs.penunjang.laporan-rl-3-9-radiologi.laporan-rl-3-9-radiologi')
        ->name('manajemen.sirs.penunjang.laporan-rl-3-9-radiologi');

    Route::livewire('/manajemen/sirs/rj/laporan-rl-3-15-kesehatan-jiwa', 'pages::manajemen.sirs.rj.laporan-rl-3-15-kesehatan-jiwa.laporan-rl-3-15-kesehatan-jiwa')
        ->name('manajemen.sirs.rj.laporan-rl-3-15-kesehatan-jiwa');

    Route::livewire('/manajemen/sirs/ri/laporan-rl-3-19-cara-bayar', 'pages::manajemen.sirs.ri.laporan-rl-3-19-cara-bayar.laporan-rl-3-19-cara-bayar')
        ->name('manajemen.sirs.ri.laporan-rl-3-19-cara-bayar');

    Route::livewire('/manajemen/sirs/ri/laporan-rl-4-1-morbiditas', 'pages::manajemen.sirs.ri.laporan-rl-4-1-morbiditas.laporan-rl-4-1-morbiditas')
        ->name('manajemen.sirs.ri.laporan-rl-4-1-morbiditas');

    Route::livewire('/manajemen/sirs/ri/laporan-rl-4-2-10besar', 'pages::manajemen.sirs.ri.laporan-rl-4-2-10besar.laporan-rl-4-2-10besar')
        ->name('manajemen.sirs.ri.laporan-rl-4-2-10besar');

    Route::livewire('/manajemen/sirs/ri/laporan-rl-4-3-10besar-mati', 'pages::manajemen.sirs.ri.laporan-rl-4-3-10besar-mati.laporan-rl-4-3-10besar-mati')
        ->name('manajemen.sirs.ri.laporan-rl-4-3-10besar-mati');

    Route::livewire('/manajemen/sirs/rj/laporan-rl-5-1-morbiditas', 'pages::manajemen.sirs.rj.laporan-rl-5-1-morbiditas.laporan-rl-5-1-morbiditas')
        ->name('manajemen.sirs.rj.laporan-rl-5-1-morbiditas');

    Route::livewire('/manajemen/sirs/rj/laporan-rl-5-3-10besar-kunjungan', 'pages::manajemen.sirs.rj.laporan-rl-5-3-10besar-kunjungan.laporan-rl-5-3-10besar-kunjungan')
        ->name('manajemen.sirs.rj.laporan-rl-5-3-10besar-kunjungan');

    Route::livewire('/manajemen/rs/penunjang/lab/laporan-permintaan-lab', 'pages::manajemen.rs.penunjang.lab.laporan-permintaan-lab.laporan-permintaan-lab')
        ->name('manajemen.rs.penunjang.lab.laporan-permintaan-lab');

    Route::livewire('/manajemen/rs/penunjang/rad/laporan-permintaan-rad', 'pages::manajemen.rs.penunjang.rad.laporan-permintaan-rad.laporan-permintaan-rad')
        ->name('manajemen.rs.penunjang.rad.laporan-permintaan-rad');

    Route::livewire('/manajemen/rs/penunjang/ok/laporan-kasus-operasi', 'pages::manajemen.rs.penunjang.ok.laporan-kasus-operasi.laporan-kasus-operasi')
        ->name('manajemen.rs.penunjang.ok.laporan-kasus-operasi');

    Route::livewire('/manajemen/rs/penunjang/lab/laporan-pemeriksaan-lab', 'pages::manajemen.rs.penunjang.lab.laporan-pemeriksaan-lab.laporan-pemeriksaan-lab')
        ->name('manajemen.rs.penunjang.lab.laporan-pemeriksaan-lab');

    Route::livewire('/manajemen/rs/penunjang/lab/laporan-pemeriksaan-dalam-luar', 'pages::manajemen.rs.penunjang.lab.laporan-pemeriksaan-dalam-luar.laporan-pemeriksaan-dalam-luar')
        ->name('manajemen.rs.penunjang.lab.laporan-pemeriksaan-dalam-luar');

    Route::livewire('/manajemen/rs/penunjang/lab/laporan-nilai-kritis', 'pages::manajemen.rs.penunjang.lab.laporan-nilai-kritis.laporan-nilai-kritis')
        ->name('manajemen.rs.penunjang.lab.laporan-nilai-kritis');

    Route::livewire('/manajemen/rs/penunjang/rad/laporan-pemeriksaan-rad', 'pages::manajemen.rs.penunjang.rad.laporan-pemeriksaan-rad.laporan-pemeriksaan-rad')
        ->name('manajemen.rs.penunjang.rad.laporan-pemeriksaan-rad');

    Route::livewire('/manajemen/rs/penunjang/rad/laporan-pemeriksaan-rad-detail', 'pages::manajemen.rs.penunjang.rad.laporan-pemeriksaan-rad-detail.laporan-pemeriksaan-rad-detail')
        ->name('manajemen.rs.penunjang.rad.laporan-pemeriksaan-rad-detail');
});


Route::middleware('auth')->group(function () {
    // Gambar tutorial (docs/tutorial/img) — bukan data pasien; cukup login.
    Route::get('/bantuan/tutorial-gambar/{berkas}', function (string $berkas) {
        abort_unless(preg_match(\App\Support\Tutorial\Tutorial::POLA_GAMBAR, $berkas) === 1, 404);
        $path = base_path(\App\Support\Tutorial\Tutorial::FOLDER . '/img/' . $berkas);
        abort_unless(is_file($path), 404);

        return response()->file($path, ['Cache-Control' => 'private, max-age=86400']);
    })->name('bantuan.tutorial.gambar');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__ . '/auth.php';

/*
|--------------------------------------------------------------------------
| REDIRECT URL LAMA -> BARU (penyeragaman prefix, docs/standar-struktur-folder.md §7)
|--------------------------------------------------------------------------
| Petugas menyimpan URL lama di bookmark & pintasan browser. Redirect ini menjaga
| keduanya tetap bekerja. Sengaja 302 (default Route::redirect), BUKAN 301: 301
| di-cache permanen oleh browser, jadi kalau nanti ada penyesuaian lagi, pengguna
| yang sudah pernah membuka URL lama akan sulit dilepas dari cache-nya.
|
| Boleh dihapus kalau sudah yakin tidak ada lagi yang memakai URL lama.
*/

Route::redirect('/rawat-jalan/daftar', '/rj/daftar');
Route::redirect('/rawat-jalan/pelayanan', '/rj/pelayanan');
Route::redirect('/rawat-jalan/daftar-bulanan', '/rj/daftar-bulanan');
Route::redirect('/rawat-jalan/booking', '/rj/booking');
Route::redirect('/jadwal-kontrol', '/kontrol/jadwal-kontrol');
Route::redirect('/transaksi/rj/antrian-apotek-rj', '/rj/antrian-apotek');
Route::redirect('/transaksi/rj/antrian-kasir-rj', '/rj/antrian-kasir');
Route::redirect('/transaksi/ugd/antrian-apotek-ugd', '/ugd/antrian-apotek');
Route::redirect('/transaksi/ugd/antrian-kasir-ugd', '/ugd/antrian-kasir');
Route::redirect('/transaksi/apotek', '/apotek');
Route::redirect('/transaksi/kasir', '/kasir');
Route::redirect('/transaksi/casemix', '/casemix');
Route::redirect('/transaksi/ri-resep/antrian-ri-resep', '/ri-resep/antrian');
Route::redirect('/transaksi/kasir/antrian-kasir-ri', '/kasir/antrian-ri');
Route::redirect('/transaksi/kasir/daftar-kasir-ri', '/kasir/daftar-ri');
Route::redirect('/transaksi/penunjang/laborat', '/penunjang/laborat');
Route::redirect('/transaksi/penunjang/laborat/lab-luar', '/penunjang/laborat/lab-luar');
Route::redirect('/transaksi/penunjang/radiologi/upload', '/penunjang/radiologi/upload');
Route::redirect('/transaksi/penunjang/kamar-operasi', '/penunjang/kamar-operasi');
Route::redirect('/ri/update-tt-ri', '/ri/update-tt');
