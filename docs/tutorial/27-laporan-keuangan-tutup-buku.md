# Tutorial SIRUS — Bagian 27: Laporan Keuangan & Tutup Buku

> Untuk **manajer keuangan / Manager Umum**, **Admin**, dan **TU** yang membaca hasil seluruh transaksi:
> buku besar per akun, laba rugi, neraca, analisa perputaran obat, serta proses **tutup buku tahunan** yang
> membentuk saldo awal tahun berikutnya.
>
> Sebelumnya: [Bagian 26 — Kas TU & Piutang](26-kas-piutang.md). Transaksi pembelian & hutang supplier yang ikut
> membentuk laporan ini ada di [Bagian 24](24-gudang-stok.md) dan [Bagian 25](25-hutang-supplier.md).

Semua layar ada di kelompok menu **Keuangan**:

| Menu | Isi | Bawaan role |
|---|---|---|
| **Buku Besar** | Mutasi & saldo berjalan satu akun per bulan | Admin, Manager Umum |
| **Laporan Laba Rugi** | Pendapatan − beban, bulan ini & akumulasi tahun berjalan (YTD) | Admin, Manager Umum |
| **Laporan Neraca** | Aktiva vs Hutang + Ekuitas per tanggal | Admin, Manager Umum |
| **Analisa Perputaran Obat** | Fast / Slow / Dead moving per lokasi stok | Admin, Manager Umum, Supervisor Tu, Tu |
| **Tutup Buku Tahunan** | Saldo awal tahun depan: akun, stok, hutang & DP supplier | Admin |

---

## 1. Dari mana angka laporan berasal

SIRUS **tidak punya layar jurnal manual**. Setiap transaksi (kasir, Kas TU, piutang, penerimaan barang, bayar
hutang, uang muka, retur, transfer stok, dll.) sudah membawa pasangan akun debit–kreditnya sendiri. Ketiga
laporan membaca **langsung dari tabel transaksi** itu, ditambah **saldo awal tahun** hasil tutup buku.

```
 Transaksi harian ──┐
 (kasir, Kas TU,    ├──►  Jurnal (dibaca saat laporan dibuka) ──► Buku Besar · Laba Rugi · Neraca
  gudang, hutang)   │                                                  ▲
 Saldo awal tahun ──┘  ◄── Tutup Buku Tahunan (31 Des tahun lalu) ─────┘
```

Akibatnya:

- Laporan **selalu terkini** — transaksi yang dikoreksi kemarin langsung mengubah laporan bulan itu.
- Akun yang dipakai tiap jenis transaksi diatur di **Master Akuntansi → Master Konfigurasi Akun Transaksi**.
  Salah peta akun di sana = salah tempat di semua laporan.
- Laba Rugi dan Neraca menampilkan kotak kuning **"Verifikasi manual sebelum dipakai sebagai laporan resmi."**
  Bacalah poin di dalamnya; isinya bukan hiasan.

> 💡 **SIKEU.** Bila rumah sakit memakai aplikasi keuangan SIKEU, SIKEU mengambil jurnal per bulan dari SIRUS
> (baca saja) dan menyimpannya sebagai potret per tanggal ambil. Koreksi transaksi di SIRUS **sesudah** potret
> diambil akan terlihat di SIKEU sebagai versi baru yang berbeda. Petugas SIRUS tidak perlu menekan apa pun;
> cukup biasakan koreksi dilakukan sebelum bagian keuangan menarik data bulan itu.

---

## 2. Buku Besar

Menu **Keuangan → Buku Besar**.

| Isian | Isi |
|---|---|
| **Akun** | Cari kode / nama akun |
| **Periode (mm/yyyy)** | Ketik, atau tombol ◀ ▶ untuk bulan sebelum/berikutnya |

Kotak ringkasan: **Saldo Awal** (saldo akhir hari sebelum tanggal 1), **Debit**, **Kredit**; saldo akhir bulan ada di baris paling bawah tabel.
Tabel: **Tanggal · Deskripsi · Lawan Akun · Debit · Kredit · Saldo** berjalan.

![Buku Besar satu akun kas — ringkasan Saldo Awal/Debit/Kredit dan tabel mutasi](img/lap-01-buku-besar.jpg)

Arah saldo mengikuti sifat akun: akun bersaldo **D** (aset, beban) bertambah oleh debit; akun bersaldo **K**
(hutang, modal, pendapatan) bertambah oleh kredit.

