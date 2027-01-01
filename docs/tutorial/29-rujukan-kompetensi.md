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
| Tombol **Rujukan Masuk** di Daftar UGD / Daftar Rawat Inap (mendaftarkan pasien rujukan) | Yang berhak **mendaftarkan** di layar itu (Mr, Admin, Supervisor TU) |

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
| **Muat Ulang Kriteria** | Menarik pertanyaan kriteria dari server untuk diagnosa ini | Pakai bila pilihan kriteria belum muncul |
| **Kriteria Rujukan** | Pilih **tepat satu**: Terapi · Tindakan Medis · Upaya Diagnosis | **Tindakan Medis** wajib disertai kode **ICD-9-CM** yang sesuai diagnosa |
| **Kode Spesialis (poli BPJS)** | Terisi otomatis dari poli kunjungan; **Ubah** bila spesialis yang dicari berbeda | Dipakai untuk mencari RS yang punya spesialis itu |

![Pilihan kriteria (tepat satu) dan kode spesialis](img/rjk-11-sisrute-kriteria.jpg)

> ⚠️ Ganti diagnosa = kriteria **diambil ulang** — pertanyaannya berbeda untuk tiap diagnosa.

### Langkah 2 — Kandidat Faskes Tujuan

| Isian | Cara mengisi | Catatan |
|---|---|---|
| **Jejaring Wilayah Rujukan (Kab/Kota)** | Bawaan Tulungagung; **Ubah** untuk wilayah lain | Menentukan jejaring RS yang dicari. Muncul setelah kriteria dimuat |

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
   - **Rawat Inap**: pilih **tepat satu** — Terapi · Tindakan Medis · Upaya Diagnosis.
     **Tindakan Medis** wajib disertai **Cari Tindakan Rujukan (ICD-9-CM)**: ketik kode/nama, lalu pilih dari
     daftar. Mengganti tindakan mengosongkan kandidat — cari kandidat ulang.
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

## 9. Sisi RS TUJUAN — rujukan masuk dari RS lain

Bila **RS lain merujuk pasien ke kita** untuk **IGD** atau **rawat inap**, permintaannya masuk lewat SATUSEHAT.
Rujukan **poli** dari RS lain tidak lewat sini — pasien datang membawa rujukan BPJS dan didaftarkan seperti biasa
([Bagian 1](01-pendaftaran-rawat-jalan.md)).

### 9.1 Gambaran alurnya

```
RS perujuk                      RS kita (tujuan)
──────────                      ────────────────
Kirim Tugas Rujukan ─────────►  ① Kotak Masuk: Tinjau & Jawab → Setujui
                                     (tersimpan sebagai JANJI — belum ada kunjungan)
Kirim Rujukan  ◄── disetujui
(Nomor Rujukan terbit)
Pasien diantar ──────────────►  ② Pasien tiba → daftarkan dari tombol Rujukan Masuk
                                     • layanan IGD        → Daftar UGD
                                     • layanan Rawat Inap → Daftar Rawat Inap
                                ③ Kunjungan dikirim ke SATUSEHAT → otomatis tertaut ke
                                     rujukan resmi RS perujuk
```

| Tahap | Siapa | Di layar mana |
|---|---|---|
| ① Menjawab permintaan | Perawat/dokter IGD, admisi | **Rujukan → Persetujuan Rujukan Masuk** |
| ② Mendaftarkan pasien saat tiba | Petugas pendaftaran UGD / admisi RI | **Daftar UGD** atau **Daftar Rawat Inap** → tombol **Rujukan Masuk** |
| ③ Tautan ke rujukan resmi | Otomatis (saat kunjungan dikirim ke SATUSEHAT) | Kartu **Encounter** di **Kirim Satu Sehat** |

> 🛑 **Menyetujui ≠ mendaftarkan.** Persetujuan hanya janji bahwa kita bersedia menerima. Kunjungan baru ada
> setelah pasien **tiba dan didaftarkan** lewat tombol **Rujukan Masuk**. Jangan mendaftarkan lewat
> **+ Pendaftaran** biasa — kunjungan itu tidak akan tertaut ke rujukan RS perujuk.

### 9.2 Menjawab permintaan — Persetujuan Rujukan Masuk

![Kotak Masuk (SATUSEHAT): permintaan rujukan dari RS lain](img/rjk-04-masuk.jpg)

Tab **Kotak Masuk (SATUSEHAT)**:

