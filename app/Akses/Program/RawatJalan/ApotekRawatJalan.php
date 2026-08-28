<?php

/*
 * Hak akses program "Apotek Rawat Jalan" — kelompok Rawat Jalan (urutan & judul: _kelompok.php).
 * Format & pedoman: App\Support\ProgramAkses, docs/standar-hak-akses.md.
 */

return [
    'nama' => 'Apotek Rawat Jalan',
    'menu' => [
        ['group' => 'Apotek', 'groupOrder' => 9, 'order' => 2, 'route' => 'rj.antrian-apotek', 'aksi' => ['lihat'], 'khusus' => ['taskIdApotek' => ['Catat TaskID 6/7 (masuk/keluar apotek)', ['admin', 'apoteker']], 'bukaAdministrasi' => ['Buka Administrasi', ['admin', 'apoteker', 'casemix', 'perawat']], 'bukaRekamMedis' => ['Lihat Rekam Medis (baca saja)', ['admin', 'apoteker', 'manager medis']]], 'title' => 'Antrian Apotek RJ', 'desc' => 'Antrian apotek khusus pasien rawat jalan', 'roles' => ['admin', 'apoteker', 'manager medis'], 'badge' => 'APT-RJ'],
        ['group' => 'Apotek', 'groupOrder' => 9, 'order' => 6, 'route' => 'rj.pasien-iter', 'aksi' => ['lihat', 'tambah'], 'rolesAksi' => ['tambah' => ['admin', 'apoteker']], 'khusus' => ['bukaAdministrasi' => ['Buka Administrasi sesudah Salin', ['admin', 'apoteker']]], 'title' => 'Pasien Iter RJ', 'desc' => 'Resep iter rawat jalan & riwayat pengambilannya — salin menjadi kunjungan pengambilan berikutnya', 'roles' => ['admin', 'apoteker', 'manager medis'], 'badge' => 'ITER'],
        ['group' => 'Apotek', 'groupOrder' => 9, 'order' => 7, 'route' => 'apotek-online.rj', 'aksi' => ['lihat'], 'title' => 'Apotek Online RJ', 'desc' => 'Klaim obat PRB/kronis/kemoterapi ke BPJS — resep RJ ber-SEP, harian & bulanan', 'roles' => ['admin', 'apoteker', 'manager medis'], 'badge' => 'APT-ONL'],
        ['group' => 'Apotek', 'groupOrder' => 9, 'order' => 8, 'route' => 'apotek-online.referensi', 'aksi' => ['lihat'], 'title' => 'Referensi Apotek Online', 'desc' => 'Penelusuran data acuan BPJS — setting apotek, faskes, poli, spesialis, obat DPHO & riwayat obat peserta', 'roles' => ['admin', 'apoteker', 'manager medis'], 'badge' => 'APT-ONL'],
        ['group' => 'Apotek', 'groupOrder' => 9, 'order' => 9, 'route' => 'manajemen.rs.apotek-online.laporan-klaim', 'aksi' => ['lihat'], 'title' => 'Laporan Klaim Apotek Online', 'desc' => 'Monitoring rekap klaim obat PRB/kronis/kemo ke BPJS per periode + unduh CSV', 'roles' => ['admin', 'apoteker', 'manager medis'], 'badge' => 'APT-ONL'],
    ],
];
