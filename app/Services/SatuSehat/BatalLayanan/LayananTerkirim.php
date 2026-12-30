<?php

namespace App\Services\SatuSehat\BatalLayanan;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : — (membaca id semua layanan terkirim, untuk Batal Layanan sesudah Task 99)
// │ Jalur       : RJ · UGD · RI
// │ Arah data   : node JSON `satusehat` → daftar "Resource/id" + keputusan petugas. Tanpa HTTP, tanpa DB
// │ Dipakai oleh: LangkahBatalLayanan · langkah Encounter RJ/UGD/RI · halaman Batal Layanan SATUSEHAT
// │ Catatan     : key id baru di langkah mana pun WAJIB didaftarkan di sini (dijaga LayananTerkirimTest)
// └─────────────────────────────────────────────────────────────────────────

/** Daftar layanan SATUSEHAT milik satu kunjungan, disusun dari node `satusehat`-nya. */
final class LayananTerkirim
{
    public const BATALKAN = 'batalkan';
    public const BIARKAN = 'biarkan';

    /** Key milik fitur ini di node `satusehat`. */
    public const KEY_SELESAI = 'batalLayananSelesai';         // "Resource/id" => waktu dibatalkan
    public const KEY_KEPUTUSAN = 'batalLayananKeputusan';     // "Resource/id" => batalkan | biarkan
    public const KEY_TEMUAN = 'batalLayananTemuan';           // hasil pencarian yang id-nya tak tersimpan

    /**
     * Key id di node `satusehat` => [resource, nama layanan, perlu dilihat petugas?].
     * Perlu dilihat = riwayat milik PASIEN (bisa benar walau kunjungannya batal) → tidak tercentang bawaan.
     * Peta per item ditulis sebelum daftar datarnya: id yang sama memakai nama dari yang pertama.
     */
    private const LAYANAN_PER_KEY = [
        'compositionId' => ['Composition', 'Resume Medis', false],
        'laporanOperasiIdPerEntri' => ['Composition', 'Laporan Operasi', false],
        'telaahResepQuestionnaireId' => ['QuestionnaireResponse', 'Telaah Resep', false],
        'clinicalImpressionId' => ['ClinicalImpression', 'Kesan Klinis', false],
        'prognosisId' => ['ClinicalImpression', 'Prognosis', false],
        'riwayatPerjalananId' => ['ClinicalImpression', 'Riwayat Perjalanan Penyakit', false],
        'cpptClinicalImpressionIds' => ['ClinicalImpression', 'CPPT', false],
        'medicationDispenseIdPerResep' => ['MedicationDispense', 'Penyerahan Obat', false],
        'medicationDispenseIds' => ['MedicationDispense', 'Penyerahan Obat', false],
        'pemberianObatIds' => ['MedicationAdministration', 'Pemberian Obat', false],
        'medicationRequestIdPerItem' => ['MedicationRequest', 'Resep', false],
        'medicationRequestIds' => ['MedicationRequest', 'Resep', false],
        'riwayatPengobatanIds' => ['MedicationStatement', 'Riwayat Pengobatan', true],
        'procedureIdPerKode' => ['Procedure', 'Tindakan', false],
        'procedureIds' => ['Procedure', 'Tindakan', false],
        'edukasiIds' => ['Procedure', 'Edukasi', false],
        'rencanaRawatIdPerItem' => ['CarePlan', 'Rencana Rawat', false],
        'perencanaanPulangId' => ['CarePlan', 'Perencanaan Pulang', false],
        'nutritionOrderId' => ['NutritionOrder', 'Diet', false],
        'observationIdPerKode' => ['Observation', 'Tanda Vital', false],
        'observationIds' => ['Observation', 'Tanda Vital', false],
        'pemeriksaanAwalIdPerKode' => ['Observation', 'Pemeriksaan Awal', false],
        'pemeriksaanAwalIds' => ['Observation', 'Pemeriksaan Awal', false],
        'tandaVitalLanjutanIdPerKunci' => ['Observation', 'Tanda Vital Lanjutan', false],
        'tandaVitalLanjutanIds' => ['Observation', 'Tanda Vital Lanjutan', false],
        'headToToeIds' => ['Observation', 'Pemeriksaan Fisik', false],
        'kedatanganIds' => ['Observation', 'Kedatangan IGD', false],
        'persalinanIdPerItem' => ['Observation', 'Persalinan', false],
        'bayiBaruLahirIdPerItem' => ['Observation', 'Bayi Baru Lahir', false],
        'penilaianIdPerItem' => ['Observation', 'Penilaian', false],
        'penilaianObservationIds' => ['Observation', 'Penilaian', false],
        'nyeriKesadaranIdPerItem' => ['Observation', 'Nyeri & Kesadaran', false],
        'nyeriKesadaranObservationIds' => ['Observation', 'Nyeri & Kesadaran', false],
        'statusPsikologisIds' => ['Observation', 'Status Psikologis', false],
        'permintaanRawatInapIdPerEntri' => ['ServiceRequest', 'Permintaan Rawat Inap', false],
        'rencanaTindakLanjutId' => ['ServiceRequest', 'Rencana Tindak Lanjut', false],
        'riwayatPenyakitKeluargaIds' => ['FamilyMemberHistory', 'Riwayat Penyakit Keluarga', true],
        'allergyIds' => ['AllergyIntolerance', 'Alergi', true],
        'allergyId' => ['AllergyIntolerance', 'Alergi', true],
        'conditionIdPerKode' => ['Condition', 'Diagnosa', false],
        'conditionIds' => ['Condition', 'Diagnosa', false],
        'conditionTeksId' => ['Condition', 'Diagnosa (teks)', false],
        'chiefComplaintId' => ['Condition', 'Keluhan Utama', false],
        'keluhanPenyertaIds' => ['Condition', 'Keluhan Penyerta', false],
        'riwayatPenyakitSekarangIds' => ['Condition', 'Riwayat Penyakit Sekarang', false],
        'riwayatPenyakitDahuluIds' => ['Condition', 'Riwayat Penyakit Dahulu', true],
        'kondisiPulangId' => ['Condition', 'Kondisi Pulang', false],
        'episodeOfCareId' => ['EpisodeOfCare', 'Episode Rawat Inap', false],
    ];

