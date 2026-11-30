-- =============================================================
-- DDL: LOG CETAK (jejak siapa mencetak apa, kapan)
-- Jalankan di Oracle sebagai user pemilik schema SIRUS.
-- Target: Oracle 10g (batas nama objek 30 karakter — semua nama di bawah aman).
--
-- KENAPA TABEL INI ADA. Keputusan user 30/11/2026: semua produk cetak dicatat
-- untuk meminimalkan & menelusuri kebocoran data. Pasangannya: kaki "Dicetak:
-- dd/mm/yyyy hh:mi:ss oleh <user>" di layout PDF (resources/views/components/pdf/).
--
-- SATU BARIS = SATU PDF DIBUAT. Dicatat otomatis oleh App\Support\PdfTercatat
-- (pembungkus Pdf::loadView) — berkas cetak TIDAK perlu diubah satu per satu.
-- Yang tercatat = saat PDF dibuat server; mencetak ulang PDF yang sama dari viewer
-- browser tidak terlacak.
--
-- Sengaja TIDAK menumpang Log Aktivitas EMR (JSON kunjungan): banyak cetakan tak
-- terikat kunjungan (laporan, kas), dan menulis CLOB EMR tiap cetak rawan bentrok
-- dengan petugas yang sedang menyimpan.
--
-- AMAN DIPASANG KAPAN SAJA. Selama tabel belum ada, pencatatan dilewati diam-diam
-- (cetak tidak pernah gagal karena log) dan halaman Log Cetak menampilkan peringatan.
-- =============================================================


-- =============================================================
-- BAGIAN A — BUAT (TANPA bagian hapus: tabel ini bukti audit, jangan pernah
-- di-DROP oleh skrip. ORA-00955 "nama sudah dipakai" = sudah terpasang atau ada
-- objek senama — berhenti dan periksa, jangan dipaksa.)
-- =============================================================

CREATE TABLE RSTXN_LOG_CETAKS (
    LOG_NO         NUMBER          NOT NULL,   -- SEQ_LOG_CETAKS
    LOG_DATE       DATE            NOT NULL,   -- waktu PDF dibuat
    USER_ID        NUMBER,                     -- users.id
    USER_LOGIN     VARCHAR2(100),              -- users.name (nama login)
    USER_NAME      VARCHAR2(100),              -- users.myuser_name (sama dgn kaki cetakan)
    JUDUL          VARCHAR2(200),              -- judul dokumen (prop title layout / <title>)
    KODE_FORMULIR  VARCHAR2(50),               -- kode RM bila ada, mis. "RM-02.01 · Rev.0"
    VIEW_CETAK     VARCHAR2(200),              -- nama view Blade yang dicetak
    SUMBER         VARCHAR2(500),              -- komponen Livewire@method(parameter) atau URL
    REG_NO         VARCHAR2(20),               -- No RM pasien bila terbaca dari data cetak
    REG_NAME       VARCHAR2(100),              -- nama pasien bila terbaca
    REF_KEY        VARCHAR2(20),               -- jenis nomor transaksi: rjNo / riHdrNo / ...
    REF_NO         VARCHAR2(30),               -- nilai nomor transaksi
    IP_ADDRESS     VARCHAR2(45),

    CONSTRAINT PK_LOG_CETAKS PRIMARY KEY (LOG_NO)
);

CREATE SEQUENCE SEQ_LOG_CETAKS START WITH 1 INCREMENT BY 1 CACHE 20;

CREATE INDEX IX_LOG_CETAKS_DATE ON RSTXN_LOG_CETAKS (LOG_DATE);
CREATE INDEX IX_LOG_CETAKS_REGNO ON RSTXN_LOG_CETAKS (REG_NO);
CREATE INDEX IX_LOG_CETAKS_USER ON RSTXN_LOG_CETAKS (USER_NAME);


-- =============================================================
-- BAGIAN B — CEK
-- =============================================================
-- SELECT TRUNC(LOG_DATE), COUNT(*) FROM RSTXN_LOG_CETAKS GROUP BY TRUNC(LOG_DATE) ORDER BY 1 DESC;
