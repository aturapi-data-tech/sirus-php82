-- database/sql/2026_12_14_racikan_ambil_ke_administrasi_obat.sql
-- ===============================================================
-- Racikan e-resep → "Ambil dari Racikan" di Administrasi Obat RJ / UGD
-- dan Administrasi Resep RI
--
-- MASALAH:
--   Bahan racikan e-resep tidak ikut tagihan maupun stok. Apoteker mengetik
--   ulang tiap bahan di daftar obat dan menghitung jumlah tabletnya sendiri.
--
-- PERUBAHAN:
--   Panel "Racikan dari e-Resep" menampilkan bahan racikan dengan qty usulan;
--   apoteker cek/ubah qty lalu Ambil → bahan masuk daftar obat. Nomor baris
--   obat yang terbentuk dicatat sebagai penanda "sudah diambil" supaya bahan
--   yang sama tidak masuk dua kali. Baris obat dihapus → penanda ikut hilang.
--
--     RJ  : rstxn_rjobatracikans.admin_rjobat_dtl  = rstxn_rjobats.rjobat_dtl
--     UGD : rstxn_ugdobatracikans.admin_rjobat_dtl = rstxn_ugdobats.rjobat_dtl
--     RI  : tabel baru rstxn_riobatracikan_ambils
--           (racikan RI hanya ada di JSON resep → racikan_dtl = riObatDtl/UUID)
--
-- ⚠️  Jalankan di SETIAP environment (dev dan produksi). Selama struktur
--     belum ada, panel "Racikan dari e-Resep" disembunyikan otomatis — layar
--     Administrasi Obat tetap jalan seperti biasa. Panel muncul sendiri begitu
--     DDL dijalankan (tanpa deploy ulang).
-- ===============================================================

-- ── 1. CEK DULU ─────────────────────────────────────────────────
-- Harus 0 baris (kolom belum ada)
SELECT table_name, column_name FROM user_tab_columns
 WHERE table_name IN ('RSTXN_RJOBATRACIKANS', 'RSTXN_UGDOBATRACIKANS')
   AND column_name = 'ADMIN_RJOBAT_DTL';

-- Harus 0 baris (tabel belum ada)
SELECT table_name FROM user_tables WHERE table_name = 'RSTXN_RIOBATRACIKAN_AMBILS';

-- ── 2. RJ & UGD: kolom penanda ──────────────────────────────────
ALTER TABLE rstxn_rjobatracikans  ADD (admin_rjobat_dtl NUMBER(10));
ALTER TABLE rstxn_ugdobatracikans ADD (admin_rjobat_dtl NUMBER(10));

-- ── 3. RI: tabel penanda ────────────────────────────────────────
CREATE TABLE rstxn_riobatracikan_ambils (
    racikan_dtl  VARCHAR2(50) NOT NULL,   -- riObatDtl bahan racikan di JSON e-resep RI
    sls_no       NUMBER(10)   NOT NULL,   -- imtxn_slshdrs.sls_no (resep)
    sls_dtl      NUMBER(10)   NOT NULL,   -- imtxn_slsdtls.sls_dtl (baris obat hasil ambil)
    CONSTRAINT rstxn_riobatracikan_ambils_pk PRIMARY KEY (racikan_dtl)
);
CREATE INDEX rstxn_riobatrac_ambils_sls_idx ON rstxn_riobatracikan_ambils (sls_no, sls_dtl);

-- ── 4. VERIFIKASI ───────────────────────────────────────────────
-- Harus 2 baris
SELECT table_name, column_name, data_type FROM user_tab_columns
 WHERE table_name IN ('RSTXN_RJOBATRACIKANS', 'RSTXN_UGDOBATRACIKANS')
   AND column_name = 'ADMIN_RJOBAT_DTL';

-- Harus 3 baris
SELECT column_name, data_type, nullable FROM user_tab_columns
 WHERE table_name = 'RSTXN_RIOBATRACIKAN_AMBILS' ORDER BY column_id;
