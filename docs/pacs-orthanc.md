# PACS Orthanc — Persiapan Server & Sambungan ke ImagingStudy

Dokumen ini menyimpan **rencana dan langkah pemasangan PACS** yang dibutuhkan supaya
resource `ImagingStudy` SATUSEHAT kita bermakna. Ditulis 2026-08-24 sesudah uji kirim ke
staging. Statusnya **rencana** — servernya belum berdiri.

> **Pembaruan 2026-12-21.** Modul PACS sudah ada di SIRUS: menu Penunjang > PACS - Daftar Studi
> (`penunjang.pacs.studi`), dipindah dari aplikasi SIPACS yang tadinya terpisah.
>
> - Kode: `App\Support\Pacs\{OrthancClient,StudiService}`, `ViewerPacsController`, perintah `pacs:sinkron`.
> - Pasang: jalankan `docs/ddl-pacs-studi.sql`, lalu isi grup **PACS Orthanc** dan **DICOM Router SATUSEHAT**
>   di Sistem > Pengaturan Integrasi dan tekan Tes koneksi.
> - **Orthanc dikelola dari Portainer** (Stacks > `orthanc`, image `orthancteam/orthanc:26.12.0`, data di folder `~/Desktop/LARAVEL/orthanc/data/{db,foto}`, backup `hot_backup.sh <tujuan>` atau `cold_backup.sh <tujuan>`, kembalikan `restore.sh <tujuan>`, database hilang tanpa backup `bangun-ulang-db.py <folder foto>`).
> - **Worklist di layar alat** (`App\Support\Pacs\WorklistAlat`, tiap menit lewat `pacs:worklist-alat`): order sejak kemarin yang
>   belum difoto ditulis ke plugin worklist Orthanc (REST `/worklists`), dihapus sesudah gambar masuk, dibaca, atau batal.
>   Saklar di Pengaturan Integrasi > PACS Orthanc; alat tujuannya di **Master Alat PACS** (`/master/pacs-alat`, tabel
>   `RSMST_PACS_ALATS`, DDL `docs/ddl-pacs-alat.sql`, `App\Support\Pacs\AlatPacs`). Satu entri per order per alat
>   (`sirus-{src}-{ref}-{dtl}-{alat_id}` / `sirus-{nomor A}-{alat_id}`). Kolom *Menerima Order* (`LOKASI`): Radiologi (`RAD`)
>   = order radiologi yang kelompok modalitasnya sama (DX & CR = rontgen); Pemeriksaan Alat (`ALAT`, nilai lama `POLI`) = nomor
>   A... dari RJ/UGD/RI, *Poli RJ* (boleh kosong = semua poli) hanya menyaring pasien RJ. Simpan hanya menulis ke tabel; petugas menekan **Daftarkan** per alat, SIRUS memasangnya di `DicomModalities`
>   Orthanc lewat REST (`PUT /modalities/sirus-alat-{id}`, AllowFindWorklist) dan menandai `TERDAFTAR_ORTHANC = '1'`, baru
>   **Tes** (C-ECHO) bisa dipakai. Hanya alat aktif & terdaftar yang menerima worklist. Alamat alat terdaftar berubah,
>   nonaktif, hapus, atau **Cabut** = dicabut dari Orthanc. Node lain (mis. `satusehat-router`) tidak disentuh. Tanpa
>   `DicomModalitiesInDatabase`, daftar itu hilang saat Orthanc restart dan dipasang lagi (hanya yang terdaftar) oleh jadwal
>   tiap menit atau tombol *Pasang Ulang di Orthanc*. Di Orthanc: plugin worklist aktif, simpan di database Orthanc, `DeleteWorklistsOnStableStudy` =
>   false. Cara berkas `.wl` di bagian 4E dan 5 di bawah tidak dipakai.
> - **Alat tanpa DICOM (mis. EKG yang hanya menghasilkan PDF)**, 2026-12-28: di Master Alat PACS pilih *Cara Kirim* = FTP dan isi
>   nama foldernya. Alur: alat menaruh PDF di folder FTP-nya -> `pacs:ambil-ftp` (tiap menit, `App\Support\Pacs\BerkasAlat`) ->
>   dibungkus DICOM (`/tools/create-dicom`, Encapsulated PDF, identitas dari master pasien) -> Orthanc -> Cek Gambar di EMR.
>   **Cek Gambar** pada alat FTP tidak menunggu jadwal: PDF nomor itu langsung diambil dan dijadikan DICOM
>   (`BerkasAlat::ambilNomor`), memakai kunci yang sama dengan jadwal. Pada alat DICOM, Cek Gambar hanya mencari di Orthanc.
>   Tidak ada unggah PDF di EMR. *Keterangan klinis* wajib diisi seperti order lab dan radiologi. Di EMR dokter memilih **nama alat** langsung dari Master Alat PACS (alat
>   aktif; RJ disaring poli), lalu pemeriksaannya. Daftar pemeriksaan per alat (nama yang tercetak, template bacaan, LOINC) = kartu
>   *Pemeriksaan* di formulir Edit alat, tabel `RSMST_PACS_ALAT_PEMERIKSAANS` (DDL `docs/ddl-pacs-alat-pemeriksaan.sql`). LOINC dibaca saat kirim
>   seperti radiologi, jadi boleh di-mapping belakangan. Alat lain bermodalitas sama tetap boleh merekam. Pasien hanya ditentukan dari satu nomor A... di **nama berkas**; tanpa nomor yang sah, masuk
>   **Berkas Belum Cocok** (PACS - Daftar Studi), petugas mengisi nomornya. Rekam ulang dengan nomor sama menggantikan PDF lama
>   di studi yang sama, kecuali bacaannya sudah TTD-E. PDF asli dipindah ke `_arsip/{folder}/{tanggal}/`, tidak dihapus.
>   PDF alat FTP, modalitas ECG, dan pemeriksaan tanpa LOINC **belum dikirim ke SATUSEHAT** sampai diuji di staging (`PemeriksaanAlat::alasanDitahan`),
>   karena ImagingStudy tidak bisa dibatalkan. DDL: `docs/ddl-pacs-alat-cara-kirim.sql`, `docs/ddl-pacs-berkas.sql`.
>   Pemasangan server FTP, cron, aturan nama berkas, dan cara menelusuri PDF yang tidak masuk: bagian 4I.
> - Viewer OHIF dibuka lewat `/ohif` dan `/dicom-web` milik SIRUS (login SIRUS, hanya baca). Password Orthanc
>   tidak pernah sampai ke browser.
> - ACSN order = `radnum_no`, hanya format `R-YYMMDD-NNNNN` (`NomorRadiologi::untukAcsn()`). Nomor lama 1-3 digit
>   berulang di banyak pasien, jadi tidak dikirim.
> - Status **Masuk SATUSEHAT** (`StudiService::cekSatuSehat`, otomatis lewat `pacs:cek-satusehat`): ImagingStudy ada, diperbarui
>   sesudah kiriman terakhir, dan jumlah berkas di SATUSEHAT lengkap. Router mengirim berkas belakangan, tiap 6 menit.
> - `ImagingStudy` hanya dibuat DICOM Router. Pengirim lama di `Radiologi{Rj,Ugd,Ri}` dimatikan 2026-12-22, jadi foto/PDF
>   unggahan tidak lagi diangkat ke Orthanc saat kirim SATUSEHAT. Bagian 5 dan 5b di bawah tinggal catatan sejarah.
> - `organization_id` di `router.conf` harus sama dengan milik SIRUS; label ACSN memuat kode itu.

