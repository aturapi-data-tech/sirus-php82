# Tutorial SIRUS — Bagian 11: Kamar Operasi

> Untuk **dokter & perawat ruangan** (yang menjadwalkan dan mengirim pasien ke kamar operasi), **petugas kamar operasi
> (OK)** (yang mengisi tindakan, crew, tarif, dan mengirim biaya ke tagihan), serta **dokter operator/anestesi** yang
> mengisi dokumen bedah. Melayani pasien Rawat Jalan, UGD, dan Rawat Inap.
>
> Sebelumnya: [Bagian 10 — Pulang Rawat Inap](10-pulang-rawat-inap.md). Lab & radiologi: [Bagian 4](04-laboratorium.md),
> [Bagian 5](05-radiologi.md).

Kamar operasi bekerja seperti lab: **ruangan mengirim → petugas OK memproses → biaya kembali ke tagihan kunjungan**.

| # | Siapa | Di mana | Status transaksi OK |
|---|---|---|---|
| 0 | Dokter / perawat | Menu **Operasi → Jadwal Operasi** (rencana, opsional) | — |
| 1 | Dokter / perawat ruangan | EMR → **Pelayanan Penunjang** → **Kirim ke Kamar Operasi** | **Proses Transaksi** |
| 2 | Petugas OK | Menu **Transaksi Tindakan Operasi** → tindakan, crew, bahan & alat | **Proses Transaksi** |
| 3 | Petugas OK | **Kirim ke Tagihan RJ / UGD / Rawat Inap** | **Transaksi Selesai** — biaya masuk tagihan, terkunci |
| 4 | Operator, anestesi, perawat OK | **Dokumen Pelayanan Bedah** (laporan operasi dll.) | — |

> 🔒 Selama masih ada transaksi OK berstatus **Proses Transaksi**, kunjungan RJ/UGD **tidak bisa dibayar**, pasien RI
> **tidak bisa dipulangkan**, dan transfer RJ → UGD / UGD → RI ditolak. Pesannya menyebut nomor transaksi OK yang
> tertahan. Sebabnya: biaya operasi hanya bisa dikirim ke tagihan selama kunjungan masih aktif — kalau kunjungan ditutup
> lebih dulu, biaya operasinya tidak akan pernah tertagih. Lihat [Bagian 10](10-pulang-rawat-inap.md) dan
> [Bagian 12](12-transfer-antar-unit.md).

---

## 1. Jadwal Operasi (booking)

Menu **Operasi → Jadwal Operasi** (role admin, manager medis, dokter, perawat). Halaman ini mencatat **rencana**
operasi; jadwal ini juga yang dibaca layanan antrean Mobile JKN.

Klik **Tambah Jadwal Operasi Baru** → jendela **Tambah Jadwal Operasi**:

| Isian | Keterangan |
|---|---|
| Pasien | Cari pasien (wajib) |
| **Tanggal Operasi** | dd/mm/yyyy (wajib) |
| **Status** | **Menunggu** / **Selesai** |
| **Jam Mulai** / **Jam Selesai** | HH:MM:SS (wajib); tombol **Jam Sekarang** mengisi waktu kini |
| **Cari Dokter Operator** | Wajib |
| **Kode Paket**, **Nama Paket Operasi**, **Ruang OK** | Nama paket wajib |

**Simpan**. Daftar bisa dicari (**No. Rawat, Reg, Paket...**) dan disaring **Semua Status / Menunggu / Selesai**; tiap
baris punya **Edit** dan hapus.

> ⚠️ Jadwal **tidak** membuat transaksi OK dan tidak menimbulkan biaya. Setelah operasi benar-benar dilakukan, ubah
> statusnya ke **Selesai**, dan pastikan pasien dikirim ke kamar operasi (§2) atau ditambahkan petugas OK (§3.2).

![Form Tambah Jadwal Operasi](img/ok-01-jadwal.jpg)

---

## 2. Ruangan: kirim pasien ke kamar operasi

