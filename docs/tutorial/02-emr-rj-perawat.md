# Tutorial SIRUS — Bagian 2: Pemeriksaan Perawat (EMR Rawat Jalan)

> Untuk **perawat poli**. Bagian ini membahas pekerjaan perawat dari pasien dipanggil sampai siap diperiksa dokter:
> skrining awal, pengkajian, tanda vital, dan penilaian risiko.
>
> Sebelumnya: [Bagian 1 — Pendaftaran Rawat Jalan](01-pendaftaran-rawat-jalan.md).
> Berikutnya: [Bagian 3 — Pemeriksaan Dokter](03-emr-rj-dokter.md).

Urutan kerja perawat:

1. **Masuk poli** — catat jam pasien masuk ruang periksa
2. **Screening** — skrining kegawatan awal
3. **S — Pengkajian**: keluhan utama, riwayat, alergi, lalu **Ttd Perawat**
4. **O — Tanda vital & nutrisi**
5. **N — Penilaian**: nyeri, risiko jatuh, dan penilaian lain bila perlu
6. **Simpan**

> ⚠️ **Akun perawat harus ber-role Perawat** dan punya nama & kode petugas yang benar (diatur admin di
> User Control). Nama itulah yang tercatat sebagai *Perawat Penerima* dan petugas penilai. Isian tanda vital hanya
> bisa diketik oleh akun **Perawat / Admin / Casemix**; dokter melihatnya sebagai tampilan baca.

---

## 1. Layar Pelayanan Rawat Jalan

Menu: **Rawat Jalan → Pelayanan Rawat Jalan**. Ini daftar kerja perawat & dokter.

> 📷 *Gambar menyusul:* layar Pelayanan Rawat Jalan, filter Status Belum Dilayani (img/rj-10-pelayanan-list.jpg)

| Filter | Pilihan |
|---|---|
| Kotak cari | No RJ / No RM / Nama Pasien |
| **Tanggal** | Default hari ini |
| **Status** | **Belum Dilayani** (default) · Selesai · Semua |
| **Klaim** | Semua · BPJS · UMUM |
| **Dokter** | Pilih dokter poli Anda supaya daftar tidak campur |

> 💡 **Status di sini berbeda dengan Daftar Rawat Jalan.** Pendaftaran melihat status *kunjungan*
> (Antrian/Selesai/Batal), sedangkan layar Pelayanan melihat status *pemeriksaan*: pasien pindah ke **Selesai** begitu
> dokter menandatangani EMR (Bagian 3). Keduanya berjalan sendiri-sendiri.

Kolomnya sama dengan Daftar Rawat Jalan: **Pasien**, **Poli**, **Status Layanan** (dengan **EMR %** dan **E-Resep %**),
**Tindak Lanjut**. Pasien yang kunjungannya dibatalkan tampil *Pasien Batal — Konfirmasi ke Pendaftaran* tanpa tombol.

---

## 2. Pasien masuk poli

Klik **⋯** di kolom Action. Baris paling atas menu berisi tiga tombol:

> 📷 *Gambar menyusul:* menu titik-3 Pelayanan dengan TaskId4 / TaskId5 / TaskId Antrean (img/rj-11-pelayanan-menu.jpg)

| Tombol | Kapan ditekan |
|---|---|
| **TaskId4** | Pasien **masuk ruang periksa** → *"Berhasil masuk poli pada …"*. Status Layanan menjadi *Masuk Poli* |
| **TaskId5** | Pasien **selesai di poli** (keluar ruang periksa, lanjut ke apotek/kasir) |
| **TaskId Antrean** | Membandingkan jam yang tercatat di SIRUS dengan yang diterima antrean BPJS |

Di **poli spesialis**, jam TaskId4 dan TaskId5 ikut dilaporkan ke antrean online BPJS (dipakai BPJS untuk menghitung
waktu tunggu). Urutannya dijaga: TaskId4 ditolak bila pasien belum masuk antrean poli, dan TaskId5 ditolak bila TaskId4
belum ada (*"TaskId4 (Masuk Poli) harus dilakukan terlebih dahulu"*). Tombol yang sudah pernah ditekan tampil redup.

---

## 3. Membuka Rekam Medis (EMR)

