<?php

use App\Services\SatuSehat\BatalLayanan\LangkahBatalLayanan;
use App\Services\SatuSehat\BatalLayanan\LayananTerkirim;
use App\Services\SatuSehat\BatalLayanan\PencarianLayanan;
use App\Services\SatuSehat\Cek\RiwayatKunjunganSatuSehat;
use App\Services\SatuSehat\Kirim\DaftarLangkahKirim;
use App\Services\SatuSehat\Kirim\MesinKirim;
use App\Services\SatuSehat\StatusKirimSatuSehat;
use App\Support\TaskIdAntrean;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/*
 * BATAL LAYANAN SATUSEHAT — membereskan layanan yang sudah terkirim milik kunjungan yang dibatalkan (Task 99).
 * Daftar = kunjungan berstatus Batal di kasir, langsung dari tabel transaksi RJ/UGD/RI. Tombol Batal Layanan memakai
 * komponen task-id-99 tiap jalur (sama dengan titik-3 daftar pasien; RJ poli spesialis ikut lapor antrean BPJS). Masih ada
 * layanan terkirim -> petugas memilih mana yang dibatalkan; setelah semuanya beres, Encounter dibatalkan otomatis.
 */
new class extends Component {
    use WithPagination;

    private const NAMA_MODAL = 'batal-layanan-satu-sehat';

    /** menunggu (belum selesai, termasuk yang belum Batal Layanan sama sekali) | selesai */
    #[Url(as: 'status', history: true)]
    public string $filterStatus = 'menunggu';

    #[Url(as: 'q', history: true)]
    public string $searchKeyword = '';

    /** '' = semua | RJ | UGD | RI */
    #[Url(as: 'layanan', history: true)]
    public string $filterJalur = '';

    /** semua | bulanan | harian, menurut tanggal kunjungan (RI = tanggal masuk). Bawaan harian: dipindai tiap hari, batal lama sejak 2014 puluhan ribu. */
    #[Url(as: 'mode', history: true)]
    public string $filterMode = 'harian';

    #[Url(as: 'tgl', history: true)]
    public string $filterTanggal = ''; // dd/mm/yyyy

    #[Url(as: 'bln', history: true)]
    public string $filterBulan = ''; // mm/yyyy

    /** Kunjungan yang sedang dibuka di modal. */
    #[Locked]
    public string $jalurDibuka = '';
    #[Locked]
    public string $noKunjunganDibuka = '';
    public string $namaPasienDibuka = '';

    /** Kunci "Resource/id" yang toggle-nya menyala = akan dibatalkan. */
    public array $kunciLayananDipilihList = [];

    /** Pencarian yang gagal / terpotong pada klik Cari terakhir. */
    public array $galatPencarianList = [];

    /** Isi layanan di SATUSEHAT (RiwayatKunjunganSatuSehat::baca, sama dengan Cek di SATUSEHAT); kosong = belum / tidak terbaca. */
    #[Locked]
    public array $riwayatSatuSehat = [];
    #[Locked]
    public string $pesanGalatRiwayat = '';

    public function mount(): void
    {
        $this->filterStatus = $this->filterStatus === 'selesai' ? 'selesai' : 'menunggu';
        $this->filterTanggal = $this->filterTanggal ?: now()->format('d/m/Y');
        $this->filterBulan = $this->filterBulan ?: now()->format('m/Y');
    }

    public function updating($name): void
    {
        if (in_array($name, ['filterStatus', 'searchKeyword', 'filterJalur', 'filterMode', 'filterTanggal', 'filterBulan'], true)) {
            $this->resetPage();
        }
    }

    public function resetFilters(): void
    {
        $this->reset(['filterStatus', 'searchKeyword', 'filterJalur', 'filterMode']);
        $this->filterTanggal = now()->format('d/m/Y');
        $this->filterBulan = now()->format('m/Y');
        $this->resetPage();
    }

    /**
     * Rentang tanggal kunjungan: harian = satu hari, bulanan = satu bulan (akhir eksklusif), semua = null.
     * Isian tak valid / setengah diketik → hari ini / bulan ini.
     *
     * @return array{0: Carbon, 1: Carbon}|null
     */
    private function rentangTanggalKunjungan(): ?array
    {
        if ($this->filterMode === 'bulanan') {
            $awalBulan = preg_match('#^(\d{1,2})/(\d{4})$#', trim($this->filterBulan), $bagianBulan) && (int) $bagianBulan[1] >= 1 && (int) $bagianBulan[1] <= 12
                ? Carbon::create((int) $bagianBulan[2], (int) $bagianBulan[1], 1)->startOfDay()
                : now()->startOfMonth();

            return [$awalBulan, $awalBulan->copy()->addMonth()];
        }
        if ($this->filterMode === 'harian') {
            $awalHari = preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', trim($this->filterTanggal), $bagianTanggal) && checkdate((int) $bagianTanggal[2], (int) $bagianTanggal[1], (int) $bagianTanggal[3])
                ? Carbon::create((int) $bagianTanggal[3], (int) $bagianTanggal[2], (int) $bagianTanggal[1])->startOfDay()
                : now()->startOfDay();

            return [$awalHari, $awalHari->copy()->addDay()];
        }

        return null;
    }

    /* ---------------------------------- modal rincian ---------------------------------- */

    public function buka(string $jalur, int $noKunjungan, string $namaPasien): void
    {
        if (!in_array($jalur, ['RJ', 'UGD', 'RI'], true)) {
            return;
        }
        $this->jalurDibuka = $jalur;
        $this->noKunjunganDibuka = (string) $noKunjungan;
        $this->namaPasienDibuka = $namaPasien;
        $this->galatPencarianList = [];
        $this->riwayatSatuSehat = [];
        $this->pesanGalatRiwayat = '';
        $this->pilihLayananBawaan();
        $this->dispatch('open-modal', name: self::NAMA_MODAL);
        // Modal terbuka dulu dengan catatan SIRUS; isi dari SATUSEHAT (belasan GET) menyusul.
        $this->js('$wire.muatRiwayat()');
    }

    /** Baca isi layanan dari SATUSEHAT (hanya GET). Gagal → daftar tetap tampil dari catatan SIRUS. */
    public function muatRiwayat(): void
    {
        $this->riwayatSatuSehat = [];
        $this->pesanGalatRiwayat = '';
        $encounterId = (string) ($this->dataKunjunganDibuka()['satusehat']['encounterId'] ?? '');
        if ($encounterId === '') {
            return;
        }
        try {
            $this->riwayatSatuSehat = app(RiwayatKunjunganSatuSehat::class)->baca($encounterId);
        } catch (\Throwable $exception) {
            $this->pesanGalatRiwayat = str_contains($exception->getMessage(), 'resource not found: Encounter')
                ? 'Kunjungan ini tidak ditemukan di SATUSEHAT.'
                : 'Isi dari SATUSEHAT tidak terbaca: ' . mb_substr($exception->getMessage(), 0, 200);
        }
    }

    /**
     * Kartu modal, judul & urutan = Cek di SATUSEHAT. Isi baris dari SATUSEHAT bila terbaca; layanan yang tidak ada
     * di sana tetap tampil dari catatan SIRUS, supaya tidak ada layanan terpilih yang tak terlihat petugas.
     *
     * @return array<string, array{judul: string, jumlah: int, kelompokList: list<array{waktu: string, barisList: list<array>}>}>
     */
    private function susunKartuLayanan(array $layananPerKunci): array
    {
        $judulPerKartu = [];
        foreach (RiwayatKunjunganSatuSehat::BAGIAN as $kunciBagian => $judulBagian) {
            // Obat dipecah per kartu, bukan tab: pilihan yang menyala tidak boleh tersembunyi di tab lain.
            $judulPerKartu += $kunciBagian === 'obat'
                ? ['MedicationRequest' => 'Peresepan Obat', 'MedicationDispense' => 'Penebusan Obat', 'obatLain' => 'Pemberian & Riwayat Obat']
                : [$kunciBagian => $judulBagian];
        }
        $judulPerKartu['alergi'] = 'Alergi';

        $kelompokPerKartu = [];
        $kunciTampilList = [];
        $tambahBaris = function (string $kunciKartu, string $waktuKelompok, array $isiBaris, array $kunciLayananList) use (&$kelompokPerKartu, &$kunciTampilList, $layananPerKunci): void {
            $layananBarisList = array_values(array_intersect_key($layananPerKunci, array_flip($kunciLayananList)));
            $kunciPilihanList = array_column(array_filter($layananBarisList, fn(array $layanan) => $layanan['bisaDibatalkan'] && $layanan['dibatalkanPada'] === ''), 'kunci');
            $kelompokPerKartu[$kunciKartu][$waktuKelompok][] = $isiBaris + [
                'kunciBaris' => implode('+', $kunciLayananList),
                'kunciPilihan' => implode(',', $kunciPilihanList),
                'dipilih' => $kunciPilihanList !== [] && array_diff($kunciPilihanList, $this->kunciLayananDipilihList) === [],
                'dibatalkanPada' => $kunciPilihanList === [] ? (string) (array_values(array_filter(array_column($layananBarisList, 'dibatalkanPada')))[0] ?? '') : '',
                'belumTercatat' => count($layananBarisList) < count($kunciLayananList),
                'temuan' => in_array(true, array_column($layananBarisList, 'temuan'), true),
                'perluDilihat' => in_array(true, array_column($layananBarisList, 'perluDilihat'), true),
            ];
            array_push($kunciTampilList, ...$kunciLayananList);
        };
        $tambahEntriSatuSehat = function (string $kunciKartu, string $waktuKelompok, array $entriSatuSehat) use ($tambahBaris): void {
            $tambahBaris($kunciKartu, $waktuKelompok, [
                'label' => $entriSatuSehat['label'],
                'nilai' => $entriSatuSehat['nilai'],
                'keterangan' => $entriSatuSehat['keterangan'],
                'statusBatal' => $entriSatuSehat['dibatalkan'] ? $entriSatuSehat['status'] : '',
                'detail' => trim(($entriSatuSehat['jam'] ?? '') . ' · ' . ($entriSatuSehat['status'] ?: '-') . ' · diperbarui ' . $entriSatuSehat['diperbarui'] . ' · ' . $entriSatuSehat['referensi'], ' ·'),
            ], explode(' + ', $entriSatuSehat['referensi']));   // Tekanan Darah = Sistolik + Diastolik
        };

        foreach ($this->riwayatSatuSehat['bagianList'] ?? [] as $kunciBagian => $bagianSatuSehat) {
            foreach ($bagianSatuSehat['kelompokList'] as $kelompokWaktu) {
                $waktuKelompok = trim("{$kelompokWaktu['tanggal']} {$kelompokWaktu['bulan']} {$kelompokWaktu['tahun']}" . ($kelompokWaktu['jam'] !== '' ? " · {$kelompokWaktu['jam']}" : ''));
                foreach ($kelompokWaktu['entriList'] as $entriSatuSehat) {
                    $tambahEntriSatuSehat($kunciBagian === 'obat' ? $entriSatuSehat['jenisResource'] : $kunciBagian, $waktuKelompok, $entriSatuSehat);
                }
            }
        }
        foreach ($this->riwayatSatuSehat['alergiList'] ?? [] as $alergiSatuSehat) {
            $tambahEntriSatuSehat('alergi', '', $alergiSatuSehat);
        }

        $jenisPenunjangPerResource = ['ServiceRequest' => 'Permintaan', 'Specimen' => 'Spesimen', 'Observation' => 'Hasil', 'DiagnosticReport' => 'Laporan', 'ImagingStudy' => 'Citra'];
        foreach (array_diff_key($layananPerKunci, array_flip($kunciTampilList)) as $kunciLayanan => $layanan) {
            $layananPenunjang = in_array($layanan['nama'], ['Laboratorium', 'Radiologi', 'Pemeriksaan Alat'], true);
            $kunciKartu = match (true) {
                $layananPenunjang, in_array($layanan['resource'], ['ServiceRequest', 'DiagnosticReport'], true) => 'penunjang',
                $layanan['resource'] === 'Observation' => str_starts_with($layanan['nama'], 'Tanda Vital') ? 'tandaVital' : 'keluhan',
                $layanan['resource'] === 'Condition' => str_starts_with($layanan['nama'], 'Diagnosa') ? 'diagnosa' : 'keluhan',
                $layanan['resource'] === 'Procedure' => 'tindakan',
                in_array($layanan['resource'], ['MedicationRequest', 'MedicationDispense'], true) => $layanan['resource'],
                in_array($layanan['resource'], ['MedicationAdministration', 'MedicationStatement'], true) => 'obatLain',
                $layanan['resource'] === 'Composition' => 'resume',
                $layanan['resource'] === 'AllergyIntolerance' => 'alergi',
                default => 'lainnya',
            };
            $tambahBaris($kunciKartu, 'Dari catatan SIRUS', [
                'label' => $layanan['item'] !== '' ? $layanan['item'] : $layanan['nama'],
                'nilai' => '',
                'keterangan' => implode(' · ', array_filter([$layanan['item'] !== '' ? $layanan['nama'] : '', $layananPenunjang ? $jenisPenunjangPerResource[$layanan['resource']] ?? '' : ''])),
                'statusBatal' => '',
                'detail' => $kunciLayanan,
            ], [$kunciLayanan]);
        }

        $kartuLayananList = [];
        foreach ($judulPerKartu as $kunciKartu => $judulKartu) {
            if (!empty($kelompokPerKartu[$kunciKartu])) {
                $kartuLayananList[$kunciKartu] = [
                    'judul' => $judulKartu,
                    'jumlah' => array_sum(array_map('count', $kelompokPerKartu[$kunciKartu])),
                    'kelompokList' => array_map(fn(string $waktuKelompok, array $barisList) => ['waktu' => $waktuKelompok, 'barisList' => $barisList],
                        array_keys($kelompokPerKartu[$kunciKartu]), $kelompokPerKartu[$kunciKartu]),
                ];
            }
        }

        return $kartuLayananList;
    }

    /** Bawaan: semua dipilih kecuali riwayat pasien, temuan, dan yang pernah diputuskan dibiarkan. */
    private function pilihLayananBawaan(): void
    {
        $this->kunciLayananDipilihList = array_values(array_map(
            fn(array $layanan) => $layanan['kunci'],
            array_filter($this->layananKunjunganDibuka(), fn(array $layanan) => $layanan['bisaDibatalkan'] && $layanan['dibatalkanPada'] === ''
                && ($layanan['keputusan'] === LayananTerkirim::BATALKAN || ($layanan['keputusan'] === '' && !$layanan['perluDilihat'])))
        ));
    }

    /**
     * Toggle satu baris: menyala = dibatalkan, mati = dibiarkan. Baru tersimpan saat Batalkan ditekan.
     * Satu baris bisa memuat dua layanan dipisah koma (Tekanan Darah = Sistolik + Diastolik).
     */
    public function ubahPilihanLayanan(string $kunciPilihan): void
    {
        $kunciPilihanList = array_filter(explode(',', $kunciPilihan));
        $semuaSudahDipilih = array_diff($kunciPilihanList, $this->kunciLayananDipilihList) === [];
        $this->kunciLayananDipilihList = $semuaSudahDipilih
            ? array_values(array_diff($this->kunciLayananDipilihList, $kunciPilihanList))
            : array_values(array_unique([...$this->kunciLayananDipilihList, ...$kunciPilihanList]));
    }

    private function dataKunjunganDibuka(): array
    {
        if ($this->noKunjunganDibuka === '') {
            return [];
        }
        try {
            return DaftarLangkahKirim::sumberData($this->jalurDibuka)->baca($this->noKunjunganDibuka);
        } catch (\Throwable) {
            return [];
        }
    }

    private function layananKunjunganDibuka(): array
    {
        return LayananTerkirim::daftar($this->jalurDibuka, (array) ($this->dataKunjunganDibuka()['satusehat'] ?? []));
    }

    private function hitungLayananBelumBeres(): int
    {
        return count(LayananTerkirim::layananBelumBeres($this->jalurDibuka, (array) ($this->dataKunjunganDibuka()['satusehat'] ?? [])));
    }

    /** Cari layanan Encounter ini yang id-nya tidak tersimpan (hanya GET); temuan disimpan supaya ikut daftar. */
    #[Authorize('manajemen.rs.satu-sehat.batal-layanan-satu-sehat.batalkan')]
    public function cariDiSatuSehat(): void
    {
        $dataKunjungan = $this->dataKunjunganDibuka();
        $nodeSatuSehat = (array) ($dataKunjungan['satusehat'] ?? []);
        $encounterId = (string) ($nodeSatuSehat['encounterId'] ?? '');
        if ($encounterId === '' || TaskIdAntrean::waktuTask99($dataKunjungan) === '') {
            $this->dispatch('toast', type: 'error', message: 'Kunjungan ini tidak punya Encounter atau belum dibatalkan.');
            return;
        }
        try {
            $hasilPencarian = app(PencarianLayanan::class)->cari($encounterId);
            $kunciLayananTercatatList = array_keys(LayananTerkirim::daftar($this->jalurDibuka, $nodeSatuSehat));
            $temuanBaruList = array_values(array_filter($hasilPencarian['temuanList'],
                fn(array $temuan) => !in_array("{$temuan['resource']}/{$temuan['id']}", $kunciLayananTercatatList, true)));
            if ($temuanBaruList !== []) {
                DaftarLangkahKirim::sumberData($this->jalurDibuka)->simpanKeySatuSehat($this->noKunjunganDibuka, [
                    LayananTerkirim::KEY_TEMUAN => [...array_values((array) ($nodeSatuSehat[LayananTerkirim::KEY_TEMUAN] ?? [])), ...$temuanBaruList],
                ]);
            }
        } catch (\Throwable $exception) {
            $this->dispatch('toast', type: 'error', message: str_contains($exception->getMessage(), 'resource not found: Encounter')
                ? 'Kunjungan ini tidak ditemukan di SATUSEHAT.'
                : 'Pencarian gagal: ' . mb_substr($exception->getMessage(), 0, 200));
            return;
        }
        $this->galatPencarianList = $hasilPencarian['galatList'];
        $this->dispatch('toast', type: 'info', message: $temuanBaruList === []
            ? 'Tidak ada layanan lain yang ditemukan.'
            : count($temuanBaruList) . ' layanan ditemukan, belum dipilih. Periksa dulu sebelum dibatalkan.');
    }

    /** Simpan pilihan petugas (toggle menyala = batalkan, mati = biarkan) lalu mulai membatalkan. */
    #[Authorize('manajemen.rs.satu-sehat.batal-layanan-satu-sehat.batalkan')]
    public function batalkanLayananDipilih(): void
    {
        $dataKunjungan = $this->dataKunjunganDibuka();
        if (TaskIdAntrean::waktuTask99($dataKunjungan) === '') {
            $this->dispatch('toast', type: 'error', message: 'Kunjungan ini belum dibatalkan (Batal Layanan).');
            return;
        }
        if (($dataKunjungan[$this->jalurDibuka === 'RI' ? 'riStatus' : 'rjStatus'] ?? '') !== 'F') {
            $this->dispatch('toast', type: 'error', message: 'Transaksi kunjungan ini belum berstatus Batal di kasir.');
            return;
        }
        $keputusanPerKunci = [];
        foreach ($this->layananKunjunganDibuka() as $kunci => $layanan) {
            if ($layanan['bisaDibatalkan']) {
                $keputusanPerKunci[$kunci] = in_array($kunci, $this->kunciLayananDipilihList, true) || $layanan['dibatalkanPada'] !== ''
                    ? LayananTerkirim::BATALKAN : LayananTerkirim::BIARKAN;
            }
        }
        try {
            DaftarLangkahKirim::sumberData($this->jalurDibuka)->simpanKeySatuSehat($this->noKunjunganDibuka, [LayananTerkirim::KEY_KEPUTUSAN => $keputusanPerKunci]);
        } catch (\Throwable $exception) {
            $this->dispatch('toast', type: 'error', message: 'Pilihan tidak tersimpan: ' . mb_substr($exception->getMessage(), 0, 200));
            return;
        }
        $this->lanjutkanPembatalan();
    }

    /** Satu putaran (±15 detik). Masih ada yang belum beres dan tidak gagal → browser memanggil lagi; semua beres → Encounter. */
    #[Authorize('manajemen.rs.satu-sehat.batal-layanan-satu-sehat.batalkan')]
    public function lanjutkanPembatalan(): void
    {
        if ($this->noKunjunganDibuka === '') {
            return;
        }
        $jumlahBelumBeresSebelumnya = $this->hitungLayananBelumBeres();
        $hasilBatalLayanan = app(MesinKirim::class)->jalankan($this->jalurDibuka, LangkahBatalLayanan::NAMA, $this->noKunjunganDibuka, kirimManual: true);
        $jumlahLayananBelumBeres = $this->hitungLayananBelumBeres();
        $this->dispatch('toast', type: $hasilBatalLayanan->tipe, message: $hasilBatalLayanan->pesan);
        if (!$hasilBatalLayanan->berhasil) {
            return;
        }
        if ($jumlahLayananBelumBeres > 0) {
            if ($jumlahLayananBelumBeres < $jumlahBelumBeresSebelumnya) {
                $this->js('$wire.lanjutkanPembatalan()');
            }
            return;
        }
        $hasilBatalEncounter = app(MesinKirim::class)->jalankan($this->jalurDibuka, 'encounter', $this->noKunjunganDibuka, kirimManual: true);
        $this->dispatch('toast', type: $hasilBatalEncounter->tipe, message: $hasilBatalEncounter->pesan);
        if ($hasilBatalEncounter->berhasil) {
            $this->dispatch('close-modal', name: self::NAMA_MODAL);
        }
    }

    /* ---------------------------------- daftar kunjungan ---------------------------------- */

    /** Selesai diproses tombol Batal Layanan (komponen task-id-99 RJ/UGD/RI) → daftar dibaca ulang. */
    #[On('refresh-after-rj.saved')]
    #[On('refresh-after-ugd.saved')]
    #[On('refresh-after-ri.saved')]
    public function muatUlangDaftar(): void {}

    /** Kunjungan berstatus Batal ('F') di kasir dari tabel transaksi RJ, UGD, RI. Tanggal RI = tanggal masuk. */
    private function kunjunganBatalKasir(): Builder
    {
        $sumberTransaksiPerJalur = [
            'RJ' => ['rstxn_rjhdrs', 'rj_no', 'rj_status', 'rj_date', 'poli_id'],
            'UGD' => ['rstxn_ugdhdrs', 'rj_no', 'rj_status', 'rj_date', 'CAST(NULL AS NUMBER)'], // tidak lapor antrean BPJS
            'RI' => ['rstxn_rihdrs', 'rihdr_no', 'ri_status', 'entry_date', 'CAST(NULL AS NUMBER)'],
        ];
        if (isset($sumberTransaksiPerJalur[$this->filterJalur])) {
            $sumberTransaksiPerJalur = [$this->filterJalur => $sumberTransaksiPerJalur[$this->filterJalur]];
        }
        $rentangTanggalKunjungan = $this->rentangTanggalKunjungan();

        $gabunganKunjungan = null;
        foreach ($sumberTransaksiPerJalur as $jalur => [$tabelTransaksi, $kolomNomor, $kolomStatus, $kolomTanggal, $kolomPoli]) {
            $kunjunganJalur = DB::table($tabelTransaksi)
                ->selectRaw("'{$jalur}' as jalur, {$kolomNomor} as no_kunjungan, reg_no, {$kolomTanggal} as tgl_kunjungan, {$kolomPoli} as poli_id")
                ->where($kolomStatus, 'F');
            if ($rentangTanggalKunjungan) {
                [$awalKunjungan, $akhirKunjungan] = $rentangTanggalKunjungan;
                $kunjunganJalur->whereRaw("{$kolomTanggal} >= to_date(?, 'YYYY-MM-DD')", [$awalKunjungan->format('Y-m-d')])
                    ->whereRaw("{$kolomTanggal} < to_date(?, 'YYYY-MM-DD')", [$akhirKunjungan->format('Y-m-d')]);
            }
            $gabunganKunjungan = $gabunganKunjungan ? $gabunganKunjungan->unionAll($kunjunganJalur) : $kunjunganJalur;
        }

        return $gabunganKunjungan;
    }

    /** Lengkapi satu baris halaman aktif dari JSON kunjungan: waktu Batal Layanan, No. Encounter, balasan BPJS, dan tombolnya. */
    private function lengkapiKeadaanKunjungan(object $row): object
    {
        try {
            $dataKunjungan = DaftarLangkahKirim::sumberData($row->jalur)->baca((string) $row->no_kunjungan);
        } catch (\Throwable) {
            $dataKunjungan = [];
        }
        $waktuBatalLayanan = TaskIdAntrean::waktuTask99($dataKunjungan);
        $statusBatalBpjs = (string) ($dataKunjungan['taskIdPelayanan']['taskId99Status'] ?? '');

        $row->sudah_batal_layanan = $waktuBatalLayanan !== '';
        $row->keadaan = $row->sudah_batal_layanan ? ($row->pesan ?: "Batal Layanan tercatat {$waktuBatalLayanan}.") : 'Batal di kasir, belum Batal Layanan.';
        $row->belum_dikirim = ($dataKunjungan['satusehat']['encounterId'] ?? '') === '';
        $row->satu_sehat_beres = (int) $row->satu_sehat_beres === 1;

        // BPJS: '' = tidak perlu dilaporkan. Tanpa catatan (batal sebelum catatan ini ada) → kode di JSON kunjungan.
        $perluBpjs = $row->jalur === 'RJ' && (string) $row->spesialis_status === '1';
        $row->bpjs_beres = !$perluBpjs || $row->status_batal_bpjs === StatusKirimSatuSehat::BERHASIL
            || ($row->status_batal_bpjs === null && in_array($statusBatalBpjs, ['200', '208'], true));
        $row->perlu_catat_bpjs = $perluBpjs && $row->status_batal_bpjs !== StatusKirimSatuSehat::BERHASIL;
        $row->keadaan_bpjs = match (true) {
            !$perluBpjs => '',
            !$row->sudah_batal_layanan => 'Belum dilaporkan.',
            $row->status_batal_bpjs !== null => mb_strimwidth((string) $row->pesan_batal_bpjs, 0, 200, '...'),
            $row->bpjs_beres => 'Pembatalan antrean diterima BPJS.',
            $statusBatalBpjs === '' => 'Belum dilaporkan.',
            default => "Pembatalan antrean belum diterima BPJS (kode {$statusBatalBpjs}).",
        };
        $row->pesan_konfirmasi = $row->sudah_batal_layanan
            ? "Batal Layanan untuk {$row->reg_name} sudah tercatat ({$waktuBatalLayanan}). Jalankan lagi? Yang sudah berhasil dibatalkan tidak dikirim ulang."
            : "Batal Layanan {$row->reg_name} ({$row->jalur} {$row->no_kunjungan})? " . ($row->jalur === 'RJ' ? 'Dilaporkan ke antrean BPJS (poli spesialis) dan kunjungannya' : 'Kunjungannya')
                . ' dibatalkan di SATUSEHAT. TIDAK bisa dikembalikan.';

        return $row;
    }

    public function with(): array
    {
        $dataKunjunganDibuka = $this->dataKunjunganDibuka();
        $layananPerKunci = LayananTerkirim::daftar($this->jalurDibuka, (array) ($dataKunjunganDibuka['satusehat'] ?? []));
        $jumlahBelumDibatalkan = 0;
        foreach ($layananPerKunci as $layanan) {
            $jumlahBelumDibatalkan += $layanan['bisaDibatalkan'] && $layanan['dibatalkanPada'] === '' ? 1 : 0;
        }

        // SATUSEHAT beres = Batal Layanan BERHASIL, atau tanpa baris itu bila hanya Encounter yang perlu dibatalkan / tidak ada yang dikirim.
        // Encounter yang dibatalkan sebelum menu ini ada ("(Task 99)") belum beres: layanan lainnya belum pernah dibereskan.
        $sqlSatuSehatBeres = "CASE WHEN bl.status_kirim = '" . StatusKirimSatuSehat::BERHASIL . "' THEN 1
                WHEN bl.jalur IS NULL AND enc.status_kirim <> '" . StatusKirimSatuSehat::GAGAL . "' AND enc.pesan LIKE '%(Batal Layanan)%' THEN 1
                ELSE 0 END";

        // Patokan daftar = transaksi berstatus Batal di kasir, langsung dari tabel transaksi (keputusan user 2026-12-30):
        // yang belum pernah dikirim ke SATUSEHAT pun tetap tampil. Catatan kirim hanya menentukan sudah / belum selesai.
        $query = DB::query()->fromSub($this->kunjunganBatalKasir(), 'kb')
            ->leftJoin(StatusKirimSatuSehat::TABEL . ' as bl', fn($join) => $join->on('bl.jalur', '=', 'kb.jalur')->on('bl.no_kunjungan', '=', 'kb.no_kunjungan')
                ->on('bl.langkah', '=', DB::raw("'" . LangkahBatalLayanan::NAMA . "'")))
            ->leftJoin(StatusKirimSatuSehat::TABEL . ' as enc', fn($join) => $join->on('enc.jalur', '=', 'kb.jalur')->on('enc.no_kunjungan', '=', 'kb.no_kunjungan')
                ->on('enc.langkah', '=', DB::raw("'encounter'")))
            ->leftJoin(StatusKirimSatuSehat::TABEL . ' as bp', fn($join) => $join->on('bp.jalur', '=', 'kb.jalur')->on('bp.no_kunjungan', '=', 'kb.no_kunjungan')
                ->on('bp.langkah', '=', DB::raw("'" . StatusKirimSatuSehat::BATAL_ANTREAN_BPJS . "'")))
            ->leftJoin('rsmst_polis as po', 'po.poli_id', '=', 'kb.poli_id')
            ->leftJoin('rsmst_pasiens as ps', 'ps.reg_no', '=', 'kb.reg_no')
            ->select('kb.jalur', 'kb.no_kunjungan', 'ps.reg_no', 'ps.reg_name', 'ps.sex', 'ps.address',
                DB::raw('COALESCE(bl.pesan, enc.pesan) as pesan'),
                DB::raw('COALESCE(bl.user_name, enc.user_name) as user_name'),
                DB::raw("CASE WHEN bl.jalur IS NOT NULL OR enc.pesan LIKE '%dibatalkan di SATUSEHAT (Task 99)%' THEN 1 ELSE 0 END as ada_pilihan_layanan"),
                DB::raw("{$sqlSatuSehatBeres} as satu_sehat_beres"),
                'po.spesialis_status', 'bp.status_kirim as status_batal_bpjs', 'bp.pesan as pesan_batal_bpjs',
                DB::raw("to_char(ps.birth_date,'dd/mm/yyyy') as birth_date"),
                DB::raw("to_char(COALESCE(bl.waktu_terakhir, enc.waktu_terakhir), 'DD/MM/YYYY HH24:MI') as waktu_terakhir_str"),
                DB::raw("to_char(kb.tgl_kunjungan, 'DD/MM/YYYY HH24:MI') as tgl_kunjungan_str"))
            // Selesai = SATUSEHAT beres DAN BPJS beres (keputusan user 2026-12-30). BPJS hanya untuk RJ poli spesialis; tanpa catatan = belum beres.
            ->whereRaw("CASE WHEN ({$sqlSatuSehatBeres}) = 1 AND (kb.jalur <> 'RJ' OR COALESCE(po.spesialis_status, '0') <> '1' OR bp.status_kirim = '" . StatusKirimSatuSehat::BERHASIL . "') THEN 1 ELSE 0 END = ?", [$this->filterStatus === 'selesai' ? 1 : 0]);

        if (filled(trim($this->searchKeyword))) {
            $keyword = '%' . mb_strtoupper(trim($this->searchKeyword)) . '%';
            $query->where(function ($subQuery) use ($keyword) {
                $subQuery->whereRaw('UPPER(ps.reg_name) LIKE ?', [$keyword])
                    ->orWhereRaw('UPPER(ps.reg_no) LIKE ?', [$keyword])
                    ->orWhereRaw('TO_CHAR(kb.no_kunjungan) LIKE ?', [$keyword]);
            });
        }

        return [
            'rows' => $query->orderByDesc('kb.tgl_kunjungan')->orderByDesc('kb.no_kunjungan')->paginate(25)->through(fn(object $row) => $this->lengkapiKeadaanKunjungan($row)),
            'kartuLayananList' => $this->susunKartuLayanan($layananPerKunci),
            'encounterIdDibuka' => (string) ($dataKunjunganDibuka['satusehat']['encounterId'] ?? ''),
            'jumlahBelumDibatalkan' => $jumlahBelumDibatalkan,
            'waktuBatalKunjungan' => TaskIdAntrean::waktuTask99($dataKunjunganDibuka),
            'transaksiSudahBatal' => ($dataKunjunganDibuka[$this->jalurDibuka === 'RI' ? 'riStatus' : 'rjStatus'] ?? '') === 'F',
        ];
    }
};
?>

