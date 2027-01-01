---
name: rujukan-kompetensi
description: Model integrasi & FAQ Rujukan Berbasis Kompetensi (SRBK/SISRUTE) — arsitektur RJ via vclaim-sisrute-rest vs RI/IGD langsung FHIR SATUSEHAT, urutan endpoint, aturan payload (kriteria tepat satu, linkId dinamis, ICD-10 3/4-karakter), dan katalog error→penanganan. WAJIB dibaca sebelum menulis/mengubah kode rujukan kompetensi (SisruteTrait, komponen EMR rujukan) atau saat call SISRUTE ditolak/error.
---

# Rujukan Berbasis Kompetensi (SRBK)

Rujukan lengkap + katalog error penuh: **`docs/rujukan-kompetensi.md`** (hasil studi 15.8k baris
chat grup resmi BPJS×Kemkes 10 Apr–22 Sep 2026; temuan terbaru di §10). Skill ini = model
integrasi + FAQ tersering.

## 1. Model integrasi (JANGAN tertukar jalur)

| Jalur pasien | Mekanisme | Yang kirim ke SATUSEHAT |
|---|---|---|
| **RJ (rawat jalan)** | BPJS `vclaim-sisrute-rest` | **BPJS** (kita TIDAK kirim bundle FHIR) |
| **RI & UGD** | Langsung SATUSEHAT FHIR: Task → CarePlan → ServiceRequest | **Kita** (tanpa rujukan VClaim sama sekali) |
| Alih rawat RJ→UGD/RI | `kdStatusPulang:"4"` + `rujukLanjut.khusus` | BUKAN `kodeSubSpesialis:"IGD"` (ditolak) |
| Rujukan khusus (HD, thalasemia, dll) | Alur VClaim lama | Bukan SRBK |

Urutan endpoint RJ: `GetKriteriaRujukan` → `GetFaskesRujukan` → `Rujukan/Insert`
(+ `Rujukan/Delete` pakai HTTP method **DELETE**, `GetSpesialistik` untuk master).

**Dua sisi, jangan tertukar.** Sisi PERUJUK (kirim) ada di panel EMR RI/UGD/RJ; sisi
FASKES TUJUAN (kotak masuk) ada di layar tersendiri `/rujukan/masuk`. Pemantauan hasilnya
ada di `/rujukan/keluar` — dua tab, karena sumbernya memang dua: tab Ranap & Gawat Darurat
dari `Task?requester=` (API), tab Rawat Jalan dari DB lokal (node `rujukanKompetensi`,
jalur BPJS tidak membentuk Task). Nama berkas menyebut ARAH (`rujukan-masuk` /
`rujukan-keluar`), bukan aktivitas, supaya tidak tertukar:

| Peran | Endpoint | Ada di |
|---|---|---|
| Perujuk kirim tugas | POST Bundle Task+CarePlan `referral-approval` | `rujukanBundleApproval()` |
| **Tujuan baca kotak masuk** | `GET Task?owner=<org kita>&code=referral-approval-request&_include=Task:based-on` | `rujukanTaskMasuk()` |
| **Tujuan menjawab** | `PATCH Task/<id>` json-patch: status `completed` + output `accepted`/`rejected` | `rujukanTaskRespon()` |
| Perujuk baca keputusan | `GET Task?code=referral-approval-request&requester=<org perujuk>` (+`&encounter=` sah sbg filter) | `rujukanTaskByRequester()` → `/rujukan/keluar` tab 1 |
| Perujuk lihat rujukan RJ | — (tak ada endpoint BPJS "rujukan keluar saya") | DB lokal `datadaftarpolirj_json.rujukanKompetensi.hasil` → `/rujukan/keluar` tab 2 |

