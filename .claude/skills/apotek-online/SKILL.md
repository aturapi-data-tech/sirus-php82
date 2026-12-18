---
name: apotek-online
description: Modul Apotek Online BPJS (apotek-rest) — klaim obat PRB/kronis/kemoterapi. Arsitektur ApotekTrait + 4 layar SIMRS, alur klaim, jebakan payload BPJS, sumber data kronis, dan node JSON apotekOnline. WAJIB dibaca sebelum menambah/mengubah kode Apotek Online (app/Http/Traits/BPJS/ApotekTrait, layar /apotek-online, laporan klaim, LOV DPHO) atau saat kiriman ditolak BPJS.
---

# Apotek Online BPJS

Web service BPJS **apotek-rest** untuk **klaim obat PRB / kronis belum stabil / kemoterapi** —
BUKAN pelayanan apotek harian (itu `/transaksi/apotek`). Bridging terpisah dari VClaim.

Dokumentasi web lengkap & mutakhir: **`/panduan-dev/apotek-online`** (halaman memeriksa dirinya
sendiri terhadap trait). Katalog resmi: Trust Mark → Katalog WS → Apotek.

## Status (per 2026-12-18)
- **CID 6323 AKTIF lagi** (diperpanjang BPJS). Kode apotek (KDPPK) = **0184A012**, BUKAN kode RS 0184R006.
  Server uji `apotek-rest-dev` hanya terjangkau lewat proxy VPS (BpjsHttp / `Http::globalOptions(['proxy'=>…])`).
- **Alur penuh TERUJI di server uji 2026-12-18** lewat komponen SIRUS: SEP UGD dev 0184R0061226V000002 →
  Kirim (resep + obat) → Cek di BPJS → hapus obat → hapus resep, semua 200. Peserta uji harus punya
  `provUmum` terisi di server uji (kalau kosong SEP ditolak "Invalid PPKPST"); DPJP harus ada di referensi
  dokter server uji (`referensi/dokter/pelayanan/2/tglPelayanan/{tgl}/Spesialis/{kode}`).
- **Kode DPHO dipilih apoteker di modal** per obat (TIDAK ada pemetaan di Master Obat) → obat tanpa kode menahan Kirim.
- Keduanya di luar kode. Yang murni lokal (LOV, modal dari Casemix kronis) sudah bisa dipakai.

## Arsitektur
- `app/Http/Traits/BPJS/ApotekTrait.php` — 18 endpoint, meniru VclaimTrait (method `apotek_*`
  standalone). Nama BERAWALAN `apotek` WAJIB: satu komponen bisa pakai ApotekTrait + VclaimTrait
  sekaligus, nama `signature()` yang sama = trait bentrok.
- Kredensial di **Sistem → Pengaturan Integrasi** grup *BPJS Apotek Online* (RSMST_INTEGRASIS) → `config('bpjs.apotek.{url,cons_id,secret_key,user_key,kdppk}')`;
  kode WAJIB `config()`, bukan `env()`. `.env` `APOTEK_*` hanya nilai awal. Cons-id apotek bisa TERPISAH dari VClaim.
- PINTU MASUK (2026-12-18): Casemix → Obat Kronis RJ (`/casemix/kronis-rj`), tombol **Apotek Online** per
  kunjungan (hak `casemix.kronis-rj.kirimApotekOnline`). Worklist `/apotek-online/rj` & dua komponen anak DIHAPUS.
- Modal `apotek-online-rj-actions` = SATU komponen, pola SEP/PRB: buka = memori saja (tanpa tulis DB/BPJS);
  Kirim = simpan JSON → resep SEKALI (No. SJP langsung disimpan) → obat yang `terkirim=false` saja, tiap sukses
  disimpan. Kirim ulang TIDAK membuat resep baru. Status node: draft | sebagian | terkirim.
