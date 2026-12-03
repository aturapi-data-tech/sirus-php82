# Tutorial SIRUS — Bagian 14: Master Dokter & Poli

> Untuk **admin / IT** dan **manajer** yang menyiapkan data poli, dokter, tarif dokter, dan jadwal praktik.
> Kerjakan setelah Master Identitas RS dan sebelum pendaftaran pasien pertama.
>
> Sebelumnya: [Bagian 13 — Urutan Mengisi Master](13-urutan-master.md). Pemakaiannya di pelayanan:
> [Bagian 1 — Pendaftaran Rawat Jalan](01-pendaftaran-rawat-jalan.md) dan [Bagian 6 — Pendaftaran UGD](06-pendaftaran-ugd.md).

Urutan di bagian ini:

| # | Menu | Hasilnya |
|---|---|---|
| 1 | Master Pelayanan → **Master Poli** | Daftar poli + kode BPJS + Location SATUSEHAT |
| 2 | Master Pelayanan → **Master Dokter** (form) | Data dokter, poli, kode BPJS, IHS, tarif poli & UGD |
| 3 | Master Dokter → panel **Tarif Visit & Konsul per Kelas** | Tarif visit & konsul rawat inap |
| 4 | Master Pelayanan → **Pemetaan Jadwal Dokter** | Jadwal praktik & kuota dari BPJS |
| 5 | Sistem → **User Control** | Akun login dokter yang terhubung ke data dokter |

---

## 1. Master Poli

Klik **Tambah Data Poli Baru**.

![Form Tambah/Ubah Data Poli dengan tombol Daftarkan UUID](img/mst-14-poli-form.jpg)

| Kolom | Isi | Dipakai untuk |
|---|---|---|
| **Poli ID** (wajib, angka) | Nomor unik poli | Kunci poli di semua transaksi; tidak bisa diubah setelah disimpan |
| **Status** | **Non Spesialis** atau **Spesialis** | Hanya kunjungan poli **Spesialis** yang dilaporkan ke Antrean BPJS (taskId). Poli umum/non-spesialis tidak |
| **Nama Poli** (wajib) | Nama yang tampil di pendaftaran & cetakan | — |
| **Kode Poli BPJS** | Kode poli di BPJS (mis. `INT`, `ANA`, `IGD`) | Pembuatan SEP, antrean BPJS, dan pencocokan jadwal dokter (§4) |
| **UUID** | Klik **Daftarkan UUID** | Location SATUSEHAT. **Wajib untuk poli UGD/IGD** agar kunjungan UGD bisa dikirim ke SATUSEHAT |

**Daftarkan UUID** membuat poli sebagai *Location* di SATUSEHAT lalu mengisi UUID otomatis. Isi **Poli ID** dan
**Nama Poli** dulu — kalau belum: *"Isi Poli ID & Nama Poli dulu sebelum daftarkan UUID."*

> ⚠️ Poli tempat dokter **radiologi** bernaung harus bernama mengandung kata **RADIOLOGI**. Hanya dokter dari
> poli itu yang bisa dipilih sebagai radiolog penanda tangan hasil bacaan ([Bagian 5](05-radiologi.md)).

> 💡 Filter **Belum Location** di daftar poli menampilkan poli yang UUID-nya masih kosong.

Hapus poli ditolak bila sudah dipakai (*"Data poli sudah dipakai pada transaksi Rawat Jalan."*).

---

## 2. Master Dokter — data dokter

Klik **Tambah Data Dokter Baru**. Form terbagi dua kotak: **Data Dokter** (kiri) dan **Tarif & Administrasi** (kanan).

![Form Tambah Data Dokter — kotak Data Dokter dan Tarif & Administrasi](img/mst-14-dokter-form.jpg)

| Kolom | Isi | Dipakai untuk |
|---|---|---|
| **ID Dokter \*** | Kode unik dokter | Kunci dokter di semua transaksi. **Harus sama persis dengan Kode User** akun login dokter itu (§5) |
| **Nama Dokter \*** | Nama lengkap + gelar | Pendaftaran, EMR, cetakan, SEP |
| **Poli \*** | Pilih dari daftar poli | Poli utama dokter; dokter muncul di pendaftaran poli ini |
| **Telepon**, **Alamat** | Opsional | Informasi |
| **Kode Dokter BPJS** | Kode DPJP dari BPJS (HFIS) | SEP, surat kontrol, antrean, dan pencocokan jadwal (§4). Kosong → pasien BPJS dokter ini bermasalah |
| **UUID** | Klik tombol ↻ di sebelahnya | IHS Practitioner SATUSEHAT; tanpa ini kunjungan dokter tidak bisa dikirim |
| **NIK** | NIK 16 digit dokter | Dasar pencarian UUID |
| **Status Aktif** | Aktif / nonaktif | Dokter nonaktif **tidak muncul** di pilihan pendaftaran |

