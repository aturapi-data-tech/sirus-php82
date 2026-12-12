# Tutorial SIRUS — Bagian 24: Gudang & Stok

> Untuk **petugas gudang obat**, **apoteker**, **petugas gudang non-medis**, dan **TU** yang mencatat barang masuk
> dari supplier, memindahkan stok antar lokasi, dan mencocokkan stok fisik dengan catatan.
> Isinya menentukan stok obat yang bisa diresepkan, hutang ke supplier, dan nilai persediaan di laporan keuangan.
>
> Sebelumnya: [Bagian 23 — Kasir Rawat Inap](23-kasir-rawat-inap.md). Master obat, harga, dan stok awal:
> [Bagian 17 — Master Obat](17-master-obat.md).

Semua layar ada di kelompok menu **Gudang**:

| Menu | Untuk | Lokasi stok yang disentuh |
|---|---|---|
| **Gudang → Obat dari PBF** | Penerimaan obat/alkes dari PBF | Gudang Medis (kode **04**) |
| **Gudang → Barang dari Supplier (Non-Medis)** | Penerimaan ATK, rumah tangga, dll. | Gudang Non-Medis (**04** non-medis) |
| **Gudang → Transfer Stok Medis** | Pindah obat Gudang/Apotek → lokasi lain | Gudang Medis (04) atau Apotek (02) |
| **Gudang → Transfer Stok Non-Medis** | Pindah barang non-medis ke ruangan | Gudang Non-Medis |
| **Gudang → Kartu Stock — Gudang Medis / — Apotek / — Non-Medis** | Riwayat mutasi + stock opname | Sesuai nama menu |

Cara SIRUS menghitung stok: **saldo awal tahun + semua mutasi masuk − semua mutasi keluar = saldo akhir**. Tidak ada
angka stok yang "diedit" — setiap perubahan stok selalu berupa transaksi yang tercatat di Kartu Stock.

---

## 1. Sebelum mulai

| Data | Di mana | Dipakai untuk |
|---|---|---|
| **Master Obat** (harga beli, satuan, supplier) | [Bagian 17](17-master-obat.md) | Barang yang bisa diterima & ditransfer |
| **Supplier / PBF** | Daftar supplier (disiapkan IT) | Pilihan **Supplier** di penerimaan |
| **Lokasi stok** | **Master Pelayanan → Master Lokasi Stok** (**Kode Lokasi**, **Nama Lokasi**) | Pilihan **Ke** di transfer |
| **Akun kas** | Disiapkan bagian keuangan | **Cara Bayar (Akun Kas)** saat ada pembayaran di muka |
| **Profil pegawai** user | Admin (user dipetakan ke karyawan) | Tanpa ini penerimaan ditolak: *"EMP ID belum diisi di profil user."* |

> 💡 Dua lokasi yang **punya kartu stok** di SIRUS: **Gudang Medis (04)** dan **Apotek (02)**. Lokasi lain (ruangan,
> OK, UGD, dsb.) tidak punya kartu — obat yang ditransfer ke sana dianggap sudah keluar dari stok yang dipantau.

---

## 2. Penerimaan obat dari PBF

Menu **Gudang → Obat dari PBF**. Daftar berkolom **NO · TANGGAL · SUPPLIER · KETERANGAN · TOTAL · INFO · AKSI**,
default bulan berjalan (filter **Bulan** `mm/yyyy`) dan bisa difilter **Status**:

| Status | Arti | Stok | Hutang |
|---|---|---|---|
| **Hutang** | Diposting, belum lunas | Sudah masuk gudang | Sisa tercatat sebagai hutang supplier |
| **Lunas** | Diposting dan sudah dibayar penuh | Sudah masuk gudang | Tidak ada |
| **Daftar Tunggu** | Nota sedang diisi / belum diposting, atau posting dibatalkan | **Belum** masuk | Tidak ada |
| **Batal** | Dibatalkan permanen | Tidak masuk | Tidak ada |

![Daftar Obat dari PBF — nota baru berstatus Daftar Tunggu, tombol Ubah Data untuk melanjutkan](img/gdg-01-daftar-penerimaan.jpg)

### 2.1 Kepala nota & tab Barang

Layarnya mengikuti pola **Administrasi RJ/UGD/RI**: kepala nota di atas (dengan **Grand Total** di kanan), lalu dua
tab — **Barang** dan **Pembayaran**. Setiap isian **langsung tersimpan**; tidak ada keranjang yang hilang bila jendela
tertutup.