**⋯ → Rekam Medis**. Terbuka jendela **Rekam Medis Rawat Jalan** dengan pola SOAP:

| Huruf | Bagian | Diisi oleh |
|---|---|---|
| **S** | Subjective — Anamnesa | Perawat (pengkajian) & dokter |
| **O** | Objective — Pemeriksaan | Perawat (tanda vital, nutrisi) & dokter (pemeriksaan fisik, order penunjang) |
| **A** | Assessment — Diagnosis | Dokter |
| **P** | Plan — Perencanaan | Dokter |
| **N** | Penilaian — Nyeri / Risiko Jatuh / Dekubitus / Gizi | Perawat |
| **R** | Rekam Medis — riwayat kunjungan pasien | Baca saja |

> 📷 *Gambar menyusul:* EMR rawat jalan tampilan perawat (img/rj-12-emr-perawat.jpg)

Di bagian bawah ada deretan tombol: **Screening**, **Administrasi**, **Modul Dokumen**, **E-Resep**,
**Rekam Medis Nasional**, lalu **Tutup** dan **Simpan** di kanan. Di atas jendela ada tab kedua,
**Coding SATUSEHAT**, untuk memberi kode SNOMED sesudah pelayanan.

> 💡 EMR hanya berisi **isian klinis** dengan kata-kata Anda sendiri. Kode SNOMED untuk keluhan, alergi, dan riwayat
> diisi terpisah lewat **Coding SATUSEHAT** — boleh dikerjakan belakangan tanpa menghambat pelayanan.

---

## 4. Screening (skrining awal)

Klik **Screening** di bawah EMR. Jendela **Screening Rawat Jalan** berisi **Kriteria Skrining**:

| Kriteria | Yang dinilai |
|---|---|
| Kesadaran · Pernafasan · Nyeri Dada · Tanda Gawat Lain | Tanda kegawatan |
| Alat Bantu / Pendampingan | Pasien perlu kursi roda, tongkat, atau pendamping |
| Batuk | Lama batuk (untuk penanda infeksius) |

SIRUS menghitung **Hasil Keputusan** sendiri:

| Keputusan | Artinya |
|---|---|
| **Aman** (hijau) | Tidak ada tanda kegawatan — lanjut poli reguler |
| **Disegerakan** (kuning) | Pasien perlu pendampingan — layanan didahulukan, ditandai risiko jatuh |
| **IGD** (merah) | Ada tanda kegawatan — segera rujuk ke IGD |

Batuk lebih dari 2 minggu tidak mengubah keputusan, tetapi menyalakan **Penanda (Flag)** infeksius.

Klik **TTD-E Petugas** untuk menandatangani. Screening lalu **terkunci**, dan hasil *Disegerakan* / *Rujuk IGD*
tampil sebagai badge di Daftar Rawat Jalan supaya petugas lain ikut tahu.

> ⚠️ Screening yang sudah di-TTD tidak bisa diubah lagi oleh perawat. Salah isi? Minta Admin / Manager menekan
> **Buka Kunci Screening**, koreksi, lalu TTD ulang. Kuncinya ada supaya hasil skrining yang sudah dipakai untuk
> memutuskan urutan pelayanan tidak berubah diam-diam.

Pasien yang harus dipindah ke IGD: lihat [Bagian 12 — Transfer Antar Unit](12-transfer-antar-unit.md).

---

## 5. Pengkajian (S — Anamnesa)

Kolom **S** memiliki tiga tab: **Pengkajian**, **Status Psikologis**, dan **Screening Batuk**.

> 📷 *Gambar menyusul:* tab Pengkajian dengan tombol Ttd Perawat (img/rj-13-pengkajian.jpg)

