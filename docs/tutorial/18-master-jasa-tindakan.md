# Tutorial SIRUS — Bagian 18: Master Jasa Medis & Tindakan

> Untuk **manajer / admin tarif** yang menyiapkan daftar tindakan dan tarifnya: jasa dokter, jasa medis (tindakan
> paramedis), biaya lain-lain, tindakan radiologi, dan tindakan kamar operasi. Isinya menentukan pilihan dan
> harga yang muncul saat petugas mengisi layar **Administrasi** RJ/UGD/RI.
>
> Sebelumnya: [Bagian 17 — Master Obat](17-master-obat.md). Tarif dokter (poli, UGD, visit, konsul) ada di
> [Bagian 14](14-master-dokter-poli.md); tarif kamar di [Bagian 15](15-master-kamar.md); tarif lab di
> [Bagian 16](16-master-laboratorium.md).

---

## 1. Peta pos biaya → master

Layar **Administrasi** pasien punya tab **Jasa Karyawan · Jasa Dokter · Jasa Medis · Obat · Laboratorium · Radiologi ·
Tindakan Operasi · Lain-Lain** (rawat inap ditambah Visit, Konsul, kamar). Tiap pos mengambil tarif dari master berikut:

| Pos di Administrasi | Master | Tarif yang dipakai |
|---|---|---|
| RS Admin, Uang Periksa | Master Dokter | Tarif poli/UGD per jenis klaim — [Bagian 14 §3.1](14-master-dokter-poli.md) |
| Admin OB, admin rawat inap | Parameter rumah sakit (tanpa layar) | [Bagian 13 §4](13-urutan-master.md) |
| **Jasa Karyawan** | Tanpa layar master | Umum / BPJS — §4 |
| **Jasa Dokter** | **Master Jasa Dokter** | RJ/UGD: Tarif Umum/BPJS · RI: tarif per kelas kamar |
| **Jasa Medis** | **Master Jasa Medis** | RJ/UGD: Tarif Umum/BPJS · RI: tarif per kelas kamar |
| **Lain-Lain** | **Master Lain-lain** | Satu harga |
| **Radiologi** | **Master Radiologi** | Satu harga, disalin saat order |
| **Tindakan Operasi** | **Master Jasa Dokter** + tarif baku kamar operasi | §7 |
| Visit, Konsul (RI) | Master Dokter | Per kelas kamar — [Bagian 14 §3.2](14-master-dokter-poli.md) |
| Kamar, perawatan, pelayanan umum (RI) | Master Kamar | Per hari — [Bagian 15 §3](15-master-kamar.md) |

Aturan umum untuk semua pos:

- Harga **terisi otomatis** saat petugas memilih tindakan, dan **masih bisa diketik ulang** sebelum ditambahkan.
- Jenis klaim **BPJS** memakai kolom **Tarif BPJS**. Di rawat inap, Tarif BPJS yang 0 jatuh ke tarif umum; di RJ/UGD
  Tarif BPJS yang 0 bisa terisi Rp 0 — **isi Tarif Umum dan Tarif BPJS dua-duanya**.
- Tarif disalin ke kunjungan saat ditambahkan — mengubah master tidak mengubah tagihan yang sudah ada.

---

## 2. Master Jasa Medis

Jasa medis = tindakan yang dikerjakan **perawat/bidan/paramedis**: pasang infus, rawat luka, nebulizer, EKG, dan
sejenisnya. Menu **Master Pelayanan → Master Jasa Medis**.

![Form Tambah Jasa Medis dengan Paket Lain-Lain dan Paket Obat](img/mst-18-jasa-medis-form.jpg)

Klik **Tambah Jasa Medis**:

| Kolom | Isi | Dipakai untuk |
|---|---|---|
| **Kode** (wajib, maks. 10) | Kode unik tindakan | Kunci tindakan; tidak bisa diubah |
| **Nama Jasa Medis** (wajib, maks. 100) | Mis. PASANG INFUS | Tampil di Administrasi & kwitansi |
| **Status Aktif** | Aktif / Tidak Aktif | Penanda tindakan yang masih dipakai |
| **Tarif Umum** (wajib) | Rupiah | Pasien selain BPJS, dan tarif dasar per kelas |
| **Tarif BPJS** | Rupiah | Pasien BPJS |

### 2.1 Paket Lain-Lain dan Paket Obat

Dua kotak di bawah form membuat tindakan menjadi **paket**: saat tindakan dipilih di transaksi, item paket
**ikut ditambahkan otomatis**.

