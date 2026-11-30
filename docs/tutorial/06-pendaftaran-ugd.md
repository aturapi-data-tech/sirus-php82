# Tutorial SIRUS — Bagian 6: Pendaftaran UGD & Triase

> Untuk **petugas pendaftaran UGD** (Rekam Medis/TU) dan **perawat triase**. Bagian ini membahas cara
> mendaftarkan pasien gawat darurat, membuat SEP untuk pasien BPJS, membaca daftar pasien UGD, dan
> memilah kegawatan (triase). Isi rekam medis UGD oleh perawat & dokter dibahas di [Bagian 7](07-emr-ugd.md).
>
> Sebelumnya: [Bagian 1 — Pendaftaran Rawat Jalan](01-pendaftaran-rawat-jalan.md) · Gambaran umum: [Bagian 0](00-cara-kerja-sirus.md).

Pasien UGD datang **tanpa booking dan tanpa poli**. Karena itu pendaftarannya dibuat seringkas mungkin:
pelayanan tidak boleh menunggu administrasi lengkap.

| Menu (grup **Unit Gawat Darurat**) | Untuk siapa | Isinya |
|---|---|---|
| **Daftar UGD** | Petugas pendaftaran (Mr, Admin, Supervisor TU) | Mendaftarkan, mengubah pendaftaran, SEP, berkas BPJS |
| **Pelayanan UGD** | Dokter, perawat, apoteker, laboratorium | Daftar kerja klinis → membuka Rekam Medis (EMR) UGD |

> 💡 Kedua layar menampilkan pasien yang sama. Bedanya hanya tombol yang tersedia dan arti kolom
> status (lihat bagian 4).

---

## 1. Sebelum mendaftar: pasien harus ada di Master Pasien

Pendaftaran UGD selalu memilih pasien dari **Master Pasien**. Kalau pasien belum pernah berobat, buat
dulu datanya lewat tombol **Master Pasien** di kiri bawah form pendaftaran.

> ⚠️ Untuk pasien tidak sadar atau tanpa identitas, buat data di **Master Pasien** dengan identitas sementara
> (sesuai kebijakan rumah sakit) dan nyalakan tombol **Pasien Tidak Dikenal** di bagian Data Pasien. Tombol itu
> hanya **menandai** datanya — tidak ada alur khusus lain — jadi lengkapi identitas aslinya setelah keluarga
> datang. Jangan menunda pertolongan karena data belum lengkap.

---

## 2. Mendaftarkan pasien

Menu: **Unit Gawat Darurat → Daftar UGD**. Layar terbuka dengan tanggal hari ini dan status **Antrian**.
Klik **+ Pendaftaran UGD** (tombol hanya tampil untuk petugas yang berhak mendaftarkan).

![Form pendaftaran UGD](img/ugd-01-form-daftar.jpg)

Form berjudul **Tambah Data UGD**:

| Langkah | Isi | Maksudnya |
|---|---|---|
| **Tanggal Masuk UGD** & **Shift** | Terisi otomatis (sekarang) | Ubah hanya bila mendaftarkan susulan. Setelah tersimpan, tanggal & shift tidak bisa diubah lagi |
| **Pasien Baru** | Nyalakan bila pasien pertama kali berobat | Tidak dicentang = pasien lama |
| **Cari pasien** | No RM / nama / NIK / No BPJS, lalu klik hasilnya | Tekan Enter untuk langsung pindah ke kolom dokter |
| **Cari Dokter UGD** | Nama atau kode dokter jaga | Dokter yang menangani di UGD |
| **Cara Masuk UGD** | Pilih salah satu (daftar dari master Cara Masuk) | Datang sendiri, rujukan, dsb. Dipakai pelaporan & klaim |
| **Jenis Klaim** | UMUM · BPJS · JASA RAHARJA · Asuransi Lain · Kronis | Siapa yang membayar |

Klik **Simpan** → *"Data UGD berhasil disimpan."* Pasien langsung masuk daftar dan bisa dilayani.
Nomor antrian dibuat otomatis.

> 🛑 **Pendaftaran ganda ditolak.** Pasien yang sama tidak bisa didaftarkan dua kali dalam **30 menit**
> (*"Pasien sudah terdaftar di UGD dalam 30 menit terakhir (No. UGD …). Pendaftaran ganda dibatalkan."*).
> Aturan ini mencegah klik Simpan dua kali. Berbeda dengan rawat jalan, pasien UGD **boleh** datang dua kali
> sehari — jadi yang diblok hanya jarak waktu yang terlalu dekat.

