<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → AllergyIntolerance (Obat: KFA · Makanan/Lingkungan: SNOMED CT)
// │ Jalur       : RJ
// │ Arah data   : anamnesa.alergi (lewat C10AllergyIntoleranceSnomed::normalisasi) —
// │               "Tidak ada alergi" → satu pernyataan 716186003 (milik EMR)
// │               "Ada alergi"       → alergenList[] (layar Coding SATUSEHAT), satu resource per alergen,
// │                                    criticality = keparahan
// │               "Ada" tanpa daftar tapi punya kode tunggal LAMA (snomedCode) → dikirim seperti dulu
// │ Menunjuk ke : Patient · Encounter · Practitioner (recorder = Perawat Penerima, cadangan dokter poli; WAJIB)
// │ Urutan kirim: sesudah riwayat-perjalanan
// │ Simpan key  : satusehat.allergyId (pernyataan tunggal) · allergyIds[jenis:kode] (daftar alergen)
// │ Dipakai oleh: kartu umum (modal SATUSEHAT RJ + layar Coding SATUSEHAT mode pratinjau)
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\AllergyIntoleranceTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Support\AlergiAlergen;
use App\Support\Terminologi\C10AllergyIntoleranceSnomed;

/**
 * Alergi RJ — Playbook RJ bab 3c, disamakan dgn alur apikesehatan.com.
 * "Tidak ada alergi" pun DIKIRIM (pernyataan negatif yang sah).
 * Daftar alergen: yang sudah terkirim (allergyIds) dilewati, yang gagal dilaporkan tanpa menghanguskan yang berhasil.
 */
class AllergyRj extends LangkahKirim
{
    use AllergyIntoleranceTrait;

    public function __construct(private SumberDataRj $sumberDataRj) {}

    public function nama(): string
    {
        return 'allergy';
    }

    public function judul(): string
    {
        return 'Alergi (Allergy Intolerance)';
    }

    public function keterangan(): string
    {
        return 'Riwayat alergi pasien (Obat: KFA · Makanan/Lingkungan: SNOMED CT).';
    }

