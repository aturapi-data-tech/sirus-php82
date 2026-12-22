-- =============================================================
-- DDL: PACS - daftar studi DICOM + log kirim ke DICOM Router SATUSEHAT
-- Jalankan di Oracle sebagai user pemilik schema SIRUS.
-- Target: Oracle 10g (batas nama objek 30 karakter).
--
-- RSTXN_PACS_STUDIS : satu baris = satu studi di Orthanc. Hanya metadata untuk pencarian; gambarnya
--                     tetap di Orthanc. Bisa diisi ulang kapan saja lewat tombol Sinkron.
-- RSTXN_PACS_KIRIMS : satu baris = satu percobaan kirim ke DICOM Router, berhasil maupun gagal.
--
-- Dipakai App\Support\Pacs\StudiService (menu Penunjang > PACS - Daftar Studi).
-- AMAN DIPASANG KAPAN SAJA. Selama tabel belum ada, halamannya hanya menampilkan peringatan.
-- ORA-00955 "nama sudah dipakai" = sudah terpasang atau ada objek senama - berhenti dan periksa.
-- =============================================================

CREATE TABLE RSTXN_PACS_STUDIS (
    STUDY_UID       VARCHAR2(64)    NOT NULL,   -- StudyInstanceUID DICOM
    ORTHANC_ID      VARCHAR2(64)    NOT NULL,   -- id studi di Orthanc
    ACCESSION_NO    VARCHAR2(64),               -- = RADNUM_NO order radiologi = ACSN SATUSEHAT
    REG_NO          VARCHAR2(64),               -- PatientID DICOM = No. RM
    REG_NAME        VARCHAR2(400),
    SEX             VARCHAR2(16),
    BIRTH_DATE      DATE,
    MODALITAS       VARCHAR2(100),
    STUDI_DESC      VARCHAR2(400),
    STUDI_DATE      DATE,                       -- waktu foto menurut alat
    JML_SERIES      NUMBER          DEFAULT 0 NOT NULL,
    JML_GAMBAR      NUMBER          DEFAULT 0 NOT NULL,
    ROUTER_STATUS   VARCHAR2(1)     DEFAULT 'B' NOT NULL,   -- B belum / T diterima router / G gagal
    ROUTER_DATE     DATE,                       -- waktu kirim terakhir ke router
    IMAGINGSTUDY_ID VARCHAR2(64),               -- id ImagingStudy di SATUSEHAT
    SATUSEHAT_DATE  DATE,                       -- kapan dipastikan gambar sudah masuk SATUSEHAT; kosong = belum
    CREATED_AT      DATE,
    UPDATED_AT      DATE,

    CONSTRAINT PK_PACS_STUDIS PRIMARY KEY (STUDY_UID),
    CONSTRAINT CK_PACS_STUDIS_ROUTER CHECK (ROUTER_STATUS IN ('B', 'T', 'G'))
);

CREATE INDEX IDX_PACS_STUDIS_ACC ON RSTXN_PACS_STUDIS (ACCESSION_NO);
CREATE INDEX IDX_PACS_STUDIS_REG ON RSTXN_PACS_STUDIS (REG_NO);
CREATE INDEX IDX_PACS_STUDIS_TGL ON RSTXN_PACS_STUDIS (STUDI_DATE);

CREATE TABLE RSTXN_PACS_KIRIMS (
    STUDY_UID       VARCHAR2(64)    NOT NULL,
    USER_NAME       VARCHAR2(100),              -- users.myuser_name pengirim
    SUKSES_STATUS   VARCHAR2(1)     NOT NULL,   -- 1 berhasil / 0 gagal
    KETERANGAN      VARCHAR2(1000),
    DURASI_MS       NUMBER,
    CREATED_AT      DATE            NOT NULL,

    CONSTRAINT FK_PACS_KIRIMS_STUDI FOREIGN KEY (STUDY_UID) REFERENCES RSTXN_PACS_STUDIS (STUDY_UID)
);

CREATE INDEX IDX_PACS_KIRIMS_STUDI ON RSTXN_PACS_KIRIMS (STUDY_UID, CREATED_AT);
