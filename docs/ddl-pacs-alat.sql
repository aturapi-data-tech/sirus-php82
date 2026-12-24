-- =============================================================
-- DDL: Master Alat PACS (alat DICOM: rontgen, CT, USG radiologi & poli)
-- Jalankan di Oracle sebagai user pemilik schema SIRUS. Target: Oracle 10g.
--
-- Satu baris = satu alat. Dipakai App\Support\Pacs\AlatPacs dan WorklistAlat:
--   - worklist di layar alat: order yang belum difoto ditaruh di Orthanc dengan AE_TITLE alat
--     yang lokasi & modalitasnya cocok (Radiologi = order radiologi; Poli = Pemeriksaan Alat
--     nomor A... dari kunjungan poli itu, UGD, dan RI);
--   - pendaftaran alat di Orthanc (DicomModalities, nama sirus-alat-{ALAT_ID}) dilakukan SIRUS
--     lewat REST, jadi compose Orthanc tidak perlu diubah tiap ada alat baru. Simpan hanya menulis
--     ke tabel; petugas menekan Daftarkan (TERDAFTAR_ORTHANC = '1'). Hanya alat aktif & terdaftar
--     yang menerima worklist dan dipasang ulang otomatis sesudah Orthanc restart.
-- Layar: Master > Master Alat PACS (/master/pacs-alat).
--
-- Berkas ini HANYA membuat (tanpa DROP). Sebelum menjalankan, pastikan belum ada tabel senama:
--   SELECT table_name FROM user_tables WHERE table_name = 'RSMST_PACS_ALATS';
-- ORA-00955 "nama sudah dipakai" = sudah terpasang.
--
-- Sudah terpasang dari versi pertama berkas ini (tanpa kolom TERDAFTAR_ORTHANC)? Jangan ulang berkas ini;
-- jalankan docs/ddl-pacs-alat-terdaftar.sql.
-- =============================================================

CREATE TABLE RSMST_PACS_ALATS (
    ALAT_ID        NUMBER(6)     NOT NULL,
    ALAT_NAME      VARCHAR2(100) NOT NULL,   -- nama tampilan, mis. USG Poli Kandungan 1
    AE_TITLE       VARCHAR2(16)  NOT NULL,   -- AE Title alat dari vendor (unik)
    IP_ALAT        VARCHAR2(45)  NOT NULL,
    PORT_ALAT      NUMBER(5)     NOT NULL,   -- port DICOM alat, biasanya 104
    MODALITAS      VARCHAR2(4)   NOT NULL,   -- kode DICOM: US, DX, CR, CT, MR, ECG
    LOKASI         VARCHAR2(4)   NOT NULL,   -- RAD = Radiologi, POLI = poli
    POLI_ID        NUMBER,                   -- rsmst_polis.poli_id, wajib bila LOKASI = POLI
    ACTIVE_STATUS  VARCHAR2(1)   DEFAULT '1' NOT NULL,
    TERDAFTAR_ORTHANC VARCHAR2(1) DEFAULT '0' NOT NULL, -- 1 = sudah didaftarkan petugas (tombol Daftarkan)
    CONSTRAINT PK_RSMST_PACS_ALATS PRIMARY KEY (ALAT_ID),
    CONSTRAINT UK_RSMST_PACS_ALATS_AET UNIQUE (AE_TITLE)
);
