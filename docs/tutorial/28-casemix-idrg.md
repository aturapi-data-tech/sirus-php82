# Tutorial SIRUS — Bagian 28: Casemix & iDRG

> Untuk **petugas casemix / koder** (role *Casemix*), **TU**, dan **Admin** yang menyiapkan klaim BPJS:
> memeriksa kunjungan bulanan, melengkapi **berkas BPJS**, lalu mengerjakan **grouping iDRG → INA-CBG** di
> E-Klaim Kemenkes sampai klaim terkirim.
>
> Sebelumnya: [Bagian 27 — Laporan Keuangan & Tutup Buku](27-laporan-keuangan-tutup-buku.md). Diagnosa & prosedur
> yang ditarik ke klaim berasal dari EMR dokter ([Bagian 3](03-emr-rj-dokter.md), [Bagian 9](09-emr-rawat-inap.md));
> tanggal & status pulang RI dari [Bagian 10](10-pulang-rawat-inap.md).

Semua layar ada di kelompok menu **Casemix**:

| Menu | Isi |
|---|---|
| **Casemix** | Satu halaman bertab: **Rawat Jalan · UGD · Rawat Inap · Rekap iDRG Rawat Jalan · Rekap iDRG Rawat Inap** |
| **Daftar Pasien Bulanan RJ / UGD / RI** | Isi yang sama dengan tab di atas, sebagai halaman sendiri |
| **Rekap iDRG Rawat Jalan / Rawat Inap** | Langsung membuka tab rekap di halaman Casemix |
| **Arsip Modul Dokumen** | Kunjungan per bulan → buka Rekam Medis untuk melihat & mencetak dokumen |
| **Kontrol Klaim Rawat Inap** | Pantau tarif RS vs INA-CBG pasien yang **masih dirawat** |
| **Obat Kronis Rawat Jalan** | Rekap obat kronis RJ per bulan + tombol **Apotek Online** untuk klaim obat ke BPJS ([§8](#8-apotek-online-bpjs-klaim-obat-kronis-rj)) |

```
 Pelayanan selesai (RJ/UGD: Selesai · RI: Pulang)
   └─► Daftar Pasien Bulanan ── cek tagihan (Lihat Tagihan) & lengkapi Berkas BPJS
         └─► Kirim iDRG / INACBG
               A. Setup Klaim ──► B. Coding iDRG ──► C. Coding INA-CBG ──► D. Final & Kirim Klaim
         └─► Rekap iDRG (tarik hasil dari E-Klaim) ──► dana BPJS masuk ──► Pelunasan Klaim (Bagian 26)
```

---

## 1. Hak akses

| Kemampuan | Bawaan role |
|---|---|
| Membuka menu Casemix & rekap | Admin, Manager Umum, Casemix, Tu |
| **Lihat Tagihan (Read-only)** dan **Berkas BPJS** | Admin, Casemix, Tu |
| **Kirim iDRG / INACBG** | Admin, Casemix, Tu |

Tab di halaman **Casemix** hanya tampil bila Anda boleh melihat halaman asalnya; tanpa satu pun muncul
*"Anda belum memiliki hak akses ke tab mana pun di halaman ini."*

> ⚠️ **Final Klaim** memakai NIK koder dari data **Karyawan** akun Anda. Pastikan akun Anda terhubung ke karyawan
> (**Sistem → User Control**) dan NIK-nya terisi di **Master Pelayanan → Master Karyawan**. Tanpa itu muncul
> *"User aktif tidak punya emp_id. Hubungi admin untuk set Karyawan di profil user."*

---

## 2. Daftar Pasien Bulanan

Menu **Casemix → Casemix**, tab **Rawat Jalan** (judul *Daftar Pasien RJ — Casemix*). Tab UGD dan Rawat Inap
sama polanya.

![Tab Rawat Jalan — toolbar Mode/Bulan/Status/Klaim/Dokter dan daftar pasien](img/cmx-01-daftar-bulanan.jpg)

| Isian | Pilihan | Keterangan |
|---|---|---|
| **Pencarian** | No RJ / No RM / Nama / No SEP | — |
| **Mode** | Bulanan (mm/yyyy) · Harian (dd/mm/yyyy) | RJ/UGD: tanggal kunjungan · RI: **tanggal pulang** |
| **Status** | RJ/UGD: Antrian · Selesai · Batal · Transfer UGD | RI: Dirawat · Pulang · Batal (bawaan **Pulang**) |
| **Klaim** | BPJS · UMUM | — |
| **Dokter** | — | — |

Di kolom pasien tampil siapa yang mengerjakan administrasi dan kapan, serta lencana hijau jenis **berkas BPJS
yang sudah di-upload** (SEP, GROUPING, REKAM MEDIS, SKDP, LAIN-LAIN). Menu aksi tiap baris:

| Aksi | Untuk | Muncul bila |
|---|---|---|
| **Etiket** | Cetak etiket pasien | Selalu |
| **Lihat Tagihan (Read-only)** | Membuka Administrasi pasien tanpa bisa mengubah — mencocokkan tagihan dengan klaim | Punya hak |
| **Berkas BPJS** | §3 | Punya hak |
| **Kirim iDRG / INACBG** | §4 | Pasien **BPJS** dan kunjungan **Selesai** (RJ/UGD) atau **Pulang** (RI) |

> 💡 Layar bulanan sengaja **tidak** bisa mengubah pendaftaran, EMR, atau tagihan. Bila tagihan salah, minta
> kasir/unit terkait memperbaikinya dulu, baru lanjut klaim.

> 💡 **Kirim iDRG / INACBG** pasien RI juga ada di **Daftar Rawat Inap** (pasien yang sudah pulang) dan di
> **Kontrol Klaim Rawat Inap**. Dari Kontrol Klaim tombolnya muncul walau pasien masih dirawat, tetapi
> **Simpan Data Klaim** tetap butuh tanggal pulang.

---

## 3. Berkas BPJS

Aksi **Berkas BPJS** → jendela **Berkas BPJS**. Satu kunjungan punya slot tetap ditambah slot otomatis untuk
setiap hasil penunjang:

| Slot | Cara mengisi |
|---|---|
| **1 SEP** | **Generate** (PDF dibuat dari data SEP) atau **Upload** |
| **2 GROUPING** | **Upload** (mis. hasil Cetak Klaim E-Klaim, §4 langkah 17) |
| **3 REKAM MEDIS** | **Generate** (khusus RJ & UGD; RI belum tersedia — upload) |
| **4 SKDP** | **Generate** dari surat kontrol, atau upload |
| **5 LAIN-LAIN** | Upload |
| **HASIL LAB #n** | **Generate** per nomor pemeriksaan lab |
| **HASIL RADIOLOGI #n** | **Lihat Hasil** / **Lihat Foto**, lalu **Salin ke Berkas** (menyalin PDF hasil radiolog; klik lagi = **Salin ulang**, menimpa) |

![Jendela Berkas BPJS — tabel slot dengan tombol Generate/Upload/Lihat](img/cmx-02-berkas-bpjs.jpg)

| Tombol | Hasil |
|---|---|
| **Upload** / **Replace** | Pilih file **PDF atau JPG, maksimal 5 MB**; langsung tersimpan (*"Berkas berhasil di-upload: …"*) |
| **Lihat** | Membuka berkas di jendela pratinjau |
| Hapus | Konfirmasi *"Yakin hapus berkas …?"* |
| **Gabung jadi 1 PDF** | Semua slot berisi digabung urut slot menjadi satu PDF yang diunduh dengan nama **No. SEP**; JPG diubah ke halaman PDF. Slot kosong dilewati |

| Pesan | Sebab |
|---|---|
| *"Data SEP tidak ditemukan untuk RJ ini."* | SEP belum terbit di pendaftaran |
| *"Data surat kontrol (SKDP) belum tersedia."* | Surat kontrol belum dibuat |
| *"Hasil radiologi belum tersedia (radiografer belum upload)."* | Tunggu radiologi ([Bagian 5](05-radiologi.md)) |
| *"Belum ada berkas untuk digabung."* | Semua slot kosong |

---

## 4. Kirim iDRG / INACBG

Aksi **Kirim iDRG / INACBG** → jendela **Kirim iDRG / INACBG (E-Klaim Kemenkes)**. Bagian atas menampilkan
identitas pasien; buka **Cara Pakai — Alur iDRG / INACBG** untuk ringkasan alurnya. Pasien non-BPJS ditolak:
*"Kirim iDRG hanya untuk pasien BPJS."*

![Jendela Kirim iDRG / INACBG — kartu A. Setup Klaim](img/cmx-03-idrg-setup.jpg)

Kartu langkah **muncul bertahap**: B tampil setelah klaim dibuat, C setelah iDRG final, D setelah INA-CBG final.
Setiap tombol berbicara langsung dengan server E-Klaim; hasilnya tersimpan di kunjungan pasien sehingga jendela
bisa ditutup dan dilanjutkan kapan saja. Nomor langkah di bawah = nomor di kartu.

### A. Setup Klaim

| No | Langkah | Isi / catatan |
|---|---|---|
| 1 | **Generate Nomor Klaim** | **Hanya** untuk pasien khusus tanpa SEP (COVID-19, KIPI, bayi baru lahir, co-insidens). Nonaktif bila SEP sudah ada |
| 2 | **Buat Klaim Baru** | Mendaftarkan No. SEP ke E-Klaim. Tampil **Nomor SEP** dan **Hospital Admission ID**. *"Nomor SEP / claim_number kosong. Pasang SEP VClaim dulu atau generate_claim_number."* bila SEP belum ada |
| 3 | **Simpan Data Klaim** | Form data klaim — lihat tabel berikut |

Form **Simpan Data Klaim** terisi otomatis; **↻ Sync dari Kasir** mengisi ulang dari rincian tagihan terbaru:

| Isian | Asal otomatis |
|---|---|
| **Nomor SEP**, **Nomor Kartu BPJS**, **Jenis Kartu** | SEP & master pasien |
| **Tgl Masuk / Tgl Pulang** | RJ/UGD: tanggal kunjungan (keduanya sama) · RI: tanggal masuk & tanggal keluar |
| **Cara Masuk**, **Jenis Rawat** | GP · RJ/UGD = *2 — Rawat Jalan*, RI = *1 — Rawat Inap* |
| **Kelas Rawat**, **Hak Kelas BPJS** | Hak kelas peserta dari SEP (RI: tombol **↻ Cek BPJS** menanyakan ulang ke BPJS) |
| **Umur (Tahun / Hari sisa)** | Tanggal lahir vs tanggal masuk |
| **Discharge Status** | *1 — Atas Persetujuan Dokter* (ubah bila Dirujuk / APS / Meninggal / Lain-lain) |
| **DPJP** | RJ/UGD: dokter kunjungan · RI: **DPJP Utama** dari Leveling Dokter |
| **Tarif RS** per kelompok | Dari tagihan kasir (konsultasi, tenaga ahli, penunjang, radiologi, laboratorium, obat, kamar, dst.) dan **Total Tarif** |
| **Berat Lahir**, **APGAR** | Hanya untuk bayi usia 0–28 hari |
| **Persalinan** (RI) | Muncul untuk diagnosa persalinan: gravida, partus, usia kehamilan, data kelahiran |
| **Pasien TB** | Centang → isi **No. Registrasi SITB** → **Validasi SITB** (wajib sebelum Final iDRG) |

Lalu **Simpan Data Klaim** (berikutnya **Simpan Ulang Data Klaim**) → *"Data klaim tersimpan di E-Klaim."*

| Pesan | Yang dilakukan |
|---|---|
| *"DPJP kosong di Daftar RJ. …"* / *"DPJP Utama kosong di Pengkajian Awal RI (levelingDokter). …"* | Lengkapi dokter di pendaftaran / Leveling Dokter EMR RI, atau ketik manual |
| *"Tgl lahir pasien kosong. …"* | Lengkapi Master Pasien atau isi umur manual |
| *"Tanggal Keluar kosong — pasien belum check-out …"* | Selesaikan proses pulang di kasir ([Bagian 10 §7](10-pulang-rawat-inap.md#7-pasien-resmi-pulang-kasir-apa-yang-menahannya)) |

> ⚠️ Tarif RS dihitung dari tagihan **saat Sync/Simpan**. Bila kasir mengubah tagihan sesudahnya, klik
> **↻ Sync dari Kasir** lalu **Simpan Ulang Data Klaim** sebelum grouping.

![Form Simpan Data Klaim — tarif RS per kelompok dan Total Tarif](img/cmx-04-set-data-klaim.jpg)

### B. Coding iDRG

| No | Langkah | Isi / catatan |
|---|---|---|
| 4 | Diagnosa iDRG | Terisi dari EMR (primer di depan). Ubah lewat **Cari Diagnosa (untuk klaim iDRG)**, hapus per baris, atau **↻ Sync dari EMR**. *Coder edit di sini, EMR tidak terganggu.* |
| 5 | Prosedur iDRG | Sama, dari EMR. Mendukung jumlah pengulangan (+N) untuk tindakan berulang |
| 4+5 | **Set Diagnosa & Prosedur iDRG** | Mengirim keduanya sekaligus (berikutnya **Set Ulang …**) |
| 6 | **Grouping iDRG Stage 1** | Hasil: **DRG**, MDC, cost weight, NBR, **Total Klaim** |
| 7 | **Grouping iDRG Stage 2 — Topup** | Hanya bila Stage 1 menampilkan *Perlu Stage 2 (n opsi)* — pilih topup yang dipakai |
| 8 | **Final iDRG** | Mengunci hasil iDRG. **↶ Edit Ulang iDRG** membuka lagi (hasil grouping dihapus, grouping ulang) |
| 9 | **Import Coding iDRG → INACBG** | Menyalin seluruh kode iDRG menjadi koding INA-CBG |

![Kartu Grouping iDRG Stage 1 — DRG, cost weight, Total Klaim](img/cmx-05-grouping-idrg.jpg)

| Pesan | Artinya |
|---|---|
| *"Kode … tidak boleh sebagai diagnosa primer (accpdx='N')."* | Kode itu hanya boleh sebagai diagnosa sekunder — pilih primer lain |
| *"Tidak ada diagnosa untuk dikirim. Tambah via LOV atau Sync dari EMR."* | Daftar kosong |
| Hasil *Ungroupable (MDC 36)* | Kombinasi kode tidak bisa dikelompokkan; **Final iDRG** nonaktif — perbaiki koding lalu grouping ulang |
| *"Stage 1 menghasilkan topup_options — Stage 2 wajib dijalankan dulu."* | Jalankan langkah 7 |
| *"Pasien TB: validasi No. Registrasi SITB dulu sebelum Final iDRG (cegah error E2066)."* | Kembali ke Simpan Data Klaim |

### C. Coding INA-CBG

| No | Langkah | Isi / catatan |
|---|---|---|
| 10–11 | Diagnosa & Prosedur INA-CBG | Hasil import; **↻ Sync dari iDRG** mengulang import. Kode bertanda *IM tidak berlaku* diganti kode non-IM. Kirim dengan **Set Diagnosa & Prosedur INACBG** |
| 12 | **Grouping INACBG Stage 1** | Hasil: **CBG**, base rate, **Tarif Total** |
| 13 | **Grouping INACBG Stage 2 — Special CMG** | Hanya bila muncul pilihan special CMG (implan/prostesis, dsb.) |
| 14 | **Final INACBG** | Nonaktif bila kode CBG diawali **X** (*Ungroupable (X)*). **↶ Edit Ulang INACBG** untuk revisi |

![Kartu Grouping INACBG Stage 1 dan 2 — kode CBG dan Tarif Total](img/cmx-06-grouping-inacbg.jpg)

### D. Finalisasi Klaim

| No | Langkah | Isi / catatan |
|---|---|---|
| 15 | **Final Klaim** | NIK koder diambil dari akun Anda. **↶ Edit Ulang Klaim** membuka lagi |
| 16 | **Kirim Klaim ke Data Center** | Aktif setelah klaim final → *"Klaim terkirim ke data center."* |
| 17 | **Cetak Klaim & Cek Status** | **Cetak Klaim** menampilkan PDF klaim (bisa diunduh — simpan ke slot **GROUPING** di Berkas BPJS); **Cek Status** menampilkan status SEP di BPJS |

![Kartu D — Final Klaim, Kirim Klaim, Cetak Klaim](img/cmx-07-final-kirim.jpg)

> ⚠️ **Hapus Klaim** (di kartu Buat Klaim Baru, selama iDRG belum final) menghapus klaim di E-Klaim beserta
> **seluruh** progres iDRG/INA-CBG: *"Yakin hapus klaim …? Semua progress iDRG/INACBG ikut hilang."* Pakai hanya
> bila SEP salah.

> 💡 Urutan membuka kunci kebalikan dari urutan final: **Edit Ulang Klaim** → **Edit Ulang INACBG** →
> **Edit Ulang iDRG**. Setiap kali dibuka, grouping tahap itu harus diulang dan difinalkan lagi.

Di bagian paling bawah jendela, **Riwayat Grouping iDRG (BPJS)** memperlihatkan seluruh kunjungan BPJS pasien
ini (RJ & RI): tanggal masuk/pulang, jenis jaminan, No. SEP, tipe, CBG, status, dan petugas — berguna untuk
melihat koding kunjungan sebelumnya.

---

## 5. Rekap iDRG Rawat Jalan & Rawat Inap

Menu **Casemix → Rekap iDRG Rawat Jalan** / **Rekap iDRG Rawat Inap** (tab di halaman Casemix).

| Isian | RJ | RI |
|---|---|---|
| **Mode** | Bulan / Tanggal (Tgl Kunjungan) | Bulan / Tanggal (Tgl Pulang) |
| **Status** | Bawaan **Selesai** | Bawaan **Pulang** |
| **Klaim** | Bawaan **BPJS** | Bawaan **BPJS** |
| **Dokter (DPJP)** | — | DPJP Utama |

Kolom **Tarif (RS vs Klaim)** langsung menampilkan **Tarif RS** dan tarif **iDRG** yang tersimpan di SIRUS. Data
dari E-Klaim (CBG, diagnosa, cara keluar, tarif INA-CBG; RI ditambah ALOS) baru muncul setelah ditarik:

- tombol hijau **E-Klaim (n)** — menarik semua SEP di **halaman ini** satu per satu (tombol menampilkan *Menarik x/y…* selama proses);
- **↻** pada baris — menarik satu SEP.

Baris yang belum ditarik bertanda *belum ditarik*; yang gagal menampilkan pesan galat saat kursor diarahkan.
Ringkasan atas: **Tertarik**, **Total Tarif INA**, **Total Tarif RS**, **Total Tarif iDRG (hal. ini)**, dan **Selisih**
(tarif INA dikurangi tarif RS; merah = rugi).

![Rekap iDRG Rawat Inap setelah ditarik dari E-Klaim — ringkasan total, CBG, dan selisih tarif](img/cmx-08-rekap-idrg.jpg)

> ⚠️ Hasil tarikan **tidak disimpan** — mengganti bulan, tanggal, atau mode mengosongkannya. Tarik ulang setiap
> kali membuka rekap, dan ingat bahwa totalnya hanya mencakup baris di halaman yang tampil (atur jumlah baris
> per halaman bila perlu satu bulan penuh).

---

## 6. Kontrol Klaim Rawat Inap

Menu **Casemix → Kontrol Klaim Rawat Inap** memantau pasien **yang masih dirawat**: kamar/DPJP, klaim/SEP, tanggal
masuk, dan perbandingan **Tarif RS vs INA-CBG** (diambil dari hasil grouping INA-CBG terakhir bila sudah ada).
Gunanya memberi tanda dini bila biaya perawatan mulai melampaui tarif paket, sebelum pasien pulang.

![Kontrol Klaim Rawat Inap — kolom Tarif RS vs INA-CBG](img/cmx-09-kontrol-klaim-ri.jpg)

---

## 7. Alur kerja bulanan yang disarankan

| No | Tugas | Di mana |
|---|---|---|
| 1 | Saring bulan klaim, Klaim **BPJS**, Status **Selesai/Pulang** | Daftar Pasien Bulanan |
| 2 | Cocokkan tagihan (Lihat Tagihan) — minta koreksi ke kasir bila perlu | Daftar Pasien Bulanan |
| 3 | Lengkapi Berkas BPJS: SEP, Rekam Medis, SKDP, hasil lab/radiologi | Berkas BPJS |
| 4 | Kirim iDRG / INACBG langkah 2 → 16 per pasien | Kirim iDRG / INACBG |
| 5 | Upload PDF Cetak Klaim ke slot GROUPING, lalu **Gabung jadi 1 PDF** | Berkas BPJS |
| 6 | Tarik rekap, cocokkan total dengan pengajuan | Rekap iDRG |
| 7 | Saat dana klaim masuk: lunasi per bulan per jalur | [Bagian 26 §8](26-kas-piutang.md#8-pelunasan-klaim-bpjs-kronis) |

---

## 8. Apotek Online BPJS — klaim obat kronis RJ

> Untuk **casemix** dan **apoteker**. Obat kronis (porsi di luar INA-CBG) diklaim ke BPJS lewat web service
> **Apotek Online** langsung dari SIRUS, tanpa membuka web Apotek Online. Hak akses: *Kirim klaim Apotek Online BPJS*.

Buka menu **Casemix → Obat Kronis Rawat Jalan**, saring bulan, lalu klik **Apotek Online** di kolom Aksi pasien.
Label tombol menunjukkan keadaannya:

| Tombol | Arti |
|---|---|
| **Apotek Online** | Belum pernah diisi |
| **Apotek Online (draf)** | Sudah diisi/disimpan, belum terdaftar di BPJS |
| **Apotek Online · Terdaftar** | Resep sudah punya No. SJP apotek dari BPJS |

### 8.1 Data Resep (kolom kiri)

| Isian | Cara mengisi |
|---|---|
| **No. SEP Asal** | Terisi **apa adanya** dari kolom SEP kunjungan. Kunjungan iter berakhiran **/ITER** — hapus tambahan itu sampai tersisa **19 karakter** SEP saja. Selama belum benar muncul tulisan merah dan Kirim ditolak. Terkunci setelah resep terdaftar |
| **No. Resep** | Tidak diisi. Bertuliskan *otomatis*; saat **Kirim** SIRUS memberi nomor urut bulan itu (00001, 00002, …), mulai lagi dari 00001 tiap bulan |
| **Jenis Obat** | 1 PRB · **2 Kronis belum stabil** · 3 Kemoterapi |
| **Iterasi** | **Ya** bila resep ini resep iter |

Tgl Resep diambil dari tanggal kunjungan (dd/mm/yyyy jam). Resep paling lambat **15 hari** dari tanggal SEP.

Di bawah Data Resep ada daftar **Obat kronis kunjungan**: obat porsi **kronis** yang diserahkan apotek di
kunjungan ini (bukan qty resep utuh — porsi BPJS sudah ikut INA-CBG). Tiap baris menampilkan nama obat,
**Jml**, **Signa**, **JHO** (hari), dan catatan. Daftar ini hanya **contekan** — tidak ikut terkirim. Model kronis
lama memakai judul **Obat kunjungan** dan berisi seluruh obat kunjungan.

### 8.2 Obat non racikan

Daftar obat kiriman **mulai kosong**. Apoteker mengentri sendiri satu per satu, mengikuti daftar
**Obat kronis kunjungan** di kolom kiri.

1. Cari obatnya di kotak **Ketik kode/nama obat DPHO…** dan **pilih** dari daftar (jangan diketik kodenya —
   salah satu digit berarti obat lain).
2. Isi **Jml** · **Signa** (mis. 1 dd 1) · **JHO** (jumlah hari obat) · **Catatan**, lalu **Enter**.
   Angkanya disalin dari daftar di kolom kiri.
3. JHO dihitung otomatis = Jml ÷ (Signa1 × Signa2), dibulatkan ke atas. Contoh: 30 tablet, 1 dd 1 → JHO 30.
4. Ulangi untuk obat berikutnya. Salah entri → hapus barisnya dengan tombol tong sampah, lalu entri ulang.

### 8.3 Obat racikan

Satu racikan = beberapa **bahan** yang dibungkus jadi satu. Tiap racikan punya tab sendiri: **R1**, **R2**, …;
tabel hanya menampilkan bahan racikan yang tabnya aktif.

1. Klik tab **Racikan**, lalu sub-tab **R1**.
2. Cari & pilih **obat DPHO** bahan pertama.
3. Isi **Permintaan** (jumlah bungkus) → **Jml** bahan → **Signa** → **Catatan** → **Enter**.
4. Bahan berikutnya di racikan yang sama: cari obat lagi → Jml → Signa → Catatan → **Enter**.
   Permintaan tidak ditanya lagi.
5. Racikan kedua: klik tab **+** (menjadi **R2**), lalu ulangi langkah 2–4. Klik R1 / R2 untuk berpindah.
6. **JHO tidak diisi**: dihitung otomatis = Permintaan ÷ (Signa1 × Signa2), sama untuk semua bahan satu racikan.
   Contoh: 90 bungkus, 3 dd 1 → JHO 30. Ubah **Permintaan** di atas tabel racikan bila perlu, JHO ikut berubah.
7. Saat dikirim, semua bahan satu racikan dikirim dengan No. Racikan yang sama (ke BPJS ditulis `R.01`, `R.02`, …).

| Contoh | Permintaan | Signa | JHO |
|---|---|---|---|
| R1: Paracetamol + CTM | 10 bungkus | 3 dd 1 | 4 hari |
| R2: Ambroxol | 90 bungkus | 3 dd 1 | 30 hari |

### 8.4 Kirim & memeriksa di BPJS

1. Klik **Kirim ke Apotek Online**. SIRUS membaca SEP, mendaftarkan resep (dapat **No. SJP apotek**), lalu
   mengirim obat satu per satu. Berhasil: muncul notifikasi *Klaim terkirim. No. SJP …* dan tiap obat bertanda
   *Terkirim*. Ditolak: pesan BPJS tampil di **kotak merah** di bawah daftar obat.
2. Obat yang ditolak tetap bertanda *Belum terkirim* — perbaiki atau buang barisnya, lalu klik **Kirim** lagi.
   Hanya obat yang belum terkirim yang dikirim ulang.
3. Sebelum kirim, klik **Riwayat Obat Peserta** di kaki modal: obat yang diklaim peserta 90 hari terakhir di BPJS.
   Obat yang juga ada di daftar kirim diberi tanda **Ada di daftar kirim** — bila masih dalam masa pakai, BPJS
   menolaknya (*Obat Beirisan dengan pemakaian obat*), jadi ganti obat atau tunggu masa pakainya habis.
   **Cek di BPJS** menampilkan tabel **Obat Tercatat di BPJS** (obat, jumlah · signa · hari, permintaan racikan,
   harga) untuk dicocokkan.
4. **Dokter Resep**, **Poli Resep**, dan **Tgl Resep** di kolom kiri ikut dikirim ke BPJS (kode BPJS-nya tampil di
   bawah isian). Bawaannya dari kunjungan RJ; klik **Ubah** untuk memilih dokter/poli lain atau ketik tanggal lain
   (dd/mm/yyyy) — boleh berbeda dari SEP (mis. SEP UGD, resep poli Jiwa). **Kembalikan … ke data kunjungan** membatalkan
   perubahan. Ketiganya terkunci setelah No. SJP terbit; untuk mengganti, Hapus Resep dulu.
5. Salah obat setelah terkirim: hapus barisnya (hapus di BPJS juga). Salah resep: **Hapus Resep** — data kembali
   jadi draf, dan kiriman berikutnya mendapat No. Resep baru.

> 💡 Resep **iter** bulan berikutnya: buat kunjungan ulangan dari **Salin** di Daftar Pasien Iter
> ([Bagian 20](20-apotek-rawat-jalan.md)), selesaikan Administrasi, lalu kirim dari menu ini seperti biasa —
> jangan lupa hapus **/ITER** di No. SEP Asal.

### 8.5 Checklist UAT BPJS (Web Service Apotek 2.0)

> Untuk **Tim IT** dan **Tim Farmasi** saat pengujian bersama BPJS (PMR & ITHD KC). Dokumen BPJS:
> *Checklist Pengujian Integrasi Sistem — Web Service Apotek 2.0 (User Acceptance Test)*. Kolom **HASIL** diisi
> Sesuai/Tidak, kolom **SCREEN CAPTURE** diisi tangkapan layar SIRUS dari langkah di bawah.
> Syarat: kredensial di **Sistem → Pengaturan Integrasi → BPJS Apotek Online** sudah aktif (Cons ID terdaftar
> untuk Apotek), dan SEP uji masih ≤ 15 hari.

Tiga layar yang dipakai:

- **Apotek → Referensi Apotek Online** — tab *Setting Apotek · Faskes · Poli · Spesialis · Obat DPHO · Riwayat Peserta*.
- **Casemix → Obat Kronis Rawat Jalan → Apotek Online** — modal klaim (§8.1–8.4).
- **Apotek → Laporan Klaim Apotek Online** — monitoring klaim.

**Modul referensi (1–6)**

| No | Butir checklist | Cara di SIRUS |
|---|---|---|
| 1 | Get Referensi Apotek | Referensi Apotek Online → tab **Setting Apotek** → isi **Kode Apotek (KDPPK)** → tarik |
| 2 | Get Referensi PPK | Tab **Faskes** → pilih jenis faskes, ketik nama → tarik |
| 3 | Get Referensi Obat | Tab **Obat DPHO** → pilih jenis obat & tanggal resep → tarik. Juga terlihat di kotak cari DPHO di modal |
| 4 | Get Referensi Poli | Tab **Poli** → ketik nama poli → tarik |
| 5 | Get No Kunjungan / SEP | Modal Apotek Online → **Kirim**. SEP dibaca otomatis lebih dulu; resep terdaftar = SEP terbaca. Gagal baca: kotak merah *Baca SEP gagal — …* |
| 6 | Get Referensi Spesialis | Tab **Spesialis** → tarik |

**Modul resep (9–11)** — semuanya dari modal Apotek Online.

| No | Butir checklist | Cara di SIRUS |
|---|---|---|
| 9.1 | Pembuatan resep RJTL | Pasien RJ kronis → entri obat → **Kirim**. Kotak hasil menampilkan **No. SJP apotek** |
| 9.2 | Pembuatan resep RITL | ⚠️ Belum tersedia — Apotek Online di SIRUS baru untuk Rawat Jalan |
| 9.3 | Pembuatan resep RJTP | ⚠️ Belum tersedia — sama dengan 9.2 |
| 9.4 | Resep iterasi 1 (kemo/kronis) | **Iterasi** = *Iterasi* → Kirim |
| 9.5–9.6 | Resep iterasi 2 & 3 | Kunjungan iter bulan berikutnya (Salin di Daftar Pasien Iter) → Iterasi = *Iterasi* → Kirim |
| 9.7 | Validasi melebihi batas iterasi | Kirim iterasi ke-4 untuk resep yang sama → tangkap tolakan BPJS di kotak merah |
| 9.8 | Validasi No. Resep sudah digunakan | SIRUS memberi nomor urut sendiri dan **mencoba ulang sekali** dengan nomor berikutnya bila ditolak. Tangkap kotak merah yang memuat tolakan pertama |
| 9.9 | Validasi resep > 15 hari dari tgl SEP | Kirim memakai SEP berumur > 15 hari → *Resep melewati batas 15 hari dari tanggal SEP …* |
| 9.10 | Validasi obat PRB membaca status PRB | **Jenis Obat** = *1 PRB* untuk peserta bukan PRB → tangkap tolakan |
| 9.11 | Validasi status keaktifan peserta | Kirim memakai SEP peserta tidak aktif → tangkap tolakan |
| 9.12 | Validasi kode jenis obat tidak sesuai | Pilih **Jenis Obat** yang tidak sesuai SEP → tangkap tolakan |
| 9.13 | Validasi SEP RITL tidak boleh iterasi | ⚠️ Belum bisa diuji — butuh resep RITL (lihat 9.2) |
| 10 | Get Daftar Resep | ⚠️ Belum ada layarnya (fungsi sudah ada di sistem, belum dipasang di menu) |
| 11.1 | Hapus resep | Resep yang sudah punya SJP → **Hapus Resep** (kiri bawah) → konfirmasi. Data kembali jadi draf |
| 11.2 | Validasi hapus resep sudah diverifikasi | Ulangi 11.1 pada resep yang sudah diverifikasi BPJS → tangkap tolakan |

**Modul obat & klaim (12–16)**

| No | Butir checklist | Cara di SIRUS |
|---|---|---|
| 12.1 | Insert obat non racikan / racikan | Entri obat di tab **Non Racikan** dan **Racikan** → **Kirim**. Tiap obat bertanda *Terkirim* |
| 12.2 | Validasi peserta mendapat obat yang sama | Kirim obat yang sama dengan resep sebelumnya → tangkap tolakan (baris tetap *Belum terkirim*) |
| 12.3 | Validasi kode obat tak sesuai jenis resep | Pilih obat DPHO di luar jenis obat resep → Kirim → tangkap tolakan |
| 12.4 | Validasi tambah obat sudah diverifikasi | Tambah obat pada resep yang sudah diverifikasi → **Kirim Obat yang Belum** → tangkap tolakan |
| 12.5–12.6 | Entri obat iterasi 1 & 2 | Entri obat pada resep 9.4 dan 9.5 → Kirim |
| 12.7 | Validasi obat tidak ada di referensi iterasi | Pada resep iterasi 2, entri obat yang tidak ada di iterasi 1 → tangkap tolakan |
| 13.1 | Hapus data obat | Baris obat *Terkirim* → tombol tong sampah → konfirmasi (terhapus di BPJS juga) |
| 13.2 | Validasi hapus obat sudah diverifikasi | Ulangi 13.1 pada resep terverifikasi → tangkap tolakan |
| 14 | Get Data Obat | Modal → **Cek di BPJS**. Tampil daftar obat yang tercatat di BPJS untuk SJP itu |
| 15 | Daftar Pelayanan Obat | Referensi Apotek Online → tab **Riwayat Peserta** → No. Kartu & rentang tanggal → tarik |
| 16 | Monitoring Data Klaim | **Laporan Klaim Apotek Online** → pilih periode, jenis obat, status (Baru / Verifikasi) → **Tarik** |

> Tolakan pada butir validasi berasal dari BPJS; SIRUS menampilkannya apa adanya di kotak merah.
>
> **Menyiapkan SEP uji:** SEP **UGD** tidak butuh biometrik — paling cepat (dipakai uji 18-12-2026). SEP **Rawat Jalan**
> langsung butuh verifikasi biometrik peserta sesuai aturan BPJS. Jenis layanan (RJTL/RITL) dibaca BPJS dari SEP,
> tidak ada pilihannya di SIRUS. Panduan lengkap untuk hari UAT: *Panduan UAT Apotek Online BPJS - SIRUS.pdf*.

**Hasil uji di server uji BPJS — 18 Desember 2026**

Diuji lewat layar SIRUS (Chrome) dengan Cons ID Apotek **6323**, Kode Apotek **0184A012**, memakai SEP UGD uji
`0184R0061226V000002`. Dokumen terisi beserta tangkapan layarnya: *Checklist UAT Bridging Apotek - HASIL UAT SIRUS.docx*.

| Butir | Hasil | Bukti / catatan |
|---|---|---|
| 1–6 Referensi | ✅ | Data asli BPJS tampil di tiap tab |
| 9.1 Resep RJTL | ✅ | No. SJP `0184A01212260000001` |
| 9.4 Resep iterasi 1 | ✅ | BPJS: *No SEP RS sudah dilakukan iterasi sebanyak 0*. Daftar Resep BPJS menulis FLAGITER False — tanyakan ke BPJS |
| 9.9 Resep > 15 hari | ✅ | *(405) Resep tgl kunjungan 2026-09-11 sudah melebih 15 hari* |
| 9.12 Jenis obat tak sesuai | ✅* | Resep jenis Kemoterapi di SEP non-kemo **diterima**; tolakan baru muncul saat obat dikirim |
| 11.1 Hapus resep | ✅ | |
| 12.1 Obat non racikan + racikan | ✅ | Racikan terkirim sebagai `R.01`. JMLOBT 10 + Permintaan 10 bks dicatat BPJS jumlah **50** — tanyakan ke BPJS |
| 12.2 Obat yang sama | SIRUS | Dicegah di layar: *Obat itu sudah ada di daftar*. Tolakan BPJS lintas resep belum terpicu |
| 12.3 Obat tak sesuai jenis resep | ✅ | *(404) Kode Obat tidak sesuai dengan Jenis Resep* |
| 12.5 Obat iterasi 1 | ✅ | |
| 13.1 Hapus obat | ✅ | Termasuk obat racikan |
| 14 Cek data obat | ✅ | |
| 15 Riwayat peserta | ✅ | |
| 16 Monitoring klaim | ✅ | Terhubung; periode 12/2026 *Data tidak ditemukan* (belum ada klaim diajukan) |

Belum diuji, dan apa yang dibutuhkan:

- **9.5–9.7, 12.6–12.7 (iterasi 2–4):** kunjungan iter bulan berikutnya dari resep iterasi 1 di atas (Januari–Februari 2027).
- **9.8 (No. Resep terpakai):** tidak terpicu karena SIRUS memberi nomor urut sendiri.
- **9.10 (PRB) & 9.11 (peserta tidak aktif):** butuh SEP uji peserta non-PRB / tidak aktif dari BPJS.
- **11.2, 12.4, 13.2 (sudah diverifikasi):** butuh resep yang sudah diverifikasi verifikator BPJS.
- **9.2, 9.3, 9.13, 10:** fitur belum ada di SIRUS (RITL, RJTP, layar Daftar Resep).

---

## Ceklis

- [ ] Akun koder terhubung ke karyawan dan NIK karyawan terisi (syarat Final Klaim)
- [ ] Role koder punya hak **Kirim iDRG / INACBG**, **Lihat Tagihan**, dan **Berkas BPJS**
- [ ] Semua kunjungan BPJS bulan klaim berstatus Selesai (RJ/UGD) atau Pulang (RI)
- [ ] Tagihan sudah final sebelum **Simpan Data Klaim** (atau sudah **Sync dari Kasir** ulang)
- [ ] Tidak ada klaim yang tertahan di *Ungroupable* atau di Stage 2 yang belum dijalankan
- [ ] Pasien TB sudah tervalidasi SITB
- [ ] Setiap klaim sampai langkah **Kirim Klaim ke Data Center**
- [ ] Berkas BPJS lengkap dan digabung per SEP
- [ ] Rekap iDRG ditarik dan totalnya dicocokkan sebelum pengajuan
- [ ] Obat kronis RJ bulan itu sudah **Terdaftar** di Apotek Online (semua obat berkode DPHO & terkirim)

Kembali ke awal: [Bagian 0 — Cara Kerja SIRUS](00-cara-kerja-sirus.md).
