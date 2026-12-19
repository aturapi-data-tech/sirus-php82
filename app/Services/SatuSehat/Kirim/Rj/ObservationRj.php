<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Observation (vital-signs, LOINC tanda vital + antropometri)
// │ Jalur       : RJ
// │ Arah data   : pemeriksaan.tandaVital (sistolik/distolik → panel TD; frekuensiNadi, suhu, frekuensiNafas, spo2)
// │               + pemeriksaan.nutrisi (BB/TB) — peta di C01ObservationTandaVital
// │ Menunjuk ke : Patient · Encounter · Practitioner (performer = Perawat Penerima, cadangan dokter poli)
// │ Urutan kirim: sesudah condition
// │ Simpan key  : satusehat.observationIds (list id; sekali kirim, semua-atau-tidak)
// │ Dipakai oleh: kartu umum (modal SATUSEHAT RJ + layar Coding SATUSEHAT mode pratinjau)
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ObservationTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Support\Terminologi\C01ObservationTandaVital;

/**
 * Tanda vital RJ. Sekali terkirim (observationIds terisi) tidak dikirim ulang.
 * Galat di tengah jalan: id yang TERLANJUR terbentuk disimpan dulu, lalu galatnya diteruskan ke MesinKirim —
 * tanpa itu resource-nya jadi yatim dan percobaan berikutnya menumpuk duplikat.
 */
class ObservationRj extends LangkahKirim
{
    use ObservationTrait;

