<?php

namespace App\Http\Traits\Dokumen;

use App\Support\Options\CairanMasukOptions;
use App\Support\Options\ObservasiIntensifOptions;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Lembar "Monitoring Harian" (A3 mendatar, 2 halaman, satu lembar per hari observasi) untuk RI & UGD:
 * tombol → modal lihat → cetak, dari satu blade cetak. Komponen pemakai hanya menentukan sumber data
 * kunjungan, jam masuk/keluar, dan kolom keterangan perawatan; isi lembarnya sama di semua unit.
 * Hanya MEMBACA data. Pemakai wajib juga memakai MasterPasienTrait.
 */
trait MonitoringHarianTrait
{
    private const JAM_MULAI = 7;

    /** Skala grafik formulir kertas: nilai garis teratas & selisih antar garis (12 garis). */
    private const SKALA_GRAFIK = [
        'nafas' => ['judul' => 'R', 'atas' => 90, 'langkah' => 8, 'warna' => '#15803d'],
        'suhu' => ['judul' => 'S', 'atas' => 43, 'langkah' => 1, 'warna' => '#1d4ed8'],
        'tekananDarah' => ['judul' => 'TD', 'atas' => 240, 'langkah' => 20, 'warna' => '#111827'],
        'nadi' => ['judul' => 'N', 'atas' => 240, 'langkah' => 20, 'warna' => '#dc2626'],
    ];

    private const VIEW_CETAK = 'pages.components.modul-dokumen.ri.monitoring-harian-ri.cetak-monitoring-harian-ri-print';

    /** Hari observasi yang dilihat (Y-m-d). */
    public string $tanggal = '';

    /** ['Y-m-d' => 'd/m/Y'], terbaru di atas. Kosong = modal belum pernah dibuka. */
    #[Locked]
    public array $pilihanTanggal = [];

    /** Kode unit di nama berkas PDF: RI / UGD. */
    abstract private function kodeUnit(): string;

    /** Judul unit di kepala lembar, mis. "RAWAT INAP". */
    abstract private function judulUnit(): string;

    /** Nomor transaksi kunjungan; null = belum ada pasien. */
    abstract private function nomorKunjungan(): ?string;

    /** JSON EMR kunjungan (regNo, observasi, penilaian, …); kosong bila tidak ditemukan. */
    abstract private function dataKunjungan(): array;

    abstract private function waktuMasuk(array $dataKunjungan): ?Carbon;

    /** Null = masih dirawat → hari terakhir yang bisa dipilih adalah hari ini. */
    abstract private function waktuKeluar(array $dataKunjungan): ?Carbon;

    /** Isi kolom kanan & kepala lembar; kuncinya lihat pemakai. $selesai = akhir hari observasi. */
    abstract private function susunPerawatan(array $dataKunjungan, Carbon $selesai): array;

    public function namaModalMonitoring(): string
    {
        return 'monitoring-harian-' . strtolower($this->kodeUnit()) . '-' . $this->nomorKunjungan();
    }

    public function lihat(): void
    {
        $dataKunjungan = $this->nomorKunjungan() ? $this->dataKunjungan() : [];
        if (empty($dataKunjungan)) {
            $this->dispatch('toast', type: 'error', message: "Data {$this->kodeUnit()} tidak ditemukan.");
            return;
        }

        $this->pilihanTanggal = $this->susunPilihanTanggal($dataKunjungan);
        if (!isset($this->pilihanTanggal[$this->tanggal])) {
            $this->tanggal = (string) array_key_first($this->pilihanTanggal);
        }
        $this->dispatch('open-modal', name: $this->namaModalMonitoring());
    }

    /** Geser hari dari tombol di modal: -1 = hari sebelumnya, 1 = hari berikutnya. */
    public function geserHari(int $arah): void
    {
        $daftarTanggal = array_reverse(array_keys($this->pilihanTanggal));
        $posisi = array_search($this->tanggal, $daftarTanggal, true);
        if ($posisi !== false && isset($daftarTanggal[$posisi + $arah])) {
            $this->tanggal = $daftarTanggal[$posisi + $arah];
        }
    }