1. Cari/saring permintaan (Layanan, Status), atau tekan **Cek Task ID** bila perujuk memberi nomor tugasnya.
2. Klik **Tinjau & Jawab**.
3. Baca data pasien, faskes perujuk, layanan yang diminta, dan keterangan klinis, lalu pilih
   **Setujui Rujukan** atau **Tolak Rujukan**. Keputusan langsung dikirim ke SATUSEHAT dan diterima perujuk.

![Jendela Tinjau & Jawab: Setujui atau Tolak](img/rjk-05-masuk-tinjau.jpg)

> 💡 **"(belum terbuka — menunggu persetujuan)"** itu **wajar**: SATUSEHAT baru membuka nama pasien, layanan,
> dan keterangan klinis **setelah** permintaan dijawab. Bila perlu kepastian sebelum memutuskan, konfirmasi ke
> faskes perujuk lewat jalur komunikasi RS (telepon/SISRUTE).

> ⏱️ Jawab secepatnya — perujuk disarankan pindah ke RS lain bila permintaan tidak dijawab ±15 menit.

Tab **Janji Disetujui** — pasien yang **sudah kita setujui** dan ditunggu kedatangannya. Status **Ditunggu** =
pasien belum tiba/belum didaftarkan. Kosongkan **Bulan Disetujui** untuk melihat semua bulan. **Cek di
SATUSEHAT** menampilkan nomor rujukan resmi bila perujuk sudah menerbitkannya.

![Janji Disetujui: pasien rujukan yang ditunggu](img/rjk-06-masuk-janji.jpg)

### 9.3 Pasien tiba — daftarkan lewat pintu yang sesuai layanan

Pintunya ditentukan **layanan yang diminta RS perujuk**, bukan pilihan petugas:

| Layanan yang diminta | Pintu pendaftaran | Tombol |
|---|---|---|
| **Gawat Darurat (IGD)** | **Unit Gawat Darurat → Daftar UGD** | **Rujukan Masuk** → **Daftarkan ke UGD** |
| **Rawat Inap** | **Rawat Inap → Daftar Rawat Inap** | **Rujukan Masuk** → **Daftarkan ke Rawat Inap** |

Angka di tombol **Rujukan Masuk** = jumlah janji yang ditunggu **untuk pintu itu saja**. Janji rawat inap tidak
muncul di Daftar UGD, dan sebaliknya.

![Rujukan Masuk Disetujui di Daftar UGD — Daftarkan ke UGD](img/rjk-07-ugd-rujukan-masuk.jpg)

Langkahnya sama di kedua pintu:

1. Klik **Rujukan Masuk** → jendela **Rujukan Masuk Disetujui** berisi janji yang ditunggu.
2. Cocokkan pasien yang datang, lalu klik **Daftarkan ke UGD** / **Daftarkan ke Rawat Inap**.
3. Form pendaftaran terbuka **sudah terisi**, dengan kotak biru *"Pendaftaran dari rujukan masuk …"* berisi
   nama RS perujuk, layanan, dan nomor permintaannya.
4. Lengkapi yang belum terisi lalu **Simpan**:
   - **UGD**: dokter jaga & jenis klaim ([Bagian 6](06-pendaftaran-ugd.md)).
   - **Rawat Inap**: **kamar/bed**, DPJP, dan jenis klaim ([Bagian 8](08-admisi-rawat-inap.md)). **Cara Masuk**
     otomatis **RUMAH SAKIT LAIN**.
5. Janji hilang dari daftar tunggu begitu kunjungannya tersimpan.

| Tanda di kolom pasien | Arti |
|---|---|
| **No. RM xxxxxx** | Pasien sudah dikenali di Master Pasien kita — form langsung terisi pasien itu |
| **Cari pasiennya di form** | Belum terpetakan ke No. RM — cari pasiennya di form (atau buat lewat **Master Pasien**). Setelah disimpan, IHS-nya ikut dicatat sehingga rujukan berikutnya langsung dikenali |

> ⚠️ Periksa nama & tanggal lahir di form sebelum Simpan. Bila ternyata **bukan** orang yang dimaksud, ganti lewat
> **Ganti / Cari Pasien** — jangan menyimpan kunjungan atas nama pasien yang salah.

### 9.4 Tautan ke rujukan resmi (basedOn) — otomatis

SATUSEHAT mewajibkan kunjungan pasien rujukan **menunjuk ke rujukan resmi** RS perujuk. SIRUS melakukannya sendiri
saat kartu **Encounter** dikirim (menu titik-3 → **Kirim Satu Sehat**, atau terkirim otomatis dari EMR). Petugas tidak
perlu mengetik nomor rujukan apa pun.

