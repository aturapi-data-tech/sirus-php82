<?php

namespace App\Http\Traits\Txn\Ri;

use App\Support\AnamnesaRi;
use App\Support\DpjpUtamaRI;
use App\Support\KelengkapanEmr;

/**
 * Hitung persentase kelengkapan EMR Rawat Inap dari JSON datadaftarri_json.
 *
 * Bobot section (weighted) — RI punya 2 section khas (CPPT & Askep) yang
 * tidak ada di RJ/UGD; bobot mereka besar karena merupakan "engine"
 * monitoring harian pasien rawat inap.
 *
 *   S   — Pengkajian Awal     15%  (kondisi masuk, DPJP Utama, keluhan utama, RPD)
 *   O   — Pemeriksaan/TTV     15%  (8 field tanda vital + kesadaran)
 *   A   — Diagnosa            15%  (min 1 ICD-10 atau free-text)
 *   P   — Perencanaan          10%  (tindak lanjut / discharge plan)
 *   N   — Penilaian             5%  (nyeri + risiko jatuh)
 *   C   — CPPT                 20%  (min 1 catatan SOAP harian)
 *   K   — Asuhan Keperawatan   20%  (min 1 diagnosis SDKI + intervensi SIKI)
 *
 * Sejak 2026-10-28 (App\Support\KelengkapanEmr): P menilai Kondisi Saat Pulang (wajib SATUSEHAT) untuk pasien
 * yang PULANG mulai 28/10/2026; A juga menerima diagnosa awal Pengkajian Dokter (JSON); penilaian format
 * lama yang hanya berisi daftar pilihan tak lagi dihitung terisi.
 *
 * Sejak 2026-12-24: S membaca sumber yang sama dengan SATUSEHAT RI —
 *   DPJP          = DPJP Utama di Leveling Dokter (DpjpUtamaRI); bagian1DataUmum.dpjp (tanpa isian di form,
 *                   hanya ada di data lama) tetap diterima sebagai cadangan.
 *   Keluhan utama = AnamnesaRi::keluhanUtama (Pengkajian Dokter, cadangan Pengkajian Awal perawat).
 *   RPD           = SATU butir: AnamnesaRi::riwayatPenyakitDahulu (dokter / deskripsi perawat) ATAU pilihan
 *                   perawat — dulu dua butir (pilihan + deskripsi) padahal pilihannya tak punya opsi "Tidak ada".
 *
 * Aturan "terisi" — sama dengan RJ/UGD: field screening (alergi, RPD)
 * boleh teks "Tidak ada", asal NON-EMPTY.
 *
 * Pure function — tidak query DB. Aman dipanggil per-row di list.
 */
trait EmrCompletenessRITrait
{
    /**
     * @return array{emr: int, sections: array{s: int, o: int, a: int, p: int, n: int, c: int, k: int}}
     */
    public function calculateEmrPercentRI(array $json, ?string $tanggalPulang = null): array
    {
        // JSON mentah (daftar) tak membawa exitDate — pemanggil mengirim kolom exit_date; findDataRI sudah mengisinya.
        $wajibKondisiPulang = KelengkapanEmr::wajibKondisiPulang(($json['exitDate'] ?? '') ?: $tanggalPulang);

        $s = $this->scorePengkajianAwalRI($json);
        $o = $this->scorePemeriksaanRI($json['pengkajianAwalPasienRawatInap']['bagian4PemeriksaanFisik'] ?? []);
        $a = $this->scoreDiagnosaRI($json);
        $p = $this->scorePerencanaanRI($json['perencanaan'] ?? [], $wajibKondisiPulang);
        $n = $this->scorePenilaianRI($json['penilaian'] ?? []);
        $c = $this->scoreCpptRI($json['cppt'] ?? []);
        $k = $this->scoreAskepRI($json['asuhanKeperawatan'] ?? []);

        $total = ($s * 0.15) + ($o * 0.15) + ($a * 0.15) + ($p * 0.10) + ($n * 0.05) + ($c * 0.20) + ($k * 0.20);

        return [
            'emr' => (int) round($total),
            'sections' => [
                's' => (int) round($s),
                'o' => (int) round($o),
                'a' => (int) round($a),
                'p' => (int) round($p),
                'n' => (int) round($n),
                'c' => (int) round($c),
                'k' => (int) round($k),
            ],
        ];
    }

