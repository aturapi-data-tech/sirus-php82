# Tutorial SIRUS — Bagian 20: Apotek Rawat Jalan

> Untuk **apoteker** dan **petugas apotek** (role *Apoteker*, *Admin*; *Manager Medis* bisa melihat). Bagian ini
> membahas resep pasien poli dari saat masuk antrian apotek sampai obat diserahkan dan tagihan obat siap dibayar
> di kasir.
>
> Sebelumnya: [Bagian 3 — Pemeriksaan Dokter (EMR Rawat Jalan)](03-emr-rj-dokter.md), tempat dokter menulis
> E-Resep. Gambaran umum: [Bagian 0 — Cara Kerja SIRUS](00-cara-kerja-sirus.md).

Alur resep rawat jalan:

| # | Siapa | Di mana | Hasil |
|---|---|---|---|
| 1 | **Dokter** | EMR → **E-Resep** → **Simpan** | Obat non-racikan langsung masuk tagihan (tab Obat); resep tampil di antrian apotek |
| 2 | **Perawat** | Pelayanan RJ → **TaskId5** | Pasien keluar poli — syarat TaskId6 |
| 3 | **Apotek** | Antrian Apotek → **TaskId6** | Pasien dapat **nomor antrian apotek**; status *Menunggu Resep* |
| 4 | **Apoteker** | **Telaah Resep & Obat** → TTD-E | Telaah tercatat, ikut tercetak di E-Resep |
| 5 | **Apotek** | **Administrasi** → tab **Obat** | Obat disesuaikan (racikan, ganti obat, kronis, iter), etiket dicetak |
| 6 | **Apotek** | **TaskId7** | Obat diserahkan; status *Pasien Menerima Resep* |
| 7 | **Kasir** | Antrian Kasir → Post Transaksi | Tagihan lunas, **stok apotek berkurang**, obat terkunci |

> ⚠️ **Stok apotek baru berkurang saat kasir menekan Post Transaksi**, bukan saat dokter menulis resep atau
> apotek menekan TaskId7. Sebelum dibayar, semua isian obat masih bisa diubah. Sesudah dibayar, tab Obat terkunci:
> *"Pasien sudah pulang, transaksi terkunci."*

---

## 1. Membuka antrian apotek

Menu **Apotek → Antrian Apotek** lalu pilih tab **Rawat Jalan**, atau langsung **Apotek → Antrian Apotek RJ**.
Isinya sama. Halaman **Antrian Apotek** menggabungkan tab **Rawat Jalan**, **UGD**, **Rawat Inap**, dan
**Pasien Iter** (§5.6) dalam satu layar — tab yang tampil hanya yang boleh Anda buka. Tombol **Cek Saldo Kas** di kanan atas muncul bila Anda punya
hak melihat Saldo Kas.

![Halaman Antrian Apotek dengan tab Rawat Jalan · UGD · Rawat Inap](img/apt-01-antrian-gabungan.jpg)

| Isian | Isi | Keterangan |
|---|---|---|
| Pencarian | *Cari No RJ / No RM / Nama Pasien / Dokter...* | Minimal 2 huruf |
| **Tanggal** | dd/mm/yyyy | Default hari ini |
| **Obat Diserahkan** | Semua / **Belum Diserahkan** / Sudah Diserahkan | Default **Belum Diserahkan** — pasien yang sudah TaskId7 hilang dari daftar |
| **Dokter** | Semua Dokter / nama dokter (jumlah pasien) | |
| **Klaim** | Semua / BPJS / UMUM | Klaim JKN Mobile dihitung BPJS |
| **Auto Refresh** | Ya / Tidak | Daftar memuat ulang sendiri tiap 30 detik |
| **Per Halaman** | 5–50 | |

Filter tersimpan per tab: pindah ke tab UGD lalu kembali, pilihan Anda tidak hilang. Tombol **Reset** mengembalikan
ke hari ini + Belum Diserahkan.

