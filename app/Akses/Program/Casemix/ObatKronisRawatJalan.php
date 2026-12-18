<?php

/*
 * Hak akses program "Obat Kronis Rawat Jalan" — kelompok Casemix (urutan & judul: _kelompok.php).
 * Halaman sendiri (bukan hanya tab Casemix) supaya Apoteker bisa membukanya tanpa melihat tab Casemix lain;
 * tab Obat Kronis di Casemix mengikuti hak Lihat halaman ini.
 * Tombol "Apotek Online" per kunjungan (klaim obat ke BPJS apotek-rest) = khusus kirimApotekOnline;
 * menggantikan halaman lama Apotek Online RJ (apotek-online.rj) yang dihapus.
 * Format & pedoman: App\Support\ProgramAkses, docs/standar-hak-akses.md.
 */

return [
    'nama' => 'Obat Kronis Rawat Jalan',
    'menu' => [
        ['group' => 'Casemix', 'groupOrder' => 8, 'order' => 9, 'route' => 'casemix.kronis-rj', 'aksi' => ['lihat'], 'khusus' => ['kirimApotekOnline' => ['Kirim klaim Apotek Online BPJS', ['admin', 'apoteker', 'casemix']]], 'title' => 'Obat Kronis Rawat Jalan', 'desc' => 'Rekap kunjungan obat kronis RJ per bulan — model lama (KR) & model baru (split BPJS)', 'roles' => ['admin', 'manager umum', 'casemix', 'tu', 'apoteker'], 'badge' => 'KRONIS'],
    ],
];