Terkait: `docs/radiologi-modul.md` (modul radiologi yang sekarang, berbasis unggah PDF),
`docs/satusehat-api.md` (§ImagingStudy).

---

## 1. Duduk perkara

`app/Http/Traits/SATUSEHAT/ImagingStudyTrait.php` sudah diuji ke **staging** dan
**diterima**: `ImagingStudy/16744a38-6141-43cc-ad1a-4c0280625374` (Encounter UGD 203859,
pasien `P02478375538`, THORAX PA/AP LOINC `36643-5` → modalitas DX).

Dua temuan yang menghemat waktu:

- Validator SATUSEHAT **tidak menuntut UID DICOM asli**
- `basedOn` (ServiceRequest) **tidak wajib**

Payload minimal lolos apa adanya: UID turunan arc `2.25`, SOP class *Secondary Capture*
(`1.2.840.10008.5.1.4.1.1.7`), `procedureCode` LOINC, `subject`, `encounter`, satu series
satu instance.

> **Lolos bentuk ≠ lolos makna.** UID yang kita kirim tidak menunjuk objek DICOM mana pun —
> tidak ada PACS yang bisa ditanya. Karena itu trait dipagari **staging** lewat komentar
> header. Produksi menunggu PACS yang menerbitkan UID nyata.