**Sesudah disetujui, pasiennya belum tentu datang.** Persetujuan menyimpan *janji* di
`RSTXN_RUJUKANMASUKS` (`RujukanMasukTrait`, `TASK_ID` UNIK = idempotensi ditegakkan DB),
bukan kunjungan. Saat pasiennya tiba, tombol **Rujukan Masuk** di toolbar `/ugd/daftar`
membuka daftar janji yang ditunggu → form Pendaftaran UGD terisi sendiri; janji ditandai
terpakai SETELAH kunjungan tersimpan. Pencocokan pasien HANYA lewat
`RSMST_PASIENS.PATIENT_UUID` (nama tak bisa: `Patient/<ihs>` cangkang, NIK di-mask) —
tidak ketemu itu WAJAR (baru 4,7% terisi), petugas mencari manual dan IHS-nya ditulis
balik. Detail & jebakannya di docs §3.2.

**`Encounter.basedOn` rujukan masuk** diisi sendiri: ServiceRequest-nya dicari tepat
sebelum Encounter dibuat (`based-on=CarePlan/<rencanaId>`, cadangan `subject=Patient/<ihs>`
lalu disaring) — hanya kecocokan pada CarePlan/Task permintaan yang diterima, kecocokan
lemah ditolak. Belum terbit → Encounter tetap dikirim tanpa basedOn (menambal belakangan
butuh PUT Encounter, belum ada). Jalur UGD saja untuk sekarang.

Env: `SISRUTE_URL/CONS_ID/SECRET_KEY/USER_KEY/KDPPK` (dev: CID 8334, faskes 0184R006
MADINAH JST). Signature/header = pola VClaim persis; cons-id SISRUTE terdaftar TERPISAH
dari cons-id vclaim biasa. Semua call wajib `timeout(8)->connectTimeout(3)` + try/catch
(lihat prinsip di docs §5): outage upstream adalah kondisi normal.

## 2. Aturan payload yang paling sering bikin salah

1. **Kriteria rujukan: isi TEPAT SATU** dari Terapi / Tindakan Medis / Upaya Diagnosis
   (validasi ketat sejak Jul 2026). Teks harus persis; Tindakan Medis = `valueString`
   berisi ICD-9-CM valid & sesuai diagnosa (menentukan kandidat!).
2. **`linkId` kriteria DINAMIS per ICD-10** — selalu fetch ulang dari GetKriteriaRujukan,
   jangan hardcode/cache lintas diagnosa. Bisa berbentuk gabungan koma ("51947,69587").
   **Berlaku juga di jalur FHIR ranap**: linkId + teks Q100 diambil dari Questionnaire balasan Task
   Pra Permintaan (`rujukanKriteriaRanapDariPraPermintaan()`); IGD saja yang tetap `000001–000005`.
   Salah linkId = **201 berisi OperationOutcome** → cek `rujukanOperationOutcomeGagal()`.
3. **ICD-10 pilih kode paling rinci** (`A02.0`), tapi kode induk 3-karakter TIDAK
   selalu ditolak: `N40` terbukti diterima SISRUTE 2026-09-11 → 6 panel rujukan pakai
   `:blockHeader="false"` + regex `^[A-Z][0-9]{2}(\.[0-9]{1,2})?$` (dilepas SEMENTARA).
   Kode induk ber-anak (E11) bisa berbalas "tidak mengandung kriteria" → rinci.
   Awas 288 icdx kembar (skill diagnosa-flow).
4. **Dua format tanggal dalam satu alur**: `estimasiRujuk` = `dd-mm-yyyy`;
   `tglRujukan`/`tglRencanaKunjungan` = `yyyy-mm-dd`. Estimasi boleh hari ini.
5. `kodeFaskesSatuSehat` = kode numerik 9-digit **production** (bukan UUID, bukan staging),
   konsisten dengan cons-id.
6. **`ppkDirujuk` (BPJS) ↔ `kdppkSatuSehatTujuanRujukan` (SATUSEHAT) wajib RS yang sama** —
   ambil pasangan `bpjs-code`+`kemkes-code` dari extension `providerAtribute` kandidat.
   `bpjs-code` bisa string `"null"` (RS non-BPJS) → jangan tawarkan untuk rujukan BPJS.
