<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Condition (category encounter-diagnosis, ICD-10)
// │ Jalur       : RI
// │ Arah data   : rstxn_ridtls (diag_id) JOIN rsmst_mstdiags BY diag_id (icdx, diag_desc) — BUKAN JSON ·
// │               datadaftarri_json.entryDate (onset/recorded)
// │ Menunjuk ke : Patient · Encounter
// │ Urutan kirim: sesudah Encounter; WAJIB sebelum encounter-selesai (Encounter.diagnosis, Rule 10457)
// │ Simpan key  : satusehat.conditionIds (daftar lama, tetap diisi) · conditionIdPerKode (baru: ICD-10 → id)
// │               · conditionSidikPerKode · conditionUrutanKode (sidik: isi/urutan berubah → PUT, 2026-12-23)
// │ Dipakai oleh: kartu umum (jalur RI), encounter-selesai (Encounter.diagnosis)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-condition (2026-12-20). Payload sama
// │               (ConditionTrait::createFinalDiagnosis, text "kode - nama", onset = recorded = entryDate).
// │               Lookup by diag_id (PK unik) → aman dari jebakan 288 icdx kembar (skill diagnosa-flow).
// │               Kirim ulang tetap MELENGKAPI: kode yang sudah di peta dilewati, POST ditolak duplikat →
// │               id lama dipungut (findExistingConditionId). Tambahan model langkah (pola ConditionUgd): peta
// │               kode → id (data lama dipetakan lewat GET Condition/{id}), kode kembar dikirim sekali,
// │               Encounter sudah finished + Condition baru → Encounter.diagnosis ikut dilengkapi (use DD).
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ConditionTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\SidikDiagnosaTrait;
use Illuminate\Support\Facades\DB;

/**
 * Diagnosa RI: satu Condition per kode ICD-10 dari rstxn_ridtls. Satu kode gagal tidak menghanguskan
 * yang lain — yang berhasil selalu disimpan, kirim ulang melanjutkan sisanya.
 */
class ConditionRi extends LangkahKirim
{
    use ConditionTrait, SidikDiagnosaTrait;

    private const SISTEM_ICD10 = 'http://hl7.org/fhir/sid/icd-10';