    /**
     * HTML cetakan untuk iframe. Computed, bukan properti publik: ratusan KB, jangan ikut
     * payload Livewire di tiap request.
     */
    #[Computed]
    public function pratinjau(): string
    {
        $dataCetak = $this->dataCetak();
        if (!$dataCetak) {
            return '';
        }

        // Gambar kop memakai path berkas (kebutuhan dompdf) → diubah jadi URL untuk browser.
        $html = str_replace(public_path(), '', view(self::VIEW_CETAK, $dataCetak)->render());
        $gayaLayar = '<style>body{width:1530px;margin:16px;background:#fff}.kaki{display:none}.halaman-baru{margin-top:36px}</style>'
            . '<script>addEventListener("DOMContentLoaded",()=>{const pas=()=>{document.body.style.zoom=Math.max(0.8,innerWidth/1580)};pas();addEventListener("resize",pas)})</script>';

        return str_replace('</head>', $gayaLayar . '</head>', $html);
    }

    public function cetak(): mixed
    {
        $this->skipRender();

        $dataCetak = $this->dataCetak();
        if (!$dataCetak) {
            $this->dispatch('toast', type: 'error', message: 'Pilih tanggal observasi yang akan dicetak.');
            return null;
        }

        $pdf = Pdf::loadView(self::VIEW_CETAK, $dataCetak)->setPaper('A3', 'landscape');
        $regNo = $dataCetak['pasien']['regNo'] ?? $this->nomorKunjungan();

        return response()->streamDownload(fn() => print $pdf->output(), "Monitoring-Harian-{$this->kodeUnit()}-{$regNo}-{$this->tanggal}.pdf");
    }

    /** Hari observasi selama dirawat; jam 00–06 masuk tanggal sebelumnya. */
    private function susunPilihanTanggal(array $dataKunjungan): array
    {
        $hariObservasi = fn(?Carbon $waktu) => $waktu?->copy()->subHours(self::JAM_MULAI)->startOfDay();
        $hariAkhir = $hariObservasi($this->waktuKeluar($dataKunjungan) ?? Carbon::now(config('app.timezone')));
        $hariAwal = $hariObservasi($this->waktuMasuk($dataKunjungan)) ?? $hariAkhir;

        $pilihan = [];
        for ($hari = $hariAkhir->copy(); $hari->gte($hariAwal) && count($pilihan) < 120; $hari->subDay()) {
            $pilihan[$hari->format('Y-m-d')] = $hari->format('d/m/Y');
        }

        return $pilihan;
    }

