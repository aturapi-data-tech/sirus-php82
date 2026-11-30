# Tutorial SIRUS — Bagian 26: Kas TU & Piutang

> Untuk **petugas TU / keuangan** (role *Tu*, *Supervisor Tu*, *Manager Umum*, *Admin*). Bagian ini membahas uang
> yang masuk dan keluar **di luar** transaksi pelayanan (Kas TU), cara membaca **saldo kas** per shift, dan
> pelunasan **piutang** — baik piutang pasien umum (cicilan/bon) maupun klaim BPJS yang dibayar per bulan.
>
> Sebelumnya: [Bagian 25 — Hutang Supplier & Uang Muka](25-hutang-supplier.md). Laporan keuangan yang dibentuk
> dari semua transaksi ini dibahas di [Bagian 27](27-laporan-keuangan-tutup-buku.md).

Semua layar ada di kelompok menu **Keuangan**:

| Menu | Untuk | Badge |
|---|---|---|
| **Penerimaan Kas TU** | Uang masuk di luar pelayanan (setoran, bunga bank, sewa, dll.) | CI |
| **Pengeluaran Kas TU** | Uang keluar di luar pembelian ke supplier (listrik, ATK, honor, dll.) | CO |
| **Pelunasan Klaim BPJS & Kronis** | Melunasi tagihan BPJS RJ/UGD/RI dan Obat Kronis per bulan | BPJS |
| **Pembayaran Piutang Per Pasien** | Pelunasan / angsuran nota pasien yang belum lunas | PIUT |
| **Saldo Kas** | Posisi saldo tiap akun kas per tanggal & shift, riwayat, cetak operan | SK |

Laporan pendukung: **Laporan Keuangan → Piutang Pasien (Cicilan / Bon)**.

```
 Kasir (RJ/UGD/RI) ──► bayar penuh ──────────────► kas bertambah, nota Lunas
        │
        └─► bayar kurang dari total ──► nota Cicilan (Belum Lunas) = PIUTANG
                                              │
                    ┌─────────────────────────┴──────────────────────────┐
         Pembayaran Piutang Per Pasien                     Pelunasan Klaim BPJS & Kronis
         (nominal bebas, alokasi FIFO)                     (per bulan, lunas penuh)
                    └──────────────► kas bertambah pada TANGGAL BAYAR ◄──┘

 Kas TU (CI / CO) ─────────────────────────────────► kas bertambah / berkurang
                                       semua terbaca di ──► Saldo Kas, Buku Besar, Neraca
```

---

## 1. Persiapan (sekali, oleh admin)

| Data | Di mana | Tanpa ini |
|---|---|---|
| **Akun kas milik user** | **Sistem → User Control** → **Kelola Akun Kas** pada user | *"Akun kas Anda belum terkonfigurasi. Hubungi administrator."* — dan daftar **Akun Kas** di form kosong |
| **Karyawan (EMP ID)** di profil user | **Sistem → User Control** | *"EMP ID belum diisi di profil user. Hubungi administrator."* |
| **Akun penerimaan (CI)** & **akun pengeluaran (CO)** | Akun di **Master Akuntansi → Master Akun** yang ditandai sebagai akun CI/CO | Akun tidak muncul di pilihan. Tanda CI/CO tidak ada di layar Master Akun — minta IT menandainya |
| **Jam shift** | Tabel shift (urusan IT) | Shift otomatis selalu jatuh ke Shift 1 |

> 💡 Setiap petugas hanya **melihat dan memakai akun kas yang diberikan kepadanya**. Kasir poli tidak melihat kas
> bank milik TU, dan sebaliknya. Ini juga berlaku di layar Saldo Kas.

---

## 2. Penerimaan Kas TU

Menu **Keuangan → Penerimaan Kas TU**. Halaman menampilkan transaksi satu bulan (isian **Bulan**, format
mm/yyyy) dengan kotak **Total Periode** di kanan atas.

> 📷 *Gambar menyusul:* daftar Penerimaan Kas TU dengan filter Bulan dan Total Periode (img/kas-01-daftar-ci.jpg)

Klik **Tambah Penerimaan Kas** → jendela **Entri Penerimaan Kas**:

