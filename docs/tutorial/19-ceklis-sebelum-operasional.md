# Tutorial SIRUS — Bagian 19: Ceklis Data Sebelum Operasional

> Untuk **admin dan penanggung jawab tiap unit**. Halaman ini merangkum data master yang harus lengkap sebelum SIRUS
> dipakai melayani pasien. Kerjakan dari atas ke bawah dan centang yang sudah. Rincian tiap kolom ada di bagian
> yang ditautkan.
>
> Urutan pengisian: [Bagian 13 — Urutan Mengisi Master](13-urutan-master.md).

Kenapa perlu ceklis? Kebanyakan kekosongan **tidak menghentikan pelayanan**: pasien tetap bisa didaftar dan
diperiksa. Masalahnya muncul belakangan — biaya Rp 0 di kasir, pasien BPJS gagal dibuatkan SEP, kiriman SATUSEHAT
dilewati, atau laporan tempat tidur salah. Lebih murah melengkapinya sekarang.

> 💡 Banyak butir di bawah bisa dicek sekaligus di **Master Pelayanan → Mapping SATUSEHAT**: tiap baris
> menunjukkan persen terisi dan tautan ke data yang masih kosong.

---

## 1. Sistem & akun — Admin

- [ ] **Master Identitas RS**: nama, alamat, kota, telepon, nama direktur terisi.
      *Cek:* cetak satu kwitansi uji — kop tampil lengkap.
- [ ] **Role Control** dicentang sesuai tugas tiap peran.
      *Cek:* login dengan akun tiap peran, pastikan menu yang dibutuhkan muncul dan yang tidak perlu tersembunyi.
- [ ] Setiap petugas punya akun di **User Control** dengan **Karyawan (EMP ID)** terisi.
      *Cek:* daftar User Control — tidak ada akun aktif tanpa EMP ID.
- [ ] Akun dokter: **Kode User = ID Dokter**, **SIP** dan **Gambar Tanda Tangan** terisi.
      *Cek:* dokter login, buka EMR pasien uji, tanda tangan muncul dengan nama dokter yang benar.
- [ ] Akun kasir punya akses kas (**Kelola Kas**).
      *Cek:* tombol Kelola Kas di baris user kasir menunjukkan angka.
- [ ] Data referensi tanpa layar sudah diperiksa IT: wilayah, jenis klaim, cara masuk UGD, satuan/kategori/supplier
      obat, jasa karyawan, parameter admin, shift ([Bagian 13 §4](13-urutan-master.md)).
      *Cek:* daftarkan pasien uji dengan alamat desa setempat, pilih tiap jenis klaim di pendaftaran RJ dan UGD.

## 2. Poli & dokter — Admin / IT ([Bagian 14](14-master-dokter-poli.md))

- [ ] Setiap poli punya **Kode Poli BPJS**; status **Spesialis / Non Spesialis** benar.
      *Cek:* daftar Master Poli, kolom BPJS.
- [ ] Poli UGD/IGD dan poli lain yang dilaporkan punya **UUID** (Location).
      *Cek:* filter **Belum Location** di Master Poli kosong.
- [ ] Poli radiologi bernama mengandung **RADIOLOGI**.
      *Cek:* di layar hasil radiologi, dokter radiolog bisa dipilih sebagai penanda tangan.
- [ ] Setiap dokter aktif punya **Kode Dokter BPJS**, **NIK**, dan **UUID**.
      *Cek:* filter **Aktif belum IHS** di Master Dokter kosong; baris Dokter–IHS di Mapping SATUSEHAT hijau.
- [ ] **RS Admin, Tarif Poli, Tarif UGD** (Umum & BPJS) sesuai SK tarif.
      *Cek:* daftarkan pasien uji Umum dan BPJS → layar Administrasi menampilkan **RS Admin** dan **Uang Periksa** yang benar.
- [ ] **Tarif Visit & Konsul** terisi untuk semua kelas.
      *Cek:* klik baris tiap dokter → panel kanan tidak ada kelas bernilai 0 yang seharusnya bertarif.
- [ ] Jadwal praktik sudah diterapkan dari BPJS.
      *Cek:* **Pemetaan Jadwal Dokter** → tab **Belum Terjadwal** kosong (atau hanya dokter yang memang tidak praktik di poli).

## 3. Rawat inap — Admin / kepala ruangan ([Bagian 15](15-master-kamar.md))

- [ ] Semua **kelas rawat** ada.
      *Cek:* Master Kelas Rawat, kolom Jumlah Kamar.
- [ ] Setiap kamar aktif punya **kelas**, **bed**, dan **Tarif Kamar / Tarif Perawatan / Pelayanan Umum**.
      *Cek:* klik tiap bangsal di Master Kamar, lihat kartu Tarif Kamar per kamar; ringkasan **Tempat Tidur** sama dengan jumlah bed fisik.
- [ ] Kamar yang tidak dipakai berstatus **Non Aktif**.
      *Cek:* form **Tambah Data Rawat Inap** → cari bed — kamar non-aktif tidak muncul.
- [ ] Setiap kamar aktif punya **Room UUID**.
      *Cek:* filter **Semua belum Location** di Master Kamar kosong.
- [ ] Kamar terdaftar di **Aplicares** dan **SIRS**, kapasitas sama dengan bed lokal.
      *Cek:* Master Kamar → tab **Aplicares BPJS** / **SIRS Kemenkes** → Ambil Data → angka "belum terdaftar" 0 dan tidak ada baris beda kapasitas.

## 4. Laboratorium — Supervisor penunjang / lab ([Bagian 16](16-master-laboratorium.md))

