# Katalog Web Service BPJS Kesehatan (salinan teks)

Salinan teks katalog **Trust Mark BPJS** supaya tetap bisa dibaca saat portal dvlp lambat atau gangguan.

| Hal | Isi |
|---|---|
| Katalog resmi | `https://dvlp.bpjs-kesehatan.go.id:8888/trust-mark/` → menu Katalog (perlu login Trust Mark; dari jaringan RS lewat proxy VPS, lihat `/panduan-dev/bpjs-proxy`) |
| Sumber salinan | GitHub `bastomiadi/bpjs_webservice_catalog` folder `docs/` (identik dengan `ahmadfauzirahman99/simrs-api` `resources/bpjs-catalog-source/`) |
| Tanggal salinan | `vclaim.txt` terakhir diubah di sumber **2026-05-30**; diambil ke repo ini 2026-12-18 |
| Status | **Bukan dokumen resmi.** Salinan pihak ketiga dari halaman Trust Mark. Bila ragu, cocokkan dengan katalog resmi. |

## Berkas

| Berkas | Layanan | Base URL produksi |
|---|---|---|
| `vclaim.txt` | VClaim (SEP, rujukan, rencana kontrol/SPRI, PRB, LPK, referensi, monitoring) | `https://apijkn.bpjs-kesehatan.go.id/vclaim-rest` |
| `pcare.txt` | PCare FKTP (pendaftaran, kunjungan, obat/DPHO, tindakan, MCU, kelompok/prolanis, skrining) | `https://apijkn.bpjs-kesehatan.go.id/pcare-rest` |
| `create_signature_pcare.txt` | Header & signature PCare (`X-cons-id`, `X-timestamp`, `X-signature`, `X-authorization`) | — |
| `apotek.txt` | Apotek Online (resep, obat racikan/non-racikan v3, monitoring klaim, rekap PRB) | `https://apijkn.bpjs-kesehatan.go.id/apotek-rest` |
| `antreanrs.txt` | Antrean RS (Mobile JKN, taskId, farmasi) | `https://apijkn.bpjs-kesehatan.go.id/antreanrs` |
| `antreanfktp.txt` | Antrean FKTP | — |
| `aplicares.txt` | Aplicares (ketersediaan tempat tidur) | — |
| `icare.txt` | iCare (riwayat pelayanan peserta) | — |
| `rekammedis.txt` | WS Rekam Medis (insert rekam medis, format) | — |

Cara mencari: `grep -n "{BASE URL}" docs/referensi/bpjs-katalog/vclaim.txt` memberi daftar path; judul bagian ada 1–3 baris di atasnya.

## Kekurangan salinan

- Untuk **insert / update / delete**, hanya contoh **request** yang tersalin; contoh **respons** tidak ada (tab Response di portal tidak ikut).
  Endpoint GET (cari, referensi, monitoring) memuat contoh respons.
- Penanda **"New"** di judul bagian adalah label portal, **bukan** tanda baru tahun ini (SEP 2.0 berlabel New sejak 2021).
  Yang tampak benar-benar baru (contoh data 2025): `prbpotensi` (VClaim) dan `Prb/rekappeserta` (Apotek).

## PRB (Program Rujuk Balik) — ringkasan

VClaim (`vclaim-rest`):

| Path | Method | Isi request / respons |
|---|---|---|
| `PRB/insert` | POST | `request.t_prb`: noSep, noKartu, alamat, email, programPRB, kodeDPJP, keterangan, saran, user, `obat[]` {kdObat, signa1, signa2, jmlObat} |
| `PRB/Update` | PUT | `request.t_prb`: noSrb, noSep, alamat, email, kodeDPJP, keterangan, saran, user, `obat[]` |
| `PRB/Delete` | DELETE | `request.t_prb`: noSrb, noSep, user |
| `prb/{noSrb}/nosep/{noSep}` | GET | `response.prb`: DPJP, noSEP, noSRB, obat.obat[], peserta{…asalFaskes…}, programPRB, keterangan, saran, tglSRB |
| `prb/tglMulai/{yyyy-mm-dd}/tglAkhir/{yyyy-mm-dd}` | GET | `response.prb.list[]` |
| `prbpotensi/tahun/{tahun}/bulan/{bulan}` | GET | `response.list[]`: NamaPeserta, NomorKartu, NOSEP, TanggalPelayanan, DiagnosaPotensiPRB, KategoriPenyakitPRB — klaim RS yang di-flag Potensi PRB |
| `referensi/diagnosaprb` | GET | kode program **01–09**: DM, Hipertensi, Asma, Jantung, PPOK, Skizofrenia, Stroke, Epilepsi, SLE (kode berisi spasi di belakang: `"01 "`) |
| `referensi/obatprb/{nama obat generik}` | GET | `response.list[]` {kode, nama} |

Apotek (`apotek-rest`): `Prb/rekappeserta/tahun/{}/bulan/{}`; jenis obat 1 = Obat PRB, 2 = Kronis belum stabil, 3 = Kemoterapi.

## Yang sudah dipakai SIRUS (per 2026-12-18)

`app/Http/Traits/BPJS/VclaimTrait.php`: peserta (kartu/NIK), referensi poli & faskes, surat kontrol & SPRI,
rujukan (peserta, RS, insert/update/delete, keluar, spesialistik, sarana), SEP (insert/update/delete/cari/updtglplg),
PRB (`ref_diagnosa_prb`, `ref_obat_prb`, `prb_insert`, `prb_update`, `prb_delete`, `prb_nomor` — dipakai
`administrasi-rj/prb-rj-actions`; `prbpotensi` & cari per tanggal belum).
**Belum ada sama sekali:** LPK, monitoring (kunjungan/klaim/histori), SEP internal, rujukan khusus, persetujuan SEP.
PCare tidak dipakai (SIRUS = FKRTL).
