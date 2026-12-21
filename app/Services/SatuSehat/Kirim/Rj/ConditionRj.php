<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Condition (category encounter-diagnosis)
// │ Jalur       : RJ
// │ Arah data   : diagnosis[] (icdX ?? diagId, diagDesc, kategoriDiagnosa) + diagnosisFreeText (teks dokter)
// │ Menunjuk ke : Patient · Encounter
// │ Urutan kirim: sesudah Encounter; sebelum encounter-selesai (Encounter.diagnosis, Rule 10457)
// │ Simpan key  : satusehat.conditionIds · conditionIdPerKode · conditionTeksId · conditionTeksKode
// │ Dipakai oleh: kartu umum, antrean (TaskId5 Keluar Poli + perubahan ICD-10 di EMR Diagnosa)
// │ Catatan     : teks saja (provisional) lalu PUT ICD-10 ke id yang sama — terbukti staging 2026-12-19,
// │               juga sesudah Encounter finished.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ConditionTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use Carbon\Carbon;

/**
 * Diagnosa RJ (keputusan user 2026-12-19):
 *  1. Belum ada ICD-10 → SATU Condition teks dokter (provisional) — cukup untuk Finish Encounter.
 *  2. Sudah dikoding → Condition teks itu di-PUT dengan kode PRIMER (id tetap, confirmed); kode lain = POST baru.
 *  3. Encounter sudah finished + ada Condition baru → Encounter.diagnosis ikut dilengkapi.
 * `conditionIdPerKode` (kode → id) mencegah POST ulang kode yang sudah terkirim.
 */
class ConditionRj extends LangkahKirim
{
    use ConditionTrait;

    private const SISTEM_ICD10 = 'http://hl7.org/fhir/sid/icd-10';

    public function __construct(private SumberDataRj $sumberDataRj) {}

    public function nama(): string
    {
        return 'condition';
    }

    public function judul(): string
    {
        return 'Diagnosa (Condition)';
    }

    public function keterangan(): string
    {
        return 'Diagnosa pasien (ICD-10; belum dikoding = teks dokter).';
    }

