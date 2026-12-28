-- =============================================================
-- DDL: PDF alat tanpa DICOM yang diambil dari server FTP (App\Support\Pacs\BerkasAlat)
-- Jalankan di Oracle sebagai user pemilik schema SIRUS. Target: Oracle 10g.
--
-- Satu baris = satu PDF. PDF aslinya ada di server FTP (ARSIP_PATH, folder _arsip); salinan DICOM-nya di Orthanc.
-- Berkas ini HANYA membuat (tanpa DROP). Sebelum menjalankan, pastikan belum ada tabel senama:
--   SELECT table_name FROM user_tables WHERE table_name = 'RSTXN_PACS_BERKAS';
-- =============================================================

CREATE TABLE RSTXN_PACS_BERKAS (
    BERKAS_ID    NUMBER(10)    NOT NULL,
    ALAT_ID      NUMBER(6)     NOT NULL,   -- rsmst_pacs_alats.alat_id
    NAMA_BERKAS  VARCHAR2(255) NOT NULL,   -- nama dari alat
    ARSIP_PATH   VARCHAR2(500) NOT NULL,
    SIDIK        VARCHAR2(40)  NOT NULL,   -- sha1 isi PDF
    REKAM_DATE   DATE          NOT NULL,   -- jam berkas diterima server FTP
    NOMOR        VARCHAR2(20),             -- nomor Pemeriksaan Alat (A1001), kosong = belum cocok
    STATUS       VARCHAR2(1)   NOT NULL,   -- B belum cocok / C cocok, ada di Orthanc / G diganti rekaman baru / A diabaikan
    INSTANCE_ID  VARCHAR2(64),             -- id instance Orthanc
    KETERANGAN   VARCHAR2(255),            -- sebab belum cocok
    USER_NAME    VARCHAR2(100),            -- petugas yang mencocokkan / mengabaikan
    CREATED_AT   DATE          NOT NULL,
    UPDATED_AT   DATE,
    CONSTRAINT PK_PACS_BERKAS PRIMARY KEY (BERKAS_ID),
    CONSTRAINT CK_PACS_BERKAS_STATUS CHECK (STATUS IN ('B', 'C', 'G', 'A'))
);

CREATE INDEX IDX_PACS_BERKAS_NOMOR ON RSTXN_PACS_BERKAS (NOMOR);
CREATE INDEX IDX_PACS_BERKAS_STATUS ON RSTXN_PACS_BERKAS (STATUS);
CREATE INDEX IDX_PACS_BERKAS_SIDIK ON RSTXN_PACS_BERKAS (SIDIK);
