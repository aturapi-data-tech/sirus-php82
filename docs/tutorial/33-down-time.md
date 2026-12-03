# Tutorial SIRUS — Bagian 33: Down Time (Waktu Henti SIMRS)

> Untuk **semua unit** (formulir & daftar tarif) dan **Unit IT / Manager Umum** (pelaporan DT-01). Bagian ini
> membahas persiapan sebelum SIRUS tidak bisa diakses, cara bekerja manual selama gangguan, dan langkah sesudah
> sistem pulih. Acuan akreditasi: **MRMIK 13.1 — Penanganan Down Time**.

*Down time* (waktu henti) adalah keadaan SIRUS tidak dapat diakses. Ada dua jenis:

- **Terencana**: maintenance atau pembaruan aplikasi, sudah dijadwalkan.
- **Tidak terencana**: listrik padam, jaringan putus, server rusak, dan sebagainya.

Selama down time pelayanan pasien **tetap berjalan** dengan formulir kertas. Setelah sistem pulih, isi formulir
itu dientri ulang ke SIRUS supaya rekam medis dan tagihan tetap lengkap.

Menu **Down Time** berisi tiga halaman:

| Menu | Siapa | Kegunaan |
|---|---|---|
| **Formulir Manual Down Time** | Semua role | Mengunduh formulir kertas cadangan (34 formulir) |
| **Daftar Tarif Down Time** | Semua role | Mencetak price list untuk menulis nominal biaya secara manual |
| **Pelaporan Down Time SIMRS** | Admin, Manager Umum | Merekam formulir DT-01 (log kejadian) ke sistem sesudah pulih |

> ⚠️ Saat SIRUS mati, halaman-halaman ini **ikut tidak bisa dibuka**. Formulir dan daftar tarif harus sudah
> **dicetak sebelumnya** dan disimpan di map khusus di setiap unit.

---

## 1. Formulir Manual Down Time

**Down Time → Formulir Manual Down Time**.

![Katalog Formulir Manual Down Time](img/dt-01-formulir.jpg)

Formulir dikelompokkan per **area** (tab di atas). Angka di setiap tab menunjukkan jumlah formulirnya:

| Area | Kode formulir | Contoh isi |
|---|---|---|
| **Umum / IT** | DT-01 – DT-03 | Log kejadian, pemberitahuan down time terencana, ceklist rekonsiliasi |
| **EMR Rawat Jalan** | RJ-EMR-01 – 04 | Asesmen perawat, asesmen medis & diagnosa, penilaian, permintaan penunjang |
| **Administrasi RJ** | RJ-ADM-01 – 03 | Pendaftaran, rincian biaya, register harian |
| **EMR UGD** | UGD-EMR-01 – 05 | Triase, asesmen medis, observasi & obat, penunjang cito, transfer/rujukan |
| **Administrasi UGD** | UGD-ADM-01 – 03 | Pendaftaran, rincian biaya, register harian |
| **EMR Rawat Inap** | RI-EMR-01 – 07 | Asesmen awal, CPPT, SBAR, observasi, pemberian obat, ringkasan pulang |
| **Administrasi RI** | RI-ADM-01 – 03 | Pendaftaran & penjaminan, rincian biaya, sensus & mutasi kamar |
| **Kasir** | KSR-01 – 03 | Kwitansi manual, register penerimaan, serah terima kas shift |
| **Apotek** | APT-01 – 03 | Resep & telaah, etiket obat, register pengeluaran obat |

Setiap kartu formulir memuat:

- **Kode**, judul, dan unit pemakainya
- Ringkasan isi formulir
- Kotak kuning **Entri ulang di:**, yaitu menu SIRUS tempat isi formulir ini dimasukkan setelah sistem pulih
- Tombol **Lihat** (pratinjau) dan **Unduh PDF**

![Pratinjau formulir DT-03](img/dt-02-pratinjau.jpg)

### Menyiapkan map formulir

1. Pilih tab area unit Anda.
2. Klik **Unduh Bundel PDF (area ini)**. Bundel berisi sampul, daftar isi, dan semua formulir area tersebut.
3. Cetak dan gandakan secukupnya, lalu simpan di map **Formulir Down Time** di unit.

Tab **Semua** mengunduh bundel lengkap (34 formulir). Bundel lengkap ini berat; tunggu sampai muncul unduhan
(bisa sampai sekitar 2 menit).

> 💡 Panel biru **Panduan pemakaian formulir manual down time** di atas daftar merangkum aturan pakainya. Klik
> untuk membuka.

---

## 2. Daftar Tarif Down Time

**Down Time → Daftar Tarif Down Time**. Formulir rincian biaya dan kwitansi manual tetap harus diisi nominal.
Halaman ini mencetak tarif dari **master yang sama** dengan yang dipakai Administrasi RJ/UGD/RI, sehingga angka
yang ditulis tangan sama dengan angka yang muncul saat dientri ulang.

