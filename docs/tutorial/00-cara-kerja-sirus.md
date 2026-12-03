# Tutorial SIRUS — Mulai di Sini: Cara Kerja SIRUS

> Untuk **semua petugas** yang baru memakai SIRUS. Baca bagian ini sekali sebelum bagian lain. Isinya hal-hal yang
> berlaku di semua layar: jalur pasien, kunjungan, rekam medis elektronik (EMR), kunci, dan cara membaca pesan.
>
> Daftar tutorial di sebelah kiri **disesuaikan dengan peran (role) akun Anda**: yang tampil hanya bagian untuk
> pekerjaan Anda, ditambah bagian untuk semua petugas. Admin dan manager melihat semua bagian. Tautan ke bagian
> lain di dalam teks tetap bisa dibuka.

---

## 1. Tiga jalur pasien

Setiap pasien yang datang masuk lewat salah satu dari tiga jalur. Tiap jalur punya **daftar** (antrean) dan
**EMR**-nya sendiri:

| Jalur | Pintu masuk | Dilayani oleh | Bagian tutorial |
|---|---|---|---|
| **Rawat Jalan (RJ)** | Loket pendaftaran poli / booking Mobile JKN | Perawat & dokter poli | [1](01-pendaftaran-rawat-jalan.md) · [2](02-emr-rj-perawat.md) · [3](03-emr-rj-dokter.md) |
| **UGD** | Pendaftaran UGD (kapan saja, termasuk malam) | Perawat & dokter UGD | [6](06-pendaftaran-ugd.md) · [7](07-emr-ugd.md) |
| **Rawat Inap (RI)** | Admisi — langsung, atau pindahan dari RJ/UGD | Perawat ruangan & DPJP | [8](08-admisi-rawat-inap.md) · [9](09-emr-rawat-inap.md) · [10](10-pulang-rawat-inap.md) |

Dari ketiga jalur itu dokter bisa mengirim **order** ke unit **penunjang**: laboratorium ([Bagian 4](04-laboratorium.md)),
radiologi ([Bagian 5](05-radiologi.md)), dan kamar operasi ([Bagian 11](11-kamar-operasi.md)). Pasien juga bisa
**pindah jalur**: dari poli ke UGD, dari poli ke rawat inap, atau dari UGD ke rawat inap ([Bagian 12](12-transfer-antar-unit.md)).

```
 Pendaftaran RJ ─► EMR RJ (perawat → dokter) ─► apotek ─► kasir ─► pulang
                        │   ├─ order lab ───────► Laboratorium
                        │   ├─ order radiologi ─► Radiologi
                        │   └─ order operasi ───► Kamar Operasi
                        └─ perlu dirawat / gawat ─► transfer ke UGD atau Rawat Inap

 Pendaftaran UGD ─► triase & EMR UGD ─► apotek ─► kasir ─► pulang
                        └─ perlu dirawat ─► transfer ke Rawat Inap

 Admisi RI ─► EMR RI harian (CPPT) ─► resep per lembar ─► administrasi ─► kasir ─► pulang
```

> 💡 Satu pasien bisa punya **beberapa kunjungan** sekaligus di jalur berbeda (mis. kunjungan RJ yang lalu
> ditransfer ke rawat inap). Tiap kunjungan punya nomornya sendiri; riwayat semuanya tampil di Rekam Medis pasien.

---

## 2. Kunjungan: satu nomor, satu catatan

Setiap kali pasien didaftarkan, SIRUS membuat **satu kunjungan** dengan nomornya sendiri. Semua yang terjadi
pada kunjungan itu — isian perawat & dokter, resep, order penunjang, dokumen bertanda tangan, data BPJS —
tersimpan menempel pada kunjungan tersebut. Karena itu:

- Membuka pasien yang sama di hari berbeda = membuka **kunjungan yang berbeda**. Periksa tanggal & nomor
  kunjungan di kepala layar sebelum mengisi.
- Biaya (tindakan, obat, pemeriksaan penunjang) **terkumpul otomatis** dari apa yang diisi di EMR & penunjang.
  Kasir tinggal menagih; perawat dan dokter tidak perlu menulis ulang biaya.

Ada **dua status** yang berjalan sendiri-sendiri pada kunjungan RJ dan UGD:

| Status | Dilihat oleh | Artinya |
|---|---|---|
| **Status pendaftaran** | Pendaftaran, kasir | Antrian · selesai (lunas di kasir) · batal · ditransfer (ke UGD / rawat inap) |
| **Status pemeriksaan** | Perawat & dokter | Belum dilayani · selesai (dokter sudah tanda tangan) |

Rawat inap memakai status **Dirawat** selama pasien di ruangan, lalu **Pulang**.

---

## 3. Pola layar yang selalu sama

Begitu hafal pola ini, semua layar SIRUS terasa mirip:

| Pola | Cara pakai |
|---|---|
| **Daftar / antrean** | Saat dibuka langsung menyaring **hari ini** dan pasien yang **masih harus dikerjakan**. Tombol **Refresh** memuat ulang tanpa mengubah saringan; **Reset** mengembalikan saringan bawaan. Antrean apotek & kasir menyegarkan sendiri tiap ±30 detik. |
| **Menu titik tiga (⋯) per baris** | Semua aksi untuk satu pasien ada di sini, urutannya selalu: ubah pendaftaran → rekam medis/EMR → modul dokumen → administrasi → aksi BPJS → batal. Yang tidak boleh untuk peran Anda tidak tampil. |
| **Modal EMR** | Terbuka dari tombol rekam medis. Identitas pasien (nama, No RM, umur, jenis kelamin) selalu di atas; isian dibagi per **tab**. |
| **Cari-pilih (LOV)** | Ketik minimal 2 huruf, lalu klik baris yang benar. Cari pasien bisa memakai nama, No RM, NIK, No BPJS, atau alamat. |
| **Modul Dokumen** | Formulir bertanda tangan (persetujuan, edukasi, surat). Alurnya: isi draft → tanda tangan di layar → **kunci** → lihat/cetak PDF. |
| **Persen kelengkapan EMR** | Angka persen di samping pasien. Arahkan ke tanda ⓘ untuk melihat bagian yang belum diisi. |

![Contoh daftar pasien dengan menu titik tiga terbuka](img/umum-01-menu-titik-tiga.jpg)

---

## 4. Membaca pesan (toast)

Setelah menekan simpan atau tombol aksi, pesan kecil muncul di pojok layar:

| Warna | Artinya | Yang dilakukan |
|---|---|---|
| **Hijau** | Berhasil | Lanjut |
| **Kuning** | Berhasil, tapi ada catatan | Baca catatannya — biasanya ada data yang dilewati |
| **Merah** | Ditolak | Pesannya menyebut **apa yang kurang** atau **kenapa** ditolak; perbaiki lalu ulangi |
| **Biru** | Dilewati / sudah pernah dikerjakan | Tidak perlu diulang |

> ⚠️ Pesan merah bukan kerusakan program. SIRUS sengaja menolak bila data belum lengkap atau langkahnya
> belum boleh dilakukan (mis. mengubah EMR yang sudah dikunci). Bila pesannya tidak jelas, catat isi pesan,
> nomor kunjungan, dan jam kejadian, lalu laporkan ke admin.

---

## 5. Tanda tangan, kunci & jejak perubahan

Rekam medis adalah dokumen hukum. SIRUS memperlakukannya begini:

- **Tanda tangan elektronik (TTD-E) dokter** menandai pemeriksaan **selesai**. Stempel tanda tangan itu sendiri
  terkunci — melepasnya harus lewat tombol **Buka Kunci TTD** oleh peran yang berhak.
- **Isian klinis EMR tetap bisa dikoreksi** sesudah TTD (keputusan rumah sakit, Sep 2026), supaya salah ketik
  bisa dibetulkan tanpa membuat kunjungan baru. Karena itu **setiap perubahan tercatat** di *Log Aktivitas*
  kunjungan: siapa, kapan, apa yang diubah.
- **Yang benar-benar terkunci:** screening yang sudah ditandatangani, **dokumen di Modul Dokumen** yang sudah
  ditandatangani petugas, dan hal yang menyangkut tagihan begitu kunjungan dibayar di kasir (mis. e-resep,
  order penunjang). Membuka kunci dokumen hanya bisa oleh peran tertentu (admin / manajer), dan tercatat.

> 💡 Biasakan mengisi lengkap **sebelum** menandatangani. Koreksi sesudah TTD boleh, tapi terlihat di log —
> tuliskan alasan koreksi bila diminta. Jangan membuat kunjungan baru untuk menambal isian yang terlewat.

---

## 6. Hak akses: kenapa menu Anda berbeda dengan teman

Menu dan tombol yang tampil mengikuti **peran (role)** akun Anda, diatur admin di **Role Control**.
Kalau Anda membutuhkan menu yang tidak tampil, minta admin menambahkan hak aksesnya — jangan memakai akun orang lain,
karena semua isian tercatat atas nama akun yang login.

| Peran | Menu utama |
|---|---|
| **Rekam medis / pendaftaran** | Daftar RJ, UGD, RI; booking; jadwal kontrol |
| **Perawat & dokter** | Pelayanan RJ/UGD (EMR), daftar rawat inap (EMR RI), jadwal & kamar operasi |
| **Laboratorium / radiologi** | Transaksi laboratorium, hasil radiologi |
| **Apoteker** | Apotek RJ/UGD/RI, telaah resep, PTO |
| **Kasir / TU** | Kasir RJ/UGD/RI, kas & piutang, hutang supplier |
| **Casemix** | Klaim iDRG/INA-CBG, kirim DINKESTA |
| **Gizi** | Gizi rawat inap |
| **Gudang** | Stok gudang obat / non-medis |

---

## 7. Urutan belajar yang disarankan

1. **Pendaftaran:** Bagian [1](01-pendaftaran-rawat-jalan.md) → [6](06-pendaftaran-ugd.md) → [8](08-admisi-rawat-inap.md).
2. **Perawat:** Bagian [2](02-emr-rj-perawat.md) → [7](07-emr-ugd.md) → [9](09-emr-rawat-inap.md).
3. **Dokter:** Bagian [3](03-emr-rj-dokter.md) → [7](07-emr-ugd.md) → [9](09-emr-rawat-inap.md) → [10](10-pulang-rawat-inap.md) → [12](12-transfer-antar-unit.md).
4. **Laboratorium & radiologi:** Bagian [4](04-laboratorium.md) dan [5](05-radiologi.md).
5. **Tim kamar operasi:** Bagian [11](11-kamar-operasi.md).
