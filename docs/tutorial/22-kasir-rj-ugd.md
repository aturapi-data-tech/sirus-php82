# Tutorial SIRUS — Bagian 22: Kasir Rawat Jalan & UGD

> Untuk **petugas kasir / TU** (role *Tu*), **Supervisor TU**, **Manager Umum**, dan **Admin**. Bagian ini membahas
> antrian kasir rawat jalan dan UGD, cara membaca rincian tagihan, diskon, pembayaran lunas maupun sebagian,
> cetak kwitansi, tiga macam pembatalan, serta apa yang terjadi pada kas, piutang, dan jurnal.
>
> Sebelumnya: [Bagian 21 — Apotek UGD & Resep Rawat Inap](21-apotek-ugd-resep-ri.md).

Kasir RJ dan kasir UGD memakai layar yang **hampir sama**. Perbedaannya hanya pada pasien yang ditampilkan,
tab **Transfer** di UGD, dan arah pemindahan pasien (RJ → UGD, UGD → Rawat Inap).

```
 Pelayanan (EMR, apotek, lab, radiologi)  ──  biaya tercatat otomatis
        │
        ▼
 Antrian Kasir RJ / UGD  ──►  ••• → Administrasi
        │                          ├─ tab biaya (jasa, obat, lab, rad, operasi, lain-lain)
        │                          └─ tab Kasir: Diskon → Bayar → Akun Kas → Post Transaksi
        ▼
 Selesai (Lunas / cicilan)  ──►  Cetak Kwitansi
        │
        └─ sisa cicilan / klaim BPJS  ──►  Piutang (dilunasi di menu Keuangan)
```

---

## 1. Persiapan akun kasir

Sebelum menerima uang, akun Anda harus siap. Bila belum, tombol **Post Transaksi** menolak dengan pesan:

| Pesan | Sebab | Yang membereskan |
|---|---|---|
| *"Akun kas anda belum terkonfigurasi. Hubungi administrator."* | Akun belum diberi kas/bank yang boleh dipakai | Admin: **User Control → Kelola Kas** ([Bagian 13](13-urutan-master.md)) |
| *"EMP ID belum diisi di profil user. Hubungi administrator."* | Kolom **Karyawan (EMP ID)** di akun kosong | Admin: **User Control** |
| *"Anda tidak memiliki akses untuk memposting transaksi."* | Peran Anda tidak berhak posting | Posting hanya untuk **Tu** dan **Admin** |

> 💡 Daftar **Akun Kas** yang muncul di kasir hanya kas yang diberikan ke akun Anda. Kasir RJ, UGD, dan RI
> memakai daftar yang sama.

---

## 2. Menu kasir

Semua menu ada di kelompok **Kasir** pada sidebar:

| Menu | Isi |
|---|---|
| **Kasir → Antrian Kasir RJ** | Pasien poli hari terpilih |
| **Kasir → Antrian Kasir UGD** | Pasien UGD hari terpilih |
| **Kasir → Antrian Kasir** | Halaman gabungan bertab (lihat bagian 10) |

> 📷 *Gambar menyusul:* layar Antrian Kasir RJ dengan toolbar filter dan daftar pasien (img/ksr-01-antrian-kasir-rj.jpg)

**Toolbar** (pilihan tersimpan selama sesi login):

| Filter | Pilihan | Catatan |
|---|---|---|
| **Pencarian** | No RJ, No RM, nama, dokter | Minimal 2 huruf |
| **Tanggal** | Default hari ini | Satu tanggal kunjungan |
| **Status** | **Antrian** · **Selesai** · **Batal** · **Transfer UGD** (UGD: **Transfer Inap**) | Default *Antrian* = belum dibayar |
| **Klaim** | Semua · BPJS · **BPJS ada bayar** · UMUM | *BPJS ada bayar* = pasien BPJS yang ternyata punya uang masuk kas |
| **Shift**, **Dokter** | — | Jumlah pasien tampil di samping nama dokter |
| **Auto Refresh** | Ya (20 detik) / Tidak | Matikan saat sedang membaca daftar panjang |

Urutan baris diatur supaya yang siap bayar ada di atas: pasien yang **Administrasi**-nya sudah ditandai selesai
dulu, lalu (RJ) yang sudah **Keluar Poli**, lalu nomor antrean.

