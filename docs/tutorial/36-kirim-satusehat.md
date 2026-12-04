# Tutorial SIRUS — Bagian 36: SATUSEHAT (Coding, Kirim, dan Monitoring)

> Untuk petugas **Rekam Medis (MR)** dan **Admin** yang mengirim data kunjungan ke **SATUSEHAT** Kemenkes, serta
> **dokter/perawat** yang mengisi kode di layar **Coding SATUSEHAT**.
>
> Terkait: [Bagian 14 — Master Dokter & Poli](14-master-dokter-poli.md) (IHS dokter, UUID poli) ·
> [Bagian 15 — Master Kamar](15-master-kamar.md) (UUID kamar) · [Bagian 16 — Master Laboratorium](16-master-laboratorium.md) (LOINC) ·
> [Bagian 17 — Master Obat](17-master-obat.md) (KFA) · [Bagian 34 — Laporan Manajemen](34-laporan-manajemen.md).

SATUSEHAT adalah platform rekam medis nasional. Setiap kunjungan dilaporkan sebagai rangkaian **resource FHIR**:
kunjungan (*Encounter*), diagnosis (*Condition*), tanda vital (*Observation*), tindakan (*Procedure*), resep
(*MedicationRequest*), penyerahan obat (*MedicationDispense*), lab, radiologi, dan seterusnya.

Di SIRUS ada tiga langkah, dikerjakan orang yang berbeda:

| Langkah | Siapa | Di mana |
|---|---|---|
| 1. **Pelayanan**: tulis teks klinis | Dokter, perawat | EMR RJ / UGD / RI seperti biasa |
| 2. **Coding**: beri kode SNOMED/KFA pada teks itu | Dokter, perawat, MR, manager, Admin | Layar **Coding SATUSEHAT** |
| 3. **Kirim**: kirim ke SATUSEHAT | **MR** dan **Admin** | Jendela **Kirim Satu Sehat** |

