# Tutorial SIRUS — Bagian 17: Master Obat

> Untuk **apoteker penanggung jawab** dan **admin gudang farmasi** yang menyiapkan daftar obat & barang medis:
> satuan, kategori, supplier, harga beli/jual, stok awal, batas stok, dan kode **KFA** untuk SATUSEHAT.
> Isinya menentukan obat apa yang bisa diresepkan, berapa harganya di tagihan, dan apakah resep bisa dikirim ke SATUSEHAT.
>
> Sebelumnya: [Bagian 16 — Master Laboratorium](16-master-laboratorium.md). Apotek, gudang, dan kasir dibahas di
> tutorial berikutnya.

Menu **Master Apotek → Master Obat**. Daftar berkolom **No · Produk · Kode KFA · Satuan · Kategori · Supplier ·
Harga · Aksi**.

![Daftar Master Obat dengan filter Obat aktif belum KFA](img/mst-17-obat-daftar.jpg)

---

## 1. Sebelum mulai: data pendukung

Empat isian di form obat dipilih dari daftar yang **tidak punya layar master di SIRUS** — isinya disiapkan IT
saat instalasi ([Bagian 13 §4](13-urutan-master.md)):

| Daftar | Wajib? | Bila pilihan yang dibutuhkan tidak ada |
|---|---|---|
| **Satuan Obat (UOM)** | Wajib | Obat tidak bisa disimpan — minta IT menambah satuan |
| **Kategori Produk** | Wajib | Idem |
| **Grup Produk** | Opsional | Boleh dikosongkan |
| **Supplier / PBF** | Wajib | Pakai supplier utama yang sudah ada, atau minta IT menambah |

---

## 2. Menambah obat

Klik **Tambah Data Obat Baru**. Form berisi enam kotak bernomor.

![Form Tambah Data Obat — kotak 1 Informasi Dasar, 2 Relasi Master Data, 3 Harga](img/mst-17-obat-form.jpg)

### 2.1 Kotak 1 — Informasi Dasar

| Kolom | Isi | Dipakai untuk |
|---|---|---|
| **ID Produk \*** (maks. 10) | Kode unik obat | Kunci obat di semua transaksi; tidak bisa diubah setelah disimpan |
| **Nama Obat / Barang \*** (maks. 50) | Nama + kekuatan + sediaan, mis. PARACETAMOL 500 MG TAB | Muncul di pencarian resep, kasir, dan cetakan |
| **Kode Obat (internal)** | Opsional, maks. 10 | Bantu pencarian; tampil di samping ID Produk |
| **Nomor Urut Produk (otomatis)** | Tidak diisi | Diisi sistem |

> 💡 Tulis nama dengan pola yang sama untuk semua obat (nama generik/dagang, kekuatan, sediaan). Dokter mencari
> obat dengan mengetik sebagian nama — pola yang konsisten memudahkan pencarian dan mencegah salah pilih.

### 2.2 Kotak 2 — Relasi Master Data

| Kolom | Isi | Catatan |
|---|---|---|
| **Satuan Obat (UOM) \*** | Tablet, Botol, Ampul, … | Satuan jual & stok. Harga dan stok dihitung per satuan ini |
| **Kategori Produk \*** | Obat, alkes, BHP, … | Menentukan obat ikut dihitung cakupan KFA atau tidak (alkes dkk. tidak) |
| **Grup Produk** | Opsional | Hanya untuk tampilan daftar |
| **Supplier / PBF \*** | Pemasok utama | — |

### 2.3 Kotak 3 — Harga

| Kolom | Isi | Dipakai untuk |
|---|---|---|
| **Harga Beli per Satuan \*** | Harga dari supplier | Dasar HPP |
| **Harga Jual per Satuan \*** | Harga ke pasien | Ditagihkan saat obat masuk resep/administrasi |

Di bawahnya tampil **Selisih / Persentase**. Bila harga jual di bawah harga beli muncul peringatan merah *"Harga
jual lebih rendah dari harga beli."* — obat tetap bisa disimpan, tetapi rumah sakit rugi di setiap resep.

Hal yang perlu diketahui:

- Harga jual **disalin saat obat dimasukkan ke resep**. Mengubah harga hari ini tidak mengubah resep yang sudah ada.
- Harga beli bisa diperbarui dari penerimaan obat di gudang (petugas gudang diminta konfirmasi). Harga jual **tidak**
  ikut berubah otomatis — tinjau harga jual setelah harga beli naik.
- Satu harga jual untuk semua jenis klaim.

### 2.4 Kotak 4 & 5 — Stok

