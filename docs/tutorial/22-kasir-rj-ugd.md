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

![Layar Antrian Kasir RJ dengan toolbar filter dan daftar pasien](img/ksr-01-antrian-kasir-rj.jpg)

**Toolbar** (pilihan tersimpan selama sesi login):

| Filter | Pilihan | Catatan |
|---|---|---|
| **Pencarian** | No RJ, No RM, nama, dokter | Minimal 2 huruf |
| **Tanggal** | Default hari ini | Satu tanggal kunjungan |
| **Status** | **Antrian** · **Selesai** · **Batal** · **Transfer UGD** (UGD: **Transfer Inap**) | Default *Antrian* = belum dibayar |
| **Klaim** | Semua · BPJS · **BPJS ada bayar** · UMUM | *BPJS ada bayar* = pasien BPJS yang ternyata punya uang masuk kas |
| **Shift**, **Dokter** | — | Jumlah pasien tampil di samping nama dokter |
| **Auto Refresh** | Ya (30 detik) / Tidak | Matikan saat sedang membaca daftar panjang |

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

![Modal Ubah Data Kunjungan RJ — waktu kunjungan dan pilihan klaim](img/ksr-02-ubah-data-kunjungan.jpg)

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

![Administrasi RJ — kotak Total Tagihan dibuka, rincian 11 pos biaya](img/ksr-03-administrasi-rincian.jpg)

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
Lain-Lain · (Transfer) · Kasir**. Semua perubahan tercatat di **Log Aktivitas** (tombol kiri bawah, untuk
manager ke atas).

### Mengisi tab Jasa Karyawan, Jasa Dokter, Jasa Medis & Lain-Lain

Keempat tab memakai pola yang sama: **form di kiri, daftar yang sudah tertagih di kanan** (dengan Total).

| Tab | Isinya | Langkah |
|---|---|---|
| **Jasa Karyawan** | Jasa petugas non-dokter (mis. *JK Pasien Umum*, *JK Puyer*, *JK GDA*) | Cari jasa → tarif terisi → **Enter** |
| **Jasa Dokter** | Tindakan yang dikerjakan dokter / terapis (mis. *Fisioterapi Aktif*) | Cari **Dokter** dulu → cari **Jasa Dokter** → tarif terisi → **Enter** |
| **Jasa Medis** | Tindakan paramedis (mis. *JM Anamnase*, *Injeksi*, *Nebulizer*) | Cari jasa → tarif terisi → **Enter** |
| **Lain-Lain** | Biaya lain: sewa alat, materai, bahan habis pakai, dll. | Cari item → tarif terisi → **Enter** |

1. Ketik **kode atau nama** di kotak pencarian, pilih dari daftar (tiap baris menampilkan kode & tarif).
2. Form berganti menjadi **kode - nama** dan **Tarif**. **Tarif terisi otomatis dari master** — memakai tarif **BPJS** bila
   klaim kunjungan BPJS, selain itu tarif **umum**. Tarif boleh diubah sebelum disimpan (mis. diskon yang disetujui).
3. Tekan **Enter** di kolom tarif (kolom terakhir) untuk menyimpan → *"Jasa … berhasil ditambahkan."* Baris muncul
   di daftar kanan dan **Total Tagihan** di atas ikut berubah. Tombol **×** di samping tarif membatalkan isian
   tanpa menyimpan.

![Jasa Karyawan — item dipilih, tarif terisi, tekan Enter untuk menyimpan](img/adm-01-jasa-karyawan.jpg)

![Jasa Dokter — pilih dokter, lalu jasanya](img/adm-02-jasa-dokter.jpg)

![Jasa Medis — daftar yang sudah tertagih](img/adm-03-jasa-medis.jpg)

- **Paket**: Jasa Karyawan dan Jasa Medis (di UGD juga Jasa Dokter) yang di master diberi paket ([Bagian 18](18-master-jasa-tindakan.md)) ikut
  menambah baris **Obat** dan/atau **Lain-Lain** secara otomatis. Menghapus jasanya **ikut menghapus** baris paketnya.
- **Hapus** baris: ikon 🗑 di kolom Hapus.
- **Lain-Lain** satu-satunya tab yang tarifnya bisa **diubah setelah tersimpan**: tombol **Edit** → ubah tarif →
  **Simpan** (atau **Batal**) → *"Lain-lain berhasil diperbarui."*

![Lain-Lain — Edit tarif baris yang sudah tersimpan](img/adm-04-lain-lain-edit.jpg)

> 🛑 *"Pasien sudah pulang, transaksi terkunci."* — kunjungan yang sudah dibayar/selesai tidak bisa ditambah atau
> dihapus. Batalkan transaksinya dulu bila memang harus dikoreksi (§8).

