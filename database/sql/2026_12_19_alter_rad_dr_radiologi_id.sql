-- =====================================================================================
-- RADIOLOGI: kode dokter radiolog pembaca hasil — 2026-12-19
--
-- dr_radiologi TETAP berisi NAMA dokter (kebiasaan lama: Oracle 6i & order EMR menulis nama).
-- Kode dokter (rsmst_doctors.dr_id) disimpan di kolom baru dr_radiologi_id, diisi modal
-- "Tulis Hasil Bacaan Radiologi" (pilihan Dokter Radiolog (TTD)).
--
-- Dipakai: SATUSEHAT RadiologiRj — performer Observation/DiagnosticReport = dr_uuid dokter ini;
--          cetak hasil bacaan — nama & TTD dokter.
--
-- WAJIB jalan SEBELUM deploy kode: SELECT modal bacaan menyebut kolom ini → ORA-00904 bila belum ada.
-- Jalankan SEKALI per database (lokal, PROD). Aman diulang: bagian CEK dulu.
-- =====================================================================================

-- 1. CEK — kolom sudah ada? (0 baris = belum, lanjut ke 2)
SELECT table_name, column_name
  FROM user_tab_columns
 WHERE table_name IN ('RSTXN_RJRADS', 'RSTXN_UGDRADS', 'RSTXN_RIRADIOLOGS') AND column_name = 'DR_RADIOLOGI_ID';

-- 2. TAMBAH KOLOM
ALTER TABLE rstxn_rjrads      ADD (dr_radiologi_id VARCHAR2(20));
ALTER TABLE rstxn_ugdrads     ADD (dr_radiologi_id VARCHAR2(20));
ALTER TABLE rstxn_riradiologs ADD (dr_radiologi_id VARCHAR2(20));

-- 3. VERIFIKASI — harus 3 baris
SELECT table_name, column_name, data_type, data_length
  FROM user_tab_columns
 WHERE table_name IN ('RSTXN_RJRADS', 'RSTXN_UGDRADS', 'RSTXN_RIRADIOLOGS') AND column_name = 'DR_RADIOLOGI_ID';

-- 4. RAPIKAN DATA (opsional) — baris yang sempat menyimpan KODE di dr_radiologi (modal versi sebelumnya):
--    kode dipindah ke dr_radiologi_id, dr_radiologi dikembalikan ke NAMA dokter.
--    4a. Lihat dulu baris yang terkena:
SELECT 'RJ' sumber, r.rj_no no_ref, r.rad_dtl no_dtl, r.dr_radiologi, d.dr_name
  FROM rstxn_rjrads r JOIN rsmst_doctors d ON d.dr_id = r.dr_radiologi
UNION ALL
SELECT 'UGD', r.rj_no, r.rad_dtl, r.dr_radiologi, d.dr_name
  FROM rstxn_ugdrads r JOIN rsmst_doctors d ON d.dr_id = r.dr_radiologi
UNION ALL
SELECT 'RI', r.rihdr_no, r.rirad_no, r.dr_radiologi, d.dr_name
  FROM rstxn_riradiologs r JOIN rsmst_doctors d ON d.dr_id = r.dr_radiologi;

--    4b. Pindahkan (jalankan per tabel, lalu COMMIT):
UPDATE rstxn_rjrads r
   SET r.dr_radiologi_id = r.dr_radiologi,
       r.dr_radiologi    = (SELECT d.dr_name FROM rsmst_doctors d WHERE d.dr_id = r.dr_radiologi)
 WHERE EXISTS (SELECT 1 FROM rsmst_doctors d WHERE d.dr_id = r.dr_radiologi);

UPDATE rstxn_ugdrads r
   SET r.dr_radiologi_id = r.dr_radiologi,
       r.dr_radiologi    = (SELECT d.dr_name FROM rsmst_doctors d WHERE d.dr_id = r.dr_radiologi)
 WHERE EXISTS (SELECT 1 FROM rsmst_doctors d WHERE d.dr_id = r.dr_radiologi);

UPDATE rstxn_riradiologs r
   SET r.dr_radiologi_id = r.dr_radiologi,
       r.dr_radiologi    = (SELECT d.dr_name FROM rsmst_doctors d WHERE d.dr_id = r.dr_radiologi)
 WHERE EXISTS (SELECT 1 FROM rsmst_doctors d WHERE d.dr_id = r.dr_radiologi);

COMMIT;

-- BATAL (bila perlu dikembalikan; jalankan SEBELUM langkah 4, atau kembalikan kode ke dr_radiologi dulu):
-- ALTER TABLE rstxn_rjrads      DROP (dr_radiologi_id);
-- ALTER TABLE rstxn_ugdrads     DROP (dr_radiologi_id);
-- ALTER TABLE rstxn_riradiologs DROP (dr_radiologi_id);
