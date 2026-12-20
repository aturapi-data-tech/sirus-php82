-- =============================================================
-- DDL: STATUS KIRIM SATUSEHAT (hasil terakhir tiap langkah tiap kunjungan)
-- Jalankan di Oracle sebagai user pemilik schema SIRUS.
-- Target: Oracle 10g (batas nama objek 30 karakter — semua nama di bawah aman).
--
-- KENAPA TABEL INI ADA. Keputusan user 19/12/2026: kiriman otomatis (antrean Redis +
-- Horizon) yang gagal karena DATA (IHS pasien/dokter/poli kosong, tanggal kosong, dst.)
-- atau yang hilang (Redis mati) ditutup MANUAL oleh petugas — tanpa penyapu terjadwal.
-- Supaya petugas tahu kunjungan mana yang harus dikirim manual dan kenapa, setiap hasil
-- kirim dicatat di sini dan ditampilkan di Monitoring Pengiriman SATUSEHAT → tab Status Kirim.
--
-- SATU BARIS = SATU (JALUR, NO_KUNJUNGAN, LANGKAH). Hasil berikutnya MENIMPA baris yang sama
-- (status terakhir), bukan baris baru per percobaan — ukuran tabel sebanding jumlah kunjungan.
-- Riwayat tiap percobaan cukup di storage/logs + /horizon.
--
-- Ditulis oleh App\Services\SatuSehat\StatusKirimSatuSehat, dipanggil dari dasar layanan kirim
-- (tombol manual DAN worker antrean memakai jalur yang sama) dan dari job antrean.
-- Sumber kebenaran "sudah terkirim" TETAP node `satusehat` di JSON kunjungan; tabel ini catatan.
--
-- AMAN DIPASANG KAPAN SAJA. Selama tabel belum ada, pencatatan dilewati diam-diam (kirim tidak
-- pernah gagal karena tabel ini) dan tab Status Kirim menampilkan peringatan.
-- =============================================================


-- =============================================================
-- BAGIAN A — BUAT (tanpa bagian hapus. ORA-00955 "nama sudah dipakai" = sudah terpasang atau
-- ada objek senama — berhenti dan periksa, jangan dipaksa.)
-- =============================================================

CREATE TABLE RSTXN_SATUSEHAT_KIRIMS (
    JALUR           VARCHAR2(3)     NOT NULL,   -- RJ / UGD / RI
    NO_KUNJUNGAN    NUMBER          NOT NULL,   -- rj_no (RJ/UGD) / rihdr_no (RI)
    LANGKAH         VARCHAR2(40)    NOT NULL,   -- encounter, encounter-selesai, condition, ...
    STATUS_KIRIM    VARCHAR2(10)    NOT NULL,   -- hasil kirim terakhir: BERHASIL / GAGAL / MENUNGGU (antrean akan mencoba ulang) /
                                                --   DILEWATI (data opsional kosong — tidak ada yang dikirim, bukan terkirim)
    JENIS_GAGAL     VARCHAR2(10),               -- DATA (perlu dibetulkan) / SEMENTARA (jaringan, server)
    PESAN           VARCHAR2(1000),             -- pesan hasil terakhir (sama dengan toast)
    PERCOBAAN       NUMBER          DEFAULT 1 NOT NULL,  -- jumlah hasil tercatat untuk baris ini
    SUMBER          VARCHAR2(10)    NOT NULL,   -- OTOMATIS (worker antrean) / MANUAL (tombol)
    USER_NAME       VARCHAR2(100),              -- pengirim manual (users.myuser_name); kosong bila OTOMATIS
    ULANG_BERIKUT   DATE,                       -- jadwal coba ulang antrean (hanya STATUS_KIRIM = MENUNGGU)
    WAKTU_PERTAMA   DATE            NOT NULL,
    WAKTU_TERAKHIR  DATE            NOT NULL,

    CONSTRAINT PK_SATUSEHAT_KIRIMS PRIMARY KEY (JALUR, NO_KUNJUNGAN, LANGKAH)
);

CREATE INDEX IX_SATUSEHAT_KIRIMS_STATUS ON RSTXN_SATUSEHAT_KIRIMS (STATUS_KIRIM, WAKTU_TERAKHIR);


-- =============================================================
-- BAGIAN B — CEK
-- =============================================================
-- SELECT STATUS_KIRIM, JENIS_GAGAL, COUNT(*) FROM RSTXN_SATUSEHAT_KIRIMS GROUP BY STATUS_KIRIM, JENIS_GAGAL;


-- =============================================================
-- BAGIAN C — SUDAH memasang versi lama (kolom masih STATUS, termasuk PRODUKSI):
-- jalankan database/sql/2026_12_19_alter_rstxn_satusehat_kirims_rename_status.sql
-- BERSAMAAN dengan deploy kode (urutan & cek ada di skrip itu).
-- =============================================================

-- 2026-12-20 — tab Status Kirim menyaring rentang WAKTU_TERAKHIR (filter "semua" & rekap per status) tanpa
-- STATUS_KIRIM di depan; indeks lama (STATUS_KIRIM, WAKTU_TERAKHIR) tak bisa dipakai untuk itu.
CREATE INDEX IX_SATUSEHAT_KIRIMS_WAKTU ON RSTXN_SATUSEHAT_KIRIMS (WAKTU_TERAKHIR, STATUS_KIRIM, JENIS_GAGAL);
