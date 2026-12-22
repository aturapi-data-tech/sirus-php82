<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Condition (previous-condition, SNOMED CT) — Playbook RI bab 3d
// │ Jalur       : RI
// │ Arah data   : datadaftarri_json.kodingSatuSehat.riwayatPenyakitSekarang.snomedList[] → active + onsetPeriod.start (tglMulai)
// │               datadaftarri_json.kodingSatuSehat.riwayatPenyakitDahulu.snomedList[]   → inactive + onsetAge (usiaTahun)
// │               (diisi di Coding SATUSEHAT RI) + entryDate + drId DPJP → dr_uuid
// │ Menunjuk ke : Patient · Encounter · Practitioner DPJP (recorder, bila IHS-nya ada)
// │ Urutan kirim: sesudah keluhan-penyerta
// │ Simpan key  : satusehat.riwayatPenyakitSekarangIds · riwayatPenyakitDahuluIds = [snomedCode => conditionId]
// │ Dipakai oleh: kartu umum (jalur RI)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-riwayat-penyakit (2026-12-20), payload sama.
// │               OPSIONAL — daftar kosong = dilewati. Kode yang sudah terkirim tak dikirim ulang. Tambahan
// │               (pola RiwayatPenyakitUgd): tglMulai tak terbaca = gagal DATA (tidak diulang antrean), dipisah dari
// │               galat kirim.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ConditionTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\AnamnesaRi;
use App\Support\RiwayatPenyakitPribadi;
use Carbon\Carbon;

/** Riwayat penyakit pribadi RI (sekarang & dahulu): satu Condition per kode; satu gagal tak menghanguskan yang lain. */
class RiwayatPenyakitRi extends LangkahKirim
{
    use ConditionTrait;

    /** Jenis → [key daftar di node kodingSatuSehat, key hasil di node satusehat]. */
    private const SUMBER = [
        RiwayatPenyakitPribadi::JENIS_SEKARANG => ['riwayatPenyakitSekarang', 'riwayatPenyakitSekarangIds'],
        RiwayatPenyakitPribadi::JENIS_DAHULU => ['riwayatPenyakitDahulu', 'riwayatPenyakitDahuluIds'],
    ];

    public function __construct(protected SumberDataRi $sumberDataRi) {}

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
        $dataKunjunganRi = $konteks->dataKunjungan;

