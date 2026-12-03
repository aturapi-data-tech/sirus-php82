# Tutorial SIRUS — Bagian 8: Admisi Rawat Inap

> Untuk petugas **pendaftaran / admisi** (MR, TU), **perawat ruangan**, dan siapa saja yang membuka pasien rawat
> inap. Bagian ini membahas cara pasien **masuk** rawat inap, memilih kamar & bed, menetapkan DPJP, surat BPJS
> (SPRI & SEP), membaca **Daftar Rawat Inap**, dan **pindah kamar**.
>
> Sebelumnya: [Bagian 0 — Cara Kerja SIRUS](00-cara-kerja-sirus.md). Pasien yang datang dari UGD/poli:
> [Bagian 12 — Transfer Antar Unit](12-transfer-antar-unit.md). Sesudahnya: [Bagian 9 — EMR Rawat Inap](09-emr-rawat-inap.md).

Rawat inap berbeda dengan rawat jalan: satu kunjungan berlangsung **berhari-hari**, ditulis **banyak petugas**
(dokter, perawat, apoteker, gizi), dan pasien bisa **berpindah kamar**. Semuanya berpusat di satu layar:
**Daftar Rawat Inap**.

```
 Masuk (admisi langsung / transfer RJ-UGD)
   └─► Kamar & bed  ──► EMR harian (pengkajian, CPPT, observasi, resep, order penunjang)
                          ├─► Pindah kamar (bila perlu)
                          └─► Pulang (perencanaan → resume → kasir)
```

---

## 1. Tiga pintu masuk rawat inap

| Asal pasien | Cara | Dibahas di |
|---|---|---|
| **Dari UGD** (paling sering) | Perawat UGD mentransfer pasien ke rawat inap; biaya UGD ikut terbawa | [Bagian 12](12-transfer-antar-unit.md) |
| **Dari poli (rawat jalan)** | Dokter poli memutuskan rawat; pasien ditransfer dari kunjungan RJ | [Bagian 12](12-transfer-antar-unit.md) |
| **Langsung** | Pasien datang membawa surat/rencana rawat inap | Bagian ini, langkah 3 |

> ⚠️ **Pasien yang masih aktif di Rawat Jalan atau UGD tidak bisa didaftarkan langsung.** SIRUS menolak dengan
> pesan *"Pasien atas nama … sudah terdaftar di Rawat Jalan"* (atau *UGD* / *Rawat Inap*). Alasannya: satu pasien
> hanya boleh punya satu kunjungan aktif, supaya biaya dan rekam medisnya tidak terpecah dua. Pakai **transfer**
> dari kunjungan asal ([Bagian 12](12-transfer-antar-unit.md)), bukan pendaftaran baru.

---

## 2. Layar Daftar Rawat Inap

Menu: **Rawat Inap → Daftar Rawat Inap**.

![Daftar pasien rawat inap per ruangan](img/ri-01-daftar.jpg)

Saringan di atas daftar:

| Saringan | Isinya |
|---|---|
| **Pencarian** | No RI, No RM, nama pasien, No SEP, atau nama dokter |
| **Status** | **Dirawat** (bawaan) · Pulang · Batal · Semua |
| **Bangsal** | Tampilkan satu bangsal saja — cocok untuk perawat ruangan |
| **Dokter** | Pasien milik satu dokter |

Kolom daftar:

| Kolom | Isinya |
|---|---|
| **Pasien** | No RM, nama, jenis kelamin, umur, alamat |
| **Kamar / Dokter** | Bangsal, kamar, **DPJP** (Utama / Rawat Gabung), **Penerima** (dokter yang menerima saat masuk), jenis klaim, No SEP & SPRI, penanda **Risiko Jatuh** / **Risiko Bunuh Diri**, jumlah order **Laborat** / **Radiologi** yang masih berjalan |
| **Status Layanan** | Jam masuk (dan pulang), status, kemajuan **EMR %** dan **E-Resep %**, diagnosa |
| **Action** | Tombol **Etiket** (cetak label pasien) dan tombol **•••** (menu titik-3) |