![Daftar Tarif Down Time, kategori Jasa Medis](img/dt-03-tarif.jpg)

Kategori (tab):

| Kategori | Dipakai untuk |
|---|---|
| **Karcis & Jasa Dokter RJ/UGD** | Administrasi RS, tarif poli & dokter UGD (RJ-ADM-02, UGD-ADM-02) |
| **Kamar & Akomodasi** | Tarif per hari tiap kamar (RI-ADM-01, RI-ADM-02) |
| **Visite & Konsul Dokter** | Tarif visite/konsul per dokter per kelas, Umum & BPJS |
| **Jasa Medis / Tindakan** | Tindakan & jasa paramedis |
| **Jasa Dokter** | Jasa dokter di luar visite & konsul |
| **Jasa Karyawan** | Jasa karyawan yang ditagihkan ke pasien |
| **Laboratorium**, **Radiologi** | Tarif pemeriksaan penunjang |
| **Obat & Alkes** | Harga obat |
| **Lain-lain** | Biaya lain-lain |

Cara membaca tabel **Jasa Medis** dan **Jasa Dokter**:

- Kolom kuning **Tarif Poli** dipakai pasien **rawat jalan & UGD**.
- Kolom biru **Tarif Rawat Inap per Kelas Kamar** dipakai pasien **rawat inap**, sesuai kelas kamarnya.
- Angka **abu-abu** berarti kelas itu belum punya tarif sendiri, jadi mengikuti tarif poli.
- Kolom **BPJS** dipakai untuk pasien klaim BPJS. Bila kosong, pakai tarif umum.
- Tanda **—** berarti tarif belum diisi di master. Tanyakan ke bagian administrasi sebelum menulis nominal.

Tombol di kanan atas:

- **Unduh PDF kategori ini**: hanya kategori yang sedang dibuka (mengikuti kata kunci pencarian bila diisi).
- **Unduh PDF semua kategori**: seluruh tarif dalam satu berkas.

> ⚠️ Tarif berubah mengikuti master. Tanggal cetak tertera di kop setiap halaman. **Cetak ulang** setiap kali ada
> perubahan tarif, dan buang cetakan lama.

---

## 3. Saat down time berlangsung

1. **Down time terencana**: Unit IT mengirim pemberitahuan **DT-02** ke seluruh unit **minimal 3 hari
   sebelumnya**. Setiap unit mengecek map formulir dan menandatangani tanda terimanya.
2. Begitu SIRUS tidak bisa dibuka, laporkan ke Unit IT (telepon, grup, atau datang langsung).
3. Ambil map formulir unit, lalu catat **semua** pelayanan dengan tulisan tangan di formulir yang sesuai.
4. Tulis **jam kejadian sebenarnya**, bukan jam saat menulis. Jam itulah yang nanti dimasukkan ke SIRUS.
5. Nominal biaya ditulis berdasarkan **Daftar Tarif Down Time** yang sudah dicetak.
6. Unit IT mencatat kejadian di **DT-01** versi kertas (bila SIRUS belum pulih) dan memberi kabar perkiraan waktu
   pemulihan ke unit-unit.

---

## 4. Setelah sistem pulih: entri ulang

1. Kumpulkan semua formulir manual selama down time.
2. Entri ulang ke SIRUS sesuai keterangan **Entri ulang di:** pada kartu formulirnya (§1). Gunakan **jam di
   formulir**, bukan jam entri.
3. Ikuti **urutan yang aman**:

   **Pendaftaran → EMR (asesmen, diagnosa) → penunjang → e-resep → administrasi → kasir.**

4. Pasien UGD yang lanjut rawat inap: selesaikan entri **UGD dulu**, baru pendaftaran rawat inap. Dengan begitu
   biaya UGD tertarik ke tagihan RI dan tidak tertagih dua kali.
5. **Jangan** melakukan penyesuaian stok obat manual lebih dulu. Stok terpotong otomatis saat e-resep dientri
   ulang; selisih yang tersisa baru disesuaikan lewat Kartu Stock.
6. Etiket obat (APT-02) **tidak perlu** dientri; etiket tercetak otomatis saat e-resep dientri.
7. Setiap formulir punya blok **"diisi setelah sistem pulih"** (waktu down time, petugas entri ulang, paraf).
   Isi blok ini setelah formulirnya selesai dientri.
8. Setiap unit mengisi **DT-03 Ceklist Rekonsiliasi**: jumlah lembar manual, jumlah yang sudah dientri, dan
   selisihnya. Supervisor unit memverifikasi, lalu salinannya diserahkan ke Unit IT & Rekam Medis.

---

## 5. Pelaporan Down Time SIMRS (DT-01)

**Down Time → Pelaporan Down Time SIMRS**, untuk **Admin** dan **Manager Umum** (Unit IT). Setelah layanan pulih,
log kejadian DT-01 direkam ke sistem supaya bisa dicari, direkap, dan dievaluasi. Satu laporan = **satu
kejadian** down time.

