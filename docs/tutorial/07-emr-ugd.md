# Tutorial SIRUS — Bagian 7: EMR UGD

> Untuk **perawat dan dokter UGD**. Bagian ini membahas pengisian Rekam Medis Elektronik (EMR) pasien
> gawat darurat: screening & triase, anamnesa, pemeriksaan, observasi berkala (dengan skor EWS), obat &
> cairan yang diberikan, diagnosa, e-resep, tindak lanjut, dokumen bertanda tangan, dan TTD-E dokter.
>
> Sebelumnya: [Bagian 6 — Pendaftaran UGD & Triase](06-pendaftaran-ugd.md). Pola EMR UGD mirip EMR rawat
> jalan — bila sudah membaca [Bagian 2](02-emr-rj-perawat.md) dan [Bagian 3](03-emr-rj-dokter.md), fokuslah
> pada bagian yang **khas UGD** (ditandai ★).

---

## 1. Membuka EMR UGD

Menu: **Unit Gawat Darurat → Pelayanan UGD**. Daftar terbuka dengan status **Proses Dilayani**
(pasien yang EMR-nya belum ditandatangani dokter). Pilih **Selesai** untuk melihat yang sudah selesai.

Pada baris pasien klik **•••**:

| Tombol | Fungsinya |
|---|---|
| **Rekam Medis** | Membuka EMR UGD (dan tab Coding SATUSEHAT) |
| **Modul Dokumen** | Surat & formulir bertanda tangan (§11) |
| **Rekonsiliasi Obat** | Daftar obat yang dibawa/dipakai pasien sebelum datang |
| **Administrasi** | Tarif & biaya pasien |
| **Transfer ke RI** | Memindahkan pasien ke Rawat Inap — hanya saat status **Antrian** ([Bagian 12](12-transfer-antar-unit.md)) |
| **Coding SATUSEHAT** | Kode SNOMED sesudah pelayanan |

Di toolbar atas ada juga tombol **Cek Peserta BPJS** untuk memastikan kartu pasien aktif.

![Layar EMR UGD utuh](img/ugd-10-emr-utuh.jpg)

Susunan layar EMR UGD (format SOAP):

| Bagian layar | Isi |
|---|---|
| Kiri atas **Subjective — Anamnesa** | Pengkajian perawat (triase), keluhan & riwayat, rekonsiliasi obat, psikologis, screening batuk |
| Kanan atas **Objective — Pemeriksaan** | Tanda vital, fisik, anatomi, order penunjang, upload hasil |
| Bawah **Assessment — Diagnosis** | ICD-10 dan prosedur ICD-9-CM |
| Bawah **Plan — Perencanaan** | Terapi, TTD-E dokter, tindak lanjut, discharge planning |
| Kanan bawah **Rekam Medis** | Riwayat kunjungan pasien sebelumnya |
| Tab bawah | **Penilaian** · **Observasi Lanjutan** ★ · **Pemberian Obat, Cairan & Darah** ★ · **Pengeluaran Cairan** · **CPPT** · **SBAR** · **Monitoring Harian** |

Tombol di kaki layar: **Screening** ★, **i-Care** (hanya bila SEP sudah terbit), **Administrasi**,
**Modul Dokumen**, **Log Aktivitas** (manajer), **E-Resep**, **Cetak E-Resep**, **Rekam Medis Nasional**,
lalu **Tutup** dan **Simpan**.

> 💡 **Simpan** di kaki layar menyimpan seluruh isian SOAP. Tombol **E-Resep** juga menyimpan dulu
> anamnesa, pemeriksaan, diagnosa, dan perencanaan sebelum membuka resep, jadi isian tidak hilang.

---

## 2. ★ Screening & saran triase (perawat)

Klik **Screening** di kaki EMR. Form **Screening UGD**:

| Bagian | Isi | Maksudnya |
|---|---|---|
| **Screening Awal** | Keluhan Utama, Nyeri Dada (dan tingkatnya), Prioritas Pelayanan, Pernafasan, Kesadaran, Nadi | Semua wajib |
| **Penilaian Henti Jantung-Nafas (P0)** | Tanda kematian pasti, tindakan resusitasi, dinyatakan meninggal, waktu & dokter yang menyatakan | Muncul bila ada tanda henti jantung-nafas |
| **Indikator Triage** | Kotak P1 / P2 / P3 / P0 yang menyala | **Saran** dari isian di atas |
| **Tanda Tangan Petugas** | **TTD-E Petugas** | Setelah TTD, screening terkunci |

> ⚠️ Selama pasien henti jantung-nafas belum dinyatakan meninggal oleh dokter, saran tetap
> **P1 (resusitasi)**. P0 hanya muncul setelah "Dinyatakan Meninggal" diisi — karena menyatakan kematian
> adalah keputusan dokter, bukan hasil hitungan.

Salah isi setelah TTD? Petugas berhak klik **Buka Kunci Screening**, koreksi, lalu TTD ulang.

---

## 3. Anamnesa — Pengkajian perawat & triase (perawat)

