<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Condition (category encounter-diagnosis, ICD-10)
// │ Jalur       : RI
// │ Arah data   : JSON datadaftarri_json.diagnosis (icdX, diagDesc, kategoriDiagnosa) lewat App\Support\DiagnosaKunjungan
// │               (2026-12-23, pola RJ/UGD; rstxn_ridtls tidak dibaca — fokus data baru) ·
// │               Diagnosa Awal Pengkajian Dokter (AnamnesaRi::diagnosaAwal) = teks dokter selama belum ada ICD-10 ·
// │               datadaftarri_json.entryDate (onset/recorded)
// │ Menunjuk ke : Patient · Encounter
// │ Urutan kirim: sesudah Encounter; WAJIB sebelum encounter-selesai (Encounter.diagnosis, Rule 10457)
// │ Simpan key  : satusehat.conditionIds (daftar lama, tetap diisi) · conditionIdPerKode (baru: ICD-10 → id)
// │               · conditionSidikPerKode · conditionUrutanKode (sidik: isi/urutan berubah → PUT, 2026-12-23)
// │               · conditionTeksId · conditionTeksKode · conditionTeksSidik (Diagnosa Awal sebelum dikoding, pola RJ)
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
use App\Support\AnamnesaRi;
use App\Support\DiagnosaKunjungan;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Diagnosa RI: satu Condition per kode ICD-10 dari JSON diagnosis (DiagnosaKunjungan). Satu kode gagal tidak menghanguskan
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
        return ['conditionIds', 'conditionIdPerKode', 'conditionSidikPerKode', 'conditionUrutanKode', 'conditionDibatalkanPerKode', 'conditionTeksId', 'conditionTeksKode', 'conditionTeksSidik'];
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

        $diagnosaIcd10RiList = DiagnosaKunjungan::daftarIcd10UrutPrimer($konteks->dataKunjungan);
        // Teks dokter RI = Diagnosa Awal Pengkajian Dokter — dikirim provisional selama belum dikoding (pola RJ).
        $teksDiagnosaAwalRi = AnamnesaRi::diagnosaAwal($dataKunjunganRi);
        $tanggalMasukRi = $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)');

        // Id lama TIDAK dibuang: yang sudah terkirim tetap dihitung, sisanya dilengkapi.
        $conditionIdList = array_values((array) $konteks->satuSehat('conditionIds', []));
        $conditionIdPerKode = (array) $konteks->satuSehat('conditionIdPerKode', []);
        $conditionSidikPerKode = (array) $konteks->satuSehat('conditionSidikPerKode', []);
        $kodeIcd10UrutTerkirimList = (array) $konteks->satuSehat('conditionUrutanKode', []);
        $conditionTeksId = (string) $konteks->satuSehat('conditionTeksId', '');
        $conditionTeksKode = (string) $konteks->satuSehat('conditionTeksKode', '');
        $conditionTeksSidik = (string) $konteks->satuSehat('conditionTeksSidik', '');
        // Data lama (dikirim kartu Volt, sebelum peta kode ada): petakan id yang sudah ada lewat GET.
        $conditionIdPerKode += $this->petakanIdLama(array_diff($conditionIdList, $conditionIdPerKode, [$conditionTeksId]));
        $jumlahBaru = 0;
        $jumlahDiperbarui = 0;
        $jumlahDipungut = 0;
        $jumlahDibatalkan = 0;
        $gagalList = [];
        $catatanTeksList = [];

        // Condition teks Diagnosa Awal dilengkapi diagnosa pertama (primer) yang belum terkirim, dan sesudahnya tetap
        // membawa teks itu — supaya perubahan Diagnosa Awal ikut terkirim lewat sidik kode tersebut.
        $kodeIcd10ConditionTeks = $conditionTeksKode;
        $dataDiagnosaRiPerKode = [];
        foreach ($diagnosaIcd10RiList as $diagnosaIcd10Ri) {
            $kodeIcd10 = $diagnosaIcd10Ri['kodeIcd10'];
            if ($conditionTeksId !== '' && $kodeIcd10ConditionTeks === '' && !isset($conditionIdPerKode[$kodeIcd10])) {
                $kodeIcd10ConditionTeks = $kodeIcd10;
            }
            $teksDiagnosaAwalKode = $conditionTeksId !== '' && $kodeIcd10ConditionTeks === $kodeIcd10 ? $teksDiagnosaAwalRi : '';
            $dataDiagnosaRiPerKode[$kodeIcd10] = [
                'patientId'      => $ihsPasien,
                'encounterId'    => $encounterId,
                'icd10_code'     => $kodeIcd10,
                'icd10_display'  => $diagnosaIcd10Ri['namaDiagnosa'],
                'diagnosis_text' => $teksDiagnosaAwalKode !== '' ? $teksDiagnosaAwalKode : "{$kodeIcd10} - {$diagnosaIcd10Ri['namaDiagnosa']}",
                'recordedDate'   => $tanggalMasukRi->toIso8601String(),
                'onsetDateTime'  => $tanggalMasukRi->toIso8601String(), // Playbook RI: onset = waktu masuk (pola RJ/UGD)
            ];
        }
        $kodeIcd10UrutEmrList = array_map('strval', array_keys($dataDiagnosaRiPerKode));
        $urutanDiagnosaBerubah = $this->urutanDiagnosaBerubah($kodeIcd10UrutTerkirimList, $kodeIcd10UrutEmrList);
        $diagnosaDihapusPerKode = $this->diagnosaDihapusPerKode($conditionIdPerKode, $dataDiagnosaRiPerKode, $this->kunjunganBatalKasir($konteks->noKunjungan));
        // Diagnosa Awal saja (belum ada ICD-10 sama sekali) — hanya selama Condition teks belum dilengkapi kode.
        $payloadConditionTeks = $diagnosaIcd10RiList === [] && $conditionTeksKode === '' && $teksDiagnosaAwalRi !== ''
            ? $this->payloadConditionTeksRi($ihsPasien, $encounterId, $tanggalMasukRi, $teksDiagnosaAwalRi)
            : null;
        if ($this->modePeriksaPerubahan) {
            if ($payloadConditionTeks !== null && $conditionTeksId === '' && $conditionIdList === []) {
                $this->laporPemeriksaan(1, 0);
            }
            if ($payloadConditionTeks !== null && $conditionTeksId !== '' && $conditionTeksSidik !== '' && $conditionTeksSidik !== $this->sidik($payloadConditionTeks)) {
                $this->laporPemeriksaan(0, 1);
            }
            $this->laporPerubahanDiagnosa($dataDiagnosaRiPerKode, $conditionIdPerKode, $conditionSidikPerKode,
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
                    // Condition teks ikut dibatalkan (kodenya dihapus/diganti) — Diagnosa Awal tak lagi punya rumah sendiri.
                    $conditionTeksId = $conditionTeksKode = $conditionTeksSidik = '';
                }
                $jumlahDibatalkan++;
            }
        }
        $catatanDiagnosaMenungguBatal = !$konteks->kirimManual && $diagnosaDihapusPerKode !== []
            ? ' ' . count($diagnosaDihapusPerKode) . ' diagnosa yang dihapus di EMR menunggu dibatalkan lewat tombol Kirim (manual).'
            : '';

        if ($diagnosaIcd10RiList === []) {
            if ($conditionTeksId === '' && $conditionIdList !== []) {
                return HasilKirim::info('Diagnosa sudah terkirim — diagnosa EMR RI kini tanpa kode ICD-10.' . $catatanDiagnosaMenungguBatal);
            }
            if ($conditionTeksId === '' && $teksDiagnosaAwalRi === '') {
                throw new \DomainException('Diagnosa belum diisi — isi diagnosa ICD-10 rawat inap atau Diagnosa Awal di Pengkajian Dokter dulu.');
            }
            if ($conditionTeksId === '') {
                $conditionTeksId = $this->cariConditionTeks($encounterId, $teksDiagnosaAwalRi)
                    ?: (string) ($this->makeRequest('post', 'Condition', $payloadConditionTeks)['id'] ?? '')
                    ?: throw new \RuntimeException('SATUSEHAT tidak mengembalikan id Condition.');
                $conditionTeksSidik = $this->sidik($payloadConditionTeks);
                $conditionIdList[] = $conditionTeksId;
                $catatanTeksList[] = 'Diagnosa Awal terkirim (belum ber-ICD-10)';
            } elseif ($payloadConditionTeks !== null) {
                $statusKirimConditionTeks = $this->kirimSatuResourceBerSidik($conditionTeksId, $conditionTeksSidik, $payloadConditionTeks,
                    fn(array $payloadConditionTeksBerubah) => $this->makeRequest('post', 'Condition', $payloadConditionTeksBerubah),
                    function (string $idConditionTeks, string $sidikConditionTeks) use (&$conditionTeksSidik): void {
                        $conditionTeksSidik = $sidikConditionTeks;
                    });
                if ($statusKirimConditionTeks === 'diperbarui') {
                    $catatanTeksList[] = 'Diagnosa Awal diperbarui (belum ber-ICD-10)';
                }
            }
        }

        $conditionIdSebelumKirimList = $conditionIdList;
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
            if ($conditionTeksId !== '' && $conditionTeksKode === '' && $kodeIcd10 === $kodeIcd10ConditionTeks) {
                // Diagnosa pertama (primer) melengkapi Condition teks — id tetap, Diagnosa Awal dipertahankan di code.text.
                try {
                    $this->perbaruiLewat($conditionTeksId, fn() => $this->createFinalDiagnosis($dataDiagnosaRi));
                } catch (\Throwable $exception) {
                    $gagalList[] = "{$kodeIcd10} (lengkapi Diagnosa Awal): " . $this->ringkasGalat($exception);
                    continue;
                }
                $conditionIdPerKode[$kodeIcd10] = $conditionTeksId;
                $conditionTeksKode = $kodeIcd10;
                $conditionSidikPerKode[$kodeIcd10] = $this->sidik($dataDiagnosaRi);
                $catatanTeksList[] = "Diagnosa Awal dilengkapi {$kodeIcd10}";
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
        // Disusun ulang mengikuti EMR (primer dulu) bila ada diagnosa baru, yang dibatalkan, atau urutan berubah.
        $adaDiagnosaBaru = array_diff($conditionIdList, $conditionIdSebelumKirimList) !== [];
        if ($urutanDiagnosaBerubah || $adaDiagnosaBaru || $conditionIdDibatalkanList !== []) {
            $conditionIdList = $this->urutkanConditionIdSesuaiEmr($conditionIdList, $conditionIdPerKode, $kodeIcd10UrutEmrList);
        }
        $konteks->simpan([
            'conditionIds' => $conditionIdList,
            'conditionIdPerKode' => $conditionIdPerKode,
            'conditionSidikPerKode' => $conditionSidikPerKode,
            'conditionUrutanKode' => $kodeIcd10UrutEmrList,
            'conditionDibatalkanPerKode' => $conditionDibatalkanPerKode,
            'conditionTeksId' => $conditionTeksId,
            'conditionTeksKode' => $conditionTeksKode,
            'conditionTeksSidik' => $conditionTeksSidik,
        ]);

        $catatanEncounter = '';
        if ($konteks->satuSehat('encounterFinished') && ($adaDiagnosaBaru || $urutanDiagnosaBerubah || $conditionIdDibatalkanList !== [])) {
            try {
                $catatanEncounter = $this->susunDiagnosisEncounter($encounterId, $conditionIdList, $conditionIdDibatalkanList) ? ' Diagnosis Encounter diperbarui.' : '';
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
        $catatanEncounter .= ($jumlahDibatalkan > 0 ? " {$jumlahDibatalkan} diagnosa yang dihapus di EMR dibatalkan (entered-in-error)." : '') . $catatanDiagnosaMenungguBatal;
        $catatanEncounter = ($catatanTeksList === [] ? '' : ' ' . implode(', ', $catatanTeksList) . '.') . $catatanEncounter;
        if ($diagnosaIcd10RiList === []) {
            return $catatanTeksList === [] ? HasilKirim::info('Diagnosa Awal sudah terkirim — menunggu koding ICD-10.' . $catatanEncounter)
                : HasilKirim::sukses('Diagnosa:' . $catatanEncounter);
        }
        if ($jumlahBaru + $jumlahDipungut + $jumlahDiperbarui + $jumlahDibatalkan === 0 && $catatanTeksList === []) {
            return HasilKirim::sudahTerkirim('Semua diagnosa sudah terkirim.' . $catatanEncounter);
        }
        if ($jumlahDipungut > 0) {
            return HasilKirim::sukses("Diagnosa lengkap: {$jumlahBaru} baru, {$jumlahDiperbarui} diperbarui, {$jumlahDipungut} sudah ada di SATUSEHAT dan id-nya dipulihkan.{$catatanEncounter}");
        }

        return HasilKirim::sukses("Diagnosa berhasil dikirim ({$jumlahBaru} baru, {$jumlahDiperbarui} diperbarui).{$catatanEncounter}");
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada diagnosa ber-ICD-10 di EMR Diagnosa RI maupun Diagnosa Awal di Pengkajian Dokter — Kirim akan ditolak sampai diisi.';
    }

    /** Sumber SAMA dengan kirim() — lookup by diag_id, ikut aman dari jebakan icdx kembar. */
    public function pratinjau(KonteksKirim $konteks): array
    {
        $pratinjauDiagnosaRiList = [];
        foreach (DiagnosaKunjungan::daftarIcd10UrutPrimer($konteks->dataKunjungan) as $urutanDiagnosa => $diagnosaIcd10Ri) {
            $pratinjauDiagnosaRiList[] = ['label' => 'Diagnosa ' . ($urutanDiagnosa + 1) . ($diagnosaIcd10Ri['diagnosaPrimer'] ? ' (primer)' : ''), 'nilai' => $diagnosaIcd10Ri['kodeIcd10'], 'ket' => $diagnosaIcd10Ri['namaDiagnosa']];
        }
        $teksDiagnosaAwalRi = AnamnesaRi::diagnosaAwal($konteks->dataKunjungan);
        if ($pratinjauDiagnosaRiList === [] && $teksDiagnosaAwalRi !== '') {
            $pratinjauDiagnosaRiList[] = ['label' => 'Diagnosa Awal', 'nilai' => 'tanpa ICD-10',
                'ket' => $teksDiagnosaAwalRi . ' — Pengkajian Dokter; dikirim provisional, dilengkapi kode setelah dikoding'];
        }

        return $pratinjauDiagnosaRiList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahTerkirim = count((array) $konteks->satuSehat('conditionIds', []));
        $menungguKoding = $konteks->satuSehat('conditionTeksId') && !$konteks->satuSehat('conditionTeksKode');

        return new KeadaanKartu(
            terkirim: $jumlahTerkirim > 0,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $jumlahTerkirim > 0 ? 'Terkirim' : 'Kirim',
            catatanList: match (true) {
                $menungguKoding => [KeadaanKartu::catatan('Diagnosa Awal terkirim · menunggu koding ICD-10', 'peringatan')],
                $jumlahTerkirim > 0 => [KeadaanKartu::catatan("{$jumlahTerkirim} terkirim", 'sukses')],
                default => [],
            },
        );
    }

    // ───────────────────────────────────────── payload ─────────────────────────────────────────

    /** Condition Diagnosa Awal saja (provisional, code.text) — pola ConditionRj teks dokter; onset = tanggal masuk. */
    private function payloadConditionTeksRi(string $ihsPasien, string $encounterId, Carbon $tanggalMasukRi, string $teksDiagnosaAwalRi): array
    {
        return [
            'resourceType' => 'Condition',
            'clinicalStatus' => ['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/condition-clinical', 'code' => 'active', 'display' => 'Active']]],
            'verificationStatus' => ['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/condition-ver-status', 'code' => 'provisional', 'display' => 'Provisional']]],
            'category' => [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/condition-category', 'code' => 'encounter-diagnosis', 'display' => 'Encounter Diagnosis']]]],
            'code' => ['text' => $teksDiagnosaAwalRi],
            'subject' => ['reference' => "Patient/{$ihsPasien}"],
            'encounter' => ['reference' => "Encounter/{$encounterId}"],
            'onsetDateTime' => $tanggalMasukRi->toIso8601String(),
            'recordedDate' => $tanggalMasukRi->toIso8601String(),
        ];
    }

    // ───────────────────────────────────────── bantuan ─────────────────────────────────────────

    /** Condition teks yang SUDAH ada di Encounter ini (POST dulu berhasil tapi id tak sempat tersimpan). */
    private function cariConditionTeks(string $encounterId, string $teksDiagnosaAwalRi): string
    {
        try {
            $bundleConditionEncounter = $this->makeRequest('get', "Condition?encounter=Encounter/{$encounterId}");
        } catch (\Throwable) {
            return '';
        }
        foreach ($bundleConditionEncounter['entry'] ?? [] as $entriBundleCondition) {
            $condition = $entriBundleCondition['resource'] ?? [];
            if (($condition['resourceType'] ?? '') === 'Condition' && empty($condition['code']['coding'])
                && trim((string) ($condition['code']['text'] ?? '')) === $teksDiagnosaAwalRi && !empty($condition['id'])) {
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

    /** Kunjungan batal kasir (status F) — bisa Kembalikan Batal, jadi diagnosanya tidak dibatalkan di SATUSEHAT. */
    private function kunjunganBatalKasir(string $noKunjungan): bool
    {
        return DB::table('rstxn_rihdrs')->where('rihdr_no', $noKunjungan)->value('ri_status') === 'F';
    }
}
