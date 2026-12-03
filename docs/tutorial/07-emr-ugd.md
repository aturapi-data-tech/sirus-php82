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
| **Modul Dokumen** | Surat & formulir bertanda tangan (bagian 9) |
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
| Tab bawah | **Penilaian** · **Observasi Lanjutan** ★ · **Pemberian Obat & Cairan** ★ · **CPPT** · **SBAR** |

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

Tab di bagian Anamnesa: **Pengkajian** · **Keluhan & Riwayat** · **Rekonsiliasi Obat** ·
**Psikologis & Mental** · **Screening Batuk**.

![Tab Pengkajian dengan Tingkat Kegawatan](img/ugd-11-pengkajian-triase.jpg)

| Isian (tab **Pengkajian**) | Isi | Maksudnya |
|---|---|---|
| **Status Medik** | Emergency/Non Emergency, Trauma/Non Trauma | Penggolongan kasus |
| **Cara Masuk IGD** | Sendiri · Rujuk · Kasus Polisi | **Wajib** |
| **Tingkat Kegawatan (Triage)** | P1 · P2 · P3 · P0 | **Wajib**. Inilah label triase di Daftar UGD |
| **Sarana Transportasi** | Cara pasien tiba | |
| **Ttd Perawat** (Perawat Penerima) | TTD-E | Mengisi **Waktu Datang** otomatis bila masih kosong |

**Keluhan Utama** (tab Keluhan & Riwayat) juga **wajib**.

> 💡 **Waktu Datang** penting: dipakai untuk menghitung waktu tanggap UGD dan dikirim ke SATUSEHAT. Jangan
> dibiarkan kosong. Dokter juga tidak bisa TTD-E sebelum waktu ini terisi (bagian 8).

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

Tab **Penilaian** di bawah layar: **Nyeri** · **Risiko Jatuh** · **Risiko Bunuh Diri** · **Dekubitus** ·
**Gizi** · **Diagnosa Keperawatan**. Isi sesuai kondisi pasien; asuhan keperawatan ada di sub-tab
Diagnosa Keperawatan.

---

## 6. ★ Observasi Lanjutan & skor EWS (perawat)

Tab **Observasi Lanjutan** dipakai untuk **tanda vital berkala** selama pasien di UGD.

![Observasi Lanjutan — skor EWS dipilih otomatis sesuai umur](img/ugd-12-observasi-ews.jpg)

| Langkah | Isi | Maksudnya |
|---|---|---|
| **Waktu Pemeriksaan** | Jam pengukuran | Wajib |
| Baris tanda vital | Sistolik, diastolik, nadi, nafas, suhu, SpO₂, GCS, GDA, alat O₂, cairan & tetesan | |
| Baris **Skor EWS** | Pilih varian bila perlu, isi parameter tambahan yang diminta | Varian dipilih otomatis dari umur (neonatus / anak / dewasa). Pasien obstetri: pilih **MEOWS** sendiri |
| Simpan | Toast menyebut total skor, kategori, dan frekuensi pantau | Toast berwarna peringatan bila ada parameter merah atau skor tinggi |

Tabel riwayat menampilkan kolom **EWS / Pantau Ulang**: badge warna, kategori, **Respon klinis**
(siapa yang harus dihubungi), dan jam pantau ulang berikutnya.

> 💡 Skor dihitung **sekali saat simpan** dan ikut tersimpan. Jadi rekam medis tidak berubah walau ambang
> skor di master diubah kemudian.

> ⚠️ Bila baris Skor EWS tidak muncul sama sekali, master EWS belum dipasang di server. Tanda vital tetap
> bisa disimpan — laporkan ke admin.

---

## 7. ★ Pemberian Obat & Cairan

Tab **Pemberian Obat & Cairan** mencatat obat/infus yang **diberikan langsung** saat tindakan:
**Nama Obat / Jenis Cairan**, Jumlah, Dosis, Rute, **Waktu Pemberian**, Keterangan → **Tambah**.
Tombol salin (**Salin ke form**) memudahkan mencatat pemberian ulang.

> ⚠️ Tab ini adalah **catatan klinis** (siapa memberi apa, kapan, lewat rute apa). Ia **tidak** membuat
> tagihan obat. Tagihan obat tetap lewat **Administrasi → Obat** atau resep yang dilayani apotek.

---

## 8. Diagnosa, terapi & e-resep (dokter)

| Bagian | Isi |
|---|---|
| **Diagnosis (ICD-10)** | **Cari Diagnosis** → pilih. Prosedur di **Procedure (ICD-9-CM)** |
| **Terapi** (Plan) | Ringkasan terapi; terisi dari e-resep |
| **E-Resep** | Tombol di kaki EMR → modal **E-Resep UGD**, tab **Non Racikan** / **Racikan**. Centang **CITO** bila apotek harus mendahulukan. **Simpan** |

Resep diteruskan ke Apotek UGD — dibahas di tutorial berikutnya.

---

## 9. ★ Tindak lanjut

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

## 10. Modul Dokumen & tanda tangan

Tombol **Modul Dokumen** membuka kumpulan formulir UGD, antara lain: **Surat Keterangan**,
**Permintaan Rawat Inap**, **Form Transfer UGD → RI**, **General Consent**, **Inform Consent**,
**Form Penjaminan & Orientasi Kamar**, **Penundaan Pelayanan**, **Penolakan Obat**,
**Penolakan Resusitasi (DNR)**, **Pulang APS**, **Second Opinion**, **Pelayanan Bedah**,
**VK / Kebidanan**, **Pelaporan ESO**, **Akhir Hayat**, **Berkas Scan Luar**, **Surat Kematian**.
Tab yang sudah berisi diberi tanda ✓ atau jumlah entri.

Polanya sama dengan rawat jalan: isi → TTD pasien/keluarga → TTD petugas → dokumen **terkunci** dan bisa
dicetak. Membuka kunci hanya oleh petugas yang diberi hak **Buka Kunci**, dan tercatat di log.

> 💡 **Form Transfer UGD → RI** diisi **dua tahap**: perawat UGD (pengirim) mengisi ringkasan, leveling
> dokter, tujuan ruang, kondisi saat dikirim, alat terpasang, lalu **TTD Pengirim**. Setelah pasien sampai,
> perawat ruangan (penerima) mengisi **Kondisi Saat Diterima** & rencana perawatan, lalu **TTD Penerima**.
> Setelah dua TTD lengkap, form terkunci permanen sebagai bukti serah-terima.

---

## 11. TTD-E dokter & penguncian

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

## 12. Ringkas — urutan kerja di UGD

```
 Perawat                                   Dokter
 ───────────────────────────────           ──────────────────────────────
 1. Screening → TTD-E Petugas
 2. Pengkajian: Tingkat Kegawatan,
    Cara Masuk, Keluhan → Ttd Perawat
 3. Tanda vital (Pemeriksaan › Umum)       4. Pemeriksaan fisik, order lab/rad
 5. Observasi Lanjutan berkala (EWS)       6. Diagnosa ICD-10, E-Resep
 7. Pemberian Obat & Cairan                8. Tindak Lanjut + Kondisi Saat Keluar
                                           9. TTD Dokter  → status Selesai
                         │
          MRS ───────────┴──► Transfer ke RI + Form Transfer UGD → RI (Bagian 12)
```

Apotek UGD dan Kasir UGD dibahas di tutorial berikutnya.
Berikutnya: [Bagian 8 — Admisi Rawat Inap](08-admisi-rawat-inap.md) · [Bagian 12 — Transfer Antar Unit](12-transfer-antar-unit.md).
