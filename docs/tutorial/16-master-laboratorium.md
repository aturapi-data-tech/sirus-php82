# Tutorial SIRUS — Bagian 16: Master Laboratorium

> Untuk **kepala/supervisor laboratorium** dan **admin** yang menyiapkan daftar pemeriksaan lab: kategori, item,
> paket, **nilai rujukan**, nilai kritis, tarif, reagen, kode alat, dan kode **LOINC** untuk SATUSEHAT.
> Isinya menentukan apa yang bisa diorder dokter, bagaimana hasil ditandai Tinggi/Rendah, dan berapa yang ditagih.
>
> Sebelumnya: [Bagian 15 — Master Kamar](15-master-kamar.md). Pemakaiannya di pelayanan:
> [Bagian 4 — Laboratorium](04-laboratorium.md).

Menu **Master Laboratorium → Master Laboratorium**. Layar dibagi dua: **Kategori Lab** di kiri, **item
pemeriksaan** kategori terpilih di kanan (kolom **Mapping · Tarif · Nilai Rujukan**).

![Master Laboratorium — kategori di kiri, item di kanan dengan kolom Nilai Rujukan](img/mst-16-lab-daftar.jpg)

---

## 1. Susunan data lab

```
 Kategori (HEMATOLOGI, KIMIA KLINIK, URINALISA, SEROLOGI, …)
   └─ Item yang bisa diorder  (mis. DARAH LENGKAP — punya tarif)
        └─ Item anggota paket (mis. Hemoglobin, Leukosit, … — tiap baris hasil)
```

| Jenis item | Muncul di daftar order dokter? | Muncul di lembar hasil? |
|---|---|---|
| **Item biasa / paket induk** (Bagian dari Panel = **Tidak**) | Ya | Ya |
| **Anggota paket** (Bagian dari Panel = **Ya**) | Tidak — ikut otomatis saat induknya diorder | Ya, berurutan menurut **Urutan di Hasil** |

> ⚠️ **Tarif paket:** saat order, tarif induk **dan** tarif setiap anggotanya ikut dijumlahkan. Taruh tarif di
> **paket induk** saja dan biarkan tarif anggota **0** — kalau tidak, pasien tertagih dua kali.

---

## 2. Kategori

Klik **Tambah Kategori Lab**: **ID Kategori**, **Urutan (Seq)** (urutan tampil di hasil), **Nama Kategori**
(wajib, maks. 50). Kategori yang masih berisi item tidak bisa dihapus.

---

## 3. Item pemeriksaan

Pilih kategori → **Tambah Pemeriksaan Lab**. Form punya empat tab: **Pemeriksaan · Nilai Rujukan · Tarif & Reagen ·
Mapping Alat & SATUSEHAT**. Simpan sekali di akhir; bila ada isian merah di tab lain, pesannya: *"… Periksa isian
yang ditandai merah."*

### 3.1 Tab Pemeriksaan

| Kolom | Isi | Maksudnya |
|---|---|---|
| **Kode Pemeriksaan** (wajib, maks. 10) | Ketik, atau tombol **Generate** (kode unik dari nama) | Kunci item; tidak bisa diubah |
| **Nama Pemeriksaan (Parameter)** (wajib) | Mis. HEMOGLOBIN | Nama yang tampil di hasil lab pasien |
| **Bagian dari Panel / Paket** | Ya / Tidak | **Ya** = anggota paket (lihat §1) |
| **Panel / Paket Induk** | Cari nama paket | Muncul bila Ya; paket yang menaungi item ini |
| **Urutan di Hasil** | Angka | Posisi baris di layar & cetakan hasil |
| **Tampil di Hasil** | Tampil / Disembunyikan | Mati = tidak tampil di hasil & cetakan (mis. item judul) |

### 3.2 Tab Nilai Rujukan — pilih jenis hasil

Kolom **Jenis Hasil & Nilai Rujukan** menentukan cara SIRUS menilai hasil:

| Pilihan | Untuk | Cara menilai |
|---|---|---|
| **Kuantitatif (rentang angka bawah - atas)** | Hasil angka: Hb, gula darah, kreatinin | Di bawah batas → **Rendah**, di atas → **Tinggi** |
| **Kualitatif (teks, mis. NEGATIF / POSITIF)** | Hasil kata | Hasil berbeda dari nilai rujukan → **Abnormal** |
| **Semikuantitatif (skor / kategori berlabel)** | Skor atau label bertingkat: TUBEX, Widal, dipstik urine | Dicocokkan ke tabel kategori → Normal / Borderline / Abnormal |

![Tab Nilai Rujukan jenis Kuantitatif dengan Ambang Nilai Kritis](img/mst-16-lab-kuantitatif.jpg)