**Rawat Jalan / UGD**: EMR → kolom **O — Objective (Pemeriksaan)** → tab **Pelayanan Penunjang** → kartu **Kamar
Operasi** → **Kirim ke Kamar Operasi**.
**Rawat Inap**: EMR → **Pemeriksaan** → tab **Order Penunjang** → kartu **Kamar Operasi**.

Jendela **Kirim Pasien ke Kamar Operasi**:

| Bagian | Isi | Maksudnya |
|---|---|---|
| **Dokter Operasi** | **Dokter Operator** dan **Dokter Anestesi** (keduanya wajib) | Pendapatan pos jasa operator/anestesi tercatat atas nama dokter ini |
| **Diagnosa Pra-Operasi** | **Cari Diagnosa (opsional)** | Tampil di layar petugas OK |
| **Rencana Tindakan** | **Cari Tindakan Operasi** → tabel Kode · Tindakan · Tarif | Boleh dikosongkan — petugas OK bisa melengkapinya setelah operasi |

Klik **Kirim ke Kamar Operasi**. Muncul *"Pasien dikirim ke Kamar Operasi — No. Txn …"* dan daftar di bawah tombol
menampilkan **Tgl Operasi · Tindakan / Dokter · Status** (**Proses Transaksi / Transaksi Selesai / Dibatalkan**).

![Jendela Kirim Pasien ke Kamar Operasi](img/ok-02-kirim.jpg)

> ⚠️ *"Kunjungan sudah ditutup di kasir, tidak dapat mengirim ke kamar operasi."* — biaya operasi tidak bisa lagi masuk
> ke kunjungan yang sudah dibayar/ditutup.

> 💡 Mengirim pasien **belum** menagih apa pun. Biaya baru masuk tagihan setelah petugas OK menekan **Kirim ke
> Tagihan** (§5).

---

## 3. Petugas OK: daftar transaksi

Menu **Penunjang → Transaksi Tindakan Operasi** (juga ada di grup **Operasi**).

| Bagian | Isi |
|---|---|
| Pencarian | **Cari No Txn / No RM / Nama Pasien...** |
| **Harian / Bulanan** | Periode tanggal operasi |
| Layanan | Semua / Rawat Jalan / UGD / Rawat Inap |
| Status | Semua / **Proses Transaksi** / **Transaksi Selesai** / **Dibatalkan** |
| Tabel | **No · Pasien · Transaksi · Tindakan / Dokter · Total Tarif · Status · Aksi** |

Kolom **Transaksi** memuat jalur, status kunjungan induk, dan tanggal. Bila kunjungannya sudah tidak aktif padahal
biaya belum dikirim, tampil peringatan **Belum ditransfer — …** beserta sebabnya.

![Daftar Transaksi Tindakan Operasi](img/ok-03-daftar.jpg)

### 3.1 Menu titik-3 di kolom Aksi

| Menu | Untuk |
|---|---|
| **Transaksi Operasi** — *Tindakan, tarif & transfer biaya* | Membuka jendela kerja (§4) |
| **Dokumen Pelayanan Bedah** | Membuka formulir klinis bedah (§6) tanpa pindah halaman |
| **Batalkan Pendaftaran** | Hanya pada Proses Transaksi, hanya untuk atasan (§7) |

Role yang hanya berhak dokumen (mis. dokter) melihat **Transaksi Operasi** nonaktif bertuliskan *"Tidak tersedia untuk
role Anda — hanya Dokumen Pelayanan Bedah"*. Baris yang **Dibatalkan** tidak bisa dibuka (*Konfirmasi ke Pendaftaran*).

### 3.2 Membuat transaksi dari sisi OK

Bila ruangan tidak mengirim (mis. operasi CITO): **Tambah Operasi** → jendela **Tambah Transaksi Tindakan Operasi**:

1. Pilih layanan **Rawat Jalan / UGD / Rawat Inap**.
2. Cari kunjungan aktif (**Ketik No Reg/No Inap / No RM / Nama pasien...**) → **Pilih** (salah? **Ganti Pasien**).
3. Pilih **Dokter Operator** dan **Dokter Anestesi** (wajib).
4. **Simpan & Lanjut Isi Tindakan** — transaksi dibuat berstatus **Proses Transaksi** dengan tarif masih kosong.

