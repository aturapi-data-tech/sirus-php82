-- =============================================================
-- DDL: Pemeriksaan Alat - pemeriksaan beralat DICOM yang dikerjakan & dibaca dokter poli sendiri (USG kandungan, dst.)
-- Jalankan di Oracle sebagai user pemilik schema SIRUS. Target: Oracle 10g (batas nama objek 30 karakter).
--
-- Satu baris = satu pemeriksaan. RADNUM_NO (P-YYMMDD-NNNNN) = Accession Number di alat dan di Orthanc.
-- Sengaja terpisah dari RSTXN_RJRADS supaya tidak ikut antrean, tarif, dan laporan radiologi.
-- Dipakai App\Support\Pacs\PemeriksaanAlat (EMR RJ > Pemeriksaan > Pelayanan Penunjang).
-- Selama tabel belum ada, kotaknya hanya menampilkan peringatan.
-- =============================================================

CREATE TABLE RSTXN_ALAT_PERIKSAS (
    RADNUM_NO       VARCHAR2(15)    NOT NULL,   -- nomor order = Accession Number
    RJ_NO           NUMBER          NOT NULL,
    REG_NO          VARCHAR2(20)    NOT NULL,   -- No. RM saat order dibuat; dicocokkan dengan No. RM di gambar
    JENIS           VARCHAR2(30)    NOT NULL,   -- kunci PemeriksaanAlat::JENIS
    KLINIS_DESC     VARCHAR2(1000),
    DR_ID           VARCHAR2(20),               -- dokter poli kunjungan
    DR_NAME         VARCHAR2(240),
    WAKTU_ENTRY     DATE            NOT NULL,
    USER_ENTRY      VARCHAR2(240),
    HASIL_JSON      VARCHAR2(4000),             -- isian ukuran sesuai jenis
    KESAN           VARCHAR2(4000),
    TTD_NAMA        VARCHAR2(240),
    TTD_KODE        VARCHAR2(240),
    TTD_WAKTU       DATE,                       -- terisi = terkunci
    BATAL_STATUS    VARCHAR2(1)     DEFAULT '0' NOT NULL,   -- 1 = batal; baris disimpan supaya nomornya tidak terpakai lagi

    CONSTRAINT PK_ALAT_PERIKSAS PRIMARY KEY (RADNUM_NO),
    CONSTRAINT CK_ALAT_PERIKSAS_BATAL CHECK (BATAL_STATUS IN ('0', '1'))
);

CREATE INDEX IDX_ALAT_PERIKSAS_RJ ON RSTXN_ALAT_PERIKSAS (RJ_NO);
CREATE INDEX IDX_ALAT_PERIKSAS_TGL ON RSTXN_ALAT_PERIKSAS (WAKTU_ENTRY);
