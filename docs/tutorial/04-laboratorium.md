# Tutorial SIRUS — Bagian 4: Laboratorium

> Untuk **dokter** (yang mengorder dan membaca hasil) dan **petugas laboratorium** (yang memproses, mengisi, dan
> mencetak hasil). Berlaku sama untuk pasien Rawat Jalan, UGD, dan Rawat Inap — satu antrian lab untuk ketiganya.
>
> Sebelumnya: [Bagian 3 — EMR Rawat Jalan: Dokter](03-emr-rj-dokter.md). Gambaran umum SIRUS:
> [Bagian 0 — Cara Kerja SIRUS](00-cara-kerja-sirus.md).

Alur lab melewati dua pihak dan tiga status:

| # | Siapa | Di mana | Status order |
|---|---|---|---|
| 1 | **Dokter / perawat ruangan** | EMR → **Pelayanan Penunjang** → **Order Laboratorium** | **Terdaftar** |
| 2 | **Petugas lab** | Menu **Penunjang → Transaksi Laboratorium** → **Proses Administrasi** | **Proses** |
| 3 | **Petugas lab** | Isi hasil → **Simpan Hasil Laboratorium** | **Selesai** — hasil terkunci, terbaca dokter di EMR |

Biaya lab masuk ke tagihan kunjungan **otomatis** saat petugas lab menekan **Proses Administrasi**. Tab Laboratorium di
layar Administrasi hanya menampilkan (tidak bisa diubah). Penagihan dibahas di tutorial berikutnya.