---

## 2. Prasyarat yang menentukan — dan ini bukan soal server

Orthanc hanyalah penampung. Yang menerbitkan Study/Series/SOP Instance UID adalah
**modalitas** (pesawat X-ray dan USG). Sebelum menyiapkan server apa pun, pastikan ke
vendor alat:

1. Alat punya **DICOM Store SCU** (bisa mengirim gambar ke node lain)?
2. Alat punya **Modality Worklist SCU** (bisa menarik daftar pasien dari SIMRS)?
3. Kedua fitur itu **sudah termasuk atau lisensi berbayar terpisah?**

Modul radiologi kita sekarang berbasis **unggah PDF** — yang menyiratkan alatnya belum
tentu DICOM. Kalau alat hanya mencetak film atau menyimpan JPEG ke USB, Orthanc akan
berdiri kosong dan kita tetap tidak punya UID asli.

---

## 3. Ukuran server — dari volume nyata, bukan tebakan

Rekap 12 bulan (`rstxn_rjrads` + `rstxn_ugdrads` + `rstxn_riradiologs`):

| Kelompok | Jumlah | Porsi | Per bulan |
|---|---:|---:|---:|
| Foto polos / lain | 4.145 | 86% | ~345 |
| USG | 695 | 14% | ~58 |
| CT / MRI | 1 | 0% | ~0 |
| **Total** | **4.841** | | **~403** |

Konsekuensinya:

- Foto polos ~25 MB/studi, USG ~15 MB → **±10 GB/bulan, ±115 GB/tahun**
- **Disk 1 TB cukup ~8 tahun.** 2 vCPU / 4 GB RAM sudah lega
- **PostgreSQL tidak perlu.** SQLite bawaan Orthanc jauh di atas cukup untuk angka ini —
  jangan menambah komponen yang tidak menghasilkan apa-apa

Kalau RS membeli CT, hitungan ini berubah drastis (satu studi CT 100–500 MB).

**Kenapa Orthanc:** C++, satu proses, ~50 MB RAM diam, REST API bawaan, GPLv3 gratis
penuh. `dcm4chee-arc` lebih lengkap tapi butuh Java + PostgreSQL + Keycloak — berlebihan
untuk 400 pemeriksaan/bulan.

---

## 4. Pemasangan (Ubuntu Server di Proxmox)

### A. VM/LXC

- **Ubuntu Server 24.04 LTS** (bukan Mint — itu distro desktop)
- 2 vCPU, 4 GB RAM
- Disk sistem 32 GB + **disk kedua terpisah** 500 GB–1 TB khusus gambar
- Bridge ke VLAN yang sama dengan alat radiologi, **IP statis**

Disk gambar dipisah supaya bisa dibesarkan tanpa menyentuh root.

Catatan Proxmox: kalau memasang lewat **Docker**, pakai **VM** — Docker di dalam LXC
unprivileged rewel. Kalau lewat `apt` (jalur di bawah), **LXC** justru enak dan ringan.

### B. Sistem dasar

```bash
sudo apt update && sudo apt full-upgrade -y
sudo timedatectl set-timezone Asia/Jakarta
```

IP statis — `sudo nano /etc/netplan/50-cloud-init.yaml`:

```yaml
network:
  version: 2
  ethernets:
    ens18:
      dhcp4: no
      addresses: [192.168.1.60/24]
      routes:
        - to: default
          via: 192.168.1.1
      nameservers:
        addresses: [192.168.1.1, 8.8.8.8]
```

