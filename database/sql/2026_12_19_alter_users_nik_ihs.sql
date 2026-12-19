-- =====================================================================================
-- USERS: NIK + IHS Practitioner untuk nakes NON-DOKTER (apoteker, gizi, perawat, penunjang)
-- 2026-12-19 — pola sama dengan rsmst_doctors.dr_nik / dr_uuid.
--
-- Dipakai:
--   - User Control: isi NIK lalu tombol "Ambil IHS" (SATUSEHAT Practitioner?identifier=nik|...)
--   - App\Support\IhsPetugas: IHS petugas dari kode user (userLogCode) — Telaah Resep RJ
--     (QuestionnaireResponse.author WAJIB, RuleNumber 10371).
--
-- Jalankan SEKALI per database (lokal, PROD). Aman diulang: bagian CEK dulu.
-- =====================================================================================

-- 1. CEK — kolom sudah ada? (0 baris = belum, lanjut ke 2)
SELECT column_name, data_type, data_length
  FROM user_tab_columns
 WHERE table_name = 'USERS' AND column_name IN ('MYUSER_NIK', 'MYUSER_IHS');

-- 2. TAMBAH KOLOM
ALTER TABLE users ADD (
    myuser_nik VARCHAR2(20),
    myuser_ihs VARCHAR2(50)
);

-- 3. VERIFIKASI — harus 2 baris
SELECT column_name, data_type, data_length
  FROM user_tab_columns
 WHERE table_name = 'USERS' AND column_name IN ('MYUSER_NIK', 'MYUSER_IHS');

-- BATAL (bila perlu dikembalikan):
-- ALTER TABLE users DROP (myuser_nik, myuser_ihs);
