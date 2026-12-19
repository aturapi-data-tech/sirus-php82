<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Observation (vital-signs, LOINC tanda vital + antropometri) — Playbook IGD 5e
// │ Jalur       : UGD
// │ Arah data   : dua sumber, peta di C01ObservationTandaVital:
// │               pemeriksaan.tandaVital (sistolik/distolik → panel TD; frekuensiNadi, suhu, frekuensiNafas, spo2)
// │                 + pemeriksaan.nutrisi (bb/tb)            → pemeriksaan awal, waktu = rj_date
// │               observasi.observasiLanjutan.tandaVital[]   → tiap pengukuran ulang, waktu = waktuPemeriksaan entri
// │ Menunjuk ke : Patient · Encounter · Practitioner (performer = dokter UGD)
// │ Urutan kirim: sesudah condition
// │ Simpan key  : lama (tetap ditulis, dibaca langkah lain): satusehat.observationIds (list id pemeriksaan awal) ·
// │               observasiLanjutanIds = [kunci entri => [id, ...]]
// │               baru: observationIdPerKode / observationSidikPerKode (awal, kunci = LOINC) ·
// │               observasiLanjutanIdPerKunci / observasiLanjutanSidikPerKunci (kunci = `{kunci entri}|{LOINC}`)
// │ Dipakai oleh: kartu umum (jalur UGD)
// │ Catatan     : dipindah dari kartu Volt ugd/satu-sehat/⚡kirim-observation (2026-12-20), logika sama: vital tunggal
// │               wajib numerik, BB/TB dilewati bila kosong/"0"/bukan angka, entri observasi lanjutan tanpa jam
// │               DILEWATI & dilaporkan (tidak diisi jam sekarang), kunci entri = jam pemeriksaan (kembar/kosong
// │               diberi akhiran urutan). Tambahan model langkah: peta per item + sidik → nilai berubah = PUT ke id
// │               lama ("Kirim Update"). Data kartu lama tanpa peta: pemeriksaan awal (observationIds terisi) dan
// │               entri lanjutan yang kuncinya sudah ada di observasiLanjutanIds = SUDAH terkirim, tidak dikirim ulang.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ObservationTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Support\Terminologi\C01ObservationTandaVital;

/**
 * Tanda vital UGD — pemeriksaan awal (sekali) + tiap entri Observasi Lanjutan (boleh berulang, pola RI multi-entri).
 * Semua item dikirim lewat SATU peta gabungan (`awal|{LOINC}` / `lanjutan|{kunci entri}|{LOINC}`) supaya pemeriksaan
 * perubahan menghitung keduanya; saat disimpan peta itu dipecah lagi ke key masing-masing.
 */
class ObservationUgd extends LangkahKirim
{
    use ObservationTrait;

    private const AWALAN_AWAL = 'awal|';

    private const AWALAN_LANJUTAN = 'lanjutan|';

    public function __construct(private SumberDataUgd $sumberDataUgd) {}

    public function nama(): string
    {
        return 'observation';
    }

    public function judul(): string
    {
        return 'Observation';
    }

    public function keterangan(): string
    {
        return 'Tanda vital pemeriksaan awal, BB/TB, dan tiap entri Observasi Lanjutan.';
    }

