<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Observation (survey: risiko jatuh & gizi)
// │ Jalur       : RI
// │ Arah data   : datadaftarri_json.penilaian.resikoJatuh[] & penilaian.gizi[] (MULTI-ENTRI, bersarang ganda; format lama
// │               = objek template, diabaikan) → C05ObservationPenilaian (pemetaan LOINC dipakai bareng RJ/UGD/RI);
// │               waktu = tglPenilaian entri, cadangan entryDate
// │ Menunjuk ke : Patient · Encounter RI · Practitioner (performer = DPJP, boleh kosong seperti kartu lama)
// │ Urutan kirim: sesudah Encounter
// │ Simpan key  : satusehat.penilaianObservationIds (list id) · penilaianIdPerItem · penilaianSidikPerItem
// │ Dipakai oleh: kartu umum (jalur RI)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-penilaian (2026-12-20), payload sama. Tambahan model langkah
// │               (sama PenilaianUgd): peta per item `{jenis}|{waktu}|{kode}` + sidik → entri baru menyusul, isi berubah =
// │               PUT ("Kirim Update"). Data lama (penilaianObservationIds tanpa peta) = sudah terkirim, tidak dikirim ulang.
// │               Tak ada entri / tak ada nilai valid → GAGAL DATA seperti kartu lama.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ObservationTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\Terminologi\C05ObservationPenilaian;

/**
 * Penilaian RI — Risiko Jatuh + Gizi, tiap entri ber-skala jadi Observation. Hanya item yang belum terkirim
 * (atau isinya berubah) yang dikirim; galat di tengah → peta yang sudah terisi disimpan dulu lalu galat diteruskan.
 */
class PenilaianRi extends LangkahKirim
{
    use ObservationTrait;

    public function __construct(protected SumberDataRi $sumberDataRi) {}

    public function nama(): string
    {
        return 'penilaian';
    }

    public function judul(): string
    {
        return 'Penilaian Risiko Jatuh & Gizi';
    }

    public function keterangan(): string
    {
        return 'Risiko jatuh (skor & kategori) dan gizi (BB, TB, IMT). Nyeri, dekubitus & risiko bunuh diri belum dikirim.';
    }

