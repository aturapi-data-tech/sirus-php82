-- =============================================================
-- DDL: Nomor Pemeriksaan Alat (Accession Number A1001, A1002, ...)
-- Jalankan di Oracle sebagai user pemilik schema SIRUS. Target: Oracle 10g.
--
-- Pemeriksaan beralat DICOM yang dikerjakan & dibaca dokter poli (USG kandungan, echo, EKG, ...) disimpan di JSON
-- kunjungan (kunci pemeriksaanAlat); hanya NOMORNYA yang diambil dari sequence ini, supaya unik di seluruh RS
-- (RJ, UGD, RI) dan tidak pernah dipakai ulang, juga bila pemeriksaannya dibatalkan. Celah nomor (A1005 lalu A1007)
-- tidak apa-apa. Dipakai App\Support\Pacs\PemeriksaanAlat.
-- ORA-00955 "nama sudah dipakai" = sudah terpasang.
-- =============================================================

CREATE SEQUENCE SEQ_ALAT_ACSN START WITH 1001 INCREMENT BY 1 NOCACHE NOCYCLE;
