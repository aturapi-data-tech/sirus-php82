<?php

namespace App\Support\Options;

/**
 * Jenis Observasi (UMUM / INTENSIF) & isian khusus intensif pada Observasi Lanjutan.
 *
 * Satu program observasi untuk semua unit: entri `observasi.observasiLanjutan.tandaVital[]`
 * membawa `jenisObservasi`; hanya entri INTENSIF yang punya sub-array `intensif`.
 * Entri lama tanpa `jenisObservasi` dianggap UMUM.
 * Jenis dipilih perawat, SENGAJA tidak dipetakan ke ID kamar: ID kamar berbeda tiap rumah sakit.
 * Terpisah dari varian EWS, yang mengikuti umur pasien.
 *
 * SATU sumber label untuk form + tabel + cetak — jangan duplikasi label di blade.
 */
class ObservasiIntensifOptions
{
    public const UMUM = 'UMUM';
    public const INTENSIF = 'INTENSIF';

    public const JENIS = [
        self::UMUM => 'Umum',
        self::INTENSIF => 'Intensif (ICU / PICU / HCU)',
    ];

    /** Nilai respon verbal pasien terintubasi: tidak dapat dinilai, total GCS dikosongkan. */
    public const VERBAL_TERINTUBASI = 'T';

    public const GCS = [
        'e' => ['label' => 'GCS E (mata)', 'pilihan' => [
            '4' => '4 - Spontan', '3' => '3 - Terhadap suara', '2' => '2 - Terhadap nyeri', '1' => '1 - Tidak ada',
        ]],
        'v' => ['label' => 'GCS V (verbal)', 'pilihan' => [
            '5' => '5 - Orientasi baik', '4' => '4 - Bingung', '3' => '3 - Kata tidak tepat', '2' => '2 - Suara tanpa arti',
            '1' => '1 - Tidak ada', self::VERBAL_TERINTUBASI => 'T - Terintubasi',
        ]],
        'm' => ['label' => 'GCS M (motorik)', 'pilihan' => [
            '6' => '6 - Menurut perintah', '5' => '5 - Melokalisir nyeri', '4' => '4 - Menarik dari nyeri',
            '3' => '3 - Fleksi abnormal', '2' => '2 - Ekstensi', '1' => '1 - Tidak ada',
        ]],
    ];

    public const REAKSI_PUPIL = ['+' => '+ (reaktif)', '-' => '- (tidak reaktif)'];

    public const MOTORIK = [
        'superiorKanan' => 'Superior kanan',
        'superiorKiri' => 'Superior kiri',
        'inferiorKanan' => 'Inferior kanan',
        'inferiorKiri' => 'Inferior kiri',
    ];

    public const KEKUATAN_MOTORIK = ['5', '4', '3', '2', '1', '0'];

    /** Nomor = nomor posisi di formulir kertas. */
    public const POSISI = ['1' => '1 - Miring kanan', '2' => '2 - Miring kiri', '3' => '3 - Telentang'];

    /** Isian ventilator. `min`/`max` terisi = angka; tanpa itu = teks bebas pendek. */
    public const VENTILATOR = [
        'modus' => ['label' => 'Modus ventilasi', 'satuan' => ''],
        'fio2' => ['label' => 'FiO2', 'satuan' => '%', 'min' => 21, 'max' => 100],
        'tidalVolume' => ['label' => 'Tidal volume / flow', 'satuan' => ''],
        'peep' => ['label' => 'PEEP', 'satuan' => 'cmH2O', 'min' => 0, 'max' => 50],
        'rate' => ['label' => 'Rate', 'satuan' => 'x/mnt', 'min' => 0, 'max' => 150],
        'ieRatio' => ['label' => 'I : E ratio', 'satuan' => ''],
        'vte' => ['label' => 'VTe', 'satuan' => 'mL', 'min' => 0, 'max' => 3000],
        'mv' => ['label' => 'MV', 'satuan' => 'L/mnt', 'min' => 0, 'max' => 60],
        'ftot' => ['label' => 'Ftot', 'satuan' => 'x/mnt', 'min' => 0, 'max' => 150],
    ];

