<?php
// TAB SATUSEHAT KAMAR & SATUSEHAT POLI — master RS (ACUAN) dipasangkan dengan Location SATUSEHAT (dimuat otomatis saat tab dibuka).
// Satu komponen dipasang dua kali oleh ../../⚡master-kamar.blade.php: jenis="kamar" (rsmst_rooms.room_uuid) dan
// jenis="poli" (rsmst_polis.poli_uuid). Pola tabel & toolbar = tab SIRS Kemenkes.
// Pemetaan: App\Support\SatuSehat\PemetaanLocationSatuSehat · kirim: App\Services\SatuSehat\Location\LayananLocationSatuSehat
// (layanan yang sama dipakai detail kamar & form Master Poli).
// Aksi: Daftarkan, Tautkan (simpan UUID), Samakan (nama/kelas/tipe fisik/kode), Aktifkan/Nonaktifkan, Kosongkan UUID,
// Selaraskan Semua. Location SATUSEHAT tak bisa dihapus — hanya dinonaktifkan.

use Livewire\Component;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use App\Services\SatuSehat\Location\LayananLocationSatuSehat;
use App\Support\SatuSehat\PemetaanLocationSatuSehat;
use App\Support\CakupanLocationKamar;
use App\Support\CakupanLocationPoli;

