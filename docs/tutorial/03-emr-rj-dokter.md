# Tutorial SIRUS — Bagian 3: Pemeriksaan Dokter (EMR Rawat Jalan)

> Untuk **dokter poli**. Bagian ini melanjutkan kunjungan yang sudah dikaji perawat di
> [Bagian 2](02-emr-rj-perawat.md): pemeriksaan, diagnosa, resep, order penunjang, tindak lanjut, dokumen, dan TTD.
>
> Sebelumnya: [Bagian 2 — Pemeriksaan Perawat](02-emr-rj-perawat.md).

Tugas dokter di EMR:

1. Membaca hasil kajian perawat, menulis **pemeriksaan fisik**
2. **Order laboratorium / radiologi** bila perlu
3. **Diagnosa** ICD-10 dan prosedur ICD-9-CM
4. **Terapi** dan **E-Resep** (non-racikan & racikan)
5. **Tindak lanjut**: pulang, kontrol, rujuk, rawat inap
6. **Modul Dokumen** bila ada consent / surat
7. **TTD Dokter** — mengesahkan rekam medis kunjungan

> ⚠️ **Akun dokter harus ber-role Dokter dan kode petugasnya sama dengan kode dokter di Master Dokter.** TTD hanya
> bisa dilakukan oleh **dokter yang dipilih saat pendaftaran**. Kode tidak cocok → *"Anda tidak dapat melakukan TTD-E
> karena Bukan Pasien …"*. Ini disengaja: tanda tangan di rekam medis harus milik dokter yang benar-benar memeriksa.

---

## 1. Membuka EMR

**Rawat Jalan → Pelayanan Rawat Jalan → ⋯ → Rekam Medis** (sama seperti perawat, [Bagian 2](02-emr-rj-perawat.md)).
Pilih nama Anda di filter **Dokter** supaya daftar hanya berisi pasien Anda.

![EMR rawat jalan tampilan dokter](img/rj-20-emr-dokter.jpg)

Yang tampil berbeda untuk akun dokter:

- Isian perawat (Pengkajian, Tanda Vital, Nutrisi) tampil **baca-saja**.
- Tab **Anatomi**, **Upload Penunjang**, dan **Screening Batuk** tidak ditampilkan.
- Kolom **R** (kanan) berisi riwayat kunjungan pasien: diagnosa & terapi sebelumnya, **Resume Medis**, dan
  **Copy Resep** (menyalin resep kunjungan lama ke kunjungan ini).
- Tombol bawah **i-Care** (hanya bila pasien punya SEP) membuka riwayat pelayanan JKN pasien dari BPJS.
  **Rekam Medis Nasional** menampilkan riwayat pasien dari faskes lain melalui SATUSEHAT.

### Tombol i-Care dan Log Aktivitas

| Tombol | Tampil untuk | Isinya |
|---|---|---|
| **i-Care** (hijau) | Admin dan Dokter, **hanya bila kunjungan sudah ber-SEP** | Jendela penuh *i-Care BPJS*: riwayat pelayanan JKN pasien di semua faskes, langsung dari BPJS |
| **Log Aktivitas** (abu-abu gelap, paling kiri) | Admin, Manager Umum, Manager Medis (bisa diubah di Role Control) | Semua perubahan pada kunjungan ini: tanggal, kategori, user, keterangan. Baca-saja |

i-Care memakai **nomor kartu BPJS pasien** (Master Pasien) dan **kode BPJS dokter** (Master Dokter). Pesan yang
mungkin muncul:

| Pesan | Artinya |
|---|---|
| *Belum Terbit SEP.* | Kunjungan belum punya SEP |
| *Nomor kartu BPJS tidak ditemukan.* | No. kartu di Master Pasien kosong |
| *Dokter tidak memiliki hak akses untuk I-Care.* | Kode BPJS dokter di Master Dokter belum diisi |

Di **Log Aktivitas**, tombol **Semua / Administrasi / Rekam Medis** menyaring jenis catatan; jumlahnya tertulis
di kanan (*n entri*). Urutannya terbaru di atas. Gunakan untuk menjawab "siapa mengubah apa, kapan".

![Log Aktivitas kunjungan rawat jalan](img/rj-log-aktivitas.jpg)

Dari menu **⋯** di layar Pelayanan juga tersedia **Pengkajian Medis** (meninjau & memakai ulang pengkajian medis yang
umurnya ≤ 30 hari) dan **Profil Ringkas Medis** (formulir PRMRJ yang terisi otomatis dari EMR).

