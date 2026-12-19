-- =====================================================================================
-- LABORATORIUM: dokter penanggung jawab hasil per paket (id + nama) — 2026-12-19
--
-- Dulu dokter PJ lab TIDAK tersimpan: selalu "dokter aktif pertama Poli Laboratorium"
-- (App\Support\PenanggungJawabPenunjang). Kini dipilih per paket lewat tombol
-- "TTD-E atas nama Dokter" di modal Transaksi Laboratorium (pola sama dengan radiologi).
-- Paket yang belum dipilih tetap memakai dokter aktif pertama (perilaku lama).
--
--   dr_penanggung_jawab_id    rsmst_doctors.dr_id
--   dr_penanggung_jawab_nama  nama dokter saat TTD-E
-- emp_id tetap seperti biasa (petugas penerima, kebutuhan administrasi).
--
-- Dipakai: cetak hasil lab & layar hasil (kolom Dokter Penanggung Jawab),
--          SATUSEHAT LabRj (performer ServiceRequest & DiagnosticReport).
--
-- WAJIB jalan SEBELUM deploy kode. Jalankan SEKALI per database (lokal, PROD). Aman diulang: CEK dulu.
-- =====================================================================================

-- 1. CEK — kolom sudah ada? (0 baris = belum, lanjut ke 2)
SELECT column_name
  FROM user_tab_columns
 WHERE table_name = 'LBTXN_CHECKUPHDRS' AND column_name LIKE 'DR_PENANGGUNG_JAWAB_%';

-- 2. TAMBAH KOLOM
ALTER TABLE lbtxn_checkuphdrs ADD (
    dr_penanggung_jawab_id   VARCHAR2(20),
    dr_penanggung_jawab_nama VARCHAR2(240)
);

-- 3. VERIFIKASI — harus 2 baris
SELECT column_name, data_type, data_length
  FROM user_tab_columns
 WHERE table_name = 'LBTXN_CHECKUPHDRS' AND column_name LIKE 'DR_PENANGGUNG_JAWAB_%';

-- BATAL (bila perlu dikembalikan):
-- ALTER TABLE lbtxn_checkuphdrs DROP (dr_penanggung_jawab_id, dr_penanggung_jawab_nama);
