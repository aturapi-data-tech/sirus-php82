-- ============================================================
-- Akun + konfigurasi SELISIH OPNAME PERSEDIAAN (jurnal opname obat gudang & apotek)
-- Dipakai cabang OPNAME GUDANG / OPNAME APOTEK di app/Support/Keuangan/JurnalCabang.php.
-- Aman diulang (WHERE NOT EXISTS). Langkah 3 MENGAKTIFKAN jurnalnya, termasuk untuk laporan tahun lalu,
-- jadi jalankan sesudah disetujui keuangan dan sesudah kode yang memuat cabang OPNAME terpasang.
-- ============================================================

-- 0) Periksa dulu: harus KOSONG. Bila 5.1K7 sudah dipakai akun lain, ganti nomornya di seluruh berkas ini.
SELECT acc_id, acc_name FROM acmst_accounts WHERE acc_id = '5.1K7';

-- 1) Akun baru, sekelompok dengan HPP (5.1K1, 5.1K2, 5.1K4).
INSERT INTO acmst_accounts (acc_id, acc_name, acc_group, bpl_flag, active_status, kas_status, dk_status, gra_id)
  SELECT '5.1K7', 'SELISIH OPNAME PERSEDIAAN', '5', 'PL', '1', '0', 'D', '5' FROM dual
  WHERE NOT EXISTS (SELECT 1 FROM acmst_accounts WHERE acc_id = '5.1K7');

-- 2) Baris Laba Rugi: L1 (HPP) dan LWEB (HPP Obat). Tanpa ini nilainya tidak tampil di Laba Rugi.
INSERT INTO tkacc_temaccountes (temacc_seq, acc_id, temp_dtl)
  SELECT 5, '5.1K7', d.temp_dtl FROM tkacc_temlabarugineracadtls d
  WHERE d.temp_dtl = '157' AND d.temp_dtl_desc = 'HPP'
    AND NOT EXISTS (SELECT 1 FROM tkacc_temaccountes t WHERE t.acc_id = '5.1K7' AND t.temp_dtl = d.temp_dtl);
INSERT INTO tkacc_temaccountes (temacc_seq, acc_id, temp_dtl)
  SELECT 2, '5.1K7', d.temp_dtl FROM tkacc_temlabarugineracadtls d
  WHERE d.temp_dtl = '143' AND d.temp_dtl_desc = 'HPP Obat'
    AND NOT EXISTS (SELECT 1 FROM tkacc_temaccountes t WHERE t.acc_id = '5.1K7' AND t.temp_dtl = d.temp_dtl);

-- 3) Konfigurasi akun transaksi: mengaktifkan jurnal opname.
INSERT INTO tkacc_confacctxns (conf_id, conf_desc, acc_id)
  SELECT 'SELISIHOPNAME', 'SELISIH OPNAME PERSEDIAAN OBAT', '5.1K7' FROM dual
  WHERE NOT EXISTS (SELECT 1 FROM tkacc_confacctxns WHERE conf_id = 'SELISIHOPNAME');

-- 4) Periksa hasilnya: 1 baris konfigurasi dan 2 baris Laba Rugi. Bila tidak sesuai, ROLLBACK.
SELECT c.conf_id, c.acc_id, a.acc_name, (SELECT COUNT(*) FROM tkacc_temaccountes t WHERE t.acc_id = c.acc_id) baris_laba_rugi
  FROM tkacc_confacctxns c JOIN acmst_accounts a ON a.acc_id = c.acc_id WHERE c.conf_id = 'SELISIHOPNAME';

COMMIT;

-- MEMATIKAN KEMBALI jurnal opname (akun & baris laporan boleh dibiarkan):
-- DELETE FROM tkacc_confacctxns WHERE conf_id = 'SELISIHOPNAME';