- Susunan kode modal: komponen `⚡apotek-online-rj-actions` = data + isian (SATU-SATUNYA komponen Livewire);
  sisi BPJS (daftarkanResepKeBpjs, kirimObatKeBpjs, tarik/hapus obat & resep, batas 15 hari) di trait
  `app/Http/Traits/Txn/Rj/ApotekOnlineKlaimRJTrait.php` (memakai ApotekTrait). Tampilan dipecah ke
  `apotek-online-rj/partials/`: data-resep · entri-obat · tabel-non-racikan · tabel-racikan · baris-obat ·
  hasil-bpjs · footer. JANGAN pecah jadi komponen Livewire anak: daftar obat kedua tab harus satu state.
- Layar lain: Referensi `/apotek-online/referensi` ·
  Laporan `/manajemen/rs/apotek-online/laporan-klaim`.

## Alur klaim (5 langkah)
1. `apotek_sep($noSep)` — `noSep`→REFASALSJP. **`response.poli` berisi NAMA poli** ("INSTALASI GAWAT DARURAT")
   → JANGAN jadi POLIRSP (ditolak "Poli tidak sesuai"); POLIRSP = `rsmst_polis.kd_poli_bpjs` kunjungan
   (kode Apotek Online: IGD = `UGD`, bukan `IGD`). `kodedokter` bisa KOSONG → KdDokter jatuh ke
   `rsmst_doctors.kd_dr_bpjs` (kosong = "param kdDokter harus diisi").
2. `apotek_resep_insert()` → `response.noApotik` = **No. SJP apotek**. SIMPAN — dipakai semua
   langkah sesudahnya sebagai NOSJP.
3. `apotek_obat_nonracikan_insert()` / `apotek_obat_racikan_insert()` — satu panggilan per obat.
4. `apotek_pelayanan_daftar($noSjpApotek)` — verifikasi (param SJP apotek). PATH `pelayanan/obat/daftar/{SJP}`,
   BUKAN `obat/daftar/` seperti katalog (404 HTML). Balasan `detailsep.listobat` (objek tunggal bila 1 obat).
5. `apotek_monitoring_klaim($bulan,$tahun,$jenis,$status)` — rekap.

## SUMBER OBAT = kronis, bukan e-resep penuh
Klaim hanya untuk **porsi KRONIS**. Sumber: `rstxn_rjobats` WHERE `status_kronis='Y'`.
- `JMLOBT = qty_kronis` (mis. 46/23), **BUKAN** qty resep utuh.
- `qty_bpjs` sudah ditagihkan lewat INA-CBG → mengklaimnya lagi = **klaim ganda**.
- Split kronis RJ hanya NON-RACIKAN (fitur Master Obat Kronis, Mei 2026). Racikan kronis belum ada.

## Jebakan payload (semua berbalas menyesatkan)
- **KDOBAT vs KDOBT** — update stok `KDOBAT`, insert obat `KDOBT`. Beda 1 huruf; salah eja mungkin
  200 tapi stok tak berubah tanpa pesan.
- **SEP alfanumerik 19 char** ("0184R0060726V001670" ada R/V) → `size:19`, BUKAN `digits:19`.
- **Huruf besar/kecil resep** — Hapus Resep huruf KECIL (nosjp/refasalsjp/noresep); Simpan Resep
  huruf BESAR (NORESEP/REFASALSJP). Menyalin nama antar keduanya ditolak.
- **DELETE = x-www-form-urlencoded + isi JSON mentah** (sesuai katalog; `application/json` dibalas 400/404 —
  catatan lama dari ssecd/jkn KELIRU). Path hapus obat `pelayanan/obat/hapus` TANPA `/` di ujung (dengan `/` = 404).
- **Iterasi**: resep `iterasi=1` diterima dgn pesan "No SEP RS sudah dilakukan iterasi sebanyak 0", tapi Daftar Resep
  BPJS menulis FLAGITER False — arti FLAGITER belum dikonfirmasi BPJS. Pesan simpan resep kini tampil di langkah Kirim.