**A. Kuantitatif**

| Kolom | Isi | Catatan |
|---|---|---|
| **Laki-laki** — Batas Bawah / Batas Atas | Mis. 13 / 18 | Dipakai untuk pasien laki-laki |
| **Perempuan** — Batas Bawah / Batas Atas | Mis. 12 / 16 | Dipakai untuk pasien perempuan |
| **Anak** — Batas Bawah / Batas Atas | Opsional | Tersimpan & tampil di master; penilaian otomatis saat ini hanya membedakan laki-laki/perempuan |
| **Nilai Kritis (Critical Value)** | Nyalakan *Tandai hasil kritis…* | Memunculkan blok **Ambang Nilai Kritis** |
| **Ambang Nilai Kritis** — Laki-laki / Perempuan / Anak (Bawah - Atas) | Lebih ekstrem dari batas rujukan, mis. Kalium kritis < 2.5 atau > 6.5 | Hasil melewati ambang ditandai **NILAI KRITIS** (merah) dan masuk Laporan Nilai Kritis |
| **Satuan Hasil (UCUM)** | g/dL, mg/dL, %, 10*3/uL | Tampil di belakang angka hasil; ikut dikirim ke SATUSEHAT |
| **Faktor Konversi Satuan Alat** | Mis. 10 | Hasil dari alat dibagi nilai ini saat simpan, dikali kembali saat tampil |

> 💡 Batas rujukan dan ambang kritis diisi dalam **satuan yang sama dengan angka yang diketik petugas**. Item
> bernilai kritis tetapi ambangnya belum diisi tetap diberi tanda bila hasilnya Tinggi/Rendah, tetapi **tidak**
> masuk Laporan Nilai Kritis — isi ambangnya bersama dokter patologi klinik.

**B. Kualitatif**

| Kolom | Isi | Catatan |
|---|---|---|
| **Nilai Rujukan Laki-laki** | Mis. NEGATIF | Tampil di kolom Nilai Rujukan hasil |
| **Nilai Rujukan Perempuan** | Mis. NEGATIF | Biasanya sama dengan laki-laki |
| **Satuan Hasil (UCUM)** | Bila ada | — |

Hasil dibandingkan tanpa peduli huruf besar-kecil ("negatif" = "NEGATIF"). Hasil lain → **Abnormal**. Tuliskan nilai
rujukan berupa **kata** (NEGATIF, NON-REACTIVE); rentang seperti "0-3" lebih tepat memakai Semikuantitatif.

**C. Semikuantitatif**

Isi tabel kategori dengan **Tambah Kategori**. Kolom: **Teks Hasil · Min · Max · Label · Status · Kritis**.

![Tabel kategori Semikuantitatif untuk TUBEX](img/mst-16-lab-semikuantitatif.jpg)

| Aturan | Contoh |
|---|---|
| Tiap baris diisi **Teks Hasil** ATAU **Min/Max** | Baris teks: `NEGATIF\|NEG\|-` · baris angka: Min 0 Max 2 |
| Beberapa pilihan teks dipisah `\|`; `*` = apa saja ("selain di atas") | `+1\|+2\|+3` |
| Baris dicocokkan **dari atas**; yang pertama cocok dipakai | Taruh baris paling khusus di atas |
| **Pilihan pertama** tiap Teks Hasil = penulisan baku | "neg" disimpan sebagai NEGATIF; muncul sebagai pilihan saat input hasil |
| Angka diambil dari hasil | "SKOR : 2" → 2, "1/200" → 200, "1-2" → 2; batas Min/Max termasuk |
| **Label** = yang tampil di hasil; **Status** = Normal / Borderline / Abnormal | Normal tanpa tanda, Borderline kuning, Abnormal oranye |
| **Kritis** dicentang | Hasil di kategori itu ditandai NILAI KRITIS |

Contoh TUBEX:

| Teks Hasil | Min | Max | Label | Status |
|---|---|---|---|---|
| | 0 | 2 | NEGATIF | Normal |
| | 3 | 3 | BORDERLINE | Borderline |
| | 4 | | POSITIF | Abnormal |

Kolom **Nilai Rujukan di Cetakan** (maks. 100 karakter) berisi teks yang tercetak; klik **Isi dari Kategori** untuk
membuatnya otomatis, mis. `0-2 NEGATIF ; 3 BORDERLINE ; >= 4 POSITIF`.

> 💡 Bila semua baris Teks Hasil tanpa `*`, isian hasil di layar petugas lab berubah menjadi **pilihan tertutup**
> (dropdown) — petugas tidak bisa salah ketik.

