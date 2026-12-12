<?php

/*
 * Hak akses program "Akses Rekam Medis Pasien" — kelompok Casemix (urutan & judul: _kelompok.php).
 * Antrean persetujuan permintaan pasien melihat rekam medisnya lewat halaman publik /rekam-medis-saya.
 * Tombol Setujui / Tolak / Buat Ulang Link / Cabut dijaga hak khusus 'setujui'.
 * Format & pedoman: App\Support\ProgramAkses, docs/standar-hak-akses.md.
 */

return [
    'nama' => 'Akses Rekam Medis Pasien',
    'menu' => [
        ['group' => 'Casemix', 'groupOrder' => 8, 'order' => 10, 'route' => 'casemix.akses-rekam-medis-pasien', 'aksi' => ['lihat'], 'khusus' => ['setujui' => ['Setujui / Tolak / Buat Ulang Link / Cabut', ['admin', 'manager medis']]], 'title' => 'Akses Rekam Medis Pasien', 'desc' => 'Persetujuan permintaan pasien melihat rekam medisnya secara daring — link aktif 10 menit setelah dibuka', 'roles' => ['admin', 'manager medis', 'mr'], 'badge' => 'RM-PASIEN'],
    ],
];
