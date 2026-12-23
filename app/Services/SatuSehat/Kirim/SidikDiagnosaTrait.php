<?php

namespace App\Services\SatuSehat\Kirim;

/**
 * Sidik diagnosa (Condition encounter-diagnosis) dipakai ConditionRj, ConditionUgd, ConditionRi — keputusan user 2026-12-23.
 *
 * - Tiap kode ICD-10 yang sudah terkirim disidik (`conditionSidikPerKode`). Isinya berubah (nama diagnosa, teks dokter,
 *   tanggal) → PUT ke Condition yang sama. Data sebelum fitur ini: sidik pertama hanya dicatat sebagai patokan.
 * - Urutan kode di EMR (primer dulu) dicatat di `conditionUrutanKode`. Berubah → `conditionIds` disusun ulang (dipakai
 *   Encounter selesai untuk rank diagnosis) dan, bila Encounter sudah finished, Encounter.diagnosis di-PUT ulang.
 * - Diagnosa yang DIHAPUS/DIGANTI di EMR tidak disentuh di sini (Condition lama tetap aktif) — itu PR pembatalan
 *   (entered-in-error), sengaja dipisah karena kasus administrasi (batal kasir, Task 99).
 */
trait SidikDiagnosaTrait
{
    /** Mode periksa perubahan (kartu kuning): hitung kode baru, kode berubah, dan perubahan urutan — tanpa HTTP. */
    private function laporPerubahanDiagnosa(array $payloadDiagnosaPerKode, array $conditionIdPerKode, array $conditionSidikPerKode, bool $urutanDiagnosaBerubah): never
    {
        $jumlahDiagnosaBaru = 0;
        $jumlahDiagnosaBerubah = $urutanDiagnosaBerubah ? 1 : 0;
        foreach ($payloadDiagnosaPerKode as $kodeIcd10 => $payloadDiagnosa) {
            $sidikDiagnosaTerkirim = (string) ($conditionSidikPerKode[$kodeIcd10] ?? '');
            if (!isset($conditionIdPerKode[$kodeIcd10])) {
                $jumlahDiagnosaBaru++;
            } elseif ($sidikDiagnosaTerkirim !== '' && $sidikDiagnosaTerkirim !== $this->sidik($payloadDiagnosa)) {
                $jumlahDiagnosaBerubah++;
            }
        }
        $this->laporPemeriksaan($jumlahDiagnosaBaru, $jumlahDiagnosaBerubah);
    }

    /** Urutan kode berubah dibanding kiriman terakhir. Belum pernah dicatat (data lama) = patokan, bukan perubahan. */
    private function urutanDiagnosaBerubah(array $kodeIcd10UrutTerkirimList, array $kodeIcd10UrutEmrList): bool
    {
        return $kodeIcd10UrutTerkirimList !== [] && array_values($kodeIcd10UrutTerkirimList) !== array_values($kodeIcd10UrutEmrList);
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
     * urutan & rank mengikuti conditionIds, entri lain (keluhan utama CC, diagnosa lama) tetap di belakang.
     * PUT hanya bila susunannya memang berbeda. Kembali true bila Encounter di-PUT.
     */
    private function susunDiagnosisEncounter(string $encounterId, array $conditionIdList): bool
    {
        $encounter = $this->makeRequest('get', "Encounter/{$encounterId}");
        $diagnosisEncounterLamaList = array_values(array_filter($encounter['diagnosis'] ?? [], 'is_array'));
        $diagnosisEncounterSisaList = $diagnosisEncounterLamaList;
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