    /**
     * S — Pengkajian Awal: 4 butir wajib (sumber sama dengan SATUSEHAT RI).
     *   - kondisi saat masuk (Pengkajian Awal perawat)
     *   - DPJP Utama (Leveling Dokter; cadangan bagian1DataUmum.dpjp data lama)
     *   - keluhan utama (Pengkajian Dokter, cadangan Pengkajian Awal perawat)
     *   - riwayat penyakit dahulu (dokter / deskripsi / pilihan perawat)
     */
    private function scorePengkajianAwalRI(array $json): int
    {
        $checks = array_column($this->butirPengkajianAwalRI($json), 'terisi');

        return (int) round((array_sum($checks) / count($checks)) * 100);
    }

    /**
     * Butir wajib S — satu tempat untuk skor & daftar periksa agar keduanya tak bisa berbeda.
     *
     * @return array<string, array{terisi: bool, nilai: ?string}> label daftar periksa => status & isi
     */
    private function butirPengkajianAwalRI(array $json): array
    {
        $pengkajianAwal = $json['pengkajianAwalPasienRawatInap'] ?? [];
        $dataUmum = $pengkajianAwal['bagian1DataUmum'] ?? [];
        $riwayatPenyakitPerawat = $pengkajianAwal['bagian2RiwayatPasien']['riwayatPenyakitOperasiCedera'] ?? [];
        $namaDpjpUtama = DpjpUtamaRI::nama($json);
        $keluhanUtama = AnamnesaRi::keluhanUtama($json);
        $riwayatPenyakitDahulu = AnamnesaRi::riwayatPenyakitDahulu($json);

        return [
            'Kondisi saat masuk' => [
                'terisi' => filled($dataUmum['kondisiSaatMasuk'] ?? null),
                'nilai' => KelengkapanEmr::teks($dataUmum['kondisiSaatMasuk'] ?? null),
            ],
            'DPJP Utama (Leveling Dokter)' => [
                'terisi' => DpjpUtamaRI::kode($json) !== '' || filled($dataUmum['dpjp'] ?? null),
                'nilai' => KelengkapanEmr::teks($namaDpjpUtama !== '' ? $namaDpjpUtama : ($dataUmum['dpjp'] ?? null)),
            ],
            'Keluhan utama (Pengkajian Dokter / Pengkajian Awal)' => [
                'terisi' => $keluhanUtama !== '',
                'nilai' => KelengkapanEmr::teks($keluhanUtama),
            ],
            'Riwayat penyakit/operasi/cedera (Pengkajian Dokter / Pengkajian Awal)' => [
                'terisi' => $riwayatPenyakitDahulu !== '' || filled($riwayatPenyakitPerawat['pilihan'] ?? null),
                'nilai' => KelengkapanEmr::gabungTeks([
                    \App\Support\Options\PengkajianAwalRiOptions::RIWAYAT_PENYAKIT[$riwayatPenyakitPerawat['pilihan'] ?? ''] ?? null,
                    $riwayatPenyakitDahulu,
                ], ' — '),
            ],
        ];
    }

    /**
     * O — Pemeriksaan/TTV: 8 field tanda vital + kesadaran.
     * Sumber: pengkajianAwalPasienRawatInap.bagian4PemeriksaanFisik
     */
    private function scorePemeriksaanRI(array $pf): int
    {
        if (empty($pf)) {
            return 0;
        }

        $tv = $pf['tandaVital'] ?? [];
        $neuro = $pf['pemeriksaanSistemOrgan']['neurologi'] ?? [];

        $checks = [
            filled($tv['sistolik'] ?? null),
            filled($tv['distolik'] ?? null),
            filled($tv['frekuensiNadi'] ?? null),
            filled($tv['frekuensiNafas'] ?? null),
            filled($tv['suhu'] ?? null),
            filled($tv['spo2'] ?? null),
            filled($tv['bb'] ?? null),
            filled($tv['tb'] ?? null),
            filled($neuro['tingkatKesadaran']['pilihan'] ?? null),
        ];

        return (int) round((array_sum($checks) / count($checks)) * 100);
    }

