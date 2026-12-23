<?php

namespace App\Services\SatuSehat\Kirim;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 7. Dokumen → Composition SMPK (LOINC 64297-5 "Death certificate") + Observation per variabel
// │               (Buku Panduan SMPK v1.5, 9-9-2026, Tabel 3–10)
// │ Jalur       : UGD & RI (kelas dasar; subkelas Ugd\SmpkUgd, Ri\SmpkRi)
// │ Arah data   : suratKematianUGD (HANYA isFinal = TTD dokter): tanggalMeninggal, deadOnArrival, caraKematian,
// │               sebabKematian (= baris a) + penyebabB–D + kondisiLain beserta selang waktu, penyebab eksternal,
// │               kematian perempuan, kematian janin/bayi, data medis lain; dokterPenerangCode (author & performer)
// │ Menunjuk ke : Patient · Encounter UGD · Practitioner dokter penerang · Organization (attester official)
// │               · Patient ibu (Observation.focus, kematian bayi; dari NIK ibu bila ibu ber-IHS)
// │ Urutan kirim: sesudah Encounter
// │ Simpan key  : satusehat.smpkIdPerItem · smpkSidikPerItem (Observation per variabel + kunci 'composition')
// │ Catatan     : 2026-12-20. Kode dari playbook SMPK; isi berubah → sidik → PUT (Composition ikut PUT bila entry berubah).
// │               Kode ICD penyebab TIDAK dikirim RS: Sentral Koder Kemenkes menambah komponen verify-code (PATCH).
// │               Usia meninggal dari tgl lahir s.d. waktu meninggal. Waktu kelahiran (57715-5) tak ada isiannya.
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\HasilKirim;
use App\Support\IhsPetugas;
use App\Support\Options\SmpkOptions;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Sertifikat Medis Penyebab Kematian (UGD/RI): Observation per variabel + Composition penghubung. */
abstract class LangkahSmpk extends LangkahKirim
{
    private const KEMKES = 'http://terminology.kemkes.go.id';
    private const SNOMED = 'http://snomed.info/sct';
    private const LOINC = 'http://loinc.org';
    private const UCUM = 'http://unitsofmeasure.org';
    private const KUNCI_COMPOSITION = 'composition';

