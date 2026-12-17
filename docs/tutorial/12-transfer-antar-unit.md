# Tutorial SIRUS — Bagian 12: Transfer Antar Unit

> Untuk **perawat**, **petugas kasir/TU**, dan **admin** yang memindahkan pasien antar unit: dari poli
> (Rawat Jalan) ke UGD, dari UGD ke Rawat Inap, dan pasien poli yang perlu dirawat inap. Bagian ini juga
> menjelaskan **tiga cara membatalkan** yang sering tertukar.
>
> Sebelumnya: [Bagian 7 — EMR UGD](07-emr-ugd.md) · Rawat inap: [Bagian 8 — Admisi Rawat Inap](08-admisi-rawat-inap.md).

Prinsipnya seperti **keranjang belanja yang ikut pindah**: pasien mendapat kunjungan baru di unit tujuan,
dan **biaya** yang sudah terkumpul di unit asal dibawa serta. Pasien cukup membayar **sekali**, di unit
terakhir.

```
  Rawat Jalan (poli)
        │  Transfer ke UGD
        ▼
       UGD  ──── Transfer ke RI ────►  Rawat Inap
                 (biaya RJ ikut lagi)      │
                                           ▼
                                   bayar sekali saat pulang

  Rawat Jalan ── (tidak ada tombol transfer langsung) ──► daftar baru di Daftar Rawat Inap
```

---

## 1. Apa yang ikut pindah, apa yang tidak

| Ikut pindah | Tidak ikut pindah |
|---|---|
| **Biaya** unit asal (admin, jasa, obat, lab, radiologi, lain-lain, operasi) — muncul sebagai pos **Transfer** di unit tujuan | **Isi rekam medis** (anamnesa, pemeriksaan, diagnosa). Unit tujuan mengisi EMR-nya sendiri |
| Identitas pasien | Dokter & tarif: dipilih ulang di unit tujuan |
| Tautan kunjungan (asal ↔ tujuan), juga untuk SATUSEHAT | Hasil lab unit asal tetap di unit asal |

> 💡 Riwayat kunjungan sebelumnya tetap bisa dilihat di panel **Rekam Medis** pada EMR unit tujuan.

---

## 2. Rawat Jalan → UGD

Pasien di poli memburuk dan perlu penanganan gawat darurat.

| | |
|---|---|
| **Di mana** | **Pelayanan Rawat Jalan** → ••• → **Transfer ke UGD**, atau **Antrian Kasir RJ** → ••• → **Transfer ke UGD** |
| **Siapa** | Perawat, TU, Supervisor TU, Manager Umum, Admin |
| **Kapan bisa** | Kunjungan RJ masih **Antrian** (belum dibayar). Di luar itu tombolnya abu-abu: *"Hanya bisa saat status Antrian"* |

![Modal Transfer ke UGD](img/trf-01-rj-ke-ugd.jpg)

| Langkah | Isi | Maksudnya |
|---|---|---|
| Periksa **Total Administrasi RJ** | Rincian biaya RJ yang akan dibawa | Semua biaya ini pindah ke tagihan UGD |
| **Cara Masuk** | Default "dari RS lain"; sesuaikan | Tercatat sebagai cara masuk UGD |
| **Jenis Klaim** | Default sama dengan klaim RJ | Bisa diganti bila penjaminnya berbeda |
| **Dokter UGD** * | **Cari Dokter UGD** — wajib | Tarif UGD mengikuti dokter ini, bukan dokter poli |
| **Konfirmasi** | *"Yakin ingin mentransfer biaya RJ … ke Gawat Darurat?"* | |

Hasilnya: *"Transfer biaya RJ ke UGD berhasil."*
- Kunjungan RJ berstatus **Transfer UGD** dan tidak ditagih di kasir RJ.
- Kunjungan UGD baru muncul di **Daftar UGD** / **Pelayanan UGD**, dengan pos **Transfer** di Administrasi UGD.
- Biaya admin pasien yang sudah dikenakan di RJ tidak dikenakan lagi di UGD.

Lanjutkan pengisian EMR UGD seperti biasa ([Bagian 7](07-emr-ugd.md)), termasuk triase.

---

## 3. UGD → Rawat Inap

Dokter UGD memutuskan pasien dirawat (tindak lanjut **MRS**). Memilih MRS di EMR **tidak** memindahkan
pasien dengan sendirinya — ada tiga pekerjaan yang dilakukan:

| # | Pekerjaan | Di mana | Siapa |
|---|---|---|---|
| 1 | **Permintaan Rawat Inap** | EMR UGD → **Modul Dokumen** → Pelayanan → Permintaan Rawat Inap | Dokter + pasien/keluarga (TTD) |
| 2 | **Transfer ke RI** (kamar + biaya) | **Pelayanan UGD** → ••• → **Transfer ke RI**, atau **Antrian Kasir UGD** → ••• → **Transfer ke RI** | Perawat, TU, Supervisor TU, Manager Umum, Admin |
| 3 | **Form Transfer UGD → RI** (serah-terima klinis) | EMR UGD → **Modul Dokumen** → Pelayanan → Form Transfer UGD → RI | Perawat UGD (pengirim) lalu perawat ruangan (penerima) |

