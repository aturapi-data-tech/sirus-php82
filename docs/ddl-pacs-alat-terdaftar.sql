-- =============================================================
-- DDL: Master Alat PACS — kolom status pendaftaran di Orthanc
-- Jalankan di Oracle sebagai user pemilik schema SIRUS. Target: Oracle 10g.
--
-- Untuk server yang SUDAH menjalankan versi pertama docs/ddl-pacs-alat.sql (commit 5a2553af7).
-- Server baru cukup menjalankan docs/ddl-pacs-alat.sql versi sekarang (kolom ini sudah termasuk).
--
-- TERDAFTAR_ORTHANC: '1' = petugas sudah menekan Daftarkan di Master Alat PACS dan alat terpasang di
-- DicomModalities Orthanc (sirus-alat-{ALAT_ID}); '0' = baru disimpan / dicabut. Hanya alat aktif dan
-- terdaftar yang menerima worklist. Baris yang sudah ada mulai sebagai '0' (Belum didaftarkan).
-- ORA-01430 "kolom yang ditambahkan sudah ada" = sudah terpasang.
-- =============================================================

ALTER TABLE RSMST_PACS_ALATS ADD (TERDAFTAR_ORTHANC VARCHAR2(1) DEFAULT '0' NOT NULL);
