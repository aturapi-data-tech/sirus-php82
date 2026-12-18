---
name: bpjs-katalog
description: Letak & cara memakai salinan katalog web service BPJS (VClaim, PCare, Apotek, Antrean RS/FKTP, Aplicares, iCare, Rekam Medis) di docs/referensi/bpjs-katalog. WAJIB dibaca sebelum menambah/mengubah panggilan BPJS baru (PRB, LPK, monitoring, SEP internal, rujukan khusus, endpoint apa pun yang belum ada di VclaimTrait/AntrianTrait/AplicaresTrait/iCareTrait), saat menebak nama field request/respons BPJS, atau saat portal Trust Mark dvlp gangguan.
---

# Katalog BPJS — cari di salinan, jangan menebak

## 1. Sumber kebenaran
1. **Katalog resmi** Trust Mark: `https://dvlp.bpjs-kesehatan.go.id:8888/trust-mark/` → Katalog.
   Aplikasi AngularJS + login JWT; dari jaringan RS harus lewat proxy VPS (profil Chrome terpisah dengan
   file PAC `~/chrome-bpjs-proxy.pac`, lihat `/panduan-dev/bpjs-proxy`). Rute: `#/mitra/katalog/{vclaim|pcare|apotek|arsws|afktpws|icare|aplicares|wsrekammedis}/{bagian}`.
   Sering lambat/gangguan.
2. **Salinan teks** di repo: `docs/referensi/bpjs-katalog/*.txt` (sumber & tanggal di `README.md` folder itu).
   Pakai ini dulu; cocokkan ke katalog resmi bila menyangkut field yang meragukan atau endpoint baru setelah tanggal salinan.

## 2. Cara mencari
```bash
grep -n "{BASE URL}" docs/referensi/bpjs-katalog/vclaim.txt          # daftar path
grep -n -i "prb" docs/referensi/bpjs-katalog/vclaim.txt               # per topik
awk '/BASE URL}\/PRB\/insert/{f=1} f' docs/referensi/bpjs-katalog/vclaim.txt | head -60   # satu bagian utuh
```
Judul bagian ada 1–3 baris di atas baris `{BASE URL}…`; Method, Content-Type, parameter, lalu contoh JSON.

## 3. Jebakan salinan
- Insert/update/delete: **hanya contoh request**; contoh respons tidak tersalin. Jangan mengarang bentuk respons —
  baca `metaData.code`/`message` saja, atau ambil contoh dari katalog resmi / respons dev sungguhan.
- Label **"New"** = label portal, bukan "baru tahun ini".
- Path katalog campur huruf besar/kecil (`PRB/insert` vs `prb/{noSrb}/nosep/{noSep}`); salin persis.
- Path pencarian tanggal PRB tertulis `prb/tglMulai{P1}/tglAkhir{P2}` (tanpa garis miring) — salah ketik katalog;
  bentuk lazim `prb/tglMulai/{tgl}/tglAkhir/{tgl}`. Uji di dev dulu.
- Kode referensi bisa ber-spasi di belakang (`"01 "` di diagnosaprb) — `trim()` sebelum dibandingkan.

## 4. Menulis panggilan baru
- Ikuti pola method yang sudah ada di `app/Http/Traits/BPJS/VclaimTrait.php` (signature, `response_decrypt`).
- Panggilan BPJS = **kirim sungguhan** ke BPJS, termasuk dari tinker → `Http::fake` saat uji.
- Timeout 8/3 (lihat memori sync call freeze). Bila branch memakai `BpjsHttp::mulai()`, wajib lewat situ.
- Setelah menambah endpoint baru, perbarui bagian "Yang sudah dipakai SIRUS" di `docs/referensi/bpjs-katalog/README.md`.
