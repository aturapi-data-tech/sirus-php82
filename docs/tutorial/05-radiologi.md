# Tutorial SIRUS — Bagian 5: Radiologi

> Untuk **dokter** (yang mengorder dan membaca hasil), **petugas radiologi** (yang mengunggah foto), dan **dokter
> radiologi** (yang menulis hasil bacaan). Berlaku untuk pasien Rawat Jalan, UGD, dan Rawat Inap.
>
> Sebelumnya: [Bagian 4 — Laboratorium](04-laboratorium.md).

Radiologi **lebih sederhana dari lab**: tidak ada status Terdaftar/Proses/Selesai dan tidak ada tombol Proses
Administrasi.

| # | Siapa | Di mana | Hasil |
|---|---|---|---|
| 1 | **Dokter / perawat ruangan** | EMR → **Pelayanan Penunjang** → **Order Radiologi** | Order tercatat, **biayanya langsung masuk tagihan** kunjungan |
| 2 | **Petugas radiologi** | Menu **Penunjang → Upload Hasil Radiologi** → **Foto** | Foto/berkas gambar terunggah |
| 3 | **Dokter radiologi** | Menu yang sama → **Hasil Bacaan** → **Generate** atau **Upload** | PDF hasil bacaan bertanda tangan tersimpan |
| 4 | **Dokter peminta** | EMR → **Hasil Penunjang** → **Radiologi** | Melihat foto & hasil bacaan |

"Status" di radiologi artinya **kelengkapan unggahan**: foto sudah/belum, hasil bacaan sudah/belum.

> 💡 Karena biaya radiologi masuk saat order dikirim, kasir tidak tertahan oleh radiologi seperti oleh lab. Tab
> Radiologi di layar Administrasi hanya menampilkan. Penagihan dibahas di tutorial berikutnya.

---

## 1. Dokter: order radiologi dari EMR

**Rawat Jalan / UGD**: EMR → kolom **O — Objective (Pemeriksaan)** → tab **Pelayanan Penunjang** → kartu **Radiologi**
→ **Order Radiologi**.
**Rawat Inap**: EMR → **Pemeriksaan** → tab **Order Penunjang** → kartu **Radiologi**.

Jendela **Order Pemeriksaan Radiologi**:

| Langkah | Isi | Maksudnya |
|---|---|---|
| 1 | **Cari item pemeriksaan radiologi...** → klik item | Masuk ke **Item Dipilih**; klik lagi untuk melepas |
| 2 | **CITO — didahulukan** (bila mendesak) | Order bertanda CITO di daftar radiologi |
| 3 | **Diagnosis/Keterangan Klinis** (wajib) | Dibaca dokter radiologi sebagai dasar bacaan |
| 4 | **Kirim Order** | Order tercatat dan biayanya masuk tagihan |

> 📷 *Gambar menyusul:* jendela Order Pemeriksaan Radiologi (img/rad-01-order.jpg)

### 1.1 Peringatan order ganda

Bila pemeriksaan yang sama **sudah pernah diorder di kunjungan ini**, order ditahan dan muncul kotak peringatan berisi
pemeriksaan dan waktunya. Tombol berubah menjadi **Tetap Kirim**:

- Memang foto ulang/kontrol → klik **Tetap Kirim**.
- Ternyata dobel tidak sengaja → lepas item itu dari pilihan.

Peringatan ini mencegah pasien tertagih dua kali untuk satu foto.

Order tampil di bawah tombol dengan kolom **Tgl Rad · Pemeriksaan Rad · Dokter Pengirim · Status**.

> ⚠️ *"Pasien sudah pulang, tidak dapat menambah pemeriksaan."* — order hanya bisa dikirim selama kunjungan aktif.

---

## 2. Petugas radiologi: daftar order

Menu **Penunjang → Upload Hasil Radiologi**.

> 📷 *Gambar menyusul:* daftar order radiologi hari ini (img/rad-02-daftar.jpg)