7. **Insert TIDAK memvalidasi tujuan ∈ kandidat** — UI wajib mengunci pilihan ke hasil
   GetFaskesRujukan.
8. **Sukses = ada identifier `referral-number-satusehat`** di response; tidak ada = GAGAL
   walau resource terbentuk. Nomor SATUSEHAT + BPJS **wajib tersimpan di DB** (syarat UAT).
9. Jalur FHIR langsung (RI/UGD): `Task.identifier.value` **unik SETIAP POST termasuk retry**
   (reuse = response tanpa `contained`/`output`, menyesatkan); `Task.owner` = Organization
   **tujuan**; jangan meng-echo extension `providerAtribute` ke Task yang dikirim;
   jejaring wilayah pakai `valueCoding` (bukan `valueString`); kode wilayah tanpa titik.
10. Simpan **payload + response mentah** tiap call di node JSON — bukti wajib saat lapor
    Issue Tracker, sekaligus audit.
11. **`CarePlan.category` menentukan LAYANAN yang diminta**, dan itu satu-satunya beda bundle
    ranap vs gawat darurat: ranap `736353004` *Inpatient care plan* (SNOMED), IGD `TK000068`
    *Emergency care plan* (terminology.kemkes). Salah kategori = permintaan masuk ke antrean
    yang keliru di RS tujuan. Nama pasien, keterangan klinis, dan layanan **hanya ada di
    CarePlan**, bukan di Task — makanya kotak masuk wajib `_include=Task:based-on`.
12. Nama RS perujuk tidak ikut di `Task.requester` → `GET Organization/<id>` + cache;
    **jangan cache kegagalan** (gangguan sesaat bisa mengosongkan kolom seharian).
13. **`encounter.reference` beda bentuk antar endpoint, jangan diseragamkan:**
    `GetFaskesRujukan` pakai `"Encounter/<uuid>"`, tapi `Rujukan/Insert`
    (`satuSehatRujukan.encounter.reference`) pakai **UUID polos** — prefix di Insert
    menghasilkan `Encounter/Encounter/<uuid>` dan ditolak.
14. **Field `display` dilarang memuat tag HTML** (`<br>`, `<b>`) — teguran SATUSEHAT 20/08/26.
15. **Sisi TUJUAN: `Encounter.basedOn` wajib menunjuk ServiceRequest rujukan** saat membuat
    kunjungan untuk pasien rujukan masuk (aturan 19/08/26). Didukung
    `EncounterTrait::buildBaseEncounterPayload()` via `serviceRequestId`.
16. **`No consent available` pada CarePlan kotak masuk = NORMAL, bukan cacat.** Detail klinis
    baru terbuka setelah permintaan DISETUJUI (dikonfirmasi 21/08/26); Task `cancelled` tidak
    pernah terbuka. Konsekuensinya keputusan setuju/tolak memang diambil tanpa data klinis —
    itu isu desain sisi Kemkes, tak bisa diakali klien. Lihat `docs/rujukan-kompetensi.md` §4.1.
    Yang TETAP tidak tersedia: nama pasien (`Patient/<ihs>` cangkang, NIK ter-mask,
    `CarePlan.subject` tanpa `display`).

## 2b. Skenario UAT FKTL v1.0 — apa yang diuji

Hanya **Rawat Jalan**: Kriteria → Faskes → Post → Delete. Jalur FHIR IGD/Ranap TIDAK diuji.

| TC | Skenario | Di kita |
|---|---|---|
| TC01 | Kemampuan layanan dari diagnosa | `sisrute_get_kriteria_rujukan()` |
| TC02 | Daftar faskes + **pencarian** ICD-9 bila kriteria "Tindakan Medis" | `sisrute_get_faskes_rujukan()`; ICD-9 lewat `lov.procedure` |
| TC03 | Kartu BPJS / IHS pasien / encounter = pasien SAMA | `pasienTidakCocok()` sebelum Insert |
| TC04 | Terbit No VClaim + No SATUSEHAT (tipe penuh) | `sisrute_insert_rujukan()`, `tipeRujukan='0'` |
| TC05 | Hapus kunjungan | `sisrute_delete_rujukan()` |