    public function __construct(private SumberDataRj $sumberDataRj) {}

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
        return 'Tanda vital, hasil lab.';
    }

    /** Ber-sidik per item; kirim() hanya membaca sampai titik kirim → kartu bisa menandai "Kirim Update". */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['observationIds', 'observationIdPerKode', 'observationSidikPerKode'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $data = $konteks->dataKunjungan;
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $petaId = (array) $konteks->satuSehat('observationIdPerKode', []);
        if ($petaId === [] && !empty($konteks->satuSehat('observationIds'))) {
            // Dikirim sebelum peta per item ada: tak bisa dipastikan nilai mana yang sudah berangkat.
            return HasilKirim::sudahTerkirim('Tanda vital sudah pernah dikirim.');
        }

        $ihsPasien = $this->sumberDataRj->ihsPasien($data) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsPerawat = $this->sumberDataRj->ihsPerawatAtauDokter($data);
        $waktuPemeriksaan = $this->sumberDataRj->tanggal((string) ($data['rjDate'] ?? ''), 'Tanggal kunjungan')->toIso8601String();

        // Tanda vital RJ bersarang di pemeriksaan.tandaVital — tidak ada node 'pemeriksaanFisik'/'tandaVital' di akar.
        $tandaVital = $data['pemeriksaan']['tandaVital'] ?? [];
        if (empty($tandaVital)) {
            throw new \DomainException('Tidak ada data tanda vital.');
        }

        $payloadDasar = ['patientId' => $ihsPasien, 'encounterId' => $encounterId, 'performerId' => $ihsPerawat, 'effectiveDate' => $waktuPemeriksaan];
        // Kunci item = kode LOINC (satu tanda vital = satu Observation per kunjungan).
        $observationPerKode = [];
        foreach ($this->observationList($data) as $observation) {
            $observationPerKode[(string) ($observation['code']['code'] ?? ($observation['code']['coding'][0]['code'] ?? ''))] = $observation;
        }
        if ($observationPerKode === []) {
            throw new \DomainException('Tidak ada nilai vital valid untuk dikirim.');
        }

        $hasilPerItem = $this->kirimPerItem($petaId, $observationPerKode,
            fn(array $observation) => (string) ($this->createObservation(array_merge($payloadDasar, $observation))['id'] ?? ''),
            fn(array $petaId, array $sidikPerKunci) => $konteks->simpan(['observationIdPerKode' => $petaId,
                'observationIds' => array_values($petaId), 'observationSidikPerKode' => $sidikPerKunci]),
            (array) $konteks->satuSehat('observationSidikPerKode', []));

        if ($hasilPerItem['jumlahBaru'] + $hasilPerItem['jumlahDiperbarui'] === 0) {
            if ($hasilPerItem['tanpaIdList'] !== []) {
                throw new \RuntimeException('SATUSEHAT tidak mengembalikan id Observation (' . implode(', ', $hasilPerItem['tanpaIdList']) . ').');
            }

            return HasilKirim::sudahTerkirim('Semua tanda vital sudah terkirim.');
        }

        return HasilKirim::sukses('Tanda vital berhasil dikirim (' . $this->ringkasPerItem($hasilPerItem) . ').');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada tanda vital di EMR — Kirim akan ditolak sampai tanda vital diisi.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        // Nilai kosong sengaja TIDAK ditampilkan: kirim() juga melewatinya.
        $tandaVital = $konteks->dataKunjungan['pemeriksaan']['tandaVital'] ?? [];
        $barisList = [];

        $sistolik = $tandaVital['sistolik'] ?? null;
        $distolik = $tandaVital['distolik'] ?? null;
        if (!empty($sistolik) && !empty($distolik)) {
            $barisList[] = ['label' => 'Tekanan darah', 'nilai' => "{$sistolik}/{$distolik} mm[Hg]", 'ket' => 'LOINC 85354-9'];
        }

        foreach ([
            ['frekuensiNadi', 'Nadi', 'x/menit', '8867-4'],
            ['suhu', 'Suhu', '°C', '8310-5'],
            ['frekuensiNafas', 'Pernapasan', 'x/menit', '9279-1'],
            ['spo2', 'Saturasi O₂', '%', '59408-5'],
        ] as [$key, $label, $satuan, $loinc]) {
            $nilai = $tandaVital[$key] ?? null;
            if (empty($nilai)) {
                continue;
            }
            $barisList[] = ['label' => $label, 'nilai' => "{$nilai} {$satuan}", 'ket' => 'LOINC ' . $loinc];
        }

        return $barisList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahTerkirim = count((array) $konteks->satuSehat('observationIds', []));

        return new KeadaanKartu(
            terkirim: $jumlahTerkirim > 0,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $jumlahTerkirim > 0 ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahTerkirim > 0 ? [KeadaanKartu::catatan("{$jumlahTerkirim} terkirim", 'sukses')] : [],
        );
    }

    // ───────────────────────────────────────── payload ─────────────────────────────────────────

    /**
     * Bagian payload per Observation (tanpa subject/encounter/performer/waktu), urutan: TD, vital tunggal, antropometri.
     *
     * @return list<array>
     */
    private function observationList(array $dataDaftarPoliRJ): array
    {
        $tandaVital = $dataDaftarPoliRJ['pemeriksaan']['tandaVital'] ?? [];
        $observationList = [];

        // TD — key JSON EMR: sistolik / distolik.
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

        // Nadi, Suhu, RR, SpO2 — peta di C01ObservationTandaVital (juga dibaca layar Coding SATUSEHAT).
        foreach (C01ObservationTandaVital::VITAL_TUNGGAL as $kunci => $peta) {
            $nilai = $tandaVital[$kunci] ?? null;
            if (empty($nilai)) {
                continue;
            }
            $observationList[] = [
                'code' => ['system' => 'http://loinc.org', 'code' => $peta['loinc'], 'display' => $peta['display']],
                'valueQuantity' => ['value' => (float) $nilai, 'unit' => $peta['unit'], 'system' => 'http://unitsofmeasure.org', 'code' => $peta['ucum']],
            ];
        }

        // Antropometri BB/TB (pemeriksaan.nutrisi) — empty() sekaligus melewati nilai "0".
        $nutrisi = $dataDaftarPoliRJ['pemeriksaan']['nutrisi'] ?? [];
        foreach (C01ObservationTandaVital::ANTROPOMETRI as $kunci => $peta) {
            if (empty($nutrisi[$kunci]) || !is_numeric($nutrisi[$kunci])) {
                continue;
            }
            $observationList[] = [
                'code' => ['system' => 'http://loinc.org', 'code' => $peta['loinc'], 'display' => $peta['display']],
                'valueQuantity' => ['value' => (float) $nutrisi[$kunci], 'unit' => $peta['unit'], 'system' => 'http://unitsofmeasure.org', 'code' => $peta['ucum']],
            ];
        }

        return $observationList;
    }
}