new class extends Component {
    /** 'kamar' | 'poli' — ditetapkan pembungkus, tak bisa diubah dari browser. */
    #[Locked]
    public string $jenis = 'kamar';

    /* --- Location SATUSEHAT (API) --- */
    public string $satuSehatError = '';
    public array  $locationList   = [];
    public bool   $sudahTarik     = false;

    /* --- Filter toolbar (berlaku di layar saja) --- */
    public string $searchKeyword = '';
    public string $filterKelas = '';
    public string $filterStatus = '';

    public function mount(string $jenis = 'kamar'): void
    {
        $this->jenis = $jenis === 'poli' ? 'poli' : 'kamar';
    }

    public function resetFilters(): void
    {
        $this->reset(['searchKeyword', 'filterKelas', 'filterStatus']);
    }

    public function pilihKelas(string $kodeKelas): void
    {
        $this->filterKelas = $this->filterKelas === $kodeKelas ? '' : $kodeKelas;
    }

    public function pilihStatus(string $status): void
    {
        if (!array_key_exists($status, PemetaanLocationSatuSehat::LABEL_STATUS)) {
            return;
        }
        $this->filterStatus = $this->filterStatus === $status ? '' : $status;
    }

    public function labelMaster(): string
    {
        return $this->jenis === 'kamar' ? 'Kamar' : 'Poli';
    }

    public function bolehUbah(): bool
    {
        return Gate::allows($this->jenis === 'kamar' ? 'master.kamar.ubah' : 'master.poli.ubah');
    }

    /** Daftar kelas SATUSEHAT jalur ini (kamar: rawat inap, poli: rawat jalan). */
    public function daftarKelas(): array
    {
        return $this->jenis === 'kamar' ? LayananLocationSatuSehat::KELAS_RAWAT_INAP : LayananLocationSatuSehat::KELAS_RAWAT_JALAN;
    }

    #[Computed]
    public function barisPemetaan(): array
    {
        if (!$this->sudahTarik || $this->satuSehatError !== '') {
            return [];
        }

        return PemetaanLocationSatuSehat::susun($this->jenis, $this->locationList);
    }

    #[Computed]
    public function rows(): array
    {
        $keyword = mb_strtoupper(trim($this->searchKeyword));

        return collect($this->barisPemetaan)
            ->when($keyword !== '', fn ($rows) => $rows->filter(fn ($row) => str_contains(mb_strtoupper(implode(' ', [
                $row['master']['nama'] ?? '', $row['master']['grup'] ?? '', $row['master']['kode'] ?? '',
                $row['location']['nama'] ?? '', $row['location']['id'] ?? '', $row['location']['identifier'] ?? '',
            ])), $keyword)))
            ->when($this->filterKelas !== '', fn ($rows) => $rows->filter(fn ($row) => ($row['master']['isi']['kelasKode'] ?? '') === $this->filterKelas))
            ->when($this->filterStatus !== '', fn ($rows) => $rows->where('status', $this->filterStatus))
            ->values()
            ->all();
    }

    /** Rekap master + jumlah per status + per kelas SATUSEHAT seharusnya. Tidak ikut filter. */
    #[Computed]
    public function rekap(): array
    {
        $semua = collect($this->barisPemetaan);
        $barisMaster = $semua->whereNotNull('master');
        $urutanKelas = array_flip(array_keys($this->daftarKelas()));

        return [
            'master' => $barisMaster->count(),
            'terdaftar' => $barisMaster->whereNotNull('location')->count(),
            'location' => count($this->locationList),
            'status' => collect(array_keys(PemetaanLocationSatuSehat::LABEL_STATUS))->mapWithKeys(fn ($status) => [$status => $semua->where('status', $status)->count()])->all(),
            'perKelas' => $barisMaster->groupBy(fn ($row) => $row['master']['isi']['kelasKode'])
                ->map(fn ($rows, $kodeKelas) => [
                    'jumlah' => $rows->count(),
                    'terdaftar' => $rows->whereNotNull('location')->count(),
                    'urut' => $urutanKelas[(string) $kodeKelas] ?? 999,
                ])
                ->sortBy('urut')->all(),
        ];
    }

    public function muatAwal(): void
    {
        if (!$this->sudahTarik) {
            $this->muatLocation(false);
        }
    }

    public function muatLocation(bool $denganToast = true): void
    {
        $this->satuSehatError = '';
        try {
            $this->locationList = (new LayananLocationSatuSehat())->tarikSemua();
            if ($denganToast) {
                $this->dispatch('toast', type: 'success', message: 'Berhasil menarik ' . count($this->locationList) . ' Location dari SATUSEHAT.');
            }
        } catch (\Throwable $error) {
            $this->locationList = [];
            $this->satuSehatError = (new LayananLocationSatuSehat())->ringkasError($error);
            $this->dispatch('toast', type: 'error', message: 'Gagal menarik Location SATUSEHAT: ' . $this->satuSehatError);
        }
        $this->sudahTarik = true;
        unset($this->barisPemetaan, $this->rows, $this->rekap);
    }

    /* =========================================================
       AKSI KE SATUSEHAT — acuan = master RS. Inti tiap aksi (kerjakan*) mengembalikan [berhasil, pesan]
       tanpa toast/muat ulang, supaya dipakai per baris maupun Selaraskan Semua.
       ========================================================= */

    private function barisMaster(string $kode): ?array
    {
        unset($this->barisPemetaan);
        $row = collect($this->barisPemetaan)->first(fn ($row) => ($row['master']['kode'] ?? null) === $kode);
        if ($row === null) {
            $this->dispatch('toast', type: 'error', message: "{$this->labelMaster()} {$kode} tidak ditemukan di master.");
        }

        return $row;
    }

    private function simpanUuid(string $kode, ?string $uuid): void
    {
        if ($this->jenis === 'kamar') {
            DB::table('rsmst_rooms')->where('room_id', $kode)->update(['room_uuid' => $uuid]);
            CakupanLocationKamar::lupakan();
        }
        if ($this->jenis === 'poli') {
            DB::table('rsmst_polis')->where('poli_id', $kode)->update(['poli_uuid' => $uuid]);
            CakupanLocationPoli::lupakan();
        }
    }

    /** Daftarkan (cari dulu lewat identifier → pakai yang ada, belum ada → POST), lalu simpan UUID di master. */
    private function kerjakanDaftar(array $row): array
    {
        if ($row['alasan'] !== '') {
            return [false, $row['alasan']];
        }
        try {
            $kode = $row['master']['kode'];
            // Kamar: identifier lama (room_id polos) ikut dicari hanya bila tak sama dengan poli_id mana pun
            // (identifierLamaKamar — aman untuk room_id berhuruf, POLI_ID kolom angka).
            $identifierLama = $this->jenis === 'kamar' ? LayananLocationSatuSehat::identifierLamaKamar($kode) : '';
            $hasil = (new LayananLocationSatuSehat())->daftarkan($row['master']['isi'], $identifierLama);
            $this->simpanUuid($kode, $hasil['id']);

            return [true, $hasil['ditemukan'] ? 'Location yang sudah ada ditautkan' : 'Location baru dibuat'];
        } catch (\Throwable $error) {
            return [false, (new LayananLocationSatuSehat())->ringkasError($error)];
        }
    }

    /** Simpan UUID Location yang ditemukan lewat identifier, lalu samakan isinya bila beda. */
    private function kerjakanTautkan(array $row): array
    {
        try {
            $this->simpanUuid($row['master']['kode'], $row['location']['id']);
            if ($row['perbedaan'] !== [] && $row['alasan'] === '') {
                (new LayananLocationSatuSehat())->samakan($row['location']['id'], $row['master']['isi']);
            }

            return [true, 'ditautkan'];
        } catch (\Throwable $error) {
            return [false, (new LayananLocationSatuSehat())->ringkasError($error)];
        }
    }

    private function kerjakanSamakan(array $row): array
    {
        if ($row['master']['isi']['kelasKode'] === '') {
            return [false, $row['alasan']];
        }
        try {
            (new LayananLocationSatuSehat())->samakan($row['location']['id'], $row['master']['isi']);

            return [true, 'disamakan'];
        } catch (\Throwable $error) {
            return [false, (new LayananLocationSatuSehat())->ringkasError($error)];
        }
    }

    private function kerjakanStatus(string $idLocation, bool $aktif): array
    {
        try {
            (new LayananLocationSatuSehat())->ubahStatus($idLocation, $aktif);

            return [true, $aktif ? 'diaktifkan' : 'dinonaktifkan'];
        } catch (\Throwable $error) {
            return [false, (new LayananLocationSatuSehat())->ringkasError($error)];
        }
    }

    private function laporAksi(bool $berhasil, string $pesanSukses, string $pesanGagal): void
    {
        $this->dispatch('toast', type: $berhasil ? 'success' : 'error', message: $berhasil ? $pesanSukses : $pesanGagal);
        $this->muatLocation(false);
    }

    private function tolakTanpaIzin(): bool
    {
        if ($this->bolehUbah()) {
            return false;
        }
        $this->dispatch('toast', type: 'error', message: 'Anda tidak punya izin mengubah master ' . mb_strtolower($this->labelMaster()) . '.');

        return true;
    }

    public function daftarkan(string $kode): void
    {
        if ($this->tolakTanpaIzin() || !($row = $this->barisMaster($kode))) {
            return;
        }
        if (!in_array($row['status'], ['belum', 'putus'], true)) {
            $this->dispatch('toast', type: 'error', message: "{$row['master']['nama']} sudah punya Location.");
            return;
        }
        if ($row['status'] === 'putus') {
            $this->simpanUuid($kode, null);
        }
        [$berhasil, $pesan] = $this->kerjakanDaftar($row);
        $this->laporAksi($berhasil, "{$row['master']['nama']} terdaftar di SATUSEHAT: {$pesan}.", "Gagal mendaftarkan {$row['master']['nama']}: {$pesan}");
    }

    public function tautkan(string $kode): void
    {
        if ($this->tolakTanpaIzin() || !($row = $this->barisMaster($kode))) {
            return;
        }
        if ($row['status'] !== 'tautan') {
            $this->dispatch('toast', type: 'error', message: "{$row['master']['nama']} tidak perlu ditautkan.");
            return;
        }
        [$berhasil, $pesan] = $this->kerjakanTautkan($row);
        $this->laporAksi($berhasil, "{$row['master']['nama']} ditautkan ke Location {$row['location']['id']}.", "Gagal menautkan {$row['master']['nama']}: {$pesan}");
    }

    public function samakan(string $kode): void
    {
        if ($this->tolakTanpaIzin() || !($row = $this->barisMaster($kode))) {
            return;
        }
        if ($row['location'] === null || $row['perbedaan'] === []) {
            $this->dispatch('toast', type: 'error', message: "{$row['master']['nama']} tidak perlu disamakan.");
            return;
        }
        [$berhasil, $pesan] = $this->kerjakanSamakan($row);
        $this->laporAksi($berhasil, "Location {$row['master']['nama']} disamakan dengan master RS.", "Gagal samakan {$row['master']['nama']}: {$pesan}");
    }

    /** Aktifkan / nonaktifkan Location (baris master maupun Location tak tertaut). Id dicek ada di tarikan. */
    public function ubahStatusLocation(string $idLocation, bool $aktif): void
    {
        if ($this->tolakTanpaIzin()) {
            return;
        }
        $location = $this->locationList[$idLocation] ?? null;
        if ($location === null) {
            $this->dispatch('toast', type: 'error', message: 'Location tidak ada di data tarikan — klik Tarik Ulang.');
            return;
        }
        [$berhasil, $pesan] = $this->kerjakanStatus($idLocation, $aktif);
        $this->laporAksi($berhasil, "Location {$location['nama']} {$pesan}.", "Gagal ubah status Location {$location['nama']}: {$pesan}");
    }

    /**
     * Simpan kelas SATUSEHAT pilihan langsung dari tabel ('' = otomatis: kamar dari kelas RS, poli reguler).
     * Hanya menulis kolom satusehat_kelas di master — BUKAN class_id (tarif). Belum mengirim ke SATUSEHAT:
     * baris yang sudah punya Location jadi "Isi beda" sampai disamakan.
     */
    public function simpanKelasSatuSehat(string $kode, string $kodeKelas): void
    {
        if ($this->tolakTanpaIzin()) {
            return;
        }
        if (!LayananLocationSatuSehat::kolomKelasAda()) {
            $this->dispatch('toast', type: 'error', message: 'Kolom kelas SATUSEHAT belum ada — jalankan docs/ddl-satusehat-kelas-location.sql dulu.');
            return;
        }
        $kodeKelas = trim($kodeKelas);
        if ($kodeKelas !== '' && !array_key_exists($kodeKelas, $this->daftarKelas())) {
            $this->dispatch('toast', type: 'error', message: "Kelas {$kodeKelas} tidak dikenal SATUSEHAT.");
            return;
        }
        if (!($row = $this->barisMaster($kode))) {
            return;
        }
        if ($this->jenis === 'kamar') {
            DB::table('rsmst_rooms')->where('room_id', $kode)->update(['satusehat_kelas' => $kodeKelas !== '' ? $kodeKelas : null]);
        }
        if ($this->jenis === 'poli') {
            DB::table('rsmst_polis')->where('poli_id', $kode)->update(['satusehat_kelas' => $kodeKelas !== '' ? $kodeKelas : null]);
        }
        unset($this->barisPemetaan, $this->rows, $this->rekap);
        $kelasBerlaku = $kodeKelas !== '' ? $kodeKelas : $row['master']['kelasOtomatis'];
        $this->dispatch('toast', type: 'success', message: "Kelas SATUSEHAT {$row['master']['nama']} → "
            . ($kelasBerlaku !== '' ? ($this->daftarKelas()[$kelasBerlaku] ?? $kelasBerlaku) : 'belum dipetakan')
            . ($kodeKelas === '' ? ' (otomatis)' : '') . ($row['location'] !== null ? '. Klik Samakan untuk mengirim ke SATUSEHAT.' : '.'));
    }

    /** UUID di master tak ada lagi di SATUSEHAT — lepas supaya bisa didaftarkan ulang. Hanya menulis master. */
    public function kosongkanUuid(string $kode): void
    {
        if ($this->tolakTanpaIzin() || !($row = $this->barisMaster($kode))) {
            return;
        }
        if ($row['status'] !== 'putus') {
            $this->dispatch('toast', type: 'error', message: "UUID {$row['master']['nama']} masih ditemukan di SATUSEHAT — tidak dikosongkan.");
            return;
        }
        $this->simpanUuid($kode, null);
        $this->dispatch('toast', type: 'success', message: "UUID {$row['master']['nama']} dikosongkan — siap didaftarkan ulang.");
        unset($this->barisPemetaan, $this->rows, $this->rekap);
    }

    /**
     * Selaraskan Semua — belum → daftarkan · tautan → tautkan · beda → samakan · Location nonaktif → aktifkan ·
     * master nonaktif → nonaktifkan Location. UUID putus & Location tak tertaut TIDAK disentuh (keputusan manual).
     * Toleran: satu gagal tidak menghentikan yang lain.
     */
    public function selaraskanSemua(): void
    {
        if ($this->tolakTanpaIzin()) {
            return;
        }
        unset($this->barisPemetaan);
        @set_time_limit(900);
        @ignore_user_abort(true);
        $hitung = ['didaftarkan' => 0, 'ditautkan' => 0, 'disamakan' => 0, 'diaktifkan' => 0, 'dinonaktifkan' => 0, 'dilewati' => 0];
        $gagal = [];

        foreach ($this->barisPemetaan as $row) {
            switch ($row['status']) {
                case 'belum':
                    if ($row['alasan'] !== '') { $hitung['dilewati']++; continue 2; }
                    [$berhasil] = $this->kerjakanDaftar($row);
                    $jenis = 'didaftarkan';
                    break;
                case 'tautan':
                    [$berhasil] = $this->kerjakanTautkan($row);
                    $jenis = 'ditautkan';
                    break;
                case 'beda':
                    if ($row['master']['isi']['kelasKode'] === '') { $hitung['dilewati']++; continue 2; }
                    [$berhasil] = $this->kerjakanSamakan($row);
                    $jenis = 'disamakan';
                    break;
                case 'nonaktif':
                    [$berhasil] = $this->kerjakanStatus($row['location']['id'], true);
                    $jenis = 'diaktifkan';
                    break;
                case 'tanpaMaster':
                    [$berhasil] = $this->kerjakanStatus($row['location']['id'], false);
                    $jenis = 'dinonaktifkan';
                    break;
                default:
                    continue 2;
            }
            $berhasil ? $hitung[$jenis]++ : $gagal[] = $row['master']['nama'];
            usleep(200_000);   // jeda supaya tidak kena rate limit SATUSEHAT
        }

        if (array_sum($hitung) === 0 && $gagal === []) {
            $this->dispatch('toast', type: 'info', message: 'Location SATUSEHAT sudah selaras dengan master ' . mb_strtolower($this->labelMaster()) . '.');
            return;
        }
        $bagian = collect($hitung)->filter()->map(fn ($jumlah, $jenisHitung) => "{$jumlah} {$jenisHitung}")->implode(', ');
        $pesan = 'Selaraskan SATUSEHAT selesai: ' . ($bagian !== '' ? $bagian : 'tidak ada yang berubah');
        if ($gagal) {
            $pesan .= '; ' . count($gagal) . ' gagal (' . implode(', ', array_slice($gagal, 0, 5)) . (count($gagal) > 5 ? '…' : '') . ')';
        }
        $sukses = array_sum($hitung) - $hitung['dilewati'];
        $this->dispatch('toast', type: $gagal === [] ? 'success' : ($sukses === 0 ? 'error' : 'warning'), message: $pesan . '.');
        $this->muatLocation(false);
    }
};
?>