    /** Satu sumber data untuk modal lihat & PDF. Null bila tanggal/pasien tidak sah. */
    private function dataCetak(): ?array
    {
        if (!$this->nomorKunjungan() || !isset($this->pilihanTanggal[$this->tanggal])) {
            return null;
        }
        $mulai = Carbon::createFromFormat('!Y-m-d', $this->tanggal, config('app.timezone'))->setTime(self::JAM_MULAI, 0);
        $selesai = $mulai->copy()->addDay();

        $dataKunjungan = $this->dataKunjungan();
        $dataPasien = empty($dataKunjungan) ? [] : $this->findDataMasterPasien($dataKunjungan['regNo'] ?? '');
        if (empty($dataPasien)) {
            return null;
        }

        $observasi = $dataKunjungan['observasi'] ?? [];
        $tandaVital = $this->entriDalamHari($observasi['observasiLanjutan']['tandaVital'] ?? [], 'waktuPemeriksaan', $mulai, $selesai);
        $pemberianObatCairan = $this->entriDalamHari($observasi['obatDanCairan']['pemberianObatDanCairan'] ?? [], 'waktuPemberian', $mulai, $selesai);
        $cairanMasuk = $this->susunCairanMasukCc($pemberianObatCairan);
        $cairanKeluar = $this->susunCairanKeluar($this->entriDalamHari($observasi['pengeluaranCairan']['pengeluaranCairan'] ?? [], 'waktuPengeluaran', $mulai, $selesai));

        return [
            'judulUnit' => $this->judulUnit(),
            'pasien' => $dataPasien['pasien'] ?? [],
            'mulai' => $mulai,
            'selesai' => $selesai,
            'daftarJam' => array_map(fn(int $kolom) => (self::JAM_MULAI + $kolom - 1) % 24 + 1, range(0, 23)),
            'perawatan' => $this->susunPerawatan($dataKunjungan, $selesai),
            'grafik' => $this->gambarGrafik($tandaVital, $mulai),
            'barisTandaVital' => $this->susunTandaVital($tandaVital),
            'intensif' => $this->susunIntensif($tandaVital),
            'barisCairanMasuk' => $this->susunCairanMasuk($tandaVital),
            'cairanMasuk' => $cairanMasuk,
            'cairanKeluar' => $cairanKeluar,
            'balance' => $this->hitungBalance($cairanMasuk['total'], $cairanKeluar['total']),
            'barisNyeri' => $this->susunNyeri($this->entriDalamHari($dataKunjungan['penilaian']['nyeri'] ?? [], 'tglPenilaian', $mulai, $selesai)),
            'oksigen' => $this->susunOksigen($observasi['pemakaianOksigen']['pemakaianOksigenData'] ?? [], $tandaVital, $mulai, $selesai, $this->waktuKeluar($dataKunjungan)),
            // Oral / NGT bukan obat: hanya di baris cairan masuk.
            'barisObat' => $this->susunObat(array_values(array_filter($pemberianObatCairan, fn(array $entri) => !in_array($entri['jenisPemberian'] ?? '', ['ORAL', 'NGT'], true)))),
        ];
    }

    private function parseWaktu(mixed $waktu): ?Carbon
    {
        foreach (['d/m/Y H:i:s', 'd/m/Y H:i'] as $format) {
            try {
                return Carbon::createFromFormat($format, trim((string) $waktu), config('app.timezone'));
            } catch (\Throwable) {
                // coba format berikutnya
            }
        }

        return null;
    }

    /**
     * Entri yang waktunya jatuh di hari observasi, urut waktu, ditambah kunci `_waktu` (Carbon)
     * dan `_kolom` (0 = jam 7 … 23 = jam 6).
     */
    private function entriDalamHari(mixed $daftarEntri, string $kunciWaktu, Carbon $mulai, Carbon $selesai): array
    {
        $hasilEntri = [];
        foreach (is_array($daftarEntri) ? $daftarEntri : [] as $entri) {
            $waktu = is_array($entri) ? $this->parseWaktu($entri[$kunciWaktu] ?? null) : null;
            if (!$waktu || $waktu->lt($mulai) || $waktu->gte($selesai)) {
                continue;
            }
            $hasilEntri[] = $entri + ['_waktu' => $waktu, '_kolom' => intdiv($waktu->getTimestamp() - $mulai->getTimestamp(), 3600)];
        }
        usort($hasilEntri, fn(array $kiri, array $kanan) => $kiri['_waktu'] <=> $kanan['_waktu']);

        return $hasilEntri;
    }

