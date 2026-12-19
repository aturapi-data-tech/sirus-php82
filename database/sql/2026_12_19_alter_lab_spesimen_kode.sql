-- =====================================================================================
-- LAB: jenis spesimen SATUSEHAT (SNOMED) per ITEM master + refresh LOINC — 2026-12-19
--
--   lbmst_clabitems.spesimen_kode    — kode SNOMED jenis sampel pemeriksaan (urin, feses, sputum, swab, …); kosong = darah.
--   lbmst_clabitems.spesimen_display — nama SNOMED-nya (mis. 'Urine specimen'), pasangan kode seperti loinc_code/loinc_display.
--                                      Ditulis otomatis dari helper saat simpan di tab Mapping; kiriman tetap memakai helper.
--   SATU sumber, hanya di item (keputusan user 2026-12-19: tidak di kategori lbmst_clabs, supaya rapi saat dicari).
--
-- Daftar kode: App\Support\Terminologi\D01SpecimenJenisLab. Bagian 3 me-refresh LOINC + spesimen SELURUH item; selanjutnya diubah lewat
-- Master Laborat › Item › tab Mapping (item baru: pilih saat dibuat, kosong = darah).
-- Dipakai SATUSEHAT RJ: LabRj (satu Specimen per jenis per paket; Observation menunjuk Specimen jenisnya).
--
-- WAJIB jalan SEBELUM deploy kode: sender lab RJ menyebut kolom ini → ORA-00904 bila belum ada.
-- Jalankan SEKALI per database (lokal, PROD). Aman diulang: bagian CEK dulu.
-- =====================================================================================

-- 1. CEK — kolom sudah ada? (0 baris = belum, lanjut ke 2)
SELECT table_name, column_name
  FROM user_tab_columns
 WHERE table_name = 'LBMST_CLABITEMS' AND column_name IN ('SPESIMEN_KODE', 'SPESIMEN_DISPLAY');

-- 2. TAMBAH KOLOM
ALTER TABLE lbmst_clabitems ADD (
    spesimen_kode    VARCHAR2(20),
    spesimen_display VARCHAR2(100)
);

-- 3. REFRESH SELURUH ITEM: LOINC + JENIS SPESIMEN (kode + display) — menimpa isian sebelumnya
--    Sumber: master lab DB lokal SIRUS 2026-12-19 (228 item). Kunci = clab_id + clabitem_id (product_id bisa beda antar env).
--    Item yang LOINC-nya kosong di lokal: LOINC TIDAK disentuh (hanya spesimen) — supaya isian PROD tidak terhapus.
--    CEK di PROD dulu, ID bisa berbeda:
--      SELECT d.clab_id, c.clab_desc, d.clabitem_id, d.clabitem_desc, d.loinc_code, d.loinc_display, d.spesimen_kode, d.spesimen_display
--        FROM lbmst_clabitems d LEFT JOIN lbmst_clabs c ON c.clab_id = d.clab_id ORDER BY c.app_seq, d.item_seq;
--    Spesimen: 119297000 Darah · 119364003 Serum · 119361006 Plasma · 122592007 Serum/Plasma · 122575003 Urin
--              119339001 Feses · 119334006 Sputum · 258500001 Swab Nasofaring
--    LOINC master masih menunggu koreksi pihak lab (daftar periksa cek-loinc-spesimen-lab-2026-12-19.xlsx).

-- [HE001] DL 3 DIFF
UPDATE lbmst_clabitems SET loinc_code = '58410-2', loinc_display = 'CBC panel - Blood by Automated count', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'HE00001';  -- HEMATOLOGI 3 DIFF
UPDATE lbmst_clabitems SET loinc_code = '718-7', loinc_display = 'Hemoglobin [Mass/volume] in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'HA00002';  -- HAEMOGLOBIN
UPDATE lbmst_clabitems SET loinc_code = '789-8', loinc_display = 'Erythrocytes [#/volume] in Blood by Automated count', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'ER00003';  -- ERITROSIT
UPDATE lbmst_clabitems SET loinc_code = '6690-2', loinc_display = 'Leukocytes [#/volume] in Blood by Automated count', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'LE00004';  -- LEUKOSIT
UPDATE lbmst_clabitems SET loinc_code = '4537-7', loinc_display = 'Erythrocyte sedimentation rate', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'LE00005';  -- LED JAM KE 1
UPDATE lbmst_clabitems SET loinc_code = '4537-7', loinc_display = 'Erythrocyte sedimentation rate', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'LE00140';  -- LED JAM KE 2
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'JE00053';  -- *JENIS LEUKOSIT (LOINC belum ada)
UPDATE lbmst_clabitems SET loinc_code = '713-8', loinc_display = 'Eosinophils/100 leukocytes in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'EO00006';  -- - EOSINOFIL
UPDATE lbmst_clabitems SET loinc_code = '706-2', loinc_display = 'Basophils/100 leukocytes in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'BA00007';  -- - BASOFIL
UPDATE lbmst_clabitems SET loinc_code = '770-8', loinc_display = 'Neutrophils/100 leukocytes in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'SE00009';  -- - NEUTROFIL
UPDATE lbmst_clabitems SET loinc_code = '736-9', loinc_display = 'Lymphocytes/100 leukocytes in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'LI00010';  -- - LIMPHOSIT
UPDATE lbmst_clabitems SET loinc_code = '5905-5', loinc_display = 'Monocytes/100 leukocytes in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'MO00011';  -- - MONOSIT
UPDATE lbmst_clabitems SET loinc_code = '777-3', loinc_display = 'Platelets [#/volume] in Blood by Automated count', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'TR00012';  -- TROMBOSIT
UPDATE lbmst_clabitems SET loinc_code = '4544-3', loinc_display = 'Hematocrit [Volume Fraction] of Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'HA00013';  -- HAEMATOKRIT
UPDATE lbmst_clabitems SET loinc_code = '751-8', loinc_display = 'Neutrophils [#/volume] in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'GR00130';  -- GRAN#
UPDATE lbmst_clabitems SET loinc_code = '731-0', loinc_display = 'Lymphocytes [#/volume] in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'LY00128';  -- LYMPH#
UPDATE lbmst_clabitems SET loinc_code = '785-6', loinc_display = 'MCH [Entitic mass]', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'MC001311';  -- MCH
UPDATE lbmst_clabitems SET loinc_code = '786-4', loinc_display = 'MCHC [Mass/volume]', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'MC00132';  -- MCHC
UPDATE lbmst_clabitems SET loinc_code = '787-2', loinc_display = 'MCV [Entitic volume]', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'MC00131';  -- MCV
UPDATE lbmst_clabitems SET loinc_code = '742-7', loinc_display = 'Monocytes [#/volume] in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'MI00129';  -- MID#
UPDATE lbmst_clabitems SET loinc_code = '32623-1', loinc_display = 'Platelet mean volume [Entitic volume]', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'MP00135';  -- MPV
UPDATE lbmst_clabitems SET loinc_code = '49497-1', loinc_display = 'Platelets large [#/volume] in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'P-00138';  -- P-LCC
UPDATE lbmst_clabitems SET loinc_code = '71260-4', loinc_display = 'Platelets large/100 platelets in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'P-00139';  -- P-LRC
UPDATE lbmst_clabitems SET loinc_code = '37854-8', loinc_display = 'Plateletcrit [Volume Fraction] in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'PC00137';  -- PCT
UPDATE lbmst_clabitems SET loinc_code = '32207-3', loinc_display = 'Platelet distribution width [Entitic volume]', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'PD00136';  -- PDW
UPDATE lbmst_clabitems SET loinc_code = '788-0', loinc_display = 'Erythrocyte distribution width [Ratio] by Automated count', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'RD00133';  -- RDW-CV
UPDATE lbmst_clabitems SET loinc_code = '21000-5', loinc_display = 'Erythrocyte distribution width [Entitic volume]', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'RD00134';  -- RDW-SD
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE001' AND clabitem_id = 'BA00008';  -- (tanpa nama) (LOINC belum ada)