<div class="flex flex-col flex-1 min-h-0" wire:init="muatAwal">
    @php
        $rekap = $this->rekap;
        $rows = $this->rows;
        $bolehUbah = $this->bolehUbah();
        $labelMaster = $this->labelMaster();
        $daftarKelas = $this->daftarKelas();
        $labelStatus = \App\Support\SatuSehat\PemetaanLocationSatuSehat::LABEL_STATUS;
        $targetMuat = 'muatAwal,muatLocation,selaraskanSemua';
        $jumlahSelaraskan = collect(\App\Support\SatuSehat\PemetaanLocationSatuSehat::STATUS_SELARASKAN)->sum(fn ($status) => $rekap['status'][$status] ?? 0);
        $jumlahPerluDicek = array_sum($rekap['status']);
        $gayaStatus = [
            'belum' => ['chip' => 'text-red-700 dark:text-red-400', 'aktif' => 'bg-red-600 text-white', 'titik' => 'bg-red-500', 'baris' => 'bg-red-50/60 dark:bg-red-900/10'],
            'tautan' => ['chip' => 'text-blue-700 dark:text-blue-300', 'aktif' => 'bg-blue-600 text-white', 'titik' => 'bg-blue-500', 'baris' => ''],
            'beda' => ['chip' => 'text-orange-700 dark:text-orange-400', 'aktif' => 'bg-orange-600 text-white', 'titik' => 'bg-orange-500', 'baris' => 'bg-amber-50/60 dark:bg-orange-900/10'],
            'nonaktif' => ['chip' => 'text-amber-700 dark:text-amber-400', 'aktif' => 'bg-amber-500 text-white', 'titik' => 'bg-amber-500', 'baris' => 'bg-amber-50/60 dark:bg-amber-900/10'],
            'tanpaMaster' => ['chip' => 'text-violet-700 dark:text-violet-400', 'aktif' => 'bg-violet-600 text-white', 'titik' => 'bg-violet-500', 'baris' => 'bg-violet-50/60 dark:bg-violet-900/10'],
            'putus' => ['chip' => 'text-rose-700 dark:text-rose-400', 'aktif' => 'bg-rose-600 text-white', 'titik' => 'bg-rose-500', 'baris' => 'bg-rose-50/60 dark:bg-rose-900/10'],
            'lain' => ['chip' => 'text-muted dark:text-gray-400', 'aktif' => 'bg-gray-700 text-white', 'titik' => 'bg-gray-400', 'baris' => 'bg-surface-soft dark:bg-gray-800/40'],
        ];
        $jumlahKolom = $bolehUbah ? 7 : 6;
        $kolomKelasAda = \App\Services\SatuSehat\Location\LayananLocationSatuSehat::kolomKelasAda();
    @endphp

    {{-- ══ TOOLBAR (pola tab SIRS: cari · filter · aksi · refresh/reset) ══ --}}
    <div class="px-4 py-3 border-b bg-surface-soft border-hairline dark:bg-gray-900 dark:border-gray-700 shrink-0">
        <div class="flex flex-col gap-3 lg:flex-row lg:items-center">
            <div class="flex flex-col flex-1 min-w-0 gap-2 sm:flex-row sm:items-center">
                <div class="w-full min-w-0 sm:flex-1">
                    <x-text-input type="text" wire:model.live.debounce.300ms="searchKeyword"
                        :placeholder="$jenis === 'kamar' ? 'Cari kamar / bangsal / UUID...' : 'Cari poli / UUID...'" class="block w-full" />
                </div>
                <div class="w-full sm:w-44 shrink-0">
                    <x-select-input wire:model.live="filterKelas">
                        <option value="">Semua kelas</option>
                        @foreach ($daftarKelas as $kodeKelas => $namaKelas)
                            <option value="{{ $kodeKelas }}">{{ $namaKelas }}</option>
                        @endforeach
                    </x-select-input>
                </div>
                <div class="w-full sm:w-44 shrink-0">
                    <x-select-input wire:model.live="filterStatus">
                        <option value="">Semua status</option>
                        @foreach ($labelStatus as $kodeStatus => $namaStatus)
                            <option value="{{ $kodeStatus }}">{{ $namaStatus }}</option>
                        @endforeach
                    </x-select-input>
                </div>
            </div>
            <div class="flex flex-wrap items-center justify-end gap-2 whitespace-nowrap lg:flex-nowrap shrink-0">
                @if ($bolehUbah && $jumlahSelaraskan > 0)
                    <x-confirm-button variant="primary" action="selaraskanSemua()" title="Selaraskan Semua dengan Master {{ $labelMaster }}"
                        :message="'Samakan Location SATUSEHAT dengan master ' . mb_strtolower($labelMaster) . ' sekarang? ' . $rekap['status']['belum'] . ' didaftarkan, ' . $rekap['status']['tautan'] . ' ditautkan, ' . $rekap['status']['beda'] . ' disamakan, ' . $rekap['status']['nonaktif'] . ' diaktifkan, ' . $rekap['status']['tanpaMaster'] . ' dinonaktifkan. Yang kelasnya belum dipetakan dilewati; UUID putus & Location tak tertaut tidak disentuh.'"
                        confirmText="Ya, selaraskan" cancelText="Batal">
                        <x-ikon nama="proses" />
                        Selaraskan Semua ({{ $jumlahSelaraskan }})
                    </x-confirm-button>
                @endif
                <x-secondary-button type="button" wire:click="muatLocation" wire:loading.attr="disabled" wire:target="{{ $targetMuat }}"
                    title="Tarik ulang Location dari SATUSEHAT">
                    <x-loading size="xs" wire:loading wire:target="{{ $targetMuat }}" />
                    <x-ikon nama="muat-ulang" wire:loading.remove wire:target="{{ $targetMuat }}" />
                    Tarik Ulang dari SATUSEHAT
                </x-secondary-button>
                <x-toolbar-refresh-reset :label="null" />
            </div>
        </div>
    </div>

    {{-- ══ REKAP (chip status & kelas bisa diklik = filter) ══ --}}
    @if ($sudahTarik && $satuSehatError === '')
        <div class="flex flex-wrap items-center gap-4 px-5 py-2 text-xs border-b border-hairline bg-surface-soft dark:border-gray-800 dark:bg-gray-800/40 shrink-0">
            <div class="flex items-center gap-2">
                <span class="px-1.5 py-0.5 rounded bg-surface-card dark:bg-gray-700/60 font-semibold text-[10px] uppercase tracking-wider text-muted dark:text-gray-300">{{ $labelMaster }}</span>
                <span class="text-muted dark:text-gray-400">Master</span>
                <span class="font-bold text-ink dark:text-gray-200">{{ $rekap['master'] }}</span>
                <span class="text-hairline dark:text-gray-600">|</span>
                <span class="text-muted dark:text-gray-400">Terdaftar</span>
                <span class="font-bold text-ink dark:text-gray-200">{{ $rekap['terdaftar'] }}</span>
                <span class="text-hairline dark:text-gray-600">|</span>
                <span class="text-muted dark:text-gray-400" title="Semua Location milik RS di SATUSEHAT (kamar, poli, dan lainnya)">Location RS</span>
                <span class="font-bold text-ink dark:text-gray-200">{{ $rekap['location'] }}</span>
            </div>
            <span class="hidden w-px h-4 sm:inline-block bg-hairline dark:bg-gray-600"></span>
            <div class="flex flex-wrap items-center gap-1.5">
                <span class="px-1.5 py-0.5 rounded bg-surface-card dark:bg-gray-700/60 font-semibold text-[10px] uppercase tracking-wider text-muted dark:text-gray-300">Perlu Dicek</span>
                @foreach ($labelStatus as $kodeStatus => $namaStatus)
                    @if ($rekap['status'][$kodeStatus] > 0)
                        <button type="button" wire:click="pilihStatus('{{ $kodeStatus }}')" wire:key="chip-status-satusehat-{{ $jenis }}-{{ $kodeStatus }}"
                            class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full transition {{ $filterStatus === $kodeStatus ? $gayaStatus[$kodeStatus]['aktif'] : $gayaStatus[$kodeStatus]['chip'] . ' hover:bg-surface-card dark:hover:bg-gray-700' }}">
                            <span class="inline-block w-2 h-2 rounded-full {{ $filterStatus === $kodeStatus ? 'bg-white' : $gayaStatus[$kodeStatus]['titik'] }}"></span>
                            {{ $namaStatus }} <span class="font-bold">{{ $rekap['status'][$kodeStatus] }}</span>
                        </button>
                    @endif
                @endforeach
                @if ($jumlahPerluDicek === 0)
                    <span class="font-semibold text-success dark:text-emerald-400">Semua selaras</span>
                @endif
            </div>
            @if (!empty($rekap['perKelas']))
                <span class="hidden w-px h-4 sm:inline-block bg-hairline dark:bg-gray-600"></span>
                <div class="flex flex-wrap items-center gap-1.5">
                    <span class="px-1.5 py-0.5 rounded bg-surface-card dark:bg-gray-700/60 font-semibold text-[10px] uppercase tracking-wider text-muted dark:text-gray-300">Per Kelas</span>
                    @foreach ($rekap['perKelas'] as $kodeKelas => $rekapKelas)
                        @php $kelasAktif = $filterKelas !== '' && $filterKelas === (string) $kodeKelas; @endphp
                        <button type="button" wire:click="pilihKelas('{{ $kodeKelas }}')" wire:key="chip-kelas-satusehat-{{ $jenis }}-{{ $kodeKelas }}"
                            title="{{ $rekapKelas['terdaftar'] }} dari {{ $rekapKelas['jumlah'] }} {{ mb_strtolower($labelMaster) }} sudah punya Location"
                            class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full border transition {{ $kelasAktif ? 'bg-purple-600 border-purple-600 text-white' : 'border-purple-200 bg-canvas text-purple-700 hover:bg-purple-50 dark:border-purple-800 dark:bg-gray-800 dark:text-purple-300 dark:hover:bg-purple-900/20' }}">
                            <span class="font-bold">{{ (string) $kodeKelas !== '' ? ($daftarKelas[$kodeKelas] ?? $kodeKelas) : 'Belum dipetakan' }}</span>
                            <span class="{{ $kelasAktif ? 'text-white/80' : 'text-muted dark:text-gray-400' }}">{{ $rekapKelas['terdaftar'] }}/{{ $rekapKelas['jumlah'] }}</span>
                        </button>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

    {{-- ══ GALAT API ══ --}}
    @if ($satuSehatError)
        <div class="px-5 py-4 border-l-4 border-red-500 bg-red-50 dark:bg-red-900/20 shrink-0">
            <div class="text-sm font-semibold text-red-700 dark:text-red-300">Gagal menarik Location dari SATUSEHAT</div>
            <div class="mt-1 text-xs text-red-700 break-words dark:text-red-400">{{ $satuSehatError }}</div>
            <div class="mt-2 text-xs text-red-700 dark:text-red-400">Cek Pengaturan Integrasi SATUSEHAT, lalu klik <strong>Tarik Ulang dari SATUSEHAT</strong>.</div>
        </div>
    @endif

    {{-- ══ TABEL: kiri Master RS (acuan) · kanan Location SATUSEHAT ══ --}}
    <div class="flex-1 min-h-0 overflow-auto">
        <div wire:loading.flex wire:target="{{ $targetMuat }}" class="flex-col items-center justify-center h-full gap-2 py-16 text-sm text-muted-soft">
            <x-loading size="md" />
            Memuat Location dari SATUSEHAT…
        </div>
        <table class="ds-table ds-table-entri table-fixed" wire:loading.remove wire:target="{{ $targetMuat }}">
            <colgroup>
                <col>
                <col class="w-32">
                <col class="w-44">
                <col>
                <col class="w-32">
                <col class="w-24">
                @if ($bolehUbah)
                    <col class="w-56">
                @endif
            </colgroup>
            <thead class="sticky top-0 z-10">
                <tr class="text-left">
                    <th colspan="3">Master {{ $labelMaster }} RS (acuan)</th>
                    <th colspan="3" class="border-l border-hairline dark:border-gray-700">Location SATUSEHAT</th>
                    @if ($bolehUbah)
                        <th></th>
                    @endif
                </tr>
                <tr class="text-left">
                    <th>{{ $jenis === 'kamar' ? 'Bangsal / Kamar' : 'Poli' }}</th>
                    <th>{{ $jenis === 'kamar' ? 'Kelas RS' : 'Kode' }}</th>
                    <th title="Kelas yang dikirim ke SATUSEHAT">Kelas SATUSEHAT</th>
                    <th class="border-l border-hairline dark:border-gray-700">Nama · UUID</th>
                    <th>Kelas</th>
                    <th>Status</th>
                    @if ($bolehUbah)
                        <th>Aksi</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $row)
                    @php
                        $master = $row['master'];
                        $location = $row['location'];
                        $status = $row['status'];
                    @endphp
                    <tr wire:key="pemetaan-satusehat-{{ $jenis }}-{{ $row['kunci'] }}" class="{{ $status !== '' ? $gayaStatus[$status]['baris'] : '' }}">
                        {{-- ── Kiri: Master RS (acuan) ── --}}
                        @if ($master)
                            <td>
                                @if ($jenis === 'kamar')
                                    <div class="text-xs text-muted dark:text-gray-400">{{ $master['grup'] !== '' ? $master['grup'] : '-' }}</div>
                                @endif
                                <div class="font-semibold text-ink dark:text-white">
                                    {{ $master['nama'] !== '' ? $master['nama'] : '-' }}
                                    @if ($jenis === 'kamar')
                                        <span class="ml-1 text-xs font-normal font-mono text-muted dark:text-gray-400">{{ $master['kode'] }}</span>
                                    @endif
                                    @unless ($master['aktif'])
                                        <x-badge variant="gray">Non Aktif</x-badge>
                                    @endunless
                                </div>
                                @if ($status === 'putus')
                                    <div class="mt-0.5 text-[11px] text-rose-700 dark:text-rose-400">UUID {{ $master['uuid'] }} tidak ada di SATUSEHAT</div>
                                @endif
                            </td>
                            <td class="text-sm">{{ $jenis === 'kamar' ? ($master['kelasRs'] !== '' ? $master['kelasRs'] : '-') : $master['kode'] }}</td>
                            <td class="text-sm">
                                @if ($bolehUbah && $kolomKelasAda)
                                    @php $labelOtomatis = $master['kelasOtomatis'] !== '' ? ($daftarKelas[$master['kelasOtomatis']] ?? $master['kelasOtomatis']) : 'belum dipetakan'; @endphp
                                    <div class="w-full">
                                        <x-select-input wire:key="kelas-satusehat-{{ $jenis }}-{{ $row['kunci'] }}-{{ $master['kelasPilihan'] }}"
                                            wire:change="simpanKelasSatuSehat('{{ $master['kode'] }}', $event.target.value)"
                                            :error="$master['isi']['kelasKode'] === ''">
                                            <option value="" @selected($master['kelasPilihan'] === '')>Otomatis ({{ $labelOtomatis }})</option>
                                            @foreach ($daftarKelas as $kodeKelas => $namaKelas)
                                                <option value="{{ $kodeKelas }}" @selected($master['kelasPilihan'] === (string) $kodeKelas)>{{ $namaKelas }}</option>
                                            @endforeach
                                        </x-select-input>
                                    </div>
                                @elseif ($master['isi']['kelasKode'] !== '')
                                    {{ $daftarKelas[$master['isi']['kelasKode']] ?? $master['isi']['kelasKode'] }}
                                @else
                                    <span class="text-xs italic text-red-700 dark:text-red-400">Belum dipetakan</span>
                                @endif
                            </td>
                        @else
                            <td colspan="3">
                                <span class="text-sm italic text-muted dark:text-gray-400">Tidak tertaut ke kamar maupun poli di master RS</span>
                            </td>
                        @endif

                        {{-- ── Kanan: Location SATUSEHAT ── --}}
                        @if ($location)
                            <td class="border-l border-hairline dark:border-gray-700">
                                <div class="font-semibold text-ink dark:text-white">{{ $location['nama'] !== '' ? $location['nama'] : '-' }}</div>
                                <div class="mt-0.5 text-xs font-mono text-muted dark:text-gray-400 break-all">
                                    {{ $location['id'] . ($location['identifier'] !== '' ? ' · ' . $location['identifier'] : '') }}
                                </div>
                                @if ($status === 'tautan')
                                    <div class="mt-0.5 text-[11px] text-blue-700 dark:text-blue-300">Ditemukan lewat kode · UUID belum tersimpan di master</div>
                                @endif
                                @if ($row['perbedaan'] !== [])
                                    <div class="mt-0.5 text-[11px] text-orange-700 dark:text-orange-400">{{ implode(' · ', $row['perbedaan']) }}</div>
                                @endif
                            </td>
                            <td class="text-sm">
                                @if ($location['kelasKode'] !== '')
                                    <span class="px-2 py-0.5 rounded-full text-xs bg-purple-50 text-purple-700 dark:bg-purple-900/30 dark:text-purple-300 whitespace-nowrap">{{ \App\Services\SatuSehat\Location\LayananLocationSatuSehat::displayKelas($location['kelasSistem'], $location['kelasKode']) }}</span>
                                @else
                                    <span class="text-xs italic text-muted dark:text-gray-400">Kosong</span>
                                @endif
                            </td>
                            <td>
                                @if ($location['aktif'])
                                    <x-badge variant="success">Aktif</x-badge>
                                @else
                                    <x-badge variant="gray">Nonaktif</x-badge>
                                @endif
                            </td>
                        @else
                            <td colspan="3" class="border-l border-hairline dark:border-gray-700">
                                <span class="inline-flex items-center gap-1.5 text-sm font-semibold text-red-700 dark:text-red-400">
                                    <span class="inline-block w-2 h-2 bg-red-500 rounded-full"></span>
                                    Belum terdaftar di SATUSEHAT
                                </span>
                            </td>
                        @endif

                        {{-- ── Aksi ke SATUSEHAT ── --}}
                        @if ($bolehUbah)
                            <td>
                                <div class="flex flex-wrap items-center justify-start gap-1.5">
                                    @if ($master && in_array($status, ['belum', 'putus'], true))
                                        @if ($row['alasan'] === '')
                                            <x-confirm-button variant="primary"
                                                :action="'daftarkan(\'' . $master['kode'] . '\')'"
                                                title="Daftarkan ke SATUSEHAT"
                                                :message="'Daftarkan ' . $master['nama'] . ' sebagai Location SATUSEHAT (' . ($daftarKelas[$master['isi']['kelasKode']] ?? $master['isi']['kelasKode']) . ')?' . ($status === 'putus' ? ' UUID lama di master dikosongkan dulu.' : '') . ' Bila Location berkode sama sudah ada, Location itu yang dipakai.'"
                                                confirmText="Ya, daftarkan" cancelText="Batal">
                                                <x-ikon nama="kirim" />
                                                Daftarkan
                                            </x-confirm-button>
                                        @else
                                            <span class="text-xs italic text-muted dark:text-gray-400">{{ $row['alasan'] }}</span>
                                        @endif
                                        @if ($status === 'putus')
                                            <x-confirm-button variant="danger-soft"
                                                :action="'kosongkanUuid(\'' . $master['kode'] . '\')'"
                                                title="Kosongkan UUID"
                                                :message="'Kosongkan UUID ' . $master['uuid'] . ' di master ' . $master['nama'] . '? Hanya mengubah master RS.'"
                                                confirmText="Ya, kosongkan" cancelText="Batal">
                                                <x-ikon nama="hapus" />
                                                Kosongkan UUID
                                            </x-confirm-button>
                                        @endif
                                    @endif
                                    @if ($master && $status === 'tautan')
                                        <x-confirm-button variant="primary"
                                            :action="'tautkan(\'' . $master['kode'] . '\')'"
                                            title="Tautkan Location"
                                            :message="'Simpan UUID ' . $location['id'] . ' sebagai Location ' . $master['nama'] . '?' . ($row['perbedaan'] !== [] && $row['alasan'] === '' ? ' Isinya sekalian disamakan: ' . implode(', ', $row['perbedaan']) . '.' : '')"
                                            confirmText="Ya, tautkan" cancelText="Batal">
                                            <x-ikon nama="setujui" />
                                            Tautkan
                                        </x-confirm-button>
                                    @endif
                                    @if ($master && $location && $status !== 'tautan' && $row['perbedaan'] !== [] && $master['isi']['kelasKode'] !== '')
                                        <x-confirm-button variant="secondary"
                                            :action="'samakan(\'' . $master['kode'] . '\')'"
                                            title="Samakan dengan Master RS"
                                            :message="'Samakan Location ' . $location['nama'] . ' dengan master RS: ' . implode(', ', $row['perbedaan']) . '? UUID tetap, Encounter lama aman.'"
                                            confirmText="Ya, samakan" cancelText="Batal">
                                            <x-ikon nama="muat-ulang" />
                                            Samakan
                                        </x-confirm-button>
                                    @endif
                                    @if ($location && !$location['aktif'] && ($master['aktif'] ?? false))
                                        <x-confirm-button variant="secondary"
                                            :action="'ubahStatusLocation(\'' . $location['id'] . '\', true)'"
                                            title="Aktifkan Location"
                                            :message="'Aktifkan lagi Location ' . $location['nama'] . ' di SATUSEHAT?'"
                                            confirmText="Ya, aktifkan" cancelText="Batal">
                                            <x-ikon nama="setujui" />
                                            Aktifkan
                                        </x-confirm-button>
                                    @endif
                                    @if ($location && $location['aktif'] && in_array($status, ['tanpaMaster', 'lain'], true))
                                        <x-confirm-button variant="danger-soft"
                                            :action="'ubahStatusLocation(\'' . $location['id'] . '\', false)'"
                                            title="Nonaktifkan Location"
                                            :message="'Nonaktifkan Location ' . $location['nama'] . ' (' . $location['id'] . ') di SATUSEHAT? Location tidak bisa dihapus; Encounter lama yang menunjuknya tetap sah.'"
                                            confirmText="Ya, nonaktifkan" cancelText="Batal">
                                            <x-ikon nama="batalkan" />
                                            Nonaktifkan
                                        </x-confirm-button>
                                    @endif
                                </div>
                            </td>
                        @endif
                    </tr>
                @empty
                    <x-baris-kosong :kolom="$jumlahKolom">
                        @if (!$sudahTarik)
                        Memuat Location dari SATUSEHAT…
                        @elseif ($satuSehatError !== '')
                        Data belum bisa ditampilkan.
                        @elseif (empty($this->barisPemetaan))
                        Belum ada {{ mb_strtolower($labelMaster) }} di master maupun Location di SATUSEHAT.
                        @else
                        Tidak ada baris yang cocok dengan filter.
                        @endif
                    </x-baris-kosong>
                @endforelse
            </tbody>
        </table>
    </div>

    {{-- ══ KAKI ══ --}}
    @if ($sudahTarik && $satuSehatError === '')
        <div class="px-4 py-2 text-xs border-t bg-canvas border-hairline text-muted dark:bg-gray-900 dark:border-gray-700 dark:text-gray-400 shrink-0">
            Menampilkan {{ count($rows) }} dari {{ count($this->barisPemetaan) }} baris ·
            @if ($jenis === 'kamar')
                Kelas SATUSEHAT tersimpan di master begitu dipilih (belum dikirim — klik Samakan); Otomatis = ikut kelas RS · KRIS A/B/C dipilih manual, hanya untuk RS piloting KRIS ·
            @else
                Kelas SATUSEHAT tersimpan di master begitu dipilih (belum dikirim — klik Samakan); Otomatis = Reguler ·
            @endif
            Location tak bisa dihapus, hanya dinonaktifkan.
        </div>
    @endif
</div>