```bash
sudo netplan apply
```

Jam harus benar: DICOM mencatat waktu di setiap studi, jam yang meleset mengacaukan urutan
pemeriksaan.

### C. Disk gambar

```bash
lsblk                                   # cari disk kedua, mis. /dev/sdb
sudo mkfs.ext4 /dev/sdb
sudo mkdir -p /data/orthanc
echo "/dev/sdb /data/orthanc ext4 defaults 0 2" | sudo tee -a /etc/fstab
sudo mount -a
df -h /data/orthanc
```

### D. Pasang Orthanc

```bash
sudo apt install -y orthanc orthanc-dicomweb
```

Pastikan plugin worklist ikut — inilah yang mengikat order SIMRS ke gambar:

```bash
apt search orthanc 2>/dev/null | grep -i orthanc
ls /usr/share/orthanc/plugins/
Orthanc --version
```

Kalau `libModalityWorklists.so` tidak ada, atau versinya terlalu tua, pakai image Docker
resmi `orthancteam/orthanc` sebagai gantinya — paket Ubuntu kadang tertinggal beberapa
rilis.

### E. Konfigurasi

Ubuntu/Debian memuat **semua** `.json` di `/etc/orthanc/`, jadi setelan boleh dipecah.

```bash
sudo mkdir -p /data/orthanc/db /data/orthanc/worklists
sudo chown -R orthanc:orthanc /data/orthanc
sudo nano /etc/orthanc/orthanc.json
```

```json
{
  "Name": "PACS RS Islam Madinah",
  "StorageDirectory": "/data/orthanc/db",
  "IndexDirectory": "/data/orthanc/db",

  "DicomAet": "ORTHANC_RSIM",
  "DicomPort": 4242,

  "HttpPort": 8042,
  "RemoteAccessAllowed": true,
  "AuthenticationEnabled": true,
  "RegisteredUsers": { "sirus": "GANTI_PASSWORD_KUAT" },

  "DicomAlwaysAllowStore": false,
  "DicomModalities": {
    "xray1": [ "AET_ALAT_XRAY", "192.168.1.50", 104 ],
    "usg1":  [ "AET_ALAT_USG",  "192.168.1.51", 104 ]
  },

  "Worklists": {
    "Enable": true,
    "Database": "/data/orthanc/worklists"
  }
}
```

`DicomAlwaysAllowStore: false` = hanya alat terdaftar yang boleh menyetor gambar. Isi
`DicomModalities` setelah dapat AE Title + IP dari vendor.

```bash
sudo systemctl restart orthanc
sudo systemctl enable orthanc
sudo systemctl status orthanc
sudo journalctl -u orthanc -n 50 --no-pager     # baca kalau gagal start
```

### F. Firewall

```bash
sudo ufw allow from 192.168.1.0/24 to any port 4242 proto tcp
sudo ufw allow from 192.168.1.0/24 to any port 8042 proto tcp
sudo ufw allow from 192.168.1.0/24 to any port 22 proto tcp
sudo ufw enable
```

Batasi ke subnet LAN — **jangan** `allow 8042` polos.

### G. Uji

```bash
# 1. REST hidup?
curl -u sirus:PASSWORD http://192.168.1.60:8042/system

# 2. DICOM hidup? (dari mesin lain di LAN)
sudo apt install -y dcmtk
echoscu -aec ORTHANC_RSIM 192.168.1.60 4242

# 3. kirim gambar contoh
storescu -aec ORTHANC_RSIM 192.168.1.60 4242 contoh.dcm

# 4. cari berdasarkan Accession Number — inti sambungan ke SIMRS
curl -u sirus:PASSWORD -X POST http://192.168.1.60:8042/tools/find \
  -d '{"Level":"Study","Query":{"AccessionNumber":"R00123"}}'
```

Antarmuka web: `http://192.168.1.60:8042`

### H. Cadangan

Snapshot Proxmox saja **tidak cukup** kalau `/data` ada di disk terpisah — pastikan disk itu
ikut jadwal backup, atau `rsync /data/orthanc` ke NAS. PACS itu rekam medis; kehilangan
datanya bukan sekadar gangguan operasional.

