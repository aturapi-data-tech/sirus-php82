# Rujukan Berbasis Kompetensi (SRBK) — Catatan Lapangan & Aturan Implementasi

Rangkuman grup WA "SATUSEHAT Rujukan X PCare X VClaim" (10 Apr – **22 Sep 2026**, 15.852 baris)
+ sample payload/response di folder export chat (`~/Downloads/Chat WhatsApp dengan SATUSEHAT Rujukan X PCare X VClaim/`).
Temuan 26/08–22/09 dan aturan validasi baru 22/09 dirangkum di **§10**.

**Acuan spesifikasi: Playbook SATUSEHAT versi 6.1 (21 Agustus 2026)** — lihat §7 untuk apa
yang berubah dari v6.0 dan bagian mana yang sudah/belum kita ikuti.

Narasumber kunci: Septian & Hantoro (BPJS), Bofandra & Tricha (SATUSEHAT Rujukan), Panggih DK & Haidar (Kemkes).

---

## 1. Arsitektur final (keputusan resmi)

| Jalur | Mekanisme | Catatan |
|---|---|---|
| **Rawat Jalan (RJ)** | `vclaim-sisrute-rest` (BPJS) | **BPJS yang meneruskan** ServiceRequest+CarePlan ke SATUSEHAT (19/06). RS TIDAK kirim bundle FHIR sendiri. |
| **Rawat Inap & IGD** | **Langsung SATUSEHAT FHIR** (Task/CarePlan/ServiceRequest) | TIDAK perlu bikin rujukan VClaim lagi (24/06 Bofandra, 27/07 Tricha). Postman **"30. Use Case - Rujukan Pasien V30062026"**. |
| Rujukan khusus (HD, thalasemia, hemofilia, HIV) | Alur lama | Bukan SRBK. |
| Alih rawat RJ→IGD/ranap (BPJS) | `kdStatusPulang: "4"` + `rujukLanjut.khusus` | BUKAN `kodeSubSpesialis: "IGD"` (ditolak "tidak valid"). |
| Appointment | **JANGAN dikirim dulu** | Masuk use case antrian online, dibahas terpisah (23/06). |

- Piloting 4 wilayah: Kota Bandung, Kota Makassar, **Kab. Tulungagung (kita)**, Kab. Muara Enim.
- Base URL dev FKRTL: `https://apijkn-dev.bpjs-kesehatan.go.id/vclaim-sisrute-rest/api/v1.0` (sejak ±07/10/26; base lama tanpa `/api/v1.0` kini berbalas 404 `{"metadata":{"message":"Not Found","code":404}}`). Staging FHIR: `https://api-satusehat-stg.dto.kemkes.go.id/fhir-r4/v1/`.
- Auth/signature/decrypt **sama persis VClaim eksisting** (X-cons-id, X-signature HMAC, X-timestamp, user_key). Tapi **cons-id harus didaftarkan TERPISAH untuk service SISRUTE** — cons-id yang jalan di vclaim biasa tetap ditolak (`Unauthorized! You are not registered for this service!`).
- Kredensial SATUSEHAT staging untuk rujukan = **client_id/secret KHUSUS dari tim SATUSEHAT Rujukan** (japri: email login platform + org-id production) — BUKAN yang tampil di dashboard platform.
- Jebakan env dev: server **dvlp** BPJS gagal jika header `Content-Type` dikirim; production justru wajib pakai.

## 2. Alur RJ via vclaim-sisrute-rest

`GetKriteriaRujukan` → `GetFaskesRujukan` → `Rujukan/Insert` (+ `Rujukan/Delete` method **DELETE**, `Rujukan/GetSpesialistik` untuk master spesialis).

### 2.1 GetKriteriaRujukan (POST — GET ditolak "405 Method Not Allowed", terkonfirmasi live 11/08/26)
Body JSON: `kodeDiagnosa` + `kodeFaskesSatuSehat` (+ `encounter.reference` bila sudah ada). Response berisi:
- `kriteriaRujukan[]`: `{linkId, text, type: boolean|text}` — **linkId DINAMIS per ICD-10** (contoh I10: Terapi=49873, Tindakan Medis=24964, Upaya Diagnosis=55; bisa juga gabungan koma "51947,69587"). **JANGAN hardcode** — selalu ambil fresh untuk diagnosa yang sama.
- `JejaringWilayah`: group Provinsi/Kabupaten dengan `answerOption[].valueCoding` (system `sys-ids.kemkes.go.id/administrative-area`) — daftar lengkap (34 prov / 508 kab), tapi UI TIDAK memakainya sebagai sumber dropdown: wilayah dipilih lewat LOV `rsmst_kabupatens` (kode BPS sama), bawaan 35/3504, seragam dengan panel FHIR.

### 2.2 GetFaskesRujukan (POST)
- Body: `kodeFaskesSatuSehat`, `kodeSubSpesialis`/`kodeSpesialis`, `kodeSarana`, `kodeDiagnosa`, `estimasiRujuk` (**dd-mm-yyyy**!), `kriteriaRujukan.item[]`, `codeJejaringWilayah`, `encounter.reference` (`Encounter/<uuid>`).
- **Validasi ketat sejak 02–03/07: isi TEPAT SATU kriteria** (dulu boleh >1). Teks wajib persis `Terapi` / `Tindakan Medis` / `Upaya Diagnosis`. Tindakan Medis = `valueString` kode **ICD-9-CM valid & sesuai diagnosa** — pilihan ICD-9 menentukan kandidat (match kompetensi RS); tampilkan kompetensi di UI.
- Response kandidat: extension `providerAtribute` per faskes → `distance` (km), `estimated-time` (menit), `strata`, **`bpjs-code` (bisa string `"null"` = non-BPJS, jangan dipakai untuk rujukan BPJS)**, `kemkes-code` (**bukan** Org ID — isinya kode Kemkes 7 digit, mis. `3504056`; Org ID diambil dari `valueReference`); plus **`bed-availability` BERULANG per jenis ruang, bersarang satu lapis lebih dalam**: `category` (Non Intensif/Intensif/isolasi), `name` (VVIP/VIP/Kelas I–III/ICU/NICU/PICU/HCU/Isolasi…, masih kelas lama — **tak ada ruang berlabel KRIS** di log staging 30 hari s.d. 10/11/26), `total`, `occupied`, `available` (valueInteger). Hanya sebagian kandidat membawanya (19 dari 209 output). Parser lama membacanya sebagai nilai tunggal sehingga selalu kosong; kini → `tempatTidur[]` dan tampil di tabel kandidat (tersedia/total).
- Response **SISRUTE `GetFaskesRujukan`** (jalur RJ/BPJS) membawa **`jadwal`** (teks, mis. `"Selasa: 09:00-10:50; 16:00-18:00"`) = jadwal praktik poli tujuan pada tanggal rencana. **`jadwal: null` = poli tak praktik hari itu** (`kapasitas`/`jmlRujuk` ikut null) padahal RS-nya tetap jadi kandidat → ditandai "Jadwal kosong dd/mm/yyyy" di tabel (tanggal = tanggal rencana saat pencarian, disimpan per kandidat sebagai `tglJadwal`). `kapasitas` tampil sesudah jadwal sebagai "kapasitas 55, terpakai 0" (tafsiran: kuota poli di tanggal itu untuk semua sesi; belum dikonfirmasi BPJS). Sampel 11/08 kebetulan semua null sehingga sempat dicatat "tak ada field jadwal" — keliru. Response **tanpa `output`/kandidat = memang tidak ada kandidat** (bukan selalu error).

### 2.3 Rujukan/Insert (POST)
- Wrapper `request.t_rujukan{...}` + node `satuSehatRujukan{...}` (lihat sample `insert_rujukan.json` di folder chat).
- **`ppkDirujuk` (BPJS) dan `kdppkSatuSehatTujuanRujukan` (SATUSEHAT) WAJIB RS yang sama** — ambil pasangan `bpjs-code`+`kemkes-code` dari kandidat. Mismatch → 400 `Satu Sehat Tujuan Rujukan tidak sesuai dengan PPK Dirujuk`.
- **Insert TIDAK memvalidasi tujuan ∈ hasil kandidat** — SIMRS wajib membatasi sendiri pilihan tujuan ke list kandidat.
- Tanggal `tglRujukan`/`tglRencanaKunjungan`: **yyyy-mm-dd** (beda dengan estimasiRujuk!). Estimasi boleh hari ini.
- **Sukses = ada identifier `http://sys-ids.kemkes.go.id/referral-number-satusehat`** di ServiceRequest response (plus `referral-number-pcare`/BPJS = no rujukan BPJS). Tidak ada identifier itu = GAGAL walau resource terbentuk. **Nomor wajib tersimpan di DB** (tampil di UI opsional — syarat UAT).
- 1 CarePlan = 1 ServiceRequest = 1 nomor rujukan. Jangan tembak beberapa RS; penerima punya 15 menit sebelum sistem menyarankan pindah kandidat.

### 2.3b Rujukan/Delete (DELETE) — WAJIB bawa `satuSehatRujukan`

Contoh resmi BPJS (documenter *INTEGRASI SATU SEHAT RUJUKAN* dan koleksi Postman *Sisrute*
dari Kepwil Jatim, diterima 27/08/26) **selalu** menyertakan blok `satuSehatRujukan` pada
body Delete — bukan hanya `noRujukan` + `user`:

```json
{"request":{"t_rujukan":{
  "noRujukan":"1001R0120326B000017","user":"string",
  "satuSehatRujukan":{
    "kodeFaskesSatuSehat":"100010939","idPasienSatuSehat":"P20395452616",
    "kdppkSatuSehatTujuanRujukan":"100025548","kdDokterSatuSehat":"10009880728",
    "encounter":{"reference":"897d7713-…"},
    "patientInstruction":"…","keteranganRujukan":"…"}}}}
```

Alasannya masuk akal: Delete membatalkan DUA sisi. Tanpa blok itu BPJS tak punya bahan
untuk membatalkan sisi SATUSEHAT-nya — rujukan BPJS terhapus, ServiceRequest-nya tertinggal
hidup. `encounter.reference` di sini **UUID polos**, sama seperti Insert (§2.4).
Nilai-nilainya dipungut dari hasil kirim yang TERSIMPAN, bukan dirakit ulang dari form —
form bisa sudah berubah sejak rujukan dikirim. Sudah diterapkan:
`SisruteTrait::sisrute_delete_rujukan($noRujukan, $user, $satuSehatRujukan)`.