---

## 3. Pasien BPJS: SEP UGD

Bila Jenis Klaim = **BPJS**, di form muncul tombol **Kelola SEP BPJS**.

> 📷 *Gambar menyusul:* tombol Kelola SEP BPJS dan modal Buat SEP UGD (img/ugd-02-sep.jpg)

| Langkah | Isi | Maksudnya |
|---|---|---|
| 1. Klik **Kelola SEP BPJS** | Modal **Buat SEP UGD** terbuka | Data kartu peserta ditarik otomatis |
| 2. Lengkapi isian | Diagnosa, DPJP yang Melayani, dll. | Rujukan **tidak wajib** untuk SEP UGD |
| 3. **Simpan SEP** | *"Data SEP berhasil disimpan."* | Ini baru menyimpan **draft** di form, belum terkirim |
| 4. **Simpan** pendaftaran | SEP diterbitkan ke BPJS | *"SEP berhasil dibuat: …"* lalu nomor SEP tampil di form |

> 💡 **SEP boleh menyusul.** Pasien gawat ditolong dulu; SEP bisa dibuat kemudian lewat
> **••• → Pendaftaran Ubah** → **Kelola SEP BPJS**.

> ⚠️ Bila BPJS menolak, muncul pesan *"SEP gagal (kode): …"* dan form menampilkan
> **"Draft SEP tersimpan, belum terbit di BPJS — dicoba lagi saat Simpan"**. Perbaiki isian yang
> disebut BPJS, lalu klik **Simpan** lagi. Pendaftarannya sendiri tetap tersimpan.

SEP yang sudah terbentuk bisa dicetak dari tombol cetak di samping nomornya.

---

## 4. Membaca Daftar UGD

![Daftar pasien UGD dengan warna triase](img/ugd-03-daftar.jpg)

**Filter di atas**: kolom cari (No RJ / No RM / nama), **Tanggal**, **Status**, **Dokter**, lalu tombol
refresh/reset dan jumlah baris per halaman.

Arti **Status** bergantung pada siapa yang login:

| Yang login | Pilihan status | Artinya |
|---|---|---|
| Petugas pendaftaran / kasir / admin | **Antrian** · **Selesai** · **Transfer / Inap** | Status **kunjungan** (tagihan): masih berjalan, sudah dibayar/pulang, atau sudah dipindah ke Rawat Inap |
| Dokter & perawat | **Proses Dilayani** · **Selesai** | Status **rekam medis**: Selesai = dokter sudah TTD-E di EMR |

Kolom di setiap baris:

| Kolom | Isinya |
|---|---|
| **Pasien** | No antrian, **label triase** (P1/P2/P3/P0), identitas. Bila tindak lanjut "Meninggal": badge **Meninggal di IGD** |
| **Dokter / Klaim** | Dokter jaga, jenis klaim, **Cara Masuk**; klik panah bawah untuk melihat SEP, tanggal & shift |
| **Status Layanan** | Status, bilah **EMR : x%** (kelengkapan rekam medis) dan **E-Resep : x%** |
| **Tindak Lanjut** | Petugas administrasi, berkas BPJS yang sudah diunggah, jam **Datang / Periksa / Selesai**, tindak lanjut |
| **Action** | Tombol **•••** dan **Etiket** |

Garis warna di tepi kiri baris mengikuti triase: **merah** P1, **kuning** P2, **hijau** P3, **abu gelap** P0.
Baris berlatar hijau = EMR sudah selesai; berlatar merah = kunjungan **Batal**.

> 💡 Klik ikon **ⓘ** di samping "EMR : x%" untuk melihat bagian rekam medis mana yang belum terisi.

---

## 5. Triase: siapa mengisi, di mana

Label triase di daftar **bukan diisi petugas pendaftaran**. Label muncul sendiri begitu **perawat**
mengisinya di EMR UGD (detail di [Bagian 7](07-emr-ugd.md)):

| Tingkat | Arti | Warna |
|---|---|---|
| **P1** | Kritis — ditangani segera | Merah |
| **P2** | Urgent | Kuning |
| **P3** | Minor | Hijau |
| **P0** | Meninggal (death on arrival) | Abu gelap |

Ada dua tempat yang berkaitan:

1. **Screening** (tombol di kaki EMR UGD) — perawat mengisi keluhan, nyeri dada, pernafasan, kesadaran,
   nadi. SIRUS menampilkan **Indikator Triage** sebagai **saran**.
2. **Anamnesa → Pengkajian → Tingkat Kegawatan (Triage)** — perawat **menetapkan** triase. Nilai inilah
   yang tampil di daftar.