### OHIF di luar Orthanc (opsional)

Plugin OHIF di Orthanc 26.12.0 masih OHIF 3.12: EKG DICOM (waveform) tampil hitam. OHIF 3.14 bisa dipasang di container sendiri
dan dipakai tombol Lihat lewat **Pengaturan Integrasi > PACS Orthanc > Alamat OHIF**. Isian itu hanya menentukan asal berkas
viewer; gambar tetap diambil dari URL Orthanc, login tetap login SIRUS. Dikosongkan = kembali ke OHIF bawaan Orthanc.

Salin folder `docs/ohif` ke server, lalu:

```bash
cd ohif
sudo docker build -t ohif-sirus:3.14.0 .
sudo docker run -d --name ohif-sirus --restart unless-stopped -p <ip-server>:8051:8080 -e PORT=8080 ohif-sirus:3.14.0
```

Isi Alamat OHIF `http://<ip-server>:8051` (tanpa `/ohif`), Simpan, lalu Tes koneksi. Semua gambar ikut memakai OHIF ini, jadi uji
EKG, PDF, dan satu foto rontgen dulu. Bila plugin Orthanc sudah membawa OHIF 3.14 atau lebih baru: kosongkan isian, hapus container.

Saat EKG DICOM terbuka, muncul pilihan **Kertas EKG** di bilah atas: Merah muda (bawaan), Gelap, Hitam putih. Pilihan disimpan di
browser masing-masing dan halaman dimuat ulang saat diganti. Rontgen, USG, dan PDF tidak terpengaruh. Warnanya di
`docs/ohif/app-config.js`; sesudah mengubahnya, rakit ulang container.

### I. Server FTP untuk alat tanpa DICOM (vsftpd)

Dipasang di server Orthanc. Folder di `/data/ftp-alat`, sejajar dengan `/data/orthanc`; jangan ditaruh di dalam folder
Orthanc dan tidak perlu di-mount ke container. SIRUS membacanya lewat FTP. Ikutkan `/data/ftp-alat` di jadwal backup.

```bash
sudo apt install -y vsftpd
sudo groupadd ftpalat
# akun SIRUS (semua folder) dan satu akun per alat (foldernya sendiri)
sudo useradd -M -d /data/ftp-alat -g ftpalat -s /usr/sbin/nologin sirusftp
sudo useradd -M -d /data/ftp-alat/ecg_vk -s /usr/sbin/nologin ecg_vk
sudo install -d -m 751 -o root -g ftpalat /data/ftp-alat
sudo install -d -m 2770 -o ecg_vk -g ftpalat /data/ftp-alat/ecg_vk
sudo install -d -m 2770 -o sirusftp -g ftpalat /data/ftp-alat/_arsip
sudo passwd sirusftp
sudo passwd ecg_vk
grep -qx /usr/sbin/nologin /etc/shells || echo /usr/sbin/nologin | sudo tee -a /etc/shells
printf 'sirusftp\necg_vk\n' | sudo tee /etc/vsftpd.userlist
```

`/etc/vsftpd.conf`:

```
listen=YES
listen_ipv6=NO
anonymous_enable=NO
local_enable=YES
write_enable=YES
local_umask=007
chroot_local_user=YES
allow_writeable_chroot=YES
userlist_enable=YES
userlist_deny=NO
userlist_file=/etc/vsftpd.userlist
pam_service_name=vsftpd
secure_chroot_dir=/var/run/vsftpd/empty
use_localtime=YES
xferlog_enable=YES
pasv_min_port=40000
pasv_max_port=40050
```

FTP tidak terenkripsi: password khusus, port 21 dan 40000-40050 hanya untuk jaringan RS. Alat baru = satu akun, satu folder,
satu baris di `vsftpd.userlist`, lalu satu baris di Master Alat PACS.

Di SIRUS: paket `league/flysystem-ftp` (`composer install`), ekstensi PHP `ftp`, cron `schedule:run`, kedua DDL di atas, lalu
Pengaturan Integrasi > FTP Alat (akun `sirusftp`, folder induk `/`) dan Tes koneksi.

