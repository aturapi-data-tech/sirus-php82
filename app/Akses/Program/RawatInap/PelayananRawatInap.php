<?php

/*
 * Hak akses program "Pelayanan Rawat Inap" — kelompok Rawat Inap (urutan & judul: _kelompok.php).
 * Format & pedoman: App\Support\ProgramAkses, docs/standar-hak-akses.md.
 *
 * Dipecah dari Daftar Rawat Inap 2026-12-24 (pola RJ/UGD: Daftar = admisi, Pelayanan = EMR).
 * Tombol Rekam Medis & Administrasi PINDAH ke sini (hak ri.daftar.* lama dihapus); Modul Dokumen ada di
 * keduanya (admisi mengisi General Consent di Daftar RI). Pindah Kamar (ri.pindahKamar), Kirim iDRG
 * (idrg.kirim), Rekonsiliasi Obat & Cek Jumlah Record tetap memakai gate aksi masing-masing.
 * roles menu = gabungan pemegang tombol-tombol itu (termasuk Mr/Tu untuk pindah kamar, Casemix/Tu untuk iDRG).
 */

return [
    'nama' => 'Pelayanan Rawat Inap',
    'menu' => [
        ['group' => 'Rawat Inap', 'groupOrder' => 7, 'order' => 2, 'route' => 'ri.pelayanan', 'aksi' => ['lihat'], 'khusus' => ['bukaRekamMedis' => ['Buka Rekam Medis', ['admin', 'apoteker', 'casemix', 'dokter', 'gizi', 'laboratorium', 'perawat', 'radiologi']], 'bukaModulDokumen' => ['Buka Modul Dokumen', ['admin', 'casemix', 'dokter', 'gizi', 'laboratorium', 'mr', 'perawat', 'radiologi', 'supervisor tu', 'tu']], 'bukaAdministrasi' => ['Buka Administrasi', ['admin', 'casemix', 'gizi', 'perawat', 'tu']]], 'title' => 'Pelayanan Rawat Inap', 'desc' => 'EMR ruangan — rekam medis, dokumen, administrasi, pindah kamar & iDRG pasien rawat inap', 'roles' => ['admin', 'manager medis', 'manager umum', 'supervisor tu', 'mr', 'perawat', 'dokter', 'casemix', 'tu', 'apoteker', 'gizi', 'laboratorium', 'radiologi'], 'badge' => 'PEL-RI'],
    ],
];
