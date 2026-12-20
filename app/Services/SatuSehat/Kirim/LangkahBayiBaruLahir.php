<?php

namespace App\Services\SatuSehat\Kirim;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Pemeriksaan → Observation bayi baru lahir (Playbook INC v2.8 data bayi + Lampiran 3)
// │ Jalur       : UGD & RI (kelas dasar) — kunjungan milik BAYI sendiri (bayi didaftar ulang sbg pasien dgn NIK ibu)
// │ Arah data   : pengkajianAwalBayiUGD[] (entri ber-TTD terakhir): tglLahir (effective), APGAR 5 komponen × menit
// │               1/5/10 (dijumlah), beratBadan (g), tinggiBadan (cm), lingkarKepala, lingkarDada, ttdCode (performer)
// │ Menunjuk ke : Patient bayi (pasien kunjungan ini; IHS lewat identifier nik-ibu, App\Support\IhsPasienSatuSehat)
// │               · Encounter UGD bayi · Practitioner penanda tangan → dokter UGD
// │ Urutan kirim: sesudah Encounter
// │ Simpan key  : satusehat.bayiBaruLahirIdPerItem · bayiBaruLahirSidikPerItem
// │ Catatan     : 2026-12-20. Diuji staging 201: APGAR 9272-6/9274-2/9271-8 valueInteger, BB 8339-4 g + interpretation
// │               SNOMED Lampiran 3 (system clinical-term DITOLAK 10398), PB 89269-5, lingkar kepala 9843-4, lingkar
// │               dada 8279-2. Hanya entri ber-TTD; pemicu = TTD Pengkajian Awal Bayi. Isi berubah → sidik → PUT. OPSIONAL.
// │               IMD, vitamin K, HB0, Neonatus KN, Data Kelahiran: BELUM.
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\HasilKirim;
use App\Support\IhsPetugas;
use Carbon\Carbon;

