# Tutorial SIRUS — Bagian 1: Pendaftaran Rawat Jalan

> Untuk **petugas pendaftaran / rekam medis** (role *Mr*, *Supervisor Tu*, *Admin*). Bagian ini membahas cara
> mendaftarkan pasien ke poli, termasuk pasien BPJS dan pasien yang sudah booking lewat Mobile JKN.
>
> Sebelumnya: [Bagian 0 — Cara Kerja SIRUS](00-cara-kerja-sirus.md). Berikutnya: [Bagian 2 — Pemeriksaan Perawat](02-emr-rj-perawat.md).

Pasien poli bisa masuk lewat **dua pintu**:

| Pintu | Siapa yang mendaftarkan | Di SIRUS |
|---|---|---|
| **A. Loket** | Petugas, saat pasien datang | **Rawat Jalan → Daftar Rawat Jalan** → tombol **Pendaftaran Rawat Jalan** |
| **B. Mobile JKN** | Pasien sendiri dari HP, sebelum datang | **Rawat Jalan → Booking Rawat Jalan** → tombol **Checkin** saat pasien tiba |

Kedua pintu bertemu di **Daftar Rawat Jalan**: begitu tersimpan, pasien masuk antrean poli dan muncul di layar
**Pelayanan Rawat Jalan** milik perawat & dokter.

> ⚠️ **Simpan langsung berbicara dengan BPJS.** Saat pendaftaran ke **poli spesialis** disimpan, SIRUS otomatis
> mendaftarkan antrean online ke BPJS (pasien BPJS maupun umum, kecuali klaim *Kronis*). Untuk pasien BPJS yang draft
> SEP-nya sudah disiapkan, SEP diterbitkan saat itu juga. Jadi periksa isian baik-baik **sebelum** menekan Simpan.

---

## 1. Persiapan (sekali, oleh admin / rekam medis)

Pendaftaran tetap bisa disimpan walau data di bawah belum lengkap, tetapi kiriman ke BPJS akan ditolak:

| Data | Di mana | Dipakai untuk |
|---|---|---|
| **No. RM** pasien | Master Pasien | Semua pendaftaran. Pasien baru dibuatkan RM dulu |
| **No. BPJS** & **NIK** pasien | Master Pasien | SEP, antrean BPJS |
| **Kode dokter BPJS** | Master Dokter | Antrean BPJS, SEP |
| **Kode poli BPJS** | Master Poli | Antrean BPJS, SEP |
| **Jadwal dokter** (hari, jam, kuota) | Master → Pemetaan Jadwal Dokter | Cek kuota & jam praktik; pilihan dokter di Mobile JKN |

---

## 2. Layar Daftar Rawat Jalan

Menu: **Rawat Jalan → Daftar Rawat Jalan**. Layar dibuka dengan **tanggal hari ini**.

> 📷 *Gambar menyusul:* layar Daftar Rawat Jalan dengan toolbar filter (img/rj-01-daftar-list.jpg)

| Filter | Pilihan |
|---|---|
| Kotak cari | No RJ / No RM / Nama Pasien |
| **Tanggal** | Format dd/mm/yyyy |
| **Status** | Semua · Antrian · Selesai · Batal · Transfer UGD |
| **Klaim** | Semua · BPJS · UMUM |
| **Dokter** | Semua Dokter atau satu dokter |

Tombol **Refresh** memuat ulang tanpa mengubah filter; **Reset** mengembalikan filter ke awal (hari ini).

Setiap baris pasien berisi empat kolom:

| Kolom | Isinya |
|---|---|
| **Pasien** | No. antrean, No. RM, nama, umur, alamat. Badge **Skrining: Rujuk IGD / Disegerakan** muncul bila hasil skrining perawat menuntut perhatian |
| **Poli** | Poli, dokter, jenis klaim, badge **Laborat / Radiologi** bila ada order, tanggal & shift, No Booking |
| **Status Layanan** | Tahap pasien sekarang, kemajuan **EMR %** (tombol ⓘ menyebut yang belum terisi) dan **E-Resep %**, No. SEP |
| **Tindak Lanjut** | Petugas administrasi, tombol **Berkas BPJS** (SEP · REKAM MEDIS · SKDP), jam T3/T4/T5, tindak lanjut & tanggal kontrol |

Arti **Status Layanan** (berurutan sesuai perjalanan pasien):

