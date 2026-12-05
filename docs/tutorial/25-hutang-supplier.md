# Tutorial SIRUS — Bagian 25: Hutang Supplier & Uang Muka

> Untuk **TU / bagian keuangan** yang membayar hutang ke PBF dan supplier non-medis, menyetor uang muka (DP), dan
> **admin keuangan** yang mencocokkan saldo DP serta menutup buku hutang setiap awal tahun.
> Setiap pembayaran di sini mengurangi kas dan tercatat di jurnal — periksa baik-baik sebelum menekan **Ya, proses**.
>
> Sebelumnya: [Bagian 24 — Gudang & Stok](24-gudang-stok.md). Hutang lahir dari penerimaan barang di sana.

Siklusnya:

| # | Langkah | Menu | Akibat |
|---|---|---|---|
| 1 | Barang datang, dibayar sebagian / belum | **Gudang → Obat dari PBF** ([Bagian 24](24-gudang-stok.md)) | Nota berstatus **Hutang** |
| 2 | (Opsional) setor uang muka ke supplier | **Keuangan → Setor DP Supplier PBF** | Kas berkurang, **Saldo DP** supplier bertambah |
| 3 | Lunasi nota — dari kas atau dari Saldo DP | **Keuangan → Pembayaran Hutang PBF** | Nota menjadi **Lunas** (atau cicilan) |
| 4 | Cocokkan saldo DP dengan supplier | **Keuangan → Kartu DP Supplier** | Selisih dicatat sebagai opname |
| 5 | Awal tahun: saldo awal hutang & DP | **Keuangan → Tutup Buku Tahunan** → tab **Hutang & DP Supplier** | Saldo awal tahun berikutnya |

Untuk supplier non-medis, menunya **Pembayaran Hutang Non-Medis** dan **Setor DP Supplier Non-Medis** — cara kerjanya
sama persis; pesan aplikasi menyebut "Non-Medis" sebagai ganti "PBF".

---

## 1. Siapa boleh apa

| Menu | Melihat & memproses | Menghapus salah bayar / salah setor |
|---|---|---|
| Pembayaran Hutang PBF / Non-Medis | Admin, Manager Umum, Supervisor Tu, Tu | Admin, Manager Umum, Supervisor Tu |
| Setor DP Supplier PBF / Non-Medis | Admin, Manager Umum, Supervisor Tu, Tu | Admin, Manager Umum, Supervisor Tu |
| Kartu DP Supplier (lihat & opname) | Admin | — |
| Tutup Buku Tahunan | Admin | — |

Angka di atas adalah bawaan; admin bisa mengubahnya di **Role Control**. User juga harus sudah dipetakan ke karyawan —
bila belum: *"Profil pegawai Anda belum di-mapping (emp_id). Hubungi admin."*

---

## 2. Membayar hutang

Menu **Keuangan → Pembayaran Hutang PBF**.

### 2.1 Pilih supplier & nota

1. Kolom kiri **Cari Supplier** → ketik kode / nama / telp. Tampil ringkasan **Jumlah nota · Total tagihan · Sudah
   dibayar (titipan) · Saldo DP (uang muka) · Sisa hutang**.
2. Kanan: nota berstatus Hutang milik supplier itu, kolom **Pilih · No Nota · Tgl Beli · Jatuh Tempo · Keterangan ·
   Total · Titipan · Sisa**.
3. Nyalakan saklar **Pilih** pada nota yang akan dibayar. **Urutan klik = urutan bayar** — angka kecil di samping
   saklar. Saklar **Centang semua nota** memilih semua, urut tanggal beli.
4. Klik **Proses Pembayaran**.

![Halaman Pembayaran Hutang PBF — ringkasan supplier kiri, daftar nota dengan saklar Pilih dan angka urutan](img/htg-01-daftar-nota.jpg)

> 💡 Pilihan nota tersimpan di server. Kalau ditinggal lalu dibuka lagi (oleh siapa pun), centangnya masih ada —
> periksa ulang sebelum memproses.

Pesan yang mungkin muncul: *"Pilih supplier terlebih dahulu."*, *"Tidak ada hutang untuk supplier ini."*,
*"Centang minimal 1 nota yang akan dibayar."*

### 2.2 Jendela Proses Pembayaran

Kiri **Data Pembayaran**, kanan daftar nota terpilih (klik baris = riwayat pembayaran nota itu).

