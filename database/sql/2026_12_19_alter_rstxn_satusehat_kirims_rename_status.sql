-- database/sql/2026_12_19_alter_rstxn_satusehat_kirims_rename_status.sql
-- ===============================================================
-- Status kirim SATUSEHAT: kolom STATUS diganti nama menjadi STATUS_KIRIM
--
-- MASALAH:
--   Nama kolom STATUS terlalu umum. Tabel ini di-join dengan rstxn_rjhdrs
--   (yang juga punya banyak kolom status) di Monitoring Pengiriman SATUSEHAT,
--   jadi programmer harus menebak status apa yang dimaksud.
--
-- PERUBAHAN:
--   RSTXN_SATUSEHAT_KIRIMS.STATUS -> STATUS_KIRIM. Isi, tipe, dan data tidak
--   berubah. Nilainya: BERHASIL / GAGAL / MENUNGGU / DILEWATI (baru — data
--   opsional kosong, tidak ada yang dikirim).
--   Indeks IX_SATUSEHAT_KIRIMS_STATUS ikut otomatis (Oracle memindahkan nama
--   kolom di indeks).
--
-- ⚠️  HANYA untuk environment yang SUDAH memasang docs/ddl-satusehat-kirim.sql
--     versi lama (kolom masih bernama STATUS) — PRODUKSI termasuk.
--     Environment yang belum pernah memasang tabelnya: cukup jalankan
--     docs/ddl-satusehat-kirim.sql BAGIAN A (sudah memakai STATUS_KIRIM).
--
-- ⚠️  WAKTU: jalankan BERSAMAAN dengan deploy kode yang memakai STATUS_KIRIM,
--     jangan lebih awal. Kode lama (main ec19c1109) masih menulis kolom STATUS.
--     Urutan di produksi:
--       1. git pull (kode baru)
--       2. jalankan skrip ini
--       3. php artisan config:clear && php artisan view:clear
--       4. php artisan horizon:terminate   (worker memuat kode baru)
--     Selama jeda 1 -> 2: status kirim tidak tercatat (hanya log) dan tab Status
--     Kirim error ORA-00904. Kirim ke SATUSEHAT sendiri TIDAK terganggu.
--
--     ORA-00054 (resource busy) saat ALTER = worker sedang menulis baris -> ulangi.
--     ORA-00957 / ORA-00904 saat ALTER = sudah pernah diganti -> lihat cek di bawah.
--
--     Lokal (dev, localhost) sudah dijalankan 19/12/2026.
-- ===============================================================

-- 1. Cek dulu: harus muncul STATUS, dan TIDAK ada STATUS_KIRIM.
--    Bila yang muncul STATUS_KIRIM -> sudah pernah diganti, JANGAN lanjut.
SELECT column_name, data_type, data_length, nullable FROM user_tab_columns
 WHERE table_name = 'RSTXN_SATUSEHAT_KIRIMS' AND column_name IN ('STATUS', 'STATUS_KIRIM');

-- 2. Catat jumlah baris per status SEBELUM (untuk dibandingkan di langkah 4).
SELECT status, COUNT(*) AS jumlah FROM rstxn_satusehat_kirims GROUP BY status ORDER BY status;

-- 3. Ganti nama.
ALTER TABLE rstxn_satusehat_kirims RENAME COLUMN status TO status_kirim;

-- 4. Verifikasi
--    a. Kolom: harus STATUS_KIRIM, VARCHAR2(10), NOT NULL (N).
SELECT column_name, data_type, data_length, nullable FROM user_tab_columns
 WHERE table_name = 'RSTXN_SATUSEHAT_KIRIMS' AND column_name IN ('STATUS', 'STATUS_KIRIM');

--    b. Indeks: IX_SATUSEHAT_KIRIMS_STATUS harus berisi STATUS_KIRIM lalu WAKTU_TERAKHIR.
SELECT index_name, column_name, column_position FROM user_ind_columns
 WHERE table_name = 'RSTXN_SATUSEHAT_KIRIMS' AND index_name = 'IX_SATUSEHAT_KIRIMS_STATUS'
 ORDER BY column_position;

--    c. Jumlah per status harus SAMA dengan langkah 2.
SELECT status_kirim, COUNT(*) AS jumlah FROM rstxn_satusehat_kirims GROUP BY status_kirim ORDER BY status_kirim;


-- ===============================================================
-- BATAL (hanya bila kode baru ditarik kembali ke main ec19c1109):
-- ALTER TABLE rstxn_satusehat_kirims RENAME COLUMN status_kirim TO status;
-- ===============================================================