### 2.1 Mengambil UUID (IHS) dokter

1. Isi **NIK** dokter (16 digit).
2. Klik tombol ↻ di samping **UUID** (*Ambil UUID Satusehat dari NIK*).
3. Baca pesannya, lalu **Simpan**:

| Pesan | Artinya |
|---|---|
| *"UUID dokter di-set ke …"* | Berhasil; simpan form |
| *"UUID dokter sudah sesuai dengan data SATUSEHAT."* | Tidak ada perubahan |
| *"NIK harus 16 digit."* / *"NIK dokter wajib diisi terlebih dahulu."* | Perbaiki NIK |
| *"Tidak ada dokter di SATUSEHAT dengan NIK: … Pastikan dokter sudah terdaftar/onboard."* | Dokter belum terdaftar sebagai tenaga kesehatan di SATUSEHAT. SIRUS tidak bisa mendaftarkannya — dokter/rumah sakit harus mengurusnya dulu |

> 💡 Filter **Aktif belum IHS** di daftar dokter menampilkan dokter aktif yang UUID-nya masih kosong, lengkap dengan
> jumlah kunjungannya 90 hari terakhir — kerjakan dari yang paling banyak pasiennya.

---

## 3. Master Dokter — tarif

### 3.1 Tarif poli, UGD, dan RS Admin

Kotak **Tarif & Administrasi** di form, atau langsung di kolom **Tarif & Admin** pada daftar (ketik angka, tekan
Enter/pindah kolom → tersimpan sendiri, pesan *"Tarif dasar tersimpan."*).

| Kolom | Ditagihkan saat | Masuk pos |
|---|---|---|
| **RS Admin** | Pendaftaran RJ dan UGD | **RS Admin** di layar Administrasi |
| **Tarif Poli** | Pendaftaran **Rawat Jalan**, jenis klaim selain BPJS | **Uang Periksa** |
| **Tarif Poli BPJS** | Pendaftaran Rawat Jalan, jenis klaim BPJS | **Uang Periksa** |
| **Tarif UGD** | Pendaftaran **UGD**, jenis klaim selain BPJS | **Uang Periksa** UGD |
| **Tarif UGD BPJS** | Pendaftaran UGD, jenis klaim BPJS | **Uang Periksa** UGD |

![Daftar Master Dokter — kolom Tarif & Admin yang bisa diketik langsung](img/mst-14-dokter-tarif.jpg)

Hal yang perlu diketahui:

- Tarif **disalin saat pendaftaran**. Mengubah tarif hari ini tidak mengubah kunjungan yang sudah terdaftar; koreksi
  satu kunjungan dilakukan di layar Administrasi (kolom RS Admin / Uang Periksa bisa diketik).
- Pasien **Kronis** tidak dikenai RS Admin maupun Uang Periksa (otomatis 0).
- **Admin OB** di layar Administrasi bukan dari Master Dokter — nilainya dari parameter rumah sakit (lihat
  [Bagian 13 §4](13-urutan-master.md)).
- Tarif kosong = Rp 0 di tagihan. Tidak ada pesan peringatan, jadi periksa sebelum operasional.

### 3.2 Tarif Visit & Konsul per Kelas (rawat inap)

Visit dan konsul dokter di rawat inap memakai tarif **per kelas kamar**. Isi setelah **Master Kelas Rawat**
([Bagian 15](15-master-kamar.md)) lengkap.

1. Di daftar Master Dokter, **klik baris dokter** (bukan tombol edit). Panel kanan **Tarif Visit & Konsul per Kelas**
   terbuka berisi satu baris per kelas.
2. Isi kolom **Visit — Umum / BPJS** dan **Konsul — Umum / BPJS** per kelas. Angka tersimpan saat pindah kolom
   (*"Tarif kelas tersimpan."*).
3. Kalau tarif semua kelas sama: isi satu baris, lalu tombol **Copy** di baris itu → *Salin tarif baris ini ke semua
   kelas lainnya?* → OK.
4. Klik **Simpan Tarif** untuk menyimpan semuanya sekaligus (*"Tarif visit & konsul berhasil disimpan."*).

![Panel Tarif Visit & Konsul per Kelas dengan tombol Copy](img/mst-14-dokter-visit-konsul.jpg)

