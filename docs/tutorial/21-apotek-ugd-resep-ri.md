# Tutorial SIRUS — Bagian 21: Apotek UGD & Resep Rawat Inap

> Untuk **apoteker** dan **petugas apotek** (role *Apoteker*, *Admin*; *Manager Medis* bisa melihat), serta **TU**
> untuk pembayaran resep rawat inap. Bagian ini membahas resep pasien UGD, rekonsiliasi obat bawaan, dan lembar
> resep pasien rawat inap.
>
> Sebelumnya: [Bagian 20 — Apotek Rawat Jalan](20-apotek-rawat-jalan.md). Bagian ini banyak memakai cara kerja
> yang sama (Telaah, TaskId, Administrasi Obat) — baca Bagian 20 dulu. Resep ditulis dokter di
> [Bagian 7 — EMR UGD](07-emr-ugd.md) dan [Bagian 9 — EMR Rawat Inap](09-emr-rawat-inap.md).
> Pemantauan seluruh terapi obat pasien rawat inap dalam satu layar: [Bagian 31 — PTO Rawat Inap](31-pto-rawat-inap.md).

Perbedaan utama ketiga jalur:

| Hal | Rawat Jalan | **UGD** | **Rawat Inap** |
|---|---|---|---|
| Satu baris antrian = | satu kunjungan | satu kunjungan | **satu lembar resep** (SLS) — pasien bisa punya banyak |
| Syarat TaskId6 | TaskId5 (keluar poli) | tidak ada | tidak ada |
| Kirim TaskId ke BPJS | ya (poli spesialis) | tidak | tidak |
| CITO dari dokter | — | ya | ya |
| Tagihan obat | Administrasi kunjungan → kasir RJ | Administrasi kunjungan → kasir UGD | **dibayar per lembar resep** di tab **Kasir** apotek, atau masuk **Bon Inap** |
| Stok apotek berkurang saat | kasir Post Transaksi | kasir Post Transaksi | lembar resep di-**Post Transaksi** |

Menu: **Apotek → Antrian Apotek** (tab **UGD** / **Rawat Inap**), atau langsung **Apotek → Antrian Apotek UGD** /
**Apotek → Antrian Apotek RI**.

![Halaman Antrian Apotek tab UGD dengan baris CITO merah di atas](img/aptri-01-antrian-ugd.jpg)

---

## 1. Apotek UGD — daftar antrian

Tampilan dan filternya sama dengan RJ ([Bagian 20 §1–2](20-apotek-rawat-jalan.md)): **Tanggal**, **Obat
Diserahkan** (default *Belum Diserahkan*), **Dokter**, **Klaim**, **Auto Refresh**, **Per Halaman**. Pencarian:
*Cari No UGD / No RM / Nama Pasien / Dokter...*. Bedanya:

| Hal | Di UGD |
|---|---|
| Kolom kedua | **Dokter** (tanpa poli), badge klaim, No SEP, **No UGD** |
| **CITO** | Dokter menyalakan **CITO — didahulukan apotek** di E-Resep UGD. Selama pasien belum dibayar, barisnya merah dan selalu di **paling atas** |
| Status | Mengikuti status kunjungan: **Antrian** (belum bayar) · **Selesai** (sudah dibayar) · **Batal** · **Transfer Inap** |
| Kolom Kasir | *Belum Bayar* / *Selesai Pembayaran* / *Transfer Inap* / *Batal* |

Urutan baris: CITO aktif → punya nomor antrian apotek (nomor terbesar dulu) → ber-resep → jam masuk apotek.

---

## 2. Apotek UGD — TaskId6, telaah, administrasi, TaskId7