/** Bayi baru lahir: APGAR, berat & panjang lahir, lingkar kepala & dada — satu Observation per variabel. */
abstract class LangkahBayiBaruLahir extends LangkahKirim
{
    private const KATEGORI_SURVEY = [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/observation-category', 'code' => 'survey', 'display' => 'Survey']]]];

    private const KOMPONEN_APGAR = ['warnaKulit', 'reflek', 'denyutJantung', 'tonus', 'usahaNafas'];

    /** Menit APGAR → kode LOINC. */
    private const APGAR_PER_MENIT = [
        '1' => ['code' => '9272-6', 'display' => '1 minute Apgar Score'],
        '5' => ['code' => '9274-2', 'display' => '5 minute Apgar Score'],
        '10' => ['code' => '9271-8', 'display' => '10 minute Apgar Score'],
    ];

    public function __construct(protected SumberDataKunjungan $sumberData) {}

    /** Akhiran key JSON modul dokumen per jalur: 'UGD' (laporanPersalinanUGD …) / 'RI' (laporanPersalinanRI …). */
    abstract protected function akhiranKeyJson(): string;

    /** IHS dokter kunjungan (UGD: dokter UGD; RI: DPJP) — cadangan performer bila penanda tangan belum ber-IHS. */
    abstract protected function ihsDokterKunjungan(array $dataKunjungan): string;


    public function nama(): string
    {
        return 'bayi-baru-lahir';
    }

    public function judul(): string
    {
        return 'Bayi Baru Lahir';
    }

    public function keterangan(): string
    {
        return 'Data bayi baru lahir (INC): APGAR 1/5/10, berat & panjang lahir, lingkar kepala & dada — dari Pengkajian Awal Bayi di kunjungan bayi, opsional.';
    }

    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['bayiBaruLahirIdPerItem', 'bayiBaruLahirSidikPerItem'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $dataKunjungan = $konteks->dataKunjungan;
        $rencanaBayi = $this->rencanaBayi($dataKunjungan);
        if ($rencanaBayi === null) {
            return HasilKirim::dilewati('Belum ada Pengkajian Awal Bayi ber-TTD dengan tanggal & jam lahir (opsional) — dilewati.');
        }
        if ($rencanaBayi['itemList'] === []) {
            return HasilKirim::dilewati('Pengkajian Awal Bayi belum memuat APGAR / antropometri yang bisa dikirim: ' . implode('; ', $rencanaBayi['takTerkirimList']) . '.');
        }

        $ihsBayi = $this->sumberData->ihsPasien($dataKunjungan) ?: throw new \DomainException('Patient IHS bayi kosong — cari/daftarkan IHS bayi (NIK Ibu) di Master Pasien.');
        $ihsPerformer = IhsPetugas::dariKodeUser($rencanaBayi['kodePenandaTangan']) ?: $this->ihsDokterKunjungan($dataKunjungan)
            ?: throw new \DomainException('IHS penanda tangan Pengkajian Awal Bayi & dokter kunjungan kosong.');
        $waktuLahirIso = $rencanaBayi['waktuLahir']->toIso8601String();

        $itemPerKunci = [];
        foreach ($rencanaBayi['itemList'] as $kunciItem => $itemBayi) {
            $itemPerKunci[$kunciItem] = [
                'resourceType' => 'Observation',
                'status' => 'final',
                'category' => self::KATEGORI_SURVEY,
                'code' => ['coding' => [$itemBayi['kode']]],
                'subject' => ['reference' => "Patient/{$ihsBayi}"],
                'encounter' => ['reference' => "Encounter/{$encounterId}"],
                'performer' => [['reference' => "Practitioner/{$ihsPerformer}"]],
                'effectiveDateTime' => $waktuLahirIso,
                'issued' => $waktuLahirIso,
            ] + $itemBayi['nilai'];
        }

        $hasilPerItem = $this->kirimPerItem((array) $konteks->satuSehat('bayiBaruLahirIdPerItem', []), $itemPerKunci,
            fn(array $itemKirim) => (string) ($this->makeRequest('post', '/Observation', $itemKirim)['id'] ?? ''),
            fn(array $idPerItem, array $sidikPerItem) => $konteks->simpan(['bayiBaruLahirIdPerItem' => $idPerItem, 'bayiBaruLahirSidikPerItem' => $sidikPerItem]),
            (array) $konteks->satuSehat('bayiBaruLahirSidikPerItem', []));

        if ($hasilPerItem['tanpaIdList'] !== []) {
            throw new \RuntimeException('SATUSEHAT tidak mengembalikan id (' . implode(', ', $hasilPerItem['tanpaIdList']) . ').');
        }
        $pesanTakTerkirim = $rencanaBayi['takTerkirimList'] === [] ? '' : ' Belum terkirim: ' . implode('; ', $rencanaBayi['takTerkirimList']) . '.';
        if ($hasilPerItem['jumlahBaru'] + $hasilPerItem['jumlahDiperbarui'] === 0) {
            return HasilKirim::sudahTerkirim('Data bayi baru lahir sudah terkirim.' . $pesanTakTerkirim);
        }

        return HasilKirim::sukses('Data bayi baru lahir terkirim (' . $this->ringkasPerItem($hasilPerItem, 'Observation') . ').' . $pesanTakTerkirim);
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada Pengkajian Awal Bayi ber-TTD dengan tanggal & jam lahir (opsional; diisi di kunjungan bayi).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $rencanaBayi = $this->rencanaBayi($konteks->dataKunjungan);
        if ($rencanaBayi === null) {
            return [];
        }
        $idPerItem = (array) $konteks->satuSehat('bayiBaruLahirIdPerItem', []);
        $pratinjauBayiList = [['label' => 'Lahir', 'nilai' => $rencanaBayi['waktuLahir']->format('d/m/Y H:i')]];
        foreach ($rencanaBayi['itemList'] as $kunciItem => $itemBayi) {
            $pratinjauBayiList[] = ['label' => $itemBayi['label'], 'nilai' => $itemBayi['tampil'],
                'ket' => $itemBayi['kode']['code'] . (isset($idPerItem[$kunciItem]) ? ' — terkirim' : '')];
        }
        foreach ($rencanaBayi['takTerkirimList'] as $alasanTakTerkirim) {
            $pratinjauBayiList[] = ['label' => 'Tidak dikirim', 'nilai' => $alasanTakTerkirim];
        }

        return $pratinjauBayiList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $idPerItem = (array) $konteks->satuSehat('bayiBaruLahirIdPerItem', []);
        $rencanaBayi = $this->rencanaBayi($konteks->dataKunjungan);
        $jumlahTarget = $rencanaBayi === null ? 0 : count($rencanaBayi['itemList']);
        $jumlahTerkirim = $rencanaBayi === null ? count($idPerItem) : count(array_intersect_key($idPerItem, $rencanaBayi['itemList']));
        $tuntas = $jumlahTerkirim > 0 && $jumlahTerkirim >= $jumlahTarget;

        return new KeadaanKartu(
            terkirim: $tuntas,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $tuntas ? 'Terkirim' : 'Kirim',
            catatanList: match (true) {
                $jumlahTerkirim === 0 => [],
                $rencanaBayi === null => [KeadaanKartu::catatan("{$jumlahTerkirim} terkirim", 'sukses'),
                    KeadaanKartu::catatan('Pengkajian Awal Bayi tidak ber-TTD lagi — isi terkirim tidak berubah.', 'peringatan')],
                default => [KeadaanKartu::catatan("{$jumlahTerkirim}/{$jumlahTarget} terkirim", 'sukses')],
            },
        );
    }

    // ───────────────────────────────────────── data EMR ─────────────────────────────────────────

    /**
     * @return array{waktuLahir: Carbon, kodePenandaTangan: string, itemList: array<string, array>, takTerkirimList: string[]}|null
     */
    private function rencanaBayi(array $dataKunjungan): ?array
    {
        $pengkajianBayi = null;
        foreach (array_reverse(array_values(array_filter((array) ($dataKunjungan['pengkajianAwalBayi' . $this->akhiranKeyJson()] ?? []), 'is_array'))) as $entriPengkajian) {
            // Hanya entri ber-TTD (final) dengan jam lahir — draft bisa masih berubah.
            if (trim((string) ($entriPengkajian['ttd'] ?? '')) !== '' && trim((string) ($entriPengkajian['tglLahir'] ?? '')) !== '') {
                $pengkajianBayi = $entriPengkajian;
                break;
            }
        }
        if ($pengkajianBayi === null) {
            return null;
        }
        $waktuLahir = $this->sumberData->tanggal(trim((string) $pengkajianBayi['tglLahir']), 'Tanggal & jam lahir (Pengkajian Awal Bayi)');

        $itemList = [];
        $takTerkirimList = [];
        foreach (self::APGAR_PER_MENIT as $menit => $kodeApgar) {
            $nilaiKomponenList = array_map(fn($komponen) => trim((string) ($pengkajianBayi[$komponen . $menit] ?? '')), self::KOMPONEN_APGAR);
            $komponenTerisiList = array_filter($nilaiKomponenList, fn($nilai) => in_array($nilai, ['0', '1', '2'], true));
            if (count($komponenTerisiList) === count(self::KOMPONEN_APGAR)) {
                $skorApgar = array_sum(array_map('intval', $nilaiKomponenList));
                $itemList["apgar-{$menit}"] = ['label' => "APGAR menit {$menit}", 'kode' => ['system' => 'http://loinc.org'] + $kodeApgar,
                    'nilai' => ['valueInteger' => $skorApgar], 'tampil' => (string) $skorApgar];
            } elseif ($komponenTerisiList !== []) {
                $takTerkirimList[] = "APGAR menit {$menit} (baru " . count($komponenTerisiList) . ' dari 5 komponen)';
            } elseif ($menit !== '10') {
                $takTerkirimList[] = "APGAR menit {$menit} (belum diisi)";
            }
        }

        $beratLahirGram = $this->angka($pengkajianBayi['beratBadan'] ?? '');
        if ($beratLahirGram !== null && $beratLahirGram >= 200 && $beratLahirGram <= 7000) {
            [$kodeInterpretasi, $displayInterpretasi, $labelInterpretasi] = $this->interpretasiBeratLahir($beratLahirGram);
            $itemList['berat-lahir'] = ['label' => 'Berat lahir', 'kode' => ['system' => 'http://loinc.org', 'code' => '8339-4', 'display' => 'Body weight Measured --at birth'],
                'nilai' => ['valueQuantity' => ['value' => $beratLahirGram, 'unit' => 'g', 'system' => 'http://unitsofmeasure.org', 'code' => 'g'],
                    'interpretation' => [['coding' => [['system' => 'http://snomed.info/sct', 'code' => $kodeInterpretasi, 'display' => $displayInterpretasi]], 'text' => $labelInterpretasi]]],
                'tampil' => "{$beratLahirGram} g ({$labelInterpretasi})"];
        } else {
            $takTerkirimList[] = 'Berat lahir (' . ($beratLahirGram === null ? 'belum diisi' : "tidak wajar: {$beratLahirGram} g") . ')';
        }

        foreach ([['panjang-lahir', 'tinggiBadan', 'Panjang lahir', '89269-5', 'Body height Measured --at birth', 20, 70],
            ['lingkar-kepala', 'lingkarKepala', 'Lingkar kepala', '9843-4', 'Head Occipital-frontal circumference', 15, 50],
            ['lingkar-dada', 'lingkarDada', 'Lingkar dada', '8279-2', 'Chest Circumference at Nipple line', 15, 50]] as [$kunciItem, $kunciEmr, $label, $kodeLoinc, $displayLoinc, $batasBawah, $batasAtas]) {
            $ukuranCm = $this->angka($pengkajianBayi[$kunciEmr] ?? '');
            if ($ukuranCm !== null && $ukuranCm >= $batasBawah && $ukuranCm <= $batasAtas) {
                $itemList[$kunciItem] = ['label' => $label, 'kode' => ['system' => 'http://loinc.org', 'code' => $kodeLoinc, 'display' => $displayLoinc],
                    'nilai' => ['valueQuantity' => ['value' => $ukuranCm, 'unit' => 'cm', 'system' => 'http://unitsofmeasure.org', 'code' => 'cm']],
                    'tampil' => "{$ukuranCm} cm"];
            } else {
                $takTerkirimList[] = "{$label} (" . ($ukuranCm === null ? 'belum diisi' : "tidak wajar: {$ukuranCm} cm") . ')';
            }
        }

        return ['waktuLahir' => $waktuLahir, 'kodePenandaTangan' => trim((string) ($pengkajianBayi['ttdCode'] ?? '')),
            'itemList' => $itemList, 'takTerkirimList' => $takTerkirimList];
    }

    /** Kategori berat lahir — Lampiran 3 Terminologi INC (system SNOMED; clinical-term ditolak staging). */
    private function interpretasiBeratLahir(float $beratLahirGram): array
    {
        return match (true) {
            $beratLahirGram >= 4000 => ['276613009', 'Heavy birth weight infant', 'Berat lahir lebih (4000 g ke atas)'],
            $beratLahirGram >= 2500 => ['276712009', 'Normal birth weight', 'Berat lahir normal'],
            $beratLahirGram >= 1500 => ['276610007', 'Low birth weight infant', 'BBLR'],
            $beratLahirGram >= 1000 => ['276611006', 'Very low birth weight infant', 'BBLSR'],
            default => ['276612004', 'Extremely low birth weight infant', 'BBLASR'],
        };
    }

    private function angka(mixed $teks): ?float
    {
        $teksAngka = str_replace(',', '.', trim((string) $teks));

        return is_numeric($teksAngka) ? (float) $teksAngka + 0 : null;
    }
}