| Kunjungan | Ditautkan ke |
|---|---|
| UGD dari rujukan masuk | Rujukan resmi RS perujuk |
| Rawat inap langsung dari rujukan masuk | Rujukan resmi RS perujuk |
| Rawat inap hasil **transfer dari UGD kita** | Rujukan **internal** UGD → rawat inap (bukan rujukan RS perujuk — itu sudah melekat di kunjungan UGD-nya) |

**Kasus khusus: pasien datang sebelum nomor rujukan terbit.** Kadang pasien gawat diantar lebih dulu, dan RS
perujuk baru menerbitkan rujukannya belakangan. Encounter tetap terkirim (pelayanan tidak menunggu), dengan:

- toast kuning *"… rujukan resmi belum bisa dipungut … Encounter dikirim TANPA basedOn"*;
- kartu **Encounter** berlencana **Perlu update**, tombol oranye **Tautkan Rujukan**, dan catatan *"Rujukan resmi RS
  perujuk belum tertaut (basedOn) — kirim ulang setelah nomor rujukannya terbit."*

Yang perlu dilakukan:

1. Hubungi RS perujuk agar menerbitkan rujukannya (langkah **Kirim Rujukan** di sisi mereka).
2. Setelah terbit, buka **Kirim Satu Sehat** pasien itu dan klik **Tautkan Rujukan**. Berhasil = toast hijau
   *"rujukan resmi … ditautkan ke Encounter"* dan kartu kembali normal.
3. Lupa menekan? **Finish Encounter** (saat pasien pulang/dipindah) mencari rujukan resminya sekali lagi dan
   menautkannya bila sudah terbit.

> 💡 Menekan **Tautkan Rujukan** saat rujukan belum terbit aman — hanya mencari, kunjungan tidak diubah, dan
> kartu tetap kuning.

### 9.5 Pasien rujukan batal

| Keadaan | Yang terjadi |
|---|---|
| Pasien **tidak jadi datang** | Janji tetap di daftar tunggu. Kabari RS perujuk agar mereka membatalkan tugas/rujukannya |
| Kunjungan sudah didaftarkan lalu **dibatalkan** (Batal Task 99, khusus Admin) | Encounter SATUSEHAT ikut dibatalkan. Janji **tidak** otomatis kembali ke daftar tunggu — bila pasien ternyata datang lagi, hubungi IT |
| **Batal Transfer** UGD → rawat inap di kasir UGD | Kunjungan rawat inap tujuan ikut dibatalkan untuk SATUSEHAT (Task 99) dan rujukan internalnya dicabut. Rujukan RS perujuk di kunjungan UGD **tidak** terpengaruh |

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
| Janji rawat inap tidak ada di **Rujukan Masuk** Daftar UGD | Memang benar — janji rawat inap ada di **Daftar Rawat Inap → Rujukan Masuk** |
| Kartu Encounter kuning **Perlu update · Tautkan Rujukan** | Pasien datang sebelum rujukan resmi terbit — lihat [§9.4](#94-tautan-ke-rujukan-resmi-basedon--otomatis) |
| *"Kamar belum punya Location UUID …"* saat kirim Encounter rawat inap | Kamar belum didaftarkan sebagai Location SATUSEHAT — **Master Kamar** → buka kamarnya → **Daftarkan ke SATUSEHAT** ([Bagian 15](15-master-kamar.md)) |

---

## Ceklis

- [ ] IHS dokter & pasien terisi; Encounter SATUSEHAT kunjungan sudah terkirim
- [ ] Pasien BPJS yang dirujuk ke poli sudah punya SEP
- [ ] Jalur dipilih menurut **layanan di RS tujuan** (poli → BPJS; IGD/ranap → SATUSEHAT)
- [ ] Diagnosa dipilih serinci mungkin; **tepat satu** kriteria
- [ ] Jalur SATUSEHAT: setelah **Diterima**, **Kirim Rujukan** sampai nomor rujukan terbit
- [ ] Surat pengantar dicetak dan diserahkan ke pasien/keluarga
- [ ] Petugas IGD/admisi memantau **Persetujuan Rujukan Masuk** dan menjawab cepat
- [ ] Pasien rujukan masuk didaftarkan lewat tombol **Rujukan Masuk** — **Daftar UGD** untuk IGD, **Daftar Rawat
      Inap** untuk rawat inap (bukan + Pendaftaran biasa)
- [ ] Kartu Encounter pasien rujukan tidak tersisa kuning **Tautkan Rujukan** setelah rujukan resminya terbit

Kembali ke awal: [Bagian 0 — Cara Kerja SIRUS](00-cara-kerja-sirus.md).
