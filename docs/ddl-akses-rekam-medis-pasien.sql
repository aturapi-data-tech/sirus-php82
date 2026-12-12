-- =============================================================
-- DDL: AKSES REKAM MEDIS OLEH PASIEN (tanpa login)
-- Jalankan di Oracle sebagai user pemilik schema SIRUS.
-- Target: Oracle 10g (batas nama objek 30 karakter — semua nama di bawah aman).
--
-- ALUR (keputusan user 12/12/2026):
--   1. Pasien membuka /rekam-medis-saya, mengisi NIK + tgl lahir (dd/mm/yyyy) + nomor WA.
--      Ketiganya dicocokkan ke RSMST_PASIENS (nik_bpjs, birth_date, phone).
--      Tidak cocok → dicatat TIDAK_COCOK (tidak masuk antrean); jawaban di layar SELALU sama.
--   2. Cocok → MENUNGGU. Manager Medis menyetujui / menolak di halaman
--      Casemix → Akses Rekam Medis Pasien.
--   3. Disetujui → link dibuat SEKALI dan disalin petugas ke WA pasien (belum ada gateway WA).
--      Yang disimpan hanya HASH token (SHA-256), bukan linknya.
--   4. Pasien membuka link, mengetik ulang tgl lahir, menekan "Lihat Rekam Medis" → aktif
--      10 menit, terikat ke browser itu, lalu kedaluwarsa permanen. Link yang tidak pernah
--      dibuka kedaluwarsa 24 jam setelah disetujui.
--
-- KEDALUWARSA tidak disimpan sebagai status: dihitung dari TOKEN_BATAS_DATE / BUKA_BATAS_DATE.
--
-- SATU BARIS = SATU PERMINTAAN. Tabel ini sekaligus jejak audit: jangan pernah di-DROP oleh
-- skrip (begitu pula tabel log RSTXN_LOG_AKSES_RMS di bawah). Selama tabel belum ada,
-- halaman publik menolak permintaan dengan pesan umum dan halaman Manager Medis
-- menampilkan peringatan.
-- =============================================================


-- =============================================================
-- BAGIAN A — BUAT (TANPA bagian hapus. ORA-00955 "nama sudah dipakai" = sudah terpasang
-- atau ada objek senama — berhenti dan periksa, jangan dipaksa.)
-- =============================================================

CREATE TABLE RSTXN_AKSES_RM_PASIENS (
    AKSES_NO          NUMBER          NOT NULL,   -- SEQ_AKSES_RM_PASIENS
    MINTA_DATE        DATE            NOT NULL,   -- waktu permintaan masuk
    NIK               VARCHAR2(20),               -- NIK yang diketik peminta
    TGL_LAHIR         VARCHAR2(10),               -- tgl lahir yang diketik (dd/mm/yyyy)
    NO_WA_ISIAN       VARCHAR2(30),               -- nomor WA yang diketik (sudah diseragamkan)
    REG_NO            VARCHAR2(20),               -- No RM bila cocok; NULL bila TIDAK_COCOK
    STATUS            VARCHAR2(15)    NOT NULL,   -- TIDAK_COCOK / MENUNGGU / DISETUJUI / DITOLAK / DIBUKA / DICABUT
    KETERANGAN        VARCHAR2(300),              -- alasan TIDAK_COCOK (internal) / alasan tolak / cabut
    MINTA_IP          VARCHAR2(45),
    MINTA_UA          VARCHAR2(300),              -- user agent peminta

    PUTUS_USER        VARCHAR2(100),              -- petugas yang menyetujui / menolak / mencabut
    PUTUS_DATE        DATE,

    TOKEN_HASH        VARCHAR2(64),               -- SHA-256 token link (linknya sendiri TIDAK disimpan)
    TOKEN_BATAS_DATE  DATE,                       -- link harus dibuka sebelum ini (24 jam)

    BUKA_DATE         DATE,                       -- saat tombol "Lihat Rekam Medis" ditekan
    BUKA_BATAS_DATE   DATE,                       -- BUKA_DATE + 10 menit
    BUKA_SESI_HASH    VARCHAR2(64),               -- SHA-256 kunci sesi browser pembuka
    BUKA_IP           VARCHAR2(45),
    BUKA_UA           VARCHAR2(300),

    CONSTRAINT PK_AKSES_RM_PASIENS PRIMARY KEY (AKSES_NO)
);

