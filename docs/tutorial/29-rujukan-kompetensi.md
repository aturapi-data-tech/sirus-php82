# Tutorial SIRUS — Bagian 29: Rujukan Berbasis Kompetensi (Rujukan Antar RS)

> Untuk **dokter & perawat** RJ, UGD, dan rawat inap yang merujuk pasien ke rumah sakit lain, serta **admisi,
> perawat & dokter IGD/ranap** yang menjawab rujukan **masuk** dari rumah sakit lain.
>
> ⚠️ **Status: bahan sosialisasi.** Fitur ini sedang diuji bersama BPJS & Kemenkes (piloting SRBK) dan **belum
> diaktifkan** untuk pelayanan. Gambar diambil dari server uji (BPJS *dev* & SATUSEHAT *staging*); nama RS
> tujuan dan nomor di dalamnya adalah data uji coba.
>
> Sebelumnya: tindak lanjut **Rujuk** di EMR — [Bagian 3](03-emr-rj-dokter.md) (RJ), [Bagian 7](07-emr-ugd.md)
> (UGD), [Bagian 10](10-pulang-rawat-inap.md) (rawat inap).

**Rujukan Berbasis Kompetensi (SRBK)** menggantikan cara lama "petugas menunjuk RS sendiri". Petugas mengisi
**diagnosa** dan **satu kriteria** (terapi, tindakan medis, atau upaya diagnosis); server pusat lalu
mengembalikan **daftar RS yang mampu** menangani pasien itu, lengkap dengan jarak, waktu tempuh, strata, dan
(untuk rawat inap) **tempat tidur kosong**. Petugas tinggal memilih satu dari daftar itu.

---

## 1. Dua jalur — ditentukan oleh layanan di RS TUJUAN

Jalur rujukan **tidak** ditentukan oleh unit tempat pasien sekarang berada, tetapi oleh **layanan yang
dibutuhkan pasien di RS tujuan**:

| Pasien sekarang di ↓ / butuh di RS lain → | **Poli (rawat jalan)** | **IGD** | **Rawat Inap** |
|---|---|---|---|
| **Rawat Jalan (poli)** | Jalur **BPJS** | Jalur **SATUSEHAT** | Jalur **SATUSEHAT** |
| **UGD** | Jalur **BPJS** | Jalur **SATUSEHAT** | Jalur **SATUSEHAT** |
| **Rawat Inap** | Jalur **BPJS** (pasien pulang, lanjut berobat jalan) | Jalur **SATUSEHAT** | Jalur **SATUSEHAT** |

| | **Jalur BPJS** (ke poli RS lain) | **Jalur SATUSEHAT** (ke IGD / rawat inap RS lain) |
|---|---|---|
| Nama panel di EMR | *Rujukan Berbasis Kompetensi — Poli RS Lain (BPJS SISRUTE)* | *Rujukan Berbasis Kompetensi — IGD/Ranap RS Lain (SATUSEHAT FHIR)* |
| Pasien | Khusus peserta **BPJS/JKN** (wajib SEP) | Semua pasien |
| Langkah | **3**: Kriteria → Kandidat → Kirim | **5**: Kriteria → Kandidat → Kirim Tugas → Persetujuan RS tujuan → Kirim Rujukan |
| Persetujuan RS tujuan | **Tidak ada** — rujukan langsung terbit | **Ada** — RS tujuan menyetujui/menolak dulu |
| Nomor yang terbit | **No. Rujukan BPJS** + **No. Rujukan SATUSEHAT** | **No. Rujukan SATUSEHAT** (Nomor Rujukan Nasional) |

> 💡 Satu kunjungan hanya punya **satu** rujukan: kalau sudah dikirim lewat satu jalur, panel jalur lainnya
> menolak sampai rujukan pertama dibatalkan.

**Bukan rujukan kompetensi:** perpindahan **di dalam RS sendiri** (poli → UGD, UGD → rawat inap) tetap memakai
pendaftaran/transfer biasa ([Bagian 12](12-transfer-antar-unit.md)).

### Hak akses