    /** Ber-sidik per item; kirim() hanya membaca sampai titik kirim → kartu bisa menandai "Kirim Update". */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['observationIds', 'observationIdPerKode', 'observationSidikPerKode',
            'observasiLanjutanIds', 'observasiLanjutanIdPerKunci', 'observasiLanjutanSidikPerKunci'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();

        $tandaVitalAwal = $dataKunjunganUgd['pemeriksaan']['tandaVital'] ?? [];
        $nutrisiAwal = $dataKunjunganUgd['pemeriksaan']['nutrisi'] ?? [];
        $entriObservasiLanjutanUgd = $this->entriObservasiLanjutan($dataKunjunganUgd);
        if (empty($tandaVitalAwal) && empty($nutrisiAwal) && $entriObservasiLanjutanUgd === []) {
            return HasilKirim::dilewati('Tidak ada data tanda vital.');
        }

        $petaIdAwal = (array) $konteks->satuSehat('observationIdPerKode', []);
        $petaIdLanjutan = (array) $konteks->satuSehat('observasiLanjutanIdPerKunci', []);
        // Kartu lama: pemeriksaan awal terkirim tanpa peta per kode → anggap sudah, jangan kirim ulang.
        $awalTerkirimKartuLama = $petaIdAwal === [] && !empty($konteks->satuSehat('observationIds'));
        // Kartu lama: entri lanjutan yang kuncinya sudah ada di observasiLanjutanIds tapi tak punya item di peta baru.
        $entriLanjutanKartuLama = $this->entriLanjutanKartuLama((array) $konteks->satuSehat('observasiLanjutanIds', []), $petaIdLanjutan);

        $ihsPasien = $this->sumberDataUgd->ihsPasien($dataKunjunganUgd) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDokter = $this->sumberDataUgd->ihsDokter($dataKunjunganUgd);
        $payloadDasar = ['patientId' => $ihsPasien, 'encounterId' => $encounterId, 'performerId' => $ihsDokter];

        $observationPerKunci = [];
        // 1) Pemeriksaan awal (+ antropometri BB/TB), waktu = rj_date. Kunci = LOINC.
        $observationAwalList = $awalTerkirimKartuLama ? [] : [...$this->observationSetVital($tandaVitalAwal), ...$this->observationAntropometri($nutrisiAwal)];
        if ($observationAwalList !== []) {
            $waktuPemeriksaanAwal = $this->sumberDataUgd->tanggal((string) ($dataKunjunganUgd['rjDate'] ?? ''), 'Tanggal masuk UGD (rj_date)')->toIso8601String();
            foreach ($observationAwalList as $observation) {
                $observationPerKunci[self::AWALAN_AWAL . $this->kodeObservation($observation)]
                    = array_merge($payloadDasar, ['effectiveDate' => $waktuPemeriksaanAwal], $observation);
            }
        }

        // 2) Observasi lanjutan — per entri, waktu = waktuPemeriksaan entri. Tanpa jam → dilewati & dilaporkan.
        $jumlahEntriTanpaJam = 0;
        foreach ($entriObservasiLanjutanUgd as $kunciEntri => $entriObservasiLanjutan) {
            if (isset($entriLanjutanKartuLama[$kunciEntri])) {
                continue;
            }
            $jamPemeriksaan = trim((string) ($entriObservasiLanjutan['waktuPemeriksaan'] ?? ''));
            if ($jamPemeriksaan === '') {
                $jumlahEntriTanpaJam++;
                continue;
            }
            $waktuPemeriksaanLanjutan = $this->sumberDataUgd->tanggal($jamPemeriksaan, 'Jam pemeriksaan Observasi Lanjutan')->toIso8601String();
            foreach ($this->observationSetVital($entriObservasiLanjutan) as $observation) {
                $observationPerKunci[self::AWALAN_LANJUTAN . $kunciEntri . '|' . $this->kodeObservation($observation)]
                    = array_merge($payloadDasar, ['effectiveDate' => $waktuPemeriksaanLanjutan], $observation);
            }
        }

        $pesanTanpaJam = $jumlahEntriTanpaJam > 0
            ? " {$jumlahEntriTanpaJam} entri observasi lanjutan dilewati — jam pemeriksaan kosong, lengkapi di EMR." : '';
        $sudahAdaTerkirim = $awalTerkirimKartuLama || $petaIdAwal !== [] || $petaIdLanjutan !== [] || $entriLanjutanKartuLama !== [];
        if ($observationPerKunci === []) {
            if ($sudahAdaTerkirim && $jumlahEntriTanpaJam === 0) {
                return HasilKirim::sudahTerkirim('Tanda vital & observasi lanjutan sudah pernah dikirim.');
            }
            throw new \DomainException('Tidak ada nilai vital valid untuk dikirim.' . $pesanTanpaJam);
        }

        $petaIdGabungan = $this->gabungPeta($petaIdAwal, $petaIdLanjutan);
        $sidikGabungan = $this->gabungPeta((array) $konteks->satuSehat('observationSidikPerKode', []),
            (array) $konteks->satuSehat('observasiLanjutanSidikPerKunci', []));

        $hasilPerItem = $this->kirimPerItem($petaIdGabungan, $observationPerKunci,
            fn(array $observation) => (string) ($this->createObservation($observation)['id'] ?? ''),
            fn(array $petaIdGabungan, array $sidikPerKunci) => $konteks->simpan(
                $this->pecahPetaUntukDisimpan($petaIdGabungan, $sidikPerKunci, $awalTerkirimKartuLama, $konteks)),
            $sidikGabungan);

        if ($hasilPerItem['jumlahBaru'] + $hasilPerItem['jumlahDiperbarui'] === 0) {
            if ($hasilPerItem['tanpaIdList'] !== []) {
                throw new \RuntimeException('SATUSEHAT tidak mengembalikan id Observation (' . implode(', ', $hasilPerItem['tanpaIdList']) . ').');
            }
            if ($jumlahEntriTanpaJam > 0) {
                throw new \DomainException('Tidak ada nilai vital baru untuk dikirim.' . $pesanTanpaJam);
            }

            return HasilKirim::sudahTerkirim('Semua tanda vital & observasi lanjutan sudah terkirim.');
        }

        $pesanHasilKirimObservationUgd = 'Tanda vital berhasil dikirim (' . $this->ringkasPerItem($hasilPerItem) . ').' . $pesanTanpaJam;

        return $jumlahEntriTanpaJam > 0 ? HasilKirim::peringatan($pesanHasilKirimObservationUgd) : HasilKirim::sukses($pesanHasilKirimObservationUgd);
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada tanda vital, BB/TB, maupun entri Observasi Lanjutan di EMR UGD.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $pemeriksaanUgd = $dataKunjunganUgd['pemeriksaan'] ?? [];
        $pratinjauTandaVitalUgdList = $this->pratinjauSetVital($pemeriksaanUgd['tandaVital'] ?? []);

        // Antropometri BB/TB — sumber & aturan lewati sama dengan kirim().
        foreach (C01ObservationTandaVital::ANTROPOMETRI as $keyAntropometri => $petaAntropometri) {
            $nilaiAntropometri = $pemeriksaanUgd['nutrisi'][$keyAntropometri] ?? null;
            if (empty($nilaiAntropometri) || !is_numeric($nilaiAntropometri)) {
                continue;
            }
            $pratinjauTandaVitalUgdList[] = ['label' => $petaAntropometri['label'], 'nilai' => "{$nilaiAntropometri} {$petaAntropometri['satuanTampil']}",
                'ket' => 'LOINC ' . $petaAntropometri['loinc']];
        }

        // Observasi lanjutan — tiap entri dengan jamnya sendiri.
        $entriLanjutanTerkirim = (array) $konteks->satuSehat('observasiLanjutanIds', []);
        foreach ($this->entriObservasiLanjutan($dataKunjunganUgd) as $kunciEntri => $entriObservasiLanjutan) {
            $awalanLabel = 'Observasi ' . trim((string) ($entriObservasiLanjutan['waktuPemeriksaan'] ?? ''))
                . (isset($entriLanjutanTerkirim[$kunciEntri]) ? ' (terkirim) · ' : ' · ');
            array_push($pratinjauTandaVitalUgdList, ...$this->pratinjauSetVital($entriObservasiLanjutan, $awalanLabel));
        }

        return $pratinjauTandaVitalUgdList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $entriLanjutanTerkirim = (array) $konteks->satuSehat('observasiLanjutanIds', []);
        // Sama dengan kartu lama: id pemeriksaan awal + jumlah ENTRI lanjutan terkirim.
        $jumlahTerkirim = count((array) $konteks->satuSehat('observationIds', [])) + count($entriLanjutanTerkirim);
        $jumlahEntriLanjutanBelum = count(array_diff_key($this->entriObservasiLanjutan($konteks->dataKunjungan), $entriLanjutanTerkirim));
        $jumlahTuntas = $jumlahTerkirim > 0 && $jumlahEntriLanjutanBelum === 0;

        $catatanList = [];
        if ($jumlahTerkirim > 0) {
            $catatanList[] = KeadaanKartu::catatan("{$jumlahTerkirim} terkirim", 'sukses');
            if ($jumlahEntriLanjutanBelum > 0) {
                $catatanList[] = KeadaanKartu::catatan("{$jumlahEntriLanjutanBelum} entri observasi lanjutan belum dikirim.", 'peringatan');
            }
        }

        return new KeadaanKartu(
            terkirim: $jumlahTuntas,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $jumlahTuntas ? 'Terkirim' : 'Kirim',
            catatanList: $catatanList,
        );
    }