    private const KATEGORI_SURVEY = [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/observation-category', 'code' => 'survey', 'display' => 'Survey']]]];
    private const KATEGORI_VITAL = [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/observation-category', 'code' => 'vital-signs', 'display' => 'Vital Signs']]]];
    // Playbook Tabel 8 menulis condition-category; staging MENOLAK (10009) untuk Observation → observation-category exam.
    private const KATEGORI_EXAM = [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/observation-category', 'code' => 'exam', 'display' => 'Exam']]]];

    /** Section Composition (Tabel 10) → kode & item yang masuk. */
    private const SECTION_COMPOSITION = [
        'informasi' => ['title' => 'Data Informasi Kematian', 'system' => self::KEMKES, 'code' => 'TK000258', 'display' => 'Data informasi kematian'],
        'eksternal' => ['title' => 'Penyebab Eksternal', 'system' => self::LOINC, 'code' => '11374-6', 'display' => 'Injury incident description Narrative'],
        'bayi' => ['title' => 'Kematian Janin/Bayi', 'system' => self::SNOMED, 'code' => '276507005', 'display' => 'Fetal death'],
        'perempuan' => ['title' => 'Kematian Perempuan', 'system' => self::KEMKES, 'code' => 'TK000271', 'display' => 'Kematian perempuan'],
        'penyebab' => ['title' => 'Data Medis Penyebab Kematian', 'system' => self::LOINC, 'code' => '79378-6', 'display' => 'Cause of death'],
        'lainnya' => ['title' => 'Data Medis Lainnya', 'system' => self::LOINC, 'code' => '69441-4', 'display' => 'Other significant causes or conditions of death'],
    ];

    public function __construct(protected SumberDataKunjungan $sumberData) {}

    /** Akhiran key JSON modul dokumen per jalur: 'UGD' (laporanPersalinanUGD …) / 'RI' (laporanPersalinanRI …). */
    abstract protected function akhiranKeyJson(): string;

    /** IHS dokter kunjungan (UGD: dokter UGD; RI: DPJP) — cadangan performer bila penanda tangan belum ber-IHS. */
    abstract protected function ihsDokterKunjungan(array $dataKunjungan): string;

    /** Isi Surat Kematian kunjungan (kunci form SMPK). RI menimpa: nomor & tanggal dari Perencanaan. */
    protected function suratKematian(array $dataKunjungan): array
    {
        return (array) ($dataKunjungan['suratKematian' . $this->akhiranKeyJson()] ?? []);
    }

    abstract protected function tempatMeninggalBawaan(): string;

    /** Surat sudah ber-TTD tapi waktu meninggal tak lengkap → alasan untuk petugas (bukan "dilewati" diam-diam). */
    protected function alasanTanggalMeninggalKosong(array $dataKunjungan): string
    {
        $surat = $this->suratKematian($dataKunjungan);

        return !empty($surat['isFinal']) && trim((string) ($surat['tanggalMeninggal'] ?? '')) === ''
            ? 'Surat Kematian ber-TTD tapi tanggal/jam meninggal kosong — lengkapi lalu TTD ulang.' : '';
    }


    public function nama(): string
    {
        return 'smpk';
    }

    public function judul(): string
    {
        return 'Sertifikat Medis Penyebab Kematian';
    }

    public function keterangan(): string
    {
        return 'SMPK (Composition Death certificate + Observation): informasi kematian, penyebab a–d, penyebab eksternal, data medis lain — dari Surat Kematian ber-TTD, opsional.';
    }

    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['smpkIdPerItem', 'smpkSidikPerItem'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $dataKunjungan = $konteks->dataKunjungan;
        $rencanaSmpk = $this->rencanaSmpk($dataKunjungan);
        if ($rencanaSmpk === null) {
            $alasanTanggalKosong = $this->alasanTanggalMeninggalKosong($dataKunjungan);
            if ($alasanTanggalKosong !== '') {
                throw new \DomainException($alasanTanggalKosong);
            }

            return HasilKirim::dilewati('Belum ada Surat Kematian ber-TTD dokter (opsional) — dilewati.');
        }

        $ihsPasien = $this->sumberData->ihsPasien($dataKunjungan) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDokterPenerang = IhsPetugas::dariKodeUser($rencanaSmpk['kodeDokterPenerang'])
            ?: throw new \DomainException('IHS dokter penanda tangan Surat Kematian (' . $rencanaSmpk['namaDokterPenerang'] . ') kosong — lengkapi IHS user.');
        $waktuMeninggalIso = $rencanaSmpk['waktuMeninggal']->toIso8601String();
        $waktuTtdIso = $rencanaSmpk['waktuTtd']->toIso8601String();
        $ihsIbu = $rencanaSmpk['butuhIhsIbu'] ? $this->ihsIbu($dataKunjungan) : '';

        $observationPerKunci = [];
        foreach ($rencanaSmpk['itemList'] as $kunciItem => $itemSmpk) {
            $observation = [
                'resourceType' => 'Observation',
                'status' => 'final',
                'category' => $itemSmpk['kategori'] ?? self::KATEGORI_SURVEY,
                'code' => ['coding' => [$itemSmpk['kode']]],
                'subject' => ['reference' => "Patient/{$ihsPasien}"],
                'encounter' => ['reference' => "Encounter/{$encounterId}"],
                'performer' => [['reference' => "Practitioner/{$ihsDokterPenerang}"]],
                'effectiveDateTime' => $waktuMeninggalIso,
                'issued' => $waktuTtdIso,
            ] + $itemSmpk['nilai'];
            if (!empty($itemSmpk['fokusIbu']) && $ihsIbu !== '') {
                $observation['focus'] = [['reference' => "Patient/{$ihsIbu}"]];
            }
            $observationPerKunci[$kunciItem] = $observation;
        }

        $idSmpkPerItem = (array) $konteks->satuSehat('smpkIdPerItem', []);
        $sidikSmpkPerItem = (array) $konteks->satuSehat('smpkSidikPerItem', []);
        $hasilObservation = $this->kirimPerItem(array_diff_key($idSmpkPerItem, [self::KUNCI_COMPOSITION => true]), $observationPerKunci,
            fn(array $itemKirim) => (string) ($this->makeRequest('post', '/Observation', $itemKirim)['id'] ?? ''),
            function (array $idObservationSmpkPerKunci, array $sidikObservationSmpkPerKunci) use ($konteks, &$idSmpkPerItem, &$sidikSmpkPerItem) {
                $idSmpkPerItem = $idObservationSmpkPerKunci + $idSmpkPerItem;
                $sidikSmpkPerItem = $sidikObservationSmpkPerKunci + $sidikSmpkPerItem;
                $konteks->simpan(['smpkIdPerItem' => $idSmpkPerItem, 'smpkSidikPerItem' => $sidikSmpkPerItem]);
            },
            array_intersect_key($sidikSmpkPerItem, $observationPerKunci));
        if ($hasilObservation['tanpaIdList'] !== []) {
            throw new \RuntimeException('SATUSEHAT tidak mengembalikan id Observation (' . implode(', ', $hasilObservation['tanpaIdList']) . ').');
        }

        $composition = $this->bangunComposition($rencanaSmpk, $idSmpkPerItem, $ihsPasien, $encounterId, $ihsDokterPenerang, $waktuTtdIso);
        $hasilComposition = $this->kirimPerItem(array_intersect_key($idSmpkPerItem, [self::KUNCI_COMPOSITION => true]), [self::KUNCI_COMPOSITION => $composition],
            fn(array $itemKirim) => (string) ($this->makeRequest('post', '/Composition', $itemKirim)['id'] ?? ''),
            function (array $idCompositionSmpkPerKunci, array $sidikCompositionSmpkPerKunci) use ($konteks, &$idSmpkPerItem, &$sidikSmpkPerItem) {
                $idSmpkPerItem = $idCompositionSmpkPerKunci + $idSmpkPerItem;
                $sidikSmpkPerItem = $sidikCompositionSmpkPerKunci + $sidikSmpkPerItem;
                $konteks->simpan(['smpkIdPerItem' => $idSmpkPerItem, 'smpkSidikPerItem' => $sidikSmpkPerItem]);
            },
            array_intersect_key($sidikSmpkPerItem, [self::KUNCI_COMPOSITION => true]));
        if ($hasilComposition['tanpaIdList'] !== []) {
            throw new \RuntimeException('SATUSEHAT tidak mengembalikan id Composition SMPK.');
        }

        $pesanCatatan = $rencanaSmpk['takTerkirimList'] === [] ? '' : ' Tidak dikirim: ' . implode('; ', $rencanaSmpk['takTerkirimList']) . '.';
        if ($rencanaSmpk['butuhIhsIbu'] && $ihsIbu === '') {
            $pesanCatatan .= ' Data ibu dikirim tanpa rujukan ke pasien ibu (IHS ibu tidak ditemukan dari NIK ibu).';
        }
        $jumlahBerubah = $hasilObservation['jumlahBaru'] + $hasilObservation['jumlahDiperbarui'] + $hasilComposition['jumlahBaru'] + $hasilComposition['jumlahDiperbarui'];
        if ($jumlahBerubah === 0) {
            return HasilKirim::sudahTerkirim('SMPK sudah terkirim.' . $pesanCatatan);
        }

        return HasilKirim::sukses('SMPK terkirim (' . $this->ringkasPerItem($hasilObservation, 'Observation')
            . ($hasilComposition['jumlahBaru'] ? ', Composition baru' : ($hasilComposition['jumlahDiperbarui'] ? ', Composition diperbarui' : '')) . ').' . $pesanCatatan);
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada Surat Kematian ber-TTD dokter (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $rencanaSmpk = $this->rencanaSmpk($konteks->dataKunjungan);
        if ($rencanaSmpk === null) {
            return [];
        }
        $idSmpkPerItem = (array) $konteks->satuSehat('smpkIdPerItem', []);
        $pratinjauSmpkList = [];
        foreach ($rencanaSmpk['itemList'] as $kunciItem => $itemSmpk) {
            $pratinjauSmpkList[] = ['label' => $itemSmpk['label'], 'nilai' => $itemSmpk['tampil'],
                'ket' => $itemSmpk['kode']['code'] . (isset($idSmpkPerItem[$kunciItem]) ? ' — terkirim' : '')];
        }
        $pratinjauSmpkList[] = ['label' => 'Composition', 'nilai' => 'Sertifikat Medis Penyebab Kematian No. ' . $rencanaSmpk['nomorSurat'],
            'ket' => '64297-5' . (isset($idSmpkPerItem[self::KUNCI_COMPOSITION]) ? ' — terkirim' : '')];
        foreach ($rencanaSmpk['takTerkirimList'] as $alasanTakTerkirim) {
            $pratinjauSmpkList[] = ['label' => 'Tidak dikirim', 'nilai' => $alasanTakTerkirim];
        }

        return $pratinjauSmpkList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $idSmpkPerItem = (array) $konteks->satuSehat('smpkIdPerItem', []);
        $rencanaSmpk = $this->rencanaSmpk($konteks->dataKunjungan);
        $compositionTerkirim = isset($idSmpkPerItem[self::KUNCI_COMPOSITION]);
        $jumlahTarget = $rencanaSmpk === null ? 0 : count($rencanaSmpk['itemList']);
        $jumlahTerkirim = $rencanaSmpk === null ? count($idSmpkPerItem) - (int) $compositionTerkirim : count(array_intersect_key($idSmpkPerItem, $rencanaSmpk['itemList']));
        $tuntas = $compositionTerkirim && $jumlahTerkirim >= $jumlahTarget;

        return new KeadaanKartu(
            terkirim: $tuntas,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $tuntas ? 'Terkirim' : 'Kirim',
            catatanList: match (true) {
                $rencanaSmpk === null && $this->alasanTanggalMeninggalKosong($konteks->dataKunjungan) !== ''
                    => [KeadaanKartu::catatan($this->alasanTanggalMeninggalKosong($konteks->dataKunjungan), 'peringatan')],
                $idSmpkPerItem === [] => [],
                $rencanaSmpk === null => [KeadaanKartu::catatan('SMPK pernah terkirim', 'sukses'),
                    KeadaanKartu::catatan('Surat Kematian dibuka kuncinya — TTD ulang untuk mengirim koreksi.', 'peringatan')],
                default => [KeadaanKartu::catatan("{$jumlahTerkirim}/{$jumlahTarget} Observation" . ($compositionTerkirim ? ' + Composition' : '') . ' terkirim', 'sukses')],
            },
        );
    }

    // ───────────────────────────────────────── payload ─────────────────────────────────────────

    private function bangunComposition(array $rencanaSmpk, array $idSmpkPerItem, string $ihsPasien, string $encounterId, string $ihsDokterPenerang, string $waktuTtdIso): array
    {
        $organizationId = (string) config('satusehat.organization_id');
        $sectionList = [];
        foreach (self::SECTION_COMPOSITION as $kunciSection => $definisiSection) {
            $entryList = [];
            foreach ($rencanaSmpk['itemList'] as $kunciItem => $itemSmpk) {
                if ($itemSmpk['section'] === $kunciSection && !empty($idSmpkPerItem[$kunciItem])) {
                    $entryList[] = ['reference' => 'Observation/' . $idSmpkPerItem[$kunciItem]];
                }
            }
            if ($kunciSection === 'informasi') {
                $entryList[] = ['reference' => '#tempat-meninggal'];
            }
            if ($entryList !== []) {
                $sectionList[] = ['title' => $definisiSection['title'],
                    'code' => ['coding' => [['system' => $definisiSection['system'], 'code' => $definisiSection['code'], 'display' => $definisiSection['display']]]],
                    'entry' => $entryList];
            }
        }

        return [
            'resourceType' => 'Composition',
            'contained' => [[
                'resourceType' => 'Location',
                'id' => 'tempat-meninggal',
                'name' => $rencanaSmpk['tempatMeninggal'],
                'type' => [['coding' => [['system' => 'http://terminology.kemkes.go.id/CodeSystem/location-type', 'code' => 'LT000002', 'display' => 'Tempat Meninggal Faskes']]]],
                'managingOrganization' => ['reference' => "Organization/{$organizationId}"],
            ]],
            'identifier' => ['system' => "http://sys-ids.kemkes.go.id/composition/{$organizationId}", 'value' => $rencanaSmpk['nomorSurat']],
            'status' => 'final',
            'type' => ['coding' => [['system' => self::LOINC, 'code' => '64297-5', 'display' => 'Death certificate']]],
            'subject' => ['reference' => "Patient/{$ihsPasien}"],
            'encounter' => ['reference' => "Encounter/{$encounterId}"],
            'date' => $waktuTtdIso,
            'author' => [['reference' => "Practitioner/{$ihsDokterPenerang}"]],
            'title' => 'Sertifikat Medis Penyebab Kematian',
            'attester' => [['mode' => 'official', 'party' => ['reference' => "Organization/{$organizationId}"]]],
            'custodian' => ['reference' => "Organization/{$organizationId}"],
            'section' => $sectionList,
        ];
    }

    /** IHS ibu untuk Observation.focus kematian bayi: NIK ibu (Master Pasien bayi) → pasien ibu ber-IHS. */
    private function ihsIbu(array $dataKunjungan): string
    {
        $dataBayi = (array) (json_decode((string) DB::table('rsmst_pasiens')->where('reg_no', $dataKunjungan['regNo'] ?? '')->value('meta_data_pasien_json'), true)['pasien']['bayi'] ?? []);
        $nikIbu = trim((string) ($dataBayi['nikIbu'] ?? ''));
        if (!preg_match('/^\d{16}$/', $nikIbu)) {
            return '';
        }

        return (string) DB::table('rsmst_pasiens')->whereRaw('TRIM(nik_bpjs) = ?', [$nikIbu])->where('reg_no', '<>', $dataKunjungan['regNo'] ?? '')
            ->whereNotNull('patient_uuid')->orderByDesc('reg_date')->value('patient_uuid');
    }

    // ───────────────────────────────────────── data EMR ─────────────────────────────────────────

    /**
     * @return array{nomorSurat: string, waktuMeninggal: Carbon, waktuTtd: Carbon, tempatMeninggal: string, kodeDokterPenerang: string,
     *               namaDokterPenerang: string, butuhIhsIbu: bool, itemList: array<string, array>, takTerkirimList: string[]}|null
     */
    private function rencanaSmpk(array $dataKunjungan): ?array
    {
        $surat = $this->suratKematian($dataKunjungan);
        if (empty($surat['isFinal']) || trim((string) ($surat['tanggalMeninggal'] ?? '')) === '') {
            return null;
        }
        $waktuMeninggal = $this->sumberData->tanggal(trim((string) $surat['tanggalMeninggal']), 'Waktu meninggal (Surat Kematian)');
        $waktuTtd = trim((string) ($surat['dokterPenerangDate'] ?? '')) !== ''
            ? $this->sumberData->tanggal(trim((string) $surat['dokterPenerangDate']), 'Waktu TTD Surat Kematian') : $waktuMeninggal;

        $itemList = [];
        $takTerkirimList = [];
        $kodeKemkes = fn(string $kode, string $display) => ['system' => self::KEMKES, 'code' => $kode, 'display' => $display];
        $jawabanYaTidak = function (string $kunciJawaban): ?array {
            $jawaban = SmpkOptions::YA_TIDAK[$kunciJawaban] ?? null;

            return $jawaban === null ? null : ['valueCodeableConcept' => ['coding' => [['system' => self::SNOMED, 'code' => $jawaban['code'], 'display' => $jawaban['display']]]]];
        };
        $tambah = function (string $kunciItem, string $section, string $label, array $kode, array $nilai, string $tampil, array $tambahan = []) use (&$itemList) {
            $itemList[$kunciItem] = ['section' => $section, 'label' => $label, 'kode' => $kode, 'nilai' => $nilai, 'tampil' => $tampil] + $tambahan;
        };
        $tambahYaTidak = function (string $kunciItem, string $section, string $label, array $kode, string $kunciForm, array $tambahan = []) use ($surat, $jawabanYaTidak, $tambah) {
            $nilai = $jawabanYaTidak((string) ($surat[$kunciForm] ?? ''));
            if ($nilai !== null) {
                $tambah($kunciItem, $section, $label, $kode, $nilai, SmpkOptions::YA_TIDAK[$surat[$kunciForm]]['label'], $tambahan);
            }
        };

        // ── Informasi kematian ──
        $tanggalLahir = DB::table('rsmst_pasiens')->where('reg_no', $dataKunjungan['regNo'] ?? '')->value('birth_date');
        if (!empty($tanggalLahir)) {
            $usiaTahun = round(Carbon::parse($tanggalLahir)->startOfDay()->diffInDays($waktuMeninggal->copy()->startOfDay(), true) / 365.25, 2);
            $tambah('usia-meninggal', 'informasi', 'Usia saat meninggal', ['system' => self::LOINC, 'code' => '39016-1', 'display' => 'Age at Death'],
                ['valueQuantity' => ['value' => $usiaTahun, 'unit' => 'years', 'system' => self::UCUM, 'code' => 'a']], "{$usiaTahun} tahun");
        } else {
            $takTerkirimList[] = 'Usia saat meninggal (tanggal lahir pasien kosong)';
        }
        $tambah('waktu-meninggal', 'informasi', 'Waktu meninggal', ['system' => self::LOINC, 'code' => '81956-5', 'display' => 'Date and time of death [TimeStamp]'],
            ['valueDateTime' => $waktuMeninggal->toIso8601String()], $waktuMeninggal->format('d/m/Y H:i'));
        if (in_array($surat['deadOnArrival'] ?? '', ['ya', 'tidak'], true)) {
            $tambah('dead-on-arrival', 'informasi', 'Meninggal sebelum tiba (DoA)', ['system' => self::SNOMED, 'code' => '63238001', 'display' => 'Dead on arrival at hospital'],
                ['valueBoolean' => $surat['deadOnArrival'] === 'ya'], $surat['deadOnArrival'] === 'ya' ? 'Ya' : 'Tidak');
        } else {
            $takTerkirimList[] = 'Meninggal sebelum tiba (belum diisi — surat lama)';
        }
        $caraKematian = SmpkOptions::CARA_KEMATIAN[$surat['caraKematian'] ?? ''] ?? null;
        if ($caraKematian !== null) {
            $catatanCara = trim((string) ($surat['caraKematianLainnya'] ?? ''));
            $tambah('cara-kematian', 'informasi', 'Cara kematian', ['system' => self::LOINC, 'code' => '69449-7', 'display' => 'Manner of death'],
                ['valueCodeableConcept' => ['coding' => [['system' => $caraKematian['system'], 'code' => $caraKematian['code'], 'display' => $caraKematian['display']]]]]
                    + ($surat['caraKematian'] === 'lainnya' && $catatanCara !== '' ? ['note' => [['text' => $catatanCara]]] : []),
                $caraKematian['label'] . ($surat['caraKematian'] === 'lainnya' && $catatanCara !== '' ? " ({$catatanCara})" : ''));
        } else {
            $takTerkirimList[] = 'Cara kematian (belum diisi — surat lama)';
        }

        // ── Penyebab eksternal ──
        if (!in_array($surat['caraKematian'] ?? '', SmpkOptions::CARA_KEMATIAN_TANPA_PENYEBAB_EKSTERNAL, true)) {
            if (trim((string) ($surat['tanggalKejadianEksternal'] ?? '')) !== '') {
                $waktuKejadian = $this->sumberData->tanggal(trim((string) $surat['tanggalKejadianEksternal']), 'Tanggal kejadian penyebab eksternal');
                $tambah('eksternal-tanggal', 'eksternal', 'Tanggal kejadian', $kodeKemkes('TK000253', 'Tanggal kejadian penyebab eksternal'),
                    ['valueDateTime' => $waktuKejadian->toIso8601String()], $waktuKejadian->format('d/m/Y H:i'));
            }
            if (trim((string) ($surat['deskripsiPenyebabEksternal'] ?? '')) !== '') {
                $tambah('eksternal-deskripsi', 'eksternal', 'Deskripsi penyebab eksternal', $kodeKemkes('TK000254', 'Deskripsi penyebab eksternal/jenis racun'),
                    ['valueString' => trim((string) $surat['deskripsiPenyebabEksternal'])], trim((string) $surat['deskripsiPenyebabEksternal']));
            }
            $tempatKejadian = SmpkOptions::TEMPAT_KEJADIAN[$surat['tempatKejadianEksternal'] ?? ''] ?? null;
            if ($tempatKejadian !== null) {
                $catatanTempat = trim((string) ($surat['tempatKejadianEksternalLainnya'] ?? ''));
                $tambah('eksternal-tempat', 'eksternal', 'Tempat kejadian', $kodeKemkes('TK000255', 'Tempat kejadian penyebab eksternal'),
                    ['valueCodeableConcept' => ['coding' => [['system' => self::SNOMED, 'code' => $tempatKejadian['code'], 'display' => $tempatKejadian['display']]]]]
                        + ($surat['tempatKejadianEksternal'] === 'lainnya' && $catatanTempat !== '' ? ['note' => [['text' => $catatanTempat]]] : []),
                    $tempatKejadian['label'] . ($catatanTempat !== '' && $surat['tempatKejadianEksternal'] === 'lainnya' ? " ({$catatanTempat})" : ''));
            }
        }

        // ── Kematian perempuan ──
        $tambahYaTidak('perempuan-hamil-setahun', 'perempuan', 'Hamil 1 tahun terakhir', $kodeKemkes('TK000263', 'Riwayat hamil 1 tahun terakhir'), 'riwayatHamilSetahun');
        $kondisiPerempuan = SmpkOptions::KONDISI_PEREMPUAN[$surat['kondisiSaatMeninggal'] ?? ''] ?? null;
        if ($kondisiPerempuan !== null) {
            $tambah('perempuan-kondisi', 'perempuan', 'Kondisi saat meninggal', $kodeKemkes('TK000264', 'Kondisi saat meninggal (jika pernah hamil)'),
                ['valueCodeableConcept' => ['coding' => [['system' => $kondisiPerempuan['system'], 'code' => $kondisiPerempuan['code'], 'display' => $kondisiPerempuan['display']]]]],
                $kondisiPerempuan['label']);
        }
        $tambahYaTidak('perempuan-kehamilan-berkontribusi', 'perempuan', 'Kehamilan berkontribusi', $kodeKemkes('TK000266', 'Kehamilan berkontribusi pada kematian'), 'kehamilanBerkontribusi');

        // ── Kematian janin/bayi ──
        $tambahYaTidak('bayi-kembar', 'bayi', 'Kehamilan kembar', ['system' => self::LOINC, 'code' => '45371-2', 'display' => 'Multiple pregnancy'], 'kehamilanKembar', ['fokusIbu' => true]);
        $tambahYaTidak('bayi-lahir-mati', 'bayi', 'Lahir mati', ['system' => self::SNOMED, 'code' => '237364002', 'display' => 'Stillbirth'], 'lahirMati');
        foreach ([['bayi-lama-hidup', 'lamaHidupJam', 'Lama bertahan hidup', $kodeKemkes('TK000256', 'Lama bertahan hidup jika <24 jam'), 'hour', 'h', 'jam', false, null],
            ['bayi-berat-lahir', 'beratLahirGram', 'Berat lahir', ['system' => self::LOINC, 'code' => '8339-4', 'display' => 'Birth weight Measured'], 'gram', 'g', 'g', false, self::KATEGORI_VITAL],
            ['bayi-usia-kehamilan', 'usiaKehamilanMinggu', 'Usia kehamilan', ['system' => self::LOINC, 'code' => '18185-9', 'display' => 'Gestational age'], 'week', 'wk', 'minggu', true, null],
            ['bayi-usia-ibu', 'usiaIbuTahun', 'Usia ibu', ['system' => self::LOINC, 'code' => '30525-0', 'display' => 'Age'], 'year', 'a', 'tahun', true, null]]
            as [$kunciItem, $kunciForm, $label, $kode, $unit, $kodeUnit, $labelUnit, $fokusIbu, $kategori]) {
            $teksAngka = str_replace(',', '.', trim((string) ($surat[$kunciForm] ?? '')));
            if (is_numeric($teksAngka)) {
                $tambah($kunciItem, 'bayi', $label, $kode, ['valueQuantity' => ['value' => (float) $teksAngka + 0, 'unit' => $unit, 'system' => self::UCUM, 'code' => $kodeUnit]],
                    "{$teksAngka} {$labelUnit}", array_filter(['fokusIbu' => $fokusIbu, 'kategori' => $kategori]));
            }
        }
        $kunciKondisiIbu = (string) ($surat['kondisiIbu'] ?? '');
        if ($kunciKondisiIbu === 'M6' && trim((string) ($surat['kondisiIbuLainnya'] ?? '')) !== '') {
            $tambah('bayi-kondisi-ibu', 'bayi', 'Kondisi ibu', $kodeKemkes('TK000257', 'Kondisi ibu mempengaruhi janin/neonatal'),
                ['valueString' => trim((string) $surat['kondisiIbuLainnya'])], 'M6 — ' . trim((string) $surat['kondisiIbuLainnya']), ['fokusIbu' => true]);
        } elseif (isset(SmpkOptions::KONDISI_IBU[$kunciKondisiIbu]) && $kunciKondisiIbu !== 'M6') {
            $tambah('bayi-kondisi-ibu', 'bayi', 'Kondisi ibu', $kodeKemkes('TK000257', 'Kondisi ibu mempengaruhi janin/neonatal'),
                ['valueCodeableConcept' => ['coding' => [['system' => SmpkOptions::systemKondisiIbu(), 'code' => $kunciKondisiIbu, 'display' => SmpkOptions::KONDISI_IBU[$kunciKondisiIbu]['display']]]]],
                SmpkOptions::KONDISI_IBU[$kunciKondisiIbu]['label'], ['fokusIbu' => true]);
        }

        // ── Penyebab kematian a–d + kondisi lain ──
        foreach (['a' => 'sebabKematian', 'b' => 'penyebabB', 'c' => 'penyebabC', 'd' => 'penyebabD'] as $kunciBaris => $kunciForm) {
            $teksPenyebab = trim((string) ($surat[$kunciForm] ?? ''));
            if ($teksPenyebab === '') {
                continue;
            }
            $barisPenyebab = SmpkOptions::BARIS_PENYEBAB[$kunciBaris];
            $tambah("penyebab-{$kunciBaris}", 'penyebab', $barisPenyebab['label'], ['system' => self::LOINC, 'code' => '79378-6', 'display' => 'Cause of death'],
                ['valueString' => $teksPenyebab, 'component' => [
                    ['code' => ['coding' => [['system' => self::KEMKES, 'code' => 'line-number', 'display' => 'Line Number']]], 'valueInteger' => $barisPenyebab['nomorBaris']],
                    $this->komponenInterval($surat, $kunciBaris, ['system' => $barisPenyebab['system'], 'code' => $barisPenyebab['code'], 'display' => $barisPenyebab['display']]),
                ]],
                $teksPenyebab . (($teksInterval = SmpkOptions::teksInterval($surat, $kunciBaris)) !== '' ? " — {$teksInterval}" : ''), ['kategori' => self::KATEGORI_EXAM]);
        }
        $kondisiLain = trim((string) ($surat['kondisiLain'] ?? ''));
        if ($kondisiLain !== '') {
            $tambah('kondisi-lain', 'penyebab', 'Kondisi lain yang berkontribusi', ['system' => self::LOINC, 'code' => '69441-4', 'display' => 'Other significant causes or conditions of death'],
                ['valueString' => $kondisiLain, 'component' => [$this->komponenInterval($surat, 'lain', ['system' => self::LOINC, 'code' => '69440-6', 'display' => 'Disease onset to death interval'])]],
                $kondisiLain . (($teksInterval = SmpkOptions::teksInterval($surat, 'lain')) !== '' ? " — {$teksInterval}" : ''), ['kategori' => self::KATEGORI_EXAM]);
        }

        // ── Data medis lainnya ──
        $tambahYaTidak('operasi-empat-minggu', 'lainnya', 'Operasi 4 minggu sebelum kematian', $kodeKemkes('TK000267', 'Operasi 4 minggu sebelum kematian'), 'operasiEmpatMinggu');
        if (($surat['operasiEmpatMinggu'] ?? '') === 'ya') {
            if (trim((string) ($surat['tanggalOperasi'] ?? '')) !== '') {
                try {
                    $tanggalOperasi = Carbon::createFromFormat('!d/m/Y', trim((string) $surat['tanggalOperasi']), config('app.timezone'));
                    $tambah('operasi-tanggal', 'lainnya', 'Tanggal operasi', $kodeKemkes('TK000268', 'Tanggal operasi (sebelum kematian)'),
                        ['valueDateTime' => $tanggalOperasi->toIso8601String()], $tanggalOperasi->format('d/m/Y'));
                } catch (\Throwable) {
                    $takTerkirimList[] = 'Tanggal operasi (format tidak terbaca)';
                }
            }
            if (trim((string) ($surat['alasanOperasi'] ?? '')) !== '') {
                $tambah('operasi-alasan', 'lainnya', 'Alasan operasi', $kodeKemkes('TK000269', 'Alasan operasi (sebelum kematian)'),
                    ['valueString' => trim((string) $surat['alasanOperasi'])], trim((string) $surat['alasanOperasi']));
            }
        }
        $komponenDasarList = [];
        $dasarTerpilihList = [];
        foreach (SmpkOptions::DASAR_DIAGNOSIS as $kunciDasar => $dasarDiagnosis) {
            $dipilih = !empty($surat['dasarDiagnosis' . ucfirst($kunciDasar)]);
            $komponenDasarList[] = ['code' => ['coding' => [['system' => $dasarDiagnosis['system'], 'code' => $dasarDiagnosis['code'], 'display' => $dasarDiagnosis['display']]]], 'valueBoolean' => $dipilih];
            if ($dipilih) {
                $dasarTerpilihList[] = $dasarDiagnosis['label'];
            }
        }
        $dasarLainnya = trim((string) ($surat['dasarDiagnosisLainnya'] ?? ''));
        if ($dasarLainnya !== '') {
            $komponenDasarList[] = ['code' => ['coding' => [['system' => self::SNOMED, 'code' => '74964007', 'display' => 'Other']]], 'valueString' => $dasarLainnya];
            $dasarTerpilihList[] = $dasarLainnya;
        }
        if ($dasarTerpilihList !== []) {
            $tambah('dasar-diagnosis', 'lainnya', 'Dasar diagnosis', $kodeKemkes('TK000635', 'Dasar diagnosis penyebab kematian'),
                ['component' => $komponenDasarList], implode(', ', $dasarTerpilihList));
        }
        $tambahYaTidak('hasil-autopsi-dipakai', 'lainnya', 'Hasil autopsi digunakan', $kodeKemkes('TK000270', 'Hasil autopsi digunakan untuk SMPK'), 'hasilAutopsiDipakai');

        $butuhIhsIbu = collect($itemList)->contains(fn(array $itemSmpk) => !empty($itemSmpk['fokusIbu']));

        return ['nomorSurat' => (string) ($surat['nomorSurat'] ?? ''), 'waktuMeninggal' => $waktuMeninggal, 'waktuTtd' => $waktuTtd,
            'tempatMeninggal' => trim((string) ($surat['tempatMeninggal'] ?? '')) ?: $this->tempatMeninggalBawaan(),
            'kodeDokterPenerang' => trim((string) ($surat['dokterPenerangCode'] ?? '')), 'namaDokterPenerang' => (string) ($surat['dokterPenerang'] ?? ''),
            'butuhIhsIbu' => $butuhIhsIbu, 'itemList' => $itemList, 'takTerkirimList' => $takTerkirimList];
    }

    /** Komponen selang waktu: angka+satuan → valueQuantity; "tidak diketahui"/kosong → dataAbsentReason asked-unknown. */
    private function komponenInterval(array $surat, string $kunciBaris, array $kodeInterval): array
    {
        $akhiran = ucfirst($kunciBaris);
        $satuan = (string) ($surat["intervalSatuan{$akhiran}"] ?? '');
        $teksAngka = str_replace(',', '.', trim((string) ($surat["intervalNilai{$akhiran}"] ?? '')));
        if (is_numeric($teksAngka) && isset(SmpkOptions::SATUAN_INTERVAL[$satuan]) && $satuan !== 'tidakDiketahui') {
            return ['code' => ['coding' => [$kodeInterval]],
                'valueQuantity' => ['value' => (float) $teksAngka + 0, 'unit' => SmpkOptions::SATUAN_INTERVAL[$satuan]['unit'], 'system' => self::UCUM, 'code' => $satuan]];
        }

        return ['code' => ['coding' => [$kodeInterval]],
            'dataAbsentReason' => ['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/data-absent-reason', 'code' => 'asked-unknown', 'display' => 'Asked But Unknown']]]];
    }
}