Klik **Tambah Obat dari PBF**. Isi kepala nota:

| Kolom | Isi | Catatan |
|---|---|---|
| **Tanggal \*** | `dd/mm/yyyy hh:mm:ss`, otomatis sekarang | Tanggal stok masuk & tanggal kas keluar bila dibayar di muka |
| **Supplier** | Pilih PBF | Wajib — tab Barang baru bisa diisi setelah supplier dipilih |
| **Keterangan** | Mis. nomor faktur PBF | Muncul di daftar & bisa dicari. Enter → pindah ke isian Barang |

Lalu isi barang di tab **Barang** satu per satu. Isian ada di **kiri**, daftar barang yang sudah tersimpan di **kanan**
(seperti tab di Administrasi Rawat Inap):

| Kolom | Isi | Aturan dari aplikasi |
|---|---|---|
| **Barang** | Cari obat | *"Barang wajib dipilih."* |
| **Qty** | Jumlah dalam satuan master | Minimal 1 |
| **Harga** | Harga beli per satuan (terisi dari master) | Tidak boleh negatif |
| **Disc 1** | `10%` (persen) atau `5000` (rupiah) | Rupiah melebihi total baris ditolak *"Diskon melebihi total."* |
| **Disc 2** | Diskon bertingkat, dihitung **setelah** Disc 1 | Format sama |
| **Batch** | Nomor batch dari faktur | Wajib, maks. 25 karakter |
| **ED** | Tanggal kedaluwarsa `dd/mm/yyyy` | Wajib — *"Format Exp. Date harus dd/mm/yyyy."* |

Tekan **Enter** di kolom **ED** untuk menyimpan barang ke nota. Barang **pertama** sekaligus membuat nota berstatus
**Daftar Tunggu** (*"Barang tersimpan di nota #…"*). Obat yang sama dimasukkan dua kali **memperbarui** baris lama
(*"Barang sudah ada di nota — barisnya diperbarui."*). Ikon **×** mengosongkan isian. Tombol tempat sampah merah di
baris membuka konfirmasi *"Hapus … dari nota?"* → **Ya, Hapus** untuk mengeluarkan barang itu dari nota.

Nota Daftar Tunggu **belum menambah stok** dan belum menjadi hutang. Jendela boleh ditutup; buka lagi dari daftar
(**Ubah Data**) untuk melanjutkan.

![Nota Daftar Tunggu — kepala nota + Grand Total di atas; tab Barang: kiri isian barang kedua (tinggal Enter di ED), kanan Daftar Barang berisi baris pertama](img/gdg-02-form-penerimaan.jpg)

**Harga beli berubah?** Setelah Enter di kolom Harga, SIRUS membandingkan dengan harga master: muncul *"Harga … NAIK,
dari Rp … menjadi Rp …"* (atau TURUN) dan kotak kuning *"Update harga di master barang?"* → **Ya, Update** / **Tidak**.

Bila setelan **Update harga beli** di **Master Identitas** = *Otomatis* (nilai bawaan data produksi), kotak tanya tidak
muncul dan harga baru langsung dicatat: *"Harga master … akan diperbarui saat barang disimpan."*

**Ya, Update** (atau setelan otomatis) mengubah harga beli di Master Obat **saat barang itu tersimpan di nota**
(Enter di ED). Bila barangnya sudah tersimpan lebih dulu, **Ya, Update** langsung mengubah master. Harga
**jual** tidak ikut berubah; tinjau harga jual di [Bagian 17](17-master-obat.md).

### 2.2 Tab Pembayaran & posting

Buka tab **Pembayaran** (atau tekan **Enter** di kolom Barang yang kosong). Kiri **Perhitungan Tagihan**, kanan
**Pembayaran**; semuanya muat satu layar. Panduan singkat ada di tombol **Cara Pakai** di kanan baris tab. Isian
dikerjakan berurutan; Diskon, PPN, Materai, Akun Kas, dan Shift ikut tersimpan di nota Daftar Tunggu:

| # | Isian | Keterangan |
|---|---|---|
| 1 | **Diskon (Rp)** | Diskon faktur, mengurangi total barang |
| 2 | Saklar **Kena PPN / Bebas PPN** + **PPN (%)** | Satu baris; nilai PPN dalam rupiah tampil di sebelah saklar. Bawaan diambil dari identitas RS. Bebas PPN = PPN 0. Maks. 100% |
| 3 | **Materai (Rp)** | Ditambahkan ke grand total |
| 4 | **Bayar (Rp)** | Yang dibayar **sekarang** (angsuran awal). 0 = seluruhnya jadi hutang |
| 5 | **Cara Bayar (Akun Kas)** | Wajib — *"Cara bayar wajib dipilih."* |
| 6 | **Shift** | Otomatis dari jam **Tanggal** penerimaan, bisa diganti |

Rumus: **Grand Total = (total barang setelah Disc 1 & 2 − Diskon) + PPN + Materai**.

> ⚠️ Bayar ke supplier **tidak ada kembalian**. Nominal di atas grand total ditandai merah *"Melebihi grand total Rp …
> — bayar ke supplier tidak ada kembalian."* dan tidak bisa diposting.

Klik **Posting** → dialog **Konfirmasi Posting** menampilkan Supplier, Jumlah item, Grand total, Dibayar
sekarang, akun kas · shift, dan status **LUNAS** atau **HUTANG Rp …**. Periksa, lalu **Ya, posting**:
*"Obat dari PBF #… — status Hutang, diposting."* (atau *"— lunas, diposting."*).

![Tab Pembayaran — kiri Diskon, PPN, Materai sampai Grand Total; kanan Bayar, sisa jadi hutang, Akun Kas + Shift, tombol Posting](img/gdg-03-pembayaran-penerimaan.jpg)

![Dialog Konfirmasi Posting dengan badge HUTANG](img/gdg-04-konfirmasi-posting.jpg)

### 2.3 Efek posting

| Ke mana | Apa yang terjadi |
|---|---|
| **Stok** | Qty setiap baris masuk **Gudang Medis** pada tanggal penerimaan (Kartu Stock: **RCV — PENERIMAAN PBF**) |
| **Hutang supplier** | Grand total − bayar = sisa hutang, dilunasi di [Bagian 25](25-hutang-supplier.md) |
| **Kas** | Bila **Bayar** > 0: satu kas keluar *"Angsuran Awal, Atas Nama … Nota No …"* dari akun kas terpilih |
| **Jurnal** | Persediaan gudang (D) ↔ hutang supplier (K); diskon, PPN, materai di jurnal terpisah; angsuran awal = hutang (D) ↔ kas (K) |

Setelah diposting nota **hanya bisa dilihat** (*"Sudah diposting — hanya bisa dilihat. Gunakan "Batalkan
Transaksi" kalau perlu revisi."*).

### 2.4 Melihat pembayaran nota yang sudah diposting

Buka nota Hutang/Lunas → tab **Pembayaran**. Kartu kanan berganti menjadi **Pembayaran Nota Ini**, khusus nota yang
sedang dibuka:

| Baris | Isi |
|---|---|
| **Grand Total Nota** | Total tagihan nota |
| **Sudah dibayar (…x)** | Jumlah semua pembayaran **untuk nota ini** — bayar saat posting + pelunasan dari menu Pembayaran Hutang |
| **Sisa Hutang** | Grand total − sudah dibayar. Badge **Belum Lunas** / **Lunas** di pojok kartu |

Di bawahnya rincian per pembayaran: tanggal, *Bayar saat posting* atau *Pelunasan* + shift, **Dibayar dari** (akun kas
atau **Saldo DP**), dan nominal. Bila satu kas keluar sekaligus melunasi beberapa nota, yang tampil hanya bagian
nota ini. Pelunasan berikutnya dan hapus salah bayar tetap di [Bagian 25](25-hutang-supplier.md).

Nota **Lunas** data lama (sistem lama) bisa tanpa rincian pembayaran: Sisa Hutang tetap **Rp 0** dengan catatan
*"sebagian pembayarannya tercatat di sistem lama"*.

![Nota Hutang dibuka di tab Pembayaran — kartu Pembayaran Nota Ini: Grand Total, Sudah dibayar 2x, Sisa Hutang merah, lalu rincian pembayarannya](img/gdg-04b-pembayaran-nota-diposting.jpg)

---

## 3. Salah input penerimaan: Batalkan Transaksi

Hanya role yang berhak (bawaan **Admin** dan **Tu**). Buka nota → tombol merah **Batalkan Transaksi** di kiri bawah.