    // ───────────────────────────────────────── data EMR ─────────────────────────────────────────

    /**
     * Entri Observasi Lanjutan ber-kunci stabil: jam pemeriksaan (unik per entri di form); jam kembar / kosong
     * diberi akhiran urutan supaya tak saling menimpa. Sama persis dengan kartu lama (kunci observasiLanjutanIds).
     *
     * @return array<string, array>
     */
    private function entriObservasiLanjutan(array $dataKunjunganUgd): array
    {
        $entriPerKunci = [];
        foreach (array_values((array) ($dataKunjunganUgd['observasi']['observasiLanjutan']['tandaVital'] ?? [])) as $urutanEntri => $entriObservasiLanjutan) {
            $kunciEntri = trim((string) ($entriObservasiLanjutan['waktuPemeriksaan'] ?? '')) ?: 'urutan-' . $urutanEntri;
            if (isset($entriPerKunci[$kunciEntri])) {
                $kunciEntri .= '#' . $urutanEntri;
            }
            $entriPerKunci[$kunciEntri] = (array) $entriObservasiLanjutan;
        }

        return $entriPerKunci;
    }

    // ───────────────────────────────────────── payload ─────────────────────────────────────────

    /**
     * Satu set tanda vital (TD panel + nadi/suhu/RR/SpO2) → bagian payload Observation (tanpa subject/encounter/
     * performer/waktu). Key JSON sama untuk pemeriksaan awal & entri observasi lanjutan.
     *
     * @return list<array>
     */
    private function observationSetVital(array $tandaVital): array
    {
        $observationList = [];

        // Tekanan darah (panel) — key JSON EMR: sistolik / distolik.
        $sistolik = $tandaVital['sistolik'] ?? null;
        $distolik = $tandaVital['distolik'] ?? null;
        if (!empty($sistolik) && !empty($distolik)) {
            $tekananDarah = C01ObservationTandaVital::TEKANAN_DARAH;
            $observationList[] = [
                'code' => $tekananDarah['panel'],
                'components' => [
                    ['code' => ['coding' => [$tekananDarah['sistolik']]], 'valueQuantity' => ['value' => (float) $sistolik, 'unit' => $tekananDarah['unit'], 'system' => 'http://unitsofmeasure.org', 'code' => $tekananDarah['unit']]],
                    ['code' => ['coding' => [$tekananDarah['distolik']]], 'valueQuantity' => ['value' => (float) $distolik, 'unit' => $tekananDarah['unit'], 'system' => 'http://unitsofmeasure.org', 'code' => $tekananDarah['unit']]],
                ],
            ];
        }

        // Nadi, Suhu, RR, SpO2 — peta bersama RJ di C01ObservationTandaVital; UGD mewajibkan angka.
        foreach (C01ObservationTandaVital::VITAL_TUNGGAL as $keyTandaVital => $petaTandaVital) {
            $nilaiTandaVital = $tandaVital[$keyTandaVital] ?? null;
            if (empty($nilaiTandaVital) || !is_numeric($nilaiTandaVital)) {
                continue;
            }
            $observationList[] = [
                'code' => ['system' => 'http://loinc.org', 'code' => $petaTandaVital['loinc'], 'display' => $petaTandaVital['display']],
                'valueQuantity' => ['value' => (float) $nilaiTandaVital, 'unit' => $petaTandaVital['unit'], 'system' => 'http://unitsofmeasure.org', 'code' => $petaTandaVital['ucum']],
            ];
        }

        return $observationList;
    }

