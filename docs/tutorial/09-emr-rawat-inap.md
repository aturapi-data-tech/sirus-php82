# Tutorial SIRUS — Bagian 9: EMR Rawat Inap

> Untuk **perawat ruangan**, **DPJP & dokter jaga**, **apoteker**, **gizi**, dan petugas penunjang yang menulis
> di rekam medis pasien rawat inap. Bagian ini membahas pengkajian awal, CPPT & SBAR harian, observasi dengan
> skor peringatan dini (EWS), e-resep, order penunjang, modul dokumen & tanda tangan.
>
> Sebelumnya: [Bagian 8 — Admisi Rawat Inap](08-admisi-rawat-inap.md). Sesudahnya:
> [Bagian 10 — Pulang Rawat Inap](10-pulang-rawat-inap.md).

EMR rawat inap adalah **dokumen hidup**: diisi banyak profesi setiap shift selama pasien dirawat. Karena banyak
tangan menulis di berkas yang sama, aturannya jelas — siapa boleh mengubah apa, dan semua aksi penting tercatat
di **Log Aktivitas**.

---

## 1. Membuka EMR rawat inap

**Rawat Inap → Daftar Rawat Inap → ••• → Rekam Medis RI**. Terbuka layar **Rekam Medis Rawat Inap**; bagian
atasnya menampilkan identitas pasien, kamar, DPJP, dan penanda klinis terakhir (mis. skor EWS).

![Layar Rekam Medis Rawat Inap dengan deretan tab](img/ri-10-emr-tab.jpg)

| Tab | Isi | Terutama diisi |
|---|---|---|
| **Pengkajian Perawat** | Pengkajian awal keperawatan + **Leveling Dokter (DPJP)** | Perawat |
| **Pengkajian Dokter** | Pengkajian awal medis, rekonsiliasi obat awal | Dokter |
| **Pemeriksaan** | Order laboratorium, radiologi, kamar operasi; upload hasil penunjang | Dokter / perawat |
| **Penilaian** | Nyeri, risiko jatuh, risiko bunuh diri, dekubitus, gizi | Perawat |
| **Observasi** | Pemberian obat & cairan, pengeluaran cairan, oksigen, alat invasif, **Observasi Lanjutan (TTV + EWS)** | Perawat |
| **Automatic Stop Order** | Pengingat obat yang harus dikaji ulang (baca saja) | Dokter / apoteker |
| **Asuhan Kep.** | Diagnosis, luaran, intervensi keperawatan | Perawat |
| **CPPT** | Catatan harian semua profesi (SOAP) | Semua PPA |
| **SBAR** | Komunikasi/laporan antar petugas | Semua PPA |
| **Diagnosis (ICD)** | Diagnosis ICD-10 & prosedur ICD-9 | Dokter |
| **Perencanaan** | Tindak lanjut & rencana pulang — [Bagian 10](10-pulang-rawat-inap.md) | Dokter / perawat |
| **Surat Kontrol** | Hanya pasien BPJS — [Bagian 10](10-pulang-rawat-inap.md) | Dokter / perawat |
| **Riwayat Kunjungan** | Rekam medis kunjungan sebelumnya | (baca) |

Tab yang tampil **menyesuaikan profesi**: akun Dokter tidak melihat *Penilaian* dan *Asuhan Kep.*; akun
laboratorium/radiologi dan gizi hanya melihat tab yang berhubungan dengan pekerjaannya.

Tombol di bagian bawah layar: **Pindah Kamar**, **Modul Dokumen**, **Administrasi**, **Log Aktivitas**,
**E-Resep**, **Resume Medis**, **Ringkasan Pulang**, **Rekam Medis Nasional** (muncul sesuai hak akses), lalu
**Tutup** dan **Simpan …** di kanan.

> 💡 Tombol **Simpan** di kanan bawah **berganti nama mengikuti tab** (mis. *Simpan Pengkajian Perawat*,
> *Simpan CPPT*). Tab yang sudah diubah tapi belum disimpan diberi **titik oranye**; menutup layar saat masih ada
> titik oranye memunculkan peringatan.

---

## 2. Pengkajian awal perawat

Tab **Pengkajian Perawat** — dilakukan sekali di awal perawatan (kebijakan umum: paling lambat 24 jam). Hanya
**Perawat/Admin** yang bisa mengisi; profesi lain membuka dalam *mode lihat*.

