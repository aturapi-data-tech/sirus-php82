# Tutorial SIRUS — Bagian 34: Laporan Manajemen (Pelayanan, Penunjang, SIRS Online, Keuangan)

> Untuk **Admin**, **Manager Medis**, **Manager Umum**, **Supervisor Penunjang** (laporan penunjang & RL 3.8/3.9),
> dan **TU** (piutang pasien). Bagian ini membahas cara membaca layar laporan dan daftar laporan yang tersedia.
>
> Laporan akuntansi (Jurnal, Buku Besar, Laba Rugi, Neraca, Tutup Buku) ada di
> [Bagian 27 — Laporan Keuangan & Tutup Buku](27-laporan-keuangan-tutup-buku.md).

Semua laporan di sini **hanya membaca** data transaksi. Membuka laporan, mengganti filter, atau mengubah parameter
hitungan tidak mengubah data apa pun. Angkanya selalu terkini: koreksi transaksi kemarin langsung mengubah
laporan periode itu.

Laporan dikelompokkan dalam empat grup menu:

| Grup menu | Isi |
|---|---|
| **Laporan Pelayanan** | Kunjungan RJ/UGD/RI, hak kelas, Task ID antrian, rujukan, diagnosa, HAIs, operasi, transfer |
| **Laporan Penunjang** | Permintaan & pemeriksaan lab/radiologi, nilai kritis, mutasi obat |
| **Laporan SIRS Online** | Formulir RL Kemenkes (RL 3.x, 4.x, 5.x) |
| **Laporan Keuangan** | Pendapatan RS, jasa dokter/medis/karyawan, operasi, piutang pasien |

---

## 1. Pola layar laporan

Hampir semua laporan memakai salah satu dari tiga pola di bawah.

### a. Tahunan / Multi-Tahun (rekap + grafik)

Dipakai Laporan Kunjungan RJ/UGD/RI, Permintaan & Pemeriksaan Lab/Radiologi, Pendapatan RS, dan Transfer Antar
Ruangan.

![Laporan Kunjungan RI, periode Tahunan](img/lpm-01-kunjungan-ri.jpg)

- **Periode: Tahunan**: satu tahun, satu baris per bulan.
- **Periode: Multi-Tahun**: rentang tahun (bawaan 5 tahun terakhir), satu baris per tahun. Cocok untuk melihat
  tren.
- Kotak **Ringkasan** di atas tabel menampilkan angka total di judulnya. Klik **Lihat detail** untuk membuka kartu
  angkanya. Isian **Tahun** (atau rentang tahun) ada di kartu tersebut atau langsung di atas tabel.
- Di bawah tabel ada **grafik tren**, dan pada beberapa laporan ada rincian per poli/dokter/bangsal.
- Bulan yang belum berjalan tampil abu-abu dengan angka 0.

![Mode Multi-Tahun: satu baris per tahun, grafik tren di bawahnya](img/lpm-02-multi-tahun.jpg)

### b. Bulanan dengan daftar

Dipakai Task ID Antrian, Monitoring SATUSEHAT, Pendapatan Jasa Dokter/Medis/Karyawan, Laporan Bulanan Operasi,
Piutang Pasien, dan laporan detail lab/radiologi. Isinya daftar kunjungan/transaksi yang bisa dicari dan disaring
(bulan `mm/yyyy`, klaim, dokter, poli, unit, dan sebagainya), dengan rekap di atasnya.

### c. Formulir RL SIRS Online

