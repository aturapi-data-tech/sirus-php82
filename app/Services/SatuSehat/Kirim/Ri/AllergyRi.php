<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → AllergyIntolerance (Obat: KFA · Makanan/Lingkungan: SNOMED CT) — Playbook RI 3c
// │ Jalur       : RI
// │ Arah data   : AnamnesaRi::alergi() (Pengkajian Dokter) + kodingSatuSehat.alergi.alergenList (Coding SATUSEHAT RI) —
// │               Pengkajian Dokter belum mengisi alergi → DILEWATI (bukan dianggap "tidak ada alergi")
// │               "Tidak ada alergi" → satu pernyataan 716186003 (milik EMR)
// │               "Ada alergi"       → alergenList[], satu resource per alergen, criticality = keparahan
// │               "Ada" tanpa daftar tapi punya kode tunggal LAMA (snomedCode) → dikirim seperti dulu
// │               + entryDate (onset) + drId DPJP → dr_uuid (recorder, WAJIB)
// │ Menunjuk ke : Patient · Encounter · Practitioner DPJP (recorder)
// │ Urutan kirim: sesudah Encounter
// │ Simpan key  : satusehat.allergyId (pernyataan tunggal) · allergyIds[jenis:kode] (daftar alergen)
// │ Dipakai oleh: kartu umum (jalur RI; modal SATUSEHAT + layar Coding SATUSEHAT mode pratinjau)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-allergy (2026-12-20), logika sama.
// │               "Tidak ada alergi" pun DIKIRIM (pernyataan negatif yang sah).
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\AllergyIntoleranceTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\AlergiAlergen;
use App\Support\AnamnesaRi;
use App\Support\Terminologi\C10AllergyIntoleranceSnomed;

/**
 * Alergi RI. Daftar alergen: yang sudah terkirim (allergyIds) dilewati, yang gagal dilaporkan tanpa
 * menghanguskan yang berhasil.
 */
class AllergyRi extends LangkahKirim
{
    use AllergyIntoleranceTrait;

    public function __construct(protected SumberDataRi $sumberDataRi) {}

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
        $dataKunjunganRi = $konteks->dataKunjungan;
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDpjp = $this->sumberDataRi->ihsDokter($dataKunjunganRi) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong — lengkapi di master dokter.');

