# Tutorial SIRUS — Bagian 10: Pulang Rawat Inap

> Untuk **DPJP**, **perawat ruangan / bidan**, dan petugas yang menyiapkan kepulangan pasien rawat inap. Bagian
> ini membahas rencana pulang, kondisi saat keluar, resume medis, ringkasan pemulangan, surat kontrol, surat
> kematian, serta **apa saja yang bisa menahan pasien pulang**.
>
> Sebelumnya: [Bagian 9 — EMR Rawat Inap](09-emr-rawat-inap.md). Pembayaran di kasir rawat inap dan klaim iDRG
> dibahas di tutorial berikutnya.

Pulang rawat inap terdiri dari dua sisi:

1. **Sisi klinis** (dokter & perawat, di EMR): tindak lanjut, kondisi keluar, resume medis, ringkasan
   pemulangan, surat kontrol.
2. **Sisi administrasi** (kasir): tanggal pulang, hitung hari kamar, pelunasan → status pasien menjadi **Pulang**.

```
 Perencanaan (tindak lanjut + tanggal pulang)
   └─► Resume Medis & Ringkasan Pulang (TTD)
         └─► Surat Kontrol / rujukan (bila perlu)
               └─► Kasir RI — proses pulang & pelunasan  ──►  status Pulang
```

---

## 1. Tindak lanjut & tanggal pulang

**Rekam Medis RI → tab Perencanaan → Tindak Lanjut / Rencana Pulang**.

![Tab Perencanaan — kartu pilihan tindak lanjut dan tanggal pulang](img/ri-21-perencanaan.jpg)

| Langkah | Isi | Maksudnya |
|---|---|---|
| **Tindak Lanjut** * | Klik salah satu kartu: **Pulang Sehat** · **Pulang dengan Permintaan Sendiri** · **Pulang Pindah / Rujuk** · **Pulang Tanpa Perbaikan** · **Meninggal** · **Lain-lain** | Menentukan status pulang yang dilaporkan ke BPJS & SATUSEHAT |
| **Tanggal Pulang** | Ketik atau klik **Hari Ini** | Tanggal yang dikirim ke BPJS |
| **Keterangan Tindak Lanjut** | Mis. nama RS tujuan rujukan | Opsional |
| **Simpan Perencanaan** | Kanan bawah | — |

Di bawah pilihan tampil kode yang dipakai sistem, mis. *Status BPJS: 1*. Arti angkanya ditulis di bawah kolom
No. SEP: **1** Atas Persetujuan Dokter, **3** Atas Permintaan Sendiri, **4** Meninggal, **5** Lain-lain.

Isian tambahan muncul sesuai keadaan:

| Keadaan | Isian wajib | Keterangan |
|---|---|---|
| Tindak lanjut **Meninggal** | **No. Surat Keterangan Meninggal**, **Tanggal Meninggal** | Nomor terisi otomatis (boleh diganti nomor RS sendiri). Dikirim ke BPJS saat update pulang |
| Pendaftaran bertanda **Kasus Polisi** | **No. Laporan Polisi (KLL)** | Untuk kasus kecelakaan lalu lintas |

### Pasien BPJS: Update Pasien Pulang BPJS

Untuk pasien BPJS tampil kolom **No. SEP** dan tombol **Update Pasien Pulang BPJS** (tidak tampil untuk akun
Dokter — tugas ini dikerjakan perawat/admisi). Klik → konfirmasi *"Kirim update tanggal pulang ke BPJS?"*.

