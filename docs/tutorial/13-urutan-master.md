# Tutorial SIRUS — Bagian 13: Urutan Mengisi Master

> Untuk **admin, manajer, dan supervisor** yang menyiapkan SIRUS sebelum rumah sakit mulai melayani pasien
> (atau saat membuka layanan baru). Bagian 0–12 membahas pelayanan; bagian 13–19 membahas **data master** yang
> harus sudah ada supaya pelayanan itu berjalan.
>
> Gambaran umum SIRUS: [Bagian 0 — Cara Kerja SIRUS](00-cara-kerja-sirus.md). Ceklis akhir:
> [Bagian 19 — Ceklis Data Sebelum Operasional](19-ceklis-sebelum-operasional.md).

Master = data dasar yang dipakai berulang-ulang oleh transaksi: daftar poli, dokter, kamar, tarif, item lab, obat.
Transaksi **tidak mengetik ulang** data ini — pendaftaran memilih dokter dari master, kasir menagih tarif dari master,
SATUSEHAT mengirim kode dari master. Jadi kalau master salah atau kosong, kesalahannya ikut ke setiap kunjungan.

---

## 1. Kenapa urutannya penting

Banyak master saling bergantung. Contoh: dokter harus punya **poli**; kamar harus punya **kelas**; tarif visit dokter
diisi **per kelas**; jadwal dokter hanya bisa diterapkan bila **kode BPJS poli dan dokter** sudah terisi. Mengisi
dengan urutan yang salah tidak merusak apa pun, tetapi Anda akan bolak-balik membuka layar yang sama.

> ⚠️ **Tarif disalin saat transaksi terjadi.** Tarif poli disalin saat pendaftaran, tarif kamar saat masuk/pindah
> kamar, tarif lab & radiologi saat order, harga obat saat resep. Mengubah tarif di master **hanya berlaku untuk
> transaksi berikutnya** — kunjungan yang sudah berjalan tidak ikut berubah. Karena itu tarif harus benar
> **sebelum** pasien pertama didaftar.

---

## 2. Urutan pengisian

Semua menu master ada di sidebar kelompok **Master Pelayanan**, **Master Laboratorium**, **Master Apotek**, dan
**Master Akuntansi**; akun & hak akses di kelompok **Sistem**. Kolom *Cara* menunjukkan apakah master itu cukup
dibaca di bagian ini (**sederhana**) atau punya bagian tutorial sendiri (**rinci**).

| # | Master | Menu | Diisi oleh | Cara |
|---|---|---|---|---|
| 0 | Data referensi bawaan (wilayah, jenis klaim, cara masuk UGD, satuan obat, dll.) | — (tidak ada layar) | IT | §4 |
| 1 | Identitas rumah sakit | Master Pelayanan → **Master Identitas RS** | Admin | sederhana §3.1 |
| 2 | Agama | Master Pelayanan → **Master Agama** | Admin | sederhana §3.2 |
| 3 | Poli | Master Pelayanan → **Master Poli** | Admin / IT | rinci → [Bagian 14](14-master-dokter-poli.md) |
| 4 | Dokter + tarif poli/UGD + visit/konsul | Master Pelayanan → **Master Dokter** | Admin / manajer | rinci → [Bagian 14](14-master-dokter-poli.md) |
| 5 | Jadwal praktik dokter | Master Pelayanan → **Pemetaan Jadwal Dokter** | Admin / rekam medis | rinci → [Bagian 14](14-master-dokter-poli.md) |
| 6 | Kelas rawat | Master Pelayanan → **Master Kelas Rawat** | Admin | rinci → [Bagian 15](15-master-kamar.md) |
| 7 | Bangsal, kamar, bed + tarif kamar | Master Pelayanan → **Master Kamar** | Admin | rinci → [Bagian 15](15-master-kamar.md) |
| 8 | Jasa medis, jasa dokter, lain-lain | Master Pelayanan → **Master Jasa Medis**, **Master Jasa Dokter**, **Master Lain-lain** | Admin / manajer | rinci → [Bagian 18](18-master-jasa-tindakan.md) |
| 9 | Item laboratorium + nilai rujukan + tarif | Master Laboratorium → **Master Laboratorium** (+ **Master LOINC**) | Supervisor penunjang / lab | rinci → [Bagian 16](16-master-laboratorium.md) |
| 10 | Tindakan radiologi + tarif | Master Pelayanan → **Master Radiologi** | Supervisor penunjang | rinci → [Bagian 18](18-master-jasa-tindakan.md) |
| 11 | Obat & barang + harga + KFA | Master Apotek → **Master Obat** | Apoteker / admin | rinci → [Bagian 17](17-master-obat.md) |
| 12 | Obat kronis, catatan signa, interaksi obat, Automatic Stop Order | Master Apotek / Master Pelayanan | Apoteker | sederhana §3.6 |
| 13 | Lokasi stok | Master Pelayanan → **Master Lokasi Stok** | Admin gudang | sederhana §3.7 |
| 14 | Karyawan (login) & karyawan HR (crew OK) | Master Pelayanan → **Master Karyawan**, **Master Karyawan HR** | Admin | sederhana §3.8 |
| 15 | Diagnosa ICD-10, diagnosis keperawatan, SNOMED, EWS | Master Pelayanan / Master Laboratorium | Admin / komite | sederhana §3.9 |
| 16 | Pemeriksaan cakupan SATUSEHAT | Master Pelayanan → **Mapping SATUSEHAT** | Admin, apoteker, lab, radiologi, rekam medis | sederhana §3.10 |
| 17 | Akun petugas & hak akses | Sistem → **User Control**, **Role Control** | Admin | sederhana §3.11 |
| 18 | Akun keuangan (COA, konfigurasi akun transaksi) | Master Akuntansi | Keuangan | tutorial berikutnya |