### 2.3c Header: TIDAK ada `X-Authorization` di keempat endpoint FKRTL

Documenter resmi memakai **`X-Cons-ID` + `X-Timestamp` + `X-Signature` + `user_key`** saja —
persis yang dikirim `SisruteTrait::signature()`. Berkas koleksi Postman yang beredar sempat
menambahkan `X-Authorization: Basic {{AUTH}}` pada GetFaskesRujukan/Insert/Delete; itu
kebiasaan service VClaim lain (antrean/apotek), bukan syarat SISRUTE. Bukti pendukung:
`GetKriteriaRujukan` kita sudah menembus gateway (balas 500 `Object reference`, bukan 401)
tanpa header itu. Kalau kelak Insert/Delete membalas 401/403, barulah `SISRUTE_AUTH_USER`/
`SISRUTE_AUTH_PASS` di `.env` (sudah disiapkan, masih dikomentari) diaktifkan.

### 2.3d Belum terkonfirmasi: `kodeSarana` & `estimasiRujuk` di GetFaskesRujukan

Kita mengirim keduanya (warisan Postman V30062026), tetapi **contoh resmi terbaru tidak
memuat keduanya** — yang ada hanya `tglRencanaKunjungan` (`yyyy-mm-dd`). Field berlebih
biasanya diabaikan gateway, jadi keduanya SENGAJA dibiarkan sampai ada jawaban: menghapus
field yang ternyata wajib jauh lebih mahal daripada mengirim field yang ternyata diabaikan.
Tanyakan ke BPJS saat UAT; kalau dipastikan tak dipakai, buang dari payload panel RJ.

### 2.4 Format field krusial
- **ICD-10 pilih kode paling rinci** (`A02.0`). Aturan lama "kode induk 3-karakter DITOLAK" TIDAK mutlak: 2026-09-11 rujukan dengan `N40` terbukti diterima SISRUTE, jadi LOV diagnosa di 6 panel rujukan dipasang `:blockHeader="false"` dan regex panel menerima `A02` maupun `A02.0` (dilepas SEMENTARA atas keputusan user). Kode induk yang punya anak (mis. `E11`) tetap bisa berbalas "tidak mengandung kriteria" → pilih kode anak; fallback `.9` boleh tapi jangan kebanyakan. (Awas: master kita punya 288 icdx kembar — lihat skill diagnosa-flow.)
- `kodeFaskesSatuSehat` = **kode numerik 9-digit production** (kita: `100027469`), bukan UUID, bukan org-id staging, dan harus konsisten dengan cons-id (faskes yang sama).
- Kode wilayah tanpa titik: `3504` bukan `35.04`.
- `authoredOn` dkk = string ISO, bukan objek.
- **`encounter.reference` beda bentuk antar endpoint — jangan "dirapikan" jadi seragam:**
  - `GetFaskesRujukan` → **dengan** prefix: `"Encounter/<uuid>"`
  - `Rujukan/Insert` (`satuSehatRujukan.encounter.reference`) → **UUID polos**, tanpa prefix

  Menulis prefix di Insert menghasilkan `error in parsing references Encounter/Encounter/<uuid>`
  — BPJS menambahkan prefiksnya sendiri. Terkonfirmasi dua kali: sample lapangan 09/07/26
  dan kasus grup 20/08/26 yang gagal berulang sampai prefiksnya dibuang.
- **Field `display` DILARANG memuat tag HTML** (teguran SATUSEHAT 20/08/26 atas kiriman
  `"display": "RS TK. IV 03.07.03 SARININGSIH<br><b>(0135R026)</b>"`). Kalau nama faskes
  dirakit untuk tampilan layar, rakit versi bersihnya untuk payload.

## 3. Alur Ranap/IGD (langsung SATUSEHAT FHIR) — modul berikutnya

1. Task `referral-pre-request` → Task `request-referral-candidate` — contained QuestionnaireResponse **Q100** (kriteria; IGD = 5 pertanyaan GAWAT DARURAT linkId 000001–000005, tanpa validasi ICD) + **Q101** (jejaring wilayah, `valueCoding` WAJIB — `valueString` menghasilkan 0 kandidat); input: primary-diagnosis ICD-10, management procedure SNOMED (IGD `385868005`, ranap `737481003`, RJ `737492002` — sesuai Postman V30062026), Kelompok Layanan (Playbook Lampiran 4).
   **Q100 ranap: linkId DAN teks item DINAMIS per ICD-10, sama seperti SISRUTE.** Sumbernya `contained` Questionnaire "Kriteria Rujukan" di balasan Task Pra Permintaan (K56.7: Terapi `67627`, Tindakan Medis `42718`, Upaya Diagnosis `17809`; teks "Terapi", bukan "Terapi/Pengobatan"). linkId contoh Postman `3216/3215/3214` hanya sah untuk I61.9. Salah linkId dibalas **HTTP 201 berisi OperationOutcome** (`linkId … tidak valid, linkId valid …: <n>`), bukan 4xx — sampai 23/09/26 panel mengira kandidat "belum keluar" dan tujuan ranap tak pernah memunculkan kandidat, sedangkan IGD (linkId tetap `000001–000005`) normal. Kini: `rujukanKriteriaRanapDariPraPermintaan()` + `rujukanOperationOutcomeGagal()`.
   **Sejak 23/09/26 (sore) Pra Permintaan jadi langkah tersendiri** — tombol *Ambil Kriteria dari SATUSEHAT* (`ambilKriteria()` di 3 panel FHIR) menampilkan Task ID Pra Permintaan dan merender pilihan kriteria DARI balasan server (ranap: radio sesuai item Questionnaire; IGD: pertanyaan grup `0` via `rujukanPertanyaanIgdDariPraPermintaan()`). Sebelum diambil, pilihan kriteria tidak tampil; *Cari Kandidat* tidak lagi mengulang Pra Permintaan. Kriteria terikat pasangan `jalur|diagnosa` (`kriteriaDimuatUntuk`) — ganti salah satunya mengosongkan kriteria. Alasan: layar mengikuti urutan Playbook, dan TC01–TC03 UAT Ranap/Darurat bisa dibuktikan dari layar, bukan hanya dari log.
2. GET Task → baca `output[]` kandidat (poll; status bisa lama `requested`).
3. Bundle **Task+CarePlan** `referral-approval` per kandidat terpilih — `Task.owner` = **Organization TUJUAN** (kunci agar RS tujuan melihat rujukan masuk), `basedOn` → CarePlan, `CarePlan.author` = Practitioner perujuk (mandatory). **JANGAN meng-echo extension `providerAtribute` kandidat ke Task yang dikirim** (validator menolak `km`/strata/bpjs-code).
4. RS tujuan: GET **Task by owner** (filter `code=referral-approval-request`; hanya accepted/rejected/completed yang tampil) → PATCH accept/reject; perujuk: Get Task by requester.
5. POST ServiceRequest → nomor rujukan di `identifier`.
6. **RS TUJUAN membuat kunjungan → `Encounter.basedOn` WAJIB menunjuk ServiceRequest rujukan**
   (aturan baru 19/08/26). Tanpa itu kunjungan yang kita buat tidak pernah tersambung ke
   rujukan yang kita terima. Sudah didukung `EncounterTrait::buildBaseEncounterPayload()`
   lewat parameter opsional `serviceRequestId`; ketiga pengirim Encounter (RJ/UGD/RI)
   membacanya dari `rujukanMasuk.serviceRequestId` di JSON kunjungan. Node `rujukanMasuk`
   ditulis saat pendaftaran dibuat dari daftar tunggu rujukan, dan `serviceRequestId`-nya
   dipungut sendiri tepat sebelum Encounter dibuat (§3.2) — nomor rujukan resminya memang
   baru diterbitkan perujuk SESUDAH kita setuju, jadi mustahil sudah ada sejak pendaftaran.
   **Jalur UGD saja untuk sekarang**; RJ & RI menunggu pendaftaran rujukannya dibangun.
- **`Task.identifier.value` WAJIB UNIK SETIAP POST (termasuk retry!)** — reuse = response tanpa `contained`/`output` yang menyesatkan, atau `Found duplicate: Task`. Ini akar kasus paling sering di grup.
- Org-id di token = org-id di resource; jangan campur token prod/staging.

### 3.1 Sisi FASKES TUJUAN — persetujuan/penolakan tugas rujukan (kotak masuk)

Sudah diimplementasikan: `/rujukan/masuk` (`pages::transaksi.rujukan.rujukan-masuk.*`),
method sisi penerima ada di `SatuSehatRujukanTrait` §7. Arah sebaliknya — memantau rujukan
yang KITA kirim sampai dijawab — ada di `/rujukan/keluar`
(`pages::transaksi.rujukan.rujukan-keluar.*`), dua tab: Ranap & Gawat Darurat dari
`rujukanTaskByRequester()`, Rawat Jalan dari DB lokal karena jalur BPJS tak membentuk Task.
Penamaan berkas memakai ARAH (`rujukan-masuk` / `rujukan-keluar`), bukan aktivitas
(persetujuan/pemantauan), supaya sisi mana yang dimaksud terbaca dari nama. Postman: *Contoh Rujukan → 02. Rawat Inap /
03. Rawat Darurat → 03. Pengiriman Tugas Rujukan → Faskes Rujukan - Persetujuan/Penolakan Tugas Rujukan*.
Rawat Jalan **tidak punya langkah ini** (BPJS yang mengorkestrasi).

```
GET   {base}/Task?owner=<org kita>&code=referral-approval-request&_include=Task:based-on
PATCH {base}/Task/<id>          Content-Type: application/json-patch+json
[ {"op":"replace","path":"/status","value":"completed"},
  {"op":"add","path":"/output","value":[{
      "type":{"coding":[{"system":"http://terminology.kemkes.go.id",
                         "code":"response-referral-task","display":"Response referral task"}],
              "text":"Respon atas Task Rujukan"},
      "valueCoding":{"system":"http://hl7.org/fhir/task-status",
                     "code":"accepted",     // atau "rejected"
                     "display":"Accepted"}}]} ]
```

- **`_include=Task:based-on` itu wajib secara praktis**: Task sendiri tidak memuat nama pasien,
  keterangan klinis, maupun layanan yang diminta — semuanya di CarePlan. Tanpa include, kotak
  masuk cuma berisi UUID.
