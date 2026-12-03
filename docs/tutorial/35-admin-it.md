# Tutorial SIRUS — Bagian 35: Admin & IT (Akun, Hak Akses, Pemantauan Sistem)

> Untuk **Admin / Unit IT**. Sebagian halaman juga terbuka untuk **Manager Umum** (ruang server, Log Cetak) dan
> **Manager Medis** (Log Cetak). Bagian ini membahas pengelolaan akun & hak akses, halaman pemantauan sistem, dan
> catatan ruang server untuk akreditasi.
>
> Terkait: [Bagian 13 §3.11 — User Control & Role Control](13-urutan-master.md) (persiapan awal) ·
> [Bagian 33 — Down Time](33-down-time.md).

Menu bagian ini ada di grup **Sistem**:

| Halaman | Kegunaan | Siapa |
|---|---|---|
| **User Control** | Akun petugas, role, status aktif, akses kas | Admin |
| **Role Control** | Hak akses tiap role: halaman, tombol, aksi khusus | Admin |
| **User Online** | Siapa yang sedang login | Admin |
| **Oracle Session Monitor** | Sesi database yang saling mengunci, query lama, kill session | Admin |
| **Monitor Server** | Kesehatan web server: worker, timeout, slowlog, error | Admin |
| **Log BPJS / E-Klaim API** | Riwayat panggilan ke BPJS, SATUSEHAT, SIRS, iDRG/INACBG | Admin |
| **Log Cetak** | Jejak setiap PDF yang dicetak | Admin, Manager Medis, Manager Umum |
| **Mounting Control** | Sambungan folder berbagi (file server) | Admin |
| **Pemantauan Suhu / Akses Ruang Server** | Formulir MRMIK 2.2 | Admin, Manager Umum |

> ⚠️ Beberapa halaman di sini **langsung mengubah sistem yang sedang dipakai** (kill session, mount/unmount, hapus
> log, cabut role). Pastikan Anda tahu dampaknya sebelum menekan tombolnya.

---

## 1. User Control: akun petugas

**Sistem → User Control**.

![User Control: daftar akun, role, status, dan tombol aksi](img/adm-it-01-user-control.jpg)

Bagian atas berisi pencarian (kode, nama, email) dan **chip role** untuk menyaring user per role. Setiap baris
akun menampilkan:

| Kolom | Isi |
|---|---|
| **User** | Nama, email, tanggal dibuat, dan gambar tanda tangan (bila sudah diunggah) |
| **Setup** | **Kode** (kaitan ke master dokter), **Karyawan** (EMP ID, untuk atribusi transaksi), **SIP**, **Profesi** |
| **Role** | Role yang dipegang. Klik ikon pensil di sampingnya untuk memberi/mencabut role langsung |
| **Aksi & Status** | Sakelar **Aktif / Nonaktif**, **Edit User**, **Kelola Kas**, **Hapus** |

### Membuat / mengubah akun

Klik **Tambah User** (atau **Edit User**). Isian:

| Isian | Catatan |
|---|---|
| **Kode User** * | Untuk **dokter wajib sama persis dengan ID Dokter** di Master Dokter. Kode ini menghubungkan akun dengan data dokter (DPJP, TTD, jasa) |
| **Nama User** *, **Email** * | Email dipakai untuk login |
| **Karyawan (EMP ID)** | Dipilih dari data karyawan aktif. Wajib bagi petugas yang membuat transaksi (kasir, apotek, administrasi) dan coder iDRG |
| **SIP** | Khusus dokter |
| **Profesi Klinis** | Menentukan tab profesi saat menandatangani CPPT/SBAR. Pilihan **Otomatis** mengikuti role pertama |
| **Tanda tangan** | Gambar TTD untuk dokumen yang dicetak |
| **Status Akun** | Aktif / Nonaktif |
| **Password**, **Konfirmasi** | Minimal 6 karakter. Saat mengedit, kosongkan bila tidak ingin mengganti |

### Menonaktifkan & menghapus

- **Nonaktifkan** akun petugas yang keluar atau cuti panjang. Akun nonaktif tidak bisa login, dan bila sedang
  login akan dikeluarkan pada klik berikutnya. Data transaksi yang pernah dibuatnya tetap utuh. Anda tidak bisa
  menonaktifkan akun sendiri.
- **Hapus** hanya untuk akun yang salah dibuat. Akses kasnya ikut terhapus. Untuk petugas yang keluar, pilih
  **Nonaktif**, bukan Hapus.

### Kelola Kas

