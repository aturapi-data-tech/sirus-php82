-- =====================================================================================
-- BACKUP TABEL HAK AKSES (Spatie) PRODUKSI - SEBELUM DEPLOY PEROMBAKAN RBAC 2026-11-25/26
-- =====================================================================================
-- Kapan   : TEPAT SEBELUM deploy main >= 54891a05c ke produksi. Request pertama sesudah
--           deploy menjalankan akses:sinkron otomatis: membuat permission baru DAN menghapus
--           permission di luar definisi (beserta centangnya).
-- Jalankan: SQL*Plus / SQL Developer sebagai user Oracle aplikasi (DB_USERNAME produksi).
-- Kode sebelum perombakan: git tag backup/rbac-sebelum-rombak-1125 (commit e342af422).
-- Teks berkas ini sengaja ASCII saja (charset DB Latin-1).
-- =====================================================================================


-- -------------------------------------------------------------------------------------
-- LANGKAH 0 - PERIKSA: hasil harus KOSONG (belum ada tabel cadangan bernama sama).
--             Kalau ada isinya, JANGAN lanjut - ganti akhiran _BAK1126 di bawah.
-- -------------------------------------------------------------------------------------
SELECT table_name FROM user_tables WHERE table_name LIKE '%\_BAK1126' ESCAPE '\';


-- -------------------------------------------------------------------------------------
-- LANGKAH 1 - BACKUP (salinan penuh 5 tabel)
-- -------------------------------------------------------------------------------------
CREATE TABLE permissions_bak1126           AS SELECT * FROM permissions;
CREATE TABLE roles_bak1126                 AS SELECT * FROM roles;
CREATE TABLE role_has_permissions_bak1126  AS SELECT * FROM role_has_permissions;
CREATE TABLE model_has_permissions_bak1126 AS SELECT * FROM model_has_permissions;
CREATE TABLE model_has_roles_bak1126       AS SELECT * FROM model_has_roles;


-- -------------------------------------------------------------------------------------
-- LANGKAH 2 - CEK: jumlah baris asli = cadangan (kolom ASLI dan BAK harus sama per tabel)
-- -------------------------------------------------------------------------------------
SELECT 'permissions' tabel, (SELECT COUNT(*) FROM permissions) asli, (SELECT COUNT(*) FROM permissions_bak1126) bak FROM dual
UNION ALL SELECT 'roles', (SELECT COUNT(*) FROM roles), (SELECT COUNT(*) FROM roles_bak1126) FROM dual
UNION ALL SELECT 'role_has_permissions', (SELECT COUNT(*) FROM role_has_permissions), (SELECT COUNT(*) FROM role_has_permissions_bak1126) FROM dual
UNION ALL SELECT 'model_has_permissions', (SELECT COUNT(*) FROM model_has_permissions), (SELECT COUNT(*) FROM model_has_permissions_bak1126) FROM dual
UNION ALL SELECT 'model_has_roles', (SELECT COUNT(*) FROM model_has_roles), (SELECT COUNT(*) FROM model_has_roles_bak1126) FROM dual;


-- =====================================================================================
-- PEMULIHAN (HANYA bila perlu kembali ke hak akses sebelum deploy)
-- =====================================================================================
-- Urutan wajib:
--   1. Kembalikan KODE dulu ke versi lama (deploy ulang tag backup/rbac-sebelum-rombak-1125),
--      supaya sinkron otomatis kode baru tidak langsung membuat/menghapus lagi.
--   2. Jalankan blok di bawah (satu transaksi; anak dihapus dulu, induk diisi dulu).
--   3. Di server: php artisan permission:cache-reset   (cache Spatie)
--   4. Hapus storage/framework/akses-sinkron.tanda bila ada.
-- -------------------------------------------------------------------------------------
-- DELETE FROM role_has_permissions;
-- DELETE FROM model_has_permissions;
-- DELETE FROM model_has_roles;
-- DELETE FROM permissions;
-- DELETE FROM roles;
--
-- INSERT INTO roles                 SELECT * FROM roles_bak1126;
-- INSERT INTO permissions           SELECT * FROM permissions_bak1126;
-- INSERT INTO role_has_permissions  SELECT * FROM role_has_permissions_bak1126;
-- INSERT INTO model_has_permissions SELECT * FROM model_has_permissions_bak1126;
-- INSERT INTO model_has_roles       SELECT * FROM model_has_roles_bak1126;
--
-- (jalankan ulang LANGKAH 2 - jumlah asli harus sama dengan bak)
-- COMMIT;
--
-- ID dibuat SEQUENCE + TRIGGER (PERMISSIONS_ID_SEQ/_TRG, ROLES_ID_SEQ/_TRG; dicek di DB lokal).
-- INSERT ... SELECT di atas membawa ID lama apa adanya. Sequence hanya naik, jadi nilai
-- berikutnya tetap > MAX(id) cadangan - tidak perlu disetel ulang. Trigger hanya mengisi ID
-- bila NULL ("if :new.ID is null"), jadi ID cadangan tidak ditimpa.


-- =====================================================================================
-- MEMBERSIHKAN CADANGAN (beberapa minggu kemudian, bila sudah yakin tak perlu kembali)
-- Periksa dulu nama persisnya dengan LANGKAH 0 sebelum DROP.
-- =====================================================================================
-- DROP TABLE permissions_bak1126;
-- DROP TABLE roles_bak1126;
-- DROP TABLE role_has_permissions_bak1126;
-- DROP TABLE model_has_permissions_bak1126;
-- DROP TABLE model_has_roles_bak1126;
