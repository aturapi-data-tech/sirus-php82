-- =====================================================================================
-- LAB: koreksi kode LOINC master item (lbmst_clabitems) - 2026-12-21
--
-- Sebab : kiriman lab SATUSEHAT PROD ditolak "Code not found: '37854-8' ... LOINCLab" (RuleNumber 10010).
--         Kode lama berasal dari seed manual 2026-04-15; sebagian tak ada di LOINC, sebagian artinya lain.
-- Dasar : tiap kode pengganti ada di LOINC 2.77 (2024) lewat tx.fhir.org. BELUM diuji ke SATUSEHAT ->
--         jalankan, lalu Kirim SATU pasien dulu sebelum sisanya.
-- Isi   : hanya UPDATE data (31 item). Tidak ada perubahan struktur tabel, tidak perlu deploy.
-- Aman  : tiap UPDATE mensyaratkan kode LAMA masih terpasang -> item yang sudah diubah tangan tidak tertimpa,
--         dan skrip boleh diulang (ulangan = 0 baris).
-- JANGAN menjalankan ulang update_lbmst_clabitems_loinc.sql atau bagian 3 dari
--         2026_12_19_alter_lab_spesimen_kode.sql sesudah ini: keduanya mengembalikan kode yang salah.
-- =====================================================================================

-- 1. CADANGAN (sekali saja; ORA-00955 = sudah pernah dibuat, lanjut)
CREATE TABLE lbmst_clabitems_loinc_1221 AS
    SELECT clabitem_id, loinc_code, loinc_display FROM lbmst_clabitems;

-- 2. CEK SEBELUM - bandingkan loinc_code dengan kode lama di bagian 3
SELECT clabitem_id, clabitem_desc, unit_desc, loinc_code, loinc_display
  FROM lbmst_clabitems
 WHERE clabitem_id IN (
        'PC00137', 'PC500137', 'S.00022', 'S.00023', 'S.00024', 'S.00025', 'TO00110',
        'TO00112', 'DE00084', 'IG00161', 'IG00162', 'AL00031', 'P-00139', 'P5-00139',
        'P-00138', 'P5-00138', 'SY00158', 'PR00148', 'HI00157', 'HI00212', 'CK00154',
        'FT00171', 'UR00030', 'RF00026', 'MA00067', 'WI00021', 'TO00109', 'LE00160',
        'AN00150', 'HI00156', 'PL00089')
 ORDER BY clabitem_id;

-- 3. KOREKSI

-- BAGIAN A - kode TIDAK ADA di LOINC (pasti ditolak SATUSEHAT, RuleNumber 10010)
-- PCT (3 diff)
UPDATE lbmst_clabitems SET loinc_code = '51637-7', loinc_display = 'Plateletcrit [Volume Fraction] in Blood' WHERE clabitem_id = 'PC00137' AND loinc_code = '37854-8';
-- PCT (5 diff)
UPDATE lbmst_clabitems SET loinc_code = '51637-7', loinc_display = 'Plateletcrit [Volume Fraction] in Blood' WHERE clabitem_id = 'PC500137' AND loinc_code = '37854-8';
-- S.TYPHY O
UPDATE lbmst_clabitems SET loinc_code = '42959-7', loinc_display = 'Salmonella typhi O Ab [Titer] in Serum' WHERE clabitem_id = 'S.00022' AND loinc_code = '5765-5';
-- S.TYPHY H
UPDATE lbmst_clabitems SET loinc_code = '42960-5', loinc_display = 'Salmonella typhi H Ab [Titer] in Serum' WHERE clabitem_id = 'S.00023' AND loinc_code = '5764-8';
-- S.PARATYPHY A
UPDATE lbmst_clabitems SET loinc_code = '32212-3', loinc_display = 'Salmonella paratyphi A Ab [Titer] in Serum' WHERE clabitem_id = 'S.00024' AND loinc_code = '5758-0';
-- S.PARATHYPHY B
UPDATE lbmst_clabitems SET loinc_code = '32213-1', loinc_display = 'Salmonella paratyphi B Ab [Titer] in Serum' WHERE clabitem_id = 'S.00025' AND loinc_code = '5760-6';
-- TOXOPLASMA IGG
UPDATE lbmst_clabitems SET loinc_code = '22580-5', loinc_display = 'Toxoplasma gondii IgG Ab [Presence] in Serum' WHERE clabitem_id = 'TO00110' AND loinc_code = '8039-1';
-- TOXOPLASMA IGM
UPDATE lbmst_clabitems SET loinc_code = '25542-2', loinc_display = 'Toxoplasma gondii IgM Ab [Presence] in Serum' WHERE clabitem_id = 'TO00112' AND loinc_code = '8040-9';

