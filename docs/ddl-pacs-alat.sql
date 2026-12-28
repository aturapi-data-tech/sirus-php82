-- =============================================================
-- DDL: Master Alat PACS (alat DICOM: rontgen, CT, USG radiologi & poli)
-- Jalankan di Oracle sebagai user pemilik schema SIRUS. Target: Oracle 10g.
--
-- Satu baris = satu alat. Dipakai App\Support\Pacs\AlatPacs dan WorklistAlat:
--   - worklist di layar alat: order yang belum difoto ditaruh di Orthanc dengan AE_TITLE alat
--     yang jenis order & modalitasnya cocok (LOKASI RAD = order radiologi; ALAT = Pemeriksaan Alat
--     nomor A... dari RJ, UGD, RI; POLI_ID kosong = pasien RJ semua poli);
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
-- jalankan docs/ddl-pacs-alat-terdaftar.sql, lalu docs/ddl-pacs-alat-cara-kirim.sql (kolom CARA_KIRIM & FOLDER_FTP).
-- Pemeriksaan tiap alat (detail + LOINC): docs/ddl-pacs-alat-pemeriksaan.sql, dijalankan sesudah berkas ini.
-- =============================================================

CREATE TABLE RSMST_PACS_ALATS (
    ALAT_ID        NUMBER(6)     NOT NULL,
    ALAT_NAME      VARCHAR2(100) NOT NULL,   -- nama tampilan, mis. USG Poli Kandungan 1
    CARA_KIRIM     VARCHAR2(10)  DEFAULT 'DICOM' NOT NULL, -- DICOM = langsung ke Orthanc; FTP = PDF diambil SIRUS dari FOLDER_FTP
    AE_TITLE       VARCHAR2(16),             -- AE Title alat dari vendor (unik); tiga kolom ini kosong bila FTP
    IP_ALAT        VARCHAR2(45),
    PORT_ALAT      NUMBER(5),                -- port DICOM alat, biasanya 104
    FOLDER_FTP     VARCHAR2(50),             -- folder alat di server FTP (unik), hanya FTP
    MODALITAS      VARCHAR2(4)   NOT NULL,   -- kode DICOM: US, DX, CR, CT, MR, ECG
    LOKASI         VARCHAR2(4)   NOT NULL,   -- order yang diterima: RAD = Radiologi, ALAT = Pemeriksaan Alat (POLI lama = ALAT)
    POLI_ID        NUMBER,                   -- rsmst_polis.poli_id, hanya ALAT: saring pasien RJ; kosong = semua poli
    ACTIVE_STATUS  VARCHAR2(1)   DEFAULT '1' NOT NULL,
    TERDAFTAR_ORTHANC VARCHAR2(1) DEFAULT '0' NOT NULL, -- 1 = sudah didaftarkan petugas (tombol Daftarkan)
    CONSTRAINT PK_RSMST_PACS_ALATS PRIMARY KEY (ALAT_ID),
    CONSTRAINT UK_RSMST_PACS_ALATS_AET UNIQUE (AE_TITLE),
    CONSTRAINT UK_RSMST_PACS_ALATS_FTP UNIQUE (FOLDER_FTP)
);