> 💡 Pasien ber-klaim **Kronis (KR)** tidak tampil di antrian apotek RJ.

---

## 2. Membaca baris antrian

![Satu baris antrian — kotak nomor apotek, badge E-Resep/Racikan, titik Telaah, kolom Waktu Apotek](img/apt-02-baris-antrian.jpg)

| Kolom | Isi |
|---|---|
| **Antrian & Pasien** | Kotak hijau berisi **nomor antrian apotek** (tulisan *apotek*); kotak abu *belum* = TaskId6 belum ditekan. Lalu identitas pasien |
| **Poli / Dokter** | Poli, dokter, badge klaim, badge **KRONIS** / **ITER** bila ada, No SEP, No RJ |
| **Status Layanan** | Tanggal & shift · status (lihat tabel bawah) · **E-Resep** (hijau) atau **Tanpa Resep** (merah) · **Racikan** · status pengambilan **Ditunggu/Ditinggal** · titik **Telaah Resep** dan **Telaah Obat** (hijau + nama apoteker bila sudah TTD) |
| **Waktu Apotek** | Jam **Keluar Poli** (TaskId5), status **Kasir** (*Belum Bayar* / *Selesai Pembayaran* / *Transfer UGD* / *Batal*), **Masuk Apotek** (TaskId6), **Keluar Apotek** (TaskId7), dan nama petugas **Administrasi** |
| **Aksi** | **TaskId6**, **TaskId7**, **Telaah Resep & Obat**, **Cetak E-Resep**, **Administrasi** |

Status layanan mengikuti Task ID terakhir:

| Status | Artinya |
|---|---|
| Belum Dilayani · Pendaftaran · Masuk Poli | Pasien belum keluar dari poli |
| **Keluar Poli** | TaskId5 sudah — resep siap diproses |
| **Menunggu Resep** | TaskId6 sudah — sedang disiapkan apotek |
| **Pasien Menerima Resep** | TaskId7 sudah — obat diserahkan |
| **Batal** | Kunjungan dibatalkan. Kolom Aksi berganti kotak merah *Pasien Batal — Konfirmasi ke Pendaftaran* |

Urutan baris: pasien yang sudah punya nomor antrian di atas (nomor terbesar dulu), lalu pasien ber-resep sebelum
yang tanpa resep, lalu yang paling dulu keluar poli.

---

## 3. TaskId6 — resep masuk apotek

Klik **TaskId6** saat resep pasien mulai dikerjakan. Tombol TaskId6/TaskId7 hanya tampil bagi role yang dicentang
**Catat TaskID 6/7 (masuk/keluar apotek)** di Role Control (awalnya Admin dan Apoteker).

Yang terjadi:

1. Jam **Masuk Apotek** tercatat: *"Berhasil masuk apotek pada …"*.
2. Pasien mendapat **nomor antrian apotek** urut per hari (dihitung dari pasien RJ hari itu yang sudah punya
   nomor), beserta jenis resep *racikan* / *non racikan*.
3. Untuk **poli spesialis**, SIRUS mengirim antrean farmasi dan TaskId 6 ke BPJS. Hasilnya muncul sebagai toast
   *"Antrian Apotek: …"* dan *"TaskId 6: …"*.

Pesan penolakan:

| Pesan | Sebab | Yang dilakukan |
|---|---|---|
| *"TaskId5 (Keluar Poli) harus dilakukan terlebih dahulu"* | Pasien belum di-TaskId5 (keluar poli) | Minta perawat poli menekan **TaskId5** ([Bagian 3 §9](03-emr-rj-dokter.md)) |
| *"No Booking tidak ditemukan"* | Data pendaftaran tidak punya nomor booking | Laporkan ke pendaftaran |

> 💡 Tombol yang sudah dijalankan tampil redup (*"Sudah dijalankan, klik untuk update"*). Klik ulang aman: nomor
> antrian dan jam Masuk Apotek di daftar tidak berubah. Kiriman ke BPJS diulang hanya bila sebelumnya gagal.

