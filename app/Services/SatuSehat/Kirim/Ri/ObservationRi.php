<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Observation (vital-signs: tanda vital, BB/TB, kesadaran; exam: GCS) — Playbook RI bab 4 (boleh berulang)
// │ Jalur       : RI
// │ Arah data   : dua sumber, peta LOINC di C01ObservationTandaVital, kesadaran di C03ObservationNyeriKesadaran::kesadaranRi:
// │               pengkajianAwalPasienRawatInap.bagian4PemeriksaanFisik.tandaVital (TD/nadi/suhu/RR/SpO2/GDA stik + bb/tb)
// │                 + pemeriksaanSistemOrgan.neurologi.tingkatKesadaran.pilihan + .gcs (teks bebas, C03::komponenGcsTeks) → pemeriksaan awal, waktu =
// │                 bagian5CatatanDanTandaTangan.jamPengkaji (cadangan entryDate)
// │               observasi.observasiLanjutan.tandaVital[] (+ gcs / intensif.gcs) → tiap pengukuran ulang, waktu = waktuPemeriksaan entri
// │                 (cadangan entryDate — sama dengan kartu lama)
// │ Menunjuk ke : Patient · Encounter · Practitioner DPJP (performer, bila IHS-nya ada)
// │ Urutan kirim: sesudah Encounter
// │ Pembatalan  : entri Observasi Lanjutan terkirim lalu dihapus di EMR → tiap Observation-nya GET → entered-in-error → PUT;
// │               dicatat di satusehat.tandaVitalLanjutanDibatalkan (kunci entri → idList + waktuBatal).
// │ Simpan key  : lama (tetap ditulis, dibaca Resume Medis RI & Coding Pemeriksaan RI): satusehat.pemeriksaanAwalIds (list id
// │               pemeriksaan awal) · tandaVitalLanjutanIds = [kunci entri => [id, ...]]
// │               baru: pemeriksaanAwalIdPerKode / pemeriksaanAwalSidikPerKode (kunci = LOINC) ·
// │               tandaVitalLanjutanIdPerKunci / tandaVitalLanjutanSidikPerKunci (kunci = `{kunci entri}|{LOINC}`) ·
// │               tandaVitalLanjutanDibatalkan
// │ Dipakai oleh: kartu umum (jalur RI)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-observation (2026-12-20), payload sama: vital tunggal & BB/TB
// │               wajib numerik, kunci entri = jam pemeriksaan (kembar/kosong diberi akhiran urutan). Record lama
// │               (observationIds tanpa tandaVitalLanjutanIds) = seluruh observasi lanjutan saat itu dianggap SUDAH terkirim.
// │               Tambahan model langkah (pola ObservationUgd): peta per item + sidik → nilai berubah = PUT ke id lama
// │               ("Kirim Update"). Data kartu lama tanpa peta: pemeriksaan awal (pemeriksaanAwalIds terisi) dan entri
// │               lanjutan yang kuncinya sudah ada di tandaVitalLanjutanIds = SUDAH terkirim, tidak dikirim ulang/di-PUT.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ObservationTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\Options\PengkajianAwalRiOptions;
use App\Support\Terminologi\C01ObservationTandaVital;
use App\Support\Terminologi\C03ObservationNyeriKesadaran;

/**
 * Tanda vital RI — pemeriksaan awal Pengkajian Awal (sekali) + tiap entri Observasi Lanjutan (boleh berulang).
 * Semua item dikirim lewat SATU peta gabungan (`awal|{LOINC}` / `lanjutan|{kunci entri}|{LOINC}`) supaya pemeriksaan
 * perubahan menghitung keduanya; saat disimpan peta itu dipecah lagi ke key masing-masing.
 */
class ObservationRi extends LangkahKirim
{
    use ObservationTrait;

    private const AWALAN_AWAL = 'awal|';

    private const AWALAN_LANJUTAN = 'lanjutan|';

    public function __construct(protected SumberDataRi $sumberDataRi) {}

    public function nama(): string
    {
        return 'observation';
    }

    public function judul(): string
    {
        return 'Tanda Vital (Observation)';
    }

    public function keterangan(): string
    {
        return 'Tekanan darah, nadi, suhu, napas, SpO2, GDA stik, BB/TB, kesadaran, GCS — pemeriksaan awal & tiap entri Observasi Lanjutan.';
    }