-- [HE005] DL 5DIFF
UPDATE lbmst_clabitems SET loinc_code = '57021-8', loinc_display = 'CBC W Ordered Manual Differential panel - Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'HE00005';  -- HEMATOLOGI 5DIFF
UPDATE lbmst_clabitems SET loinc_code = '718-7', loinc_display = 'Hemoglobin [Mass/volume] in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'HA500002';  -- HAEMOGLOBIN
UPDATE lbmst_clabitems SET loinc_code = '789-8', loinc_display = 'Erythrocytes [#/volume] in Blood by Automated count', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'ER500003';  -- ERITROSIT
UPDATE lbmst_clabitems SET loinc_code = '6690-2', loinc_display = 'Leukocytes [#/volume] in Blood by Automated count', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'LE500004';  -- LEUKOSIT
UPDATE lbmst_clabitems SET loinc_code = '4537-7', loinc_display = 'Erythrocyte sedimentation rate', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'LE500005';  -- LED JAM KE 1
UPDATE lbmst_clabitems SET loinc_code = '4537-7', loinc_display = 'Erythrocyte sedimentation rate', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'LE500140';  -- LED JAM KE 2
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'JE500053';  -- *JENIS LEUKOSIT (LOINC belum ada)
UPDATE lbmst_clabitems SET loinc_code = '713-8', loinc_display = 'Eosinophils/100 leukocytes in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'EO500006';  -- - EOSINOFIL
UPDATE lbmst_clabitems SET loinc_code = '706-2', loinc_display = 'Basophils/100 leukocytes in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'BA500007';  -- - BASOFIL
UPDATE lbmst_clabitems SET loinc_code = '770-8', loinc_display = 'Neutrophils/100 leukocytes in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'SE500009';  -- - NEUTROFIL
UPDATE lbmst_clabitems SET loinc_code = '736-9', loinc_display = 'Lymphocytes/100 leukocytes in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'LI500010';  -- - LIMPHOSIT
UPDATE lbmst_clabitems SET loinc_code = '5905-5', loinc_display = 'Monocytes/100 leukocytes in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'MO500011';  -- - MONOSIT
UPDATE lbmst_clabitems SET loinc_code = '777-3', loinc_display = 'Platelets [#/volume] in Blood by Automated count', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'TR500012';  -- TROMBOSIT
UPDATE lbmst_clabitems SET loinc_code = '4544-3', loinc_display = 'Hematocrit [Volume Fraction] of Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'HA500013';  -- HAEMATOKRIT
UPDATE lbmst_clabitems SET loinc_code = '704-7', loinc_display = 'Basophils [#/volume] in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'BA00206';  -- BASOFIL#
UPDATE lbmst_clabitems SET loinc_code = '711-2', loinc_display = 'Eosinophils [#/volume] in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'EO00205';  -- EOSINOFIL#
UPDATE lbmst_clabitems SET loinc_code = '751-8', loinc_display = 'Neutrophils [#/volume] in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'GR500130';  -- NEUTROFIL#
UPDATE lbmst_clabitems SET loinc_code = '731-0', loinc_display = 'Lymphocytes [#/volume] in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'LY500128';  -- LYMPHOSIT#
UPDATE lbmst_clabitems SET loinc_code = '742-7', loinc_display = 'Monocytes [#/volume] in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'MI500129';  -- MONOSIT#
UPDATE lbmst_clabitems SET loinc_code = '785-6', loinc_display = 'MCH [Entitic mass]', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'MC5001311';  -- MCH
UPDATE lbmst_clabitems SET loinc_code = '786-4', loinc_display = 'MCHC [Mass/volume]', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'MC500132';  -- MCHC
UPDATE lbmst_clabitems SET loinc_code = '787-2', loinc_display = 'MCV [Entitic volume]', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'MC500131';  -- MCV
UPDATE lbmst_clabitems SET loinc_code = '32623-1', loinc_display = 'Platelet mean volume [Entitic volume]', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'MP500135';  -- MPV
UPDATE lbmst_clabitems SET loinc_code = '49497-1', loinc_display = 'Platelets large [#/volume] in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'P5-00138';  -- P-LCC
UPDATE lbmst_clabitems SET loinc_code = '71260-4', loinc_display = 'Platelets large/100 platelets in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'P5-00139';  -- P-LRC
UPDATE lbmst_clabitems SET loinc_code = '37854-8', loinc_display = 'Plateletcrit [Volume Fraction] in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'PC500137';  -- PCT
UPDATE lbmst_clabitems SET loinc_code = '32207-3', loinc_display = 'Platelet distribution width [Entitic volume]', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'PD500136';  -- PDW
UPDATE lbmst_clabitems SET loinc_code = '788-0', loinc_display = 'Erythrocyte distribution width [Ratio]', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'RD500133';  -- RDW-CV
UPDATE lbmst_clabitems SET loinc_code = '21000-5', loinc_display = 'Erythrocyte distribution width [Entitic volume]', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'RD500134';  -- RDW-SD
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HE005' AND clabitem_id = 'BA500008';  -- (tanpa nama) (LOINC belum ada)