**FTP Alat hanya boleh aktif di satu SIRUS.** Dev dan produksi yang sama-sama aktif ke server FTP ini berebut berkas: PDF pasien
bisa terambil dev dan tidak pernah muncul di produksi.

#### Cron SIRUS

Satu baris untuk semua jadwal, dipasang di crontab **user pemilik pool PHP-FPM SIRUS** (belum tentu `www-data`), supaya izin
berkas log dan cache tidak bentrok. Jangan dipasang di dua user.

```bash
ps -eo user,args | grep "[p]hp-fpm: pool" | sort -u     # user pemilik pool
crontab -e                                              # sebagai user itu
```

```
* * * * * cd /path/ke/sirus-php82 && php artisan schedule:run >> /dev/null 2>&1
```

| Tugas | Jadwal | Jalan bila |
|---|---|---|
| `pacs:ambil-ftp` | tiap menit | FTP Alat aktif, Orthanc terisi |
| `pacs:worklist-alat` | tiap menit | worklist aktif, Orthanc terisi |
| `pacs:sinkron` | tiap 5 menit | Orthanc terisi |
| `pacs:cek-satusehat` | tiap 5 menit | Orthanc dan SATUSEHAT terisi |

Cek: `php artisan schedule:list` dan `sudo journalctl -u cron --since "5 min ago" --no-pager | grep schedule:run` (harus ada
satu baris tiap menit). Alat FTP baru tidak perlu cron baru. Cron mati: Cek Gambar tetap bisa mengambil PDF per nomor.

#### Nomor A... di alat dan nama berkas

| Cara Kirim | Nomor A... diketik di | Catatan |
|---|---|---|
| FTP | ID Pasien | nama berkas PDF di alat harus memuat ID Pasien |
| DICOM | Accession Number | No. RM di Patient ID |

SIRUS hanya membaca **nama berkas**, bukan isi PDF. Nomornya harus tepat satu dan tidak menempel dengan huruf atau angka lain:

- Terbaca: `A1001.pdf`, `A1001_20261228.pdf`, `ECG-A1001-VK.pdf`
- Tidak terbaca: `ECGA1001.pdf`, `A1001B.pdf`, `A1001 A1002.pdf`

Pencocokan otomatis hanya untuk kunjungan RJ/UGD 7 hari terakhir dan pasien RI yang masih dirawat atau pulang dalam 7 hari;
petugas di Berkas Belum Cocok bisa sampai 31 hari. **Cek Gambar** di EMR pasien itu sendiri tidak dibatasi hari: nomornya sudah
pasti milik kunjungan yang dibuka, termasuk untuk PDF yang terlanjur masuk Berkas Belum Cocok karena batas hari.

#### PDF tidak masuk

Unggah percobaan dari komputer lain (bukan dari server FTP), dengan PDF yang bukan hasil pasien. Password diminta sesudahnya:

```bash
curl -v --ftp-pasv -T tes.pdf ftp://<server-ftp>/ --user <akun-alat>
```

`226` = berhasil. Berhenti sesudah `227`/`229` = port pasif 40000-40050 tertutup. `530` = akun/password salah atau akun belum ada di
`vsftpd.userlist`. Sesudah itu `tes.pdf` harus muncul di Berkas Belum Cocok, lalu tekan **Abaikan**.

`php artisan pacs:ambil-ftp` menjawab `Masuk PACS: x, belum cocok: y, tertunda: z`:

- **Masuk PACS**: sudah menjadi DICOM di Orthanc.
- **Belum cocok**: nomor tidak terbaca atau ditolak; alasannya di Berkas Belum Cocok.
- **Tertunda**: masih dikirim alat atau gagal diproses; dicoba lagi menit berikutnya. Galatnya di `storage/logs`.
- **Semua 0**: folder kosong, belum ada alat FTP aktif di Master Alat PACS, atau pengambilan lain sedang berjalan.