| Langkah | Isi | Maksudnya |
|---|---|---|
| **Ttd Perawat** | Klik tombolnya | Nama Anda tercatat sebagai **Perawat Penerima**; **Waktu Datang** terisi otomatis (jam sekarang) bila masih kosong |
| **Keluhan Utama** | Keluhan pasien dengan kata-kata pasien, mis. *"demam 3 hari, batuk"* | Wajib |
| Keluhan Penyerta | Keluhan lain yang menyertai | Opsional (kotak terlipat, klik untuk membuka) |
| **Riwayat Penyakit Sekarang** | Perjalanan penyakit saat ini | Dihitung di kelengkapan EMR |
| **Riwayat Penyakit Dahulu** | Penyakit yang pernah diderita. Boleh *"Tidak ada"* | Wajib |
| Riwayat Keluarga & Pengobatan | Penyakit keluarga, obat yang sedang/pernah diminum | Opsional. Bisa **terisi dari kunjungan sebelumnya** — periksa dan ubah bila sudah berbeda |
| **Ada Alergi?** | **Ya** atau **Tidak** | Default *Tidak* (tercatat *"Tidak ada alergi"*). Pilih **Ya** lalu isi kotak **Alergi** (makanan / obat / udara) |

Tab **Status Psikologis** (mis. tidak ada kelainan, cemas, takut, sedih) dan **Status Mental** (sadar dan orientasi
baik, ada masalah perilaku, …). Tab **Screening Batuk** berisi gejala & riwayat TB — tab ini tidak tampil di akun dokter.

> ⚠️ **Ttd Perawat baru tersimpan setelah Anda menekan Simpan.** Tombol TTD hanya mengisi nama & jam di layar.
> Bila jendela ditutup tanpa Simpan, stempel itu hilang.

---

## 6. Tanda vital & nutrisi (O — Pemeriksaan)

Kolom **O**, tab **Umum**. Untuk akun perawat tampil kotak isian **Tanda Vital** dan **Nutrisi**:

> 📷 *Gambar menyusul:* isian Tanda Vital & Nutrisi tampilan perawat (img/rj-14-tanda-vital.jpg)

| Kelompok | Isian | Wajib? |
|---|---|---|
| Tanda Vital | **Nadi (x/mnt)**, **Nafas (x/mnt)**, **Suhu (°C)** | Wajib |
| | Sistolik & Diastolik (mmHg), SPO2 (%), GDA (mg/dL), Keadaan Umum, Tingkat Kesadaran | Dianjurkan (tekanan darah & kesadaran dihitung di kelengkapan EMR) |
| Nutrisi | **Berat Badan (Kg)**, **Tinggi Badan (Cm)** | Wajib |
| | Index Masa Tubuh | Dihitung otomatis dari BB & TB |
| | Lingkar Kepala, Lingkar Lengan Atas | Bila perlu (anak, gizi) |

> ⚠️ **Nadi, Nafas, Suhu, BB, dan TB wajib.** Bila salah satunya kosong, bagian Pemeriksaan **tidak tersimpan**
> (kotaknya memerah). Isian ini juga syarat dokter bisa menandatangani EMR — tanpa itu dokter mendapat pesan
> *"Anda tidak dapat melakukan TTD-E karena data pemeriksaan belum lengkap."*

Tab lain di kolom O:

| Tab | Isinya |
|---|---|
| **Anatomi** | Kelainan per bagian tubuh (kepala, mata, telinga, …) dengan deskripsi. Tidak tampil di akun dokter |
| **Pelayanan Penunjang** | Order lab & radiologi — biasanya oleh dokter (Bagian 3) |
| **Upload Penunjang** | Unggah hasil pemeriksaan bawaan pasien (PDF/JPG), mis. EKG dari luar, beserta keterangannya |
| **Hasil Penunjang** | Rekap hasil lab, radiologi, dan unggahan pasien dari semua kunjungan |

---

## 7. Penilaian (N)

Kolom **N** memiliki tab **Nyeri · Risiko Jatuh · Risiko Bunuh Diri · Dekubitus · Gizi · Diagnosa Keperawatan**.
Setiap penilaian adalah **entri bertanggal** — bisa diisi berkali-kali, dan tersimpan begitu tombol
**Simpan Penilaian …** di tab itu diklik (tidak menunggu tombol Simpan EMR). Riwayatnya tampil di tabel bawah beserta
nama petugas.

> 📷 *Gambar menyusul:* tab Penilaian Nyeri dengan metode yang disarankan sesuai umur (img/rj-15-penilaian-nyeri.jpg)