**TC01 tertahan** sampai BPJS memetakan PPK `0184R006` ↔ SATUSEHAT `100027469` di dev;
TC02–TC05 semuanya bergantung padanya. Detail: `docs/rujukan-kompetensi.md` §4.2.

## 2c. Jalur FHIR Ranap/IGD — aturan Playbook v6.1 (21 Agu 2026)

Acuan: `docs/rujukan-kompetensi.md` §7. Sumber tunggal terminologi: `App\Support\Options\RujukanKompetensiOptions`.
Katalog **clinical-speciality LENGKAP** (307 kode, sheet SATUSEHAT 03/06/26, disalin 22/09/26) sudah
di `CLINICAL_SPECIALITY` + `CLINICAL_SPECIALITY_INDUK` — JANGAN menambah kode dengan menebak; perbarui
dari sheet (docs §6).

1. **`CarePlan.contributor` = Fasyankes PERUJUK** (kita), bukan tujuan. Ini perubahan v6.1;
   v6.0 dulu menyebut Fasyankes Rujukan. Kode kita sudah benar — jangan "diperbaiki" balik.
2. **Satu CarePlan hanya untuk SATU ServiceRequest.** Reuse ditolak
   (`CarePlan dengan identifier '…' sudah ada`). Karena itu `identifierCarePlan` WAJIB
   `Str::uuid()` baru tiap kirim — sekelas aturan Task.identifier unik.
3. **`occurrenceDateTime` = tanggal RENCANA kunjungan di faskes tujuan, bukan `now()`.**
   Pakai `rujukanTanggalRencanaIso()`; parser wajib `checkdate()` karena
   `Carbon::createFromFormat` menggulung tanggal mustahil (`31/02` → 3 Maret) tanpa melempar.
4. Tiga variabel **opsional** — kosong = JANGAN dikirim, bukan dikirim kosong:
   `Task.input` TK000562 **Kelompok Layanan** (Lampiran 4; salah pilih = kandidat tersaring
   keliru tanpa pesan error), `ServiceRequest.performerType`, `ServiceRequest.reasonReference`
   (→ `Condition` yang SUDAH terkirim; mengarang reference = `reference_not_found`).
5. **`performerType` belum bisa dipetakan penuh** — sheet "HealthcareProfessional ECL" belum
   dibagikan; satu-satunya kode terbukti diterima `39677007 Internal medicine specialist`.
   JANGAN menebak kode SNOMED occupation lain (edisi SATUSEHAT tertinggal + risiko salah
   catat tenaga kesehatan). Lengkapi `RujukanKompetensiOptions::PERFORMER_TYPE` setelah sheet didapat.
