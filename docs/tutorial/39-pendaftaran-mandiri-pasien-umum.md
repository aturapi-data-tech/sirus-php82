# Tutorial SIRUS — Bagian 39: Pendaftaran Mandiri Pasien Umum

> Untuk petugas **pendaftaran / loket** (**MR**, **TU**, **Supervisor TU**). Bagian ini membahas booking poli
> secara mandiri oleh **pasien umum** (bukan BPJS), alurnya mirip Mobile JKN, lalu **check-in oleh
> petugas** di halaman Booking Rawat Jalan.
>
> Terkait: [Bagian 1 — Pendaftaran Rawat Jalan](01-pendaftaran-rawat-jalan.md) ·
> [Bagian 38 — Rekam Medis Saya](38-rekam-medis-saya.md) (halaman publik lain dengan verifikasi NIK + tanggal lahir).

Pasien umum yang sudah pernah berobat bisa memesan jadwal poli dari HP tanpa antre di loket. Hasilnya
adalah **kode booking** dan **nomor antrean**. Pada hari periksa, pasien datang ke loket dan petugas melakukan
**Checkin**. Saat itulah kunjungan RJ benar-benar terdaftar.

---

## 1. Siapa yang bisa memakai

| Bisa | Tidak bisa (arahkan ke loket) |
|---|---|
| Pasien **lama**, NIK dan tanggal lahirnya sudah tercatat di master pasien | Pasien **baru** (belum punya No RM) |
| Poli dan dokter yang punya **kode BPJS** di master, spesialis maupun bukan | Poli **tanpa kode BPJS**: tidak tampil di pilihan |
| Klaim **umum** (bayar sendiri) | Pasien **BPJS**: tetap memakai Mobile JKN |
| | Pasien yang datanya **ganda** di master (satu NIK, beberapa No RM) |

---

## 2. Alur pasien

Halaman publik: `/pendaftaran-mandiri`. Belum ditautkan dari halaman depan SIRUS; alamatnya dibagikan langsung
ke pasien.

1. **Verifikasi.** Pasien mengisi **NIK** dan **tanggal lahir** sebagai 8 angka tanpa garis miring (ddmmyyyy, mis. `31011980`).

   ![Form verifikasi Pendaftaran Mandiri](img/pdm-01-verifikasi.jpg)

   - Data tidak ditemukan: diminta daftar di loket bila pasien baru.
   - Data ganda: diminta menghubungi petugas.
2. **Pilih jadwal.** Di atas form tampil identitas: nama **tersamar**, **No RM**, **tanggal lahir**, dan
   **desa/kecamatan**, supaya pasien yakin datanya benar. Bila bukan dirinya, pasien menekan **Bukan saya**.
   Lalu pasien memilih:
   - **Poli** (semua poli yang punya kode BPJS, ada jadwal atau tidak);
   - **Tanggal periksa**: paling cepat **H+1**, paling lambat **H+35**. Bila hari itu tidak ada praktek, muncul
     *"Tidak ada jadwal dokter pada tanggal ini."* dan tombol **Buat Booking** tidak tampil;
   - **Dokter**: tampil jam praktek dan **sisa kuota**. Dokter yang kuotanya habis bertanda **Penuh**.

   ![Memilih poli, tanggal, dan dokter](img/pdm-02-pilih-jadwal.jpg)

3. **Buat Booking.** Muncul **bukti booking**: kode booking, nomor antrean, poli, dokter, tanggal, jam praktek,
   dan perkiraan jam dilayani. Pasien diminta **menyimpan layar ini (screenshot)** dan datang ke loket
   **30 menit sebelum jam praktek**.

   ![Bukti booking untuk di-screenshot pasien](img/pdm-03-bukti-booking.jpg)

Selama booking belum di-checkin, pasien **tidak bisa membuat booking kedua**. Bila membuka halaman lagi, yang
tampil adalah bukti booking yang masih aktif.

> Bila di server `ANTRIAN_DISALLOW_SAMEDAY=false`, booking hari yang sama juga dibuka. Setelan ini berlaku
> bersama Mobile JKN.

**Batas percobaan verifikasi per hari** (reset pukul 00.00; percobaan benar maupun salah sama-sama dihitung):
5 kali per NIK, 20 kali per jaringan/IP, dan 500 kali untuk seluruh rumah sakit. Bila tercapai, pasien diminta
mencoba besok atau daftar di loket.

---

## 3. Menemukan booking di halaman petugas

Buka **Rawat Jalan → Booking Rawat Jalan**. Booking mandiri umum masuk ke daftar yang sama dengan Mobile JKN.