| Bagian | Isi |
|---|---|
| **Bagian 1 — Data Umum** | Kondisi saat masuk, diagnosis masuk, asal pasien, barang berharga, alat bantu |
| **Bagian 2 — Riwayat Pasien** | Riwayat penyakit/operasi/cedera, merokok, alkohol, vaksinasi, riwayat keluarga |
| **Bagian 3 — Psikososial & Ekonomi** | Agama, status pernikahan, tempat tinggal, emosi, hambatan komunikasi/edukasi, kontak keluarga |
| **Bagian 4 — Tanda Vital & Pemeriksaan Fisik** | Tensi, nadi, nafas, suhu, SpO2, GDA, BB/TB, keluhan utama, kesadaran, GCS |
| **Leveling Dokter (DPJP)** | Daftar dokter yang merawat pasien |
| **Bagian 5 — Catatan & Tanda Tangan** | Catatan, rumusan masalah, diagnosa keperawatan, **TTD Saya** |

### Leveling Dokter (DPJP)

Di sinilah **DPJP** pasien ditetapkan — bukan di pendaftaran.

| Langkah | Isi | Maksudnya |
|---|---|---|
| **Cari Dokter** | Pilih dokter | Poli dokter ikut tampil |
| **Level Dokter** | **Utama** atau **Rawat Gabung** | Boleh lebih dari satu dokter (rawat bersama) |
| **Tambah Dokter** | Masuk ke tabel | Level bisa diganti dengan tombol **Utama** / **Rawat Gabung** di baris |