    /**
     * A — Diagnosa: minimal 1 entry (ICD-10, free-text, atau diagnosa awal Pengkajian Dokter).
     */
    private function scoreDiagnosaRI(array $json): int
    {
        return $this->adaDiagnosaRI($json) ? 100 : 0;
    }

    private function adaDiagnosaRI(array $json): bool
    {
        return (!empty($json['diagnosis']) && is_array($json['diagnosis']))
            || filled($json['diagnosisFreeText'] ?? null)
            || filled($json['pengkajianDokter']['diagnosaAssesment']['diagnosaAwal'] ?? null);
    }

    /**
     * P — Perencanaan: tindak lanjut / tanggal pulang / discharge plan (salah satu cukup),
     * + Kondisi Saat Pulang bila pasien pulang mulai 28/10/2026.
     */
    private function scorePerencanaanRI(array $p, bool $wajibKondisiPulang = false): int
    {
        if (empty($p)) {
            return 0;
        }

        $checks = [
            filled($p['tindakLanjut']['tindakLanjut'] ?? null)
                || filled($p['tindakLanjut']['tglPulang'] ?? null)
                || filled($p['dischargePlanning']['pelayananBerkelanjutan']['pelayananBerkelanjutan'] ?? null),
        ];
        if ($wajibKondisiPulang) {
            $checks[] = filled($p['kondisiPulang']['kondisiPulang'] ?? null);
        }

        return (int) round((array_sum($checks) / count($checks)) * 100);
    }

    /**
     * N — Penilaian: nyeri + risiko jatuh.
     */
    private function scorePenilaianRI(array $p): int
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
     * C — CPPT: minimal 1 entry catatan perkembangan terintegrasi.
     * Khas RI — wajib monitor harian.
     */
    private function scoreCpptRI(array $cppt): int
    {
        return !empty($cppt) ? 100 : 0;
    }

    /**
     * K — Asuhan Keperawatan: minimal 1 diagnosis SDKI + intervensi SIKI.
     * Khas RI — wajib askep harian per shift.
     */
    private function scoreAskepRI(array $askep): int
    {
        return !empty($askep) ? 100 : 0;
    }