| Kemampuan | Bawaan role |
|---|---|
| **Kirim** rujukan / tugas rujukan dari EMR | Admin, Dokter, Perawat |
| **Batalkan** rujukan yang sudah terkirim | Admin, Dokter, Perawat |
| Menu **Rujukan → Persetujuan Rujukan Masuk** dan **Pemantauan Rujukan Keluar** | Admin, Manager Medis, Supervisor TU, Perawat, Dokter, TU |

Keduanya bisa diatur ulang di **Role Control**.

---

## 2. Sebelum merujuk — prasyarat

Rujukan berjalan **di atas kunjungan yang sudah terdaftar di SATUSEHAT**. Bila ada yang kurang, panel menampilkan
kotak peringatan merah berisi daftarnya dan tombol cari kandidat menolak.

| Prasyarat | Di mana melengkapinya |
|---|---|
| **Encounter SATUSEHAT** kunjungan ini sudah terkirim | Tombol **Kirim Satu Sehat** di daftar kunjungan |
| **IHS pasien** terisi | Master Pasien |
| **IHS dokter** (UUID) terisi | Master Dokter ([Bagian 14](14-master-dokter-poli.md)) |
| Jalur BPJS: **SEP** kunjungan sudah terbit | Pendaftaran ([Bagian 1](01-pendaftaran-rawat-jalan.md), [Bagian 6](06-pendaftaran-ugd.md)) |
| **Diagnosa ICD-10** — pilih kode **serinci** mungkin (mis. *S06.0*, bukan *S06*) | Di panel rujukan (boleh beda dengan diagnosa EMR) |

---

## 3. Membuka panel rujukan

1. Buka **Rekam Medis** pasien (RJ: Pelayanan RJ · UGD: Pelayanan UGD · RI: EMR Rawat Inap).
2. Di **Plan — Perencanaan**, kotak **Tindak Lanjut**, pilih **Rujuk** (RJ & UGD) atau **Pulang Pindah / Rujuk**
   (rawat inap).
3. Di bawahnya muncul **dua kartu**: jalur BPJS (ke poli) dan jalur SATUSEHAT (ke IGD/rawat inap) — di EMR rawat
   inap urutannya terbalik (SATUSEHAT di atas). Klik **Buat Rujukan** pada kartu jalur yang sesuai.

![Dua kartu rujukan di bawah Tindak Lanjut — jalur BPJS (atas) dan SATUSEHAT (bawah)](img/rjk-08-ugd-kartu.jpg)

Badge kartu: **Belum dikirim** · **Terkirim** (sudah ada nomor rujukan). Isian panel **tersimpan otomatis** ke
kunjungan — panel boleh ditutup dan dilanjutkan nanti tanpa mengulang dari awal.

> 💡 Setiap panel punya kotak biru **Panduan: cara mengirim rujukan sampai terkirim** (klik untuk membuka) —
> ringkasan langkah langsung di layar.

---

## 4. Jalur BPJS — rujuk ke poli RS lain (3 langkah)

![Panel jalur BPJS: identitas pasien, panduan, dan tiga kolom langkah](img/rjk-09-sisrute-atas.jpg)

### Langkah 1 — Diagnosa & Kriteria Rujukan

![Langkah 1 (kiri), kandidat faskes (tengah), kirim rujukan (kanan)](img/rjk-10-sisrute-langkah.jpg)

| Isian | Cara mengisi | Catatan |
|---|---|---|
| **Cari Diagnosa Rujukan (ICD-10)** | Ketik kode/nama → pilih. Tombol **Ubah** untuk mengganti | Kode terkirim tampil di bawahnya |
| **Kelompok Layanan** * | Pilih dari daftar | Membuka RS strata di atasnya bila kapasitas penuh |
| **Tgl Rencana Kunjungan** | Tanggal pasien datang ke RS tujuan | Boleh hari ini |
| **Tanggal Rujukan** | — | Terisi otomatis saat **Kirim Rujukan** |
| **Muat Ulang Kriteria** | Menarik pertanyaan kriteria dari server untuk diagnosa ini | Tanda **✓ Dari Server** = kriteria sudah termuat |
| **Kriteria Rujukan** | Pilih **tepat satu**: Terapi · Tindakan Medis · Upaya Diagnosis | **Tindakan Medis** wajib disertai kode **ICD-9-CM** yang sesuai diagnosa |
| **Kode Spesialis (poli BPJS)** | Terisi otomatis dari poli kunjungan; **Ubah** bila spesialis yang dicari berbeda | Dipakai untuk mencari RS yang punya spesialis itu |
| **Jejaring Wilayah Rujukan (Kab/Kota)** | Bawaan Tulungagung; **Ubah** untuk wilayah lain | Menentukan jejaring RS yang dicari |

