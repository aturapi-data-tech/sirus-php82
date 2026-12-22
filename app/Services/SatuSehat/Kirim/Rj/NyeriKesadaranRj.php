<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Observation (skala nyeri per penilaian + tingkat kesadaran)
// │ Jalur       : RJ
// │ Arah data   : penilaian.nyeri[] (multi-entri, bentuk lama & baru bercampur → WAJIB lewat
// │               NyeriOptions::daftarEntri()) · pemeriksaan.tandaVital.tingkatKesadaran (AVPU), cadangan
// │               screening.kesadaran — kode di C03ObservationNyeriKesadaran (koleksi Postman resmi)
// │ Menunjuk ke : Patient · Encounter · Practitioner (performer = Perawat Penerima, cadangan dokter poli)
// │ Urutan kirim: sesudah penilaian
// │ Simpan key  : satusehat.nyeriKesadaranObservationIds (list id; sekali kirim)
// │ Dipakai oleh: kartu umum (modal SATUSEHAT RJ + layar Coding SATUSEHAT mode pratinjau)
// │ Catatan     : skala tanpa contoh resmi (VAS, FLACC, BPS, CPOT, PAINAD) sengaja TIDAK dikirim — jumlahnya
// │               dimunculkan di kartu & pesan ("yang tak terkirim wajib dilaporkan"). GCS TIDAK ikut: field
// │               'gcs' EMR RJ milik blok penunjang EMG, bukan penilaian kesadaran umum.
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
 * Skala Nyeri (waktu = tglPenilaian entri, cadangan jam daftar) + Tingkat Kesadaran (waktu = jam daftar).
 * Sekali terkirim tidak dikirim ulang. Galat di tengah jalan diteruskan ke MesinKirim tanpa menyimpan apa pun.
 */
class NyeriKesadaranRj extends LangkahKirim
{
    use ObservationTrait;

    public function __construct(private SumberDataRj $sumberDataRj) {}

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
        return 'Skala nyeri per penilaian dan tingkat kesadaran (Pemeriksaan, cadangan skrining awal).';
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
        $dataKunjunganRj = $konteks->dataKunjungan;
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $petaIdObservationNyeriKesadaran = (array) $konteks->satuSehat('nyeriKesadaranIdPerItem', []);
        if ($petaIdObservationNyeriKesadaran === [] && !empty($konteks->satuSehat('nyeriKesadaranObservationIds'))) {
            // Dikirim sebelum peta per item ada: tak bisa dipastikan entri mana yang sudah berangkat.
            return HasilKirim::sudahTerkirim('Nyeri & kesadaran sudah pernah dikirim.');
        }

        $ihsPasien = $this->sumberDataRj->ihsPasien($dataKunjunganRj) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsPerawat = $this->sumberDataRj->ihsPerawatAtauDokter($dataKunjunganRj);

