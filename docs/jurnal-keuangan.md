# Jurnal keuangan: baca langsung tabel transaksi (tanpa view)

**Keputusan 2026-09-09.** Laporan keuangan (Buku Besar, Cek Saldo Kas, dan laporan berikutnya)
membaca jurnal LANGSUNG dari tabel transaksi, bukan lewat view `TKVIEW_ACCOUNTS` →
`TKVIEW_ACCOUNTS_LABARUGI` → `TKVIEW_ACCOUNTS_NERACA1`.

## Kenapa

- Rantai view ~190 cabang UNION ALL, 26 juta baris: predikat yang tidak sargable memakan >10 menit,
  join di atasnya memicu ORA-04031, dan angkanya di prod menyimpang dari form 6i tanpa bisa
  dilacak (KAS TU 2,2 M vs 27 jt) — sumber selisihnya objek view yang terbaca atau data, bukan rumus.
- Oracle 10.2.0.1 (lokal) bahkan mengembalikan hasil SALAH untuk view ini: agregat berubah
  tergantung bentuk query, dan cabang `OPERATOR (RI1→OK11)` yang definisinya `txn_k = 0` keluar
  bernilai 500 pada 119 baris (bug wrong-result UNION ALL + subquery skalar). Query per cabang
  yang dibangun `Jurnal` konsisten di semua bentuk query dan sama dengan penjumlahan baris di PHP.
- Dengan select langsung, selisih yang tersisa terhadap 6i pasti DATA.

## Komponen

| Berkas | Peran |
|---|---|
| `app/Support/Keuangan/JurnalCabang.php` | **Sumber kebenaran** 200 cabang jurnal, dirawat langsung di PHP: `sumber, label, akun, akunLawan, shift, tanggal, debit, kredit, from, where`; akun konfigurasi ditulis `conf:RJ1` dst. Diturunkan 2026-09-09 dari DDL view TKVIEW_ACCOUNTS (188, sumber `ACCOUNTS`) + cabang HPP TKVIEW_ACCOUNTS_LABARUGI (12, sumber `LABARUGI`); sejak itu view hanya untuk form 6i. **2026-11-18: +6 cabang sumber `WEB`** (non-medis: BAYAR NON MEDIS, BAYAR NON MEDIS TOPUP, BAYAR DIMUKA NON MEDIS — kas/uang muka RCV6 ↔ hutang RCVNON1), tidak ada di view sehingga Saldo Kas web ≠ form ARUS KAS 6i sebesar transaksi non-medis. **2026-12-03: +10 cabang `WEB` RCV NON** (penerimaan non-medis status H/L: persediaan RCVNON2 ↔ hutang RCVNON1, diskon RCV3, materai RCV5, PPN RCV4 dihitung seperti TKVIEW_RCVHDRS) — pasangan cabang bayar non-medis, hutang supplier di Neraca kini seimbang. **+4 cabang `WEB` OPNAME GUDANG / OPNAME APOTEK**: selisih opname obat (`tktxn_sowhs`, `tktxn_soapts`) × HPP saldo awal tahun itu, persediaan PGUDANG / PAPOTEK ↔ `SELISIHOPNAME`; baru aktif setelah `database/sql/2027_01_01_akun_selisih_opname.sql` dijalankan. Opname non-medis sengaja belum (satuan & HPP belum rapi). Di SIKEU petakan ke `5.1.01.006` dan jangan dicatat lagi lewat Jurnal Umum |
| `database/sql/2026_08_01_view_tkview_accounts_ok_rj_ugd.sql` | Skrip migrasi DDL `TKVIEW_ACCOUNTS` (kamar operasi RJ/UGD, sudah dijalankan di prod) — referensi sejarah, bukan sumber katalog |
| `app/Support/Keuangan/Jurnal.php` | Satu pembuat SQL (`sqlCabang`, satu cabang = satu SELECT, tanpa UNION) untuk semua pemakai: `baris($acc, $sisi, $dari, $sampai)` → Collection baris berkolom view (`txn_name, txn_acc, txn_acc_k, shift, txn_date, txn_d, txn_k`) urut tanggal; `arusPerAkunPerCabang([...], $dari, $sampai)` → `[acc_id => [debit, kredit]]`; `barisCabang($cabang, …)` semua akun satu cabang, untuk API SIKEU; `namaAkun()` lookup nama terpisah |
| `app/Support/Keuangan/SaldoKas.php` | Rumus 6i `hitung_saldo_tanggal` (saldo awal tahun + arus, potong shift) di atas `Jurnal` |