    /** Bagian indeks penunjang (labKirim / radKirim / alatKirim) => resource. `obsPerItem` lebih dulu dari `obs`. */
    private const RESOURCE_PER_BAGIAN_PENUNJANG = [
        'dr' => 'DiagnosticReport', 'obsPerItem' => 'Observation', 'obs' => 'Observation',
        'spPerJenis' => 'Specimen', 'sp' => 'Specimen', 'sr' => 'ServiceRequest', 'is' => 'ImagingStudy',
    ];

    /** Indeks penunjang + daftar datar lamanya (dipakai bila ada id yang tak masuk indeks). */
    private const PENUNJANG = [
        'labKirim' => ['Laboratorium', ['labDiagnosticReportIds' => 'DiagnosticReport', 'labObservationIds' => 'Observation',
            'labSpecimenIds' => 'Specimen', 'labServiceRequestIds' => 'ServiceRequest']],
        'radKirim' => ['Radiologi', ['radDiagnosticReportIds' => 'DiagnosticReport', 'radObservationIds' => 'Observation',
            'radServiceRequestIds' => 'ServiceRequest', 'radImagingStudyIds' => 'ImagingStudy']],
        'alatKirim' => ['Pemeriksaan Alat', ['alatDiagnosticReportIds' => 'DiagnosticReport', 'alatObservationIds' => 'Observation',
            'alatServiceRequestIds' => 'ServiceRequest']],
    ];