> 💡 Untuk akun kas, saldo akhir Buku Besar harus sama dengan **Saldo Kas** tampilan Harian pada tanggal akhir
> bulan ([Bagian 26 §5](26-kas-piutang.md#5-saldo-kas)). Bila beda, cari transaksinya lewat kolom Deskripsi.

---

## 3. Laporan Laba Rugi

Menu **Keuangan → Laporan Laba Rugi**.

![Laporan Laba Rugi — template L1, kotak Laba Bersih Bulan & YTD](img/lap-02-laba-rugi.jpg)

| Isian | Isi | Keterangan |
|---|---|---|
| **Periode (mm/yyyy)** | Bulan laporan | Info di bawahnya: rentang **Bulan** dan **YTD** (1 Januari s/d akhir bulan) |
| **Template** | **L1 — LABA RUGI** atau **LWEB — LABA RUGI** | Susunan pos (kelompok, sub-pos, akun) diambil dari template |
| **Tampilkan akun** | Centang | Membuka rincian akun di bawah tiap pos |

Kolom: **Kode · Uraian · Bulan Ini · YTD**. Di kanan atas tampil **Laba Bersih · Bulan** dan **Laba Bersih · YTD**
(merah bila rugi). Pos pendapatan dihitung kredit − debit, pos beban debit − kredit.

Hal yang perlu dicek sebelum laporan diserahkan:

| Tanda | Artinya |
|---|---|
| Baris *(belum ada akun dipetakan)* | Pos template belum diberi akun — angkanya pasti 0 |
| **HPP** terlihat janggal | HPP otomatis dihitung dari harga pokok saldo awal stok × qty keluar. Stock opname yang belum rutin membuat angka ini meleset ([Bagian 24](24-gudang-stok.md)) |
| Akun pendapatan/beban baru tidak muncul | Akun belum dimasukkan ke template — laba di Neraca bisa berbeda dari halaman ini (§4) |

---

## 4. Laporan Neraca

Menu **Keuangan → Laporan Neraca**.

![Laporan Neraca — Total Aktiva, Total Pasiva dan Selisih; merah = belum seimbang (mis. saldo awal belum lengkap)](img/lap-03-neraca.jpg)

| Isian | Isi |
|---|---|
| **Per Tanggal** | Tanggal posisi (cutoff) |
| **Tampilkan saldo awal & mutasi** | Centang untuk memunculkan kolom **Saldo Awal · Debit YTD · Kredit YTD** di samping **Saldo** |

Susunannya: **AKTIVA**, **HUTANG**, **EKUITAS** — masing-masing per sub-grup akun dengan subtotal. Di Ekuitas
ada baris **Laba (Rugi) Tahun Berjalan s/d tanggal**, yaitu seluruh akun pendapatan & beban dari 1 Januari.
Akun yang sudah tidak aktif tetap tampil dengan tanda *nonaktif* bila masih bersaldo.

Kotak di kanan atas membandingkan **Total Aktiva** dengan **Total Pasiva** dan menampilkan **Seimbang ✓** atau
**Selisih** beserta angkanya. Bila selisih, muncul baris *"Selisih Aktiva − Pasiva (periksa saldo awal tahun dan
akun tanpa grup)"*.

| Penyebab selisih yang umum | Yang dilakukan |
|---|---|
| Saldo awal tahun belum lengkap (salah satu sisi kosong) | Jalankan / ulangi **Tutup Buku** tahun lalu (§5) |
| Akun tanpa grup akun | Lengkapi grup di **Master Akuntansi → Master Akun** |
| Transaksi tahun lalu dikoreksi sesudah tutup buku | Tutup buku ulang dengan **Timpa** (§5) |

> ⚠️ Laba Tahun Berjalan di Neraca menjumlahkan **semua** akun pendapatan & beban, bukan hanya yang ada di
> template Laba Rugi. Bila kedua laporan berbeda, periksa akun yang belum masuk template.

---

## 5. Tutup Buku Tahunan

Menu **Keuangan → Tutup Buku Tahunan** (hanya *Admin* bawaannya). Jalankan **awal Januari** untuk tahun yang baru
berakhir. Satu menu, tiga tab — urutannya bebas:

| Tab | Membentuk |
|---|---|
| **Saldo Akun (Kas & Neraca)** | Saldo awal akun tahun depan: dipakai Saldo Kas, Buku Besar, Neraca |
| **Stok** | Saldo awal stok tahun depan per produk (sub-tab **Medis (Gudang + Apotek)** dan **Non-Medis**) |
| **Hutang & DP Supplier** | Saldo awal hutang & uang muka per supplier ([Bagian 25](25-hutang-supplier.md)) |

Buka **Cara Pakai — Tutup Buku Tahunan** di layar untuk ringkasan rumusnya.

![Tab Saldo Akun setelah Hitung — ringkasan Akun, Σ Kas & Bank, Sama/Beda/Baru](img/lap-04-tutup-buku-akun.jpg)

### Langkah (sama di ketiga tab)

| Langkah | Isi | Keterangan |
|---|---|---|
| 1 | **Tahun yang ditutup** | Di sebelahnya tertulis *→ saldo awal … tahun+1* |
| 2 | **Hitung** | Membaca jurnal/kartu stok setahun (± beberapa detik). Belum ada yang ditulis |
| 3 | Periksa tabel & ringkasan | Saring dengan **Hanya yang berubah / baru** |
| 4 | **Timpa akun/produk yang beda** (tab Akun & Stok) | Bawaan **mati** — lihat di bawah |
| 5 | **Proses Tutup Buku [tahun]** → dialog konfirmasi → **Ya, proses** | Saldo awal tahun depan ditulis |

Kolom **Status** tiap baris:

| Status | Artinya |
|---|---|
| **Sama** | Saldo awal tahun depan sudah ada dan sudah sesuai hitungan |
| **Beda** | Sudah ada tapi lain — karena koreksi manual, atau ada transaksi berubah sesudah tutup buku |
| **Baru** | Belum ada; akan dibuat |

> ⚠️ Saat **Timpa** mati (bawaan), baris **Beda** dilewati — pesan *"Tidak ada yang perlu ditulis (akun beda
> dilewati — nyalakan "Timpa" bila memang ingin menghitung ulang)."* Nyalakan **Timpa** hanya bila yakin hitungan
> ulang yang benar: koreksi manual di saldo awal (mis. KAS yang diisi tangan) akan hilang, dan Neraca & Saldo Kas
> tahun depan ikut berubah. Angka lama dicatat di log.

