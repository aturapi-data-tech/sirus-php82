<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Observation (skala nyeri per penilaian + tingkat kesadaran)
// │ Jalur       : UGD
// │ Arah data   : datadaftarugd_json.penilaian.nyeri[] (multi-entri, bentuk lama & baru bercampur → WAJIB lewat
// │               NyeriOptions::daftarEntri()) · screening.kesadaran (LIMA pilihan khas UGD, seluruhnya dikirim
// │               sebagai teks — belum ada padanan SNOMED) — kode di C03ObservationNyeriKesadaran
// │ Menunjuk ke : Patient · Encounter · Practitioner (performer = Perawat Penerima (cadangan dokter UGD))
// │ Urutan kirim: sesudah penilaian
// │ Simpan key  : satusehat.nyeriKesadaranObservationIds (list id, dibaca langkah lain) · nyeriKesadaranIdPerItem ·
// │               nyeriKesadaranSidikPerItem
// │ Dipakai oleh: kartu umum (jalur UGD)
// │ Catatan     : dipindah dari kartu Volt ugd/satu-sehat/⚡kirim-nyeri-kesadaran (2026-12-20). Skala tanpa contoh
// │               resmi (VAS, FLACC, BPS, CPOT, PAINAD) sengaja TIDAK dikirim — jumlahnya dimunculkan di kartu & pesan.
// │               GCS TIDAK ikut (EMR UGD tak punya penilaian GCS umum). Beda dari RJ: kesadaran hanya dari skrining
// │               (C03::kesadaran, bukan kesadaranRj). Tambahan model langkah: peta per item + sidik ("Kirim Update");
// │               data lama (nyeriKesadaranObservationIds tanpa peta) = sudah terkirim, tidak dikirim ulang.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ObservationTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Support\Options\NyeriOptions;
use App\Support\Terminologi\C03ObservationNyeriKesadaran;

/**
 * Skala Nyeri UGD (waktu = tglPenilaian entri, cadangan rj_date) + Tingkat Kesadaran skrining (waktu = rj_date).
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
        return 'Skala nyeri per penilaian dan tingkat kesadaran dari skrining awal.';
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
        $kesadaranSkrining = $this->kesadaranSkrining($dataKunjunganUgd);
        if (empty($entriNyeriList) && $kesadaranSkrining === '') {
            throw new \DomainException('Tidak ada data Skala Nyeri maupun Tingkat Kesadaran.');
        }

        // Kunci item STABIL: `nyeri|{tglPenilaian}|{kode}` per entri penilaian, `kesadaran|{kode}` per kunjungan.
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
        // Kesadaran diambil dari skrining awal, jadi waktunya mengikuti kunjungan.
        foreach (C03ObservationNyeriKesadaran::kesadaran($kesadaranSkrining) as $observation) {
            $observationPerKunci[$this->kunciUnik('kesadaran|' . $this->kodeObservation($observation), $jumlahPerKunci)]
                = array_merge($this->payloadDasar('', $dataKunjunganUgd, $ihsPasien, $encounterId, $ihsPerawatPenerima), $observation);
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

            return HasilKirim::sudahTerkirim('Semua nyeri & kesadaran sudah terkirim.' . $catatanDilewati);
        }

        $pesanHasilKirimNyeriKesadaran = 'Nyeri & kesadaran terkirim (' . $this->ringkasPerItem($hasilPerItem, 'observation') . ').' . $catatanDilewati;

        return $skalaDilewati === [] ? HasilKirim::sukses($pesanHasilKirimNyeriKesadaran) : HasilKirim::peringatan($pesanHasilKirimNyeriKesadaran);
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada penilaian nyeri maupun tingkat kesadaran skrining — Kirim akan ditolak sampai salah satunya diisi.';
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

        $kesadaranSkrining = $this->kesadaranSkrining($dataKunjunganUgd);
        if ($kesadaranSkrining !== '') {
            $pratinjauNyeriKesadaranUgdList[] = ['label' => 'Tingkat kesadaran', 'nilai' => $kesadaranSkrining, 'ket' => ''];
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
        $adaKesadaran = $this->kesadaranSkrining($dataKunjunganUgd) !== '';

        $catatanList = [];
        if ($nyeriSiap > 0 || $adaKesadaran) {
            $catatanList[] = KeadaanKartu::catatan($nyeriSiap . ' nyeri' . ($adaKesadaran ? ', 1 kesadaran' : '') . '.');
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

    /** Tingkat kesadaran skrining UGD: 'Sadar Penuh' | 'Tampak Mengantuk' | 'Gelisah' | 'Bicara Tidak Jelas' | 'Tidak Ada Respons'. */
    private function kesadaranSkrining(array $dataKunjunganUgd): string
    {
        return trim((string) ($dataKunjunganUgd['screening']['kesadaran'] ?? ''));
    }

    /** Kode utama Observation (LOINC/SNOMED) untuk kunci peta per item. */
    private function kodeObservation(array $observation): string
    {
        return (string) ($observation['code']['code'] ?? ($observation['code']['coding'][0]['code'] ?? ''));
    }

    /** Subject/encounter/performer/waktu. Waktu kosong → rj_date (bukan jam sekarang). */
    private function payloadDasar(string $waktuPenilaian, array $dataKunjunganUgd, string $ihsPasien, string $encounterId, string $ihsPerawatPenerima): array
    {
        $waktuPenilaian = trim($waktuPenilaian);
        $tanggalPemeriksaan = $waktuPenilaian !== ''
            ? $this->sumberDataUgd->tanggal($waktuPenilaian, 'Tanggal penilaian nyeri')
            : $this->sumberDataUgd->tanggal((string) ($dataKunjunganUgd['rjDate'] ?? ''), 'Tanggal masuk UGD (rj_date)');

        return [
            'patientId'     => $ihsPasien,
            'encounterId'   => $encounterId,
            'performerId'   => $ihsPerawatPenerima,
            'effectiveDate' => $tanggalPemeriksaan->toIso8601String(),
        ];
    }
}
