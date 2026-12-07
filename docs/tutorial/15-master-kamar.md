# Tutorial SIRUS — Bagian 15: Master Kamar & Tempat Tidur

> Untuk **admin** dan **kepala ruangan / manajer** yang menyiapkan kelas, bangsal, kamar, bed, dan tarif kamar rawat
> inap, serta pelaporannya ke BPJS (Aplicares), Kemenkes (SIRS), dan SATUSEHAT.
>
> Sebelumnya: [Bagian 14 — Master Dokter & Poli](14-master-dokter-poli.md). Pemakaiannya di pelayanan:
> [Bagian 8 — Admisi Rawat Inap](08-admisi-rawat-inap.md).

Data kamar tersusun bertingkat. Isi dari atas ke bawah:

```
 Kelas Rawat (VIP, Kelas 1, 2, 3, …)        ← Master Kelas Rawat
   └─ Bangsal (gedung / ruangan)            ← Master Kamar, panel kiri
        └─ Kamar  (punya kelas + tarif)     ← Master Kamar, panel kanan
             └─ Bed / tempat tidur          ← Master Kamar, di bawah kamar
```

Saat admisi, petugas mencari **bed kosong**. Sebuah bed hanya muncul bila **kamarnya Aktif**, **punya kelas**, dan
bed itu **belum ditempati** pasien yang masih dirawat. Kamar tanpa bed tidak akan pernah muncul.

---

## 1. Master Kelas Rawat

Menu **Master Pelayanan → Master Kelas Rawat** → **Tambah Data Kelas Rawat Baru**.

| Kolom | Isi | Dipakai untuk |
|---|---|---|
| **ID Kelas** | Nomor kelas | Kunci kelas |
| **Nama Kelas** (wajib, maks. 20 huruf) | Mis. VIP, KELAS 1, KELAS 3, ICU | Tampil di admisi & cetakan |

Kelas dipakai di tiga tempat lain, jadi **lengkapi daftar kelas lebih dulu**:

- Kamar (setiap kamar wajib punya kelas — §3);
- tarif **Visit & Konsul** dokter per kelas ([Bagian 14 §3.2](14-master-dokter-poli.md));
- tarif **Jasa Medis** & **Jasa Dokter** per kelas ([Bagian 18](18-master-jasa-tindakan.md)).

Kelas yang sudah dipakai kamar tidak bisa dihapus (*"Kelas tidak bisa dihapus karena masih dipakai pada data kamar."*).

---

## 2. Bangsal

Menu **Master Pelayanan → Master Kamar**. Layar dibagi dua: **bangsal** di kiri, **kamar & bed** di kanan. Di atas
ada ringkasan **Keseluruhan**: jumlah kamar dan tempat tidur aktif seluruh rumah sakit.

Klik **Tambah Data Bangsal Baru**:

| Kolom | Isi | Keterangan |
|---|---|---|
| **ID Bangsal** (wajib, maks. 5) | Kode bangsal | Tidak bisa diubah setelah disimpan |
| **Urutan (Seq)** | Angka urutan tampil | Opsional |
| **Nama Bangsal** (wajib, maks. 25) | Mis. MELATI, ICU, PERINA | Tampil di daftar rawat inap & cetakan |
| **Kode SL** | Kode 3 huruf | Opsional |
| **Bed Bangsal** | Angka | Opsional, sebagai catatan |

Klik baris bangsal untuk membuka daftar kamarnya di panel kanan. Bangsal yang masih punya kamar tidak bisa dihapus.

![Master Kamar — bangsal terpilih di kiri, kamar & bed di kanan](img/mst-15-kamar-daftar.jpg)

---

## 3. Kamar

Pilih bangsal → **Tambah Data Kamar Baru**.

| Kolom | Isi | Dipakai untuk |
|---|---|---|
| **ID Kamar** (wajib, maks. 5) | Kode kamar | Kunci kamar; digabung dengan No Bed sebagai kode tempat tidur |
| **Status** | **Aktif** / **Non Aktif** | Kamar Non Aktif tidak ditawarkan saat admisi |
| **Nama Kamar** (wajib, maks. 25) | Mis. MELATI 01 | Tampil di admisi, display, cetakan |
| **Kelas** (wajib) | Pilih kelas | Menentukan tarif visit/konsul/jasa per kelas & kelas BPJS |
| **Tarif Kamar** | Rupiah per hari | Pos **kamar** di tagihan rawat inap |
| **Tarif Perawatan** | Rupiah per hari | Pos **perawatan** |
| **Pelayanan Umum** | Rupiah per hari | Pos **pelayanan umum** |

**Cara tarif kamar ditagih:** saat pasien masuk (admisi) atau **pindah kamar**, ketiga tarif kamar tujuan **disalin**
ke riwayat kamar pasien. Tagihan = tarif × jumlah hari di kamar itu, dijumlahkan untuk semua kamar yang pernah
ditempati. Akibatnya:

- Mengubah tarif kamar tidak mengubah pasien yang sedang dirawat di kamar itu (tarifnya sudah tersalin).
- Tarif kamar **tidak dibedakan Umum/BPJS** — satu angka untuk semua jenis klaim.
- Tarif kosong = Rp 0 di tagihan kamar, tanpa peringatan.

![Form Ubah Data Kamar — kiri info & tarif, kanan mapping SATUSEHAT/Aplicares/SIRS](img/mst-15-kamar-form.jpg)