Catatan per tab:

- **Saldo Akun**: tabel **Akun · D/K · Awal · Debit · Kredit · Awal tahun depan · Status**. Akun **L01 Laba
  (Rugi)** dibuat sebagai penyeimbang, sehingga **Σ D − Σ K** sama dengan tahun sebelumnya. Saldo kas tahun
  depan = saldo akhir **Saldo Kas** pada 31 Desember.
- **Stok**: kolom Gudang (dan Apotek untuk medis) **Awal · ± Mutasi · Awal tahun depan · HPP**. Produk baru
  memakai harga beli master saat diproses; bila ditimpa, **qty ditimpa, HPP tetap**. Tabel menampilkan 500 baris
  pertama (pakai **Cari produk**), tetapi proses mencakup semua produk.
- **Hutang & DP Supplier**: kolom **Hutang** (Awal · + Beli · − Bayar · Awal tahun depan) dan **DP (Uang Muka)**
  (Awal · + Setor · − Pakai · Awal tahun depan). Tab ini tidak punya sakelar Timpa — baris yang berbeda
  langsung diperbarui saat diproses.

Sebelum ditulis, dialog konfirmasi menyebut jumlah baris baru dan akun yang beda. Bila **Timpa** menyala, muncul
peringatan kuning; klik **Batal** bila ragu:

![Dialog konfirmasi Tutup Buku Saldo Akun dengan Timpa menyala](img/lap-05-konfirmasi-tutup-buku.jpg)

