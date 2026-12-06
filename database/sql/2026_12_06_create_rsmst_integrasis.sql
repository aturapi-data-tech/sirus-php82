-- =============================================================================
-- File   : 2026_12_06_create_rsmst_integrasis.sql
-- Tujuan : Tabel RSMST_INTEGRASIS — pengaturan koneksi ke aplikasi LUAR (BPJS VClaim/
--          Antrean/Aplicares/i-Care, SATUSEHAT, iDRG E-Klaim, SIRS Online, DINKES,
--          PACS Orthanc, Mindray) yang dulu hanya bisa diubah lewat .env.
--          Diatur dari menu Sistem -> Pengaturan Integrasi (pola SIKLIK SKMST_INTEGRASIS).
--
-- Cara kerja (App\Support\Integrasi\PengaturanIntegrasi):
--   - Satu baris = satu kunci config Laravel (mis. 'bpjs.vclaim.cons_id').
--   - Baris ADA -> menimpa nilai .env saat aplikasi berjalan; baris TIDAK ada -> nilai .env.
--     "ke .env" di layar = hapus barisnya.
--   - RAHASIA = '1' -> NILAI terenkripsi APP_KEY (Laravel Crypt). Ganti APP_KEY = rahasia
--     harus diisi ulang dari layar. Nilai rahasia tak pernah dikirim ke browser.
--   - Yang TETAP di .env: APP_KEY & koneksi DB SIRUS sendiri (dibutuhkan untuk membaca tabel ini).
--
-- Perilaku app sebelum SQL ini dijalankan: TIDAK error — semua dari .env seperti biasa,
-- layar Pengaturan Integrasi menampilkan peringatan tabel belum dibuat.
--
-- Idempotent — existence check. Tanpa DROP.
-- =============================================================================

SET SERVEROUTPUT ON;

DECLARE
    v_count NUMBER;
BEGIN
    SELECT COUNT(*) INTO v_count FROM user_tables WHERE table_name = 'RSMST_INTEGRASIS';
    IF v_count = 0 THEN
        EXECUTE IMMEDIATE q'[
            CREATE TABLE rsmst_integrasis (
                kunci       VARCHAR2(150)  NOT NULL,
                nilai       VARCHAR2(4000),
                rahasia     CHAR(1)        DEFAULT '0' NOT NULL,
                updated_at  DATE,
                updated_by  VARCHAR2(100),
                CONSTRAINT rsmst_integrasis_pk PRIMARY KEY (kunci),
                CONSTRAINT rsmst_integrasis_rahasia_ck CHECK (rahasia IN ('0', '1'))
            )]';
        EXECUTE IMMEDIATE q'[COMMENT ON TABLE rsmst_integrasis IS 'Pengaturan koneksi aplikasi luar (menimpa .env). Kunci = kunci config Laravel. Diatur dari Sistem > Pengaturan Integrasi']';
        EXECUTE IMMEDIATE q'[COMMENT ON COLUMN rsmst_integrasis.kunci IS 'Kunci config Laravel, mis. bpjs.vclaim.cons_id - daftar sah di App\Support\Integrasi\KatalogIntegrasi']';
        EXECUTE IMMEDIATE q'[COMMENT ON COLUMN rsmst_integrasis.nilai IS 'Nilai; bila RAHASIA=1 terenkripsi APP_KEY (Laravel Crypt)']';
        EXECUTE IMMEDIATE q'[COMMENT ON COLUMN rsmst_integrasis.rahasia IS '1 = nilai terenkripsi & tak pernah ditampilkan']';
        EXECUTE IMMEDIATE q'[COMMENT ON COLUMN rsmst_integrasis.updated_by IS 'Nama user yang terakhir mengubah']';
        DBMS_OUTPUT.PUT_LINE('  + tabel RSMST_INTEGRASIS dibuat');
    ELSE
        DBMS_OUTPUT.PUT_LINE('  = RSMST_INTEGRASIS sudah ada - skip');
    END IF;
END;
/

COMMIT;

-- Verifikasi:
--   SELECT kunci, rahasia, updated_at, updated_by FROM rsmst_integrasis ORDER BY kunci;
