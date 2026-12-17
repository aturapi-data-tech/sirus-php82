-- database/sql/2026_12_17_alter_rstxn_rjhdrs_add_rj_no_iter_asal.sql
-- ===============================================================
-- Resep iter RJ: kunjungan ulangan mencatat resep asalnya
--
-- MASALAH:
--   Pasien iter yang datang lagi didaftarkan sebagai kunjungan baru dengan
--   "ITER" diketik di No SEP. Tidak ada hubungan ke resep asal, jadi sisa
--   jatah ulangan tidak bisa dihitung.
--
-- PERUBAHAN:
--   rstxn_rjhdrs.rj_no_iter_asal = rj_no kunjungan RESEP ASLI (bukan ulangan
--   sebelumnya). NULL = kunjungan biasa / resep aslinya sendiri.
--   Sisa jatah = rstxn_rjobats.iter_qty resep asli - jumlah kunjungan ulangan
--   yang tidak batal (App\Support\ResepIter).
--
-- ⚠️  Jalankan di SETIAP environment (dev dan produksi). Aman dijalankan sebelum
--     atau sesudah rilis kode: selama kolom belum ada, tab Pasien Iter hanya
--     menampilkan pemberitahuan dan cetakan Resep Iter tetap seperti biasa.
--     Jalankan saat pelayanan sepi: rstxn_rjhdrs tabel yang ramai, jadi ALTER
--     bisa ditolak ORA-00054 (tabel sedang dipakai) -> ulangi saja. View yang
--     bergantung sempat INVALID lalu dikompilasi ulang sendiri saat dibaca.
-- ===============================================================

-- Cek dulu: harus 0 baris (kolom belum ada)
SELECT column_name FROM user_tab_columns
 WHERE table_name = 'RSTXN_RJHDRS' AND column_name = 'RJ_NO_ITER_ASAL';

ALTER TABLE rstxn_rjhdrs ADD (rj_no_iter_asal NUMBER(10));

CREATE INDEX rstxn_rjhdrs_iter_asal_i ON rstxn_rjhdrs (rj_no_iter_asal);

-- Verifikasi
SELECT column_name, data_type, data_precision, nullable FROM user_tab_columns
 WHERE table_name = 'RSTXN_RJHDRS' AND column_name = 'RJ_NO_ITER_ASAL';