| Isian | Isi | Catatan |
|---|---|---|
| **Tanggal Pembayaran \*** | `dd/mm/yyyy hh:mm:ss`, tombol sekarang | Tanggal kas keluar |
| **Shift \*** | Otomatis dari jam tanggal | Saldo kas per shift membaca isian ini |
| **Sumber Dana \*** | **Kas / Transfer** atau **Saldo DP Rp …** | Saldo DP hanya bisa dipilih bila saldonya ada |
| **Akun Kas (sumber dana)** | Akun kas/bank | Wajib bila Kas / Transfer — *"Akun pengeluaran wajib dipilih."* |
| **Nominal Bayar (Rp) \*** | Terisi total sisa (atau saldo DP bila lebih kecil) | Boleh lebih kecil = angsuran |
| **Keterangan (opsional)** | Mis. no. bukti transfer | Ikut di keterangan kas keluar |

Nominal di atas sisa langsung merah *"Melebihi total sisa hutang Rp …"*; dengan Saldo DP, di atas saldo *"Melebihi
saldo DP Rp …"*.

![Jendela Proses Pembayaran Hutang PBF — Sumber Dana Kas/Saldo DP, akun kas, nominal](img/htg-02-proses-bayar.jpg)

Klik **Proses Pembayaran** (di jendela) → dialog **Konfirmasi Pembayaran Hutang** menampilkan alokasi per nota sesuai urutan klik: nominal
per nota dan **LUNAS** atau *"sisa Rp …"*. Bila semua tertutup: *"Seluruh nota terpilih akan LUNAS dan hilang dari
daftar hutang. Pastikan nominalnya benar."* → **Ya, proses**.

Berhasil: *"Pembayaran Rp … berhasil. 2 nota lunas, 1 nota cicilan."* Halaman kembali kosong; cari supplier lagi bila
masih ada cicilan.

![Dialog Konfirmasi Pembayaran Hutang dengan alokasi per nota](img/htg-03-konfirmasi-bayar.jpg)

### 2.3 Bagaimana nominal dibagi

Nominal dialokasikan ke nota sesuai **urutan klik**: nota urutan 1 dilunasi penuh dulu, sisa uang ke nota urutan 2, dan
seterusnya. Nota terakhir yang tidak tertutup penuh menjadi **cicilan** (tetap Hutang, kolom Titipan bertambah).

Contoh: nota A sisa 3 jt (urutan 1), nota B sisa 5 jt (urutan 2), bayar 6 jt → A **LUNAS** 3 jt, B dibayar 3 jt
dengan sisa 2 jt.

### 2.4 Efek ke kas & jurnal

| Sumber dana | Kas | Hutang supplier | Saldo DP | Jurnal |
|---|---|---|---|---|
| **Kas / Transfer** | Berkurang (akun & shift terpilih) | Berkurang | Tetap | **BAYAR PBF**: hutang supplier (D) ↔ kas (K) |
| **Saldo DP** | **Tetap** | Berkurang | Berkurang | **BAYAR PBF TOPUP**: hutang supplier (D) ↔ pembayaran di muka PBF (K) |

Satu proses = satu kas keluar, walaupun menutup beberapa nota. Kas dan Saldo DP **tidak bisa dicampur** dalam satu
proses: bila Saldo DP kurang, bayar dari DP dulu, lalu sisanya diproses lagi dengan Kas.

---

## 3. Uang muka (DP) ke supplier

Menu **Keuangan → Setor DP Supplier PBF** (judul layar *Topup Supplier PBF*).

Sebelum supplier dipilih, kanan menampilkan **Rekap Saldo DP per tahun**: **Supplier · Transaksi Terakhir · Saldo Awal
{tahun} · Disetor · Terpakai · Opname · Saldo Akhir**. Saklar **Tampilkan saldo 0** memperlihatkan supplier yang
saldonya sudah habis. Klik baris untuk membuka supplier.

![Rekap Saldo DP per tahun sebelum supplier dipilih](img/htg-04-rekap-dp.jpg)

Menyetor DP:

1. **Cari Supplier** (atau klik baris rekap).
2. Kotak **Setor DP**: **Tanggal \***, **Shift \***, **Akun Kas (sumber dana)** \*, **Nominal Setor (Rp)** \*,
   **Keterangan (opsional)** (mis. *DP order obat batch 2026-05*).
3. **Simpan Setoran** → dialog **Konfirmasi Setor DP** (supplier, nominal, akun kas · shift, tanggal, **Saldo DP
   sesudahnya**) → **Ya, simpan**: *"Topup Rp … tersimpan untuk …"*.

Kanan berganti menjadi riwayat supplier itu: **Tanggal · Jenis · Keterangan · Akun · Nominal · Aksi** dengan jenis
**Setor**, **Dipakai**, **Opname**, dan **Saldo Awal**.

![Form Setor DP dan riwayat DP satu supplier](img/htg-05-setor-dp.jpg)

