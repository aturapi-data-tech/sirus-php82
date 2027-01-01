<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Observation (skala nyeri per penilaian + tingkat kesadaran + GCS)
// │ Jalur       : UGD
// │ Arah data   : datadaftarugd_json.penilaian.nyeri[] (multi-entri, bentuk lama & baru bercampur → WAJIB lewat
// │               NyeriOptions::daftarEntri()) · kesadaran: pemeriksaan.tandaVital.tingkatKesadaran → disability →
// │               screening.kesadaran (LIMA pilihan khas UGD, teks tanpa SNOMED) · GCS: pemeriksaan.tandaVital.e/v/m
// │               — kode di C03ObservationNyeriKesadaran
// │ Menunjuk ke : Patient · Encounter · Practitioner (performer = Perawat Penerima (cadangan dokter UGD); kesadaran dari
// │               Pemeriksaan & GCS = perawat TTD-E Pemeriksaan, cadangan Perawat Penerima)
// │ Urutan kirim: sesudah penilaian
// │ Simpan key  : satusehat.nyeriKesadaranObservationIds (list id, dibaca langkah lain) · nyeriKesadaranIdPerItem ·
// │               nyeriKesadaranSidikPerItem
// │ Dipakai oleh: kartu umum (jalur UGD)
// │ Catatan     : dipindah dari kartu Volt ugd/satu-sehat/⚡kirim-nyeri-kesadaran (2026-12-20). Skala tanpa contoh
// │               resmi (VAS, FLACC, BPS, CPOT, PAINAD) sengaja TIDAK dikirim — jumlahnya dimunculkan di kartu & pesan.
// │               GCS dikirim paling akhir: bila kodenya ditolak, nyeri & kesadaran sudah tersimpan. GCS
// │               Observasi Lanjutan dikirim langkah observation (ObservationUgd).
// │               Tambahan model langkah: peta per item + sidik ("Kirim Update");
// │               data lama (nyeriKesadaranObservationIds tanpa peta) = sudah terkirim, tidak dikirim ulang.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ObservationTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Support\IhsPetugas;
use App\Support\Options\NyeriOptions;
use App\Support\Terminologi\C03ObservationNyeriKesadaran;

/**
 * Skala Nyeri UGD (waktu = tglPenilaian entri, cadangan rj_date) + Tingkat Kesadaran & GCS
 * (waktu = Waktu Pemeriksaan tanda vital, cadangan rj_date; kesadaran dari skrining = rj_date).
 * Hanya item yang belum terkirim (atau isinya berubah) yang dikirim.
 */
class NyeriKesadaranUgd extends LangkahKirim
{
    use ObservationTrait;

    public function __construct(private SumberDataUgd $sumberDataUgd) {}

    public function nama(): string
    {
        return 'nyeri-kesadaran';
    }

    public function judul(): string
    {
        return 'Nyeri & Kesadaran';
    }

    public function keterangan(): string
    {
        return 'Skala nyeri per penilaian, tingkat kesadaran, dan GCS dari Pemeriksaan.';
    }

