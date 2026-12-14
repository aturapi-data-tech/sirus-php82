-- =============================================================
-- DDL: MEDIA DISPLAY (playlist video & foto untuk layar TV publik)
-- Jalankan di Oracle sebagai user pemilik schema SIRUS.
-- Target: Oracle 10g (batas nama objek 30 karakter — semua nama di bawah aman).
--
-- SATU BARIS = SATU MEDIA (video atau foto) di playlist layar /display/media.
-- Diunggah di backoffice /master/media-display. Berkasnya disimpan di
-- storage/app/private/upload/display/media (disk 'local'), dilayani publik HANYA
-- untuk media yang aktif & sedang masa tayang (route display.media.berkas).
--
-- Aturan tayang ada di App\Support\MediaDisplay::playlist():
--   ACTIVE_STATUS = '1'
--   dan (TGL_MULAI kosong atau <= hari ini) dan (TGL_SELESAI kosong atau >= hari ini)
--   urut URUTAN, lalu MEDIA_NO. Video diputar sampai habis, foto tampil DURASI_DETIK.
--
-- AMAN DIPASANG KAPAN SAJA. Selama tabel belum ada, halaman backoffice menampilkan
-- peringatan dan layar display menampilkan "belum ada media".
-- =============================================================


-- =============================================================
-- BAGIAN A — BUAT (TANPA bagian hapus. ORA-00955 "nama sudah dipakai" = sudah
-- terpasang atau ada objek senama — berhenti dan periksa, jangan dipaksa.)
-- =============================================================

CREATE TABLE RSMST_MEDIA_DISPLAYS (
    MEDIA_NO       NUMBER          NOT NULL,   -- SEQ_MEDIA_DISPLAYS
    JUDUL          VARCHAR2(200)   NOT NULL,   -- nama media (hanya tampil di backoffice)
    JENIS          VARCHAR2(10)    NOT NULL,   -- VIDEO / FOTO
    NAMA_BERKAS    VARCHAR2(200)   NOT NULL,   -- nama berkas di folder upload/display/media
    NAMA_ASLI      VARCHAR2(200),              -- nama berkas saat diunggah
    MIME_TYPE      VARCHAR2(100),
    UKURAN_BYTE    NUMBER,
    DURASI_DETIK   NUMBER(4),                  -- lama tampil foto (detik); video = sampai habis
    URUTAN         NUMBER(5)       DEFAULT 0,  -- urutan putar, kecil lebih dulu
    TGL_MULAI      DATE,                       -- awal masa tayang (kosong = langsung)
    TGL_SELESAI    DATE,                       -- akhir masa tayang (kosong = tanpa batas)
    ACTIVE_STATUS  VARCHAR2(1)     DEFAULT '1' NOT NULL,  -- '1' tayang / '0' disembunyikan
    CREATED_DATE   DATE,
    CREATED_BY     VARCHAR2(100),
    UPDATED_DATE   DATE,
    UPDATED_BY     VARCHAR2(100),

    CONSTRAINT PK_MEDIA_DISPLAYS PRIMARY KEY (MEDIA_NO),
    CONSTRAINT CK_MEDIA_DISPLAYS_JENIS CHECK (JENIS IN ('VIDEO', 'FOTO')),
    CONSTRAINT CK_MEDIA_DISPLAYS_AKTIF CHECK (ACTIVE_STATUS IN ('0', '1'))
);

CREATE SEQUENCE SEQ_MEDIA_DISPLAYS START WITH 1 INCREMENT BY 1 NOCACHE;


-- =============================================================
-- BAGIAN B — CEK
-- =============================================================
-- SELECT MEDIA_NO, JUDUL, JENIS, URUTAN, ACTIVE_STATUS FROM RSMST_MEDIA_DISPLAYS ORDER BY URUTAN, MEDIA_NO;
--
-- Folder berkas di server (sekali, oleh admin): storage/app/private/upload/display/media
-- harus bisa ditulis user web server (sama seperti upload/penunjang).
-- PHP: upload_max_filesize & post_max_size minimal sebesar video terbesar (lihat MediaDisplay::MAKS_VIDEO_KB).
