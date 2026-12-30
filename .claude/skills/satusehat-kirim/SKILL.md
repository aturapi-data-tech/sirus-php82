---
name: satusehat-kirim
description: Aturan mengirim resource ke SATUSEHAT (FHIR R4) di repo ini — sumber data JSON EMR yang benar, helper KFA/racikan, jebakan validator Kemkes, dan cara menguji payload tanpa mengirim. WAJIB dibaca sebelum menambah/mengubah sender di app/Http/Traits/SATUSEHAT atau resources/views/pages/transaksi/*/satu-sehat, atau saat kiriman ditolak OperationOutcome.
---

# Kirim SATUSEHAT

Rujukan lengkap: **`docs/satusehat-api.md`** (arsitektur, payload per resource, backlog).
Skill ini isinya yang paling sering bikin salah.

## 1. Verifikasi sumber data ke DATA NYATA, jangan percaya kode lama

Empat kelompok sender pernah membaca key yang **tak pernah ada** di JSON EMR dan gagal
SENYAP — "berhasil dikirim (0 item)" atau "tidak ada data", tanpa error:

| Sender | Dibaca (salah) | Yang benar |
|---|---|---|
| Observation RJ | `pemeriksaanFisik`/`tandaVital` di akar, key `sistole`/`diastole`/`nadi`/`rr` | `pemeriksaan.tandaVital`, key `sistolik`/`distolik`/`frekuensiNadi`/`frekuensiNafas`/`spo2` |
| MedicationRequest & Dispense RJ/UGD | `kfaCode`/`product_id_satusehat` di item e-resep | lookup master obat lewat `productId` |
| Condition & ClinicalImpression RJ (+ `stepDiagnosa` bundel) | `diagnpinaList[]`/`diagnosaPinaUtama`, key `kodeIcdx`/`descIcdx` | `diagnosis[]` (ditulis rm-diagnosa-rj-actions), key `icdX ?? diagId` + `diagDesc` — sama dengan sender UGD |
| Procedure RJ & UGD (+ `stepTindakan` bundel) | `tindakanList`/`tindakan`, key `kodeIcd9`/`descIcd9` | `procedure[]` (ditulis rm-diagnosa-*-actions), key `procedureId` (= ICD-9, mis. `93.39`) + `procedureDesc` — sama dengan sender RI |

Sebelum menulis sender: `findDataRJ('...')` lalu `array_keys()` node yang dipakai. Sekali
saja, tapi wajib.

## 1a. Blok keterangan `┌─ SATUSEHAT` WAJIB di trait & terminologi baru

Setiap file di `app/Http/Traits/SATUSEHAT` dan `app/Support/Terminologi` diawali blok komentar baku
(tepat setelah `namespace`): Peta (kelompok Peta Reference → Resource) · Jalur · Arah data · Menunjuk ke ·
Urutan kirim · Dipakai oleh · Catatan. Isinya dari kode (reference yang dirakit, grep pemakai), bukan tebakan.
Nama file terminologi: huruf kelompok peta + nomor + Resource (lihat `app/Support/Terminologi/README.md`).

## 1b. Model langkah (app/Services/SatuSehat/Kirim) — SELURUH RJ (26 langkah, 2026-12-19), UGD, RI (33 langkah, 2026-12-20)

Semua kartu kirim RJ (`rj/satu-sehat/⚡kirim-*`) DIHAPUS, diganti satu kartu umum
`pages::transaksi.satu-sehat.kartu-kirim` (jalur, langkah, noKunjungan, nomorUrut, hanyaPratinjau) — dipakai modal
(`KARTU_GRID`) dan layar Coding SATUSEHAT RJ (pratinjau). Langkah baru: kelas di `Kirim/Rj/`, daftar di
`DaftarLangkahKirim::RJ`, tambah ke `KARTU_GRID`/`URUTAN_KIRIM` modal. `teksPratinjauKosong()` = kalimat pratinjau kosong.

| Bagian | Isi |
|---|---|
| `LangkahKirim` (turunan: `Kirim\Rj\EncounterRj`, `ConditionRj`, `EncounterSelesaiRj`) | HANYA aturan resource: `kirim()`, `pratinjau()`, `keadaan()`, `keyMilik()` |
| `SumberDataKunjungan` (`Kirim\Rj\SumberDataRj`) | baca JSON, simpan key, IHS, `tanggal()` — sekali per jalur |
| `MesinKirim::jalankan(jalur, langkah, no)` | kunci + baca JSON sesudah kunci + golongkan galat + catat status. Dipakai kartu, job, Kirim Ulang |
| `DaftarLangkahKirim::RJ` | satu-satunya daftar langkah → kelas |
| `KonteksKirim::simpan()` | MENOLAK key di luar `keyMilik()` (LogicException) |

**Langkah banyak item = PETA PER ITEM** (`LangkahKirim::kirimPerItem()`): JSON menyimpan peta kunci item → id
(mis. `observationIdPerKode`, `medicationRequestIdPerItem`) + daftar id turunannya. Kirim hanya kunci yang belum ada;
galat di tengah → peta disimpan dulu baru dilempar (kirim ulang melanjutkan sisa, tak menggandakan). Kunci WAJIB stabil
(kode LOINC, productId, waktu penilaian) — bukan nomor urut. Daftar id lama tanpa peta → info "sudah pernah dikirim",
jangan kirim ulang. JANGAN lagi penjaga semua-atau-tidak `if (!empty(ids)) return info(...)` untuk langkah banyak item.

Aturan wajib:
- Langkah baru WAJIB punya lokasi isian di `LokasiIsianLangkah` (tampil di Monitoring → Status Kirim bersama `judul()` & `keterangan()`).
  Pesan gagal menyebut item yang ditolak otomatis (`SatuSehatTrait::$payloadGagalSatuSehat` → `NamaItemPayload`).
- **Kunci** `satusehat:{jalur}:{no}:{namaKunci()}` di `Cache::store('database')` — BUKAN Redis, supaya tombol
  tetap jalan saat antrean mati. encounter & encounter-selesai berbagi kunci `encounter`.
- Data tak lengkap → lempar `\DomainException` (gagal DATA, tak diulang); galat HTTP dibiarkan terlempar (SEMENTARA).
- **Simpan hanya key milik langkah**, jangan `$data['satusehat'] = $salinanLama`.
- **Cari dulu lewat identifier** sebelum POST; ada → pulihkan id, jangan POST ulang.
- Langkah TIDAK memanggil toast/dispatch (worker tak punya layar) — kembalikan `HasilKirim`.
- Rantai Kirim Semua: langkah terdaftar dipanggil lewat event `satusehat.kirim-langkah`; kartu WAJIB membalas
  `rj-satu-sehat.langkah-selesai`.
- **Condition RJ** (`Kirim\Rj\ConditionRj`, keputusan user 2026-12-19, terbukti staging): belum ada ICD-10 →
  SATU Condition `code.text` = `diagnosisFreeText`, `provisional` (`satusehat.conditionTeksId`); sesudah dikoding →
  PUT id yang sama dgn ICD-10 PRIMER + `confirmed` (`conditionTeksKode`), kode lain POST baru; peta kode→id di
  `conditionIdPerKode` (kirim hanya kode yang belum ada). Encounter finished + Condition baru → PUT Encounter.diagnosis.
  Sidik per kode (2026-12-23, `SidikDiagnosaTrait`, RJ/UGD/RI): isi berubah (nama, teks dokter, tanggal) → PUT ke id
  yang sama (`conditionSidikPerKode`, RJ teks-saja `conditionTeksSidik`); urutan kode EMR (primer dulu, UGD ikut diurutkan)
  berubah → `conditionIds` disusun ulang + Encounter finished di-PUT `susunDiagnosisEncounter` (`conditionUrutanKode`).
  Kode yang dihapus/diganti (2026-12-23): Condition lama → verificationStatus `entered-in-error` (clinicalStatus dibuang),
  keluar dari conditionIds/peta kode/Encounter.diagnosis, jejak `conditionDibatalkanPerKode`. HANYA kirim manual
  (`MesinKirim::jalankan(..., kirimManual: true)` dari ⚡kartu-kirim & monitoring status kirim; antrean Redis = false →
  kartu tetap kuning + pesan "menunggu Kirim manual"), BUKAN kunjungan batal kasir (rj_status/ri_status F), dan hanya
  bila EMR masih punya ≥1 diagnosa berkode. Task 99 sudah ditahan MesinKirim.
  Daftar diagnosa SEMUA jalur (Condition, Clinical Impression, Resume, layar Coding) = `App\Support\DiagnosaKunjungan::
  daftarIcd10UrutPrimer($dataKunjungan)` — JSON `diagnosis`, hanya ber-ICD-10, kode kembar sekali, primer di depan.
  RI juga dari JSON saja (rstxn_ridtls tidak dibaca, fokus data baru); teks dokter RI = `AnamnesaRi::diagnosaAwal()`
  (Diagnosa Awal Pengkajian Dokter) — dikirim Condition teks provisional selama belum ada ICD-10, dilengkapi kode primer
  pertama (id tetap, pola RJ `conditionTeksId/Kode/Sidik`), dan masuk narasi Resume RI. Jangan menulis perulangan
  `['diagnosis']` sendiri di langkah baru.
- **Encounter awal** (2026-12-23, `SidikEncounterAwalTrait`, RJ/UGD): dokter, poli, jam datang, jam triase, jam masuk
  ruang dicatat sebagai NILAI di `encounterIsianAwal` saat in-progress terkirim. Berubah → kartu kuning; HANYA Kirim
  manual → GET + `EncounterTrait::koreksiAwalEncounter` (ganti per peran: participant/location/period.start/statusHistory)
  + PUT. Data lama tanpa catatan → patokan saja. Staging 23/12/2026: ganti dokter, poli, dan period.start DITERIMA
  (period.start TIDAK dibekukan).
- **DPJP RI** (2026-12-23, `Ri/SidikDpjpRiTrait`): `drId` RI = dokter PERUJUK, bukan DPJP. participant dibangun utuh dari
  Leveling Dokter (`pengkajianAwalPasienRawatInap.levelingDokter`): Utama → ATND (Utama pertama sejak awal rawat, ganti
  DPJP menutup ATND lama di tglEntry), RawatGabung → SPRF. Belum ada Utama → perujuk sementara. Sidik
  `encounterDpjpSidik`; berubah → kartu kuning, kirim manual (kiriman pertama Encounter langsung lengkap). Dokter tanpa
  IHS dilewati. Staging: 2 ATND (satu ber-end) + SPRF DITERIMA.
- **Item terkirim tanpa sidik** (dikirim sebelum fitur sidik, 2026-12-23): `LangkahKirim::samakanItemTanpaSidik()` —
  kiriman MANUAL (Kirim, Kirim Semua, Monitoring; `MesinKirim` memanggil `tandaiKirimManual`) PUT isi EMR sekarang ke id
  lama sekali lalu mencatat sidik; antrean otomatis & periksa kartu membiarkannya TANPA mencatat patokan. Dipakai
  `kirimPerItem`, `kirimSatuResourceBerSidik`, HeadToToe/RiwayatPenyakit RJ/UGD/RI, KedatanganUgd. Lab/Radiologi/Encounter
  awal-selesai/DPJP masih pola patokan lama. Kasus pemicu: triase UGD P3 terkirim lalu diubah P2.
  Periksa kartu menghitung `$jumlahItemTanpaSidik` (juga di `SidikDiagnosaTrait::laporPerubahanDiagnosa`) →
  `periksaPerubahan` = `tanpaSidik`, catatan abu "N item terkirim sebelum ada sidik — tekan Kirim…".
  **Celah B** (live UGD, 2026-12-23): kode lama (`21f18d441`) sempat mencatat sidik sebagai patokan TANPA PUT → kartu
  hijau padahal SATUSEHAT masih isi lama. Pulihkan: hapus kunci sidik itu (mis. `kedatanganSidik`) di JSON kunjungan,
  lalu Kirim manual; pastikan lewat GET / tombol Cek di SATUSEHAT (portal SSRME telat memperbarui tampilan).
- **Kirim Semua seragam RJ/UGD/RI** (2026-12-23): grid bernomor + baris penutup selebar layar di bawah (Finish
  Encounter → [RI: Selesaikan Episode lama] → Resume). Finish & Resume TIDAK ikut Kirim Semua di ketiga jalur.
- **EpisodeOfCare RI DIHENTIKAN** (2026-12-23): playbook RI menjadikan `Encounter.episodeOfCare` opsional; EoC untuk
  modul tematik jangka panjang (ANC/PNC/TB/HIV/registri, type Kemkes, siklus GET → PATCH). Dulu 1 rawat inap = 1 EoC
  type `hacc` (HL7 Home and Community Care) → episode active yang lupa ditutup menolak rawat inap berikutnya (10109).
  Kini: pemicu RI & Kirim Semua tak menaruh `episode`, `EpisodeRi::kirim` = dilewati, kartu tampil hanya bila
  `episodeOfCareId` lama ada; `episode-selesai` tetap untuk menutup episode lama (masih PUT; PATCH bila kena 403).
- **Encounter selesai** (2026-12-23, `SidikEncounterSelesaiTrait`, RJ/UGD/RI): sidik jam selesai (task 5/7, Jam
  Datang UGD tujuan, RI exitDate) + cara keluar → `encounterSelesaiSidik`. Berubah sesudah finished → GET, 
  `EncounterTrait::koreksiSelesaiEncounter` (period.end, entri statusHistory finished + akhir status sebelumnya,
  lokasi/classHistory yang berakhir di jam lama; TIDAK menambah entri) + dischargeDisposition → PUT. diagnosis tak disentuh.
- **Lab/Radiologi** kartu kuning (2026-12-23): mode periksa menghitung paket/order yang akan dikirim, dikoreksi
  (sidik/Dokter PJ) atau dibatalkan, lalu `continue` sebelum HTTP; indeks lama yang perlu dipulihkan → tak bisa dipastikan.
  Pemicu antrean: TTD Dokter → `condition` (dulu TaskId5, dipindah 2026-12-20 = sama dgn UGD); tambah ICD-10 di EMR
  Diagnosa → `condition` ditunda 180 dtk. TaskId5 tidak memicu SATUSEHAT apa pun.
- **Finish Encounter & SOAP TIDAK otomatis** (keputusan user 2026-12-19): pasien tanpa obat selesai di task 5, dengan obat
  di task 7 — cara memicunya masih dicari + cek lapangan. Sementara Finish & Resume Medis manual lewat kartu penutup
  modal, TIDAK ikut Kirim Semua (`URUTAN_KIRIM`). Jangan
  menambah pemicu antrean `encounter-selesai`/SOAP tanpa keputusan baru.
- Tiap hasil `MesinKirim::jalankan()` dicatat ke `RSTXN_SATUSEHAT_KIRIMS` (`StatusKirimSatuSehat`, 1 baris per
  jalur+kunjungan+langkah `nama()`, ditimpa; DDL `docs/ddl-satusehat-kirim.sql`). Tampil di Monitoring Pengiriman
  SATUSEHAT → tab Status Kirim. Gagal data TIDAK dicoba ulang dan TIDAK ada penyapu (keputusan user 2026-12-19) → kirim manual.

## 1b-2. Perbarui (sidik + PUT ke id lama) — keputusan user 2026-12-19

- `kirimPerItem(..., $simpanPeta, $sidikLama)`: `$sidikLama` ≠ null → tiap item disidik (`sidik()` = sha1 isi,
  kunci diurutkan). Item terkirim + sidik berubah → **PUT ke id lama** lewat `perbaruiLewat($id, fn)`; item
  terkirim tanpa sidik (data sebelum fitur) → lihat "Item terkirim tanpa sidik" di 1b (manual = PUT sekali; otomatis =
  dibiarkan tanpa patokan; aturan lama "catat patokan saja" DIHAPUS 2026-12-23). Item yang hilang
  dari EMR **dibiarkan** di SATUSEHAT (belum entered-in-error).
- Pengait di `SatuSehatTrait::makeRequest()`: properti `idPerbaruiSatuSehat` (sekali pakai) mengubah POST
  berikutnya menjadi PUT `/{Resource}/{id}` + `id` di body; resourceType ≠ endpoint → LogicException (bukan
  diam-diam POST ganda). Di luar model langkah properti ini selalu null → kartu UGD/RI tak berubah.
- Terpasang: tanda vital (`observationSidikPerKode`), nyeri-kesadaran, penilaian (`…SidikPerItem`),
  procedure (`procedureSidikPerKode`, juga baru pindah ke peta per item), head-to-toe (`headToToeSidik`).
  Belum: resep/dispense, lab/radiologi, langkah satu resource. Key sidik WAJIB masuk `keyMilik()`.
- **Item yang disidik = isian yang DIKIRIM ke builder** (patient, encounter, performer, tanggal, kode, nilai),
  BUKAN entri EMR mentah — field EMR yang tak dikirim (mis. `ketProcedure`, `rjNo`) tak boleh memicu PUT.

## 1b-2b. Cek di SATUSEHAT — baca saja (2026-12-24)

- Tombol **Cek di SATUSEHAT** di sebelah Kirim Semua (RJ/UGD/RI) → `pages::transaksi.satu-sehat.cek-satu-sehat`
  + `App\Services\SatuSehat\Cek\RiwayatKunjunganSatuSehat` (HANYA GET). Gunanya memastikan Kirim/Kirim Update sudah
  sampai; isi diambil saat tombol ditekan / ikon ⟳, bukan saat modal Kirim dibuka.
- Bingkai = pola Modul Dokumen (`x-modul-dokumen.header/kartu/footer`, panel kiri 18rem "Periode pemeriksaan",
  `x-toolbar-refresh-reset refreshAction=muatRiwayat resetAction=""` + slot ikon `</>` Detail teknis). Display pasien
  EMR sengaja TIDAK dipasang. Isi gaya Riwayat Lengkap SSRME: tanda vital per jam ukur label–nilai (sistolik+diastolik
  atau panel 85354-9 → "Tekanan Darah S/D mmHg"), alergi = badge, obat tab Peresepan/Penebusan (`x-tabs` pill),
  skor/survey di Keluhan, tanggal kelompok xs rata kanan di bawah. Detail teknis (jam, status, diperbarui, id) tersembunyi.
- **Pencarian di PROD (live 2026-12-24)**: `AllergyIntolerance?encounter=` dan `MedicationDispense?context=` → "Invalid
  query". Kini dicari per pasien (`AllergyIntolerance?patient=`, `MedicationDispense?patient=` lalu `?subject=`) lalu
  disaring ke `encounter.reference` / `context.reference`. `?encounter=` jalan untuk Observation, Condition, Procedure,
  MedicationRequest, ServiceRequest, DiagnosticReport, Composition, ClinicalImpression, CarePlan, QuestionnaireResponse,
  NutritionOrder (tidak ditolak di live). Pencarian yang ditolak tampil per resource di kotak kuning, bagian lain tetap.
- `meta.versionId` SATUSEHAT berupa string panjang (bukan angka) → tak ditampilkan. `Encounter.location` sering tanpa
  `display` → nama dari `rsmst_polis.poli_uuid` / `rsmst_rooms.room_uuid`.
- Terbuka: Kirim Update kedatangan UGD (kasus triase P3→P2) melapor "2 diperbarui, 3 total" — belum dicek kenapa bukan 3.

## 1b-3. Prasyarat belum terkirim ≠ gagal data (PROD 2026-12-19, RJ 720276)

- Langkah yang butuh langkah lain lebih dulu (Encounter; Resep untuk dispense) WAJIB melempar
  `Kirim\PrasyaratBelumTerkirim` (turunan DomainException; `::encounter()`), BUKAN `\DomainException` biasa.
- Manual/Kirim Semua: tetap gagal data. Antrean: `HasilKirim->prasyaratBelum` → job `release()` dengan jeda
  backoff (status MENUNGGU, tidak masuk Failed Horizon); jatah habis → gagal data.
- Sebab: urutan antar-job hanya dijaga jeda waktu; saat antrean menumpuk (Horizon baru hidup) semua job jatuh
  tempo bersamaan dan dispense bisa jalan sebelum MR → dulu berhenti permanen.
- Kirim Semua RJ berhenti bila Encounter gagal (event `langkah-selesai` membawa `berhasil`).

## 1c. Pemicu otomatis RJ (antrean Redis) — `AntreanSatuSehat`

| Pemicu (kejadian) | Titik | Langkah |
|---|---|---|
| TaskId4 | `task-id-poli-actions` → `jadwalkanKirimRj` | encounter |
| Diagnosa ICD-10 ditambah (+180 dtk) | `rm-diagnosa-rj-actions` | condition |
| `ttd-dokter` | `rm-perencanaan-rj-actions` `stempelDrPemeriksa()` (TTD biasa + perwakilan) | condition + EMR poli + resep + allergy bila tak butuh Coding ("Tidak" = 716186003, atau alergen sudah ada) |
| `simpan-coding` | `coding-anamnesa-rj` `save()` (anak — induk hanya kirim event) | keluhan, riwayat, alergi |
| `order-lab` | Kirim Order Lab di EMR RJ/UGD/RI + Tambah Order di menu Lab → `jadwalkanOrderLab()` | lab (P/C = ServiceRequest saja) |
| `hasil-lab` | `daftar-laborat-actions` TTD-E (H), RJ/UGD/RI | lab (Specimen, Observation, DiagnosticReport) |
| — (tidak ada) | Batal Pendaftaran lab (F), Batalkan Order radiologi | TIDAK menaruh apa pun; toast bila sudah tercatat terkirim, dicabut lewat Kirim manual |
| `order-radiologi` | Kirim Order di EMR RJ/UGD/RI + Tambah Order di layar radiologi → `jadwalkanOrderRadiologi()` | radiologi (belum TTD-E = ServiceRequest + ACSN saja) |
| `bacaan-radiologi` | `upload-radiologi-bacaan-actions` generate/upload, hanya sumber RJ | radiologi (Observation, DiagnosticReport) |
| `telaah-resep` | `antrian-apotek-rj-actions` `ttdTelaahResep()` | telaah-resep |
| `obat-diserahkan` | `task-id-apotek-actions` TaskId7 baru | resep (pengaman) → dispense +30 dtk |

**Lab dua tahap** (2026-12-30, `LabRj`/`LabUgd`/`LabRi`): SR dari tahap order ditandai `labKirim.{paket}.menungguHasil` =
Observation pasti belum pernah dibuat, jadi saat H tidak perlu pencarian based-on. Penanda dicabut & disimpan SEBELUM
Observation pertama; paket ber-SR tanpa penanda dan tanpa daftar Observation tetap dicari dulu lewat based-on. P/C yang
sudah ber-SR (termasuk Buka Kunci) tidak mengirim apa pun dan sidiknya tidak disentuh. performer SR = dokter aktif pertama
Poli Lab (Dokter PJ baru dipilih saat TTD-E), tidak dikoreksi. SR berkode panel generik 26436-6, jadi item yang ditambah/
dihapus sesudah order tidak mengubah SR. Badge daftar RJ/UGD hijau hanya bila DiagnosticReport ada.

**Batal & koreksi lab/radiologi HANYA kirim manual** (keputusan user 2026-12-30, RJ/UGD/RI, pola diagnosa): antrean
(`!$konteks->kirimManual`) tidak pernah mencabut (paket F / order terhapus) dan tidak pernah PUT 'corrected', juga saat
jalan untuk paket lain di kunjungan yang sama. Yang ditemukan hanya dihitung → `sudahTerkirim(… "menunggu Kirim manual")`,
sidik lama TIDAK disentuh supaya kartu tetap kuning. Paket lab terputus (laporan belum ada) yang hasilnya berubah / itemnya
hilang sesudah sebagian Observation terkirim juga menunggu manual. Tetap otomatis: SR saat order, hasil pertama saat
TTD-E, melengkapi yang terputus. Kartu yang baru punya SR lalu batal tampil kuning "Perlu dibatalkan" lewat `keadaan()`.

Daftar langkah per pemicu = `AntreanSatuSehat::PEMICU_RJ` (satu-satunya tempat). `jadwalkanPemicuRj()`: Encounter
pengaman didahulukan bila `encounterId` kosong, langkah lain +30 dtk; procedure/clinical-impression/resep hanya
bila datanya ada. Pemicu TIDAK memeriksa "sudah terkirim" — worker yang memeriksa. Finish & Resume TIDAK di sini.

**UGD** (2026-12-20): `PEMICU_UGD` + `jadwalkanPemicuUgd()` / `jadwalkanKirimUgd()`, job `KirimSatuSehatUgd`. Titik:
`rm-screening-ugd-actions` TTD (`ttd-screening` → kedatangan; encounter pengaman — UGD tak punya TaskId4),
`rm-perencanaan-ugd-actions` `stempelDrPemeriksa` (`ttd-dokter`, termasuk condition & pemberian-obat karena UGD tak punya
TaskId5 dan Obat & Cairan tak punya momen final), `rm-diagnosa-ugd-actions` (condition +180), `coding-anamnesa-ugd`,
lab/rad penunjang cabang `UGD` eksplisit (juga pembatalan), `antrian-apotek-ugd` telaah, `task-id-apotek` UGD TaskId7,
modul-dokumen laporan-operasi-ugd / permintaan-rawat-inap-ugd. Finish & Resume UGD manual / Kirim Semua modal.

**Hasil "tidak mengirim apa-apa" WAJIB dibedakan** (Monitoring membacanya): `HasilKirim::sudahTerkirim()` = semua isi
sudah terkirim sebelumnya (baris BERHASIL tidak ditimpa); `HasilKirim::dilewati()` = data opsional kosong / belum di-coding
→ status DILEWATI (abu-abu, bukan hijau). `HasilKirim::info()` hanya untuk yang memang terkirim sebagian (mis. Encounter
status datang, Condition teks menunggu ICD-10).

## 2. Pakai helper bersama, jangan menyalin logika

| Helper | Untuk |
|---|---|
| `App\Support\EresepJson` | bentuk e-resep RJ/UGD (datar) vs RI (berlembar) → `lembar()`, `jumlahRacikan()` |
| `App\Support\Terminologi\E01MedicationKfa` | obat non-racikan + kode KFA dari `immst_products.product_id_satusehat` |
| `App\Support\Terminologi\E02MedicationCompoundKfa` | grup racikan → `ingredient[]` KFA; `grupList()`, `ringkas()`, `fhirIngredient()` |
| `App\Support\Terminologi\E03MedicationRequestItem` | peta obat → MedicationRequest untuk `authorizingPrescription` dispense |
| `App\Support\Terminologi\C10AllergyIntoleranceSnomed` | kode "tidak ada alergi" + `kategoriFhir()` |

Logika KFA yang disalin ke dua tempat itulah yang dulu bikin RJ/UGD berbeda diam-diam dari RI.

## 3. Jebakan validator Kemkes (semuanya pernah menolak sungguhan)

- **Elemen objek (0..1) jangan dikirim `[]`** → `invalid value (expected a DispenseRequest object): []`.
  Field opsional hanya disertakan bila ada isinya.
- **`quantity.system`**: `…/CodeSystem/kfa-satuan` DITOLAK (RuleNumber 10050). Pakai
  `http://terminology.hl7.org/CodeSystem/v3-orderableDrugForm` kode `TAB`.
- **`AllergyIntolerance.category` WAJIB** (10075), termasuk untuk "tidak ada alergi".
  `type`/`criticality` boleh dihilangkan di situ, `category` tidak.
- **`Encounter.statusHistory`**: tiap entri wajib `start` DAN `end` (10122). Entri bawaan
  `createNewEncounter()`/`startRoomEncounter()` hanya punya `start` →
  `EncounterTrait::siapkanFinishEncounter()` yang merapikan.
- **`Encounter.diagnosis` wajib saat finish** (10457) → dari `conditionIds`, `use` = `DD`;
  keluhan utama (`chiefComplaintId`) ikut sebagai `use` = `CC` (Playbook bab 3/27).
  Tolak lebih dulu bila diagnosa belum dikirim, jangan kirim lalu gagal.
- **`valueQuantity.code` UCUM peka huruf** (10012): `MG/DL` ditolak, `mg/dL` diterima; validator juga menolak
  `1`, `mL/L`, `/mm3`, `10*3/mm3` → pakai `App\Support\Terminologi\D02ObservationSatuanLab::kodeUcum()` (diuji staging 2026-12-20).
- **`Observation.issued` WAJIB** (10296, mulai ditegakkan 2026-10-29). `createObservation()` mengisinya
  dari `issued` bila dikirim (lab/radiologi), selain itu = `effectiveDateTime`.
- **Ditolak PROD 2026-12-20** (sudah dibetulkan): EpisodeOfCare identifier wajib `episode-of-care/{org}`
  (bukan `episodeofcare`, 10458) · contained Medication di MedicationAdministration wajib `identifier`
  `medication/{org}` (10380) · `ServiceRequest.occurrenceDateTime` wajib tanggal+jam, `Y-m-d` saja ditolak (10360) ·
  jawaban LOINC Morse `LA13038-7/39-5/40-3` tak dikenal (10297) → kategori lewat `interpretation` clinical-term OI000026–28.
- **Ditolak PROD 2026-12-21**: rute obat MedicationAdministration ber-SNOMED (10767) → ATC `http://www.whocc.no/atc`
  (`C07ObservationLanjutanRi::rute()`, diterima PROD: RI 64602) · `dosage.dose` ber-`{ampul}` / tanpa system (10852) → dosage dibuang, teks jadi `note`; tablet = v3-orderableDrugForm `TAB`; IU = `[IU]`, bukan `[iU]` · `onsetPeriod.start` tanpa jam (10841) → tanggal+jam ·
  LOINC lebih baru dari edisi SATUSEHAT / tak ada (10010, mis. 107117-4, 37854-8) → cek dulu di LOINC 2.77.
- **Racikan**: campurannya tak punya KFA → `Medication.code` cukup `code.text`,
  `medicationType` = `SD`/Compound, kode KFA ada di `ingredient[]`.

## 4. Uji payload TANPA mengirim

Timpa `makeRequest()` di anonymous class yang me-`use` trait-nya:

```php
$dryRun = new class {
    use MedicationRequestTrait;
    public array $payloadList = [];
    public function makeRequest($method, $url, $payload = []) { $this->payloadList[] = $payload; return ['id' => 'dry']; }
};
$dryRun->createMedicationRequest([...]);
```

Jauh lebih cepat daripada trial-and-error ke API — dan **wajib**, karena `.env` menunjuk
**produksi** (`api-satusehat.kemkes.go.id`, tanpa `-stg`).

## 5. Yang tak terkirim WAJIB dilaporkan

Item tanpa kode (KFA/ICD/LOINC) boleh dilewati, **tidak boleh hilang diam-diam**: kartu
menampilkan hitungannya sebelum kirim, toast menyebutkannya sesudah kirim, dan untuk
racikan disebut **nama bahan** yang menghalangi supaya bisa langsung dilengkapi di master.

## 6. Waktu "selesai" beda tiap modul

`Encounter.period.end` = jam layanan berakhir, bukan `now()`:
RJ: **ada e-resep (`EresepJson::adaObat`) → `taskId7` saja, tanpa e-resep → `taskId5`** (keputusan user 2026-12-19; cadangan hanya jam datang UGD bila transfer). Finish RJ = manual: kartu per pasien atau tombol **Finish Harian** di tab Capaian (RJ, mode Harian → antrean `encounter-selesai`); UGD `taskId7` → `perencanaan.pengkajianMedis.selesaiPemeriksaan`
(task5 tak pernah dipakai UGD); RI `exitDate`. Lihat skill `bpjs-antrean-task-id`.

Status antara RJ (`arrived → in-progress`): arrived = `rjDate`; in-progress = `taskIdPelayanan.taskId4`
(dijepit ≥ rjDate). TaskId4 kosong → kartu hanya mengirim arrived (tombol jadi "Kirim Masuk Ruang");
Finish melengkapi in-progress dengan cadangan rjDate + toast peringatan. Status pengunjung baru/lama:
`App\Support\Terminologi\B01EncounterNovelty::rawatJalan()` dari JSON (`passStatus`, `kunjunganId`, `postInap`),
tersimpan di `satusehat.statusPasienBaruLama` (key lama `kebaruan` dibaca cadangan), dipasang `EncounterTrait::pasangStatusPasienBaruLama()` saat create & finish.
`buildBaseEncounterPayload()` kini MELEMPAR bila `encounterId` kosong (cadangan uniqid() dibuang).

Status antara UGD (`arrived → triaged → in-progress`): triaged = `screening.tanggalPelayanan`
(TTD Screening) → cadangan `anamnesa.pengkajianPerawatan.jamDatang`, hanya bila tingkat triase ada
(`C06ObservationKedatanganIgd::tingkatTriase`); in-progress = `perencanaan.pengkajianMedis.waktuPemeriksaan`.
Dijepit `waktuTerakhir()` agar tak mendahului status sebelumnya. Flag `satusehat.encounterTriaged`.

Kelas layanan: `EncounterTrait::pasangKelasLayanan()` → extension `https://fhir.kemkes.go.id/r4/StructureDefinition/ServiceClass`
(sub `value` + `upgradeClassIndicator`) di tiap `Encounter.location`. WAJIB di IGD (dipasang: `reguler`/`kelas-tetap`,
saat create & dilengkapi saat finish), opsional di RJ/RI. `startRoomEncounter()` tak lagi menambah lokasi yang sama.

Tautan IGD→RI: `RujukanRawatInapTrait::rujukanRawatInapDariUgd()` — cek `rstxn_ribiayaselamadugds`
(`ugd_no_rsri` = RI); ada → cari/buat ServiceRequest `3457005`/`737481003` di Encounter UGD (id disimpan di
JSON UGD `satusehat.rujukanRawatInapId`, dipakai ulang) → Encounter RI `basedOn`. Tak ada baris = Encounter
biasa. Encounter RI lama ditautkan saat finish. Host wajib `EmrUGDTrait`.
SR rawat inap internal dari sisi UGD/RJ (RTL MRS, tautan transfer kasir, pencabutan `revoked`) sempat dibuat
2026-12-20 (commit 9922af56a/29186ec15) lalu DICABUT atas keputusan user — dikerjakan ulang nanti dengan pencabutan
hanya di Finish Encounter (Batal Transfer kasir = administratif, tidak boleh memicu SATUSEHAT). Staging menerima
PUT status `revoked` (200). Kode lama bisa diambil dari 29186ec15 (`Kirim\RawatInapInternalTrait`).
Tautan RJ→UGD (pola sama — TUJUAN mengecek asal): kartu Encounter UGD `RujukanIgdTrait::rujukanIgdDariRj()` cek
`rstxn_ugdbiayaselamadirjs` (`rj_no_rsugd` = UGD) → SR `3457005`/`306104004` di Encounter RJ (`satusehat.rujukanIgdId`
di JSON RJ) → Encounter UGD `basedOn`; host wajib `EmrRJTrait`. Penutupan RJ: kartu Encounter RJ `transferKeUgd()` cek `rstxn_ugdbiayaselamadirjs` → cara keluar
`B02EncounterDischargeDisposition::pindahKeIgd()` (`oth`, mengalahkan Tindak Lanjut) dan jam selesai cadangan = `jamDatang`
Pengkajian Perawat UGD tujuan (sesudah task 7 → task 5).

## 6a-bis. Batal kunjungan = Task 99 (RJ & UGD)

Task 99 (`TaskIdAntrean::waktuTask99`) → `MesinKirim` menahan semua langkah kecuali `encounter`; langkah Encounter
membatalkan Encounter terkirim lewat `EncounterTrait::batalkanEncounterTerkirim` (GET → tutup statusHistory → PUT
cancelled), tercatat `satusehat.encounterDibatalkan`. Status F kasir (bisa F → A) BUKAN patokan.

## 6a-ter. Asuhan keperawatan & rencana rawat (RJ & UGD, 2026-12-20)

SDKI/SIKI/SLKI tak punya kode SATUSEHAT → dikirim TEKS (staging menerima). `asuhan-keperawatan` (kelas dasar
`Kirim\LangkahAsuhanKeperawatan`): per entri askep Goal (luaran SLKI, kategori goal-category `nursing`) + CarePlan
(SDKI + SIKI + implementasi, merujuk Goal); pemicu = `afterSave()` modul askep (tambah/hapus entri & implementasi).
`rencana-rawat` (`Kirim\LangkahRencanaRawat`): CarePlan dari `perencanaan.terapi.terapi`, pemicu TTD dokter.
Kategori CarePlan: UGD `http://terminology.kemkes.go.id` TK000068 (wajib), RJ SNOMED 736271009.
Edukasi RJ, UGD & RI (`Kirim\LangkahEdukasi`): satu Procedure per TUJUAN, kunci `{id entri}|{tujuan}`; koreksi & pencabutan hanya Kirim manual (pola laborat), dipilih lagi = PUT
ke id di `edukasiDibatalkan` (jangan POST ulang: rawan 20002). Diagnosa SDKI
TIDAK dikirim sebagai Condition. CPPT tidak ada di playbook (kiriman CPPT RI = rancangan SIRUS sendiri).

## 6a-quater. Persalinan INC (UGD, 2026-12-20)

Langkah `persalinan` (`Ugd\PersalinanUgd`): DATA IBU saja (G-P-A, usia kehamilan dari HPHT `d/m/Y` — JANGAN
Carbon::parse, terbaca bulan/hari —, jam persalinan, cara persalinan, penolong OC000013, kala I/III/IV) dari Laporan
Persalinan BER-TTD + Pengkajian Awal Obstetri; pemicu TTD Laporan Persalinan. Data bayi butuh Patient bayi (belum).

Langkah `bayi-baru-lahir` (`Ugd\BayiBaruLahirUgd`): di kunjungan UGD BAYI sendiri (bayi = pasien sendiri, IHS via
nik-ibu `IhsPasienSatuSehat`), sumber Pengkajian Awal Bayi ber-TTD: APGAR 1/5/10 (jumlah 5 komponen, semua harus terisi),
BB 8339-4 + interpretation SNOMED Lampiran 3 (clinical-term DITOLAK 10398), PB 89269-5, LK 9843-4, LD 8279-2.

Langkah `smpk` (`Ugd\SmpkUgd`, 2026-12-20): Surat Kematian UGD dikembangkan jadi format SMPK (pilihan di
`App\Support\Options\SmpkOptions`; key lama `sebabKematian` = baris a). Hanya `isFinal`; Observation per variabel
+ Composition 64297-5 (contained Location LT000002, attester official = Org, identifier = nomorSurat); pemicu TTD dokter.
Staging: playbook Tabel 8 `condition-category` DITOLAK (10009) untuk Observation → pakai observation-category `exam`.
Observation isi identik ditolak duplikat (20002) walau yang lama entered-in-error.

**RI (2026-12-20):** SELURUH RI model langkah (33 langkah `DaftarLangkahKirim::RI`, `Ri\SumberDataRi`, job
`KirimSatuSehatRi`, `AntreanSatuSehat::jadwalkanKirimRi`); folder `ri/satu-sehat/` DIHAPUS, modal RI & Coding RI
pakai `kartu-kirim` jalur RI. Encounter: `Ri\EncounterRi` dkk (
pindah kamar = kartu Encounter "Kirim Pindah Kamar", kamar tercatat di `encounterRooms`, dipulihkan dari location
saat Encounter ditemukan lewat identifier `RI-{riHdrNo}`); key `satusehat` sama dengan kartu lama
(data terkirim lama tetap dikenali, tak dikirim ulang). Resume Medis RI membaca key daftar LAMA (`conditionIds`,
`procedureIds`, `observationIds`, `tandaVitalLanjutanIds` …) — langkah lain wajib tetap menulisnya. Pemicu antrean RI = `PEMICU_RI` +
`jadwalkanPemicuRi()` (TTD Pengkajian Awal/Dokter, Coding, order lab, lab H, bacaan rad, TaskId7 per lembar, Kasir Pulang = sapuan; pengaman
Encounter + Episode) dan `jadwalkanKirimRi()` langsung (CPPT, observasi, penilaian, edukasi, ICD-10/9 — hanya bila Encounter RI ada);
Finish Encounter/Episode & Resume RI manual. Jam TaskId6/7 RI dibaca `EresepJson::lembar()` dari `apotekHdr[slsNo]`. Lab RI belum UCUM/validator, rad RI belum saring TTD-E. Logika bersama di kelas dasar `Kirim\LangkahPersalinan|LangkahBayiBaruLahir|LangkahSmpk`;
subkelas per jalur hanya akhiran key JSON (`UGD`/`RI`) + IHS dokter (RI = DPJP). Surat Kematian RI: nomor &
TANGGAL milik Perencanaan (`tindakLanjut.noSuratMeninggal/tglMeninggal`, hanya tanggal) → jam di `suratKematianRI.jamMeninggal`
(wajib). Isian SMPK UGD+RI = komponen `x-modul-dokumen.isian-smpk` + `SmpkOptions::aturanValidasi/isianKosong/...`.
`kartu-kirim` mengirim refresh RI dengan parameter `riHdrNo`, RJ/UGD `rjNo`.

## 6b. PPA sisi perawat = Perawat Penerima (RJ & UGD)

Resource sisi perawat (kedatangan, keluhan utama, alergi, nyeri/kesadaran, penilaian, status psikologis, riwayat
penyakit/pengobatan, TTV awal) memakai IHS **Perawat Penerima** (`anamnesa.pengkajianPerawatan.perawatPenerimaCode`
via `IhsPetugas`), cadangan dokter — `SumberDataRj::ihsPerawatAtauDokter` / `SumberDataUgd::ihsPerawatPenerimaAtauDokter`.
Observasi Lanjutan UGD per entri: `pemeriksaCode` entri → dokter. Entri terkirim yang dihapus → entered-in-error.

## 6a. Zona waktu: UTC dikonversi terpusat

`makeRequest()` (non-GET) melewatkan payload ke `SatuSehatTrait::waktuKeUtc()`: setiap string
dateTime ISO berzona → `+00:00` (aturan main #1). Sender tetap boleh `toIso8601String()` lokal —
JANGAN konversi sendiri per sender. Payload wajib array (bukan `stdClass`) supaya tertelusuri.
Uji kering yang menimpa `makeRequest()` (§4) melihat payload SEBELUM konversi.

## 7. Tanggal = data, JANGAN `now()` (keputusan user 2026-10-28)

Kosong → batal / lewati entri **+ toast**, bukan jam sekarang ("nanti malah nggak relevan").
Cadangan hanya ke tanggal lain yang tercatat (resepDate, tgl kunjungan/masuk). Trait SATUSEHAT
kini **melempar** bila field tanggal tak dikirim (`?? throw`), dan `parseDate()` tiap kartu melempar
bila kosong/tak terbaca — sender baru wajib mengirim SEMUA field tanggal (termasuk
`ClinicalImpression.date`). Penyerahan obat RI: task 6/7 per lembar (`E01MedicationKfa` membawa
`taskIdPelayanan`). Tabel lengkap: `docs/satusehat-api.md` §11.4b. Uji kering seluruh kartu:
Http::fake + transaksi rollback, cek tak ada tanggal = hari ini.
