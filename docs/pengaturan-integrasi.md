# Pengaturan Integrasi (aplikasi luar)

Menu **Sistem → Pengaturan Integrasi** (`/database-monitor/integrasi`, hak `database-monitor.integrasi.{lihat|ubah}`,
centang awal hanya Admin). Koneksi ke aplikasi luar diatur dari layar, bukan dengan menyunting `.env`.
Pola sama dengan SIKLIK (`SKMST_INTEGRASIS`).

| Grup | Isi |
|---|---|
| BPJS VClaim / Antrean RS / Aplicares / i-Care / SISRUTE / Apotek Online | URL, cons ID, secret & user key (+ PPK Aplicares, Kode PPK Apotek, tolak antrean hari yang sama) |
| SATUSEHAT | auth/base URL, client ID/secret, organization, location IGD, URL SSRME, saklar **Kirim otomatis** (antrean Redis + Horizon, langsung berlaku) |
| E-Klaim iDRG | URL WS, encryption key, kode tarif, payor, mode debug |
| SIRS Online | URL, kode RS, password |
| DINKES Tulungagung | URL, username, password |
| PACS Orthanc | URL, user, password, worklist di layar alat (saklar, kode alat rontgen, AE Title) |
| Mindray | koneksi Oracle alat lab + tombol **Tes koneksi** |

## Cara kerja

- Tabel `RSMST_INTEGRASIS` (`database/sql/2026_12_06_create_rsmst_integrasis.sql`): satu baris = satu kunci `config()`.
- `App\Support\Integrasi\PengaturanIntegrasi::terapkan()` di awal `AppServiceProvider::boot()` menimpa `config()`.
  Kode pemakai tetap membaca `config('bpjs.*')`, `config('satusehat.*')`, dst. — **jangan pernah `env()` di luar
  `config/`**, nilai tabel tak akan terbaca.
- Baris ada → nilai DB; tidak ada → `.env` (cadangan diam-diam, badge **Belum dipindah**).
- **Tanpa tombol "kembali ke .env"** (keputusan 2026-12-06): setup integrasi cukup di layar. Tombol itu dulu
  bisa mengosongkan pengaturan bila variabel `.env` sudah dihapus. Membetulkan nilai = ketik yang benar, Simpan.
- **Simpan grup ikut memindahkan** nilai yang masih dari `.env` / bawaan ke tabel (termasuk rahasia, tanpa
  diketik ulang) — jadi sama efeknya dengan `integrasi:impor-env` untuk grup itu.
- Rahasia dienkripsi `APP_KEY` (Laravel Crypt), tidak pernah dikirim ke browser, cache hanya memuat bentuk terenkripsi.
  Log hanya mencatat siapa & kunci apa, bukan nilainya. Simpan grup SATUSEHAT ikut membuang token akses yang di-cache.
- Baca/tulis cache dibungkus try (tabel CACHE Oracle pernah bentrok ORA-00001): gagal cache → baca tabel langsung.
- Hanya kunci di `App\Support\Integrasi\KatalogIntegrasi` yang bisa diatur. Menambah aplikasi luar = tambah grup di sana.
- Isian hanya ASCII (kolom Oracle Latin-1).

## Pindah dari .env (sekali, di server)

```bash
# 1. DDL
sqlplus ... @database/sql/2026_12_06_create_rsmst_integrasis.sql
# 2. pratinjau lalu salin (rahasia dienkripsi, tak dicetak)
php artisan integrasi:impor-env --kering
php artisan integrasi:impor-env
```

Variabel yang sudah disalin boleh dihapus dari `.env` (perintah mencetak daftarnya), tapi tak wajib: selama
barisnya ada, nilai `.env` diabaikan. Bila `config:cache` aktif, jalankan `config:clear` dulu (perintah menolak jalan).

## Yang tetap di .env

`APP_KEY`, koneksi database SIRUS, `APP_TIMEZONE`, pengaturan Laravel umum (cache, session, mail, log), dan
API SIKEU / SIAP / Mobile JKN (`services.*` — menentukan rute di `bootstrap/app.php`, yang bisa di-cache).
**Ganti `APP_KEY` → semua rahasia di layar harus diisi ulang** (ditandai "tak terbaca").

BPJS, SATUSEHAT, iDRG sengaja **tanpa** tombol tes: alamatnya layanan produksi.
