-- ============================================================================
-- Kelas SATUSEHAT per kamar & poli (extension LocationServiceClass pada Location)
-- Dipakai tab Master Kamar → SATUSEHAT Kamar / SATUSEHAT Poli (select "Kelas SATUSEHAT").
-- KOSONG (NULL) = otomatis: kamar dari rsmst_rooms.class_id (1→1, 2→2, 3→3, 4→vip, 5→vvip), poli = reguler.
-- Sengaja kolom tersendiri — JANGAN memakai class_id (tarif per kelas, hak kelas BPJS, Aplicares, laporan).
--
-- Nilai yang diterima SATUSEHAT (uji staging 2026-12-20 & 21, kode lain ditolak RuleNumber 10163):
--   kamar (locationServiceClass-Inpatient) : 1 | 2 | 3 | vip | vvip
--   kamar KRIS (system http://terminology.kemkes.go.id): kris-a | kris-b | kris-c — hanya RS piloting KRIS
--   poli  (locationServiceClass-Outpatient): reguler | eksekutif
--
-- Aman dijalankan ulang? TIDAK — ALTER ADD gagal ORA-01430 bila kolom sudah ada (tidak merusak).
-- Cek dulu:  SELECT table_name, column_name FROM user_tab_columns WHERE column_name = 'SATUSEHAT_KELAS';
-- ============================================================================

ALTER TABLE rsmst_rooms ADD (satusehat_kelas VARCHAR2(10));
ALTER TABLE rsmst_polis ADD (satusehat_kelas VARCHAR2(10));

COMMENT ON COLUMN rsmst_rooms.satusehat_kelas IS 'Kelas Location SATUSEHAT (1/2/3/vip/vvip); NULL = ikut class_id';
COMMENT ON COLUMN rsmst_polis.satusehat_kelas IS 'Kelas Location SATUSEHAT (reguler/eksekutif); NULL = reguler';