    /**
     * Rujukan internal disalin ke kunjungan asal DAN tujuan, padahal ServiceRequest-nya milik Encounter ASAL.
     * Hanya jalur asal yang boleh mencabutnya di sini (sisi tujuan diurus Batal Transfer).
     */
    private const RUJUKAN_MILIK_JALUR = [
        'RJ' => ['rujukanIgdId' => 'Rujukan ke IGD'],
        'UGD' => ['rujukanRawatInapId' => 'Rujukan ke Rawat Inap'],
        'RI' => [],
    ];

    /** Urutan pembatalan: yang merujuk lebih dulu, yang dirujuk belakangan. Di luar daftar ini = tidak bisa dibatalkan. */
    private const URUTAN_BATAL = ['Composition', 'DiagnosticReport', 'QuestionnaireResponse', 'ClinicalImpression', 'MedicationDispense',
        'MedicationAdministration', 'MedicationRequest', 'MedicationStatement', 'Procedure', 'CarePlan', 'Goal', 'NutritionOrder',
        'Observation', 'Specimen', 'ServiceRequest', 'FamilyMemberHistory', 'AllergyIntolerance', 'Condition'];

    /**
     * Seluruh layanan kunjungan, urut pembatalan.
     *
     * @return array<string, array{kunci: string, resource: string, id: string, nama: string, item: string, perluDilihat: bool,
     *                             temuan: bool, dicabutLangkah: bool, jenisBelumPasti: bool, bisaDibatalkan: bool, keputusan: string, dibatalkanPada: string}>
     */
    public static function daftar(string $jalur, array $nodeSatuSehat): array
    {
        $layananPerKunci = [];
        $tambah = function (string $resource, mixed $id, string $nama, string $item = '', bool $perluDilihat = false, bool $temuan = false, bool $dicabutLangkah = false, bool $jenisBelumPasti = false) use (&$layananPerKunci): void {
            $id = is_string($id) ? trim($id) : '';
            if ($id === '' || $resource === '' || isset($layananPerKunci["{$resource}/{$id}"])) {
                return;
            }
            $layananPerKunci["{$resource}/{$id}"] = compact('resource', 'id', 'nama', 'item', 'perluDilihat', 'temuan', 'dicabutLangkah', 'jenisBelumPasti');
        };

        foreach (self::LAYANAN_PER_KEY as $keySatuSehat => [$resource, $nama, $perluDilihat]) {
            foreach (self::idPerItem($nodeSatuSehat[$keySatuSehat] ?? null) as [$item, $id]) {
                $tambah($resource, $id, $nama, $item, $perluDilihat, dicabutLangkah: self::sudahDicabutLangkah($nodeSatuSehat, $keySatuSehat, $item));
            }
        }

        // Peta campuran: jenis resource dibaca dari kunci itemnya.
        foreach (self::idPerItem($nodeSatuSehat['asuhanKeperawatanIdPerItem'] ?? null) as [$item, $id]) {
            $tambah(str_starts_with($item, 'careplan|') ? 'CarePlan' : 'Goal', $id, 'Asuhan Keperawatan', $item);
        }
        foreach (self::idPerItem($nodeSatuSehat['smpkIdPerItem'] ?? null) as [$item, $id]) {
            $tambah($item === 'composition' ? 'Composition' : 'Observation', $id, 'Sertifikat Kematian', $item);
        }
        foreach (self::idPerItem($nodeSatuSehat['observasiLanjutanIdPerKunci'] ?? null) as [$item, $id]) {
            $tambah(str_starts_with($item, 'obat|') ? 'MedicationAdministration' : 'Observation', $id, 'Observasi Lanjutan', $item);
        }
        $idBerpetaList = array_column($layananPerKunci, 'id');
        foreach (self::idPerItem($nodeSatuSehat['observasiLanjutanIds'] ?? null) as [, $id]) {
            if (!in_array($id, $idBerpetaList, true)) {
                // Data RI lama: daftar ini memuat Observation DAN MedicationAdministration tanpa keterangan jenis.
                $tambah('Observation', $id, 'Observasi Lanjutan', jenisBelumPasti: $jalur === 'RI');
            }
        }

        foreach (self::PENUNJANG as $keyIndeks => [$nama, $resourcePerKeyDatar]) {
            foreach ((array) ($nodeSatuSehat[$keyIndeks] ?? []) as $kunciOrder => $entriOrder) {
                if (!is_array($entriOrder)) {
                    continue;
                }
                foreach (self::RESOURCE_PER_BAGIAN_PENUNJANG as $bagian => $resource) {
                    foreach (self::idPerItem($entriOrder[$bagian] ?? null) as [, $id]) {
                        $tambah($resource, $id, $nama, (string) $kunciOrder, dicabutLangkah: !empty($entriOrder['dibatalkan']));
                    }
                }
            }
            foreach ($resourcePerKeyDatar as $keyDatar => $resource) {
                foreach (self::idPerItem($nodeSatuSehat[$keyDatar] ?? null) as [, $id]) {
                    $tambah($resource, $id, $nama);
                }
            }
        }

        foreach (self::RUJUKAN_MILIK_JALUR[$jalur] ?? [] as $keyRujukan => $nama) {
            $tambah('ServiceRequest', $nodeSatuSehat[$keyRujukan] ?? '', $nama);
        }
        foreach ((array) ($nodeSatuSehat[self::KEY_TEMUAN] ?? []) as $temuan) {
            $tambah((string) ($temuan['resource'] ?? ''), $temuan['id'] ?? '', (string) ($temuan['nama'] ?? ''), '', true, true);
        }

        // Yang sudah dicabut langkahnya sendiri (entri dihapus di EMR, order lab/radiologi batal) bukan urusan sini lagi.
        $layananPerKunci = array_filter($layananPerKunci, fn(array $layanan) => !$layanan['dicabutLangkah']);

        $selesaiPerKunci = (array) ($nodeSatuSehat[self::KEY_SELESAI] ?? []);
        $keputusanPerKunci = (array) ($nodeSatuSehat[self::KEY_KEPUTUSAN] ?? []);
        foreach ($layananPerKunci as $kunci => $layanan) {
            $layananPerKunci[$kunci] = $layanan + [
                'kunci' => $kunci,
                'bisaDibatalkan' => in_array($layanan['resource'], self::URUTAN_BATAL, true),
                'keputusan' => (string) ($keputusanPerKunci[$kunci] ?? ''),
                'dibatalkanPada' => (string) ($selesaiPerKunci[$kunci] ?? ''),
            ];
        }
        uasort($layananPerKunci, fn(array $kiri, array $kanan) => self::urutan($kiri['resource']) <=> self::urutan($kanan['resource']));

        return $layananPerKunci;
    }

