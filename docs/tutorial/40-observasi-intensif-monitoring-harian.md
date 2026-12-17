# Tutorial SIRUS — Bagian 40: Observasi Intensif & Monitoring Harian

> Untuk **perawat ruang intensif** (ICU, PICU, HCU), **perawat ruangan**, **dokter**, dan **casemix**. Bagian ini
> membahas cara mengisi observasi per jam termasuk isian khusus intensif (GCS E/V/M, pupil, motorik, ventilator),
> lalu melihat dan mencetak lembar **Monitoring Harian** ukuran A3 untuk kelengkapan klaim.
>
> Terkait: [Bagian 9 — EMR Rawat Inap](09-emr-rawat-inap.md) (dasar tab Observasi dan skor EWS).

Semua ruangan memakai **satu program observasi yang sama**. Bedanya hanya pilihan **Jenis Observasi**: *Umum* untuk
isian biasa, *Intensif* untuk menampilkan isian tambahan. Perawat sendiri yang memilih.

```
 Tab Observasi (EMR Rawat Inap)
   Obat, Cairan & Darah ─────┐
   Pengeluaran Cairan ───────┤
   Pemakaian Oksigen ────────┼──►  Monitoring Harian  ──►  Cetak PDF A3
   Observasi Lanjutan ───────┤     07:00 s/d 06:59
 Tab Penilaian → Nyeri ──────┘     (tersusun otomatis)
```

Lembar Monitoring Harian **tidak diisi ulang**. Isinya diambil dari catatan yang sudah Anda buat.

---

## 1. Memilih Jenis Observasi

Buka **EMR Rawat Inap** pasien → tab **Observasi** → **Observasi Lanjutan** → **Buka Observasi** →
**Isi Observasi Baru**. Di baris paling atas ada sakelar **Observasi Intensif (ICU / PICU / HCU)**.

![Tab Observasi Lanjutan — riwayat dan tombol Buka Observasi](img/obi-01-jenis.jpg)

| Sakelar | Dipakai untuk | Yang tampil |
|---|---|---|
| **Mati** (Umum) | Ruang rawat biasa | Tanda vital, cairan infus, skor EWS |
| **Nyala** (Intensif) | Pasien yang dipantau ketat | Semua isian Umum **ditambah** bagian *Khusus Intensif* dan *Ventilator* |

- Pasien yang belum pernah diobservasi mulai dari **Umum**.
- Sesudah itu pilihan mengikuti **observasi terakhir pasien tersebut**. Di ICU cukup nyalakan satu kali.
- Saat pasien pindah ke ruang biasa, matikan sakelarnya pada observasi pertama di ruang baru. Catatan intensif
  sebelumnya tetap tersimpan.

> ⚠️ Mengganti sakelar ini **mengosongkan** isian *Khusus Intensif* yang belum disimpan. Tentukan dahulu,
> baru mengisi.

---

## 2. Mengisi observasi intensif

![Isian observasi jenis Intensif](img/obi-02-isian.jpg)

### Langkah mengisi

1. Pastikan sakelar **Observasi Intensif** menyala.
2. Isi baris **Skor EWS**: penggunaan oksigen dan tingkat kesadaran (bertanda \*). Varian EWS mengikuti umur pasien.
3. Isi **Waktu Pemeriksaan**. Tombol jam mengisi waktu sekarang; ubah manual bila mencatat jam yang sudah lewat.
4. Isi **Cairan** dan **Tetesan** infus yang sedang berjalan, lalu tanda vital. **Tensi, nadi, nafas, suhu, dan SpO2
   wajib diisi**; GDA dan GCS boleh kosong.