Lihat [§4](#4-laporan-sirs-online-rl).

> 💡 Tombol **segarkan** (panah melingkar) memuat ulang angka; tombol **reset** (panah balik) mengembalikan semua
> filter ke bawaan. Pasien **Kronis** (klaim KR) tidak dihitung di laporan kunjungan & penunjang.

---

## 2. Laporan Pelayanan

| Laporan | Isi | Pola |
|---|---|---|
| **Laporan Kunjungan RJ** | Kunjungan per bulan/tahun: BPJS/UMUM, pasien baru/lama, rincian per poli | Tahunan / Multi-Tahun |
| **Laporan Kunjungan UGD** | Sama, ditambah rincian per dokter dan triase P1–P4 | Tahunan / Multi-Tahun |
| **Laporan Kunjungan RI** | Pasien **pulang** per bulan/tahun, indikator **BOR, ALOS, TOI, BTO**, rincian per bangsal | Tahunan / Multi-Tahun |
| **Kunjungan RJ / UGD per Hak Kelas**, **Rawat Inap per Hak Kelas** | Pasien BPJS menurut hak kelas 1/2/3 di SEP; RI juga menghitung yang **naik kelas** | Tahunan / Multi-Tahun |
| **Task ID Antrian RJ** | Waktu pelayanan BPJS Antrol (Task 1–7) per kunjungan; bisa disaring hanya yang belum lengkap | Bulanan |
| **Task ID Antrian UGD** | Waktu datang → periksa → apotek → obat selesai | Bulanan |
| **Evaluasi Dokter RJ** | Per dokter: jumlah pasien dibanding kuota jadwal, jam mulai & selesai dibanding jadwal, lama pasien di poli (Task 4 → 5), dan waktu per pasien; klik baris untuk daftar pasien (harian) atau rincian per tanggal (bulanan) | Harian / Bulanan |
| **Evaluasi Rujukan Keluar** | Rujukan keluar dari VClaim BPJS: poli & dokter perujuk, faskes tujuan, diagnosa | Rentang tanggal |
| **Evaluasi Rujukan Masuk** | Rujukan masuk RJ: faskes perujuk, poli penerima, diagnosa | Rentang tanggal |
| **Monitoring Pengiriman SATUSEHAT** (grup menu **SATUSEHAT**) | Kunjungan yang sudah/belum terkirim per bulan, capaian kelengkapan | Bulanan |
| **Hitung Jumlah Diagnosa** | Jumlah kunjungan & pasien untuk satu ICD-10 (lihat §2b di bawah) | Bulanan / Tahunan |
| **Surveilans HAIs** | Insiden rate bulanan IAD, Plebitis, ISK, VAP, HAP, ILO dari modul Surveilans HAIs EMR RI | Tahunan |
| **Kasus Operasi (OK)** | Jumlah kasus per dokter operator per jenis operasi | Bulanan / Tahunan |
| **Transfer Antar Ruangan** | Transfer stok medis & non-medis antar ruangan, rute Dari → Ke | Tahunan / Multi-Tahun |

> **Evaluasi Dokter RJ: persen terisi dan selisih jadwal adalah perkiraan.** Jam dan kuota di HFIS bisa berubah
> sesuai kebutuhan dokter, misalnya kuota 10, lalu 15, lalu 8. SIRUS hanya menyimpan jadwal terakhir, jadi angka
> tanggal atau bulan yang sudah lewat ikut berubah setiap jadwal diubah. Jumlah pasien, lama di poli, dan waktu per
> pasien tidak terpengaruh.

### a. Laporan Kunjungan RI dan indikatornya

Laporan ini dihitung dari **tanggal pulang**, jadi hanya pasien yang sudah pulang yang masuk. Tabel periodenya
dibagi empat kelompok kolom:

| Kelompok | Isi |
|---|---|
| **Pasien Keluar** | Total, pasien unik, BPJS, UMUM |
| **Komponen Hitungan** | Hari kalender, TT × hari, pasien keluar yang dihitung, Σ hari rawat |
| **Indikator** | **BOR** (pemakaian tempat tidur), **ALOS** (rata-rata lama dirawat), **TOI** (rata-rata TT kosong), **BTO** (perputaran TT) |
| **Data Janggal** | Jumlah data yang dikeluarkan dari hitungan, LOS < 1 hari, status tidak sesuai |

Komponen hitungan sengaja ditampilkan supaya angka indikator yang aneh bisa dilacak. Kartu tambahan:

- **Parameter TT per Bangsal** (klik **Atur**): jumlah TT yang dipakai per bangsal, dan sakelar **Dihitung BOR**
  untuk mengeluarkan bangsal seperti bed bayi. Perubahan di sini **hanya untuk tampilan saat itu**; master bed
  tidak berubah.
- **Rumus**: perhitungan setiap indikator dengan angka sebenarnya.
- **Pemeriksaan Data**: daftar data janggal. **Merah** = tidak ikut hitungan indikator (mis. tanggal pulang lebih
  awal dari tanggal masuk, lama dirawat melewati batas wajar). **Kuning** = tetap dihitung tetapi perlu dicek (mis.
  dirawat kurang dari 24 jam). Batas lama dirawat wajar bisa diubah di kartu ini.

> 💡 Bila BOR suatu bulan tampak terlalu tinggi, buka **Pemeriksaan Data** lebih dulu. Satu pasien yang tanggal
> pulangnya terlambat diisi bisa menggeser BOR bangsal kecil.

### b. Hitung Jumlah Diagnosa

![Hitung Jumlah Diagnosa untuk J06, tahun 2026](img/lpm-03-hitung-diagnosa.jpg)

1. Ketik kode atau nama diagnosa di **Diagnosa (ICD-10)**, lalu pilih. Bila memilih kode **kategori** (mis. J06),
   semua sub-kodenya (J06.0, J06.9, …) ikut dihitung dan tampil di **Rincian per Kode**.
2. **Sumber Diagnosa**: **EMR** (diagnosa dokter), **Klaim iDRG**, atau **Klaim INACBG** (diagnosa hasil coder
   di Casemix). Kolom **Primer** hanya muncul untuk sumber klaim.
3. **Mode**: **Bulanan** (`mm/yyyy`) atau **Tahunan** (`yyyy`).
4. Hasil: jumlah **kunjungan**, **pasien unik**, laki-laki dan perempuan, per jalur RJ/UGD/RI.
5. Klik baris jalur untuk melihat **daftar pasiennya**.

### c. Evaluasi Rujukan Keluar / Masuk

Kedua laporan dibuka dengan mengisi rentang tanggal lalu klik **Ambil Data**.

- **Rujukan Keluar** mengambil daftar rujukan dari **VClaim BPJS**, lalu melengkapinya dengan poli & dokter
  perujuk dari SIRUS. Diagnosa dan poli tujuan hanya ada di data detail BPJS, jadi bila sebagian baris belum
  lengkap, klik **Lengkapi Detail** beberapa kali; setiap klik menarik sebagian. Detail yang sudah diambil
  disimpan 30 hari.
- **Rujukan Masuk** (Rawat Jalan) tidak memanggil BPJS. Faskes perujuk diambil dari data SEP yang tersimpan saat
  pendaftaran, sehingga cukup sekali klik.
- Hasil yang sudah diambil berlaku sementara. Bila layar menyatakan datanya kedaluwarsa, klik **Ambil Data** lagi.
- **Unduh CSV** mengunduh seluruh baris periode untuk diolah di Excel.

---

## 3. Laporan Penunjang

| Laporan | Isi | Pola |
|---|---|---|
| **Permintaan Lab** / **Permintaan Radiologi** | Jumlah permintaan dari RJ/UGD/RI, BPJS/UMUM, revenue, dokter pengirim terbanyak | Tahunan / Multi-Tahun |
| **Pemeriksaan Lab** / **Pemeriksaan Radiologi** | Volume per item dan 20 item terbanyak (Hb, GDS, Foto Thorax, USG, …) | Tahunan / Multi-Tahun |
| **Lab Internal & Rujukan** | Detail per pasien dan rekap, dipisah lab internal vs lab rujukan | Bulanan / Tahunan |
| **Nilai Kritis Laboratorium** | Hasil lab yang melewati ambang kritis (tinggi/rendah) | Bulanan / Tahunan |
| **Radiologi Detail per Pasien** | Detail per pasien dan rekap per unit RJ/UGD/RI | Bulanan / Tahunan |
| **Mutasi Obat** | Keluar-masuk obat bulanan & tahunan, per gudang & per unit | Bulanan / Tahunan |

> 💡 **Permintaan** menghitung order (satu order bisa berisi banyak item); **Pemeriksaan** menghitung item yang
> dikerjakan. Untuk volume kerja laboratorium, pakai Pemeriksaan.

> ⚠️ **Nilai Kritis** hanya menampilkan item lab yang **ambang kritisnya sudah diisi** di master laboratorium
> ([Bagian 16](16-master-laboratorium.md)). Item tanpa ambang tidak pernah muncul, walaupun hasilnya ekstrem.

---

## 4. Laporan SIRS Online (RL)

Laporan RL menyusun angka sesuai **format formulir SIRS Online Kemenkes**, untuk disalin ke portal SIRS Online.

![RL 3.2 Rawat Inap, Juni 2026](img/lpm-04-rl-3-2.jpg)

| RL | Isi | Periode |
|---|---|---|
| **RL 3.2 Rawat Inap** | Pasien awal bulan, masuk, pindahan, keluar hidup/mati, hari perawatan per kelas, per jenis pelayanan | Bulan |
| **RL 3.3 Rawat Darurat** | Kunjungan UGD per jenis pelayanan | Bulan |
| **RL 3.4 Pengunjung** | Pasien unik baru/lama (lintas RJ, UGD, RI) | Bulan |
| **RL 3.5 Kunjungan** | Kunjungan RJ + UGD per jenis kegiatan, dalam/luar kota | Bulan |
| **RL 3.8 Laboratorium** | Pemeriksaan lab per jenis (138 jenis), per gender | Bulan |
| **RL 3.9 Radiologi** | Pemeriksaan radiologi per jenis (Foto, CT, USG, MRI, …) | Bulan |
| **RL 3.15 Kesehatan Jiwa** | Kunjungan Poli Psikiatri per jenis kegiatan | Tahun |
| **RL 3.19 Cara Bayar** | Pasien per cara bayar (BPJS, Umum, asuransi, …) | Tahun |
| **RL 4.1 Morbiditas RI** | ICD-10 × kelompok umur × gender × hidup/mati | Tahun |
| **RL 4.2 / 4.3** | 10 besar penyakit RI / 10 besar penyebab kematian RI | Tahun |
| **RL 5.1 Morbiditas RJ** | ICD-10 × umur × gender, kasus baru & kunjungan | Tahun |
| **RL 5.3 Top 10 Kunjungan RJ** | 10 ICD-10 dengan kunjungan terbanyak di poliklinik | Tahun |

Cara pakai:

1. Pilih **Bulan** dan/atau **Tahun** sesuai jenis RL.
2. Buka panel biru **Panduan: sumber data & cara hitung** untuk melihat data apa yang dihitung dan bagaimana
   pemetaannya. Contoh di RL 3.2: jenis pelayanan ditentukan dari poli **DPJP Utama**; poli yang tidak cocok
   masuk baris *Tidak Ada Data*.
3. Salin angka ke formulir SIRS Online.

> ⚠️ RL morbiditas (4.x, 5.x) memakai **diagnosa ICD-10** yang ditulis dokter. Kunjungan tanpa diagnosa tidak
> terhitung. Pastikan diagnosa EMR lengkap sebelum menyusun laporan tahunan.

---

## 5. Laporan Keuangan

![Pendapatan RS Keseluruhan, tahun 2026](img/lpm-05-pendapatan-rs.jpg)

| Laporan | Isi | Siapa |
|---|---|---|
| **Pendapatan RS Keseluruhan** | Total pendapatan RJ + UGD + RI, dipisah BPJS / UMUM, dengan grafik tren | Admin, Manager |
| **Pendapatan Jasa Dokter** | Jasa medis dokter per bulan, disetujui / belum disetujui BPJS | Admin, Manager |
| **Monitoring Jasa Dokter** | Pergerakan transaksi jasa per dokter & jalur dibanding bulan lalu, yaitu data yang dikirim ke SIAP untuk penggajian; bisa diunduh Excel | Admin, Manager |
| **Pendapatan Jasa Medis** | Paket jasa medis per bulan (RJ/UGD/RI) | Admin, Manager |
| **Pendapatan Jasa Karyawan** | Paket jasa karyawan per bulan (RJ/UGD; RI tidak ada) | Admin, Manager |
| **Laporan Bulanan Operasi** | Tindakan kamar operasi per bulan: operator, anestesi, tarif; bisa diunduh Excel | Admin, Manager |
| **Piutang Pasien (Cicilan / Bon)** | Pasien dengan transaksi belum lunas di RJ/UGD/RI dan sisa piutangnya; bisa diunduh Excel | Admin, Manager, TU |

> 💡 **Pendapatan RS** hanya menghitung kunjungan yang **sudah final**: RJ/UGD yang sudah selesai di kasir, dan RI
> yang sudah pulang. Pasien yang masih dirawat belum masuk, sehingga angka bulan berjalan masih akan bertambah.

> 💡 Angka pendapatan di sini adalah **tagihan pelayanan**. Penerimaan kas dan posisi keuangan dibaca di Saldo
> Kas, Laba Rugi, dan Neraca ([Bagian 26](26-kas-piutang.md), [Bagian 27](27-laporan-keuangan-tutup-buku.md)).

---

## 6. Jadwal laporan (saran)

| Kapan | Laporan |
|---|---|
| Harian / mingguan | Evaluasi Dokter RJ, Task ID Antrian RJ & UGD, Nilai Kritis Laboratorium, Monitoring Pengiriman SATUSEHAT |
| Awal bulan (untuk bulan lalu) | RL bulanan (3.2, 3.3, 3.4, 3.5, 3.8, 3.9), Laporan Kunjungan RI (BOR/ALOS/TOI/BTO), Surveilans HAIs, laporan Keuangan |
| Awal tahun (untuk tahun lalu) | RL tahunan (3.15, 3.19, 4.x, 5.x), Laporan Kunjungan & Penunjang mode Multi-Tahun |
| Sewaktu-waktu | Hitung Jumlah Diagnosa, Evaluasi Rujukan, Piutang Pasien |
