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

## 1b. Layanan kirim (app/Services/SatuSehat) — pola baru, dipakai tombol & antrean

Logika kirim dipindah dari kartu Volt ke kelas layanan (mulai Encounter RJ: `Rj\KirimEncounterRj`,
dasar `Rj\LayananKirimRj`, hasil `HasilKirim`). Kartu hanya memanggil layanan lalu toast. Aturan wajib:
- **Kunci** `satusehat:RJ:{rjNo}:{langkah}` di `Cache::store('database')` (CACHE_LOCKS) — BUKAN Redis,
  supaya tombol manual tetap jalan saat Redis/antrean mati. Kunci dipegang → `HasilKirim::terkunci`.
- Keputusan kirim dari JSON yang dibaca SESUDAH kunci didapat.
- **Simpan hanya key milik langkah** (`simpanKeyMilikLangkah`), jangan `$data['satusehat'] = $salinanLama`
  (menghapus id langkah lain bila dua pengirim berjalan bersamaan).
- **Cari dulu lewat identifier** sebelum POST; ada → pulihkan id, jangan POST ulang.
- Layanan TIDAK memanggil toast/dispatch (worker tak punya layar) — kembalikan `HasilKirim`.
- Tiap hasil `jalankanDenganKunci()` dicatat ke `RSTXN_SATUSEHAT_KIRIMS` (`StatusKirimSatuSehat`, 1 baris per
  jalur+kunjungan+langkah, ditimpa; DDL `docs/ddl-satusehat-kirim.sql`). Langkah yang memakai kunci sama
  tapi status beda (finish) memberi nama baris lewat argumen ke-3 (`'encounter-selesai'`) — samakan dengan
  kunci `KirimLangkahRj::LANGKAH`. Tampil di Monitoring Pengiriman SATUSEHAT → tab Status Kirim.
  Gagal data TIDAK dicoba ulang dan TIDAK ada penyapu (keputusan user 2026-12-19) → kirim manual.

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
- **`Observation.issued` WAJIB** (10296, mulai ditegakkan 2026-10-29). `createObservation()` mengisinya
  dari `issued` bila dikirim (lab/radiologi), selain itu = `effectiveDateTime`.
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
RJ `taskId7` → `taskId5`; UGD `taskId7` → `perencanaan.pengkajianMedis.selesaiPemeriksaan`
(task5 tak pernah dipakai UGD); RI `exitDate`. Lihat skill `bpjs-antrean-task-id`.

Status antara RJ (`arrived → in-progress`): arrived = `rjDate`; in-progress = `taskIdPelayanan.taskId4`
(dijepit ≥ rjDate). TaskId4 kosong → kartu hanya mengirim arrived (tombol jadi "Kirim Masuk Ruang");
Finish melengkapi in-progress dengan cadangan rjDate + toast peringatan. Status pengunjung baru/lama:
`App\Support\Terminologi\B01EncounterNovelty::rawatJalan()` dari JSON (`passStatus`, `kunjunganId`, `postInap`),
tersimpan di `satusehat.kebaruan`, dipasang `EncounterTrait::pasangKebaruan()` saat create & finish.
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
Tautan RJ→UGD (pola sama — TUJUAN mengecek asal): kartu Encounter UGD `RujukanIgdTrait::rujukanIgdDariRj()` cek
`rstxn_ugdbiayaselamadirjs` (`rj_no_rsugd` = UGD) → SR `3457005`/`306104004` di Encounter RJ (`satusehat.rujukanIgdId`
di JSON RJ) → Encounter UGD `basedOn`; host wajib `EmrRJTrait`. Penutupan RJ: kartu Encounter RJ `transferKeUgd()` cek `rstxn_ugdbiayaselamadirjs` → cara keluar
`B02EncounterDischargeDisposition::pindahKeIgd()` (`oth`, mengalahkan Tindak Lanjut) dan jam selesai cadangan = `jamDatang`
Pengkajian Perawat UGD tujuan (sesudah task 7 → task 5).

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
