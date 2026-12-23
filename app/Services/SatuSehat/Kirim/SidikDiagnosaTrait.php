<?php

namespace App\Services\SatuSehat\Kirim;

/**
 * Sidik diagnosa (Condition encounter-diagnosis) dipakai ConditionRj, ConditionUgd, ConditionRi — keputusan user 2026-12-23.
 *
 * - Tiap kode ICD-10 yang sudah terkirim disidik (`conditionSidikPerKode`). Isinya berubah (nama diagnosa, teks dokter,
 *   tanggal) → PUT ke Condition yang sama. Data sebelum fitur ini: sidik pertama hanya dicatat sebagai patokan.
 * - Urutan kode di EMR (primer dulu) dicatat di `conditionUrutanKode`. Berubah → `conditionIds` disusun ulang (dipakai
 *   Encounter selesai untuk rank diagnosis) dan, bila Encounter sudah finished, Encounter.diagnosis di-PUT ulang.
 * - Diagnosa yang DIHAPUS/DIGANTI di EMR sesudah terkirim (2026-12-23): Condition lama → verificationStatus
 *   entered-in-error, dikeluarkan dari conditionIds/peta kode/Encounter.diagnosis, jejaknya di `conditionDibatalkanPerKode`.
 *   HANYA kirim manual (KonteksKirim::kirimManual), bukan antrean Redis; tidak untuk kunjungan batal kasir (status F,
 *   bisa Kembalikan Batal) — Task 99 sudah ditahan MesinKirim. Hanya bila EMR masih punya ≥1 diagnosa berkode
 *   (diagnosa kosong semua = belum diisi / data hilang, bukan perintah membatalkan).
 */
trait SidikDiagnosaTrait
{
    /** Mode periksa perubahan (kartu kuning): hitung kode baru, kode berubah, dan perubahan urutan — tanpa HTTP. */
    private function laporPerubahanDiagnosa(array $payloadDiagnosaPerKode, array $conditionIdPerKode, array $conditionSidikPerKode, bool $urutanDiagnosaBerubah, int $jumlahDiagnosaDihapus = 0): never
    {
        $jumlahDiagnosaBaru = 0;
        $jumlahDiagnosaBerubah = ($urutanDiagnosaBerubah ? 1 : 0) + $jumlahDiagnosaDihapus;
        foreach ($payloadDiagnosaPerKode as $kodeIcd10 => $payloadDiagnosa) {
            $sidikDiagnosaTerkirim = (string) ($conditionSidikPerKode[$kodeIcd10] ?? '');
            if (!isset($conditionIdPerKode[$kodeIcd10])) {
                $jumlahDiagnosaBaru++;
            } elseif ($sidikDiagnosaTerkirim !== '' && $sidikDiagnosaTerkirim !== $this->sidik($payloadDiagnosa)) {
                $jumlahDiagnosaBerubah++;
            } elseif ($sidikDiagnosaTerkirim === '') {
                $this->jumlahItemTanpaSidik++;   // terkirim sebelum ada sidik → catatan abu-abu kartu
            }
        }
        $this->laporPemeriksaan($jumlahDiagnosaBaru, $jumlahDiagnosaBerubah);
    }

    /**
     * Kode ICD-10 terkirim yang tidak ada lagi di EMR (dihapus/diganti) dan BOLEH diperiksa untuk dibatalkan:
     * EMR masih punya ≥1 diagnosa berkode dan kunjungan bukan batal kasir (F). @return array<string, string> kode → id
     */
    private function diagnosaDihapusPerKode(array $conditionIdPerKode, array $payloadDiagnosaPerKode, bool $kunjunganBatalKasir): array
    {
        if ($payloadDiagnosaPerKode === [] || $kunjunganBatalKasir) {
            return [];
        }

        return array_map('strval', array_diff_key($conditionIdPerKode, $payloadDiagnosaPerKode));
    }

    /**
     * Condition → verificationStatus entered-in-error. clinicalStatus dibuang (FHIR con-4: tidak boleh ada bila
     * entered-in-error). GET → buang meta → PUT; sudah entered-in-error = selesai (percobaan ulang aman).
     */
    private function tandaiDiagnosaSalahEntri(string $idDiagnosaDihapus): void
    {
        $conditionTersimpan = $this->makeRequest('get', "Condition/{$idDiagnosaDihapus}");
        if (($conditionTersimpan['resourceType'] ?? '') !== 'Condition') {
            throw new \RuntimeException("Condition/{$idDiagnosaDihapus} tidak terbaca dari SATUSEHAT — pembatalan ditunda.");
        }
        if (($conditionTersimpan['verificationStatus']['coding'][0]['code'] ?? '') === 'entered-in-error') {
            return;
        }
        unset($conditionTersimpan['meta'], $conditionTersimpan['clinicalStatus']);
        $conditionTersimpan['verificationStatus'] = ['coding' => [[
            'system' => 'http://terminology.hl7.org/CodeSystem/condition-ver-status', 'code' => 'entered-in-error', 'display' => 'Entered in Error',
        ]]];
        $this->makeRequest('put', "Condition/{$idDiagnosaDihapus}", $conditionTersimpan);
    }