- **Jenis obat tak sesuai SEP** (mis. Kemo di SEP non-kemo) TIDAK ditolak saat simpan resep — baru ditolak per obat
  "Kode Obat tidak sesuai dengan Jenis Resep".
- **TGLSJP = HARI INI** ("TGLSJP harus sesuai dengan Tanggal hari ini"); tanggal kunjungan → TGLRSP.
- **NORESEP maks 5 digit & unik per bulan klaim** — SIRUS memberi nomor URUT BULANAN 00001–99999
  (bulan = bulan rj_date), diambil saat Kirim tepat sebelum resep_insert, TANPA tabel penghitung:
  terbesar dicari dari node apotekOnline kunjungan kronis bulan itu (`noResepBulan` = yyyymm; nomor skema
  lama tanpa penanda diabaikan), di bawah `Cache::lock('apotek-online-noresep-yyyymm')` (store database →
  tabel CACHE_LOCKS, berlaku lintas server). Hapus resep → nomor masuk `noResepTerpakai[]`, kiriman ulang
  dapat nomor baru. BPJS menolak "sudah digunakan" → coba ulang sekali dgn nomor berikutnya.
- **Urutan param terbalik**: monitoring/klaim = bulan dulu; Prb/rekappeserta = tahun dulu.
  Tertukar tak error, cuma kosong.
- **JNSROBT perekat racikan** — semua bahan satu racikan dikirim terpisah dengan JNSROBT SAMA, format **"R.01"**
  (`kodeGrupRacikanBpjs()`; "R1" mentah → server BPJS "Index and length must refer to a location within the string").
  Hapus obat racikan: `tipeobat` = kode grup yang sama ("R.01"), BUKAN "R" ("R" → 404 Data tidak ditemukan).
- **Tampilan modal (12-18)**: langkah Kirim yang SUKSES tidak ditampilkan (cukup toast + badge Terkirim); hanya
  langkah GAGAL di kotak merah (bukti tolakan UAT). Cek di BPJS = tabel "Obat Tercatat di BPJS" (x-modul-dokumen.tabel-daftar,
  kolom digabung). Buang baris belum terkirim pada resep ber-SJP ikut DISIMPAN ke JSON (kalau tidak, muncul lagi).
- **KdDokter / POLIRSP / TGLRSP = isian modal** (formApotek drId/drName/kdDokterBpjs, poliId/poliDesc/kdPoliBpjs,
  tglResep dd/mm/yyyy; LOV lov-dokter target apotekOnlineDokter & lov-poli target apotekOnlinePoli). Bawaan = kunjungan RJ
  (kodedokter SEP TIDAK lagi diutamakan — yang tampil = yang dikirim). Terkunci setelah SJP. Boleh beda dari SEP
  (terbukti 12-18: SEP UGD DPJP Sp.PD, resep dr Sp.PD/poli JIW & dr SpKJ/JIW diterima; TGLRESEP tercatat sesuai isian).
  Batas 15 hari dihitung dari tglResep. No. Resep bulanan tetap dari bulan rj_date. Jenis layanan RJTL/RITL tak ada di
  payload — BPJS membacanya dari SEP.
- **FLAGITER** (Daftar Resep) = resep ini iterasi dari resep sebelumnya pada SEP yang SAMA: resep pertama False walau
  dikirim iterasi=1; resep kedua di SEP itu True walau dikirim iterasi=0 (12-18). Resep kedua juga ditolak per obat
  "(201) Obat Beirisan dengan pemakaian obat Tgl Resep …" bila obatnya masih dalam masa pakai resep pertama.