**Stok Gudang Utama** (Stok, Stok Warehouse, Stok Klinik) dan **Stok Per Unit** (Stok OK, UGD, Laborat, dan
ruangan lain) hanya bisa diisi saat **Tambah** — itulah **stok awal**. Setelah tersimpan, stok hanya bergerak lewat
transaksi (penerimaan, resep, transfer, opname); di mode Ubah kolom stok hanya tampil (*"Hanya tampilan: saat Ubah
Data Obat, stok tidak ikut disimpan…"*).

> ⚠️ Isi stok awal sesuai hitungan fisik pada hari mulai operasional. Kalau terlanjur salah, koreksinya lewat stock
> opname di gudang — bukan dengan mengedit master.

### 2.5 Limit Stok & Informasi Tambahan

| Kolom | Isi | Dipakai untuk |
|---|---|---|
| **Limit Stok Minimum Apotek** | Angka | Batas bawah stok apotek — Analisa Perputaran Obat |
| **Limit Stok Minimum Gudang** | Angka | Batas bawah stok gudang medis — Analisa Perputaran Obat |
| **Limit Stok Klinik** | Angka | Batas bawah stok klinik |
| **Satuan Takar Racikan** | Mis. Tablet, mg | Satuan bawaan saat obat dipakai di **racikan** e-resep |
| **Isi per Box** | Angka | Jumlah satuan dalam 1 box — Kartu Stock dan pembulatan order |

Kolom bertanda **(lama)** — *Qty Per Box (lama)*, *Nomor Cetak Stok Apotek/Gudang (lama)* — tidak dipakai, abaikan.

### 2.6 Kotak 6 — Status & Integrasi

| Kolom | Isi | Dipakai untuk |
|---|---|---|
| **Status Aktif \*** | Aktif / Tidak Aktif | Tidak Aktif = obat **hilang dari pilihan resep dan transaksi** |
| **Fornas \*** | Fornas / Non-Fornas | Penanda obat masuk Formularium Nasional |
| **Cari KFA dari Nama Obat** | Ketik nama obat, pilih hasil | Mencari langsung ke Kamus Farmasi dan Alkes (KFA) Kemenkes; mengisi dua kolom di bawahnya |
| **Kode KFA (SATUSEHAT)** | Terisi dari pencarian | Kode obat yang dikirim bersama resep |
| **Nama KFA (SATUSEHAT)** | Terisi dari pencarian | Nama resmi KFA untuk kode tersebut |
| Tombol **Cek Kode KFA** | — | Memeriksa kode dan menampilkan zat aktif, sediaan, pabrik |

Klik **Simpan** → *"Data obat berhasil disimpan."*

---

## 3. Mengisi kode KFA

Obat **tanpa KFA dilewati** saat resep dikirim ke SATUSEHAT. Kerjakan bertahap:

1. Di daftar, pilih filter **Obat aktif belum KFA**.
2. Buka obat (edit) → kotak 6 → **Cari KFA dari Nama Obat** → ketik nama generik + kekuatan.
3. Pilih hasil yang **zat aktif, kekuatan, dan sediaannya sama**. Kode dan Nama KFA terisi.
4. Klik **Cek Kode KFA** dan baca hasilnya, lalu **Simpan**.

![Kotak Status & Integrasi setelah Cek Kode KFA](img/mst-17-obat-kfa.jpg)

| Hasil cek | Tindakan |
|---|---|
| Kode dikenal + nama, zat aktif, sediaan, pabrik | Pastikan produknya sama; kode yang salah tetap terkirim sebagai obat lain |
| *"Produk ini sudah tidak dipakai di KFA…"* | Pilih produk KFA lain yang masih aktif |
| *"Kode … tidak dikenal KFA, resep obat ini akan ditolak saat kirim."* | Cari ulang lewat **Cari KFA** |
| *"Server KFA tidak merespons."* | Coba lagi nanti |

> 💡 Mulai dari obat yang paling sering diresepkan. Kemajuan cakupan bisa dipantau di **Mapping SATUSEHAT**
> (baris **Obat — KFA**, dengan persen obat aktif dan persen baris resep yang sudah berkode).

---

## 4. Mengubah & menonaktifkan

- Ubah lewat tombol edit di baris. **ID Produk** dan stok tidak bisa diubah dari sini.
- Obat yang tidak dijual lagi: ubah **Status Aktif** menjadi Tidak Aktif. Jangan dihapus — riwayat resep dan stok
  tetap menunjuk ke obat itu (*"Obat tidak bisa dihapus karena masih dipakai di data lain."*).

---

## 5. Master apotek pelengkap

Diisi setelah Master Obat, oleh apoteker:

| Menu | Isi | Dipakai untuk |
|---|---|---|
| Master Apotek → **Master Obat Kronis** | **Product ID**, **Nama Obat**, **Nama BPJS (Obat Kronis BPJS)**, **Max Qty (per resep)**, **Tarif Klaim** | Menandai obat kronis BPJS (batas jumlah per resep & tarif klaim) pada obat pasien BPJS |
| Master Apotek → **Master Catatan Khusus Signa** | Teks catatan aturan pakai | Pilihan catatan di e-resep RJ/UGD/RI |
| Master Apotek → **Master Interaksi Obat** | Kelompok interaksi + produk anggotanya | Daftar acuan interaksi antar obat |
| Master Pelayanan → **Master Automatic Stop Order** | Golongan obat, batas hari, pemetaan obat ke golongan | Order obat rawat inap berhenti otomatis setelah batas hari |
| Master Pelayanan → **Master Lokasi Stok** | **Kode Lokasi**, **Nama Lokasi** | Transfer stok antar gudang/apotek/ruangan |

Obat juga dipakai master lain: **reagen** di item laboratorium ([Bagian 16 §3.3](16-master-laboratorium.md)) dan
**paket obat** di jasa medis/jasa dokter ([Bagian 18](18-master-jasa-tindakan.md)). Isi Master Obat lebih dulu.

---

## 6. Ceklis singkat

- [ ] Satuan, kategori, dan supplier yang dibutuhkan sudah tersedia
- [ ] Setiap obat aktif: **Harga Jual ≥ Harga Beli**
- [ ] **Stok awal** diisi sesuai hitungan fisik pada hari mulai operasional
- [ ] **Satuan Takar Racikan** terisi untuk obat yang sering diracik
- [ ] **Limit stok** terisi untuk obat fast moving
- [ ] **KFA** terisi & dicek untuk obat yang sering diresepkan
- [ ] Obat yang tidak dijual lagi berstatus **Tidak Aktif**
- [ ] Uji: buat e-resep, pastikan obat muncul dengan harga yang benar

Lanjut: [Bagian 18 — Master Jasa Medis & Tindakan](18-master-jasa-tindakan.md).