![Pilihan kriteria (tepat satu), kode spesialis, dan jejaring wilayah](img/rjk-11-sisrute-kriteria.jpg)

> ⚠️ Ganti diagnosa = kriteria **diambil ulang** — pertanyaannya berbeda untuk tiap diagnosa.

### Langkah 2 — Kandidat Faskes Tujuan

Tekan **🔍 Cari Faskes**. Tabel menampilkan RS yang mampu: nama & alamat, **Kode BPJS**, **Org ID** SATUSEHAT,
**strata**, kelas, jarak, **jadwal praktik** poli pada tanggal rencana, dan kapasitas. Geser tombol **Pilih**
pada **satu** RS.

| Tampilan di tabel | Arti |
|---|---|
| **Jadwal kosong dd/mm/yyyy** | Poli tujuan tidak praktik di tanggal rencana — pilih RS lain atau ganti tanggal |
| RS bertanda **non-BPJS** | Tidak bisa dipilih untuk rujukan JKN |
| Daftar kosong | Memang **tidak ada** RS yang cocok untuk diagnosa & kriteria itu (bukan error) — coba kriteria/wilayah lain |

### Langkah 3 — Kirim Rujukan

| Isian | Catatan |
|---|---|
| No. SEP kunjungan & Encounter SATUSEHAT | Tampil otomatis — tidak diketik |
| **Poli Rujukan (opsional)** | Kosongkan = sama dengan Kode Spesialis Langkah 1. Isi hanya bila pasien dituju ke poli lain (mis. subspesialis) |
| **Catatan Rujukan** | Alasan/ringkasan klinis untuk RS tujuan |

Tekan **Kirim Rujukan** (pojok kanan bawah). Berhasil = terbit **dua nomor**: **No. Rujukan BPJS** dan
**No. Rujukan SATUSEHAT**. Tidak ada tahap persetujuan — rujukan poli langsung sah.

![Rujukan terkirim: nomor & waktu, faskes tujuan, diagnosa & kriteria, layanan, identitas kiriman](img/rjk-15-terkirim.jpg)

Kartu di EMR berubah menjadi **Terkirim** beserta kedua nomornya; tombolnya menjadi **Lihat Rujukan**.

![Kartu jalur BPJS setelah terkirim](img/rjk-16-kartu-terkirim.jpg)

---

## 5. Jalur SATUSEHAT — rujuk ke IGD / rawat inap RS lain (5 langkah)

![Panel jalur SATUSEHAT: penanda langkah 1–5 di atas form](img/rjk-12-fhir-atas.jpg)

```
1 Diagnosa & Kriteria ─► 2 Pilih Kandidat ─► 3 Kirim Tugas Rujukan ─► 4 Persetujuan RS tujuan ─► 5 Kirim Rujukan
                                              (menanyakan kesediaan)   (Diterima / Ditolak)      (nomor rujukan terbit)
```

### Langkah 1 & 2 — Kriteria dan kandidat (kolom kiri)

![Tujuan IGD/Rawat Inap, diagnosa, kriteria dari SATUSEHAT (kiri) dan isian tugas rujukan (kanan)](img/rjk-13-fhir-langkah.jpg)

1. **Kebutuhan pasien di RS tujuan**: pilih **IGD (gawat darurat)** atau **Rawat Inap** dulu — pilihan ini
   menentukan pertanyaan kriteria.