    /** Bentuk isian kosong untuk form. */
    public static function kosong(): array
    {
        return [
            'gcs' => array_fill_keys(array_keys(self::GCS), ''),
            'pupil' => ['kananUkuran' => '', 'kananReaksi' => '', 'kiriUkuran' => '', 'kiriReaksi' => ''],
            'motorik' => array_fill_keys(array_keys(self::MOTORIK), ''),
            'posisi' => '',
            'cvp' => '',
            'ekg' => '',
            'ventilator' => array_fill_keys(array_keys(self::VENTILATOR), ''),
        ];
    }

    /** Buang isian kosong supaya JSON EMR tidak membengkak ('0' tetap isian sah). */
    public static function hanyaTerisi(array $intensif): array
    {
        $terisi = [];
        foreach ($intensif as $kunci => $nilai) {
            $nilai = is_array($nilai) ? self::hanyaTerisi($nilai) : trim((string) $nilai);
            if ($nilai !== [] && $nilai !== '') {
                $terisi[$kunci] = $nilai;
            }
        }

        return $terisi;
    }

    /** Total E+V+M; null bila belum lengkap atau V = T (terintubasi). */
    public static function totalGcs(array $gcs): ?int
    {
        $nilai = [$gcs['e'] ?? '', $gcs['v'] ?? '', $gcs['m'] ?? ''];
        foreach ($nilai as $komponen) {
            if (!is_numeric($komponen)) {
                return null;
            }
        }

        return (int) array_sum($nilai);
    }

    /** Ringkasan siap tampil: [judul kelompok => teks]. Kelompok kosong tidak ikut. */
    public static function ringkas(?array $intensif): array
    {
        $intensif ??= [];
        $ringkasan = [];

        $gcs = $intensif['gcs'] ?? [];
        if ($gcs !== []) {
            $ringkasan['GCS'] = 'E' . ($gcs['e'] ?? '-') . ' V' . ($gcs['v'] ?? '-') . ' M' . ($gcs['m'] ?? '-');
        }

        $pupil = [];
        foreach (['kanan', 'kiri'] as $sisi) {
            $ukuran = $intensif['pupil'][$sisi . 'Ukuran'] ?? '';
            $reaksi = $intensif['pupil'][$sisi . 'Reaksi'] ?? '';
            if ($ukuran !== '' || $reaksi !== '') {
                $pupil[] = $sisi . ' ' . trim(($ukuran !== '' ? $ukuran . ' mm' : '') . ($reaksi !== '' ? ' (' . $reaksi . ')' : ''));
            }
        }
        if ($pupil !== []) {
            $ringkasan['Pupil'] = implode(', ', $pupil);
        }

        $motorik = [];
        foreach (self::MOTORIK as $kunci => $label) {
            if (($intensif['motorik'][$kunci] ?? '') !== '') {
                $motorik[] = strtolower($label) . ' ' . $intensif['motorik'][$kunci];
            }
        }
        if ($motorik !== []) {
            $ringkasan['Motorik'] = implode(', ', $motorik);
        }

        if (($intensif['posisi'] ?? '') !== '') {
            $ringkasan['Posisi'] = self::POSISI[$intensif['posisi']] ?? $intensif['posisi'];
        }
        if (($intensif['cvp'] ?? '') !== '') {
            $ringkasan['CVP'] = $intensif['cvp'] . ' cmH2O';
        }
        if (($intensif['ekg'] ?? '') !== '') {
            $ringkasan['EKG'] = $intensif['ekg'];
        }

        $ventilator = [];
        foreach (self::VENTILATOR as $kunci => $isian) {
            if (($intensif['ventilator'][$kunci] ?? '') !== '') {
                $ventilator[] = trim($isian['label'] . ' ' . $intensif['ventilator'][$kunci] . ' ' . $isian['satuan']);
            }
        }
        if ($ventilator !== []) {
            $ringkasan['Ventilator'] = implode(' · ', $ventilator);
        }

        return $ringkasan;
    }
}