| Status | Artinya |
|---|---|
| Belum Dilayani | Baru terdaftar |
| Pendaftaran | Antrean poli sudah tercatat (TaskId 3) |
| Masuk Poli | Perawat sudah mencatat pasien masuk ruang periksa |
| Keluar Poli | Selesai diperiksa |
| Menunggu Resep | Resep sudah diterima apotek |
| Pasien Menerima Resep | Obat sudah diserahkan |
| **Batal** | Kunjungan dibatalkan (baris berwarna merah) |

> 💡 Baris berwarna hijau = pasien sudah punya **SEP**. Baris merah = kunjungan **Batal**.

---

## 3. Pintu A — Mendaftar di loket

Klik **Pendaftaran Rawat Jalan** (kanan atas). Terbuka jendela **Tambah Data Rawat Jalan**.

> 📷 *Gambar menyusul:* form pendaftaran kosong (img/rj-02-form-daftar.jpg)

| Langkah | Isi | Maksudnya |
|---|---|---|
| **Tanggal RJ** & **Shift** | Terisi otomatis (sekarang) | Ubah hanya bila mendaftarkan susulan. Bila shift tidak cocok dengan jam, muncul tulisan merah di bawahnya |
| **Pasien Baru** | Nyalakan bila pasien **pertama kali** berobat | Tidak otomatis. Bila tidak dinyalakan, pasien dianggap Pasien Lama |
| **Cari Pasien** | Ketik No RM / Nama / NIK / No BPJS / Alamat, lalu klik hasilnya | Belum punya RM? Klik **Master Pasien** (kiri bawah) dan buat datanya dulu |
| **Cari Dokter - Poli** | Nama atau kode dokter | Poli ikut terisi dari dokter yang dipilih |
| **Jenis Klaim** | **UMUM** · **BPJS** · **JASA RAHARJA** · **Asuransi Lain** · **Kronis** | Siapa yang membayar. *Kronis* dipakai untuk pasien kronis BPJS (program rujuk balik) dan tidak didaftarkan ke antrean BPJS |

Setelah memilih pasien, **periksa kartu ringkasnya** (nama, jenis kelamin, umur, alamat). Data yang salah
diperbaiki di Master Pasien, bukan di sini.

Untuk pasien **UMUM**, klik **Simpan** → *"Data Rawat Jalan berhasil disimpan."* Pasien masuk antrean poli.

> 📷 *Gambar menyusul:* form pendaftaran terisi, klaim UMUM (img/rj-03-form-umum.jpg)

### Pasien BPJS — Jenis Kunjungan & SEP

Begitu **BPJS** dipilih, kolom kanan menampilkan isian tambahan:

| Isian | Pilihan / isi |
|---|---|
| **Jenis Kunjungan** | **Rujukan FKTP** (rujukan dari puskesmas/klinik) · **Rujukan Internal** (dari poli lain di RS ini) · **Kontrol** (kontrol ulang, ada SKDP) · **Rujukan Antar RS** |
| Tambahan | Rujukan Internal / Kontrol: pilih **Faskes Tingkat 1** atau **Faskes Tingkat 2 RS**. Kontrol pasca rawat inap: nyalakan **Post Inap** |
| **No Referensi** | No. Rujukan (untuk rujukan FKTP/FKTL) atau No. SKDP (untuk Kontrol / Rujukan Internal) |

Lalu klik **Kelola SEP BPJS**. Terbuka jendela **Buat SEP Baru**:

1. Klik **Cari Rujukan BPJS** (untuk kontrol pasca inap: **Cari Riwayat Rawat Inap**), pilih rujukan yang sesuai.
2. Periksa isian yang terisi otomatis: **DPJP yang Melayani**, **No. Rujukan**, **Diagnosa**, **No. Telepon**,
   **No. Surat Kontrol/SKDP** (untuk kontrol), dan isian kecelakaan lalu lintas bila relevan.
3. Klik **Simpan SEP** → *"Data SEP berhasil disimpan."*

> 📷 *Gambar menyusul:* jendela Buat SEP Baru setelah Cari Rujukan BPJS (img/rj-04-sep-vclaim.jpg)