2. **Cari Diagnosa Rujukan (ICD-10)**.
3. Tekan **📋 Ambil Kriteria dari SATUSEHAT** → muncul *✓ Kriteria diterima dari SATUSEHAT*.
   - **Rawat Inap**: pilih **tepat satu** — Terapi · Tindakan Medis (ICD-9-CM) · Upaya Diagnosis.
   - **IGD**: jawab pertanyaan **gawat darurat** (minimal satu).
4. **Kelompok Layanan** * (wajib untuk rawat inap): terpilih otomatis dari saran BPJS untuk diagnosa itu
   (*"sesuai diagnosa"*); **Muat Ulang Saran dari BPJS** bila perlu.
5. **Jejaring Wilayah Rujukan** → **🔍 Cari Kandidat Faskes**. Jawaban server tidak selalu seketika — tekan
   **🔄 Cek Hasil Kandidat** bila daftar belum muncul.
6. Geser **Pilih** pada **satu** RS. Untuk rawat inap, daftar juga menampilkan **tempat tidur kosong** per kelas
   (VIP, Kelas I–III, ICU, NICU, isolasi …).

![Kandidat RS dengan jarak, waktu tempuh, strata, dan tempat tidur kosong](img/rjk-14-fhir-kandidat.jpg)

### Langkah 3 — Kirim Tugas Rujukan (kolom kanan)

| Isian | Catatan |
|---|---|
| **Kode Layanan** | Layanan yang diminta di RS tujuan (mis. *L01 Pelayanan Medik Umum*, *L03 Gawat Darurat*) |
| **Tgl. Rencana Kunjungan di RS Tujuan** | Kapan pasien direncanakan dilayani |
| **Jenis Tenaga Kesehatan Pelaksana** | Opsional |
| **Deskripsi Rencana Rujukan** | Kebutuhan pasien, dibaca RS tujuan |

Tekan **Kirim Tugas Rujukan**. Ini **menanyakan kesediaan** RS tujuan — **belum merujuk** dan belum ada nomor.

### Langkah 4 — Tunggu persetujuan RS tujuan