| Aturan | Akibat |
|---|---|
| Tarif 0 = tidak berlaku | Saat petugas RI memilih dokter di tab **Visit**/**Konsul**, harga terisi 0 dan harus diketik manual |
| Semua kolom satu kelas = 0 | Baris kelas itu dihapus |
| Harga dipilih otomatis | Dari **kelas kamar pasien saat ini** + jenis klaim (BPJS → kolom BPJS) |

---

## 4. Jadwal praktik — Pemetaan Jadwal Dokter

Jadwal dokter **diambil dari BPJS** (HFIS), bukan diketik. Layar ini menarik jadwal per poli BPJS, mencocokkannya
dengan poli & dokter RS lewat **kode BPJS**, lalu menyimpannya sebagai jadwal RS. Tidak ada form isi jadwal manual.

**Syarat:** **Kode Poli BPJS** (§1) dan **Kode Dokter BPJS** (§2) sudah terisi.

| Langkah | Isi | Maksudnya |
|---|---|---|
| 1 | Ketik di **Cari poli BPJS (min. 3 karakter)** lalu pilih poli | Poli BPJS yang jadwalnya ditarik |
| 2 | Isi tanggal referensi (dd/mm/yyyy) → **Muat Jadwal** | Menarik jadwal minggu itu dari BPJS |
| 3 | Baca kolom **Status Mapping RS** tiap baris | Menunjukkan dokter/poli sudah dikenali RS atau belum |
| 4 | **Terapkan** (satu baris) atau **Terapkan Semua** (satu poli) | Menyimpan jadwal ke data RS |
| 5 | Atau **Terapkan Semua Poli (7 Hari)** | Semua poli yang sudah berkode BPJS sekaligus |

![Pemetaan Jadwal Praktek Dokter — jadwal dokter RS per hari (tombol Cari Jadwal per Poli untuk menarik dari BPJS)](img/mst-14-jadwal-bpjs.jpg)

Di bagian bawah ada dua tab. **Jadwal Dokter RS**: jadwal yang sudah tersimpan per hari — shift tiap jadwal bisa
diganti, satu jadwal atau satu hari bisa dihapus. **Belum Terjadwal**: dokter aktif yang belum punya jadwal sama
sekali (angka merah = jumlahnya) — pakai sebagai daftar kerja.

| Pesan | Artinya / tindakan |
|---|---|
| *"Poli [kode] belum di-mapping di master poli RS."* | Isi Kode Poli BPJS di Master Poli |
| *"Dokter [kode] … belum di-mapping, jadwal dilewati."* | Isi Kode Dokter BPJS di Master Dokter |
| *"Jadwal hari libur nasional … tidak disimpan."* | Normal, dilewati |
| *"Selesai: N jadwal berhasil diterapkan, M dilewati."* | Periksa yang dilewati satu per satu |

**Dipakai untuk apa?** Jam mulai/selesai praktik dan **kuota** di pendaftaran RJ dan booking **Mobile JKN**.
Tanpa jadwal, pendaftaran memakai bawaan 07:00–13:00 dengan kuota 30, dan Mobile JKN tidak bisa memesan dokter itu.

> 💡 Jadwal dokter di BPJS berubah? Muat ulang dan terapkan lagi — jadwal RS ditimpa dengan yang terbaru.

---

## 5. Akun login dokter

Di **Sistem → User Control**, buat akun dokter dengan **Kode User = ID Dokter** (sama persis, huruf besar-kecilnya
juga). Isi juga **SIP** dan unggah **Gambar Tanda Tangan**. Kalau Kode User berbeda, EMR dan tanda tangan elektronik
tidak terhubung ke data dokter yang benar.

---

## 6. Menonaktifkan & menghapus

- Dokter yang berhenti praktik: matikan toggle **Aktif** di daftar (*"Dokter dinon-aktifkan."*). Riwayat tetap utuh.
- Hapus hanya untuk data salah ketik yang belum dipakai. Bila sudah dipakai: *"Dokter sudah dipakai pada transaksi
  Rawat Jalan."* atau *"Dokter tidak bisa dihapus karena masih dipakai di data lain."*

---

## 7. Ceklis singkat

- [ ] Semua poli punya **Kode Poli BPJS**; poli UGD/IGD punya **UUID**
- [ ] Status **Spesialis** benar per poli
- [ ] Semua dokter aktif punya **Kode Dokter BPJS**, **NIK**, **UUID**
- [ ] **Tarif Poli / UGD / RS Admin** (Umum & BPJS) sesuai SK tarif
- [ ] **Visit & Konsul** terisi untuk semua kelas
- [ ] Jadwal sudah diterapkan dari BPJS; tidak ada dokter "dilewati"
- [ ] Akun dokter: Kode User = ID Dokter

Lanjut: [Bagian 15 — Master Kamar & Tempat Tidur](15-master-kamar.md).