-- BAGIAN B - kode ADA tapi artinya pemeriksaan LAIN (bisa diterima dengan arti keliru)
-- DENGUE IG M; lama = zat kimia urine
UPDATE lbmst_clabitems SET loinc_code = '25338-5', loinc_display = 'Dengue virus IgM Ab [Presence] in Serum' WHERE clabitem_id = 'DE00084' AND loinc_code = '29504-8';
-- IGG LEPTOSPIRA; lama = Toxocara IgG
UPDATE lbmst_clabitems SET loinc_code = '23200-9', loinc_display = 'Leptospira sp IgG Ab [Presence] in Serum' WHERE clabitem_id = 'IG00161' AND loinc_code = '40674-4';
-- IGM LEPTOSPIRA; lama = Toxocara IgM
UPDATE lbmst_clabitems SET loinc_code = '23202-5', loinc_display = 'Leptospira sp IgM Ab [Presence] in Serum' WHERE clabitem_id = 'IG00162' AND loinc_code = '40675-1';
-- ALBUMIN urine; lama = bilirubin urine
UPDATE lbmst_clabitems SET loinc_code = '50949-7', loinc_display = 'Albumin [Presence] in Urine by Test strip' WHERE clabitem_id = 'AL00031' AND loinc_code = '5770-3';
-- P-LRC (3 diff); lama = kuesioner
UPDATE lbmst_clabitems SET loinc_code = '48386-7', loinc_display = 'Platelets Large/Platelets in Blood by Automated count' WHERE clabitem_id = 'P-00139' AND loinc_code = '71260-4';
-- P-LRC (5 diff)
UPDATE lbmst_clabitems SET loinc_code = '48386-7', loinc_display = 'Platelets Large/Platelets in Blood by Automated count' WHERE clabitem_id = 'P5-00139' AND loinc_code = '71260-4';
-- P-LCC (3 diff); lama = trombosit total
UPDATE lbmst_clabitems SET loinc_code = '96354-6', loinc_display = 'Platelets Large [#/volume] in Blood by Automated count' WHERE clabitem_id = 'P-00138' AND loinc_code = '49497-1';
-- P-LCC (5 diff)
UPDATE lbmst_clabitems SET loinc_code = '96354-6', loinc_display = 'Platelets Large [#/volume] in Blood by Automated count' WHERE clabitem_id = 'P5-00138' AND loinc_code = '49497-1';
-- SYPHILIS (combo); lama = reagin/RPR
UPDATE lbmst_clabitems SET loinc_code = '22587-0', loinc_display = 'Treponema pallidum Ab [Presence] in Serum' WHERE clabitem_id = 'SY00158' AND loinc_code = '20507-0';
-- SYPHILIS TREPOCHECK
UPDATE lbmst_clabitems SET loinc_code = '22587-0', loinc_display = 'Treponema pallidum Ab [Presence] in Serum' WHERE clabitem_id = 'PR00148' AND loinc_code = '20507-0';
-- HIV (combo); lama = HIV 1 saja
UPDATE lbmst_clabitems SET loinc_code = '80387-4', loinc_display = 'HIV 1+2 Ab [Presence] in Serum, Plasma or Blood by Rapid immunoassay' WHERE clabitem_id = 'HI00157' AND loinc_code = '68961-2';
-- HIV ORIENT GENE
UPDATE lbmst_clabitems SET loinc_code = '80387-4', loinc_display = 'HIV 1+2 Ab [Presence] in Serum, Plasma or Blood by Rapid immunoassay' WHERE clabitem_id = 'HI00212' AND loinc_code = '68961-2';
-- CK-MB NG/ML; lama = aktivitas enzim
UPDATE lbmst_clabitems SET loinc_code = '13969-1', loinc_display = 'Creatine kinase.MB [Mass/volume] in Serum or Plasma' WHERE clabitem_id = 'CK00154' AND loinc_code = '32673-6';
-- FT4 PMOL/L; lama = massa
UPDATE lbmst_clabitems SET loinc_code = '14920-3', loinc_display = 'Thyroxine (T4) free [Moles/volume] in Serum or Plasma' WHERE clabitem_id = 'FT00171' AND loinc_code = '3024-7';