<div>
    <x-page-title title="Batal Layanan SATUSEHAT"
        subtitle="Kunjungan RJ, UGD, dan RI yang sudah Batal di kasir. Selesai = SATUSEHAT dan BPJS (RJ poli spesialis) sudah beres." />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-2 pb-6">

            {{-- TOOLBAR --}}
            <div class="flex flex-wrap items-end gap-3">
                <div class="w-full sm:flex-1 sm:min-w-[12rem]">
                    <x-input-label value="Pencarian" />
                    <x-text-input wire:model.live.debounce.300ms="searchKeyword" class="block w-full mt-1" placeholder="Cari Nama / No RM / No Kunjungan..." />
                </div>
                <x-filter-periode :mode="$filterMode" :semua="true" labelBulan="Bulan Kunjungan" labelTanggal="Tanggal Kunjungan" />
                <div class="w-full sm:w-44">
                    <x-input-label value="Layanan" />
                    <x-select-input wire:model.live="filterJalur" class="w-full mt-1">
                        <option value="">Semua</option>
                        <option value="RJ">Rawat Jalan</option>
                        <option value="UGD">UGD</option>
                        <option value="RI">Rawat Inap</option>
                    </x-select-input>
                </div>
                <div class="w-full sm:w-72">
                    <x-input-label value="Status" />
                    <x-select-input wire:model.live="filterStatus" class="w-full mt-1">
                        <option value="menunggu">Belum selesai</option>
                        <option value="selesai">Sudah selesai</option>
                    </x-select-input>
                </div>
                <x-toolbar-refresh-reset :label="null" />
            </div>

            {{-- DAFTAR KUNJUNGAN --}}
            <div class="flex flex-col flex-1 min-h-0 mt-4 border shadow-sm bg-canvas border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                    <table class="w-full min-w-[900px] text-sm">
                        <thead class="sticky top-0 z-10 [&_th]:bg-surface-card dark:[&_th]:bg-gray-800">
                            <tr class="text-xs font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                                <th class="px-4 py-3">Pasien</th>
                                <th class="px-4 py-3">Kunjungan</th>
                                <th class="px-4 py-3">Keadaan</th>
                                <th class="px-4 py-3">Terakhir</th>
                                <th class="px-4 py-3 text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-hairline dark:divide-gray-700">
                            @forelse ($rows as $row)
                                <tr wire:key="batal-layanan-{{ $row->jalur }}-{{ $row->no_kunjungan }}">
                                    <td class="px-4 py-3 align-top">
                                        <x-list.identitas-pasien :regNo="$row->reg_no" :nama="$row->reg_name" :sex="$row->sex" :tglLahir="$row->birth_date" :alamat="$row->address" />
                                    </td>
                                    <td class="px-4 py-3 align-top">
                                        <x-badge variant="brand">{{ ['RJ' => 'Rawat Jalan', 'UGD' => 'UGD', 'RI' => 'Rawat Inap'][$row->jalur] ?? $row->jalur }}</x-badge>
                                        <div class="mt-1 font-semibold text-ink dark:text-gray-100">{{ $row->jalur }} {{ $row->no_kunjungan }}</div>
                                        <div class="text-muted dark:text-gray-400">{{ $row->tgl_kunjungan_str ?? '-' }}</div>
                                    </td>
                                    <td class="px-4 py-3 align-top text-body dark:text-gray-300">
                                        <div><span class="font-semibold">SATUSEHAT:</span> {{ $row->keadaan }}</div>
                                        @if ($row->belum_dikirim)
                                            <div class="mt-1 font-medium text-red-700 dark:text-red-400">Belum pernah dikirim ke SATUSEHAT (tidak ada No. Encounter).</div>
                                        @endif
                                        @if ($row->keadaan_bpjs !== '')
                                            <div @class(['mt-1 break-words', 'font-medium text-red-700 dark:text-red-400' => !$row->bpjs_beres])><span class="font-semibold">BPJS:</span> {{ $row->keadaan_bpjs }}</div>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 align-top text-muted dark:text-gray-400">
                                        <div>{{ $row->waktu_terakhir_str ?? '-' }}</div>
                                        @if ($row->waktu_terakhir_str)
                                            <div>{{ $row->user_name ?? 'Otomatis' }}</div>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-center align-top">
                                        @if ($row->sudah_batal_layanan && $row->satu_sehat_beres)
                                            <x-secondary-button type="button" wire:click="buka('{{ $row->jalur }}', {{ (int) $row->no_kunjungan }}, {{ \Illuminate\Support\Js::from((string) $row->reg_name) }})"><x-ikon nama="lihat" /> Lihat</x-secondary-button>
                                        @elseif ($row->sudah_batal_layanan && $row->ada_pilihan_layanan)
                                            <x-danger-button wire:click="buka('{{ $row->jalur }}', {{ (int) $row->no_kunjungan }}, {{ \Illuminate\Support\Js::from((string) $row->reg_name) }})"><x-ikon nama="lihat" /> Pilih Layanan</x-danger-button>
                                        @endif
                                        {{-- Belum Batal Layanan, atau perlu diulang (Encounter / BPJS belum diterima). Dialognya ada di host task-id-99 di bawah. --}}
                                        @if (!$row->sudah_batal_layanan || $row->perlu_catat_bpjs || (!$row->satu_sehat_beres && !$row->ada_pilihan_layanan))
                                            @can(strtolower($row->jalur) . '.daftar.batalTaskId99')
                                                <x-danger-button class="mt-1" x-on:click="$dispatch('task-id-batal-konfirmasi-{{ strtolower($row->jalur) }}', { no: {{ (int) $row->no_kunjungan }}, pesan: {{ \Illuminate\Support\Js::from($row->pesan_konfirmasi) }} })"><x-ikon nama="batalkan" /> Batal Layanan</x-danger-button>
                                            @endcan
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <x-baris-kosong :kolom="5" pesan="Tidak ada kunjungan pada pilihan ini." />
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="px-4 py-3 border-t border-hairline dark:border-gray-700">{{ $rows->links() }}</div>
            </div>
        </div>
    </div>

    {{-- Host aksi Batal Layanan per jalur, sama dengan yang dipakai titik-3 Daftar RJ / UGD / RI. --}}
    @can('rj.daftar.batalTaskId99')
        <livewire:pages::transaksi.rj.task-id-pelayanan.task-id-99 wire:key="batal-layanan-task-id-99-rj" />
    @endcan
    @can('ugd.daftar.batalTaskId99')
        <livewire:pages::transaksi.ugd.task-id-pelayanan.task-id-99 wire:key="batal-layanan-task-id-99-ugd" />
    @endcan
    @can('ri.daftar.batalTaskId99')
        <livewire:pages::transaksi.ri.task-id-pelayanan.task-id-99 wire:key="batal-layanan-task-id-99-ri" />
    @endcan

    {{-- RINCIAN LAYANAN — bingkai baku Modul Dokumen (docs/modul-dokumen-ri-pattern.md §2a): header · display pasien · isi · footer --}}
    <x-modal name="batal-layanan-satu-sehat" size="full" height="full">
        {{-- Bingkai & kartu = Cek di SATUSEHAT (cek-satu-sehat): kiri periode pemeriksaan, kanan display pasien + kartu per bagian. --}}
        <div class="flex flex-col min-h-full" x-data="{ detailTeknis: false }">
            <x-modul-dokumen.header judul="Batal Layanan SATUSEHAT" ikon="M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728A9 9 0 015.636 5.636m12.728 12.728L5.636 5.636"
                :jalur="$jalurDibuka ?: null" namaModal="batal-layanan-satu-sehat">
                {{ $jalurDibuka }} {{ $noKunjunganDibuka }} · {{ $namaPasienDibuka }} · dibatalkan {{ $waktuBatalKunjungan ?: '-' }}
                <x-slot:badge>
                    @if ($jumlahBelumDibatalkan > 0)
                        <x-badge class="shrink-0 whitespace-nowrap" variant="warning">{{ count($kunciLayananDipilihList) }} dari {{ $jumlahBelumDibatalkan }} dipilih</x-badge>
                    @endif
                </x-slot:badge>
            </x-modul-dokumen.header>

            <div class="grid items-start flex-1 grid-cols-1 gap-4 px-4 py-3 bg-surface-soft lg:grid-cols-[18rem_minmax(0,1fr)] dark:bg-gray-950/20">
                {{-- KIRI: periode pemeriksaan --}}
                <div class="flex flex-col border rounded-2xl border-hairline bg-surface-elevated lg:sticky lg:top-3 dark:bg-gray-800/60 dark:border-gray-700">
                    <div class="flex items-center justify-between gap-2 px-4 py-2 border-b border-hairline dark:border-gray-700">
                        <span class="text-sm font-semibold text-ink dark:text-gray-100">Periode pemeriksaan</span>
                        <x-toolbar-refresh-reset refreshAction="muatRiwayat" resetAction="">
                            <button type="button" x-on:click="detailTeknis = !detailTeknis" title="Detail teknis (jam, status, diperbarui, id resource)"
                                :class="detailTeknis ? 'bg-blue-50 dark:bg-blue-900/20' : ''"
                                class="inline-flex items-center px-2.5 py-2.5 text-sm font-medium text-gray-600 transition-colors duration-150 hover:bg-gray-100 focus:outline-none dark:text-gray-300 dark:hover:bg-gray-800">
                                <span class="sr-only">Detail teknis</span>
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4" />
                                </svg>
                            </button>
                        </x-toolbar-refresh-reset>
                    </div>
                    <div class="p-3 space-y-3">
                        <div wire:loading wire:target="muatRiwayat" class="text-sm text-muted dark:text-gray-400">Membaca isi dari SATUSEHAT...</div>
                        @if ($riwayatSatuSehat !== [])
                            @php $encounterSatuSehat = $riwayatSatuSehat['encounter']; @endphp
                            <div class="flex items-center gap-2 text-sm font-semibold text-ink dark:text-gray-100">
                                <span class="w-2.5 h-2.5 rounded-full bg-brand-green dark:bg-brand-lime"></span> {{ $encounterSatuSehat['tanggal'] }}
                            </div>
                        @endif
                        <div class="p-3 border rounded-xl border-brand-lime/40 bg-brand-lime/10 dark:bg-brand-lime/5">
                            <x-badge variant="brand">{{ ['RJ' => 'Rawat Jalan', 'UGD' => 'IGD', 'RI' => 'Rawat Inap'][$jalurDibuka] ?? '-' }}</x-badge>
                            <div class="mt-2 text-sm text-ink dark:text-gray-100">{{ config('satusehat.organization_name') }}</div>
                        </div>
                        @if ($riwayatSatuSehat !== [])
                            <dl class="space-y-2 text-sm text-body dark:text-gray-300">
                                <div class="flex justify-between gap-2"><dt class="text-muted dark:text-gray-400">Status</dt><dd class="font-semibold">{{ $encounterSatuSehat['status'] }}</dd></div>
                                <div class="flex justify-between gap-2"><dt class="text-muted dark:text-gray-400">Mulai</dt><dd>{{ $encounterSatuSehat['mulai'] }}</dd></div>
                                <div class="flex justify-between gap-2"><dt class="text-muted dark:text-gray-400">Selesai</dt><dd>{{ $encounterSatuSehat['selesai'] }}</dd></div>
                                @foreach ($encounterSatuSehat['pesertaList'] as $pesertaEncounter)
                                    <div><dt class="text-muted dark:text-gray-400">Dokter</dt><dd>{{ $pesertaEncounter }}</dd></div>
                                @endforeach
                                @foreach ($encounterSatuSehat['lokasiList'] as $lokasiEncounter)
                                    <div><dt class="text-muted dark:text-gray-400">Lokasi</dt><dd>{{ $lokasiEncounter }}</dd></div>
                                @endforeach
                                @if ($encounterSatuSehat['caraKeluar'] !== '')
                                    <div><dt class="text-muted dark:text-gray-400">Cara keluar</dt><dd>{{ $encounterSatuSehat['caraKeluar'] }}</dd></div>
                                @endif
                                <div class="flex justify-between gap-2"><dt class="text-muted dark:text-gray-400">Diagnosa terkait</dt><dd>{{ $encounterSatuSehat['jumlahDiagnosa'] }}</dd></div>
                            </dl>
                        @endif
                        <div x-show="detailTeknis" x-cloak class="pt-2 space-y-1 text-xs border-t border-hairline dark:border-gray-700 text-muted dark:text-gray-400">
                            @if ($riwayatSatuSehat !== [])
                                <div>{{ implode(' → ', $encounterSatuSehat['riwayatStatusList']) ?: '-' }}</div>
                                <div class="font-mono">diperbarui {{ $encounterSatuSehat['diperbarui'] }}</div>
                            @endif
                            <div class="font-mono break-all">Encounter/{{ $encounterIdDibuka ?: '-' }}</div>
                        </div>
                    </div>
                </div>

                {{-- KANAN: display pasien · peringatan · kartu per bagian --}}
                <div class="min-w-0 space-y-4">
                @if ($noKunjunganDibuka !== '')
                    @if ($jalurDibuka === 'RJ')
                        <livewire:pages::transaksi.rj.display-pasien-rj.display-pasien-rj :rjNo="$noKunjunganDibuka" wire:key="batal-layanan-display-pasien-rj-{{ $noKunjunganDibuka }}" />
                    @elseif ($jalurDibuka === 'UGD')
                        <livewire:pages::transaksi.ugd.display-pasien-ugd.display-pasien-ugd :rjNo="$noKunjunganDibuka" wire:key="batal-layanan-display-pasien-ugd-{{ $noKunjunganDibuka }}" />
                    @elseif ($jalurDibuka === 'RI')
                        <livewire:pages::transaksi.ri.display-pasien-ri.display-pasien-ri :riHdrNo="$noKunjunganDibuka" wire:key="batal-layanan-display-pasien-ri-{{ $noKunjunganDibuka }}" />
                    @endif

                    @if (!$transaksiSudahBatal)
                        <div class="p-3 text-sm rounded-lg bg-warning-tint text-warning-deep dark:bg-amber-900/30 dark:text-amber-200">
                            Transaksi kunjungan ini belum berstatus Batal. Batalkan dulu di kasir, baru layanannya bisa dibatalkan di sini.
                        </div>
                    @endif
                @endif

                @if ($galatPencarianList !== [])
                    <div class="p-3 text-sm rounded-lg bg-warning-tint text-warning-deep dark:bg-amber-900/30 dark:text-amber-200">
                        <div class="font-semibold">Pencarian belum lengkap:</div>
                        @foreach ($galatPencarianList as $galatPencarian)
                            <div>{{ $galatPencarian }}</div>
                        @endforeach
                    </div>
                @endif

                @if ($pesanGalatRiwayat !== '')
                    <div class="p-3 text-sm rounded-lg bg-warning-tint text-warning-deep dark:bg-amber-900/30 dark:text-amber-200">
                        {{ $pesanGalatRiwayat }} Daftar di bawah memakai catatan SIRUS.
                    </div>
                @elseif (($riwayatSatuSehat['galatList'] ?? []) !== [])
                    <div class="p-3 text-xs border rounded-xl border-amber-200 bg-amber-50 text-warning-deep dark:bg-amber-900/20 dark:border-amber-800 dark:text-amber-200">
                        Sebagian isi tidak terbaca dari SATUSEHAT (layanannya tetap tampil dari catatan SIRUS):
                        @foreach ($riwayatSatuSehat['galatList'] as $galatRiwayat)
                            <div class="font-mono">{{ $galatRiwayat }}</div>
                        @endforeach
                    </div>
                @endif

                <div class="grid items-start gap-4 md:grid-cols-2 xl:grid-cols-3">
                    @forelse ($kartuLayananList as $kunciKartu => $kartuLayanan)
                        <x-modul-dokumen.kartu :judul="$kartuLayanan['judul']" :tampilTombol="false" :jumlah="$kartuLayanan['jumlah']" satuan="data"
                            wire:key="batal-layanan-kartu-{{ $noKunjunganDibuka }}-{{ $kunciKartu }}">
                            <div class="space-y-4">
                                @foreach ($kartuLayanan['kelompokList'] as $kelompokLayanan)
                                    <div wire:key="kelompok-{{ $kunciKartu }}-{{ md5($kelompokLayanan['waktu']) }}">
                                        <div class="divide-y divide-hairline dark:divide-gray-800">
                                            @foreach ($kelompokLayanan['barisList'] as $barisLayanan)
                                                <div wire:key="layanan-{{ $barisLayanan['kunciBaris'] }}" class="py-1.5 text-sm">
                                                    <div class="flex items-start justify-between gap-3">
                                                        <div class="min-w-0">
                                                            <div @class(['text-ink dark:text-gray-100' => $barisLayanan['statusBatal'] === '' && $barisLayanan['dibatalkanPada'] === '', 'line-through text-muted dark:text-gray-500' => $barisLayanan['statusBatal'] !== '' || $barisLayanan['dibatalkanPada'] !== ''])>
                                                                <span class="font-medium">{{ $barisLayanan['label'] }}</span>@if ($barisLayanan['nilai'] !== ''): <span class="font-semibold">{{ $barisLayanan['nilai'] }}</span>@endif
                                                            </div>
                                                            @if ($barisLayanan['keterangan'] !== '')
                                                                <div class="pl-2 mt-0.5 text-xs border-l-2 border-hairline text-muted dark:border-gray-700 dark:text-gray-400">{{ $barisLayanan['keterangan'] }}</div>
                                                            @endif
                                                        </div>
                                                        @if ($barisLayanan['kunciPilihan'] !== '')
                                                            <div class="shrink-0">
                                                                <x-toggle :current="$barisLayanan['dipilih'] ? '1' : '0'" trueValue="1" falseValue="0"
                                                                    wireClick="ubahPilihanLayanan('{{ $barisLayanan['kunciPilihan'] }}')">{{ $barisLayanan['dipilih'] ? 'Batalkan' : 'Biarkan' }}</x-toggle>
                                                            </div>
                                                        @endif
                                                    </div>
                                                    @if ($barisLayanan['dibatalkanPada'] !== '')
                                                        <x-badge class="mt-0.5" variant="danger">dibatalkan {{ $barisLayanan['dibatalkanPada'] }}</x-badge>
                                                    @elseif ($barisLayanan['statusBatal'] !== '')
                                                        <x-badge class="mt-0.5" variant="danger">dibatalkan ({{ $barisLayanan['statusBatal'] }})</x-badge>
                                                    @elseif ($barisLayanan['temuan'] || $barisLayanan['belumTercatat'])
                                                        <x-badge class="mt-0.5" variant="warning">Tidak tercatat di SIRUS</x-badge>
                                                    @elseif ($barisLayanan['kunciPilihan'] === '')
                                                        <x-badge class="mt-0.5" variant="gray">Tidak bisa dibatalkan dari sini</x-badge>
                                                    @elseif ($barisLayanan['perluDilihat'])
                                                        <x-badge class="mt-0.5" variant="info">Riwayat pasien, periksa dulu</x-badge>
                                                    @endif
                                                    <div x-show="detailTeknis" x-cloak class="mt-0.5 font-mono text-[11px] text-muted dark:text-gray-500 break-all">{{ $barisLayanan['detail'] }}</div>
                                                </div>
                                            @endforeach
                                        </div>
                                        @if ($kelompokLayanan['waktu'] !== '')
                                            <div class="mt-1 text-xs text-right text-muted dark:text-gray-400">{{ $kelompokLayanan['waktu'] }}</div>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </x-modul-dokumen.kartu>
                    @empty
                        <x-pesan-kosong class="md:col-span-2 xl:col-span-3" pesan="Tidak ada layanan terkirim yang tercatat di SIRUS.">Tekan Cari layanan yang belum tercatat bila ragu, atau Batalkan untuk menandai kunjungan ini selesai.</x-pesan-kosong>
                    @endforelse
                </div>
                </div>
            </div>

            {{-- Markup = x-modul-dokumen.footer; ditulis di sini karena tombolnya bukan Simpan (Cari layanan yang belum tercatat + konfirmasi Batalkan). --}}
            <div class="sticky bottom-0 z-10 px-6 py-4 border-t bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p class="text-sm text-muted dark:text-gray-400">
                        <span wire:loading.remove wire:target="batalkanLayananDipilih, lanjutkanPembatalan, cariDiSatuSehat">Toggle menyala = dibatalkan di SATUSEHAT. Mati = dibiarkan. Encounter dibatalkan otomatis paling akhir.</span>
                        <span wire:loading wire:target="batalkanLayananDipilih, lanjutkanPembatalan, cariDiSatuSehat">Sedang diproses, jangan tutup halaman ini...</span>
                    </p>
                    <div class="flex flex-wrap items-center justify-end gap-3">
                        <x-secondary-button type="button" x-on:click="$dispatch('close-modal', { name: 'batal-layanan-satu-sehat' })"><x-ikon nama="batal" ukuran="w-5 h-5" /> Tutup</x-secondary-button>
                        @can('manajemen.rs.satu-sehat.batal-layanan-satu-sehat.batalkan')
                            <x-secondary-button type="button" wire:click="cariDiSatuSehat" wire:loading.attr="disabled" wire:target="cariDiSatuSehat, batalkanLayananDipilih, lanjutkanPembatalan"><x-ikon nama="cari" ukuran="w-5 h-5" /> Cari layanan yang belum tercatat</x-secondary-button>
                            @if ($transaksiSudahBatal && ($filterStatus !== 'selesai' || $jumlahBelumDibatalkan > 0))
                                <x-confirm-button variant="danger" action="batalkanLayananDipilih()" wireTarget="batalkanLayananDipilih, lanjutkanPembatalan, cariDiSatuSehat" title="Batal Layanan SATUSEHAT"
                                    message="Layanan yang toggle-nya menyala dibatalkan di SATUSEHAT dan tidak bisa dikembalikan. Yang mati dibiarkan. Setelah itu Encounter ikut dibatalkan."
                                    confirmText="Ya, batalkan"><x-ikon nama="batalkan" ukuran="w-5 h-5" /> Batalkan</x-confirm-button>
                            @endif
                        @endcan
                    </div>
                </div>
            </div>
        </div>
    </x-modal>
</div>