    /** Angka per jam; bila satu jam berisi beberapa entri, yang TERAKHIR dipakai. */
    private function susunTandaVital(array $tandaVital): array
    {
        $baris = array_fill_keys(['nafas', 'suhu', 'tekananDarah', 'nadi', 'map', 'gulaDarah', 'gcs', 'spo2'], []);
        foreach ($tandaVital as $entri) {
            $kolom = $entri['_kolom'];
            // 0 = tidak diperiksa: form mewajibkan angka, jadi saat hanya cek gula darah perawat mengisi 0.
            $angkaTerisi = fn(string $kunci) => (float) ($entri[$kunci] ?? 0) > 0 ? $entri[$kunci] : '';
            $sistolik = $angkaTerisi('sistolik');
            $diastolik = $angkaTerisi('distolik');

            $nilaiList = [
                'nafas' => $angkaTerisi('frekuensiNafas'),
                'suhu' => $angkaTerisi('suhu'),
                'tekananDarah' => filled($sistolik) && filled($diastolik) ? "{$sistolik}/{$diastolik}" : '',
                'nadi' => $angkaTerisi('frekuensiNadi'),
                'map' => filled($sistolik) && filled($diastolik) ? round(((float) $sistolik + 2 * (float) $diastolik) / 3) : '',
                'gulaDarah' => $angkaTerisi('gda'),
                'gcs' => $angkaTerisi('gcs'),
                'spo2' => $angkaTerisi('spo2Skala2') ?: $angkaTerisi('spo2'),
            ];
            // E/V/M diisi tapi totalnya kosong (terintubasi) → jangan sisakan total dari entri sebelumnya di jam itu.
            if (!empty($entri['intensif']['gcs']) && blank($nilaiList['gcs'])) {
                unset($baris['gcs'][$kolom]);
            }
            foreach ($nilaiList as $kunci => $nilai) {
                if (filled($nilai)) {
                    $baris[$kunci][$kolom] = $nilai;
                }
            }
        }

        return $baris;
    }

    /**
     * Isian khusus intensif per jam (yang TERAKHIR dalam satu jam dipakai), kunci baris datar
     * ("ventilator.peep"). Null = hari ini tidak punya entri INTENSIF → barisnya tidak dicetak.
     */
    private function susunIntensif(array $tandaVital): ?array
    {
        $entriIntensif = array_filter($tandaVital, fn(array $entri) => ($entri['jenisObservasi'] ?? '') === ObservasiIntensifOptions::INTENSIF);
        if ($entriIntensif === []) {
            return null;
        }

        $baris = [];
        $catatanEkg = [];
        foreach ($entriIntensif as $entri) {
            $isian = $entri['intensif'] ?? [];
            $nilaiList = Arr::dot(Arr::only($isian, ['motorik', 'posisi', 'cvp', 'ventilator']));
            if (!empty($isian['gcs'])) {
                $nilaiList['gcsRinci'] = implode('-', array_map(fn(string $komponen) => $isian['gcs'][$komponen] ?? '?', ['e', 'v', 'm']));
            }
            foreach (['kanan', 'kiri'] as $sisi) {
                $nilaiList["pupil.{$sisi}"] = trim(($isian['pupil']["{$sisi}Ukuran"] ?? '') . ' ' . ($isian['pupil']["{$sisi}Reaksi"] ?? ''));
            }
            // Teks EKG panjang tidak muat di kolom jam → ditulis utuh di halaman 2.
            $ekg = $isian['ekg'] ?? '';
            if (mb_strlen($ekg) > 16) {
                $catatanEkg[] = ['waktu' => $entri['_waktu']->format('H:i'), 'isi' => $ekg];
                $ekg = '*';
            }
            $nilaiList['ekg'] = $ekg;

            foreach ($nilaiList as $kunci => $nilai) {
                if ((string) $nilai !== '') {
                    $baris[$kunci][$entri['_kolom']] = $nilai;
                }
            }
        }

        return ['baris' => $baris, 'catatanEkg' => $catatanEkg];
    }

