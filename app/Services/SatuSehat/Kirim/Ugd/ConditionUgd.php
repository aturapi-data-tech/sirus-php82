<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Condition (category encounter-diagnosis, ICD-10)
// │ Jalur       : UGD
// │ Arah data   : datadaftarugd_json.diagnosis[] (icdX ?? diagId, diagDesc) + rjDate (onset/recorded)
// │ Menunjuk ke : Patient · Encounter
// │ Urutan kirim: sesudah kedatangan; WAJIB sebelum encounter-selesai (Encounter.diagnosis, Rule 10457)
// │ Simpan key  : satusehat.conditionIds (daftar lama, tetap diisi) · conditionIdPerKode (baru: ICD-10 → id)
// │               · conditionSidikPerKode · conditionUrutanKode (sidik: isi/urutan berubah → PUT, 2026-12-23)
// │ Dipakai oleh: kartu umum (jalur UGD), encounter-selesai (Encounter.diagnosis), resume medis
// │ Catatan     : dipindah dari kartu Volt ugd/satu-sehat/⚡kirim-condition (2026-12-20). Payload sama
// │               (ConditionTrait::createFinalDiagnosis, text "kode - nama", onset = recorded = rj_date).
// │               Kirim ulang tetap MELENGKAPI: kode yang sudah di peta dilewati, POST ditolak duplikat →
// │               id lama dipungut (findExistingConditionId). Data lama (conditionIds tanpa peta) dipetakan
// │               lewat GET Condition/{id} dulu, supaya kode yang sudah terkirim tidak di-POST lagi.
// │               Tambahan model langkah (pola RJ): Encounter sudah finished + Condition baru →
// │               Encounter.diagnosis ikut dilengkapi (use DD). UGD belum punya alur teks dokter (provisional).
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
 * Diagnosa UGD: satu Condition per kode ICD-10. Satu kode gagal tidak menghanguskan yang lain —
 * yang berhasil selalu disimpan, kirim ulang melanjutkan sisanya.
 */
class ConditionUgd extends LangkahKirim
{
    use ConditionTrait, SidikDiagnosaTrait;

    private const SISTEM_ICD10 = 'http://hl7.org/fhir/sid/icd-10';