        $rencanaKirimAlergiRi = $this->rencanaKirim($dataKunjunganRi);
        $alergi = $rencanaKirimAlergiRi['alergi'];
        $alergiTeks = trim((string) ($alergi['alergi'] ?? ''));
        $onset = $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)')->toIso8601String();

        if ($rencanaKirimAlergiRi['mode'] === 'belum-diisi') {
            return HasilKirim::dilewati('Alergi belum diisi di Pengkajian Dokter — dilewati (tidak dikirim sebagai "tidak ada alergi").');
        }
        if ($rencanaKirimAlergiRi['mode'] === 'kosong') {
            throw new \DomainException('EMR menyatakan ada alergi, tapi daftar alergen belum diisi — isi lewat menu Coding SATUSEHAT.');
        }

        // ── Satu resource: pernyataan "tidak ada alergi" ATAU kode tunggal lama ──
        if ($rencanaKirimAlergiRi['mode'] !== 'daftar') {
            if ($konteks->satuSehat('allergyId')) {
                return HasilKirim::sudahTerkirim('Alergi sudah pernah dikirim.');
            }
            $kodeSnomed = trim((string) ($alergi['snomedCode'] ?? ''));
            $tidakAdaAlergi = C10AllergyIntoleranceSnomed::adalahTidakAdaAlergi($kodeSnomed);

            $responsAllergyIntolerance = $this->createAllergyIntolerance([
                'patientId'   => $ihsPasien,
                'encounterId' => $encounterId,
                'recorderId'  => $ihsDpjp,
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
            $allergyId = (string) ($responsAllergyIntolerance['id'] ?? '') ?: throw new \RuntimeException('Alergi gagal: respons tanpa id.');
            $konteks->simpan(['allergyId' => $allergyId]);

            return HasilKirim::sukses('Alergi berhasil dikirim.');
        }

        // ── Daftar alergen: satu AllergyIntolerance per alergen ──
        $alergenTerkirim = (array) $konteks->satuSehat('allergyIds', []);
        $alergenBelumTerkirim = array_filter($rencanaKirimAlergiRi['alergenList'], fn($alergen) => !isset($alergenTerkirim[AlergiAlergen::kunci($alergen)]));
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
                    'recorderId'  => $ihsDpjp,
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

        return $gagalList === []
            ? HasilKirim::sukses('Alergi berhasil dikirim (' . count($alergenTerkirim) . ' alergen).')
            : HasilKirim::gagalSementara('Sebagian alergi gagal: ' . implode('; ', $gagalList));
    }

    public function teksPratinjauKosong(): string
    {
        return 'Riwayat alergi belum diisi — Kirim akan ditolak.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $rencanaKirimAlergiRi = $this->rencanaKirim($konteks->dataKunjungan);
        $alergi = $rencanaKirimAlergiRi['alergi'];

        return match ($rencanaKirimAlergiRi['mode']) {
            'belum-diisi' => [['label' => 'Alergi', 'nilai' => '(belum diisi di Pengkajian Dokter — dilewati)', 'ket' => 'tidak dianggap "tidak ada alergi"']],
            'tidak-ada' => [['label' => 'Alergi', 'nilai' => 'Pernyataan TIDAK ADA alergi', 'ket' => 'SNOMED ' . ($alergi['snomedCode'] ?? '716186003')]],
            'daftar' => array_map(fn($alergen) => [
                'label' => AlergiAlergen::labelJenis($alergen['jenis'] ?? '') . ' — ' . AlergiAlergen::namaBaris($alergen),
                'nilai' => (($alergen['sistem'] ?? '') === AlergiAlergen::SISTEM_KFA ? 'KFA ' : 'SNOMED ') . ($alergen['kode'] ?? ''),
                'ket' => AlergiAlergen::labelKeparahan($alergen['keparahan'] ?? ''),
            ], $rencanaKirimAlergiRi['alergenList']),
            'kode-lama' => [['label' => 'Alergi', 'nilai' => 'SNOMED ' . $alergi['snomedCode'], 'ket' => 'kode tunggal lama — buka Coding SATUSEHAT untuk melengkapi']],
            default => [['label' => 'Alergi', 'nilai' => '(daftar alergen kosong — Kirim akan ditolak)', 'ket' => 'isi lewat menu Coding SATUSEHAT']],
        };
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahTerkirim = ($konteks->satuSehat('allergyId') ? 1 : 0) + count((array) $konteks->satuSehat('allergyIds', []));
        $rencanaKirimAlergiRi = $this->rencanaKirim($konteks->dataKunjungan);
        $jumlahTarget = $rencanaKirimAlergiRi['mode'] === 'daftar' ? count($rencanaKirimAlergiRi['alergenList']) : 1;
        $semuaTerkirim = $jumlahTerkirim > 0 && $jumlahTerkirim >= $jumlahTarget;

        return new KeadaanKartu(
            terkirim: $semuaTerkirim,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $semuaTerkirim ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahTerkirim > 0 ? [KeadaanKartu::catatan("{$jumlahTerkirim}/{$jumlahTarget} terkirim", 'sukses')] : [],
        );
    }

    // ───────────────────────────────────────── data EMR ─────────────────────────────────────────

    /**
     * Apa yang AKAN dikirim — dipakai kirim(), pratinjau(), dan keadaan().
     *
     * @return array{mode: string, alergi: array, alergenList: list<array>}
     *   mode: 'belum-diisi' | 'tidak-ada' | 'daftar' | 'kode-lama' | 'kosong'
     */
    private function rencanaKirim(array $dataKunjunganRi): array
    {
        $alergi = AnamnesaRi::alergi($dataKunjunganRi);
        if ($alergi === null) {
            return ['mode' => 'belum-diisi', 'alergi' => [], 'alergenList' => []];
        }
        $alergenList = array_values((array) (AnamnesaRi::koding($dataKunjunganRi, 'alergi')['alergenList'] ?? []));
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
