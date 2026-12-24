<?php

namespace App\Http\Traits\Txn\Rj;

use App\Support\KelengkapanEmr;

/**
 * Hitung persentase kelengkapan EMR RJ dari JSON datadaftarpolirj_json.
 *
 * Bobot section (weighted) — sejak 2026-10-28 (lihat App\Support\KelengkapanEmr):
 *   S — Anamnesa       15%  (termasuk kode SNOMED Keluhan Utama)
 *   O — Pemeriksaan    20%
 *   A — Diagnosa       25%
 *   P — Perencanaan    30%  (+ Kondisi Saat Pulang untuk kunjungan mulai 28/10/2026)
 *   N — Penilaian      10%
 * Koding SNOMED: kode KELUHAN UTAMA dihitung sebagai butir ke-6 Anamnesa (bobot S tetap 15%);
 * kode alergi di luar %. Indikator 'koding' (KelengkapanEmr::kodingSatuSehat) menampilkan keduanya.
 *
 * Aturan "terisi":
 *   - Field "screening" (alergi, riwayat penyakit dahulu) — boleh berisi
 *     teks "Tidak ada" / "-"; yang penting NON-EMPTY. Dokter wajib explicit
 *     mengisi negatif, jangan dibiarkan kosong begitu saja.
 *   - Field "konten" (keluhan utama, RPS) — tetap pakai filled() biasa,
 *     karena memang harus berisi konten klinis real.
 *   - Penilaian (nyeri/risiko jatuh) — terisi kalau ada minimal 1 entry
 *     pada array.
 *
 * Pure function — tidak query DB, aman dipanggil per-row di list (N rows).
 */
trait EmrCompletenessRJTrait
{
    /**
     * @return array{emr: int, sections: array{s: int, o: int, a: int, p: int, n: int}, koding: int|null}
     */
    public function calculateEmrPercentRJ(array $json): array
    {
        $s = $this->scoreAnamnesaRJ($json['anamnesa'] ?? []);
        $o = $this->scorePemeriksaanRJ($json['pemeriksaan'] ?? []);
        $a = $this->scoreDiagnosaRJ($json);
        $p = $this->scorePerencanaanRJ($json['perencanaan'] ?? [], KelengkapanEmr::wajibKondisiPulang($json['rjDate'] ?? null));
        $n = $this->scorePenilaianRJ($json['penilaian'] ?? []);

        $total = ($s * 0.15) + ($o * 0.20) + ($a * 0.25) + ($p * 0.30) + ($n * 0.10);

        return [
            'emr' => (int) round($total),
            'sections' => [
                's' => (int) round($s),
                'o' => (int) round($o),
                'a' => (int) round($a),
                'p' => (int) round($p),
                'n' => (int) round($n),
            ],
            // Kesiapan Coding SATUSEHAT (Keluhan Utama & Alergi) — indikator terpisah; hanya kode
            // keluhan utama yang juga ikut 'emr' lewat S. null = belum ada teks yang bisa dikode.
            'koding' => KelengkapanEmr::kodingSatuSehat($json['anamnesa'] ?? [])['persen'],
        ];
    }

    /**
     * S — Anamnesa: 6 field wajib.
     *   - keluhanUtama, RPS  → konten klinis (harus berisi konten real)
     *   - alergi, RPD        → screening (boleh "Tidak ada", asal NON-EMPTY)
     *   - jamDatang          → audit trail (waktu pasien datang)
     *   - snomedCode keluhan utama → kode SNOMED dari layar Coding SATUSEHAT
     */
    private function scoreAnamnesaRJ(array $a): int
    {
        if (empty($a)) {
            return 0;
        }

        $checks = [
            filled($a['keluhanUtama']['keluhanUtama'] ?? null),
            filled($a['riwayatPenyakitSekarangUmum']['riwayatPenyakitSekarangUmum'] ?? null),
            filled($a['alergi']['alergi'] ?? null) || filled($a['alergi']['adaAlergi'] ?? null),
            filled($a['riwayatPenyakitDahulu']['riwayatPenyakitDahulu'] ?? null),
            filled($a['pengkajianPerawatan']['jamDatang'] ?? null),
            filled($a['keluhanUtama']['snomedCode'] ?? null),
        ];

        return (int) round((array_sum($checks) / count($checks)) * 100);
    }