> 💡 **Simpan SEP belum menerbitkan SEP.** Tombol itu hanya menyiapkan draft. SEP benar-benar diterbitkan ke BPJS
> ketika pendaftaran di-**Simpan**. Urutan ini sengaja: data kunjungan dicatat dulu, baru SEP dibuat, supaya tidak
> ada SEP yang terbit di BPJS tetapi tidak tercatat di SIRUS.

Klik **Simpan** pada form pendaftaran. Hasilnya:

| Muncul | Artinya |
|---|---|
| Lencana hijau **SEP: …** dan kotak **SEP Aktif** | SEP terbit. Bisa dicetak dengan tombol cetak di sebelahnya |
| Lencana kuning *"Draft SEP tersimpan, belum terbit di BPJS — dicoba lagi saat Simpan"* | Pendaftaran tersimpan, SEP gagal terbit. Baca pesan merah dari BPJS, perbaiki, lalu tekan **Simpan** lagi |
| *"Harap selesaikan tambah antrian BPJS terlebih dahulu sebelum membuat SEP."* | Poli spesialis: antrean BPJS belum berhasil, SEP ditahan dulu |

### Peringatan yang mungkin muncul saat Simpan

| Pesan | Artinya |
|---|---|
| *"Pasien sudah terdaftar di dokter yang sama hari ini (No. RJ …). Pendaftaran ganda dibatalkan."* | **Ditolak.** Satu pasien tidak bisa didaftarkan dua kali ke dokter yang sama di hari yang sama. Ke dokter lain boleh |
| *"Kuota praktek penuh! … Data tetap disimpan."* | Hanya peringatan; pendaftaran tetap masuk |
| *"Jadwal praktek dokter tidak ditemukan untuk hari ini. Data tetap disimpan."* | Jadwal dokter belum diatur; pendaftaran tetap masuk |

> 💡 Tombol **Simpan** sengaja hanya bisa ditekan sekali sampai proses selesai, supaya pasien tidak terdaftar ganda
> karena klik dua kali.

Di kiri bawah form ada tombol **Etiket** (unduh label pasien), **Print Etiket** (cetak langsung ke printer etiket),
dan untuk pasien BPJS yang punya No. Kartu: **Scan Wajah** (membuka aplikasi FRISTA).

---

## 4. Pintu B — Pasien booking lewat Mobile JKN

Menu: **Rawat Jalan → Booking Rawat Jalan**. Di sini tampil booking yang dibuat pasien dari aplikasi Mobile JKN.

> 📷 *Gambar menyusul:* daftar booking Mobile JKN dengan tombol Checkin (img/rj-05-booking-list.jpg)

Filter: kotak cari (No Booking / No MR / NIK / Nama / No Kartu), **Filter** (Semua · Per Tanggal · Per Bulan),
**Status** (Semua · Belum · Checkin · Batal), dan **Filter Dokter**.

| Tombol di kolom Aksi | Kapan dipakai |
|---|---|
| **Checkin** | Pasien sudah datang. SIRUS membuat kunjungan rawat jalan (klaim BPJS), mendaftarkan antrean ke BPJS, dan mencatat pasien masuk antrean poli (TaskId 3) → *"Checkin berhasil. Antrian: …"* |
| **Batal** | Pasien tidak jadi datang. Wajib isi **Keterangan Batal**, lalu **Konfirmasi Batal** (dikirim ke BPJS) |
| **Cek** | Melihat status booking di BPJS |
| **Reset** | Mengembalikan status booking ke *Belum* (bila keliru) |

Checkin **ditolak** bila:

- tanggal periksa bukan hari ini,
- lebih dari 1 jam sebelum jam praktik (*"Checkin minimal 1 jam sebelum pelayanan…"*),
- jam praktik sudah lewat (*"Checkin sudah expired…"*),
- kuota dokter penuh, atau
- pasien sudah didaftarkan di loket ke dokter yang sama hari itu (supaya tidak terdaftar dua kali).

Setelah Checkin, pasien tampil di **Daftar Rawat Jalan** seperti pasien loket. SEP **tidak** dibuat oleh Checkin:
buka **⋯ → Pendaftaran Ubah** (bagian 5), periksa Jenis Kunjungan & No Referensi, lalu **Kelola SEP BPJS** dan **Simpan**.

> 💡 Bila Checkin berhasil tetapi kiriman ke BPJS gagal (mis. koneksi), muncul pesan kuning *"Gagal tambah antrean
> BPJS: …"* — kunjungan tetap tercatat di SIRUS.