| Pesan Cek Gambar | Periksa |
|---|---|
| PDF belum ada di server FTP | sudah dikirim dari alat? Nomor ikut di nama berkas? |
| belum selesai dikirim alat atau gagal disimpan | coba lagi; bila berulang lihat `storage/logs` |
| masuk Berkas Belum Cocok: ... | alasan di pesan (nomor batal, sudah TTD-E, beda jenis pemeriksaan, kunjungan terlalu lama) |
| PDF alat sedang diambil | jadwal atau petugas lain sedang mengambil, coba lagi sebentar |
| Server FTP alat / Server gambar (Orthanc) tidak bisa dihubungi | layanan yang disebut; PDF tetap di folder alat |
| FTP Alat belum aktif | Pengaturan Integrasi > FTP Alat |

PDF yang lama tertinggal di folder alat = tanda ada yang salah. Isi `_arsip` jangan dihapus selama masih ada Berkas Belum
Cocok: PDF aslinya hanya ada di sana. SIRUS tidak pernah mengosongkannya, jadi pantau ruang disk.

#### LOINC EKG

Dipilih 2026-12-28: `11524-6` (*EKG study*) untuk pemeriksaan `EKG 12 Lead`. **Belum diuji di staging SATUSEHAT**, dan EKG masih
ditahan (`PemeriksaanAlat::MODALITAS_DITAHAN`), jadi mengisi kodenya belum membuat EKG terkirim. Kode ini belum ada di
`RSMST_LOINC_CODES`, sehingga tombol *Cek ke Satu Sehat* menjawab tidak terdaftar; itu bukan bukti SATUSEHAT menolaknya.

---

## 5. Sambungan ke SIMRS

Tali pengikatnya **sudah ada**: kolom `RADNUM_NO` di ketiga tabel order.

| Tabel | Kunci | Kolom nomor radiologi |
|---|---|---|
| `RSTXN_RJRADS` | `RJ_NO`, `RAD_DTL` | `RADNUM_NO` |
| `RSTXN_UGDRADS` | `RJ_NO`, `RAD_DTL` | `RADNUM_NO` |
| `RSTXN_RIRADIOLOGS` | `RIHDR_NO`, `RIRAD_NO` | `RADNUM_NO` |

> Nama tabel RI adalah **`RSTXN_RIRADIOLOGS`**, bukan `rstxn_rirads`. Mudah keliru karena
> RJ/UGD memakai pola `*rads`.

Alurnya:

1. Order dibuat di EMR → SIMRS menulis berkas worklist `.wl` ke `/data/orthanc/worklists`
   berisi nama pasien, No. RM, dan **`RADNUM_NO` sebagai AccessionNumber**
2. Petugas memilih pasien **dari layar alat** — sekaligus menghapus salah ketik identitas
3. Alat memotret, mengirim via C-STORE. UID diterbitkan alat, **asli**
4. SIMRS bertanya `POST /tools/find` dengan `AccessionNumber = RADNUM_NO` → dapat
   **StudyInstanceUID nyata**
5. UID itu menggantikan UID karangan di `ImagingStudy` → kiriman SATUSEHAT bisa ditelusuri

**DDL** untuk langkah 4–5 → `docs/ddl-pacs-study-uid.sql` (**sudah dijalankan**):

```sql
ALTER TABLE RSTXN_RJRADS ADD (STUDY_UID VARCHAR2(64));
ALTER TABLE RSTXN_UGDRADS ADD (STUDY_UID VARCHAR2(64));
ALTER TABLE RSTXN_RIRADIOLOGS ADD (STUDY_UID VARCHAR2(64));
```

Sesudah PACS berdiri, `uidStudi()` di `ImagingStudyTrait` **tidak dihapus** melainkan jadi
cadangan: dipakai hanya bila `STUDY_UID` kosong, dan idealnya kiriman semacam itu ditahan
saja daripada mengirim UID yang tak bisa ditelusuri.

---

## 5b. OrthancTrait — koneksi SIRUS → Orthanc

**File:** `app/Http/Traits/SATUSEHAT/OrthancTrait.php`

Trait ini menyambungkan SIRUS ke Orthanc via REST API. Konfigurasi di `.env`:

```env
ORTHANC_URL=http://localhost:8042
ORTHANC_USER=sirus
ORTHANC_PASSWORD=<password>
```

