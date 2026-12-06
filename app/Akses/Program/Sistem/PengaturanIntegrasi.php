<?php

/*
 * Hak akses program "Pengaturan Integrasi" — kelompok Sistem (urutan & judul: _kelompok.php).
 * Format & pedoman: App\Support\ProgramAkses, docs/standar-hak-akses.md.
 */

return [
    'nama' => 'Pengaturan Integrasi',
    'menu' => [
        ['group' => 'Sistem', 'groupOrder' => 15, 'order' => 4, 'route' => 'database-monitor.integrasi', 'aksi' => ['lihat', 'ubah'], 'title' => 'Pengaturan Integrasi', 'desc' => 'Koneksi aplikasi luar: BPJS, SATUSEHAT, iDRG, SIRS, DINKES, Orthanc, Mindray (menimpa .env)', 'roles' => ['admin'], 'badge' => 'INT'],
    ],
];