---

## 5. Menu titik-3 (⋯) di baris pasien

Klik tombol **⋯** di kolom Action. Bagian atas menu menyebut nama pasien yang dituju — periksa dulu sebelum klik.

> 📷 *Gambar menyusul:* menu titik-3 Daftar Rawat Jalan (img/rj-06-menu-titik3.jpg)

| Menu | Fungsinya |
|---|---|
| **Pendaftaran Ubah** | Memperbaiki pendaftaran (dokter/poli, jenis klaim, SEP). Pasien dan tanggal tidak bisa diganti. Kunjungan yang sudah **selesai di kasir** terbuka baca-saja: *"Data Rawat Jalan ini sudah selesai dan tidak bisa diubah."* |
| **Modul Dokumen** | Formulir & consent pasien (lihat [Bagian 3](03-emr-rj-dokter.md)) |
| **Diagnosa** | Mengisi / melihat diagnosa ICD-10 kunjungan |
| **Riwayat Kontrol** | Jadwal SKDP (surat kontrol) pasien dari RJ & RI |
| **Coding SATUSEHAT** | Memberi kode SNOMED sesudah pelayanan |
| **Kirim Satu Sehat** | Mengirim data kunjungan ke SATUSEHAT (chip-chip di sebelah tombol ⋯ menunjukkan apa yang sudah terkirim) |

Tombol merah **Batal — Task 99** di samping menu dibahas di bagian 6.

Tombol **Berkas BPJS** di kolom Tindak Lanjut (khusus pasien BPJS) membuat PDF **SEP**, **REKAM MEDIS**, atau **SKDP** dan
menyimpannya ke arsip klaim. Tombol hijau = belum diunggah; abu-abu bercentang = sudah (klik lagi untuk membuat ulang).

---

## 6. Pasien tidak jadi berobat

Kunjungan **tidak pernah dihapus** (tombol Hapus sengaja dinonaktifkan), supaya nomor RJ dan riwayatnya tetap utuh.
Ada dua hal berbeda yang sering tertukar:

| Yang dibatalkan | Tombol | Siapa | Syarat |
|---|---|---|---|
| **Antrean di BPJS** | Daftar Rawat Jalan → tombol merah **Batal (Task 99)** | Admin, Manager | Pasien **belum masuk poli** (TaskId4/TaskId5 belum tercatat). Hanya melapor ke BPJS — status kunjungan di SIRUS **tidak berubah** |
| **Kunjungan di SIRUS** | **Administrasi** pasien → tab **Kasir** → **Batal Transaksi** (kotak kuning *"Batalkan transaksi RJ (status jadi Batal/F)"*) | Admin, Manager Umum, Supervisor Tu | Belum ada layanan apa pun: jasa, obat, lab, radiologi, operasi, lain-lain, atau pembayaran |

Untuk pasien BPJS yang benar-benar tidak jadi berobat, lakukan **keduanya**: Batal Task 99 (lapor ke BPJS) lalu
Batal Transaksi di kasir (status kunjungan menjadi **Batal**).

> ⚠️ Bila Batal Transaksi ditolak dengan pesan *"Sudah ada transaksi layanan / pembayaran"*, berarti pasien sudah
> mendapat layanan. Hapus dulu layanan yang keliru di Administrasi, atau hubungi kasir. Kunjungan yang **sudah Lunas**
> harus dibatalkan pembayarannya dulu.

Salah membatalkan? Di **Antrian Kasir RJ**, baris berstatus *Pasien Batal* punya tombol **Kembalikan ke Antrian**
(Admin & Manager). Tindakan ini tercatat di log. Kasir dan Administrasi dibahas di tutorial berikutnya.

---

## 7. Ringkas

```
 Pintu A — LOKET                              Pintu B — MOBILE JKN
 Pendaftaran Rawat Jalan                      Booking Rawat Jalan → Checkin
 Pasien · Dokter-Poli · Jenis Klaim                 │
 BPJS: Jenis Kunjungan + No Referensi               │
       Kelola SEP BPJS → Simpan SEP (draft)         │
 Simpan  ── antrean BPJS + SEP terbit ──┐           │
                                        ▼           ▼
                               Daftar Rawat Jalan (Status: Antrian)
                                        │
                                        ▼
                          Pelayanan Rawat Jalan → Bagian 2 (perawat)
```
