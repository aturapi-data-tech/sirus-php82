# Tutorial SIRUS — Bagian 38: Rekam Medis Saya (Pasien Melihat Rekam Medisnya)

> Untuk **Manager Medis**, petugas **MR**, dan **Admin**. Bagian ini membahas layanan **Rekam Medis Saya**: pasien
> meminta melihat rekam medisnya sendiri secara daring, tanpa akun SIRUS, lalu Manager Medis memeriksa dan menyetujui.
>
> Terkait: [Bagian 39 — Pendaftaran Mandiri Pasien Umum](39-pendaftaran-mandiri-pasien-umum.md) (halaman publik
> lain dengan verifikasi NIK + tanggal lahir) · [Bagian 35 — Admin & IT](35-admin-it.md) (Role Control & log).

Rekam medis adalah data pribadi pasien. Karena itu setiap permintaan **diperiksa manusia dulu**, link hanya
dikirim ke **nomor WhatsApp yang terdaftar di rumah sakit**, dan link hanya bisa dipakai **sekali, selama
10 menit**.

---

## 1. Alur singkat

| Langkah | Siapa | Di mana |
|---|---|---|
| 1. Mengisi permintaan: NIK, tanggal lahir, nomor WhatsApp | Pasien | Halaman publik `/rekam-medis-saya` |
| 2. Memeriksa permintaan, lalu **Setujui** atau **Tolak** | Manager Medis | **Casemix → Akses Rekam Medis Pasien** |
| 3. **Salin Link** dan kirim lewat WhatsApp ke nomor master pasien | Manager Medis / MR | WhatsApp rumah sakit |
| 4. Membuka link, mengetik ulang tanggal lahir, menekan **Lihat Rekam Medis** | Pasien | Link dari WhatsApp |
| 5. Memantau percobaan yang mencurigakan | Manager Medis / Admin | **Sistem → Log Akses Rekam Medis Pasien** |

Halaman publik belum ditautkan dari halaman depan SIRUS. Alamatnya dibagikan langsung ke pasien
(mis. lewat poster di loket atau balasan WhatsApp).

---

## 2. Yang dilihat pasien saat meminta

Pasien mengisi **NIK**, **tanggal lahir** (8 angka tanpa garis miring, ddmmyyyy, mis. `31011980`), dan **nomor WhatsApp**. Apa pun hasil pencocokannya, layar pasien
**selalu sama**: *"Permintaan diterima. Jika data sesuai, permintaan akan diperiksa petugas…"*. Ini disengaja,
supaya halaman tidak bisa dipakai menebak siapa yang menjadi pasien rumah sakit.

Di belakang layar, sistem mencocokkan isian dengan master pasien:

| Hasil | Status di layar petugas |
|---|---|
| NIK + tgl lahir + nomor WA cocok dengan **satu** pasien | **MENUNGGU**: masuk antrean persetujuan |
| NIK + tgl lahir tidak ditemukan | **TIDAK_COCOK** |
| NIK + tgl lahir ada, tetapi nomor HP di master **kosong** | **TIDAK_COCOK**, keterangan *Nomor HP di master pasien kosong* (biasanya pasien asli yang datanya belum lengkap) |
| NIK + tgl lahir ada, tetapi nomor WA **berbeda** | **TIDAK_COCOK**, keterangan *Nomor WA berbeda*. **Patut dicurigai** |
| Cocok dengan lebih dari satu No RM | **TIDAK_COCOK**, keterangan *Data pasien ganda* |

Bila pasien yang sama mengirim lagi saat permintaannya masih MENUNGGU, tidak dibuat baris baru.

**Batas per hari** (reset pukul 00.00): 3 permintaan per NIK, 10 per jaringan/IP, dan 100 untuk seluruh rumah
sakit. Setelah batas tercapai, pasien diminta mencoba besok atau datang ke loket membawa KTP.

---

## 3. Menyetujui permintaan

Buka **Casemix → Akses Rekam Medis Pasien**. Bawaan filter **Status** adalah **MENUNGGU**.

![Antrean permintaan berstatus MENUNGGU](img/rms-01-antrean.jpg)

| Kolom | Isi |
|---|---|
| **Waktu Minta** | Kapan permintaan masuk |
| **Pasien** | Nama dan No RM hasil pencocokan |
| **Nomor WA** | Nomor yang diketik peminta, dibandingkan dengan nomor di master pasien |
| **Status** | Status permintaan dan keterangannya |
| **Aksi** | Tombol sesuai status (lihat di bawah) |

Sebelum menyetujui, pastikan:
1. nama dan No RM memang pasien yang dimaksud;
2. nomor WA isian sama dengan nomor di master pasien;
3. tidak ada tanda aneh di **Log Akses** (mis. NIK yang sama dicoba berkali-kali dari jaringan berbeda).

Lalu tekan **Setujui** dan konfirmasi. Link langsung tampil di bagian atas halaman.

![Link tampil setelah disetujui](img/rms-02-link.jpg)

> **Link hanya ditampilkan sekali.** Sistem hanya menyimpan sidik (hash) link, bukan link-nya. Tekan **Salin
> Link** dan kirim saat itu juga. Bila link terlanjur hilang, gunakan **Buat Ulang Link**: link lama otomatis
> tidak berlaku.

**Kirim link ke nomor WhatsApp di master pasien**, bukan ke nomor yang diketik peminta, walaupun keduanya terlihat
sama.