    /** Layanan yang belum beres: belum dibatalkan dan belum diputuskan dibiarkan. Pembatalan Encounter ditunda selama ini tidak kosong. */
    public static function layananBelumBeres(string $jalur, array $nodeSatuSehat): array
    {
        return array_filter(self::daftar($jalur, $nodeSatuSehat), fn(array $layanan) => $layanan['bisaDibatalkan']
            && $layanan['dibatalkanPada'] === '' && $layanan['keputusan'] !== self::BIARKAN);
    }

    /**
     * Isi PUT pembatalan dari resource yang dibaca di SATUSEHAT; null = sudah batal (tidak perlu PUT).
     * Semua bentuk ini diterima staging 2026-12-30, juga sesudah Encounter-nya cancelled.
     */
    public static function payloadBatal(array $resourceTersimpan): ?array
    {
        $resource = (string) ($resourceTersimpan['resourceType'] ?? '');
        if (!in_array($resource, self::URUTAN_BATAL, true)) {
            throw new \DomainException("{$resource} tidak bisa dibatalkan di SATUSEHAT.");
        }
        $payload = $resourceTersimpan;
        unset($payload['meta']);

        if (in_array($resource, ['Condition', 'AllergyIntolerance'], true)) {
            if (($resourceTersimpan['verificationStatus']['coding'][0]['code'] ?? '') === 'entered-in-error') {
                return null;
            }
            unset($payload['clinicalStatus']);   // FHIR con-5 / ait-2: tidak boleh ada bila entered-in-error
            $payload['verificationStatus'] = ['coding' => [[
                'system' => 'http://terminology.hl7.org/CodeSystem/' . ($resource === 'Condition' ? 'condition-ver-status' : 'allergyintolerance-verification'),
                'code' => 'entered-in-error', 'display' => 'Entered in Error',
            ]]];

            return $payload;
        }

        $keyStatus = $resource === 'Goal' ? 'lifecycleStatus' : 'status';
        $statusBatal = $resource === 'ServiceRequest' ? 'revoked' : 'entered-in-error';
        if (in_array($resourceTersimpan[$keyStatus] ?? '', [$statusBatal, 'entered-in-error'], true)) {
            return null;
        }
        $payload[$keyStatus] = $statusBatal;

        return $payload;
    }