6. **Rawat Jalan TIDAK punya accept/reject** — hanya IGD & Ranap (konfirmasi grup 22/08/26).
7. `PUT ServiceRequest` didukung untuk revisi rujukan terkirim (belum dipakai di repo).
8. **Tugas Rujukan ≠ Rujukan.** Bundle Task+CarePlan hanya MENANYAKAN kesediaan; ServiceRequest
   barulah rujukan resmi (terbit Nomor Rujukan Nasional). Sebelum ServiceRequest, baca ulang
   `Task.output` dari server: `rejected` → **blokir**, belum dijawab → **blokir juga** (sejak
   22/09/26 SATUSEHAT sendiri menolak 422 "belum ada Task referral-approval-request yang
   diterima faskes tersebut"; dulu cukup diperingatkan). Hanya status TAK TERVERIFIKASI
   (gangguan koneksi) yang dibiarkan lewat — server yang memutuskan. Gagal baca → pakai
   catatan terakhir, jangan menghapus `rejected` yang sudah diketahui.
9. **Validasi `supportingInfo` (22/09/26):** CarePlan bundle approval DAN ServiceRequest wajib
   menunjuk Task `request-referral-candidate` (`taskKandidatId`). Penolakannya datang sebagai
   Bundle ber-HTTP 200/201 yang entrinya 4xx — selalu cek `rujukanEntriBundleGagal()`.

## 3. FAQ / katalog error tersering

| Gejala | Penyebab sebenarnya | Aksi |
|---|---|---|
| `Unauthorized! You are not registered for this service!` | Cons-id belum didaftarkan service SISRUTE / expired | Ajukan aktivasi ke BPJS (bukan bug kode) |
| `Index was out of range...` (500) | Mapping faskes BPJS↔SATUSEHAT belum ada, atau `kodeFaskesSatuSehat` salah | Verifikasi kode 9-digit; lapor minta mapping |
| `Response API Satu Sehat tidak mengandung Kriteria/Faskes Rujukan` (500) | ICD-10 induk / wilayah belum termapping / org belum terdaftar / gangguan upstream | Cek ICD-10 4-char dulu → retry; kalau massal = upstream |
| Response kandidat tanpa `output` | Memang tidak ada kandidat (diagnosa dinilai mampu ditangani sendiri) | Tampilkan info, bukan error |
| `linkId ... tidak valid, linkId valid: ...` | Kriteria basi/hardcode | Re-fetch GetKriteriaRujukan |
| `hanya boleh mengisi salah satu dari...` | >1 kriteria terisi | UI paksa tepat satu |
| `PPK ... tidak ditemukan di pemetaan` / `Tujuan Rujukan tidak sesuai dengan PPK` | Pasangan kode BPJS↔SATUSEHAT beda RS / belum termapping | Pakai pasangan dari kandidat |
| `PPK Dirujuk tidak ditemukan di Satu Sehat` (RJ) | Tujuan di luar wilayah lokus piloting | Pilih RS di wilayah lokus |
| 422 `ServiceRequest … belum ada Task referral-approval-request yang diterima` | RS tujuan belum MENERIMA (status `requested`) | Tunggu + Cek Status; panel memblokir lebih dulu |
| `Gagal mendapatkan nomor Rujukan Satu Sehat` (400) | Upstream gagal menerbitkan nomor (kambuhan Jul–Agu 2026) | Simpan bukti, retry nanti; tak ada workaround klien |
| `Value ... too large or too small for a Decimal` (500) | Bug sisi pusat (gel. 11/08/26) | Tunggu perbaikan |
| `Found duplicate: Task (20002)` | identifier di-reuse | UUID baru tiap POST |
| `supportingInfo CarePlan … wajib mereferensikan Task request-referral-candidate` (entri Task 400, **Bundle tetap HTTP 200**) | Aturan staging 22/09/26, belum ada di Postman V30062026 | CarePlan bundle approval `supportingInfo → Task/<taskKandidatId>`; cek tiap `entry[].response.status` via `rujukanEntriBundleGagal()` — entri ditolak tetap membawa `resourceID` palsu |
| `supportingInfo ServiceRequest wajib mereferensikan Task request-referral-candidate yang sudah tersimpan` (POST ServiceRequest **201 berisi Bundle** entri 400) | Aturan yang sama untuk ServiceRequest | `supportingInfo` = Task kandidat + Task persetujuan; cek entri Bundle SEBELUM menyimpulkan "nomor tak terbit" |
| `reference target(s) not found: Task/<id>` saat ServiceRequest | `taskApprovalId` tersimpan dari entri bundle yang DITOLAK (Task tak pernah ada) | Kirim Ulang Tugas: batal yang berbalas 404 not found, atau 400 `Resource not found Task/<id> (RuleNumber 20007)` (01/01/27), dianggap bersih lewat `rujukanTaskTidakAda()` |
| PATCH batal Task → **HTTP 200** berisi OperationOutcome `duplicate … sisrute_operation=send_task sisrute_status=409` | Bug pusat (23/09/26): FHIR sudah `cancelled`, tapi pembatalan diteruskan ke SISRUTE sebagai CREATE → tugas di kotak masuk RS tujuan bisa tetap `requested`. Sekelas dengan issue tracker #6 (ServiceRequest → `CarePlan dengan id … sudah ada` 409, "sedang diperbaiki") & #11 (Task baru → `patch_task` 404): lapisan penerus FHIR→SISRUTE salah memilih create/update. Bukan payload kita: log `web_log_status` → batal 27–28/08 BERSIH (balas Task `cancelled`), sejak 22/09 22:19 SETIAP batal kena ini, baik Task dari bundle Task+CarePlan maupun Task-saja — muncul bersamaan dengan penerus SISRUTE baru (22/09) | `batalkanTugas()` tetap membersihkan id + toast KUNING minta kabari RS tujuan; lapor ke kanal kendala. Hindari kirim-batal berulang saat uji |
| 429 `Rate limit quota violation` | Kuota staging habis | Hemat panggilan; lapor |
| **Error identik di ≥2 endpoint** | Hampir pasti gangguan jaringan SATUSEHAT | Tampilkan hint "gangguan pusat"; JANGAN debug payload |
| `404 Transaksi tidak dapat diproses. Silakan coba lagi nanti.` | **Consumer ID expired/belum aktif** — bukan endpoint/payload salah | Koordinasi TI BPJS kantor wilayah; jangan debug body |
| 404 `{"metadata":{"message":"Not Found","code":404}}` di SEMUA endpoint RJ, payload sama dgn yang dulu sukses | **Base URL berubah** (07/10/26): kini `…/vclaim-sisrute-rest/api/v1.0` | Perbarui `SISRUTE_URL` di `.env` tiap server (+ `config:clear` bila di-cache); kode tak perlu diubah |
| `dokter tidak valid` saat `postKunjungan` | Bukan `kdDokterSatuSehat` — **kode dokter BPJS** di faskes itu belum ada | Lengkapi pemetaan dokter BPJS, bukan IHS-nya |

Sumber lampiran (Postman V30062026, **Playbook v6.1**, Skenario UAT FKTL/FKTP ver 1.0, sample JSON):
`~/Downloads/Chat WhatsApp dengan SATUSEHAT Rujukan X PCare X VClaim/` — export terbaru
s/d **22/09/26** (15.852 baris; folder `(1)`/`(2)` lama sudah diganti). Skenario UAT **Ranap &
Darurat** hanya berupa tautan Google Docs; UAT-nya mandiri lewat form (docs §10.6).

## 4. Kanal & mitra uji (per 22/09/26)

- **Lapor kendala**: https://s.id/LaporKendalaSatusehatRujukan (jenis pelayanan, alur RS A➡️RS B,
  wilayah, kriteria) — bukan lagi lewat chat.