---

## 2. Pemeriksaan fisik (O)

Kolom **O**, tab **Umum**: baca tanda vital dari perawat, lalu tulis temuan Anda di **Pemeriksaan Fisik**.
Tab **Hasil Penunjang** menampilkan hasil lab, radiologi, dan unggahan pasien dari semua kunjungannya.

---

## 3. Order laboratorium & radiologi

Kolom **O → tab Pelayanan Penunjang**. Ada empat kotak:

![Tab Pelayanan Penunjang dengan tombol Order Laboratorium & Order Radiologi](img/rj-21-pelayanan-penunjang.jpg)

| Kotak | Tombol | Untuk |
|---|---|---|
| **Laboratorium** | **Order Laboratorium** | Pemeriksaan di lab rumah sakit |
| **Laboratorium Luar** | **Order Laboratorium Luar** | Pemeriksaan yang dikirim ke lab luar |
| **Radiologi** | **Order Radiologi** | Rontgen, USG, dll. |
| **Kamar Operasi** | **Kirim ke Kamar Operasi** | Dibahas di [Bagian 11](11-kamar-operasi.md) |

Cara order (lab dan radiologi sama):

| Langkah | Isi | Maksudnya |
|---|---|---|
| Cari item | Ketik di *"Cari item pemeriksaan…"*, klik item di kiri | Item pindah ke **Item Dipilih** di kanan. Klik × untuk membatalkan pilihan |
| **Prioritas Pemeriksaan** | Nyalakan **CITO — didahulukan** bila mendesak | Order ditandai CITO di layar lab/radiologi |
| **Diagnosis/Keterangan Klinis** | Diagnosis kerja / alasan pemeriksaan | **Wajib** — petugas lab & dokter radiologi perlu tahu konteks klinisnya |
| **Kirim Order** | Klik | *"… item laboratorium berhasil dikirim."* |

Order muncul di tabel bawah kotaknya dengan status **Terdaftar → Proses → Selesai**, dan langsung masuk ke daftar
kerja laboratorium / radiologi. Proses pemeriksaan dan hasilnya dibahas di [Bagian 4 — Laboratorium](04-laboratorium.md)
dan [Bagian 5 — Radiologi](05-radiologi.md).

> 💡 **Radiologi ganda:** bila item yang sama sudah pernah diorder di kunjungan ini, muncul peringatan
> *"Sudah pernah diorder di kunjungan ini"* dan tombolnya berubah menjadi **Tetap Kirim**. Klik hanya bila memang
> foto ulang; bila tidak, batalkan pilihannya.