Tiap baris menampilkan klaim, SEP, badge **Laborat**/**Radiologi**, **E-Resep**/**Racikan**, status resep
(**Ditunggu**/**Ditinggal**), waktu keluar poli & apotek, status kasir (**Belum Bayar**, **Selesai Pembayaran**,
**Transfer UGD/Inap**, **Batal**), dan uang yang sudah masuk per akun kas.

> ⚠️ Badge kuning **BPJS · Bayar Rp …** dan tautan *"BPJS ada bayar: … pasien"* di bawah toolbar menandai pasien
> BPJS yang membayar tunai. Periksa: memang ada layanan yang tidak ditanggung, atau salah tagih?

> 💡 Kunjungan berjenis klaim **Kronis** tidak tampil di Antrian Kasir RJ.

**Menu ••• per pasien:**

| Pilihan | Siapa | Kapan aktif |
|---|---|---|
| **Administrasi** — *Tagihan & pembayaran* | Tu, Supervisor TU, Manager Umum, Admin | Selalu |
| **Transfer ke UGD** (RJ) / **Transfer ke RI** (UGD) | + Perawat | Hanya saat status **Antrian** |
| **Ubah Data Kunjungan** — *Tanggal, shift & klaim* | Tu, Supervisor TU, Manager Umum, Admin | Hanya saat status **Antrian** |

---

## 3. Ubah Data Kunjungan

Untuk membetulkan **tanggal & jam**, **shift**, atau **jenis klaim** sebelum pasien dibayar. Pasien tidak bisa
diganti — salah pasien: batalkan kunjungan lalu daftar ulang.

> 📷 *Gambar menyusul:* modal Ubah Data Kunjungan RJ — waktu kunjungan dan pilihan klaim (img/ksr-02-ubah-data-kunjungan.jpg)

| Pesan | Arti |
|---|---|
| *"Data kunjungan diperbarui. Tanggal: … → …; Klaim: … → …"* | Berhasil, nilai lama → baru tercatat di Log Aktivitas |
| *"Pasien sudah terdaftar di dokter yang sama pada tanggal tersebut (No. RJ …)."* | Akan menimbulkan pendaftaran ganda |
| *"Kunjungan sudah tidak dalam pelayanan, data tidak bisa diubah."* | Sudah dibayar, batal, atau ditransfer |

> ⚠️ Mengganti klaim **tidak** menghitung ulang tarif. Uang periksa yang sudah tercatat tetap. Bila tarif poli
> BPJS dan umum berbeda, betulkan **Uang Periksa** di Administrasi (bagian 4).

---

## 4. Administrasi: membaca tagihan

**••• → Administrasi** membuka layar penuh **Administrasi Rawat Jalan** / **Administrasi UGD**. Di kanan atas tampil
kotak **Total Tagihan**; klik **Lihat Rincian** untuk membuka rincian per pos.

> 📷 *Gambar menyusul:* Administrasi RJ — kotak Total Tagihan dibuka, rincian 11 pos biaya (img/ksr-03-administrasi-rincian.jpg)

| Pos | Asal | Bisa diubah kasir? |
|---|---|---|
| **RS Admin**, **Admin OB**, **Uang Periksa** | Terisi saat pendaftaran dari master dokter (Uang Periksa BPJS/umum mengikuti klaim) | **Ya**, langsung di kotaknya — tersimpan saat keluar dari kotak (*"Biaya admin berhasil diperbarui."*) |
| **Jasa Karyawan**, **Jasa Dokter**, **Jasa Medis** | Diinput di tab masing-masing (jasa berpaket bisa ikut menambah baris obat/lain-lain) | Ya, di tab masing-masing |
| **Obat** | Resep yang dilayani apotek | Ya, tab **Obat** |
| **Laboratorium**, **Radiologi** | Order penunjang | Tidak — hanya tampil. Koreksi di modul penunjang ([Bagian 4](04-laboratorium.md), [Bagian 5](05-radiologi.md)) |
| **Tindakan Operasi** | Hasil *Trf Biaya* kamar operasi ([Bagian 11](11-kamar-operasi.md)) | Tidak — hanya tampil |
| **Lain-Lain** | Input kasir | Ya, tab **Lain-Lain** |
| **Transfer** (UGD saja) | Biaya RJ yang ikut saat pasien ditransfer dari poli | Tidak — tab **Transfer** hanya menampilkan asal & rinciannya |

Tab-tab di bawahnya: **Jasa Karyawan · Jasa Dokter · Jasa Medis · Obat · Laboratorium · Radiologi · Tindakan Operasi ·
Lain-Lain · (Transfer) · Kasir**. Cara menambah baris di tab jasa dan lain-lain sama: cari item → isi → simpan;
hapus lewat ikon hapus di barisnya. Semua perubahan tercatat di **Log Aktivitas** (tombol kiri bawah, untuk
manager ke atas).

**Tab Obat** — penting untuk kasir:

- Menambah obat langsung memotong saldo apotek. Bila saldo kurang muncul *"Stok … hanya … — perlu dilengkapi dari
  gudang sebelum diserahkan."* (peringatan) atau *"Stok … hanya … — tidak cukup."* (ditolak).
- Pasien **BPJS**: baris obat bisa dibagi **BPJS + Kronis** (tombol kronis saat edit baris). Pembagian mengikuti
  tabel bawaan (mis. 30 → 7 BPJS + 23 Kronis); jumlah keduanya harus sama dengan Qty.

Di bawah tab ada **Status Pengambilan Obat** (**Ditunggu** / **Ditinggal**) dan **Keterangan Pasien** — tersimpan
otomatis. Tombol **Administrasi Selesai** menandai tagihan sudah diperiksa (nama & jam petugas tercatat) dan
memindahkan pasien ke urutan atas antrian kasir.

> ⚠️ Saat dibuka, kunjungan yang tarif admin-nya masih kosong diisi dari master: *"Tarif admin di-backfill dari
> master (… kolom). Periksa & sesuaikan kalau perlu."* Periksa angka RS Admin / Uang Periksa sebelum menagih.

---

## 5. Tab Kasir: posting pembayaran

Urutan kerja kasir: **Diskon → Bayar → Akun Kas → Post Transaksi**. Tekan Enter untuk pindah ke isian berikutnya.

> 📷 *Gambar menyusul:* tab Kasir — ringkasan Subtotal, Diskon, Total, Sisa, isian Bayar dan Akun Kas (img/ksr-04-tab-kasir.jpg)

| Baris | Arti |
|---|---|
| **Subtotal Biaya** | Jumlah semua pos (UGD: termasuk pos Transfer) |
| **Diskon** *(dapat diubah)* | Potongan rupiah. Ikut tercatat di jurnal sebagai diskon |
| **Total Tagihan** | Subtotal − Diskon |
| **Dibayar** | Muncul bila sudah ada uang masuk |
| **Sisa Tagihan** | Yang harus dibayar sekarang |
| **Bayar** | Uang yang diserahkan pasien |
| **Kurang Bayar / Pas — Lunas / Kembalian** | Berubah otomatis mengikuti angka Bayar |
| **Akun Kas** | Kas/bank penerima uang |

Di bawah tombol tampil badge **"Pembayaran akan diproses sebagai LUNAS"** atau **"… sebagai CICILAN"**. Klik
**Post Transaksi**:

| Keadaan | Hasil | Pesan |
|---|---|---|
| Bayar ≥ Sisa | Status **Lunas**; yang dicatat ke kas = Sisa (kembalian tidak ikut tercatat) | *"Pembayaran lunas berhasil disimpan."* |
| Bayar < Sisa | Status **Selesai** tapi transaksi **belum lunas** (cicilan); kekurangannya menjadi **piutang** | *"Pembayaran sebagian (cicilan) berhasil disimpan."* |
| Sisa = 0 | Lunas tanpa uang masuk — badge *"LUNAS (BPJS / tidak ada tagihan)"* | sama |

Setelah posting, semua tab **terkunci** (spanduk *"Transaksi sudah lunas — data terkunci, tidak dapat diubah."*,
juga untuk cicilan). Riwayat uang masuk tampil di tabel **Riwayat Pembayaran** di bawahnya.

Posting **ditolak** bila:

| Pesan | Sebab | Yang dilakukan |
|---|---|---|
| *"Hasil Laborat belum selesai, pembayaran tidak bisa diproses."* | Ada order lab yang hasilnya belum selesai | Minta laboratorium menyelesaikan, atau order yang tak jadi dibatalkan |
| *"Masih ada … transaksi Kamar Operasi … Pembayaran rawat jalan tidak bisa diproses."* | Biaya operasi belum dikirim ke tagihan | Kamar operasi menekan **Trf Biaya** ([Bagian 11](11-kamar-operasi.md)) |
| *"Akun kas belum dipilih."* / *"Kolom Bayar masih kosong."* | Isian wajib kosong | Lengkapi. Untuk tanpa uang, ketik **0** |
| *"Data sudah diproses oleh user lain."* | Dua kasir menekan bersamaan | Muat ulang daftar |

> ⚠️ **Tanggal kas = tanggal kunjungan**, bukan tanggal Anda menekan Post. Kunjungan kemarin yang baru dibayar hari ini
> tercatat masuk kas pada tanggal kemarin dan shift pendaftarannya. Selesaikan pembayaran pada hari yang sama.

> 💡 **Pasien BPJS.** Bagian tagihan yang tidak dibayar pasien tercatat sebagai **piutang klaim BPJS** dan dilunasi
> per bulan di **Keuangan → Pelunasan Klaim BPJS & Kronis**. Gunakan **Diskon** hanya untuk potongan yang memang
> diberikan rumah sakit, bukan untuk "menolkan" tagihan BPJS.

---

## 6. Pembayaran sebagian & piutang

Setelah cicilan pertama, tab Kasir sudah terkunci — sisa tagihan **tidak** dibayar dari layar ini lagi.

| Jenis piutang | Dilunasi di | Cara |
|---|---|---|
| Pasien umum (cicilan / bon) | **Kasir → Antrian Kasir** → tab **Pembayaran Piutang Pasien**, atau **Keuangan → Pembayaran Piutang Per Pasien** | Pilih pasien → centang nota RJ/UGD/RI → bayar. Nominal boleh kurang; dilunasi dari nota terlama |
| Klaim BPJS / Kronis | **Keuangan → Pelunasan Klaim BPJS & Kronis** | Pilih bulan & tab RJ/UGD/RI/Kronis → centang → proses |

Uang dari menu piutang tercatat di tabel kas kunjungan yang sama dengan keterangan berawalan **PIUT**, dan di jurnal
berlabel **BAYAR_RJ (PIUT …)** / **BAYAR_UGD (PIUT …)**. Daftar semua yang belum lunas: tab **List Piutang Pasien**.

> 📷 *Gambar menyusul:* tab Pembayaran Piutang Pasien — nota RJ/UGD belum lunas tercentang (img/ksr-05-piutang-pasien.jpg)

---

## 7. Cetak kwitansi

Tombol cetak ada di kanan bawah Administrasi dan **baru muncul setelah transaksi diproses** (status bukan Antrian
atau Batal).

| Tombol | Isi | Muncul bila |
|---|---|---|
| **Cetak Kwitansi** | Seluruh tagihan kunjungan | Selalu (setelah diproses) |
| **Cetak Kwitansi Obat** | Rincian obat | Selalu (setelah diproses) |
| **Cetak Kwitansi BPJS** (RJ) | Kwitansi penuh dikurangi obat kronis — *KWITANSI BPJS (InaCBG)* | Kunjungan punya obat bagian kronis |
| **Cetak Obat Kronis** (RJ) | Obat porsi kronis saja | Sama |
| **Cetak Resep Iter** (RJ) | Resep yang boleh ditebus ulang | Ada obat iter |

> 📷 *Gambar menyusul:* footer Administrasi RJ dengan deretan tombol cetak (img/ksr-06-tombol-cetak.jpg)

---

## 8. Membatalkan: tiga tombol berbeda

| Tombol (tab Kasir) | Membatalkan | Kapan tampil | Siapa |
|---|---|---|---|
| **Batal Transaksi** (merah, di samping status) | **Pembayaran** — semua baris uang dihapus, status kembali **Antrian** | Sudah Lunas / cicilan | Admin, Manager Umum, Supervisor TU |
| **Batal Transaksi** (kotak kuning *"Batalkan transaksi RJ/UGD (status jadi Batal/F)"*) | **Kunjungan** — status menjadi **Batal** | Status Antrian | Sama |
| **Batal Transfer UGD** (RJ) / **Batal Transfer RI** (UGD) | **Pemindahan** pasien | Status Transfer | Sama |

> 📷 *Gambar menyusul:* tab Kasir status Lunas — tombol Batal Transaksi dan keterangan status (img/ksr-07-batal-transaksi.jpg)

### Batal Transaksi (pembayaran)

Konfirmasi *"Yakin ingin membatalkan transaksi? Semua data pembayaran akan dihapus."* → *"Transaksi berhasil
dibatalkan."* Diskon dan akun kas dikosongkan, tab kembali bisa diedit. Hasil lab yang belum selesai **tidak**
menghalangi pembatalan.

- Ditolak bila pasien sudah mencicil lewat menu Piutang: *"Sudah ada N pembayaran piutang untuk kunjungan ini. Hapus
  dulu lewat Keuangan → Pembayaran Piutang Per Pasien (mulai yang terbaru), lalu ulangi Batal Transaksi."* Urutannya
  selalu mundur: bayaran piutang terbaru dihapus dulu, baru transaksi kasirnya.

### Batal kunjungan (status Batal)

Hanya bila belum ada layanan apa pun (jasa, obat, lab, radiologi, operasi, lain-lain) dan belum ada pembayaran.

| Pesan | Yang dilakukan |
|---|---|
| *"Sudah ada transaksi layanan / pembayaran — batal tidak bisa dilakukan."* | Hapus layanan yang keliru dulu |
| *"Sudah Lunas — batalkan pembayaran (Batal Transaksi) dulu."* | Urutan: Batal Transaksi → baru batal kunjungan |
| *"Sedang transfer — gunakan Batal Transfer UGD."* (UGD: *… RI*) | Pakai Batal Transfer |

Hasil: *"Transaksi RJ dibatalkan (status Batal)."* Pembatalan ini **tidak** melapor ke antrean BPJS (Task 99 terpisah,
[Bagian 1 §6](01-pendaftaran-rawat-jalan.md#6-pasien-tidak-jadi-berobat)).

Salah membatalkan di **RJ**: baris *Pasien Batal* di Antrian Kasir RJ punya tombol **Kembalikan ke Antrian** (Admin,
Manager Umum, Manager Medis). Di Antrian Kasir UGD tombol ini **tidak ada**.

### Batal Transfer

Syarat, akibat, dan pesannya dibahas lengkap di [Bagian 12 §6](12-transfer-antar-unit.md#6-tiga-model-batal-sering-tertukar).
Ringkasnya: kunjungan tujuan harus masih aktif dan **belum ada transaksi apa pun**; hasilnya *"Batal transfer
berhasil. RJ kembali aktif."* (UGD: *"… UGD kembali aktif."*) dan biaya kembali ke unit asal.

> 💡 Bila data transfer di unit tujuan tidak ditemukan, SIRUS memulihkan sendiri: *"Data transfer UGD tidak
> ditemukan — status RJ dikembalikan ke Aktif."*

---

## 9. Transfer biaya ke unit berikutnya

Pasien yang dipindah **tidak membayar di kasir unit asal**. Biayanya dibawa ke unit tujuan dan ditagih sekali di
sana. Caranya dibahas di [Bagian 12](12-transfer-antar-unit.md).

| Arah | Di unit asal | Di unit tujuan |
|---|---|---|
| **RJ → UGD** | Status **Transfer UGD**, tab Kasir terkunci | Pos **Transfer** di Administrasi UGD (tab **Transfer**: sumber *RJ #No*) |
| **UGD → RI** | Status **Transfer Inap** | Pos **Trf UGD/RJ** di Administrasi RI — termasuk biaya RJ bila pasien berasal dari poli |

> 📷 *Gambar menyusul:* tab Transfer di Administrasi UGD berisi biaya bawaan dari RJ (img/ksr-08-tab-transfer-ugd.jpg)

> ⚠️ Kunjungan UGD hasil transfer dari poli jangan dibatalkan lewat kotak kuning *Batal Transaksi* (status Batal) —
> pakai **Batal Transfer UGD** dari Administrasi RJ. Batal kunjungan UGD tidak memeriksa biaya bawaan RJ, sehingga
> biaya RJ ikut tertinggal di kunjungan yang batal dan Batal Transfer di RJ kemudian ditolak (*"UGD #… sudah
> diproses (status: F)"*).

---

## 10. Halaman Antrian Kasir (gabungan)

**Kasir → Antrian Kasir** menyatukan pekerjaan kasir dalam satu halaman bertab. Tab yang tampil hanya yang boleh
Anda buka (mengikuti hak halaman aslinya). Bila tidak ada satu pun: *"Anda belum memiliki hak akses ke tab mana pun di
halaman ini."*

| Tab | Isinya sama dengan |
|---|---|
| **Rawat Jalan** · **UGD** | Antrian Kasir RJ / UGD (bagian ini) |
| **Resep Inap** · **Pasien Rawat Inap** | Kasir rawat inap ([Bagian 23](23-kasir-rawat-inap.md)) |
| **Cash In** · **Cash Out** | Penerimaan / pengeluaran kas TU |
| **Pembayaran Piutang Pasien** · **List Piutang Pasien** | Pelunasan & daftar piutang (bagian 6) |
| **Bayar Hutang PBF** · **Bayar Hutang Non-Medis** · **Bayar DP PBF** · **Bayar DP Non-Medis** | Pembayaran ke pemasok |

Tombol **Cek Saldo Kas** (kanan atas) membuka saldo kas/bank per tanggal untuk akun yang menjadi hak Anda —
hanya bagi yang boleh membuka halaman Saldo Kas.

> 📷 *Gambar menyusul:* halaman Antrian Kasir gabungan — deretan tab dan tombol Cek Saldo Kas (img/ksr-09-kasir-gabungan.jpg)

---

## 11. Efek ke kas, piutang & jurnal

| Kejadian | Kas | Piutang | Jurnal (laporan keuangan) |
|---|---|---|---|
| Post **Lunas** | Bertambah sebesar Sisa, di akun kas terpilih | — | Pendapatan per pos (admin, jasa, obat, lab, …) & diskon diakui; **BAYAR_RJ/UGD** memindahkan piutang ke kas |
| Post **cicilan** / Bayar 0 | Bertambah sebesar Bayar | Sisa menjadi piutang | Pendapatan diakui penuh; sisanya tetap piutang |
| Bayar lewat menu Piutang | Bertambah | Berkurang; lunas → status nota Lunas | **BAYAR_… (PIUT …)** |
| **Transfer** RJ → UGD | — | Pindah ke UGD | **TRF PIUTANG RJ ke UGD** |
| **Batal Transaksi** | Semua uang kunjungan dihapus | — | Kunjungan kembali Antrian → keluar dari jurnal |
| Status **Antrian** / **Batal** | — | — | Tidak masuk jurnal sama sekali |

> 💡 Pendapatan baru masuk laporan keuangan **setelah** kasir memposting (atau pasien ditransfer). Kunjungan yang
> tertinggal di status Antrian tidak pernah tercatat — periksa filter *Antrian* hari sebelumnya setiap pagi.

---

## Ceklis

- [ ] Akun saya punya **Akun Kas** dan **EMP ID** (bagian 1)
- [ ] Antrian Kasir RJ/UGD: filter tanggal & status sesuai, Auto Refresh menyala saat jam pelayanan
- [ ] Rincian tagihan diperiksa: RS Admin, Admin OB, Uang Periksa sesuai klaim; obat, lab, radiologi lengkap
- [ ] Order lab sudah selesai dan biaya operasi sudah dikirim sebelum posting
- [ ] Diskon (bila ada) diisi sebelum Bayar; Akun Kas benar
- [ ] Pembayaran diposting pada hari kunjungan
- [ ] Kwitansi dicetak dan diserahkan
- [ ] Sisa cicilan / klaim BPJS dipantau di **List Piutang Pasien**
- [ ] Pembatalan memakai tombol yang tepat: pembayaran → **Batal Transaksi**; pindah unit → **Batal Transfer**; pasien tidak jadi → kotak kuning *Batal Transaksi*
- [ ] Pagi hari: tidak ada kunjungan kemarin yang tertinggal berstatus **Antrian**

Berikutnya: [Bagian 23 — Kasir Rawat Inap](23-kasir-rawat-inap.md).