**Kelola Kas** menentukan akun kas/bank yang boleh dipakai user saat menerima pembayaran. Tombolnya baru aktif
setelah **EMP ID** terisi. Tanpa akses kas, kasir dan apotek mendapat pesan *"Akun kas anda belum terkonfigurasi"*.

---

## 2. Role Control: hak akses

**Sistem → Role Control** menampilkan semua role beserta ringkasan haknya (jumlah halaman dan aksi khusus) dan
jumlah user pemegangnya.

![Role Control: daftar role](img/adm-it-02-role-control.jpg)

Klik **Edit** pada sebuah role untuk membuka matriks hak akses:

![Matriks hak akses role Gizi, disaring "gizi"](img/adm-it-03-hak-akses.jpg)

| Kolom | Arti |
|---|---|
| **Lihat** | Menu tampil di sidebar dan halaman bisa dibuka |
| **Tambah / Ubah / Hapus** | Tombol aksi di halaman itu |
| **Khusus** | Hak di luar keempatnya, misalnya buka administrasi, buka modul dokumen, kirim bridging, batal transaksi |

Cara pakai:

1. Ketik di **Cari menu / aksi…** untuk mempersempit daftar.
2. Nyalakan atau matikan sakelar per sel. Tombol **semua** pada baris judul menyalakan/mematikan satu kolom atau
   satu program sekaligus.
3. Klik **Perbarui** (atau **Simpan** untuk role baru). Perubahan baru berlaku setelah disimpan.

Tanda di matriks:

- **·** berarti aksi itu memang tidak ada di halaman tersebut.
- **—** berarti hak itu belum dibuat di database. Biasanya terbentuk otomatis setelah pembaruan aplikasi; bila
  tetap muncul, jalankan `php artisan akses:sinkron` di server.

> 💡 User mendapat **gabungan** hak dari semua role yang dipegangnya. Bila seorang petugas melihat menu yang
> seharusnya tidak boleh, periksa semua role-nya, bukan hanya satu.

> 💡 Pembaruan aplikasi yang menambah menu baru membuat hak barunya beserta centang awalnya secara otomatis.
> Centang yang sudah Anda cabut **tidak** dikembalikan.

---

## 3. Pemantauan sistem

### a. User Online

Daftar user yang aktif dalam beberapa menit terakhir (bawaan 5 menit, bisa diubah 1–60). Berguna sebelum
maintenance terencana: Anda bisa melihat siapa yang masih bekerja dan perlu diberi tahu.

### b. Oracle Session Monitor

Untuk keadaan ketika aplikasi **macet/lama** karena database. Tiga tab:

| Tab | Isi |
|---|---|
| **Locks** | Sesi yang saling mengunci: *blocker* (penahan) dan *waiter* (yang menunggu) |
| **Long-Running** | Sesi aktif yang berjalan lama, beserta SQL-nya |
| **Long Ops** | Operasi server panjang dengan persentase kemajuan |

Tombol **Kill** mengakhiri sesi; **Disconnect** memutus paksa sambungannya (dipakai bila Kill hanya menandai sesi
sebagai KILLED tanpa benar-benar berhenti).

> ⚠️ Pada kasus lock, cukup **kill blocker**-nya; semua waiter akan lepas sendiri. Mematikan sesi membatalkan
> transaksi yang belum tersimpan pada sesi itu. Pastikan sesi tersebut memang macet, bukan proses besar yang sedang
> berjalan normal.

### c. Monitor Server

Dipakai saat pengguna melaporkan aplikasi **tidak bisa dibuka atau timeout**.

![Monitor Server, tab Ringkasan & Worker](img/adm-it-05-monitor-server.jpg)

- Kotak status di atas: **Server NORMAL**, **Waspada**, atau **Bahaya**, dihitung dari 15 menit terakhir.
- Empat angka hari ini: timeout Apache (504), pool mentok *max_children*, worker dimatikan, error Laravel.
- Tab lain: **Timeout Apache** (halaman yang gagal), **Log PHP-FPM**, **Slowlog** (baris kode yang lambat),
  **Error Laravel**, dan **Setup Server**.

Tabel **Tanda-tanda: kapan harus waspada** di tab Ringkasan menjelaskan ambang setiap indikator dan langkah yang
perlu dilakukan. Contoh:

| Indikator | Waspada | Bahaya | Yang dilakukan |
|---|---|---|---|
| Worker aktif dibanding batas | 70–89% | ≥ 90% | Lihat worker yang paling lama sibuk |
| Antrean request | — | > 0 | Semua worker sibuk; cari request yang menahan worker |
| Timeout Apache (504) | ada hari ini | ada di 15 menit terakhir | Tab Timeout Apache untuk melihat halamannya |