- **Riwayat Obat Peserta di modal** (tombol kaki modal, tarikRiwayatObatPeserta di ApotekOnlineKlaimRJTrait): riwayatobat
  90 hari, no kartu dari rsmst_pasiens.nokartu_bpjs; balasan {list:{nokartu,…,history:[…]}}; baris yang kodeobat-nya
  ada di daftar kirim ditandai (cegah tolakan "Obat Beirisan"). Cek di BPJS & Riwayat ber-toast.
- **Racikan JMLOBT 10 + PERMINTAAN 10 → BPJS mencatat jumlah 50** (belum dipahami; ditanyakan ke BPJS saat UAT).
- **Daftar obat (Cek di BPJS) kosong** dibalas TANPA pembungkus `detailsep` → `{noSepApotek,…,listobat:[]}`.
  Di modal: racikan yang diisi dipilih lewat tombol (R1, R2, … / "+ Racikan baru"), bukan diketik.
  Racikan baru → Permintaan (bungkus) ditanya sekali. JHO racikan TIDAK diisi user: dihitung per grup
  = ceil(Permintaan ÷ (Signa1 × Signa2)) (hitungUlangJhoRacikan, juga saat Permintaan/signa diubah).
- **JnsTgl** (TGLPELSJP vs TGLRSP) menggeser periode rekap klaim = keputusan akuntansi.
- **Signa tak baku** — e-resep/rjobats tak simpan SIGNA1×SIGNA2 format BPJS. Modal buat EDITABLE +
  tebakan, petugas verifikasi. Jangan tebak diam-diam.
- **Rekap PRB berbaris ganda** (16 baris = 8 unik, tiap baris 2×) → saring di pemanggil.

## Kode DPHO — dipilih di modal, TANPA pemetaan master
- Kolom `immst_products.kode_dpho` + LOV di Master Obat DIBATALKAN 2026-12-18 (user: diinput manual apoteker);
  DDL dihapus, Master Obat kembali seperti main. Produksi TIDAK butuh kolom itu — jangan hidupkan lagi tanpa diminta.
- Obat kronis TIDAK dibibitkan ke kiriman (2026-12-18, permintaan user): `rstxn_rjobats` kronis hanya tampil
  sebagai RUJUKAN di kolom kiri ("Obat kronis kunjungan", menggantikan panel E-Resep dokter); kiriman baru
  dimulai kosong, apoteker mengentri manual. Kode DPHO dipilih lewat LOV `lov-dpho` (sumber
  `apotek_referensi_dpho()`, cache 1 jam). DIPILIH bukan diketik — salah 1 digit = obat berbeda.
- LOV hidup sebelum API: tampilkan "belum bisa diakses" sampai CID aktif; kegagalan TIDAK di-cache.

## Node JSON: datadaftarpolirj_json.apotekOnline
Menyimpan setup+hasil PENUH (daftar obat, bukan cuma noSjp). Restore ke modal saat dibuka.
`{status: draft|sebagian|terkirim, noSjp, kdJnsObat, iterasi, noResep, obat[] & obatRacikan[]{jenis,
noRacikan,productId,nama,kodeDpho,signa1,signa2,jml,jho,catatan,terkirim}, permintaanRacikan{R1:n},
ubahAt/ubahOleh, [kirimAt/kirimOleh bila terkirim], jmlObatTerkirim}`. Node lama tanpa `terkirim`
per baris: dianggap terkirim semua bila status terkirim (lengkapiDraftTersimpan() di modal). Nama key obat = bentuk MODAL (bukan KDOBT/SIGNA1OBT) supaya restore nyambung;
konversi ke nama BPJS saat kirimObatKeBpjs().

## Menguji tanpa BPJS
`Http::fake([...])` per URL (`*sjpresep/v3/insert*` dst.) balas metaData.code=200. Rakit payload &
uji rantai penuh + persistence JSON tanpa menyentuh BPJS. Lihat pola di scratchpad uji sesi ini.

Terkait: [[project_master_obat_kronis]], [[project_apotek_online_bpjs]], skill `bpjs-antrean-task-id`.