    public function __construct(private SumberDataUgd $sumberDataUgd) {}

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
        return ['conditionIds', 'conditionIdPerKode', 'conditionSidikPerKode', 'conditionUrutanKode', 'conditionDibatalkanPerKode'];
    }

    /** Ber-sidik per kode ICD-10 (SidikDiagnosaTrait): isi/urutan diagnosa berubah sesudah terkirim → kartu kuning → PUT. */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $ihsPasien = $this->sumberDataUgd->ihsPasien($dataKunjunganUgd) ?: throw new \DomainException('Patient IHS Number kosong.');
        $tanggalMasukUgd = $this->sumberDataUgd->tanggal((string) ($dataKunjunganUgd['rjDate'] ?? ''), 'Tanggal masuk UGD (rj_date)');
        if (empty($dataKunjunganUgd['diagnosis'] ?? [])) {
            throw new \DomainException('Tidak ada data diagnosa UGD untuk dikirim.');
        }

        // Id lama TIDAK dibuang: yang sudah terkirim tetap dihitung, sisanya dilengkapi.
        $conditionIdList = array_values((array) $konteks->satuSehat('conditionIds', []));
        $diagnosaBerkodeUgdList = $this->diagnosaBerkodeUgd($dataKunjunganUgd);
        if ($diagnosaBerkodeUgdList === []) {
            if ($conditionIdList !== []) {
                return HasilKirim::sudahTerkirim('Diagnosa sudah pernah dikirim; diagnosa EMR kini tanpa kode ICD-10.');
            }
            throw new \DomainException('Semua diagnosa tanpa kode ICD-10 — tidak ada yang dikirim.');
        }

        $conditionIdPerKode = (array) $konteks->satuSehat('conditionIdPerKode', []);
        $conditionSidikPerKode = (array) $konteks->satuSehat('conditionSidikPerKode', []);
        $kodeIcd10UrutTerkirimList = (array) $konteks->satuSehat('conditionUrutanKode', []);
        // Data lama (dikirim kartu Volt, sebelum peta kode ada): petakan id yang sudah ada lewat GET.
        $conditionIdPerKode += $this->petakanIdLama(array_diff($conditionIdList, $conditionIdPerKode));
        $jumlahBaru = 0;
        $jumlahDiperbarui = 0;
        $jumlahDipungut = 0;
        $jumlahDibatalkan = 0;
        $gagalList = [];

        $dataDiagnosaUgdPerKode = [];
        foreach ($diagnosaBerkodeUgdList as $diagnosaUgd) {
            $kodeIcd10 = $diagnosaUgd['kode'];
            $dataDiagnosaUgdPerKode[$kodeIcd10] = [
                'patientId'      => $ihsPasien,
                'encounterId'    => $encounterId,
                'icd10_code'     => $kodeIcd10,
                'icd10_display'  => $diagnosaUgd['nama'],
                'diagnosis_text' => trim("{$kodeIcd10} - {$diagnosaUgd['nama']}", ' -'),
                'recordedDate'   => $tanggalMasukUgd->toIso8601String(),
                'onsetDateTime'  => $tanggalMasukUgd->toIso8601String(), // Playbook IGD: onset = waktu kunjungan (pola RJ)
            ];
        }
        $kodeIcd10UrutEmrList = array_map('strval', array_keys($dataDiagnosaUgdPerKode));
        $urutanDiagnosaBerubah = $this->urutanDiagnosaBerubah($kodeIcd10UrutTerkirimList, $kodeIcd10UrutEmrList);
        $diagnosaDihapusPerKode = $this->diagnosaDihapusPerKode($conditionIdPerKode, $dataDiagnosaUgdPerKode, $this->kunjunganBatalKasir($konteks->noKunjungan));
        if ($this->modePeriksaPerubahan) {
            $this->laporPerubahanDiagnosa($dataDiagnosaUgdPerKode, $conditionIdPerKode, $conditionSidikPerKode,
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
                $jumlahDibatalkan++;
            }
        }
        $catatanDiagnosaMenungguBatal = !$konteks->kirimManual && $diagnosaDihapusPerKode !== []
            ? ' ' . count($diagnosaDihapusPerKode) . ' diagnosa yang dihapus di EMR menunggu dibatalkan lewat tombol Kirim (manual).'
            : '';

        $conditionIdSebelumKirimList = $conditionIdList;
        foreach ($dataDiagnosaUgdPerKode as $kodeIcd10 => $dataDiagnosaUgd) {
            $kodeIcd10 = (string) $kodeIcd10;
            if (isset($conditionIdPerKode[$kodeIcd10])) {
                try {
                    $statusKirimDiagnosaUgd = $this->kirimSatuResourceBerSidik((string) $conditionIdPerKode[$kodeIcd10], $conditionSidikPerKode[$kodeIcd10] ?? null, $dataDiagnosaUgd,
                        fn(array $dataDiagnosaUgdBerubah) => $this->createFinalDiagnosis($dataDiagnosaUgdBerubah),
                        function (string $idDiagnosaUgd, string $sidikDiagnosaUgd) use (&$conditionSidikPerKode, $kodeIcd10): void {
                            $conditionSidikPerKode[$kodeIcd10] = $sidikDiagnosaUgd;
                        });
                    $jumlahDiperbarui += $statusKirimDiagnosaUgd === 'diperbarui' ? 1 : 0;
                } catch (\Throwable $exception) {
                    $gagalList[] = "{$kodeIcd10} (perbarui): " . $this->ringkasGalat($exception);
                }
                continue;
            }
            try {
                $responsCondition = $this->createFinalDiagnosis($dataDiagnosaUgd);
                $conditionId = (string) ($responsCondition['id'] ?? '');
                if ($conditionId === '') {
                    $gagalList[] = "{$kodeIcd10}: respons tanpa id";
                    continue;
                }
                $conditionIdPerKode[$kodeIcd10] = $conditionIdList[] = $conditionId;
                $conditionSidikPerKode[$kodeIcd10] = $this->sidik($dataDiagnosaUgd);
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
        if ($jumlahBaru + $jumlahDipungut + $jumlahDiperbarui + $jumlahDibatalkan === 0) {
            return HasilKirim::sudahTerkirim('Semua diagnosa sudah terkirim.' . $catatanEncounter);
        }
        if ($jumlahDipungut > 0) {
            return HasilKirim::sukses("Diagnosa lengkap: {$jumlahBaru} baru, {$jumlahDiperbarui} diperbarui, {$jumlahDipungut} sudah ada di SATUSEHAT dan id-nya dipulihkan.{$catatanEncounter}");
        }

        return HasilKirim::sukses("Diagnosa berhasil dikirim ({$jumlahBaru} baru, {$jumlahDiperbarui} diperbarui).{$catatanEncounter}");
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada diagnosa ber-ICD-10 di EMR — Kirim akan ditolak sampai diagnosa diisi.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $pratinjauDiagnosaUgdList = [];
        foreach ($konteks->dataKunjungan['diagnosis'] ?? [] as $urutanDiagnosa => $diagnosaUgd) {
            $kodeIcd10 = $diagnosaUgd['icdX'] ?? ($diagnosaUgd['diagId'] ?? '');
            if (empty($kodeIcd10)) {
                continue;
            }
            $pratinjauDiagnosaUgdList[] = ['label' => 'Diagnosa ' . ($urutanDiagnosa + 1), 'nilai' => (string) $kodeIcd10, 'ket' => (string) ($diagnosaUgd['diagDesc'] ?? '')];
        }

        return $pratinjauDiagnosaUgdList;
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

    // ───────────────────────────────────────── data EMR ─────────────────────────────────────────

    /**
     * Diagnosa ber-ICD-10, urutan EMR (sama dengan kartu lama, tanpa mengurutkan primer). Kode kembar → sekali.
     *
     * @return list<array{kode: string, nama: string}>
     */
    private function diagnosaBerkodeUgd(array $dataKunjunganUgd): array
    {
        $diagnosaBerkodeUgdList = [];
        foreach ($dataKunjunganUgd['diagnosis'] ?? [] as $diagnosaUgd) {
            $kodeIcd10 = trim((string) ($diagnosaUgd['icdX'] ?? ($diagnosaUgd['diagId'] ?? '')));
            if ($kodeIcd10 === '' || isset($diagnosaBerkodeUgdList[$kodeIcd10])) {
                continue;
            }
            $diagnosaBerkodeUgdList[$kodeIcd10] = ['kode' => $kodeIcd10, 'nama' => (string) ($diagnosaUgd['diagDesc'] ?? ''),
                                                   'primer' => ($diagnosaUgd['kategoriDiagnosa'] ?? '') === 'Primary'];
        }
        // Primer di depan (pola RJ): urutan ini = urutan conditionIds = rank Encounter.diagnosis.
        $diagnosaBerkodeUgdList = array_values($diagnosaBerkodeUgdList);
        usort($diagnosaBerkodeUgdList, fn($diagnosaUgdSatu, $diagnosaUgdDua) => (int) $diagnosaUgdDua['primer'] - (int) $diagnosaUgdSatu['primer']);

        return $diagnosaBerkodeUgdList;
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

    /** Kunjungan batal kasir (status F) — bisa Kembalikan Batal, jadi diagnosanya tidak dibatalkan di SATUSEHAT. */
    private function kunjunganBatalKasir(string $noKunjungan): bool
    {
        return DB::table('rstxn_ugdhdrs')->where('rj_no', $noKunjungan)->value('rj_status') === 'F';
    }
}