> ⚠️ Order tidak bisa ditambah setelah kunjungan selesai di kasir (*"Pasien sudah pulang, tidak dapat menambah
> pemeriksaan."*).

---

## 4. Diagnosa (A)

Kolom **A**. Ketik kode atau nama penyakit di **Cari Diagnosis**, lalu klik hasilnya. Diagnosa langsung tersimpan.

![Mencari diagnosa ICD-10 dan hasilnya masuk sebagai Primary](img/rj-22-diagnosa.jpg)

| Hal | Penjelasan |
|---|---|
| Diagnosa pertama | Otomatis **Primary** (diagnosa utama). Berikutnya **Secondary**. Kategori bisa diganti di kolom **Kategori** |
| Kode yang tidak boleh jadi utama | Sebagian kode ICD-10 tidak sah sebagai diagnosa utama untuk klaim. SIRUS menolaknya: *"Kode … tidak boleh sebagai diagnosa primer"* — pilih kode lain sebagai Primary |
| Pilih kode yang **spesifik** | Mis. *J06.9*, bukan *J06*. Kode spesifik dipakai klaim BPJS dan SATUSEHAT |
| **Free Text Diagnosis** | Catatan diagnosa dengan kata-kata dokter (opsional) |
| **Procedure (ICD-9-CM)** | **Cari Prosedur** untuk tindakan yang dilakukan, mis. nebulizer, jahit luka. Ada juga **Free Text Procedure** |

---

## 5. Terapi & E-Resep (P)

Kolom **P**, kotak **Terapi**. Klik **E-Resep** (di bawah kotak Terapi atau di deretan tombol bawah EMR). SIRUS
menyimpan isian EMR lebih dulu (*"Menyimpan & memuat…"*), lalu membuka jendela **E-Resep Rawat Jalan**.

![E-Resep tab Non Racikan dengan riwayat resep di kanan](img/rj-23-eresep-nonracikan.jpg)

### Non Racikan

| Langkah | Isi | Maksudnya |
|---|---|---|
| **Nama Obat** | Ketik nama obat, klik hasilnya | Kursor pindah ke Jml |
| **Jml** | Jumlah obat, mis. *10* | Wajib, 1–999 |
| **Signa** | Dua kotak: berapa kali (*Signa1*) dan berapa (*Signa2*), mis. *3* dd *1* | Aturan pakai |
| **Catatan Khusus** | Pilih atau ketik, mis. *sesudah makan* | Tekan **Enter** → obat masuk daftar |

### Racikan

Pindah ke tab **Racikan**.

| Langkah | Isi |
|---|---|
| **No Racikan** | Nomor racikan, mis. *R1*. Semua komponen dengan nomor yang sama menjadi satu racikan |
| **Nama Obat Racikan** | Pilih komponen obat |
| **Dosis** / **Satuan** / **Jml** | Dosis per komponen (boleh pecahan), satuan, dan jumlah racikan |
| **Catatan** / **Signa** | Mis. *dibuat puyer*, *3 dd 1* → **Enter** untuk memasukkan |

Ulangi untuk komponen berikutnya dengan **No Racikan** yang sama; racikan kedua memakai *R2*, dan seterusnya.

![E-Resep tab Racikan dengan dua komponen R1](img/rj-24-eresep-racikan.jpg)

Di atas jendela ada dua sakelar:

| Sakelar | Kapan dinyalakan |
|---|---|
| **Status PRB** | Pasien program rujuk balik (obat kronis BPJS) |
| **Status Iter** | Resep boleh diulang (iter) |

![Sakelar Status PRB dan Status Iter di atas E-Resep](img/rj-prb-status.jpg)

**Status PRB** lebih dari sekadar tanda:

- Saat dinyalakan, **Tindak Lanjut** di Perencanaan otomatis menjadi **PRB**. Saat dimatikan, Tindak Lanjut
  dikosongkan lagi (hanya bila isinya masih PRB).
- Di samping sakelar tertulis siapa yang menyalakan dan kapan.
- Cetakan e-resep diberi tanda merah **PRB**, dan rekam medis pasien menampilkan badge **PRB**.
- Setelah kasir memposting, kaki Administrasi menampilkan **Cetak Salinan Resep PRB** untuk dibawa pasien ke
  puskesmas/klinik.
- Sakelar terkunci bila kunjungan sudah tidak aktif.

> 💡 Status PRB **tidak** sama dengan obat kronis. Pemisahan obat kronis BPJS (badge **KRONIS** di antrean apotek)
> diatur dari master obat ([Bagian 17](17-master-obat.md)), bukan dari sakelar ini.

Panel kanan berisi riwayat kunjungan & resep pasien; **Copy Resep** menyalin resep lama ke kunjungan ini.

Klik **Simpan** di kanan bawah: daftar obat disalin menjadi teks di kotak **Terapi** EMR. Resep langsung masuk
antrean **Apotek** — proses apotek dan kasir dibahas di tutorial berikutnya.

> 💡 Hanya akun **Dokter** (dan Admin) yang bisa menambah atau menghapus obat. Perawat boleh membuka E-Resep untuk
> membaca. Setelah kunjungan selesai di kasir, E-Resep terbuka baca-saja.

Tombol **Cetak E-Resep** muncul di bawah EMR begitu resep sudah ada.

---

## 6. Tindak lanjut (P)

Masih di kolom **P**, kotak **Tindak Lanjut**:

![Kotak Tindak Lanjut dengan Kondisi Pulang & Prognosis](img/rj-25-tindak-lanjut.jpg)

| Isian | Pilihan |
|---|---|
| **Tindak Lanjut** | **MRS** (masuk rawat inap) · **Kontrol** · **Rujuk** · **Perawatan Selesai** · **PRB** · **Lain-lain** |
| **Kondisi Saat Pulang** | Stabil · Membaik · Memburuk · Tidak Berubah (wajib untuk SATUSEHAT) |
| **Prognosis** | Baik · Sedang · Buruk · Belum Dapat Ditentukan, + keterangan opsional |
| Keterangan Tindak Lanjut | Catatan bebas |

**Kontrol** membuka isian **Surat Kontrol (SKDP)**:

| Langkah | Isi |
|---|---|
| **Tanggal Kontrol** | Terisi otomatis 8 hari ke depan; boleh diubah, minimal **besok** |
| Poli Kontrol / Dokter Kontrol | Poli dan dokter tujuan kontrol |
| Keterangan | Catatan tambahan |
| Tombol | Pasien BPJS: **Simpan & Kirim SKDP ke BPJS** — surat kontrol langsung diterbitkan di BPJS dan nomornya muncul di **No SKDP BPJS**. Pasien lain: **Simpan Surat Kontrol**. Lalu **Cetak SKDP** |

> 💡 Bila BPJS sedang bermasalah, SKDP tetap tersimpan di SIRUS dengan pesan kuning *"…surat kontrol BPJS BELUM terbit
> (tanpa nomor). Perbaiki lalu simpan ulang."* Tanggal kontrol tampil di kolom Tindak Lanjut di Daftar RJ dan di menu
> **Jadwal Kontrol Pasien**.

**MRS** atau pasien perlu ditangani di IGD: pilihan Tindak Lanjut hanya *mencatat* keputusan dokter. Pemindahan
pasien ke UGD / rawat inap dilakukan lewat **⋯ → Transfer ke UGD** di layar Pelayanan, dibahas di
[Bagian 12 — Transfer Antar Unit](12-transfer-antar-unit.md) dan [Bagian 8 — Admisi Rawat Inap](08-admisi-rawat-inap.md).

**Rujuk** ke rumah sakit lain memunculkan dua kartu **Rujukan Berbasis Kompetensi**: ke **poli** RS lain lewat BPJS,
atau ke **IGD / rawat inap** RS lain lewat SATUSEHAT. Langkahnya di
[Bagian 29 — Rujukan Berbasis Kompetensi](29-rujukan-kompetensi.md).

Klik **Simpan** di kanan bawah EMR.

---

## 7. Modul Dokumen (consent & surat)

Klik **Modul Dokumen** di bawah EMR (atau **⋯ → Modul Dokumen** di layar Pelayanan). Daftar dokumennya ada di **menu kiri**,
dikelompokkan; isi dokumen yang dipilih tampil di kanan.

![Modul Dokumen rawat jalan — menu dokumen di kiri](img/rj-26-modul-dokumen.jpg)

- Klik **nama kelompok** untuk membuka isinya. Membuka satu kelompok menutup kelompok lain.
- Dokumen yang sudah berisi pindah ke kelompok **Sudah Terisi** di paling atas, lengkap dengan jumlah entrinya.
- Cepat mencari: ketik sebagian nama di **Cari dokumen…** (mis. *consent*, *bedah*).

| Dokumen | Kode | Isinya |
|---|---|---|
| **Surat Keterangan** | RM-10.01 / RM-10.02 | Sub-tab **Suket Sehat** dan **Suket Istirahat**. Disimpan biasa, tanpa kunci; dicetak dengan TTD dokter pemeriksa |
| **General Consent** | RM-02.01 | Persetujuan umum pasien (satu per kunjungan) |
| **Inform Consent** | RM-02.02 | Persetujuan/penolakan tindakan: umum, operasi, anestesi, transfusi. Bisa lebih dari satu |
| **Penundaan Pelayanan** | RM-02.05 | Pemberitahuan keterlambatan / penundaan layanan |
| **Edukasi Terintegrasi** | RM-04.03 | Catatan edukasi pasien/keluarga oleh semua profesi. Bisa lebih dari satu. Sesudah **TTD Petugas & Kunci** terkirim ke SATUSEHAT, satu data per tujuan edukasi |
| **Permintaan Rawat Inap** | RM-08.03 | Surat permintaan rawat inap, ditandatangani dokter dan pasien/keluarga |
| **Pelayanan Bedah** | RM-05.01 – 05.08 | Kelompok berisi 8 formulir operasi (pra-anestesi, ceklis keselamatan, laporan operasi, dll.) |
| **Berkas Scan Luar** | — | Unggah PDF/JPG/PNG dari luar SIRUS (maks. 10 MB, keterangan wajib) |

Rincian tiap formulir (siapa yang tanda tangan, isian wajib, kapan terkunci) ada di
[Bagian 9 §9](09-emr-rawat-inap.md#9-modul-dokumen); formulir yang sama dipakai di RJ, UGD, dan RI.

> 📝 Selama panduan legalitas TTD elektronik pasien belum ada, Inform Consent **tetap ditandatangani basah**: cetak,
> TTD basah, scan, lalu upload ke Berkas Scan Luar. Langkahnya di [Bagian 37](37-inform-consent-ttd-basah.md).

Siklus setiap dokumen sama:

1. **Isi** formulir — boleh disimpan sebagian sebagai draft.
2. **TTD pasien / wali** di kotak tanda tangan layar.
3. **TTD petugas** (mis. **TTD sebagai Petugas**) → dokumen **terkunci** dan statusnya *Sudah ditandatangani*.
4. **Cetak** untuk versi kertas.

> ⚠️ Dokumen yang sudah ditandatangani petugas tidak bisa diubah. Salah isi? Admin / Manager menekan **Buka Kunci**
> (TTD petugas dicabut), formulir dikoreksi, lalu ditandatangani ulang. Dokumen persetujuan adalah bukti hukum —
> isinya tidak boleh berubah setelah pasien dan petugas menandatanganinya.

---

## 8. TTD Dokter — mengesahkan rekam medis

Kolom **P**, kotak **Dokter Pemeriksa** → klik **TTD Dokter**.

![Kotak Dokter Pemeriksa sebelum TTD — tombol **TTD Dokter**](img/rj-27-ttd-dokter.jpg)

Sebelum TTD, SIRUS memeriksa isian wajib dari perawat: **nadi, nafas, suhu, berat & tinggi badan (IMT), dan waktu
datang**. Belum lengkap → *"Anda tidak dapat melakukan TTD-E karena data pemeriksaan belum lengkap."*
Lengkapi dulu bersama perawat ([Bagian 2](02-emr-rj-perawat.md)).

Sesudah TTD → *"TTD-E berhasil."*:

- Nama **Dokter Pemeriksa** dan jam **Selesai Pemeriksaan** tercatat (Waktu Pemeriksaan terisi otomatis bila kosong).
- Pasien pindah ke status **Selesai** di layar Pelayanan Rawat Jalan.
- Tombol TTD hilang — stempel tidak bisa dihapus oleh dokter sendiri.

Salah TTD? **Buka Kunci TTD-E** (hanya Admin, Manager Umum, Manager Medis) mencabut stempel supaya dokter bisa TTD
ulang. Pencabutan tercatat di **Log Aktivitas**. Urutannya dari yang paling akhir menandatangani: TTD dokter dibuka
dulu, baru stempel perawat dan screening bisa dibuka.

> 💡 Dokter berhalangan? Manager Umum / Manager Medis dapat menekan **TTD atas nama Dokter**. Stempel tetap atas
> nama dokter pemeriksa, dan nama manager yang menekan tercatat sebagai perwakilan di log.

> ⚠️ **Tentang kunci EMR.** TTD dokter adalah pengesahan seluruh isi rekam medis kunjungan. Pada versi SIRUS saat ini,
> isian EMR masih bisa dikoreksi sesudah TTD (kunci baca-saja sedang dinonaktifkan), tetapi setiap perubahan tercatat
> di Log Aktivitas. Biasakan menyelesaikan semua isian **sebelum** TTD.

---

## 9. Pasien keluar poli

Di layar Pelayanan (filter **Status: Selesai**), **⋯ → TaskId5** saat pasien keluar ruang periksa
(biasanya oleh perawat). Status Layanan menjadi **Keluar Poli**. Pasien lanjut ke **apotek** dan **kasir**
(dibahas di tutorial berikutnya).

Cek **EMR %** — idealnya 100%. Butir yang tersisa biasanya **kode SNOMED keluhan utama**, diisi lewat tab
**Coding SATUSEHAT** di jendela EMR sesudah pelayanan.

---

## 10. Ringkas

1. **⋯ → Rekam Medis** — baca kajian perawat, tulis **Pemeriksaan Fisik**
2. **Pelayanan Penunjang** → **Order Laboratorium / Order Radiologi** (isi Diagnosis/Keterangan Klinis) → **Kirim Order**
3. **Cari Diagnosis** (ICD-10, spesifik) · **Cari Prosedur** bila ada tindakan
4. **E-Resep** → Non Racikan / Racikan → **Enter** per obat → **Simpan**
5. **Tindak Lanjut** + Kondisi Saat Pulang + Prognosis; Kontrol → **Simpan & Kirim SKDP ke BPJS**
6. **Modul Dokumen** bila perlu consent / surat
7. **Simpan** → **TTD Dokter**
8. **TaskId5** saat pasien keluar poli
