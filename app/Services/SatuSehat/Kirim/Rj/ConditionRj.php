<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Condition (category encounter-diagnosis)
// │ Jalur       : RJ
// │ Arah data   : diagnosis[] (icdX ?? diagId, diagDesc, kategoriDiagnosa) + diagnosisFreeText (teks dokter)
// │ Menunjuk ke : Patient · Encounter
// │ Urutan kirim: sesudah Encounter; sebelum encounter-selesai (Encounter.diagnosis, Rule 10457)
// │ Simpan key  : satusehat.conditionIds · conditionIdPerKode · conditionTeksId · conditionTeksKode ·
// │               conditionSidikPerKode · conditionTeksSidik · conditionUrutanKode (sidik, 2026-12-23)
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
use App\Services\SatuSehat\Kirim\SidikDiagnosaTrait;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Diagnosa RJ (keputusan user 2026-12-19):
 *  1. Belum ada ICD-10 → SATU Condition teks dokter (provisional) — cukup untuk Finish Encounter.
 *  2. Sudah dikoding → Condition teks itu di-PUT dengan kode PRIMER (id tetap, confirmed); kode lain = POST baru.
 *  3. Encounter sudah finished + ada Condition baru / urutan primer berubah → Encounter.diagnosis disusun ulang.
 *  4. Isi diagnosa berubah sesudah terkirim (nama, teks dokter, tanggal) → PUT ke id yang sama (sidik per kode, 2026-12-23).
 * `conditionIdPerKode` (kode → id) mencegah POST ulang kode yang sudah terkirim.
 */
