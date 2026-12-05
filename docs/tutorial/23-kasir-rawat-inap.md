# Tutorial SIRUS — Bagian 23: Kasir Rawat Inap

> Untuk **petugas kasir / TU** (role *Tu*), **Supervisor TU**, **Manager Umum**, dan **Admin**. Bagian ini membahas
> tagihan pasien rawat inap: rincian biaya per kamar, angsuran awal (titipan), resep inap yang dibayar per lembar,
> proses pulang & pelunasan, bon/piutang, cetak kwitansi, pembatalan, dan kunci data.
>
> Sebelumnya: [Bagian 22 — Kasir Rawat Jalan & UGD](22-kasir-rj-ugd.md) · Sisi klinis pulang:
> [Bagian 10 — Pulang Rawat Inap](10-pulang-rawat-inap.md).

Berbeda dengan RJ/UGD yang dibayar sekali, tagihan rawat inap **terkumpul selama berhari-hari** dan ditutup saat
pulang. Kasir RI bekerja di dua menu:

| Menu | Untuk | Satuan kerja |
|---|---|---|
| **Kasir → Pasien Rawat Inap** | Administrasi tagihan, angsuran awal, **proses pulang** | Per pasien (per rawat inap) |
| **Kasir → Resep Inap** | Membayar resep apotek selama dirawat, atau mengalihkannya ke tagihan pulang | Per lembar resep |