### 3a. Modal **Transfer ke Rawat Inap**

![Modal Transfer ke Rawat Inap — pilih ruangan & bed](img/trf-02-ugd-ke-ri.jpg)

| Langkah | Isi | Maksudnya |
|---|---|---|
| Periksa **Total Administrasi UGD** | Biaya UGD + biaya RJ (bila pasien dari poli) | Semuanya pindah ke Rawat Inap |
| **Cara Masuk** | Default **MELALUI IGD** | |
| **Jenis Klaim** | Default sama dengan klaim UGD | Wajib dipilih |
| **Dokter Penerima** | **Cari Dokter Penerima** (default dokter UGD) | Dokter yang menerima di ruangan. **DPJP ditetapkan terpisah** di EMR Rawat Inap |
| **Admin Rawat Inap** | Nyalakan **Kenakan Biaya Admin Usia (14+)** bila berlaku | Admin rawat inap dasar selalu dikenakan |
| **Ruangan** → **Pilih Bed Tersedia** | Klik bed kosong | Wajib |
| **Konfirmasi Transfer ke RI** | *"Yakin ingin mentransfer biaya UGD … Pasien akan masuk ruangan … bed …"* | |

Hasilnya: *"Transfer biaya UGD ke RI berhasil."*
- UGD berstatus **Transfer Inap**; pasien tidak membayar di UGD.
- Pasien muncul di **Daftar Rawat Inap** dengan kamar & bed terpilih. Di Administrasi RI, biaya UGD/RJ
  tampil di pos **Trf UGD/RJ** (tabel "Transfer dari UGD / Rawat Jalan").
- Pasien BPJS: SEP rawat inap & SPRI diurus di Daftar Rawat Inap ([Bagian 8](08-admisi-rawat-inap.md)).

> ⚠️ **Bed yang masih terpakai** tampil abu-abu dan tidak bisa diklik. Tombol **Paksa pilih bed
> terpakai** hanya untuk keadaan khusus (mis. data bed belum dibebaskan) — SIRUS memperingatkan
> *"Bed dipilih masih ditempati RI #…"*. Koordinasikan dulu dengan ruangan.

### 3b. Form Transfer UGD → RI (dua sisi)

1. **Perawat UGD**: ringkasan klinis, leveling dokter, tujuan ruang, kondisi saat dikirim, alat terpasang →
   **TTD Pengirim**.
2. **Perawat ruangan**, setelah pasien tiba: **Kondisi Saat Diterima** & rencana perawatan → **TTD Penerima**.
   (TTD Penerima terkunci sampai Pengirim TTD: *"Petugas Pengirim harus TTD terlebih dahulu."*)
3. Dua TTD lengkap → *"Form Transfer telah final & terkunci permanen."*

---

## 4. Rawat Jalan → Rawat Inap

Tidak ada tombol transfer langsung dari poli ke Rawat Inap. Pilihannya:

| Keadaan | Caranya | Biaya RJ |
|---|---|---|
| Pasien poli perlu rawat inap, kondisinya stabil | Selesaikan pembayaran RJ di kasir, lalu daftarkan pasien di **Daftar Rawat Inap** ([Bagian 8](08-admisi-rawat-inap.md)) | Dibayar di kasir RJ |
| Pasien poli memburuk dan ditangani UGD dulu | **Transfer ke UGD** (bagian 2), lalu dari UGD **Transfer ke RI** (bagian 3) | Ikut terbawa sampai Rawat Inap |

> 💡 Hanya jalur lewat tombol transfer yang menautkan kunjungan-kunjungan itu (termasuk di SATUSEHAT).
> Pasien yang didaftarkan ulang secara manual tercatat sebagai kunjungan terpisah.

---

## 5. Kapan transfer ditolak — dan kenapa

| Pesan | Sebab | Yang dilakukan |
|---|---|---|
| *"RJ sudah diproses, tidak bisa ditransfer."* / *"UGD sudah diproses, tidak bisa ditransfer."* | Kunjungan sudah dibayar, batal, atau sudah ditransfer | Bila keliru bayar: kasir **Batal Transaksi** dulu (bagian 6) |
| *"Hasil Laborat belum selesai, transfer tidak bisa dilakukan."* | Ada order lab yang hasilnya belum selesai | Minta laboratorium menyelesaikan hasil ([Bagian 4](04-laboratorium.md)). Tagihan lab harus sudah final sebelum pindah |
| Pesan panjang *"Masih ada … transaksi Kamar Operasi yang biayanya belum dikirim ke tagihan …"* | Operasi belum dikirim biayanya | Kamar operasi menyelesaikan pengiriman biaya ([Bagian 11](11-kamar-operasi.md)) |
| *"Kunjungan … memiliki transaksi Tindakan Operasi No. …, transfer tidak bisa dilakukan. Selesaikan pembayaran di Kasir …, lalu daftarkan pasien langsung."* | Kunjungan sudah punya operasi yang biayanya terkirim | Bayar di kasir unit asal, lalu daftar langsung di unit tujuan. Aturan ini menjaga jasa operator & anestesi tetap terhitung |
| *"Transfer ke UGD sudah pernah dilakukan untuk RJ ini."* / *"Transfer ke RI sudah tercatat untuk UGD ini …"* | Transfer hanya boleh sekali | Cek Daftar UGD / Daftar Rawat Inap — pasien sudah ada di sana |
| *"Pasien sedang dalam status RI, tidak bisa transfer."* (atau UGD/RJ) | Pasien masih tercatat aktif di unit lain | Selesaikan/batalkan kunjungan di unit itu dulu |
| *"Pilih dokter UGD terlebih dahulu."* / *"Pilih ruangan dan bed terlebih dahulu."* | Isian wajib kosong | Lengkapi modal |
| *"Data sudah diproses oleh user lain."* | Dua petugas menekan transfer bersamaan | Refresh; cek apakah transfer sudah jadi |

