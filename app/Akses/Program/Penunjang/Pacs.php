<?php

/*
 * Hak akses program "PACS (Gambar Radiologi)" — kelompok Penunjang (urutan & judul: _kelompok.php).
 * Format & pedoman: App\Support\ProgramAkses, docs/standar-hak-akses.md.
 * Viewer gambar (route pacs.viewer & pacs.viewer.data) ikut hak Lihat salah satu halaman ini (AksesHalaman::INDUK).
 */

return [
    'nama' => 'PACS (Gambar Radiologi)',
    'menu' => [
        // Tombol Kirim & Sinkron di Worklist memakai hak khusus halaman Daftar Studi di bawah.
        ['group' => 'Penunjang', 'groupOrder' => 10, 'order' => 3.4, 'route' => 'penunjang.pacs.worklist', 'aksi' => ['lihat'], 'title' => 'PACS - Worklist', 'desc' => 'Order radiologi hari ini: tahap foto, kirim gambar ke SATUSEHAT, dan bacaan', 'roles' => ['admin', 'manager medis', 'supervisor penunjang', 'radiologi', 'dokter'], 'badge' => 'PACS'],
        ['group' => 'Penunjang', 'groupOrder' => 10, 'order' => 3.5, 'route' => 'penunjang.pacs.studi', 'aksi' => ['lihat'], 'khusus' => ['sinkron' => ['Sinkron dari Orthanc', ['admin', 'supervisor penunjang', 'radiologi']], 'kirim' => ['Kirim gambar ke SATUSEHAT (DICOM Router)', ['admin', 'supervisor penunjang', 'radiologi']]], 'title' => 'PACS - Daftar Studi', 'desc' => 'Arsip gambar radiologi (DICOM): cari, lihat, dan kirim ke SATUSEHAT', 'roles' => ['admin', 'manager medis', 'supervisor penunjang', 'radiologi', 'dokter'], 'badge' => 'PACS'],
    ],
];