> ⚠️ Mengganti jenis dari Semikuantitatif ke jenis lain menghapus baris kategori saat disimpan (*"Baris kategori
> item ini akan dihapus saat disimpan."*).

### 3.3 Tab Tarif & Reagen

| Kolom | Isi | Dipakai untuk |
|---|---|---|
| **Tarif Pemeriksaan** | Rupiah | **Biaya tagihan pasien**. Disalin saat order; masuk tagihan kunjungan saat petugas lab menekan **Proses Administrasi** |
| **Status Pemeriksaan** | **Aktif** / **Nonaktif** | Nonaktif = **hilang dari daftar order** lab (EMR & layar lab); badge merah di daftar master |
| **Reagen / BHP (opsional)** | Cari produk di master obat & barang | Reagen yang terpakai; **Kosongkan** bila tidak ada |
| **Kebutuhan Reagen per Tes** | Angka, dalam satuan reagen | Perhitungan stok reagen |

Tarif berlaku sama untuk semua jenis klaim dan semua jalur (RJ, UGD, RI). Tarif 0 = pemeriksaan gratis di tagihan.

### 3.4 Tab Mapping Alat & SATUSEHAT

| Kolom | Isi | Dipakai untuk |
|---|---|---|
| **Kode Parameter Alat (Analyzer)** | Kode dari alat, mis. HGB, WBC, RBC | Mencocokkan hasil kiriman alat (Mindray dll.) ke item ini |
| **Kode LOINC (SATUSEHAT)** | Ketik nama pemeriksaan atau kode, pilih | Kode hasil lab yang dikirim ke SATUSEHAT |
| Tombol **Cek Kode LOINC** | — | Memastikan kode ada dan menampilkan artinya |

![Tab Mapping Alat & SATUSEHAT dengan hasil Cek Kode LOINC](img/mst-16-lab-loinc.jpg)

| Hasil cek | Tindakan |
|---|---|
| **Kode ada di LOINC** + *Arti kode …* | Bandingkan artinya dengan pemeriksaan ini; kode yang artinya salah tetap terkirim sebagai pemeriksaan lain |
| **Kode tidak ada di LOINC** | Ganti — kemungkinan besar ditolak saat kirim |
| **Belum bisa dicek** | Server kode tidak merespons; coba lagi nanti |

Item tanpa LOINC **dilewati** saat hasil lab dikirim ke SATUSEHAT. Pakai filter **Semua belum LOINC** di daftar item
untuk melihat sisanya. Kamus kode yang sudah pernah dicari tersimpan di **Master LOINC** ([Bagian 13 §3.5](13-urutan-master.md)).

---

## 4. Contoh isian

| Item | Jenis | Isian kunci |
|---|---|---|
| DARAH LENGKAP | Paket induk | Bagian dari Panel: Tidak · Tarif: tarif paket · Tampil di Hasil: sesuai kebutuhan |
| HEMOGLOBIN | Anggota DARAH LENGKAP, Kuantitatif | L 13–18, P 12–16 · g/dL · Kode alat HGB · Tarif 0 · LOINC |
| KALIUM | Kuantitatif + kritis | 3.5–5.5 mEq/L · Nilai Kritis aktif · ambang 2.5 / 6.5 |
| HBsAg | Kualitatif | Nilai rujukan NON-REACTIVE (L & P) |
| TUBEX | Semikuantitatif | Tabel 0–2 NEGATIF · 3 BORDERLINE · ≥ 4 POSITIF |

---

## 5. Pesan yang sering muncul

| Pesan | Artinya / tindakan |
|---|---|
| *"Periksa baris Kategori Hasil yang ditandai merah."* | Ada baris kategori yang tidak lengkap (Teks Hasil atau Min/Max, dan Label) |
| *"Tabel kategori nilai rujukan belum dibuat di database ini…"* | Hubungi IT — skrip database untuk Semikuantitatif belum dijalankan |
| *"Isi kode LOINC dulu sebelum dicek."* | Pilih kode dulu |
| *"Pemeriksaan tidak bisa dihapus karena masih dipakai di data lain."* | Item sudah pernah diorder; jangan dihapus |

---

## 6. Ceklis singkat

- [ ] Setiap item yang bisa diorder punya **tarif**; anggota paket bertarif 0
- [ ] Setiap item hasil punya **jenis nilai rujukan** yang tepat dan **satuan**
- [ ] Item Kuantitatif: batas **L dan P** terisi; item kritis: **ambang** terisi
- [ ] Item yang dikirim alat: **Kode Parameter Alat** sama persis dengan kode di alat
- [ ] **LOINC** terisi & dicek, mulai dari pemeriksaan paling sering
- [ ] Uji: order satu paket dari EMR, isi hasil, lihat tanda Tinggi/Rendah dan total biaya di Administrasi

Lanjut: [Bagian 17 — Master Obat](17-master-obat.md).
