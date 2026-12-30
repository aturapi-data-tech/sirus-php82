<?php

/*
 * Hak akses program "Pendaftaran Rawat Inap" — kelompok Rawat Inap (urutan & judul: _kelompok.php).
 * Format & pedoman: App\Support\ProgramAkses, docs/standar-hak-akses.md.
 *
 * 2026-12-24: menu dibatasi admisi seperti Daftar RJ/UGD (admin, manager umum, supervisor tu, mr). Dokter/perawat/PPA lain
 * bekerja di Pelayanan RI; Casemix/Tu: Berkas BPJS di Daftar RI Bulanan, Coding di tab modal Rekam Medis RI.
 * Produksi: centang lama tak berubah sendiri → sesudah deploy jalankan `php artisan akses:sinkron --ulang=ri.daftar`.
 */

use App\Services\AppMenu;

return [
    'nama' => 'Pendaftaran Rawat Inap',
    'menu' => [
        ['group' => 'Rawat Inap', 'groupOrder' => 7, 'order' => 1, 'route' => 'ri.daftar', 'khusus' => ['bukaModulDokumen' => ['Buka Modul Dokumen', ['admin', 'casemix', 'dokter', 'gizi', 'laboratorium', 'mr', 'perawat', 'radiologi', 'supervisor tu', 'tu']], 'bukaBerkasBpjs' => ['Buka Berkas BPJS', ['admin', 'casemix', 'mr', 'tu']], 'batalTaskId99' => ['Batal kunjungan (TaskID 99)', ['admin', 'manager medis', 'manager umum']]], 'aksi' => ['lihat', 'tambah', 'ubah'], 'rolesAksi' => ['tambah' => AppMenu::ROLES_PENDAFTARAN, 'ubah' => AppMenu::ROLES_PENDAFTARAN], 'title' => 'Daftar Rawat Inap', 'desc' => 'Pendaftaran, SEP/SPRI, berkas BPJS & SATUSEHAT pasien rawat inap (EMR di Pelayanan Rawat Inap)', 'roles' => ['admin', 'manager medis', 'manager umum', 'supervisor tu', 'mr'], 'badge' => 'RI'],
    ],
];
