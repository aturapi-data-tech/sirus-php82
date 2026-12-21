<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Condition (previous-condition, SNOMED CT) — Playbook IGD bab 4b (port RJ 3d)
// │ Jalur       : UGD
// │ Arah data   : anamnesa.riwayatPenyakitSekarangUmum.snomedList[] → active   + onsetPeriod.start (tglMulai)
// │               anamnesa.riwayatPenyakitDahulu.snomedList[]       → inactive + onsetAge (usiaTahun)
// │               (diisi di Coding SATUSEHAT UGD) + rjDate + IHS dokter UGD (dr_uuid)
// │ Menunjuk ke : Patient · Encounter · Practitioner (recorder = Perawat Penerima (cadangan dokter UGD))
// │ Urutan kirim: sesudah chief-complaint
// │ Simpan key  : satusehat.riwayatPenyakitSekarangIds · riwayatPenyakitDahuluIds = [snomedCode => conditionId]
// │ Dipakai oleh: kartu umum (jalur UGD)
// │ Catatan     : dipindah dari kartu Volt ugd/satu-sehat/⚡kirim-riwayat-penyakit (2026-12-20). OPSIONAL —
// │               daftar kosong = dilewati. Kode yang sudah terkirim tak dikirim ulang. Recorder TETAP dokter UGD
// │               seperti kartu lama (RJ memakai Perawat Penerima — UGD tak punya padanan di kartu lama).
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ConditionTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\RiwayatPenyakitPribadi;
use Carbon\Carbon;

/** Riwayat penyakit pribadi UGD (sekarang & dahulu): satu Condition per kode; satu gagal tak menghanguskan yang lain. */
class RiwayatPenyakitUgd extends LangkahKirim
{
    use ConditionTrait;

    /** Jenis → [node anamnesa, key hasil di node satusehat]. */
    private const SUMBER = [
        RiwayatPenyakitPribadi::JENIS_SEKARANG => ['riwayatPenyakitSekarangUmum', 'riwayatPenyakitSekarangIds'],
        RiwayatPenyakitPribadi::JENIS_DAHULU => ['riwayatPenyakitDahulu', 'riwayatPenyakitDahuluIds'],
    ];

    public function __construct(private SumberDataUgd $sumberDataUgd) {}

    public function nama(): string
    {
        return 'riwayat-penyakit';
    }

    public function judul(): string
    {
        return 'Riwayat Penyakit';
    }

    public function keterangan(): string
    {
        return 'Riwayat penyakit pribadi sekarang & dahulu (SNOMED CT), opsional.';
    }