> 🔒 Selama masih ada order lab berstatus **Terdaftar**, kunjungan **tidak bisa dibayar** di kasir (*"Hasil Laborat
> belum selesai, pembayaran tidak bisa diproses."*), tidak bisa ditransfer RJ → UGD / UGD → RI, dan pasien rawat inap
> tidak bisa dipulangkan. Sebabnya: biaya lab baru masuk tagihan setelah Proses Administrasi — kalau kunjungan ditutup
> lebih dulu, biayanya tertinggal di luar tagihan.

---

## 1. Dokter: order lab dari EMR

**Rawat Jalan / UGD**: EMR pasien → kolom **O — Objective (Pemeriksaan)** → tab **Pelayanan Penunjang** → kartu
**Laboratorium** → **Order Laboratorium**.
**Rawat Inap**: EMR → **Pemeriksaan** → tab **Order Penunjang** → kartu **Laboratorium**.

> 📷 *Gambar menyusul:* tab Pelayanan Penunjang di EMR RJ (img/lab-01-tab-pelayanan-penunjang.jpg)

Terbuka jendela **Order Pemeriksaan Laboratorium**:

| Langkah | Isi | Maksudnya |
|---|---|---|
| 1 | Ketik di **Cari item pemeriksaan...** lalu klik kartu item | Item terpilih pindah ke daftar **Item Dipilih** di kanan; klik lagi untuk melepas |
| 2 | **Prioritas Pemeriksaan** → nyalakan **CITO — didahulukan** bila mendesak | Order tampil merah di antrian lab supaya didahulukan |
| 3 | **Diagnosis/Keterangan Klinis** (wajib) | Alasan pemeriksaan — dibaca petugas lab dan ikut tercetak |
| 4 | **Kirim Order** | Order masuk antrian lab dengan status **Terdaftar** |

> 📷 *Gambar menyusul:* jendela Order Pemeriksaan Laboratorium dengan CITO (img/lab-02-order.jpg)

Order langsung tampil di bawah tombol, berkolom **Tgl Lab · Pemeriksaan Lab · Status** (Terdaftar / Proses / Selesai,
plus tanda **CITO**).

> ⚠️ *"Pasien sudah pulang, tidak dapat menambah pemeriksaan."* — order hanya bisa dikirim selama kunjungan masih
> aktif. Setelah kunjungan ditutup di kasir/pulang, biaya lab tidak bisa lagi masuk ke tagihannya — petugas lab pun
> hanya bisa menambah order untuk **pasien aktif** (§2.2).

> 💡 Di Rawat Inap, role **Gizi** hanya bisa melihat hasil, tidak bisa mengorder.

### 1.1 Pemeriksaan ke laboratorium luar (rujukan)

Untuk pemeriksaan yang tidak dikerjakan di lab sendiri (mis. PCR, BTA, histopatologi): di kartu **Laboratorium Luar**
klik **Order Laboratorium Luar** → isi **Nama Pemeriksaan** (wajib) dan **Catatan Klinis (opsional)** → **Kirim Order**.
Statusnya di EMR: **Terdaftar → Menunggu Hasil → Selesai**. Kelanjutannya di §6.

---

## 2. Petugas lab: daftar order

Menu **Penunjang → Transaksi Laboratorium**.

> 📷 *Gambar menyusul:* daftar order laboratorium hari ini (img/lab-03-daftar.jpg)

| Bagian | Isi |
|---|---|
| Pencarian | **Cari No Checkup / No RM / Nama Pasien...** |
| **Tanggal** | Default hari ini (dd/mm/yyyy) |
| **Status** | Semua / **Terdaftar** / **Proses** / **Selesai** |
| **Layanan** | Semua / Rawat Jalan / UGD / Rawat Inap |
| Tabel | **No · Pasien · Tanggal / Layanan · Item Pemeriksaan · Status · Aksi** |

Di kolom **Tanggal / Layanan** tampil nomor pemeriksaan, jalur (Rawat Jalan / Unit Gawat Darurat / Rawat Inap), dan
status kunjungan induknya (**Aktif**, **Selesai**, **Batal**, **Transfer UGD**, **Transfer Rawat Inap**, **Dirawat**,
**Pulang**). Kolom **Item Pemeriksaan** ikut menampilkan **Klinis:** dari dokter. Order **CITO** yang belum selesai
ditandai baris merah dan lencana **CITO**.

Klik **Detail Pemeriksaan** untuk membuka jendela **Transaksi Laboratorium** (No. Checkup + lencana status).

### 2.1 Isi jendela Transaksi Laboratorium

- **Ringkasan biaya** di atas: **Pemeriksaan**, **Pemeriksaan Luar**, **Obat dan Bahan**, dan **Total Tagihan**.
- Identitas pasien (No RM, umur, alamat, telepon, NIK/BPJS, dokter pengirim, keterangan klinis).
- Tiga tab:

| Tab | Untuk |
|---|---|
| **Pemeriksaan Laboratorium** | Item dari master lab — tambah/hapus item, lalu isi hasil |
| **Pemeriksaan Luar** | Pemeriksaan yang dirujuk ke lab lain — deskripsi, tarif, hasil, nilai normal diketik manual |
| **Obat dan Bahan** | Reagen/BHP yang ditagihkan, ikut menambah Total Tagihan |

- Tombol **Etiket** (unduh PDF etiket identitas) dan **Print Etiket** (cetak langsung ke printer bernama *etiket* lewat
  print agent di komputer itu) — untuk menempel label pada tabung sampel.

### 2.2 Menambah pemeriksaan dari sisi lab

Bila ruangan tidak sempat mengorder (pasien datang membawa permintaan kertas), petugas lab bisa menambahkan sendiri:
tombol **Tambah Pemeriksaan** di daftar → jendela **Tambah Pemeriksaan Laboratorium**:

1. Pilih sumber **Rawat Jalan / UGD / Rawat Inap**.
2. Cari pasien aktif (**Cari No RM / Nama pasien aktif...**), pilih dokter pengirim.
3. Pilih item, isi **Diagnosis/Keterangan Klinis**, nyalakan **CITO — didahulukan** bila perlu.
4. **Tambah Order**.

---

## 3. Terdaftar → Proses Administrasi

Selama status **Terdaftar**, item masih bisa diubah (mis. dokter menelepon minta tambah pemeriksaan):

- Tambah: cari di **Cari item pemeriksaan...**, klik kartu item, lalu **Tambah Pemeriksaan Terpilih**.
- Hapus: tombol hapus di baris item.
- Tab **Pemeriksaan Luar**: isi deskripsi dan **Tarif (Rp)**. Tab **Obat dan Bahan**: isi BHP yang dipakai.

Bila sudah benar, klik **Proses Administrasi** (kanan bawah). Yang terjadi:

| Akibat | Maksudnya |
|---|---|
| Total lab masuk ke tagihan kunjungan induk | Kasir/administrasi tidak perlu mengetik apa pun |
| Petugas yang login tercatat sebagai pemeriksa | Nama ini muncul di cetakan hasil |
| Status menjadi **Proses** | Kolom hasil terbuka; item **tidak bisa** ditambah/dihapus lagi |

> ⚠️ *"EMP ID belum diisi di profil user Anda…"* — akun petugas lab harus punya EMP ID (diisi admin di data user).
> Tanpa itu kolom pemeriksa kosong dan **Simpan Hasil** nanti ditolak.

> 📷 *Gambar menyusul:* jendela Transaksi Laboratorium status Terdaftar (img/lab-04-terdaftar.jpg)

---

## 4. Mengisi hasil

Status **Proses**. Tabel hasil berkolom **No · Item Pemeriksaan · Hasil · Nilai Normal · Status**. Ketik hasil, tekan
**Enter** untuk pindah ke item berikutnya — hasil langsung tersimpan dan **Status** langsung dinilai sesuai jenis
kelamin pasien.

> 📷 *Gambar menyusul:* mengisi hasil dengan penanda Tinggi/Rendah/KRITIS (img/lab-05-isi-hasil.jpg)

### 4.1 Tiga jenis nilai rujukan

Cara mengisi tergantung jenis item di master laboratorium:

| Jenis | Contoh | Cara isi | Penilaian |
|---|---|---|---|
| **Kuantitatif** (rentang angka) | Hemoglobin, Gula Darah | Ketik **angka**. Koma desimal boleh (`11,9` → `11.9`), `-` bila tidak diperiksa, atau awalan `<`/`>` (`<0.5`) | **Tinggi** / **Rendah** / **Normal** |
| **Kualitatif** (teks) | HBsAg, Golongan darah | Ketik teks; bila nilai normalnya kata (NEGATIF, NON-REACTIVE) muncul saran untuk dipilih | Sama persis dengan nilai normal = normal; lain = **Abnormal** |
| **Semikuantitatif** (skor/kategori) | TUBEX, Widal, urin +1/+2 | Pilih dari daftar (dropdown) atau ketik; penulisan dibakukan otomatis (`neg` → `NEGATIF`) | Label kategori (NEGATIF / **Borderline** / POSITIF…) |

Arti warna di kolom **Status**:

| Status | Warna | Arti |
|---|---|---|
| **Tinggi** | merah | Di atas batas atas |
| **Rendah** | biru | Di bawah batas bawah |
| **Normal** | hijau | Dalam rentang |
| **Abnormal** | oranye | Hasil teks tidak sesuai nilai normal |
| **Borderline** | kuning tua | Di ambang (item semikuantitatif) |
| **KRITIS** | lencana merah + baris merah muda | Hasil yang perlu dilaporkan ke dokter **segera** |

> 💡 **KRITIS** hanya muncul pada item yang di master ditandai *nilai kritis*. Di layar isian, item kuantitatif ditandai
> KRITIS bila hasilnya Tinggi/Rendah; di tampilan hasil dan cetakan, sistem memakai **ambang kritis** dari master
> (mis. Kalium < 2,5 atau > 6,5) bila sudah diisi. Item semikuantitatif kritis menurut kategori yang dicentang kritis.

### 4.2 Hasil yang ditolak — dan kenapa

| Pesan | Sebab |
|---|---|
| *"… harus berupa angka …"* | Item kuantitatif diisi huruf — tidak bisa dinilai Tinggi/Rendah, jadi tidak disimpan |
| *"… diketik dalam satuan alat (seperti nilai normal di layar), mis. 4.5 …"* | Item berkonversi (Eritrosit, Leukosit) harus diketik dalam **angka alat** seperti tampil di Nilai Normal, bukan angka penuh 4500000 |
| *"… tidak sesuai pilihan hasil …"* | Item semikuantitatif berdaftar tertutup diisi di luar pilihan |

Nilai yang ditolak dikembalikan ke isi sebelumnya.

### 4.3 Import Hasil Mindray

Bila alat hematologi Mindray tersambung, klik **Import Hasil Mindray** (*Ambil hasil otomatis dari alat Mindray*).
Kuncinya: **No. Checkup = Specimen ID** yang diketik di alat. Hasil masuk ke item yang kodenya cocok, lalu status
Tinggi/Rendah dihitung ulang. Bila muncul *"Data Mindray tidak ditemukan untuk checkup ini."*, cek Specimen ID di alat.

### 4.4 Kesimpulan

Kotak **Kesimpulan** di bawah tabel tersimpan otomatis saat kursor keluar dari kotaknya. Tampil di layar hasil dokter
dan di cetakan.

---

## 5. Simpan, cetak, dan batal

**Simpan Hasil Laboratorium** → status **Selesai**, hasil **terkunci**, harga per item tampil, dan dokter langsung bisa
membaca hasilnya di EMR.

- Bila **semua** hasil kosong → ditolak (*"Belum ada hasil yang diisi…"*).
- Bila **sebagian** kosong → muncul jendela konfirmasi berisi daftar item yang belum diisi. Pilih **Kembali Isi Hasil**,
  atau **Tetap Simpan Hasil** (item paket yang memang tidak dikerjakan, mis. LED, boleh dibiarkan kosong — tercetak
  tanpa nilai).

**Cetak Hasil Laboratorium** (muncul setelah Selesai, di samping lencana **Sudah Selesai**) — hasil per kategori,
penanda Tinggi/Rendah/KRITIS, kesimpulan, **Petugas Laboratorium**, dan **Dokter Penanggung Jawab** laboratorium.

> 📷 *Gambar menyusul:* cetakan hasil laboratorium (img/lab-06-cetak.jpg)

### 5.1 Batal

Tombol batal ada di **kiri bawah**, terpisah dari tombol utama, dan **hanya untuk atasan** (Admin / Supervisor
Penunjang). Petugas lab yang salah input minta atasan.

| Tombol | Muncul saat | Akibat |
|---|---|---|
| **Batalkan Pendaftaran** | Terdaftar | Order dibatalkan (tidak jadi diperiksa) |
| **Batalkan Transaksi** | Selesai | Biaya lab ditarik dari tagihan, status kembali **Terdaftar** — item bisa diubah lalu diproses ulang; hasil yang sudah diketik tetap ada |

> ⚠️ Tombol batal **nonaktif** dengan keterangan merah bila kunjungan induk sudah ditutup/pulang, dibatalkan, atau
> ditransfer (*"Tidak bisa dibatalkan — transaksi RJ sudah ditutup/pulang."*). Menarik biaya dari tagihan yang sudah
> dibayar membuat kwitansi tidak cocok.

> 💡 Pada status **Proses** tidak ada tombol batal — selesaikan dulu dengan **Simpan Hasil**, lalu atasan memakai
> **Batalkan Transaksi** bila perlu.

---

## 6. Hasil lab luar

1. Order dari EMR (§1.1) masuk ke **Transaksi Laboratorium** seperti order biasa. Petugas lab mengisi tarif di tab
   **Pemeriksaan Luar** → **Proses Administrasi** → isi **Hasil** & **Nilai Normal** → **Simpan Hasil Laboratorium**.
2. Lembar hasil dari lab rujukan di-unggah lewat menu **Penunjang → Upload Hasil Lab Luar**. Daftar ini hanya berisi
   pemeriksaan luar yang sudah **Selesai**; filter **Status PDF** default *Belum di-upload*, plus bulan dan **Sumber**.
3. Klik **Upload Hasil** → pilih **File** (PDF atau JPG, maks 5 MB) + **Keterangan (opsional)** → **Upload**. Yang sudah
   ada bisa **Lihat PDF** atau **Replace**.

> 📷 *Gambar menyusul:* daftar Upload Hasil Lab Luar (img/lab-07-lab-luar.jpg)

---

## 7. Dokter membaca hasil di EMR

**RJ / UGD**: kolom **O — Pemeriksaan** → tab **Hasil Penunjang** → **Laboratorium**.
**RI**: **Pemeriksaan** → tab **Hasil Penunjang** → **Laboratorium**.

Tampil **Riwayat Pemeriksaan Laboratorium** pasien dari **semua kunjungan**, terbaru di atas — berguna untuk
membandingkan dengan hasil sebelumnya. Di bawahnya daftar hasil lab luar beserta berkasnya.

Pada order berstatus Selesai klik **Hasil Laboratorium**: nilai, nilai normal, status per item (per kategori),
kesimpulan, dokter pengirim, pemeriksa, dan dokter penanggung jawab. **Cetak Hasil** mencetak lembar yang sama dengan
cetakan lab.

> 📷 *Gambar menyusul:* riwayat hasil lab di tab Hasil Penunjang (img/lab-08-hasil-di-emr.jpg)

### 7.1 Menyalin hasil ke rekam medis

Klik baris item yang penting (jumlah terpilih tampil di kiri bawah) → **Kirim ke Penunjang**. Teks *"Hasil Lab
tanggal…"* beserta *ITEM (hasil satuan)* masuk ke kotak **Pemeriksaan Penunjang** (tab Umum EMR RJ/UGD; di RI ke
Pengkajian Dokter). Teks itu tetap bisa diubah dokter. Lihat [Bagian 3](03-emr-rj-dokter.md) dan
[Bagian 9](09-emr-rawat-inap.md).

> 💡 Tombol **Hasil Laboratorium** hanya tampil untuk order yang sudah **Selesai** dan bagi role yang berhak melihat
> hasil penunjang.

---

## 8. Ringkas

1. Dokter: EMR → Pelayanan Penunjang → **Order Laboratorium** → item + keterangan klinis (+CITO) → **Kirim Order**
2. Lab: **Transaksi Laboratorium** → **Detail Pemeriksaan** → cek item → **Etiket** → **Proses Administrasi**
3. Lab: isi hasil (atau **Import Hasil Mindray**) + **Kesimpulan** → **Simpan Hasil Laboratorium** → **Cetak Hasil Laboratorium**
4. Lab luar: tarif & hasil di tab Pemeriksaan Luar, berkas di **Upload Hasil Lab Luar**
5. Dokter: **Hasil Penunjang → Laboratorium** → **Hasil Laboratorium** → **Kirim ke Penunjang**
6. Salah? Atasan: **Batalkan Pendaftaran** (Terdaftar) / **Batalkan Transaksi** (Selesai) — selama kunjungan masih aktif

Berikutnya: [Bagian 5 — Radiologi](05-radiologi.md).