> 💡 Tutup buku **boleh dijalankan sebelum** 31 Desember (layar memberi tahu *"Tahun … belum berakhir — angka
> masih akan berubah."*), misalnya untuk uji coba. Jalankan ulang dengan **Timpa** sesudah tahun benar-benar
> berakhir. Transaksi tahun lama **tidak terkunci** setelah tutup buku; bila ada koreksi susulan, ulangi tutup
> buku tahun itu.

---

## 6. Analisa Perputaran Obat

Menu **Keuangan → Analisa Perputaran Obat**. Menyorot obat yang laku rutin (**Fast**), jarang (**Slow**), dan
tidak bergerak sama sekali (**Dead**) supaya modal stok yang mengendap terlihat.

![Analisa Perputaran Obat — kartu Fast/Slow/Dead/Total Item Aktif dan tabel](img/lap-06-perputaran-obat.jpg)

| Isian | Pilihan |
|---|---|
| **Cari Obat** | Nama obat |
| **Kategori** | Medis · Non-Medis |
| **Lokasi** | Gudang Medis · Apotek (medis); Gudang Non-Medis (non-medis) |
| **Periode** | 3 · 6 · 12 · 24 bln |
| **Fast bila** | ≥ 50% · 60% · 70% · 80% bulan |
| **Klasifikasi** | Semua · Fast · Slow · Dead |
| **Urut** | **Perlu dicek** · Nilai stok · Pemakaian · Nama obat |

Cara membaca:

| Istilah | Arti |
|---|---|
| **% Aktif** | Jumlah bulan yang ada pemakaian ÷ panjang periode. Obat menjadi **Fast** bila mencapai ambang *Fast bila*; yang dinilai **keteraturan**, bukan besarnya qty |
| **Dead** | Tidak ada pemakaian sama sekali dalam periode |
| **Stok** | Saldo kartu stok tahun berjalan di lokasi itu (sama dengan Kartu Stock) |
| **Nilai Stok** | Stok × harga pokok master. Harga pokok 0 = nilai 0 walau barangnya ada |
| **Cakupan** | Stok ÷ rata-rata pemakaian per bulan = perkiraan berapa bulan stok bertahan |
| Urut **Perlu dicek** | Stok minus paling atas; lalu Fast dengan cakupan paling tipis (risiko habis); lalu Slow/Dead dengan nilai stok terbesar (modal mengendap). Tanda **≤ limit** = stok menyentuh batas minimum master |

Tombol **Evaluasi** pada baris membuka rincian satu obat: **Posisi Stok & Data Master**, **Usulan Order & Harga
Jual** (target cakupan 1–3 bulan, dibulatkan ke isi box; usulan harga jual = harga beli faktur terakhir × markup
master, juga versi bila PPN ditanggung RS), **Riwayat Pembelian**, **Distribusi ke Apotek & Ruangan**, dan
**Pergerakan per Bulan**.

![Jendela Evaluasi satu obat — Usulan Order & Harga Jual](img/lap-07-evaluasi-obat.jpg)

> ⚠️ Klasifikasi dihitung **per lokasi** — obat yang mati di gudang bisa aktif di apotek; periksa keduanya.
> **Tanggal kedaluwarsa belum diperhitungkan**: stok yang hampir ED tetap dihitung tersedia, jadi anggap angka
> ketersediaan sebagai batas atas. Halaman ini hanya analisa; tidak mengubah stok maupun harga.

---

## 7. Jadwal kerja yang disarankan

| Kapan | Apa | Di mana |
|---|---|---|
| Tiap akhir shift | Operan kas | Saldo Kas → Riwayat → Cetak Rekapan ([Bagian 26](26-kas-piutang.md)) |
| Tiap akhir bulan | Cocokkan saldo kas & bank dengan Buku Besar dan rekening koran | Buku Besar |
| Tiap akhir bulan | Laba Rugi bulan & YTD, Neraca per akhir bulan | Laporan Laba Rugi, Laporan Neraca |
| Tiap triwulan | Tinjau Slow/Dead moving sebelum order besar | Analisa Perputaran Obat |
| Akhir Desember | Stock opname semua lokasi | [Bagian 24](24-gudang-stok.md) |
| Awal Januari | Tutup buku: Saldo Akun, Stok, Hutang & DP Supplier | Tutup Buku Tahunan |
| Sesudah tutup buku | Neraca 1 Januari harus **Seimbang** | Laporan Neraca |

---

## Ceklis

- [ ] **Master Konfigurasi Akun Transaksi** sudah dicek: tiap jenis transaksi punya akun debit & kredit yang benar
- [ ] Setiap akun di **Master Akun** punya grup akun (agar tidak membuat Neraca selisih)
- [ ] Template Laba Rugi tidak menyisakan pos *(belum ada akun dipetakan)* yang seharusnya berisi
- [ ] Saldo akhir akun kas di Buku Besar = Saldo Kas Harian pada akhir bulan
- [ ] Laba Rugi & Neraca diverifikasi manual sebelum dijadikan laporan resmi
- [ ] Stock opname dilakukan sebelum tutup buku stok
- [ ] Tutup buku ketiga tab dijalankan awal Januari; **Timpa** hanya dinyalakan dengan sadar
- [ ] Neraca per 1 Januari tahun baru **Seimbang**
- [ ] Koreksi transaksi bulan lalu diselesaikan sebelum data bulan itu ditarik SIKEU

Berikutnya: [Bagian 28 — Casemix & iDRG](28-casemix-idrg.md).
