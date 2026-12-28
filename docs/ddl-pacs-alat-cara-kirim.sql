-- =============================================================
-- DDL: Master Alat PACS - kolom Cara Kirim & Folder FTP
-- Jalankan di Oracle sebagai user pemilik schema SIRUS. Target: Oracle 10g.
-- Jalankan SEBELUM kode versi ini dipasang: tanpa kolom ini Master Alat PACS & worklist dianggap belum siap.
--
-- Untuk server yang SUDAH punya tabel RSMST_PACS_ALATS (berikut kolom TERDAFTAR_ORTHANC).
-- Server baru cukup menjalankan docs/ddl-pacs-alat.sql versi sekarang (sudah termasuk).
--
-- CARA_KIRIM: DICOM = alat bicara langsung dengan Orthanc (AE Title, IP, port wajib; perlu Daftarkan);
--             FTP   = alat tanpa DICOM, PDF-nya ditaruh di FOLDER_FTP lalu diambil SIRUS (AE Title, IP, port kosong).
-- Baris yang sudah ada otomatis DICOM. Kolom unik boleh kosong lebih dari satu baris (UNIQUE mengabaikan NULL).
-- ORA-01430 "kolom yang ditambahkan sudah ada" / ORA-01451 "sudah NULL" = sudah terpasang.
-- =============================================================

ALTER TABLE RSMST_PACS_ALATS ADD (CARA_KIRIM VARCHAR2(10) DEFAULT 'DICOM' NOT NULL, FOLDER_FTP VARCHAR2(50));

ALTER TABLE RSMST_PACS_ALATS MODIFY (AE_TITLE NULL, IP_ALAT NULL, PORT_ALAT NULL);

ALTER TABLE RSMST_PACS_ALATS ADD CONSTRAINT UK_RSMST_PACS_ALATS_FTP UNIQUE (FOLDER_FTP);