![Toast "Berhasil masuk apotek" dan nomor antrian yang langsung muncul](img/apt-03-taskid6.jpg)

---

## 4. Telaah Resep & Obat

Klik **Telaah Resep & Obat** (tombol hijau tosca). Tidak ada resep → *"E-Resep tidak ditemukan untuk pasien ini."*

Jendela telaah berkepala identitas pasien dan punya dua tab: **Telaah** dan **Resume Rekam Medis** (riwayat
kunjungan pasien, hanya baca — tidak ada tombol salin resep di sini).

![Jendela Telaah — kiri Telaah Resep, kanan Telaah Obat, kotak biru Daftar Obat dalam Resep](img/apt-04-telaah.jpg)

Di atas tiap kolom ada kotak **Daftar Obat dalam Resep**: obat non-racikan (*No.* jumlah — *S* signa) dan racikan
per nomor (*R1/ nama — dosis*, *Jml Racikan*). Ini resep **asli dokter**.

**Telaah Resep** (kiri) — 15 butir, masing-masing sakelar **Ya/Tidak** + *Catatan (opsional)...*:

| Bawaan **Ya** | Bawaan **Tidak** |
|---|---|
| Kejelasan Tulisan Resep · Tepat Obat · Tepat Dosis · Tepat Rute · Tepat Waktu · BB Pasien Anak · Identitas & Paraf Dokter · Tanggal Resep · Ruangan/Unit Asal Resep · Stabilitas Obat · Ketepatan Indikasi & Waktu Penggunaan | Duplikasi Obat · Riwayat Alergi · Interaksi Obat · Kontra Indikasi Lain |

Butir kolom kanan bertanya "adakah masalah?" — biarkan **Tidak** bila tidak ada masalah.

**Telaah Obat** (kanan) — 4 butir: Obat Sesuai Resep · Jumlah & Dosis Sesuai Resep · Rute Sesuai Resep ·
Waktu & Frekuensi Pemberian.

Tombol di kaki jendela:

| Tombol | Fungsi | Pesan |
|---|---|---|
| **Simpan Telaah** | Menyimpan kedua kolom sekaligus (boleh oleh petugas non-apoteker) | *"Telaah resep & obat tersimpan."* |
| **TTD-E Telaah Resep** | Apoteker menandatangani telaah resep | *"TTD-E Telaah Resep berhasil disimpan."* |
| **TTD-E Telaah Obat & Selesai** | Apoteker menandatangani telaah obat | *"TTD-E Telaah Obat berhasil disimpan."* |
| **Tutup** | Menutup jendela | — |

> ⚠️ TTD-E hanya untuk akun ber-role **Apoteker**. Role lain melihat kotak kuning *"TTD-E hanya untuk Apoteker"*.
> Setelah TTD, butir bagian itu terkunci (abu-abu), kaki jendela menampilkan *Resep: TTD-E nama · jam*, dan
> ringkasan ✓/✗ muncul di bawah butir. Tombol **TTD-E Telaah Obat & Selesai** hanya menandatangani — jendela tidak
> tertutup dan tidak mencatat TaskId7.

Salah isi setelah TTD? Admin / Manager Umum / Manager Medis menekan **Buka Kunci** di samping stempel →
konfirmasi **Ya, Buka Kunci**. TTD dicabut, isian butir tetap, pencabutan tercatat di Log Aktivitas
(*"Kunci Telaah Resep dibuka — TTD dicabut, isian tetap. Koreksi lalu tandatangani ulang."*).

Di daftar antrian, tombol berubah menjadi **Telaah Resep & Obat ✓** (redup) bila kedua bagian sudah ditandatangani.
Hasil telaah juga dipakai sebagai kiriman telaah resep ke SATUSEHAT.

---

## 5. Administrasi → tab Obat

Klik **Administrasi** (ungu). Tombol ini tampil bagi role yang dicentang **Buka Administrasi** (awalnya Admin,
Apoteker, Casemix, Perawat). Jendela yang terbuka sama dengan Administrasi di kasir; pindah ke tab **Obat**.