| Langkah | Tombol | Bedanya dengan RJ |
|---|---|---|
| Resep mulai dikerjakan | **TaskId6** | Tidak perlu TaskId5. Pasien mendapat nomor antrian apotek UGD (urut per hari). *"Berhasil masuk apotek pada …."* Klik ulang: *"TaskId6 sudah dicatat pada …."* — tidak ada yang berubah |
| Telaah | **Telaah Resep & Obat** | Sama persis dengan RJ: 15 butir telaah resep, 4 butir telaah obat, **Simpan Telaah**, **TTD-E** khusus Apoteker, **Buka Kunci** oleh Admin/Manager |
| Obat | **Administrasi** → tab **Obat** | Sama dengan RJ (§5 Bagian 20): obat non-racikan dari E-Resep sudah ada, bahan racikan di-**Ambil** dari kotak **Racikan dari e-Resep**, obat pengganti dimasukkan apotek, cek **Stok Apotek**, **Etiket** per baris. Tanpa sakelar Kronis/Iter |
| Status pengambilan | **Status Pengambilan Obat** · **Keterangan Pasien** · **Administrasi Selesai** | Sama dengan RJ |
| Cetak | **Cetak E-Resep** | PDF E-Resep UGD beserta hasil telaah |
| Obat diserahkan | **TaskId7** | *"Berhasil keluar apotek pada …."* Syarat TaskId6: *"TaskId6 (Masuk Apotek) harus dilakukan terlebih dahulu."* |

![Jendela Telaah Resep & Obat pasien UGD](img/aptri-02-telaah-ugd.jpg)

> ⚠️ Sama seperti RJ: racikan dan obat pengganti hanya tertagih dan memotong stok bila sudah ada di tabel **Obat**
> (racikan: klik **Ambil** di kotak Racikan dari e-Resep).
> E-Resep dokter tidak ikut berubah. Setelah kasir UGD memposting, tab Obat terkunci
> (*"Pasien sudah pulang, transaksi terkunci."*).

Pasien UGD yang ditransfer ke rawat inap berstatus **Transfer Inap**; obat UGD-nya ikut ditagihkan lewat kunjungan
rawat inap, dibahas di [Bagian 12 — Transfer Antar Unit](12-transfer-antar-unit.md).

---

## 3. E-Resep UGD dari sisi apotek

E-Resep UGD ditulis dokter dari EMR ([Bagian 7 §9](07-emr-ugd.md)). Yang perlu diketahui apotek:

- Sakelar **CITO — didahulukan apotek** di kepala jendela E-Resep langsung tersimpan (badge **CITO** merah). Di
  antrian apotek, resep CITO naik ke paling atas.
- Obat **Non Racikan** langsung masuk tab Obat Administrasi; **Racikan** tampil di kotak **Racikan dari e-Resep**
  dan baru tertagih setelah apotek menekan **Ambil** (§2).
- Tombol **Simpan** di E-Resep menyalin daftar obat menjadi teks Terapi di EMR. Bila EMR sudah dikunci:
  *"EMR sudah terkunci, terapi tidak dapat disimpan."*
- Setelah kunjungan dibayar, E-Resep terbuka baca-saja.

---

## 4. Rekonsiliasi Obat UGD (obat bawaan pasien)

**Unit Gawat Darurat → Pelayanan UGD** → **⋯** pada baris pasien → **Rekonsiliasi Obat** (*Obat Bawaan Pasien*).
Menu ini muncul bagi pemegang hak **Rekonsiliasi obat (titik-3)** — awalnya Admin, Apoteker, Manager Umum, Manager
Medis. Selain itu: *"Hanya Apoteker / Admin yang dapat mengisi Rekonsiliasi Obat dari layar ini."*

Daftar ini sama dengan tab **Rekonsiliasi Obat** di Anamnesa EMR UGD — perawat dan apoteker mengisi data yang sama,
dan isian keduanya digabung (tidak saling menimpa).

![Jendela Rekonsiliasi Obat dengan form entri dan sakelar Sudah direkonsiliasi](img/aptri-03-rekonsiliasi.jpg)

| Isian | Isi | Keterangan |
|---|---|---|
| **Nama Obat** | Obat yang dibawa / dipakai pasien | Wajib. Nama kembar ditolak: *"Obat sudah ada dalam daftar."* |
| **Dosis** | mis. *1x1 tab* | Wajib |
| **Rute** | Oral · Sublingual · IV · IM · SC · Inhalasi · Topikal · Rektal · Tetes Mata · Tetes Telinga · Lainnya | Wajib |
| **Dibawa Saat Ranap** · **Digunakan Saat Ranap** · **Lanjut Saat Pulang** | Ya / Tidak | Keputusan lanjut-tidaknya obat |
| **Tambah** | Menyimpan baris (langsung tersimpan, tanpa tombol Simpan lain) | *"Rekonsiliasi obat tersimpan."* |