> 💡 Halaman ini **bukan pengganti** formulir DT-01 kertas. Saat SIRUS mati, DT-01 tetap diisi tangan dari
> cetakan kosong (§1); setelah pulih, isinya direkam di sini.

![Daftar Pelaporan Down Time dan ringkasannya](img/dt-04-pelaporan.jpg)

### Daftar laporan

| Isian | Kegunaan |
|---|---|
| **Bulan** | Format `mm/yyyy`; bawaan bulan berjalan. **Kosongkan** untuk melihat semua bulan |
| **Cari** | No. Log, modul, penyebab, atau unit |
| **Ringkasan** | Klik untuk membuka: jumlah kejadian, **total waktu henti**, jumlah **tidak terencana**, dan **belum pulih** |

Kolom tabel: **No. Log / Jenis**, **Waktu Henti** (mulai → pulih · durasi), **Lingkup / Modul Terdampak** (dan
penyebab), **Dampak Pelayanan** (jumlah unit yang beralih manual), **Paraf** perekam, dan **Aksi**. Baris
berwarna kuning dengan badge **Belum pulih** berarti waktu pulihnya belum diisi.

### Mencatat kejadian

Klik **Catat Kejadian Down Time**. Formulir di layar mengikuti urutan DT-01 kertas:

![Formulir DT-01, bagian A dan B](img/dt-05-form.jpg)

| Bagian | Isian |
|---|---|
| **A. Data Kejadian** | Jenis (Terencana / Tidak terencana), No. Log (opsional), Lingkup (Seluruh sistem / Sebagian modul), **Mulai Down Time** (wajib), **Pulih** (boleh kosong). **Durasi** dihitung otomatis |
| **B. Pelaporan Awal** | Dilaporkan oleh, jam laporan diterima, media laporan, gejala awal |
| **C. Identifikasi & Penanganan** | Penyebab, estimasi pemulihan yang diinformasikan, jam informasi disampaikan, tindakan penanganan (satu tindakan per baris, urut waktu) |
| **D. Dampak terhadap Pelayanan** | Sembilan unit pelayanan. Nyalakan **Beralih ke Manual** untuk unit yang memakai formulir kertas, lalu isi jumlah pasien/transaksi dan catatannya |
| **E. Evaluasi & Rencana Tindak Lanjut** | Akar masalah, rencana tindak lanjut, penanggung jawab, target selesai, status backup terakhir |

![Bagian D: dampak per unit pelayanan](img/dt-06-dampak.jpg)

Catatan pengisian:

- Waktu ditulis lengkap `dd/mm/yyyy HH:MM:SS`; tombol jam di sampingnya mengisi waktu saat ini.
- Gangguan yang melewati tengah malam tetap sah. Yang ditolak hanya bila waktu pulih **lebih awal** dari waktu
  mulai.
- Bila gangguan **belum pulih** saat dicatat, kosongkan **Pulih**. Kembali ke laporan itu (**Edit**) setelah
  pulih, lalu isi jamnya.
- Di Bagian D semua unit tetap tercantum, termasuk yang tidak terdampak. Ini sengaja: auditor bisa membedakan
  "tidak terdampak" dari "lupa diisi".

Klik **Simpan Laporan**. Paraf yang tersimpan adalah **petugas yang pertama merekam**; paraf ini tidak berpindah
walau laporan dikoreksi orang lain.

### Mencetak & menghapus

- **Cetak Laporan** (muncul setelah laporan tersimpan) menghasilkan DT-01 berisi data laporan dengan tiga kolom
  tanda tangan kosong: Petugas IT Penanganan, Ka. Unit IT / SIMRS, dan Manajemen RS. Tanda tangan dibubuhkan basah.
- **Hapus** hanya muncul bagi role yang diberi hak *Hapus pelaporan down time*. Seluruh isi laporan ikut hilang.

---

## 6. Ringkasan alur

| Kapan | Siapa | Yang dilakukan |
|---|---|---|
| Jauh sebelumnya | Setiap unit | Unduh bundel formulir area & daftar tarif, cetak, simpan di map (§1, §2) |
| Setiap ada perubahan tarif | Administrasi | Cetak ulang daftar tarif |
| H-3 down time terencana | Unit IT | Kirim DT-02 ke seluruh unit (§3) |
| Selama down time | Setiap unit | Catat pelayanan di formulir kertas, jam sebenarnya (§3) |
| Setelah pulih | Setiap unit | Entri ulang sesuai urutan aman, isi DT-03 (§4) |
| Setelah pulih | Unit IT | Rekam DT-01 di Pelaporan Down Time, cetak, tandatangani (§5) |
| Berkala | Manajemen | Baca ringkasan per bulan sebagai bahan evaluasi |