![Administrasi tab Obat — form entri di kiri, tabel obat + Total di kanan](img/apt-05-administrasi-obat.jpg)

Obat **non-racikan** dari E-Resep dokter **sudah ada** di tabel ini (otomatis saat dokter menyimpan resep), lengkap
dengan harga jual. Kolom tabel: **Obat · Qty · Harga · Total · Signa · Etiket · Aksi**.

### 5.1 Menambah obat

| Isian | Isi | Keterangan |
|---|---|---|
| **Cari Obat** | Ketik nama/kode/kandungan, klik hasilnya | Muncul **Stok Apotek: …** (hijau) atau **Stok Apotek: … (kurang)** (merah) |
| **Qty** | Jumlah | Wajib, minimal 1 |
| **Harga** | Terisi harga jual master | Boleh diubah |
| **x/Hari** · **Per Minum** · **Takar** | Aturan pakai, mis. 3 · 1 · Tablet | Tercetak di etiket |
| **Keterangan** | Catatan, mis. *sesudah makan* / alasan penggantian | Tercetak di etiket |
| **Exp. Date** | dd/mm/yyyy | Terisi otomatis tanggal kunjungan + 30 hari |
| **Catatan Khusus** | Tekan **Enter** di sini untuk menyimpan | *"Obat berhasil ditambahkan."* |
| **Etiket** | Belum / Sudah | Penanda etiket |

Menekan **Enter** pada kotak Cari Obat yang masih kosong melompat ke tab **Laboratorium**.

> ⚠️ **Stok kurang tidak memblokir.** Obat tetap tersimpan dengan peringatan *"Stok Apotek hanya … — perlu
> dilengkapi dari gudang sebelum diserahkan."* Ambil dulu dari gudang sebelum obat diserahkan; kalau tidak, stok
> apotek menjadi minus setelah kasir memposting.

### 5.2 Racikan

Racikan di E-Resep dokter **belum masuk tagihan dan belum memotong stok**. Bahan racikan baru tertagih setelah
diambil ke tabel obat lewat kotak **Racikan dari e-Resep** di bawah **Cari Obat**. Kotak ini hanya muncul bila
resep punya racikan.

![Kotak Racikan dari e-Resep — bahan per racikan dengan qty usulan dan tombol Ambil](img/apt-09-racikan-eresep.jpg)

Bahan dikelompokkan per nomor racikan: **R1**, jumlah racikan (mis. *12 puyer*), dan signa. Tiap bahan
menampilkan kode, nama, dosis dari dokter, isian **Qty**, dan tombol **Ambil**.

1. Periksa **Qty**. Isinya **qty usulan** = dosis ÷ kekuatan obat × jumlah racikan, dibulatkan ke atas.
   Contoh: Mucera 30 mg, dosis *1/3*, 12 puyer → 1/3 × 12 = **4** tablet; Sanmol 500 mg, dosis *200* (mg),
   15 puyer → 200 ÷ 500 × 15 = **6** tablet.
2. Ubah qty bila perlu. Isian dibiarkan **kosong** bila dosis tak bisa dihitung (mis. nama obat tanpa kekuatan
   mg) — isi sendiri.
3. Klik **Ambil** (atau **Enter** di isian Qty) → *"… diambil dari racikan."* Bahan masuk tabel obat dengan
   signa racikan, takaran *puyer/kapsul*, Keterangan **RACIKAN R1**, dan **Etiket mati** (etiket racikan dicetak per
   racikan, bukan per bahan).
4. Bahan yang sudah diambil berganti tanda hijau **Sudah diambil**, sehingga tidak bisa masuk dua kali.

- Setelah diambil, qty atau obatnya tetap boleh diubah di tabel (pensil) seperti obat lain. Resep dokter tidak
  ikut berubah.