| Isian | Isi | Keterangan |
|---|---|---|
| **Tanggal** * | dd/mm/yyyy hh:mm:ss | Terisi jam sekarang; tombol jam di sebelahnya mengisi ulang |
| **Shift** * | Shift 1 / 2 / 3 | Terisi otomatis dari jam sekarang — **ganti bila setoran untuk shift lain** |
| **Akun Penerimaan (CI)** * | Pilih akun pendapatan/penerimaan | Hanya akun aktif bertanda CI |
| **Keterangan** * | 3–100 karakter | Dicetak di rekap & riwayat kas |
| **Nominal (Rp)** * | Minimal Rp 1 | — |
| **Akun Kas** * | Kas/bank tempat uang diterima | Hanya kas milik Anda |

Tekan **Simpan & Posting**. Transaksi langsung berstatus **Posted**.

> 📷 *Gambar menyusul:* jendela Entri Penerimaan Kas, urutan Enter dari Tanggal sampai Simpan (img/kas-02-entri-ci.jpg)

> 💡 Form bisa diisi tanpa mouse: **Enter** berpindah Tanggal → Shift → Akun Penerimaan → Keterangan → Nominal →
> Akun Kas → tombol Simpan. Setelah tersimpan, jendela **tetap terbuka** dan kedua akun dipertahankan — tinggal
> ketik keterangan dan nominal berikutnya. **Kosongkan Form** mengembalikan form ke kondisi awal.

---

## 3. Pengeluaran Kas TU

Menu **Keuangan → Pengeluaran Kas TU**. Tampilan dan cara isi **sama persis** dengan penerimaan; bedanya:

| Penerimaan | Pengeluaran |
|---|---|
| Tombol **Tambah Penerimaan Kas** | Tombol **Tambah Pengeluaran Kas** |
| **Akun Penerimaan (CI)** | **Akun Pengeluaran (CO)** — akun biaya/beban |
| Kas bertambah | Kas berkurang |

> ⚠️ Pembayaran ke **supplier obat/barang** jangan dicatat di sini. Pakai **Pembayaran Hutang** atau **Uang Muka**
> ([Bagian 25](25-hutang-supplier.md)) supaya hutang supplier ikut berkurang.

---

## 4. Koreksi & hapus transaksi Kas TU

Kolom **Aksi** di daftar hanya tampil untuk pemegang hak khusus (Role Control **Kas TU: koreksi transaksi** dan
**Kas TU: hapus transaksi**; bawaannya *Admin*, *Manager Umum*, *Supervisor Tu*). Petugas TU biasa hanya bisa
menambah.

| Aksi | Hasil | Pesan |
|---|---|---|
| **Edit** | Jendela berubah menjadi **Koreksi Penerimaan/Pengeluaran Kas #No** → **Simpan Koreksi** | *"Penerimaan kas berhasil diperbarui."* |
| **Hapus** | Konfirmasi *"Yakin ingin menghapus transaksi #…?"* | *"Transaksi berhasil dihapus."* |
| Tanpa hak | — | *"Anda tidak memiliki akses untuk mengoreksi transaksi kas."* |

> ⚠️ Koreksi **menimpa** baris lama: nama petugas pada baris itu berganti menjadi petugas yang mengoreksi, dan
> tidak ada catatan nilai sebelumnya. Bila perlu jejak, tulis alasan koreksi di **Keterangan**.