> 💡 Bila muncul *"Tautan transfer lama ke RI … (status Batal) sudah dibersihkan. Transfer ke RI bisa
> dilanjutkan."* — itu bukan kesalahan. SIRUS membersihkan sisa transfer ke rawat inap yang sudah dibatalkan.

---

## 6. Tiga model batal (sering tertukar)

| Model | Yang dibatalkan | Tombol & tempat | Syarat | Siapa |
|---|---|---|---|---|
| **Batal Transaksi** | **Pembayaran** | Administrasi → tab **Kasir** → **Batal Transaksi** (RI: tab **Kasir Pulang** → **Batal Transaksi Pulang**) | Sudah dibayar | Admin, Manager Umum, Supervisor TU |
| **Batal Transfer** | **Pemindahan** antar unit | Kasir unit **asal**: **Batal Transfer UGD** (di Administrasi RJ) atau **Batal Transfer RI** (di Administrasi UGD) | Kunjungan tujuan masih aktif & **belum ada transaksi apa pun** (visit, obat, lab, tindakan, pembayaran) | Admin, Manager Umum, Supervisor TU |
| **Batal Inap** | **Pendaftaran rawat inap** langsung | Administrasi RI → tab **Kasir Pulang** → **Batal Inap** | Masih dirawat, **bukan hasil transfer**, belum ada transaksi | Admin, Manager Umum, Supervisor TU |

Yang terjadi pada **Batal Transfer**:
- Unit asal kembali **Antrian/aktif**, biaya kembali ke unit asal (termasuk biaya RJ yang tadinya ikut ke RI
  dikembalikan ke UGD).
- Kunjungan tujuan ditandai **Batal** (tidak dihapus, untuk jejak audit) dan bed dibebaskan.
- *"Batal transfer berhasil. UGD kembali aktif."*

> 🛑 **Pasien dari UGD tidak bisa di-Batal Inap.** Pesannya: *"RI ini berasal dari transfer UGD/RJ. Gunakan
> 'Batal Transfer' di kasir asal."* Alasannya: biaya UGD sudah menumpang di tagihan RI — hanya Batal Transfer
> yang mengembalikannya ke UGD. Batal Inap akan membuat biaya itu yatim.

> 🛑 *"RI #… sudah ada transaksi. Tidak bisa dibatalkan."* — ruangan sudah mencatat layanan. Hapus dulu
> transaksi di RI, baru Batal Transfer. Aturan ini mencegah biaya ruangan ikut hilang.

**Urutan untuk kasus campur:** pasien sudah pulang & dibayar lalu ingin dibatalkan seluruhnya →
**Batal Transaksi** dulu, baru **Batal Inap** (atau Batal Transfer bila pasiennya dari UGD).

> 💡 Hasil lab yang belum selesai **tidak** menghalangi pembatalan — membatalkan adalah langkah mundur, lab
> tetap berada di unit asalnya. (Catatan bantuan di layar kasir UGD masih menyebut lab harus selesai; aturan
> yang berlaku di sistem tidak memintanya.)

> 💡 **Batal antrean BPJS** (badge *Antrean BPJS Batal*) adalah urusan terpisah — tidak mengubah tagihan
> maupun status kunjungan.

---

## 7. Ringkas

```
 MAJU                                         MUNDUR
 ─────────────────────────────────            ─────────────────────────────────
 RJ  ──Transfer ke UGD──► UGD                  Batal Transfer UGD  (kasir RJ)
 UGD ──Transfer ke RI───► Rawat Inap           Batal Transfer RI   (kasir UGD)
 Daftar Rawat Inap langsung                    Batal Inap          (kasir RI)
 Bayar di kasir                                Batal Transaksi     (kasir unit itu)

 Syarat maju : status Antrian · lab selesai · operasi beres · belum pernah transfer
 Syarat mundur: tujuan masih aktif · belum ada transaksi di tujuan
```

Pelayanan obat di apotek dan pembayaran di kasir: [Bagian 20 — Apotek Rawat Jalan](20-apotek-rawat-jalan.md) dan
[Bagian 22 — Kasir Rawat Jalan & UGD](22-kasir-rj-ugd.md).
