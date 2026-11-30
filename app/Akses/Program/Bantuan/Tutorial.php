<?php

/*
 * Hak akses program "Tutorial" — kelompok Bantuan. Isi tutorial: docs/tutorial/NN-*.md (pola siklik-php82).
 * Semua role petugas pelayanan boleh membaca (centang awal); atur di Role Control bila perlu.
 */

return [
    'nama' => 'Tutorial',
    'menu' => [
        ['group' => 'Bantuan', 'groupOrder' => 16, 'order' => 1, 'route' => 'bantuan.tutorial', 'aksi' => ['lihat'], 'title' => 'Tutorial SIRUS', 'desc' => 'Belajar memakai SIRUS langkah demi langkah: pendaftaran, EMR, penunjang, UGD, rawat inap, kamar operasi, transfer', 'roles' => ['admin', 'manager umum', 'manager medis', 'dokter', 'perawat', 'mr', 'casemix', 'apoteker', 'laboratorium', 'radiologi', 'supervisor penunjang', 'tu', 'supervisor tu'], 'badge' => 'TUT'],
    ],
];