| Bagian | Isi |
|---|---|
| Pencarian | **Cari No RM / Nama Pasien / Pemeriksaan...** |
| **Harian / Bulanan** | Default **Harian** hari ini; Bulanan memakai mm/yyyy |
| Sumber | **Semua Sumber** / Rawat Jalan / Unit Gawat Darurat / Rawat Inap |
| Status unggahan | Semua / **Belum lengkap** / **Foto belum upload** / **Hasil belum upload** / **Sudah lengkap** |
| Tabel | **Kunjungan & Pasien · Pemeriksaan · Permintaan · Foto & Hasil Bacaan** |

Kolom **Kunjungan & Pasien** memuat tanggal kunjungan, jalur, tanda **CITO**, dan waktu **Order** (waktu order dicatat,
bukan waktu unggah). Kolom **Pemeriksaan** ikut menampilkan **Klinis:** dari dokter.

> 💡 Pakai filter **Belum lengkap** di awal dan akhir shift untuk melihat order yang foto atau bacaannya belum masuk.

### 2.1 Kolom Permintaan — data yang boleh disunting

| Isian | Keterangan |
|---|---|
| **Tarif** | Klik **Edit** → ubah → **Simpan** (atau **Batal**). Bila pasien sudah pulang, tertulis **Terkunci** |
| **Dokter Pengirim** | Tersimpan saat kursor keluar dari kotak |
| **Keterangan** | Catatan teknis, mis. *AP/lateral, sebelum kontras* |
| **Tgl Bacaan** | Waktu hasil dibaca (dd/mm/yyyy HH:mm:ss); tombol jam di sebelahnya mengisi waktu sekarang |

> ⚠️ *"Pasien sudah pulang — tarif terkunci."* — tagihan kunjungan sudah ditutup, jadi tarif tidak boleh berubah lagi.
> Unggah foto dan hasil bacaan **tetap bisa**.

### 2.2 Menambah order dari sisi radiologi

Pasien datang dengan permintaan kertas? Tombol **Tambah Pemeriksaan** → jendela **Tambah Pemeriksaan Radiologi**:
pilih sumber (Rawat Jalan / UGD / Rawat Inap) → cari pasien aktif (**Cari No RM / Nama pasien aktif...**) → pilih
pemeriksaan (tarif bisa disesuaikan per item) → isi **Diagnosis/Keterangan Klinis**, **CITO** bila perlu →
**Tambah Order**. Peringatan order ganda berlaku juga di sini (tombol **Tetap Tambah**).

---

## 3. Mengunggah foto

Di kolom **Foto & Hasil Bacaan**, bagian **Foto**:

| Tombol | Saat | Akibat |
|---|---|---|
| **Upload** | Foto belum ada | Jendela **Upload Foto Radiologi** → **File Foto** (PDF atau JPG, maks 5 MB) → **Upload** |
| **Lihat** | Foto sudah ada | Membuka foto di penampil |
| **Replace** | Foto sudah ada | Mengganti berkas foto |

> 📷 *Gambar menyusul:* jendela Upload Foto Radiologi (img/rad-03-upload-foto.jpg)

> 💡 Foto diambil dari alat lalu disimpan sebagai PDF/JPG dan diunggah di sini. SIRUS belum menarik gambar langsung dari
> alat rontgen.

---

## 4. Dokter radiologi: menulis hasil bacaan

Bagian **Hasil Bacaan** punya dua cara:

### 4.1 Generate (ditulis di SIRUS) — disarankan

Klik **Generate** (atau **Edit** bila bacaan sudah pernah ditulis) → jendela **Tulis Hasil Bacaan Radiologi**:

| Langkah | Isi | Maksudnya |
|---|---|---|
| 1 | **Dokter Radiolog (TTD)** (wajib) | Dokter yang menandatangani; tanda tangannya tercetak di PDF |
| 2 | **Hasil Bacaan** (wajib) | Narasi bacaan + kesimpulan. Editor mendukung judul, daftar, dan **tabel** (untuk ukuran lesi/fraktur) |
| 3 | **Generate & Simpan** | PDF hasil bacaan tersusun otomatis dan tersimpan |

Kotak bacaan **kosong** setiap kali dibuka pertama kali — tidak ada template bawaan, isi sesuai temuan. Kesimpulan
ditulis di dalam narasi yang sama (tidak ada kotak kesimpulan terpisah).