    /** Ber-sidik per item; kirim() hanya membaca sampai titik kirim → kartu bisa menandai "Kirim Update". */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['nyeriKesadaranObservationIds', 'nyeriKesadaranIdPerItem', 'nyeriKesadaranSidikPerItem'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $petaIdObservationNyeriKesadaran = (array) $konteks->satuSehat('nyeriKesadaranIdPerItem', []);
        if ($petaIdObservationNyeriKesadaran === [] && !empty($konteks->satuSehat('nyeriKesadaranObservationIds'))) {
            // Dikirim kartu lama (sebelum peta per item ada): tak bisa dipastikan entri mana yang sudah berangkat.
            return HasilKirim::sudahTerkirim('Nyeri & kesadaran sudah pernah dikirim.');
        }

        $ihsPasien = $this->sumberDataUgd->ihsPasien($dataKunjunganUgd) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsPerawatPenerima = $this->sumberDataUgd->ihsPerawatPenerimaAtauDokter($dataKunjunganUgd);

        $entriNyeriList = NyeriOptions::daftarEntri($dataKunjunganUgd['penilaian']['nyeri'] ?? []);
        $tandaVital = $this->tandaVital($dataKunjunganUgd);
        $observationKesadaranList = $this->observationKesadaran($dataKunjunganUgd);
        $observationGcsList = C03ObservationNyeriKesadaran::gcs($tandaVital);
        if (empty($entriNyeriList) && $observationKesadaranList === [] && $observationGcsList === []) {
            throw new \DomainException('Tidak ada data Skala Nyeri, Tingkat Kesadaran, maupun GCS.');
        }

        // Kunci item STABIL: `nyeri|{tglPenilaian}|{kode}` per entri penilaian, `kesadaran|{kode}` & `gcs|{kode}` per kunjungan.
        $observationPerKunci = [];
        $jumlahPerKunci = [];
        $skalaDilewati = [];
        foreach ($entriNyeriList as $entriNyeri) {
            $observationList = C03ObservationNyeriKesadaran::nyeri($entriNyeri);
            if ($observationList === []) {
                $kodeSkala = (string) ($entriNyeri['nyeri']['nyeriMetode']['nyeriMetode'] ?? '');
                if ($kodeSkala !== '' && !C03ObservationNyeriKesadaran::skalaDidukung($kodeSkala)) {
                    $skalaDilewati[$kodeSkala] = true;
                }
                continue;
            }
            $tglPenilaian = (string) ($entriNyeri['tglPenilaian'] ?? '');
            $payloadDasar = $this->payloadDasar($tglPenilaian, $dataKunjunganUgd, $ihsPasien, $encounterId, $ihsPerawatPenerima);
            foreach ($observationList as $observation) {
                $observationPerKunci[$this->kunciUnik("nyeri|{$tglPenilaian}|" . $this->kodeObservation($observation), $jumlahPerKunci)]
                    = array_merge($payloadDasar, $observation);
            }
        }
        // Kesadaran & GCS dari Pemeriksaan: waktu & perawat pemeriksanya sama dengan tanda vital (ObservationUgd).
        // Kesadaran dari skrining: waktunya mengikuti kunjungan, pelaksananya Perawat Penerima.
        $dariPemeriksaan = C03ObservationNyeriKesadaran::kesadaranUgdDariPemeriksaan($tandaVital);
        $payloadPemeriksaan = $dariPemeriksaan || $observationGcsList !== [] ? $this->payloadDasar(
            (string) ($tandaVital['waktuPemeriksaan'] ?? ''), $dataKunjunganUgd, $ihsPasien, $encounterId,
            IhsPetugas::dariKodeUser((string) ($tandaVital['perawatPemeriksaCode'] ?? '')) ?: $ihsPerawatPenerima,
            'Waktu Pemeriksaan (tanda vital UGD)') : [];
        foreach ($observationKesadaranList as $observation) {
            $observationPerKunci[$this->kunciUnik('kesadaran|' . $this->kodeObservation($observation), $jumlahPerKunci)]
                = array_merge($dariPemeriksaan ? $payloadPemeriksaan
                    : $this->payloadDasar('', $dataKunjunganUgd, $ihsPasien, $encounterId, $ihsPerawatPenerima), $observation);
        }
        foreach ($observationGcsList as $observation) {
            $observationPerKunci[$this->kunciUnik('gcs|' . $this->kodeObservation($observation), $jumlahPerKunci)]
                = array_merge($payloadPemeriksaan, $observation);
        }

        $catatanDilewati = $skalaDilewati === [] ? ''
            : ' ' . count($skalaDilewati) . ' skala dilewati (' . implode(', ', array_keys($skalaDilewati)) . ') — belum ada kode resmi SATUSEHAT.';
        if ($observationPerKunci === []) {
            return HasilKirim::dilewati('Tidak ada yang bisa dikirim.' . $catatanDilewati);
        }

        $hasilPerItem = $this->kirimPerItem($petaIdObservationNyeriKesadaran, $observationPerKunci,
            fn(array $observation) => (string) ($this->createObservation($observation)['id'] ?? ''),
            fn(array $petaIdObservationNyeriKesadaran, array $sidikPerKunci) => $konteks->simpan(['nyeriKesadaranIdPerItem' => $petaIdObservationNyeriKesadaran,
                'nyeriKesadaranObservationIds' => array_values($petaIdObservationNyeriKesadaran), 'nyeriKesadaranSidikPerItem' => $sidikPerKunci]),
            (array) $konteks->satuSehat('nyeriKesadaranSidikPerItem', []));

        if ($hasilPerItem['jumlahBaru'] + $hasilPerItem['jumlahDiperbarui'] === 0) {
            if ($hasilPerItem['tanpaIdList'] !== []) {
                throw new \RuntimeException('SATUSEHAT tidak mengembalikan id Observation.' . $catatanDilewati);
            }

            return HasilKirim::sudahTerkirim('Semua nyeri, kesadaran & GCS sudah terkirim.' . $catatanDilewati);
        }

        $pesanHasilKirimNyeriKesadaran = 'Nyeri, kesadaran & GCS terkirim (' . $this->ringkasPerItem($hasilPerItem, 'observation') . ').' . $catatanDilewati;

        return $skalaDilewati === [] ? HasilKirim::sukses($pesanHasilKirimNyeriKesadaran) : HasilKirim::peringatan($pesanHasilKirimNyeriKesadaran);
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada penilaian nyeri, tingkat kesadaran, maupun GCS — Kirim akan ditolak sampai salah satunya diisi.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $pratinjauNyeriKesadaranUgdList = [];

        foreach (NyeriOptions::daftarEntri($dataKunjunganUgd['penilaian']['nyeri'] ?? []) as $urutanEntriNyeri => $entriNyeri) {
            $nodeNyeri = $entriNyeri['nyeri'] ?? [];
            $kodeSkala = (string) ($nodeNyeri['nyeriMetode']['nyeriMetode'] ?? '');
            $skor = $nodeNyeri['nyeriMetode']['nyeriMetodeScore'] ?? null;
            $akanTerkirim = C03ObservationNyeriKesadaran::nyeri($entriNyeri) !== [];

            $pratinjauNyeriKesadaranUgdList[] = [
                'label' => 'Nyeri ' . ($urutanEntriNyeri + 1) . ($kodeSkala !== '' ? ' (' . $kodeSkala . ')' : ''),
                'nilai' => $akanTerkirim
                    ? 'skor ' . $skor
                    : ($kodeSkala !== '' && !C03ObservationNyeriKesadaran::skalaDidukung($kodeSkala)
                        ? '(skala ' . $kodeSkala . ' belum punya kode resmi — dilewati)'
                        : '(tidak dikirim)'),
                'ket' => trim((string) ($entriNyeri['tglPenilaian'] ?? '')),
            ];
        }

        $tandaVital = $this->tandaVital($dataKunjunganUgd);
        foreach ($this->observationKesadaran($dataKunjunganUgd) as $observation) {
            $pratinjauNyeriKesadaranUgdList[] = ['label' => 'Tingkat kesadaran', 'nilai' => $observation['valueCodeableConcept']['text'],
                'ket' => C03ObservationNyeriKesadaran::kesadaranUgdDariPemeriksaan($tandaVital) ? 'dari Pemeriksaan' : 'dari Screening'];
        }
        $teksGcs = C03ObservationNyeriKesadaran::teksGcs($tandaVital);
        if ($teksGcs !== '') {
            $pratinjauNyeriKesadaranUgdList[] = ['label' => 'GCS', 'nilai' => $teksGcs, 'ket' => 'LOINC 9269-2'];
        }

        return $pratinjauNyeriKesadaranUgdList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $jumlahTerkirim = count((array) $konteks->satuSehat('nyeriKesadaranObservationIds', []));

        $nyeriSiap = 0;
        $nyeriDilewati = 0;
        foreach (NyeriOptions::daftarEntri($dataKunjunganUgd['penilaian']['nyeri'] ?? []) as $entriNyeri) {
            if (C03ObservationNyeriKesadaran::nyeri($entriNyeri) !== []) {
                $nyeriSiap++;
                continue;
            }
            $kodeSkala = (string) ($entriNyeri['nyeri']['nyeriMetode']['nyeriMetode'] ?? '');
            // Hanya dihitung "dilewati" bila petugas MEMANG memilih skala; entri tanpa skala (dijawab tidak nyeri)
            // bukan kehilangan data.
            if ($kodeSkala !== '' && !C03ObservationNyeriKesadaran::skalaDidukung($kodeSkala)) {
                $nyeriDilewati++;
            }
        }
        $adaKesadaran = $this->observationKesadaran($dataKunjunganUgd) !== [];
        $adaGcs = C03ObservationNyeriKesadaran::gcs($this->tandaVital($dataKunjunganUgd)) !== [];

        $catatanList = [];
        if ($nyeriSiap > 0 || $adaKesadaran || $adaGcs) {
            $catatanList[] = KeadaanKartu::catatan($nyeriSiap . ' nyeri' . ($adaKesadaran ? ', 1 kesadaran' : '') . ($adaGcs ? ', GCS' : '') . '.');
        }
        if ($nyeriDilewati > 0) {
            // Yang tak terkirim tidak boleh hilang diam-diam.
            $catatanList[] = KeadaanKartu::catatan("{$nyeriDilewati} entri memakai skala yang belum punya kode resmi SATUSEHAT — tidak ikut terkirim.", 'peringatan');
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

    // ───────────────────────────────────────── bantuan ─────────────────────────────────────────

    private function tandaVital(array $dataKunjunganUgd): array
    {
        return (array) ($dataKunjunganUgd['pemeriksaan']['tandaVital'] ?? []);
    }

    /** Kesadaran Pemeriksaan, cadangan skrining UGD → 0..1 Observation. */
    private function observationKesadaran(array $dataKunjunganUgd): array
    {
        return C03ObservationNyeriKesadaran::kesadaranUgd($this->tandaVital($dataKunjunganUgd),
            (string) ($dataKunjunganUgd['screening']['kesadaran'] ?? ''));
    }

    /** Kode utama Observation (LOINC/SNOMED) untuk kunci peta per item. */
    private function kodeObservation(array $observation): string
    {
        return (string) ($observation['code']['code'] ?? ($observation['code']['coding'][0]['code'] ?? ''));
    }

    /** Subject/encounter/performer/waktu. Waktu kosong → rj_date (bukan jam sekarang). */
    private function payloadDasar(string $waktuPenilaian, array $dataKunjunganUgd, string $ihsPasien, string $encounterId, string $ihsPelaksana, string $labelWaktu = 'Tanggal penilaian nyeri'): array
    {
        $waktuPenilaian = trim($waktuPenilaian);
        $tanggalPemeriksaan = $waktuPenilaian !== ''
            ? $this->sumberDataUgd->tanggal($waktuPenilaian, $labelWaktu)
            : $this->sumberDataUgd->tanggal((string) ($dataKunjunganUgd['rjDate'] ?? ''), 'Tanggal masuk UGD (rj_date)');

        return [
            'patientId'     => $ihsPasien,
            'encounterId'   => $encounterId,
            'performerId'   => $ihsPelaksana,
            'effectiveDate' => $tanggalPemeriksaan->toIso8601String(),
        ];
    }
}