    /** Antropometri BB/TB (pemeriksaan.nutrisi) — Playbook IGD 5e; empty() sekaligus melewati "0". @return list<array> */
    private function observationAntropometri(array $nutrisi): array
    {
        $observationList = [];
        foreach (C01ObservationTandaVital::ANTROPOMETRI as $keyAntropometri => $petaAntropometri) {
            if (empty($nutrisi[$keyAntropometri]) || !is_numeric($nutrisi[$keyAntropometri])) {
                continue;
            }
            $observationList[] = [
                'code' => ['system' => 'http://loinc.org', 'code' => $petaAntropometri['loinc'], 'display' => $petaAntropometri['display']],
                'valueQuantity' => ['value' => (float) $nutrisi[$keyAntropometri], 'unit' => $petaAntropometri['unit'], 'system' => 'http://unitsofmeasure.org', 'code' => $petaAntropometri['ucum']],
            ];
        }

        return $observationList;
    }

    /** Kode LOINC utama Observation, untuk kunci peta per item. */
    private function kodeObservation(array $observation): string
    {
        return (string) ($observation['code']['code'] ?? ($observation['code']['coding'][0]['code'] ?? ''));
    }

    /** Pemetaan vital → baris pratinjau; dipakai bersama awal & lanjutan supaya labelnya seragam. */
    private function pratinjauSetVital(array $tandaVital, string $awalanLabel = ''): array
    {
        $pratinjauSetVitalList = [];
        $sistolik = $tandaVital['sistolik'] ?? null;
        $distolik = $tandaVital['distolik'] ?? null;
        if (!empty($sistolik) && !empty($distolik)) {
            $pratinjauSetVitalList[] = ['label' => $awalanLabel . 'Tekanan darah', 'nilai' => "{$sistolik}/{$distolik} mm[Hg]", 'ket' => 'LOINC 85354-9'];
        }

        foreach ([
            ['frekuensiNadi', 'Nadi', 'x/menit', '8867-4'],
            ['suhu', 'Suhu', '°C', '8310-5'],
            ['frekuensiNafas', 'Pernapasan', 'x/menit', '9279-1'],
            ['spo2', 'Saturasi O₂', '%', '59408-5'],
        ] as [$keyTandaVital, $labelTandaVital, $satuan, $loinc]) {
            $nilaiTandaVital = $tandaVital[$keyTandaVital] ?? null;
            if (empty($nilaiTandaVital)) {
                continue;
            }
            $pratinjauSetVitalList[] = ['label' => $awalanLabel . $labelTandaVital, 'nilai' => "{$nilaiTandaVital} {$satuan}", 'ket' => 'LOINC ' . $loinc];
        }

        return $pratinjauSetVitalList;
    }