    /** Ber-sidik per item; kirim() hanya membaca sampai titik kirim → kartu bisa menandai "Kirim Update". */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['pemeriksaanAwalIds', 'pemeriksaanAwalIdPerKode', 'pemeriksaanAwalSidikPerKode',
            'tandaVitalLanjutanIds', 'tandaVitalLanjutanIdPerKunci', 'tandaVitalLanjutanSidikPerKunci', 'tandaVitalLanjutanDibatalkan'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $dataKunjunganRi = $konteks->dataKunjungan;
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();

        $pemeriksaanAwal = $this->pemeriksaanAwal($dataKunjunganRi);
        $entriObservasiLanjutanRi = $this->entriObservasiLanjutan($dataKunjunganRi);
        $tandaVitalLanjutanIds = $this->tandaVitalLanjutanTercatat($konteks, $entriObservasiLanjutanRi);
        // Entri Observasi Lanjutan yang SUDAH terkirim lalu dihapus di EMR → Observation-nya dibatalkan (entered-in-error).
        $kunciEntriLanjutanDihapusList = $this->kunciEntriLanjutanTerkirimYangDihapus($tandaVitalLanjutanIds, $entriObservasiLanjutanRi);
        if ($this->modePeriksaPerubahan && $kunciEntriLanjutanDihapusList !== []) {
            $this->laporPemeriksaan(0, count($kunciEntriLanjutanDihapusList));
        }

        $petaIdAwal = (array) $konteks->satuSehat('pemeriksaanAwalIdPerKode', []);
        $petaIdLanjutan = (array) $konteks->satuSehat('tandaVitalLanjutanIdPerKunci', []);
        // Kartu lama: pemeriksaan awal terkirim tanpa peta per kode → anggap sudah, jangan kirim ulang.
        $awalTerkirimKartuLama = $petaIdAwal === [] && !empty($konteks->satuSehat('pemeriksaanAwalIds'));
        // Kartu lama: entri lanjutan yang kuncinya sudah ada di tandaVitalLanjutanIds tapi tak punya item di peta baru.
        $entriLanjutanKartuLama = $this->entriLanjutanKartuLama($tandaVitalLanjutanIds, $petaIdLanjutan);
        $sudahAdaTerkirim = $awalTerkirimKartuLama || $petaIdAwal !== [] || $petaIdLanjutan !== [] || $entriLanjutanKartuLama !== []
            || !empty($konteks->satuSehat('observationIds'));

        if (!$this->adaPemeriksaanAwal($pemeriksaanAwal) && $entriObservasiLanjutanRi === [] && $kunciEntriLanjutanDihapusList === []) {
            return $sudahAdaTerkirim
                ? HasilKirim::sudahTerkirim('Pemeriksaan fisik & observasi lanjutan sudah pernah dikirim.')
                : HasilKirim::dilewati('Belum ada tanda vital (Pengkajian Awal / Observasi Lanjutan).');
        }

        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');
        // Kartu lama: dr_uuid DPJP, boleh kosong (performer dihilangkan builder).
        $payloadDasar = ['patientId' => $ihsPasien, 'encounterId' => $encounterId, 'performerId' => $this->sumberDataRi->ihsDokter($dataKunjunganRi)];

        $observationPerKunci = [];
        // 1) Pemeriksaan awal (TTV + BB/TB + kesadaran + GCS). Kunci = LOINC. Waktu = jam pengkaji, cadangan tanggal masuk.
        $observationAwalList = $awalTerkirimKartuLama ? [] : [
            ...$this->observationSetVital($pemeriksaanAwal['tandaVital']),
            ...$this->observationAntropometri($pemeriksaanAwal['tandaVital']),
            ...$pemeriksaanAwal['kesadaran'],
            ...C03ObservationNyeriKesadaran::gcs($pemeriksaanAwal['komponenGcs']),
        ];
        if ($observationAwalList !== []) {
            $waktuPemeriksaanAwal = $pemeriksaanAwal['jam'] !== ''
                ? $this->sumberDataRi->tanggal($pemeriksaanAwal['jam'], 'Jam pengkaji (Pengkajian Awal Rawat Inap)')->toIso8601String()
                : $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)')->toIso8601String();
            foreach ($observationAwalList as $observation) {
                $observationPerKunci[self::AWALAN_AWAL . $this->kodeObservation($observation)]
                    = array_merge($payloadDasar, ['effectiveDate' => $waktuPemeriksaanAwal], $observation);
            }
        }

