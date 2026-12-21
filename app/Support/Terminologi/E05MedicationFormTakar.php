<?php

namespace App\Support\Terminologi;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 5. Obat → Medication.form (medication-form) & MedicationDispense.quantity (v3-orderableDrugForm)
// │ Jalur       : RJ · UGD · RI
// │ Arah data   : immst_products.takar (Master Obat, TakarObatOptions) · racikan: kolom Catatan / Signa e-resep
// │ Dipakai oleh: langkah medication-request & medication-dispense RJ/UGD/RI (Kirim/*), E02MedicationCompoundKfa
// │ Catatan     : Takar kosong / tak dikenal → Tablet (kiriman lama). kfa-satuan DITOLAK (RuleNumber 10050).
// └─────────────────────────────────────────────────────────────────────────

use App\Support\Options\TakarObatOptions;

/**
 * Takar SIRUS → bentuk obat & satuan jumlah SATUSEHAT (keputusan user 2026-12-21: cukup dari Takar).
 * Padanannya di TakarObatOptions::PADANAN, satu tempat dengan pilihan Takar di form.
 */
final class E05MedicationFormTakar
{
    /** @return array{medicationFormCode: string, medicationFormDisplay: string} potongan data MedicationRequest/DispenseTrait */
    public static function bentuk(?string $takar): array
    {
        [$kodeBentuk, $namaBentuk] = self::padanan($takar);

        return ['medicationFormCode' => $kodeBentuk, 'medicationFormDisplay' => $namaBentuk];
    }

    /** MedicationDispense.quantity. */
    public static function jumlah(int|float $jumlahObat, ?string $takar): array
    {
        [, , $kodeSatuan, $namaSatuan] = self::padanan($takar);

        return ['value' => $jumlahObat, 'unit' => $namaSatuan, 'system' => 'http://terminology.hl7.org/CodeSystem/v3-orderableDrugForm', 'code' => $kodeSatuan];
    }

    /**
     * Takar racikan dari kolom Catatan e-resep ("kapsul", "puyer", "mfla pulv dtd"), termasuk salah ketik yang lazim
     * ("kpsul", "kaapsul", "caps"). Catatan tak menyebut bentuk → dicari di Signa: UGD menulisnya di sana
     * ("3 dd pulv 1"). '' bila tak ada bentuk obat ("kp nyeri") atau menyebut dua bentuk berbeda.
     */
    public static function takarRacikan(array $bahanList): string
    {
        return self::takarDariTeks(array_column($bahanList, 'catatan')) ?: self::takarDariTeks(array_column($bahanList, 'catatanKhusus'));
    }

    private static function takarDariTeks(array $teksList): string
    {
        $takarList = [];
        foreach ($teksList as $teks) {
            foreach (preg_split('/[^a-z]+/', strtolower((string) $teks), -1, PREG_SPLIT_NO_EMPTY) as $kata) {
                $takarList[] = match (true) {
                    in_array($kata, ['cap', 'caps'], true), preg_match('/^[kc]/', $kata) === 1 && strlen($kata) >= 5 && levenshtein($kata, 'kapsul') <= 2 => 'Kapsul',
                    in_array($kata, ['pulv', 'pul', 'oulv', 'pulveres', 'puyer', 'puyr', 'pyer', 'bungkus'], true) => 'Puyer',
                    in_array($kata, ['salep', 'sirup'], true) => ucfirst($kata),
                    default => '',
                };
            }
        }
        $takarUnikList = array_values(array_unique(array_filter($takarList)));

        return count($takarUnikList) === 1 ? $takarUnikList[0] : '';
    }

    /** @return array{0: string, 1: string, 2: string, 3: string} */
    private static function padanan(?string $takar): array
    {
        $padananPerTakar = array_change_key_case(TakarObatOptions::PADANAN);
        $takarSetara = array_change_key_case(TakarObatOptions::NILAI_LAMA)[strtolower(trim((string) $takar))] ?? (string) $takar;

        return $padananPerTakar[strtolower(trim($takarSetara))] ?? TakarObatOptions::PADANAN['Tablet'];
    }
}