| Efek | Keterangan |
|---|---|
| Kas | Berkurang pada akun & shift terpilih |
| Saldo DP | Bertambah — belum terikat ke nota mana pun |
| Jurnal | **BAYAR DIMUKA PBF**: pembayaran di muka PBF (D) ↔ kas (K) |
| Pemakaian | Di **Pembayaran Hutang PBF** → Sumber Dana **Saldo DP** (§2.2) |

**Saldo DP = saldo awal tahun (tutup buku) + disetor − terpakai ± opname.** Angka yang sama dipakai di semua layar.

> 💡 Kas keluar setoran DP non-medis dan PBF dicatat ke akun pembayaran di muka yang sama di jurnal, tetapi saldo DP
> per supplier tetap dipisah per menu (PBF / Non-Medis).

---

## 4. Salah bayar & salah setor

### 4.1 Hapus salah bayar hutang

Daftar nota punya dua tab:

| Tab | Isi |
|---|---|
| **Belum Lunas (N)** | Nota Hutang supplier itu. Nota yang sudah pernah dicicil punya tombol **Riwayat** |
| **Lunas · tahun (N)** | Nota yang lunas oleh pembayaran **tahun berjalan**, masing-masing dengan tombol **Riwayat** |

Tombol **Riwayat** membuka jendela riwayat nota itu: **Tanggal · Akun Kas · Petugas · Nominal · Aksi**. Riwayat yang
sama juga tampil bila baris nota diklik di jendela **Proses Pembayaran** (§2.2). Tombol hapus muncul pada pembayaran
yang boleh dihapus:

- hanya pembayaran **tahun berjalan** dan oleh role yang berhak (§1);
- **bukan** angsuran awal (bertanda *awal*) — itu dibatalkan lewat **Batalkan Transaksi** penerimaan
  ([Bagian 24 §3](24-gudang-stok.md)).

Konfirmasi menyebut nomor, tanggal, shift, akun, dan nota lain yang ikut dibayar di transaksi itu. Satu pembayaran
**dihapus utuh**: semua nota yang ditutupnya kembali menjadi Hutang.

| Sumber dana yang dihapus | Akibat |
|---|---|
| Kas | *"PERHATIAN: saldo kas pada tanggal & shift tersebut ikut BERUBAH MUNDUR…"* |
| Saldo DP | *"Saldo DP supplier kembali sebesar nilainya."* |

Berhasil: *"Pembayaran Rp … (… nota) dihapus. …"*. Data lama yang pasangannya tidak bisa dipastikan ditolak:
*"Pasangan pembayaran per nota tidak bisa dipastikan (data lama) — tidak dihapus. Hubungi admin."*

![Tab Lunas di Pembayaran Hutang PBF dan jendela Riwayat satu nota dengan tombol hapus salah bayar](img/htg-06-hapus-bayar.jpg)

**Pembayaran yang notanya sudah Lunas** dicari di tab **Lunas**, bukan di jendela Proses Pembayaran (jendela itu
hanya memuat nota Hutang yang dicentang). Aturannya sama seperti di atas. Menu **Pembayaran Hutang Non-Medis**
bekerja persis sama.

> ⚠️ Menghapus pembayaran kas yang sudah masuk laporan kas harian mengubah saldo kas mundur. Lakukan hanya bila uangnya
> memang tidak jadi dibayarkan ke supplier, dan beri tahu kasir/TU yang menutup kas hari itu.

### 4.2 Hapus salah setor DP

Di riwayat **Setor DP Supplier**, baris **Setor** tahun berjalan punya tombol hapus (*"Hapus Setoran (salah
setor)"*). Ditolak bila DP-nya sudah terpakai:

> *"Tidak bisa dihapus — saldo DP tinggal Rp …, sebagian setoran ini sudah dipakai melunasi hutang. Hapus dulu
> pelunasannya di menu Pembayaran Hutang PBF."*

Urutan koreksinya: hapus pelunasan yang memakai DP (§4.1) → baru hapus setoran. Baris **Dipakai** dan **Opname** tidak
bisa dihapus dari layar ini.

### 4.3 Urutan bila penerimaan juga salah

1. Hapus pelunasan dari **Pembayaran Hutang** (§4.1).
2. Bila pelunasan itu memakai DP dan setorannya juga salah, hapus setoran (§4.2).
3. **Batalkan Transaksi** penerimaan di Gudang ([Bagian 24 §3](24-gudang-stok.md)) — angsuran awal ikut terhapus.

---

## 5. Kartu DP Supplier (opname saldo DP)

Menu **Keuangan → Kartu DP Supplier** (khusus admin).