- Baris hasil Ambil dihapus → bahannya bisa diambil lagi.
- Bahan bertuliskan **Tambah manual / lewat Cari Obat** tidak dikenali di master obat — tambahkan lewat
  **Cari Obat** (§5.1).
- Ambil tercatat di **Log Aktivitas** (*Ambil Racikan R1: … x4*).
- Stok apotek kurang tidak memblokir — sama dengan §5.1, muncul peringatan stok.

### 5.3 Ganti obat (stok kosong / sediaan lain)

1. Baris obat lama → tombol hapus → konfirmasi *"Hapus obat ini?"* → *"Obat berhasil dihapus."*
2. Tambah obat pengganti (§5.1); tulis alasannya di **Keterangan**, mis. *pengganti Amoksisilin 500 (stok kosong)*.

> 💡 **E-Resep dokter tidak ikut berubah.** Penggantian hanya mengubah obat yang ditagih dan diserahkan. Jendela
> Telaah dan cetakan E-Resep tetap menampilkan resep asli dokter — itulah bukti apa yang diresepkan. Tambah dan
> hapus obat tercatat di **Log Aktivitas** (*Tambah Obat: …*, *Hapus Obat #…*).

### 5.4 Mengubah baris, Kronis & Iter

Klik ikon pensil di baris → isian berubah menjadi form → **Simpan** (atau **Enter** di Catatan Khusus) →
*"Obat berhasil diperbarui."* Harga tidak bisa diubah di sini; hapus dan tambah ulang bila harga salah.

| Sakelar di baris edit | Muncul bila | Isi |
|---|---|---|
| **Kronis** | Pasien **BPJS** dan obat terdaftar di master Obat Kronis BPJS (badge **KRONIS**) | Qty dipecah **BPJS + Kronis**; terisi otomatis dari tabel pembagian (mis. 30 → 7 + 23). Jumlahnya harus sama dengan Qty: *"BPJS + Kronis (…) harus sama dengan Qty (…)."* |
| **Iter** | Dokter menyalakan **Status Iter** di E-Resep | **Jumlah Iter (kali)** — berapa kali resep boleh ditebus ulang |

Obat kronis memunculkan tombol **Cetak Kwitansi BPJS** dan **Cetak Obat Kronis** di kaki Administrasi; obat iter
memunculkan **Cetak Resep Iter** — semuanya setelah kasir memposting.

Pasien yang **Status PRB**-nya dinyalakan dokter mendapat tombol **Cetak Salinan Resep PRB**: daftar obat yang
diserahkan (termasuk racikan), ditandatangani apoteker, lalu dibawa pasien ke puskesmas/klinik sebagai acuan
resep berikutnya. Kertas ini bukan untuk mengambil obat ulang di apotek rumah sakit.

### 5.5 Etiket

Tombol **Etiket** di setiap baris mencetak etiket obat itu (nama pasien, umur, nama obat, aturan pakai, Exp. Date).

![Contoh cetakan etiket obat RJ](img/apt-06-etiket.jpg)

### 5.6 Pasien Iter — pengambilan ulangan

Pasien yang resepnya boleh diulang **tidak perlu didaftarkan ulang**. Buka **Apotek → Antrian Apotek → Pasien
Iter** (atau **Apotek → Pasien Iter RJ**). Resep masuk daftar sesudah kasir memposting kunjungan aslinya. Hanya untuk pasien **BPJS**.

![Daftar Pasien Iter](img/apt-10-pasien-iter.jpg)

| Kolom | Arti |
|---|---|
| **Riwayat Pengambilan** | *Sudah diambil 2 kali*, beserta tanggal tiap pengambilan. Dihitung sesudah kasir memposting; yang masih *Antri* atau dibatalkan tidak dihitung |
| **Masa Aktif** | Tanggal resep asal + jumlah iter × 35 hari (iter 2x = 70 hari). Sesudah itu muncul tanda *Masa iter sudah lewat* |
| **Estimasi iter ke-n** | Perkiraan tanggal tiap iter yang belum diambil, berjarak 30 hari dari pengambilan terakhir: *Kurang n hari*, *Sudah waktunya*, atau *Lewat n hari* |

1. Klik **Salin** di baris pasien.
2. Periksa obatnya. Matikan **Serahkan** bila obat tidak diberikan, betulkan **Jumlah** bila perlu. Harga memakai
   harga hari ini.
3. Klik **Buat Kunjungan Ulangan**. Kunjungan baru dibuat dengan klaim **KRONIS**, tanggal hari ini, dan No SEP
   resep asal ditambah **/ITER**. Administrasinya langsung terbuka di layar.
4. Periksa obat dan Exp. Date di tab **Obat**, cetak etiket, lalu kasir memposting dari tab **Kasir**.
5. Klik **Cetak Resep Iter** untuk pasien.

![Jendela Salin Resep Iter](img/apt-11-salin-iter.jpg)

| Tulisan di kertas pasien | Arti |
|---|---|
| **iter 2x, det orig** | Boleh diulang 2 kali; obat resep asli sudah diserahkan |
| **iter 2x, det iter 1x** (sisa 1x) | Ulangan ke-1 sudah diserahkan, tinggal 1 kali lagi |

> 💡 Mencari nama, No RM, atau No SEP mengabaikan saringan bulan dan masa aktif.
> Belum 30 hari tetap bisa disalin, hanya muncul peringatan. Bila jatah iter dari dokter sudah
> terpakai semua, muncul tanda **Iter sudah habis**; Salin tetap bisa dilanjutkan bila memang perlu. Salah menyalin: hapus obatnya, lalu **Batal Transaksi** di tab Kasir — tidak ikut terhitung.

---

## 6. Status pengambilan & Administrasi Selesai

Di bawah tab-tab Administrasi:

| Isian | Pilihan | Keterangan |
|---|---|---|
| **Status Pengambilan Obat** | **Ditunggu** / **Ditinggal** | Tersimpan langsung: *"Status resep "DITINGGAL" berhasil disimpan."* Tampil sebagai badge di antrian |
| **Keterangan Pasien** | Teks bebas | Tersimpan otomatis saat berhenti mengetik |
| **Administrasi Selesai** | Tombol | Mencatat nama petugas & jam: *"Administrasi berhasil disimpan."* Nama tampil di kolom Waktu Apotek |

> 💡 Administrasi Selesai hanya penanda bahwa apotek sudah selesai menyusun tagihan obat; kasir tetap bisa memproses
> tanpanya. Tidak ada tombol "kirim ke kasir" — pasien yang belum bayar otomatis tampil di **Antrian Kasir**.

---

## 7. Cetak E-Resep

Tombol **Cetak E-Resep** (muncul bila ada resep) menghasilkan PDF A4: identitas pasien (No SEP untuk pasien BPJS),
daftar obat di kiri, hasil **Telaah Resep** dan **Telaah Obat** di kanan, lalu kolom tanda tangan **Dokter
Pemeriksa**, **Pengkajian Resep**, **Pengkajian Obat** (gambar TTD diambil dari akun yang menandatangani), dan pasien.

![PDF E-Resep RJ dengan kolom telaah & tanda tangan apoteker](img/apt-07-cetak-eresep.jpg)

---

## 8. TaskId7 — obat diserahkan

Klik **TaskId7** saat obat diserahkan ke pasien → *"Berhasil keluar apotek pada …"*. Untuk poli spesialis,
TaskId 7 dikirim ke BPJS (*"TaskId 7: …"*). Pasien hilang dari filter **Belum Diserahkan**.

| Pesan | Artinya |
|---|---|
| *"TaskId6 (Masuk Apotek) harus dilakukan terlebih dahulu"* | Tekan TaskId6 dulu |
| *"TaskId7 sudah tercatat: …"* | Sudah pernah ditekan; jam di daftar tidak berubah |
| *"TaskId 7 sudah pernah dikirim ke BPJS"* | Kiriman BPJS sebelumnya sudah berhasil |

> ⚠️ Biasakan **TaskId7 hanya sekali**, tepat saat obat diserahkan. Jam Task ID dipakai BPJS untuk menilai waktu
> tunggu pelayanan farmasi.

---

## 9. Display antrian untuk ruang tunggu

Halaman publik **/display/antrian-apotek-rj** (tautan *Antrian Apotek RJ* di halaman depan SIRUS, tanpa login)
untuk TV di ruang tunggu apotek. Isinya pasien RJ hari ini:

| Kolom | Isi |
|---|---|
| **🕐 Proses Resep** | Pasien yang belum dibayar di kasir: nama, dokter/poli, nomor antrian apotek, badge *racikan* / *non racikan* / *menunggu resep* |
| **✅ Sudah Selesai** | Pasien yang sudah dibayar di kasir |

Ada pengumuman berkedip bahwa racikan butuh waktu tambahan ±15–30 menit. Daftar bergulir otomatis.

> ⚠️ Pasien pindah ke kolom *Sudah Selesai* karena **pembayaran kasir**, bukan karena TaskId7. Halaman tidak memuat
> data baru sendiri — muat ulang (F5) browser TV secara berkala.

![Layar TV Antrian Resep Rawat Jalan dua kolom](img/apt-08-display.jpg)

---

## 10. Setelah kasir — kunci

Begitu kasir menekan **Post Transaksi** ([Bagian 22](22-kasir-rj-ugd.md)):

- Tab Obat terkunci dengan pita *"Pasien sudah pulang — data obat terkunci, tidak dapat diubah."*
- Stok apotek berkurang sesuai qty di tab Obat.
- Kaki Administrasi menampilkan **Cetak Kwitansi Obat** (dan Kwitansi BPJS / Obat Kronis / Resep Iter bila ada).
- Di daftar, kolom Kasir menjadi *Selesai Pembayaran*.

Perlu mengubah obat setelah dibayar? Kasir harus **membatalkan transaksi** dulu (hak Batal Transaksi), baru tab
Obat terbuka kembali.

---

## Ringkas

1. **Apotek → Antrian Apotek** (tab Rawat Jalan) — filter Belum Diserahkan
2. **TaskId6** → nomor antrian apotek
3. **Telaah Resep & Obat** → isi butir → **TTD-E Telaah Resep** + **TTD-E Telaah Obat & Selesai** (Apoteker)
4. **Administrasi → Obat**: **Ambil** bahan racikan (kotak Racikan dari e-Resep), ganti obat + Keterangan, Kronis/Iter, cetak **Etiket**
5. **Status Pengambilan Obat** → **Administrasi Selesai**
6. **Cetak E-Resep** bila perlu → serahkan obat → **TaskId7**
7. Pasien ke kasir — setelah Post Transaksi, obat terkunci dan stok berkurang

## Ceklis

- [ ] Akun apoteker ber-role **Apoteker** dan punya gambar tanda tangan (untuk cetak E-Resep).
- [ ] Role Control: **Catat TaskID 6/7** dan **Buka Administrasi** dicentang untuk petugas apotek.
- [ ] Setiap resep pasien di-**TaskId6** saat mulai dikerjakan dan **TaskId7** saat diserahkan.
- [ ] Telaah Resep dan Telaah Obat ditandatangani apoteker (titik hijau di daftar).
- [ ] Semua bahan racikan bertanda **Sudah diambil** di kotak Racikan dari e-Resep — tidak ada racikan yang hanya tercatat di E-Resep.
- [ ] Obat pengganti diberi Keterangan alasannya.
- [ ] Baris berstok **(kurang)** dilengkapi dari gudang sebelum diserahkan.
- [ ] TV ruang tunggu menampilkan /display/antrian-apotek-rj dan dimuat ulang berkala.

Berikutnya: [Bagian 21 — Apotek UGD & Resep Rawat Inap](21-apotek-ugd-resep-ri.md).
