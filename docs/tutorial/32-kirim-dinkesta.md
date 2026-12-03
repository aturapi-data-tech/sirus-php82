# Tutorial SIRUS — Bagian 32: Kirim DINKESTA (Satu Data Kesehatan Tulungagung)

> Untuk petugas **Casemix**, **TU**, dan **Admin**. Bagian ini membahas pengiriman diagnosis kunjungan rawat jalan
> ke **Portal Satu Data Kesehatan Dinas Kesehatan Tulungagung (DINKESTA)**, sebagai pelaporan wajib ke daerah.
>
> Terkait: [Bagian 3 — EMR RJ Dokter](03-emr-rj-dokter.md) (diagnosis ICD-10 ditulis dokter) ·
> [Bagian 1 — Pendaftaran RJ](01-pendaftaran-rawat-jalan.md) (data NIK & alamat pasien).

Setiap kunjungan rawat jalan yang sudah **Selesai** dilaporkan ke DINKESTA, **satu kiriman per diagnosis ICD-10**:
identitas pasien (NIK, nama, tanggal lahir, jenis kelamin), alamat lengkap sampai desa/kecamatan/kabupaten, kode
ICD-10, serta jenis kunjungan & kasus. Pengiriman dilakukan **per bulan**, sekaligus banyak kunjungan.

Menu ini berada di grup tersendiri, **Dinas Kesehatan Tulungagung**, bukan di Casemix, karena sifatnya pelaporan
daerah, bukan klaim.

> ⚠️ Data dikirim ke **portal Dinkes yang sesungguhnya**. Tidak ada mode uji di layar ini: setiap klik **Kirim**
> benar-benar mengirim data pasien.

---

## 1. Membuka halaman

**Dinas Kesehatan Tulungagung → Kirim DINKESTA Rawat Jalan**. Halaman ini bisa dibuka oleh **Admin**, **Casemix**,
dan **TU**. Tombol **Kirim** hanya muncul bagi role yang diberi hak *Kirim ke Portal DINKESTA* di Role Control.

![Halaman Kirim DINKESTA Rawat Jalan](img/dkt-01-halaman.jpg)

Yang tampil hanya kunjungan RJ berstatus **Selesai** pada bulan yang dipilih. Penyaring di bagian atas:

| Isian | Kegunaan |
|---|---|
| **Pencarian** | Cari No RJ, No RM, nama, atau NIK |
| **Bulan** | Format `mm/yyyy`. Bawaan: bulan berjalan |
| **Klaim** | **Semua**, **BPJS**, atau **UMUM** |
| **Dokter** | Batasi ke satu dokter |
| **Jumlah baris** | 10 / 25 / 50 / 100 per halaman |
| **Kirim Bulk mm/yyyy** | Mengirim semua kunjungan yang cocok dengan filter ([§3](#3-kirim-bulk-satu-bulan)) |

Di atas tabel tertulis jumlah kunjungan RJ Selesai pada bulan itu.

---

## 2. Membaca tabel

| Kolom | Isi |
|---|---|
| **Pasien** | Identitas pasien |
| **Kunjungan** | Tanggal, poli, dan dokter |
| **Data DINKESTA** | **NIK**, **Desa · Kec**, lalu badge **kode ICD-10** satu per diagnosis. Bila ada data wajib yang kosong, muncul badge merah **Kosong: …** |
| **Status Kirim** | Status kunjungan + waktu & petugas pengiriman terakhir (dan pesan portal bila gagal) |
| **Aksi** | **Kirim** atau **Kirim Ulang** |

### Warna badge ICD-10

Setiap kode ICD-10 punya status kirimnya sendiri:

| Warna | Arti |
|---|---|
| Abu-abu | Belum dikirim |
| **Hijau** | Berhasil masuk portal |
| **Kuning** | Sedang dikirim, atau **tidak pasti** (lihat di bawah) |
| **Merah** | Gagal, ditolak portal |

### Status kunjungan

| Status | Arti | Yang perlu dilakukan |
|---|---|---|
| **Belum** | Belum ada ICD yang dikirim | Kirim |
| **Terkirim** | Semua ICD berhasil | Tidak ada |
| **Terkirim (aplikasi lama)** | Sudah dikirim dari SIRUS versi lama | Tidak ada; tidak akan dikirim ulang |
| **Sebagian** | Sebagian ICD berhasil, sisanya belum/gagal | Kirim lagi; hanya ICD yang belum berhasil yang dikirim |
| **Gagal** | Ditolak portal / koneksi gagal | Baca pesannya, perbaiki data, lalu Kirim |
| **Sedang dikirim** | Proses kirim sedang berjalan | Tunggu |
| **Tidak pasti — cek portal** | Portal tidak menjawab dengan jelas (waktu habis atau error server), atau proses terhenti lebih dari 15 menit | **Cek di portal dulu** ([§4](#4-status-tidak-pasti)) |

![Status kirim dan badge ICD-10 di tabel](img/dkt-02-status.jpg)

### Data wajib (badge "Kosong: …")

Kunjungan **tidak akan dikirim** bila salah satu data ini kosong. Pesan yang muncul: *Data kosong: …*.

| Data | Diperbaiki di |
|---|---|
| **NIK 16 digit** | Master Pasien |
| **Jenis kelamin**, **Tgl lahir** | Master Pasien |
| **Alamat**, **Desa**, **Kecamatan**, **Kabupaten** | Master Pasien (alamat & pilihan desa) |
| **Diagnosis** | EMR RJ dokter: belum ada diagnosis ICD-10 |

Setelah datanya diperbaiki, muat ulang halaman (tombol segarkan); badge merahnya akan hilang.

> 💡 Nama kecamatan/kabupaten kadang tampil dengan garis bawah di depan (mis. *Kec: _NGUNUT*). Itu bawaan master
> wilayah lama. Garis bawahnya **otomatis dibuang** saat dikirim, jadi tidak perlu diperbaiki.

---

## 3. Kirim bulk satu bulan

Cara utama mengirim adalah **sekaligus satu bulan**:

1. Atur **Bulan** (dan bila perlu Klaim/Dokter/Pencarian). Kirim bulk mengirim **semua kunjungan yang cocok dengan
   filter**, bukan hanya yang terlihat di halaman ini.
2. Klik **Kirim Bulk mm/yyyy**. SIRUS menghitung dulu tanpa mengirim apa pun, lalu menampilkan
   *n kunjungan masih punya ICD-10 yang belum terkirim*.
3. Periksa jumlahnya. Klik **Mulai Kirim** untuk mengirim, atau **Batal**.
4. Selama berjalan tampil kemajuan **Mengirim… x / n** beserta hitungan **Terkirim**, **Sudah sebelumnya**,
   **Tidak pasti**, dan **Gagal**, plus bilah kemajuan. Kunjungan dikirim per kelompok kecil (5 kunjungan).
5. **Hentikan Kirim** menghentikan proses setelah kelompok yang sedang dikirim selesai. ICD yang sudah berhasil tetap
   tercatat; sisanya bisa dikirim lain kali.
6. Setelah selesai, daftar kunjungan yang **Tidak pasti** (kuning) dan **Gagal** (merah) tampil beserta pesannya.
   Klik **Tutup**; tabel diperbarui.

![Panel Kirim Bulk sebelum mulai](img/dkt-03-bulk.jpg)

> 💡 Kirim bulk **aman diulang**. ICD yang sudah berhasil (hijau) dan yang tidak pasti (kuning) **tidak dikirim
> ulang**, jadi tidak ada data dobel di portal. Yang dikirim hanya ICD yang belum pernah dikirim atau yang gagal.

> ⚠️ Jangan menutup atau memuat ulang halaman selama kirim bulk berjalan. Pengiriman dijalankan dari browser;
> menutup halaman menghentikannya. Ini tidak merusak data: jalankan Kirim Bulk lagi untuk melanjutkan sisanya.

### Kirim satu kunjungan

Tombol **Kirim** di kolom Aksi (muncul untuk status Belum, Gagal, dan Sebagian) mengirim **satu kunjungan** saja.
Hasilnya tampil sebagai pemberitahuan di pojok layar, misalnya *NAMA — 2 ICD-10 terkirim*. Cara ini berguna
setelah memperbaiki data satu pasien.

---

## 4. Status "Tidak pasti"

Portal DINKESTA kadang **tidak menjawab dengan jelas**: koneksi terputus atau waktu habis setelah data terkirim, atau
portal mengalami error. Dalam keadaan ini SIRUS tidak tahu apakah data sudah masuk. Agar tidak terjadi data dobel di
portal, ICD tersebut ditandai **kuning / Tidak pasti** dan **tidak dikirim ulang otomatis**, termasuk oleh Kirim Bulk.

Langkahnya:

1. Buka portal Satu Data Kesehatan Tulungagung, lalu cari pasien/kunjungan tersebut.
2. **Bila datanya sudah ada di portal**, biarkan saja. Status kuning tidak berpengaruh apa-apa.
3. **Bila datanya belum ada**, kembali ke SIRUS → kolom Aksi → **Kirim Ulang**. Muncul konfirmasi bahwa data mungkin
   SUDAH masuk portal; klik **Ya, kirim ulang** hanya bila sudah memastikan di portal.

> ⚠️ Kirim Ulang tanpa memeriksa portal bisa membuat **data ganda** di DINKESTA.

---

## 5. Alur bulanan (saran)

1. Awal bulan: buka halaman, atur **Bulan** ke bulan sebelumnya.
2. Telusuri badge **Kosong: …** (merah). Lengkapi NIK/alamat di Master Pasien atau minta dokter melengkapi diagnosis.
3. **Kirim Bulk** → **Mulai Kirim**.
4. Tindak lanjuti hasilnya: **Gagal** → baca pesan, perbaiki, lalu Kirim; **Tidak pasti** → cek portal dulu ([§4](#4-status-tidak-pasti)).
5. Ulangi **Kirim Bulk** sampai jumlah yang perlu dikirim menjadi 0.

> 💡 Saat ini yang dikirim baru **Rawat Jalan**. UGD dan Rawat Inap belum tersedia.