        $entriNyeriList = NyeriOptions::daftarEntri($dataKunjunganRj['penilaian']['nyeri'] ?? []);
        // Kesadaran: tingkat kesadaran PEMERIKSAAN (AVPU) dulu, skrining awal sebagai cadangan.
        $tingkatKesadaran = trim((string) ($dataKunjunganRj['pemeriksaan']['tandaVital']['tingkatKesadaran'] ?? ''));
        $kesadaranSkrining = trim((string) ($dataKunjunganRj['screening']['kesadaran'] ?? ''));
        if (empty($entriNyeriList) && $kesadaranSkrining === '' && $tingkatKesadaran === '') {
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
            $payloadDasar = $this->payloadDasar($tglPenilaian, $dataKunjunganRj, $ihsPasien, $encounterId, $ihsPerawat);
            foreach ($observationList as $observation) {
                $observationPerKunci[$this->kunciUnik("nyeri|{$tglPenilaian}|" . $this->kodeObservation($observation), $jumlahPerKunci)]
                    = array_merge($payloadDasar, $observation);
            }
        }
        // Waktu kesadaran mengikuti kunjungan.
        foreach (C03ObservationNyeriKesadaran::kesadaranRj($tingkatKesadaran, $kesadaranSkrining) as $observation) {
            $observationPerKunci[$this->kunciUnik('kesadaran|' . $this->kodeObservation($observation), $jumlahPerKunci)]
                = array_merge($this->payloadDasar('', $dataKunjunganRj, $ihsPasien, $encounterId, $ihsPerawat), $observation);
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

    /** Kode utama Observation (LOINC/SNOMED) untuk kunci peta per item. */
    private function kodeObservation(array $observation): string
    {
        return (string) ($observation['code']['code'] ?? ($observation['code']['coding'][0]['code'] ?? ''));
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada penilaian nyeri maupun tingkat kesadaran — Kirim akan ditolak sampai salah satunya diisi.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $dataKunjunganRj = $konteks->dataKunjungan;
        $pratinjauNyeriKesadaranList = [];

        foreach (NyeriOptions::daftarEntri($dataKunjunganRj['penilaian']['nyeri'] ?? []) as $urutanEntriNyeri => $entriNyeri) {
            $nodeNyeri = $entriNyeri['nyeri'] ?? [];
            $kodeSkala = (string) ($nodeNyeri['nyeriMetode']['nyeriMetode'] ?? '');
            $skor = $nodeNyeri['nyeriMetode']['nyeriMetodeScore'] ?? null;
            $akanTerkirim = C03ObservationNyeriKesadaran::nyeri($entriNyeri) !== [];

            $pratinjauNyeriKesadaranList[] = [
                'label' => 'Nyeri ' . ($urutanEntriNyeri + 1) . ($kodeSkala !== '' ? ' (' . $kodeSkala . ')' : ''),
                'nilai' => $akanTerkirim
                    ? 'skor ' . $skor
                    : ($kodeSkala !== '' && !C03ObservationNyeriKesadaran::skalaDidukung($kodeSkala)
                        ? '(skala ' . $kodeSkala . ' belum punya kode resmi — dilewati)'
                        : '(tidak dikirim)'),
                'ket' => trim((string) ($entriNyeri['tglPenilaian'] ?? '')),
            ];
        }

        // Sama dengan kirim(): kesadaran pemeriksaan (AVPU) dulu, skrining sebagai cadangan.
        $kesadaran = $this->kesadaran($dataKunjunganRj);
        if ($kesadaran !== '') {
            $pratinjauNyeriKesadaranList[] = ['label' => 'Tingkat kesadaran', 'nilai' => $kesadaran, 'ket' => ''];
        }

        return $pratinjauNyeriKesadaranList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $dataKunjunganRj = $konteks->dataKunjungan;
        $jumlahTerkirim = count((array) $konteks->satuSehat('nyeriKesadaranObservationIds', []));

        $nyeriSiap = 0;
        $nyeriDilewati = 0;
        foreach (NyeriOptions::daftarEntri($dataKunjunganRj['penilaian']['nyeri'] ?? []) as $entriNyeri) {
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
        $adaKesadaran = $this->kesadaran($dataKunjunganRj) !== '';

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

    /** Tingkat kesadaran pemeriksaan (AVPU) dulu, skrining awal sebagai cadangan. */
    private function kesadaran(array $dataDaftarPoliRJ): string
    {
        return trim((string) ($dataDaftarPoliRJ['pemeriksaan']['tandaVital']['tingkatKesadaran'] ?? ''))
            ?: trim((string) ($dataDaftarPoliRJ['screening']['kesadaran'] ?? ''));
    }

    /** Subject/encounter/performer/waktu. Waktu kosong → jam daftar (bukan jam sekarang). */
    private function payloadDasar(string $waktuPenilaian, array $dataDaftarPoliRJ, string $ihsPasien, string $encounterId, string $ihsPerawat): array
    {
        $waktuPenilaian = trim($waktuPenilaian);
        $tanggalPemeriksaan = $waktuPenilaian !== ''
            ? $this->sumberDataRj->tanggal($waktuPenilaian, 'Tanggal penilaian nyeri')
            : $this->sumberDataRj->tanggal((string) ($dataDaftarPoliRJ['rjDate'] ?? ''), 'Tanggal kunjungan');

        return [
            'patientId'     => $ihsPasien,
            'encounterId'   => $encounterId,
            'performerId'   => $ihsPerawat,
            'effectiveDate' => $tanggalPemeriksaan->toIso8601String(),
        ];
    }
}