    /**
     * Urutan RELATIF kode yang ada di kiriman terakhir DAN di EMR sekarang berubah (mis. primer ditukar). Kode baru
     * (ditangani POST) dan kode yang hilang (ditangani pembatalan) tidak dihitung di sini. Belum pernah dicatat
     * (data lama) = patokan, bukan perubahan.
     */
    private function urutanDiagnosaBerubah(array $kodeIcd10UrutTerkirimList, array $kodeIcd10UrutEmrList): bool
    {
        if ($kodeIcd10UrutTerkirimList === []) {
            return false;
        }
        $kodeIcd10UrutTerkirimList = array_map('strval', $kodeIcd10UrutTerkirimList);
        $kodeIcd10UrutEmrList = array_map('strval', $kodeIcd10UrutEmrList);

        return array_values(array_intersect($kodeIcd10UrutTerkirimList, $kodeIcd10UrutEmrList))
            !== array_values(array_intersect($kodeIcd10UrutEmrList, $kodeIcd10UrutTerkirimList));
    }

    /** conditionIds mengikuti urutan EMR sekarang; id kode yang sudah tidak ada di EMR tetap disimpan, di belakang. */
    private function urutkanConditionIdSesuaiEmr(array $conditionIdList, array $conditionIdPerKode, array $kodeIcd10UrutEmrList): array
    {
        $conditionIdUrutEmrList = [];
        foreach ($kodeIcd10UrutEmrList as $kodeIcd10) {
            if (isset($conditionIdPerKode[$kodeIcd10])) {
                $conditionIdUrutEmrList[] = (string) $conditionIdPerKode[$kodeIcd10];
            }
        }

        return array_values(array_unique(array_merge($conditionIdUrutEmrList, $conditionIdList)));
    }

    /**
     * Encounter.diagnosis (Encounter sudah finished) disusun sesuai conditionIds: yang belum ada ditambah (use DD),
     * urutan & rank mengikuti conditionIds, entri lain (keluhan utama CC) tetap di belakang, yang dibatalkan dibuang.
     * PUT hanya bila susunannya memang berbeda. Kembali true bila Encounter di-PUT.
     */
    private function susunDiagnosisEncounter(string $encounterId, array $conditionIdList, array $conditionIdDibatalkanList = []): bool
    {
        $encounter = $this->makeRequest('get', "Encounter/{$encounterId}");
        $diagnosisEncounterLamaList = array_values(array_filter($encounter['diagnosis'] ?? [], 'is_array'));
        // Diagnosa yang dibatalkan (entered-in-error) dikeluarkan dari Encounter.diagnosis.
        $referensiDibatalkanList = array_map(fn($conditionIdDibatalkan) => "Condition/{$conditionIdDibatalkan}", $conditionIdDibatalkanList);
        $diagnosisEncounterSisaList = array_values(array_filter($diagnosisEncounterLamaList,
            fn($diagnosisEncounterLama) => !in_array((string) ($diagnosisEncounterLama['condition']['reference'] ?? ''), $referensiDibatalkanList, true)));
        $diagnosisEncounterBaruList = [];
        foreach ($conditionIdList as $conditionId) {
            $referensiCondition = "Condition/{$conditionId}";
            $diagnosisEncounterTerpakai = null;
            foreach ($diagnosisEncounterSisaList as $urutanSisa => $diagnosisEncounterSisa) {
                if ((string) ($diagnosisEncounterSisa['condition']['reference'] ?? '') === $referensiCondition) {
                    $diagnosisEncounterTerpakai = $diagnosisEncounterSisa;
                    unset($diagnosisEncounterSisaList[$urutanSisa]);
                    break;
                }
            }
            $diagnosisEncounterBaruList[] = $diagnosisEncounterTerpakai ?? [
                'condition' => ['reference' => $referensiCondition],
                'use' => ['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/diagnosis-role', 'code' => 'DD', 'display' => 'Discharge diagnosis']]],
            ];
        }
        $diagnosisEncounterBaruList = array_merge($diagnosisEncounterBaruList, array_values($diagnosisEncounterSisaList));
        foreach ($diagnosisEncounterBaruList as $urutanDiagnosis => $diagnosisEncounterBaru) {
            $diagnosisEncounterBaruList[$urutanDiagnosis]['rank'] = $urutanDiagnosis + 1;
        }
        if ($diagnosisEncounterBaruList === $diagnosisEncounterLamaList) {
            return false;
        }
        $encounter['diagnosis'] = $diagnosisEncounterBaruList;
        unset($encounter['meta']);
        $this->makeRequest('put', "Encounter/{$encounterId}", $encounter);

        return true;
    }
}