## Pemakai

| Halaman | Cara pakai |
|---|---|
| Cek Saldo Kas | `SaldoKas::hitung` / `baris` (sisi 6i, potong shift) |
| Buku Besar | `Jurnal::baris($acc, SISI_ACC, …)` + saldo awal `arusPerAkunPerCabang`; nama lawan `namaAkun()` |
| Laba Rugi | template `tkacc_temlabarugineracahdrs` (status L: `L1` = form 6i, `LWEB` = ringkas web) → `_l2s` → `_l1s` → `_dtls` → `tkacc_temaccountes`; nilai `Jurnal::arusPerAkunPerCabang` bulan & YTD; tanda pos = `dk_status` grup akun (`tkacc_gr_accountses`) baris DTL, **bukan** `acc_dk_status` master yang sering kosong; laba = Σ pendapatan − Σ beban |
| Neraca | per tanggal cutoff, disusun dari **grup akun master** (`tkacc_gr_accountses` 1 AKTIVA / 2 HUTANG / 3 EKUITAS) + sub-grup `acmst_accgroups` — template `N1`/`NWEB` tidak dipakai (isinya 2–4 baris); saldo akun = `Jurnal::saldoAwalPerAkun` (kedua sisi D/K) + `arusPerAkunPerCabang` YTD (akun neraca & laba rugi dalam satu panggilan), tanda per D/K grup; baris **Laba (Rugi) Tahun Berjalan** = Σ (K − D) arus YTD semua akun gra 4/5 (padanan `TKVIEW_ACCOUNTS_NERACA2` → akun `conf:LRB`); akun nonaktif tanpa saldo/mutasi disembunyikan; rincian saldo awal & mutasi via toggle Alpine |
| API SIKEU | `GET /api/sikeu/cabang` (katalog + `kunci`) lalu `/api/sikeu/jurnal/{tahun}/{bulan}?cabang=N` → `Jurnal::barisCabang` |

## Cara `Jurnal` membuat query

1. Muat peta `tkacc_confacctxns` (conf_id → acc_id) sekali per request.
2. Untuk tiap cabang katalog: bila kolom sisi yang diminta (`txn_acc` atau `txn_acc_k`) adalah akun
   konfigurasi dan bukan akun yang diminta → cabang **dibuang di PHP**; bila kolom tabel sumber
   (`a.acc_id`, `acc_id_kas`, …) → diberi predikat `kolom IN (…)`.
3. Predikat tanggal sargable (`>= TO_DATE .. < TO_DATE + 1`) ditanam di TIAP cabang.
4. Akun konfigurasi di select-list dikirim sebagai binding, bukan subquery skalar.
5. Tiap cabang dijalankan sendiri lalu digabung di PHP. Untuk akun kas hanya cabang ber-kas yang dikirim ke Oracle.

Konvensi sisi: baris `txn_acc = akun` adalah baris MILIK akun itu (`txn_d`/`txn_k` = debit/kredit
akun itu sendiri). Buku Besar memakai sisi ini untuk akun D maupun K. `SaldoKas::sisi('K')`
masih meniru 6i (baca `txn_acc_k`) — tandanya berlawanan dengan Buku Besar dan **belum
diverifikasi terhadap form 6i**; halaman Cek Saldo Kas hanya memuat akun kas (D) sehingga belum
berdampak. Bereskan sebelum SaldoKas dipakai akun K.

## Menambah / mengubah tabel transaksi

Satu tempat untuk SIRUS dan SIKEU: `JurnalCabang.php`.