### d. Log BPJS / E-Klaim API

Riwayat setiap panggilan ke layanan luar: **V-Claim**, **Antrean**, **Aplicares**, **I-Care**, **SIRS Online**,
**SATUSEHAT**, dan iDRG/INACBG. Saring per tanggal, **Service**, dan **Status** (2xx sukses, 4xx kesalahan
permintaan, 5xx kesalahan server). Gunakan saat petugas melaporkan bridging gagal: buka log pada jam kejadian dan
baca respons dari layanan tujuan.

Tombol hapus menghapus **semua log yang cocok dengan filter aktif**. Hanya admin yang bisa. Periksa filternya
dulu; log yang terhapus tidak bisa dikembalikan.

### e. Log Cetak

Setiap PDF yang dibuat SIRUS tercatat: waktu, pencetak, IP, dokumen (beserta kode formulir RM), pasien, dan
sumbernya. Pakai untuk menelusuri siapa mencetak dokumen rekam medis pasien tertentu.

![Log Cetak](img/adm-it-04-log-cetak.jpg)

Cari dengan judul, user, No RM, nama pasien, kode formulir, atau IP, dalam rentang tanggal tertentu.

### f. Mounting Control

SIRUS membaca berkas hasil radiologi, hasil penunjang EMR, lab luar, berkas BPJS, dan berkas scan luar dari
**folder berbagi di file server**. Halaman ini menyambungkan (mount) folder-folder itu.

![Mounting Control](img/adm-it-06-mounting.jpg)

Setiap kartu share (RAD, EMR, Lab, BPJS, Berkas Scan Luar) memiliki tombol **Cek Status**, **Buat Folder**,
**Mount**, dan **Unmount**. Label **Terhubung / Tidak Terhubung** menunjukkan keadaannya. Panel kanan
**Konsep Mounting File Server** menjelaskan alurnya: unggah → sinkron ke file server → dibaca lewat mount.

> 💡 Bila petugas melaporkan foto radiologi atau berkas upload tidak tampil, klik **Cek Status** pada share
> terkait. Bila *Tidak Terhubung*, klik **Mount**.

> ⚠️ **Unmount** / **Unmount All** memutus akses semua pengguna ke berkas tersebut. Jangan dilakukan pada jam
> pelayanan.

---

## 4. Ruang server (MRMIK 2.2)

Dua formulir pencatatan untuk akreditasi. Keduanya mempunyai filter **Bulan**, ringkasan bulanan, dan tombol
**Cetak Bulan Ini** untuk rekap yang ditandatangani.

### Pemantauan Suhu Ruang Server

Klik **Catat Suhu**:

![Catat Pengukuran Suhu](img/adm-it-07-suhu.jpg)

- **Waktu Pemantauan** (tombol jam mengisi waktu sekarang), **Suhu AC**, **Suhu Ruang** (wajib), **Status AC**.
- **Kondisi dihitung otomatis**: **N — Normal** bila suhu ruang dalam rentang standar **18–27 °C**, selain itu
  **TN — Tidak Normal**.
- Bila kondisi Tidak Normal, **Tindak Lanjut wajib diisi** (mis. *AC dinyalakan penuh, lapor teknisi pukul
  10.00*).

### Pemantauan Akses Ruang Server

Klik **Catat Kunjungan** setiap kali ada orang masuk ruang server: **Nama**, **Unit / Instansi**, **Jenis
Pengunjung** (petugas IT, pegawai unit lain, vendor, auditor, lainnya), **Keperluan** (perawatan, perbaikan,
instalasi, backup/restore, pemantauan, audit, lainnya), **Waktu Masuk**, **Waktu Keluar** (boleh diisi saat
keluar), perangkat yang dibawa masuk, dan catatan.

---

## 5. Ceklis rutin Admin/IT (saran)

| Kapan | Yang dicek |
|---|---|
| Setiap hari | Suhu ruang server; Monitor Server (status & error hari ini); Mounting Control bila ada laporan berkas tak tampil |
| Setiap ada petugas baru / keluar | User Control: buat akun (kode dokter = ID dokter, EMP ID), role, Kelola Kas; nonaktifkan yang keluar |
| Setelah pembaruan aplikasi | Role Control: periksa menu baru sudah dicentang untuk role yang tepat |
| Saat ada keluhan bridging | Log BPJS / E-Klaim API pada jam kejadian |
| Saat aplikasi macet | Monitor Server → Oracle Session Monitor (Locks) |
| Bulanan | Cetak rekap suhu & akses ruang server; rekam kejadian down time ([Bagian 33](33-down-time.md)) |