Tab di bagian Anamnesa: **Pengkajian** (termasuk keluhan utama & riwayat) · **Rekonsiliasi Obat** ·
**Psikologis & Mental** · **Screening Batuk**.

![Tab Pengkajian dengan Tingkat Kegawatan](img/ugd-11-pengkajian-triase.jpg)

| Isian (tab **Pengkajian**) | Isi | Maksudnya |
|---|---|---|
| **Status Medik** | Emergency/Non Emergency, Trauma/Non Trauma | Penggolongan kasus |
| **Cara Masuk IGD** | Sendiri · Rujuk · Kasus Polisi | **Wajib** |
| **Tingkat Kegawatan (Triage)** | P1 · P2 · P3 · P0 | **Wajib**. Inilah label triase di Daftar UGD |
| **Sarana Transportasi** | Cara pasien tiba | |
| **Ttd Perawat** (Perawat Penerima) | TTD-E | Mengisi **Waktu Datang** otomatis bila masih kosong |

**Keluhan Utama** (di tab Pengkajian) juga **wajib**.

> 💡 **Waktu Datang** penting: dipakai untuk menghitung waktu tanggap UGD dan dikirim ke SATUSEHAT. Jangan
> dibiarkan kosong. Dokter juga tidak bisa TTD-E sebelum waktu ini terisi (§12).

### Psikologis & Mental

![Tab Psikologis & Mental di Anamnesa UGD](img/ugd-psikologis-mental.jpg)

| Bagian | Isian |
|---|---|
| **Status Psikologis** | Sakelar, boleh lebih dari satu: **Tidak Ada Kelainan**, **Marah**, **Cemas**, **Takut**, **Sedih**, **Risiko Bunuh Diri**; plus **Lainnya** (teks) |
| **Status Mental** | Pilih satu: **Sadar dan Orientasi Baik**, **Ada Masalah Perilaku**, **Perilaku Kekerasan yang dialami sebelumnya**; plus **Lainnya** (teks) |

Tersimpan bersama tombol **Simpan** Anamnesa (*Anamnesa berhasil disimpan.*). Status psikologis yang dicentang
ikut terkirim ke SATUSEHAT ([Bagian 36](36-kirim-satusehat.md)).

> ⚠️ Menyalakan **Risiko Bunuh Diri** di sini **tidak** otomatis membuka penilaian risiko. Lanjutkan dengan
> penilaian **C-SSRS** di tab **Penilaian** (§5).

### Rekonsiliasi Obat (obat yang dibawa / diminum sebelum datang)

Tab **Rekonsiliasi Obat** mencatat obat yang **sedang atau terakhir dipakai pasien sebelum masuk UGD** — supaya
dokter tahu apa yang sudah diminum, dan obat itu tidak tertinggal saat pasien dirawat atau pulang.

> 🛑 Tab ini baru bisa diisi setelah **Cara Masuk IGD**, **Tingkat Kegawatan**, dan **Keluhan Utama** di tab
> Pengkajian terisi. Bila belum: *"Lengkapi tab Pengkajian dulu — … masih kosong."*

| Isian | Cara mengisi |
|---|---|
| **Nama Obat** * | Ketik — pilih dari daftar master obat, atau ketik bebas bila tidak ada (obat dari luar) |
| **Dosis** * | Mis. *1x1 tab*, *2 puff bila sesak* |
| **Rute** * | Oral · Sublingual · IV · IM · SC · Inhalasi · Topikal · Rektal · Tetes Mata · Tetes Telinga · Lainnya |
| **Dibawa Saat Ranap** | **Ya** bila obatnya ikut dibawa ke ruangan (bila pasien dirawat) |
| **Digunakan Saat Ranap** | **Ya** bila obat tetap dipakai selama dirawat |
| **Lanjut Saat Pulang** | **Ya** bila obat diteruskan di rumah |

Klik **Tambah** — baris **langsung tersimpan** (tidak perlu tombol Simpan di kaki EMR). Tekan *Enter* di kotak
Rute juga menambah baris. Obat yang sama tidak bisa dimasukkan dua kali.

![Tab Rekonsiliasi Obat — panduan, status apoteker, form entri](img/ugd-30-rekonsiliasi.jpg)

![Pesan bila tab Pengkajian belum lengkap](img/ugd-31-rekonsiliasi-syarat.jpg)