- [ ] Setiap item yang bisa diorder punya **Tarif Pemeriksaan**; anggota paket bertarif **0**.
      *Cek:* order satu paket untuk pasien uji, **Proses Administrasi**, bandingkan total di tab Laboratorium Administrasi dengan tarif paket.
- [ ] Setiap item hasil punya **jenis nilai rujukan**, **batas L/P** (Kuantitatif) atau nilai rujukan teks/kategori, dan **satuan**.
      *Cek:* kolom **Nilai Rujukan** di daftar item tidak kosong.
- [ ] Item kritis (kalium, natrium, glukosa, Hb, trombosit, dll.) punya **ambang nilai kritis** yang disetujui dokter patologi klinik.
      *Cek:* daftar item menampilkan blok KRITIS merah pada item tersebut.
- [ ] Item yang dikirim alat punya **Kode Parameter Alat** yang sama dengan alat.
      *Cek:* jalankan satu sampel uji dari alat, hasil masuk ke baris yang benar.
- [ ] **LOINC** terisi dan dicek.
      *Cek:* filter **Semua belum LOINC** kosong untuk item yang sering diorder; baris Item Laboratorium–LOINC di Mapping SATUSEHAT hijau.

## 5. Radiologi — Supervisor penunjang ([Bagian 18 §6](18-master-jasa-tindakan.md))

- [ ] Setiap tindakan radiologi punya **Harga** dan status yang benar.
      *Cek:* order radiologi untuk pasien uji → tab Radiologi di Administrasi menampilkan harganya.
- [ ] **LOINC** radiologi terisi.
      *Cek:* filter **Aktif belum LOINC** di Master Radiologi kosong.

## 6. Farmasi — Apoteker ([Bagian 17](17-master-obat.md))

- [ ] Setiap obat aktif punya **Satuan**, **Kategori**, **Supplier**, dan **Harga Jual ≥ Harga Beli**.
      *Cek:* buka obat yang paling sering diresepkan — tidak ada peringatan merah di kotak Harga.
- [ ] **Stok awal** sama dengan hitungan fisik hari pertama.
      *Cek:* bandingkan Kartu Stock beberapa obat dengan rak.
- [ ] **Satuan Takar Racikan**, **Isi per Box**, **limit stok** terisi untuk obat utama.
      *Cek:* buat racikan uji di e-resep — satuan takar muncul otomatis.
- [ ] **KFA** terisi dan dicek.
      *Cek:* filter **Obat aktif belum KFA** — sisanya bukan obat yang sering diresepkan; baris Obat–KFA di Mapping SATUSEHAT.
- [ ] **Master Obat Kronis**, **Catatan Khusus Signa**, **Interaksi Obat**, **Automatic Stop Order** sudah diisi.
      *Cek:* buka tiap menu — daftar terisi; obat kronis BPJS yang dipakai rumah sakit ada di Master Obat Kronis dengan Max Qty & Tarif Klaim.
- [ ] **Master Lokasi Stok** berisi semua gudang/apotek/ruangan.
      *Cek:* layar transfer stok menampilkan lokasi tujuan yang dibutuhkan.

## 7. Tarif tindakan — Manajer / admin tarif ([Bagian 18](18-master-jasa-tindakan.md))

- [ ] **Master Jasa Medis** dan **Master Jasa Dokter** lengkap dengan Tarif Umum **dan** Tarif BPJS.
      *Cek:* tambah satu tindakan di tab Jasa Medis & Jasa Dokter Administrasi untuk pasien uji Umum dan BPJS.
- [ ] Tarif per kelas diperiksa untuk tindakan yang berbeda per kelas.
      *Cek:* tambah tindakan untuk pasien uji rawat inap di kelas VIP dan kelas 3 — harganya berbeda sesuai SK.
- [ ] Paket obat/lain-lain hanya pada tindakan yang memang memakainya.
      *Cek:* tambah tindakan berpaket — item paket ikut muncul di tab Obat / Lain-Lain.
- [ ] **Jasa Karyawan** sudah dimasukkan IT.
      *Cek:* tab Jasa Karyawan di Administrasi RJ menampilkan tindakan yang dibutuhkan.
- [ ] **Master Lain-lain** sesuai SK; yang usang **Tidak Aktif**.
      *Cek:* tab Lain-Lain di Administrasi hanya menampilkan item yang berlaku.
- [ ] Tindakan operasi ada di Master Jasa Dokter; tarif baku kamar operasi sudah dikonfirmasi.
      *Cek:* buat transaksi kamar operasi uji — pos Jasa Dokter Operator, Sewa OK, dll. terisi wajar.

## 8. Kamar operasi & karyawan — Admin

- [ ] **Master Karyawan** berisi semua petugas yang login.
      *Cek:* pilihan Karyawan (EMP ID) di User Control lengkap.
- [ ] Crew operasi di **Master Karyawan HR** bertanda **Petugas OK** dan aktif.
      *Cek:* pilihan crew di layar Kamar Operasi menampilkan semua perawat & penata anestesi OK.

## 9. Uji menyeluruh — semua unit

- [ ] Satu kunjungan **RJ Umum** dan satu **RJ BPJS**: daftar → EMR → order lab & radiologi → resep → Administrasi → kasir.
- [ ] Satu kunjungan **UGD** sampai transfer ke rawat inap.
- [ ] Satu pasien **rawat inap**: admisi → visit & konsul → jasa medis → pindah kamar → pulang.
- [ ] Di setiap uji, periksa layar **Administrasi**: tidak ada pos bernilai Rp 0 yang seharusnya bertarif.
- [ ] Hapus/batalkan data uji sesuai prosedur sebelum hari pertama operasional.
