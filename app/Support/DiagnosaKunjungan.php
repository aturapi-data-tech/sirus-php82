<?php

namespace App\Support;

/**
 * SUMBER TUNGGAL diagnosa ICD-10 kunjungan (RJ / UGD / RI) untuk SATUSEHAT: Condition, Clinical Impression, Resume
 * Medis, dan layar Coding SATUSEHAT. Satu aturan untuk semua jalur (2026-12-23):
 *   - dibaca dari JSON `diagnosis` (icdX, diagDesc, kategoriDiagnosa) — bentuknya sama di RJ, UGD, RI;
 *   - hanya yang punya kode ICD-10, kode kembar sekali;
 *   - PRIMER di depan → urutan ini = urutan conditionIds = rank Encounter.diagnosis = urutan di resume.
 *
 * RI juga dari JSON saja (keputusan user 2026-12-23: kirim SATUSEHAT fokus data baru) — rstxn_ridtls tidak dibaca;
 * kunjungan RI lama yang diagnosanya hanya di tabel (sebelum EMR Diagnosa RI menulis JSON, 08/2026) tidak dikirim.
 * Diagnosa TEKS dokter RJ (diagnosisFreeText) bukan urusan kelas ini — aturannya khusus di ConditionRj.
 */
final class DiagnosaKunjungan
{
    /** @return list<array{kodeIcd10: string, namaDiagnosa: string, diagnosaPrimer: bool}> */
    public static function daftarIcd10UrutPrimer(array $dataKunjungan): array
    {
        return self::susunIcd10UrutPrimer(array_values(array_filter($dataKunjungan['diagnosis'] ?? [], 'is_array')));
    }

    /** "kode - nama" per diagnosa (narasi resume / ringkasan Clinical Impression). @return list<string> */
    public static function teksKodeNamaIcd10(array $diagnosaIcd10List): array
    {
        return array_map(fn($diagnosaIcd10) => trim($diagnosaIcd10['kodeIcd10'] . ' - ' . $diagnosaIcd10['namaDiagnosa'], ' -'), $diagnosaIcd10List);
    }

    /** @return list<array{kodeIcd10: string, namaDiagnosa: string, diagnosaPrimer: bool}> */
    private static function susunIcd10UrutPrimer(array $diagnosaEmrList): array
    {
        $diagnosaIcd10PerKode = [];
        foreach ($diagnosaEmrList as $diagnosaEmr) {
            $kodeIcd10 = trim((string) ($diagnosaEmr['icdX'] ?? ($diagnosaEmr['diagId'] ?? '')));
            if ($kodeIcd10 === '' || isset($diagnosaIcd10PerKode[$kodeIcd10])) {
                continue;
            }
            $diagnosaIcd10PerKode[$kodeIcd10] = ['kodeIcd10' => $kodeIcd10, 'namaDiagnosa' => trim((string) ($diagnosaEmr['diagDesc'] ?? '')),
                                                   'diagnosaPrimer' => ($diagnosaEmr['kategoriDiagnosa'] ?? '') === 'Primary'];
        }
        $diagnosaIcd10List = array_values($diagnosaIcd10PerKode);
        // usort PHP 8 stabil: sesama primer / sesama sekunder tetap urutan EMR.
        usort($diagnosaIcd10List, fn($diagnosaPertama, $diagnosaKedua) => (int) $diagnosaKedua['diagnosaPrimer'] - (int) $diagnosaPertama['diagnosaPrimer']);

        return $diagnosaIcd10List;
    }
}