### Method yang tersedia

| Method | Fungsi |
|---|---|
| `cariStudyUid($accessionNumber)` | Query `/tools/find` by AccessionNumber → return `StudyInstanceUID` atau `null` |
| `sinkronStudyUid($tabel, $where, $radnumNo)` | Cari UID + simpan ke kolom `STUDY_UID` per row |
| `sinkronStudyUidBatch($tabel, $pkRef, $pkDtl, $limit)` | Batch: semua row yang punya `RADNUM_NO` tapi `STUDY_UID` kosong |

### Cara pakai di Livewire / class

```php
use App\Http\Traits\SATUSEHAT\OrthancTrait;

// Cari UID satu order:
$uid = $this->cariStudyUid('R00123');

// Sinkron satu row RJ:
$this->sinkronStudyUid('rstxn_rjrads', ['rj_no' => $rjNo, 'rad_dtl' => $dtl], $radnumNo);

// Batch sinkron semua RJ yang belum ada STUDY_UID:
$count = $this->sinkronStudyUidBatch('rstxn_rjrads', 'rj_no', 'rad_dtl');
```

### Alur kirim ImagingStudy ke SATUSEHAT (end-to-end)

```
┌─────────────┐     ┌──────────┐     ┌─────────────────┐     ┌───────────┐
│ Order Rad   │────▶│ Orthanc  │────▶│ SIRUS           │────▶│ SATUSEHAT │
│ (RADNUM_NO) │     │ /find    │     │ ImagingStudy    │     │ POST      │
│             │     │          │     │ Trait            │     │           │
│ AccessionNo │     │ StudyUID │     │ UID asli/turunan│     │ FHIR R4   │
└─────────────┘     └──────────┘     └─────────────────┘     └───────────┘
```

1. Petugas membuat order radiologi di EMR → `RADNUM_NO` terisi (= AccessionNumber DICOM)
2. Alat radiologi memotret, mengirim gambar ke Orthanc via C-STORE
3. SIRUS memanggil `cariStudyUid($radnumNo)` → dapat `StudyInstanceUID` asli
4. UID disimpan ke `STUDY_UID` di tabel order
5. `ImagingStudyTrait::postImagingStudy()` memakai UID asli dari `STUDY_UID`
6. Kalau `STUDY_UID` kosong (PACS belum berdiri / alat belum DICOM), fallback ke `uidStudi()` — UID turunan arc `2.25`

### Catatan penting

- **RADNUM_NO harus terisi** sebelum alur ini jalan — saat ini 0 dari 11.404 row RJ yang punya `RADNUM_NO`
- Perlu mekanisme generate `RADNUM_NO` otomatis saat order dibuat
- `STUDY_UID` hanya terisi kalau gambar sudah masuk Orthanc (alat sudah DICOM)

---

## 6. Keamanan

- Orthanc bawaan punya user `orthanc`/`orthanc` — **wajib diganti**, dan
  `AuthenticationEnabled` jangan dimatikan
- **Port 8042 & 4242 jangan menyentuh internet.** Isinya foto medis lengkap dengan
  identitas pasien. Cukup LAN; kalau perlu akses luar, lewat VPN
- `DicomAlwaysAllowStore: false` supaya bukan sembarang node bisa menyetor gambar

---

## 7. Jebakan yang sudah kena sekali

Kelas anonim yang `use SatuSehatTrait` **wajib** memanggil `initializeSatuSehat()`. Kalau
tidak, `clientId`/`baseUrl` bernilai null dan errornya menyamar jadi
`Failed to get access token:` dengan badan kosong — sempat terbaca seperti gangguan DNS
selama beberapa percobaan.

DNS ke `api-satusehat-stg.dto.kemkes.go.id` dari mesin dev memang intermiten; bungkus
pemanggilan uji dengan retry.

---

## 8. Yang perlu disiapkan sebelum melangkah

1. Jawaban vendor: alat X-ray & USG mendukung DICOM Store + Worklist? Berbayar?
2. AE Title dan IP tiap alat
3. VM/LXC Proxmox, IP statis, disk data ≥ 500 GB
4. Rencana cadangan
