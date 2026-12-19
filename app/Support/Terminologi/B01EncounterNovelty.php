<?php

namespace App\Support\Terminologi;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 2. Encounter → Encounter.extension (CodeSystem encounter-novelty)
// │ Jalur       : RJ
// │ Arah data   : datadaftarpolirj_json.passStatus · kunjunganId · postInap
// │               → EncounterToFacility / EncounterToSpecialty / EncounterToEpisode
// │ Dipakai oleh: EncounterTrait::pasangStatusPasienBaruLama() ← langkah encounter RJ (Kirim/*)
// │ Catatan     : tersimpan di satusehat.statusPasienBaruLama; dipasang saat create & finish
// └─────────────────────────────────────────────────────────────────────────

/**
 * B01EncounterNovelty — status pengunjung baru/lama pada Encounter SATUSEHAT.
 *
 * Nama kelas mengikuti nama CodeSystem SATUSEHAT-nya: `encounter-novelty`.
 *
 * FUNGSI: menentukan nilai tiga extension Encounter (Playbook RJ v7.0 / RI v6.0 / IGD v6.1)
 * yang dibaca SIRS Online untuk RL 3.4 (pengunjung baru/lama) dan RL 3.5 (kunjungan baru/lama).
 * Tanpa extension ini, SATUSEHAT tidak bisa membedakan pasien baru dari pasien lama.
 *
 * Bentuk yang dikirim (satu baris per extension):
 *   {"url": "https://fhir.kemkes.go.id/r4/StructureDefinition/EncounterToFacility", "valueCode": "new"}
 * URL terbukti dikenali validator staging (uji simulator 15/12/2026: nilai di luar CodeSystem
 * dibalas 11100; nilainya ikut bertahan setelah PUT finished).
 *
 * SUMBER = JSON kunjungan saja (keputusan user 2026-12-18: "usahakan semua data pake json
 * model"); tidak menghitung dari riwayat kunjungan di tabel. Yang tidak bisa dipastikan dari
 * JSON dikirim `unknown`, bukan ditebak.
 *
 * Pemakai: kartu kirim-encounter RJ (create & finish) lewat EncounterTrait::pasangStatusPasienBaruLama().
 */
class B01EncounterNovelty
{
    /** Awalan URL StructureDefinition extension SATUSEHAT; nama extension ditempel di belakangnya. */
    public const URL_DASAR = 'https://fhir.kemkes.go.id/r4/StructureDefinition/';

    /**
     * Tiga extension status pengunjung (nama resmi SATUSEHAT => arti).
     *  - EncounterToFacility  : pasien baru/lama di RUMAH SAKIT ini (lintas RJ, UGD, RI).
     *  - EncounterToSpecialty : pasien baru/lama di POLI/SPESIALISASI kunjungan ini.
     *  - EncounterToEpisode   : kunjungan ini membuka EPISODE pelayanan baru, atau lanjutan
     *                           episode sebelumnya (kontrol, pasca rawat inap).
     */
    public const EXTENSION = [
        'EncounterToFacility' => 'Status pengunjung (ke rumah sakit)',
        'EncounterToSpecialty' => 'Status kunjungan ke poli/spesialisasi',
        'EncounterToEpisode' => 'Status episode pelayanan',
    ];

    /**
     * Isi CodeSystem encounter-novelty (valueCode => label tampilan).
     *  - new       : pertama kali.
     *  - returning : pernah sebelumnya / lanjutan.
     *  - unknown   : tidak bisa dipastikan dari data (lebih jujur daripada menebak).
     */
    public const NILAI = ['new' => 'Baru', 'returning' => 'Lama', 'unknown' => 'Tidak diketahui'];

    /** `kunjunganId` pendaftaran RJ = Kontrol (lihat kunjunganOptions di daftar-rj-actions). */
    private const KUNJUNGAN_KONTROL = '3';

    /** `kunjunganId` yang berarti rujukan baru: 1 Rujukan FKTP, 2 Rujukan Internal, 4 Rujukan Antar RS. */
    private const KUNJUNGAN_RUJUKAN_BARU = ['1', '2', '4'];

    /**
     * Status pengunjung kunjungan Rawat Jalan, dari datadaftarpolirj_json.
     *
     *  - EncounterToFacility  : toggle "Pasien Baru" di pendaftaran (`passStatus` N = new, O = returning).
     *  - EncounterToSpecialty : Kontrol → returning; pasien baru ke RS pasti baru ke poli → new;
     *                           selain itu unknown (pasien lama dengan rujukan baru: JSON tidak
     *                           tahu apakah dia pernah ke poli ini).
     *  - EncounterToEpisode   : Kontrol / Post Inap → returning; rujukan baru → new.
     *
     * @return array<string, string> nama extension => valueCode
     */
    public static function rawatJalan(array $dataRJ): array
    {
        $passStatus = (string) ($dataRJ['passStatus'] ?? '');
        $kunjunganId = (string) ($dataRJ['kunjunganId'] ?? '');
        // Data lama menyimpan postInap sebagai array kosong — hanya nilai tunggal '1' yang berarti Post Inap.
        $postInap = is_scalar($dataRJ['postInap'] ?? null) && (string) $dataRJ['postInap'] === '1';

        $keFasyankes = match ($passStatus) {
            'N' => 'new',
            'O' => 'returning',
            default => 'unknown',
        };

        $kePoli = 'unknown';
        if ($kunjunganId === self::KUNJUNGAN_KONTROL) {
            $kePoli = 'returning';
        }
        if ($keFasyankes === 'new') {
            $kePoli = 'new';
        }

        $episode = 'unknown';
        if (in_array($kunjunganId, self::KUNJUNGAN_RUJUKAN_BARU, true)) {
            $episode = 'new';
        }
        if ($kunjunganId === self::KUNJUNGAN_KONTROL || $postInap) {
            $episode = 'returning';
        }

        return [
            'EncounterToFacility' => $keFasyankes,
            'EncounterToSpecialty' => $kePoli,
            'EncounterToEpisode' => $episode,
        ];
    }

    /**
     * Baris pratinjau kartu Encounter: label Indonesia + nilai (Baru/Lama/Tidak diketahui)
     * + nama extension, supaya petugas melihat persis apa yang akan dikirim.
     */
    public static function ringkas(array $statusPasienBaruLama): array
    {
        $barisList = [];
        foreach (self::EXTENSION as $nama => $label) {
            $nilai = $statusPasienBaruLama[$nama] ?? 'unknown';
            $barisList[] = ['label' => $label, 'nilai' => self::NILAI[$nilai] ?? $nilai, 'ket' => $nama];
        }

        return $barisList;
    }
}