    /** Cairan infus dari Observasi Lanjutan: satu baris per nama cairan, isi sel = tetesan apa adanya. */
    private function susunCairanMasuk(array $tandaVital): array
    {
        $baris = [];
        foreach ($tandaVital as $entri) {
            $namaCairan = mb_strtoupper(trim((string) preg_replace('/\s+/', ' ', (string) ($entri['cairan'] ?? ''))));
            if ($namaCairan === '') {
                continue;
            }
            $tetesan = trim((string) ($entri['tetesan'] ?? ''));
            $baris[$namaCairan][$entri['_kolom']] = $tetesan !== '' ? $tetesan : 'v';
        }

        return $baris;
    }

    /**
     * cc masuk dari Obat & Cairan per jam: Parenteral satu baris per nama cairan/darah (Koloid/Kristaloid), Oral dan
     * NGT satu baris masing-masing, plus jumlah & kumulatif. Entri tanpa volume/jalur (data lama, tablet) dilewati.
     */
    private function susunCairanMasukCc(array $pemberianObatCairan): array
    {
        $barisParenteral = [];
        $oral = [];
        $ngt = [];
        $jumlah = [];
        foreach ($pemberianObatCairan as $entri) {
            $jalur = CairanMasukOptions::jalurMasuk($entri);
            if ($jalur === null) {
                continue;
            }
            $volume = CairanMasukOptions::volumeMasuk($entri);
            $kolom = $entri['_kolom'];
            if ($jalur === 'PARENTERAL') {
                $namaCairan = mb_strtoupper(trim((string) preg_replace('/\s+/', ' ', (string) ($entri['namaObatAtauJenisCairan'] ?? ''))));
                if (($entri['jenisPemberian'] ?? '') === 'DARAH') {
                    $namaCairan .= ' GOL. ' . ($entri['golonganDarah'] ?? '') . ($entri['rhesus'] ?? '');
                }
                $namaCairan = Str::limit($namaCairan !== '' ? $namaCairan : 'CAIRAN', 40);
                $barisParenteral[$namaCairan][$kolom] = ($barisParenteral[$namaCairan][$kolom] ?? 0) + $volume;
            }
            if ($jalur === 'ORAL') {
                $oral[$kolom] = ($oral[$kolom] ?? 0) + $volume;
            }
            if ($jalur === 'NGT') {
                $ngt[$kolom] = ($ngt[$kolom] ?? 0) + $volume;
            }
            $jumlah[$kolom] = ($jumlah[$kolom] ?? 0) + $volume;
        }

        ksort($jumlah);
        $kumulatif = [];
        $total = 0;
        foreach ($jumlah as $kolom => $volume) {
            $total += $volume;
            $kumulatif[$kolom] = $total;
        }

        return [
            'barisParenteral' => $barisParenteral,
            'oral' => $oral,
            'ngt' => $ngt,
            'jumlah' => $jumlah,
            'kumulatif' => $kumulatif,
            'total' => $jumlah ? $total : null,
        ];
    }

    /**
     * Balance cairan (tanpa IWL, mengikuti formulir kertas). Hari tanpa satu pun cc masuk = Input/Exces/Defisit kosong,
     * supaya lembar tanggal lama tidak menampilkan defisit palsu sebesar seluruh output.
     */
    private function hitungBalance(?float $totalMasuk, ?float $totalKeluar): array
    {
        if ($totalMasuk === null) {
            return ['input' => null, 'output' => $totalKeluar, 'exces' => null, 'defisit' => null];
        }
        $selisih = $totalMasuk - ($totalKeluar ?? 0);

        return [
            'input' => $totalMasuk,
            'output' => $totalKeluar,
            'exces' => $selisih > 0 ? $selisih : null,
            'defisit' => $selisih < 0 ? -$selisih : null,
        ];
    }