| Status nota | Hasil Batalkan Transaksi |
|---|---|
| **Hutang / Lunas** | Stok nota ditarik dari gudang, angsuran awal (bila ada) dihapus dari kas, status kembali **Daftar Tunggu** |
| **Daftar Tunggu** | Status menjadi **Batal** (permanen) |

Batal posting dari dalam nota langsung membuka nota itu kembali sebagai **Daftar Tunggu** — perbaiki barangnya, lalu
**Posting** ulang di tab Pembayaran. Dari daftar: **Ubah Data**.

Batal posting **ditolak** bila:

| Pesan | Sebab & jalan keluar |
|---|---|
| *"Nota tahun lalu tidak bisa dibatalkan — saldo awal stok tahun ini sudah memuatnya."* | Koreksi lewat stock opname (§6) |
| *"Nota ini sudah punya … pembayaran (angsuran awal + pelunasan). Hapus pelunasannya dulu di menu Pembayaran Hutang PBF."* | Hapus pelunasan di [Bagian 25 §4](25-hutang-supplier.md) dulu |
| *"Pembayaran nota ini satu kas keluar dengan nota lain (…)…"* | Idem — pelunasannya juga menutup nota lain |
| *"Stok gudang tidak cukup untuk ditarik — … obat sudah terpakai/ditransfer (…). Batal posting akan membuat stok minus."* | Obat sudah ditransfer/dipakai; koreksi lewat opname |

> 💡 Batalkan secepatnya setelah salah input — makin lama, makin besar kemungkinan obatnya sudah ditransfer ke apotek
> dan pembatalan ditolak.

---

## 4. Penerimaan barang non-medis

Menu **Gudang → Barang dari Supplier (Non-Medis)** → **Tambah Barang Non-Medis dari Supplier**. Layar (kepala nota +
tab Barang/Pembayaran), isian, pembayaran, posting, dan Batalkan Transaksi **sama persis** dengan §2–§3, tetapi:

- tidak ada kolom **Batch**, dan **ED** boleh kosong (banyak barang non-medis tak ber-ED);
- barang dipilih dari master barang non-medis, stok masuk **Gudang Non-Medis**;
- pelunasan sisanya di menu **Pembayaran Hutang Non-Medis**.

Penerimaan non-medis berstatus Hutang/Lunas dijurnal seperti penerimaan obat: persediaan barang non-medis bertambah
dan hutang supplier bertambah (beserta diskon, materai, dan PPN-nya). Pembayarannya mengurangi kas dan hutang yang sama.

> ⚠️ Untuk barang tanpa batch/ED (mis. ATK), kolom **Batch** dan **ED** tetap wajib. Sepakati isian baku, mis. Batch
> `-` dan ED akhir tahun, supaya seragam.

![Daftar Barang Non-Medis dari Supplier](img/gdg-05-penerimaan-non-medis.jpg)

---

## 5. Transfer stok antar lokasi

### 5.1 Transfer Stok Medis

Menu **Gudang → Transfer Stok Medis** (*Transfer Stok Antar Ruang*). Pilih tab sumber dulu — sumber **dikunci**
mengikuti tab:

| Tab | Isi daftar | Bisa membuat transfer? |
|---|---|---|
| **Dari Gudang Medis** `04` | Transfer keluar dari gudang | Ya |
| **Dari Apotek** `02` | Transfer keluar dari apotek | Ya |
| **Masuk dari Ruangan** `→ 04` | Transfer ruangan → gudang (mis. Kirim Return Obat RI) | Tidak, hanya lihat |

Klik **Buat Transfer Baru**:

1. **Ke** → pilih lokasi tujuan (dari Master Lokasi Stok). Asal dan tujuan tidak boleh sama.
2. **Obat** → cari obat; saldo lokasi asal langsung tampil sebagai badge.
3. **Qty** (wajib) dan **ED (dd/mm/yyyy)** (opsional) → tambahkan ke daftar. Satu obat hanya sekali per transfer (*"Obat ini sudah ada di
   daftar — hapus dulu kalau mau ubah qty."*).
4. **Simpan Sementara** (status **Belum Diproses**, stok belum bergerak) atau langsung **Proses Stok** →
   konfirmasi *"Yakin proses transfer ini? Stok di lokasi asal & tujuan akan langsung tercatat di Kartu Stock."*

Berhasil: *"Transfer #… berhasil diproses — stok sudah tercatat."* Status menjadi **Sudah Diproses**.

![Daftar Transfer Stok dengan tab Dari Gudang Medis / Dari Apotek / Masuk dari Ruangan](img/gdg-06-transfer-daftar.jpg)

![Form transfer — Dari (terkunci), Ke, Obat + badge saldo, Qty, ED](img/gdg-07-transfer-form.jpg)

| Efek | Keterangan |
|---|---|
| Lokasi asal | Kartu stock **TRF-O / Transfer Keluar** "ke …" |
| Lokasi tujuan | **TRF-I / Transfer Masuk** "dari …" — hanya bila tujuannya Gudang (04) atau Apotek (02) |
| Tanggal | Tanggal & jam saat diproses (tidak bisa diisi mundur) |
| Keuangan | Tidak ada jurnal — hanya perpindahan lokasi |

> ⚠️ Stok asal kurang **tidak menghentikan** transfer: muncul peringatan *"Stok … hanya … — saldo akan minus saat
> posting."* dan transfer tetap bisa diproses. Hitung fisik dulu bila badge saldo kurang dari qty.

**Membatalkan**: transfer **Belum Diproses** dihapus lewat **Hapus Transfer** (*"Hanya transfer Draft yang bisa
dihapus."*). Transfer **Sudah Diproses** dibuka → **Batal Transaksi** → *"Transfer #… dibatalkan — mutasi stok
dikembalikan."* (status **Dibatalkan**). Hak bawaan: Admin, Manager Umum, Supervisor Tu, Gudang Obat, Apoteker.

> ⚠️ Bila obatnya sudah terpakai di lokasi tujuan, pembatalan **tetap dijalankan** (kebijakan stok longgar) tetapi
> muncul pesan merah *"Perhatian — stok di lokasi tujuan sekarang MINUS: … (sisa …). Barang kemungkinan sudah terpakai;
> periksa Kartu Stock."* Cek Kartu Stock Apotek dan selesaikan selisihnya.

### 5.2 Transfer Stok Non-Medis

Menu **Gudang → Transfer Stok Non-Medis**. Sama dengan §5.1 tanpa tab sumber: asal selalu **Gudang Non-Medis**
(*"Sumber transfer non-medis hanya dari Gudang Non-Medis (04)."*), barang dipilih dari master non-medis. Barang yang
dikirim ke ruangan tercatat keluar dari gudang (pemakaian ruangan).

---

## 6. Kartu Stock & stock opname

Tiga menu dengan tampilan sama: **Kartu Stock — Gudang Medis**, **Kartu Stock — Apotek**, **Kartu Stock — Non-Medis**.

1. Isi **Tahun** (default tahun berjalan) dan **Cari Produk**.
2. Kiri: **Daftar Obat** dengan kolom **Produk · Saldo {tahun}**. Klik baris.
3. Kanan: **Data Obat**, ringkasan **Saldo Awal · Total Masuk · Total Keluar · Saldo Akhir**, dan **History Mutasi**
   berkolom **Tanggal · Status · Keterangan · Masuk · Keluar · Saldo** (terbaru di atas, baris **SA** = saldo awal).

![Kartu Stock Gudang — daftar obat kiri, ringkasan saldo & history mutasi kanan](img/gdg-08-kartu-stock.jpg)

Kode status yang muncul:

| Kartu | Kode |
|---|---|
| Gudang Medis | **RCV** Penerimaan PBF · **RTN** Retur PBF · **TRF-I/TRF-O** Transfer · **BBN** Beban · **SO+ / SO−** Opname |
| Apotek | **RJ** Rawat Jalan · **UGD** · **RI** Resep RI · **RTN** Retur · **TRF-I/TRF-O** · **BBN** · **SO+ / SO−** |
| Non-Medis | **RCV** · **TRF-I/TRF-O** · **SO+ / SO−** |

### 6.1 Unduh Excel / PDF dari Kartu Stock

Di sebelah judul **History Mutasi** ada tombol **Unduh** untuk pengecekan pemakaian atau mutasi satu obat:

1. Pilih obat di daftar kiri, lalu tekan **Unduh**.
2. Isi **Dari Tanggal** dan **Sampai Tanggal** (`dd/mm/yyyy`; satu hari = tanggal yang sama di kedua kolom).
3. Tekan **Unduh Excel** (berkas `.csv`, tanpa kop, untuk diolah di Excel) atau **Unduh PDF** (berkop rumah sakit,
   siap cetak). Isi keduanya sama.

| Kartu | Isi berkas (per kelompok, masing-masing dengan subtotal) |
|---|---|
| **Apotek** (juga **Kartu Stock OKT — Apotek**) | **Rawat Jalan · UGD · Resep / Rawat Inap**: Tgl Pelayanan, No Pelayanan, No Reg, Pasien, Dokter, Harga, Jml, Total, lalu Total Semua |
| **Gudang** (juga **Kartu Stock OKT — Gudang**) | **Penerimaan PBF · Retur ke PBF · Transfer Keluar · Transfer Masuk · Beban**: Tanggal, Supplier/Lokasi/Keterangan, No Faktur, Harga, Jml, Total |

Yang dihitung hanya transaksi yang sudah selesai, sama dengan kolom **Masuk/Keluar** di kartu stok, jadi jumlahnya bisa
dicocokkan langsung. Total penerimaan PBF = setelah diskon per baris, **sebelum** diskon faktur dan PPN. Transfer
tidak berharga, dan stock opname tidak ikut.

### 6.2 Stock opname

Kotak **Stock Opname** di kanan bawah, hanya untuk yang berhak (Gudang Medis & Apotek: **Admin, Apoteker**;
Non-Medis: **Admin, Tu**) dan hanya **tahun berjalan**.

1. Nyalakan saklar **Edit Terkunci → Edit Aktif**.
2. Isi **Stock Fisik (hasil hitung)**. Tampil **Saldo akhir saat ini**, **Selisih**, dan *"Akan dicatat sebagai mutasi
   SO (MASUK)"* / *(KELUAR)*.
3. **Simpan Opname** → *"Yakin menyimpan? Selisih akan ditulis ke history sebagai mutasi SO."* → **Ya, Simpan**.

Selisih dicatat sebagai baris **SO+** (fisik lebih) atau **SO−** (fisik kurang) bertanggal hari ini; saldo awal tidak
diubah. Bila sama: *"Stock fisik sama dengan catatan — tidak ada selisih untuk dicatat."*

![Kotak Stock Opname dengan saklar Edit Aktif dan pratinjau selisih](img/gdg-09-stock-opname.jpg)

> ⚠️ Baris opname tidak bisa dihapus. Salah ketik dibetulkan dengan opname berikutnya. Opname tahun lalu ditolak:
> *"Data terkunci. Opname hanya boleh dilakukan untuk tahun berjalan (…)."*

> 💡 Hitung fisik pada saat tidak ada transaksi berjalan (mis. setelah apotek tutup). Opname mencatat selisih terhadap
> saldo **saat tombol ditekan** — resep yang diposting di tengah penghitungan membuat selisihnya keliru.

---

## 7. Ringkas

1. Obat datang: **Obat dari PBF** → Supplier + Keterangan (no. faktur) → tab Barang: barang, Batch, ED (Enter = tersimpan)
   → tab **Pembayaran**: Diskon/PPN/Materai/Bayar/Akun Kas → **Posting** → stok gudang bertambah, sisa jadi hutang.
2. Salah input: **Batalkan Transaksi** (Admin/Tu) → Daftar Tunggu → perbaiki → posting ulang.
3. Obat ke apotek/ruangan: **Transfer Stok Medis** → tab sumber → **Ke** → obat + qty → **Proses Stok**.
4. Cek & cocokkan: **Kartu Stock** → pilih obat → **Stock Opname** bila fisik berbeda.
5. Hutang dilunasi di [Bagian 25](25-hutang-supplier.md).

## Ceklis

- [ ] Master obat/barang, supplier, lokasi stok, dan akun kas sudah tersedia
- [ ] Setiap user gudang sudah dipetakan ke karyawan (emp_id)
- [ ] Setiap penerimaan diisi **Keterangan** (no. faktur) dan **Batch/ED** sesuai fisik
- [ ] Perubahan harga beli dikonfirmasi dengan sadar; harga jual ditinjau setelahnya
- [ ] **Bayar** tidak melebihi grand total; sisanya tercatat sebagai hutang
- [ ] Transfer diproses (bukan dibiarkan **Belum Diproses**) begitu barang berpindah
- [ ] Stock opname rutin per lokasi (Gudang Medis, Apotek, Non-Medis) pada tahun berjalan
- [ ] Salah posting dibatalkan secepatnya, sebelum obatnya terpakai

Berikutnya: [Bagian 25 — Hutang Supplier & Uang Muka](25-hutang-supplier.md).