class ConditionRj extends LangkahKirim
{
    use ConditionTrait, SidikDiagnosaTrait;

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
        return ['conditionIds', 'conditionIdPerKode', 'conditionTeksId', 'conditionTeksKode', 'conditionSidikPerKode', 'conditionTeksSidik', 'conditionUrutanKode', 'conditionDibatalkanPerKode'];
    }

    /** Ber-sidik per kode ICD-10 (SidikDiagnosaTrait): isi/urutan diagnosa berubah sesudah terkirim → kartu kuning → PUT. */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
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
        $conditionSidikPerKode = (array) $konteks->satuSehat('conditionSidikPerKode', []);
        $conditionTeksSidik = (string) $konteks->satuSehat('conditionTeksSidik', '');
        $kodeIcd10UrutTerkirimList = (array) $konteks->satuSehat('conditionUrutanKode', []);
        // Data lama (dikirim sebelum peta kode ada): petakan id yang sudah ada lewat GET.
        $conditionIdPerKode += $this->petakanIdLama(array_diff($conditionIdList, $conditionIdPerKode, [$conditionTeksId]));
        $catatanList = [];
        $gagalList = [];

        // Payload per kode ICD-10. Condition teks dokter dilengkapi diagnosa pertama (primer) yang belum terkirim,
        // dan sesudahnya tetap membawa teks dokter — supaya perubahan teks dokter ikut terkirim lewat sidik kode itu.
        $kodeIcd10ConditionTeks = $conditionTeksKode;
        $payloadDiagnosaPerKode = [];
        foreach ($diagnosaBerkode as $diagnosa) {
            $kodeIcd10 = $diagnosa['kode'];
            if ($conditionTeksId !== '' && $kodeIcd10ConditionTeks === '' && !isset($conditionIdPerKode[$kodeIcd10])) {
                $kodeIcd10ConditionTeks = $kodeIcd10;
            }
            $teksDokterDiagnosa = $conditionTeksId !== '' && $kodeIcd10ConditionTeks === $kodeIcd10 ? $teksDokter : '';
            $payloadDiagnosaPerKode[$kodeIcd10] = $this->payload($ihsPasien, $encounterId, $tanggalKunjungan, $teksDokterDiagnosa, $diagnosa);
        }
        $kodeIcd10UrutEmrList = array_map('strval', array_keys($payloadDiagnosaPerKode));
        $urutanDiagnosaBerubah = $this->urutanDiagnosaBerubah($kodeIcd10UrutTerkirimList, $kodeIcd10UrutEmrList);
        $diagnosaDihapusPerKode = $this->diagnosaDihapusPerKode($conditionIdPerKode, $payloadDiagnosaPerKode, $this->kunjunganBatalKasir($konteks->noKunjungan));
        // Teks dokter saja (belum ada ICD-10 sama sekali) — hanya selama Condition teks belum dilengkapi kode.
        $payloadConditionTeks = empty($diagnosaBerkode) && $conditionTeksKode === '' && $teksDokter !== ''
            ? $this->payload($ihsPasien, $encounterId, $tanggalKunjungan, $teksDokter)
            : null;

        if ($this->modePeriksaPerubahan) {
            if ($payloadConditionTeks !== null && $conditionTeksId === '' && empty($conditionIdList)) {
                $this->laporPemeriksaan(1, 0);
            }
            if ($payloadConditionTeks !== null && $conditionTeksId !== '' && $conditionTeksSidik !== '' && $conditionTeksSidik !== $this->sidik($payloadConditionTeks)) {
                $this->laporPemeriksaan(0, 1);
            }
            $this->laporPerubahanDiagnosa($payloadDiagnosaPerKode, $conditionIdPerKode, $conditionSidikPerKode,
                $urutanDiagnosaBerubah && (bool) $konteks->satuSehat('encounterFinished'), count($diagnosaDihapusPerKode));
        }

        // Diagnosa yang dihapus/diganti di EMR sesudah terkirim → entered-in-error, hanya lewat kirim manual.
        $conditionIdDibatalkanList = [];
        $conditionDibatalkanPerKode = (array) $konteks->satuSehat('conditionDibatalkanPerKode', []);
        if ($konteks->kirimManual) {
            foreach ($diagnosaDihapusPerKode as $kodeIcd10Dihapus => $idDiagnosaDihapus) {
                $kodeIcd10Dihapus = (string) $kodeIcd10Dihapus;
                try {
                    $this->tandaiDiagnosaSalahEntri($idDiagnosaDihapus);
                } catch (\Throwable $exception) {
                    $gagalList[] = "batalkan {$kodeIcd10Dihapus}: " . $this->ringkasGalat($exception);
                    continue;
                }
                unset($conditionIdPerKode[$kodeIcd10Dihapus], $conditionSidikPerKode[$kodeIcd10Dihapus]);
                $conditionIdList = array_values(array_diff($conditionIdList, [$idDiagnosaDihapus]));
                $conditionDibatalkanPerKode[$kodeIcd10Dihapus] = $idDiagnosaDihapus;
                $conditionIdDibatalkanList[] = $idDiagnosaDihapus;
                if ($idDiagnosaDihapus === $conditionTeksId) {
                    // Condition teks dokter ikut dibatalkan (kodenya dihapus/diganti) — teks dokter tak lagi punya rumah sendiri.
                    $conditionTeksId = $conditionTeksKode = $conditionTeksSidik = '';
                }
                $catatanList[] = "{$kodeIcd10Dihapus} dibatalkan (entered-in-error)";
            }
        }
        $catatanDiagnosaMenungguBatal = !$konteks->kirimManual && $diagnosaDihapusPerKode !== []
            ? ' ' . count($diagnosaDihapusPerKode) . ' diagnosa yang dihapus di EMR menunggu dibatalkan lewat tombol Kirim (manual).'
            : '';

        if (empty($diagnosaBerkode)) {
            if ($conditionTeksId === '' && !empty($conditionIdList)) {
                return HasilKirim::info('Diagnosa sudah terkirim — diagnosa EMR kini tanpa kode ICD-10.');
            }
            if ($conditionTeksId === '' && $teksDokter === '') {
                throw new \DomainException('Diagnosa belum diisi dokter (ICD-10 maupun teks diagnosa di EMR Diagnosa).');
            }
            if ($conditionTeksId === '') {
                $conditionTeksId = $this->cariConditionTeks($encounterId, $teksDokter)
                    ?: (string) ($this->makeRequest('post', 'Condition', $payloadConditionTeks)['id'] ?? '')
                    ?: throw new \RuntimeException('SATUSEHAT tidak mengembalikan id Condition.');
                $conditionTeksSidik = $this->sidik($payloadConditionTeks);
                $conditionIdList[] = $conditionTeksId;
                $catatanList[] = 'diagnosa teks dokter terkirim (belum ber-ICD-10)';
            } elseif ($payloadConditionTeks !== null) {
                $statusKirimConditionTeks = $this->kirimSatuResourceBerSidik($conditionTeksId, $conditionTeksSidik, $payloadConditionTeks,
                    fn(array $payloadConditionTeksDokter) => $this->makeRequest('post', 'Condition', $payloadConditionTeksDokter),
                    function (string $idConditionTeks, string $sidikConditionTeks) use (&$conditionTeksSidik): void {
                        $conditionTeksSidik = $sidikConditionTeks;
                    });
                if ($statusKirimConditionTeks === 'diperbarui') {
                    $catatanList[] = 'teks diagnosa dokter diperbarui (belum ber-ICD-10)';
                }
            }
        }

        $conditionIdSebelumKirimList = $conditionIdList;
        foreach ($payloadDiagnosaPerKode as $kodeIcd10 => $payloadDiagnosa) {
            $kodeIcd10 = (string) $kodeIcd10;
            try {
                if (isset($conditionIdPerKode[$kodeIcd10])) {
                    $statusKirimDiagnosa = $this->kirimSatuResourceBerSidik((string) $conditionIdPerKode[$kodeIcd10], $conditionSidikPerKode[$kodeIcd10] ?? null, $payloadDiagnosa,
                        fn(array $payloadDiagnosaBerubah) => $this->makeRequest('post', 'Condition', $payloadDiagnosaBerubah),
                        function (string $idDiagnosa, string $sidikDiagnosa) use (&$conditionSidikPerKode, $kodeIcd10): void {
                            $conditionSidikPerKode[$kodeIcd10] = $sidikDiagnosa;
                        });
                    if ($statusKirimDiagnosa === 'diperbarui') {
                        $catatanList[] = "{$kodeIcd10} diperbarui";
                    }
                    continue;
                }
                if ($conditionTeksId !== '' && $conditionTeksKode === '' && $kodeIcd10 === $kodeIcd10ConditionTeks) {
                    // Diagnosa pertama (primer) melengkapi Condition teks — id tetap, teks dokter dipertahankan.
                    $this->perbaruiLewat($conditionTeksId, fn() => $this->makeRequest('post', 'Condition', $payloadDiagnosa));
                    $conditionIdPerKode[$kodeIcd10] = $conditionTeksId;
                    $conditionTeksKode = $kodeIcd10;
                    $conditionSidikPerKode[$kodeIcd10] = $this->sidik($payloadDiagnosa);
                    $catatanList[] = "teks dokter dilengkapi {$kodeIcd10}";
                    continue;
                }
                $conditionIdPerKode[$kodeIcd10] = $conditionIdList[] = $this->postBerkode($payloadDiagnosa, $encounterId, $kodeIcd10, $conditionIdList, $ihsPasien);
                $conditionSidikPerKode[$kodeIcd10] = $this->sidik($payloadDiagnosa);
                $catatanList[] = "{$kodeIcd10} terkirim";
            } catch (\Throwable $exception) {
                // Per diagnosa: satu yang gagal tidak menghanguskan yang sudah berhasil.
                $gagalList[] = "{$kodeIcd10}: " . $this->ringkasGalat($exception);
            }
        }

        $conditionIdList = array_values(array_unique($conditionIdList));
        // Disusun ulang mengikuti EMR (primer dulu) bila ada diagnosa baru, yang dibatalkan, atau urutan berubah.
        $adaDiagnosaBaru = array_diff($conditionIdList, $conditionIdSebelumKirimList) !== [];
        if ($urutanDiagnosaBerubah || $adaDiagnosaBaru || $conditionIdDibatalkanList !== []) {
            $conditionIdList = $this->urutkanConditionIdSesuaiEmr($conditionIdList, $conditionIdPerKode, $kodeIcd10UrutEmrList);
        }
        $konteks->simpan([
            'conditionIds' => $conditionIdList,
            'conditionIdPerKode' => $conditionIdPerKode,
            'conditionTeksId' => $conditionTeksId,
            'conditionTeksKode' => $conditionTeksKode,
            'conditionSidikPerKode' => $conditionSidikPerKode,
            'conditionTeksSidik' => $conditionTeksSidik,
            'conditionUrutanKode' => $kodeIcd10UrutEmrList,
            'conditionDibatalkanPerKode' => $conditionDibatalkanPerKode,
        ]);

        if ($konteks->satuSehat('encounterFinished') && ($adaDiagnosaBaru || $urutanDiagnosaBerubah || $conditionIdDibatalkanList !== [])) {
            try {
                if ($this->susunDiagnosisEncounter($encounterId, $conditionIdList, $conditionIdDibatalkanList)) {
                    $catatanList[] = 'diagnosis Encounter diperbarui';
                }
            } catch (\Throwable $exception) {
                $gagalList[] = 'perbarui diagnosis Encounter: ' . $this->ringkasGalat($exception);
            }
        }

        if (!empty($gagalList)) {
            return HasilKirim::gagalSementara('Sebagian diagnosa gagal — ' . implode('; ', $gagalList)
                . (empty($catatanList) ? '' : ' (berhasil: ' . implode(', ', $catatanList) . ')') . $catatanDiagnosaMenungguBatal);
        }
        if (empty($catatanList) && empty($diagnosaBerkode)) {
            return HasilKirim::info('Diagnosa teks sudah terkirim — menunggu koding ICD-10.');
        }

        return empty($catatanList)
            ? HasilKirim::sudahTerkirim('Semua diagnosa sudah terkirim.' . $catatanDiagnosaMenungguBatal)
            : HasilKirim::sukses('Diagnosa: ' . implode(', ', $catatanList) . '.' . $catatanDiagnosaMenungguBatal);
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

    /** Kunjungan batal kasir (status F) — bisa Kembalikan Batal, jadi diagnosanya tidak dibatalkan di SATUSEHAT. */
    private function kunjunganBatalKasir(string $noKunjungan): bool
    {
        return DB::table('rstxn_rjhdrs')->where('rj_no', $noKunjungan)->value('rj_status') === 'F';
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
    private function postBerkode(array $payloadDiagnosa, string $encounterId, string $kodeIcd10, array $conditionIdList, string $ihsPasien): string
    {
        try {
            return (string) ($this->makeRequest('post', 'Condition', $payloadDiagnosa)['id'] ?? '')
                ?: throw new \RuntimeException('SATUSEHAT tidak mengembalikan id.');
        } catch (\Throwable $exception) {
            if (!$this->isDuplicateError($exception)) {
                throw $exception;
            }

            return $this->findExistingConditionId($encounterId, $kodeIcd10, $conditionIdList, $ihsPasien)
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

}