-- [WI004] WIDAL
UPDATE lbmst_clabitems SET loinc_code = '24331-1', loinc_display = 'Lipid 1996 panel - Serum or Plasma', spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'WI004' AND clabitem_id = 'WI00021';  -- WIDAL
UPDATE lbmst_clabitems SET loinc_code = '5765-5', loinc_display = 'Salmonella typhi O Ab [Titer] in Serum', spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'WI004' AND clabitem_id = 'S.00022';  -- S.TYPHY O
UPDATE lbmst_clabitems SET loinc_code = '5764-8', loinc_display = 'Salmonella typhi H Ab [Titer] in Serum', spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'WI004' AND clabitem_id = 'S.00023';  -- S.TYPHY H
UPDATE lbmst_clabitems SET loinc_code = '5758-0', loinc_display = 'Salmonella paratyphi A Ab [Titer] in Serum', spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'WI004' AND clabitem_id = 'S.00024';  -- S.PARATYPHY A
UPDATE lbmst_clabitems SET loinc_code = '5760-6', loinc_display = 'Salmonella paratyphi B Ab [Titer] in Serum', spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'WI004' AND clabitem_id = 'S.00025';  -- S.PARATHYPHY B

-- [KG002] KADAR GULA DARAH
UPDATE lbmst_clabitems SET loinc_code = '1558-6', loinc_display = 'Fasting glucose [Mass/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'KG002' AND clabitem_id = 'GU00014';  -- GULA DARAH PUASA
UPDATE lbmst_clabitems SET loinc_code = '2339-0', loinc_display = 'Glucose [Mass/volume] in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'KG002' AND clabitem_id = 'GU00016';  -- GULA DARAH SEWAKTU
UPDATE lbmst_clabitems SET loinc_code = '1521-4', loinc_display = 'Glucose [Mass/volume] in Serum or Plasma --2 hours post meal', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'KG002' AND clabitem_id = 'GU00015';  -- GULA DARAH 2 JAM PP
UPDATE lbmst_clabitems SET loinc_code = '4548-4', loinc_display = 'Hemoglobin A1c/Hemoglobin.total in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'KG002' AND clabitem_id = 'HB00090';  -- HBA 1C

-- [FA006] FAAL HATI
UPDATE lbmst_clabitems SET loinc_code = '1920-8', loinc_display = 'Aspartate aminotransferase [Enzymatic activity/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'FA006' AND clabitem_id = 'SG00044';  -- SGOT
UPDATE lbmst_clabitems SET loinc_code = '1742-6', loinc_display = 'Alanine aminotransferase [Enzymatic activity/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'FA006' AND clabitem_id = 'SG00045';  -- SGPT
UPDATE lbmst_clabitems SET loinc_code = '1751-7', loinc_display = 'Albumin [Mass/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'FA006' AND clabitem_id = 'AL00046';  -- ALBUMIN
UPDATE lbmst_clabitems SET loinc_code = '5195-3', loinc_display = 'Hepatitis B virus surface Ag [Presence] in Serum', spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'FA006' AND clabitem_id = 'HB00047';  -- HBS AG
UPDATE lbmst_clabitems SET loinc_code = '1968-7', loinc_display = 'Bilirubin.direct [Mass/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'FA006' AND clabitem_id = 'BI00042';  -- BIL DIREC
UPDATE lbmst_clabitems SET loinc_code = '1971-1', loinc_display = 'Bilirubin.indirect [Mass/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'FA006' AND clabitem_id = 'BI00043';  -- BIL INDIREC
UPDATE lbmst_clabitems SET loinc_code = '10834-0', loinc_display = 'Globulin [Mass/volume] in Serum by calculation', spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'FA006' AND clabitem_id = 'GL00074';  -- GLOBULIN
UPDATE lbmst_clabitems SET loinc_code = '2885-2', loinc_display = 'Protein [Mass/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'FA006' AND clabitem_id = 'TO00073';  -- TOT.PROTEIN
UPDATE lbmst_clabitems SET loinc_code = '1975-2', loinc_display = 'Bilirubin.total [Mass/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'FA006' AND clabitem_id = 'BI00075';  -- BIL.TOTAL
UPDATE lbmst_clabitems SET loinc_code = '6768-6', loinc_display = 'Alkaline phosphatase [Enzymatic activity/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'FA006' AND clabitem_id = 'AL00146';  -- ALKALINE PHOSPATASE
UPDATE lbmst_clabitems SET loinc_code = '2324-2', loinc_display = 'Gamma glutamyl transferase [Enzymatic activity/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'FA006' AND clabitem_id = 'GA00144';  -- GAMMA GT 1 TAHUN - 12 TAHUN
UPDATE lbmst_clabitems SET loinc_code = '2324-2', loinc_display = 'Gamma glutamyl transferase [Enzymatic activity/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'FA006' AND clabitem_id = 'GA00145';  -- GAMMA GT 13 TAHUN - 18 TAHUN
UPDATE lbmst_clabitems SET loinc_code = '2324-2', loinc_display = 'Gamma glutamyl transferase [Enzymatic activity/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'FA006' AND clabitem_id = 'GA00142';  -- GAMMA GT 1HARI - 6 BULAN
UPDATE lbmst_clabitems SET loinc_code = '2324-2', loinc_display = 'Gamma glutamyl transferase [Enzymatic activity/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'FA006' AND clabitem_id = 'GA00143';  -- GAMMA GT 6 BLN - 1 TAHUN
UPDATE lbmst_clabitems SET loinc_code = '2324-2', loinc_display = 'Gamma glutamyl transferase [Enzymatic activity/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'FA006' AND clabitem_id = 'GA00141';  -- GAMMA GT DEWASA

-- [FA005] FAAL GINJAL
UPDATE lbmst_clabitems SET loinc_code = '24363-4', loinc_display = 'Renal function panel - Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'FA005' AND clabitem_id = 'RF00026';  -- RFT
UPDATE lbmst_clabitems SET loinc_code = '3094-0', loinc_display = 'Urea nitrogen [Mass/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'FA005' AND clabitem_id = 'BU00028';  -- BUN
UPDATE lbmst_clabitems SET loinc_code = '3091-6', loinc_display = 'Urea nitrogen [Mass/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'FA005' AND clabitem_id = 'UR00027';  -- UREUM
UPDATE lbmst_clabitems SET loinc_code = '2160-0', loinc_display = 'Creatinine [Mass/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'FA005' AND clabitem_id = 'CR00029';  -- CREATININ