    /**
     * O — Pemeriksaan: 8 field wajib (tanda vital + nutrisi + kesadaran).
     */
    private function scorePemeriksaanRJ(array $p): int
    {
        if (empty($p)) {
            return 0;
        }

        $tv = $p['tandaVital'] ?? [];
        $nutrisi = $p['nutrisi'] ?? [];

        $checks = [
            filled($tv['frekuensiNadi'] ?? null),
            filled($tv['frekuensiNafas'] ?? null),
            filled($tv['suhu'] ?? null),
            filled($tv['sistolik'] ?? null),
            filled($tv['distolik'] ?? null),
            filled($tv['tingkatKesadaran'] ?? null),
            filled($nutrisi['bb'] ?? null),
            filled($nutrisi['tb'] ?? null),
        ];

        return (int) round((array_sum($checks) / count($checks)) * 100);
    }

    /**
     * A — Diagnosa: minimal 1 entry (ICD-10 ATAU free-text).
     */
    private function scoreDiagnosaRJ(array $json): int
    {
        $hasIcd = !empty($json['diagnosis']) && is_array($json['diagnosis']);
        $hasFreeText = filled($json['diagnosisFreeText'] ?? null);

        return ($hasIcd || $hasFreeText) ? 100 : 0;
    }

    /**
     * P — Perencanaan: 2 komponen (+1 untuk kunjungan mulai 28/10/2026).
     *   - Treatment plan (terapi ATAU tindakLanjut, salah satu cukup)
     *   - TTD dokter pemeriksa (drPemeriksa)
     *   - Kondisi Saat Pulang (wajib SATUSEHAT) — hanya bila $wajibKondisiPulang
     */
    private function scorePerencanaanRJ(array $p, bool $wajibKondisiPulang = false): int
    {
        if (empty($p)) {
            return 0;
        }

        $checks = [
            filled($p['terapi']['terapi'] ?? null) || filled($p['tindakLanjut']['tindakLanjut'] ?? null),
            filled($p['pengkajianMedis']['drPemeriksa'] ?? null),
        ];
        if ($wajibKondisiPulang) {
            $checks[] = filled($p['kondisiPulang']['kondisiPulang'] ?? null);
        }

        return (int) round((array_sum($checks) / count($checks)) * 100);
    }

    /**
     * N — Penilaian: nyeri + risiko jatuh (minimal 1 entry per assessment).
     */
    private function scorePenilaianRJ(array $p): int
    {
        if (empty($p)) {
            return 0;
        }

        $hasNyeri = KelengkapanEmr::adaEntriPenilaian($p['nyeri'] ?? null);
        $hasResikoJatuh = KelengkapanEmr::adaEntriPenilaian($p['resikoJatuh'] ?? null);

        $score = ($hasNyeri ? 1 : 0) + ($hasResikoJatuh ? 1 : 0);
        return (int) round(($score / 2) * 100);
    }