---

## 4. Mengisi transaksi operasi

Jendela **Transaksi Tindakan Operasi**: identitas pasien di atas, dengan dua angka di kanan:

- **Tagihan Pasien** — total yang akan dikirim ke tagihan.
- **Jasa On Call** — jasa tambahan petugas, **tidak** ditagihkan ke pasien.

Bagian bawah dibagi dua: **Crew & Jasa Operasi** (kiri) dan tab **Tindakan Operasi / Bahan dan Alat** (kanan). Semua
angka **tersimpan saat kursor berpindah**; **Enter** memindahkan kursor ke isian berikutnya.

![Jendela Transaksi Tindakan Operasi](img/ok-04-transaksi.jpg)

### 4.1 Tab Tindakan Operasi — isi ini dulu

Pilih **Jenis Tindakan** (tarif RI mengikuti kelas kamar; RJ/UGD tarif dasar) → sesuaikan tarif bila perlu → **Enter**.
Tabel: **Kode · Jenis Tindakan · Tarif · Aksi** (hapus per baris).

Total tindakan otomatis membentuk pos **Jasa Dokter Operator**, lalu pos lain ikut terisi:

| Pos | Terisi otomatis |
|---|---|
| Jasa Dokter Anestesi | Usulan 50% dari Jasa Dokter Operator |
| Jasa Asisten Operator, Jasa Asisten Anestesi, Biaya Instrument | Usulan 10% dari Jasa Dokter Operator |
| Biaya ON LOOP · Sewa OK · Jasa Perawat / RR · Sewa Alat | Tarif baku (50 rb · 400 rb · 100 rb · 350 rb) bila masih kosong |

> 💡 Angka persentase hanya **usulan**: boleh diubah manual, dan total mengikuti angka yang tersimpan. Usulan
> disegarkan lagi setiap tindakan ditambah/dihapus — periksa ulang pos persentase setelah mengubah tindakan.

### 4.2 Tab Bahan dan Alat

Pilih **Bahan / Alat** → qty → harga → **Enter**. Tabel **Kode · Nama Bahan / Alat · Qty · Harga · Subtotal**. Totalnya
membentuk pos **Bahan & Alat** (ditagihkan). Menambah/menghapus bahan tidak mengubah pos persentase.

### 4.3 Crew & Jasa Operasi

Panel kiri, kelompok **Ditagihkan ke pasien**, memasangkan tiap petugas dengan jasanya. Isi **setelah** tab Tindakan
Operasi (dan Bahan dan Alat) terisi, karena angka usulan baru muncul setelah ada tindakan. **Diagnosa Pra-Op** dari
ruangan tampil di atasnya.

Urutan kerja admin OK:

1. **Operator & Anestesi** — sudah terisi dari ruangan saat **Kirim ke Kamar Operasi**. Bila dokternya berbeda, klik
   **Ubah** lalu pilih dokter pengganti. Jasa Operator **otomatis** (jumlah tindakan); Jasa Anestesi usulan 50%.
2. **Asisten Operator, Asisten Anestesi, Instrument, ON LOOP** — di kotak **Ketik NIK/nama karyawan…** ketik NIK atau
   nama petugas, pilih dari daftar. Lalu cek angka di bawahnya: usulan 10% (ON LOOP tarif baku 50 rb). Ubah bila perlu,
   lalu **Tab/Enter** — angka tersimpan saat kursor berpindah.

   ![Crew: Asisten Operator, Asisten Anestesi, Instrument, ON LOOP](img/ok-06-crew.jpg)