Lalu manajemen memantau hasilnya di **Monitoring Pengiriman SATUSEHAT** ([§6](#6-monitoring-pengiriman-satusehat)).

> ⚠️ Tombol **Kirim** benar-benar mengirim data pasien ke server SATUSEHAT yang disetel di server SIRUS. Kiriman yang
> sudah berangkat **tidak bisa ditarik** dari layar ini. Untuk latihan, pakai server uji (*staging*) dengan pasien
> uji, dan jangan pernah memasukkan kredensial SATUSEHAT produksi di aplikasi atau situs lain.

---

## 1. Persiapan master (sekali di awal)

Kiriman ditolak bila salah satu nomor identitas berikut kosong. Lengkapi dulu sebelum mulai mengirim:

| Yang dibutuhkan | Untuk | Diisi di |
|---|---|---|
| **IHS dokter** (UUID Practitioner) | Semua kunjungan | Master Dokter → tombol ↻ di isian UUID ([Bagian 14](14-master-dokter-poli.md)) |
| **UUID poli** (Location) | Kunjungan RJ | Master Poli → **Daftarkan UUID** |
| **UUID kamar** (Location) | Kunjungan RI | Master Kamar ([Bagian 15](15-master-kamar.md)) |
| **Kode KFA** obat | Resep & penyerahan obat | Master Obat ([Bagian 17](17-master-obat.md)) |
| **Kode LOINC** item lab / tindakan radiologi | Hasil lab & radiologi | Master Laboratorium, Master Radiologi |
| **IHS pasien** | Semua kunjungan | Master Pasien, atau otomatis saat Kirim Encounter (lihat di bawah) |

UGD tidak memakai poli: lokasinya sudah disetel tetap sebagai **IGD**.

### Halaman Mapping SATUSEHAT

**Master Pelayanan → Mapping SATUSEHAT** menampilkan seberapa lengkap master di atas dalam satu tabel: Obat (KFA),
Item Laboratorium (LOINC), Tindakan Radiologi (LOINC), Dokter (IHS), Poli (Location), Kamar Rawat Inap (Location),
dan Pasien Berkunjung (IHS). Tiap baris punya tautan ke master terkait yang sudah tersaring ke data yang **belum**
dipetakan, jadi petugas bisa langsung melengkapinya.

![Halaman Mapping SATUSEHAT: cakupan master dan pemakaian](img/ss-01-mapping.jpg)

Tiap baris hanya tampil bagi role yang berhak, misalnya baris Obat untuk Admin dan apoteker, baris Item Laboratorium
untuk Admin dan petugas laboratorium. Aturannya diatur di Role Control ([Bagian 35](35-admin-it.md)).

> 💡 Kerjakan bertahap: mulai dari obat, item lab, dan dokter yang paling sering dipakai. Item tanpa kode
> **dilewati** saat dikirim (bukan menggagalkan seluruh kiriman), jadi cakupan yang rendah berarti data yang tidak
> ikut terkirim.

### IHS pasien

Saat **Kirim Encounter**, bila pasien belum punya IHS, SIRUS mencarinya di SATUSEHAT memakai **NIK + nama + tanggal
lahir**. Bila tidak ditemukan, pasien didaftarkan. Nama harus **persis sama** dengan data kependudukan; nama
bergelar atau disingkat tidak akan cocok.

Pesan yang sering muncul dan cara memperbaikinya di **Master Pasien**:

| Pesan | Perbaikan |
|---|---|
| *Nama dan tanggal lahir wajib diisi* / *Jenis kelamin belum diisi* | Lengkapi identitas pasien |
| *Kode desa pasien masih format lama* | Pilih ulang desa pasien |
| *NIK ini juga dipakai di SIRUS oleh …* | Periksa apakah ada RM ganda atau NIK salah ketik |
| *Pasien bayi butuh NIK Ibu* | Isi NIK Ibu (bayi didaftarkan lewat NIK ibunya) |
| *Kembar, urutan lahir belum diisi* | Isi Urutan Lahir (1, 2, …) |

---

## 2. Layar Coding SATUSEHAT

Form EMR cukup diisi **teks klinis**, supaya pelayanan tidak terhambat. Kode yang diminta SATUSEHAT (SNOMED CT untuk
keluhan, riwayat, alergi; KFA untuk alergi obat; dan sebagainya) diisi **sesudah pelayanan** di layar terpisah ini.

**Membuka:** di Daftar RJ / UGD / RI → tombol **⋯** pada baris pasien → **Coding SATUSEHAT** (*Kode SNOMED sesudah
pelayanan*). Di Pelayanan RJ, layar ini juga tersedia sebagai tab **Coding SATUSEHAT** di samping EMR.

Yang boleh membuka: **Dokter, Perawat, MR, Manager Medis, Manager Umum,** dan **Admin**.

![Layar Coding SATUSEHAT: teks EMR dibaca, kode diisi di kotak hijau](img/ss-02-coding.jpg)

Isinya disusun mengikuti **SOAP**, sama seperti EMR:

| Kelompok | Isi |
|---|---|
| **S — Anamnesa** | Keluhan utama, keluhan penyerta, riwayat penyakit, riwayat keluarga, riwayat pengobatan, alergi, status psikologis |
| **O — Pemeriksaan** | Tanda vital & nutrisi (dibaca dari EMR) |
| **A — Diagnosis** | ICD-10 / ICD-9-CM (dibaca dari EMR) |
| **P — Perencanaan** | Terapi, tindak lanjut, cara keluar |

Teks dari EMR tampil **hanya untuk dibaca**. Di bawahnya ada kotak hijau **Coding SATUSEHAT · …** tempat memilih
kodenya. Bila teksnya yang salah, betulkan di **EMR**, bukan di sini.

Langkahnya:

1. Baca teks klinis tiap bagian.
2. Di kotak **Coding SATUSEHAT**, cari dan pilih kode yang sesuai.
3. Klik **Simpan Coding** di bawah.

Layar ini **tetap bisa diisi walaupun EMR sudah terkunci**.

> 💡 Kode alergi, riwayat penyakit, dan riwayat keluarga yang sudah dikoding akan **diusulkan lagi** di kunjungan
> berikutnya, selama teks di EMR masih sama. Baris usulan itu bertanda kuning **kunjungan sebelumnya**; periksa
> sebelum menyimpan.

### Yang akan dikirim ke SATUSEHAT

Di bagian bawah layar Coding ada panel lipat **Yang akan dikirim ke SATUSEHAT**. Bila dibuka, tampil pratinjau tiap
langkah kirim, diambil dari sumber yang **sama persis** dengan tombol Kirim. Pakai ini untuk memeriksa hasil coding
sebelum MR mengirim. Pengiriman sendiri tetap dari menu **Kirim Satu Sehat**.

---

## 3. Status di Daftar kunjungan

Di Daftar RJ, di sebelah kanan tombol **⋯**, ada deretan chip kecil berlabel **Satu Sehat**: Encounter, Condition,
Observation, Procedure, Medication Request, Chief Complaint, Allergy Intolerance, Medication Dispense, Penunjang Lab,
Penunjang Radiologi, Clinical Impression.

![Chip Satu Sehat di Daftar RJ (semua masih abu-abu)](img/ss-03-chip.jpg)

| Warna chip | Arti |
|---|---|
| Abu-abu | Belum dikirim |
| **Hijau** (dengan tanda centang) | Sudah terkirim |

Arahkan kursor ke chip untuk melihat keterangannya. Klik chip mana saja untuk membuka jendela **Kirim Satu Sehat**.
Chip hanya tampil bagi role yang berhak mengirim (MR dan Admin).

---

## 4. Jendela Kirim Satu Sehat

**Membuka:** Daftar RJ / UGD / RI → **⋯** → **Kirim Satu Sehat**, atau klik salah satu chip.

Judul jendela menampilkan nama pasien, No. RM, dan nomor kunjungan. Isinya berupa **kartu bernomor**, satu kartu per
langkah kirim.

![Jendela Kirim Satu Sehat: kartu bernomor per langkah](img/ss-04-kirim.jpg)

### Membaca satu kartu

| Bagian kartu | Arti |
|---|---|
| **Lingkaran nomor** | Urutan langkah di jalur ini. Abu-abu = belum terkirim, hijau = sudah |
| **Judul** & keterangan | Nama resource FHIR dan isinya, mis. *Condition — Diagnosa / keluhan pasien (ICD-10)* |
| **n terkirim** | Jumlah item yang sudah masuk SATUSEHAT |
| Tombol **Kirim** / **Terkirim** | Mengirim langkah ini. Berubah menjadi *Terkirim* (hijau) setelah berhasil |
| Panel **pratinjau** | Klik untuk melihat data persis yang akan berangkat. Bila kosong, tertulis alasannya, mis. *Belum ada diagnosa ber-ICD-10 di EMR* |

Semua tombol selain **Encounter** dalam keadaan **nonaktif** sampai Encounter terkirim, karena semua resource lain
menunjuk ke kunjungan itu.

### Urutan kirim

Urutannya bukan sekadar tampilan; beberapa langkah bergantung pada langkah sebelumnya:

1. **Encounter** (kunjungan) selalu **pertama**.
2. Pada RI, **EpisodeOfCare** (masa rawat) langsung sesudah Encounter.
3. Diagnosis, tanda vital, tindakan, resep, anamnesa (keluhan, riwayat, alergi), lab, radiologi, penilaian, dan
   seterusnya.
4. **Medication Dispense** (obat diserahkan) baru bisa dikirim **sesudah resep** (*Medication Request*) terkirim.
5. **Encounter selesai** (kartu lebar di bawah) menutup kunjungan. Ini butuh **diagnosis sudah terkirim**; bila
   belum, muncul pesan *Kirim Diagnosa (Condition) dulu*.
6. Pada RI, **Episode selesai** sesudah Encounter selesai.
7. **Resume Medis** paling akhir, sesudah kunjungan ditutup.

### Kirim Semua

Tombol **Kirim Semua** di kanan atas menjalankan seluruh langkah **berurutan**, satu per satu, mulai dari Encounter.

1. Klik **Kirim Semua**, lalu konfirmasi **Ya, Kirim Semua**.
2. Selama berjalan tampil *Mengirim … · sisa n langkah*, dan kartu-kartu tidak bisa diklik (mencegah satu langkah
   terkirim dua kali).
3. Langkah yang datanya belum lengkap **ditolak dan dilewati**; rantai tetap lanjut ke langkah berikutnya.
4. Setelah selesai muncul *Kirim Semua selesai. Periksa status tiap langkah di bawah.* Periksa kartu yang masih
   abu-abu.

**Hentikan** menghentikan sisa antrean. Langkah yang sudah berangkat **tidak dibatalkan**.

> 💡 Kirim ulang aman. Bila SATUSEHAT menjawab data itu **sudah ada** (duplikat), SIRUS mencari nomor yang sudah
> ada dan mencatatnya, tidak membuat data dobel. Pesannya misalnya *… sudah ada di SATUSEHAT dan id-nya dipulihkan*.

### Bila sebuah langkah ditolak

Pesan penolakan muncul di pojok layar. Yang paling sering:

| Pesan | Penyebab | Perbaikan |
|---|---|---|
| *Patient IHS Number kosong …* | Pasien belum terdaftar / identitas tidak cocok | Lengkapi di Master Pasien ([§1](#1-persiapan-master-sekali-di-awal)) |
| *Dokter IHS Number kosong* | UUID dokter belum diambil | Master Dokter → ↻ UUID |
| *Poli IHS Number kosong* | UUID poli belum didaftarkan | Master Poli → Daftarkan UUID |
| *Encounter belum dibuat* | Langkah lain dikirim sebelum Encounter | Kirim Encounter dulu |
| *Tanggal kunjungan … kosong* | Data pendaftaran rusak | Betulkan di pendaftaran |
| *… tanggal sumber kosong — lengkapi datanya di EMR dulu* | Isian waktu di EMR kosong | Lengkapi di EMR. SIRUS sengaja **tidak** mengisi jam sekarang |
| *Sebagian diagnosa gagal — …* | Satu atau beberapa item ditolak | Item yang berhasil tetap tercatat. Betulkan item yang disebut, lalu Kirim lagi |
| *Encounter finished, tapi TANPA cara keluar* | Tindak Lanjut di Perencanaan belum diisi | Isi di EMR (kiriman tetap berhasil, tapi kurang lengkap) |

Langkah yang tidak punya data (mis. pasien tanpa resep atau tanpa lab) memang tidak perlu dikirim.

---

## 5. Perbedaan RJ, UGD, dan RI

| | **RJ** | **UGD** | **RI** |
|---|---|---|---|
| Jenis kunjungan | Rawat jalan | Gawat darurat | Rawat inap |
| Lokasi | UUID **poli** | **IGD** (tetap) | UUID **kamar**; pindah kamar ikut tercatat |
| Kartu tambahan | (set dasar) | Kedatangan, Pemberian Obat, Perencanaan Pulang | **EpisodeOfCare**, Observasi Lanjutan, CPPT, Diet, Edukasi, Perencanaan Pulang |
| Penutup | Encounter selesai → Resume | Encounter selesai → Resume | Encounter selesai → **Episode selesai** → Resume |

Pada RI, CPPT dikirim sebagai catatan penilaian klinis per entri, dan Observasi Lanjutan mengirim pemberian obat &
cairan, pemakaian oksigen, serta pengeluaran cairan.

> 💡 Kirim RI sebaiknya **setelah pasien pulang**: Encounter dan Episode baru bisa ditutup setelah masa rawatnya
> selesai, dan CPPT/observasi baru lengkap di akhir.

---

## 6. Monitoring Pengiriman SATUSEHAT

**Laporan Pelayanan → Monitoring Pengiriman SATUSEHAT** menunjukkan kunjungan mana yang sudah dan belum terkirim,
plus perkiraan capaian bulanan.

![Kartu capaian dan tabel konsistensi 6 resource wajib](img/ss-05-monitoring-skor.jpg)

### Kartu capaian (atas)

Menilai kiriman **bulan sebelumnya**, sesuai alur Kemenkes (penilaian bulan berjalan memakai data bulan lalu):

| Angka | Arti |
|---|---|
| **Skor Kelengkapan** (bobot 40%) | Persentase resource wajib yang sudah pernah terkirim di tiap modul |
| **Skor Konsistensi** (bobot 60%) | Rata-rata pertumbuhan (*growth*) 6 resource wajib dibanding bulan sebelumnya |
| **Capaian** | (kelengkapan × 40%) + (konsistensi × 60%) |

Tabel **Konsistensi 6 Resource Wajib** merinci Kunjungan, Diagnosis, Peresepan, Obat diambil, Spesimen Lab, dan
Radiologi: jumlah dua bulan berurutan dan growth-nya (hijau bila ≥ 100%).

> ⚠️ Rubrik resmi skor kelengkapan dari Kemenkes belum terbit. Angka di sini adalah tafsiran yang bisa ditelusuri,
> bukan nilai resmi.

### Filter dan daftar kunjungan

| Isian | Kegunaan |
|---|---|
| **Bulan** | Format `mm/yyyy` |
| **Modul** | Rawat Jalan, IGD, atau Rawat Inap |
| **Cari** | Nama, No. RM, atau nomor kunjungan |
| **Belum terkirim saja** | Hanya kunjungan yang masih punya resource belum terkirim |
| **Reset** | Kembalikan filter |

![Filter, kartu per resource, dan daftar kunjungan](img/ss-06-monitoring-daftar.jpg)

Ringkasan per resource menampilkan *terkirim / total* kunjungan bulan itu (RJ, IGD, dan RI digabung) dan
persentasenya. **Radiologi (ImagingStudy)** tertulis
*belum ada pengirimnya*: SIRUS belum mengirim gambar DICOM, hanya permintaan dan hasil radiologi.

Daftar di bawahnya berisi satu baris per kunjungan, dengan tanda per resource (sudah/belum). Dari sini MR bisa
mencari kunjungan yang tertinggal, lalu membukanya di Daftar RJ/UGD/RI → **Kirim Satu Sehat**.

---

## 7. Alur kerja harian (saran)

1. **Dokter/perawat** mengisi EMR seperti biasa, termasuk diagnosis ICD-10 dan **Tindak Lanjut**.
2. Sesudah pelayanan, **dokter/perawat/MR** membuka **Coding SATUSEHAT**, memberi kode, lalu **Simpan Coding**.
3. **MR** membuka **Kirim Satu Sehat** untuk kunjungan yang sudah selesai → **Kirim Semua**.
4. Periksa kartu yang masih abu-abu. Baca pesannya, betulkan data sumbernya, lalu klik **Kirim** di kartu itu saja.
5. Awal bulan, buka **Monitoring Pengiriman SATUSEHAT** → **Belum terkirim saja** untuk menyisir yang tertinggal.
6. Secara berkala, cek **Mapping SATUSEHAT** dan lengkapi master yang belum berkode.