> 💡 Klik ikon **ⓘ** di samping *EMR: x%* untuk melihat bagian EMR mana yang belum lengkap.

> 💡 Dokter dan perawat melihat status sebagai **Belum Dilayani / Selesai** (status pelayanan EMR), sedangkan
> petugas lain melihat **Dirawat / Pulang**. Isinya pasien yang sama, hanya sudut pandangnya berbeda.

Pasien berstatus **Batal** tidak punya menu titik-3 — yang tampil hanya tulisan *Pasien Batal — Konfirmasi ke
Pendaftaran*. Ini mencegah petugas tidak sengaja mengisi EMR atau biaya pada pendaftaran yang sudah dibatalkan.

---

## 3. Mendaftarkan pasien langsung

Tombol **Pendaftaran Rawat Inap** (kanan atas). Hanya akun yang berhak menambah pendaftaran (bawaan: MR, Admin,
Supervisor TU) yang melihat tombol ini. Terbuka layar **Tambah Data Rawat Inap** dengan tiga kolom.

![Form Tambah Data Rawat Inap — tiga kolom pasien, kamar, klaim](img/ri-02-form-daftar.jpg)

### Kolom 1 — Data Pasien & Dokter

| Langkah | Isi | Maksudnya |
|---|---|---|
| **Pasien Baru** | Nyalakan bila pasien baru pertama kali datang | Tidak dinyalakan = pasien lama |
| Cari pasien | Ketik No RM / nama, pilih, tekan Enter | Data pasien muncul di bagian atas form |
| **Cari Dokter DPJP RI** | Dokter yang menerima pasien | Tercatat sebagai **Penerima**. Daftar **DPJP** (Utama/Rawat Gabung) diatur kemudian di EMR, lihat [Bagian 9](09-emr-rawat-inap.md#2-pengkajian-awal-perawat) |

Pasien belum terdaftar sama sekali? Tombol **Master Pasien** (kiri bawah) membuka master pasien.

### Kolom 2 — Kamar & Bangsal

| Langkah | Isi | Maksudnya |
|---|---|---|
| **Cari Ruangan / Bed** | Ketik nama kamar, nomor bed, atau kelas | Hanya **bed kosong** yang muncul. **Bangsal** dan **kelas** ikut otomatis dari kamar yang dipilih |
| **Status RI** | Biarkan **Dirawat** | Status pulang tidak diatur di sini (lihat [Bagian 10](10-pulang-rawat-inap.md)) |
| **Cara Masuk** | Pilih sesuai asal pasien | Dipakai untuk laporan dan klaim |
| **Kenakan Biaya Admin Usia (14+)** | Nyalakan bila berlaku | Nominal diambil dari parameter rumah sakit |
| **Kasus Polisi / Medikolegal** | Nyalakan untuk kasus yang melibatkan kepolisian | Kasus KLL nanti wajib mengisi **No. Laporan Polisi** saat pulang |

### Kolom 3 — Klaim & BPJS

| Langkah | Isi | Maksudnya |
|---|---|---|
| **Jenis Klaim** | UMUM · BPJS · JASA RAHARJA · Asuransi Lain · Kronis | Menentukan siapa penanggung biaya |
| **No Referensi / Rujukan** (BPJS) | Nomor rujukan dari FKTP | Muncul hanya bila klaim BPJS |

Klik **Simpan**. Muncul pesan *"Data RI berhasil disimpan."*, pasien masuk ke Daftar Rawat Inap berstatus
**Dirawat**, dan bed yang dipilih tidak lagi ditawarkan untuk pasien lain.

> ⚠️ Kolom bertanda * wajib. Bila ada yang kosong, SIRUS menunjukkan pesan pertama yang bermasalah, mis.
> *"Bed wajib dipilih."* atau *"Dokter wajib dipilih."*

> 💡 Tombol **Simpan** ditahan sesudah diklik sekali. Jangan klik berulang saat jaringan lambat — dua klik cepat
> dulu pernah membuat pasien terdaftar ganda, sekarang klik kedua ditolak.

---

## 4. Pasien BPJS: SPRI lalu SEP

Pasien BPJS rawat inap butuh dua surat dari BPJS: **SPRI** (Surat Perintah Rawat Inap) dan **SEP** (Surat
Eligibilitas Peserta). Keduanya dibuat **sesudah** pendaftaran tersimpan.

**••• → Pendaftaran Ubah** → kolom *Klaim & BPJS* → tombol **SPRI / SEP**.

> 📷 *Gambar menyusul:* layar SPRI / SEP dengan panel status di kiri (img/ri-03-spri-sep.jpg)

Panel kiri menunjukkan status **SPRI Aktif / Belum Ada** dan **SEP Aktif / Belum Ada**, beserta urutan kerjanya:

| Langkah | Tab | Isi | Tombol |
|---|---|---|---|
| 1 | **SPRI** | Tgl rencana inap, dokter (spesialis) & **DPJP Tujuan Kontrol / Inap**, catatan | **Insert SPRI ke BPJS** |
| 2 | **SEP** | Asal rujukan, No. rujukan, diagnosa, No. telepon, **Kelas Rawat Hak** (klik **Muat Kelas Rawat dari BPJS**, atau pilih manual untuk bayi yang belum punya kartu) | — |
| 3 | **SEP** | Periksa ulang | **Buat SEP** — langsung terkirim ke BPJS |

Bila berhasil muncul *"SEP RI berhasil dibuat: …"* dan nomor SEP tampil di form pendaftaran serta di Daftar
Rawat Inap. Tombol **Cetak SEP** ada di samping nomornya.

> ⚠️ **DPJP di SEP selalu mengikuti dokter di SPRI.** Bila mencoba mengganti dokter di tab SEP, muncul
> *"DPJP SEP mengikuti dokter SPRI. Untuk mengganti dokter, ubah lewat tab SPRI."* BPJS menolak klaim bila
> DPJP di kedua surat berbeda.

> ⚠️ SPRI yang sudah punya SEP tidak bisa diubah: *"Hapus SEP terlebih dahulu sebelum mengupdate SPRI."* Urutannya:
> **Hapus SEP dari BPJS** → ubah SPRI → **Buat SEP** lagi. Menghapus SEP tidak bisa dibatalkan, jadi pastikan dulu.

SEP yang dibuat di luar SIRUS bisa ditulis di kolom **No SEP (manual)**.

---

## 5. Menu titik-3 (•••)

Kepala menu menampilkan nama pasien yang dituju, supaya tidak salah pasien. Isi menu tergantung hak akses akun.

| Menu | Untuk | Keterangan |
|---|---|---|
| **Pendaftaran Ubah** | Admisi | Mengubah data pendaftaran, SPRI/SEP. Pasien yang sudah pulang terbuka **baca saja** (*"Data RI ini sudah selesai dan tidak bisa diubah."*) |
| **Rekam Medis RI** | Dokter, perawat, penunjang, gizi | EMR rawat inap — [Bagian 9](09-emr-rawat-inap.md) |
| **Modul Dokumen** | PPA | Consent, edukasi, surat-surat — [Bagian 9 §9](09-emr-rawat-inap.md#9-modul-dokumen) |
| **Rekonsiliasi Obat** | Apoteker | Obat bawaan pasien — [Bagian 9 §7](09-emr-rawat-inap.md#7-e-resep-rekonsiliasi--automatic-stop-order) |
| **Administrasi** | Perawat, TU | Tarif & biaya pasien — dibahas di tutorial berikutnya |
| **Pindah Kamar** | Perawat, MR, TU | Langkah 6 di bawah |
| **Berkas BPJS** | Casemix, MR | SEP / klaim / RM / SKDP |
| **Kirim iDRG / INACBG**, **Coding SATUSEHAT**, **Kirim Satu Sehat**, **Cek Jumlah Record** | Casemix, admin | Dibahas di tutorial berikutnya |

> 💡 Menu yang tidak Anda lihat berarti akun Anda tidak diberi hak itu. Hak diatur admin di **Role Control**.

---

## 6. Pindah kamar

Dipakai saat pasien pindah ruangan/bed (mis. dari ruang intensif ke bangsal biasa).
Buka dari **••• → Pindah Kamar** atau tombol **Pindah Kamar** di bawah layar EMR.

![Layar Pindah Kamar — kamar sekarang, kamar baru, pilihan bed](img/ri-04-pindah-kamar.jpg)

| Langkah | Isi | Maksudnya |
|---|---|---|
| Lihat **Kamar sekarang** | Kamar & bed yang sedang ditempati | Akan ditutup pada tanggal pindah |
| **Pilih Kamar Baru** | Cari kamar tujuan | Tarif ikut terisi dari master kamar |
| **Tanggal Pindah** | Tombol jam = sekarang | Menentukan hari terakhir kamar lama dan hari pertama kamar baru |
| **Pilih Bed Tersedia** | Klik bed kosong | Bed yang terisi dicoret dan menampilkan No RI penghuninya |
| **Tarif Kamar/Hari**, **Perawatan/Hari**, **Common Service/Hari** | Periksa | Boleh dikoreksi bila ada kebijakan khusus |
| **Est. Hari** | Perkiraan lama di kamar baru | Minimal 1 |
| **Konfirmasi Pindah** | Simpan | Muncul *"Pasien berhasil dipindahkan ke … Bed …"* |

Sesudah pindah, kamar lama tercatat dengan tanggal keluar dan jumlah hari, kamar baru mulai dihitung. Riwayat
kamar inilah dasar tagihan kamar per hari, jadi **tanggal pindah harus benar**.

> ⚠️ **Paksa pilih bed terpakai** hanya untuk keadaan khusus (mis. data bed lama belum dibereskan). SIRUS
> memperingatkan *"Bed dipilih masih ditempati RI #…"* — koordinasikan dulu dengan ruangan agar satu bed tidak
> tercatat untuk dua pasien.

> 🔒 Setelah pasien berstatus **Pulang**, form Pindah Kamar **terkunci** (*"Pasien sudah pulang. Form Pindah
> Kamar terkunci."*). Kamar adalah biaya — sama seperti resep dan rincian kamar, perubahannya ditutup begitu
> tagihan rawat inap selesai. Isian klinis EMR tetap bisa dikoreksi.

> 💡 Pasien yang belum punya kamar sama sekali (mis. hasil transfer yang belum ditempatkan) menampilkan tombol
> **Assign Kamar** dengan cara isi yang sama.

Jangan lupa dokumen serah terima antar ruang: **Modul Dokumen → Pindah Antar Ruang**
([Bagian 9](09-emr-rawat-inap.md#9-modul-dokumen)).

---

## 7. Ketersediaan tempat tidur ke BPJS & Kemenkes

Menu **Rawat Inap → Sinkronisasi Tempat Tidur** mengirim jumlah bed tersedia ke Aplicares BPJS dan SIRS
Kemenkes. Pengiriman ini **manual** — tidak terjadi otomatis saat pasien masuk, pindah, atau pulang. Biasakan
mengirim setelah ada perubahan besar keterisian bed, sesuai kebijakan rumah sakit.

---

## 8. Ringkas

1. Pasien dari UGD/poli → **transfer** ([Bagian 12](12-transfer-antar-unit.md)); pasien langsung →
   **Pendaftaran Rawat Inap**
2. Pilih pasien, dokter penerima, **ruangan/bed** (kelas ikut kamar), cara masuk, jenis klaim → **Simpan**
3. BPJS: **••• → Pendaftaran Ubah → SPRI / SEP** → Insert SPRI → Buat SEP
4. Pasien siap diisi EMR: **••• → Rekam Medis RI** ([Bagian 9](09-emr-rawat-inap.md))
5. Pindah ruangan: **Pindah Kamar** dengan tanggal pindah yang benar
6. Biaya, kasir, apotek, dan klaim iDRG dibahas di tutorial berikutnya