    /** Volume keluar per jenis per jam (dijumlahkan), plus jumlah & kumulatif. */
    private function susunCairanKeluar(array $pengeluaran): array
    {
        // jenisOutput boleh diketik bebas → dikelompokkan ke baris formulir; jenis lain jadi baris
        // tersendiri dengan namanya sendiri, dan "Lain-lain" menampung entri lama tanpa jenis.
        $polaJenis = [
            'Muntah' => '/muntah|vomit/i',
            'NGT' => '/\bngt\b|residu|lambung/i',
            'Drain' => '/drain|wsd/i',
            'Urine' => '/urin|\bbak\b|kencing|kateter/i',
        ];
        $baris = ['Muntah' => [], 'Urine' => [], 'NGT' => [], 'Drain' => [], 'Lain-lain' => []];
        $jumlah = [];
        foreach ($pengeluaran as $entri) {
            $jenisTertulis = trim((string) ($entri['jenisOutput'] ?? ''));
            $jenis = $jenisTertulis === '' ? 'Lain-lain' : Str::limit(mb_strtoupper(mb_substr($jenisTertulis, 0, 1)) . mb_strtolower(mb_substr($jenisTertulis, 1)), 40);
            foreach ($polaJenis as $namaJenis => $pola) {
                if (preg_match($pola, $jenisTertulis)) {
                    $jenis = $namaJenis;
                    break;
                }
            }
            $volume = (float) ($entri['volume'] ?? 0);
            $baris[$jenis][$entri['_kolom']] = ($baris[$jenis][$entri['_kolom']] ?? 0) + $volume;
            $jumlah[$entri['_kolom']] = ($jumlah[$entri['_kolom']] ?? 0) + $volume;
        }

        ksort($jumlah);
        $kumulatif = [];
        $total = 0;
        foreach ($jumlah as $kolom => $volume) {
            $total += $volume;
            $kumulatif[$kolom] = $total;
        }

        return ['baris' => $baris, 'jumlah' => $jumlah, 'kumulatif' => $kumulatif, 'total' => $jumlah ? $total : null];
    }

    private function susunNyeri(array $penilaianNyeri): array
    {
        $baris = [];
        foreach ($penilaianNyeri as $entri) {
            $metode = (string) data_get($entri, 'nyeri.nyeriMetode.nyeriMetode', '');
            $skor = (string) data_get($entri, 'nyeri.nyeriMetode.nyeriMetodeScore', '');
            $teks = trim($metode . ' ' . $skor);
            if ($teks !== '') {
                $baris[$entri['_kolom']] = $teks;
            }
        }

        return $baris;
    }

    /**
     * Alat & aliran oksigen per jam, sepanjang jam pemakaian. Pemakaian yang belum ditutup
     * dianggap berjalan sampai sekarang / pasien pulang. Jam tanpa data pemakaian memakai
     * isian oksigen di Observasi Lanjutan bila ada.
     */
    private function susunOksigen(mixed $pemakaianOksigen, array $tandaVital, Carbon $mulai, Carbon $selesai, ?Carbon $waktuPulang): array
    {
        $alat = [];
        $aliran = [];
        foreach ($tandaVital as $entri) {
            if (($entri['oksigen'] ?? '') === 'O2') {
                $alat[$entri['_kolom']] = trim((string) ($entri['alatOksigen'] ?? '')) ?: 'O2';
            }
        }

        foreach (is_array($pemakaianOksigen) ? $pemakaianOksigen : [] as $entri) {
            $waktuMulai = is_array($entri) ? $this->parseWaktu($entri['tanggalWaktuMulai'] ?? null) : null;
            if (!$waktuMulai) {
                continue;
            }
            $waktuSelesai = $this->parseWaktu($entri['tanggalWaktuSelesai'] ?? null) ?? ($waktuPulang ?? Carbon::now(config('app.timezone')));
            if ($waktuMulai->gte($selesai) || $waktuSelesai->lt($mulai)) {
                continue;
            }

            $kolomAwal = max(0, (int) floor(($waktuMulai->getTimestamp() - $mulai->getTimestamp()) / 3600));
            $kolomAkhir = min(23, (int) floor(($waktuSelesai->getTimestamp() - $mulai->getTimestamp()) / 3600));
            $namaAlat = ($entri['jenisAlatOksigen'] ?? '') === 'Lainnya' ? $entri['jenisAlatOksigenDetail'] ?? '' : $entri['jenisAlatOksigen'] ?? '';
            $dosis = ($entri['dosisOksigen'] ?? '') === 'Lainnya' ? $entri['dosisOksigenDetail'] ?? '' : $entri['dosisOksigen'] ?? '';
            for ($kolom = $kolomAwal; $kolom <= $kolomAkhir; $kolom++) {
                $alat[$kolom] = $namaAlat;
                $aliran[$kolom] = trim((string) preg_replace('/\s*\(.*\)$/', '', $dosis));
            }
        }

        return ['alat' => $this->gabungJamBerurutan($alat), 'aliran' => $this->gabungJamBerurutan($aliran)];
    }