- **Jalur (Ranap vs IGD) dibaca dari `CarePlan.category`** — itu satu-satunya beda antara bundle
  Rawat Inap dan Rawat Darurat di Postman V30062026:
  | Jalur | Coding kategori |
  |---|---|
  | Rawat Inap | `http://snomed.info/sct` · `736353004` · *Inpatient care plan* |
  | Gawat Darurat | `http://terminology.kemkes.go.id` · `TK000068` · *Emergency care plan* |
  Kalau perujuk mengirim kategori yang salah, RS tujuan akan menyortirnya ke antrean yang keliru.
- Nama RS perujuk **tidak ikut** di `Task.requester` (hanya reference) → ambil dari
  `GET Organization/<id>`, cache; jangan cache kegagalan.
- Sudah dijawab = `Task.output[].valueCoding.code` berisi `accepted`/`rejected`. Perujuk boleh
  membatalkan lebih dulu (`status: cancelled`) → jangan tawarkan tombol jawab.
- Sisi perujuk membaca keputusan lewat `GET Task?code=referral-approval-request&requester=<org perujuk>`.
  **Parameter `encounter` sah sebagai filter tambahan** (konfirmasi tim SATUSEHAT 14/08/26) —
  tidak perlu menyapu seluruh Task RS untuk memantau satu kunjungan.
- **Kotak masuk berhalaman**: `rujukanTaskMasuk()` mengikuti link `next` (maks 10 halaman / 20 detik,
  hanya ke host yang sama dengan `satusehat.base_url` karena token ikut terkirim). Tidak tuntas →
  `lengkap` = false dan WAJIB tampil di layar. Urutan halaman dari SATUSEHAT belum terbukti
  terbaru dulu, jadi "belum lengkap" bisa berarti yang terbaru belum terbaca.
- **Tombol Permintaan Rujukan (Pelayanan UGD)** menghitung yang belum dijawab dan masuk ≤24 jam
  (`authoredOn`); sisanya "N lama", waktu tak terbaca dihitung baru. Disaring di SIRUS: parameter
  tanggal/status untuk Task belum terbukti diterima. Bunyi berdasar Task ID yang belum pernah terlihat
  di halaman itu, bukan angka naik.
- **Task tersembunyi** (`No consent available for Task/<id>`) tidak punya waktu/status: merah selama
  24 jam sejak pertama terlihat SIRUS (cache `rujukan-masuk.tersembunyi-terlihat`), lalu jadi
  "N tersembunyi lama". Spanduk di `/rujukan/masuk` tetap ada selama SATUSEHAT menyebutnya.
- **No. IHS ↔ No. RM** tampil di Kotak Masuk dan Tinjau (`MasterPasienTrait::findPasienLokalPerIhs()`,
  hanya lewat `PATIENT_UUID`, satu query untuk seluruh daftar saat daftar berubah, bukan tiap render):
  | Hasil | Tampilan |
  |---|---|
  | Satu No. RM | Hijau `No. RM xxx` + "Nama di master pasien RS"; keterangan "belum terbuka" dari SATUSEHAT tetap ada |
  | Tidak cocok | Kuning `IHS belum terhubung ke No. RM`. Jangan ditulis "belum terdaftar": baru sebagian kecil pasien punya IHS (§3.2) |
  | Lebih dari satu No. RM | Merah `IHS dipakai N No. RM` + daftarnya; tidak dipilihkan |
  | Query lokal gagal | Abu-abu `No. RM belum dapat diperiksa`; daftar rujukan tetap tampil |
  | No. IHS kosong | Tanpa badge |

  Rekam Medis Nasional yang dibuka dari Tinjau memakai fungsi yang sama. No. RM dan nama dari master
  hanya dipakai bila cocok satu; pada IHS ganda atau query gagal, yang dikirim ke SATUSEHAT hanya nama
  dari perujuk (boleh kosong) dan modalnya tetap bisa dibuka.
- Alternatif PUT Task utuh juga ada di Postman, tapi PATCH yang dipakai: lebih pendek dan tidak
  berisiko menimpa field yang tidak kita kirim.