- **UAT Ranap & IGD mandiri**: isi skenario lalu https://forms.gle/dgCzayP22sW5LkYa8.
- **RS tujuan yang aktif menerima di staging**: RSIA Sentosa Makassar (Org 100028369, prov 73,
  kota 7371) — pakai untuk menembus 422 "belum ada Task … yang diterima".
- **Satu kunjungan = SATU CarePlan, yang berganti hanya Task** (21/09): `carePlanId` TIDAK dikosongkan
  saat Task ditolak/dibatalkan (kecuali sudah melahirkan ServiceRequest); penanda "ada tugas" =
  `taskApprovalId`. `rujukanKirimTugas()` mengirim Bundle Task-saja (`basedOn: CarePlan/<carePlanId>`)
  bila `hashIsiCarePlan` sama; ditolak server → otomatis CarePlan baru + toast alasan. Tugas ditolak
  tidak dibatalkan (final), orgId-nya masuk `orgIdMenolakList`. Bentuk Task-saja BELUM pernah
  dicontohkan resmi — detail docs §7.5.
- **Batas jawaban IGD 15 menit** tanpa auto-cancel; lewat itu boleh kirim ke faskes lain.
- **Whitelist IP BPJS dev**: per IP, tak ter-whitelist = timeout (bukan 500). HTTP 500 cepat dari
  `apijkn-dev` = server BPJS sendiri sedang bermasalah.