    /**
     * Checklist per-section: label + filled status untuk setiap field yang
     * dihitung di score* methods, plus 'nilai' = isi yang tersimpan (teks siap tampil, null bila kosong)
     * supaya modal Kelengkapan EMR sekaligus menjadi detail isi kunjungan (pengganti Detail Kunjungan RJ).
     * 'filled' tetap aturan score* — 'nilai' hanya tampilan.
     *
     * Item ber-'opsional' => true hanya tampil (kolom tambahan) — TIDAK dihitung di score*.
     *
     * @return array<string, array{label: string, weight: int, items: array<int, array{label: string, filled: bool, nilai: ?string, opsional?: bool}>}>
     */
    public function collectChecklistRJ(array $json): array
    {
        $a = $json['anamnesa'] ?? [];
        $p = $json['pemeriksaan'] ?? [];
        $r = $json['perencanaan'] ?? [];
        $n = $json['penilaian'] ?? [];
        $tv = $p['tandaVital'] ?? [];
        $nutrisi = $p['nutrisi'] ?? [];
        $statusPsikologis = (array) ($a['statusPsikologis'] ?? []);

        $diagnosaIcd10Teks = KelengkapanEmr::teksDiagnosaIcd10((array) ($json['diagnosis'] ?? []));

        return [
            's' => [
                'label' => 'Anamnesa',
                'weight' => 15,
                'items' => [
                    ['label' => 'Keluhan utama', 'filled' => filled($a['keluhanUtama']['keluhanUtama'] ?? null), 'nilai' => KelengkapanEmr::teks($a['keluhanUtama']['keluhanUtama'] ?? null)],
                    ['label' => 'Riwayat penyakit sekarang', 'filled' => filled($a['riwayatPenyakitSekarangUmum']['riwayatPenyakitSekarangUmum'] ?? null), 'nilai' => KelengkapanEmr::teks($a['riwayatPenyakitSekarangUmum']['riwayatPenyakitSekarangUmum'] ?? null)],
                    ['label' => 'Alergi (boleh "Tidak ada")', 'filled' => filled($a['alergi']['alergi'] ?? null) || filled($a['alergi']['adaAlergi'] ?? null),
                        'nilai' => KelengkapanEmr::gabungTeks([filled($a['alergi']['adaAlergi'] ?? null) ? 'Ada alergi: ' . $a['alergi']['adaAlergi'] : null, $a['alergi']['alergi'] ?? null], ' — ')],
                    ['label' => 'Riwayat penyakit dahulu (boleh "Tidak ada")', 'filled' => filled($a['riwayatPenyakitDahulu']['riwayatPenyakitDahulu'] ?? null), 'nilai' => KelengkapanEmr::teks($a['riwayatPenyakitDahulu']['riwayatPenyakitDahulu'] ?? null)],
                    ['label' => 'Waktu datang', 'filled' => filled($a['pengkajianPerawatan']['jamDatang'] ?? null),
                        'nilai' => KelengkapanEmr::gabungTeks([$a['pengkajianPerawatan']['jamDatang'] ?? null, filled($a['pengkajianPerawatan']['perawatPenerima'] ?? null) ? 'diterima ' . $a['pengkajianPerawatan']['perawatPenerima'] : null])],
                    ['label' => 'Kode SNOMED keluhan utama (layar Coding SATUSEHAT)', 'filled' => filled($a['keluhanUtama']['snomedCode'] ?? null),
                        'nilai' => KelengkapanEmr::gabungTeks([$a['keluhanUtama']['snomedCode'] ?? null, $a['keluhanUtama']['snomedDisplayId'] ?? null], ' — ')],
                    // Opsional — tampil, TIDAK dihitung ke persentase.
                    ['label' => 'Keluhan penyerta', 'filled' => filled($a['keluhanPenyerta']['keluhanPenyerta'] ?? null), 'nilai' => KelengkapanEmr::teks($a['keluhanPenyerta']['keluhanPenyerta'] ?? null), 'opsional' => true],
                    ['label' => 'Riwayat penyakit keluarga', 'filled' => filled($a['riwayatPenyakitKeluarga']['riwayatPenyakitKeluarga'] ?? null), 'nilai' => KelengkapanEmr::teks($a['riwayatPenyakitKeluarga']['riwayatPenyakitKeluarga'] ?? null), 'opsional' => true],
                    ['label' => 'Riwayat pengobatan', 'filled' => filled($a['riwayatPengobatan']['riwayatPengobatan'] ?? null), 'nilai' => KelengkapanEmr::teks($a['riwayatPengobatan']['riwayatPengobatan'] ?? null), 'opsional' => true],
                    ['label' => 'Status psikologis', 'filled' => KelengkapanEmr::statusPsikologisTerisi($statusPsikologis), 'opsional' => true,
                        'nilai' => KelengkapanEmr::gabungTeks([...array_column(\App\Support\Terminologi\C04ObservationStatusPsikologis::aktif($statusPsikologis), 'label'), $statusPsikologis['sebutstatusPsikologis'] ?? null], ', ')],
                ],
            ],
            'o' => [
                'label' => 'Pemeriksaan',
                'weight' => 20,
                'items' => [
                    ['label' => 'Frekuensi nadi', 'filled' => filled($tv['frekuensiNadi'] ?? null), 'nilai' => KelengkapanEmr::teksSatuan($tv['frekuensiNadi'] ?? null, 'x/mnt')],
                    ['label' => 'Frekuensi napas', 'filled' => filled($tv['frekuensiNafas'] ?? null), 'nilai' => KelengkapanEmr::teksSatuan($tv['frekuensiNafas'] ?? null, 'x/mnt')],
                    ['label' => 'Suhu', 'filled' => filled($tv['suhu'] ?? null), 'nilai' => KelengkapanEmr::teksSatuan($tv['suhu'] ?? null, '°C')],
                    ['label' => 'Tekanan darah sistolik', 'filled' => filled($tv['sistolik'] ?? null), 'nilai' => KelengkapanEmr::teksSatuan($tv['sistolik'] ?? null, 'mmHg')],
                    ['label' => 'Tekanan darah distolik', 'filled' => filled($tv['distolik'] ?? null), 'nilai' => KelengkapanEmr::teksSatuan($tv['distolik'] ?? null, 'mmHg')],
                    ['label' => 'Tingkat kesadaran', 'filled' => filled($tv['tingkatKesadaran'] ?? null), 'nilai' => KelengkapanEmr::teks($tv['tingkatKesadaran'] ?? null)],
                    ['label' => 'Berat badan', 'filled' => filled($nutrisi['bb'] ?? null), 'nilai' => KelengkapanEmr::teksSatuan($nutrisi['bb'] ?? null, 'kg')],
                    ['label' => 'Tinggi badan', 'filled' => filled($nutrisi['tb'] ?? null), 'nilai' => KelengkapanEmr::teksSatuan($nutrisi['tb'] ?? null, 'cm')],
                    // Opsional — dulu tampil di Detail Kunjungan, tidak dihitung.
                    ['label' => 'SpO2', 'filled' => filled($tv['spo2'] ?? null), 'nilai' => KelengkapanEmr::teksSatuan($tv['spo2'] ?? null, '%'), 'opsional' => true],
                    ['label' => 'GDA', 'filled' => filled($tv['gda'] ?? null), 'nilai' => KelengkapanEmr::teksSatuan($tv['gda'] ?? null, 'mg/dL'), 'opsional' => true],
                ],
            ],
            'a' => [
                'label' => 'Diagnosa',
                'weight' => 25,
                'items' => [
                    [
                        'label' => 'Minimal 1 diagnosa (ICD-10 atau free-text)',
                        'filled' => (!empty($json['diagnosis']) && is_array($json['diagnosis'])) || filled($json['diagnosisFreeText'] ?? null),
                        'nilai' => KelengkapanEmr::gabungTeks([
                            $diagnosaIcd10Teks,
                            $diagnosaIcd10Teks === '' && filled($json['diagnosisFreeText'] ?? null) ? 'Belum dikode ICD-10' : null,
                            filled($json['diagnosisFreeText'] ?? null) ? 'Catatan dokter: ' . $json['diagnosisFreeText'] : null,
                        ], "\n"),
                    ],
                ],
            ],
            'p' => [
                'label' => 'Perencanaan',
                'weight' => 30,
                'items' => array_merge([
                    [
                        'label' => 'Terapi ATAU tindak lanjut',
                        'filled' => filled($r['terapi']['terapi'] ?? null) || filled($r['tindakLanjut']['tindakLanjut'] ?? null),
                        'nilai' => KelengkapanEmr::gabungTeks([
                            filled($r['tindakLanjut']['tindakLanjut'] ?? null)
                                ? 'Tindak lanjut: ' . KelengkapanEmr::gabungTeks([$r['tindakLanjut']['tindakLanjut'], $r['tindakLanjut']['keteranganTindakLanjut'] ?? null], ' — ')
                                : null,
                            filled($r['terapi']['terapi'] ?? null) ? 'Terapi: ' . trim((string) $r['terapi']['terapi']) : null,
                        ], "\n"),
                    ],
                    ['label' => 'TTD dokter pemeriksa', 'filled' => filled($r['pengkajianMedis']['drPemeriksa'] ?? null), 'nilai' => KelengkapanEmr::teks($r['pengkajianMedis']['drPemeriksa'] ?? null)],
                ], KelengkapanEmr::wajibKondisiPulang($json['rjDate'] ?? null)
                    ? [['label' => 'Kondisi saat pulang (wajib SATUSEHAT)', 'filled' => filled($r['kondisiPulang']['kondisiPulang'] ?? null), 'nilai' => KelengkapanEmr::teks($r['kondisiPulang']['kondisiPulang'] ?? null)]]
                    : [], [
                    ['label' => 'Prognosis', 'filled' => filled($r['prognosis']['prognosis'] ?? null), 'nilai' => KelengkapanEmr::teks($r['prognosis']['prognosis'] ?? null), 'opsional' => true],
                ]),
            ],
            'n' => [
                'label' => 'Penilaian',
                'weight' => 10,
                'items' => [
                    ['label' => 'Penilaian nyeri (min 1 entry)', 'filled' => KelengkapanEmr::adaEntriPenilaian($n['nyeri'] ?? null), 'nilai' => KelengkapanEmr::teksEntriPenilaian($n['nyeri'] ?? null, 'nyeri')],
                    ['label' => 'Risiko jatuh (min 1 entry)', 'filled' => KelengkapanEmr::adaEntriPenilaian($n['resikoJatuh'] ?? null), 'nilai' => KelengkapanEmr::teksEntriPenilaian($n['resikoJatuh'] ?? null, 'resikoJatuh')],
                ],
            ],
        ];
    }
}
