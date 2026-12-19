-- =====================================================================================
-- LAB & RADIOLOGI: TTD petugas penunjang (nama + kode user + waktu) — 2026-12-19
--
-- Pola TTD baku SIRUS: nama (tampilan), KODE user (myuser_code → IHS lewat App\Support\IhsPetugas),
-- waktu. Disimpan di tabel penunjang (satu baris = satu order), BUKAN di JSON kunjungan.
--
--   lbtxn_checkuphdrs  ttd_validasi_*  — distempel otomatis saat "Simpan Hasil" (C→H) = validator hasil;
--                                        dikosongkan saat Batal Transaksi (H→P).
--   rstxn_rjrads / rstxn_ugdrads / rstxn_riradiologs  ttd_petugas_*  — radiografer yang MEWAKILKAN TTD-E
--                                        dokter radiolog (TTD-E perwakilan / Generate & Simpan di Upload Radiologi).
--                                        Dokter radiolognya sendiri: dr_radiologi (nama) + dr_radiologi_id (kode,
--                                        DDL 2026_12_19_alter_rad_dr_radiologi_id.sql).
--
-- Dipakai SATUSEHAT RJ: LabRj (performer hasil lab = validator). Radiologi: performer = dokter radiolog, bukan radiografer.
--
-- WAJIB jalan SEBELUM deploy kode: SELECT layar lab/radiologi menyebut kolom ini → ORA-00904 bila belum ada.
-- Jalankan SEKALI per database (lokal, PROD). Aman diulang: bagian CEK dulu.
-- =====================================================================================

-- 1. CEK — kolom sudah ada? (0 baris = belum, lanjut ke 2)
SELECT table_name, column_name
  FROM user_tab_columns
 WHERE (table_name = 'LBTXN_CHECKUPHDRS' AND column_name LIKE 'TTD_VALIDASI_%')
    OR (table_name IN ('RSTXN_RJRADS', 'RSTXN_UGDRADS', 'RSTXN_RIRADIOLOGS') AND column_name LIKE 'TTD_PETUGAS_%');

-- 2. TAMBAH KOLOM
ALTER TABLE lbtxn_checkuphdrs ADD (
    ttd_validasi_nama  VARCHAR2(240),
    ttd_validasi_kode  VARCHAR2(240),
    ttd_validasi_waktu DATE
);

ALTER TABLE rstxn_rjrads ADD (
    ttd_petugas_nama  VARCHAR2(240),
    ttd_petugas_kode  VARCHAR2(240),
    ttd_petugas_waktu DATE
);

ALTER TABLE rstxn_ugdrads ADD (
    ttd_petugas_nama  VARCHAR2(240),
    ttd_petugas_kode  VARCHAR2(240),
    ttd_petugas_waktu DATE
);

ALTER TABLE rstxn_riradiologs ADD (
    ttd_petugas_nama  VARCHAR2(240),
    ttd_petugas_kode  VARCHAR2(240),
    ttd_petugas_waktu DATE
);

-- 3. VERIFIKASI — harus 12 baris
SELECT table_name, column_name, data_type
  FROM user_tab_columns
 WHERE (table_name = 'LBTXN_CHECKUPHDRS' AND column_name LIKE 'TTD_VALIDASI_%')
    OR (table_name IN ('RSTXN_RJRADS', 'RSTXN_UGDRADS', 'RSTXN_RIRADIOLOGS') AND column_name LIKE 'TTD_PETUGAS_%')
 ORDER BY table_name, column_name;

-- BATAL (bila perlu dikembalikan):
-- ALTER TABLE lbtxn_checkuphdrs DROP (ttd_validasi_nama, ttd_validasi_kode, ttd_validasi_waktu);
-- ALTER TABLE rstxn_rjrads      DROP (ttd_petugas_nama, ttd_petugas_kode, ttd_petugas_waktu);
-- ALTER TABLE rstxn_ugdrads     DROP (ttd_petugas_nama, ttd_petugas_kode, ttd_petugas_waktu);
-- ALTER TABLE rstxn_riradiologs DROP (ttd_petugas_nama, ttd_petugas_kode, ttd_petugas_waktu);