> ⚠️ Mengubah atau menghapus transaksi **bulan/tahun yang sudah dilaporkan** ikut mengubah Saldo Kas, Buku Besar,
> dan Neraca periode itu. Lakukan hanya sebelum laporan bulan tersebut diserahkan, dan sebelum tutup buku
> ([Bagian 27 §5](27-laporan-keuangan-tutup-buku.md#5-tutup-buku-tahunan)).

---

## 5. Saldo Kas

Menu **Keuangan → Saldo Kas** (judul halaman **Saldo Kas Per Tanggal**). Layar yang sama juga terbuka dari
tombol **Cek Saldo Kas** di layar kasir. Isinya: setiap akun kas milik Anda dengan saldonya.

> 📷 *Gambar menyusul:* Saldo Kas tampilan Per Shift — daftar akun kas, kolom Saldo Per tanggal / Akhir Shift (img/kas-03-saldo-kas.jpg)

| Isian | Pilihan | Maksudnya |
|---|---|---|
| **Tampilan** | **Per Shift** · **Harian** | Per Shift = saldo sampai **akhir shift** terpilih; Harian = saldo sampai akhir hari |
| **Saldo Per Tanggal** | Ketik dd/mm/yyyy | — |
| **Shift** | Shift 1/2/3 (hanya di Per Shift) | Terisi shift sekarang |
| **Cari** | Kode / nama akun | — |

Rumusnya: **saldo awal tahun** (hasil tutup buku tahun lalu) + seluruh mutasi kas sejak 1 Januari sampai
tanggal/shift itu. Mutasi kas yang terbaca: Kas TU (CI/CO), pembayaran kasir RJ/UGD/resep/RI, angsuran awal RI
dan pengembaliannya, pelunasan piutang, pembayaran & uang muka supplier, serta retur obat.
Saldo minus tampil merah — tanda ada transaksi yang tercatat di akun kas yang salah atau saldo awal belum diisi.

### Riwayat & operan shift

Klik **Riwayat** pada akun → jendela **Riwayat Transaksi**. Tampilan, tanggal, dan shift mengikuti halaman
induk (ubah di sana, bukan di jendela ini).

| Bagian | Isi |
|---|---|
| Kartu **Rekap per Jenis Transaksi** | Klik untuk membuka: jumlah transaksi dan total rupiah per jenis (per shift di tampilan Per Shift) |
| Tabel | **Tanggal · Deskripsi · Lawan Akun · Debit · Kredit · Saldo**, diapit baris saldo awal dan saldo akhir |
| **Unduh Data Excel** | Rincian transaksi + saldo awal/akhir, untuk dicocokkan di Excel |
| **Cetak Rekapan** | Per Shift: **laporan operan** satu shift (saldo awal, masuk, keluar, saldo akhir, kolom tanda tangan serah terima). Harian: rekap total per jenis transaksi sehari |

> 📷 *Gambar menyusul:* jendela Riwayat Transaksi dengan kartu Rekap per Jenis terbuka (img/kas-04-riwayat-kas.jpg)

> 📷 *Gambar menyusul:* cetakan laporan operan shift dengan kolom tanda tangan (img/kas-05-operan-shift.jpg)

> 💡 **Serah terima kas antar shift**: buka Saldo Kas **Per Shift**, pilih shift yang selesai → **Riwayat** →
> **Cetak Rekapan**. Hitung uang fisik, cocokkan dengan saldo akhir, lalu kedua petugas menandatangani kertasnya.

> ⚠️ Tombol **Edit Saldo** (mengubah saldo awal tahun dari layar ini) **sedang dinonaktifkan**. Saldo awal tahun
> dibentuk lewat **Tutup Buku Tahunan** ([Bagian 27 §5](27-laporan-keuangan-tutup-buku.md#5-tutup-buku-tahunan)).

---

## 6. Dari mana piutang muncul

Nota menjadi **piutang** ketika kasir menyimpan pembayaran **kurang dari total tagihan** — statusnya
*Cicilan (Belum Lunas)*. Untuk rawat inap, penandanya ada pada status pulang. Pasien BPJS yang tagihannya
ditanggung klaim juga menunggu di sini sampai BPJS membayar.

Sisa piutang satu nota = **total tagihan − diskon − seluruh pembayaran**. Rumus yang sama dipakai di layar
pelunasan dan di laporan Piutang Pasien, jadi angkanya selalu cocok.

| Kategori klaim | Diselesaikan di |
|---|---|
| **UMUM** (dan DOKEL) | **Pembayaran Piutang Per Pasien** — §7 |
| **BPJS** (RJ, UGD, RI terpisah) | **Pelunasan Klaim BPJS & Kronis** — §8 |
| **KRONIS** (obat kronis BPJS) | **Pelunasan Klaim BPJS & Kronis**, tab Obat Kronis — §8 |

---

## 7. Pembayaran Piutang Per Pasien

Menu **Keuangan → Pembayaran Piutang Per Pasien**.

> 📷 *Gambar menyusul:* layar Pembayaran Piutang Per Pasien — kolom kiri pasien & ringkasan, kanan daftar nota (img/kas-06-piutang-pasien.jpg)

| Langkah | Isi | Keterangan |
|---|---|---|
| 1 | **Cari Pasien** — ketik No RM / Nama / NIK / No BPJS | Seluruh nota pasien yang belum lunas tampil di kanan (**Nota Belum Lunas**) |
| 2 | Saring **Jalur** (Rawat Jalan/UGD/Rawat Inap) dan **Klaim** bila perlu | Mengganti saringan mengosongkan pilihan |
| 3 | Nyalakan sakelar tiap nota, atau **Centang semua nota** | Kotak kiri menunjukkan **Terpilih N Nota** dan rupiahnya |
| 4 | **Proses Pembayaran** | Membuka jendela **Pembayaran Piutang Pasien** |

Tiap nota menampilkan **Total · Diskon · Dibayar · Sisa Piutang**. Bila pasien tidak punya piutang muncul
*"Pasien ini tidak punya piutang."*

### Jendela pembayaran

| Isian | Isi | Keterangan |
|---|---|---|
| **Tanggal Pembayaran** * | dd/mm/yyyy hh:mm:ss | Uang dicatat masuk kas pada **tanggal ini** |
| **Shift** * | 1/2/3 | Mengikuti jam pada tanggal yang diketik |
| **Akun Kas (penerimaan)** * | Kas milik Anda | — |
| **Nominal Bayar (Rp)** * | Terisi total sisa; boleh lebih kecil | Tidak boleh melebihi total sisa: *"Melebihi total sisa piutang Rp …"* |
| **Untuk Pembayaran** | Opsional | Dicetak di kwitansi |

Klik baris nota di tabel untuk melihat **riwayat pembayarannya** (Tanggal, Akun Kas, Kasir, Nominal).

**Proses Pembayaran** → muncul **Konfirmasi Pembayaran Piutang** berisi pembagian uang ke tiap nota. Nominal
dibagi **FIFO**: nota terlama dilunasi dulu, sisanya menjadi cicilan pada nota berikutnya. Periksa di sini bila
salah ketik (mis. 30.000 tertulis 300.000) sebelum menyetujui.

> 📷 *Gambar menyusul:* dialog Konfirmasi Pembayaran Piutang — nota yang LUNAS dan yang masih bersisa (img/kas-07-konfirmasi-piutang.jpg)

Setelah disetujui: *"Pembayaran Rp … berhasil — N nota lunas, M nota cicilan."* dan kwitansi siap dicetak.

| Pesan | Sebab |
|---|---|
| *"Centang dulu nota yang akan dibayar."* | Belum ada nota terpilih |
| *"Semua nota terpilih sudah lunas / diproses user lain."* | Petugas lain sudah memproses lebih dulu — muat ulang |
| *"Nominal bayar (Rp …) melebihi total sisa piutang saat ini (Rp …)."* | Sisa berubah sejak jendela dibuka |

### Cetak ulang & hapus pembayaran salah

Di tabel riwayat tiap baris punya **cetak ulang kwitansi** dan **Hapus Pembayaran (salah bayar)**. Hapus hanya
tampil bila:

- Anda memegang hak **Piutang: hapus pembayaran salah** (bawaan *Admin*, *Manager Umum*, *Supervisor Tu*);
- pembayaran itu dibuat **dari menu piutang** (bukan bayar kasir saat pulang, bukan angsuran awal RI);
- tanggal bayarnya **tahun berjalan**.

> ⚠️ Peringatan di dialog hapus berlaku sungguhan: baris kas **dihapus**, sehingga Saldo Kas, laporan operan,
> dan Buku Besar pada **tanggal & shift bayar aslinya** ikut berubah mundur. Nota kembali menjadi piutang.
> Pastikan uangnya memang dikembalikan / tidak pernah diterima. Pembayaran yang dibuat kasir saat pulang
> dibatalkan lewat **Batal Transaksi** di kasir, bukan di sini.

---

## 8. Pelunasan Klaim BPJS & Kronis

Menu **Keuangan → Pelunasan Klaim BPJS & Kronis**. Dipakai saat dana klaim BPJS bulan tertentu sudah masuk.

> 📷 *Gambar menyusul:* tab BPJS Rawat Jalan, Bulan Klaim, tombol Centang semua di halaman ini dan Proses & Lunaskan (img/kas-08-pelunasan-bpjs.jpg)

| Langkah | Isi |
|---|---|
| 1 | Pilih tab: **BPJS Rawat Jalan** · **BPJS UGD** · **BPJS Rawat Inap** · **Obat Kronis** |
| 2 | **Bulan Klaim** (mm/yyyy). Ringkasan *"Piutang … : Rp … · N transaksi"* tampil |
| 3 | Centang nota satu per satu, atau **Centang semua di halaman ini** (25/50/100 per halaman); **Kosongkan** membatalkan pilihan |
| 4 | **Proses & Lunaskan** → jendela **Pelunasan Klaim (Bundel)** |
| 5 | Isi Tanggal, Shift, Akun Kas (rekening penerima dana BPJS) → **Proses Pembayaran** → konfirmasi |

Bedanya dengan per pasien:

- **Nominal tidak bisa diketik.** *"Mode bundel: seluruh nota tercentang dilunasi, nominal mengikuti sisa saat
  diproses."*
- Tab RJ/UGD/RI dipisah karena klaim BPJS diajukan dan dibayar terpisah per jalur; tab **Obat Kronis**
  mencakup semua jalur. Pindah tab atau bulan **mengosongkan pilihan**, jadi satu proses tidak pernah
  mencampur jalur.

> ⚠️ Layar ini masih tahap awal (buka **Catatan: fitur ini masih tahap awal** di layar). **Selisih bayar klaim belum bisa dicatat**: bila
> BPJS membayar kurang dari tagihan RS, **jangan** centang nota itu di sini — selesaikan lewat **Pembayaran
> Piutang Per Pasien** yang nominalnya bebas. Skema bundel Obat Kronis juga belum final.

---

## 9. Laporan Piutang Pasien

Menu **Laporan Keuangan → Piutang Pasien (Cicilan / Bon)** — hanya baca.

| Isian | Keterangan |
|---|---|
| **Pencarian** | Nama / No RM |
| **Bulan** | RJ/UGD: tanggal kunjungan; RI: tanggal pulang. Kosongkan untuk semua bulan |
| **Jalur**, **Klaim** | Sama dengan layar pelunasan |
| **Unduh Excel** | Piutang sesuai saringan; tanggal ekspor tercatat di tiap baris |

Tombol pada baris membuka rincian **Administrasi** pasien dalam mode baca saja — berguna untuk menjelaskan
rincian tagihan saat pasien datang melunasi.

> 📷 *Gambar menyusul:* laporan Piutang Pasien dengan filter Klaim UMUM dan tombol Unduh Excel (img/kas-09-laporan-piutang.jpg)

---

## Ceklis

- [ ] Setiap petugas TU/kasir sudah diberi akun kas di **User Control → Kelola Akun Kas** dan EMP ID terisi
- [ ] Akun CI dan CO yang dipakai rumah sakit sudah muncul di pilihan form Kas TU
- [ ] Penerimaan & pengeluaran di luar pelayanan dicatat hari itu juga, dengan shift yang benar
- [ ] Setiap pergantian shift: **Saldo Kas → Per Shift → Riwayat → Cetak Rekapan**, dihitung & ditandatangani
- [ ] Saldo kas tidak ada yang minus tanpa penjelasan
- [ ] Piutang pasien umum dilunasi lewat **Pembayaran Piutang Per Pasien** (bukan dicatat manual di Kas TU)
- [ ] Dana klaim BPJS yang masuk dilunasi per bulan dan per jalur; klaim yang dibayar kurang tidak dibundel
- [ ] Salah bayar piutang dihapus oleh pengawas keuangan **di tahun yang sama**
- [ ] Laporan Piutang Pasien diunduh tiap akhir bulan untuk arsip

Berikutnya: [Bagian 27 — Laporan Keuangan & Tutup Buku](27-laporan-keuangan-tutup-buku.md).