1. Tambah **sepasang** cabang cermin (akun ↔ lawan, debit ↔ kredit). Semua laporan di tabel Pemakai langsung ikut.
2. Jalankan `tests/Unit/JurnalCabangTest.php` (tanpa DB): kolom lengkap, kunci tidak kembar, tiap cabang berpasangan.
3. SIKEU melihat cabang baru atau `kunci` yang berganti di `/api/sikeu/cabang`. Nomor cabang bisa bergeser, jadi kenali
   cabang dari `kunci`, bukan nomornya. Periode yang sudah ditarik perlu ditarik ulang.

Katalog tidak boleh memuat view (dijaga test). Bila query sebuah cabang ditulis ulang **tanpa mengubah isi barisnya**, isi
`kunciTetap` dengan kunci lamanya supaya SIKEU tidak menganggapnya cabang baru. Contoh: dua cabang RCV PPN TRANSAKSI, 2027-01-01
pindah dari `TKVIEW_RCVHDRS` ke `imtxn_receivehdrs` + `imtxn_receivedtls`. Buktikan dulu isi barisnya sama; sebelum
dipasang di production, bandingkan juga view di sana karena definisinya bisa berbeda dari lokal.

Stok dan hutang supplier di tutup buku bukan jurnal, tetapi sama-sama membaca tabel transaksi langsung (tanpa view,
satu SELECT per tabel): mutasi stok di `StokCabang.php`, hutang & DP di `TutupBukuSupplier.php`. `StokCabang`
juga dipakai Kartu Stok, cek saldo stok, batal penerimaan, dan analisa perputaran, jadi tabel mutasi stok baru cukup ditambah
di sana. View `TKVIEW_IOSTOCK*` tinggal dipakai form 6i; tambahkan di view hanya bila form 6i juga perlu melihatnya.

## Aturan

- Cabang baru/ubah: edit `JurnalCabang.php` (sepasang cabang cermin akun ↔ lawan), dan ubah view di DB
  hanya bila form 6i masih memerlukannya. Uji seperti di bawah.
- **Jangan** join tabel lain di query jurnal; ambil nama akun lewat `Jurnal::namaAkun`.
- Cabang baru wajib punya filter selektif (EXISTS/status) — lihat catatan di panduan koding administrasi.
- Verifikasi setelah mengubah katalog: bandingkan `Jurnal::baris` vs view per akun **pada tingkat baris**
  (bukan agregat, karena agregat view di 10g tidak stabil) untuk rentang tanggal pendek, plus
  `Livewire::test` Buku Besar dan tiga komponen Saldo Kas. Skrip contoh ada di riwayat sesi
  2026-09-09 (`verif.php`, `diag3.php`).
- Laporan yang menjumlah banyak akun pakai `Jurnal::arusPerAkunPerCabang` dengan SEMUA akunnya dalam satu panggilan
  (tiap panggilan menjalankan semua cabang terkait), bukan `query` per akun.
- Cabang HPP sudah di katalog (sumber `LABARUGI`).
- Neraca lokal 2026 TIDAK seimbang (selisih ≈ −16 M): saldo awal 2026 sendiri sudah timpang (aktiva 19,7 M vs
  hutang+ekuitas 28,0 M) dan 2 akun `4.1D`/`4.1E` bergrup AKTIVA tapi sub-grup PENDAPATAN — masalah DATA master/saldo awal.
- Struktur template lama di komponen (`temp_id` di DTLS, section '1'/'2'/'3') SALAH — tabel DTLS hanya punya
  `temp_idl1`; hirarki sebenarnya HDRS(temp_id) → L2S → L1S → DTLS → TEMACCOUNTES.

## Tutup buku tahunan (2026-11-18)

Menu **Keuangan → Tutup Buku Tahunan** (`/keuangan/tutup-buku`, khusus Admin), tiga tab. Rumus
dibongkar dari data tutup buku Forms 6i dan dibuktikan pada tutup 2023–2026:

| Tab | Kelas | Tabel | Rumus |
|---|---|---|---|
| Saldo Akun | `TutupBukuAkun` | `tktxn_saldoawalakuns` | akun ber-baris tahun T ∪ `bpl_flag='BL'`: D = awal + debit − kredit, K = awal + kredit − debit; **L01 = penyeimbang** (Σ D − Σ K tetap sama dengan tahun T) |
| Stok | `TutupBukuStok` | `tktxn_saldoawalstocks[non]` | semua produk master: awal + mutasi dari tabel transaksi (`StokCabang`); HPP = `cost_price` master saat diproses |
| Hutang & DP | `TutupBukuSupplier` | `tktxn_saldoawalhutangs[non]` | hutang = awal + Σ nilai nota H/L (tabel penerimaan langsung) − Σ bayar (kas + DP); DP = awal + setor − pakai; desimal apa adanya |

Bukti kesinambungan: saldo awal KAS TU 2027 hasil tutup buku = Cek Saldo Kas 31/12 = Saldo Kas 1/1/2027.
Selisih terhadap baris Forms = koreksi manual (mis. KAS 1.1A01 2025 = 500.000.000) atau transaksi yang
berubah setelah tutup buku.

**Model proses (sejak 2027-01-01, keputusan user): satu klik untuk kelima buku, satu tahun utuh.** Dijalankan
`TutupBukuTahunan` (akun, stok medis & non-medis, hutang & DP PBF & non-medis); tab hanya menampilkan angka:

- Tahun T hanya **belum diproses** (tidak ada baris T+1 di kelima tabel) atau **sudah diproses** (ada baris di salah
  satunya, termasuk satu baris hasil edit Saldo Kas). Buku yang masih kosong disebut di panel status.
- `proses()` menulis kelima buku dalam satu transaksi; gagal satu = tidak ada yang ditulis. Ditolak bila ada baris T+1.
- `batal()` menghapus semua baris T+1 di kelima tabel saldo awal itu saja (koreksi manual ikut hilang); ditolak bila
  ada saldo awal T+2. Isi baris dicatat ke log lebih dulu, 500 baris per entri (Monolog memotong array > 1.000).
- Keduanya mengambil `LOCK TABLE … IN EXCLUSIVE MODE NOWAIT` untuk kelima tabel sebelum cek, karena `FOR UPDATE`
  tidak mengunci apa pun selagi baris T+1 belum ada.
- Sesudah diproses tab menampilkan angka **tersimpan**; bila hitungan sekarang lain, muncul satu catatan untuk
  Batal lalu Proses ulang.

**HPP setelah proses ulang.** `hpp_product` adalah potret harga master saat diproses, jadi Batal lalu Proses ulang
memakai harga terbaru. Nilainya dipakai 12 cabang `LABARUGI` di `JurnalCabang` (HPP obat RJ, UGD, penjualan
apotek, dan transfer ke ruangan), sehingga HPP seluruh tahun T+1 yang sudah berjalan ikut berubah
di Laba Rugi, Neraca, Buku Besar, dan jurnal yang ditarik SIKEU. Yang membaca
hanya tabel medis; `hpp_product` non-medis tidak dipakai jurnal.

### PERHATIAN: jangan gabungkan cabang dengan UNION ALL (wrong result Oracle 10.2.0.1)

UNION ALL raksasa memberi hasil berbeda tergantung cabang mana yang ikut: akun 4.1BB tahun 2025 diminta
sendiri → kredit 8,19 M; diminta bersama 2.1A04 → 3,01 M (yang benar, cocok Forms). Cabang "TRF PIUTANG RJ
ke UGD" yang kreditnya literal `0` keluar 322.300 per baris. Hint (`NO_QUERY_TRANSFORMATION`, `NO_MERGE`,
`NO_PUSH_PRED`) tidak menolong.

**2027-01-01: semua pemakai pindah ke satu SELECT per cabang; `query`, `queryBanyak`, `arusPerAkun` (UNION ALL)
dihapus.** Di DB lokal sebelumnya Neraca 31/12/2026 gagal ORA-01426, aktiva 31/12/2025 tampil 2×10^32, dan Buku
Besar 2026 salah untuk 2.1A04, 4.1BB, 4.1CA. Versi Oracle produksi belum diperiksa.