- Sesudah *accepted*, perujuk melanjutkan ke ServiceRequest; **pendaftaran kunjungan pasien rujukan
  di sisi RS tujuan** (Postman "04. Pengiriman Rujukan → Faskes Rujukan - Pendaftaran Kunjungan
  Rujukan") tetap langkah terpisah — lihat §3.2.

### 3.2 Sisi FASKES TUJUAN — janji rujukan & pendaftaran saat pasien tiba

**Menyetujui bukan berarti pasien datang.** Pasien bisa disetujui sore ini dan tiba besok,
atau tidak datang sama sekali. Karena itu persetujuan TIDAK membuat kunjungan; ia menyimpan
*janji* di `RSTXN_RUJUKANMASUKS` (satu baris = satu permintaan disetujui; rancangan &
alasan kolom: `docs/ddl-rujukan-masuk-disetujui.sql`, kode: `RujukanMasukTrait`).
Idempotensinya ditegakkan basis data lewat `TASK_ID` UNIK — ORA-00001 ditangkap sebagai
"sudah ada", karena pemeriksaan di PHP kalah balapan bila dua petugas menyetujui bersamaan.

Saat pasiennya tiba: tombol **Rujukan Masuk** di toolbar `/ugd/daftar` (berlencana jumlah
yang ditunggu) membuka daftar janji yang belum terpakai; memilih satu baris membuka form
Pendaftaran UGD yang sudah terisi. Janji baru ditandai terpakai SETELAH kunjungannya
tersimpan — kalau ditandai saat form dibuka, membatalkan form menghilangkan pasien dari
daftar tunggu padahal ia belum terdaftar di mana pun.

- **Pencocokan pasien HANYA lewat `RSMST_PASIENS.PATIENT_UUID`.** Nama tak bisa dipakai:
  `Patient/<ihs>` dari SATUSEHAT itu cangkang (`name` null, NIK di-mask `################`).
  Per 26/08 baru 6.242 dari 132.417 pasien (4,7%) punya kolom itu terisi, jadi **"tidak
  ketemu" adalah hasil yang wajar, bukan error** — form tetap dibuka, petugas mencari
  pasiennya lewat LOV, dan IHS-nya **ditulis balik** ke pasien yang dipilih supaya
  cakupannya menambal sendiri. Penulisan itu tidak pernah menimpa: kolom yang sudah terisi
  nilai lain, atau IHS yang sudah dipegang No. RM lain, dilaporkan sebagai bentrok.
- **Masalah IHS tidak pernah menahan pendaftaran**; petugas selalu bisa memilih pasien lewat Cari
  Pasien. Tab Janji dan modal disetujui memakai `findPasienLokalPerIhs()` sekali untuk seluruh
  daftar, lalu `pasienLokalDariIhs()` menentukan `statusIhs` yang ikut dikirim ke form UGD/RI:
  | `statusIhs` | Badge | Form pendaftaran |
  |---|---|---|
  | `cocok` | Hijau `No. RM xxx` | Pasien terisi, "dikenali dari IHS" |
  | `tidakCocok` | Kuning, seperti semula | Kosong; IHS ditulis balik ke pasien yang dipilih |
  | `ganda` | Merah `IHS dipakai N No. RM` + daftarnya | Kosong + daftar kandidat (`kandidatPasienList`); tanpa janji IHS disimpan |
  | `gagal` | Abu-abu `No. RM belum dapat diperiksa` | Kosong; "master pasien gagal dibaca" |

  Sesudah petugas memilih lewat LOV (`pasienDipilihPetugas`), form tidak lagi menyebut "dikenali dari
  IHS". Janji yang sudah didaftarkan selalu memakai No. RM pendaftarannya.
- **Cara Masuk** diisi dari master (`rsmst_entryugds.rujukan_status = 'Y'`), bukan angka
  yang dipatok — id-nya bisa berbeda antar environment.
- **Dua pintu sesuai layanan yang diminta (2026-12-20).** Janji jalur `igd` (dan jalur tak
  dikenali) didaftarkan lewat tombol Rujukan Masuk di `/ugd/daftar`; janji jalur `ranap`
  lewat tombol yang sama di `/ri/daftar` → form Pendaftaran RI (`RujukanMasukTrait::pintuPendaftaranJanji`).
  Aturannya: rujukan resmi ditunjuk Encounter layanan yang diminta.
- **Satu rujukan resmi = satu Encounter.** Transfer UGD → RI TIDAK menyalin node `rujukanMasuk`:
  Encounter UGD menunjuk rujukan RS lain, Encounter RI menunjuk rujukan internal UGD → RI
  (`RujukanRawatInapTrait`) yang dibuat di Encounter UGD — rantai sampai RS lain tetap utuh.
  Kunjungan RI lama yang sudah terlanjur mewarisi node itu tetap diproses apa adanya.
- Kegagalan menandai janji / menulis IHS **tidak pernah menggagalkan pendaftaran** yang
  sudah tersimpan — dilaporkan lewat toast terpisah, sama seperti pencatatan janji tidak
  boleh menggagalkan persetujuan yang sudah sampai ke SATUSEHAT.

#### Memungut rujukan resmi (`Encounter.basedOn`)

Rujukan resmi (ServiceRequest) **belum ada saat kita menyetujui** — perujuk menerbitkannya
sesudah melihat jawaban kita, kadang setelah pasiennya terdaftar. Karena itu nomornya
dicari **tepat sebelum Encounter dibuat** (`⚡kirim-encounter` UGD dan RI →
`serviceRequestRujukan()`; RI memakai hasil warisan UGD, dan baru mencari sendiri bila masih kosong): saat paling akhir yang masih berguna, sekaligus peluang
terbesar rujukannya sudah terbit. Kunjungan tanpa node `rujukanMasuk` tidak memicu satu pun
panggilan API.

| | |
|---|---|
| Cari 1 | `GET ServiceRequest?based-on=CarePlan/<rencanaId>` |
| Cari 2 (bila 1 ditolak) | `GET ServiceRequest?subject=Patient/<ihs>` lalu disaring lokal |
| Diterima bila | `basedOn` → CarePlan permintaan **atau** `supportingInfo` → Task persetujuan |
| **Ditolak** | kecocokan lemah (pasien sama, faskes tujuan sama) — satu pasien bisa punya lebih dari satu rujukan, salah tempel = kunjungan tersambung ke rujukan orang lain |

**Kedua parameter pencarian itu belum pernah diuji ke SATUSEHAT** — Postman V30062026 tak
punya contohnya (di sana rujukan cuma dibuat, tak pernah dicari). Keduanya dicoba
berurutan dan penolakan salah satunya bukan error.

Hasilnya disimpan dua tempat: `rujukanMasuk.serviceRequestId` di JSON kunjungan (supaya
pengiriman berikutnya tak mencari lagi) dan node `rujukanResmi` di janji (jejaknya tetap
ada walau kunjungannya kelak dihapus).

**Batasnya:** kalau rujukan resmi belum terbit saat Encounter dibuat, Encounter tetap
dikirim TANPA `basedOn` — menahan kunjungan karena dokumen di sistem RS lain belum ada akan
menghentikan pelayanan pasien yang sudah di depan mata. Menambalnya belakangan butuh
`PUT Encounter`, dan itu belum dibangun.

## 4. Katalog error → penanganan di SIMRS

| Pesan | Arti sebenarnya | Aksi |
|---|---|---|
| `Unauthorized! You are not registered for this service!` | Cons-id belum didaftarkan untuk service SISRUTE (atau expired) | Ajukan aktivasi via BPJS (spreadsheet/KC) |
| `Index was out of range...` (500) | Mapping faskes BPJS↔SATUSEHAT belum ada, atau `kodeFaskesSatuSehat` salah (UUID/kosong) | Verifikasi kode 9-digit; lapor untuk dimapping |
| `Response API Satu Sehat tidak mengandung Kriteria/Faskes Rujukan` (500) | Multi-penyebab: gangguan upstream / ICD-10 induk / wilayah belum termapping / org belum terdaftar / linkId salah | Cek ICD-10 4-char dulu, lalu retry; kalau massal = upstream |
| Kandidat kosong tanpa error | Memang tidak ada kandidat (diagnosa dinilai bisa ditangani sendiri, mis. Z37.0) | Tampilkan "tidak ada kandidat", bukan error |
| `linkId ... tidak valid, linkId valid: ...` | Kriteria basi/hardcode | Re-fetch GetKriteriaRujukan |
| `hanya boleh mengisi salah satu dari Terapi...` | >1 kriteria terisi | UI paksa tepat 1 |
| `PPK ... tidak ditemukan di pemetaan` / `Tujuan Rujukan tidak sesuai dengan PPK` (400) | Pasangan kode BPJS↔SATUSEHAT tidak konsisten / RS belum termapping | Pakai pasangan dari kandidat; lapor mapping |
| `Gagal mendapatkan nomor Rujukan Satu Sehat` (400) | Upstream SATUSEHAT gagal menerbitkan nomor (kambuhan: Jul–Agu 2026; massal 27/08 & 03/09, back end diperbaiki 04/09; muncul lagi 16–18/09 pasca update) | Simpan payload+response mentah, retry nanti; TIDAK ada workaround klien; laporkan lewat form §10.6 |
| `supportingInfo CarePlan … wajib mereferensikan Task request-referral-candidate` — entri Task **400** di dalam Bundle ber-HTTP **200** (22/09/26) | Validasi baru (update SATUSEHAT 15–16/09) | `CarePlan.supportingInfo → Task/<taskKandidatId>`; lihat §10.1 |
| `supportingInfo ServiceRequest wajib mereferensikan Task request-referral-candidate yang sudah tersimpan` — POST ServiceRequest **201** berisi Bundle entri 400 (22/09/26) | Validasi yang sama untuk ServiceRequest | `supportingInfo` = Task kandidat + Task persetujuan; §10.1 |
| `reference target(s) not found: Task/<id>` saat ServiceRequest | `taskApprovalId` dipungut dari entri Bundle yang DITOLAK — `resourceID` ada, resource-nya tak pernah tersimpan | Cek `entry[].response.status` (`rujukanEntriBundleGagal()`); Kirim Ulang Tugas membersihkan id yang berbalas 404 |
| `Resource not found Task/<id> (RuleNumber 20007)` — PATCH batal berbalas **400**, bukan 404 (01/01/27, UGD) | Task yang tercatat di SIRUS tidak ada di SATUSEHAT; terjadi sesudah tugas dibatalkan lalu dikirim ulang. Asal id-nya belum terbukti | `rujukanTaskTidakAda()` mengenali 404 dan 400 ini: id + CarePlan lama dilepas, Kirim Ulang Tugas lanjut dengan CarePlan baru |
| 422 `ServiceRequest IGD ke Organization … belum bisa dibuat karena belum ada Task referral-approval-request yang diterima` (22/09/26) | RS tujuan belum MENERIMA tugas rujukan (status `requested`) — kini ditegakkan server | Tunggu jawaban (Cek Status); panel memblokir sebelum kirim, §7.4b |
| `PPK Dirujuk tidak ditemukan di Satu Sehat` (400, RJ, 16/09) | Tujuan di luar wilayah lokus piloting — mapping dikunci per lokus | Pilih RS di wilayah lokus |
| 409 `CarePlan dengan id '…' sudah ada` di dalam balasan POST ServiceRequest (21/09) | Bug SATUSEHAT, **diperbaiki 21/09 14.03** | Kirim ulang |
| 409 `Task dengan identifier '…-PERMINTAAN_KANDIDAT' sudah ada` saat PATCH accept (15/09), padahal Task-nya sudah `completed/accepted` | Bug sisi SATUSEHAT (dicek tim) | Baca ulang Task; bila sudah accepted anggap sukses |
| `Value was either too large or too small for a Decimal` (500) | Bug sisi BPJS/SATUSEHAT (gel. 11/08/26) | Tunggu perbaikan |
| `noSep tidak ditemukan` (400) | Sinkronisasi SEP dev | Cek SEP, coba ulang |
| `dokter tidak valid` di `postKunjungan` (13/08/26) | Bukan soal `kdDokterSatuSehat` — **kode dokter BPJS** di faskes tsb belum ada/salah | Lengkapi pemetaan dokter BPJS, bukan hanya IHS Practitioner |
| `Found duplicate: Task (20002)` | identifier di-reuse | Generate UUID baru tiap POST |
| 429 `Rate limit quota violation` | Kuota staging habis | Hemat panggilan; lapor minta perpanjang |
| `upstream connect error` / timeout / HTML | Infra BPJS down | Retry-later; jangan blokir EMR |
| **Error identik di ≥2 endpoint berbeda** | Hampir pasti gangguan jaringan SATUSEHAT | Tampilkan hint "gangguan pusat", jangan debug payload |
| `No consent available for CarePlan/<id>` di kotak masuk (HTTP **200**) | **Normal — detail klinis baru terbuka setelah permintaan DISETUJUI** (dikonfirmasi 21/08/26, §4.1). Task `cancelled` tidak pernah terbuka | Tampilkan barisnya, tandai "belum terbuka — menunggu persetujuan"; JANGAN sebut cacat platform atau menyalahkan perujuk |
| Validasi menolak elemen yang JELAS ADA di payload (`Element not found: CarePlan.description`, `Reference is mandatory: Encounter.subject`), pesannya berubah-ubah tiap kirim (20/08/26) | Migrasi infra SATUSEHAT — diakui sendiri: *"mmg di sisi kami sdg ada migrasi di sisi infra"*. Kena bundle maupun single resource, **intermittent** | Kirim ulang payload yang sama; jangan mengubah payload yang sebetulnya benar |
| `error in parsing references Encounter/Encounter/<uuid>` (400) | Prefix `Encounter/` ditulis dua kali — di `Rujukan/Insert` field `satuSehatRujukan.encounter.reference` harus **UUID polos** | Lihat §2.4; BPJS yang menambahkan prefiksnya |

### 4.1 Kotak masuk buta karena consent — SUDAH BERUBAH per 21/08/26

> **KOREKSI 21/08/26 — CarePlan kini TERBACA.** Probe ulang dengan token kita sendiri
> atas keempat rujukan masuk yang ada menunjukkan pola yang jelas:
>
> | Task | status | CarePlan |
> |---|---|---|
> | `f32d6a60` (UGD 19/08) | `completed` | **terbaca penuh** |
> | `28ca2a68` (Ranap 17/08) | `completed` | **terbaca penuh** — dulu diblokir |
> | `b9da0896` | `cancelled` | `No consent available` |
> | `6b7d4dc9` | `cancelled` | `No consent available` |
>
> Task `28ca2a68` adalah kasus yang 17/08 dipakai menyimpulkan "cacat platform" — kini
> terbaca. Isinya lengkap: `title`, `description` (alasan rujukan), `category` (jalur:
> `736353004` Inpatient / `TK000068` Emergency + `3457005` Patient referral), `encounter`,
> `author.display` (nama dokter perujuk), dan `activity[].detail.code` (layanan diminta,
> mis. "Spesialis - Jantung dan Pembuluh Darah").
>
> **Penyebabnya PERSETUJUAN, dan ini perilaku by design** — dikonfirmasi user 21/08/26,
> sejalan dengan kesaksian grup 20/08/26: *"harus di approve dulu baru careplan bisa
> terbaca di faskes tujuan"* dan *"coba accept dulu nanti saya proses rujukan, baru
> careplan bisa dilihat"*. Jadi `No consent available` **bukan cacat platform** melainkan
> keadaan normal selama permintaan belum dijawab. Task `cancelled` tidak pernah terbuka.
>
> Konsekuensi klinis yang tetap harus disadari: **keputusan menyetujui/menolak memang
> diambil tanpa data klinis.** Satu peserta grup mempersoalkan ini 20/08 (*"seharusnya RS
> yang dirujuk bisa melihat kode diagnosa dan alasan rujukan sebelum di approve"*) — jadi
> ini isu desain yang masih terbuka di sisi Kemkes, bukan sesuatu yang bisa kita akali.
>
> **Yang TIDAK berubah bahkan sesudah disetujui: nama pasien tetap tidak tersedia.** `Patient/<ihs>` masih cangkang
> (`active`, `id`, `identifier`, `meta`), `name` null, NIK `################`. `CarePlan.subject`
> pun hanya `reference` tanpa `display`. Jadi kolom nama pasien di kotak masuk memang akan
> tetap kosong — tampilkan nomor IHS, jangan biarkan melompong.
>
> Kode `rujukanParsePermintaanMasuk()` sudah memungut semua field itu sejak awal, jadi layar
> `/rujukan/masuk` akan terisi sendiri tanpa perubahan kode.

Catatan di bawah ini adalah keadaan 15–17/08/26, disimpan sebagai riwayat penyelidikan.

Rujukan masuk sering datang **tanpa data klinis**: `_include=Task:based-on` membalas
`OperationOutcome` bertuliskan `No consent available for CarePlan/<id>`, HTTP tetap 200.
Karena nama pasien, layanan yang diminta, jalur, dan keterangan klinis **hanya ada di
CarePlan** (tidak pernah di Task), kolom-kolom itu kosong berjamaah.

Yang sudah dibuktikan langsung dengan token kita sendiri (dua kasus: Task `6b7d4dc9` 15/08/26
dan Task `28ca2a68` 17/08/26, keduanya dari perujuk `Organization/100024122`):

- **Bukan soal payload, bukan soal urutan.** Hipotesis "baru terbaca setelah di-approve"
  gugur: CarePlan demo yang tak pernah kita sentuh justru terbaca penuh. Hipotesis "hanya
  owner yang boleh baca" juga gugur.
- **Tidak bisa diakali dari sumber lain.** `Patient/<ihs>` terbaca 200 tapi hanya cangkang
  (`active`, `id`, `identifier`, `meta`) — tanpa `name`/`gender`/`birthDate`, dan NIK-nya
  ikut di-mask. `Encounter` & `Condition` rujukan itu sama-sama disensor.
- **Consent-nya memang tidak ada.** Pada kasus 17/08, pasien punya **718** Consent (harus
  ikut `link.next`; `Bundle.total` per halaman = ukuran halaman, bukan jumlah sebenarnya).
  Hanya 2 bertipe CarePlan, dan keduanya menunjuk CarePlan lain, untuk organisasi lain,
  dengan `period` yang sudah habis. Nol consent untuk CarePlan yang masuk ke kita.
- Consent diterbitkan **otomatis oleh platform**, bukan oleh pengirim — tidak ada request
  Consent di koleksi Postman resmi, jadi saat kita merujuk keluar pun tak ada yang perlu
  disiapkan. Vendor lain melaporkan hal sama sejak 08/07/26.

**Implikasi desain (sudah diterapkan di `/rujukan/masuk`):** CarePlan belum terbaca → baris
tetap muncul, ditandai "belum terbuka — menunggu persetujuan" (atau "(dibatalkan perujuk)"
bila Task `cancelled`) + peringatan bahwa keputusan diambil tanpa data klinis — dengan
kalimat yang menegaskan itu perilaku normal, BUKAN gangguan dan bukan kelalaian perujuk.
Di layar rujukan KELUAR kalimatnya berbeda ("detail tidak terbaca"): di sana kita perujuknya,
CarePlan itu buatan kita sendiri, jadi "menunggu persetujuan" tidak berlaku. **Task tersensor tidak menyisakan baris sama sekali**, jadi
jumlahnya dimunculkan sebagai spanduk — tanpa itu, permintaan yang hilang tak akan pernah
diketahui siapa pun padahal perujuk menunggu. Bedakan kalimatnya dari "perujuk tidak
mengisi": tindak lanjutnya beda.

## 4.2 Cakupan UAT FKTL v1.0 vs implementasi kita

Dokumen *Skenario UAT Uji Coba SRBK (FKTL) ver 1.0* menguji **Rawat Jalan saja** — empat
kelompok endpoint: Kriteria Rujukan, Faskes Rujukan, Post Rujukan, Delete Rujukan. Jalur
Ranap/IGD FHIR langsung TIDAK diuji di dokumen ini.

| TC | Skenario | Di kita |
|---|---|---|
| TC01 | Kemampuan layanan berdasarkan diagnosa | `sisrute_get_kriteria_rujukan()` — tombol "Ambil Kriteria" |
| TC02 | Daftar faskes (diagnosa, estimasi tgl, kriteria, spesialis, wilayah) + **pencarian procedure ICD-9** bila kriteria "Tindakan Medis" | `sisrute_get_faskes_rujukan()`; ICD-9 kini lewat `lov.procedure` (dulu kotak ketik bebas) |
| TC03 | No. kartu BPJS, ID pasien SATUSEHAT & encounter reference = pasien yang SAMA | `pasienTidakCocok()` dipanggil sebelum Insert |
| TC04 | Rujukan RJ terbit No VClaim + No SATUSEHAT (tipe penuh) | `sisrute_insert_rujukan()`; `tipeRujukan` dipatok `'0'`, sukses diverifikasi lewat `noRujukanSatuSehat` |
| TC05 | Hapus kunjungan | `sisrute_delete_rujukan()` — tombol "Batalkan Rujukan" |

**TC01 tidak akan PASSED sebelum BPJS memetakan PPK `0184R006` ↔ SATUSEHAT `100027469` di
dev** (`GetKriteriaRujukan` masih 500 `Object reference not set`), dan TC02–TC05 semuanya
bergantung pada TC01.

Catatan TC03: ketiga data itu memang diturunkan dari satu kunjungan (`nomorSep()`,
`encounterUuid()`, `patientUuid()` semuanya berpangkal pada `rjNo`/`regNo` yang sama), jadi
secara struktur mustahil beda pasien. Yang dijaga `pasienTidakCocok()` adalah keadaan yang
tetap mungkin: node JSON tersalin dari kunjungan lain, atau `encounterId` basi setelah
pembetulan manual. Pemeriksaannya dua lapis — kartu BPJS dibandingkan lokal (master pasien
vs `sep.reqSep...noKartu`), lalu satu `GET Encounter/<id>` memastikan `subject` benar-benar
IHS pasien ini. **Gagal memeriksa ≠ tidak cocok**: kalau SATUSEHAT sedang gangguan,
pengiriman tetap diteruskan — menolak layanan karena pusat down bukan keputusan yang sah.

### 4.3 `404 "Transaksi tidak dapat diproses. Silakan coba lagi nanti."`
Gejala **Consumer ID expired/belum aktif**, BUKAN endpoint salah atau payload cacat — jangan
buang waktu men-debug body. Terjadi berjamaah 24/08/26 (3 faskes, semuanya pulih setelah CID
direaktivasi). Penanganan: koordinasi dengan **TI BPJS kantor wilayah setempat**.

## 5. Prinsip desain untuk rebuild kita

1. **Outage = kondisi normal.** `timeout(8)->connectTimeout(3)` + try/catch semua call; pesan ramah + tombol retry; state form persist (pola JSON node) supaya retry tanpa isi ulang; JANGAN blokir simpan EMR.
2. **Simpan payload & response mentah** tiap call (node JSON) — admin selalu minta bukti untuk Issue Tracker, dan jadi audit.
3. **Kriteria selalu fresh** dari GetKriteriaRujukan (linkId dinamis); UI radio "tepat satu kriteria"; Tindakan Medis = LOV ICD-9-CM.
4. **Pilihan tujuan dikunci ke list kandidat** (Insert tidak memvalidasi); simpan pasangan bpjs-code+kemkes-code, distance, strata; filter bpjs-code `"null"`.
5. **LOV diagnosa TIDAK lagi memaksa 4-karakter** (`:blockHeader="false"`, sejak 2026-09-11; N40 diterima) — kode induk ber-anak tetap disarankan dirinci.
6. **Nomor rujukan SATUSEHAT + BPJS wajib tersimpan di DB** (syarat UAT); verifikasi keberadaan identifier sebelum menyatakan sukses.
7. Dua format tanggal berbeda dalam satu alur (dd-mm-yyyy vs yyyy-mm-dd) — helper terpusat.
9. **Tabel kandidat = satu komponen untuk enam panel** — `resources/views/components/rujukan-kompetensi/kandidat-tabel.blade.php`.
   Dulu jalur BPJS dan jalur FHIR punya tabelnya masing-masing: yang satu menempelkan alamat, kelas, dan beban
   ke sel nama, yang satu memberi jarak kolom sendiri dan tak menampilkan alamat sama sekali; angka yang sama pun
   bernama lain ("PPK/SATUSEHAT" vs "Org ID"). Bentuk bakunya sekarang: **No | Faskes Tujuan | Pilih**, dengan
   nama, alamat·kota, lalu meta `Kode BPJS · Org ID · Kelas · jarak · estimasi · beban · bed` — keterangan yang
   tak dipunyai suatu sumber sekadar tak tampil. Peratanya `App\Support\RujukanKompetensiTampil::kandidatBaris()`
   (menerima bentuk SISRUTE maupun FHIR) dan baris "Tujuan: …" memakai `RujukanKompetensiTampil::infoTujuan()` supaya
   sebutannya sama dengan tabelnya. Kandidat tanpa kode BPJS hanya dikunci di jalur SISRUTE (`:requireBpjs="true"`)
   — di jalur FHIR kode BPJS boleh kosong.

8. UAT: ajukan ke Kantor Cabang BPJS; hasil upload ke s.kemkes.go.id/UATRME-SSR; syarat = terimplementasi di sistem (backend+frontend), bukan cuma Postman.

## 6. Referensi

- Export chat terbaru (s/d **22/09/26**, 15.852 baris) + seluruh lampiran: `~/Downloads/Chat WhatsApp dengan SATUSEHAT Rujukan X PCare X VClaim/`
  (folder `(1)`/`(2)` lama sudah diganti) — berisi **Postman collection V30062026**, **Playbook v6.0 & v6.1**
  (`…Rawat Darurat-1.pdf` = v6.1), **Skenario UAT SRBK FKTL/FKTP ver 1.0**, sample payload/response JSON,
  Surat Himbauan, Form Pengajuan Akses Bridging SIM (whitelist IP).
- Kemkes menjalankan *Check Point Modul Rujukan RME* daring kira-kira mingguan (terakhir 22/09/26) + spreadsheet
  progres per faskes — pantau undangan berikutnya di grup.
- Postman publik: folder "04 Pengiriman Rujukan" (satusehat-public); playbook online: satusehat.kemkes.go.id/platform/docs/id/interoperability/rujukan/
- Terminologi (Google Sheet dari tim SATUSEHAT, grup 03/06/26):
  - **Poli Tujuan (clinical-speciality)** `1wVb-PSwWsg2I9mdpxRQ9r_E7IHkoTFyBXcJfGTpa4-k` — 307 kode
    (29 kelompok L01–L43 + 278 layanan LY…), disalin utuh 22/09/26 ke
    `RujukanKompetensiOptions::CLINICAL_SPECIALITY` (+ `CLINICAL_SPECIALITY_INDUK`); dropdown panel
    dikelompokkan per induk. Kode kelompok sah dikirim (L03 IGD). Memperbarui: unduh CSV
    (`…/export?format=csv`) lalu bangkitkan ulang kedua konstanta; "ketik manual" tetap ada.
  - **Tenaga Ahli (practitioner-speciality)** `1xhAOpG8g2ullzu8eGAqSzU7ecl_DQUevIghSvM8jqgI` — belum
    dipakai; lihat §7.4 (`performerType` kita memakai SNOMED occupation, contoh faskes lain memakai
    practitioner-speciality `1071 Penyakit dalam`).
  - Kelompok Layanan per ICD-10: Playbook Lampiran 4.

---

## 7. Playbook v6.1 (21/08/26) & kepatuhan payload kita

### 7.1 Yang berubah di v6.1
Changelog resminya hanya satu baris: **`CarePlan.contributor` kini diisi Fasyankes PERUJUK**
(v6.0: Fasyankes Rujukan/tujuan). Kode kita sudah mengisi `Organization/<org kita>` sejak awal,
jadi **kebetulan sudah sesuai v6.1** dan justru menyimpang dari v6.0 — tidak ada yang perlu diubah.

### 7.2 Variabel v6.0 yang dulu terlewat, kini dikirim
Ketiganya **opsional**: kalau petugas tidak mengisi, field-nya tidak dikirim sama sekali
(payload faskes lain yang berhasil 21/08 pun tanpa sebagian field ini).

| Variabel | Diisi dari | Catatan |
|---|---|---|
| `Task.input` `TK000562` **Kelompok Layanan** | dropdown 24 kelompok (`RujukanKompetensiOptions::KELOMPOK_LAYANAN`, Lampiran 4) | menyaring kandidat; salah pilih = kandidat keliru tanpa pesan error, jadi default kosong |
| `ServiceRequest.performerType` | dropdown Jenis Tenaga Kesehatan Pelaksana | **daftar kode masih 1 entri** — lihat §7.4 |
| `ServiceRequest.reasonReference` | `satusehat.conditionIds` kunjungan | Diagnosis Rujukan; kosong bila modul Condition belum dijalankan (jangan mengarang reference → `reference_not_found`) |

**Diagnosa belum dikirim = diberi tahu, tidak ditahan** (3 panel FHIR, 02/01/27). Selama tugas sudah terkirim
dan nomor rujukan belum terbit, footer menampilkan kotak kuning bila `conditionIds` kosong, atau badge
"N diagnosa akan ikut terkirim". Kirim Rujukan tetap bisa ditekan; bila terkirim tanpa diagnosa muncul toast
kuning. `conditionIds` dibaca ulang dari dokumen kunjungan saat panel dibuka, saat Cek Status, dan tepat
sebelum ServiceRequest dikirim; gagal dibaca = nilai yang ada dipakai. Uji: `RujukanDiagnosaBelumDikirimTest`.

### 7.3 `occurrenceDateTime` = tanggal RENCANA kunjungan, bukan `now()`
Contoh resmi & payload faskes lain memakai tanggal **sesudah** `authoredOn` Task/CarePlan
(mis. Task 19/09 15:00 → ServiceRequest 20/09 08:50). Sebelumnya kita mengisi `now()`, sehingga
rujukan untuk pasien yang dijadwalkan besok terbaca "dilayani saat ini juga". Sekarang diambil
dari field **Tgl. Rencana Kunjungan** (default hari ini) lewat `rujukanTanggalRencanaIso()`.
Parser-nya memakai `checkdate()` — `Carbon::createFromFormat` bermode lenient dan menggulung
tanggal mustahil tanpa melempar (`31/02/2026` → 3 Maret), yang berarti mengirim tanggal yang
tidak pernah diketik petugas. Tanggal tak sah → jatuh ke `now()`.

### 7.4 BLOKIR: sheet Occupation SNOMED belum ada
`ServiceRequest.performerType` menunjuk sheet *"HealthcareProfessional ECL"* (Lampiran Terminologi
Occupation SNOMED) yang **tidak ikut dibagikan di grup**. Satu-satunya kode yang terbukti diterima
adalah `39677007 Internal medicine specialist` (dipakai 3 contoh Postman resmi + payload faskes lain
yang berhasil). Menebak kode lain berisiko dua arah: ditolak validator (edisi SNOMED SATUSEHAT
tertinggal) atau lolos tapi mencatat jenis tenaga kesehatan yang KELIRU. **Minta sheet-nya ke grup**,
lalu lengkapi `RujukanKompetensiOptions::PERFORMER_TYPE`.

### 7.4b Penjagaan persetujuan sebelum ServiceRequest
Alurnya dua langkah terpisah (playbook §2.3 lalu §2.4): **Tugas Rujukan** (Bundle Task+CarePlan)
hanya MENANYAKAN kesediaan faskes tujuan; **ServiceRequest** barulah rujukan resmi yang
menerbitkan Nomor Rujukan Nasional. Jawaban tujuan tercatat di `Task.output` (`accepted`/`rejected`).

Aturan di panel kita:
- **`rejected` = blokir keras.** Rujukan tidak boleh diterbitkan ke faskes yang menolak;
  petugas diarahkan memilih kandidat lain lalu kirim tugas rujukan ulang (CarePlan ikut baru,
  lihat §7.5 soal CarePlan wajib unik).
- **Belum dijawab = BLOKIR juga (sejak 22/09/26).** Dulu cukup peringatan karena di staging
  jawaban sering tak pernah datang; kini SATUSEHAT sendiri menolak ServiceRequest (422 "belum ada
  Task referral-approval-request yang diterima faskes tersebut"). Hanya status yang TIDAK
  TERVERIFIKASI (gangguan koneksi) yang dibiarkan lewat — server yang memutuskan. Untuk uji coba,
  kirim ke RS yang aktif menjawab di grup (§10.5).
- Status dibaca **ulang dari server** tiap kali (`rujukanGetTask` → `rujukanKeputusanDariTask`),
  bukan dari state lokal — jawaban datang dari sistem RS lain, jadi state kita selalu bisa basi.
  Kalau pembacaan gagal (gangguan/kuota), pakai catatan terakhir dan tandai "tidak terverifikasi";
  gangguan jaringan tidak boleh menghapus keputusan `rejected` yang sudah diketahui.
- Kirim tugas rujukan ulang me-reset status ke "belum dijawab".

### 7.5 Jawaban resmi 24/08/26
- **`PUT ServiceRequest` didukung** untuk mengubah rujukan yang sudah terkirim
  (`postman.com/satusehat/satusehat-public/request/54g80nu/servicerequest-update`). Kita belum
  memakainya — yang ada baru PATCH Task cancel.
- **Satu CarePlan hanya untuk satu ServiceRequest.** Memakai ulang CarePlan lama ditolak
  (`CarePlan dengan identifier '…' sudah ada`). Kita aman: `identifierCarePlan` selalu `Str::uuid()` baru.
- **Satu kunjungan = SATU CarePlan; yang berganti hanya Task (21/09/26).** Tim SATUSEHAT: saat
  semua tujuan menolak lalu permintaan dikirim ke faskes lain, *"seharusnya tetap merefer ke 1
  careplan"*. Postman hanya mencontohkan N Task + 1 CarePlan dalam SATU Bundle; bentuk "Task saja
  yang menunjuk CarePlan yang sudah ada" **belum pernah dicontohkan**, jadi diterapkan dengan jaring
  pengaman (`rujukanKirimTugas($konteks, $carePlanId, $hashIsiCarePlan)`, sejak 22/09/26):
  - `formRujukan.carePlanId` **tidak dikosongkan** saat Task ditolak atau dibatalkan — hanya
    `taskApprovalId`/`identifierTask` yang dilepas. Pengecualian: CarePlan yang sudah melahirkan
    ServiceRequest (`hasil.serviceRequestId`) dikosongkan saat batal, karena satu CarePlan hanya
    untuk satu ServiceRequest.
  - Karena CarePlan kini bisa ada tanpa Task hidup, penanda "ada tugas" = **`taskApprovalId`**
    (stepper, syarat Kirim Rujukan, kotak peringatan "Pulihkan ID"), bukan `carePlanId`.
  - Tugas yang **ditolak** tidak dibatalkan (sudah final: `completed` + output `rejected`) —
    cukup dilepas; orgId-nya masuk `orgIdMenolakList` dan faskes itu tak bisa dipilih lagi.
  - Task berikutnya menunjuk CarePlan yang sama hanya bila **hash isinya sama**
    (`hashIsiCarePlan` ⇐ `rujukanHashIsiCarePlan`: Task kandidat, jalur, deskripsi, layanan,
    encounter, pasien, dokter). Bundle-nya berisi **Task saja** dengan `basedOn: CarePlan/<carePlanId>`.
    Isi berubah (mis. diagnosa/layanan diganti, Cari Kandidat ulang) → Bundle lengkap, CarePlan baru.
  - Server MENOLAK bentuk Task-saja → otomatis Bundle lengkap (CarePlan baru) + toast berisi alasannya.
    Gangguan koneksi/5xx TIDAK dijatuhkan ke CarePlan baru (status kirim tak pasti).
  - `rujukanPulihkanTugasTerakhir()` tidak lagi menganggap tugas ber-output `rejected` aktif —
    dulu penjaga Kirim Tugas bisa "mengadopsi" tugas yang sudah ditolak.
  Belum teruji live: toast "Task baru tidak diterima menunjuk CarePlan …" = bukti bahwa server tidak
  menerima bentuk Task-saja; catat alasannya di sini bila muncul.

### 7.6 Konfirmasi & isu terbuka
- **Rawat Jalan tidak punya accept/reject** — hanya IGD & Ranap (22/08). Sesuai desain kotak masuk kita.
- **Terbuka di sisi BPJS**: `noRujukanSatuSehat` & `serviceRequestId` **tidak muncul** di
  `vclaim-rest/Rujukan/{noRujukanBpjs}`; tim menjawab "sedang fixing" (21/08).
- **Skenario UAT Ranap & Darurat** hanya dibagikan sebagai tautan Google Docs — belum ada salinannya
  di folder export (yang ada FKTL & FKTP ver 1.0). Sejak 11/09 UAT-nya **mandiri**, lihat §10.6.

---

## 8. Cetak Surat Pengantar Rujukan + Resume Klinis (format Kepmenkes)

Satu komponen headless untuk KEENAM panel: `pages/components/rekam-medis/rujukan-kompetensi/⚡cetak-surat-rujukan`
(+ blade `cetak-surat-rujukan-bpjs-print` untuk rujukan bernomor BPJS / `cetak-surat-rujukan-kemenkes-print` untuk jalur FHIR, dua halaman A4 lewat `page-break-before`). Dipicu tombol
`x-cetak-button` "Cetak Surat Rujukan" di panel → `dispatch('cetak-surat-rujukan.open', jalur, noKunjungan, node)`.
Hanya boleh dicetak bila `hasil.noRujukanSatuSehat` terisi (penanda sukses sejati, aturan payload no. 8).

Sumber isi (dinormalkan di `normalkan()`), jalur-agnostik:

| Bagian | SISRUTE (`rujukanKompetensi`) | FHIR (`rujukanKompetensiFhir`) |
|---|---|---|
| Diagnosa Sementara (hal. 1) & IV Diagnosa (hal. 2) | EMR `diagnosis[]`; bila kosong → `kodeDiagnosa`+`diagnosaDesc` rujukan | sama |
| V Kriteria Rujukan | item `kriteriaList` yang `linkId`-nya = `kriteriaPilih` (+ ICD-9 bila Tindakan Medis) | IGD: pertanyaan `kriteriaIgd` yang dicentang (`RujukanKompetensiOptions::PERTANYAAN_IGD`); ranap: `RujukanKompetensiOptions::KRITERIA_RANAP[kriteriaPilih]` (+ ICD-9) |
| VIII Alasan Merujuk | `catatan` | `deskripsi` (= CarePlan.description) |
| II, III (keluhan, KU, GCS/kesadaran, TTV, fisik) | `anamnesa.keluhanUtama.keluhanUtama`, `pemeriksaan.tandaVital.*`, `pemeriksaan.fisik` — path sama di RJ/UGD/RI | sama |
| VI Tindakan / VII Terapi | `procedure[]` / `eresep[]` (fallback teks `perencanaan.terapi.terapi`) — sesuai jawaban Kemkes 10/09/26: diambil dari obat/terapi non-obat & tindakan RME yang sudah diberikan SEBELUM dirujuk, **bukan** dari kuesioner kriteria Tindakan Medis | sama |
| Tanggal surat | `hasil.tglRujukan` (yyyy-mm-dd) | `hasil.dikirimPada` (dd/mm/yyyy H:i:s) |

Catatan verifikasi lokal 2026-09-09 (UGD 203859, FHIR IGD): PDF 2 halaman terbentuk ±10 detik; enam
peringatan `DOMXPath::query(): Invalid expression` berasal dari `x-pdf.layout-a4` (dipakai 89 cetakan lain),
bukan dari blade ini. Halaman 2 kosong bila EMR memang belum diisi — bukan salah pemetaan.
Teks pertanyaan IGD kini SATU sumber di `RujukanKompetensiOptions::PERTANYAAN_IGD` (dulu disalin di tiga panel).

## 9. Audit kesesuaian vs Postman "30. Use Case - Rujukan Pasien V30062026" (2026-09-11)

Pembandingan struktural per request (jalur Ranap & Darurat) — hasilnya:

**Identik:** Task cancel (PATCH), Task respon accepted/rejected (PATCH), Bundle Task+CarePlan
`referral-approval` (system/code/kategori/contributor v6.1), inti Pencarian Kandidat &
ServiceRequest, `Encounter.basedOn` sisi tujuan (UGD).

**Dibetulkan hari itu (`SatuSehatRujukanTrait`):**
1. Q100 ranap: item *Tindakan Medis* dikirim **tanpa `answer`** bila kriteria bukan tindakan —
   sebelumnya `valueString:""` (tak sah FHIR; bisa terbaca "dua kriteria terisi" → kandidat
   kosong tanpa pesan, sejalan info grup UAT Kebon Jati: jawaban kosong tak dihitung terisi).
2. Pra permintaan jalur IGD kini memuat `Task.input` *Management procedure* 119270007 →
   385868005 (sebelum primary-diagnosis), persis contoh Darurat; fungsi menerima `jalur`,
   ketiga panel FHIR mengirimnya.
3. `rujukanRequest()` membuang kunci `display`/`text` berisi string kosong (rekursif) sebelum
   POST/PUT — nama kandidat/pasien/dokter/spesialisasi diisi dinamis dan bisa kosong.

**Sengaja TIDAK diikuti:** entry ke-5 bundle ranap "Task Rekomendasi" (meng-echo
`providerAtribute` kandidat) — validator pernah menolak echo itu (§3), dan bundle tanpa entry ini
sudah terbukti diterima & terbaca RS tujuan. Multi-kandidat (3 Task per bundle) tidak dipakai;
kita satu Task per kandidat terpilih.

**Belum ada contohnya di Postman:** POST ServiceRequest jalur **IGD** (berkas Darurat hanya
GET). `ServiceRequest.code 385868005` kita = ekstrapolasi dari `Task.input` IGD.

**Opsional bila ingin makin mirip:** `Task.reasonReference` + `CarePlan.addresses` dari
`satusehat.conditionIds`; `ServiceRequest.identifier insurance-subscriber` (no. kartu BPJS);
`secondary-diagnosis` (trait siap, panel belum mengisi).

## 10. Update grup 26/08–22/09/26 & validasi baru 22/09/26

### 10.1 Validasi `supportingInfo` (terbukti di staging 22/09/26)
SATUSEHAT meng-update sistem malam 15/09 ("beberapa hasil validasi + fix bug pengiriman"). Sejak
itu dua resource WAJIB menunjuk Task **`request-referral-candidate`** (Task hasil Cari Kandidat,
tersimpan di `formRujukan.taskKandidatId`):

| Resource | Pesan bila tak ada | Isi yang kita kirim |
|---|---|---|
| `CarePlan` di Bundle `referral-approval` | `supportingInfo CarePlan <id> wajib mereferensikan Task request-referral-candidate` | `supportingInfo: [{reference: "Task/<taskKandidatId>"}]` |
| `ServiceRequest` | `supportingInfo ServiceRequest wajib mereferensikan Task request-referral-candidate yang sudah tersimpan` | Task kandidat + Task persetujuan (`taskApprovalId`) |

Payload ServiceRequest RSIA Sentosa yang dibagikan 21/09 memuat bentuk yang sama, ditambah
`Condition/<id>` berlabel "Diagnosa Rujukan" di `supportingInfo` (kita mengirim Condition lewat
`reasonReference`).

**Jebakan utama — penolakan datang sebagai sukses HTTP.** Bundle dibalas **200** dan POST
ServiceRequest **201**, tapi isinya `transaction-response` yang entrinya `400 Bad Request` +
OperationOutcome. Entri yang ditolak tetap membawa `location`/`resourceID` yang **tidak pernah
tersimpan**. Memungut id itu membuat langkah berikutnya mentok `reference target(s) not found`
dan status persetujuan terbaca 404 ("tidak terverifikasi"). Karena itu:
- `rujukanEntriBundleGagal($body)` memeriksa tiap `entry[].response.status`; bukan 2xx =
  gagal, id tidak disimpan, toast "DITOLAK SATUSEHAT — <alasan>" (ekor `; resource=…
  sisrute_operation=…` dibuang, jejak lengkap tetap di `web_log_status`).
- Pemeriksaan ini dijalankan SEBELUM menyimpulkan "nomor rujukan tak terbit" — penolakan
  validasi bukan gangguan pusat.
- `batalkanTugas()` menganggap balasan 404 "not found" dan 400 "Resource not found Task/<id>"
  (RuleNumber 20007, sejak 01/01/27) sebagai bersih, supaya Kirim Ulang Tugas tidak terkunci oleh
  id Task yang tak pernah ada. CarePlan-nya ikut dilepas.
- Sesudah kirim tugas, Task dibaca ulang (`rujukanBacaTask()`). Pencarian kosong = "tidak
  ditemukan", bukan gangguan: id dicatat di `taskIdTidakDitemukan`, panel tidak menulis
  "terkirim", dan Kirim Rujukan ditahan sampai Kirim Ulang Tugas. Task disensor consent atau
  balasan 5xx TIDAK dianggap hilang.
- Balasan ServiceRequest yang SUKSES tetap berupa resource `ServiceRequest` biasa berisi
  `referral-number-satusehat` (terbukti 10/09) — pembacaan nomornya tidak berubah.

Semuanya berlaku di ketiga panel FHIR (RJ/UGD/RI).

### 10.2 ServiceRequest menunggu persetujuan (422, 22/09/26)
`ServiceRequest IGD ke Organization <id> belum bisa dibuat karena belum ada Task
referral-approval-request yang diterima faskes tersebut: Task <id> … (status requested)`.
Server kini menegakkan urutan tugas → DITERIMA → rujukan. Panel memblokir sebelum kirim (§7.4b).

### 10.3 Aturan & jawaban resmi lain
- **Batas jawaban IGD 15 menit** (07/09): tanpa jawaban dalam 15 menit, perujuk boleh mengirim
  ke faskes lain. Tidak ada auto-cancel; "mekanismenya akan diatur dari SATUSEHAT".
- **Kirim ulang ke faskes lain = satu CarePlan** (21/09) — diterapkan dengan fallback, lihat §7.5.
- **Wilayah lokus**: mapping rujukan RJ dikunci ke area piloting; tujuan di luar lokus →
  `PPK Dirujuk tidak ditemukan di Satu Sehat` (16/09). Diagnosa yang kompetensinya tak ada di
  wilayah itu (contoh M75.5 di Tulungagung, 10/09) → "tidak mengandung Faskes Rujukan"; coba
  diagnosa lain.
- **ICD-9 menentukan strata**: J15.9 = strata dasar, tetapi kriteria *Tindakan Medis* ICD-9
  33.22 = madya — saat kriteria Tindakan Medis, yang dipakai mencari kandidat adalah ICD-9-nya (04/09).
- **Identitas**: bayi/anak memakai NIK ibu; pasien tanpa identitas memakai pola Mr. X yang sudah
  ada (28/08). NIK tak ditemukan: satusehat.kemkes.go.id/platform/docs/id/complaint-channel/nik-not-found/
- **Kotak masuk sisi tujuan** (12/09): nama pasien ada, diagnosa diambil dari resource `_include`;
  tanggal lahir & jenis kelamin TIDAK tersedia.
- **Format cetak surat rujukan Kepmenkes** (27/08) berlaku untuk SEMUA rujukan, termasuk yang
  lewat bridging; sudah diterapkan (§8).
- `occurrenceDateTime` pakai **UTC+0** (saran 26/08) — kita sudah (`Carbon::now('UTC')`).

### 10.4 Whitelist IP BPJS dev (02–03/09)
Akses dev BPJS (`apijkn-dev`, `dvlp`) kini hanya dari IP publik yang di-whitelist lewat Form
Pengajuan Akses Bridging SIM ke TI KC wilayah (Tulungagung: "Icha bpjs kepwil"). Whitelist **per
IP, bukan per cons-id**; IP harus dedicated (bukan dinamis). IP dev vendor di-whitelist sementara
3 bulan. Tidak di-whitelist = **timeout/connection refused**, BUKAN HTTP 500. Produksi saat ini
belum mensyaratkannya. Aturan 31/12/26: `develop` dan branch fitur lewat proxy VPS
(`BpjsHttp`, lihat `docs/bpjs-whitelist-ip-proxy.md`); `main` (production) langsung, tanpa kode proxy.
HTTP 500 cepat dari dev = server BPJS sendiri sedang bermasalah (22/09: "masih dalam proses
pengecekan tim internal").

### 10.5 Mitra uji yang aktif menjawab (staging)
Untuk menembus §10.2 dibutuhkan RS tujuan yang benar-benar menerima. Yang meminta dikirimi
rujukan RANAP/IGD dan terbukti cepat menerima: **RSIA Sentosa Makassar — Org 100028369,
provinsi 73, kota 7371** (09/09 & 21/09). Pilih wilayah Sulawesi Selatan / Kota Makassar saat
Cari Kandidat, lalu minta accept di grup. Satu-satunya RS lain yang terbukti menerima di grup:
RS Al-Islam Bandung (16/09, vendor teraMedik). RS Universitas Hasanuddin (100028071) dan RSUP
Dr. Wahidin Sudirohusodo (100025592) baru DIMINTA menerima (18/09); jawabannya tidak tercatat.

### 10.6 Proses & kanal
- **UAT Rawat Inap & Gawat Darurat mandiri** (11/09): isi skenario (Google Docs
  `1S6mb7imviHyqP1_KVn7UB8495cGObhjB`) lalu kirim form https://forms.gle/dgCzayP22sW5LkYa8;
  sesuai skenario = modul RI/IGD dinyatakan selesai.
- **Lapor kendala** (sejak 17/09): https://s.id/LaporKendalaSatusehatRujukan — sertakan jenis
  pelayanan, alur (RS A ➡️ RS B), wilayah, kriteria. Laporan lewat chat tidak lagi jadi jalur utama.
- **Progres pengembangan**: spreadsheet `1i8bshkRbPX27zQ-1X4SpMP7qWITM1D0XpmmV3Xy0Wi0`, diperbarui
  sebelum tiap checkpoint.
- Dokumen acuan tidak berubah: Playbook tetap **v6.1**, Postman tetap **V30062026**.

## 11. Update BPJS 16/11/26 — Kelompok Layanan & id baru (Rawat Jalan)

Sumber: grup WA 16/11/26 10.39 + Postman "Satu Sehat Rujukan Rumah Sakit (VCLAIM)" (export s/d 16/11).
Tujuan: membuka RS strata di atasnya bila kapasitas RS sesuai kebutuhan sudah melewati threshold.

| Perubahan | Di kita (branch feat/rujukan-antar-rs; panel BPJS RJ, UGD, RI — `⚡rm-rujukan-kompetensi-{rj,ugd,ri}-actions`, isi identik) |
|---|---|
| `GetFaskesRujukan` + `IdKelompokLayanan` (int; diteruskan ke SATUSEHAT sbg header `X-BPJS-Requested-Referral-Group`) | `cariFaskes()` mengirim bila terpilih; pilihan dari `muatKelompokLayanan()` saat Ambil Kriteria |
| `Rujukan/Insert` → `satuSehatRujukan.idKriteriaRujukan` + `idFaskesRujukan` | WAJIB: kosong = `kirimRujukan()` menolak dan meminta Muat Ulang Kriteria / Cari Faskes. Keduanya di puncak `response`: `idFaskesRujukan` sejajar `count`/`list` (contoh grup 29/10/26), `idKriteriaRujukan` sejajar `kriteriaRujukan`/`JejaringWilayah` (tangkapan layar grup 03/12/26, `IMG-20261203-WA0121.jpg`). Keduanya contoh dev; contoh response di Postman masih versi lama tanpa id |
| 8 endpoint `GET /Referensi/...` (strata, kelompoklayanan, kelompoklayanan/diagnosa/{icd}, prosedur/kelompoklayanan/{id}, strata/diagnosa/..., strata/prosedur/..., spesialis/..., subspesialis/...) — method ID 21010–21017 | baru `kelompoklayanan/diagnosa/{icd}` (`SisruteTrait::sisrute_get_kelompok_layanan_diagnosa`) |

- **WAJIB sejak info checkpoint 30/11/26** (slide "24 kelompok layanan kompetensi wajib") untuk rujukan
  **Rawat Jalan & Rawat Inap**: panel BPJS RJ/UGD/RI (`IdKelompokLayanan`) dan panel FHIR RJ/UGD/RI bila tujuan
  `ranap` (`Task.input` TK000562). Cari Faskes/Kandidat ditolak bila belum dipilih. **Rujukan Gawat Darurat
  (jalur `igd`) TIDAK memakainya** — keputusan user 30/11/26: field disembunyikan & tidak dikirim, walau contoh
  Postman V30062026 Rawat Darurat masih memuat TK000562. Daftar & saran diambil dari API lewat `App\Support\RujukanKelompokLayanan` (per diagnosa;
  tak terpetakan → 400 "Data tidak ditemukan" → daftar lengkap `/Referensi/kelompoklayanan`, pilih manual).
- **Dev 30/11/26: `/Referensi/*` sudah 200** dengan header standar VClaim. Bentuk: `response.list[{id, nama}]`.
- **Nomor kelompok BPJS bisa berganti.** Dev 30/11/26: 2 = Kulit, 18 = Uronefro; dev 23/12/26: 2 = Paru, 3 = Uronefro
  (kini sama dengan urutan Playbook). **Nomor produksi belum dicek.** Panel FHIR menerjemahkan lewat
  `RujukanKompetensiOptions::KODE_SATUSEHAT_DARI_ID_BPJS`; nomor DAN nama dari BPJS harus
  sama dengan tabel itu. Beda = tidak diisi, panel menampilkan "Nomor kelompok BPJS berubah" → edit tabelnya dari
  `/Referensi/kelompoklayanan`.
- Riwayat: 16/11 masih OPSIONAL; 401 di bawah ini sudah tak terjadi per 30/11.
- **Dev 16/11/26: `/Referensi/*` membalas 401 "Missing authentication headers"** — terbukti karena header `X-Authorization` (gaya PCare) wajib: dikirim kosong → "Authorization tidak valid.". Header yang sama
  sukses di `/Rujukan/GetSpesialistik`. Postman memakai header `X-Authorization` (gaya PCare) — perlu dikonfirmasi
  ke BPJS apakah RS butuh header itu / method ID belum aktif untuk cons-id kita. Panel tetap jalan tanpa kelompok.
- Postman tidak memberi contoh response `/Referensi/*` → parser menerima beberapa nama kunci
  (`idKelompokLayanan|IdKelompokLayanan|id`, `namaKelompokLayanan|nmKelompokLayanan|nama|display`). Cek ulang
  begitu respons nyata didapat.
- Alternatif sumber yang sama: sheet mapping ICD-10/ICD-9 → kelompok layanan (Google Drive grup, 13/11; masih
  bisa berubah, perubahan diumumkan lewat Pusdatin).
- Lain-lain grup 29/10–16/11: lokus piloting = Kota Bandung, Kota Makassar, Muara Enim, **Tulungagung**;
  simulasi RJ 18/11; `Task.output.type` kini `candidate-referral-facility` (parser kandidat FHIR kita tak bergantung kode ini).
- **Jawaban grup 16/11 (11.16–11.46):** ID Kelompok Layanan **1–24**; strata **1 Dasar · 2 Madya · 3 Utama · 4 Paripurna**
  **tidak dikirim** (diturunkan BPJS dari kelompok layanan + kriteria; pembukaan strata di atasnya ditangani backend
  dalam satu hit). Urutan: diagnosa dulu → kelompok layanan (bisa lebih dari satu, petugas memilih).
  `idKriteriaRujukan`/`idFaskesRujukan` = UUID dari response GetKriteria/GetFaskes, dilampirkan saat simpan.
  `namaKabupaten` jangan kosong. Template cetak final rajal BPJS: `rujukan-vclaim-1001R0160526B000001.pdf`.

### 11.1 Setelan production — go live RBKP 1 Jan 2027

Sumber: PDF BPJS "Persiapan Go Live RBKP Faskes Bridging" (Des 2026), hal. 5–7 & 9–11. Alamat diganti
31/12/26, berlaku 01/01/27.

| Setelan | Nilai production |
|---|---|
| `SISRUTE_URL` | `https://apijkn.bpjs-kesehatan.go.id/vclaim-sisrute-rest/` (garis miring akhir boleh ada/tidak: `SisruteTrait::urlSisrute()`) |
| `SISRUTE_CONS_ID` / `SECRET_KEY` / `USER_KEY` | kredensial VClaim production yang sudah ada. PDF: ConsID & SecretKey tetap, tanpa pengajuan baru, hak akses ditambahkan BPJS Pusat. PDF tidak menyebut `user_key`; dianggap ikut yang ada |
| `VCLAIM_URL` | **tidak diganti** (`…/vclaim-rest`); hanya katalog Rujukan RBKP + Referensi yang pindah alamat |

- **`/api/v1.0` BELUM PASTI.** PDF tidak mencantumkannya untuk production, padahal development memakainya
  (hal. 10) dan di dev alamat tanpa itu berbalas 404. Kode sengaja tidak menambahkannya sendiri. Pastikan saat uji
  cepat: semua endpoint 404 → tanyakan ke BPJS / coba `…/vclaim-sisrute-rest/api/v1.0` di `SISRUTE_URL`.
- **Sistem → Pengaturan Integrasi (tabel `RSMST_INTEGRASIS`) menimpa `.env`.** Bila grup BPJS SISRUTE pernah
  diisi di sana (mis. alamat dev), mengubah `.env` saja tidak berpengaruh: ubah di layar itu.
  Sesudah mengubah `.env`, jalankan `php artisan config:clear` bila config di-cache.
- **Uji cepat production** (PDF hal. 11): Kelompok Layanan muncul → Ambil Kriteria → Cari Faskes, lalu pastikan
  layanan VClaim lama (peserta, SEP) tetap normal. Cocokkan juga nomor Kelompok Layanan production (lihat atas).
- Bila gagal, kirim ke BPJS: kode faskes, endpoint, waktu, request & respons (tanpa SecretKey), kode & pesan error.
  Selama bridging belum jalan, rujukan diterbitkan di aplikasi VClaim (PDF hal. 12).