    /** Ber-sidik per item; kirim() hanya membaca sampai titik kirim → kartu bisa menandai "Kirim Update". */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['penilaianObservationIds', 'penilaianIdPerItem', 'penilaianSidikPerItem'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $dataKunjunganRi = $konteks->dataKunjungan;
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $petaIdObservationPenilaian = (array) $konteks->satuSehat('penilaianIdPerItem', []);
        if ($petaIdObservationPenilaian === [] && !empty($konteks->satuSehat('penilaianObservationIds'))) {
            // Dikirim kartu lama sebelum peta per item ada: tak bisa dipastikan entri mana yang sudah berangkat.
            return HasilKirim::sudahTerkirim('Penilaian sudah pernah dikirim.');
        }

        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDpjp = $this->sumberDataRi->ihsDokter($dataKunjunganRi);

        $entriResikoJatuhList = $this->entriResikoJatuhList($dataKunjunganRi);
        $entriGiziList = $this->entriGiziList($dataKunjunganRi);
        if (empty($entriResikoJatuhList) && empty($entriGiziList)) {
            throw new \DomainException('Tidak ada data Penilaian (risiko jatuh / gizi).');
        }

        // Kunci item STABIL: `resikoJatuh|{waktu penilaian}|{kode}` / `gizi|{waktu penilaian}|{kode}`.
        $observationPerKunci = [];
        $jumlahPerKunci = [];
        foreach (['resikoJatuh' => $entriResikoJatuhList, 'gizi' => $entriGiziList] as $jenisPenilaian => $entriList) {
            foreach ($entriList as $entriPenilaian) {
                $payloadDasar = $this->payloadDasar($entriPenilaian, $dataKunjunganRi, $ihsPasien, $encounterId, $ihsDpjp);
                $observationList = $jenisPenilaian === 'resikoJatuh' ? C05ObservationPenilaian::resikoJatuh($entriPenilaian) : C05ObservationPenilaian::gizi($entriPenilaian);
                $waktuPenilaian = trim((string) ($entriPenilaian['waktuPemeriksaan'] ?? ($entriPenilaian['tglPenilaian'] ?? '')));
                foreach ($observationList as $observation) {
                    $kodeObservationPenilaian = (string) ($observation['code']['code'] ?? ($observation['code']['coding'][0]['code'] ?? ''));
                    $observationPerKunci[$this->kunciUnik("{$jenisPenilaian}|{$waktuPenilaian}|{$kodeObservationPenilaian}", $jumlahPerKunci)]
                        = array_merge($payloadDasar, $observation);
                }
            }
        }
        if ($observationPerKunci === []) {
            throw new \DomainException('Tidak ada nilai penilaian valid untuk dikirim.');
        }

        $hasilPerItem = $this->kirimPerItem($petaIdObservationPenilaian, $observationPerKunci,
            fn(array $observation) => (string) ($this->createObservation($observation)['id'] ?? ''),
            fn(array $petaIdObservationPenilaian, array $sidikPerKunci) => $konteks->simpan(['penilaianIdPerItem' => $petaIdObservationPenilaian,
                'penilaianObservationIds' => array_values($petaIdObservationPenilaian), 'penilaianSidikPerItem' => $sidikPerKunci]),
            (array) $konteks->satuSehat('penilaianSidikPerItem', []));

        if ($hasilPerItem['jumlahBaru'] + $hasilPerItem['jumlahDiperbarui'] === 0) {
            if ($hasilPerItem['tanpaIdList'] !== []) {
                throw new \RuntimeException('SATUSEHAT tidak mengembalikan id Observation.');
            }

            return HasilKirim::sudahTerkirim('Semua penilaian sudah terkirim.');
        }

        return HasilKirim::sukses('Penilaian berhasil dikirim (' . $this->ringkasPerItem($hasilPerItem, 'observation') . ').');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada penilaian risiko jatuh maupun gizi — Kirim akan ditolak sampai salah satunya diisi.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $dataKunjunganRi = $konteks->dataKunjungan;
        $pratinjauPenilaianList = [];

        foreach ($this->entriResikoJatuhList($dataKunjunganRi) as $urutanResikoJatuh => $entriResikoJatuh) {
            $skor = $entriResikoJatuh['skor'] ?? ($entriResikoJatuh['totalSkor'] ?? null);
            $kategoriResikoJatuh = $entriResikoJatuh['kategori'] ?? ($entriResikoJatuh['hasil'] ?? '');
            $pratinjauPenilaianList[] = [
                'label' => 'Risiko jatuh ' . ($urutanResikoJatuh + 1),
                'nilai' => trim(($skor !== null ? 'skor ' . $skor : '') . ($kategoriResikoJatuh !== '' ? ' · ' . $kategoriResikoJatuh : '')) ?: '(nilai kosong)',
                'ket' => trim((string) ($entriResikoJatuh['waktuPemeriksaan'] ?? ($entriResikoJatuh['tglPenilaian'] ?? ''))),
            ];
        }

        foreach ($this->entriGiziList($dataKunjunganRi) as $urutanGizi => $entriGizi) {
            $beratBadan = $entriGizi['beratBadan'] ?? ($entriGizi['bb'] ?? null);
            $tinggiBadan = $entriGizi['tinggiBadan'] ?? ($entriGizi['tb'] ?? null);
            $indeksMassaTubuh = $entriGizi['imt'] ?? null;
            $ukuranGiziList = [];
            if (!empty($beratBadan)) {
                $ukuranGiziList[] = "BB {$beratBadan} kg";
            }
            if (!empty($tinggiBadan)) {
                $ukuranGiziList[] = "TB {$tinggiBadan} cm";
            }
            if (!empty($indeksMassaTubuh)) {
                $ukuranGiziList[] = "IMT {$indeksMassaTubuh}";
            }
            $pratinjauPenilaianList[] = [
                'label' => 'Gizi ' . ($urutanGizi + 1),
                'nilai' => implode(' · ', $ukuranGiziList) ?: '(nilai kosong)',
                'ket' => trim((string) ($entriGizi['waktuPemeriksaan'] ?? ($entriGizi['tglPenilaian'] ?? ''))),
            ];
        }

        return $pratinjauPenilaianList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $dataKunjunganRi = $konteks->dataKunjungan;
        $jumlahTerkirim = count((array) $konteks->satuSehat('penilaianObservationIds', []));
        $jumlahResikoJatuh = count($this->entriResikoJatuhList($dataKunjunganRi));
        $jumlahGizi = count($this->entriGiziList($dataKunjunganRi));

        $catatanList = [];
        if ($jumlahResikoJatuh > 0 || $jumlahGizi > 0) {
            $catatanList[] = KeadaanKartu::catatan("{$jumlahResikoJatuh} risiko jatuh, {$jumlahGizi} gizi.");
        }
        if ($jumlahTerkirim > 0) {
            $catatanList[] = KeadaanKartu::catatan("{$jumlahTerkirim} terkirim", 'sukses');
        }

        return new KeadaanKartu(
            terkirim: $jumlahTerkirim > 0,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $jumlahTerkirim > 0 ? 'Terkirim' : 'Kirim',
            catatanList: $catatanList,
        );
    }

    // ───────────────────────────────────────── data EMR ─────────────────────────────────────────

    /**
     * Hanya DAFTAR entri. Format lama = satu objek template skala (label + skor 0, bukan penilaian sungguhan) —
     * diabaikan; dulu ikut di-loop & pratinjau gagal ("string + int" pada indeks).
     *
     * @return list<array>
     */
    private function entriResikoJatuhList(array $dataKunjunganRi): array
    {
        $entriList = $dataKunjunganRi['penilaian']['resikoJatuh'] ?? [];

        return is_array($entriList) && array_is_list($entriList) ? $entriList : [];
    }

    /** @return list<array> idem entriResikoJatuhList(), untuk gizi. */
    private function entriGiziList(array $dataKunjunganRi): array
    {
        $entriList = $dataKunjunganRi['penilaian']['gizi'] ?? [];

        return is_array($entriList) && array_is_list($entriList) ? $entriList : [];
    }

    /** Subject/encounter/performer/waktu untuk satu entri. Waktu entri kosong → tanggal masuk RI (bukan jam sekarang). */
    private function payloadDasar(array $entriPenilaian, array $dataKunjunganRi, string $ihsPasien, string $encounterId, string $ihsDpjp): array
    {
        $waktuPenilaian = trim((string) ($entriPenilaian['tglPenilaian'] ?? ''));
        $tanggalPenilaian = $waktuPenilaian !== ''
            ? $this->sumberDataRi->tanggal($waktuPenilaian, 'Tanggal penilaian')
            : $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)');

        return [
            'patientId'     => $ihsPasien,
            'encounterId'   => $encounterId,
            'performerId'   => $ihsDpjp,
            'effectiveDate' => $tanggalPenilaian->toIso8601String(),
        ];
    }
}
