<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Observation (survey: risiko jatuh & gizi)
// │ Jalur       : RJ
// │ Arah data   : penilaian.resikoJatuh[] & penilaian.gizi[] (MULTI-ENTRI; format lama = objek template,
// │               diabaikan) → C05ObservationPenilaian (pemetaan LOINC dipakai bareng RJ/RI/UGD);
// │               waktu = tglPenilaian entri, cadangan jam daftar
// │ Menunjuk ke : Patient · Encounter · Practitioner (performer = Perawat Penerima, cadangan dokter poli)
// │ Urutan kirim: sesudah clinical-impression
// │ Simpan key  : satusehat.penilaianObservationIds (list id; sekali kirim)
// │ Dipakai oleh: kartu umum (modal SATUSEHAT RJ + layar Coding SATUSEHAT mode pratinjau)
// │ Catatan     : mayoritas entri RJ tanpa skala (dijawab "Tidak berisiko") → helper melewatinya;
// │               0 terkirim itu wajar.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ObservationTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Support\Terminologi\C05ObservationPenilaian;

/**
 * Penilaian RJ — Risiko Jatuh + Gizi, tiap entri ber-skala jadi Observation. Sekali terkirim tidak dikirim ulang.
 * Galat di tengah jalan diteruskan ke MesinKirim tanpa menyimpan apa pun.
 */
class PenilaianRj extends LangkahKirim
{
    use ObservationTrait;

    public function __construct(private SumberDataRj $sumberDataRj) {}

    public function nama(): string
    {
        return 'penilaian';
    }

    public function judul(): string
    {
        return 'Penilaian';
    }

