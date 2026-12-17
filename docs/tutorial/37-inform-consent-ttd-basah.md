# Tutorial SIRUS — Bagian 37: Inform Consent dengan TTD Basah

> Untuk **dokter**, **perawat/bidan** (PPA pemberi informasi) di RJ, UGD, dan Rawat Inap, serta **petugas MR**.
>
> Terkait: [Bagian 9 §9 — Modul Dokumen](09-emr-rawat-inap.md#9-modul-dokumen) (daftar semua formulir) ·
> [Bagian 3 — EMR RJ Dokter](03-emr-rj-dokter.md) · [Bagian 7 — EMR UGD](07-emr-ugd.md).

Panduan legalitas tanda tangan elektronik **pasien** belum ada. Karena itu Inform Consent **tetap memerlukan tanda
tangan basah** di kertas. SIRUS tetap dipakai untuk menulis isi consent, mencetaknya, dan menyimpan hasil scan-nya.

## Alur

![Alur Inform Consent dengan TTD basah](img/ic-00-alur.jpg)

| # | Langkah | Siapa | Di mana | Selesai bila |
|---|---|---|---|---|
| 1 | [Buat Inform Consent](#1-buat-inform-consent-di-sirus) | PPA (dokter / perawat / bidan) | SIRUS › Modul Dokumen › Inform Consent | Status **Terkunci** |
| 2 | [Cetak](#2-cetak) | PPA | SIRUS › daftar Inform Consent › **Cetak** | 1 lembar A4 per tindakan |
| 3 | [TTD basah](#3-tanda-tangan-basah) | Pasien/wali, saksi, PPA | Kertas | 3 tanda tangan + tanggal/jam |
| 4 | [Scan](#4-scan-kertas) | Perawat / admin unit | Scanner unit / aplikasi scan HP | PDF terbaca, ≤ 10 MB |
| 5 | [Upload](#5-upload-ke-berkas-scan-luar) | Perawat / admin unit | SIRUS › Modul Dokumen › **Berkas Scan Luar** | Berkas tampil di daftar, bisa dibuka |
| 6 | [Arsip MR](#6-kertas-asli-ke-mr-collecting-harian) | Petugas MR (harian) | Map per hari, urut No. RM | Lembar cocok dengan scan di SIRUS |

Langkah dan letak menunya **sama** di Rawat Jalan, UGD, dan Rawat Inap; yang berbeda hanya pintu masuk ke Modul
Dokumen (tombol **Modul Dokumen** di EMR, atau **⋯ → Modul Dokumen** di daftar pasien).

---

## 1. Buat Inform Consent di SIRUS

1. Buka **Modul Dokumen** pasien → menu kiri **Persetujuan & Penolakan** → **Inform Consent** (bila sudah pernah diisi:
   di **Sudah Terisi**). Daftar entri tampil di kartu.

   ![Inform Consent di Modul Dokumen](img/ic-01-tab-inform-consent.jpg)

2. Klik **Isi Formulir Baru**. Isi **Jenis Persetujuan**, **PPA**, **Diagnosis**, **Dasar Diagnosis**, **Nama
   Tindakan**, indikasi, tata cara, tujuan, risiko, komplikasi, prognosis, alternatif, lalu pilih **Menyetujui**
   atau **Menolak**. Isian bertanda * wajib.

   ![Formulir Inform Consent](img/ic-02-form.jpg)

3. Klik **Simpan Draft** bila penjelasan belum selesai. Jendela menutup dan entri muncul di daftar; lanjutkan dengan
   **Lanjutkan Pengisian** (tombolnya menjadi **Simpan Perubahan**).
4. Di bagian **Tanda Tangan**, isi **Nama Pasien / Wali**, **Hubungan dengan Pasien**, dan **Nama Saksi**.
5. Pasien/wali dan saksi menandatangani kotak di layar → **Gunakan TTD ini**. Terakhir, pemberi informasi menekan
   **TTD Petugas & Kunci**.

   ![Bagian tanda tangan di layar](img/ic-02b-ttd.jpg)

> ⚠️ Saat ini SIRUS **masih mewajibkan** TTD layar pasien/wali dan saksi sebelum consent bisa dikunci dan dicetak.
> Lakukan tetap seperti biasa. Bukti yang dipegang rumah sakit adalah **kertas bertanda tangan basah** (langkah 3)
> sampai ada panduan legalitas TTD elektronik pasien.

---

## 2. Cetak

Di daftar Inform Consent, baris yang statusnya **Terkunci** punya tombol **Cetak** (ikon printer biru). Klik, lalu
cetak **satu lembar A4** dari PDF yang terbuka.

![Daftar Inform Consent: tombol Lihat, Cetak, Buka Kunci, Hapus](img/ic-03-daftar-cetak.jpg)

> 💡 Satu tindakan = satu lembar. Bila pasien mendapat beberapa tindakan (mis. pasang infus dan pasang kateter),
> buat dan cetak satu Inform Consent per tindakan.

---

## 3. Tanda tangan basah

![Contoh lembar cetak (data fiktif). TTD basah di kolom paling bawah](img/ic-03b-cetakan.jpg)

Jelaskan isi lembar kepada pasien/wali, lalu minta tanda tangan **basah** (pulpen tinta, bukan pensil) di kolom
bawah, **di atas garis nama** masing-masing:

| Kolom | Ditandatangani oleh |
|---|---|
| **Pasien / Wali** | Pasien sendiri, atau wali yang namanya tertulis di bawah garis |
| **Saksi** | Saksi dari keluarga / petugas lain |
| **Pemberi Informasi** | Dokter / PPA yang menjelaskan |

Di samping tiap tanda tangan, tulis **tanggal dan jam** tanda tangan.

Sebelum lanjut, periksa:

- Ketiga kolom sudah bertanda tangan basah dan ada tanggal/jamnya.
- Nama di bawah garis sesuai dengan orang yang menandatangani. Bila berbeda (mis. wali berganti), coret rapi,
  tulis nama yang benar, dan paraf.
- Pernyataan **MENYETUJUI** atau **MENOLAK** di lembar sesuai keputusan pasien. Bila pasien berubah pikiran,
  lembar itu tidak dipakai; perbaiki di SIRUS lalu cetak ulang (lihat peringatan di bawah).

> ⚠️ Isi salah setelah dicetak? Jangan diubah dengan tulisan tangan. Minta Admin/Manager **Buka Kunci** consent itu,
> perbaiki di SIRUS, kunci lagi, cetak ulang, dan tanda tangani ulang. Lembar lama ditulis **BATAL** dan tetap
> diserahkan ke MR bersama lembar baru (jangan dibuang).

---

## 4. Scan kertas

- Scan dengan scanner unit, atau aplikasi scan di HP (mode dokumen, bukan foto biasa).
- Simpan sebagai **PDF** (disarankan), atau JPG/PNG. Ukuran maksimal **10 MB**.
- Pastikan seluruh halaman terbaca: tulisan tidak terpotong, tanda tangan jelas, tidak miring/gelap.
- Beri nama berkas yang mudah dikenali, mis. `075290Z_30-11-2026_IC_Pasang-Infus.pdf`
  (No. RM, tanggal, IC, tindakan).

---

## 5. Upload ke Berkas Scan Luar

1. Kembali ke **Modul Dokumen** pasien yang sama → menu kiri **Berkas** → **Berkas Scan Luar** →
   **Upload Berkas Baru**.
2. Isi formulir, lalu klik **Upload Berkas**:

| Isian | Diisi |
|---|---|
| **Jenis Berkas** | **Lainnya** |
| **Tanggal Berkas** | Tanggal tanda tangan basah |
| **Keterangan** | Pakai format baku di bawah |
| **Berkas** | Pilih hasil scan |

**Format keterangan** (huruf besar di awal supaya mudah dicari MR):

```
INFORM CONSENT TTD BASAH - <nama tindakan> - <tgl TTD> - PPA: <nama pemberi informasi> - <Menyetujui/Menolak>
```

Contoh: `INFORM CONSENT TTD BASAH - Pasang Infus - 30/11/2026 - PPA: dr. Yuniar Hisa - Menyetujui`

![Upload scan Inform Consent di Berkas Scan Luar](img/ic-04-upload.jpg)

Berkas muncul di daftar Berkas Scan Luar. Klik untuk memastikan scan bisa dibuka dan terbaca.

> 💡 Upload di **kunjungan yang sama** dengan Inform Consent-nya. Scan ini ikut tampil di **Rekam Medis** pasien,
> jadi bisa dilihat dari kunjungan berikutnya.

---

## 6. Kertas asli ke MR (collecting harian)

**Di unit (RJ, UGD, ruangan):**

1. Setelah upload berhasil, beri tanda kecil **"SCAN ✓"** + paraf di pojok kanan atas lembar.
2. Simpan lembar di **map / baki "Consent TTD Basah"** unit.
3. Jangan menyerahkan lembar yang belum di-scan.

**Petugas MR (setiap hari):**

1. Ambil lembar dari map semua unit pada jam yang disepakati (mis. pagi untuk lembar hari sebelumnya).
2. Cocokkan tiap lembar dengan SIRUS: buka **Modul Dokumen → Berkas Scan Luar** pasien itu dan pastikan ada berkas
   berketerangan **INFORM CONSENT TTD BASAH** untuk tindakan dan tanggal yang sama.
3. Lembar tanpa scan, atau scan yang tidak terbaca → kembalikan ke unit untuk di-scan ulang.
4. Simpan lembar di **map per hari** (label: tanggal TTD), isi map diurutkan menurut **No. RM**.
5. Map harian disimpan di rak arsip MR sesuai urutan tanggal.

---

## Ceklis singkat

| # | Langkah | Siapa |
|---|---|---|
| 1 | Inform Consent diisi lengkap di SIRUS dan **Terkunci** | PPA |
| 2 | Dicetak satu lembar per tindakan | PPA |
| 3 | TTD basah pasien/wali, saksi, pemberi informasi + tanggal/jam | PPA, pasien/wali, saksi |
| 4 | Scan PDF terbaca, ≤ 10 MB | Perawat / admin unit |
| 5 | Upload di Berkas Scan Luar, Jenis **Lainnya**, keterangan format baku | Perawat / admin unit |
| 6 | Lembar diberi "SCAN ✓", masuk map unit | Perawat / admin unit |
| 7 | Collecting harian, cocokkan dengan SIRUS, map per hari urut No. RM | MR |