    // ───────────────────────────────────────── peta gabungan ─────────────────────────────────────────

    /**
     * Entri lanjutan yang dikirim kartu lama: kuncinya ada di observasiLanjutanIds tapi tak satu pun itemnya ada di
     * peta per kunci → tak bisa dipastikan nilai mana yang berangkat, jadi tidak disentuh.
     *
     * @return array<string, true>
     */
    private function entriLanjutanKartuLama(array $observasiLanjutanIds, array $petaIdLanjutan): array
    {
        $kunciEntriDiPetaBaru = [];
        foreach (array_keys($petaIdLanjutan) as $kunciItemLanjutan) {
            $kunciEntriDiPetaBaru[substr((string) $kunciItemLanjutan, 0, (int) strrpos((string) $kunciItemLanjutan, '|'))] = true;
        }
        $entriKartuLama = [];
        foreach (array_keys($observasiLanjutanIds) as $kunciEntri) {
            if (!isset($kunciEntriDiPetaBaru[(string) $kunciEntri])) {
                $entriKartuLama[(string) $kunciEntri] = true;
            }
        }

        return $entriKartuLama;
    }

    /** Peta awal (kunci LOINC) + peta lanjutan (`{kunci entri}|{LOINC}`) → satu peta berawalan. */
    private function gabungPeta(array $petaAwal, array $petaLanjutan): array
    {
        $petaGabungan = [];
        foreach ($petaAwal as $kodeLoinc => $nilaiPeta) {
            $petaGabungan[self::AWALAN_AWAL . $kodeLoinc] = $nilaiPeta;
        }
        foreach ($petaLanjutan as $kunciItemLanjutan => $nilaiPeta) {
            $petaGabungan[self::AWALAN_LANJUTAN . $kunciItemLanjutan] = $nilaiPeta;
        }

        return $petaGabungan;
    }

