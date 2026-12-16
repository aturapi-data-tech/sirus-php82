<?php
// resources/views/pages/components/modul-dokumen/ri/monitoring-harian-ri/monitoring-harian-ri.blade.php
//
// "Monitoring Harian" Rawat Inap (berkas pendukung klaim): tombol → modal lihat → Cetak.
// Isi modal = blade cetak yang sama (A3 mendatar, 2 halaman, satu lembar per hari observasi).
// Hari observasi = 07:00 s/d 06:59 besoknya (kolom jam 7 … 24, 1 … 6), mengikuti formulir kertas
// "Monitoring Harian Intensive". Hanya MEMBACA data Observasi. Baris khusus intensif (CVP, EKG,
// posisi, pupil, motorik, ventilator) hanya tampil bila hari itu punya entri Jenis Observasi INTENSIF.

use Livewire\Component;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Support\DpjpUtamaRI;
use App\Support\Options\ObservasiIntensifOptions;

new class extends Component {
    use EmrRITrait, MasterPasienTrait;

    private const JAM_MULAI = 7;

    /** Skala grafik formulir kertas: nilai garis teratas & selisih antar garis (12 garis). */
    private const SKALA_GRAFIK = [
        'nafas' => ['judul' => 'R', 'atas' => 90, 'langkah' => 8, 'warna' => '#15803d'],
        'suhu' => ['judul' => 'S', 'atas' => 43, 'langkah' => 1, 'warna' => '#1d4ed8'],
        'tekananDarah' => ['judul' => 'TD', 'atas' => 240, 'langkah' => 20, 'warna' => '#111827'],
        'nadi' => ['judul' => 'N', 'atas' => 240, 'langkah' => 20, 'warna' => '#dc2626'],
    ];

    private const VIEW_CETAK = 'pages.components.modul-dokumen.ri.monitoring-harian-ri.cetak-monitoring-harian-ri-print';

    #[Locked]
    public ?string $riHdrNo = null;

    /** Hari observasi yang dilihat (Y-m-d). */
    public string $tanggal = '';

    /** ['Y-m-d' => 'd/m/Y'], terbaru di atas. Kosong = modal belum pernah dibuka. */
    #[Locked]
    public array $pilihanTanggal = [];

    public function lihat(): void
    {
        $dataDaftarRi = $this->riHdrNo ? $this->findDataRI($this->riHdrNo) : [];
        if (empty($dataDaftarRi)) {
            $this->dispatch('toast', type: 'error', message: 'Data RI tidak ditemukan.');
            return;
        }

        $this->pilihanTanggal = $this->susunPilihanTanggal($dataDaftarRi);
        if (!isset($this->pilihanTanggal[$this->tanggal])) {
            $this->tanggal = (string) array_key_first($this->pilihanTanggal);
        }
        $this->dispatch('open-modal', name: "monitoring-harian-ri-{$this->riHdrNo}");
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
        $gayaLayar = '<style>body{width:1530px;margin:16px;background:#fff}.kaki{display:none}.halaman-baru{margin-top:36px}'
            . '.baris-belum-ada td{background:#fff7ed}.belum-ada{display:inline;margin-left:6px;padding:1px 5px;border-radius:4px;background:#ffedd5;color:#9a3412;font-size:9px;font-weight:bold}</style>'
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
        $regNo = $dataCetak['pasien']['regNo'] ?? $this->riHdrNo;

        return response()->streamDownload(fn() => print $pdf->output(), "Monitoring-Harian-RI-{$regNo}-{$this->tanggal}.pdf");
    }

    /** Hari observasi selama dirawat; jam 00–06 masuk tanggal sebelumnya. */
    private function susunPilihanTanggal(array $dataDaftarRi): array
    {
        $hariObservasi = fn(?Carbon $waktu) => $waktu?->copy()->subHours(self::JAM_MULAI)->startOfDay();
        $hariAkhir = $hariObservasi($this->parseWaktu($dataDaftarRi['exitDate'] ?? null) ?? Carbon::now(config('app.timezone')));
        $hariAwal = $hariObservasi($this->parseWaktu($dataDaftarRi['entryDate'] ?? null)) ?? $hariAkhir;

        $pilihan = [];
        for ($hari = $hariAkhir->copy(); $hari->gte($hariAwal) && count($pilihan) < 120; $hari->subDay()) {
            $pilihan[$hari->format('Y-m-d')] = $hari->format('d/m/Y');
        }

        return $pilihan;
    }

    /** Satu sumber data untuk modal lihat & PDF. Null bila tanggal/pasien tidak sah. */
    private function dataCetak(): ?array
    {
        if (!$this->riHdrNo || !isset($this->pilihanTanggal[$this->tanggal])) {
            return null;
        }
        $mulai = Carbon::createFromFormat('!Y-m-d', $this->tanggal, config('app.timezone'))->setTime(self::JAM_MULAI, 0);
        $selesai = $mulai->copy()->addDay();

        $dataDaftarRi = $this->findDataRI($this->riHdrNo);
        $dataPasien = empty($dataDaftarRi) ? [] : $this->findDataMasterPasien($dataDaftarRi['regNo'] ?? '');
        if (empty($dataPasien)) {
            return null;
        }

        $observasi = $dataDaftarRi['observasi'] ?? [];
        $tandaVital = $this->entriDalamHari($observasi['observasiLanjutan']['tandaVital'] ?? [], 'waktuPemeriksaan', $mulai, $selesai);

        return [
            'riHdrNo' => $this->riHdrNo,
            'pasien' => $dataPasien['pasien'] ?? [],
            'mulai' => $mulai,
            'selesai' => $selesai,
            'daftarJam' => array_map(fn(int $kolom) => (self::JAM_MULAI + $kolom - 1) % 24 + 1, range(0, 23)),
            'perawatan' => $this->susunPerawatan((int) $this->riHdrNo, $dataDaftarRi, $selesai),
            'grafik' => $this->gambarGrafik($tandaVital, $mulai),
            'barisTandaVital' => $this->susunTandaVital($tandaVital),
            'intensif' => $this->susunIntensif($tandaVital),
            'barisCairanMasuk' => $this->susunCairanMasuk($tandaVital),
            'cairanKeluar' => $this->susunCairanKeluar($this->entriDalamHari($observasi['pengeluaranCairan']['pengeluaranCairan'] ?? [], 'waktuPengeluaran', $mulai, $selesai)),
            'barisNyeri' => $this->susunNyeri($this->entriDalamHari($dataDaftarRi['penilaian']['nyeri'] ?? [], 'tglPenilaian', $mulai, $selesai)),
            'oksigen' => $this->susunOksigen($observasi['pemakaianOksigen']['pemakaianOksigenData'] ?? [], $tandaVital, $mulai, $selesai, $this->parseWaktu($dataDaftarRi['exitDate'] ?? null)),
            'barisObat' => $this->susunObat($this->entriDalamHari($observasi['obatDanCairan']['pemberianObatDanCairan'] ?? [], 'waktuPemberian', $mulai, $selesai)),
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

    /** Ruang/kelas pada hari itu, operasi terakhir, diagnosa, dan dokter. */
    private function susunPerawatan(int $riHdrNo, array $dataDaftarRi, Carbon $selesai): array
    {
        $kamar = DB::table('rsmst_trfrooms as t')
            ->leftJoin('rsmst_rooms as r', 't.room_id', '=', 'r.room_id')
            ->leftJoin('rsmst_class as c', 'r.class_id', '=', 'c.class_id')
            ->where('t.rihdr_no', $riHdrNo)
            ->where('t.start_date', '<', $selesai)
            ->orderByDesc('t.start_date')
            ->orderByDesc('t.trfr_no')
            ->select('r.room_name', 'c.class_desc', DB::raw("to_char(t.start_date, 'dd/mm/yyyy hh24:mi') as tgl_masuk_ruang"))
            ->first();

        $tglOperasi = DB::table('rstxn_rioks')
            ->where('rihdr_no', $riHdrNo)
            ->where('ok_date', '<', $selesai)
            ->selectRaw("to_char(max(ok_date), 'dd/mm/yyyy') as tgl_operasi")
            ->value('tgl_operasi');

        $dpjp = DpjpUtamaRI::nama($dataDaftarRi) ?: (string) ($dataDaftarRi['drDesc'] ?? '');
        $konsultanList = collect(data_get($dataDaftarRi, 'pengkajianAwalPasienRawatInap.levelingDokter', []))
            ->filter(fn($dokter) => is_array($dokter) && strcasecmp((string) ($dokter['levelDokter'] ?? ''), 'Utama') !== 0)
            ->pluck('drName')
            ->filter()
            ->reject(fn($namaDokter) => $namaDokter === $dpjp)
            ->unique()
            ->values()
            ->all();

        return [
            'ruang' => $kamar->room_name ?? ($dataDaftarRi['roomDesc'] ?? ''),
            'kelas' => $kamar->class_desc ?? '',
            'tglMasukRuang' => $kamar->tgl_masuk_ruang ?? '',
            'tglMasuk' => (string) ($dataDaftarRi['entryDate'] ?? ''),
            'tglOperasi' => (string) $tglOperasi,
            'beratBadan' => trim((string) data_get($dataDaftarRi, 'pengkajianAwalPasienRawatInap.bagian4PemeriksaanFisik.tandaVital.bb', '')),
            'diagnosa' => trim((string) data_get($dataDaftarRi, 'pengkajianDokter.diagnosaAssesment.diagnosaAwal', ''))
                ?: trim((string) data_get($dataDaftarRi, 'pengkajianAwalPasienRawatInap.bagian1DataUmum.diagnosaMasuk', '')),
            'dpjp' => $dpjp,
            'konsultanList' => $konsultanList,
        ];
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
};
?>

{{-- input/change dihentikan di sini: memilih tanggal bukan isian, jangan sampai menandai tab Observasi "belum disimpan" --}}
<div x-on:input.stop x-on:change.stop>
    <x-tab variant="underline" wire:click="lihat" wire:loading.attr="disabled" wire:target="lihat"
        class="inline-flex items-center gap-2" title="Lihat dan cetak Monitoring Harian (A3)">
        <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
        </svg>
        Monitoring Harian
    </x-tab>

    @php
        $namaModal = "monitoring-harian-ri-{$riHdrNo}";
        $tanggalTerbaru = array_key_first($pilihanTanggal);
        $tanggalTerlama = array_key_last($pilihanTanggal);
    @endphp
    <x-modal :name="$namaModal" size="full" height="full">
        <div class="flex flex-col h-full">
            <x-modul-dokumen.header judul="Monitoring Harian Rawat Inap"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                :namaModal="$namaModal">
                Satu lembar = pukul 07:00 sampai 06:59 besoknya. Tanda oranye tidak ikut tercetak.
            </x-modul-dokumen.header>

            <div class="relative flex-1 min-h-0 p-3 bg-gray-100 dark:bg-gray-950/40">
                @if ($pilihanTanggal)
                    <iframe wire:key="lembar-monitoring-{{ $tanggal }}" srcdoc="{{ $this->pratinjau }}" title="Monitoring Harian {{ $pilihanTanggal[$tanggal] ?? '' }}"
                        class="w-full h-full bg-white border border-hairline rounded-lg shadow-sm dark:border-gray-700"></iframe>
                @endif
                <div wire:loading.flex wire:target="tanggal, geserHari" class="absolute inset-0 items-center justify-center bg-white/60 dark:bg-gray-900/60">
                    <x-loading size="md" />
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3 px-6 py-3 border-t border-hairline dark:border-gray-700">
                <div class="flex items-center gap-2">
                    <x-secondary-button type="button" wire:click="geserHari(-1)" wire:loading.attr="disabled" :disabled="$tanggal === $tanggalTerlama" class="gap-1">
                        <x-ikon nama="sebelumnya" /> Hari sebelumnya
                    </x-secondary-button>
                    <div class="w-40">
                        <x-select-input wire:model.live="tanggal" aria-label="Tanggal observasi">
                            @foreach ($pilihanTanggal as $nilaiTanggal => $labelTanggal)
                                <option value="{{ $nilaiTanggal }}">{{ $labelTanggal }}</option>
                            @endforeach
                        </x-select-input>
                    </div>
                    <x-secondary-button type="button" wire:click="geserHari(1)" wire:loading.attr="disabled" :disabled="$tanggal === $tanggalTerbaru" class="gap-1">
                        Hari berikutnya <x-ikon nama="berikutnya" />
                    </x-secondary-button>
                </div>
                <div class="flex items-center gap-2">
                    <x-secondary-button type="button" x-on:click="$dispatch('close-modal', { name: '{{ $namaModal }}' })"><x-ikon nama="batal" /> Tutup</x-secondary-button>
                    <x-cetak-button wire:click="cetak" label="Cetak PDF" title="Cetak PDF, kertas A3 mendatar" />
                </div>
            </div>
        </div>
    </x-modal>
</div>