    /** Jam berurutan dengan isi sama digabung jadi satu sel lebar: [['lebar' => n, 'isi' => ''], …]. */
    private function gabungJamBerurutan(array $isiPerKolom): array
    {
        $ruas = [];
        for ($kolom = 0; $kolom < 24; $kolom++) {
            $isi = (string) ($isiPerKolom[$kolom] ?? '');
            $terakhir = array_key_last($ruas);
            if ($isi !== '' && $terakhir !== null && $ruas[$terakhir]['isi'] === $isi) {
                $ruas[$terakhir]['lebar']++;
                continue;
            }
            $ruas[] = ['lebar' => 1, 'isi' => $isi];
        }

        return $ruas;
    }

    /** Satu baris per obat + rute; isi sel = jam:menit dan dosis tiap pemberian. */
    private function susunObat(array $pemberianObat): array
    {
        $baris = [];
        foreach ($pemberianObat as $entri) {
            $namaObat = trim((string) ($entri['namaObatAtauJenisCairan'] ?? ''));
            if (($entri['jenisPemberian'] ?? '') === 'DARAH') {
                $namaObat = mb_strtoupper($namaObat) . ' GOL. ' . ($entri['golonganDarah'] ?? '') . ($entri['rhesus'] ?? '');
            }
            $rute = mb_strtoupper(trim((string) ($entri['rute'] ?? '')));
            $kunci = mb_strtoupper($namaObat) . '|' . $rute;
            $baris[$kunci] ??= ['nama' => $namaObat, 'rute' => $rute, 'jam' => []];
            $baris[$kunci]['jam'][$entri['_kolom']][] = ['waktu' => $entri['_waktu']->format('H:i'), 'dosis' => trim((string) ($entri['dosis'] ?? ''))];
        }

        return array_values($baris);
    }

