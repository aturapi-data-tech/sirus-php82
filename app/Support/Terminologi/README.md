# Terminologi SATUSEHAT — daftar isi

Helper kode terminologi (SNOMED, LOINC, KFA, ICD, CodeSystem Kemkes) untuk kartu kirim
SATUSEHAT dan layar Coding SATUSEHAT RJ / UGD / RI.

**Aturan nama file:** `{huruf kelompok}{nomor}{Resource SATUSEHAT}{isi}`.
Huruf kelompok = nomor kelompok di *Peta Reference Antar-Resource SATUSEHAT*
(folder "satusehat 2026 desember"), jadi urutan file di folder ini sama dengan urutan
peta: master paling atas, lalu Encounter, lalu resource yang menunjuk ke Encounter.
PHP tidak menerima nama kelas yang diawali angka, karena itu nomor kelompok ditulis huruf.

| Huruf | Kelompok peta | Resource |
|---|---|---|
| A | 1. Master | Patient, Practitioner, Location, Organization |
| B | 2. Encounter | Encounter (pusat semua data) |
| C | 3. Klinis | Observation, Condition, Procedure, AllergyIntolerance, ClinicalImpression, MedicationStatement, FamilyMemberHistory, QuestionnaireResponse (skrining) |
| D | 4. Penunjang | ServiceRequest lab/radiologi, Specimen, ImagingStudy, Observation hasil, DiagnosticReport |
| E | 5. Obat | Medication, MedicationRequest, MedicationDispense, MedicationAdministration, QuestionnaireResponse (telaah resep) |
| F | 6. Rencana | CarePlan, Goal, ServiceRequest kontrol/rujukan/SPRI, NutritionOrder, RiskAssessment |
| G | 7. Dokumen | Composition, Provenance, Task (TTE) |
| H | 8. Biaya & Klaim | Account, Coverage, CoverageEligibilityRequest, ChargeItem, Invoice, PaymentReconciliation, PaymentNotice, Claim |
| Z | — | Alat bantu tampilan (bukan resource), selalu paling bawah |

Di dalam satu kelompok, urut per resource (mis. Klinis: Observation → Condition →
AllergyIntolerance → ClinicalImpression). File baru: pilih kelompoknya, sisipkan dengan
nomor berikutnya, tambahkan barisnya di bawah, dan pasang blok keterangan `┌─ SATUSEHAT`
(Peta · Jalur · Arah data · Dipakai oleh · Catatan) tepat setelah `namespace`, seperti file lain.

| File | Resource | Fungsi |
|---|---|---|
| **A. Master** | | *(belum ada)* |
| **B. Encounter** | | |
| `B01EncounterNovelty` | Encounter | Status pengunjung baru/lama (EncounterToFacility/Specialty/Episode) dari JSON kunjungan |
| `B02EncounterDischargeDisposition` | Encounter | Cara keluar (`hospitalization.dischargeDisposition`) |
| **C. Klinis** | | |
| `C01ObservationTandaVital` | Observation | Kode LOINC tanda vital RJ |
| `C02ObservationHeadToToe` | Observation | Pemeriksaan fisik head to toe (28 bagian Playbook) |
| `C03ObservationNyeriKesadaran` | Observation | Skala nyeri (NRS/BPS/NIPS) dan tingkat kesadaran |
| `C04ObservationStatusPsikologis` | Observation | Status psikologis (LOINC 8693-4 + SNOMED) |
| `C05ObservationPenilaian` | Observation | Penilaian risiko jatuh dan gizi (RI/UGD) |
| `C06ObservationKedatanganIgd` | Observation | Kedatangan IGD: transportasi, cara masuk, triase (Playbook IGD 3a–3c) |
| `C07ObservationLanjutanRi` | Observation, MedicationAdministration | Observasi lanjutan RI: pemberian obat/cairan, oksigen, output cairan |
| `C08ConditionIcd10Im` | Condition | Penanda ICD-10 Indonesian Modification (dipakai iDRG, ditolak E-Klaim INACBG) |
| `C09ConditionKondisiPulang` | Condition | Kondisi saat meninggalkan RS |
| `C10AllergyIntoleranceSnomed` | AllergyIntolerance | Kode SNOMED alergen dan "tidak ada alergi" (716186003) |
| `C11ClinicalImpressionPrognosis` | ClinicalImpression | Pilihan prognosis EMR → SNOMED |
| **D. Penunjang** | | |
| `D01SpecimenJenisLab` | Specimen | Jenis spesimen lab (SNOMED) dari master item `lbmst_clabitems.spesimen_kode` (kosong = darah); metode tusuk hanya untuk darah/serum/plasma |
| `D02ObservationSatuanLab` | Observation | Satuan hasil lab `lbmst_clabitems.unit_desc` → kode UCUM yang diterima SATUSEHAT (MG/DL→mg/dL, mL/L→[ppth], /Lp→/[HPF], kosong→{ratio}); diuji staging 2026-12-20 |
| **E. Obat** | | |
| `E01MedicationKfa` | Medication | Obat non-racikan e-resep → kode KFA dari master obat |
| `E02MedicationCompoundKfa` | Medication | Racikan e-resep → `ingredient[]` KFA per bahan |
| `E03MedicationRequestItem` | MedicationRequest | Pasangan obat → MedicationRequest, untuk `authorizingPrescription` penyerahan |
| `E04QuestionnaireResponseQ0007` | QuestionnaireResponse | Telaah resep (kuesioner Q0007) |
| `E05MedicationFormTakar` | Medication, MedicationDispense | Takar Master Obat / Catatan racikan → bentuk obat & satuan jumlah |
| **F. Rencana** | | *(belum ada; kandidat: kode rencana tindak lanjut / SPRI)* |
| **G. Dokumen** | | |
| `G01CompositionResumeMedis` | Composition | Susunan section resume medis per jalur |
| **H. Biaya & Klaim** | | *(belum ada; Sandbox)* |
| **Z. Tampilan** | | |
| `Z01TampilanCodingObservasi` | — | Baris hanya-baca layar Coding SATUSEHAT untuk data yang dikirim otomatis |