Jawaban RS tujuan bisa datang beberapa menit sampai berjam-jam. Pantau di **Rujukan → Pemantauan Rujukan
Keluar** ([§6](#6-pemantauan-rujukan-keluar)) atau di panel pasien (**Cek Status**):
**Diterima**, **Ditolak**, atau belum dijawab.

> ⏱️ Bila belum dijawab ±15 menit, pertimbangkan RS kandidat lain. **Jangan** mengirim tugas ke beberapa RS
> sekaligus — satu rujukan = satu RS.

### Langkah 5 — Kirim Rujukan

Setelah **Diterima**, kembali ke panel pasien dan tekan **Kirim Rujukan**. Baru di sini rujukan resmi terbit
dengan **Nomor Rujukan SATUSEHAT** (Nomor Rujukan Nasional), tersimpan otomatis dan tampil di panel.

> 🛑 **Disetujui ≠ rujukan sah.** Persetujuan hanya kesediaan menerima; tanpa langkah 5 pasien belum resmi
> dirujuk dan surat rujukan belum bisa dicetak.

Bila **Ditolak**: pilih kandidat lain lalu kirim tugas rujukan baru.

---

## 6. Pemantauan Rujukan Keluar

Menu **Rujukan → Pemantauan Rujukan Keluar**: semua rujukan yang RS kita kirim, tanpa perlu membuka EMR
pasien satu per satu.

![Tab Ranap & Gawat Darurat: rekap Menunggu/Disetujui/Ditolak/Dibatalkan per rujukan](img/rjk-01-keluar-fhir.jpg)

**Tab Ranap & Gawat Darurat (SATUSEHAT)** — dibaca langsung dari SATUSEHAT:

| Elemen | Fungsi |
|---|---|
| Rekap atas | Jumlah **Menunggu · Disetujui · Ditolak · Dibatalkan** |
| Cari / **Layanan Diminta** / **Status** | Menyaring daftar |
| **Muat ulang tiap 60 detik** | Nyalakan saat menunggu jawaban |
| 👁 **Lihat Detail** | Rincian permintaan & jawaban RS tujuan (hanya membaca, tidak mengirim apa pun) |
| **Cek di SATUSEHAT** | Memeriksa satu rujukan langsung ke SATUSEHAT — dipakai saat RS tujuan bilang *"rujukan tidak tampil di tempat kami"* |

![Detail rujukan yang disetujui — pengingat bahwa rujukan belum selesai sebelum Kirim Rujukan](img/rjk-02-keluar-detail.jpg)

**Tab Rawat Jalan (BPJS)** — rujukan poli dari DB SIRUS. Isi rentang **Kunjungan Dari – Sampai** lalu
**Tampilkan**. Tab ini tidak punya kolom status (rujukan poli terbit seketika); yang ditampilkan nomor
rujukan BPJS & SATUSEHAT.

![Tab Rawat Jalan (BPJS) — pilih rentang tanggal lalu Tampilkan](img/rjk-03-keluar-rj.jpg)

---

## 7. Cetak Surat Pengantar Rujukan

Di panel yang sudah **Terkirim**, tekan **Cetak Surat Rujukan**. Surat hanya bisa dicetak setelah **nomor
rujukan SATUSEHAT terbit**; sebelum itu muncul *"Rujukan belum terkirim — surat pengantar baru bisa dicetak
setelah nomor Rujukan SATUSEHAT terbit."*

| Jalur | Bentuk surat |
|---|---|
| **BPJS** (ke poli) | Surat Pengantar Rujukan FKRTL dengan **No. Rujukan BPJS** + **QR** untuk dipindai RS tujuan |
| **SATUSEHAT** (IGD/ranap) | Format Kepmenkes: nomor rujukan (SSR), faskes perujuk & penerima, data pasien, diagnosa, terapi |

Halaman kedua berisi **resume klinis**.

![Surat pengantar jalur BPJS](img/rjk-17-surat-bpjs.jpg)

![Surat pengantar jalur SATUSEHAT (format Kepmenkes)](img/rjk-18-surat-fhir.jpg)

---

## 8. Membatalkan rujukan

Di panel yang sudah terkirim, tekan **Batalkan Rujukan** → konfirmasi *"Rujukan ini dibatalkan/dihapus di BPJS
& SATUSEHAT. Lanjutkan?"* → **Ya, Batalkan**. Pembatalan menghapus di **kedua** sistem; setelah itu kunjungan
boleh dirujuk ulang (juga lewat jalur yang lain).

> ⚠️ Batalkan hanya bila memang salah kirim atau pasien batal dirujuk — RS tujuan mungkin sudah melihat
> rujukannya.

---

## 9. Sisi RS TUJUAN — Persetujuan Rujukan Masuk

Bila **RS lain merujuk pasien ke kita** (IGD atau rawat inap), permintaannya masuk ke menu
**Rujukan → Persetujuan Rujukan Masuk**. Rujukan **poli** dari RS lain tidak lewat sini — pasien datang membawa
rujukan BPJS dan didaftarkan seperti biasa.

![Kotak Masuk (SATUSEHAT): permintaan rujukan dari RS lain](img/rjk-04-masuk.jpg)

### Tab Kotak Masuk (SATUSEHAT)

1. Cari/saring permintaan (Layanan, Status), atau tekan **Cek Task ID** bila perujuk memberi nomor tugasnya.
2. Klik **Tinjau & Jawab**.
3. Baca data pasien, faskes perujuk, layanan yang diminta, dan keterangan klinis, lalu pilih
   **Setujui Rujukan** atau **Tolak Rujukan**. Keputusan langsung dikirim ke SATUSEHAT dan diterima perujuk.

![Jendela Tinjau & Jawab: Setujui atau Tolak](img/rjk-05-masuk-tinjau.jpg)

> 💡 **"(belum terbuka — menunggu persetujuan)"** itu **wajar**: SATUSEHAT baru membuka nama pasien, layanan,
> dan keterangan klinis **setelah** permintaan dijawab. Bila perlu kepastian sebelum memutuskan, konfirmasi ke
> faskes perujuk lewat jalur komunikasi RS (telepon/SISRUTE).

> ⏱️ Jawab secepatnya — perujuk disarankan pindah ke RS lain bila permintaan tidak dijawab ±15 menit.

### Tab Janji Disetujui

Daftar pasien yang **sudah kita setujui** dan ditunggu kedatangannya (sumber: DB SIRUS). Status **Ditunggu** =
pasien belum tiba/belum didaftarkan. Kosongkan **Bulan Disetujui** untuk melihat semua bulan. **Cek di
SATUSEHAT** menampilkan nomor rujukan resmi bila perujuk sudah menerbitkannya.

![Janji Disetujui: pasien rujukan yang ditunggu](img/rjk-06-masuk-janji.jpg)

### Pasien rujukan tiba → daftarkan dari Daftar UGD

Di **Daftar UGD**, tombol **Rujukan Masuk** (dengan angka jumlah yang ditunggu) membuka daftar janji. Saat
pasiennya tiba, klik **Daftarkan ke UGD** → form **Pendaftaran UGD** terbuka sudah terisi
([Bagian 6](06-pendaftaran-ugd.md)).

![Rujukan Masuk Disetujui di Daftar UGD — Daftarkan ke UGD](img/rjk-07-ugd-rujukan-masuk.jpg)

| Tanda di kolom pasien | Arti |
|---|---|
| **No. RM xxxxxx** | Pasien sudah dikenali di master pasien kita |
| **Cari pasiennya di form** | Belum terpetakan ke No. RM — cari/buat pasiennya di form pendaftaran |

Baris hilang dari daftar begitu pendaftaran kunjungannya tersimpan. Menyetujui rujukan **tidak** membuat
kunjungan apa pun — kunjungan baru ada setelah pasien didaftarkan.

---

## 10. Pesan yang sering muncul

| Pesan / keadaan | Penyebab & penanganan |
|---|---|
| Kotak merah prasyarat (Encounter / IHS pasien / IHS dokter / SEP) | Lengkapi dulu sesuai [§2](#2-sebelum-merujuk--prasyarat) |
| *"… tidak mengandung kriteria"* / kriteria kosong | Diagnosa terlalu umum → pilih kode yang lebih rinci (mis. *E11.9*, bukan *E11*) |
| Kriteria lebih dari satu ditolak | Server hanya menerima **tepat satu** kriteria |
| Daftar kandidat kosong | Tidak ada RS yang cocok — coba kriteria lain atau wilayah lain. Bukan gangguan |
| Kandidat SATUSEHAT belum muncul | Tekan **Cek Hasil Kandidat** beberapa saat kemudian |
| *"Rujukan IGD/Rawat Inap lewat SATUSEHAT sudah dibuat untuk kunjungan ini — batalkan dulu …"* | Satu kunjungan hanya satu rujukan; batalkan yang lama di panel jalur lainnya |
| Disetujui tapi surat tidak bisa dicetak | Langkah 5 **Kirim Rujukan** belum dilakukan |
| RS tujuan: *"rujukan tidak tampil di tempat kami"* | Di Pemantauan Rujukan Keluar tekan **Cek di SATUSEHAT**; bila semuanya cocok, sampaikan Task ID ke IT untuk dilaporkan ke Kemenkes |

---

## Ceklis

- [ ] IHS dokter & pasien terisi; Encounter SATUSEHAT kunjungan sudah terkirim
- [ ] Pasien BPJS yang dirujuk ke poli sudah punya SEP
- [ ] Jalur dipilih menurut **layanan di RS tujuan** (poli → BPJS; IGD/ranap → SATUSEHAT)
- [ ] Diagnosa dipilih serinci mungkin; **tepat satu** kriteria
- [ ] Jalur SATUSEHAT: setelah **Diterima**, **Kirim Rujukan** sampai nomor rujukan terbit
- [ ] Surat pengantar dicetak dan diserahkan ke pasien/keluarga
- [ ] Petugas IGD/admisi memantau **Persetujuan Rujukan Masuk** dan menjawab cepat
- [ ] Pasien rujukan masuk didaftarkan lewat **Daftar UGD → Rujukan Masuk**

Kembali ke awal: [Bagian 0 — Cara Kerja SIRUS](00-cara-kerja-sirus.md).