1. Pilih **Tahun**, **Jenis** (**PBF (Obat)** / **Non-Medis**), **Cari supplier**; saklar **Tampilkan saldo 0**.
2. Kiri: daftar **Supplier · Awal · Akhir**. Klik supplier.
3. Kanan: kartu saldo awal 1 Jan + mutasi **Tanggal · Status · Keterangan · Masuk · Keluar · Saldo** (**Setor DP** masuk,
   **Dipakai** keluar, **Opname** masuk/keluar).

![Kartu DP Supplier — daftar supplier dan kartu mutasi saldo berjalan](img/htg-07-kartu-dp.jpg)

**Opname Saldo DP** (tahun berjalan): isi **Saldo DP Sebenarnya (Rp)** dari kartu/rekening koran supplier dan
**Alasan** (min. 5 karakter) → **Hitung Selisih & Opname** → dialog **Konfirmasi Opname Saldo DP** → **Ya, catat
opname**: *"Opname tercatat: saldo DP Rp … → Rp … (selisih …)."*

> ⚠️ Opname DP **tidak dijurnal** — kas, Neraca, dan Saldo Kas tidak berubah — dan tidak bisa dihapus. Salah input
> dibetulkan dengan opname berikutnya. Gunakan hanya untuk menyamakan catatan, bukan pengganti setor/hapus setor.

---

## 6. Tutup buku hutang & DP supplier

Menu **Keuangan → Tutup Buku Tahunan** → tab **Hutang & DP Supplier** (khusus admin). Dijalankan awal Januari.

1. **Jenis Supplier**: **PBF (Obat)** / **Non-Medis**.
2. **Tahun yang ditutup** (default tahun lalu) → *"menghasilkan saldo awal {tahun+1}"*.
3. Tabel per supplier: **Hutang** (Awal · + Beli · − Bayar · Awal tahun depan), **DP (Uang Muka)** (Awal · + Setor ·
   − Pakai · Awal tahun depan), **Status** **Sama / Beda / Baru**. Saklar **Hanya yang berubah / baru** menyaring.
4. **Proses Tutup Buku {tahun}** → konfirmasi jumlah baris baru / diperbarui / dilewati → **Ya, proses**:
   *"Saldo awal … tersimpan: … dibuat, … diperbarui, … sudah sesuai."*

![Tab Hutang & DP Supplier di Tutup Buku Tahunan dengan status Sama/Beda/Baru](img/htg-08-tutup-buku-supplier.jpg)

Rumus: **Hutang awal baru = hutang awal + pembelian (nota Hutang/Lunas) − pembayaran (kas + DP)**; **DP awal baru =
DP awal + setor − terpakai**. Opname DP tidak ikut — tetap dihitung terpisah.

> 💡 Boleh dijalankan ulang (mis. setelah koreksi transaksi tahun lalu); baris **Beda** diperbarui dan angka lamanya
> dicatat di log. Jalankan setelah semua koreksi tahun lalu selesai — pembatalan nota & hapus pembayaran tahun lalu
> memang sudah ditolak aplikasi.

---

## 7. Ringkas

1. Nota Hutang muncul dari penerimaan Gudang.
2. Bayar: **Pembayaran Hutang PBF** → supplier → centang nota (urutan klik = urutan bayar) → **Proses Pembayaran** →
   Sumber Dana Kas/Saldo DP → nominal → konfirmasi → **Ya, proses**.
3. DP: **Setor DP Supplier PBF** → supplier → akun kas + nominal → **Simpan Setoran**; dipakai lewat Sumber Dana
   **Saldo DP**.
4. Salah: hapus pelunasan (riwayat nota) → hapus setoran DP → batalkan penerimaan — selalu dari yang terakhir.
5. Admin: **Kartu DP Supplier** untuk opname, **Tutup Buku Tahunan** tab Hutang & DP setiap Januari.

## Ceklis

- [ ] User TU/keuangan sudah dipetakan ke karyawan dan punya hak di Role Control
- [ ] Nota dicentang sesuai urutan yang ingin dilunasi lebih dulu
- [ ] Tanggal, shift, dan akun kas pembayaran sesuai bukti transfer/kas
- [ ] Dialog konfirmasi dibaca sebelum **Ya, proses** (terutama nota yang jadi LUNAS)
- [ ] Setoran DP dicatat di menu Setor DP, bukan sebagai pembayaran hutang
- [ ] Saldo DP per supplier dicocokkan berkala dengan supplier (Kartu DP Supplier)
- [ ] Salah bayar dikoreksi pada tahun yang sama, dengan urutan §4.3
- [ ] Awal Januari: Tutup Buku Tahunan tab Hutang & DP untuk PBF **dan** Non-Medis

Berikutnya: [Bagian 26 — Kas TU & Piutang](26-kas-piutang.md).
