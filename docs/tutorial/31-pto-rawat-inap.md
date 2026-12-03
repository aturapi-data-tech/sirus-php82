# Tutorial SIRUS — Bagian 31: Pemantauan Terapi Obat (PTO) Rawat Inap

> Untuk **apoteker** (role *Apoteker*), **Manager Medis**, dan **Admin**. Bagian ini membahas layar PTO: melihat
> seluruh terapi obat seorang pasien rawat inap dalam satu layar, dari resep pertama sampai resep terakhir, serta
> membuka Rekonsiliasi Obat dari layar yang sama.
>
> Terkait: [Bagian 9 §7 — E-Resep, rekonsiliasi & Automatic Stop Order](09-emr-rawat-inap.md#7-e-resep-rekonsiliasi-automatic-stop-order) ·
> [Bagian 21 — Apotek UGD & Resep RI](21-apotek-ugd-resep-ri.md).

Selama dirawat, dokter menulis e-resep berkali-kali (Resep #1, #2, #3, …). Di Antrian Apotek RI, setiap resep tampil
sebagai lembar sendiri, sehingga gambaran terapi pasien secara utuh mudah terlewat. Layar **PTO** mengumpulkan
**semua resep seorang pasien** dalam satu panel untuk telaah: duplikasi obat, interaksi, dosis, dan lama pemakaian.

> 💡 PTO hanya untuk **membaca**. Layar ini tidak mengubah e-resep dokter maupun data apotek. Koreksi terapi tetap
> disampaikan ke dokter (lewat CPPT/SBAR atau langsung), lalu dokter yang mengubah e-resepnya.

---

## 1. Membuka PTO

**Apotek → Pemantauan Terapi Obat (PTO) Rawat Inap**. Halaman ini hanya bisa dibuka oleh role **Apoteker**,
**Manager Medis**, dan **Admin**.

Layar terbagi dua:

| Kolom | Isi |
|---|---|
| **Kiri — daftar pasien** | Pasien rawat inap. Klik satu baris untuk memilih pasien |
| **Kanan — panel terapi** | Seluruh terapi obat pasien yang dipilih. Sebelum ada yang dipilih, tertulis *Pilih pasien di sebelah kiri…* |

![Layar PTO: daftar pasien di kiri, panel terapi di kanan](img/pto-01-layar.jpg)

### Daftar pasien (kiri)

| Isian | Kegunaan |
|---|---|
| **Pencarian** | Cari nama, No RM, bed, kamar, atau nama dokter (minimal 2 huruf) |
| **Status** | **Dirawat** (bawaan), **Pulang**, atau **Semua** |
| **Jumlah baris** | 10 / 15 / 20 / 30 per halaman |

Tiap baris menampilkan identitas pasien, bangsal & kamar, **DPJP** beserta levelnya (Utama, Rawat Gabung, …),
dokter penerima, tanggal masuk/keluar, status, dan **jumlah resep** pasien. Baris yang sedang dipilih diberi warna
sorot. Pasien yang masih dirawat tampil paling atas, diikuti pasien yang baru pulang.

---

## 2. Membaca panel terapi

Setelah satu pasien dipilih, panel kanan menampilkan tiga bagian, dari atas ke bawah.

### a. Kepala pasien

Identitas, bangsal/kamar, DPJP, penerima, tanggal masuk (dan keluar), serta badge **Dirawat** atau **Sudah Pulang**.

### b. Ringkasan Obat Aktif

Saat pertama tampil, bagian ini **terlipat** dan hanya menampilkan judul **Ringkasan Obat Aktif (n)**. Klik judulnya
untuk membuka atau menutup. Isinya adalah daftar **obat non-racikan** dari semua resep yang sudah **ditandatangani dokter** atau **terkirim ke apotek**.
Setiap obat hanya muncul **satu kali**: bila obat yang sama diresepkan di beberapa lembar, yang tampil adalah signa
dari **resep terbaru**, dengan keterangan *Resep #n* asalnya.

Gunakan ringkasan ini untuk telaah cepat: obat ganda dari golongan yang sama, kombinasi yang berinteraksi, atau obat
yang semestinya sudah dihentikan.

> ⚠️ Ringkasan ini adalah **rangkuman resep**, bukan catatan pemberian obat. Obat yang sudah tidak diresepkan lagi
> tetap tercantum (dengan resep terakhir yang memuatnya). Untuk memastikan obat masih diberikan, cek tab
> **Observasi → Pemberian Obat** di EMR atau tanyakan ke perawat ruangan. **Racikan** tidak masuk ringkasan; lihat di
> daftar resep di bawahnya.

![Ringkasan Obat Aktif](img/pto-02-ringkasan.jpg)

### c. Daftar resep (terbaru di atas)

Setiap resep tampil sebagai kartu:

- **Resep #n**, tanggal resep, badge **CITO** bila resep cito, dan nomor **SLS#** bila sudah masuk apotek
- **Status resep**:

  | Status | Arti |
  |---|---|
  | **Draft** | Dokter masih menulis; belum ditandatangani |
  | **TTD — menunggu kirim** | Sudah ditandatangani dokter, belum dikirim ke apotek |
  | **Terkirim ke Apotek** | Sudah masuk Antrian Apotek RI |
  | **Selesai Diproses Apotek** | Apotek sudah menyelesaikan resep ini |

- **Peresep**: dokter yang menandatangani
- **Non-Racikan**: nama obat | No. (jumlah) | signa, ditambah catatan khusus bila ada
- **Racikan**: nomor racikan / nama bahan, dosis, jumlah, dan signa

![Kartu resep di panel PTO](img/pto-03-resep.jpg)

> 💡 Resep berstatus **Draft** ikut ditampilkan supaya apoteker bisa melihat rencana dokter lebih awal, tetapi
> obatnya **tidak** dihitung dalam Ringkasan Obat Aktif.

---

## 3. Rekonsiliasi Obat dari PTO

Tombol **•••** di baris pasien (daftar kiri) berisi **Rekonsiliasi Obat** (*Obat Bawaan Pasien*). Menu ini membuka
jendela yang sama dengan **Daftar Rawat Inap → ••• → Rekonsiliasi Obat**: obat yang dibawa pasien, apakah dipakai selama
dirawat, dan apakah dilanjutkan saat pulang. Cara mengisinya ada di
[Bagian 9 §7](09-emr-rawat-inap.md#7-e-resep-rekonsiliasi-automatic-stop-order).

Membuka menu titik tiga **tidak** ikut memilih pasien di panel kanan. Jadi apoteker bisa membandingkan obat bawaan
dengan terapi di panel kanan tanpa pindah layar.

---

## 4. Alur kerja PTO harian (saran)

1. Buka **PTO**, status **Dirawat**. Pilih pasien satu per satu, dahulukan yang jumlah resepnya banyak atau yang baru
   masuk.
2. Untuk pasien baru: lakukan **Rekonsiliasi Obat** (•••) lalu bandingkan dengan **Ringkasan Obat Aktif**. Perhatikan
   obat bawaan yang juga diresepkan ulang (dobel).
3. Telaah **Ringkasan Obat Aktif**: duplikasi, interaksi, dosis menurut usia/fungsi ginjal, dan lama pemakaian
   antibiotik (lihat juga tab **Automatic Stop Order** di EMR).
4. Temuan ditulis di **CPPT** (profesi Apoteker) di EMR rawat inap, atau dikomunikasikan lewat **SBAR** ke DPJP.
5. Setelah dokter mengubah e-resepnya, resep baru akan muncul di urutan teratas panel PTO.
