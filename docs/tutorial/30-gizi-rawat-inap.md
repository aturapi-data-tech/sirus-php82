# Tutorial SIRUS — Bagian 30: Gizi Rawat Inap

> Untuk **ahli gizi / petugas gizi** (role *Gizi*), **Manager Medis**, **Manager Umum**, dan **Admin**. Bagian ini
> membahas daftar kerja gizi rawat inap: skrining gizi & program diet tiap pasien, rekap porsi untuk dapur,
> etiket diet untuk nampan makan, dan unduhan daftar diet harian.
>
> Terkait: [Bagian 9 — EMR Rawat Inap](09-emr-rawat-inap.md) (tab *Penilaian → Gizi* yang diisi perawat).

Petugas gizi tidak perlu membuka EMR pasien satu per satu. Menu **Gizi Rawat Inap** menampilkan semua pasien yang
sedang dirawat beserta **program diet terakhirnya**, lalu menghitung **rekap porsi** per jenis diet untuk dapur.

Data gizi disimpan di **satu tempat**: riwayat *Penilaian Gizi* di EMR rawat inap. Entri yang dibuat dari menu Gizi
langsung terlihat di tab **Penilaian → Gizi** EMR, begitu pula sebaliknya. Formulirnya sama persis.

```
 Perawat (EMR RI: Penilaian → Gizi)  ─┐
                                      ├─►  Riwayat Penilaian Gizi pasien  ─►  diet TERAKHIR
 Petugas gizi (menu Gizi RI)         ─┘                                        │
                                                    ┌──────────────────────────┼──────────────────────┐
                                                    ▼                          ▼                      ▼
                                              Rekap Porsi             Etiket Diet (6×4 cm)    Unduh CSV dapur
```

---

## 1. Membuka daftar Gizi Rawat Inap

**Rawat Inap → Gizi Rawat Inap**. Halaman ini hanya bisa dibuka oleh role **Gizi**, **Manager Medis**,
**Manager Umum**, dan **Admin**.

![Daftar Gizi Rawat Inap dengan rekap porsi](img/gizi-01-daftar.jpg)

Bagian atas halaman berisi alat penyaring:

| Isian | Kegunaan |
|---|---|
| **Pencarian** | Cari No RM, nama pasien, atau kamar |
| **Bangsal** | Batasi ke satu bangsal, misalnya saat mengantar makanan per lantai |
| **Status** | **Dirawat** (bawaan), **Pulang**, atau **Semua** |
| **Program Diet Pasien** | Tombol unduh: daftar diet pasien dirawat dalam format CSV ([§5](#5-unduh-program-diet-pasien-csv)) |

Kolom tabel:

| Kolom | Isi |
|---|---|
| **Pasien** | Identitas pasien (No RM, nama, jenis kelamin, umur) |
| **Kamar / DPJP** | Bangsal, kamar, dan dokter penanggung jawab |
| **Status Layanan** | Tanggal masuk/pulang, status, lalu ringkasan **Pengkajian Dokter**: **Alergi** (merah bila ada) dan **Diet** yang ditulis dokter |
| **Program Diet** | Diet terakhir + keterangan, tanggal & petugas pengisi, jumlah entri gizi, dan badge **Berisiko Malnutrisi** bila skrining terakhir berisiko |
| **Aksi** | Tombol titik tiga ([§2](#2-menu-aksi-titik-tiga)) |

> 💡 Pasien yang belum pernah diberi diet bertanda badge kuning **Belum ada program diet**. Saat mulai bertugas,
> dahulukan pasien-pasien ini.

### Rekap Porsi

Di atas tabel ada baris **Rekap Porsi**: jumlah pasien **dirawat** per jenis diet, misalnya *Diet Makan Biasa: 12 ·
Diet Rendah Garam: 4 · DM: 3*, ditambah **Belum ada diet: n**. Angka inilah yang dipakai dapur untuk menyiapkan porsi.

- Yang dihitung adalah **diet terakhir** tiap pasien, bukan semua entri.
- Bila filter **Bangsal** dipilih, rekap ikut dibatasi ke bangsal itu (label menjadi *· bangsal terpilih*).
- Pasien berstatus *Pulang* tidak ikut dihitung.

---

## 2. Menu aksi (titik tiga)

Tiap baris memiliki tombol **•••** berisi:

| Menu | Kegunaan |
|---|---|
| **Penilaian Gizi** | Membuka layar entri gizi pasien ([§3](#3-mengisi-penilaian-gizi-program-diet)) |
| **Etiket Diet** | Mencetak label nampan makan ([§4](#4-cetak-etiket-diet)). Hanya muncul bila pasien sudah punya program diet |
| **Modul Dokumen** | Dokumen rawat inap pasien (consent, formulir) — sama dengan di EMR |
| **Administrasi** | Rincian biaya pasien, misalnya untuk mencatat jasa gizi |

![Menu titik tiga di daftar Gizi Rawat Inap](img/gizi-02-menu-aksi.jpg)

---

## 3. Mengisi penilaian gizi & program diet

**••• → Penilaian Gizi** membuka layar penuh. Bagian atasnya menampilkan identitas pasien (sama dengan EMR rawat inap),
diikuti deretan tab:

| Tab | Isi | Dapat diubah oleh petugas gizi? |
|---|---|---|
| **Penilaian Gizi** | Skrining gizi + program diet (tab utama) | Ya |
| **Pengkajian Perawat** | Pengkajian awal keperawatan | Tidak — baca saja |
| **Pengkajian Dokter** | Pengkajian awal medis, termasuk rencana diet & alergi | Tidak — baca saja |
| **Pemeriksaan** | Hasil laboratorium/radiologi | Lihat hasil |
| **CPPT** | Catatan terintegrasi — petugas gizi menulis catatan profesinya di sini | Ya |
| **SBAR** | Komunikasi antar petugas | Ya |
| **Riwayat Kunjungan** | Rekam medis kunjungan sebelumnya | Baca |

![Layar entri Penilaian Gizi](img/gizi-03-entri.jpg)

### Langkah mengisi

1. **Tanggal Penilaian \***: klik **tombol jam** di sebelah kanannya untuk mengisi waktu saat ini, atau ketik manual
   (`dd/mm/yyyy hh:ii:ss`) bila mencatat penilaian yang dilakukan sebelumnya.
2. Isi **Berat Badan (kg) \*** dan **Tinggi Badan (cm) \***. **IMT** dihitung otomatis.
3. **Kebutuhan Gizi** (opsional), misalnya *1800 kkal/hari*.
4. **Skrining Gizi Awal**. Pilih satu jawaban untuk setiap pertanyaan; skor dijumlah otomatis:

   | Pertanyaan | Pilihan (skor) |
   |---|---|
   | **Perubahan Berat Badan** | Tidak ada perubahan (0) · Turun 5–10% (1) · Turun >10% (2) |
   | **Asupan Makanan** | Cukup (0) · Kurang (1) · Sangat kurang (2) |
   | **Kondisi Penyakit** | Tidak ada (0) · Ringan (1) · Berat (2) |

   Total **≥ 2 = Berisiko Malnutrisi** (badge oranye), di bawah 2 = **Normal**.
5. **Program Diet**. Pilih dari daftar baku: *Diet Makan Biasa, Lunak, Saring, Cair, Halus · TKTP (Tinggi Kalori
   Tinggi Protein) · Rendah Kalori · Rendah Garam · Rendah Gula · Rendah Serat · Tinggi Serat · Pra Bedah · Pasca
   Bedah · Hiperemesis · Puasa Sementara · DM*.
6. **Keterangan Diet** (opsional), misalnya *bertahap, sesuai toleransi*. Keterangan ini ikut tercetak di etiket.
7. **Catatan** (opsional).
8. Klik **Simpan Penilaian Gizi** di kanan bawah.

![Bagian Program Diet & Catatan](img/gizi-03b-program-diet.jpg)

> ⚠️ Yang wajib hanya **Tanggal, Berat Badan, dan Tinggi Badan**. Program Diet boleh kosong, tetapi pasien yang belum
> punya diet akan dihitung sebagai **Belum ada diet** di rekap porsi dan etiketnya tidak bisa dicetak.

> 💡 **Mengganti diet** = menambah entri baru, bukan mengubah entri lama. Misalnya pasien pasca operasi berpindah dari
> *Diet Makan Cair* ke *Diet Makan Lunak*: buat entri baru dengan diet *Lunak*. Entri terbaru otomatis menjadi
> **diet terakhir** di daftar, rekap, dan etiket. Riwayat lama tetap tersimpan sebagai jejak.

### Riwayat Penilaian Gizi

Di bawah formulir tampil **Riwayat Penilaian Gizi**: semua entri pasien (dari menu Gizi maupun dari EMR perawat),
lengkap dengan IMT, kategori & skor, diet, dan petugasnya. Entri yang salah dapat dihapus dengan tombol hapus
(muncul konfirmasi). Penghapusan dicatat di **Log Aktivitas** pasien.

### Menulis CPPT gizi

Tab **CPPT** di layar ini sama dengan CPPT di EMR rawat inap ([Bagian 9](09-emr-rawat-inap.md)). Catatan yang ditulis
akun gizi masuk ke kelompok **Gizi** di Riwayat CPPT. Simpan dengan tombol **Simpan CPPT** di kanan bawah.

> 💡 Tombol **Simpan** di kanan bawah **berganti mengikuti tab** yang aktif (*Simpan Penilaian Gizi*, *Simpan CPPT*,
> *Simpan SBAR*). Tab Pengkajian Perawat/Dokter tidak memiliki tombol Simpan untuk akun gizi karena hanya bisa
> dibaca. Tutup layar dengan **Tutup**; pastikan data sudah disimpan sebelum menutup.

---

## 4. Cetak etiket diet

**••• → Etiket Diet** mengunduh PDF label berukuran **6 × 4 cm** untuk ditempel di nampan makan. Isinya:

- Identitas ringkas pasien: nama, No RM, tanggal lahir/umur
- Bangsal dan kamar
- **PROGRAM DIET** terakhir + keterangannya
- **ALERGI** (dari Pengkajian Dokter), hanya tercetak bila pasien memang memiliki alergi
- Tanggal & jam cetak

![Contoh etiket diet 6×4 cm](img/gizi-04-etiket.jpg)

> ⚠️ Etiket selalu mengambil **diet terakhir**. Bila diet pasien berubah, simpan entri baru dahulu ([§3](#3-mengisi-penilaian-gizi-program-diet)),
> baru cetak ulang etiketnya.

Cetak di printer label dengan ukuran kertas 6 × 4 cm dan skala **100% / ukuran sebenarnya**, bukan *Fit to page*.

---

## 5. Unduh Program Diet Pasien (CSV)

Tombol **Program Diet Pasien** di atas tabel mengunduh berkas `program-diet-pasien-YYYYMMDD-JJMM.csv`, yang bisa langsung
dibuka di Excel. Berkas ini menjadi **daftar produksi dapur** dan hanya berisi pasien **dirawat**; filter pencarian
dan bangsal di layar ikut diterapkan.

Isi per pasien: Tgl Export, No RM, Nama, JK, Tgl Lahir, Bangsal, Kamar, DPJP, Tgl Masuk, **Diet Pengkajian Dokter**,
**Program Diet**, Keterangan Diet, Tgl Entri Diet, Petugas Gizi, Kategori Skrining, dan **Alergi**.

Di bagian bawah berkas ada blok **REKAP PORSI PER PROGRAM DIET**: jumlah pasien per diet, baris *(Belum ada program
diet)*, dan **TOTAL**. Isinya sama dengan baris Rekap Porsi di layar.

> 💡 Bila tidak ada pasien dirawat yang cocok dengan filter, muncul pemberitahuan *Tidak ada pasien dirawat untuk
> diunduh* dan tidak ada berkas yang terunduh.

---

## 6. Ringkasan alur harian petugas gizi

1. Buka **Rawat Inap → Gizi Rawat Inap**, status **Dirawat**.
2. Dahulukan pasien bertanda **Belum ada program diet** dan **Berisiko Malnutrisi**.
3. Baca **Pengkajian Dokter** di kolom Status Layanan (rencana diet & alergi), lalu **••• → Penilaian Gizi**: isi
   skrining & program diet → **Simpan Penilaian Gizi**. Tulis CPPT gizi bila perlu.
4. Bila diet berubah, buat **entri baru**.
5. Sebelum jam makan: cek **Rekap Porsi**, unduh **Program Diet Pasien** untuk dapur, lalu cetak **Etiket Diet** per pasien.
