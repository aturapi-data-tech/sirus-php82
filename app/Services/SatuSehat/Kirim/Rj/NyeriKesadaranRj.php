<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Observation (skala nyeri per penilaian + tingkat kesadaran)
// │ Jalur       : RJ
// │ Arah data   : penilaian.nyeri[] (multi-entri, bentuk lama & baru bercampur → WAJIB lewat
// │               NyeriOptions::daftarEntri()) · pemeriksaan.tandaVital.tingkatKesadaran (AVPU), cadangan
// │               screening.kesadaran — kode di C03ObservationNyeriKesadaran (koleksi Postman resmi)
// │ Menunjuk ke : Patient · Encounter · Practitioner (performer = dokter, bila ada)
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
        return 'Skala nyeri per penilaian dan tingkat kesadaran dari skrining awal.';
    }

    public function keyMilik(): array
    {
        return ['nyeriKesadaranObservationIds'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $data = $konteks->dataKunjungan;
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw new \DomainException('Kirim Encounter terlebih dahulu.');
        if (!empty($konteks->satuSehat('nyeriKesadaranObservationIds'))) {
            return HasilKirim::info('Nyeri & kesadaran sudah pernah dikirim.');
        }

        $ihsPasien = $this->sumberDataRj->ihsPasien($data) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDokter = $this->sumberDataRj->ihsDokter($data);

        $entriNyeriList = NyeriOptions::daftarEntri($data['penilaian']['nyeri'] ?? []);
        // Kesadaran: tingkat kesadaran PEMERIKSAAN (AVPU) dulu, skrining awal sebagai cadangan.
        $tingkatKesadaran = trim((string) ($data['pemeriksaan']['tandaVital']['tingkatKesadaran'] ?? ''));
        $kesadaranSkrining = trim((string) ($data['screening']['kesadaran'] ?? ''));
        if (empty($entriNyeriList) && $kesadaranSkrining === '' && $tingkatKesadaran === '') {
            throw new \DomainException('Tidak ada data Skala Nyeri maupun Tingkat Kesadaran.');
        }

        $observationIdList = [];
        $skalaDilewati = [];
        $jumlahDikirim = 0;
        // Galat di tengah jalan diteruskan ke MesinKirim TANPA menyimpan id yang terlanjur terbentuk — sama dengan
        // kartu lama (saveResult-nya menyimpan node tanpa daftar id). Menyimpan sebagian akan membuat sisa entri
        // tak pernah terkirim (penjaga "sudah pernah dikirim"); kirim ulang = kirim semua lagi.
        foreach ($entriNyeriList as $entriNyeri) {
            $observationList = C03ObservationNyeriKesadaran::nyeri($entriNyeri);
            if ($observationList === []) {
                $kodeSkala = (string) ($entriNyeri['nyeri']['nyeriMetode']['nyeriMetode'] ?? '');
                if ($kodeSkala !== '' && !C03ObservationNyeriKesadaran::skalaDidukung($kodeSkala)) {
                    $skalaDilewati[$kodeSkala] = true;
                }
                continue;
            }
            $payloadDasar = $this->payloadDasar((string) ($entriNyeri['tglPenilaian'] ?? ''), $data, $ihsPasien, $encounterId, $ihsDokter);
            foreach ($observationList as $observation) {
                $jumlahDikirim++;
                $respons = $this->createObservation(array_merge($payloadDasar, $observation));
                if (!empty($respons['id'])) {
                    $observationIdList[] = $respons['id'];
                }
            }
        }

        // Waktu kesadaran mengikuti kunjungan.
        foreach (C03ObservationNyeriKesadaran::kesadaranRj($tingkatKesadaran, $kesadaranSkrining) as $observation) {
            $payloadDasar = $this->payloadDasar('', $data, $ihsPasien, $encounterId, $ihsDokter);
            $jumlahDikirim++;
            $respons = $this->createObservation(array_merge($payloadDasar, $observation));
            if (!empty($respons['id'])) {
                $observationIdList[] = $respons['id'];
            }
        }

        $catatanDilewati = $skalaDilewati === [] ? ''
            : ' ' . count($skalaDilewati) . ' skala dilewati (' . implode(', ', array_keys($skalaDilewati)) . ') — belum ada kode resmi SATUSEHAT.';

        if (empty($observationIdList)) {
            if ($jumlahDikirim > 0) {
                throw new \RuntimeException('SATUSEHAT tidak mengembalikan id Observation.' . $catatanDilewati);
            }

            return HasilKirim::info('Tidak ada yang bisa dikirim.' . $catatanDilewati);
        }

        $konteks->simpan(['nyeriKesadaranObservationIds' => $observationIdList]);
        $pesan = 'Nyeri & kesadaran terkirim (' . count($observationIdList) . ' observation).' . $catatanDilewati;

        return $skalaDilewati === [] ? HasilKirim::sukses($pesan) : HasilKirim::peringatan($pesan);
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada penilaian nyeri maupun tingkat kesadaran — Kirim akan ditolak sampai salah satunya diisi.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $data = $konteks->dataKunjungan;
        $barisList = [];

        foreach (NyeriOptions::daftarEntri($data['penilaian']['nyeri'] ?? []) as $urutan => $entriNyeri) {
            $nodeNyeri = $entriNyeri['nyeri'] ?? [];
            $kodeSkala = (string) ($nodeNyeri['nyeriMetode']['nyeriMetode'] ?? '');
            $skor = $nodeNyeri['nyeriMetode']['nyeriMetodeScore'] ?? null;
            $akanTerkirim = C03ObservationNyeriKesadaran::nyeri($entriNyeri) !== [];

            $barisList[] = [
                'label' => 'Nyeri ' . ($urutan + 1) . ($kodeSkala !== '' ? ' (' . $kodeSkala . ')' : ''),
                'nilai' => $akanTerkirim
                    ? 'skor ' . $skor
                    : ($kodeSkala !== '' && !C03ObservationNyeriKesadaran::skalaDidukung($kodeSkala)
                        ? '(skala ' . $kodeSkala . ' belum punya kode resmi — dilewati)'
                        : '(tidak dikirim)'),
                'ket' => trim((string) ($entriNyeri['tglPenilaian'] ?? '')),
            ];
        }

        // Sama dengan kirim(): kesadaran pemeriksaan (AVPU) dulu, skrining sebagai cadangan.
        $kesadaran = $this->kesadaran($data);
        if ($kesadaran !== '') {
            $barisList[] = ['label' => 'Tingkat kesadaran', 'nilai' => $kesadaran, 'ket' => ''];
        }

        return $barisList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $data = $konteks->dataKunjungan;
        $jumlahTerkirim = count((array) $konteks->satuSehat('nyeriKesadaranObservationIds', []));

        $nyeriSiap = 0;
        $nyeriDilewati = 0;
        foreach (NyeriOptions::daftarEntri($data['penilaian']['nyeri'] ?? []) as $entriNyeri) {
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
        $adaKesadaran = $this->kesadaran($data) !== '';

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
    private function payloadDasar(string $waktuPenilaian, array $dataDaftarPoliRJ, string $ihsPasien, string $encounterId, string $ihsDokter): array
    {
        $waktuPenilaian = trim($waktuPenilaian);
        $tanggalPemeriksaan = $waktuPenilaian !== ''
            ? $this->sumberDataRj->tanggal($waktuPenilaian, 'Tanggal penilaian nyeri')
            : $this->sumberDataRj->tanggal((string) ($dataDaftarPoliRJ['rjDate'] ?? ''), 'Tanggal kunjungan');

        return [
            'patientId'     => $ihsPasien,
            'encounterId'   => $encounterId,
            'performerId'   => $ihsDokter,
            'effectiveDate' => $tanggalPemeriksaan->toIso8601String(),
        ];
    }
}