![Booking Rawat Jalan dengan filter Sumber: Mandiri Umum](img/pdm-04-booking-rj.jpg)

| Penyaring | Kegunaan |
|---|---|
| **Pencarian** | Cari kode booking, No RM, atau nama dari screenshot pasien |
| **Filter / Tanggal / Bulan Periksa** | Bawaan: tanggal hari ini |
| **Status** | **Belum**, **Checkin**, atau **Batal** |
| **Sumber** | **Semua**, **Mobile JKN**, atau **Mandiri Umum** |
| **Dokter** | Batasi ke satu dokter |

Booking dari Pendaftaran Mandiri bertanda badge ungu **Mandiri Umum** di sebelah status. Label **RUJUKAN** di bawah
nama pasien hanya untuk booking Mobile JKN, tidak untuk booking Mandiri Umum. Kode bookingnya berakhiran
**BU**. Nomor antreannya satu deret dengan loket dan Mobile JKN, jadi tidak ada nomor kembar.

---

## 4. Checkin pada hari periksa

1. Cocokkan screenshot pasien dengan baris booking: kode booking, nama, dan No RM. Minta KTP bila ragu.
2. Tekan **Checkin** di kolom Aksi.

Aturan waktu (sama dengan Mobile JKN):
- hanya pada **tanggal periksa** booking;
- paling cepat **1 jam sebelum** jam praktek dimulai;
- paling lambat sampai **jam praktek berakhir**. Lewat dari itu checkin ditolak *"Checkin sudah expired"*;
- kuota dokter dicek ulang. Bila penuh, checkin ditolak.

Hasil checkin booking **Mandiri Umum**:

| Isian kunjungan | Nilai |
|---|---|
| Klaim | **UM** (Umum) |
| Tarif poli | Tarif poli **umum** dokter (bukan tarif BPJS) |
| Nomor antrean | Sesuai booking |
| Antrean BPJS | Poli bertanda **Spesialis** di Master Poli: dikirim sebagai **NON JKN** tanpa nomor kartu. Poli lain: **tidak dikirim**, sama dengan loket |
| Status booking | **Checkin** |

Setelah itu pasien muncul di **Daftar Rawat Jalan** dan dilayani seperti pasien umum biasa.

Bila muncul peringatan *"Kunjungan terdaftar, tetapi antrean BPJS tidak terkirim: No HP pasien kosong…"*, lengkapi
No HP di **Master Pasien**, lalu buka dan simpan ulang kunjungan itu di **Daftar Rawat Jalan**. Kunjungannya sendiri
sudah terdaftar, jadi pasien tidak perlu di-checkin ulang.

Booking Mobile JKN tetap berjalan seperti sebelumnya (klaim **JM**, tarif BPJS).

---

## 5. Membatalkan booking

Tekan **Batal** pada baris booking, isi keterangan, lalu konfirmasi.

Booking **Mandiri Umum** belum pernah dikirim ke BPJS sebelum checkin. Karena itu pembatalannya langsung tercatat
di SIRUS tanpa menunggu jawaban BPJS. Karena itu juga, tombol **Cek** (status BPJS) tidak tampil pada booking
Mandiri Umum yang masih **Belum**; tombol itu baru muncul setelah Checkin.

Pasien **tidak** bisa membatalkan sendiri dari HP. Bila pasien berhalangan, ia menghubungi rumah sakit dan petugas
membatalkannya. Setelah dibatalkan, pasien bisa membuat booking baru.

---

## 6. Pertanyaan yang sering muncul

**Pasien bilang datanya tidak ditemukan.** Cek di Master Pasien apakah NIK dan tanggal lahirnya terisi dan benar.
Pasien baru harus mendaftar di loket dulu.

**Pasien bilang "batas percobaan hari ini sudah tercapai".** NIK itu sudah dicoba 5 kali hari ini (bisa oleh
orang lain). Daftarkan pasien langsung di loket; besok batasnya pulih.

**Pasien datang tanpa booking padahal merasa sudah booking.** Cari dengan nama/No RM dan filter **Sumber: Mandiri
Umum**, dengan penyaring tanggal dikosongkan atau diganti bulan.

**Pasien sudah terdaftar di loket untuk dokter yang sama pada hari itu.** Booking ditolak saat dibuat. Bila
pendaftaran loket terjadi setelah booking, batalkan booking-nya.

**Pasien ingin pindah dokter atau tanggal.** Batalkan booking lama; pasien membuat booking baru dari HP.