| Kotak | Cara | Contoh |
|---|---|---|
| **Paket Lain-Lain (auto-tambah saat jasa medis dipilih di transaksi)** | **Tambah Item Lain-Lain** → cari item dari Master Lain-lain → **Harga** | Pasang infus + biaya set infus |
| **Paket Obat (auto-tambah saat jasa medis dipilih di transaksi)** | **Tambah Item Obat** → cari produk → **Harga Jual**, **Qty** | Rawat luka + kasa 2, NaCl 1 |

Item paket ikut terhapus bila tindakannya dihapus dari kunjungan.

> 💡 Isi **Master Obat** dan **Master Lain-lain** lebih dulu, karena paket memilih dari keduanya.

### 2.2 Tarif per Kelas Rawat (rawat inap)

Klik **baris** jasa medis di daftar → panel kanan **Tarif per Kelas Rawat** terbuka, satu baris per kelas dengan
kolom **Umum** dan **BPJS**.

![Panel Tarif per Kelas Rawat pada Master Jasa Medis](img/mst-18-jasa-tarif-kelas.jpg)

- Saat panel pertama dibuka, kelas yang belum punya tarif **terisi otomatis** dari Tarif Umum/BPJS. Tinggal ubah
  kelas yang tarifnya berbeda (mis. VIP lebih mahal).
- **Tarif 0 = ikut tarif dasar** (Tarif Umum/BPJS di form).
- Tombol **Copy** menyalin tarif satu baris ke semua kelas; **Simpan Tarif** menyimpan semuanya.

Di rawat inap, harga terpilih otomatis menurut **kelas kamar pasien saat ini** dan jenis klaim. RJ dan UGD selalu
memakai Tarif Umum/BPJS di form.

---

## 3. Master Jasa Dokter

Jasa dokter = tindakan yang dikerjakan **dokter** di luar uang periksa/visit: tindakan poli, tindakan UGD, dan
**tindakan operasi**. Menu **Master Pelayanan → Master Jasa Dokter**. Formnya sama dengan Jasa Medis:

| Kolom | Isi |
|---|---|
| **Kode** (wajib, maks. 10) · **Nama Jasa Dokter** (wajib) · **Status Aktif** | Identitas tindakan |
| **Tarif Umum** (wajib) · **Tarif BPJS** | Tarif RJ/UGD dan tarif dasar per kelas |
| **Paket Lain-Lain** · **Paket Obat** | Item yang ikut otomatis (§2.1) |
| Panel **Tarif per Kelas Rawat** | Tarif rawat inap per kelas (§2.2) |

Bedanya di transaksi: di tab **Jasa Dokter**, petugas memilih **Dokter** lalu **Jasa Dokter**. Nama dokter ikut
tercatat, sehingga tindakan masuk **pendapatan dokter** tersebut di laporan jasa dokter.

> ⚠️ Daftar pilihan Jasa Medis dan Jasa Dokter di Administrasi saat ini menampilkan **semua** tindakan, termasuk yang
> berstatus Tidak Aktif. Tindakan yang sudah tidak berlaku sebaiknya juga diberi nama yang jelas (mis. diawali
> "JANGAN DIPAKAI") sampai penyaringan status tersedia.

---

## 4. Jasa Karyawan

Tab **Jasa Karyawan** di Administrasi RJ dan UGD memilih paket tindakan karyawan (tarif Umum/BPJS, bisa berisi paket
obat & lain-lain). Daftarnya **tidak punya layar master di SIRUS** — penambahan dan perubahan tarif dilakukan IT
langsung di database. Siapkan daftar tindakan & tarifnya dalam tabel (kode, nama, tarif umum, tarif BPJS, isi paket),
lalu serahkan ke IT sebelum operasional.

---

## 5. Master Lain-lain

Menu **Master Pelayanan → Master Lain-lain** → **Tambah Data Lain-lain Baru**:

| Kolom | Isi | Catatan |
|---|---|---|
| **ID Lain-lain** (wajib, angka) | Nomor unik | Tidak bisa diubah |
| **Status Aktif** | Aktif / Tidak Aktif | Hanya yang **Aktif** muncul di tab Lain-Lain |
| **Nama Lain-lain** (wajib) | Mis. AMBULANS DALAM KOTA, ADMINISTRASI SURAT | — |
| **Harga** (wajib) | Rupiah | Satu harga untuk semua jenis klaim dan kelas |

Item lain-lain juga dipakai sebagai isi **Paket Lain-Lain** di jasa medis/dokter/karyawan.

---

## 6. Master Radiologi

Menu **Master Pelayanan → Master Radiologi** → **Tambah Data Radiologis Baru**.

![Form Tambah Data Radiologis dengan Kode LOINC](img/mst-18-radiologi-form.jpg)