5. Isi bagian **Khusus Intensif** sesuai yang diperiksa ([tabel di bawah](#3-arti-tiap-isian-khusus-intensif)).
6. Isi **Ventilator** bila pasien memakainya ([§4](#4-mengisi-ventilator)).
7. Tekan **Enter** di isian terakhir, atau klik **Simpan** di kanan bawah. Jendela menutup setelah tersimpan.

**Enter** memindahkan kursor ke isian berikutnya. Di kolom GCS, Enter berlanjut ke bagian Khusus Intensif; di isian
ventilator terakhir (*Ftot*), Enter langsung **menyimpan**.

> 💡 Semua isian Khusus Intensif dan Ventilator **tidak wajib**. Isi yang diperiksa pada jam itu saja dan kosongkan
> sisanya. Isian kosong tidak ikut disimpan.

---

## 3. Arti tiap isian Khusus Intensif

| Isian | Cara mengisi | Batas |
|---|---|---|
| **GCS E (mata)** | 4 Spontan · 3 Terhadap suara · 2 Terhadap nyeri · 1 Tidak ada | — |
| **GCS V (verbal)** | 5 Orientasi baik · 4 Bingung · 3 Kata tidak tepat · 2 Suara tanpa arti · 1 Tidak ada · **T Terintubasi** | — |
| **GCS M (motorik)** | 6 Menurut perintah · 5 Melokalisir nyeri · 4 Menarik dari nyeri · 3 Fleksi abnormal · 2 Ekstensi · 1 Tidak ada | — |
| **Pupil kanan / kiri (mm)** | Ukuran pupil dalam milimeter, boleh setengah (mis. 2.5) | 1–10 |
| **Reaksi kanan / kiri** | **+** reaktif · **-** tidak reaktif | — |
| **Posisi** | 1 Miring kanan · 2 Miring kiri · 3 Telentang | — |
| **Motorik superior / inferior** | Kekuatan otot lengan (superior) dan tungkai (inferior), kanan dan kiri | 0–5 |
| **CVP (cmH2O)** | Angka hasil ukur | -20 sampai 60 |
| **EKG** | Irama atau gambaran EKG, mis. *Sinus rhythm* | 100 huruf |

### GCS dihitung otomatis

Begitu **E, V, dan M** terisi, kotak **GCS** di baris tanda vital terisi jumlahnya dan terkunci. Contoh: E3 V4 M6 = **13**.

- Bila salah satu dari E, V, M diisi, **ketiganya wajib** diisi.
- Pasien **terintubasi**: pilih **V = T**. Total GCS dikosongkan karena respon verbal tidak dapat dinilai, tetapi
  rinciannya tetap tersimpan dan tercetak (mis. *3-T-5*).

---

## 4. Mengisi ventilator

![Isian Khusus Intensif dan Ventilator](img/obi-03-ventilator.jpg)

| Isian | Keterangan | Batas |
|---|---|---|
| **Modus ventilasi** | Mis. SIMV, CPAP | 30 huruf |
| **FiO2** | Persen oksigen. Tulis **50**, bukan 0.5 | 21–100 |
| **Tidal volume / flow** | Setelan volume atau aliran | 30 huruf |
| **PEEP** | cmH2O | 0–50 |
| **Rate** | Frekuensi setelan mesin, x/menit | 0–150 |
| **I : E ratio** | Mis. 1:2 | 30 huruf |
| **VTe** | Volume tidal ekspirasi, mL | 0–3000 |
| **MV** | *Minute volume*, liter/menit | 0–60 |
| **Ftot** | Frekuensi nafas total, x/menit | 0–150 |

**Salin setelan.** Bila pasien sudah punya catatan ventilator, tombol **Salin setelan (tanggal jam)** muncul di samping
judul *Ventilator*. Klik untuk mengisi semua kolom dari catatan ventilator terakhir, lalu ubah yang berbeda.

> ⚠️ Yang disalin termasuk **VTe, MV, dan Ftot**, yaitu hasil ukur yang berubah tiap jam. Selalu cocokkan dengan layar
> ventilator sebelum menyimpan.

---

## 5. Memeriksa riwayat & memperbaiki salah isi

Catatan tampil di kartu **Observasi Lanjutan**, terbaru di atas. Catatan intensif bertanda **Intensif**; **klik barisnya**
untuk melihat isian tambahannya dan rincian skor EWS. Untuk menghapus, buka lewat **Buka Observasi**.

![Riwayat observasi bertanda Intensif](img/obi-04-riwayat.jpg)

Catatan yang sudah disimpan **tidak bisa diedit**. Bila salah: hapus dengan tombol merah (ada konfirmasi), lalu isi ulang
dengan **waktu pemeriksaan yang sama**. Tambah dan hapus tercatat di Log Aktivitas.

| Pesan | Artinya | Yang dilakukan |
|---|---|---|
| *FiO2 harus antara 21 dan 100.* | Angka di luar batas wajar | Periksa salah ketik |
| *GCS M (motorik) wajib diisi.* | E atau V terisi, M belum | Lengkapi E, V, M, atau kosongkan ketiganya |
| *Waktu pemeriksaan sudah ada.* | Sudah ada catatan pada waktu yang sama persis | Ubah waktunya, atau hapus catatan lama |

---

## 6. Melihat Monitoring Harian

Klik **Monitoring Harian**, tab paling kanan di tab Observasi. Lembar terbuka di jendela tersendiri; tab yang sedang
Anda isi tidak berpindah.

![Jendela Monitoring Harian](img/obi-05-monitoring.jpg)

- **Satu lembar = satu hari observasi**, pukul **07:00 sampai 06:59 besoknya**. Catatan pukul 02:00 tanggal 20 masuk ke
  lembar tanggal **19**.
- Kolom **7** berisi catatan pukul 07:00–07:59, dan seterusnya. Kolom **24** = pukul 00:00–00:59.
- Ganti hari dengan **Hari sebelumnya**, **Hari berikutnya**, atau pilihan tanggal.

### Dari mana isinya

| Bagian lembar | Diambil dari |
|---|---|
| Grafik & angka nafas, suhu, tekanan darah, nadi | Observasi Lanjutan |
| **MAP** | Dihitung otomatis dari tekanan darah |
| Gula darah, GCS, SpO2 | Observasi Lanjutan |
| CVP, EKG, posisi, pupil, kekuatan motorik, ventilator | Observasi Lanjutan jenis **Intensif** |
| Cairan masuk: koloid / kristaloid | **Cairan** dan **Tetesan** di Observasi Lanjutan |
| Cairan keluar, jumlah & kumulatif | Pengeluaran Cairan |
| Terapi oksigen | Pemakaian Oksigen |
| Skala nyeri | Tab Penilaian → Penilaian Nyeri |
| Obat-obatan (pukul & dosis) | Obat, Cairan & Darah |

![Halaman 2: motorik, ventilator, dan obat](img/obi-06-halaman-2.jpg)

### Yang perlu dipahami saat membaca

- Baris khusus intensif **hanya tampil** pada hari yang punya catatan jenis *Intensif*. Pada hari lain lembarnya lebih
  ringkas.
- Bila satu jam berisi beberapa catatan, angka di kolom memakai yang **terakhir**. Grafik menampilkan semuanya.
- Angka **0** pada tanda vital dianggap *tidak diperiksa* dan tidak dicetak.
- Teks EKG yang panjang ditandai **\*** di kolom jam; teks lengkapnya ada di **halaman 2**.
- Supaya volume cairan keluar masuk ke baris yang benar, tulis **Jenis Output** dengan kata *urine*, *muntah*, *NGT*, atau
  *drain*. Selain itu masuk ke **Lain-lain**.

> ⚠️ **Cairan masuk dalam cc** dan **balance cairan** belum dihitung SIRUS: yang dicatat baru tetesan. Baris Oral,
> NGT/Sonde, Jumlah masuk, Kumulatif masuk, dan kotak Input/Exces/Defisit dicetak **kosong** untuk ditulis tangan. Di
> layar baris ini bertanda oranye *belum ada isiannya*; tandanya tidak ikut tercetak.

---

## 7. Mencetak

1. Pilih tanggalnya dan periksa isinya di layar. Isi di layar **sama** dengan hasil cetak.
2. Klik **Cetak PDF**. Berkas PDF terunduh, satu berkas untuk satu hari.
3. Cetak di kertas **A3 mendatar** (*landscape*), skala **100% / ukuran sebenarnya**. Umumnya 2 halaman, bisa dicetak
   bolak-balik.
4. Lengkapi kolom **Paraf Dokter** dengan tanda tangan basah.

Untuk klaim, ulangi untuk setiap hari rawat yang diperlukan.

> 💡 Ada jam yang kosong? Lengkapi dahulu di tab Observasi dengan waktu pemeriksaan yang sebenarnya, lalu buka lagi
> Monitoring Harian. Lembar selalu disusun dari data terbaru.

---

## 8. Ringkas: urutan kerja per jam

1. EMR Rawat Inap → **Observasi** → **Observasi Lanjutan**; pastikan jenisnya *Intensif*.
2. Isi EWS, waktu, cairan, dan tanda vital → Khusus Intensif → Ventilator (pakai **Salin setelan**) → **Enter** menyimpan.
3. Catat obat dan transfusi di **Obat, Cairan & Darah** dan urine/drain di **Pengeluaran Cairan** saat kejadiannya.
4. Perubahan alat oksigen dicatat di **Pemakaian Oksigen**.
5. Akhir shift: buka **Monitoring Harian** dan periksa kolom jam yang masih kosong.