| Tombol | Kapan dipakai |
|---|---|
| **Setujui** | Permintaan MENUNGGU yang datanya meyakinkan |
| **Tolak** | Permintaan yang meragukan. Pasien tidak diberi tahu otomatis; arahkan ke loket bila menghubungi |
| **Buat Ulang Link** | Link hilang sebelum terkirim, atau pasien belum sempat membukanya dan link sudah lewat batas |
| **Cabut** | Membatalkan link yang sudah dikirim (mis. salah kirim nomor). Link langsung tidak bisa dibuka lagi |

Hak **Setujui / Tolak / Buat Ulang Link / Cabut** hanya untuk **Admin** dan **Manager Medis** (diatur di Role
Control). Petugas **MR** dapat melihat antrean.

---

## 4. Aturan link yang perlu dijelaskan ke pasien

- Link berlaku **24 jam** sejak disetujui untuk **mulai dibuka**.
- Saat membuka link, pasien **mengetik ulang tanggal lahir** lalu menekan **Lihat Rekam Medis**. Sejak tombol itu ditekan,
  rekam medis bisa dilihat **10 menit**, lalu link **habis selamanya**.
- Link terikat ke **browser/HP yang pertama membukanya**. Dibuka di HP lain tidak akan bisa.
- **Salah tanggal lahir 3 kali**, link **dicabut otomatis**.
- Pratinjau link di WhatsApp **tidak** menghabiskan link. Waktu baru berjalan setelah pasien menekan **Lihat Rekam Medis**.

![Halaman pembuka link: pasien mengetik ulang tanggal lahir](img/rms-03-buka-link.jpg)

Bila pasien perlu melihat lagi, ia cukup mengirim permintaan baru dari halaman `/rekam-medis-saya`.

---

## 5. Isi yang dilihat pasien

Susunannya mengikuti penampil rekam medis SATUSEHAT: **daftar kunjungan di kiri** (terbaru di atas) dan **isi
kunjungan yang dipilih di kanan**, dibagi dalam tab. Saat dibuka, kunjungan terbaru langsung terpilih. Di HP, daftar
kunjungan menjadi baris kartu yang digeser ke samping. Sisa waktu 10 menit tampil di kartu identitas.

Daftar kunjungan bisa disaring per **bulan awal** dan **bulan akhir**. Pilihan **Semua Kunjungan** di paling atas
menggabungkan isi semua kunjungan pada periode itu.

| Tab | Isi untuk satu kunjungan | Isi untuk Semua Kunjungan |
|---|---|---|
| **Ringkasan** | Tanda vital, diagnosis, keluhan, alergi, tindakan, terapi, tindak lanjut, resume medis (rawat inap) | Jumlah kunjungan/lab/radiologi dan diagnosis 20 kunjungan terakhir |
| **Obat** | **E-resep dokter**, termasuk racikan dan aturan pakai | E-resep per kunjungan, 5 per halaman |
| **Laboratorium** | Daftar pemeriksaan yang sudah selesai, hasilnya dibuka lewat **Lihat Hasil** | 20 pemeriksaan terbaru, bisa dibuka detailnya |
| **Radiologi** | Daftar pemeriksaan dengan tombol **Lihat Bacaan** dan **Lihat Foto**; tombol redup bila berkasnya belum diunggah petugas radiologi | 20 pemeriksaan terbaru |
| **Riwayat Akses** | Kapan rekam medisnya diminta, disetujui, dan dibuka (per pasien, sama untuk semua pilihan) | Sama |

Nama pasien ditampilkan tersamar (mis. `RU****`). Nomor transaksi internal (No RJ, No RI, dan sebagainya) tidak
ditampilkan.

---

## 6. Memantau di Log Akses

**Sistem → Log Akses Rekam Medis Pasien** mencatat setiap kejadian: permintaan cocok/tidak cocok, persetujuan,
penolakan, link dibuat ulang, pencabutan, link dibuka, berkas radiologi dibuka, dan percobaan yang gagal.

![Log Akses Rekam Medis Pasien](img/rms-05-log.jpg)

Kejadian berikut **ditandai merah** dan perlu diperhatikan:

| Kejadian | Kemungkinan arti | Tindakan |
|---|---|---|
| **Permintaan kena batas percobaan** | Ada yang menebak NIK atau tanggal lahir | Cek NIK dan jaringan; jangan setujui permintaan NIK itu tanpa konfirmasi ke pasien |
| **Salah tgl lahir di link** | Link dibuka orang lain, atau pasien salah ketik | Hubungi pasien lewat nomor master |
| **Link dicabut otomatis (salah tgl lahir)** | 3 kali salah tanggal lahir | Konfirmasi ke pasien sebelum membuat ulang link |
| **Link dicoba di perangkat lain** | Link diteruskan ke orang lain | Tanyakan ke pasien; cabut bila perlu |
| **Link tidak dikenal / dicabut** | Link lama atau link karangan dicoba | Biasanya cukup dipantau |

---

## 7. Pertanyaan yang sering muncul

**Pasien bilang tidak menerima link.** Cek statusnya. Bila **TIDAK_COCOK** karena nomor HP master kosong atau
berbeda, minta pasien datang ke loket untuk memperbarui nomor HP, lalu mengirim permintaan lagi.

**Link terlanjur dikirim ke nomor yang salah.** Tekan **Cabut** segera, lalu kirim permintaan baru atas nama pasien
yang benar.

**Pasien sudah membuka link tapi waktunya habis.** Link tidak bisa diperpanjang. Pasien mengirim permintaan baru.