Setelah semua obat bawaan dikaji, nyalakan **Sudah direkonsiliasi** — status berubah dari *Belum direkonsiliasi
Apoteker* menjadi *Sudah direkonsiliasi Apoteker* beserta nama & jam. Nyalakan juga bila pasien **tidak** membawa
obat apa pun, supaya terbedakan dari "belum dikaji".

> ⚠️ Form terkunci setelah EMR UGD dikunci: *"Kunjungan sudah selesai, form terkunci."*

Untuk pasien rawat inap, jendela yang sama dibuka dari **Rawat Inap → Daftar Rawat Inap** → **⋯** →
**Rekonsiliasi Obat** ([Bagian 9 §7](09-emr-rawat-inap.md)).

---

## 5. Resep rawat inap — daftar antrian

Dokter RI membuat **lembar resep** dan menekan **TTD & Kirim ke Apotek** ([Bagian 9 §7](09-emr-rawat-inap.md)).
Saat itu juga SIRUS membuat transaksi apotek (nomor **SLS**), menyalin obat **non-racikan** beserta harga jual ke
daftar obatnya, dan mencatat jam **Masuk Apotek**.

![Daftar Antrian Apotek RI — kolom SLS #, Resep #, CITO, status rawat](img/aptri-04-antrian-ri.jpg)

Filter: pencarian *Cari No SLS / No RM / Nama Pasien / Dokter...*, **Tanggal** (tanggal resep), **Dokter**,
**Klaim**, **Auto Refresh**, **Per Halaman**. Tidak ada filter *Obat Diserahkan* — semua lembar resep tanggal itu
tampil.

| Kolom | Isi |
|---|---|
| **Antrian & Pasien** | Kotak biru nomor antrian apotek (*belum* bila TaskId6 belum ditekan), identitas, badge *Racikan* / *Non racikan* |
| **Resep / Dokter** | **SLS #** · **Resep #** · badge **CITO** · dokter peresep · klaim · status rawat · **No RI** · SEP |
| **Status Layanan** | Tanggal resep & shift · **Antrian** (belum diproses kasir apotek) / **Selesai** (sudah Post Transaksi) · titik Telaah Resep & Telaah Obat |
| **Waktu Apotek** | **Masuk Apotek** · **Keluar Apotek** |
| **Aksi** | **TaskId6** · **TaskId7** · **Telaah Resep & Obat** · **Cetak E-Resep** · **Administrasi** |

Tombol **Resep Manual** di kanan toolbar untuk resep kertas dokter — lihat §9.

Lembar CITO yang belum Selesai berlatar merah dan berada paling atas.

---

## 6. Resep RI — TaskId6, telaah, TaskId7

**TaskId6.** Karena jam masuk sudah tercatat saat dokter mengirim resep, TaskId6 di RI terutama **memberi nomor
antrian apotek** (urut per hari): *"Nomor antrian apotek dibuat (waktu masuk sudah tercatat saat resep dikirim)."*
Klik ulang: *"Masuk apotek sudah tercatat."* Klaim Kronis (KR) mendapat nomor 999.

**Telaah Resep & Obat.** Sama dengan RJ — butir, TTD-E khusus Apoteker, Buka Kunci oleh Admin/Manager. Tambahan
di RI: kotak **Daftar Obat dalam Resep (Dokter)** menampilkan **Stok: …** apotek per obat, merah **(kurang)** bila
stok lebih kecil dari jumlah resep. Tab **Resume Rekam Medis** juga tersedia.

![Telaah resep RI dengan badge Stok (kurang) di daftar obat dokter](img/aptri-05-telaah-ri.jpg)

**TaskId7** saat obat diserahkan / diantar ke bangsal: *"Berhasil keluar apotek pada …."* Syarat:
*"Masuk apotek (TaskId6) harus dilakukan terlebih dahulu."* Sudah ada: *"Keluar apotek sudah tercatat."*

> ⚠️ **Post Transaksi juga mengisi jam Keluar Apotek.** Bila kasir apotek memposting sebelum TaskId7 ditekan,
> TaskId7 sesudahnya hanya menjawab *"Keluar apotek sudah tercatat."* Biasakan urutan **TaskId7 dulu, baru Post**.

---

## 7. Resep RI — Administrasi: tab Obat

Klik **Administrasi** (hak **Buka Administrasi**, awalnya Admin, Apoteker, TU). Jendela **Administrasi Resep Rawat
Inap** berisi ringkasan **Subtotal Obat · Jasa Karyawan · Total Tagihan · Dibayar** dan dua tab: **Obat** dan
**Kasir**. Lembar yang sudah Selesai langsung terbuka di tab Kasir.

![Administrasi Resep Rawat Inap tab Obat](img/aptri-06-administrasi-ri.jpg)

Tab **Obat** bekerja seperti tab Obat RJ: **Cari Obat** → **Qty**, **Harga**, **x/Hari**, **Per Minum**, **Takar**,
**Keterangan**, **Exp. Date** (terisi +12 bulan), **Etiket** → **Enter** untuk menyimpan
(*"Obat berhasil ditambahkan."*). Baris bisa diedit (pensil) atau dihapus (*"Hapus obat ini?"*); tombol **Etiket**
mencetak etiket per obat. Kolom tabel: **Obat · Qty · Harga · Total · Signa · Etiket · Aksi**.

- **Racikan** dari resep dokter tidak tersalin otomatis. Bahannya tampil di kotak **Racikan dari e-Resep** di bawah
  Cari Obat — cek qty usulan lalu **Ambil**, sama seperti RJ (§5.2 Bagian 20).
- Tambah, ubah, hapus obat, dan Ambil Racikan tercatat di **Log Aktivitas** rawat inap pasien beserta nomor
  resepnya, mis. *Ambil Racikan R1: ALPARA TAB x5 (SLS 277124)*.
- **Ganti obat**: hapus baris lama, tambah pengganti, tulis alasannya di **Keterangan**. Resep dokter
  (eresep di EMR RI) tidak berubah.
- Di RI tidak ada peringatan stok saat menambah obat — periksa badge **Stok** di jendela Telaah.

Tab Obat terkunci (*"Transaksi terkunci, tidak dapat ditambah."*) bila lembar sudah **Selesai** atau pasien
**sudah pulang**.

> ⚠️ Bila dokter menekan **Edit Resep** (membatalkan TTD) selama lembar masih **Antrian**, transaksi apotek lembar itu
> **dihapus** beserta semua perubahan apotek di tab Obat. Setelah dokter menandatangani ulang, lembar masuk lagi
> dengan nomor SLS baru. Koordinasikan dengan dokter sebelum mengolah resep yang mungkin dikoreksi.

---

## 8. Resep RI — tab Kasir (Post Transaksi)

Pembayaran resep rawat inap dilakukan **per lembar** di tab **Kasir**, oleh role ber-hak **Apotek Resep: posting**
(awalnya Apoteker, Admin, TU). TU juga bisa memprosesnya dari **Kasir → Resep Inap**.

![Tab Kasir — Subtotal, Jasa Karyawan, Bayar, Akun Kas, Post Transaksi](img/aptri-07-kasir-ri.jpg)

| Isian | Isi | Keterangan |
|---|---|---|
| **Subtotal Biaya** | Jumlah tab Obat | Otomatis |
| **Jasa Karyawan** | Bawaan Rp 3.000 | Bisa diubah hanya oleh pemegang hak **ubah jasa karyawan** (awalnya Admin, TU) |
| **Bayar (Rp)** | Uang yang diterima | Wajib (boleh 0): *"Nominal bayar belum diisi."* |
| **Akun Kas** | Kas/bank penerima | Wajib: *"Akun kas belum dipilih."* |
| **Post Transaksi** | Memproses | Lunas: *"Transaksi LUNAS tersimpan."* Kurang: *"Transaksi tersimpan. Sisa Rp … masuk Bon Inap."* |

Bayar penuh = **LUNAS**. Bayar sebagian atau 0 = **BON** — sisanya masuk **Bon Inap** dan ditagih saat pasien
pulang ([Bagian 10](10-pulang-rawat-inap.md)). Setelah Post:

- Status lembar menjadi **Selesai**, tab Obat terkunci, **stok apotek berkurang** sesuai tab Obat.
- Kwitansi obat langsung terbuka untuk dicetak; bisa dicetak ulang dari **Cetak Kwitansi** di kaki jendela.

Pesan penolakan:

| Pesan | Sebab |
|---|---|
| *"Akun kas anda belum terkonfigurasi. Hubungi administrator."* | User belum punya akses kas (User Control → Kelola Kas) |
| *"EMP ID belum diisi di profil user. Hubungi administrator."* | Akun belum terhubung ke Master Karyawan |
| *"Pasien sudah pulang, transaksi tidak dapat diproses."* | Rawat inap sudah ditutup |
| *"Data sudah diproses oleh user lain."* | Lembar diposting petugas lain bersamaan |

**Batal Transaksi** (hak **Apotek Resep: batal**, awalnya Apoteker, Admin, TU) → konfirmasi *"Yakin ingin
membatalkan transaksi ini? Bon Inap (jika ada) akan dihapus."* → *"Transaksi berhasil dibatalkan."* Lembar kembali
**Antrian** dan tab Obat terbuka. Tidak bisa setelah pasien pulang.

---

## 9. Resep RI — Resep Manual (resep kertas dokter)

Kadang dokter rawat inap tidak membuat e-resep, tetapi menulis **resep kertas** yang ditebus keluarga pasien ke
apotek. Agar obatnya tetap tercatat di tagihan pasien, petugas apotek membuat **Resep Manual** dari Antrian Apotek
RI. Hak: **Tambah** pada halaman Antrian Apotek RI (awalnya Admin dan Apoteker).

> ℹ️ Resep Manual hanya membuat **transaksi apotek**. **E-resep dokter di EMR RI tidak diubah**, karena e-resep
> adalah dokumen dokter dan petugas apotek tidak berwenang menulisnya. Akibatnya resep manual **tidak punya Telaah
> Resep & Obat** dan **tidak punya Cetak E-Resep**.

**Langkah 1 — pilih pasien.** Klik **Resep Manual** di kanan toolbar. Jendela **Tambah Resep Manual Rawat Inap**
langsung menampilkan pasien yang **masih dirawat** (No Inap terbaru di atas). Ketik No Inap / No RM / nama pasien
untuk menyaring, lalu klik **Pilih** pada baris pasien.

![Jendela Tambah Resep Manual Rawat Inap — daftar pasien rawat inap aktif dengan tombol Pilih](img/aptri-09-resep-manual-pasien.jpg)

**Langkah 2 — dokter penulis resep.** Kartu pasien terpilih tampil dengan tombol **Ganti Pasien** (atau **Kembali ke Daftar** di kaki jendela). **Dokter Penulis
Resep** terisi otomatis dengan **DPJP** rawat inap; klik **Ubah** bila resep ditulis dokter lain (dokter konsul,
dokter jaga). Klik **Simpan & Lanjut Entri Obat**.

![Langkah 2 — kartu pasien, Dokter Penulis Resep, dan tombol Simpan & Lanjut Entri Obat](img/aptri-10-resep-manual-dokter.jpg)

**Langkah 3 — entri obat.** Muncul *"Resep manual dibuat — lanjut entri obat."* dan jendela **Administrasi Resep
Rawat Inap** terbuka di tab **Obat**. Masukkan obat sesuai kertas resep seperti §7: **Cari Obat** → **Qty**,
**x/Hari**, **Per Minum**, **Takar**, **Exp. Date**, **Etiket** → **Enter**.

![Administrasi Resep Rawat Inap — obat dari resep kertas sudah masuk tab Obat](img/aptri-11-resep-manual-obat.jpg)

Di **Antrian Apotek RI** baris ini berlabel **Resep Manual** (kuning), tanpa titik Telaah dan tanpa tombol Telaah /
Cetak E-Resep. Selebihnya sama dengan lembar e-resep: **TaskId6**, **TaskId7**, **Print Etiket**, dan
**Administrasi → Kasir** untuk **Post Transaksi** (§8).

![Baris Resep Manual di Antrian Apotek RI, dengan tombol Resep Manual di toolbar](img/aptri-12-resep-manual-antrian.jpg)

| Pertanyaan | Jawaban |
|---|---|
| Pasien tidak muncul di daftar | Hanya pasien berstatus **Dirawat**. Pasien yang sudah pulang tidak bisa diberi resep manual. |
| Salah pilih pasien / resep tidak jadi | Hapus semua obatnya di tab Obat; bila sudah diposting, **Batal Transaksi** dulu (§8). |
| Tagihannya masuk ke mana? | Sama dengan lembar e-resep: dibayar per lembar di tab **Kasir** atau masuk **Bon Inap**, dan ikut tagihan pulang RI. |

---

## 10. Display antrian apotek UGD & RI

| Halaman | Isi |
|---|---|
| **/display/antrian-apotek-ugd** (*Antrian Resep UGD*) | **🕐 Proses Resep** = kunjungan UGD belum dibayar; **✅ Sudah Selesai** = sudah dibayar |
| **/display/antrian-apotek-ri** (*Antrian Resep Rawat Inap*) | **🕐 Proses Resep** = lembar resep belum diposting; **✅ Sudah Selesai** = sudah diposting |

Tautannya ada di halaman depan SIRUS (bagian *Display Publik*). Sama seperti display RJ, halaman perlu dimuat ulang
berkala agar datanya baru.

![Layar TV Antrian Resep Rawat Inap](img/aptri-08-display-ri.jpg)

---

## Ringkas

**UGD**

1. **Apotek → Antrian Apotek** tab UGD — dahulukan baris **CITO** merah
2. **TaskId6** → **Telaah Resep & Obat** (TTD-E Apoteker)
3. **Administrasi → Obat**: **Ambil** racikan, ganti obat + Keterangan, Etiket → **Administrasi Selesai**
4. Serahkan obat → **TaskId7** → pasien ke kasir UGD
5. Obat bawaan: **Pelayanan UGD → ⋯ → Rekonsiliasi Obat** → **Sudah direkonsiliasi**

**Rawat inap** (per lembar resep)

1. **Apotek → Antrian Apotek** tab Rawat Inap → **TaskId6** (nomor antrian)
2. **Telaah Resep & Obat** — perhatikan **Stok (kurang)**
3. **Administrasi → Obat**: **Ambil** racikan, pengganti, cetak **Etiket**
4. Antar obat → **TaskId7**
5. **Administrasi → Kasir**: Bayar + Akun Kas → **Post Transaksi** (lunas / Bon Inap)
6. Resep kertas dokter: **Resep Manual** → Pilih pasien → dokter → **Simpan & Lanjut Entri Obat** → entri obat

## Ceklis

- [ ] Role Control: **Catat TaskID 6/7** dan **Buka Administrasi** dicentang untuk petugas apotek UGD & RI.
- [ ] Hak **Apotek Resep: posting / batal** hanya untuk petugas yang memegang kas resep RI.
- [ ] Akun yang memposting resep RI punya akses kas dan **EMP ID**.
- [ ] Resep **CITO** dikerjakan lebih dulu.
- [ ] Setiap pasien UGD dengan obat bawaan direkonsiliasi, dan sakelar **Sudah direkonsiliasi** dinyalakan.
- [ ] Bahan racikan UGD & RI bertanda **Sudah diambil** di kotak Racikan dari e-Resep.
- [ ] Lembar resep RI di-**TaskId7** sebelum di-**Post Transaksi**.
- [ ] Bon Inap dicek sebelum pasien dipulangkan.
- [ ] Role Control: **Tambah** di Antrian Apotek RI hanya untuk petugas yang mengentri resep kertas.
- [ ] Resep kertas dokter RI dibuat sebagai **Resep Manual** dengan dokter penulis yang benar.

Berikutnya: [Bagian 22 — Kasir Rawat Jalan & UGD](22-kasir-rj-ugd.md).