    /**
     * Grafik tanda vital sebagai SVG (data URI): 4 kolom skala × 32px lalu 24 kolom jam × 40px,
     * 12 garis skala × 18px. SEMUA entri digambar pada menitnya, bukan hanya yang terakhir per jam.
     * Nilai di luar skala ditahan di tepi; angka aslinya tetap ada di baris angka di bawah grafik.
     */
    private function gambarGrafik(array $tandaVital, Carbon $mulai): string
    {
        $lebarSkala = 32;
        $lebarJam = 40;
        $tinggiGaris = 18;
        $awalGrafik = $lebarSkala * 4;
        $lebar = $awalGrafik + $lebarJam * 24;
        $tinggi = $tinggiGaris * 12;

        $isi = '';
        for ($garis = 0; $garis < 12; $garis++) {
            $y = $garis * $tinggiGaris + $tinggiGaris / 2;
            $isi .= "<line x1=\"{$awalGrafik}\" y1=\"{$y}\" x2=\"{$lebar}\" y2=\"{$y}\" stroke=\"#b8c0cc\" stroke-width=\"0.6\"/>";
        }
        for ($kolom = 1; $kolom < 24; $kolom++) {
            $x = $awalGrafik + $kolom * $lebarJam;
            $isi .= "<line x1=\"{$x}\" y1=\"0\" x2=\"{$x}\" y2=\"{$tinggi}\" stroke=\"#b8c0cc\" stroke-width=\"0.6\"/>";
        }

        $urutan = 0;
        foreach (self::SKALA_GRAFIK as $skala) {
            $xTeks = $urutan * $lebarSkala + $lebarSkala / 2;
            $xBatas = ($urutan + 1) * $lebarSkala;
            for ($garis = 0; $garis < 12; $garis++) {
                $yTeks = $garis * $tinggiGaris + $tinggiGaris / 2 + 4;
                $angka = $skala['atas'] - $garis * $skala['langkah'];
                $isi .= "<text x=\"{$xTeks}\" y=\"{$yTeks}\" font-family=\"Helvetica\" font-size=\"11\" text-anchor=\"middle\" fill=\"{$skala['warna']}\">{$angka}</text>";
            }
            $isi .= "<line x1=\"{$xBatas}\" y1=\"0\" x2=\"{$xBatas}\" y2=\"{$tinggi}\" stroke=\"#6b7280\" stroke-width=\"0.8\"/>";
            $urutan++;
        }

        $deretList = [
            ['skala' => 'nafas', 'kunci' => 'frekuensiNafas', 'tanda' => 'titik'],
            ['skala' => 'suhu', 'kunci' => 'suhu', 'tanda' => 'titik'],
            ['skala' => 'nadi', 'kunci' => 'frekuensiNadi', 'tanda' => 'titik'],
            ['skala' => 'tekananDarah', 'kunci' => 'sistolik', 'tanda' => 'bawah'],
            ['skala' => 'tekananDarah', 'kunci' => 'distolik', 'tanda' => 'atas'],
        ];
        foreach ($deretList as $deret) {
            $skala = self::SKALA_GRAFIK[$deret['skala']];
            $titikList = [];
            foreach ($tandaVital as $entri) {
                $nilai = (float) ($entri[$deret['kunci']] ?? 0);
                if ($nilai <= 0) {
                    continue;
                }
                $x = round($awalGrafik + (($entri['_waktu']->getTimestamp() - $mulai->getTimestamp()) / 3600) * $lebarJam, 1);
                $y = round((($skala['atas'] - $nilai) / $skala['langkah']) * $tinggiGaris + $tinggiGaris / 2, 1);
                $titikList[] = [min(max($x, $awalGrafik + 4), $lebar - 4), min(max($y, 4), $tinggi - 4)];
            }

            foreach ($titikList as $nomor => [$x, $y]) {
                if ($nomor > 0) {
                    [$xLama, $yLama] = $titikList[$nomor - 1];
                    $isi .= "<line x1=\"{$xLama}\" y1=\"{$yLama}\" x2=\"{$x}\" y2=\"{$y}\" stroke=\"{$skala['warna']}\" stroke-width=\"1.3\"/>";
                }
                if ($deret['tanda'] === 'titik') {
                    $isi .= "<circle cx=\"{$x}\" cy=\"{$y}\" r=\"2.8\" fill=\"{$skala['warna']}\"/>";
                    continue;
                }
                // Sistolik = panah ke bawah (v), diastolik = panah ke atas (^), seperti di formulir kertas.
                $yUjung = $deret['tanda'] === 'bawah' ? $y - 6 : $y + 6;
                foreach ([$x - 4, $x + 4] as $xUjung) {
                    $isi .= "<line x1=\"{$xUjung}\" y1=\"{$yUjung}\" x2=\"{$x}\" y2=\"{$y}\" stroke=\"{$skala['warna']}\" stroke-width=\"1.6\"/>";
                }
            }
        }

        $svg = "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"{$lebar}\" height=\"{$tinggi}\" viewBox=\"0 0 {$lebar} {$tinggi}\">{$isi}</svg>";

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }
}