CREATE SEQUENCE SEQ_AKSES_RM_PASIENS START WITH 1 INCREMENT BY 1 CACHE 20;

CREATE INDEX IX_AKSES_RM_PASIENS_DATE ON RSTXN_AKSES_RM_PASIENS (MINTA_DATE);
CREATE INDEX IX_AKSES_RM_PASIENS_STATUS ON RSTXN_AKSES_RM_PASIENS (STATUS);
CREATE INDEX IX_AKSES_RM_PASIENS_REGNO ON RSTXN_AKSES_RM_PASIENS (REG_NO);
CREATE UNIQUE INDEX UX_AKSES_RM_PASIENS_TOKEN ON RSTXN_AKSES_RM_PASIENS (TOKEN_HASH);


-- -------------------------------------------------------------
-- A2. LOG KEJADIAN — satu baris per kejadian (halaman Sistem → Log Akses Rekam Medis Pasien).
-- Tabel di atas menyimpan KEADAAN permintaan; tabel ini menyimpan RIWAYAT-nya, termasuk
-- kejadian yang tidak menghasilkan permintaan: kena batas percobaan, salah ketik tgl lahir
-- di link, link kedaluwarsa/asing dicoba dibuka. Dicatat oleh AksesRekamMedisPasien::catatLog();
-- selama tabel ini belum ada, pencatatan dilewati diam-diam (alur pasien tidak pernah gagal karena log).
-- -------------------------------------------------------------

CREATE TABLE RSTXN_LOG_AKSES_RMS (
    LOG_NO       NUMBER          NOT NULL,   -- SEQ_LOG_AKSES_RMS
    LOG_DATE     DATE            NOT NULL,
    KEJADIAN     VARCHAR2(30)    NOT NULL,   -- lihat konstanta LOG_* di App\Support\AksesRekamMedisPasien
    AKSES_NO     NUMBER,                     -- RSTXN_AKSES_RM_PASIENS.AKSES_NO bila ada
    REG_NO       VARCHAR2(20),
    NIK          VARCHAR2(20),
    KETERANGAN   VARCHAR2(300),
    USER_NAME    VARCHAR2(100),              -- petugas (setujui/tolak/cabut); kosong = dari pasien
    IP_ADDRESS   VARCHAR2(45),
    USER_AGENT   VARCHAR2(300),

    CONSTRAINT PK_LOG_AKSES_RMS PRIMARY KEY (LOG_NO)
);

CREATE SEQUENCE SEQ_LOG_AKSES_RMS START WITH 1 INCREMENT BY 1 CACHE 20;

CREATE INDEX IX_LOG_AKSES_RMS_DATE ON RSTXN_LOG_AKSES_RMS (LOG_DATE);
CREATE INDEX IX_LOG_AKSES_RMS_KEJADIAN ON RSTXN_LOG_AKSES_RMS (KEJADIAN);
CREATE INDEX IX_LOG_AKSES_RMS_AKSES ON RSTXN_LOG_AKSES_RMS (AKSES_NO);


-- =============================================================
-- BAGIAN B — CEK
-- =============================================================
-- SELECT STATUS, COUNT(*) FROM RSTXN_AKSES_RM_PASIENS GROUP BY STATUS;
-- SELECT * FROM RSTXN_AKSES_RM_PASIENS WHERE MINTA_DATE > SYSDATE - 1 ORDER BY AKSES_NO DESC;
-- SELECT KEJADIAN, COUNT(*) FROM RSTXN_LOG_AKSES_RMS WHERE LOG_DATE > SYSDATE - 7 GROUP BY KEJADIAN;