> ⚠️ **DPJP Utama wajib diisi.** Tanpa DPJP Utama, dokter tidak bisa **me-review CPPT** (*"DPJP Utama belum
> ditentukan di leveling Pengkajian Awal."*) dan **Resume Medis tidak bisa ditandatangani**. Daftar DPJP ini
> juga yang tampil di kolom *DPJP* Daftar Rawat Inap.

### Tanda tangan pengkaji

Klik **TTD Saya** di Bagian 5: nama, kode, dan jam Anda menjadi stempel *Petugas Pengkaji*, lalu pengkajian
tersimpan. Bila salah orang menandatangani, petugas berwenang (bawaan: Admin, Manager) memakai **Buka Kunci TTD**
— tanda tangan dicabut dan harus ditandatangani ulang; pencabutan tercatat di log.

> 💡 Pasien pindahan UGD: buka tab **Riwayat Kunjungan**, cari kunjungan UGD-nya, lalu **Copy Asesmen Perawat**
> (keluhan utama, tanda vital, BB/TB) atau **Copy Asesmen Dokter** — tidak perlu mengetik ulang.

---

## 3. Pengkajian awal dokter

Tab **Pengkajian Dokter** — hanya **Dokter/Admin** yang bisa menyimpan.

| Bagian | Isi |
|---|---|
| **Bagian 1 — Anamnesa** | **Keluhan Utama** (wajib), keluhan tambahan, riwayat penyakit sekarang/dahulu/keluarga, **Ada Alergi?** |
| **Rekonsiliasi Obat** | Obat yang dibawa/diminum pasien sebelum masuk: nama, dosis, rute, *Dibawa Saat Ranap*, *Digunakan Saat Ranap*, *Lanjut Saat Pulang* |
| **Bagian 2.1 / 2.2** | Pemeriksaan fisik & anatomi (tandai kelainan) |
| **Bagian 3 — Status Lokalis** | Temuan setempat |
| **Bagian 4 — Hasil Pemeriksaan Penunjang** | Laboratorium, radiologi, penunjang lain |
| **Bagian 5 — Diagnosis & Rencana Terapi** | Diagnosis awal dan rencana |
| **Bagian 6 — Tanda Tangan Dokter Pengkaji** | **TTD Saya** |
| **Bagian 7 — Ringkasan Pasien Pulang** | Kondisi saat pulang, instruksi, kontrol ke |

> 💡 Kode SNOMED keluhan & alergi untuk SATUSEHAT boleh diisi belakangan lewat **Coding SATUSEHAT**; tidak
> menghambat pelayanan.

---

## 4. CPPT & SBAR harian

### CPPT

Tab **CPPT** — catatan perkembangan terintegrasi, diisi semua profesi setiap kali menilai pasien.

| Langkah | Isi | Maksudnya |
|---|---|---|
| **Tanggal CPPT** | Tombol jam = sekarang | Waktu catatan |
| **S — Subjective** | Keluhan pasien/keluarga | Wajib |
| **O — Objective** | Hasil pemeriksaan | Wajib |
| **A — Assessment** | Penilaian/masalah | Wajib |
| **P — Plan** | Rencana | Wajib |
| **Instruksi**, **Review** | Instruksi untuk PPA lain | Opsional |
| **Simpan CPPT** | Kanan bawah | Tersimpan atas nama & profesi akun Anda |

![Form CPPT — tanggal, S-O-A-P, instruksi](img/ri-11-cppt.jpg)

**Riwayat CPPT** dikelompokkan per profesi (Dokter, Perawat, Apoteker, Gizi, Penunjang). Tombol di tiap entri
(sebagian berupa ikon — arahkan kursor untuk melihat namanya):

| Tombol | Siapa | Keterangan |
|---|---|---|
| Ikon **Edit CPPT** | Penulis entri (atau Admin) | Isi kembali ke form, tombol berganti **Perbarui CPPT** |
| **Review DPJP** / **Batal Review** | **DPJP Utama** pasien | Tanda DPJP sudah membaca & menyetujui |
| Ikon **Copy ke form** | Profesi yang sama | Menyalin isi ke form sebagai entri baru |
| Ikon **Cetak CPPT** | Sesuai hak | PDF satu entri |
| Ikon **Hapus CPPT** | Bawaan: Admin, Manager | — |

> ⚠️ *"Hanya pemilik entri atau Admin yang dapat mengedit CPPT."* — catatan klinis adalah tanggung jawab
> penulisnya; orang lain menambah catatan baru, bukan menimpa catatan rekannya.

> 💡 CPPT yang dibuat dari **Asuhan Kep.** hanya bisa diubah dari tab Asuhan Kep. Resep yang sudah ditandatangani
> bisa disalin ke kolom *P* lewat tombol **Kirim ke Plan CPPT** di E-Resep.

### SBAR

Tab **SBAR** untuk komunikasi antar petugas (lapor dokter by phone, serah terima shift). Isiannya empat kotak
bertanda **S / O / A / P** dengan contoh di tiap kotak, lalu **Simpan SBAR**. Aturan edit, review DPJP, dan cetak
sama dengan CPPT.

---

## 5. Penilaian, asuhan keperawatan & observasi

### Penilaian

Tab **Penilaian** berisi sub-tab **Penilaian Nyeri**, **Risiko Jatuh**, **Risiko Bunuh Diri**, **Dekubitus**, dan
**Gizi**. Setiap penilaian tersimpan sebagai riwayat — boleh diulang kapan saja (mis. tiap shift atau setelah
intervensi). Hasil **Risiko Jatuh Sedang/Tinggi** dan **Risiko Bunuh Diri** terakhir muncul sebagai penanda di
Daftar Rawat Inap supaya petugas lain ikut waspada.

Cara mengisi, pilihan skala, dan arti skornya **sama dengan UGD** — lihat
[Bagian 7 §5 — Penilaian](07-emr-ugd.md#5-penilaian-perawat). Ringkasnya:

| Sub-tab | Skala | Kategori |
|---|---|---|
| Penilaian Nyeri | NRS / VAS / Wong-Baker / FLACC / NIPS / BPS / CPOT / PAINAD (saran otomatis dari umur) | ringan · sedang · berat (skala 0–10: 1–3 · 4–6 · 7–10) |
| Risiko Jatuh | Morse (dewasa) / Humpty Dumpty (anak) | Morse ≥ 45, Humpty Dumpty ≥ 16 = **Tinggi** |
| Risiko Bunuh Diri | C-SSRS | Rendah · Sedang · Tinggi (pernah mencoba = Tinggi) |
| Dekubitus | Braden | ≤ 12 Sangat Tinggi · 13–14 Tinggi · 15–18 Sedang · ≥ 19 Rendah |
| Gizi | Skrining gizi awal + IMT otomatis + **Program Diet** | skor ≥ 2 = Berisiko Malnutrisi |

> 💡 Entri gizi yang sama juga diisi dan dibaca petugas gizi dari menu **Gizi Rawat Inap** (program diet, rekap
> porsi dapur, etiket diet) — lihat [Bagian 30](30-gizi-rawat-inap.md).

### Asuhan keperawatan

Tab **Asuhan Kep.** → **Pilih Diagnosis Keperawatan** → pilih luaran & intervensi → **Simpan Asuhan Keperawatan**. Pelaksanaan harian
dicatat di bagian **Implementasi & Evaluasi**; semuanya terlihat di **Riwayat Asuhan Keperawatan**.

### Observasi & EWS

Tab **Observasi** punya sub-tab **Obat, Cairan & Darah**, **Pengeluaran Cairan**, **Pemakaian Oksigen**,
**Alat Invasif & Tirah Baring**, dan **Observasi Lanjutan**. Angka hijau di samping nama sub-tab = jumlah catatan.
Tab paling kanan, **Monitoring Harian**, membuka lembar per jam siap cetak (A3) yang tersusun dari catatan-catatan ini —
lihat [Bagian 40](40-observasi-intensif-monitoring-harian.md).

Cara mengisi empat sub-tab pertama sama:

- Isian berupa satu baris. Kursor mulai di kolom waktu; **Enter** pindah ke kolom berikutnya, **Enter** di kolom
  terakhir = simpan. Tombol jam di sebelah kolom waktu mengisi waktu sekarang.
- Nama petugas pengisi dicatat otomatis dari akun yang login.
- Catatan tidak bisa diedit; yang salah **dihapus** (tombol merah, ada konfirmasi) lalu diisi ulang. Pengecualian:
  waktu selesai/lepas di Oksigen dan Alat Invasif.
- Waktu yang sama dua kali ditolak (*Data pada waktu tersebut sudah ada.*).
- Daftar tersusun terbaru di atas. Tambah dan hapus tercatat di Log Aktivitas.

#### Pemberian Obat, Cairan & Darah

Ketik nama/kode obat atau cairan di **Nama Obat / Jenis Cairan** dan pilih dari daftar, lalu isi **Waktu**,
**Jumlah**, **Dosis**, **Rute** (mis. IV / PO / SC), dan **Keterangan**; semuanya wajib. Tombol **Salin** (biru) di
kolom Aksi menyalin baris lama ke isian dengan waktu sekarang: praktis untuk obat rutin.

![Pemberian Obat, Cairan & Darah](img/ri-obs-01-obat.jpg)

**Transfusi darah:** nyalakan **Transfusi Darah**, lalu isi **Waktu**, **Jenis Darah**, **Golongan**, **Rhesus**,
**Nomor Kantong**, dan **Volume (cc)**. Satu entri untuk satu kantong; **Enter** di Keterangan menyimpan.

![Isian transfusi darah](img/ri-obs-05-transfusi.jpg)

#### Pengeluaran Cairan

| Isian | Contoh |
|---|---|
| **Waktu** * | Jam pengukuran |
| **Jenis Output** * | Pilih urine, muntah, NGT, drain, feses, atau ketik jenis lain |
| **Volume (ml)** * | Angka |
| **Warna / Karakteristik** | Kuning jernih, berdarah |
| **Keterangan** | Catatan tambahan |

![Pengeluaran Cairan](img/ri-obs-02-pengeluaran.jpg)

> 💡 Jumlah dan kumulatif cairan keluar dihitung otomatis di **Monitoring Harian**. Cairan masuk (cc) dan balans
> (masuk − keluar) masih ditulis tangan di lembar itu.

#### Pemakaian Oksigen

| Isian | Pilihan |
|---|---|
| **Waktu Mulai** * | Jam oksigen dipasang |
| **Jenis Alat** * | Nasal Kanul · Masker Sederhana · Ventilator Non-Invasif · Lainnya (isi **Detail Alat**) |
| **Dosis** * | 1-2 · 3-4 · 2-6 (nasal kanul) · 5-10 L/menit (masker) · Lainnya (isi **Detail Dosis**) |
| **Model** | Kontinu · Intermiten |
| **Waktu Selesai** | Boleh dikosongkan dulu |

Bila **Waktu Selesai** masih kosong, di baris daftar ada isian waktu dengan tombol jam dan **Set**: isi saat
oksigen dilepas. Kolom **Durasi** dihitung otomatis (*X jam YY menit*).

![Pemakaian Oksigen](img/ri-obs-03-oksigen.jpg)

#### Alat Invasif & Tirah Baring

| Isian | Pilihan |
|---|---|
| **Waktu Pasang** * | Jam alat dipasang |
| **Jenis** * | IV Line Perifer · CVC · Kateter Umbilikal · Kateter Urine · Ventilator Mekanik · Tirah Baring |
| **Lokasi** | Mis. vena metacarpal dextra |
| **Waktu Lepas** | Isi saat alat dilepas (bisa belakangan lewat tombol **Set** di daftar) |
| **Keterangan** | Mis. dipasang ulang karena tersumbat |

Kolom **Lama** = jumlah hari kalender (hari pemasangan = hari ke-1); tertulis *(berjalan)* bila belum dilepas.

![Alat Invasif & Tirah Baring](img/ri-obs-04-alat-invasif.jpg)

> ⚠️ Catat **setiap** pasien yang memakai alat dan isi **Waktu Lepas** begitu alat dilepas. Data ini menjadi
> penyebut (hari pemakaian alat) di **Laporan Surveilans HAIs**; yang tidak dicatat membuat angka infeksi salah.

#### Observasi Lanjutan & EWS

Di **Observasi Lanjutan** perawat mencatat tanda vital berkala, dan SIRUS memberi **skor peringatan dini (EWS)**.
Kartunya menampilkan riwayat. Untuk mengisi: **Buka Observasi** → **Isi Observasi Baru** → **Simpan**.

> 💡 Pasien ICU / PICU / HCU: nyalakan **Observasi Intensif (ICU / PICU / HCU)** untuk menampilkan isian GCS E/V/M, pupil, motorik,
> CVP, EKG, dan ventilator. Cara lengkapnya di [Bagian 40](40-observasi-intensif-monitoring-harian.md).

| Langkah | Isi | Maksudnya |
|---|---|---|
| **Waktu Pemeriksaan** | Jam pengukuran | — |
| Cairan, tetesan, tensi, nadi, nafas, suhu, SpO2, GDA, GCS | Hasil ukur | — |
| Baris **Skor EWS** | Varian dipilih otomatis sesuai umur (dewasa / anak / neonatus); **MEOWS** untuk ibu hamil/nifas dipilih manual | Mengisi parameter tambahan (kesadaran, oksigen, dll.) |
| **Pratinjau skor** | Muncul selagi mengisi | Skor per parameter |
| **Simpan** | Kanan bawah | Skor total, kategori, frekuensi pantau ulang & respon klinis dihitung |

![Observasi Lanjutan — skor EWS dipilih otomatis sesuai umur](img/ri-12-ews.jpg)

Pesan sesudah simpan menyebut skor & frekuensi pantau, mis. *"Skor EWS 6 — …, minimal tiap 1 jam."* Pesan
berwarna **kuning** bila ada parameter merah atau skor ≥ 5 — tanda untuk segera menghubungi PJ shift / dokter
sesuai **respon klinis** di tabel riwayat. Kolom **Pantau Ulang** menunjukkan jam pengukuran berikutnya.

> 💡 Skor disimpan saat itu juga. Bila ambang EWS di master diubah kemudian, catatan lama tidak ikut berubah —
> rekam medis tetap sesuai keadaan saat diukur.

> 💡 Tombol simpan di kiri bawah menyimpan **sub-tab yang sedang dibuka**; namanya ikut berganti (mis. *Simpan
> Pengeluaran Cairan*). Observasi Lanjutan punya tombol **Simpan** sendiri di jendelanya.

---

## 6. Order penunjang

Tab **Pemeriksaan**:

| Tombol | Layar | Dibahas di |
|---|---|---|
| **Order Laboratorium** | Pilih item, pilih dokter pengirim, **CITO** bila perlu → **Kirim Order** | [Bagian 4 — Laboratorium](04-laboratorium.md) |
| Laboratorium Luar | Order ke laboratorium rujukan | [Bagian 4](04-laboratorium.md) |
| **Order Radiologi** | Sama; bila item sudah pernah diorder di kunjungan ini muncul peringatan dan tombol **Tetap Kirim** | [Bagian 5 — Radiologi](05-radiologi.md) |
| **Kirim ke Kamar Operasi** | Dokter operator, dokter anestesi, tindakan | [Bagian 11 — Kamar Operasi](11-kamar-operasi.md) |
| **Upload Hasil Penunjang** | File PDF/JPG hasil dari luar | Perawat / Admin |

> ⚠️ Order baru ditolak bila pasien sudah pulang (*"Pasien sudah pulang, tidak dapat menambah pemeriksaan."*),
> karena biaya order masuk ke tagihan perawatan yang sudah ditutup.

---

## 7. E-Resep, rekonsiliasi & Automatic Stop Order

### E-Resep rawat inap

Tombol **E-Resep** di bawah EMR. Beda dengan rawat jalan: satu perawatan punya **banyak lembar resep** (hari ke-1,
ke-2, resep pulang, …), dan tiap lembar berjalan sendiri di apotek.

| Langkah | Isi | Maksudnya |
|---|---|---|
| **Tgl Resep** + tombol **+** | Membuat lembar resep baru (Resep #…) | Nyalakan **CITO — didahulukan apotek** bila mendesak |
| Tab **Non Racikan** / **Racikan** | Isi obat | — |
| **TTD & Kirim ke Apotek** | Dokter menandatangani | Lembar masuk antrian apotek |
| **Edit Resep** | Membatalkan TTD untuk koreksi | Tidak bisa bila apotek sudah selesai memproses |
| **Salin ke Resep Baru** | Lembar baru berisi obat yang sama | Untuk resep harian yang berulang |
| **Cetak e-Resep** | PDF | Setelah terkirim |

> ⚠️ Hanya **Dokter/Admin** yang bisa menulis dan menandatangani resep. Lembar yang sudah ditandatangani tidak
> bisa dihapus, dan lembar yang sudah **Selesai Diproses Apotek** tidak bisa diubah — obatnya sudah keluar dari
> stok. Pelayanan di apotek dibahas di tutorial berikutnya.

### Rekonsiliasi obat (apoteker)

**••• → Rekonsiliasi Obat** (Obat Bawaan Pasien): daftar obat yang dibawa pasien, apakah dipakai selama dirawat
dan dilanjutkan saat pulang. Setelah semua dikaji, nyalakan **Sudah direkonsiliasi** — juga bila pasien tidak
membawa obat apa pun, supaya terbedakan dari "belum dikaji".

### Automatic Stop Order

Tab **Automatic Stop Order** membaca resep yang sudah ditandatangani dan menampilkan obat golongan tertentu
(mis. antibiotik, ketorolak, antikoagulan) beserta **Batas Minimal** dan **Batas Stop**. Bila batas stop lewat,
DPJP mengkaji ulang: lanjutkan dengan order baru, atau hentikan. Tab ini **hanya informasi**, tidak menghentikan
resep secara otomatis.

---

## 8. Diagnosis

Tab **Diagnosis (ICD)**: **Cari Diagnosis** (ICD-10) dan **Cari Prosedur** (ICD-9). Diagnosis ini tampil di Daftar
Rawat Inap dan dipakai untuk resume, klaim, dan pelaporan.

---

## 9. Modul Dokumen

Tombol **Modul Dokumen** (di bawah EMR, atau ••• di Daftar Rawat Inap). Daftar dokumennya ada di **menu kiri**; isi
dokumen yang dipilih tampil di kanan.

![Modul Dokumen rawat inap — menu dokumen di kiri](img/ri-13-modul-dokumen.jpg)

| Kelompok | Isinya |
|---|---|
| **Sudah Terisi** | Dokumen pasien ini yang sudah berisi, dengan jumlah entrinya (muncul bila ada) |
| **Persetujuan & Penolakan** | General Consent, Inform Consent, Second Opinion, Penundaan Pelayanan, Penolakan Obat, Penolakan Resusitasi (DNR), Pulang APS |
| **Pelayanan** | Edukasi Terintegrasi, Case Manager (MPP), Pindah Antar Ruang, Kerohanian, Akhir Hayat, Surat Kematian |
| **Darah & Obat** | Permintaan Darah, Reaksi Transfusi, Pelaporan ESO |
| **Pelayanan Bedah** | 8 formulir operasi |
| **VK / Kebidanan** | 12 formulir kebidanan & bayi baru lahir |
| **Surveilans HAIs** | 5 formulir surveilans infeksi |
| **Berkas** | Berkas Scan Luar |

- Klik **nama kelompok** untuk membuka isinya. Membuka satu kelompok menutup kelompok lain. Angka di kanan = jumlah dokumen.
- Begitu sebuah dokumen berisi, ia **pindah ke Sudah Terisi** di paling atas. Bila semua entrinya dihapus, ia kembali ke
  kelompok asalnya.
- Baris hijau muda bergaris tebal di kiri = dokumen yang sedang dibuka.
- Ketik sebagian nama di **Cari dokumen…** untuk langsung menemukannya di semua kelompok:

![Mencari dokumen dengan mengetik sebagian nama](img/mdk-04-cari-dokumen.jpg)

**Surat Kematian** selalu tampil, tetapi diisi hanya untuk pasien yang tindak lanjutnya *Meninggal*
([Bagian 10](10-pulang-rawat-inap.md)).

Setiap dokumen menampilkan **kartu ringkas**: nama formulir, status, dan daftar entri (tanggal, pasien/keluarga,
petugas TTD, status **Draft / Terkunci**). Tombol hijau **Isi Formulir Baru** membuka formulir kosong; setelah
disimpan, jendelanya menutup dan entri baru muncul di daftar. Entri draft punya tombol **Lanjutkan Pengisian**; entri
terkunci hanya **Lihat** dan **Cetak**.

![Daftar entri satu formulir (Edukasi Terintegrasi)](img/mdk-01-daftar-entri.jpg)

Semua dokumen memakai siklus yang sama:

| Tahap | Yang terjadi |
|---|---|
| **Isi Formulir Baru** → isi → **Simpan Draft** | Boleh berkali-kali, belum dicek kelengkapan |
| TTD **pasien/keluarga** (dan **saksi** bila ada) | Pada kotak tanda tangan di layar |
| TTD **petugas** | Aksi terakhir: isian dicek lengkap, nama-kode-jam petugas distempel, **entri terkunci** |
| Sesudah terkunci | Hanya **Lihat** / **Cetak** |
| **Buka Kunci** (bawaan: Admin, Manager) | TTD petugas dicabut, kembali ke draft. TTD pasien/keluarga **tetap** |

> ⚠️ TTD pasien/keluarga tidak bisa dihapus petugas — tanda tangan itu milik pasien. Koreksi dilakukan dengan
> Buka Kunci, perbaiki isi, lalu petugas menandatangani ulang.

> 💡 Tanda tangan petugas memakai **gambar TTD akun** Anda. Pastikan akun sudah punya gambar TTD agar hasil
> cetak lengkap.

### Daftar formulir

Formulir yang sama dipakai di RJ, UGD, dan RI (kolom **Unit**). *Multi* = boleh lebih dari satu entri per
kunjungan. Angka di menu = jumlah entri (draft ikut dihitung).

| Dokumen (kode RM) | Unit | Untuk | Ditandatangani (yang terakhir mengunci) | Isian wajib / catatan |
|---|---|---|---|---|
| **General Consent** (02.01) | RJ UGD RI | Persetujuan umum pelayanan | Pasien/wali → **petugas** | TTD pasien/wali harus ada sebelum petugas |
| **Inform Consent** (02.02) | RJ UGD RI | Persetujuan/penolakan tindakan: umum, operasi, anestesi, transfusi. Multi | Wali + saksi → **dokter penjelas** | Tindakan, diagnosa, indikasi, tata cara, risiko, komplikasi, prognosis, alternatif, setuju/tolak. **TTD basah:** [Bagian 37](37-inform-consent-ttd-basah.md) |
| **Penundaan Pelayanan** (02.05) | RJ UGD RI | Pemberitahuan penundaan layanan. Multi | Pasien/keluarga → **petugas** | Alasan |
| **Penolakan Obat** (02.03) | UGD RI | Pernyataan menolak obat/pengobatan. Multi | Pembuat + saksi → **petugas** | Nama pembuat |
| **Penolakan Resusitasi (DNR)** (02.04) | UGD RI | Penolakan resusitasi. Multi | Pembuat + saksi → **petugas** | Diagnosis, lingkup penolakan, dokter, mulai berlaku |
| **Pulang APS** (02.06) | UGD RI | Pulang atas permintaan sendiri. Multi | Pembuat + saksi → **petugas** | Alasan pulang |
| **Second Opinion** (02.07) | UGD RI | Permintaan pendapat dokter lain. Multi | Pasien/keluarga → **petugas** | Kategori, uraian, alasan |
| **Kerohanian** (02.08) | RI | Permintaan pendamping rohani. Multi | Pemohon → **petugas** | Identitas & agama pemohon |
| **Akhir Hayat** (03.10) | UGD RI | Pengkajian pasien menjelang akhir hayat. Multi | Keluarga + saksi → **petugas** | TTV, psikososial, edukasi |
| **Pelaporan ESO** (07.04) | UGD RI | Laporan efek samping obat. Multi | **Petugas** saja | Manifestasi, tanggal mulai, minimal 1 obat |
| **Permintaan Darah** (06.03) | RI | Permintaan transfusi. Multi | **Dokter** saja (Dokter/Admin) | Jenis darah |
| **Reaksi Transfusi** (06.04) | UGD RI | Laporan tiap kantong darah selesai diberikan, dikembalikan ke Bank Darah. Multi | **Petugas** saja | Data kantong, 3 pemeriksaan identitas, demam sebelum transfusi |
| **Case Manager (MPP)** (04.07 / 04.08) | RI | Form A skrining, Form B pelaksanaan MPP. Multi | **Petugas MPP** | Menunya hanya tampil bagi Perawat dan Admin |
| **Edukasi Terintegrasi** (04.03) | RJ UGD RI | Catatan edukasi antar-PPA. Multi | Sasaran edukasi → **petugas** | Topik, nama & hubungan sasaran |
| **Pindah Antar Ruang** (08.02) | RI | Serah terima antar ruang. Multi | **Pengirim** → **penerima** | Penerima tidak bisa TTD sebelum pengirim |
| **Pelayanan Bedah** (05.01–05.08) | RJ UGD RI | 8 formulir operasi, lihat di bawah | Per formulir | — |
| **VK / Kebidanan** | UGD RI | 12 formulir kebidanan & bayi baru lahir | **TTD Saya** (petugas) | Lihat di bawah |
| **Surveilans HAIs** (11.01–11.05) | RI | 5 formulir surveilans infeksi | **TTD Saya** (IPCLN/perawat) | Lihat di bawah |
| **Berkas Scan Luar** | RJ UGD RI | Unggah dokumen luar (rujukan, hasil lab luar, resume RS lain, identitas). Multi | Tanpa TTD | PDF/JPG/PNG maks. 10 MB, keterangan wajib |
| **Surat Kematian** (09.04) | UGD RI | Surat keterangan kematian | **Dokter** saja, lalu terkunci | Diisi hanya untuk pasien meninggal (menunya selalu tampil). RI: No. Surat & tanggal meninggal di Perencanaan wajib terisi sebelum TTD |

> 📝 Selama panduan legalitas TTD elektronik pasien belum ada, Inform Consent **tetap ditandatangani basah**: cetak,
> TTD basah, scan, lalu upload ke Berkas Scan Luar. Langkahnya di [Bagian 37](37-inform-consent-ttd-basah.md).

Formulir yang punya **Cetak hanya setelah terkunci**: Inform Consent, Penundaan, Penolakan Obat, DNR, Pulang APS,
Second Opinion, Kerohanian, Penjaminan, Permintaan Rawat Inap. Formulir lain bisa dicetak sejak draft.

Kelompok **Pelayanan Bedah** berisi 8 formulir. Di atas kartunya tertulis siapa pengisinya, dan **Panduan Pengisian**
membuka alur lengkapnya.

![Kelompok Pelayanan Bedah](img/mdk-02-pelayanan-bedah.jpg)

| Formulir (kode RM) | Diisi / ditandatangani |
|---|---|
| Pengkajian Pre Operasi (05.01) | Perawat ruangan + perawat OK + operator; terkunci setelah ketiganya TTD |
| Pengkajian Pra Anestesi (05.02) | Dokter anestesi + pasien/keluarga |
| Asesmen Pra Induksi (05.03) | Dokter anestesi |
| Surgical Safety Checklist (05.04) | Dokter anestesi + perawat instrumen + operator (Sign In, Time Out, Sign Out) |
| Laporan Operasi (DPJP) (05.05) | Operator |
| Laporan Anestesi (05.06) | Dokter anestesi |
| Monitoring Pasca Anestesi (05.07) | Perawat recovery room (skor Aldrete/Bromage) |
| Instruksi Pasca Bedah (05.08) | Dokter anestesi |

**VK / Kebidanan** berisi: Pengkajian Awal Obstetri (03.05), Riwayat Obstetri (03.07), Observasi Persalinan (04.04),
Laporan Tindakan Persalinan (05.09), Kriteria Robson (05.11, kelompok dihitung otomatis), Indikator Proses SC (05.10),
Observasi Nifas (04.05), Pengkajian Awal Ginekologi (03.06), Pengkajian Awal Bayi (03.08), Pengkajian Keperawatan
Neonatal (03.09), Identifikasi Bayi (01.01), dan Catatan Terapi & Perencanaan (04.06).

**Surveilans HAIs** berisi 5 formulir yang diisi IPCLN / perawat ruangan: IADP & Plebitis (11.05), Infeksi Saluran
Kemih (11.04), Pneumonia Ventilator (11.02), Pneumonia Non-Ventilator (11.01), dan Infeksi Luka Operasi (11.03).
Lama pemakaian alat diambil dari **Observasi → Alat Invasif & Tirah Baring** (§5).

![Kelompok Surveilans HAIs](img/mdk-03-surveilans.jpg)

**Hak khusus** (bawaan, bisa diubah di Role Control, [Bagian 35](35-admin-it.md)):

| Hak | Bawaan |
|---|---|
| **Buka Kunci** (cabut TTD petugas) | Admin, Manager Umum, Manager Medis |
| **Hapus** entri | Admin, Manager Umum, Manager Medis |

Buka Kunci ditolak bila pasien sudah pulang atau EMR terkunci. Form Transfer UGD → RI tidak bisa
dibuka kuncinya. Surat Kematian yang sudah ditandatangani harus dibuka kuncinya dulu sebelum bisa dihapus.

---

## 10. Kunci & jejak

- **EMR klinis tetap bisa dilengkapi setelah pasien pulang** (kebijakan rumah sakit: tidak dikunci, cukup
  tercatat). Setiap simpan, TTD, dan buka kunci tercatat di **Log Aktivitas** (bawaan untuk manager ke atas).
- Yang **terkunci** setelah pasien pulang adalah hal yang menyangkut biaya: order penunjang, e-resep, dan
  pendaftaran.
- Dokumen bertanda tangan (modul dokumen, Resume Medis, Ringkasan Pulang) terkunci oleh **TTD petugas** masing-
  masing, terlepas dari status pasien.

---

## 11. Ringkas

1. **••• → Rekam Medis RI**
2. Perawat: **Pengkajian Perawat** + **Leveling Dokter (DPJP Utama)** + **TTD Saya**
3. Dokter: **Pengkajian Dokter** + **TTD Saya**
4. Tiap shift: **CPPT** (SOAP), **Observasi Lanjutan** (TTV + EWS), penilaian bila perlu
5. DPJP Utama: **Review DPJP** pada CPPT
6. Order lab/radiologi/OK di **Pemeriksaan**; resep per lembar di **E-Resep**
7. Consent & surat di **Modul Dokumen** — TTD petugas = kunci