> 💡 Tarif di daftar ternyata salah untuk semua pasien? Perbaiki di **master** (Bagian 18), bukan satu per satu di
> sini — perubahan master hanya berlaku untuk baris yang ditambahkan sesudahnya.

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

![Tab Kasir — ringkasan Subtotal, Diskon, Total, Sisa, isian Bayar dan Akun Kas](img/ksr-04-tab-kasir.jpg)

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
| Klaim BPJS / Kronis | **Keuangan → Pelunasan Klaim BPJS & Kronis** | Pilih tab & bulan → semua nota bulan itu ditutup sekaligus, uang cair BPJS diketik di jendela yang sama ([Bagian 26 §8](26-kas-piutang.md#8-pelunasan-klaim-bpjs-kronis)) |

Uang dari menu piutang tercatat di tabel kas kunjungan yang sama dengan keterangan berawalan **PIUT**, dan di jurnal
berlabel **BAYAR_RJ (PIUT …)** / **BAYAR_UGD (PIUT …)**. Daftar semua yang belum lunas: tab **List Piutang Pasien**.

![Tab Pembayaran Piutang Pasien — nota belum lunas tercentang](img/ksr-05-piutang-pasien.jpg)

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
| **Cetak Salinan Resep PRB** (RJ) | Salinan resep untuk dibawa pasien ke puskesmas/klinik | Dokter menyalakan **Status PRB** di E-Resep |

![Footer Administrasi RJ dengan deretan tombol cetak](img/ksr-06-tombol-cetak.jpg)

---

## 8. Membatalkan: tiga tombol berbeda

| Tombol (tab Kasir) | Membatalkan | Kapan tampil | Siapa |
|---|---|---|---|
| **Batal Transaksi** (merah, di samping status) | **Pembayaran** — semua baris uang dihapus, status kembali **Antrian** | Sudah Lunas / cicilan | Admin, Manager Umum, Supervisor TU |
| **Batal Transaksi** (kotak kuning *"Batalkan transaksi RJ/UGD (status jadi Batal/F)"*) | **Kunjungan** — status menjadi **Batal** | Status Antrian | Sama |
| **Batal Transfer UGD** (RJ) / **Batal Transfer RI** (UGD) | **Pemindahan** pasien | Status Transfer | Sama |

![Tab Kasir status Lunas — tombol Batal Transaksi dan keterangan status](img/ksr-07-batal-transaksi.jpg)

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

### Salah membatalkan: Kembalikan ke Antrian

Kunjungan yang terlanjur **Batal** bisa dihidupkan lagi dari **Antrian Kasir RJ** maupun **Antrian Kasir UGD**.
Pilih filter status **Batal**, lalu di kotak *Pasien Batal* klik **Kembalikan ke Antrian** → **Ya, kembalikan**.
Status kunjungan kembali **Antrian** dan bisa dibayar seperti biasa. Hasil: *"Kunjungan dikembalikan ke antrian kasir."*

Siapa: **Admin, Manager Umum, Supervisor TU**, sama dengan yang boleh membatalkan. Setiap pemakaian dicatat di log
admin kunjungan.

![Antrian Kasir UGD status Batal dengan tombol Kembalikan ke Antrian](img/ksr-10-kembalikan-antrian.jpg)

| Pesan | Artinya |
|---|---|
| *"Pasien sudah punya kunjungan aktif di dokter yang sama pada hari itu (No. RJ …)."* | Pasien sudah didaftarkan ulang; pakai kunjungan baru itu |
| *"Pasien sudah punya kunjungan UGD aktif di jam yang sama (No. UGD …)."* | Sama, untuk UGD (selisih kurang dari 30 menit) |
| *"Pasien sedang dalam status … — selesaikan kunjungan itu dulu."* | Pasien sedang di unit lain (mis. dirawat inap) |
| *"Task ID 99 (batal antrean BPJS) sudah terkirim — antrean di BPJS tetap batal."* | Peringatan saja: kunjungan tetap kembali, tetapi antrean BPJS-nya tidak hidup lagi |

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

![Tab Transfer di Administrasi UGD berisi biaya bawaan dari RJ](img/ksr-08-tab-transfer-ugd.jpg)

Kunjungan UGD hasil transfer dari poli tidak bisa dibatalkan dari kotak kuning *Batal Transaksi* (status Batal):
*"Kunjungan ini hasil transfer dari Rawat Jalan #…. Batalkan lewat Kasir RJ → Batal Transfer UGD (biaya RJ ikut
kembali), bukan dari sini."* Pembatalan selalu mundur dari asalnya — sama seperti UGD → Rawat Inap yang dibatalkan
dari UGD.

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

![Halaman Antrian Kasir gabungan — deretan tab dan tombol Cek Saldo Kas](img/ksr-09-kasir-gabungan.jpg)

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