| Pesan | Sebab | Yang dilakukan |
|---|---|---|
| *"Pilih Tindak Lanjut dulu sebelum Update Pasien Pulang BPJS."* | Status pulang wajib dikirim bersama tanggal | Pilih tindak lanjut |
| *"Isi Tanggal Pulang dulu …"* | — | Isi tanggal / **Hari Ini** |
| *"Gagal: Nomor SEP belum tersedia."* | SEP belum dibuat | Buat SEP ([Bagian 8](08-admisi-rawat-inap.md#4-pasien-bpjs-spri-lalu-sep)) |
| *"Pembuatan SEP bukan melalui siRUS, Tgl SEP belum tersedia."* | SEP diketik manual, SIRUS tidak tahu tanggal SEP-nya | Update pulang dari aplikasi BPJS |

> ⚠️ Kirim update pulang **sesudah** tanggal pulang pasti. BPJS memakai tanggal ini sebagai akhir masa rawat
> pada klaim.

---

## 2. Kondisi saat keluar, prognosis & discharge planning

Masih di tab **Perencanaan**:

| Bagian | Pilihan | Maksudnya |
|---|---|---|
| **Kondisi Saat Keluar** | Stabil · Membaik · Memburuk · Tidak Berubah | Wajib untuk pelaporan SATUSEHAT |
| **Prognosis** | Baik · Sedang · Buruk · Belum Dapat Ditentukan | — |
| **Discharge Planning → Pelayanan Berkelanjutan** | Jenis pelayanan, tanggal rencana, tempat/fasyankes, keterangan | Mis. kontrol poli, fisioterapi, home care. Bisa lebih dari satu baris |
| **Discharge Planning → Penggunaan Alat Bantu** | Jenis alat, sumber alat, durasi | Mis. kursi roda, oksigen di rumah |

---

## 3. Resume Medis (DPJP)

Tombol **Resume Medis** di bawah layar EMR.

![Resume Medis — editor isi (templat tabel), tombol Simpan Draft](img/ri-22-resume-medis.jpg)

| Langkah | Isi | Maksudnya |
|---|---|---|
| **Reset ke Default** | Menyusun isi dari data EMR terbaru | Diagnosa, tindakan, obat, kondisi pulang, kontrol tersusun otomatis sebagai draf |
| Sunting di **Isi Resume Medis** | Editor teks dengan tabel | Lengkapi/perbaiki seperlunya |
| Referensi **Ringkasan Pemulangan** | Dapat dibuka di atas editor | Supaya isi resume selaras dengan catatan perawat |
| **Simpan Draft** | Boleh berkali-kali | Belum bertanda tangan |
| **TTD DPJP & Kunci** | Hanya **DPJP Utama** | Isi terakhir tersimpan, stempel DPJP terpasang, resume **terkunci** |
| **Cetak PDF** | — | Identitas pasien terisi otomatis saat dicetak |

> ⚠️ Tombol TTD tampil abu-abu bila Anda bukan DPJP Utama, dengan alasannya di bawah tombol, mis. *"Leveling
> Dokter Utama belum diisi — isi dulu di EMR RI › Pengkajian Awal › Leveling Dokter."* Resume adalah tanggung
> jawab hukum DPJP Utama, jadi dokter lain tidak bisa menandatanganinya.

> 💡 Bila DPJP berhalangan, **Manager Medis / Manager Umum** melihat tombol **TTD atas nama DPJP & Kunci**. Nama
> perwakilan ikut tercatat di stempel (*Diwakilkan oleh …*) dan di log.

Untuk koreksi sesudah terkunci: **Buka Kunci** (kiri bawah, untuk dokter penanda tangan atau pemegang wewenang)
→ perbaiki → **TTD DPJP & Kunci** lagi.

---

## 4. Ringkasan Pemulangan (perawat / bidan)

Tombol **Ringkasan Pulang** di bawah layar EMR. Isinya edukasi dan bekal pulang untuk pasien: obat yang dibawa
pulang (nama, jumlah, dosis, cara, frekuensi, jam), perawatan di rumah, jadwal kontrol.

| Langkah | Isi |
|---|---|
| **Reset ke Default** | Menyusun draf dari data EMR |
| Sunting **Ringkasan Pemulangan Pasien (oleh Perawat / Bidan)** | Lengkapi |
| **Simpan Draft** | Boleh berkali-kali |
| Tiga tanda tangan | Lihat tabel di bawah |
| **Cetak PDF** | Diserahkan ke pasien |

| Kotak TTD | Siapa | Cara |
|---|---|---|
| **Diserahkan** | Perawat / bidan yang menjelaskan | **TTD Saya (Perawat / Bidan)** |
| **Diterima** | Pasien / penanggung jawab | Tanda tangan di layar + **Nama Penerima** + **Hubungan dengan Pasien** |
| **Disetujui** | Ka.Ru / PJ Shift / Ka.Tim | **TTD Saya (Ka.Ru / PJ Shift)** |

Saat ketiganya lengkap muncul *"Ketiga TTD lengkap — ringkasan pemulangan terkunci."* **Buka Kunci** mencabut
TTD petugas saja; TTD penerima tetap tersimpan.

> ⚠️ *"TTD Ringkasan Pemulangan hanya untuk perawat / bidan."* — dokumen ini bagian dari asuhan keperawatan;
> dokter menuangkan ringkasan medisnya di Resume Medis.

---

## 5. Surat kontrol & rujukan

### Pasien BPJS — tab Surat Kontrol

Tab **Surat Kontrol** hanya muncul untuk pasien BPJS (di samping Perencanaan).

| Langkah | Isi |
|---|---|
| **No SEP** * | Terisi dari pendaftaran |
| **Tgl Rencana Kontrol** * | Tanggal kontrol pasca-rawat |
| **Dokter Kontrol** * dan **Poli Kontrol** * | Dokter & poli tujuan |
| **Catatan** | Opsional |
| **Simpan & Kirim SKDP ke BPJS** | Surat kontrol terbit di BPJS; nomornya tampil di **No SKDP BPJS** |
| **Cetak SKDP** | Untuk pasien |

> ⚠️ Pesan *"Data kontrol tersimpan di SIRUS, tetapi surat kontrol BPJS BELUM terbit (tanpa nomor)."* berarti
> BPJS menolak — perbaiki isian lalu simpan ulang. Tanpa nomor SKDP, pasien akan ditolak saat kontrol.

Tombol **Daftar Surat Kontrol BPJS** menampilkan surat kontrol yang sudah ada di BPJS. Membuka/menghapus surat
kontrol BPJS dibatasi untuk Admin & manager.

### Pasien non-BPJS & rujukan

- Rencana kontrol pasien umum/asuransi ditulis di **Pengkajian Dokter → Bagian 7 — Ringkasan Pasien Pulang**
  (*Kontrol Ke*) dan di **Discharge Planning**; keduanya ikut tersusun di Resume Medis.
- Pasien dirujuk ke rumah sakit lain: pilih tindak lanjut **Pulang Pindah / Rujuk** → muncul dua kartu
  **Rujukan Berbasis Kompetensi** (ke IGD/rawat inap RS lain lewat SATUSEHAT, atau ke poli RS lain lewat BPJS);
  langkahnya di [Bagian 29](29-rujukan-kompetensi.md). Catat juga pelayanan lanjutan di Discharge Planning.

---

## 6. Pulang atas permintaan sendiri & pasien meninggal

| Keadaan | Di Perencanaan | Dokumen (Modul Dokumen) |
|---|---|---|
| **Pulang APS** | Tindak lanjut **Pulang dengan Permintaan Sendiri** | Tab **Pulang APS** — pernyataan pasien/keluarga, bertanda tangan |
| **Meninggal** | Tindak lanjut **Meninggal** + No. Surat & Tanggal Meninggal | Tab **Surat Kematian** (muncul hanya bila tindak lanjut Meninggal) |

**Surat Keterangan Kematian**: isi **Tempat Meninggal** dan **Sebab Kematian** (wajib), keterangan tambahan →
**Simpan Draft** → **TTD-E Dokter & Kunci** → **Cetak**. Nomor surat dan tanggal meninggal diambil dari
Perencanaan.

> ⚠️ *"Lengkapi No. Surat Keterangan Meninggal & Tanggal Meninggal di Perencanaan terlebih dahulu."* — surat
> kematian harus sama persis dengan data yang dilaporkan ke BPJS, jadi sumbernya satu: tab Perencanaan.
> Hanya **Dokter/Admin** yang dapat menandatangani surat kematian.

---

## 7. Pasien resmi pulang (kasir) & apa yang menahannya

Status pasien di Daftar Rawat Inap berubah menjadi **Pulang** saat **kasir** menyelesaikan proses pulang di
**Administrasi** (rinciannya di tutorial berikutnya). Ringkasnya ada tiga langkah: **Proses Tgl Pulang**, periksa
hari kamar (**Hari kamar sudah benar — lanjut**), lalu pembayaran.

Proses pulang **ditolak** bila:

| Pesan | Sebab | Siapa yang membereskan |
|---|---|---|
| *"Hasil Laborat RI belum selesai, proses pulang tidak bisa dilakukan."* | Masih ada order laboratorium yang belum selesai | Laboratorium menyelesaikan hasil, atau order yang tidak jadi dibatalkan ([Bagian 4](04-laboratorium.md)) |
| Pesan *"… transaksi Kamar Operasi yang biayanya belum dikirim ke tagihan Rawat Inap"* | Pasien pernah dikirim ke kamar operasi dan biayanya belum ditransfer | Petugas kamar operasi melakukan transfer biaya ([Bagian 11](11-kamar-operasi.md)) |
| *"Data perhitungan kamar belum diproses. Klik "Proses Tgl Pulang" …"* | Tanggal pulang & hari kamar belum dihitung | Kasir, langkah 1 |
| *"Periksa hari kamar (langkah 2) …"* | Hari kamar belum dikonfirmasi | Kasir, langkah 2 |

> 💡 **Kenapa lab dan kamar operasi menahan pulang?** Biaya order dan operasi hanya bisa masuk tagihan selama
> pasien masih berstatus *Dirawat*. Bila pasien terlanjur pulang, biaya itu tidak akan pernah tertagih. Jadi
> bereskan order yang menggantung **sebelum** hari pulang.

Sesudah pasien berstatus **Pulang**:

- Bed kosong kembali dan bisa dipakai pasien lain.
- **Pendaftaran Ubah** terbuka baca saja; order penunjang dan e-resep baru ditolak.
- EMR klinis, resume, dan dokumen masih bisa **dilengkapi** — semua perubahan tercatat di Log Aktivitas
  ([Bagian 9 §10](09-emr-rawat-inap.md#10-kunci-jejak)).
- Bila ternyata salah pulang, kasir yang berwenang memakai **Batal Transaksi** — pasien kembali berstatus
  Dirawat.

---

## 8. Ceklis hari pulang

| No | Tugas | Siapa | Di mana |
|---|---|---|---|
| 1 | Order lab/radiologi/OK sudah tuntas | Dokter / perawat | EMR → Pemeriksaan |
| 2 | Tindak lanjut, tanggal pulang, kondisi keluar, prognosis | Dokter / perawat | EMR → Perencanaan |
| 3 | Resep pulang (lembar e-resep baru) | Dokter | E-Resep |
| 4 | Resume Medis → **TTD DPJP & Kunci** | DPJP Utama | Resume Medis |
| 5 | Ringkasan Pemulangan → 3 TTD | Perawat, pasien, Ka.Ru | Ringkasan Pulang |
| 6 | Surat kontrol (BPJS: **Simpan & Kirim SKDP ke BPJS**) | Dokter / perawat | EMR → Surat Kontrol |
| 7 | **Update Pasien Pulang BPJS** | Perawat / admisi | EMR → Perencanaan |
| 8 | Dokumen khusus: Pulang APS / Surat Kematian | Dokter / perawat | Modul Dokumen |
| 9 | Proses pulang & pembayaran | Kasir | Administrasi (tutorial berikutnya) |