| Kolom | Isi | Dipakai untuk |
|---|---|---|
| **ID Radiologis** (wajib, angka) | Nomor unik | Kunci tindakan |
| **Status Aktif** | Aktif / Tidak Aktif | Penanda tindakan yang masih dikerjakan |
| **Nama Tindakan** (wajib) | Mis. FOTO THORAX PA, USG ABDOMEN | Daftar order dokter, hasil, cetakan |
| **Harga** (wajib) | Rupiah | Biaya radiologi — **langsung masuk tagihan saat order** dikirim |
| **Jasa Dokter (RAD JD)**, **Jasa Medis (RAD JM)** | Catatan pembagian jasa | Hanya informasi; tidak ditagihkan terpisah |
| **Kode LOINC (Satu Sehat)** + **Cek Kode LOINC** | Kode pemeriksaan radiologi | Permintaan radiologi yang dikirim ke SATUSEHAT |

Harga radiologi satu untuk semua jenis klaim dan jalur. Petugas radiologi masih bisa mengoreksi tarif per
pemeriksaan selama pasien belum pulang ([Bagian 5](05-radiologi.md)). Filter **Aktif belum LOINC** menampilkan
tindakan yang kodenya belum diisi.

> ⚠️ Daftar order radiologi di EMR saat ini menampilkan semua tindakan yang bernama, termasuk yang Tidak Aktif.

---

## 7. Tarif kamar operasi

Tagihan operasi ([Bagian 11](11-kamar-operasi.md)) tersusun dari tiga sumber:

| Bagian tagihan | Sumber | Diatur di |
|---|---|---|
| **Tindakan operasi** (membentuk pos Jasa Dokter Operator) | **Master Jasa Dokter** — RI per kelas kamar, RJ/UGD tarif dasar | §3 |
| **Bahan dan alat** | **Master Obat** (harga jual) | [Bagian 17](17-master-obat.md) |
| Jasa anestesi 50%, asisten & instrument 10% | Dihitung dari Jasa Dokter Operator | Rumus program |
| OM LOP 50 rb, Sewa OK 400 rb, Jasa Perawat/RR 100 rb, Sewa Alat 350 rb | **Tarif baku dalam program** | Tidak ada layar master — perubahan lewat IT |
| Crew operasi | **Master Karyawan HR** (penanda **Petugas OK**) dan Master Dokter | [Bagian 13 §3.8](13-urutan-master.md) |

Jadi untuk kamar operasi cukup siapkan: tindakan operasi di **Master Jasa Dokter** (dengan tarif per kelas),
bahan/alat di Master Obat, dan crew bertanda Petugas OK. Bila tarif baku rumah sakit berbeda dari angka di atas,
laporkan ke IT sebelum operasional; petugas OK tetap bisa mengubah angka per operasi.

---

## 8. Pesan yang sering muncul

| Pesan | Artinya / tindakan |
|---|---|
| *"Item lain-lain sudah ada di paket."* / *"Produk obat sudah ada di paket."* | Item paket tidak boleh dobel; ubah qty/harga saja |
| *"Jasa medis sudah dipakai di transaksi RJ/UGD/RI, tidak bisa dihapus."* | Ubah ke Tidak Aktif |
| *"Data radiologis sudah dipakai pada transaksi."* | Idem |
| *"Kode jasa medis sudah dipakai."* / *"ID Radiologis sudah digunakan, silakan pilih ID lain."* | Kode/ID kembar — pakai kode lain |

---

## 9. Ceklis singkat

- [ ] Semua tindakan perawat/bidan ada di **Master Jasa Medis** dengan Tarif Umum & BPJS
- [ ] Semua tindakan dokter (termasuk tindakan operasi) ada di **Master Jasa Dokter**
- [ ] Panel **Tarif per Kelas Rawat** diperiksa untuk tindakan yang tarifnya beda per kelas
- [ ] Paket obat/lain-lain hanya untuk tindakan yang memang selalu memakai bahan itu
- [ ] Daftar **Jasa Karyawan** sudah diserahkan & dimasukkan IT
- [ ] **Master Lain-lain**: ambulans, administrasi, dan biaya lain sesuai SK tarif; yang usang dinonaktifkan
- [ ] **Master Radiologi**: harga & LOINC terisi
- [ ] Tarif baku kamar operasi sudah dikonfirmasi dengan IT
- [ ] Uji: tambah satu jasa medis & jasa dokter di Administrasi pasien uji (Umum dan BPJS, RJ dan RI)

Lanjut: [Bagian 19 — Ceklis Data Sebelum Operasional](19-ceklis-sebelum-operasional.md).