> ⚠️ P0 **tidak pernah** ditetapkan otomatis dari tanda vital. Selama pasien henti jantung-nafas belum
> dinyatakan meninggal oleh dokter, saran triase tetap **P1 (resusitasi)**. Menyatakan pasien meninggal
> adalah keputusan dokter.

---

## 6. Menu titik-3 (•••) di Daftar UGD

![Menu titik-3 Daftar UGD](img/ugd-04-menu-titik3.jpg)

| Tombol | Fungsinya |
|---|---|
| **Pendaftaran Ubah** | Memperbaiki dokter, cara masuk, klaim, SEP. Hanya bisa selama status **Antrian** |
| **Modul Dokumen** | Langsung ke tab **General Consent** — admisi mengisi persetujuan umum saat pendaftaran |
| **Diagnosa** | Mengisi/melihat ICD-10 (untuk petugas koding) |
| **Berkas BPJS** | Unggah berkas klaim: SEP, Grouping, Rekam Medis, SKDP, Lain-lain |
| **Coding SATUSEHAT** | Memberi kode SNOMED sesudah pelayanan |
| **Kirim Satu Sehat** | Pengiriman data kunjungan UGD ke SATUSEHAT |
| **Etiket** (di bawah •••) | Cetak label identitas pasien |

Tombol yang muncul tergantung hak akses tiap petugas. Di kanan baris juga ada deretan chip kecil
SATUSEHAT (Encounter, Condition, dst.) yang menandai apa saja yang sudah terkirim.

> ⚠️ Bila membuka **Pendaftaran Ubah** dan muncul *"Data UGD ini sudah selesai dan tidak bisa diubah."*,
> kunjungan sudah dibayar atau sudah ditransfer ke Rawat Inap. Form tampil **Read Only**. Pembetulan data
> kunjungan setelah itu dilakukan kasir lewat **Ubah Data Kunjungan** di Antrian Kasir UGD.

---

## 7. Pasien tidak jadi dilayani: dibatalkan, bukan dihapus

Kunjungan UGD **tidak pernah dihapus**, supaya nomor dan riwayatnya tetap utuh. Tombol Hapus di
Daftar UGD memang sengaja dinonaktifkan.

| Langkah | Di mana | Siapa |
|---|---|---|
| Buka **Administrasi** pasien | Antrian Kasir UGD → ••• → **Administrasi** (atau dari Pelayanan UGD) | Petugas kasir |
| Tab **Kasir** → **Batal Transaksi** (kotak "Batalkan transaksi UGD (status jadi Batal/F)") | | Admin, Manager Umum, Supervisor TU |
| Syarat | Belum ada layanan apa pun: jasa, obat, lab, radiologi, operasi, lain-lain, atau pembayaran | |

Setelah batal, baris di Daftar UGD berlatar merah dengan tulisan **Pasien Batal — Konfirmasi ke
Pendaftaran**, dan tombol aksinya tidak bisa dipakai lagi.

> 🛑 Bila muncul *"Sudah ada transaksi layanan / pembayaran — batal tidak bisa dilakukan."*: layanan yang
> sudah tercatat harus dihapus dulu oleh unit yang menginputnya. Aturan ini ada supaya tidak ada tagihan
> yang "hilang" bersama kunjungan yang dibatalkan.

> 💡 Badge **Antrean BPJS Batal** di kolom Tindak Lanjut hanya menandai antrean BPJS yang dibatalkan —
> **bukan** berarti kunjungannya batal. Tagihan tetap mengikuti status kunjungan.

Model batal yang lain (Batal Transfer, Batal Inap) dijelaskan di [Bagian 12](12-transfer-antar-unit.md).

---

## 8. Ringkas

```
 Pasien datang (tanpa booking)
        │
        ▼
 Daftar UGD → + Pendaftaran UGD
   pasien · dokter jaga · cara masuk · klaim  → Simpan
        │                         │ BPJS
        │                         └─► Kelola SEP BPJS (boleh menyusul)
        ▼
 Pelayanan UGD → perawat: Screening + Triase (P1/P2/P3/P0)
        │                    label triase muncul di daftar
        ▼
 EMR UGD (Bagian 7) → Tindak lanjut:
   pulang · rujuk · meninggal · MRS → Transfer ke Rawat Inap (Bagian 12)
        │
        ▼
 Apotek UGD & Kasir UGD — dibahas di tutorial berikutnya
```

Berikutnya: [Bagian 7 — EMR UGD](07-emr-ugd.md).