- Isian di tabel bersifat **data saja** — bila keliru, **hapus barisnya** lalu tambahkan ulang.
- Penanda di atas form: **Belum direkonsiliasi Apoteker** / **Sudah direkonsiliasi Apoteker (nama, jam)**. Ceklis
  ini **hanya diubah apoteker** lewat **Pelayanan UGD → ⋯ → Rekonsiliasi Obat**
  ([Bagian 21 §4](21-apotek-ugd-resep-ri.md#4-rekonsiliasi-obat-ugd-obat-bawaan-pasien)); perawat & apoteker
  mengisi daftar yang sama.
- Pasien **tidak** membawa/minum obat apa pun: biarkan daftar kosong — apoteker menyalakan ceklis, tabel lalu
  bertuliskan *"Tidak ada riwayat pemakaian obat."* (sebelum diceklis: *"Belum ada riwayat pemakaian obat."*).

---

## 4. Pemeriksaan & order penunjang

Tab Pemeriksaan: **Umum** (tanda vital, berat/tinggi badan) · **Anatomi** · **Pelayanan Penunjang** ·
**Upload Penunjang**.

| Yang diisi | Siapa | Catatan |
|---|---|---|
| Tanda vital: nadi, nafas, suhu, tekanan darah, SpO₂ | Perawat | Nadi, nafas, suhu, BB, TB, IMT **wajib** sebelum dokter TTD-E |
| Pemeriksaan fisik & anatomi | Dokter | |
| **Pelayanan Penunjang** → Laboratorium · Laboratorium Luar · Radiologi · Kamar Operasi | Dokter | Order lab: [Bagian 4](04-laboratorium.md) · radiologi: [Bagian 5](05-radiologi.md) · operasi: [Bagian 11](11-kamar-operasi.md) |
| **Upload Penunjang** | Perawat | Unggah hasil pemeriksaan dari luar |

> ⚠️ Order lab yang hasilnya belum selesai akan **menahan** pembayaran dan transfer ke Rawat Inap
> (*"Hasil Laborat belum selesai, transfer tidak bisa dilakukan."*). Pastikan lab menyelesaikan hasil
> sebelum pasien pulang atau dipindah.

---

## 5. Penilaian (perawat)

Semua tab di baris bawah EMR bekerja sama: **riwayat tampil di kartu**, tombol hijau **Isi …** di kanan atas membuka
jendela isian, dan **Simpan** menyimpan lalu menutup jendela sehingga baris baru langsung terlihat di kartu.

![Tab Penilaian — riwayat di kartu, tombol Isi di kanan atas](img/ugd-21-nyeri-riwayat.jpg)

Tab **Penilaian** berisi enam sub-tab: **Nyeri** · **Risiko Jatuh** · **Risiko Bunuh Diri** ·
**Dekubitus** · **Gizi** · **Diagnosa Keperawatan**.

Pola semua sub-tab (kecuali Diagnosa Keperawatan) sama. Pilih sub-tabnya, klik **Isi …** (mis. **Isi Nyeri**), lalu:

1. Nyeri, Risiko Jatuh, Risiko Bunuh Diri, Dekubitus: pilih status **Ya** (ada keluhan/risiko) — form lengkap baru
   muncul. Status **Tidak** cukup disimpan begitu saja sebagai catatan "sudah dinilai, tidak ada". (Gizi langsung
   berupa form.)
2. **Tanggal Penilaian** — klik tombol 🕒 untuk jam sekarang.
3. Isi item penilaian — **skor & kategori dihitung otomatis** dan tampil di lencana hijau sebelum disimpan.
4. Klik **Simpan** di kaki jendela isian (bukan tombol Simpan di kaki EMR).

Setiap simpan menambah satu baris di kartu riwayat (tanggal, petugas, skor, kategori). Penilaian
boleh **diulang** kapan saja — mis. setelah intervensi atau saat kondisi berubah; baris lama tidak tertimpa.
Ikon 🗑 menghapus satu baris riwayat.

### Nyeri

| Isian | Keterangan |
|---|---|
| **Status Nyeri** * | Ya / Tidak |
| **Metode Penilaian** * | Pilih skala sesuai pasien. Di bawah kotak tertulis saran otomatis dari umur, mis. *"Umur pasien 34 th — disarankan: NRS / VAS"* |
| Skor / item skala | NRS/VAS/Wong-Baker: satu angka 0–10. FLACC, NIPS, BPS, CPOT, PAINAD: isi **tiap aspek** — skor dijumlah otomatis |
| **Detail Nyeri** | Pencetus, durasi, lokasi, waktu nyeri, sensasi, tingkat kesadaran, tingkat aktivitas |
| **Intervensi & Catatan** | Farmakologi (obat, dosis, rute), non-farmakologi (kompres, relaksasi, …), catatan tambahan |

![Penilaian nyeri NRS — saran skala dari umur, skor 5 = Nyeri Sedang](img/ugd-20-nyeri-form.jpg)

| Skala | Untuk siapa | Arti skor |
|---|---|---|
| **NRS** — Numeric Rating Scale | Dewasa & anak > 8 th, sadar, bisa menyebut angka sendiri | 0 tidak nyeri · 1–3 ringan · 4–6 sedang · 7–10 berat |
| **VAS** — Visual Analogue Scale | Dewasa & anak > 8 th, bisa menunjuk pada garis | sama dengan NRS |
| **Wong-Baker FACES** | Anak 3–8 th (juga dewasa yang sulit dengan angka) | sama dengan NRS |
| **FLACC** | Bayi s/d 3 th / anak yang belum bisa melapor | 0 · 1–3 · 4–6 · 7–10 |
| **NIPS** | Neonatus (s/d 1 bulan) | 0 tidak · 1–3 ringan · 4–5 sedang · 6–7 berat |
| **BPS** | Pasien dengan ventilator / tersedasi | 3–4 ringan · 5–7 sedang · 8–9 berat · 10–12 sangat berat |
| **CPOT** | Pasien intensif (ICU) | 0 · 1–2 ringan · 3–5 sedang · 6–8 berat |
| **PAINAD** | Geriatri dengan demensia lanjut | 0 · 1–3 · 4–6 · 7–10 |

Di samping skor muncul **siapa yang menangani**: tidak/ringan → *dilaksanakan oleh perawat*; sedang → *dokter umum
atau DPJP*; berat → *DPJP atau Tim Nyeri RS*. Untuk skala per-aspek, bila ada aspek yang belum dinilai muncul
peringatan *"Aspek … belum dinilai: …"*.

### Risiko Jatuh

Pilih **Risiko Jatuh: Ya** → **Metode**: **Skala Morse** (dewasa) atau **Humpty Dumpty** (anak). Setiap
pilihan menampilkan skornya, mis. *Ya (Skor: 15)*. Isi juga **Rekomendasi** (tindakan pencegahan).

| Metode | Item | Kategori |
|---|---|---|
| **Skala Morse** | Riwayat jatuh · diagnosis sekunder · alat bantu · terapi IV · gaya berjalan · status mental | < 25 **Rendah** · 25–44 **Sedang** · ≥ 45 **Tinggi** |
| **Humpty Dumpty** | Item anak (umur, jenis kelamin, diagnosis, gangguan kognitif, lingkungan, respons operasi/obat) | < 12 **Rendah** · 12–15 **Sedang** · ≥ 16 **Tinggi** |

![Skala Morse — skor 45 = Tinggi](img/ugd-22-risiko-jatuh.jpg)

![Riwayat penilaian risiko jatuh](img/ugd-23-risiko-jatuh-riwayat.jpg)

Hasil terakhir **Sedang/Tinggi** langsung tampil sebagai penanda merah di **header pasien** EMR — terbaca oleh
semua petugas yang membuka pasien ini:

![Penanda Risiko Jatuh Tinggi di header pasien](img/ugd-29-badge-risiko-jatuh.jpg)

### Risiko Bunuh Diri (C-SSRS)

Skrining memakai **C-SSRS**. Pilih **Risiko Bunuh Diri: Ya** bila ada indikasi untuk dinilai, isi tanggal, lalu
jawab Ya/Tidak:

| Bagian | Isi |
|---|---|
| **A · Ide bunuh diri (1 bulan terakhir)** | 5 pertanyaan bertingkat — dari *berharap tidak bangun lagi* sampai *punya rencana jelas & berniat* |
| **B · Perilaku bunuh diri (sepanjang hidup)** | Pernah mencoba · hampir mencoba (dihentikan orang lain) · memulai lalu berhenti sendiri · persiapan serius |
| **C · Tindak lanjut** | Sakelar **Edukasi & monitoring**, **Safety plan**, **Observasi ketat**, **Konsul DPJP** + catatan klinis singkat |

**Skor** = nomor pertanyaan A tertinggi yang dijawab *Ya*. Kategori: 1–2 **Rendah** · 3–4 atau ada persiapan/
percobaan yang terhenti **Sedang** · 5 atau **pernah mencoba** **Tinggi**. Klik **Panduan: alur deteksi dini,
stratifikasi & catatan penting** di atas form untuk pedoman lengkapnya.

![Skrining C-SSRS — pertanyaan A & B](img/ugd-24-bunuh-diri.jpg)

![Tindak lanjut skrining bunuh diri](img/ugd-25-bunuh-diri-tindak-lanjut.jpg)

Seperti risiko jatuh, hasil terakhir (Rendah/Sedang/Tinggi) tampil sebagai penanda di header pasien.

> ⚠️ Risiko bunuh diri bersifat dinamis — **nilai ulang** bila kondisi klinis berubah.

### Dekubitus (Skala Braden)

**Status Dekubitus: Ya** → tanggal → pilih enam item Braden: **Sensory Perception · Moisture · Activity ·
Mobility · Nutrition · Friction & Shear** (skor 1–4, Friction & Shear 1–3; makin kecil makin buruk).

| Skor total | Kategori risiko |
|---|---|
| ≤ 12 | **Sangat Tinggi** |
| 13–14 | **Tinggi** |
| 15–18 | **Sedang** |
| ≥ 19 | **Rendah** |

![Penilaian dekubitus — Skala Braden](img/ugd-26-dekubitus.jpg)

### Gizi

Isi **Berat Badan** * dan **Tinggi Badan** * — **IMT dihitung otomatis**. **Kebutuhan Gizi** opsional
(mis. *1800 kkal/hari*). Lalu **Skrining Gizi Awal**:

| Item | 0 | 1 | 2 |
|---|---|---|---|
| **Perubahan Berat Badan** | Tidak ada perubahan | Turun 5–10% | Turun > 10% |
| **Asupan Makanan** | Cukup | Kurang | Sangat kurang |
| **Kondisi Penyakit** | Tidak ada | Ringan | Berat |

Total **≥ 2 = Berisiko Malnutrisi** → laporkan ke dokter / ahli gizi; < 2 = Normal.

![Penilaian gizi — IMT otomatis & skrining gizi awal](img/ugd-27-gizi.jpg)

### Diagnosa Keperawatan (Asuhan Keperawatan)

Sub-tab terakhir untuk **asuhan keperawatan** UGD: **Tanggal** → **Pilih Diagnosis Keperawatan** (ketik kode atau
nama, mis. *nyeri akut*) → pilih luaran & intervensi → simpan. Pelaksanaannya dicatat di implementasi & evaluasi,
dan semua tampil di **Riwayat Asuhan Keperawatan**. Langkah rincinya sama dengan rawat inap
([Bagian 9 §5](09-emr-rawat-inap.md#5-penilaian-asuhan-keperawatan-observasi)); buka juga **Panduan Pengisian
Asuhan Keperawatan** di atas form.

![Jendela Isi Diagnosa Keperawatan — diagnosis, luaran, dan intervensi](img/ugd-28-askep.jpg)


---

## 6. ★ Observasi Lanjutan & skor EWS (perawat)

Tab **Observasi Lanjutan** dipakai untuk **tanda vital berkala** selama pasien di UGD. Klik **Isi Observasi**; **Enter**
pindah ke isian berikutnya, dan **Enter** di isian terakhir menyimpan.

![Observasi Lanjutan — skor EWS dipilih otomatis sesuai umur](img/ugd-12-observasi-ews.jpg)

| Langkah | Isi | Maksudnya |
|---|---|---|
| **Waktu Pemeriksaan** | Jam pengukuran | Wajib |
| Baris tanda vital | Sistolik, diastolik, nadi, nafas, suhu, SpO₂, GCS, GDA, alat O₂, cairan & tetesan | |
| Baris **Skor EWS** | Pilih varian bila perlu, isi parameter tambahan yang diminta | Varian dipilih otomatis dari umur (neonatus / anak / dewasa). Pasien obstetri: pilih **MEOWS** sendiri |
| Simpan | Toast menyebut total skor, kategori, dan frekuensi pantau | Toast berwarna peringatan bila ada parameter merah atau skor tinggi |

![Riwayat Observasi Lanjutan di kartu](img/ugd-33-observasi-riwayat.jpg)

Tabel riwayat menampilkan kolom **EWS / Pantau Ulang**: badge warna, kategori, **Respon klinis**
(siapa yang harus dihubungi), dan jam pantau ulang berikutnya.

> 💡 Skor dihitung **sekali saat simpan** dan ikut tersimpan. Jadi rekam medis tidak berubah walau ambang
> skor di master diubah kemudian.

> ⚠️ Bila baris Skor EWS tidak muncul sama sekali, master EWS belum dipasang di server. Tanda vital tetap
> bisa disimpan — laporkan ke admin.

### Monitoring Harian (lembar A3)

Klik **Monitoring Harian**, tab paling kanan di deretan tab bawah. Lembarnya sama dengan Rawat Inap: satu lembar = pukul
**07:00 sampai 06:59 besoknya**. Tanggal yang bisa dipilih hanya dari tanggal masuk sampai tanggal keluar UGD.

- Isinya diambil dari **Observasi Lanjutan**, **Pemberian Obat, Cairan & Darah**, **Pengeluaran Cairan**, dan **Penilaian
  Nyeri**; tidak ada yang diketik di lembar ini.
- Baris bertanda oranye *belum ada isiannya* (cairan masuk dalam cc dan balance) tercetak **kosong** untuk
  ditulis tangan. Tandanya tidak ikut tercetak.
- **Cetak PDF** → kertas **A3 mendatar**. Cara membacanya: [Bagian 40](40-observasi-intensif-monitoring-harian.md).

---

## 7. ★ Pemberian Obat, Cairan & Darah

Tab **Pemberian Obat, Cairan & Darah** mencatat obat/infus yang **diberikan langsung** saat tindakan. Klik **Isi
Pemberian**, pilih **Nama Obat / Jenis Cairan**, lalu **Waktu**, Jumlah, Dosis, Rute, Keterangan. **Enter** pindah ke isian
berikutnya; **Enter** di Keterangan menyimpan.
Tombol salin (**Salin ke form**) memudahkan mencatat pemberian ulang.

**Transfusi darah:** nyalakan **Transfusi Darah**, lalu isi **Jenis Darah**, **Golongan**, **Rhesus**, **Nomor Kantong**,
dan **Volume (cc)**. Satu entri untuk satu kantong.

> ⚠️ Tab ini adalah **catatan klinis** (siapa memberi apa, kapan, lewat rute apa). Ia **tidak** membuat
> tagihan obat. Tagihan obat tetap lewat **Administrasi → Obat** atau resep yang dilayani apotek.

### Pengeluaran Cairan

Tab **Pengeluaran Cairan** → **Isi Pengeluaran** mencatat cairan yang **keluar**: **Waktu**, **Jenis Output** (pilih *Urine*, *Muntah*, *NGT*,
*Drain*, *Feses*, atau ketik jenis lain), **Volume (ml)**, Warna/Karakteristik, Keterangan. Tekan **Enter** di Keterangan
untuk menyimpan. Jumlah dan kumulatifnya dihitung otomatis di **Monitoring Harian**.

---

## 8. CPPT & SBAR

Dua tab di baris bawah EMR untuk catatan **sesudah** pengkajian awal. Keduanya memakai kotak **S · O · A · P**
yang diisi di jendela sendiri (**Isi CPPT** / **Isi SBAR**) dan disimpan dengan **Simpan** di jendela itu — tombol
**Simpan** di kaki EMR **tidak** menyimpan CPPT/SBAR.

| Tab | Kapan dipakai |
|---|---|
| **CPPT** | Catatan perkembangan terintegrasi — ditulis setiap PPA (dokter, perawat, apoteker, gizi, penunjang) tiap kali menilai ulang pasien selama di UGD |
| **SBAR** | Komunikasi antar petugas: **lapor dokter lewat telepon**, minta visit/advis, atau serah terima pasien antar shift |

### CPPT

1. Klik tab **CPPT** → **Isi CPPT**.
2. **Tanggal CPPT** * — klik tombol jam (🕒) untuk mengisi waktu sekarang.
3. Isi **S — Subjective**, **O — Objective**, **A — Assessment**, **P — Plan** (keempatnya wajib, maks. 2.000
   karakter). Untuk akun **dokter**, kotak *A* terisi otomatis dari diagnosa awal bila masih kosong.
4. **Instruksi** (opsional) — perintah untuk PPA lain, mis. *"Perawat: pantau SpO2 tiap 30 menit"*.
   **Review** (opsional) — catatan telaah.
5. Klik **Simpan** → *"CPPT berhasil ditambahkan."* Jendela menutup dan catatan muncul di kartu.

![Jendela Isi CPPT — tanggal, S-O-A-P, instruksi, Simpan](img/ugd-14-cppt-form.jpg)

Entri tersimpan atas **nama & profesi akun** yang login. Menyimpan dua kali dengan isi & jam yang sama
ditolak dengan *"CPPT yang sama sudah tersimpan."*

Kartu **CPPT** punya tab **Semua · Dokter · Perawat · Apoteker · Gizi · Penunjang** (angka =
jumlah entri). Tiap entri punya tombol:

![Riwayat CPPT — tombol Cetak, Edit, Review DPJP, Copy, Hapus](img/ugd-15-cppt-riwayat.jpg)

| Tombol | Siapa | Keterangan |
|---|---|---|
| 🖨 **Cetak** | Admin, perawat, apoteker, gizi, lab, radiologi, casemix, MR, TU, supervisor, manager | PDF satu entri |
| ✏️ **Edit** | **Penulis entri** (atau Admin) | Membuka jendela berisi catatan itu dengan pita *"Mengedit CPPT milik …"*; tombolnya menjadi **Perbarui CPPT**, **Tutup** untuk keluar |
| **Review DPJP** / **Batal Review** | **Dokter UGD** kunjungan ini (atau Admin) | Tanda dokter sudah membaca & menyetujui catatan |
| ⧉ **Copy** | **Profesi yang sama** (Admin: semua) | Menyalin isi ke form sebagai entri baru — praktis untuk catatan berkala |
| 🗑 **Hapus** | Admin, Manager Umum, Manager Medis | Fungsional & supervisor tidak bisa, walau pemilik entri |

![Cetakan CPPT satu entri](img/ugd-18-cetak-cppt.jpg)

### SBAR

Pakai SBAR saat **melapor** ke dokter (terutama lewat telepon) atau saat **serah terima**. Isiannya sama
empat kotak, masing-masing dengan contoh pengisian di dalam kotak:

| Kotak | Isi untuk laporan | Contoh |
|---|---|---|
| **S — Subjective** * | Situasi: keluhan / yang disampaikan pasien atau keluarga | *Pasien kembali mengeluh sesak sejak 15 menit* |
| **O — Objective** * | Latar & data: TTV, fisik, penunjang | *RR 28, SpO2 91% dengan O2 3 lpm* |
| **A — Assessment** * | Penilaian Anda: masalah / kondisi | *Asma eksaserbasi, perburukan* |
| **P — Plan** * | Rekomendasi / permintaan | *Mohon visit dokter jaga cito* |

Klik **Isi SBAR** → isi **Tanggal SBAR** (tombol 🕒) → keempat kotak → **Simpan**.

![Jendela Isi SBAR dengan contoh di tiap kotak](img/ugd-16-sbar-form.jpg)

![Riwayat SBAR](img/ugd-17-sbar-riwayat.jpg)

Tombol di kartu **SBAR** sama dengan CPPT (Cetak, Review DPJP, Edit, Copy, Hapus). Bedanya, hak **hapus**
SBAR bawaannya lebih luas: Admin, Manager Umum, Manager Medis, Supervisor Penunjang, Supervisor TU, MR, Casemix.

> 💡 Advis dokter yang diterima lewat telepon dicatat petugas di **P** SBAR; dokter lalu memberi **Review DPJP**
> sebagai tanda konfirmasi.

![Cetakan SBAR satu entri](img/ugd-19-cetak-sbar.jpg)

### Pesan yang sering muncul

| Pesan | Artinya |
|---|---|
| *"Hanya pemilik entri atau Admin yang dapat mengedit CPPT."* (juga SBAR) | Catatan klinis tanggung jawab penulisnya — tambahkan entri baru, jangan menimpa catatan rekan |
| *"Hanya bisa copy CPPT dari profesi yang sama."* | Perawat tidak bisa menyalin CPPT dokter, dsb. |
| *"Hanya DPJP UGD / Admin yang dapat me-review CPPT."* | Review hanya oleh dokter yang tercatat di kunjungan UGD ini |
| *"Dokter UGD belum ditentukan pada kunjungan ini."* | Isi dokter di pendaftaran UGD dulu ([Bagian 6](06-pendaftaran-ugd.md)) |
| *"Anda tidak berhak menghapus CPPT."* | Minta manager menghapus; atur di **Role Control** bila perlu |
| *"EMR terkunci — data tidak dapat diubah."* | Form dalam mode read-only |

Hak edit/copy/review/hapus/cetak bisa diatur ulang per role di **Role Control** (kelompok EMR UGD).

---

## 9. Diagnosa, terapi & e-resep (dokter)

| Bagian | Isi |
|---|---|
| **Diagnosis (ICD-10)** | **Cari Diagnosis** → pilih. Prosedur di **Procedure (ICD-9-CM)** |
| **Terapi** (Plan) | Ringkasan terapi; terisi dari e-resep |
| **E-Resep** | Tombol di kaki EMR → modal **E-Resep UGD**, tab **Non Racikan** / **Racikan**. Centang **CITO** bila apotek harus mendahulukan. **Simpan** |

Resep diteruskan ke Apotek UGD — dibahas di tutorial berikutnya.

---

## 10. ★ Tindak lanjut

Di bagian **Plan — Perencanaan**, kotak **Tindak Lanjut**:

| Pilihan | Yang terjadi |
|---|---|
| **MRS** | Pasien dirawat inap. Pemindahannya **tidak otomatis** — lakukan **Transfer ke RI** ([Bagian 12](12-transfer-antar-unit.md)) dan isi dokumen **Permintaan Rawat Inap** & **Form Transfer UGD → RI** |
| **Kontrol** | Pasien pulang dengan jadwal kontrol |
| **Rujuk** | Muncul dua kartu **Rujukan Berbasis Kompetensi** (lihat di bawah) |
| **Perawatan Selesai** | Pasien pulang |
| **Meninggal** | Badge **Meninggal di IGD** tampil di daftar; dipakai laporan kematian IGD |
| **Lain-lain** | Isi keterangannya |

Lengkapi juga **Keterangan Tindak Lanjut**, **Kondisi Saat Keluar**, dan **Discharge Planning**
(pelayanan berkelanjutan & alat bantu).

**Rujukan Berbasis Kompetensi**: dua kartu — ke **poli** RS lain lewat BPJS, atau ke **IGD / rawat inap** RS lain
lewat SATUSEHAT. Sistem mencarikan RS yang mampu menangani pasien dari diagnosa & kriteria; langkah lengkapnya di
[Bagian 29 — Rujukan Berbasis Kompetensi](29-rujukan-kompetensi.md).

> 🛑 Rujukan ke poli lewat BPJS menempel pada **SEP** kunjungan ini. Minta pendaftaran membuat SEP dulu
> ([Bagian 6](06-pendaftaran-ugd.md#3-pasien-bpjs-sep-ugd)).

---

## 11. Modul Dokumen & tanda tangan

Tombol **Modul Dokumen** membuka kumpulan formulir UGD. Daftarnya ada di **menu kiri** menurut kelompok:

| Kelompok | Isinya |
|---|---|
| **Sudah Terisi** | Dokumen pasien ini yang sudah berisi, dengan jumlah entrinya (muncul bila ada) |
| **Persetujuan & Penolakan** | General Consent, Inform Consent, Form Penjaminan & Orientasi Kamar, Second Opinion, Penundaan Pelayanan, Penolakan Obat, Penolakan Resusitasi (DNR), Pulang APS |
| **Pelayanan** | Edukasi Terintegrasi, Permintaan Rawat Inap, Form Transfer UGD → RI, Surat Keterangan, Akhir Hayat, Surat Kematian |
| **Darah & Obat** | Reaksi Transfusi, Pelaporan ESO |
| **Pelayanan Bedah** | 8 formulir operasi |
| **VK / Kebidanan** | 12 formulir kebidanan & bayi baru lahir |
| **Berkas** | Berkas Scan Luar |

![Modul Dokumen UGD — menu kiri dan daftar Inform Consent](img/ic-01-tab-inform-consent.jpg)

Klik nama kelompok untuk membukanya (kelompok lain menutup), atau ketik sebagian nama di **Cari dokumen…**.

Polanya sama dengan rawat jalan: isi → TTD pasien/keluarga → TTD petugas → dokumen **terkunci** dan bisa
dicetak. Membuka kunci hanya oleh petugas yang diberi hak **Buka Kunci**, dan tercatat di log.

Rincian tiap formulir (kode RM, penanda tangan, isian wajib) ada di
[Bagian 9 §9](09-emr-rawat-inap.md#9-modul-dokumen).

> 📝 Selama panduan legalitas TTD elektronik pasien belum ada, Inform Consent **tetap ditandatangani basah**: cetak,
> TTD basah, scan, lalu upload ke Berkas Scan Luar. Langkahnya di [Bagian 37](37-inform-consent-ttd-basah.md).

Yang khusus UGD:

| Dokumen | Kode | Catatan |
|---|---|---|
| **Edukasi Terintegrasi** | RM-04.03 | Catatan edukasi pasien/keluarga oleh semua profesi. Bisa lebih dari satu. Sesudah **TTD Petugas & Kunci** terkirim ke SATUSEHAT, satu data per tujuan edukasi |
| **Permintaan Rawat Inap** | RM-08.03 | TTD pasien/keluarga dan **dokter IGD** (Dokter/Admin), urutan bebas; terkunci saat keduanya lengkap. Diagnosis wajib |
| **Form Transfer UGD → RI** | RM-08.01 | Satu per kunjungan, dua tahap Pengirim → Penerima (lihat catatan di bawah). Tidak ada Buka Kunci |
| **Form Penjaminan & Orientasi Kamar** | RM-01.02 | Pembuat pernyataan + saksi keluarga, lalu TTD petugas mengunci |
| **Surat Kematian** | RM-09.04 | Diisi hanya untuk pasien meninggal (menunya selalu tampil, sistem tidak memeriksa statusnya). Ditandatangani dokter, lalu terkunci. Salah isi: **Buka Kunci** (Admin/Manager), lalu koreksi atau hapus |

> 💡 **Form Transfer UGD → RI** diisi **dua tahap**: perawat UGD (pengirim) mengisi ringkasan, leveling
> dokter, tujuan ruang, kondisi saat dikirim, alat terpasang, lalu **TTD Pengirim**. Setelah pasien sampai,
> perawat ruangan (penerima) mengisi **Kondisi Saat Diterima** & rencana perawatan, lalu **TTD Penerima**.
> Setelah dua TTD lengkap, form terkunci permanen sebagai bukti serah-terima.

---

## 12. TTD-E dokter & penguncian

Di bagian Perencanaan, kotak **Dokter Pemeriksa** → tombol **TTD Dokter**. Begitu ditandatangani, kolom
**Selesai Pemeriksaan** terisi dan pasien pindah ke status **Selesai** di Pelayanan UGD.

| Pesan | Sebab | Yang dilakukan |
|---|---|---|
| *"Anda tidak dapat melakukan TTD-E karena data pemeriksaan belum lengkap."* | Nadi, nafas, suhu, BB, TB, IMT, atau Waktu Datang kosong (kolomnya memerah) | Lengkapi, simpan, TTD lagi |
| *"… karena User Role … Bukan Dokter"* | Yang login bukan dokter | TTD dilakukan dokter |
| *"… karena Bukan Pasien …"* | Yang login bukan dokter jaga pasien ini | Dokter jaga yang TTD, atau manajer memakai **TTD atas nama Dokter** (perwakilan) |

Salah TTD? Petugas berhak klik **Buka Kunci TTD-E**. Urutannya dari yang terakhir menandatangani:
**TTD dokter dulu**, baru TTD perawat dan screening bisa dibuka — karena TTD dokter mengesahkan seluruh
rekaman (*"Buka kunci TTD-E Dokter Pemeriksa lebih dulu …"*).

> ⚠️ Saat ini isian klinis EMR UGD **masih bisa disunting** setelah TTD-E dokter (kunci isian sedang
> dimatikan, sama dengan EMR rawat jalan & rawat inap). Yang terkunci adalah stempel tanda tangan,
> screening yang sudah di-TTD, dan dokumen yang sudah final. Perubahan sesudah TTD tetap tercatat di
> **Log Aktivitas**.

---

## 13. Ringkas — urutan kerja di UGD

```
 Perawat                                   Dokter
 ───────────────────────────────           ──────────────────────────────
 1. Screening → TTD-E Petugas
 2. Pengkajian: Tingkat Kegawatan,
    Cara Masuk, Keluhan → Ttd Perawat
 3. Tanda vital (Pemeriksaan › Umum)       4. Pemeriksaan fisik, order lab/rad
 5. Observasi Lanjutan berkala (EWS)       6. Diagnosa ICD-10, E-Resep
 7. Pemberian Obat, Cairan & Darah         8. Tindak Lanjut + Kondisi Saat Keluar
    CPPT / SBAR (lapor dokter)              9. TTD Dokter  → status Selesai
                                              Review DPJP CPPT/SBAR
                         │
          MRS ───────────┴──► Transfer ke RI + Form Transfer UGD → RI (Bagian 12)
```

Apotek UGD dan Kasir UGD dibahas di tutorial berikutnya.
Berikutnya: [Bagian 8 — Admisi Rawat Inap](08-admisi-rawat-inap.md) · [Bagian 12 — Transfer Antar Unit](12-transfer-antar-unit.md).