### 3.1 Mapping SATUSEHAT, Aplicares, SIRS (mode Ubah)

Mapping layanan luar hanya muncul saat **mengubah** kamar yang sudah tersimpan. Jadi: simpan kamar dulu, lalu buka
lagi dengan tombol edit. Kolom kanan berisi tiga blok:

| Blok | Langkah | Hasilnya |
|---|---|---|
| **Room UUID (Location)** | Klik **Daftarkan** | Kamar terdaftar sebagai *Location* SATUSEHAT — dipakai sebagai lokasi kunjungan rawat inap yang dikirim |
| **Mapping Aplicares BPJS** | **Tarik Data Aplicares** → pilih kode kelas BPJS dari daftar → isi **Kapasitas**, **Tersedia**, **Pria**, **Wanita**, **Campuran** → **Daftarkan / Update ke Aplicares** | Ketersediaan tempat tidur tampil di aplikasi BPJS |
| **Mapping SIRS Kemenkes** | **Tarik Data SIRS** → pilih **Tipe Tempat Tidur SIRS** → isi **Jml Ruang**, **Jumlah Bed**, **Terpakai** (+ **Ruang COVID** bila perlu) → **Kirim Data ke SIRS Kemenkes** | Laporan tempat tidur ke Kemenkes; **ID Record SIRS** terisi otomatis. Berikutnya tombolnya menjadi **Perbarui Data di SIRS** |

| Pesan | Artinya |
|---|---|
| *"Isi ID & Nama Kamar dulu sebelum daftarkan UUID."* | Lengkapi lalu ulangi |
| *"Simpan kamar dan isi Kode Aplicares terlebih dahulu."* | Pilih kode kelas BPJS dulu |
| *"Isi SIRS id_tt terlebih dahulu."* | Pilih Tipe Tempat Tidur SIRS dulu |
| *"Ruangan berhasil didaftarkan ke Aplicares & disimpan."* | Selesai |

> 💡 Filter **Semua belum Location** di panel kamar menampilkan kamar yang UUID-nya masih kosong.

Kamar yang masih punya bed, atau sudah pernah dipakai pasien rawat inap, tidak bisa dihapus — ubah **Status**
menjadi **Non Aktif**.

---

## 4. Bed / tempat tidur

Di kartu kamar (panel kanan) klik **Tambah Bed**:

| Kolom | Isi | Keterangan |
|---|---|---|
| **No Bed** (wajib, maks. 5) | Mis. A, B, 1, 2 | Unik di dalam kamar |
| **Kamar** | Terisi otomatis | Tidak bisa diubah |
| **Keterangan Bed** | Opsional | Catatan, mis. "dekat jendela" |

![Kartu kamar dengan daftar bed dan tombol Tambah Bed](img/mst-15-bed.jpg)

Jumlah bed per kamar inilah yang dihitung sebagai kapasitas di ringkasan dan dibandingkan dengan data Aplicares.

---

## 5. Tab Aplicares BPJS, SIRS Kemenkes, dan SATUSEHAT

Di bagian atas halaman Master Kamar ada empat tab: **Master Bangsal** (bangsal → kamar → bed, layar awal),
**Aplicares BPJS**, **SIRS Kemenkes**, dan **SATUSEHAT**. Tiga tab terakhir mengelola **semua kamar
sekaligus** — dipakai saat pertama kali mendaftarkan seluruh ruangan, atau saat audit berkala.

> 📷 *Gambar menyusul:* tab Aplicares BPJS di halaman Master Kamar (img/mst-15-aplicares-sirs.jpg)

| Langkah | Isi | Maksudnya |
|---|---|---|
| 1 | Pilih tab **Aplicares BPJS** atau **SIRS Kemenkes** | Dua layanan, cara sama |
| 2 | **Ambil Data Aplicares** / **Ambil Data SIRS** | Menarik daftar yang sudah terdaftar online |
| 3 | Baca ringkasan dan tabel **Pemetaan Kamar SIRUS ⇄ …** | Status cocok / belum / putus per kamar |
| 4 | **Sinkronkan dari Master Kamar** → Susun Rencana → centang → Jalankan | Master kamar SIRUS jadi acuan; data online menyesuaikan |
| 5 | Tab **SATUSEHAT** → Ambil Data | Melihat Location kamar di SATUSEHAT dan pemetaannya |

> ⚠️ Tombol **Hapus Semua dari Aplicares / SIRS** menghapus data online di BPJS/Kemenkes. Pakai hanya bila diminta
> petugas BPJS/Dinkes, misalnya saat pendaftaran ulang total.

---

## 6. Ceklis singkat

- [ ] Semua kelas rawat sudah ada sebelum kamar dibuat
- [ ] Setiap kamar aktif punya **kelas**, **minimal satu bed**, dan **tiga tarif** sesuai SK
- [ ] Kamar yang tidak dipakai berstatus **Non Aktif** (bukan dihapus)
- [ ] Setiap kamar aktif punya **Room UUID**
- [ ] Aplicares & SIRS: tidak ada kamar aktif "belum terdaftar", kapasitas online = jumlah bed lokal
- [ ] Uji: buka **Tambah Data Rawat Inap**, cari nama kamar → bed kosong muncul dengan kelas yang benar

Lanjut: [Bagian 16 — Master Laboratorium](16-master-laboratorium.md).