-- BAGIAN C - judul paket: dibetulkan, atau dikosongkan bila tak ada kode yang pas (kosong = tidak dikirim)
-- URIN LENGKAP; lama = panel fungsi ginjal
UPDATE lbmst_clabitems SET loinc_code = '24356-8', loinc_display = 'Urinalysis complete panel - Urine' WHERE clabitem_id = 'UR00030' AND loinc_code = '24362-6';
-- RFT; lama = panel hepatitis
UPDATE lbmst_clabitems SET loinc_code = '24362-6', loinc_display = 'Renal function 2000 panel - Serum or Plasma' WHERE clabitem_id = 'RF00026' AND loinc_code = '24363-4';
-- FECES LENGKAP; lama = panel fungsi ginjal
UPDATE lbmst_clabitems SET loinc_code = NULL, loinc_display = NULL WHERE clabitem_id = 'MA00067' AND loinc_code = '24362-6';
-- WIDAL; lama = panel lemak
UPDATE lbmst_clabitems SET loinc_code = NULL, loinc_display = NULL WHERE clabitem_id = 'WI00021' AND loinc_code = '24331-1';
-- TOXOPLASMA; lama = tes HIV
UPDATE lbmst_clabitems SET loinc_code = NULL, loinc_display = NULL WHERE clabitem_id = 'TO00109' AND loinc_code = '56888-1';
-- LEPTOSPIRA; lama = Toxocara IgM
UPDATE lbmst_clabitems SET loinc_code = NULL, loinc_display = NULL WHERE clabitem_id = 'LE00160' AND loinc_code = '40675-1';
-- ANTI SALMONELLA; lama = tes HIV
UPDATE lbmst_clabitems SET loinc_code = NULL, loinc_display = NULL WHERE clabitem_id = 'AN00150' AND loinc_code = '69668-2';
-- HIV/SYPHILIS COMBO; lama = kultur darah
UPDATE lbmst_clabitems SET loinc_code = NULL, loinc_display = NULL WHERE clabitem_id = 'HI00156' AND loinc_code = '90423-5';
-- PLASMADIUM VIVAX; lama = hitung granulosit, pengganti belum ada
UPDATE lbmst_clabitems SET loinc_code = NULL, loinc_display = NULL WHERE clabitem_id = 'PL00089' AND loinc_code = '51588-2';

-- 4. Kode keliru dibuang dari daftar pilihan LOINC supaya tidak terpilih lagi (hanya yang tak lagi dipakai item lab / radiologi)
DELETE FROM rsmst_loinc_codes kamus
 WHERE kamus.loinc_code IN ('29504-8', '37854-8', '40674-4', '40675-1', '51588-2', '56888-1', '5758-0', '5760-6',
        '5764-8', '5765-5', '69668-2', '71260-4', '8039-1', '8040-9', '90423-5')
   AND NOT EXISTS (SELECT 1 FROM lbmst_clabitems item WHERE item.loinc_code = kamus.loinc_code)
   AND NOT EXISTS (SELECT 1 FROM rsmst_radiologis rad WHERE rad.loinc_code = kamus.loinc_code);

-- 5. CEK SESUDAH - ulangi SELECT bagian 2; bila benar:
COMMIT;
-- bila tidak: ROLLBACK;

-- 6. MENGEMBALIKAN sesudah COMMIT (hanya bila perlu)
-- UPDATE lbmst_clabitems item
--    SET (loinc_code, loinc_display) = (SELECT cadangan.loinc_code, cadangan.loinc_display
--                                         FROM lbmst_clabitems_loinc_1221 cadangan WHERE cadangan.clabitem_id = item.clabitem_id)
--  WHERE item.clabitem_id IN (SELECT clabitem_id FROM lbmst_clabitems_loinc_1221);
-- COMMIT;
