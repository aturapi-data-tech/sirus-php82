-- =============================================================
-- DDL: Pemeriksaan per alat (detail Master Alat PACS) + mapping LOINC
-- Jalankan di Oracle sebagai user pemilik schema SIRUS. Target: Oracle 10g. Sesudah docs/ddl-pacs-alat.sql.
--
-- Satu alat punya satu atau beberapa pemeriksaan. Di EMR dokter memilih NAMA ALAT, lalu pemeriksaannya. LOINC di-mapping per
-- pemeriksaan seperti Master Radiologi, dan dibaca dari sini saat kirim, jadi boleh diisi belakangan.
-- Layar: Master > Master Alat PACS > Edit alat > kartu Pemeriksaan. Selama tabel ini belum ada, nomor A... baru tidak bisa dibuat;
-- worklist dan pengambilan PDF tetap jalan.
--
-- Berkas ini HANYA membuat (tanpa DROP). ORA-00955 "nama sudah dipakai" = sudah terpasang.
-- INSERT di bawah = isi awal untuk alat yang sudah terdaftar (nilai yang dulu tertulis di kode); ubah di layar bila perlu.
-- LOINC EKG sengaja kosong: kodenya belum ada di daftar LOINC SIRUS, petugas yang memilih.
-- =============================================================

CREATE TABLE RSMST_PACS_ALAT_PEMERIKSAANS (
    PEMERIKSAAN_ID    NUMBER(8)     NOT NULL,
    ALAT_ID           NUMBER(6)     NOT NULL,
    PEMERIKSAAN_NAME  VARCHAR2(100) NOT NULL,   -- dipilih dokter sesudah alat, tercetak di hasil, mis. EKG
    TEMPLATE_BACAAN   VARCHAR2(4000),           -- isi awal Hasil Bacaan (HTML), boleh kosong
    LOINC_CODE        VARCHAR2(20),             -- mapping SATUSEHAT, boleh diisi belakangan, kosong = belum dikirim
    LOINC_DISPLAY     VARCHAR2(200),
    ACTIVE_STATUS     VARCHAR2(1)   DEFAULT '1' NOT NULL,
    CONSTRAINT PK_RSMST_PACS_ALAT_PERIKSA PRIMARY KEY (PEMERIKSAAN_ID),
    CONSTRAINT FK_RSMST_PACS_ALAT_PERIKSA FOREIGN KEY (ALAT_ID) REFERENCES RSMST_PACS_ALATS (ALAT_ID) ON DELETE CASCADE
);

CREATE INDEX IX_RSMST_PACS_ALAT_PERIKSA ON RSMST_PACS_ALAT_PEMERIKSAANS (ALAT_ID);

INSERT INTO RSMST_PACS_ALAT_PEMERIKSAANS (PEMERIKSAAN_ID, ALAT_ID, PEMERIKSAAN_NAME, LOINC_CODE, LOINC_DISPLAY, TEMPLATE_BACAAN)
SELECT (SELECT NVL(MAX(PEMERIKSAAN_ID), 0) FROM RSMST_PACS_ALAT_PEMERIKSAANS) + ROWNUM, A.ALAT_ID, 'EKG', NULL, NULL,
    '<table style="width: 100%" border="1"><tbody><tr><td style="width: 40%">Irama</td><td></td></tr>'
        || '<tr><td>Frekuensi</td><td>x/menit</td></tr>'
        || '<tr><td>Aksis</td><td></td></tr>'
        || '<tr><td>Gelombang P</td><td></td></tr>'
        || '<tr><td>Interval PR</td><td>detik</td></tr>'
        || '<tr><td>Kompleks QRS</td><td>detik</td></tr>'
        || '<tr><td>Segmen ST</td><td></td></tr>'
        || '<tr><td>Gelombang T</td><td></td></tr>'
        || '<tr><td>QTc</td><td>milidetik</td></tr></tbody></table><p><strong>Kesan:</strong></p><p></p>'
FROM RSMST_PACS_ALATS A
WHERE A.MODALITAS = 'ECG' AND A.LOKASI IN ('ALAT', 'POLI')
  AND NOT EXISTS (SELECT 1 FROM RSMST_PACS_ALAT_PEMERIKSAANS P WHERE P.ALAT_ID = A.ALAT_ID);

INSERT INTO RSMST_PACS_ALAT_PEMERIKSAANS (PEMERIKSAAN_ID, ALAT_ID, PEMERIKSAAN_NAME, LOINC_CODE, LOINC_DISPLAY, TEMPLATE_BACAAN)
SELECT (SELECT NVL(MAX(PEMERIKSAAN_ID), 0) FROM RSMST_PACS_ALAT_PEMERIKSAANS) + ROWNUM, A.ALAT_ID, 'USG Kandungan', '11525-3', 'US Pelvis Fetus for pregnancy',
    '<table style="width: 100%" border="1"><tbody><tr><td style="width: 40%">Letak kehamilan</td><td></td></tr>'
        || '<tr><td>Jumlah janin</td><td></td></tr>'
        || '<tr><td>Detak jantung janin (DJJ)</td><td>x/menit</td></tr>'
        || '<tr><td>Kantong kehamilan (GS)</td><td>mm</td></tr>'
        || '<tr><td>Panjang janin (CRL)</td><td>mm</td></tr>'
        || '<tr><td>BPD / HC / AC / FL</td><td>mm</td></tr>'
        || '<tr><td>Taksiran berat janin</td><td>gram</td></tr>'
        || '<tr><td>Usia kehamilan (USG)</td><td>minggu hari</td></tr>'
        || '<tr><td>Perkiraan lahir (HPL)</td><td></td></tr></tbody></table><p><strong>Kesan:</strong></p><p></p>'
FROM RSMST_PACS_ALATS A
WHERE A.MODALITAS = 'US' AND A.LOKASI IN ('ALAT', 'POLI')
  AND NOT EXISTS (SELECT 1 FROM RSMST_PACS_ALAT_PEMERIKSAANS P WHERE P.ALAT_ID = A.ALAT_ID);

COMMIT;