    public function keyMilik(): array
    {
        return array_column(self::SUMBER, 1);
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $dataKunjunganUgd = $konteks->dataKunjungan;

        // Hanya key yang sudah ada / bertambah yang ditulis (sama dengan kartu lama: key jenis tanpa kiriman tak dibuat).
        $idPerKeyHasil = [];
        $antreanList = [];
        foreach (self::SUMBER as $jenisRiwayatPenyakit => [$nodeRiwayatPenyakit, $keyIdRiwayatPenyakit]) {
            if ($konteks->satuSehat($keyIdRiwayatPenyakit) !== null) {
                $idPerKeyHasil[$keyIdRiwayatPenyakit] = (array) $konteks->satuSehat($keyIdRiwayatPenyakit);
            }
            foreach ($dataKunjunganUgd['anamnesa'][$nodeRiwayatPenyakit]['snomedList'] ?? [] as $snomedRiwayatPenyakit) {
                if (!isset($idPerKeyHasil[$keyIdRiwayatPenyakit][$snomedRiwayatPenyakit['snomedCode'] ?? ''])) {
                    $antreanList[] = [$jenisRiwayatPenyakit, $keyIdRiwayatPenyakit, $snomedRiwayatPenyakit];
                }
            }
        }
        if (empty($antreanList)) {
            $adaKode = collect(self::SUMBER)->contains(fn($sumberRiwayatPenyakit) => !empty($dataKunjunganUgd['anamnesa'][$sumberRiwayatPenyakit[0]]['snomedList']));

            return $adaKode
                ? HasilKirim::sudahTerkirim('Semua kode riwayat penyakit sudah pernah dikirim.')
                : HasilKirim::dilewati('Belum ada kode riwayat penyakit — isi lewat menu Coding SATUSEHAT (opsional), dilewati.');
        }

        $ihsPasien = $this->sumberDataUgd->ihsPasien($dataKunjunganUgd) ?: throw new \DomainException('Patient IHS Number kosong.');
        // Kartu lama: dr_uuid dokter UGD, boleh kosong (builder yang memutuskan).
        $ihsPerawatPenerimaUgd = $this->sumberDataUgd->ihsPerawatPenerimaAtauDokter($dataKunjunganUgd);
        $waktuIso = $this->sumberDataUgd->tanggal((string) ($dataKunjunganUgd['rjDate'] ?? ''), 'Tanggal masuk UGD (rj_date)')->toIso8601String();

        $gagalList = [];       // gangguan kirim (jaringan/SATUSEHAT) → diulang antrean
        $gagalDataList = [];   // data rusak (tglMulai tak terbaca) → mengulang tak menolong, betulkan di EMR
        foreach ($antreanList as [$jenisRiwayatPenyakit, $keyIdRiwayatPenyakit, $snomedRiwayatPenyakit]) {
            $namaPenyakit = RiwayatPenyakitPribadi::namaBaris($snomedRiwayatPenyakit);
            $tglMulaiIso = null;
            if ($jenisRiwayatPenyakit === RiwayatPenyakitPribadi::JENIS_SEKARANG) {
                try {
                    // Tanggal + jam (awal hari): tanggal saja ditolak SATUSEHAT (10841, PROD 2026-12-21).
                    $tglMulaiIso = Carbon::createFromFormat('d/m/Y', (string) ($snomedRiwayatPenyakit['tglMulai'] ?? ''))->startOfDay()->toIso8601String();
                } catch (\Throwable) {
                    $gagalDataList[] = $namaPenyakit . " (tanggal mulai '" . ($snomedRiwayatPenyakit['tglMulai'] ?? '') . "' tidak terbaca)";
                    continue;
                }
            }
            try {
                $responsRiwayatPenyakit = $this->createRiwayatPenyakitPribadi([
                    'patientId'      => $ihsPasien,
                    'encounterId'    => $encounterId,
                    'jenis'          => $jenisRiwayatPenyakit,
                    'snomedCode'     => $snomedRiwayatPenyakit['snomedCode'],
                    'snomedDisplay'  => $snomedRiwayatPenyakit['snomedDisplayEn'] ?? '',
                    'teks'           => $snomedRiwayatPenyakit['snomedDisplayId'] ?? '',
                    'tglMulaiIso'    => $tglMulaiIso,
                    'usiaTahun'      => $snomedRiwayatPenyakit['usiaTahun'] ?? null,
                    'waktuIso'       => $waktuIso,
                    'practitionerId' => $ihsPerawatPenerimaUgd,
                ]);
                if (empty($responsRiwayatPenyakit['id'])) {
                    $gagalList[] = $namaPenyakit . ' (respons tanpa id)';
                    continue;
                }
                $idPerKeyHasil[$keyIdRiwayatPenyakit][$snomedRiwayatPenyakit['snomedCode']] = $responsRiwayatPenyakit['id'];
            } catch (\Throwable $exception) {
                // Per kode: satu yang gagal tidak menghanguskan yang sudah berhasil.
                $gagalList[] = $namaPenyakit . ' (' . $this->ringkasGalat($exception) . ')';
            }
        }

        // Yang berhasil tetap disimpan walau sebagian gagal — kirim ulang tak menggandakan.
        if (!empty($idPerKeyHasil)) {
            $konteks->simpan($idPerKeyHasil);
        }

        $semuaGagal = implode('; ', array_merge($gagalList, $gagalDataList));
        if (!empty($gagalList)) {
            return HasilKirim::gagalSementara('Sebagian riwayat penyakit gagal: ' . $semuaGagal);
        }
        if (!empty($gagalDataList)) {
            // Hanya data rusak: gagal DATA (tidak diulang antrean) — yang lain sudah tersimpan.
            return HasilKirim::gagal('Sebagian riwayat penyakit tidak dikirim, betulkan datanya di EMR: ' . $semuaGagal);
        }

        return HasilKirim::sukses('Riwayat penyakit berhasil dikirim (' . count($antreanList) . ' kode).');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada kode riwayat penyakit — isi lewat menu Coding SATUSEHAT (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $pratinjauRiwayatPenyakitUgdList = [];
        foreach (self::SUMBER as $jenisRiwayatPenyakit => [$nodeRiwayatPenyakit, $keyIdRiwayatPenyakit]) {
            $idTerkirim = (array) $konteks->satuSehat($keyIdRiwayatPenyakit, []);
            foreach ($konteks->dataKunjungan['anamnesa'][$nodeRiwayatPenyakit]['snomedList'] ?? [] as $snomedRiwayatPenyakit) {
                $pratinjauRiwayatPenyakitUgdList[] = [
                    'label' => RiwayatPenyakitPribadi::namaBaris($snomedRiwayatPenyakit),
                    'nilai' => (string) ($snomedRiwayatPenyakit['snomedCode'] ?? ''),
                    'ket' => ($jenisRiwayatPenyakit === RiwayatPenyakitPribadi::JENIS_SEKARANG ? 'sekarang, ' : 'dahulu, ') . RiwayatPenyakitPribadi::keteranganBaris($snomedRiwayatPenyakit)
                        . (isset($idTerkirim[$snomedRiwayatPenyakit['snomedCode'] ?? '']) ? ' — sudah terkirim' : ' — akan dikirim'),
                ];
            }
        }

        return $pratinjauRiwayatPenyakitUgdList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahTerkirim = 0;
        $jumlahKode = 0;
        foreach (self::SUMBER as [$nodeRiwayatPenyakit, $keyIdRiwayatPenyakit]) {
            $jumlahTerkirim += count((array) $konteks->satuSehat($keyIdRiwayatPenyakit, []));
            $jumlahKode += count($konteks->dataKunjungan['anamnesa'][$nodeRiwayatPenyakit]['snomedList'] ?? []);
        }
        $semuaTerkirim = $jumlahTerkirim > 0 && $jumlahTerkirim >= $jumlahKode;

        return new KeadaanKartu(
            terkirim: $semuaTerkirim,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $semuaTerkirim ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahTerkirim > 0 ? [KeadaanKartu::catatan("{$jumlahTerkirim}/{$jumlahKode} kode terkirim", 'sukses')] : [],
        );
    }
}
