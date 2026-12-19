<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Condition (previous-condition, SNOMED CT) — Playbook RJ bab 3d
// │ Jalur       : RJ
// │ Arah data   : anamnesa.riwayatPenyakitSekarangUmum.snomedList[] → active   + onsetPeriod.start (tglMulai)
// │               anamnesa.riwayatPenyakitDahulu.snomedList[]       → inactive + onsetAge (usiaTahun)
// │               (diisi di Coding SATUSEHAT) + rjDate + IHS Perawat Penerima (cadangan dr_uuid)
// │ Menunjuk ke : Patient · Encounter · Practitioner (recorder = Perawat Penerima, cadangan dokter poli)
// │ Urutan kirim: sesudah keluhan-penyerta
// │ Simpan key  : satusehat.riwayatPenyakitSekarangIds · riwayatPenyakitDahuluIds = [snomedCode => conditionId]
// │ Dipakai oleh: kartu umum
// │ Catatan     : OPSIONAL — daftar kosong = dilewati. Kode yang sudah terkirim tak dikirim ulang.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ConditionTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Support\RiwayatPenyakitPribadi;
use Carbon\Carbon;

/** Riwayat penyakit pribadi RJ (sekarang & dahulu): satu Condition per kode; satu gagal tak menghanguskan yang lain. */
class RiwayatPenyakitRj extends LangkahKirim
{
    use ConditionTrait;

    /** Jenis → [node anamnesa, key hasil di node satusehat]. */
    private const SUMBER = [
        RiwayatPenyakitPribadi::JENIS_SEKARANG => ['riwayatPenyakitSekarangUmum', 'riwayatPenyakitSekarangIds'],
        RiwayatPenyakitPribadi::JENIS_DAHULU => ['riwayatPenyakitDahulu', 'riwayatPenyakitDahuluIds'],
    ];

    public function __construct(private SumberDataRj $sumberDataRj) {}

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
        $data = $konteks->dataKunjungan;

        // Hanya key yang sudah ada / bertambah yang ditulis (sama dengan kartu lama: key jenis tanpa kiriman tak dibuat).
        $idPerKeyHasil = [];
        $antreanList = [];
        foreach (self::SUMBER as $jenis => [$node, $keyHasil]) {
            if ($konteks->satuSehat($keyHasil) !== null) {
                $idPerKeyHasil[$keyHasil] = (array) $konteks->satuSehat($keyHasil);
            }
            foreach ($data['anamnesa'][$node]['snomedList'] ?? [] as $entri) {
                if (!isset($idPerKeyHasil[$keyHasil][$entri['snomedCode'] ?? ''])) {
                    $antreanList[] = [$jenis, $keyHasil, $entri];
                }
            }
        }
        if (empty($antreanList)) {
            $adaKode = collect(self::SUMBER)->contains(fn($sumber) => !empty($data['anamnesa'][$sumber[0]]['snomedList']));

            return $adaKode
                ? HasilKirim::sudahTerkirim('Semua kode riwayat penyakit sudah pernah dikirim.')
                : HasilKirim::dilewati('Belum ada kode riwayat penyakit — isi lewat menu Coding SATUSEHAT (opsional), dilewati.');
        }

        $ihsPasien = $this->sumberDataRj->ihsPasien($data) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsPerawat = $this->sumberDataRj->ihsPerawatAtauDokter($data);
        $waktuIso = $this->sumberDataRj->tanggal((string) ($data['rjDate'] ?? ''), 'Tanggal kunjungan')->toIso8601String();

        $gagalList = [];       // gangguan kirim (jaringan/SATUSEHAT) → diulang antrean
        $gagalDataList = [];   // data rusak (tglMulai tak terbaca) → mengulang tak menolong, betulkan di EMR
        foreach ($antreanList as [$jenis, $keyHasil, $entri]) {
            $namaPenyakit = RiwayatPenyakitPribadi::namaBaris($entri);
            $tglMulaiIso = null;
            if ($jenis === RiwayatPenyakitPribadi::JENIS_SEKARANG) {
                try {
                    $tglMulaiIso = Carbon::createFromFormat('d/m/Y', (string) ($entri['tglMulai'] ?? ''))->format('Y-m-d');
                } catch (\Throwable) {
                    $gagalDataList[] = $namaPenyakit . " (tanggal mulai '" . ($entri['tglMulai'] ?? '') . "' tidak terbaca)";
                    continue;
                }
            }
            try {
                $respons = $this->createRiwayatPenyakitPribadi([
                    'patientId'      => $ihsPasien,
                    'encounterId'    => $encounterId,
                    'jenis'          => $jenis,
                    'snomedCode'     => $entri['snomedCode'],
                    'snomedDisplay'  => $entri['snomedDisplayEn'] ?? '',
                    'teks'           => $entri['snomedDisplayId'] ?? '',
                    'tglMulaiIso'    => $tglMulaiIso,
                    'usiaTahun'      => $entri['usiaTahun'] ?? null,
                    'waktuIso'       => $waktuIso,
                    'practitionerId' => $ihsPerawat,
                ]);
                if (empty($respons['id'])) {
                    $gagalList[] = $namaPenyakit . ' (respons tanpa id)';
                    continue;
                }
                $idPerKeyHasil[$keyHasil][$entri['snomedCode']] = $respons['id'];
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
        $barisList = [];
        foreach (self::SUMBER as $jenis => [$node, $keyHasil]) {
            $idTerkirim = (array) $konteks->satuSehat($keyHasil, []);
            foreach ($konteks->dataKunjungan['anamnesa'][$node]['snomedList'] ?? [] as $entri) {
                $barisList[] = [
                    'label' => RiwayatPenyakitPribadi::namaBaris($entri),
                    'nilai' => (string) ($entri['snomedCode'] ?? ''),
                    'ket' => ($jenis === RiwayatPenyakitPribadi::JENIS_SEKARANG ? 'sekarang, ' : 'dahulu, ') . RiwayatPenyakitPribadi::keteranganBaris($entri)
                        . (isset($idTerkirim[$entri['snomedCode'] ?? '']) ? ' — sudah terkirim' : ' — akan dikirim'),
                ];
            }
        }

        return $barisList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahTerkirim = 0;
        $jumlahKode = 0;
        foreach (self::SUMBER as [$node, $keyHasil]) {
            $jumlahTerkirim += count((array) $konteks->satuSehat($keyHasil, []));
            $jumlahKode += count($konteks->dataKunjungan['anamnesa'][$node]['snomedList'] ?? []);
        }
        $tuntas = $jumlahTerkirim > 0 && $jumlahTerkirim >= $jumlahKode;

        return new KeadaanKartu(
            terkirim: $tuntas,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $tuntas ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahTerkirim > 0 ? [KeadaanKartu::catatan("{$jumlahTerkirim}/{$jumlahKode} kode terkirim", 'sukses')] : [],
        );
    }
}
