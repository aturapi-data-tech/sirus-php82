<?php
// TAB SIRS KEMENKES — data tempat tidur SIRS (dimuat otomatis saat tab dibuka) dipasangkan dengan master kamar RS (ACUAN).
// Satu baris SIRS per kamar; pasangan dicari TempatTidurKamar::petakanSirs() (id_t_tt + nama kamar).
// Aksi: Daftarkan, Daftarkan Ulang (tipe beda), Samakan (jumlah TT, nama, tautan id_t_tt), Hapus, Selaraskan Semua.
// Angka TERPAKAI bukan kriteria selisih di sini (program Update TT); hanya ikut terkirim karena wajib di API.
// Sinkronkan lama (RencanaSinkronKamar::sirs) DICABUT dari tab ini 2026-12-07, sama dengan tab Aplicares.
// Salah satu tab halaman Master Kamar (bar tab di ../../⚡master-kamar.blade.php); dipasang hanya saat tabnya aktif.

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Computed;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\SIRS\SirsTrait;
use App\Http\Traits\SIRS\KirimTempatTidurSirsTrait;
use App\Support\Kamar\TempatTidurKamar;

new class extends Component {
    use SirsTrait, KirimTempatTidurSirsTrait;

    /* --- Data SIRS (API) --- */
    public bool   $loadingSirs    = false;
    public string $sirsError      = '';
    public array  $sirsData       = [];
    public bool   $sudahTarikSirs = false;

    /* --- Filter toolbar (berlaku di layar saja) --- */
    public string $searchKeyword = '';
    public string $filterTipe = '';
    /** '' | selisih | bedaNama | tautan | belum | bedaTipe | tanpaKamar */
    public string $filterStatus = '';

    public const LABEL_STATUS = [
        'selisih' => 'Selisih jumlah TT',
        'bedaNama' => 'Nama beda',
        'tautan' => 'Belum tertaut',
        'belum' => 'Belum terdaftar',
        'bedaTipe' => 'Tipe beda',
        'tanpaKamar' => 'Tak ada di RS',
    ];

    public function resetFilters(): void
    {
        $this->reset(['searchKeyword', 'filterTipe', 'filterStatus']);
    }

    public function pilihTipe(string $idTt): void
    {
        $this->filterTipe = $this->filterTipe === $idTt ? '' : $idTt;
    }

    public function pilihStatus(string $status): void
    {
        if (!array_key_exists($status, self::LABEL_STATUS)) {
            return;
        }
        $this->filterStatus = $this->filterStatus === $status ? '' : $status;
    }

    /** Nama tipe TT SIRS (id_tt → "Kelas I"); kosong bila tak dikenal. */
    public function labelTipeSirs(?string $idTt): string
    {
        return TempatTidurKamar::LABEL_TIPE_SIRS[(string) $idTt] ?? '';
    }

    /** Semua kamar master (aktif & nonaktif) — sumber yang sama dengan pengirim SIRS lain (Update TT). */
    #[Computed]
    public function kamarRs(): array
    {
        return TempatTidurKamar::semuaKamar();
    }

    /**
     * Baris pasangan kamar RS ⇄ SIRS. Acuan = database RS:
     *   tanpaKamar  baris SIRS tanpa kamar, atau kamarnya nonaktif / tanpa bed → hapus dari SIRS
     *   bedaTipe    tipe TT di SIRS ≠ tipe TT kamar → daftar ulang (hapus + daftar)
     *   selisih     jumlah TT ≠ bed kamar, atau jumlah ruang ≠ 1 → samakan
     *   bedaNama    nama ruang ≠ BANGSAL - KAMAR - KELAS RS → samakan
     *   tautan      cocok semua, tapi id_t_tt belum tersimpan di master → samakan (menautkan)
     *   belum       kamar aktif ber-bed belum ada di SIRS → daftarkan
     * Terpakai TIDAK dibandingkan (urusan Update TT).
     */
    #[Computed]
    public function barisPemetaan(): array
    {
        if (!$this->sudahTarikSirs || $this->sirsError !== '') {
            return [];
        }
        $kamarList = $this->kamarRs;
        $peta = TempatTidurKamar::petakanSirs($kamarList, $this->sirsData);
        $urutanTipe = array_flip(array_keys(TempatTidurKamar::LABEL_TIPE_SIRS));
        $baris = [];

        foreach ($kamarList as $roomId => $kamar) {
            $sirs = $peta['perKamar'][$roomId] ?? null;
            $layakLapor = $kamar['aktif'] && $kamar['kapasitas'] >= 1;
            if ($sirs === null && !$kamar['aktif']) {
                continue;
            }
            $kamar['namaRuangRs'] = TempatTidurKamar::namaRuang($kamar);
            $status = match (true) {
                $sirs === null => 'belum',
                !$layakLapor => 'tanpaKamar',
                $sirs['idTt'] !== $kamar['idTtSirs'] => 'bedaTipe',
                $sirs['jumlah'] !== $kamar['kapasitas'] || $sirs['jumlahRuang'] !== 1 => 'selisih',
                TempatTidurKamar::normalNama($sirs['ruang']) !== TempatTidurKamar::normalNama($kamar['namaRuangRs']) => 'bedaNama',
                $kamar['idTTtSirs'] !== $sirs['idTTt'] => 'tautan',
                default => '',
            };
            $baris[] = ['kunci' => $roomId . '|' . ($sirs['idTTt'] ?? ''), 'kamar' => $kamar, 'sirs' => $sirs, 'status' => $status];
        }
        foreach ($peta['sisa'] as $sirs) {
            $baris[] = ['kunci' => '|' . $sirs['idTTt'], 'kamar' => null, 'sirs' => $sirs, 'status' => 'tanpaKamar'];
        }

        // Urut: tipe TT dulu (urutan referensi; kamar = tipe RS, tak ada di RS = tipe SIRS; tanpa tipe di akhir), lalu nama ruang
        return collect($baris)
            ->sortBy(function ($row) use ($urutanTipe) {
                $idTt = $row['kamar']['idTtSirs'] ?? '';
                if ($idTt === '') {
                    $idTt = $row['sirs']['idTt'] ?? '';
                }

                return [$urutanTipe[$idTt] ?? 999, mb_strtoupper($row['kamar']['namaKamar'] ?? ($row['sirs']['ruang'] ?? '')), $row['kunci']];
            })
            ->values()
            ->all();
    }

    #[Computed]
    public function rows(): array
    {
        $keyword = mb_strtoupper(trim($this->searchKeyword));

        return collect($this->barisPemetaan)
            ->when($keyword !== '', fn ($rows) => $rows->filter(fn ($row) => str_contains(mb_strtoupper(implode(' ', [
                $row['sirs']['ruang'] ?? '', $row['sirs']['idTTt'] ?? '',
                $row['kamar']['namaBangsal'] ?? '', $row['kamar']['namaKamar'] ?? '', $row['kamar']['roomId'] ?? '',
            ])), $keyword)))
            ->when($this->filterTipe !== '', fn ($rows) => $rows->filter(fn ($row) => ($row['sirs']['idTt'] ?? '') === $this->filterTipe || ($row['kamar']['idTtSirs'] ?? '') === $this->filterTipe))
            ->when($this->filterStatus !== '', fn ($rows) => $rows->where('status', $this->filterStatus))
            ->values()
            ->all();
    }

    /** Rekap angka SIRS + jumlah per status + per tipe TT (dari SIRS). Tidak ikut filter. */
    #[Computed]
    public function rekap(): array
    {
        $semua = collect($this->barisPemetaan);
        $terdaftar = $semua->whereNotNull('sirs')->pluck('sirs');
        $urutanTipe = array_flip(array_keys(TempatTidurKamar::LABEL_TIPE_SIRS));

        return [
            'baris' => $terdaftar->count(),
            'jumlah' => (int) $terdaftar->sum('jumlah'),
            'terpakai' => (int) $terdaftar->sum(fn ($sirs) => (int) ($sirs['terpakai'] ?? 0)),
            'status' => collect(array_keys(self::LABEL_STATUS))->mapWithKeys(fn ($status) => [$status => $semua->where('status', $status)->count()])->all(),
            'perTipe' => $terdaftar->groupBy('idTt')
                ->map(fn ($rows, $idTt) => ['baris' => $rows->count(), 'jumlah' => (int) $rows->sum('jumlah'), 'urut' => $urutanTipe[(string) $idTt] ?? 999])
                ->sortBy('urut')->all(),
        ];
    }

    /** Simpan tipe TT SIRS kamar langsung dari tabel (kosong = hapus). Belum mengirim ke SIRS. */
    #[Authorize('master.kamar.ubah')]
    public function simpanTipeSirs(string $roomId, string $idTt): void
    {
        $idTt = trim($idTt);
        if ($idTt !== '' && !array_key_exists($idTt, TempatTidurKamar::LABEL_TIPE_SIRS)) {
            $this->dispatch('toast', type: 'error', message: "Tipe TT {$idTt} tidak dikenal.");
            return;
        }
        $kamar = $this->kamarRs[$roomId] ?? null;
        if ($kamar === null) {
            return;
        }
        DB::table('rsmst_rooms')->where('room_id', $roomId)->update(['sirs_id_tt' => $idTt !== '' ? $idTt : null]);
        unset($this->kamarRs, $this->barisPemetaan, $this->rows, $this->rekap);
        $this->dispatch('toast', type: 'success', message: "Tipe TT SIRS {$kamar['namaKamar']} → " . ($idTt !== '' ? $this->labelTipeSirs($idTt) : 'dikosongkan') . '.');
        $this->dispatch('master.kamar.saved', entity: 'kamar', roomId: $roomId);
    }

    public function muatAwal(): void
    {
        if (!$this->sudahTarikSirs) {
            $this->muatDaftarTempatTidurTerdaftarSirs(false);
        }
    }

    public function muatDaftarTempatTidurTerdaftarSirs(bool $denganToast = true): void
    {
        $this->loadingSirs = true;
        $this->sirsError   = '';

        try {
            $respons = $this->sirsGetTempaTidur()->getOriginalContent();
            $list = $respons['fasyankes'] ?? ($respons['response'] ?? ($respons['data'] ?? []));
            // GET juga mengembalikan tipe TT yang belum dipakai RS (id_t_tt kosong) — bukan data terdaftar.
            $this->sirsData = is_array($list)
                ? array_values(array_filter($list, fn ($tempatTidurSirs) => trim((string) ($tempatTidurSirs['id_t_tt'] ?? '')) !== ''))
                : [];
            unset($this->kamarRs, $this->barisPemetaan, $this->rows, $this->rekap);

            $jumlah = count($this->sirsData);
            if (!$denganToast) {
                // muat otomatis / sesudah aksi — tabel sudah cukup sebagai umpan balik
            } elseif ($jumlah === 0) {
                $this->dispatch('toast', type: 'info', message: 'Berhasil menarik data, tapi belum ada tempat tidur yang terdaftar di SIRS Kemenkes.');
            } else {
                $this->dispatch('toast', type: 'success', message: "Berhasil menarik {$jumlah} data tempat tidur dari SIRS.");
            }
        } catch (\Throwable $error) {
            $this->sirsError = $error->getMessage();
            $this->dispatch('toast', type: 'error', message: 'Gagal menarik data SIRS: ' . $error->getMessage());
        }

        $this->sudahTarikSirs = true;
        $this->loadingSirs    = false;
    }

    /* =========================================================
       AKSI KE SIRS — acuan = database RS. Inti tiap aksi (kirim*) mengembalikan [berhasil, pesan]
       tanpa toast/muat ulang, supaya dipakai per baris maupun Selaraskan Semua.
       ========================================================= */

    /** Alasan kamar belum bisa didaftarkan ke SIRS ('' = siap). */
    public function alasanTakBisaDaftar(array $kamar): string
    {
        return match (true) {
            !$kamar['aktif'] => 'Kamar non aktif',
            $kamar['idTtSirs'] === '' => 'Pilih tipe TT dulu',
            !array_key_exists($kamar['idTtSirs'], TempatTidurKamar::LABEL_TIPE_SIRS) => 'Tipe TT tak dikenal',
            $kamar['kapasitas'] < 1 => 'Belum ada bed',
            default => '',
        };
    }

    /** Hapus satu baris SIRS; "tidak ditemukan" = sudah hilang → dihitung berhasil. Tautan id_t_tt di master ikut dilepas. */
    private function kirimHapus(string $idTTt): array
    {
        try {
            $pertama = $this->sirsHapusTempaTidur($idTTt)->getOriginalContent()['fasyankes'][0] ?? [];
            $pesan = (string) ($pertama['message'] ?? '-');
            $sudahHilang = str_contains($pesan, 'tidak ditemukan');
            if ((string) ($pertama['status'] ?? '') !== '200' && !$sudahHilang) {
                return [false, $pesan];
            }
            DB::table('rsmst_rooms')->where('sirs_id_t_tt', $idTTt)->update(['sirs_id_t_tt' => null]);

            return [true, $sudahHilang ? 'sudah tidak ada di SIRS' : 'dihapus'];
        } catch (\Throwable $error) {
            return [false, $error->getMessage()];
        }
    }

    /** Kirim kamar ke SIRS: idTTt '' = daftar baru (POST), selain itu perbarui baris itu (PUT) — lalu tautkan id_t_tt. */
    private function kirimKamar(array $kamar, string $idTTt): array
    {
        try {
            $hasil = $this->kirimTempatTidurSirs(['idTTtSirs' => $idTTt] + $kamar);

            return [$hasil['ok'], $hasil['pesan']];
        } catch (\Throwable $error) {
            return [false, $error->getMessage()];
        }
    }

    private function kirimDaftarUlang(array $kamar, string $idTTtLama): array
    {
        [$berhasil, $pesan] = $this->kirimHapus($idTTtLama);
        if (!$berhasil) {
            return [false, "hapus baris tipe lama gagal: {$pesan}"];
        }
        [$berhasil, $pesan] = $this->kirimKamar($kamar, '');

        return $berhasil ? [true, 'OK'] : [false, "baris lama SUDAH terhapus, daftar ulang gagal: {$pesan} — klik Daftarkan ke SIRS"];
    }

    /** Baris pemetaan terkini untuk satu kamar (data master dibaca ulang). */
    private function barisKamar(string $roomId): ?array
    {
        unset($this->kamarRs, $this->barisPemetaan);
        $row = collect($this->barisPemetaan)->first(fn ($row) => ($row['kamar']['roomId'] ?? null) === $roomId);
        if ($row === null) {
            $this->dispatch('toast', type: 'error', message: 'Kamar tidak ditemukan di master.');
        }

        return $row;
    }

    private function laporAksi(bool $berhasil, string $pesanSukses, string $pesanGagal): void
    {
        $this->dispatch('toast', type: $berhasil ? 'success' : 'error', message: $berhasil ? $pesanSukses : $pesanGagal);
        $this->muatDaftarTempatTidurTerdaftarSirs(false);
    }

    #[Authorize('master.kamar.ubah')]
    public function hapusTempatTidurDariSirs(string $idTTt): void
    {
        [$berhasil, $pesan] = $this->kirimHapus($idTTt);
        $this->laporAksi($berhasil, "Baris SIRS {$idTTt} {$pesan}.", "Gagal hapus SIRS {$idTTt}: {$pesan}");
    }

    #[Authorize('master.kamar.ubah')]
    public function daftarkanKeSirs(string $roomId): void
    {
        $row = $this->barisKamar($roomId);
        if ($row === null) {
            return;
        }
        $kamar = $row['kamar'];
        if ($row['sirs'] !== null) {
            $this->dispatch('toast', type: 'error', message: "Kamar {$kamar['namaKamar']} sudah terdaftar di SIRS.");
            return;
        }
        $alasan = $this->alasanTakBisaDaftar($kamar);
        if ($alasan !== '') {
            $this->dispatch('toast', type: 'error', message: "{$kamar['namaKamar']} belum bisa didaftarkan: {$alasan}.");
            return;
        }
        [$berhasil, $pesan] = $this->kirimKamar($kamar, '');
        $this->laporAksi($berhasil,
            "{$kamar['namaKamar']} terdaftar di SIRS ({$this->labelTipeSirs($kamar['idTtSirs'])}, {$kamar['kapasitas']} TT).",
            "Gagal mendaftarkan {$kamar['namaKamar']}: {$pesan}");
    }

    /** Tipe beda: hapus baris SIRS lama lalu daftarkan dengan tipe TT kamar. */
    #[Authorize('master.kamar.ubah')]
    public function daftarkanUlangSirs(string $roomId): void
    {
        $row = $this->barisKamar($roomId);
        if ($row === null) {
            return;
        }
        $kamar = $row['kamar'];
        $alasan = $this->alasanTakBisaDaftar($kamar);
        if ($row['status'] !== 'bedaTipe' || $alasan !== '') {
            $this->dispatch('toast', type: 'error', message: "{$kamar['namaKamar']} belum bisa didaftarkan ulang: " . ($alasan !== '' ? $alasan : 'tipe sudah sama') . '.');
            return;
        }
        [$berhasil, $pesan] = $this->kirimDaftarUlang($kamar, $row['sirs']['idTTt']);
        $this->laporAksi($berhasil,
            "{$kamar['namaKamar']} didaftarkan ulang: {$row['sirs']['tipe']} → {$this->labelTipeSirs($kamar['idTtSirs'])}.",
            "Daftar ulang {$kamar['namaKamar']}: {$pesan}");
    }

    /** Samakan baris SIRS dengan kamar: nama ruang, jumlah TT, jumlah ruang 1, dan tautkan id_t_tt ke master. */
    #[Authorize('master.kamar.ubah')]
    public function samakanSirs(string $roomId): void
    {
        $row = $this->barisKamar($roomId);
        if ($row === null) {
            return;
        }
        $kamar = $row['kamar'];
        if (!in_array($row['status'], ['selisih', 'bedaNama', 'tautan'], true)) {
            $this->dispatch('toast', type: 'error', message: "{$kamar['namaKamar']} tidak perlu / tidak bisa disamakan.");
            return;
        }
        [$berhasil, $pesan] = $this->kirimKamar($kamar, $row['sirs']['idTTt']);
        $this->laporAksi($berhasil,
            "{$kamar['namaKamar']} disamakan dengan RS: {$kamar['kapasitas']} TT, nama \"{$kamar['namaRuangRs']}\".",
            "Gagal samakan {$kamar['namaKamar']}: {$pesan}");
    }

    #[Authorize('master.kamar.ubah')]
    public function hapusSemuaDariSirs(): void
    {
        if (empty($this->sirsData)) {
            $this->dispatch('toast', type: 'warning', message: 'Tidak ada data untuk dihapus.');
            return;
        }
        @set_time_limit(900);
        $ok = 0; $gagal = [];
        foreach ($this->sirsData as $tempatTidurSirs) {
            $idTTt = trim((string) ($tempatTidurSirs['id_t_tt'] ?? ''));
            [$berhasil] = $idTTt === '' ? [false] : $this->kirimHapus($idTTt);
            $berhasil ? $ok++ : $gagal[] = $idTTt !== '' ? $idTTt : '?';
            usleep(200_000);   // jeda supaya tidak di-throttle SIRS
        }
        $this->laporMassal('Hapus semua SIRS', ['dihapus' => $ok], $gagal);
    }

    #[Authorize('master.kamar.ubah')]
    public function hapusYangTakAdaDiRs(): void
    {
        unset($this->kamarRs, $this->barisPemetaan);
        @set_time_limit(900);
        $ok = 0; $gagal = [];
        foreach (collect($this->barisPemetaan)->where('status', 'tanpaKamar') as $row) {
            [$berhasil] = $this->kirimHapus($row['sirs']['idTTt']);
            $berhasil ? $ok++ : $gagal[] = $row['sirs']['idTTt'];
            usleep(200_000);
        }
        $this->laporMassal('Hapus yang tak ada di RS', ['dihapus' => $ok], $gagal);
    }

    /**
     * Selaraskan Semua — samakan isi SIRS dengan database RS sekaligus:
     * tak ada di RS → hapus · belum terdaftar → daftarkan · tipe beda → daftar ulang · jumlah/nama/tautan → samakan.
     * Kamar yang belum siap (tipe kosong / tanpa bed) dilewati. Toleran: satu gagal tidak menghentikan yang lain.
     */
    #[Authorize('master.kamar.ubah')]
    public function selaraskanSemuaSirs(): void
    {
        unset($this->kamarRs, $this->barisPemetaan);
        @set_time_limit(900);
        @ignore_user_abort(true);
        $hitung = ['dihapus' => 0, 'didaftarkan' => 0, 'didaftarkan ulang' => 0, 'disamakan' => 0, 'dilewati' => 0];
        $gagal = [];

        foreach ($this->barisPemetaan as $row) {
            $kamar = $row['kamar'];
            $sirs = $row['sirs'];
            switch ($row['status']) {
                case 'tanpaKamar':
                    [$berhasil] = $this->kirimHapus($sirs['idTTt']);
                    $jenis = 'dihapus';
                    break;
                case 'belum':
                    if ($this->alasanTakBisaDaftar($kamar) !== '') { $hitung['dilewati']++; continue 2; }
                    [$berhasil] = $this->kirimKamar($kamar, '');
                    $jenis = 'didaftarkan';
                    break;
                case 'bedaTipe':
                    if ($this->alasanTakBisaDaftar($kamar) !== '') { $hitung['dilewati']++; continue 2; }
                    [$berhasil] = $this->kirimDaftarUlang($kamar, $sirs['idTTt']);
                    $jenis = 'didaftarkan ulang';
                    break;
                case 'selisih':
                case 'bedaNama':
                case 'tautan':
                    [$berhasil] = $this->kirimKamar($kamar, $sirs['idTTt']);
                    $jenis = 'disamakan';
                    break;
                default:
                    continue 2;
            }
            $berhasil ? $hitung[$jenis]++ : $gagal[] = $kamar['namaKamar'] ?? $sirs['idTTt'];
            usleep(200_000);
        }

        if (array_sum($hitung) === 0 && $gagal === []) {
            $this->dispatch('toast', type: 'info', message: 'SIRS sudah selaras dengan master kamar RS.');
            return;
        }
        $this->laporMassal('Selaraskan SIRS', $hitung, $gagal);
    }

    private function laporMassal(string $judul, array $hitung, array $gagal): void
    {
        $bagian = collect($hitung)->filter()->map(fn ($jumlah, $jenis) => "{$jumlah} {$jenis}")->implode(', ');
        $pesan = "{$judul} selesai: " . ($bagian !== '' ? $bagian : 'tidak ada yang berubah');
        if ($gagal) {
            $pesan .= '; ' . count($gagal) . ' gagal (' . implode(', ', array_slice($gagal, 0, 5)) . (count($gagal) > 5 ? '…' : '') . ')';
        }
        $sukses = array_sum($hitung) - ($hitung['dilewati'] ?? 0);
        $this->dispatch('toast', type: $gagal === [] ? 'success' : ($sukses === 0 ? 'error' : 'warning'), message: $pesan . '.');
        $this->muatDaftarTempatTidurTerdaftarSirs(false);
    }
};
?>