        // 2) Observasi lanjutan — per entri, waktu = waktuPemeriksaan entri (cadangan tanggal masuk, sama dengan kartu lama).
        foreach ($entriObservasiLanjutanRi as $kunciEntri => $entriObservasiLanjutan) {
            if (isset($entriLanjutanKartuLama[$kunciEntri])) {
                continue;
            }
            $observationLanjutanList = $this->observationEntriLanjutan($entriObservasiLanjutan);
            if ($observationLanjutanList === []) {
                continue;
            }
            $jamPemeriksaan = trim((string) ($entriObservasiLanjutan['waktuPemeriksaan'] ?? ''));
            $waktuPemeriksaanLanjutan = $jamPemeriksaan !== ''
                ? $this->sumberDataRi->tanggal($jamPemeriksaan, 'Jam pemeriksaan Observasi Lanjutan')->toIso8601String()
                : $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)')->toIso8601String();
            foreach ($observationLanjutanList as $observation) {
                $observationPerKunci[self::AWALAN_LANJUTAN . $kunciEntri . '|' . $this->kodeObservation($observation)]
                    = array_merge($payloadDasar, ['effectiveDate' => $waktuPemeriksaanLanjutan], $observation);
            }
        }

        if ($observationPerKunci === []) {
            if ($kunciEntriLanjutanDihapusList !== []) {
                $jumlahEntriDibatalkan = $this->batalkanEntriLanjutanDihapus($konteks, $tandaVitalLanjutanIds, $kunciEntriLanjutanDihapusList);

                return HasilKirim::sukses("{$jumlahEntriDibatalkan} entri observasi lanjutan yang dihapus dibatalkan di SATUSEHAT (entered-in-error).");
            }
            if ($sudahAdaTerkirim) {
                return HasilKirim::sudahTerkirim('Pemeriksaan fisik & observasi lanjutan sudah pernah dikirim.');
            }
            throw new \DomainException('Tidak ada nilai vital valid untuk dikirim — isi tanda vital di Pengkajian Awal / Observasi Lanjutan.');
        }

        $petaIdGabungan = $this->gabungPeta($petaIdAwal, $petaIdLanjutan);
        $sidikGabungan = $this->gabungPeta((array) $konteks->satuSehat('pemeriksaanAwalSidikPerKode', []),
            (array) $konteks->satuSehat('tandaVitalLanjutanSidikPerKunci', []));

        $hasilPerItem = $this->kirimPerItem($petaIdGabungan, C01ObservationTandaVital::gdaPalingAkhir(C03ObservationNyeriKesadaran::gcsPalingAkhir($observationPerKunci)),
            fn(array $observation) => (string) ($this->createObservation($observation)['id'] ?? ''),
            function (array $petaIdGabungan, array $sidikPerKunci) use ($konteks, $awalTerkirimKartuLama, &$tandaVitalLanjutanIds) {
                $nilaiPerKey = $this->pecahPetaUntukDisimpan($petaIdGabungan, $sidikPerKunci, $awalTerkirimKartuLama, $tandaVitalLanjutanIds);
                $konteks->simpan($nilaiPerKey);
                $tandaVitalLanjutanIds = $nilaiPerKey['tandaVitalLanjutanIds'];
            },
            $sidikGabungan);

        // Pembatalan SESUDAH kirim: peta id yang baru disimpan kirimPerItem ikut dibersihkan dari entri yang dihapus.
        $jumlahEntriDibatalkan = $kunciEntriLanjutanDihapusList === [] ? 0
            : $this->batalkanEntriLanjutanDihapus($konteks, $tandaVitalLanjutanIds, $kunciEntriLanjutanDihapusList);
        $pesanDibatalkan = $jumlahEntriDibatalkan > 0 ? " {$jumlahEntriDibatalkan} entri observasi lanjutan yang dihapus dibatalkan (entered-in-error)." : '';

        if ($hasilPerItem['jumlahBaru'] + $hasilPerItem['jumlahDiperbarui'] === 0) {
            if ($jumlahEntriDibatalkan > 0) {
                return HasilKirim::sukses(ltrim($pesanDibatalkan));
            }
            if ($hasilPerItem['tanpaIdList'] !== []) {
                throw new \RuntimeException('SATUSEHAT tidak mengembalikan id Observation (' . implode(', ', $hasilPerItem['tanpaIdList']) . ').');
            }

            return HasilKirim::sudahTerkirim('Pemeriksaan fisik & observasi lanjutan sudah pernah dikirim.');
        }

        return HasilKirim::sukses('Pemeriksaan fisik berhasil dikirim (' . $this->ringkasPerItem($hasilPerItem, 'observation') . ').' . $pesanDibatalkan);
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada tanda vital (Pengkajian Awal / Observasi Lanjutan) — Kirim akan ditolak sampai diisi.';
    }

    /** Isi yang AKAN dikirim, memakai sumber & penyaring yang SAMA dengan kirim(). */
    public function pratinjau(KonteksKirim $konteks): array
    {
        $dataKunjunganRi = $konteks->dataKunjungan;
        $pemeriksaanAwal = $this->pemeriksaanAwal($dataKunjunganRi);
        $statusAwal = !empty($konteks->satuSehat('pemeriksaanAwalIds')) ? ' (terkirim)' : '';
        $pratinjauObservationList = $this->pratinjauSetVital($pemeriksaanAwal['tandaVital'], 'Pengkajian awal' . $statusAwal . ' · ');
        foreach (C01ObservationTandaVital::ANTROPOMETRI as $keyAntropometri => $petaAntropometri) {
            $nilaiAntropometri = $pemeriksaanAwal['tandaVital'][$keyAntropometri] ?? null;
            if (!empty($nilaiAntropometri) && is_numeric($nilaiAntropometri)) {
                $pratinjauObservationList[] = ['label' => 'Pengkajian awal' . $statusAwal . ' · ' . $petaAntropometri['label'],
                    'nilai' => "{$nilaiAntropometri} {$petaAntropometri['satuanTampil']}", 'ket' => 'LOINC ' . $petaAntropometri['loinc']];
            }
        }
        foreach ($pemeriksaanAwal['kesadaran'] as $observationKesadaran) {
            $nilaiKesadaran = $observationKesadaran['valueCodeableConcept'];
            $pratinjauObservationList[] = ['label' => 'Pengkajian awal' . $statusAwal . ' · Kesadaran', 'nilai' => $nilaiKesadaran['text'],
                'ket' => 'LOINC 67775-7' . (isset($nilaiKesadaran['code']) ? ' · SNOMED ' . $nilaiKesadaran['code'] : ' · teks (tanpa kode)')];
        }

        array_push($pratinjauObservationList, ...$this->pratinjauGcs($pemeriksaanAwal['komponenGcs'], 'Pengkajian awal' . $statusAwal . ' · '));

        $entriObservasiLanjutanRi = $this->entriObservasiLanjutan($dataKunjunganRi);
        $entriLanjutanTerkirim = $this->tandaVitalLanjutanTercatat($konteks, $entriObservasiLanjutanRi);
        foreach ($entriObservasiLanjutanRi as $kunciEntri => $entriObservasiLanjutan) {
            $awalanLabel = (trim((string) ($entriObservasiLanjutan['waktuPemeriksaan'] ?? '')) ?: 'Observasi')
                . (isset($entriLanjutanTerkirim[$kunciEntri]) ? ' (terkirim)' : '') . ' · ';
            array_push($pratinjauObservationList, ...$this->pratinjauSetVital($entriObservasiLanjutan, $awalanLabel),
                ...$this->pratinjauGcs(C03ObservationNyeriKesadaran::komponenGcsObservasi($entriObservasiLanjutan), $awalanLabel));
        }

        return $pratinjauObservationList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $dataKunjunganRi = $konteks->dataKunjungan;
        $entriObservasiLanjutanRi = $this->entriObservasiLanjutan($dataKunjunganRi);
        $tandaVitalLanjutanIds = $this->tandaVitalLanjutanTercatat($konteks, $entriObservasiLanjutanRi);
        // Sama dengan kartu lama: id pemeriksaan awal + id record lama + semua id observasi lanjutan.
        $jumlahTerkirim = count((array) $konteks->satuSehat('pemeriksaanAwalIds', [])) + count((array) $konteks->satuSehat('observationIds', []))
            + count(collect((array) $konteks->satuSehat('tandaVitalLanjutanIds', []))->flatten());
        // Entri tanpa satu pun nilai vital valid tak pernah terkirim → tidak dihitung "belum dikirim" (kartu lama
        // menghitungnya, sehingga kartu tak pernah hijau).
        $entriBerisiVital = array_filter($entriObservasiLanjutanRi, fn($entriObservasiLanjutan) => $this->observationEntriLanjutan($entriObservasiLanjutan) !== []);
        $jumlahBelumDikirim = count(array_diff_key($entriBerisiVital, $tandaVitalLanjutanIds))
            + ((empty($konteks->satuSehat('pemeriksaanAwalIds')) && $this->adaPemeriksaanAwal($this->pemeriksaanAwal($dataKunjunganRi))) ? 1 : 0);
        $jumlahEntriPerluBatal = count($this->kunciEntriLanjutanTerkirimYangDihapus($tandaVitalLanjutanIds, $entriObservasiLanjutanRi));
        $tuntas = $jumlahTerkirim > 0 && $jumlahBelumDikirim === 0 && $jumlahEntriPerluBatal === 0;

        $catatanList = [];
        if ($entriObservasiLanjutanRi !== []) {
            $catatanList[] = KeadaanKartu::catatan(count($entriObservasiLanjutanRi) . ' waktu ukur Observasi Lanjutan.', 'biasa');
        }
        $pemeriksaanAwal = $this->pemeriksaanAwal($dataKunjunganRi);
        if ($pemeriksaanAwal['teksGcs'] !== '' && $pemeriksaanAwal['komponenGcs'] === []) {
            // Teks bebas yang tak terbaca tidak boleh hilang diam-diam.
            $catatanList[] = KeadaanKartu::catatan("GCS Pengkajian Awal \"{$pemeriksaanAwal['teksGcs']}\" tidak terbaca — tidak ikut terkirim. Tulis seperti E4V5M6.", 'peringatan');
        }
        if ($jumlahEntriPerluBatal > 0) {
            $catatanList[] = KeadaanKartu::catatan("Perlu dibatalkan: {$jumlahEntriPerluBatal} entri observasi lanjutan dihapus di EMR.", 'peringatan');
        }
        $jumlahEntriDibatalkan = count((array) $konteks->satuSehat('tandaVitalLanjutanDibatalkan', []));
        if ($jumlahEntriDibatalkan > 0) {
            $catatanList[] = KeadaanKartu::catatan("{$jumlahEntriDibatalkan} entri dibatalkan", 'biasa');
        }
        if ($jumlahTerkirim > 0) {
            $catatanList[] = KeadaanKartu::catatan("{$jumlahTerkirim} terkirim", 'sukses');
            if ($jumlahBelumDikirim > 0) {
                $catatanList[] = KeadaanKartu::catatan("{$jumlahBelumDikirim} belum dikirim.", 'peringatan');
            }
        }

        return new KeadaanKartu(
            terkirim: $tuntas,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $tuntas ? 'Terkirim' : 'Kirim',
            catatanList: $catatanList,
        );
    }

    // ───────────────────────────────────────── data EMR ─────────────────────────────────────────

    /**
     * Pemeriksaan awal dari Pengkajian Awal Rawat Inap: tanda vital (+bb/tb), kesadaran siap kirim, dan GCS.
     *
     * @return array{tandaVital: array, kesadaran: list<array>, teksGcs: string, komponenGcs: array, jam: string}
     */
    private function pemeriksaanAwal(array $dataKunjunganRi): array
    {
        $pemeriksaanFisik = $dataKunjunganRi['pengkajianAwalPasienRawatInap']['bagian4PemeriksaanFisik'] ?? [];
        $teksGcs = trim((string) ($pemeriksaanFisik['pemeriksaanSistemOrgan']['neurologi']['gcs'] ?? ''));
        $kunciKesadaran = (string) ($pemeriksaanFisik['pemeriksaanSistemOrgan']['neurologi']['tingkatKesadaran']['pilihan'] ?? '');

        return [
            'tandaVital' => (array) ($pemeriksaanFisik['tandaVital'] ?? []),
            'kesadaran' => C03ObservationNyeriKesadaran::kesadaranRi($kunciKesadaran, PengkajianAwalRiOptions::TINGKAT_KESADARAN[$kunciKesadaran] ?? null),
            'teksGcs' => $teksGcs,
            'komponenGcs' => C03ObservationNyeriKesadaran::komponenGcsTeks($teksGcs),
            'jam' => trim((string) ($dataKunjunganRi['pengkajianAwalPasienRawatInap']['bagian5CatatanDanTandaTangan']['jamPengkaji'] ?? '')),
        ];
    }

    private function adaPemeriksaanAwal(array $pemeriksaanAwal): bool
    {
        return $pemeriksaanAwal['kesadaran'] !== [] || $pemeriksaanAwal['komponenGcs'] !== [] || $this->observationSetVital($pemeriksaanAwal['tandaVital']) !== []
            || $this->observationAntropometri($pemeriksaanAwal['tandaVital']) !== [];
    }

    /**
     * Entri Observasi Lanjutan ber-kunci stabil: jam pemeriksaan; jam kembar / kosong diberi akhiran urutan.
     * Sama persis dengan kartu lama (kunci tandaVitalLanjutanIds).
     *
     * @return array<string, array>
     */
    private function entriObservasiLanjutan(array $dataKunjunganRi): array
    {
        $entriPerKunci = [];
        foreach (array_values((array) ($dataKunjunganRi['observasi']['observasiLanjutan']['tandaVital'] ?? [])) as $urutanEntri => $entriObservasiLanjutan) {
            $kunciEntri = trim((string) ($entriObservasiLanjutan['waktuPemeriksaan'] ?? '')) ?: 'urutan-' . $urutanEntri;
            if (isset($entriPerKunci[$kunciEntri])) {
                $kunciEntri .= '#' . $urutanEntri;
            }
            $entriPerKunci[$kunciEntri] = (array) $entriObservasiLanjutan;
        }

        return $entriPerKunci;
    }

    /**
     * tandaVitalLanjutanIds yang berlaku. Record lama (observationIds terisi, tandaVitalLanjutanIds belum ada) = seluruh
     * entri saat ini dianggap sudah terkirim tanpa id per entri — persis yang ditulis kartu lama saat kirim berikutnya.
     *
     * @return array<string, list<string>>
     */
    private function tandaVitalLanjutanTercatat(KonteksKirim $konteks, array $entriObservasiLanjutanRi): array
    {
        $tandaVitalLanjutanIds = $konteks->satuSehat('tandaVitalLanjutanIds');
        if ($tandaVitalLanjutanIds === null && !empty($konteks->satuSehat('observationIds'))) {
            return array_map(fn() => [], $entriObservasiLanjutanRi);
        }

        return (array) $tandaVitalLanjutanIds;
    }

    // ───────────────────────────────────────── payload ─────────────────────────────────────────

    /**
     * Satu set tanda vital (TD panel + nadi/suhu/RR/SpO2/GDA stik) → bagian payload Observation (tanpa subject/encounter/
     * performer/waktu). Key JSON sama untuk pemeriksaan awal & entri observasi lanjutan.
     *
     * @return list<array>
     */
    private function observationSetVital(array $tandaVital): array
    {
        $observationList = [];

        if (!empty($tandaVital['sistolik']) && !empty($tandaVital['distolik'])) {
            $tekananDarah = C01ObservationTandaVital::TEKANAN_DARAH;
            $observationList[] = [
                'code' => $tekananDarah['panel'],
                'components' => [
                    ['code' => ['coding' => [$tekananDarah['sistolik']]], 'valueQuantity' => ['value' => (float) $tandaVital['sistolik'], 'unit' => $tekananDarah['unit'], 'system' => 'http://unitsofmeasure.org', 'code' => $tekananDarah['unit']]],
                    ['code' => ['coding' => [$tekananDarah['distolik']]], 'valueQuantity' => ['value' => (float) $tandaVital['distolik'], 'unit' => $tekananDarah['unit'], 'system' => 'http://unitsofmeasure.org', 'code' => $tekananDarah['unit']]],
                ],
            ];
        }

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

    /** Antropometri BB/TB (pemeriksaan awal, di node tandaVital Pengkajian Awal); empty() sekaligus melewati "0". @return list<array> */
    private function observationAntropometri(array $tandaVital): array
    {
        $observationList = [];
        foreach (C01ObservationTandaVital::ANTROPOMETRI as $keyAntropometri => $petaAntropometri) {
            $nilaiAntropometri = $tandaVital[$keyAntropometri] ?? null;
            if (empty($nilaiAntropometri) || !is_numeric($nilaiAntropometri)) {
                continue;
            }
            $observationList[] = [
                'code' => ['system' => 'http://loinc.org', 'code' => $petaAntropometri['loinc'], 'display' => $petaAntropometri['display']],
                'valueQuantity' => ['value' => (float) $nilaiAntropometri, 'unit' => $petaAntropometri['unit'], 'system' => 'http://unitsofmeasure.org', 'code' => $petaAntropometri['ucum']],
            ];
        }

        return $observationList;
    }

    /** Satu entri Observasi Lanjutan: tanda vital + GCS. @return list<array> */
    private function observationEntriLanjutan(array $entriObservasiLanjutan): array
    {
        return [...$this->observationSetVital($entriObservasiLanjutan),
            ...C03ObservationNyeriKesadaran::gcs(C03ObservationNyeriKesadaran::komponenGcsObservasi($entriObservasiLanjutan))];
    }

    /** Baris pratinjau GCS; kosong / tak sah → tanpa baris (kirim() juga melewatinya). */
    private function pratinjauGcs(array $komponenGcs, string $awalanLabel): array
    {
        $teksGcs = C03ObservationNyeriKesadaran::teksGcs($komponenGcs);

        return $teksGcs === '' ? [] : [['label' => $awalanLabel . 'GCS', 'nilai' => $teksGcs,
            'ket' => 'LOINC ' . implode(', ', array_map($this->kodeObservation(...), C03ObservationNyeriKesadaran::gcs($komponenGcs)))]];
    }

    /** Kode LOINC utama Observation, untuk kunci peta per item. */
    private function kodeObservation(array $observation): string
    {
        return (string) ($observation['code']['code'] ?? ($observation['code']['coding'][0]['code'] ?? ''));
    }

    /** Pemetaan vital → baris pratinjau; dipakai bersama awal & lanjutan supaya labelnya seragam (sama dengan kartu lama). */
    private function pratinjauSetVital(array $tandaVital, string $awalanLabel = ''): array
    {
        $pratinjauSetVitalList = [];
        if (!empty($tandaVital['sistolik']) && !empty($tandaVital['distolik'])) {
            $pratinjauSetVitalList[] = ['label' => $awalanLabel . 'Tekanan darah', 'nilai' => "{$tandaVital['sistolik']}/{$tandaVital['distolik']} mm[Hg]", 'ket' => 'LOINC 85354-9'];
        }
        foreach (C01ObservationTandaVital::VITAL_TUNGGAL as $keyTandaVital => $petaTandaVital) {
            $nilaiTandaVital = $tandaVital[$keyTandaVital] ?? null;
            if (!empty($nilaiTandaVital) && is_numeric($nilaiTandaVital)) {
                $pratinjauSetVitalList[] = ['label' => $awalanLabel . $petaTandaVital['label'], 'nilai' => "{$nilaiTandaVital} {$petaTandaVital['satuanTampil']}", 'ket' => 'LOINC ' . $petaTandaVital['loinc']];
            }
        }

        return $pratinjauSetVitalList;
    }

    // ───────────────────────────────────────── peta gabungan ─────────────────────────────────────────

    /**
     * Entri lanjutan yang dikirim kartu lama: kuncinya ada di tandaVitalLanjutanIds tapi tak satu pun itemnya ada di
     * peta per kunci → tak bisa dipastikan nilai mana yang berangkat, jadi tidak disentuh.
     *
     * @return array<string, true>
     */
    private function entriLanjutanKartuLama(array $tandaVitalLanjutanIds, array $petaIdLanjutan): array
    {
        $kunciEntriDiPetaBaru = [];
        foreach (array_keys($petaIdLanjutan) as $kunciItemLanjutan) {
            $kunciEntriDiPetaBaru[$this->kunciEntriDariKunciItem((string) $kunciItemLanjutan)] = true;
        }
        $entriKartuLama = [];
        foreach (array_keys($tandaVitalLanjutanIds) as $kunciEntri) {
            if (!isset($kunciEntriDiPetaBaru[(string) $kunciEntri])) {
                $entriKartuLama[(string) $kunciEntri] = true;
            }
        }

        return $entriKartuLama;
    }

    /** `{kunci entri}|{LOINC}` → kunci entri. */
    private function kunciEntriDariKunciItem(string $kunciItemLanjutan): string
    {
        return substr($kunciItemLanjutan, 0, (int) strrpos($kunciItemLanjutan, '|'));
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
     * Kebalikan gabungPeta() + key lama yang tetap dibaca Resume Medis & Coding Pemeriksaan RI: pemeriksaanAwalIds (list id
     * awal) dan tandaVitalLanjutanIds [kunci entri => [id, ...]] (entri kartu lama dipertahankan apa adanya; entri
     * tanpa id tidak dicatat — sama dengan kartu lama).
     */
    private function pecahPetaUntukDisimpan(array $petaIdGabungan, array $sidikGabungan, bool $awalTerkirimKartuLama, array $tandaVitalLanjutanIds): array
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

        $idPerEntriBaru = [];
        foreach ($petaPerBagian['idLanjutan'] as $kunciItemLanjutan => $idObservation) {
            $idPerEntriBaru[$this->kunciEntriDariKunciItem((string) $kunciItemLanjutan)][] = $idObservation;
        }
        foreach ($idPerEntriBaru as $kunciEntri => $idObservationList) {
            $tandaVitalLanjutanIds[$kunciEntri] = $idObservationList;
        }

        $nilaiPerKey = [
            'tandaVitalLanjutanIds' => $tandaVitalLanjutanIds,
            'tandaVitalLanjutanIdPerKunci' => $petaPerBagian['idLanjutan'],
            'tandaVitalLanjutanSidikPerKunci' => $petaPerBagian['sidikLanjutan'],
        ];
        if (!$awalTerkirimKartuLama) {
            $nilaiPerKey['pemeriksaanAwalIdPerKode'] = $petaPerBagian['idAwal'];
            $nilaiPerKey['pemeriksaanAwalSidikPerKode'] = $petaPerBagian['sidikAwal'];
            $nilaiPerKey['pemeriksaanAwalIds'] = array_values($petaPerBagian['idAwal']);
        }

        return $nilaiPerKey;
    }

    // ───────────────────────────────────────── pembatalan ─────────────────────────────────────────

    /** Kunci entri yang tercatat terkirim (tandaVitalLanjutanIds) tapi entrinya sudah tak ada di EMR. */
    private function kunciEntriLanjutanTerkirimYangDihapus(array $tandaVitalLanjutanIds, array $entriObservasiLanjutanRi): array
    {
        return array_values(array_diff(array_map('strval', array_keys($tandaVitalLanjutanIds)), array_map('strval', array_keys($entriObservasiLanjutanRi))));
    }

    /**
     * Tiap Observation milik entri yang dihapus → GET, status entered-in-error, PUT utuh. Per entri langsung disimpan
     * (keluar dari tandaVitalLanjutanIds + peta id/sidik, tercatat di tandaVitalLanjutanDibatalkan) supaya gagal di
     * tengah tidak membatalkan ulang entri yang sudah beres. Entri kartu lama tanpa id cukup dihapus dari catatan.
     */
    private function batalkanEntriLanjutanDihapus(KonteksKirim $konteks, array $tandaVitalLanjutanIds, array $kunciEntriDihapusList): int
    {
        $jumlahEntriDibatalkan = 0;
        foreach ($kunciEntriDihapusList as $kunciEntri) {
            $idObservationEntriList = array_values(array_filter(array_map('strval', (array) ($tandaVitalLanjutanIds[$kunciEntri] ?? []))));
            foreach ($idObservationEntriList as $idObservation) {
                $this->tandaiObservationSalahEntri($idObservation);
            }

            unset($tandaVitalLanjutanIds[$kunciEntri]);
            $awalanItemEntri = $kunciEntri . '|';
            $buangItemEntri = fn(array $petaPerItem) => array_filter($petaPerItem,
                fn($kunciItem) => !str_starts_with((string) $kunciItem, $awalanItemEntri), ARRAY_FILTER_USE_KEY);
            $tandaVitalLanjutanDibatalkan = (array) $konteks->satuSehat('tandaVitalLanjutanDibatalkan', []);
            // Waktu pencatatan pembatalan (bukan tanggal klinis) — sama dengan pola ObservationUgd.
            $tandaVitalLanjutanDibatalkan[$kunciEntri] = ['idList' => $idObservationEntriList, 'waktuBatal' => now()->format('d/m/Y H:i:s')];

            $konteks->simpan([
                'tandaVitalLanjutanIds' => $tandaVitalLanjutanIds,
                'tandaVitalLanjutanIdPerKunci' => $buangItemEntri((array) $konteks->satuSehat('tandaVitalLanjutanIdPerKunci', [])),
                'tandaVitalLanjutanSidikPerKunci' => $buangItemEntri((array) $konteks->satuSehat('tandaVitalLanjutanSidikPerKunci', [])),
                'tandaVitalLanjutanDibatalkan' => $tandaVitalLanjutanDibatalkan,
            ]);
            $jumlahEntriDibatalkan++;
        }

        return $jumlahEntriDibatalkan;
    }

    private function tandaiObservationSalahEntri(string $idObservation): void
    {
        $observationTersimpan = $this->makeRequest('get', "/Observation/{$idObservation}");
        if (($observationTersimpan['id'] ?? '') === '') {
            throw new \RuntimeException("Observation {$idObservation} tidak ditemukan di SATUSEHAT.");
        }
        if (($observationTersimpan['status'] ?? '') === 'entered-in-error') {
            return;
        }
        unset($observationTersimpan['meta']);
        $observationTersimpan['status'] = 'entered-in-error';
        $this->makeRequest('put', "/Observation/{$idObservation}", $observationTersimpan);
    }
}