    /** Id Encounter yang ditunjuk resource, '' bila tidak menunjuk (Goal, FamilyMemberHistory, Specimen). */
    public static function encounterResource(array $resource): string
    {
        return str_replace('Encounter/', '', (string) ($resource['encounter']['reference'] ?? $resource['context']['reference'] ?? ''));
    }

    /** Semua key id yang dikenal — dipakai tes untuk menjaga langkah baru ikut terdaftar. */
    public static function keyDikenal(): array
    {
        $keyDatarPenunjangList = array_merge(...array_map(fn(array $penunjang) => array_keys($penunjang[1]), array_values(self::PENUNJANG)));

        return [...array_keys(self::LAYANAN_PER_KEY), ...array_keys(self::PENUNJANG), ...$keyDatarPenunjangList,
            'asuhanKeperawatanIdPerItem', 'smpkIdPerItem', 'observasiLanjutanIdPerKunci', 'observasiLanjutanIds', 'rujukanIgdId', 'rujukanRawatInapId'];
    }

    private static function urutan(string $resource): int
    {
        $urutan = array_search($resource, self::URUTAN_BATAL, true);

        return $urutan === false ? PHP_INT_MAX : $urutan;
    }

    /** Surat / laporan yang entrinya dihapus di EMR sudah dicabut langkahnya, tapi id-nya sengaja tetap di peta. */
    private static function sudahDicabutLangkah(array $nodeSatuSehat, string $keySatuSehat, string $item): bool
    {
        $keyDicabut = match ($keySatuSehat) {
            'permintaanRawatInapIdPerEntri' => 'permintaanRawatInapDibatalkan',
            'laporanOperasiIdPerEntri' => 'laporanOperasiDibatalkan',
            default => null,
        };

        return $keyDicabut !== null && isset($nodeSatuSehat[$keyDicabut][$item]);
    }

    /**
     * Satu id, daftar id, atau peta kunci item => id → daftar pasangan [kunci item, id]. Item daftar biasa = ''.
     *
     * @return list<array{0: string, 1: mixed}>
     */
    private static function idPerItem(mixed $nilaiKey): array
    {
        if (is_string($nilaiKey)) {
            return trim($nilaiKey) === '' ? [] : [['', $nilaiKey]];
        }
        if (!is_array($nilaiKey)) {
            return [];
        }
        $idPerItemList = [];
        $berupaDaftar = array_is_list($nilaiKey);
        foreach ($nilaiKey as $item => $nilaiItem) {
            foreach (self::idPerItem($nilaiItem) as [, $id]) {
                $idPerItemList[] = [$berupaDaftar ? '' : (string) $item, $id];
            }
        }

        return $idPerItemList;
    }
}