    public function keyMilik(): array
    {
        return ['allergyId', 'allergyIds'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $dataKunjunganRj = $konteks->dataKunjungan;
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $ihsPasien = $this->sumberDataRj->ihsPasien($dataKunjunganRj) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsPerawat = $this->sumberDataRj->ihsPerawatAtauDokter($dataKunjunganRj) ?: throw new \DomainException('IHS perawat penerima & dokter poli kosong — isi IHS perawat di User Control atau dr_uuid di master dokter.');

        $rencanaKirimAlergi = $this->rencanaKirim($dataKunjunganRj);
        $alergi = $rencanaKirimAlergi['alergi'];
        $alergiTeks = trim((string) ($alergi['alergi'] ?? ''));
        $onset = $this->sumberDataRj->tanggal((string) ($dataKunjunganRj['rjDate'] ?? ''), 'Tanggal kunjungan')->toIso8601String();

        if ($rencanaKirimAlergi['mode'] === 'kosong') {
            throw new \DomainException('EMR menyatakan ada alergi, tapi daftar alergen belum diisi — isi lewat menu Coding SATUSEHAT.');
        }

        // ── Satu resource: pernyataan "tidak ada alergi" ATAU kode tunggal lama ──
        if ($rencanaKirimAlergi['mode'] !== 'daftar') {
            if ($konteks->satuSehat('allergyId')) {
                return HasilKirim::sudahTerkirim('Alergi sudah pernah dikirim.');
            }
            $kodeSnomed = trim((string) ($alergi['snomedCode'] ?? ''));
            $tidakAdaAlergi = C10AllergyIntoleranceSnomed::adalahTidakAdaAlergi($kodeSnomed);

            $responsAllergyIntolerance = $this->createAllergyIntolerance([
                'patientId'   => $ihsPasien,
                'encounterId' => $encounterId,
                'recorderId'  => $ihsPerawat,
                'code'        => $kodeSnomed,
                'display'     => $alergi['snomedDisplayEn'] ?? ($alergi['snomedDisplayId'] ?? $alergiTeks),
                // "Tidak ada alergi" (mis. 716186003) = pernyataan TIADA alergi → type & criticality DIHILANGKAN
                // (null), keduanya atribut alergi yang ADA. category TETAP dikirim: SATUSEHAT mewajibkannya
                // (RuleNumber 10075), pemetaannya di C10AllergyIntoleranceSnomed::kategoriFhir().
                'type'        => $tidakAdaAlergi ? null : 'allergy',
                'category'    => C10AllergyIntoleranceSnomed::kategoriFhir($kodeSnomed),
                'criticality' => $tidakAdaAlergi ? null : 'low',
                'note'        => $alergiTeks,
                'onset'       => $onset,
            ]);
            $konteks->simpan(['allergyId' => $responsAllergyIntolerance['id'] ?? throw new \RuntimeException('SATUSEHAT tidak mengembalikan id AllergyIntolerance.')]);

            return HasilKirim::sukses('Alergi berhasil dikirim.');
        }

        // ── Daftar alergen: satu AllergyIntolerance per alergen ──
        $alergenTerkirim = (array) $konteks->satuSehat('allergyIds', []);
        $alergenBelumTerkirim = array_filter($rencanaKirimAlergi['alergenList'], fn($alergen) => !isset($alergenTerkirim[AlergiAlergen::kunci($alergen)]));
        if ($alergenBelumTerkirim === []) {
            return HasilKirim::sudahTerkirim('Semua alergen sudah pernah dikirim.');
        }

        $gagalList = [];
        foreach ($alergenBelumTerkirim as $alergen) {
            $namaAlergen = AlergiAlergen::namaBaris($alergen);
            try {
                $responsAllergyIntolerance = $this->createAllergyIntolerance([
                    'patientId'   => $ihsPasien,
                    'encounterId' => $encounterId,
                    'recorderId'  => $ihsPerawat,
                    'codeSystem'  => $alergen['sistem'] ?? AlergiAlergen::SISTEM_SNOMED,
                    'code'        => $alergen['kode'] ?? '',
                    'display'     => ($alergen['display'] ?? '') ?: $namaAlergen,
                    'text'        => $namaAlergen,
                    'type'        => 'allergy',
                    'category'    => $alergen['jenis'] ?? 'medication',
                    'criticality' => $alergen['keparahan'] ?? 'low',
                    'note'        => $alergiTeks,
                    'onset'       => $onset,
                ]);
                if (empty($responsAllergyIntolerance['id'])) {
                    $gagalList[] = $namaAlergen . ' (respons tanpa id)';
                    continue;
                }
                $alergenTerkirim[AlergiAlergen::kunci($alergen)] = $responsAllergyIntolerance['id'];
            } catch (\Throwable $exception) {
                // Per alergen: satu yang gagal tidak menghanguskan yang sudah berhasil.
                $gagalList[] = $namaAlergen . ' (' . $this->ringkasGalat($exception) . ')';
            }
        }

        // Yang berhasil tetap disimpan walau sebagian gagal — kirim ulang tak menggandakan.
        $konteks->simpan(['allergyIds' => $alergenTerkirim]);

        return empty($gagalList)
            ? HasilKirim::sukses('Alergi berhasil dikirim (' . count($alergenTerkirim) . ' alergen).')
            : HasilKirim::gagalSementara('Sebagian alergi gagal: ' . implode('; ', $gagalList));
    }

    public function teksPratinjauKosong(): string
    {
        return 'Riwayat alergi belum diisi — Kirim akan ditolak.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $rencanaKirimAlergi = $this->rencanaKirim($konteks->dataKunjungan);
        $alergi = $rencanaKirimAlergi['alergi'];

        return match ($rencanaKirimAlergi['mode']) {
            'tidak-ada' => [['label' => 'Alergi', 'nilai' => 'Pernyataan TIDAK ADA alergi', 'ket' => 'SNOMED ' . ($alergi['snomedCode'] ?? '716186003')]],
            'daftar' => array_map(fn($alergen) => [
                'label' => AlergiAlergen::labelJenis($alergen['jenis'] ?? '') . ' — ' . AlergiAlergen::namaBaris($alergen),
                'nilai' => (($alergen['sistem'] ?? '') === AlergiAlergen::SISTEM_KFA ? 'KFA ' : 'SNOMED ') . ($alergen['kode'] ?? ''),
                'ket' => AlergiAlergen::labelKeparahan($alergen['keparahan'] ?? ''),
            ], $rencanaKirimAlergi['alergenList']),
            'kode-lama' => [['label' => 'Alergi', 'nilai' => 'SNOMED ' . $alergi['snomedCode'], 'ket' => 'kode tunggal lama — buka Coding SATUSEHAT untuk melengkapi']],
            default => [['label' => 'Alergi', 'nilai' => '(daftar alergen kosong — Kirim akan ditolak)', 'ket' => 'isi lewat menu Coding SATUSEHAT']],
        };
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahTerkirim = ($konteks->satuSehat('allergyId') ? 1 : 0) + count((array) $konteks->satuSehat('allergyIds', []));
        $rencanaKirimAlergi = $this->rencanaKirim($konteks->dataKunjungan);
        $jumlahTarget = $rencanaKirimAlergi['mode'] === 'daftar' ? count($rencanaKirimAlergi['alergenList']) : 1;
        $jumlahTuntas = $jumlahTerkirim > 0 && $jumlahTerkirim >= $jumlahTarget;

        return new KeadaanKartu(
            terkirim: $jumlahTuntas,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $jumlahTuntas ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahTerkirim > 0 ? [KeadaanKartu::catatan("{$jumlahTerkirim}/{$jumlahTarget} terkirim", 'sukses')] : [],
        );
    }

    // ───────────────────────────────────────── data EMR ─────────────────────────────────────────

    /**
     * Apa yang AKAN dikirim — dipakai kirim(), pratinjau(), dan keadaan().
     *
     * @return array{mode: string, alergi: array, alergenList: list<array>}
     *   mode: 'tidak-ada' | 'daftar' | 'kode-lama' | 'kosong'
     */
    private function rencanaKirim(array $dataDaftarPoliRJ): array
    {
        $alergi = C10AllergyIntoleranceSnomed::normalisasi($dataDaftarPoliRJ['anamnesa']['alergi'] ?? []);
        $alergenList = array_values((array) ($alergi['alergenList'] ?? []));
        $kodeLama = trim((string) ($alergi['snomedCode'] ?? ''));

        $modeKirimAlergi = match (true) {
            ($alergi['adaAlergi'] ?? '') !== 'Ya' => 'tidak-ada',
            $alergenList !== [] => 'daftar',
            $kodeLama !== '' => 'kode-lama',
            default => 'kosong',
        };

        return ['mode' => $modeKirimAlergi, 'alergi' => $alergi, 'alergenList' => $alergenList];
    }
}