> 📷 *Gambar menyusul:* jendela Tulis Hasil Bacaan Radiologi (img/rad-04-tulis-bacaan.jpg)

### 4.2 Upload (bacaan dari luar)

Bila bacaan sudah berupa berkas (mis. dari radiolog luar), klik **Upload** → jendela **Upload Hasil Bacaan Radiologi**
→ **File PDF** (PDF atau JPG, maks 5 MB) → **Upload**.

Setelah foto dan hasil bacaan sama-sama ada, baris itu masuk filter **Sudah lengkap**.

---

## 5. Cetak hasil

PDF hasil bacaan **adalah** lembar cetaknya: identitas pasien, tanggal pemeriksaan, dokter pengirim, nama pemeriksaan
dan keterangannya, sapaan *"Teman sejawat Yth."*, narasi bacaan, serta tanda tangan **Dokter Radiolog**.

Untuk mencetak: **Lihat** pada Hasil Bacaan → di penampil, cetak lewat browser. Dari EMR, penampil punya tombol
**Buka di Tab Baru**.

> 📷 *Gambar menyusul:* contoh PDF hasil bacaan radiologi (img/rad-05-cetak.jpg)

---

## 6. Batal order

Tombol **Batalkan Order** ada di tiap baris, **hanya untuk atasan** (Admin / Supervisor Penunjang). Konfirmasi:
*"Batalkan order radiologi ini? Order akan dihapus permanen."* — order **dan biayanya** terhapus dari tagihan.

> ⚠️ Tombol nonaktif bila pasien sudah pulang (*"Pasien sudah pulang — order terkunci, tidak bisa dibatalkan."*):
> menghapus biaya dari tagihan yang sudah ditutup membuat kwitansi tidak cocok.

Petugas radiologi yang salah order: hubungi atasan; jangan mengakalinya dengan mengubah tarif jadi nol.

---

## 7. Dokter membaca hasil di EMR

**RJ / UGD**: kolom **O — Pemeriksaan** → tab **Hasil Penunjang** → **Radiologi**.
**RI**: **Pemeriksaan** → tab **Hasil Penunjang** → **Radiologi**.

Tampil **Riwayat Pemeriksaan Radiologi** pasien dari semua kunjungan. Per pemeriksaan ada tombol:

- **Hasil Bacaan** — muncul bila PDF bacaan sudah ada.
- **Foto Radiologi** — muncul bila foto sudah diunggah.

Keduanya membuka penampil (**Buka di Tab Baru** untuk layar penuh/cetak). Bila tombol belum muncul, berarti radiologi
belum mengunggah — cek dengan unit radiologi.

> 📷 *Gambar menyusul:* riwayat radiologi di tab Hasil Penunjang (img/rad-06-hasil-di-emr.jpg)

> 💡 Untuk mencatat kesan radiologi di rekam medis kunjungan, ketik ringkasannya di kotak **Pemeriksaan Penunjang**
> (tab Umum EMR). Berbeda dengan lab, radiologi belum punya tombol *Kirim ke Penunjang*.

### 7.1 PACS

Tidak ada layar PACS untuk pengguna. Foto yang sudah diunggah dipakai di belakang layar saat data radiologi dikirim ke
SATUSEHAT (dibahas terpisah). Bagi petugas, yang penting: **unggah foto dan hasil bacaan selengkap mungkin**.

---

## 8. Ringkas

1. Dokter: EMR → Pelayanan Penunjang → **Order Radiologi** → item + keterangan klinis (+CITO) → **Kirim Order**
   (biaya langsung masuk tagihan)
2. Radiologi: **Upload Hasil Radiologi** → filter **Belum lengkap** → **Foto → Upload**
3. Dokter radiologi: **Hasil Bacaan → Generate** → pilih **Dokter Radiolog (TTD)** + narasi → **Generate & Simpan**
   (atau **Upload** PDF dari luar)
4. Dokter peminta: **Hasil Penunjang → Radiologi** → **Hasil Bacaan** / **Foto Radiologi**
5. Salah order: atasan **Batalkan Order** — selama pasien belum pulang

Berikutnya: [Bagian 6 — Pendaftaran UGD](06-pendaftaran-ugd.md).