    /**
     * Checklist per-section: label + filled status untuk setiap field yang
     * dihitung di score* methods. Dipakai modal info-kelengkapan-emr agar
     * user tahu field mana yang sudah/belum diisi (bukan cuma % total).
     *
     * Item ber-'opsional' => true hanya tampil (kolom tambahan) — TIDAK dihitung di score*.
     *
     * @return array<string, array{label: string, weight: int, items: array<int, array{label: string, filled: bool, opsional?: bool}>}>
     */
    public function collectChecklistRI(array $json, ?string $tanggalPulang = null): array
    {
        $wajibKondisiPulang = KelengkapanEmr::wajibKondisiPulang(($json['exitDate'] ?? '') ?: $tanggalPulang);
        $pa = $json['pengkajianAwalPasienRawatInap'] ?? [];
        $b4 = $pa['bagian4PemeriksaanFisik'] ?? [];
        $butirPengkajianAwalList = [];
        foreach ($this->butirPengkajianAwalRI($json) as $labelButir => $butir) {
            $butirPengkajianAwalList[] = ['label' => $labelButir, 'filled' => $butir['terisi'], 'nilai' => $butir['nilai']];
        }
        $tv = $b4['tandaVital'] ?? [];
        $neuro = $b4['pemeriksaanSistemOrgan']['neurologi'] ?? [];
        $p = $json['perencanaan'] ?? [];
        $n = $json['penilaian'] ?? [];
        $tindakLanjut = $p['tindakLanjut'] ?? [];
        $kodeTindakLanjut = (string) (($tindakLanjut['tindakLanjutKode'] ?? '') ?: ($tindakLanjut['tindakLanjut'] ?? ''));
        $diagnosaIcd10Teks = KelengkapanEmr::teksDiagnosaIcd10((array) ($json['diagnosis'] ?? []));
        $cpptList = array_values(array_filter((array) ($json['cppt'] ?? []), 'is_array'));
        $askepList = array_values(array_filter((array) ($json['asuhanKeperawatan'] ?? []), 'is_array'));
        $statusEmosional = AnamnesaRi::statusEmosional($json);

        return [
            's' => [
                'label' => 'Pengkajian Awal Pasien Rawat Inap',
                'weight' => 15,
                'items' => [
                    ...$butirPengkajianAwalList,
                    // Opsional — tampil, TIDAK dihitung ke persentase (dikirim SATUSEHAT bila diisi).
                    ['label' => 'Keluhan penyerta (Pengkajian Dokter)', 'filled' => AnamnesaRi::keluhanPenyerta($json) !== '', 'nilai' => KelengkapanEmr::teks(AnamnesaRi::keluhanPenyerta($json)), 'opsional' => true],
                    ['label' => 'Riwayat penyakit keluarga', 'filled' => AnamnesaRi::riwayatPenyakitKeluarga($json) !== '', 'nilai' => KelengkapanEmr::teks(AnamnesaRi::riwayatPenyakitKeluarga($json)), 'opsional' => true],
                    ['label' => 'Status emosional (Pengkajian Awal)', 'filled' => $statusEmosional[0] !== '', 'nilai' => KelengkapanEmr::teks($statusEmosional[1] ?? null), 'opsional' => true],
                ],
            ],
            'o' => [
                'label' => 'Pemeriksaan / Tanda Vital',
                'weight' => 15,
                'items' => [
                    ['label' => 'Tekanan darah sistolik', 'filled' => filled($tv['sistolik'] ?? null), 'nilai' => KelengkapanEmr::teksSatuan($tv['sistolik'] ?? null, 'mmHg')],
                    ['label' => 'Tekanan darah distolik', 'filled' => filled($tv['distolik'] ?? null), 'nilai' => KelengkapanEmr::teksSatuan($tv['distolik'] ?? null, 'mmHg')],
                    ['label' => 'Frekuensi nadi', 'filled' => filled($tv['frekuensiNadi'] ?? null), 'nilai' => KelengkapanEmr::teksSatuan($tv['frekuensiNadi'] ?? null, 'x/mnt')],
                    ['label' => 'Frekuensi napas', 'filled' => filled($tv['frekuensiNafas'] ?? null), 'nilai' => KelengkapanEmr::teksSatuan($tv['frekuensiNafas'] ?? null, 'x/mnt')],
                    ['label' => 'Suhu', 'filled' => filled($tv['suhu'] ?? null), 'nilai' => KelengkapanEmr::teksSatuan($tv['suhu'] ?? null, '°C')],
                    ['label' => 'SpO2', 'filled' => filled($tv['spo2'] ?? null), 'nilai' => KelengkapanEmr::teksSatuan($tv['spo2'] ?? null, '%')],
                    ['label' => 'Berat badan', 'filled' => filled($tv['bb'] ?? null), 'nilai' => KelengkapanEmr::teksSatuan($tv['bb'] ?? null, 'kg')],
                    ['label' => 'Tinggi badan', 'filled' => filled($tv['tb'] ?? null), 'nilai' => KelengkapanEmr::teksSatuan($tv['tb'] ?? null, 'cm')],
                    ['label' => 'Tingkat kesadaran (neurologi)', 'filled' => filled($neuro['tingkatKesadaran']['pilihan'] ?? null), 'nilai' => KelengkapanEmr::teks($neuro['tingkatKesadaran']['pilihan'] ?? null)],
                ],
            ],
            'a' => [
                'label' => 'Diagnosa',
                'weight' => 15,
                'items' => [
                    [
                        'label' => 'Minimal 1 diagnosa (ICD-10, free-text, atau diagnosa awal Pengkajian Dokter)',
                        'filled' => $this->adaDiagnosaRI($json),
                        'nilai' => KelengkapanEmr::gabungTeks([
                            $diagnosaIcd10Teks,
                            $diagnosaIcd10Teks === '' && AnamnesaRi::diagnosaAwal($json) !== '' ? 'Belum dikode ICD-10' : null,
                            AnamnesaRi::diagnosaAwal($json) !== '' ? 'Diagnosa awal: ' . AnamnesaRi::diagnosaAwal($json) : null,
                        ], "\n"),
                    ],
                ],
            ],
            'p' => [
                'label' => 'Perencanaan / Discharge',
                'weight' => 10,
                'items' => array_merge([
                    ['label' => 'Tindak lanjut (cukup salah satu)', 'filled' => filled($tindakLanjut['tindakLanjut'] ?? null),
                        'nilai' => $kodeTindakLanjut === '' ? null : KelengkapanEmr::teks(\App\Support\Terminologi\B02EncounterDischargeDisposition::label($kodeTindakLanjut) ?: $kodeTindakLanjut)],
                    ['label' => 'Tanggal pulang (cukup salah satu)', 'filled' => filled($tindakLanjut['tglPulang'] ?? null), 'nilai' => KelengkapanEmr::teks($tindakLanjut['tglPulang'] ?? null)],
                    ['label' => 'Discharge planning — pelayanan berkelanjutan (cukup salah satu)', 'filled' => filled($p['dischargePlanning']['pelayananBerkelanjutan']['pelayananBerkelanjutan'] ?? null),
                        'nilai' => KelengkapanEmr::gabungTeks([$p['dischargePlanning']['pelayananBerkelanjutan']['pelayananBerkelanjutan'] ?? null, $p['dischargePlanning']['pelayananBerkelanjutan']['ketPelayananBerkelanjutan'] ?? null], ' — ')],
                ], $wajibKondisiPulang
                    ? [['label' => 'Kondisi saat pulang (wajib SATUSEHAT)', 'filled' => filled($p['kondisiPulang']['kondisiPulang'] ?? null), 'nilai' => KelengkapanEmr::teks($p['kondisiPulang']['kondisiPulang'] ?? null)]]
                    : [], [
                    ['label' => 'Prognosis', 'filled' => filled($p['prognosis']['prognosis'] ?? null), 'nilai' => KelengkapanEmr::teks($p['prognosis']['prognosis'] ?? null), 'opsional' => true],
                    ['label' => 'Diet (Pengkajian Dokter — rencana)', 'filled' => filled($json['pengkajianDokter']['rencana']['diet'] ?? null), 'nilai' => KelengkapanEmr::teks($json['pengkajianDokter']['rencana']['diet'] ?? null), 'opsional' => true],
                    ['label' => 'Edukasi terintegrasi (min 1 entri)', 'filled' => !empty($json['edukasiPasienTerintegrasi']),
                        'nilai' => !empty($json['edukasiPasienTerintegrasi']) && is_array($json['edukasiPasienTerintegrasi']) ? count($json['edukasiPasienTerintegrasi']) . ' entri' : null, 'opsional' => true],
                ]),
            ],
            'n' => [
                'label' => 'Penilaian',
                'weight' => 5,
                'items' => [
                    ['label' => 'Penilaian nyeri (min 1 entry)', 'filled' => KelengkapanEmr::adaEntriPenilaian($n['nyeri'] ?? null), 'nilai' => KelengkapanEmr::teksEntriPenilaian($n['nyeri'] ?? null, 'nyeri')],
                    ['label' => 'Risiko jatuh (min 1 entry)', 'filled' => KelengkapanEmr::adaEntriPenilaian($n['resikoJatuh'] ?? null), 'nilai' => KelengkapanEmr::teksEntriPenilaian($n['resikoJatuh'] ?? null, 'resikoJatuh')],
                ],
            ],
            'c' => [
                'label' => 'CPPT — Catatan Perkembangan Pasien Terintegrasi',
                'weight' => 20,
                'items' => [
                    ['label' => 'Minimal 1 entry CPPT (SOAP harian)', 'filled' => !empty($json['cppt']),
                        'nilai' => $cpptList === [] ? null : KelengkapanEmr::gabungTeks([
                            count($cpptList) . ' entri',
                            filled(end($cpptList)['tglCPPT'] ?? null) ? 'terakhir ' . end($cpptList)['tglCPPT'] : null,
                            KelengkapanEmr::gabungTeks([end($cpptList)['profession'] ?? null, end($cpptList)['petugasCPPT'] ?? null], ' — '),
                        ])],
                ],
            ],
            'k' => [
                'label' => 'Asuhan Keperawatan (SDKI / SLKI / SIKI)',
                'weight' => 20,
                'items' => [
                    ['label' => 'Minimal 1 diagnosis SDKI + intervensi SIKI', 'filled' => !empty($json['asuhanKeperawatan']),
                        'nilai' => $askepList === [] ? null : KelengkapanEmr::gabungTeks([
                            count($askepList) . ' entri',
                            collect($askepList)->pluck('diagKepDesc')->filter()->unique()->take(3)->implode('; '),
                        ])],
                ],
            ],
        ];
    }
}
