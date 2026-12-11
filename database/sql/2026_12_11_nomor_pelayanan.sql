-- database/sql/2026_12_11_nomor_pelayanan.sql
-- ===============================================================
-- Nomor pelayanan (App\Support\NomorPelayanan)
--   yyyymmddhh24 + 4 karakter acak + RJ / JKN / UGD / RI
--
-- PERUBAHAN:
--   1. rstxn_rihdrs mendapat kolom nobooking (RJ & UGD sudah punya).
--      Nomor RI lama tetap hanya ada di datadaftarri_json, tidak diisi mundur.
--   2. Indeks nobooking supaya pengecekan nomor terpakai & pencarian
--      kode booking tidak membaca seluruh tabel.
--
-- Indeks SENGAJA tidak UNIQUE: data lama (YmdHis) sudah memuat nomor
-- kembar, jadi CREATE UNIQUE INDEX pasti gagal (ORA-01452).
--
-- ⚠️  WAJIB dijalankan di SETIAP environment SEBELUM kode baru dipakai.
--     Pendaftaran RI dan transfer UGD ke RI menulis rstxn_rihdrs.nobooking;
--     kolom yang belum ada = ORA-00904 dan pasien RI tidak bisa disimpan.
--
-- ⚠️  CREATE INDEX menahan simpan ke tabelnya selama dibangun.
--     Di produksi jalankan saat pelayanan sepi.
-- ===============================================================

-- Cek dulu: harus 0 baris
SELECT column_name FROM user_tab_columns
 WHERE table_name = 'RSTXN_RIHDRS' AND column_name = 'NOBOOKING';
SELECT index_name, table_name FROM user_ind_columns
 WHERE column_name = 'NOBOOKING';

ALTER TABLE rstxn_rihdrs ADD (nobooking VARCHAR2(100));

CREATE INDEX rstxn_rjhdrs_nobooking_i  ON rstxn_rjhdrs (nobooking);
CREATE INDEX rstxn_ugdhdrs_nobooking_i ON rstxn_ugdhdrs (nobooking);
CREATE INDEX rstxn_rihdrs_nobooking_i  ON rstxn_rihdrs (nobooking);
CREATE INDEX ref_mjkn_nobooking_i      ON referensi_mobilejkn_bpjs (nobooking);

-- Verifikasi: 4 baris
SELECT index_name, table_name FROM user_ind_columns
 WHERE column_name = 'NOBOOKING' ORDER BY table_name;