-- [URIC] URIC ACID
UPDATE lbmst_clabitems SET loinc_code = '3084-1', loinc_display = 'Urate [Mass/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'URIC' AND clabitem_id = 'UR00055';  -- URIC ACID

-- [LE003] FAAL LEMAK
UPDATE lbmst_clabitems SET loinc_code = '2571-8', loinc_display = 'Triglyceride [Mass/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'LE003' AND clabitem_id = 'TR00017';  -- TRIGLYSERIDA
UPDATE lbmst_clabitems SET loinc_code = '2085-9', loinc_display = 'HDL Cholesterol [Mass/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'LE003' AND clabitem_id = 'HD00019';  -- HDL-CHOLESTEROL
UPDATE lbmst_clabitems SET loinc_code = '2089-1', loinc_display = 'LDL Cholesterol [Mass/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'LE003' AND clabitem_id = 'LD00020';  -- LDL CHOLESTEROL
UPDATE lbmst_clabitems SET loinc_code = '2093-3', loinc_display = 'Cholesterol [Mass/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'LE003' AND clabitem_id = 'CH00018';  -- CHOLESTEROL

-- [UR007] URINE
UPDATE lbmst_clabitems SET loinc_code = '24362-6', loinc_display = 'Urinalysis complete panel - Urine', spesimen_kode = '122575003', spesimen_display = 'Urine specimen' WHERE clab_id = 'UR007' AND clabitem_id = 'UR00030';  -- URIN LENGKAP
UPDATE lbmst_clabitems SET loinc_code = '5770-3', loinc_display = 'Albumin [Presence] in Urine by Test strip', spesimen_kode = '122575003', spesimen_display = 'Urine specimen' WHERE clab_id = 'UR007' AND clabitem_id = 'AL00031';  -- ALBUMIN
UPDATE lbmst_clabitems SET loinc_code = '1977-8', loinc_display = 'Bilirubin [Presence] in Urine by Test strip', spesimen_kode = '122575003', spesimen_display = 'Urine specimen' WHERE clab_id = 'UR007' AND clabitem_id = 'BI00032';  -- BILIRUBIN
UPDATE lbmst_clabitems SET loinc_code = '5792-7', loinc_display = 'Glucose [Presence] in Urine by Test strip', spesimen_kode = '122575003', spesimen_display = 'Urine specimen' WHERE clab_id = 'UR007' AND clabitem_id = 'RE00033';  -- REDUKSI
UPDATE lbmst_clabitems SET spesimen_kode = '122575003', spesimen_display = 'Urine specimen' WHERE clab_id = 'UR007' AND clabitem_id = 'SE00054';  -- *SEDIMEN (LOINC belum ada)
UPDATE lbmst_clabitems SET loinc_code = '5808-1', loinc_display = 'Erythrocytes [#/area] in Urine sediment by Microscopy', spesimen_kode = '122575003', spesimen_display = 'Urine specimen' WHERE clab_id = 'UR007' AND clabitem_id = 'ER00036';  -- - ERYTROSIT
UPDATE lbmst_clabitems SET loinc_code = '5821-4', loinc_display = 'Leukocytes [#/area] in Urine sediment by Microscopy', spesimen_kode = '122575003', spesimen_display = 'Urine specimen' WHERE clab_id = 'UR007' AND clabitem_id = 'LE00037';  -- - LEUKOSIT
UPDATE lbmst_clabitems SET loinc_code = '11277-1', loinc_display = 'Epithelial cells [#/area] in Urine sediment by Microscopy', spesimen_kode = '122575003', spesimen_display = 'Urine specimen' WHERE clab_id = 'UR007' AND clabitem_id = 'EP00038';  -- - EPYTHEL
UPDATE lbmst_clabitems SET spesimen_kode = '122575003', spesimen_display = 'Urine specimen' WHERE clab_id = 'UR007' AND clabitem_id = 'SY00039';  -- - SYLINDER (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '122575003', spesimen_display = 'Urine specimen' WHERE clab_id = 'UR007' AND clabitem_id = 'KR00040';  -- - KRISTAL (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '122575003', spesimen_display = 'Urine specimen' WHERE clab_id = 'UR007' AND clabitem_id = 'LA00041';  -- - LAIN-LAIN (LOINC belum ada)
UPDATE lbmst_clabitems SET loinc_code = '5818-0', loinc_display = 'Urobilinogen [Presence] in Urine by Test strip', spesimen_kode = '122575003', spesimen_display = 'Urine specimen' WHERE clab_id = 'UR007' AND clabitem_id = 'UR00034';  -- UROBILINOGEN
UPDATE lbmst_clabitems SET loinc_code = '5797-6', loinc_display = 'Ketones [Presence] in Urine by Test strip', spesimen_kode = '122575003', spesimen_display = 'Urine specimen' WHERE clab_id = 'UR007' AND clabitem_id = 'KE00035';  -- KETON
UPDATE lbmst_clabitems SET loinc_code = '5802-4', loinc_display = 'Nitrite [Presence] in Urine by Test strip', spesimen_kode = '122575003', spesimen_display = 'Urine specimen' WHERE clab_id = 'UR007' AND clabitem_id = 'NI00172';  -- NITRIT

-- [GOL] GOLONGAN DARAH
UPDATE lbmst_clabitems SET loinc_code = '883-9', loinc_display = 'ABO group [Type] in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'GOL' AND clabitem_id = 'GO00056';  -- GOLONGAN DARAH

-- [LI008] LAIN-LAIN
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'LI008' AND clabitem_id = 'MA00048';  -- MALARIA (LOINC belum ada)
UPDATE lbmst_clabitems SET loinc_code = '51587-4', loinc_display = 'Plasmodium falciparum Ag [Presence] in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'LI008' AND clabitem_id = 'PL00088';  -- PLASMADIUM FALCIPARUM
UPDATE lbmst_clabitems SET loinc_code = '51588-2', loinc_display = 'Plasmodium vivax Ag [Presence] in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'LI008' AND clabitem_id = 'PL00089';  -- PLASMADIUM VIVAX
UPDATE lbmst_clabitems SET loinc_code = '58408-6', loinc_display = 'Peripheral blood smear interpretation', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'LI008' AND clabitem_id = 'HA00050';  -- HAPUSAN DARAH
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'LI008' AND clabitem_id = 'ER00068';  -- *ERYTROSIT (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'LI008' AND clabitem_id = 'LE00069';  -- *LEUKOSIT (LOINC belum ada)
UPDATE lbmst_clabitems SET loinc_code = '11067-6', loinc_display = 'Bleeding time', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'LI008' AND clabitem_id = 'BT00072';  -- BT
UPDATE lbmst_clabitems SET loinc_code = '3184-9', loinc_display = 'Coagulation tissue factor induced.clot time', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'LI008' AND clabitem_id = 'CT00071';  -- CT
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'LI008' AND clabitem_id = 'TR00070';  -- *TROMBOCYTE (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'LI008' AND clabitem_id = 'B-00100';  -- (tanpa nama) (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'LI008' AND clabitem_id = 'FE00051';  -- (tanpa nama) (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'LI008' AND clabitem_id = 'B-00118';  -- (tanpa nama) (LOINC belum ada)
UPDATE lbmst_clabitems SET loinc_code = '2106-3', loinc_display = 'Choriogonadotropin (pregnancy test) [Presence] in Urine', spesimen_kode = '122575003', spesimen_display = 'Urine specimen' WHERE clab_id = 'LI008' AND clabitem_id = 'PL00049';  -- PLANO TEST
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'LI008' AND clabitem_id = 'HI00052';  -- (tanpa nama) (LOINC belum ada)

-- [BTA] BTA
UPDATE lbmst_clabitems SET loinc_code = '11545-1', loinc_display = 'Mycobacterium sp identified in Specimen by Acid fast stain', spesimen_kode = '119334006', spesimen_display = 'Sputum specimen' WHERE clab_id = 'BTA' AND clabitem_id = 'BT00064';  -- BTA PAGI
UPDATE lbmst_clabitems SET loinc_code = '11545-1', loinc_display = 'Mycobacterium sp identified in Specimen by Acid fast stain', spesimen_kode = '119334006', spesimen_display = 'Sputum specimen' WHERE clab_id = 'BTA' AND clabitem_id = 'BT00066';  -- BTA SEWAKTU
UPDATE lbmst_clabitems SET loinc_code = '11545-1', loinc_display = 'Mycobacterium sp identified in Specimen by Acid fast stain', spesimen_kode = '119334006', spesimen_display = 'Sputum specimen' WHERE clab_id = 'BTA' AND clabitem_id = 'BT00065';  -- BTA SORE

-- [FL] FECES LENGKAP
UPDATE lbmst_clabitems SET loinc_code = '24362-6', loinc_display = 'Urinalysis complete panel - Urine', spesimen_kode = '119339001', spesimen_display = 'Stool specimen' WHERE clab_id = 'FL' AND clabitem_id = 'MA00067';  -- FECES LENGKAP
UPDATE lbmst_clabitems SET spesimen_kode = '119339001', spesimen_display = 'Stool specimen' WHERE clab_id = 'FL' AND clabitem_id = 'MA00059';  -- MAKROS (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119339001', spesimen_display = 'Stool specimen' WHERE clab_id = 'FL' AND clabitem_id = 'MA00061';  -- *BAU (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119339001', spesimen_display = 'Stool specimen' WHERE clab_id = 'FL' AND clabitem_id = 'MA00062';  -- *LENDIR (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119339001', spesimen_display = 'Stool specimen' WHERE clab_id = 'FL' AND clabitem_id = 'MA00058';  -- *WARNA (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119339001', spesimen_display = 'Stool specimen' WHERE clab_id = 'FL' AND clabitem_id = 'MA00060';  -- *KONSISTENSI (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119339001', spesimen_display = 'Stool specimen' WHERE clab_id = 'FL' AND clabitem_id = 'MI00063';  -- MIKROSKOPIS (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119339001', spesimen_display = 'Stool specimen' WHERE clab_id = 'FL' AND clabitem_id = '* 00169';  -- *PARASIT (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119339001', spesimen_display = 'Stool specimen' WHERE clab_id = 'FL' AND clabitem_id = '* 00168';  -- *LEUKOSIT (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119339001', spesimen_display = 'Stool specimen' WHERE clab_id = 'FL' AND clabitem_id = '*S00167';  -- *ERYTROSIT (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119339001', spesimen_display = 'Stool specimen' WHERE clab_id = 'FL' AND clabitem_id = '*L00170';  -- *LAIN-LAIN (LOINC belum ada)

-- [DHF] DENGUE IG G / IG M
UPDATE lbmst_clabitems SET loinc_code = '75377-2', loinc_display = 'Dengue virus NS1 Ag panel - Serum', spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'DHF' AND clabitem_id = 'TE00080';  -- TEST DENGUE
UPDATE lbmst_clabitems SET spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'DHF' AND clabitem_id = 'DE00087';  -- DENGUE CONTROL (LOINC belum ada)
UPDATE lbmst_clabitems SET loinc_code = '29676-4', loinc_display = 'Dengue virus IgG Ab [Presence] in Serum', spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'DHF' AND clabitem_id = 'DE00083';  -- DENGUE IG G
UPDATE lbmst_clabitems SET loinc_code = '29504-8', loinc_display = 'Dengue virus IgM Ab [Presence] in Serum', spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'DHF' AND clabitem_id = 'DE00084';  -- DENGUE IG M

-- [T4] TYROID TYPE 4
UPDATE lbmst_clabitems SET loinc_code = '3026-2', loinc_display = 'Thyroxine (T4) [Moles/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'T4' AND clabitem_id = 'T400094';  -- T4

-- [TESTO] TESTOSTERON
UPDATE lbmst_clabitems SET loinc_code = '2986-8', loinc_display = 'Testosterone [Mass/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'TESTO' AND clabitem_id = 'TE00093';  -- TESTOSTERON

-- [CTN-1] C-TROPONIN I
UPDATE lbmst_clabitems SET loinc_code = '49563-0', loinc_display = 'Troponin I.cardiac [Mass/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'CTN-1' AND clabitem_id = 'CT00092';  -- C-TROPONIN I

-- [CEA] CARCINO EMBRIOTIC ANTIGEN
UPDATE lbmst_clabitems SET loinc_code = '2039-6', loinc_display = 'Carcinoembryonic Ag [Mass/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'CEA' AND clabitem_id = 'CE00091';  -- CEA

-- [TSH] TIROID STIMULATING HORMONE
UPDATE lbmst_clabitems SET loinc_code = '3016-3', loinc_display = 'Thyrotropin [Units/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'TSH' AND clabitem_id = 'TS00097';  -- TSH HAMIL TRIMESTER 1
UPDATE lbmst_clabitems SET loinc_code = '3016-3', loinc_display = 'Thyrotropin [Units/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'TSH' AND clabitem_id = 'TS00099';  -- TSH HAMIL TRIMESTER 3
UPDATE lbmst_clabitems SET loinc_code = '3016-3', loinc_display = 'Thyrotropin [Units/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'TSH' AND clabitem_id = 'TS00098';  -- TSH HAMIL TRIMESTER 2
UPDATE lbmst_clabitems SET loinc_code = '3016-3', loinc_display = 'Thyrotropin [Units/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'TSH' AND clabitem_id = 'TS00096';  -- TSH 55-87
UPDATE lbmst_clabitems SET loinc_code = '3016-3', loinc_display = 'Thyrotropin [Units/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'TSH' AND clabitem_id = 'TS00095';  -- TSH 21-54

-- [BTAD] BTA DOT
UPDATE lbmst_clabitems SET loinc_code = '11545-1', loinc_display = 'Mycobacterium sp identified in Specimen by Acid fast stain', spesimen_kode = '119334006', spesimen_display = 'Sputum specimen' WHERE clab_id = 'BTAD' AND clabitem_id = 'BT00104';  -- BTA DOT
UPDATE lbmst_clabitems SET loinc_code = '11545-1', loinc_display = 'Mycobacterium sp identified in Specimen by Acid fast stain', spesimen_kode = '119334006', spesimen_display = 'Sputum specimen' WHERE clab_id = 'BTAD' AND clabitem_id = 'BT00105';  -- BTA SEWAKTU 1
UPDATE lbmst_clabitems SET loinc_code = '11545-1', loinc_display = 'Mycobacterium sp identified in Specimen by Acid fast stain', spesimen_kode = '119334006', spesimen_display = 'Sputum specimen' WHERE clab_id = 'BTAD' AND clabitem_id = 'BT00106';  -- BTA PAGI
UPDATE lbmst_clabitems SET loinc_code = '11545-1', loinc_display = 'Mycobacterium sp identified in Specimen by Acid fast stain', spesimen_kode = '119334006', spesimen_display = 'Sputum specimen' WHERE clab_id = 'BTAD' AND clabitem_id = 'BT00107';  -- BTA SEWAKTU 2

-- [TOXO] PEMERIKSAAN TOXOPLASMA
UPDATE lbmst_clabitems SET loinc_code = '56888-1', loinc_display = 'Toxoplasma gondii Ab panel - Serum', spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'TOXO' AND clabitem_id = 'TO00109';  -- TOXOPLASMA
UPDATE lbmst_clabitems SET spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'TOXO' AND clabitem_id = 'TO00111';  -- TOXOPLASMA CONTROL (LOINC belum ada)
UPDATE lbmst_clabitems SET loinc_code = '8039-1', loinc_display = 'Toxoplasma gondii IgG Ab [Units/volume] in Serum', spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'TOXO' AND clabitem_id = 'TO00110';  -- TOXOPLASMA IGG
UPDATE lbmst_clabitems SET loinc_code = '8040-9', loinc_display = 'Toxoplasma gondii IgM Ab [Units/volume] in Serum', spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'TOXO' AND clabitem_id = 'TO00112';  -- TOXOPLASMA IGM

-- [NS1] NS 1
UPDATE lbmst_clabitems SET loinc_code = '75377-2', loinc_display = 'Dengue virus NS1 Ag [Presence] in Serum by Immunoassay', spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'NS1' AND clabitem_id = 'PE00113';  -- NS 1

-- [B20S] 
UPDATE lbmst_clabitems SET spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'B20S' AND clabitem_id = 'B-00147';  -- (tanpa nama) (LOINC belum ada)

-- [B20I] 
UPDATE lbmst_clabitems SET spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'B20I' AND clabitem_id = 'B-00125';  -- (tanpa nama) (LOINC belum ada)

-- [B20O] 
UPDATE lbmst_clabitems SET spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'B20O' AND clabitem_id = 'B-00126';  -- (tanpa nama) (LOINC belum ada)

-- [N001] ANTI SARS-COV-2
UPDATE lbmst_clabitems SET spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'N001' AND clabitem_id = 'N 00158';  -- ANTI SARS-COV-2 (LOINC belum ada)
UPDATE lbmst_clabitems SET loinc_code = '94563-4', loinc_display = 'SARS-CoV-2 IgG Ab [Presence] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'N001' AND clabitem_id = 'IG00159';  -- IGG
UPDATE lbmst_clabitems SET loinc_code = '94564-2', loinc_display = 'SARS-CoV-2 IgM Ab [Presence] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'N001' AND clabitem_id = 'IGM00159';  -- IGM
UPDATE lbmst_clabitems SET spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'N001' AND clabitem_id = 'SC00143';  -- (tanpa nama) (LOINC belum ada)

-- [SAL] ANTI SALMONELLA (IMMUNOASSAY / TYPHIDOT)
UPDATE lbmst_clabitems SET spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'SAL' AND clabitem_id = 'IG00151';  -- IGM - ANTI SALMONELLA (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'SAL' AND clabitem_id = 'IG00150';  -- IGG - ANTI SALMONELLA (LOINC belum ada)
UPDATE lbmst_clabitems SET loinc_code = '69668-2', loinc_display = 'Salmonella sp Ab panel - Serum', spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'SAL' AND clabitem_id = 'AN00150';  -- ANTI SALMONELLA

-- [CK-MB] CK-MB
UPDATE lbmst_clabitems SET loinc_code = '32673-6', loinc_display = 'Creatine kinase.MB [Mass/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'CK-MB' AND clabitem_id = 'CK00154';  -- CK-MB

-- [PROG5] 
UPDATE lbmst_clabitems SET spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'PROG5' AND clabitem_id = 'HB00155';  -- (tanpa nama) (LOINC belum ada)

-- [PROG4] 
UPDATE lbmst_clabitems SET spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'PROG4' AND clabitem_id = 'PR00151';  -- (tanpa nama) (LOINC belum ada)

-- [RK] RETIKULOSIT
UPDATE lbmst_clabitems SET loinc_code = '17849-1', loinc_display = 'Reticulocytes/100 erythrocytes in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'RK' AND clabitem_id = 'RE00153';  -- RETIKULOSIT

-- [HDT] HAPUSAN DARAH TEPI
UPDATE lbmst_clabitems SET loinc_code = '58408-6', loinc_display = 'Peripheral blood smear interpretation', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HDT' AND clabitem_id = 'HA00152';  -- HAPUSAN DARAH TEPI

-- [ANTI] ANTI HCV
UPDATE lbmst_clabitems SET spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'ANTI' AND clabitem_id = 'AN00227';  -- ANTI HCV STARTES DINKES (LOINC belum ada)

-- [B20V] TYROID TYPE 3
UPDATE lbmst_clabitems SET loinc_code = '3053-6', loinc_display = 'Triiodothyronine (T3) [Moles/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'B20V' AND clabitem_id = 'B-00127';  -- T3

-- [BGA] BLOOD GAS ANALYSIS (BGA)
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'BGA' AND clabitem_id = 'BL00213';  -- BLOOD GAS ANALYSIS (BGA) (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'BGA' AND clabitem_id = 'PH00214';  -- PH (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'BGA' AND clabitem_id = 'PC00215';  -- PCO2 (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'BGA' AND clabitem_id = 'PO00216';  -- PO2 (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'BGA' AND clabitem_id = 'SO00219';  -- SO2 (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'BGA' AND clabitem_id = 'KA00221';  -- KALIUM (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'BGA' AND clabitem_id = 'NA00222';  -- NATRIUM (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'BGA' AND clabitem_id = 'CA00224';  -- CALCIUM (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'BGA' AND clabitem_id = 'CH00223';  -- CHLORIDA (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'BGA' AND clabitem_id = 'LA00225';  -- LAC (ASAM LACTAT) (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'BGA' AND clabitem_id = 'HC00218';  -- HCO3 (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'BGA' AND clabitem_id = 'BE00217';  -- BE (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'BGA' AND clabitem_id = 'TC00220';  -- TCO2 (LOINC belum ada)

-- [BILIR] BILIRUBIN BAYI 25-48 JAM
UPDATE lbmst_clabitems SET loinc_code = '1975-2', loinc_display = 'Bilirubin.total [Mass/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'BILIR' AND clabitem_id = 'BI00208';  -- BILIRUBIN BAYI 25-48 JAM

-- [BILRU] BILIRUBIN BAYI 24 JAM
UPDATE lbmst_clabitems SET loinc_code = '1975-2', loinc_display = 'Bilirubin.total [Mass/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'BILRU' AND clabitem_id = 'BI00207';  -- BILIRUBIN BAYI 24 JAM

-- [D-DIM] D-DIMER
UPDATE lbmst_clabitems SET loinc_code = '48065-7', loinc_display = 'Fibrin D-dimer FEU [Mass/volume] in Platelet poor plasma', spesimen_kode = '119361006', spesimen_display = 'Plasma specimen' WHERE clab_id = 'D-DIM' AND clabitem_id = 'D-00159';  -- D-DIMER

-- [ELEKT] ELEKTROLIT
UPDATE lbmst_clabitems SET loinc_code = '2951-2', loinc_display = 'Sodium [Moles/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'ELEKT' AND clabitem_id = 'NA00165';  -- NATRIUM
UPDATE lbmst_clabitems SET loinc_code = '2823-3', loinc_display = 'Potassium [Moles/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'ELEKT' AND clabitem_id = 'KA00164';  -- KALIUM
UPDATE lbmst_clabitems SET loinc_code = '2075-0', loinc_display = 'Chloride [Moles/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'ELEKT' AND clabitem_id = 'CH00166';  -- CHLORIDA

-- [FT4] FT4
UPDATE lbmst_clabitems SET loinc_code = '3024-7', loinc_display = 'Thyroxine (T4) free [Moles/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'FT4' AND clabitem_id = 'FT00171';  -- FT4

-- [GB RA] HBSAG GB RAPID (DIN)
UPDATE lbmst_clabitems SET loinc_code = '5195-3', loinc_display = 'Hepatitis B virus surface Ag [Presence] in Serum', spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'GB RA' AND clabitem_id = 'GB00210';  -- HBSAG VIROCHECK (DIN)

-- [GRAM] PEWARNAAN GRAM
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'GRAM' AND clabitem_id = 'PE00226';  -- PEWARNAAN GRAM (LOINC belum ada)

-- [HB] HEMOGLOBIN
UPDATE lbmst_clabitems SET loinc_code = '718-7', loinc_display = 'Hemoglobin [Mass/volume] in Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'HB' AND clabitem_id = 'HE00114';  -- HEMOGLOBIN

-- [HBS A] HBS AG (ANSWER)
UPDATE lbmst_clabitems SET loinc_code = '5195-3', loinc_display = 'Hepatitis B virus surface Ag [Presence] in Serum', spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'HBS A' AND clabitem_id = 'HB00209';  -- HBS AG (ANSWER)

-- [HBSAG] 
UPDATE lbmst_clabitems SET spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'HBSAG' AND clabitem_id = 'HB00174';  -- (tanpa nama) (LOINC belum ada)

-- [HIV O] HIV ORIENT GENE
UPDATE lbmst_clabitems SET loinc_code = '68961-2', loinc_display = 'HIV 1+2 Ab [Presence] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'HIV O' AND clabitem_id = 'HI00212';  -- HIV ORIENT GENE

-- [HIV S] 
UPDATE lbmst_clabitems SET spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'HIV S' AND clabitem_id = 'HI00174';  -- (tanpa nama) (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'HIV S' AND clabitem_id = 'HI00175';  -- (tanpa nama) (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'HIV S' AND clabitem_id = 'SY00176';  -- (tanpa nama) (LOINC belum ada)

-- [HIV/S] HIV/SYPHILIS ARKANMEDICAL COMBO
UPDATE lbmst_clabitems SET loinc_code = '90423-5', loinc_display = 'HIV 1+2 Ab and HIV1 p24 Ag panel - Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'HIV/S' AND clabitem_id = 'HI00156';  -- HIV/SYPHILIS ARKANMEDICAL COMBO
UPDATE lbmst_clabitems SET loinc_code = '68961-2', loinc_display = 'HIV 1+2 Ab [Presence] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'HIV/S' AND clabitem_id = 'HI00157';  -- HIV
UPDATE lbmst_clabitems SET loinc_code = '20507-0', loinc_display = 'Treponema pallidum Ab [Presence] in Serum', spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'HIV/S' AND clabitem_id = 'SY00158';  -- SYPHILIS

-- [LED] LED
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'LED' AND clabitem_id = 'LE00153';  -- LED (LOINC belum ada)

-- [LEPTO] LEPTOSPIRA IGG/IGM
UPDATE lbmst_clabitems SET loinc_code = '40675-1', loinc_display = 'Leptospira Ab panel - Serum', spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'LEPTO' AND clabitem_id = 'LE00160';  -- LEPTOSPIRA
UPDATE lbmst_clabitems SET loinc_code = '40675-1', loinc_display = 'Leptospira sp IgM Ab [Presence] in Serum', spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'LEPTO' AND clabitem_id = 'IG00162';  -- IGM LEPTOSPIRA
UPDATE lbmst_clabitems SET loinc_code = '40674-4', loinc_display = 'Leptospira sp IgG Ab [Presence] in Serum', spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'LEPTO' AND clabitem_id = 'IG00161';  -- IGG LEPTOSPIRA

-- [LEUKO] LAUKOSIT
UPDATE lbmst_clabitems SET loinc_code = '6690-2', loinc_display = 'Leukocytes [#/volume] in Blood by Automated count', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'LEUKO' AND clabitem_id = 'LE00115';  -- LEUKOSIT

-- [NLR] NLR
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'NLR' AND clabitem_id = 'NL00156';  -- NLR (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'NLR' AND clabitem_id = 'AL00141';  -- ALC (LOINC belum ada)

-- [NS 1] 
UPDATE lbmst_clabitems SET spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'NS 1' AND clabitem_id = 'NS00157';  -- (tanpa nama) (LOINC belum ada)

-- [PCR] SWAB PCR
UPDATE lbmst_clabitems SET loinc_code = '94500-6', loinc_display = 'SARS-CoV-2 RNA [Presence] in Respiratory specimen by NAA', spesimen_kode = '258500001', spesimen_display = 'Nasopharyngeal swab' WHERE clab_id = 'PCR' AND clabitem_id = 'SW00147';  -- SWAB PCR SARS-COV-2

-- [PCV] PCV
UPDATE lbmst_clabitems SET loinc_code = '4544-3', loinc_display = 'Hematocrit [Volume Fraction] of Blood', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'PCV' AND clabitem_id = 'PC00117';  -- PCV

-- [PLT] TROMBOSIT
UPDATE lbmst_clabitems SET loinc_code = '777-3', loinc_display = 'Platelets [#/volume] in Blood by Automated count', spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE clab_id = 'PLT' AND clabitem_id = 'TR00116';  -- TROMBOSIT

-- [PRO2] HIV D3TEKSI DIN (R3)
UPDATE lbmst_clabitems SET spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'PRO2' AND clabitem_id = 'PR00149';  -- HIV D3TEKSI DIN (R3) (LOINC belum ada)

-- [PRO3] HIV FASTCLEAR Q DIN (R2)
UPDATE lbmst_clabitems SET spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'PRO3' AND clabitem_id = 'PR00150';  -- HIV FASTCLEAR Q DIN (R2) (LOINC belum ada)

-- [PROCA] PROCALCITONIN
UPDATE lbmst_clabitems SET loinc_code = '75241-0', loinc_display = 'Procalcitonin [Mass/volume] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'PROCA' AND clabitem_id = 'PR00163';  -- PROCALCITONIN

-- [PROG] SYPHILIS TREPOCHECK INDEC DIN
UPDATE lbmst_clabitems SET loinc_code = '20507-0', loinc_display = 'Treponema pallidum Ab [Presence] in Serum', spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'PROG' AND clabitem_id = 'PR00148';  -- SYPHILIS TREPOCHECK INDEC DIN

-- [PROG6] 
UPDATE lbmst_clabitems SET spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'PROG6' AND clabitem_id = 'SY00156';  -- (tanpa nama) (LOINC belum ada)
UPDATE lbmst_clabitems SET spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'PROG6' AND clabitem_id = 'B200156';  -- (tanpa nama) (LOINC belum ada)

-- [SC] SCREENING COV-2
UPDATE lbmst_clabitems SET loinc_code = '94563-4', loinc_display = 'SARS-CoV-2 IgG Ab [Presence] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'SC' AND clabitem_id = 'IG00144';  -- IGG
UPDATE lbmst_clabitems SET spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'SC' AND clabitem_id = 'ASC00143';  -- SCREENING COV-2 (LOINC belum ada)
UPDATE lbmst_clabitems SET loinc_code = '94564-2', loinc_display = 'SARS-CoV-2 IgM Ab [Presence] in Serum or Plasma', spesimen_kode = '122592007', spesimen_display = 'Serum or plasma specimen' WHERE clab_id = 'SC' AND clabitem_id = 'IG00145';  -- IGM

-- [SCS] 
UPDATE lbmst_clabitems SET spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'SCS' AND clabitem_id = 'SC00149';  -- (tanpa nama) (LOINC belum ada)

-- [SW] RAPID TEST ANTIGEN
UPDATE lbmst_clabitems SET loinc_code = '95209-3', loinc_display = 'SARS-CoV-2 Ag [Presence] in Respiratory specimen by Rapid immunoassay', spesimen_kode = '258500001', spesimen_display = 'Nasopharyngeal swab' WHERE clab_id = 'SW' AND clabitem_id = 'SW00146';  -- SWAB RAPID ANTIGEN

-- [TUBEX] TUBEX TF (IGM SALMONELLA)
UPDATE lbmst_clabitems SET spesimen_kode = '119364003', spesimen_display = 'Serum specimen' WHERE clab_id = 'TUBEX' AND clabitem_id = 'TU00211';  -- TUBEX TF (IGM SALMONELLA) (LOINC belum ada)

-- 3c. Item yang tak ada di daftar di atas (item baru di PROD) → spesimen Darah, sama dengan perilaku kirim lama.
--     PEWARNAAN GRAM sampelnya beragam (pus/sputum/sekret) — sementara Darah, tinjau di tab Mapping.
UPDATE lbmst_clabitems SET spesimen_kode = '119297000', spesimen_display = 'Blood specimen' WHERE spesimen_kode IS NULL;

-- 4. PERIKSA hasil per kategori
SELECT d.clab_id, c.clab_desc, d.spesimen_kode, d.spesimen_display, COUNT(*) AS jumlah, COUNT(d.loinc_code) AS ber_loinc
  FROM lbmst_clabitems d LEFT JOIN lbmst_clabs c ON c.clab_id = d.clab_id
 GROUP BY d.clab_id, c.clab_desc, d.spesimen_kode, d.spesimen_display
 ORDER BY d.clab_id, d.spesimen_kode;

COMMIT;