<div class="flex flex-col flex-1 min-h-0" wire:init="muatAwal">
    @php
        $rekap = $this->rekap;
        $rows = $this->rows;
        $bolehUbah = auth()->user()->can('master.kamar.ubah');
        $targetMuat = 'muatAwal,muatDaftarTempatTidurTerdaftarSirs,hapusSemuaDariSirs,hapusYangTakAdaDiRs,selaraskanSemuaSirs';
        $jumlahPerluDicek = array_sum($rekap['status']);
        $labelTipe = \App\Support\Kamar\TempatTidurKamar::LABEL_TIPE_SIRS;
        $gayaStatus = [
            'selisih' => ['chip' => 'text-amber-700 dark:text-amber-400', 'aktif' => 'bg-amber-500 text-white', 'titik' => 'bg-amber-500', 'baris' => 'bg-amber-50/60 dark:bg-amber-900/10'],
            'bedaNama' => ['chip' => 'text-orange-700 dark:text-orange-400', 'aktif' => 'bg-orange-600 text-white', 'titik' => 'bg-orange-500', 'baris' => 'bg-amber-50/60 dark:bg-orange-900/10'],
            'tautan' => ['chip' => 'text-blue-700 dark:text-blue-300', 'aktif' => 'bg-blue-600 text-white', 'titik' => 'bg-blue-500', 'baris' => ''],
            'belum' => ['chip' => 'text-red-700 dark:text-red-400', 'aktif' => 'bg-red-600 text-white', 'titik' => 'bg-red-500', 'baris' => 'bg-red-50/60 dark:bg-red-900/10'],
            'bedaTipe' => ['chip' => 'text-violet-700 dark:text-violet-400', 'aktif' => 'bg-violet-600 text-white', 'titik' => 'bg-violet-500', 'baris' => 'bg-violet-50/60 dark:bg-violet-900/10'],
            'tanpaKamar' => ['chip' => 'text-muted dark:text-gray-400', 'aktif' => 'bg-gray-700 text-white', 'titik' => 'bg-gray-400', 'baris' => 'bg-surface-soft dark:bg-gray-800/40'],
        ];
    @endphp

    {{-- ══ TOOLBAR (pola standar list: cari · filter · aksi · refresh/reset) ══ --}}
    <div class="px-4 py-3 border-b bg-surface-soft border-hairline dark:bg-gray-900 dark:border-gray-700 shrink-0">
        {{-- Satu baris di layar lebar: filter mengisi sisa (kotak cari menyusut), tombol tidak menyusut --}}
        <div class="flex flex-col gap-3 lg:flex-row lg:items-center">
            <div class="flex flex-col flex-1 min-w-0 gap-2 sm:flex-row sm:items-center">
                <div class="w-full min-w-0 sm:flex-1">
                    <x-text-input type="text" wire:model.live.debounce.300ms="searchKeyword" placeholder="Cari ruang / bangsal / kamar..." class="block w-full" />
                </div>
                <div class="w-full sm:w-44 shrink-0">
                    <x-select-input wire:model.live="filterTipe">
                        <option value="">Semua tipe TT</option>
                        @foreach ($labelTipe as $idTt => $namaTipe)
                            <option value="{{ $idTt }}">{{ $namaTipe }}</option>
                        @endforeach
                    </x-select-input>
                </div>
                <div class="w-full sm:w-44 shrink-0">
                    <x-select-input wire:model.live="filterStatus">
                        <option value="">Semua status</option>
                        @foreach ($this::LABEL_STATUS as $kodeStatus => $labelStatus)
                            <option value="{{ $kodeStatus }}">{{ $labelStatus }}</option>
                        @endforeach
                    </x-select-input>
                </div>
            </div>
            <div class="flex flex-wrap items-center justify-end gap-2 whitespace-nowrap lg:flex-nowrap shrink-0">
                @if ($bolehUbah && $jumlahPerluDicek > 0)
                    <x-confirm-button variant="primary" action="selaraskanSemuaSirs()" title="Selaraskan Semua dengan Master Kamar RS"
                        :message="'Samakan isi SIRS Kemenkes dengan master kamar RS sekarang? ' . $rekap['status']['tanpaKamar'] . ' dihapus (tak ada di RS), ' . $rekap['status']['belum'] . ' didaftarkan, ' . $rekap['status']['bedaTipe'] . ' didaftarkan ulang (tipe beda), ' . ($rekap['status']['selisih'] + $rekap['status']['bedaNama'] + $rekap['status']['tautan']) . ' disamakan (jumlah TT/nama/tautan). Kamar yang tipe TT-nya kosong atau belum punya bed dilewati.'"
                        confirmText="Ya, selaraskan" cancelText="Batal">
                        <x-ikon nama="proses" />
                        Selaraskan Semua ({{ $jumlahPerluDicek }})
                    </x-confirm-button>
                @endif
                @if ($bolehUbah && $rekap['status']['tanpaKamar'] > 0)
                    <x-confirm-button variant="danger-soft" action="hapusYangTakAdaDiRs()" title="Hapus yang Tak Ada di RS"
                        :message="'Hapus ' . $rekap['status']['tanpaKamar'] . ' baris dari SIRS yang kamarnya tidak ada, non aktif, atau tanpa bed di master kamar RS? Acuannya database RS.'"
                        confirmText="Ya, hapus" cancelText="Batal">
                        <x-ikon nama="hapus" />
                        Hapus yang Tak Ada di RS ({{ $rekap['status']['tanpaKamar'] }})
                    </x-confirm-button>
                @endif
                @if (!empty($sirsData) && $bolehUbah)
                    <x-confirm-button variant="danger" action="hapusSemuaDariSirs()" title="Hapus Semua dari SIRS"
                        :message="'Yakin hapus SEMUA ' . count($sirsData) . ' baris tempat tidur dari SIRS Kemenkes? Aksi ini TIDAK BISA DIBATALKAN — semua harus didaftarkan ulang.'"
                        confirmText="Ya, hapus semua" cancelText="Batal">
                        <x-ikon nama="hapus" />
                        Hapus Semua
                    </x-confirm-button>
                @endif
                <x-secondary-button type="button" wire:click="muatDaftarTempatTidurTerdaftarSirs" wire:loading.attr="disabled" wire:target="{{ $targetMuat }}"
                    title="Tarik ulang data dari SIRS Kemenkes">
                    <x-loading size="xs" wire:loading wire:target="{{ $targetMuat }}" />
                    <x-ikon nama="muat-ulang" wire:loading.remove wire:target="{{ $targetMuat }}" />
                    Tarik Ulang dari SIRS
                </x-secondary-button>
                <x-toolbar-refresh-reset :label="null" />
            </div>
        </div>
    </div>

    {{-- ══ REKAP (chip status & tipe bisa diklik = filter) ══ --}}
    @if ($sudahTarikSirs && $sirsError === '')
        <div class="flex flex-wrap items-center gap-4 px-5 py-2 text-xs border-b border-hairline bg-surface-soft dark:border-gray-800 dark:bg-gray-800/40 shrink-0">
            <div class="flex items-center gap-2">
                <span class="px-1.5 py-0.5 rounded bg-surface-card dark:bg-gray-700/60 font-semibold text-[10px] uppercase tracking-wider text-muted dark:text-gray-300">SIRS</span>
                <span class="text-muted dark:text-gray-400">Baris</span>
                <span class="font-bold text-ink dark:text-gray-200">{{ $rekap['baris'] }}</span>
                <span class="text-hairline dark:text-gray-600">|</span>
                <span class="text-muted dark:text-gray-400">Jumlah TT</span>
                <span class="font-bold text-ink dark:text-gray-200">{{ $rekap['jumlah'] }}</span>
                <span class="text-hairline dark:text-gray-600">|</span>
                <span class="text-muted dark:text-gray-400">Terpakai</span>
                <span class="font-bold text-ink dark:text-gray-200">{{ $rekap['terpakai'] }}</span>
            </div>
            <span class="hidden w-px h-4 sm:inline-block bg-hairline dark:bg-gray-600"></span>
            <div class="flex flex-wrap items-center gap-1.5">
                <span class="px-1.5 py-0.5 rounded bg-surface-card dark:bg-gray-700/60 font-semibold text-[10px] uppercase tracking-wider text-muted dark:text-gray-300">Perlu Dicek</span>
                @foreach ($this::LABEL_STATUS as $kodeStatus => $labelStatus)
                    @if ($rekap['status'][$kodeStatus] > 0)
                        <button type="button" wire:click="pilihStatus('{{ $kodeStatus }}')" wire:key="chip-status-sirs-{{ $kodeStatus }}"
                            class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full transition {{ $filterStatus === $kodeStatus ? $gayaStatus[$kodeStatus]['aktif'] : $gayaStatus[$kodeStatus]['chip'] . ' hover:bg-surface-card dark:hover:bg-gray-700' }}">
                            <span class="inline-block w-2 h-2 rounded-full {{ $filterStatus === $kodeStatus ? 'bg-white' : $gayaStatus[$kodeStatus]['titik'] }}"></span>
                            {{ $labelStatus }} <span class="font-bold">{{ $rekap['status'][$kodeStatus] }}</span>
                        </button>
                    @endif
                @endforeach
                @if ($jumlahPerluDicek === 0)
                    <span class="font-semibold text-success dark:text-emerald-400">Semua selaras</span>
                @endif
            </div>
            @if (!empty($rekap['perTipe']))
                <span class="hidden w-px h-4 sm:inline-block bg-hairline dark:bg-gray-600"></span>
                <div class="flex flex-wrap items-center gap-1.5">
                    <span class="px-1.5 py-0.5 rounded bg-surface-card dark:bg-gray-700/60 font-semibold text-[10px] uppercase tracking-wider text-muted dark:text-gray-300">Per Tipe</span>
                    @foreach ($rekap['perTipe'] as $idTt => $rekapTipe)
                        @php $tipeAktif = $filterTipe !== '' && $filterTipe === (string) $idTt; @endphp
                        <button type="button" wire:click="pilihTipe('{{ $idTt }}')" wire:key="chip-tipe-sirs-{{ $idTt }}"
                            title="{{ $labelTipe[$idTt] ?? 'Tipe ' . $idTt }} — {{ $rekapTipe['baris'] }} baris, {{ $rekapTipe['jumlah'] }} TT"
                            class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full border transition {{ $tipeAktif ? 'bg-emerald-600 border-emerald-600 text-white' : 'border-emerald-200 bg-canvas text-emerald-700 hover:bg-emerald-50 dark:border-emerald-800 dark:bg-gray-800 dark:text-emerald-300 dark:hover:bg-emerald-900/20' }}">
                            <span class="font-bold">{{ $labelTipe[$idTt] ?? $idTt }}</span>
                            <span class="{{ $tipeAktif ? 'text-white/80' : 'text-muted dark:text-gray-400' }}">{{ $rekapTipe['baris'] }} · {{ $rekapTipe['jumlah'] }} TT</span>
                        </button>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

    {{-- ══ GALAT API ══ --}}
    @if ($sirsError)
        <div class="px-5 py-4 border-l-4 border-red-500 bg-red-50 dark:bg-red-900/20 shrink-0">
            <div class="text-sm font-semibold text-red-700 dark:text-red-300">Gagal menarik data dari SIRS</div>
            <div class="mt-1 text-xs text-red-700 break-words dark:text-red-400">{{ $sirsError }}</div>
            <div class="mt-2 text-xs text-red-700 dark:text-red-400">Cek koneksi ke SIRS Kemenkes / kredensial, lalu klik <strong>Tarik Ulang dari SIRS</strong>.</div>
        </div>
    @endif

    {{-- ══ TABEL: kiri Master Kamar RS (acuan) + tipe TT (bisa diubah di sini) · kanan SIRS Kemenkes (API) ══ --}}
    <div class="flex-1 min-h-0 overflow-auto">
        <div wire:loading.flex wire:target="{{ $targetMuat }}" class="flex-col items-center justify-center h-full gap-2 py-16 text-sm text-muted-soft">
            <x-loading size="md" />
            Memuat data dari SIRS…
        </div>
        <table class="ds-table ds-table-entri table-fixed" wire:loading.remove wire:target="{{ $targetMuat }}">
            {{-- Lebar tetap: kolom nama (Bangsal/Kamar & Ruang) berbagi sisa lebar sama rata supaya dua sisi sejajar --}}
            <colgroup>
                <col>
                <col class="w-32">
                <col class="w-20">
                <col class="w-48">
                <col>
                <col class="w-40">
                <col class="w-20">
                <col class="w-20">
                @if ($bolehUbah)
                    <col class="w-48">
                @endif
            </colgroup>
            <thead class="sticky top-0 z-10">
                <tr class="text-left">
                    <th colspan="4">Master Kamar RS (acuan)</th>
                    <th colspan="4" class="border-l border-hairline dark:border-gray-700">SIRS Kemenkes</th>
                    @if ($bolehUbah)
                        <th></th>
                    @endif
                </tr>
                <tr class="text-left">
                    <th>Bangsal / Kamar</th>
                    <th>Kelas RS</th>
                    <th class="ds-c" title="Jumlah bed kamar di master kamar">Kap. RS</th>
                    <th>Tipe TT SIRS</th>
                    <th class="border-l border-hairline dark:border-gray-700">Ruang</th>
                    <th>Tipe TT</th>
                    <th class="ds-c">Jumlah TT</th>
                    <th class="ds-c" title="Angka dari SIRS — diperbarui lewat program Update TT">Terpakai</th>
                    @if ($bolehUbah)
                        <th>Aksi</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $row)
                    @php
                        $kamar = $row['kamar'];
                        $sirs = $row['sirs'];
                        $status = $row['status'];
                    @endphp
                    <tr wire:key="pemetaan-sirs-{{ $row['kunci'] }}" class="{{ $status !== '' ? $gayaStatus[$status]['baris'] : '' }}">
                        {{-- ── Kiri: Master Kamar RS (acuan) ── --}}
                        @if ($kamar)
                            <td>
                                <div class="text-xs text-muted dark:text-gray-400">{{ $kamar['namaBangsal'] !== '' ? $kamar['namaBangsal'] : '-' }}</div>
                                <div class="font-semibold text-ink dark:text-white">
                                    {{ $kamar['namaKamar'] }}
                                    <span class="ml-1 text-xs font-normal font-mono text-muted dark:text-gray-400">{{ $kamar['roomId'] }}</span>
                                    @unless ($kamar['aktif'])
                                        <x-badge variant="gray">Non Aktif</x-badge>
                                    @endunless
                                </div>
                                @if ($status === 'tanpaKamar')
                                    <div class="mt-0.5 text-[11px] italic text-muted dark:text-gray-400">{{ $kamar['aktif'] ? 'Belum punya bed' : 'Non aktif di RS' }} — hapus dari SIRS</div>
                                @endif
                            </td>
                            <td class="text-sm">{{ $kamar['namaKelas'] !== '' ? $kamar['namaKelas'] : '-' }}</td>
                            <td class="ds-c font-mono font-semibold">
                                <span @class(['px-1.5 py-0.5 rounded', 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' => $status === 'selisih'])>{{ $kamar['kapasitas'] }}</span>
                            </td>
                            <td>
                                @if ($bolehUbah)
                                    <div class="w-full">
                                        <x-select-input wire:key="tipe-sirs-{{ $row['kunci'] }}-{{ $kamar['idTtSirs'] }}"
                                            wire:change="simpanTipeSirs('{{ $kamar['roomId'] }}', $event.target.value)"
                                            :error="$status === 'bedaTipe'">
                                            <option value="" @selected($kamar['idTtSirs'] === '')>— Belum dipilih —</option>
                                            @if ($kamar['idTtSirs'] !== '' && !isset($labelTipe[$kamar['idTtSirs']]))
                                                <option value="{{ $kamar['idTtSirs'] }}" selected>Tipe {{ $kamar['idTtSirs'] }} (tak dikenal)</option>
                                            @endif
                                            @foreach ($labelTipe as $idTt => $namaTipe)
                                                <option value="{{ $idTt }}" @selected($kamar['idTtSirs'] === (string) $idTt)>{{ $namaTipe }}</option>
                                            @endforeach
                                        </x-select-input>
                                    </div>
                                @else
                                    <span class="text-sm">{{ $labelTipe[$kamar['idTtSirs']] ?? '-' }}</span>
                                @endif
                                @if ($status === 'bedaTipe')
                                    <div class="mt-1 text-[11px] text-violet-700 dark:text-violet-400">
                                        {{ $kamar['idTtSirs'] === '' ? 'Tipe kosong' : 'Beda dengan tipe di SIRS' }} ({{ $sirs['tipe'] !== '' ? $sirs['tipe'] : $sirs['idTt'] }})
                                    </div>
                                @endif
                            </td>
                        @else
                            <td colspan="4">
                                <span class="text-sm italic text-muted dark:text-gray-400">Baris SIRS {{ $sirs['idTTt'] }} tidak cocok dengan kamar mana pun di master RS — hapus dari SIRS</span>
                            </td>
                        @endif

                        {{-- ── Kanan: SIRS Kemenkes ── --}}
                        @if ($sirs)
                            <td class="border-l border-hairline dark:border-gray-700">
                                <div @class(['font-semibold', 'text-ink dark:text-white' => $status !== 'bedaNama', 'px-1 -mx-1 rounded bg-orange-100 text-orange-800 dark:bg-orange-900/40 dark:text-orange-300' => $status === 'bedaNama'])>{{ $sirs['ruang'] !== '' ? $sirs['ruang'] : '-' }}</div>
                                @if ($status === 'bedaNama')
                                    <div class="mt-0.5 text-[11px] text-orange-700 dark:text-orange-400">Di RS: {{ $kamar['namaRuangRs'] }}</div>
                                @endif
                                <div class="mt-0.5 text-xs font-mono text-muted dark:text-gray-400">
                                    id_t_tt {{ $sirs['idTTt'] }}
                                    @if ($status === 'tautan')
                                        <span class="ml-1 font-sans text-blue-700 dark:text-blue-300">· belum tersimpan di master</span>
                                    @endif
                                </div>
                            </td>
                            <td>
                                <span class="px-2 py-0.5 rounded-full text-xs bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300 whitespace-nowrap">{{ $sirs['tipe'] !== '' ? $sirs['tipe'] : ($labelTipe[$sirs['idTt']] ?? $sirs['idTt']) }}</span>
                            </td>
                            <td class="ds-c font-mono font-semibold">
                                <span @class(['px-1.5 py-0.5 rounded', 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' => $status === 'selisih'])
                                    @if ($status === 'selisih') title="Di SIRS {{ $sirs['jumlah'] }} TT dalam {{ $sirs['jumlahRuang'] }} ruang; di RS {{ $kamar['kapasitas'] }} bed, 1 ruang" @endif>{{ $sirs['jumlah'] }}</span>
                                @if ($sirs['jumlahRuang'] !== 1)
                                    <div class="text-[11px] font-sans font-normal text-amber-700 dark:text-amber-400">{{ $sirs['jumlahRuang'] }} ruang</div>
                                @endif
                            </td>
                            <td class="ds-c font-mono">{{ $sirs['terpakai'] ?? '-' }}</td>
                        @else
                            <td colspan="4" class="border-l border-hairline dark:border-gray-700">
                                <span class="inline-flex items-center gap-1.5 text-sm font-semibold text-red-700 dark:text-red-400">
                                    <span class="inline-block w-2 h-2 bg-red-500 rounded-full"></span>
                                    Belum terdaftar di SIRS
                                </span>
                            </td>
                        @endif

                        {{-- ── Aksi ke SIRS ── --}}
                        @if ($bolehUbah)
                            <td>
                                {{-- Hapus selalu di kiri (lurus satu kolom); Daftarkan Ulang / Samakan di kanannya sesuai status --}}
                                <div class="flex flex-wrap items-center justify-start gap-1.5">
                                    @if ($sirs)
                                        <x-confirm-button variant="danger-soft"
                                            :action="'hapusTempatTidurDariSirs(\'' . $sirs['idTTt'] . '\')'"
                                            title="Hapus dari SIRS"
                                            :message="'Hapus baris ' . $sirs['ruang'] . ' (id_t_tt ' . $sirs['idTTt'] . ') dari SIRS Kemenkes?'"
                                            confirmText="Ya, hapus" cancelText="Batal">
                                            <x-ikon nama="hapus" />
                                            Hapus
                                        </x-confirm-button>
                                    @endif
                                    @if ($kamar && $status === 'bedaTipe' && $this->alasanTakBisaDaftar($kamar) === '')
                                        <x-confirm-button variant="primary"
                                            :action="'daftarkanUlangSirs(\'' . $kamar['roomId'] . '\')'"
                                            title="Daftarkan Ulang dengan Tipe RS"
                                            :message="'Baris ' . $sirs['ruang'] . ' tercatat di SIRS sebagai ' . $sirs['tipe'] . ', tipe RS ' . ($labelTipe[$kamar['idTtSirs']] ?? $kamar['idTtSirs']) . '. Hapus baris lama di SIRS lalu daftarkan ulang?'"
                                            confirmText="Ya, daftarkan ulang" cancelText="Batal">
                                            <x-ikon nama="kirim" />
                                            Daftarkan Ulang
                                        </x-confirm-button>
                                    @endif
                                    @if ($kamar && in_array($status, ['selisih', 'bedaNama', 'tautan'], true))
                                        @php
                                            $perubahan = [];
                                            if ($sirs['jumlah'] !== $kamar['kapasitas']) {
                                                $perubahan[] = 'jumlah TT ' . $sirs['jumlah'] . ' → ' . $kamar['kapasitas'];
                                            }
                                            if ($sirs['jumlahRuang'] !== 1) {
                                                $perubahan[] = 'jumlah ruang ' . $sirs['jumlahRuang'] . ' → 1';
                                            }
                                            if (\App\Support\Kamar\TempatTidurKamar::normalNama($sirs['ruang']) !== \App\Support\Kamar\TempatTidurKamar::normalNama($kamar['namaRuangRs'])) {
                                                $perubahan[] = 'nama "' . $sirs['ruang'] . '" → "' . $kamar['namaRuangRs'] . '"';
                                            }
                                            if ($kamar['idTTtSirs'] !== $sirs['idTTt']) {
                                                $perubahan[] = 'simpan id_t_tt ' . $sirs['idTTt'] . ' di master kamar';
                                            }
                                        @endphp
                                        <x-confirm-button variant="secondary"
                                            :action="'samakanSirs(\'' . $kamar['roomId'] . '\')'"
                                            title="Samakan dengan RS"
                                            :message="'Samakan baris SIRS ' . $sirs['idTTt'] . ' dengan master kamar RS: ' . implode(', ', $perubahan) . '?'"
                                            confirmText="Ya, samakan" cancelText="Batal">
                                            <x-ikon nama="muat-ulang" />
                                            Samakan
                                        </x-confirm-button>
                                    @endif
                                    @if ($kamar && !$sirs)
                                        @php $alasanTakBisa = $this->alasanTakBisaDaftar($kamar); @endphp
                                        @if ($alasanTakBisa === '')
                                            <x-confirm-button variant="primary"
                                                :action="'daftarkanKeSirs(\'' . $kamar['roomId'] . '\')'"
                                                title="Daftarkan ke SIRS Kemenkes"
                                                :message="'Daftarkan ' . $kamar['namaRuangRs'] . ' ke SIRS Kemenkes sebagai ' . ($labelTipe[$kamar['idTtSirs']] ?? $kamar['idTtSirs']) . ', ' . $kamar['kapasitas'] . ' TT?'"
                                                confirmText="Ya, daftarkan" cancelText="Batal">
                                                <x-ikon nama="kirim" />
                                                Daftarkan ke SIRS
                                            </x-confirm-button>
                                        @else
                                            <span class="text-xs italic text-muted dark:text-gray-400">{{ $alasanTakBisa }}</span>
                                        @endif
                                    @endif
                                </div>
                            </td>
                        @endif
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $bolehUbah ? 9 : 8 }}" class="px-6 py-16 text-center text-muted dark:text-gray-400">
                            @if (!$sudahTarikSirs)
                                Memuat data dari SIRS…
                            @elseif ($sirsError !== '')
                                Data belum bisa ditampilkan.
                            @elseif (empty($this->barisPemetaan))
                                Belum ada baris di SIRS maupun kamar aktif di master.
                            @else
                                Tidak ada baris yang cocok dengan filter.
                            @endif
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{-- ══ KAKI ══ --}}
    @if ($sudahTarikSirs && $sirsError === '')
        <div class="px-4 py-2 text-xs border-t bg-canvas border-hairline text-muted dark:bg-gray-900 dark:border-gray-700 dark:text-gray-400 shrink-0">
            Menampilkan {{ count($rows) }} dari {{ count($this->barisPemetaan) }} baris ·
            Tipe TT SIRS tersimpan di master kamar begitu dipilih (belum dikirim ke SIRS) · angka terpakai diperbarui lewat Update TT.
        </div>
    @endif
</div>