        // Hanya key yang sudah ada / bertambah yang ditulis (sama dengan kartu lama: key jenis tanpa kiriman tak dibuat).
        $idPerKeyHasil = [];
        $antreanList = [];
        foreach (self::SUMBER as $jenisRiwayatPenyakit => [$nodeRiwayatPenyakit, $keyIdRiwayatPenyakit]) {
            if ($konteks->satuSehat($keyIdRiwayatPenyakit) !== null) {
                $idPerKeyHasil[$keyIdRiwayatPenyakit] = (array) $konteks->satuSehat($keyIdRiwayatPenyakit);
            }
            foreach ($this->snomedList($dataKunjunganRi, $nodeRiwayatPenyakit) as $snomedRiwayatPenyakit) {
                if (!isset($idPerKeyHasil[$keyIdRiwayatPenyakit][$snomedRiwayatPenyakit['snomedCode'] ?? ''])) {
                    $antreanList[] = [$jenisRiwayatPenyakit, $keyIdRiwayatPenyakit, $snomedRiwayatPenyakit];
                }
            }
        }
        if ($antreanList === []) {
            $adaKode = collect(self::SUMBER)->contains(fn($sumberRiwayatPenyakit) => $this->snomedList($dataKunjunganRi, $sumberRiwayatPenyakit[0]) !== []);

            return $adaKode
                ? HasilKirim::sudahTerkirim('Semua kode riwayat penyakit sudah pernah dikirim.')
                : HasilKirim::dilewati('Belum ada kode riwayat penyakit — isi lewat menu Coding SATUSEHAT (opsional), dilewati.');
        }

        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');
        // DPJP boleh kosong (sama dengan kartu lama): builder yang memutuskan.
        $ihsDpjp = $this->sumberDataRi->ihsDokter($dataKunjunganRi);
        $waktuIso = $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)')->toIso8601String();

        $gagalList = [];       // gangguan kirim (jaringan/SATUSEHAT) → diulang antrean
        $gagalDataList = [];   // data rusak (tglMulai tak terbaca) → mengulang tak menolong, betulkan di Coding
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
                    'practitionerId' => $ihsDpjp,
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
        if ($idPerKeyHasil !== []) {
            $konteks->simpan($idPerKeyHasil);
        }

        $semuaGagal = implode('; ', array_merge($gagalList, $gagalDataList));
        if ($gagalList !== []) {
            return HasilKirim::gagalSementara('Sebagian riwayat penyakit gagal: ' . $semuaGagal);
        }
        if ($gagalDataList !== []) {
            // Hanya data rusak: gagal DATA (tidak diulang antrean) — yang lain sudah tersimpan.
            return HasilKirim::gagal('Sebagian riwayat penyakit tidak dikirim, betulkan tanggal mulainya di Coding SATUSEHAT: ' . $semuaGagal);
        }

        return HasilKirim::sukses('Riwayat penyakit berhasil dikirim (' . count($antreanList) . ' kode).');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada kode riwayat penyakit — isi lewat menu Coding SATUSEHAT (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $pratinjauRiwayatPenyakitRiList = [];
        foreach (self::SUMBER as $jenisRiwayatPenyakit => [$nodeRiwayatPenyakit, $keyIdRiwayatPenyakit]) {
            $idTerkirim = (array) $konteks->satuSehat($keyIdRiwayatPenyakit, []);
            foreach ($this->snomedList($konteks->dataKunjungan, $nodeRiwayatPenyakit) as $snomedRiwayatPenyakit) {
                $pratinjauRiwayatPenyakitRiList[] = [
                    'label' => RiwayatPenyakitPribadi::namaBaris($snomedRiwayatPenyakit),
                    'nilai' => (string) ($snomedRiwayatPenyakit['snomedCode'] ?? ''),
                    'ket' => ($jenisRiwayatPenyakit === RiwayatPenyakitPribadi::JENIS_SEKARANG ? 'sekarang, ' : 'dahulu, ') . RiwayatPenyakitPribadi::keteranganBaris($snomedRiwayatPenyakit)
                        . (isset($idTerkirim[$snomedRiwayatPenyakit['snomedCode'] ?? '']) ? ' — sudah terkirim' : ' — akan dikirim'),
                ];
            }
        }

        return $pratinjauRiwayatPenyakitRiList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahTerkirim = 0;
        $jumlahKode = 0;
        foreach (self::SUMBER as [$nodeRiwayatPenyakit, $keyIdRiwayatPenyakit]) {
            $jumlahTerkirim += count((array) $konteks->satuSehat($keyIdRiwayatPenyakit, []));
            $jumlahKode += count($this->snomedList($konteks->dataKunjungan, $nodeRiwayatPenyakit));
        }
        $semuaTerkirim = $jumlahTerkirim > 0 && $jumlahTerkirim >= $jumlahKode;

        return new KeadaanKartu(
            terkirim: $semuaTerkirim,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $semuaTerkirim ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahTerkirim > 0 ? [KeadaanKartu::catatan("{$jumlahTerkirim}/{$jumlahKode} kode terkirim", 'sukses')] : [],
        );
    }

    /** @return list<array> baris kode riwayat penyakit (App\Support\RiwayatPenyakitPribadi) di node Coding SATUSEHAT RI */
    private function snomedList(array $dataKunjunganRi, string $nodeRiwayatPenyakit): array
    {
        return array_values((array) (AnamnesaRi::koding($dataKunjunganRi, $nodeRiwayatPenyakit)['snomedList'] ?? []));
    }
}