    public function keyMilik(): array
    {
        return ['conditionIds', 'conditionIdPerKode', 'conditionTeksId', 'conditionTeksKode'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw new PrasyaratBelumTerkirim('Encounter belum terkirim — kirim Encounter dulu.');
        $ihsPasien = $this->sumberDataRj->ihsPasien($konteks->dataKunjungan) ?: throw new \DomainException('Patient IHS Number kosong di Master Pasien.');
        $tanggalKunjungan = $this->sumberDataRj->tanggal((string) ($konteks->dataKunjungan['rjDate'] ?? ''), 'Tanggal kunjungan');
        $diagnosaBerkode = $this->diagnosaBerkode($konteks->dataKunjungan);
        $teksDokter = $this->teksDokter($konteks->dataKunjungan);

        $conditionIdList = array_values($konteks->satuSehat('conditionIds', []));
        $conditionIdPerKode = (array) $konteks->satuSehat('conditionIdPerKode', []);
        $conditionTeksId = (string) $konteks->satuSehat('conditionTeksId', '');
        $conditionTeksKode = (string) $konteks->satuSehat('conditionTeksKode', '');
        // Data lama (dikirim sebelum peta kode ada): petakan id yang sudah ada lewat GET.
        $conditionIdPerKode += $this->petakanIdLama(array_diff($conditionIdList, $conditionIdPerKode, [$conditionTeksId]));
        $jumlahIdAwal = count($conditionIdList);
        $catatanList = [];
        $gagalList = [];

        if (empty($diagnosaBerkode)) {
            if ($conditionTeksId !== '' || !empty($conditionIdList)) {
                return HasilKirim::info('Diagnosa teks sudah terkirim — menunggu koding ICD-10.');
            }
            if ($teksDokter === '') {
                throw new \DomainException('Diagnosa belum diisi dokter (ICD-10 maupun teks diagnosa di EMR Diagnosa).');
            }
            $conditionTeksId = $this->cariConditionTeks($encounterId, $teksDokter)
                ?: (string) ($this->makeRequest('post', 'Condition', $this->payload($ihsPasien, $encounterId, $tanggalKunjungan, $teksDokter))['id'] ?? '')
                ?: throw new \RuntimeException('SATUSEHAT tidak mengembalikan id Condition.');
            $conditionIdList[] = $conditionTeksId;
            $catatanList[] = 'diagnosa teks dokter terkirim (belum ber-ICD-10)';
        }

        foreach ($diagnosaBerkode as $diagnosa) {
            $kodeIcd10 = $diagnosa['kode'];
            if (isset($conditionIdPerKode[$kodeIcd10])) {
                continue;
            }
            try {
                if ($conditionTeksId !== '' && $conditionTeksKode === '') {
                    // Diagnosa pertama (primer) melengkapi Condition teks — id tetap, teks dokter dipertahankan.
                    $this->makeRequest('put', "Condition/{$conditionTeksId}",
                        $this->payload($ihsPasien, $encounterId, $tanggalKunjungan, $teksDokter, $diagnosa) + ['id' => $conditionTeksId]);
                    $conditionIdPerKode[$kodeIcd10] = $conditionTeksId;
                    $conditionTeksKode = $kodeIcd10;
                    $catatanList[] = "teks dokter dilengkapi {$kodeIcd10}";
                    continue;
                }
                $conditionIdPerKode[$kodeIcd10] = $conditionIdList[] = $this->postBerkode($ihsPasien, $encounterId, $tanggalKunjungan, $diagnosa, $conditionIdList);
                $catatanList[] = "{$kodeIcd10} terkirim";
            } catch (\Throwable $exception) {
                // Per diagnosa: satu yang gagal tidak menghanguskan yang sudah berhasil.
                $gagalList[] = "{$kodeIcd10}: " . $this->ringkasGalat($exception);
            }
        }

        $conditionIdList = array_values(array_unique($conditionIdList));
        $konteks->simpan([
            'conditionIds' => $conditionIdList,
            'conditionIdPerKode' => $conditionIdPerKode,
            'conditionTeksId' => $conditionTeksId,
            'conditionTeksKode' => $conditionTeksKode,
        ]);

        if ($konteks->satuSehat('encounterFinished') && count($conditionIdList) > $jumlahIdAwal) {
            try {
                $this->lengkapiDiagnosisEncounter($encounterId, $conditionIdList);
                $catatanList[] = 'diagnosis Encounter diperbarui';
            } catch (\Throwable $exception) {
                $gagalList[] = 'perbarui diagnosis Encounter: ' . $this->ringkasGalat($exception);
            }
        }

        if (!empty($gagalList)) {
            return HasilKirim::gagalSementara('Sebagian diagnosa gagal — ' . implode('; ', $gagalList)
                . (empty($catatanList) ? '' : ' (berhasil: ' . implode(', ', $catatanList) . ')'));
        }

        return empty($catatanList)
            ? HasilKirim::sudahTerkirim('Semua diagnosa sudah terkirim.')
            : HasilKirim::sukses('Diagnosa: ' . implode(', ', $catatanList) . '.');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada diagnosa ber-ICD-10 di EMR — Kirim akan ditolak sampai diagnosa diisi.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $pratinjauDiagnosaList = [];
        foreach ($this->diagnosaBerkode($konteks->dataKunjungan) as $urutanDiagnosa => $diagnosa) {
            $pratinjauDiagnosaList[] = ['label' => 'Diagnosa ' . ($urutanDiagnosa + 1) . ($diagnosa['primer'] ? ' (primer)' : ''),
                            'nilai' => $diagnosa['kode'], 'ket' => $diagnosa['nama']];
        }
        $teksDokter = $this->teksDokter($konteks->dataKunjungan);
        if (empty($pratinjauDiagnosaList) && $teksDokter !== '') {
            $pratinjauDiagnosaList[] = ['label' => 'Teks dokter', 'nilai' => 'tanpa ICD-10',
                            'ket' => $teksDokter . ' — dikirim provisional, dilengkapi kode setelah dikoding'];
        }

        return $pratinjauDiagnosaList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahTerkirim = count($konteks->satuSehat('conditionIds', []));
        $menungguKoding = $konteks->satuSehat('conditionTeksId') && !$konteks->satuSehat('conditionTeksKode');
        $catatanList = match (true) {
            $menungguKoding => [KeadaanKartu::catatan('Teks dokter terkirim · menunggu koding ICD-10', 'peringatan')],
            $jumlahTerkirim > 0 => [KeadaanKartu::catatan("{$jumlahTerkirim} terkirim", 'sukses')],
            default => [],
        };

        return new KeadaanKartu(
            terkirim: $jumlahTerkirim > 0,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $jumlahTerkirim > 0 ? 'Terkirim' : 'Kirim',
            catatanList: $catatanList,
        );
    }

    // ───────────────────────────────────────── data EMR ─────────────────────────────────────────

    /** @return list<array{kode: string, nama: string, primer: bool}> primer lebih dulu */
    private function diagnosaBerkode(array $dataDaftarPoliRJ): array
    {
        $diagnosaList = [];
        foreach ($dataDaftarPoliRJ['diagnosis'] ?? [] as $diagnosa) {
            $kodeIcd10 = trim((string) ($diagnosa['icdX'] ?? ($diagnosa['diagId'] ?? '')));
            if ($kodeIcd10 !== '') {
                $diagnosaList[] = ['kode' => $kodeIcd10, 'nama' => (string) ($diagnosa['diagDesc'] ?? ''),
                                   'primer' => ($diagnosa['kategoriDiagnosa'] ?? '') === 'Primary'];
            }
        }
        usort($diagnosaList, fn($diagnosaSatu, $diagnosaDua) => (int) $diagnosaDua['primer'] - (int) $diagnosaSatu['primer']);

        return $diagnosaList;
    }

    private function teksDokter(array $dataDaftarPoliRJ): string
    {
        return trim((string) ($dataDaftarPoliRJ['diagnosisFreeText'] ?? ''));
    }

    // ───────────────────────────────────────── payload ─────────────────────────────────────────

    /**
     * Condition kunjungan. Tanpa $diagnosa = teks dokter saja (provisional, code.text);
     * dengan $diagnosa = ber-ICD-10 (confirmed); teks dokter dipertahankan bila ada, selain itu "kode - nama".
     */
    private function payload(string $ihsPasien, string $encounterId, Carbon $tanggalKunjungan, string $teksDokter, ?array $diagnosa = null): array
    {
        $statusVerifikasiDiagnosa = $diagnosa === null ? ['provisional', 'Provisional'] : ['confirmed', 'Confirmed'];

        return [
            'resourceType' => 'Condition',
            'clinicalStatus' => ['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/condition-clinical', 'code' => 'active', 'display' => 'Active']]],
            'verificationStatus' => ['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/condition-ver-status', 'code' => $statusVerifikasiDiagnosa[0], 'display' => $statusVerifikasiDiagnosa[1]]]],
            'category' => [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/condition-category', 'code' => 'encounter-diagnosis', 'display' => 'Encounter Diagnosis']]]],
            'code' => $diagnosa === null
                ? ['text' => $teksDokter]
                : ['coding' => [['system' => self::SISTEM_ICD10, 'code' => $diagnosa['kode'], 'display' => $diagnosa['nama']]],
                   'text' => $teksDokter !== '' ? $teksDokter : "{$diagnosa['kode']} - {$diagnosa['nama']}"],
            'subject' => ['reference' => "Patient/{$ihsPasien}"],
            'encounter' => ['reference' => "Encounter/{$encounterId}"],
            'onsetDateTime' => $tanggalKunjungan->toIso8601String(),   // Playbook RJ 13: onset = waktu kunjungan
            'recordedDate' => $tanggalKunjungan->toIso8601String(),
        ];
    }

    /** POST Condition berkode; ditolak duplikat → id yang sudah ada dipungut. */
    private function postBerkode(string $ihsPasien, string $encounterId, Carbon $tanggalKunjungan, array $diagnosa, array $conditionIdList): string
    {
        try {
            return (string) ($this->makeRequest('post', 'Condition', $this->payload($ihsPasien, $encounterId, $tanggalKunjungan, '', $diagnosa))['id'] ?? '')
                ?: throw new \RuntimeException('SATUSEHAT tidak mengembalikan id.');
        } catch (\Throwable $exception) {
            if (!$this->isDuplicateError($exception)) {
                throw $exception;
            }

            return $this->findExistingConditionId($encounterId, $diagnosa['kode'], $conditionIdList, $ihsPasien)
                ?: throw new \RuntimeException('sudah ada di SATUSEHAT tapi id-nya tidak ditemukan di encounter ini');
        }
    }

    // ───────────────────────────────────────── bantuan ─────────────────────────────────────────

    /** Condition teks yang SUDAH ada di Encounter ini (POST dulu berhasil tapi id tak sempat tersimpan). */
    private function cariConditionTeks(string $encounterId, string $teksDokter): string
    {
        try {
            $bundleConditionEncounter = $this->makeRequest('get', "Condition?encounter=Encounter/{$encounterId}");
        } catch (\Throwable) {
            return '';
        }
        foreach ($bundleConditionEncounter['entry'] ?? [] as $entriBundleCondition) {
            $condition = $entriBundleCondition['resource'] ?? [];
            if (($condition['resourceType'] ?? '') === 'Condition' && empty($condition['code']['coding'])
                && trim((string) ($condition['code']['text'] ?? '')) === $teksDokter && !empty($condition['id'])) {
                return (string) $condition['id'];
            }
        }

        return '';
    }

    /** @return array<string, string> kode ICD-10 → id, dari Condition lama yang belum terpetakan (GET). */
    private function petakanIdLama(array $conditionIdList): array
    {
        $conditionIdPerKode = [];
        foreach ($conditionIdList as $conditionId) {
            try {
                $condition = $this->makeRequest('get', "Condition/{$conditionId}");
            } catch (\Throwable) {
                continue;   // kode itu nanti dicoba POST; bila duplikat, id-nya dipungut
            }
            foreach ($condition['code']['coding'] ?? [] as $coding) {
                if (($coding['system'] ?? '') === self::SISTEM_ICD10 && !empty($coding['code'])) {
                    $conditionIdPerKode[(string) $coding['code']] = (string) $conditionId;
                }
            }
        }

        return $conditionIdPerKode;
    }

    /** Encounter finished: tambahkan Condition yang belum ada di Encounter.diagnosis (use DD). Entri lain dipertahankan. */
    private function lengkapiDiagnosisEncounter(string $encounterId, array $conditionIdList): void
    {
        $encounter = $this->makeRequest('get', "Encounter/{$encounterId}");
        $diagnosisList = array_values(array_filter($encounter['diagnosis'] ?? [], 'is_array'));
        $referensiAda = array_map(fn($diagnosisEncounter) => (string) ($diagnosisEncounter['condition']['reference'] ?? ''), $diagnosisList);
        foreach ($conditionIdList as $conditionId) {
            if (!in_array("Condition/{$conditionId}", $referensiAda, true)) {
                $diagnosisList[] = [
                    'condition' => ['reference' => "Condition/{$conditionId}"],
                    'use' => ['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/diagnosis-role', 'code' => 'DD', 'display' => 'Discharge diagnosis']]],
                    'rank' => count($diagnosisList) + 1,
                ];
            }
        }
        $encounter['diagnosis'] = $diagnosisList;
        unset($encounter['meta']);
        $this->makeRequest('put', "Encounter/{$encounterId}", $encounter);
    }
}