    /**
     * Kebalikan gabungPeta() + key lama yang tetap dibaca langkah lain: observationIds (list id awal) dan
     * observasiLanjutanIds [kunci entri => [id, ...]] (entri kartu lama dipertahankan apa adanya).
     */
    private function pecahPetaUntukDisimpan(array $petaIdGabungan, array $sidikGabungan, bool $awalTerkirimKartuLama, KonteksKirim $konteks): array
    {
        $petaPerBagian = ['idAwal' => [], 'idLanjutan' => [], 'sidikAwal' => [], 'sidikLanjutan' => []];
        foreach (['id' => $petaIdGabungan, 'sidik' => $sidikGabungan] as $jenisPeta => $petaGabungan) {
            foreach ($petaGabungan as $kunciGabungan => $nilaiPeta) {
                $kunciGabungan = (string) $kunciGabungan;
                if (str_starts_with($kunciGabungan, self::AWALAN_AWAL)) {
                    $petaPerBagian[$jenisPeta . 'Awal'][substr($kunciGabungan, strlen(self::AWALAN_AWAL))] = $nilaiPeta;
                } elseif (str_starts_with($kunciGabungan, self::AWALAN_LANJUTAN)) {
                    $petaPerBagian[$jenisPeta . 'Lanjutan'][substr($kunciGabungan, strlen(self::AWALAN_LANJUTAN))] = $nilaiPeta;
                }
            }
        }

        // observasiLanjutanIds: entri kartu lama tetap, entri dari peta baru disusun ulang per kunci entri.
        $observasiLanjutanIds = (array) $konteks->satuSehat('observasiLanjutanIds', []);
        $idPerEntriBaru = [];
        foreach ($petaPerBagian['idLanjutan'] as $kunciItemLanjutan => $idObservation) {
            $idPerEntriBaru[substr((string) $kunciItemLanjutan, 0, (int) strrpos((string) $kunciItemLanjutan, '|'))][] = $idObservation;
        }
        foreach ($idPerEntriBaru as $kunciEntri => $idObservationList) {
            $observasiLanjutanIds[$kunciEntri] = $idObservationList;
        }

        $nilaiPerKey = [
            'observasiLanjutanIds' => $observasiLanjutanIds,
            'observasiLanjutanIdPerKunci' => $petaPerBagian['idLanjutan'],
            'observasiLanjutanSidikPerKunci' => $petaPerBagian['sidikLanjutan'],
        ];
        if (!$awalTerkirimKartuLama) {
            $nilaiPerKey['observationIdPerKode'] = $petaPerBagian['idAwal'];
            $nilaiPerKey['observationSidikPerKode'] = $petaPerBagian['sidikAwal'];
            $nilaiPerKey['observationIds'] = array_values($petaPerBagian['idAwal']);
        }

        return $nilaiPerKey;
    }
}