| Tab | Cara isi |
|---|---|
| **Nyeri** | Pilih **Nyeri: Ya/Tidak**. Bila *Ya*, pilih **Metode Penilaian** — SIRUS menyarankan skala sesuai umur pasien (*"Umur pasien … th — disarankan: …"*), lalu isi skor dan detail nyeri. Klik **Simpan Penilaian Nyeri** |
| **Risiko Jatuh** | **Risiko Jatuh: Ya/Tidak** → **Metode**: **Skala Morse** (dewasa) atau **Humpty Dumpty** (anak). Skor & kategori dihitung otomatis |
| **Risiko Bunuh Diri** | Skrining C-SSRS: ide bunuh diri 1 bulan terakhir, perilaku sepanjang hidup, tindak lanjut |
| **Dekubitus** | Skala Braden → kategori risiko & rekomendasi |
| **Gizi** | BB/TB (IMT dihitung otomatis) + **Skrining Gizi Awal** |
| **Diagnosa Keperawatan** | Pilih diagnosis keperawatan (SDKI), luaran (SLKI), intervensi (SIKI), lalu catat implementasinya |

> 💡 Minimal **satu penilaian Nyeri** dan **satu penilaian Risiko Jatuh** dibutuhkan untuk kelengkapan EMR 100%.
> Bila hasil risiko jatuh terakhir **Sedang/Tinggi**, kartu identitas pasien menampilkan penanda **Risiko Jatuh**
> supaya semua petugas berhati-hati.

---

## 8. Simpan & cek kelengkapan

Klik **Simpan** (kanan bawah). Tombol ini menyimpan bagian S, O, A, dan P sekaligus. Penilaian (N) dan Screening
sudah tersimpan sendiri lewat tombolnya masing-masing.

Kembali ke layar Pelayanan, lihat **EMR %** di kolom Status Layanan. Klik **ⓘ** di sebelahnya untuk membuka
**Kelengkapan EMR** — daftar butir yang sudah dan belum terisi:

| Bagian | Bobot | Butir wajib |
|---|---|---|
| Anamnesa (S) | 15% | Keluhan utama, riwayat penyakit sekarang, alergi, riwayat penyakit dahulu, waktu datang, kode SNOMED keluhan utama (dari Coding SATUSEHAT) |
| Pemeriksaan (O) | 20% | Nadi, napas, suhu, sistolik, diastolik, tingkat kesadaran, BB, TB |
| Diagnosa (A) | 25% | Minimal 1 diagnosa — diisi dokter |
| Perencanaan (P) | 30% | Terapi atau tindak lanjut, TTD dokter pemeriksa (dan kondisi saat pulang) — diisi dokter |
| Penilaian (N) | 10% | Minimal 1 penilaian nyeri dan 1 risiko jatuh |

Setelah bagian perawat lengkap, EMR biasanya sekitar 45–50%; sisanya dilengkapi dokter.

> 📷 *Gambar menyusul:* jendela Kelengkapan EMR dengan butir yang belum terisi (img/rj-16-kelengkapan-emr.jpg)

---

## 9. Salah TTD perawat?

Tombol **Ttd Perawat** hilang begitu stempel tersimpan. Bila nama yang tercatat keliru, Admin / Manager dapat
menekan **Buka Kunci TTD Perawat** (tercatat di log aktivitas). Isian pengkajian dan waktu datang **tidak** ikut
terhapus — hanya stempelnya.

> ⚠️ Bila dokter sudah TTD, stempel perawat tidak bisa dicabut dulu: *"Buka kunci TTD-E Dokter Pemeriksa lebih dulu
> sebelum stempel perawat bisa dicabut."* Alasannya, TTD dokter mengesahkan seluruh isi rekam medis kunjungan itu;
> membuka stempel di bawahnya tanpa membuka TTD dokter akan membuat pengesahan dokter menutupi isian yang sudah
> berubah.

---

## 10. Ringkas

1. Pelayanan Rawat Jalan → **⋯ → TaskId4** saat pasien masuk ruang periksa
2. **⋯ → Rekam Medis** → **Screening** → isi kriteria → **TTD-E Petugas**
3. **S**: **Ttd Perawat**, keluhan utama, riwayat, alergi
4. **O**: Nadi, Nafas, Suhu, BB, TB (wajib) + tekanan darah & kesadaran
5. **N**: **Simpan Penilaian Nyeri** & **Simpan Penilaian Risiko Jatuh**
6. **Simpan** → pasien siap diperiksa dokter ([Bagian 3](03-emr-rj-dokter.md))