    public function keterangan(): string
    {
        return 'Risiko jatuh (skor & kategori) dan gizi (BB, TB, IMT).';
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
        $data = $konteks->dataKunjungan;
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $petaId = (array) $konteks->satuSehat('penilaianIdPerItem', []);
        if ($petaId === [] && !empty($konteks->satuSehat('penilaianObservationIds'))) {
            // Dikirim sebelum peta per item ada: tak bisa dipastikan entri mana yang sudah berangkat.
            return HasilKirim::sudahTerkirim('Penilaian sudah pernah dikirim.');
        }

        $ihsPasien = $this->sumberDataRj->ihsPasien($data) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsPerawat = $this->sumberDataRj->ihsPerawatAtauDokter($data);

        $entriResikoJatuhList = $this->entriResikoJatuhList($data);
        $entriGiziList = $this->entriGiziList($data);
        if (empty($entriResikoJatuhList) && empty($entriGiziList)) {
            throw new \DomainException('Tidak ada data Penilaian (risiko jatuh / gizi).');
        }

        // Kunci item STABIL: `resikoJatuh|{waktu penilaian}|{kode}` / `gizi|{waktu penilaian}|{kode}`.
        $observationPerKunci = [];
        $jumlahPerKunci = [];
        foreach (['resikoJatuh' => $entriResikoJatuhList, 'gizi' => $entriGiziList] as $jenisPenilaian => $entriList) {
            foreach ($entriList as $entri) {
                $payloadDasar = $this->payloadDasar($entri, $data, $ihsPasien, $encounterId, $ihsPerawat);
                $observationList = $jenisPenilaian === 'resikoJatuh' ? C05ObservationPenilaian::resikoJatuh($entri) : C05ObservationPenilaian::gizi($entri);
                $waktuPenilaian = trim((string) ($entri['waktuPemeriksaan'] ?? ($entri['tglPenilaian'] ?? '')));
                foreach ($observationList as $observation) {
                    $kode = (string) ($observation['code']['code'] ?? ($observation['code']['coding'][0]['code'] ?? ''));
                    $observationPerKunci[$this->kunciUnik("{$jenisPenilaian}|{$waktuPenilaian}|{$kode}", $jumlahPerKunci)]
                        = array_merge($payloadDasar, $observation);
                }
            }
        }
        if ($observationPerKunci === []) {
            // Wajar kosong: entri tanpa skala (jawaban "Tidak berisiko") sengaja dilewati.
            return HasilKirim::dilewati('Tidak ada penilaian ber-skala untuk dikirim (entri tanpa skala dilewati).');
        }

        $hasilPerItem = $this->kirimPerItem($petaId, $observationPerKunci,
            fn(array $observation) => (string) ($this->createObservation($observation)['id'] ?? ''),
            fn(array $petaId, array $sidikPerKunci) => $konteks->simpan(['penilaianIdPerItem' => $petaId,
                'penilaianObservationIds' => array_values($petaId), 'penilaianSidikPerItem' => $sidikPerKunci]),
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
        $data = $konteks->dataKunjungan;
        $barisList = [];

        foreach ($this->entriResikoJatuhList($data) as $urutan => $entriResikoJatuh) {
            $skor = $entriResikoJatuh['skor'] ?? ($entriResikoJatuh['totalSkor'] ?? null);
            $kategori = $entriResikoJatuh['kategori'] ?? ($entriResikoJatuh['hasil'] ?? '');
            $barisList[] = [
                'label' => 'Risiko jatuh ' . ($urutan + 1),
                'nilai' => trim(($skor !== null ? 'skor ' . $skor : '') . ($kategori !== '' ? ' · ' . $kategori : '')) ?: '(nilai kosong)',
                'ket' => trim((string) ($entriResikoJatuh['waktuPemeriksaan'] ?? ($entriResikoJatuh['tglPenilaian'] ?? ''))),
            ];
        }

        foreach ($this->entriGiziList($data) as $urutan => $entriGizi) {
            $beratBadan = $entriGizi['beratBadan'] ?? ($entriGizi['bb'] ?? null);
            $tinggiBadan = $entriGizi['tinggiBadan'] ?? ($entriGizi['tb'] ?? null);
            $indeksMassaTubuh = $entriGizi['imt'] ?? null;
            $isiList = [];
            if (!empty($beratBadan)) {
                $isiList[] = "BB {$beratBadan} kg";
            }
            if (!empty($tinggiBadan)) {
                $isiList[] = "TB {$tinggiBadan} cm";
            }
            if (!empty($indeksMassaTubuh)) {
                $isiList[] = "IMT {$indeksMassaTubuh}";
            }
            $barisList[] = [
                'label' => 'Gizi ' . ($urutan + 1),
                'nilai' => implode(' · ', $isiList) ?: '(nilai kosong)',
                'ket' => trim((string) ($entriGizi['waktuPemeriksaan'] ?? ($entriGizi['tglPenilaian'] ?? ''))),
            ];
        }

        return $barisList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $data = $konteks->dataKunjungan;
        $jumlahTerkirim = count((array) $konteks->satuSehat('penilaianObservationIds', []));
        $jumlahResikoJatuh = count($this->entriResikoJatuhList($data));
        $jumlahGizi = count($this->entriGiziList($data));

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
    private function entriResikoJatuhList(array $dataDaftarPoliRJ): array
    {
        $entriList = $dataDaftarPoliRJ['penilaian']['resikoJatuh'] ?? [];

        return is_array($entriList) && array_is_list($entriList) ? $entriList : [];
    }

    /** @return list<array> idem entriResikoJatuhList(), untuk gizi. */
    private function entriGiziList(array $dataDaftarPoliRJ): array
    {
        $entriList = $dataDaftarPoliRJ['penilaian']['gizi'] ?? [];

        return is_array($entriList) && array_is_list($entriList) ? $entriList : [];
    }

    /** Subject/encounter/performer/waktu untuk satu entri. Waktu entri kosong → jam daftar (bukan jam sekarang). */
    private function payloadDasar(array $entri, array $dataDaftarPoliRJ, string $ihsPasien, string $encounterId, string $ihsPerawat): array
    {
        $waktuPenilaian = trim((string) ($entri['tglPenilaian'] ?? ''));
        $tanggalPenilaian = $waktuPenilaian !== ''
            ? $this->sumberDataRj->tanggal($waktuPenilaian, 'Tanggal penilaian')
            : $this->sumberDataRj->tanggal((string) ($dataDaftarPoliRJ['rjDate'] ?? ''), 'Tanggal kunjungan');

        return [
            'patientId'     => $ihsPasien,
            'encounterId'   => $encounterId,
            'performerId'   => $ihsPerawat,
            'effectiveDate' => $tanggalPenilaian->toIso8601String(),
        ];
    }
}