    public function __construct(protected SumberDataRi $sumberDataRi) {}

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
        return 'Diagnosa pasien (ICD-10).';
    }

    public function keyMilik(): array
    {
        return ['conditionIds', 'conditionIdPerKode', 'conditionSidikPerKode', 'conditionUrutanKode'];
    }

    /** Ber-sidik per kode ICD-10 (SidikDiagnosaTrait): isi/urutan diagnosa berubah sesudah terkirim → kartu kuning → PUT. */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $dataKunjunganRi = $konteks->dataKunjungan;
        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');

        $diagnosaRiList = $this->diagnosaRi($konteks->noKunjungan);
        if ($diagnosaRiList === []) {
            throw new \DomainException('Tidak ada data diagnosa untuk dikirim — isi diagnosa ICD-10 rawat inap dulu.');
        }
        $tanggalMasukRi = $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)');

        // Id lama TIDAK dibuang: yang sudah terkirim tetap dihitung, sisanya dilengkapi.
        $conditionIdList = array_values((array) $konteks->satuSehat('conditionIds', []));
        $conditionIdPerKode = (array) $konteks->satuSehat('conditionIdPerKode', []);
        $conditionSidikPerKode = (array) $konteks->satuSehat('conditionSidikPerKode', []);
        $kodeIcd10UrutTerkirimList = (array) $konteks->satuSehat('conditionUrutanKode', []);
        // Data lama (dikirim kartu Volt, sebelum peta kode ada): petakan id yang sudah ada lewat GET.
        $conditionIdPerKode += $this->petakanIdLama(array_diff($conditionIdList, $conditionIdPerKode));
        $jumlahIdAwal = count(array_unique($conditionIdList));
        $jumlahBaru = 0;
        $jumlahDiperbarui = 0;
        $jumlahDipungut = 0;
        $gagalList = [];

        $dataDiagnosaRiPerKode = [];
        foreach ($diagnosaRiList as $diagnosaRi) {
            $kodeIcd10 = $diagnosaRi['code'];
            $dataDiagnosaRiPerKode[$kodeIcd10] = [
                'patientId'      => $ihsPasien,
                'encounterId'    => $encounterId,
                'icd10_code'     => $kodeIcd10,
                'icd10_display'  => $diagnosaRi['display'],
                'diagnosis_text' => "{$kodeIcd10} - {$diagnosaRi['display']}",
                'recordedDate'   => $tanggalMasukRi->toIso8601String(),
                'onsetDateTime'  => $tanggalMasukRi->toIso8601String(), // Playbook RI: onset = waktu masuk (pola RJ/UGD)
            ];
        }
        $kodeIcd10UrutEmrList = array_map('strval', array_keys($dataDiagnosaRiPerKode));
        $urutanDiagnosaBerubah = $this->urutanDiagnosaBerubah($kodeIcd10UrutTerkirimList, $kodeIcd10UrutEmrList);
        if ($this->modePeriksaPerubahan) {
            $this->laporPerubahanDiagnosa($dataDiagnosaRiPerKode, $conditionIdPerKode, $conditionSidikPerKode,
                $urutanDiagnosaBerubah && (bool) $konteks->satuSehat('encounterFinished'));
        }

        foreach ($dataDiagnosaRiPerKode as $kodeIcd10 => $dataDiagnosaRi) {
            $kodeIcd10 = (string) $kodeIcd10;
            if (isset($conditionIdPerKode[$kodeIcd10])) {
                try {
                    $statusKirimDiagnosaRi = $this->kirimSatuResourceBerSidik((string) $conditionIdPerKode[$kodeIcd10], $conditionSidikPerKode[$kodeIcd10] ?? null, $dataDiagnosaRi,
                        fn(array $dataDiagnosaRiBerubah) => $this->createFinalDiagnosis($dataDiagnosaRiBerubah),
                        function (string $idDiagnosaRi, string $sidikDiagnosaRi) use (&$conditionSidikPerKode, $kodeIcd10): void {
                            $conditionSidikPerKode[$kodeIcd10] = $sidikDiagnosaRi;
                        });
                    $jumlahDiperbarui += $statusKirimDiagnosaRi === 'diperbarui' ? 1 : 0;
                } catch (\Throwable $exception) {
                    $gagalList[] = "{$kodeIcd10} (perbarui): " . $this->ringkasGalat($exception);
                }
                continue;
            }
            try {
                $responsCondition = $this->createFinalDiagnosis($dataDiagnosaRi);
                $conditionId = (string) ($responsCondition['id'] ?? '');
                if ($conditionId === '') {
                    $gagalList[] = "{$kodeIcd10}: respons tanpa id";
                    continue;
                }
                $conditionIdPerKode[$kodeIcd10] = $conditionIdList[] = $conditionId;
                $conditionSidikPerKode[$kodeIcd10] = $this->sidik($dataDiagnosaRi);
                $jumlahBaru++;
            } catch (\Throwable $exception) {
                if (!$this->isDuplicateError($exception)) {
                    // Per diagnosa: satu yang gagal tidak menghanguskan yang sudah berhasil.
                    $gagalList[] = "{$kodeIcd10}: " . $this->ringkasGalat($exception);
                    continue;
                }
                $conditionIdLama = $this->findExistingConditionId($encounterId, $kodeIcd10, $conditionIdList, $ihsPasien);
                if ($conditionIdLama === '') {
                    $gagalList[] = "{$kodeIcd10}: sudah ada di SATUSEHAT tapi id-nya tidak ditemukan di encounter ini";
                    continue;
                }
                $conditionIdPerKode[$kodeIcd10] = $conditionIdList[] = $conditionIdLama;
                $jumlahDipungut++;
            }
        }

        // SELALU disimpan, walau ada yang gagal.
        $conditionIdList = array_values(array_unique($conditionIdList));
        if ($urutanDiagnosaBerubah) {
            $conditionIdList = $this->urutkanConditionIdSesuaiEmr($conditionIdList, $conditionIdPerKode, $kodeIcd10UrutEmrList);
        }
        $konteks->simpan([
            'conditionIds' => $conditionIdList,
            'conditionIdPerKode' => $conditionIdPerKode,
            'conditionSidikPerKode' => $conditionSidikPerKode,
            'conditionUrutanKode' => $kodeIcd10UrutEmrList,
        ]);

        $catatanEncounter = '';
        if ($konteks->satuSehat('encounterFinished') && (count($conditionIdList) > $jumlahIdAwal || $urutanDiagnosaBerubah)) {
            try {
                $catatanEncounter = $this->susunDiagnosisEncounter($encounterId, $conditionIdList) ? ' Diagnosis Encounter diperbarui.' : '';
            } catch (\Throwable $exception) {
                $gagalList[] = 'perbarui diagnosis Encounter: ' . $this->ringkasGalat($exception);
            }
        }

        if ($gagalList !== []) {
            if ($conditionIdList === []) {
                return HasilKirim::gagalSementara('Diagnosa gagal — ' . implode('; ', $gagalList));
            }

            return HasilKirim::gagalSementara('Sebagian diagnosa gagal — ' . implode('; ', $gagalList));
        }
        if ($jumlahBaru + $jumlahDipungut + $jumlahDiperbarui === 0 && $catatanEncounter === '') {
            return HasilKirim::sudahTerkirim('Semua diagnosa sudah terkirim.');
        }
        if ($jumlahDipungut > 0) {
            return HasilKirim::sukses("Diagnosa lengkap: {$jumlahBaru} baru, {$jumlahDiperbarui} diperbarui, {$jumlahDipungut} sudah ada di SATUSEHAT dan id-nya dipulihkan.{$catatanEncounter}");
        }

        return HasilKirim::sukses("Diagnosa berhasil dikirim ({$jumlahBaru} baru, {$jumlahDiperbarui} diperbarui).{$catatanEncounter}");
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada diagnosa ber-ICD-10 di rstxn_ridtls — Kirim akan ditolak sampai diagnosa diisi.';
    }

    /** Sumber SAMA dengan kirim() — lookup by diag_id, ikut aman dari jebakan icdx kembar. */
    public function pratinjau(KonteksKirim $konteks): array
    {
        $pratinjauDiagnosaRiList = [];
        foreach ($this->diagnosaRi($konteks->noKunjungan) as $urutanDiagnosa => $diagnosaRi) {
            $pratinjauDiagnosaRiList[] = ['label' => 'Diagnosa ' . ($urutanDiagnosa + 1), 'nilai' => $diagnosaRi['code'], 'ket' => $diagnosaRi['display']];
        }

        return $pratinjauDiagnosaRiList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahTerkirim = count((array) $konteks->satuSehat('conditionIds', []));

        return new KeadaanKartu(
            terkirim: $jumlahTerkirim > 0,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $jumlahTerkirim > 0 ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahTerkirim > 0 ? [KeadaanKartu::catatan("{$jumlahTerkirim} terkirim", 'sukses')] : [],
        );
    }

    // ───────────────────────────────────────── data ─────────────────────────────────────────

    /**
     * Diagnosa RI dari rstxn_ridtls JOIN rsmst_mstdiags BY diag_id, urutan ridtl_dtl (sama dengan kartu lama).
     * Kode kembar → sekali (dulu POST kedua jatuh ke jalur duplikat).
     *
     * @return list<array{code: string, display: string}>
     */
    private function diagnosaRi(string $riHdrNo): array
    {
        $diagnosaPerKode = [];
        $rows = DB::table('rstxn_ridtls as d')
            ->join('rsmst_mstdiags as m', 'd.diag_id', '=', 'm.diag_id')
            ->where('d.rihdr_no', $riHdrNo)
            ->whereRaw('LENGTH(TRIM(m.icdx)) > 0')
            ->orderBy('d.ridtl_dtl')
            ->get([DB::raw('m.icdx as code'), DB::raw('m.diag_desc as display')]);
        foreach ($rows as $row) {
            $kodeIcd10 = (string) $row->code;
            if ($kodeIcd10 === '' || isset($diagnosaPerKode[$kodeIcd10])) {
                continue;
            }
            $diagnosaPerKode[$kodeIcd10] = ['code' => $kodeIcd10, 'display' => (string) ($row->display ?? '')];
        }

        return array_values($diagnosaPerKode);
    }

    // ───────────────────────────────────────── bantuan ─────────────────────────────────────────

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