> 💡 Menu master hanya tampil untuk peran **admin, manager umum, manager medis, supervisor penunjang, supervisor tu**
> (bawaan). Pengecualian: **Pemetaan Jadwal Dokter** juga untuk rekam medis, **Master Interaksi Obat** juga untuk
> apoteker, **Mapping SATUSEHAT** untuk admin/apoteker/lab/radiologi/rekam medis. Atur di **Role Control**.

---

## 3. Master sederhana

Master di bawah ini berpola sama: tombol **Tambah Data … Baru** → isi form → **Simpan**; ubah lewat tombol edit
di baris; hapus ditolak bila data sudah dipakai transaksi (*"… tidak bisa dihapus karena masih dipakai di data
lain."*) — untuk data lama, **nonaktifkan** saja.

### 3.1 Master Identitas RS
Satu halaman, bukan daftar. Blok **Identitas & Kop Cetakan**: **Nama Rumah Sakit** (wajib), Kota, Alamat, Telepon 1–2,
Fax, Nama Direktur — semuanya tampil di kop kwitansi, resep, surat, dan hasil penunjang. Blok **Setelan Transaksi**
berisi **PPN (%)** dan setelan harga pokok penerimaan obat (dipakai gudang). Blok *Setelan Warisan Oracle Dev 6i*
terkunci, tidak perlu diubah.

### 3.2 Master Agama
**ID Agama** + **Nama Agama**. Isinya harus sama dengan pilihan di form pasien (1 Islam, 2 Kristen (Protestan),
3 Katolik, 4 Hindu, 5 Budha, 6 Konghucu, 7 Penghayat, 8 Lain-lain).

> ⚠️ Jangan menghapus atau mengganti nomor agama yang sudah dipakai pasien. Data pasien dibaca dengan
> mencocokkan nomor agama, pendidikan, pekerjaan, dan wilayah — bila nomornya hilang dari master, data pasien
> itu **tidak bisa dibuka**.

### 3.3 Master Kelas Rawat
**ID Kelas** + **Nama Kelas** (maks. 20 huruf). Dibahas bersama kamar di [Bagian 15](15-master-kamar.md) karena kelas
menjadi dasar tarif per kelas di dokter, jasa medis, dan jasa dokter.

### 3.4 Master Lain-lain
Biaya di luar tindakan: administrasi, ambulans, dan sejenisnya. **ID Lain-lain**, **Status Aktif**, **Nama Lain-lain**,
**Harga**. Dipilih petugas di tab **Lain-Lain** pada layar Administrasi RJ/UGD/RI; hanya yang **Aktif** muncul.
Detail di [Bagian 18 §5](18-master-jasa-tindakan.md).

### 3.5 Master LOINC & Master SNOMED CT
Kamus kode untuk SATUSEHAT. Biasanya **tidak perlu diisi manual**: saat petugas mencari kode di kotak LOINC/SNOMED
dan hasil lokal sedikit, SIRUS mencari ke server kode internasional lalu menyimpannya di sini. Master ini dibuka
untuk memeriksa atau membetulkan nama (**Kode LOINC**, **Display**, **Nama Indonesia**, **Komponen**, **Kelas LOINC**).

### 3.6 Master obat pelengkap (apoteker)
- **Master Obat Kronis** — daftar obat kronis BPJS: **Product ID**, **Nama BPJS**, **Max Qty (per resep)**,
  **Tarif Klaim**. Dipakai menandai obat kronis BPJS pada resep pasien BPJS.
- **Master Catatan Khusus Signa** — pilihan catatan aturan pakai di e-resep RJ/UGD/RI.
- **Master Interaksi Obat** — kelompok obat yang saling berinteraksi beserta produk anggotanya.
- **Master Automatic Stop Order** — golongan obat dan batas hari sebelum order obat berhenti otomatis di rawat inap.

### 3.7 Master Lokasi Stok
**Kode Lokasi** + **Nama Lokasi** (gudang, apotek, ruangan, klinik). Dipakai transfer stok obat & barang
antar lokasi. Isi sebelum gudang mulai mentransfer.

### 3.8 Master Karyawan & Master Karyawan HR
- **Master Karyawan** — **NIK / Emp ID**, **Nama Karyawan**, Alamat, Phone. Emp ID ini dipilih di akun user
  (**User Control**) dan tercatat pada setiap transaksi yang dibuat user itu; juga dipakai coder iDRG.
- **Master Karyawan HR** — data kepegawaian (unit kerja, jabatan, pendidikan) dan penanda **Petugas OK**. Hanya
  karyawan bertanda Petugas OK yang bisa dipilih sebagai crew Kamar Operasi ([Bagian 11](11-kamar-operasi.md)).

### 3.9 Master klinis bawaan
**Master Diagnosa** (ICD-10), **Master Diagnosis Keperawatan** (SDKI/SLKI/SIKI), dan **Master EWS** (parameter &
skor Early Warning System) sudah terisi saat instalasi. Tugas admin hanya memeriksa: kode yang dipakai rumah sakit
ada, dan EWS disetujui komite keperawatan sebelum dipakai.

### 3.10 Mapping SATUSEHAT
Bukan tempat mengisi, tetapi **papan periksa**: satu baris per jenis master (Obat–KFA, Item Laboratorium–LOINC,
Tindakan Radiologi–LOINC, Dokter–IHS, Poli–Location, Kamar Rawat Inap–Location, Pasien–IHS) dengan persen cakupan
dan tautan langsung ke master yang masih kosong. Pakai halaman ini untuk memantau kemajuan pengisian kode.

### 3.11 User Control & Role Control
- **Role Control** — centang menu dan tombol yang boleh dibuka tiap peran. Kerjakan sekali, lalu sesuaikan bila
  ada keluhan "menu tidak muncul".
- **User Control** — satu akun per petugas: **Kode User** (untuk **dokter wajib sama persis dengan ID Dokter** di
  Master Dokter), **Nama User**, **Email**, **Karyawan (EMP ID)**, **SIP** (khusus dokter), **Profesi Klinis**
  (untuk akun multi-peran), **Status Akun**, password, dan **Gambar Tanda Tangan**. Kasir perlu akses kas lewat
  tombol **Kelola Kas** (aktif setelah EMP ID terisi).

> 💡 Petugas yang berhenti: ubah **Status Akun** menjadi nonaktif, jangan hapus akunnya — jejak tanda tangan dan
> log perubahan tetap menunjuk ke akun itu.

---

## 4. Data referensi tanpa layar (urusan IT)

Beberapa daftar dipakai SIRUS tetapi **tidak punya layar master**. Isinya disiapkan IT langsung di database saat
instalasi. Petugas cukup tahu bahwa data ini ada dan melapor bila pilihannya kurang.

| Data | Muncul di | Akibat bila kurang |
|---|---|---|
| Wilayah (provinsi, kabupaten, kecamatan, desa) | Alamat pasien | Desa tidak ditemukan saat mendaftar pasien |
| Pendidikan & pekerjaan | Form pasien, Master Karyawan HR | Data pasien tidak bisa dibuka bila nomornya hilang |
| Jenis klaim (UMUM, BPJS, Jasa Raharja, Asuransi Lain, Kronis) | Pendaftaran RJ/UGD/RI | Pendaftaran ditolak; tarif BPJS/Umum salah pilih |
| Cara masuk UGD | Pendaftaran UGD | Pilihan cara masuk kosong |
| Satuan, kategori, grup produk & supplier | Master Obat | Obat baru tidak bisa disimpan (Satuan, Kategori, Supplier wajib) |
| Jasa Karyawan (paket tindakan karyawan) | Tab **Jasa Karyawan** di Administrasi RJ/UGD | Tindakan tidak bisa dipilih — lihat [Bagian 18 §4](18-master-jasa-tindakan.md) |
| Parameter biaya admin (Admin OB, admin rawat inap, admin usia) | Pendaftaran RJ/UGD, admisi RI | Biaya admin 0 atau salah |
| Shift | Pendaftaran, jadwal dokter | Pilihan shift kosong |

> ⚠️ Mintalah IT mencocokkan daftar di atas dengan kebutuhan rumah sakit **sebelum** uji coba, karena perubahan
> tidak bisa dilakukan dari layar.

---

## 5. Setelah master terisi

1. Kerjakan [Bagian 19 — Ceklis Data Sebelum Operasional](19-ceklis-sebelum-operasional.md) dari atas ke bawah.
2. Buka **Mapping SATUSEHAT**: semua baris sebaiknya hijau (≥ 90%) sebelum kiriman SATUSEHAT dinyalakan.
3. Uji satu kunjungan lengkap per jalur (RJ, UGD, RI): daftar → EMR → order lab & radiologi → resep → administrasi.
   Periksa di layar **Administrasi** bahwa setiap pos biaya muncul dengan angka yang benar.

Lanjut: [Bagian 14 — Master Dokter & Poli](14-master-dokter-poli.md).