Keduanya juga ada sebagai tab di **Kasir → Antrian Kasir** ([Bagian 22 §10](22-kasir-rj-ugd.md#10-halaman-antrian-kasir-gabungan)).

```
 Admisi / Transfer UGD ──►  DIRAWAT  (biaya terkumpul: visit, tindakan, lab, rad, obat, kamar …)
                               │   ├─ Angsuran Awal (titipan)        ─► kas masuk
                               │   └─ Resep Inap: Lunas / Bon Resep  ─► kas masuk / ikut tagihan
                               ▼
                 Kasir Pulang: 1 Tgl Pulang → 2 Hari Kamar → 3 Tagihan → 4 Bayar
                               │
                               ▼
                 PULANG  (Lunas / Bon)  ──►  Cetak Kwitansi
                               └─ Bon ─► Piutang (menu Keuangan)
```

---

## 1. Daftar Pasien Rawat Inap

**Kasir → Pasien Rawat Inap** (judul layar *Pasien Rawat Inap — Kasir*).

![Daftar Pasien Rawat Inap — kasir dengan filter status, klaim, bangsal](img/ksrri-01-daftar-pasien-ri.jpg)

| Filter | Pilihan |
|---|---|
| **Pencarian** | No RM, nama pasien, no SEP, dokter (minimal 2 huruf) |
| **Status** | **Dirawat** (default) · **Pulang** · Semua |
| **Klaim** | Semua · Umum · BPJS |
| **Bangsal** | Bangsal yang sedang berisi pasien |

Kolom **Administrasi** menampilkan tanggal masuk, tanggal pulang, lama rawat (hari kalender), dan nama petugas yang
menandai administrasi. Filter *Pulang* diurutkan dari tanggal pulang terbaru.

**Menu ••• per pasien:**

| Pilihan | Siapa | Kapan |
|---|---|---|
| **Administrasi** — *Tagihan & pembayaran* | Tu, Supervisor TU, Manager Umum, Admin | Selalu (terkunci baca saja setelah pulang) |
| **Pindah Kamar** | Mr, Admin, Perawat, Tu | Hanya selama dirawat ([Bagian 8 §6](08-admisi-rawat-inap.md#6-pindah-kamar)) |
| **Ubah Data Kunjungan** — *Koreksi klaim* | Tu, Supervisor TU, Manager Umum, Admin | Hanya selama dirawat |

**Ubah Data Kunjungan** di rawat inap hanya mengganti **jenis klaim**; nilai lama → baru tercatat di Log Aktivitas.
SEP tidak dibuat dari sini — bila klaim diganti ke BPJS, buat SEP lewat Pendaftaran Ubah. Pesan
*"Pasien sudah tidak dirawat, data tidak bisa diubah."* berarti pasien sudah pulang.

---

## 2. Administrasi Rawat Inap: rincian biaya

**••• → Administrasi** membuka **Administrasi Rawat Inap**. Kotak **Total Tagihan** di kanan atas bisa diklik untuk
melihat rincian per pos.

![Administrasi Rawat Inap — Total Tagihan dibuka dan deretan 15 tab](img/ksrri-02-administrasi-ri.jpg)

| Tab | Isi | Catatan |
|---|---|---|
| **Visit**, **Konsul** | Kunjungan & konsul dokter | Tarif per kelas kamar |
| **Jasa Medis**, **Jasa Dokter** | Tindakan | Harga × qty |
| **Laboratorium**, **Radiologi** | Order penunjang | Hanya tampil — kelola di modul penunjang |
| **Trf UGD/RJ** | Biaya bawaan pasien transfer | Hanya tampil ([Bagian 12](12-transfer-antar-unit.md)) |
| **Lain-Lain** | Biaya lain | — |
| **Tindakan Operasi** | Hasil *Trf Biaya* kamar operasi | Hanya tampil ([Bagian 11](11-kamar-operasi.md)) |
| **Kamar** | Riwayat kamar: tarif kamar, perawatan, pelayanan umum × hari | Lihat bagian 3 |
| **Bon Resep** | Resep inap yang belum/kurang dibayar | Terisi dari **Resep Inap** (bagian 5) |
| **Return Obat** | Obat dikembalikan — **mengurangi** tagihan | — |
| **Obat Pinjam** | Obat yang dicatat langsung di tab ini (di luar resep apotek) | — |
| **Angsuran Awal** | Titipan selama dirawat | Bagian 4 |
| **Kasir Pulang** | Proses pulang & pembayaran | Bagian 6 |

Rincian di tab Kasir Pulang juga menampilkan **Admin RI** dan **Admin Usia 14+** — biaya admin rawat inap yang
ditetapkan saat admisi/transfer.

### Mengisi Visit, Konsul, Jasa Medis, Jasa Dokter & Lain-Lain

Pola isinya sama dengan rawat jalan (form kiri, daftar kanan, **Enter** di kolom terakhir untuk menyimpan,
🗑 untuk hapus — [Bagian 22 §4](22-kasir-rj-ugd.md#4-administrasi-membaca-tagihan)). Bedanya di rawat inap:

| Tab | Isian | Tarif otomatis |
|---|---|---|
| **Visit** | **Dokter** → **Tanggal Kunjungan** (terisi jam sekarang; tombol ↻ untuk memperbarui) → **Tarif Kunjungan** | Dari master tarif visit dokter **per kelas kamar** pasien, kolom BPJS/umum sesuai klaim |
| **Konsul** | **Dokter** → **Tanggal Konsul** → **Tarif** | Sama, dari tarif konsul dokter per kelas |
| **Jasa Medis** | **Tanggal** → jasa → **Tarif** → **Qty** (1–100) | Tarif per kelas kamar (lencana di atas form, mis. *KELAS SATU • BPJS*) |
| **Jasa Dokter** | **Tanggal** → **Dokter** → jasa → **Tarif** → **Qty** (1–100) | Tarif per kelas kamar sesuai klaim |
| **Lain-Lain** | **Tanggal** → item → **Keterangan** → **Tarif** | Dari master lain-lain |

![Visit — dokter dipilih, tarif kunjungan terisi dari kelas kamar](img/adm-05-visit-ri.jpg)

![Jasa Medis rawat inap — kelas & klaim tampil di atas form, daftar dengan Qty](img/adm-06-jasa-medis-ri.jpg)

- Tarif bila kamar pindah kelas: tarif mengikuti **kelas kamar saat baris ditambahkan**. Baris lama tidak dihitung ulang.
- Jasa Medis / Jasa Dokter berpaket: setiap 1 qty menambah **satu set paket** obat/lain-lain — karena itu Qty dibatasi 100.
- **Tanggal** tiap baris = tanggal tindakan sebenarnya; isi sesuai waktu tindakan, bukan waktu input.

### Obat Pinjam & Return Obat

| Tab | Gunanya | Efek ke tagihan |
|---|---|---|
| **Obat Pinjam** | Obat/alkes yang dipakai pasien tetapi **tidak** lewat resep apotek (mis. dipinjam dari stok ruangan saat darurat). Isian: **Tanggal** → **Produk** → **Harga** (dari harga jual master) → **Qty** | **Menambah** tagihan |
| **Return Obat** | Obat dari resep yang **tidak terpakai** dan dikembalikan. Isian sama: tanggal, produk, harga, qty | **Mengurangi** tagihan (subtotal merah, minus) |

![Obat Pinjam rawat inap](img/adm-07-obat-pinjam-ri.jpg)

**Mengirim return ke Apotek** — stok obat return baru benar-benar kembali setelah dikirim:

1. Hanya bisa **setelah pasien pulang** (Kasir Pulang selesai). Sebelum itu: *"Transaksi RI belum selesai — return
   baru bisa dikirim ke Apotek setelah pasien pulang."* — supaya tidak ada return susulan sesudah dikirim.
2. Tab **Return Obat** → **Kirim Return ke Apotek**.
3. Pilih **Ruangan asal stok** (filter Semua / Medis / Non-Medis, lalu ketik kode/nama ruangan) — ruangan tempat
   obat itu disimpan. Gudang Medis dan Apotek tidak boleh dipilih.
4. Periksa daftar produk & qty → **Kirim ke Apotek** → *"Return obat dikirim ke Apotek."*

![Daftar return obat pasien pulang dengan tombol Kirim Return ke Apotek](img/adm-08-return-obat-ri.jpg)

![Jendela Kirim Return ke Apotek — pilih ruangan asal stok](img/adm-09-kirim-return-ri.jpg)

SIRUS membuat dua transfer stok sekaligus: **ruangan asal → Gudang Medis → Apotek**. Kolom **Transfer** di daftar
return menampilkan nomornya. Salah kirim: **Batal Kirim** → **Ya, batalkan** membatalkan kedua transfer (*"Kirim return dibatalkan —
transfer stok dibatalkan."*). Baris return yang sudah dikirim tidak bisa dihapus: *"Return ini sudah dikirim ke
Apotek — tekan Batal Kirim dulu."*

---

## 3. Tab Kamar: hari & tarif per kelas

Setiap kali pasien masuk atau **pindah kamar**, satu baris kamar ditambahkan dan tarif kamar tujuan **disalin** ke
baris itu ([Bagian 15 §3](15-master-kamar.md#3-kamar)). Karena tarif ikut kamar dan kamar ikut kelas, pasien yang
pindah kelas ditagih sesuai kelas di masing-masing baris.

![Tab Kamar — kolom Mulai, Selesai, Hari, Kamar/Hr, Prwtn/Hr, CS/Hr, Subtotal](img/ksrri-03-tab-kamar.jpg)

| Kolom | Bisa diubah | Keterangan |
|---|---|---|
| **Mulai** / **Selesai** | Ya | Hari dihitung ulang dari rentang baru. Selesai dikosongkan = kamar aktif lagi |
| **Hari** | Ya | Boleh **0** untuk kamar transit yang tidak ditagih: *"Hari berhasil diubah menjadi 0 hari."* |
| **Kamar/Hr**, **Prwtn/Hr**, **CS/Hr** | Ya | Tarif per hari baris itu saja: *"Tarif kamar berhasil diubah menjadi Rp …"* |
| **Subtotal** | — | (Kamar + Perawatan + CS) × Hari |

Selama pasien dirawat dan kamar terakhir belum ditutup, hari **berjalan otomatis** sampai hari ini. Semua perubahan
tercatat di Log Aktivitas.

| Pesan | Arti |
|---|---|
| *"Tanggal Selesai tidak boleh lebih kecil dari tanggal Mulai."* | Periksa tanggal |
| *"Sudah ada kamar aktif lain — tutup dulu kamar tersebut."* | Satu pasien hanya boleh satu kamar aktif |

> ⚠️ Ikon hapus baris kamar (*"Hapus data kamar ini?"*) menghapus riwayat kamar beserta tagihannya. Untuk pindah
> kamar, pakai tombol **Pindah Kamar**, bukan menghapus lalu menambah.

---

## 4. Angsuran Awal (titipan)

Uang yang dibayar pasien **selama dirawat**, sebelum pulang. Tab **Angsuran Awal**:

![Tab Angsuran Awal — form Tanggal Terima, Shift, Akun Kas, Nominal dan daftar titipan](img/ksrri-04-angsuran-awal.jpg)

| Isian | Keterangan |
|---|---|
| **Tanggal Terima** | Default sekarang (tombol jam untuk menyetel ulang) |
| **Shift** | Mengikuti jam, bisa dipilih manual |
| **Akun Kas** | Kas penerima. Dipertahankan untuk titipan berikutnya |
| **Nominal (Rp)** | Lebih dari 0 |

Simpan → *"Angsuran awal Rp … diterima."* dan **kwitansi titipan langsung tercetak**. Cetak ulang lewat ikon cetak di
barisnya.

| Aksi | Siapa | Syarat |
|---|---|---|
| Terima titipan | Tu, Supervisor TU, Admin | Pasien masih dirawat. Ditolak: *"Hanya petugas kasir (Tu) yang dapat menerima angsuran awal."* |
| Hapus titipan | Admin, Manager Umum, Supervisor TU | Pasien masih dirawat. Konfirmasi *"… Pastikan uang sudah dikembalikan / salah entri."* |

> 💡 Titipan langsung masuk kas pada tanggal terima (jurnal **ANGSURAN AWAL**). Setelah pasien pulang, tab ini terkunci:
> *"Pasien sudah pulang, angsuran awal tidak bisa ditambah."*

---

## 5. Resep Inap: bayar per resep atau jadikan Bon

**Kasir → Resep Inap** (judul layar *Resep Inap*) menampilkan resep apotek pasien rawat inap per tanggal.

![Daftar Resep Inap — No SLS, dokter, klaim, status Antrian/Selesai](img/ksrri-05-resep-inap.jpg)

Filter: pencarian, **Tanggal**, **Status** (**Antrian** / **Selesai**), **Shift**, **Dokter**, Auto Refresh.
Menu •••: **Administrasi** dan **Ubah Data Resep** (*Tanggal & shift*, hanya saat Antrian dan pasien belum pulang).

**Administrasi** membuka **Administrasi Kasir Pasien** dengan dua tab: **Obat** (koreksi obat selama belum diproses)
dan **Kasir**. Total = obat + **Jasa Karyawan** (bisa diubah oleh Tu, Supervisor TU, Manager Umum, Admin).

| Bayar | Hasil | Pesan |
|---|---|---|
| ≥ Total | Resep **Lunas**, uang masuk kas | *"Transaksi LUNAS tersimpan."* |
| < Total (termasuk 0) | Resep **Selesai**, kekurangannya masuk tab **Bon Resep** di tagihan pulang | *"Transaksi tersimpan. Sisa Rp … masuk Bon Inap."* |

Setelah posting, kwitansi resep langsung tercetak. **Batal Transaksi** (Admin, Manager Umum, Supervisor TU)
mengembalikan resep ke Antrian dan menghapus Bon Inap-nya — *"Yakin ingin membatalkan transaksi ini? Bon Inap
(jika ada) akan dihapus."*

> ⚠️ Resep inap **tidak bisa** diproses atau dibatalkan setelah pasien pulang: *"Pasien sudah pulang, transaksi tidak
> dapat diproses."* Selesaikan semua resep berstatus Antrian **sebelum** proses pulang.

---

## 6. Kasir Pulang: empat langkah

Tab **Kasir Pulang**. Langkah dikerjakan berurutan; isian pembayaran baru aktif setelah langkah 1 & 2 selesai.

![Tab Kasir Pulang — langkah 1 dan 2 selesai (hijau), langkah 3 Tagihan Akhir](img/ksrri-06-kasir-pulang-langkah.jpg)

### Langkah 1 — Proses Tanggal Pulang & Perhitungan Kamar

Isi **Tanggal Pulang** (`dd/mm/yyyy hh:mm:ss`, tombol jam = sekarang) → **Proses Tgl Pulang**. Kamar terakhir ditutup
pada tanggal itu dan hari dihitung otomatis (dibulatkan ke atas, minimal 1; kamar ber-Hari 0 tetap 0):
*"Tanggal pulang & perhitungan kamar berhasil diproses."*

Ternyata salah tanggal atau masih pindah kamar? Tombol **Ulangi** membuka lagi kamar terakhir: *"Kamar terakhir dibuka
lagi. Proses Tgl Pulang bisa diulang."*

### Langkah 2 — Periksa Hari Kamar yang Diakui

Klik **Buka tab Kamar**, periksa kolom Hari tiap baris (mis. menginap kurang dari 24 jam diakui 1 hari, kamar transit 0),
lalu kembali dan klik **Hari kamar sudah benar — lanjut**.

### Langkah 3 — Tagihan Akhir

| Baris | Arti |
|---|---|
| **Rincian Tagihan** | 15 pos: Visit, Konsul, Jasa Medis, Jasa Dokter, Laborat, Radiologi, Kamar, Lain-Lain, Tindakan Operasi, Bon Resep, Obat Pinjam, Trf UGD/RJ, Admin RI, Admin Usia 14+, Rtn Obat (−) |
| **Subtotal Biaya** | Jumlah semua pos |
| **Diskon** *(dapat diubah)* | Potongan rupiah |
| **Total Tagihan** | Subtotal − Diskon |
| **Angsuran Awal** | Total titipan (bila ada), rinciannya di samping |
| **Sisa Tagihan** / **Kelebihan Titipan** | Uang yang masih ditagih — atau yang harus **dikembalikan** ke pasien |

### Langkah 4 — Pembayaran Pasien Pulang

![Langkah 4 — Keterangan Keluar, Akun Kas, Nominal Bayar dengan tombol Isi total](img/ksrri-07-pembayaran-pulang.jpg)

| Isian | Keterangan |
|---|---|
| **Keterangan Keluar** * | Cara pasien keluar (pilih dari daftar) |
| **Akun Kas** * | Kas penerima |
| **Nominal Bayar** * | **TOTAL tagihan**, bukan sisa. Tombol **Isi total** mengisinya otomatis |
| **Proses Pulang** | Hanya Tu & Admin. Enter di Nominal Bayar juga memproses |

> 🛑 **Ada angsuran awal? Tetap ketik TOTAL tagihan.** Sistem menganggap titipan **dikembalikan dulu** ke pasien
> (jurnal *PENGEMBALIAN ANGSURAN AWAL*), lalu pasien membayar seluruh tagihan. Uang fisik yang diterima = total −
> titipan. Contoh: tagihan Rp 3.000.000, titipan Rp 1.000.000 → ketik **3.000.000**, terima uang Rp 2.000.000.
> Nominal di bawah titipan ditolak: *"Nominal Bayar adalah TOTAL tagihan termasuk titipan — minimal Rp …"*.

| Nominal Bayar | Hasil | Pesan |
|---|---|---|
| ≥ Total Tagihan | **Lunas** | *"Pembayaran lunas berhasil. Pasien dinyatakan pulang."* |
| < Total Tagihan | **Bon/Hutang** — kekurangan menjadi piutang | *"Pembayaran bon/hutang berhasil. Pasien dinyatakan pulang."* |

Badge di bawah tombol memberi tahu sebelumnya: *"… sebagai LUNAS"* atau *"… sebagai BON/HUTANG (masuk piutang
pasien)"*. Untuk pasien **BPJS**, tagihan yang ditanggung BPJS diproses sebagai Bon dan dilunasi per bulan di
**Keuangan → Pelunasan Klaim BPJS & Kronis**.

**Proses Pulang ditolak** bila:

| Pesan | Yang dilakukan |
|---|---|
| *"Hasil Laborat RI belum selesai, proses pulang tidak bisa dilakukan."* | Laboratorium menyelesaikan hasil / membatalkan order |
| *"… transaksi Kamar Operasi … Proses pulang tidak bisa dilakukan."* | Kamar operasi menekan **Trf Biaya** |
| *"Data perhitungan kamar belum diproses. Klik "Proses Tgl Pulang" terlebih dahulu."* | Langkah 1 |
| *"Periksa hari kamar (langkah 2) lalu klik "Hari kamar sudah benar" terlebih dahulu."* | Langkah 2 |
| *"Keterangan keluar belum diisi."* / *"Akun kas belum dipilih."* / *"Kolom Bayar masih kosong."* | Lengkapi langkah 4 |

Tanggal kas pelunasan = **Tanggal Pulang** yang diproses di langkah 1; shift = shift saat tombol ditekan.

---

## 7. Setelah pulang: kunci & cetak

Status pasien menjadi **Pulang**, bed kosong, dan seluruh Administrasi **terkunci**. Spanduk merah menampilkan
*"Pasien sudah pulang (LUNAS) — transaksi terkunci."* (atau *BON/HUTANG*). Semua tab tinggal baca saja: tambah,
ubah, hapus ditolak dengan *"Pasien sudah pulang, transaksi terkunci."*

Tombol cetak di kanan bawah **hanya muncul setelah pulang**:

| Tombol | Isi |
|---|---|
| **Cetak Kwitansi (Detail)** | Semua pos beserta rinciannya |
| **Cetak Kwitansi (Ringkas)** | Per pos biaya |
| **Cetak Rincian Obat** | Obat pinjam + resep selama dirawat |

![Footer Administrasi RI setelah pulang — tiga tombol cetak](img/ksrri-08-cetak-kwitansi.jpg)

Riwayat pelunasan tampil di tabel **Riwayat Pembayaran Pulang**.

---

## 8. Bon pulang & piutang

Sisa bon dilunasi kemudian di **Kasir → Antrian Kasir → Pembayaran Piutang Pasien** (atau **Keuangan → Pembayaran
Piutang Per Pasien**) untuk pasien umum, dan **Keuangan → Pelunasan Klaim BPJS & Kronis** (tab RI) untuk klaim BPJS.
Begitu lunas, status bayar pasien berubah menjadi Lunas. Daftar seluruh bon: **List Piutang Pasien**.

Rumus sisa piutang RI = Total Tagihan − semua pelunasan (pembayaran pulang + pembayaran piutang). Angsuran awal tidak
dikurangkan lagi karena sudah termasuk di Nominal Bayar.

---

## 9. Membatalkan

| Tombol | Di mana | Membatalkan | Siapa |
|---|---|---|---|
| **Ulangi** (langkah 1) | Kasir Pulang | Tanggal pulang & hari kamar terakhir | Petugas kasir, selama belum Proses Pulang |
| **Batal Transaksi** (spanduk merah) | Kasir Pulang, setelah pulang | **Proses pulang** — pasien kembali **Dirawat** | Admin, Manager Umum, Supervisor TU |
| **Batal Inap** | Kasir Pulang, bagian bawah | **Pendaftaran rawat inap** — status **Batal** | Sama |
| **Batal Transaksi** | Resep Inap → Administrasi → Kasir | Pembayaran satu resep | Sama |

![Spanduk pasien sudah pulang dengan tombol Batal Transaksi](img/ksrri-09-batal-pulang.jpg)

### Batal Transaksi Pulang

Konfirmasi *"Yakin ingin membatalkan? Status pasien akan dikembalikan ke Rawat Inap dan data payment dihapus."* →
*"Transaksi berhasil dibatalkan. Status pasien kembali ke Rawat Inap."*

- Semua pelunasan dihapus, diskon/keterangan keluar/tanggal pulang dikosongkan, kamar terakhir dibuka lagi (hari
  berjalan kembali). Kasir mengulang dari langkah 1.
- **Angsuran awal tetap tersimpan.**
- Ditolak bila return obat sudah dikirim ke apotek: *"Return obat sudah dikirim ke Apotek (Transfer #…). Tekan Batal
  Kirim di tab Return Obat dulu."*

- Ditolak bila bon sudah dilunasi/dicicil lewat menu Piutang (bayaran bertanggal sesudah tanggal pulang): *"Sudah ada
  N pembayaran piutang sesudah pulang. Hapus dulu lewat Keuangan → Pembayaran Piutang Per Pasien (mulai yang terbaru),
  lalu ulangi Batal Transaksi."*

> ⚠️ Proses Pulang dan Batal Transaksi Pulang **tidak** tercatat di Log Aktivitas. Catat alasan pembatalan di buku
> serah-terima kasir.

### Batal Inap

Hanya untuk pasien yang **masih dirawat**, **bukan hasil transfer**, dan **belum punya transaksi apa pun** (visit,
konsul, tindakan, lab, radiologi, operasi, obat, lain-lain, angsuran awal). Hasil: *"Inap berhasil dibatalkan (status
Batal)."* — bed dibebaskan, data tidak dihapus.

| Pesan | Yang dilakukan |
|---|---|
| *"Status bukan Dirawat. Batalkan transaksi pulang lebih dulu."* | Urutan: Batal Transaksi → Batal Inap |
| *"RI ini berasal dari transfer UGD/RJ. Gunakan "Batal Transfer" di kasir asal."* | Batal Transfer RI di Administrasi UGD ([Bagian 12 §6](12-transfer-antar-unit.md#6-tiga-model-batal-sering-tertukar)) |
| *"RI sudah ada transaksi (visit/obat/lab/dll). Batal inap tidak bisa dilakukan."* | Hapus transaksi yang keliru dulu |

### Salah membatalkan: Kembalikan ke Dirawat

Inap yang terlanjur **Batal** dihidupkan lagi dari **Kasir → Daftar Kasir RI**. Daftar ini tidak punya filter
Batal: pilih status **Semua**, cari nama atau No RM pasien, lalu di kolom Aksi baris berlabel **Batal** (di bawah menu titik-3) klik **Kembalikan ke Dirawat** → **Ya, kembalikan**. Status kembali **Dirawat** dan kamar
terakhir dibuka lagi (hari kamar berjalan kembali). Hasil: *"Inap dikembalikan ke status Dirawat."*

Siapa: **Admin, Manager Umum, Supervisor TU**, sama dengan yang boleh Batal Inap. Setiap pemakaian dicatat di log admin.

![Daftar Kasir RI baris Batal dengan tombol Kembalikan ke Dirawat](img/ksrri-10-kembalikan-dirawat.jpg)

| Pesan | Yang dilakukan |
|---|---|
| *"Pasien sedang dirawat di admisi lain (No. RI …)."* | Pasien sudah didaftarkan ulang; pakai admisi baru itu |
| *"Pasien sedang dalam status … — selesaikan kunjungan itu dulu."* | Pasien sedang di RJ/UGD; selesaikan dulu |
| *"Bed …/… sudah ditempati pasien lain (No. RI …). Kosongkan / pindahkan dulu."* | Pindahkan salah satu pasien ke bed lain dulu |

---

## 10. Efek ke kas, piutang & jurnal

| Kejadian | Kas | Jurnal |
|---|---|---|
| Terima **angsuran awal** | Masuk pada tanggal terima | **ANGSURAN AWAL** |
| Resep inap **Lunas** | Masuk saat posting | **BAYAR_RESEP** |
| Resep inap **Bon** | — | Saat pasien pulang: **TRF PIUTANG RESEP ke INAP** (ikut tagihan pulang) |
| **Proses Pulang** | Pelunasan masuk pada tanggal pulang | Pendapatan RI per pos (kamar, visit, jasa, obat, …) diakui; **PENGEMBALIAN ANGSURAN AWAL**; **BAYAR_RI**; biaya transfer → **TRF PIUTANG UGD ke INAP** |
| **Bon** pulang | Sebesar Nominal Bayar | Sisanya tetap piutang |
| **Batal Transaksi Pulang** | Pelunasan dihapus | Pasien kembali Dirawat → pendapatan RI keluar dari jurnal |

> 💡 Pendapatan rawat inap baru masuk laporan keuangan saat pasien **Pulang**. Pasien yang lama tidak diproses pulang
> membuat laporan bulan berjalan tampak kurang.

---

## Ceklis

- [ ] Daftar **Pasien Rawat Inap**: pasien yang pulang hari ini sudah ditemukan, klaimnya benar
- [ ] Semua resep di **Resep Inap** sudah Lunas atau Bon (tidak ada yang tertinggal di Antrian)
- [ ] Order lab selesai & biaya kamar operasi sudah dikirim
- [ ] Tab **Kamar**: riwayat kamar dan tarif per kelas sesuai, kamar transit ber-Hari 0
- [ ] Langkah 1 **Proses Tgl Pulang** dengan tanggal pulang yang benar
- [ ] Langkah 2 hari kamar diperiksa → **Hari kamar sudah benar — lanjut**
- [ ] Diskon (bila ada), **Keterangan Keluar**, **Akun Kas** diisi
- [ ] Nominal Bayar = **TOTAL tagihan** (pakai **Isi total**), uang fisik = total − titipan
- [ ] Kwitansi Detail/Ringkas dicetak dan diserahkan
- [ ] Bon pulang tercatat di **List Piutang Pasien**
- [ ] Pembatalan memakai tombol yang tepat: pulang → **Batal Transaksi**; tidak jadi rawat → **Batal Inap**; pasien transfer → **Batal Transfer RI** di UGD

Berikutnya: [Bagian 24 — Gudang & Stok](24-gudang-stok.md).