3. **Pos Tarif Lainnya** — fasilitas, bahan, dan jasa kelompok yang tidak melekat pada orang:

   | Pos | Isi |
   |---|---|
   | **Sewa OK** · **Jasa Perawat / RR** · **Sewa Alat** | Terisi tarif baku (400 rb · 100 rb · 350 rb); ubah bila perlu |
   | **Jasa Pengganti Anestesi** | Diisi hanya bila ada jasa pengganti anestesi; biarkan *belum diisi* bila tidak ada |
   | **Bahan & Alat** | **otomatis** dari tab Bahan dan Alat — tidak bisa diketik |

   ![Pos Tarif Lainnya](img/ok-07-pos-tarif.jpg)

4. **Cek total** di kanan atas: **Tagihan Pasien** = jumlah semua pos di atas. **Jasa On Call** tampil terpisah dan
   **tidak** ditagihkan.
5. Lanjut ke [§5 Kirim ke tagihan](#5-kirim-ke-tagihan).

Penanda di samping tarif (buka panel **Arti penanda pada tarif** untuk penjelasan lengkap):

| Penanda | Arti |
|---|---|
| **Dokter** | Angka ini ditagihkan ke pasien **dan** tercatat sebagai pendapatan dokter di Laporan Pendapatan Jasa Dokter |
| **otomatis** | Tidak bisa diketik — dijumlah dari tab Tindakan Operasi atau Bahan dan Alat |
| **50% / 10%** | Usulan dari Jasa Dokter Operator; boleh diubah |
| **On Call** | Tambahan karena dipanggil di luar jadwal — **tidak ditagihkan** dan tidak ikut dikirim ke tagihan |

> ⚠️ Dokter operator dan anestesi **tidak boleh dikosongkan** (*"… wajib diisi — pilih dokter penggantinya, jangan
> dikosongkan."*). Mengganti dokter memindahkan pendapatan jasanya ke dokter baru.

---

## 5. Kirim ke tagihan

Tombol kanan bawah mengikuti jalur pasien: **Kirim ke Tagihan RJ**, **Kirim ke Tagihan UGD**, atau **Kirim ke Tagihan
Rawat Inap**. Konfirmasi: *"Transfer seluruh pos tarif operasi ini ke tagihan …? Setelah ditransfer, tarif tidak bisa
diubah lagi."* → **Ya, transfer**.

Hasilnya: tiap pos tarif menjadi baris biaya di tagihan kunjungan, status **Transaksi Selesai**, dan footer menampilkan
**Biaya sudah masuk tagihan …**. Jasa On Call tidak ikut.

| Pesan | Sebab |
|---|---|
| *"Belum ada tindakan operasi — isi tab Tindakan Operasi dulu…"* | Tanpa tindakan, pos jasa dan tarif baku belum terisi |
| *"Tidak ada tarif yang bisa ditransfer — semua pos bernilai 0."* | Semua pos nol — periksa crew & tarif |
| Tombol nonaktif + spanduk sebab | Kunjungan induk sudah ditutup/pulang/dibatalkan/ditransfer — biaya tidak bisa lagi masuk |

> 💡 Penagihan selanjutnya (Administrasi, kasir, kwitansi) dibahas di tutorial berikutnya.

---

## 6. Dokumen Pelayanan Bedah (laporan operasi)

Dibuka dari menu titik-3 **Dokumen Pelayanan Bedah** di daftar OK, atau dari **Modul Dokumen** pasien → menu kiri,
kelompok **Pelayanan Bedah**. Isinya delapan formulir menurut fase; yang sudah berisi pindah ke kelompok **Sudah Terisi**:

| Formulir | Fase | Pengisi |
|---|---|---|
| **Pengkajian Pre Operasi** | Pra-operasi | Perawat ruangan + Perawat OK + Operator (kunci = TTD 3 pihak) |
| **Pengkajian Pra Anestesi** | Pra-operasi | Dokter anestesi |
| **Asesmen Pra Induksi** | Pra-induksi | Dokter anestesi |
| **Surgical Safety Checklist** | Pra-insisi | Dokter anestesi + perawat instrumen + operator (Sign In, Time Out, Sign Out) |
| **Laporan Operasi (DPJP)** | Pasca-operasi | dr. Operator — isi lengkap segera setelah operasi |
| **Laporan Anestesi** | Pasca-operasi | Ahli anestesiologi |
| **Monitoring Pasca Anestesi** | Pasca-operasi | Petugas Recovery Room (skor Aldrete/Bromage) |
| **Instruksi Pasca Bedah** | Pasca-operasi | Ahli anestesiologi |

Cara mengisi tiap formulir:

1. Klik **Isi Formulir Baru** di kartu formulir. Jendela formulir langsung terbuka kosong.
2. Isi kolom bertanda **\*** (wajib). Untuk tanggal/jam, klik tombol **jam** agar terisi waktu sekarang.
3. Bubuhkan tanda tangan dengan tombol **TTD sebagai …** — otomatis memakai nama & TTD user yang login.
4. **Simpan Draft** — jendela menutup dan entri muncul di tabel kartu. Satu pasien boleh punya lebih dari satu entri (mis. operasi berulang).
5. Entri tersimpan bisa **Cetak** (PDF) atau **Hapus** dari tabel di kartu formulir.

**Laporan Operasi (DPJP)** antara lain memuat: Tanggal / Jam Operasi, Nama Operator, asisten & instrumentor, jenis
anestesi, Diagnosis Pra-operasi & Pasca-operasi, Jenis Tindakan Operasi, Golongan & Macam Operasi (kelas luka), Urgensi,
Jam Mulai/Selesai, **Uraian Tindakan & Temuan Operasi**, Komplikasi, Jumlah Perdarahan, transfusi, pemeriksaan PA
(spesimen), pemasangan implan (jenis, merk, nomor serial/lot), dan Instruksi Pasca-bedah.

![Kelompok Pelayanan Bedah — Laporan Operasi (DPJP) sedang dibuka](img/ok-05-laporan-operasi.jpg)

> ⚠️ Bila EMR pasien sudah **terkunci** (Read Only), formulir hanya bisa dilihat & dicetak.

---

## 7. Batal

Tombol batal ada di kiri bawah jendela transaksi dan **hanya untuk atasan** yang diberi hak batal di Role Control
(awalnya Admin / Supervisor Penunjang / Supervisor TU):

| Tombol | Muncul saat | Akibat |
|---|---|---|
| **Batalkan Pendaftaran** | Proses Transaksi | Status **Dibatalkan**; isi tindakan/bahan/crew tetap tersimpan sebagai riwayat, tidak bisa diubah lagi |
| **Batal Transaksi** | Transaksi Selesai | Seluruh baris biaya operasi dihapus dari tagihan; status kembali **Proses Transaksi** untuk diperbaiki lalu dikirim ulang |

> ⚠️ Keduanya **nonaktif** bila kunjungan induk sudah tidak aktif (dibayar/pulang/batal/ditransfer) — menghapus biaya
> dari tagihan yang sudah ditutup membuat kwitansi tidak cocok.

---

## 8. Ringkas

1. (Opsional) **Jadwal Operasi** → **Tambah Jadwal Operasi Baru**
2. Ruangan: EMR → Pelayanan Penunjang → **Kirim ke Kamar Operasi** → operator + anestesi (+diagnosa, rencana tindakan)
3. OK: **Transaksi Tindakan Operasi** → titik-3 **Transaksi Operasi** → **Tindakan Operasi** → **Bahan dan Alat** →
   **Crew & Jasa Operasi**: cek operator/anestesi, isi nama Asisten Operator, Asisten Anestesi, Instrument, ON LOOP,
   cek **Pos Tarif Lainnya** dan total **Tagihan Pasien**
4. OK: **Kirim ke Tagihan …** → status **Transaksi Selesai** — wajib sebelum pasien dibayar/dipulangkan
5. Tim bedah: **Dokumen Pelayanan Bedah** → Laporan Operasi (DPJP) dan formulir lain → TTD → **Simpan** / **Cetak**
6. Salah? Atasan: **Batalkan Pendaftaran** / **Batal Transaksi** — selama kunjungan masih aktif

Berikutnya: [Bagian 12 — Transfer Antar Unit](12-transfer-antar-unit.md).
