<?php
// TAB APLICARES BPJS — tampilkan apa adanya data ruangan yang terdaftar di Aplicares (dimuat otomatis saat tab dibuka),
// plus aksi per baris (Daftarkan kamar yang belum terdaftar, Samakan, Hapus) & Hapus Semua. Sinkronkan massal DICABUT dari tab ini
// (2026-12-07, UX ditata ulang); App\Support\Kamar\RencanaSinkronKamar::aplicares() belum dipakai lagi.
// Salah satu tab halaman Master Kamar (bar tab di ../../⚡master-kamar.blade.php);
// satu tab = satu komponen = satu file, state & aksinya sendiri.
// Dipasang pembungkus ../../⚡master-kamar.blade.php hanya saat tabnya aktif (bingkai tinggi tetap dari sana).

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Computed;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\BPJS\AplicaresTrait;
use App\Support\Kamar\TempatTidurKamar;

new class extends Component {
    use AplicaresTrait;

    /* --- Data Terdaftar Aplicares (Section 3 tab Aplicares) --- */
    public bool   $loadingAplicares     = false;
    public string $aplicaresError       = '';
    public array  $aplicaresData        = [];
    public int    $aplicTotal           = 0;
    public bool   $sudahTarikAplicares  = false;
    /** map room_id => jumlah bed lokal, untuk deteksi mismatch kapasitas Aplicares */
    public array  $bedCountLokal        = [];

    /* --- Filter toolbar (berlaku di layar saja; data API tetap utuh di $aplicaresData) --- */
    public string $searchKeyword = '';
    public string $filterKelas = '';
    /** '' | selisih | belum | bedaKelas | tanpaKamar */
    public string $filterStatus = '';

    public const LABEL_STATUS = [
        'selisih' => 'Selisih bed',
        'belum' => 'Belum terdaftar',
        'bedaKelas' => 'Kelas beda',
        'tanpaKamar' => 'Tak ada di RS',
    ];

    public function resetFilters(): void
    {
        $this->reset(['searchKeyword', 'filterKelas', 'filterStatus']);
    }

    /** Pilih / lepas filter dari chip rekap. */
    public function pilihKelas(string $kodeKelas): void
    {
        $this->filterKelas = $this->filterKelas === $kodeKelas ? '' : $kodeKelas;
    }

    public function pilihStatus(string $status): void
    {
        if (!array_key_exists($status, self::LABEL_STATUS)) {
            return;
        }
        $this->filterStatus = $this->filterStatus === $status ? '' : $status;
    }

    /** Kamar master SIRUS (room_id => data) — sisi kanan tabel. Tak bergantung API.
        Kap. RS = jumlah bed; Tersedia RS = bed − pasien rawat inap status 'I' (dipotong ke bed) — rumus sama dgn payload Aplicares. */
    #[Computed]
    public function kamarSirus(): array
    {
        return DB::table('rsmst_rooms as r')
            ->leftJoin('rsmst_class as c', 'c.class_id', '=', 'r.class_id')
            ->leftJoin('rsmst_bangsals as b', 'b.bangsal_id', '=', 'r.bangsal_id')
            ->leftJoin(DB::raw('(SELECT room_id AS room_id_bed, COUNT(*) AS jumlah_bed FROM rsmst_beds GROUP BY room_id) bd'), 'bd.room_id_bed', '=', 'r.room_id')
            ->leftJoin(DB::raw("(SELECT room_id AS room_id_inap, COUNT(*) AS jumlah_inap FROM rstxn_rihdrs WHERE ri_status = 'I' GROUP BY room_id) inap"), 'inap.room_id_inap', '=', 'r.room_id')
            ->select('r.room_id', 'r.room_name', 'r.active_status', 'r.aplic_kodekelas', 'c.class_desc', 'b.bangsal_name', 'bd.jumlah_bed', 'inap.jumlah_inap')
            ->get()
            ->mapWithKeys(fn ($row) => [(string) $row->room_id => [
                'tersediaRs' => max(0, (int) ($row->jumlah_bed ?? 0) - min((int) ($row->jumlah_bed ?? 0), (int) ($row->jumlah_inap ?? 0))),
                'roomId' => (string) $row->room_id,
                'namaKamar' => trim((string) $row->room_name),
                'namaBangsal' => trim((string) ($row->bangsal_name ?? '')),
                'kelasRs' => trim((string) ($row->class_desc ?? '')),
                'kodeKelasMapping' => strtoupper(trim((string) ($row->aplic_kodekelas ?? ''))),
                'jumlahBed' => (int) ($row->jumlah_bed ?? 0),
                'aktif' => trim((string) $row->active_status) === '1',
            ]])
            ->all();
    }

    /**
     * Baris pasangan Aplicares ⇄ kamar SIRUS (kunci koderuang = room_id):
     * semua ruang di Aplicares + kamar SIRUS aktif yang belum terdaftar.
     */
    #[Computed]
    public function barisPemetaan(): array
    {
        $kamarSirus = $this->kamarSirus;
        $baris = [];
        $roomIdTerdaftar = [];

        foreach ($this->aplicaresData as $ruangAplicares) {
            $kodeRuang = (string) ($ruangAplicares['koderuang'] ?? ($ruangAplicares['kode_ruang'] ?? ''));
            $kodeKelas = strtoupper((string) ($ruangAplicares['kodekelas'] ?? ($ruangAplicares['kode_kelas'] ?? '')));
            $kamar = $kamarSirus[$kodeRuang] ?? null;
            $roomIdTerdaftar[$kodeRuang] = true;
            $kapasitas = (int) ($ruangAplicares['kapasitas'] ?? 0);
            $baris[] = [
                'kunci' => $kodeKelas . '|' . $kodeRuang,
                'aplicares' => [
                    'kodeRuang' => $kodeRuang,
                    'kodeKelas' => $kodeKelas,
                    'namaRuang' => (string) ($ruangAplicares['namaruang'] ?? ($ruangAplicares['nama_ruang'] ?? '')),
                    'kapasitas' => $kapasitas,
                    'tersedia' => (int) ($ruangAplicares['tersedia'] ?? 0),
                ],
                'kamar' => $kamar,
                'status' => match (true) {
                    // Acuan = database RS: ruang BPJS yang kamarnya tak ada / non aktif di master = harus dihapus dari BPJS
                    $kamar === null, !$kamar['aktif'] => 'tanpaKamar',
                    $kamar['kodeKelasMapping'] !== $kodeKelas => 'bedaKelas',
                    $kapasitas !== $kamar['jumlahBed'], (int) ($ruangAplicares['tersedia'] ?? 0) !== $kamar['tersediaRs'] => 'selisih',
                    default => '',
                },
            ];
        }

        if ($this->sudahTarikAplicares && $this->aplicaresError === '') {
            foreach ($kamarSirus as $roomId => $kamar) {
                if ($kamar['aktif'] && !isset($roomIdTerdaftar[$roomId])) {
                    $baris[] = ['kunci' => '|' . $roomId, 'aplicares' => null, 'kamar' => $kamar, 'status' => 'belum'];
                }
            }
        }

        return collect($baris)
            ->sortBy(fn ($row) => [$row['kamar'] === null ? 1 : 0, $row['kamar']['namaBangsal'] ?? '', $row['kamar']['namaKamar'] ?? ($row['aplicares']['namaRuang'] ?? '')])
            ->values()
            ->all();
    }

    /** Baris yang tampil sesudah filter toolbar. */
    #[Computed]
    public function rows(): array
    {
        $keyword = mb_strtoupper(trim($this->searchKeyword));

        return collect($this->barisPemetaan)
            ->when($keyword !== '', fn ($rows) => $rows->filter(fn ($row) => str_contains(mb_strtoupper(implode(' ', [
                $row['aplicares']['namaRuang'] ?? '', $row['aplicares']['kodeRuang'] ?? '',
                $row['kamar']['namaBangsal'] ?? '', $row['kamar']['namaKamar'] ?? '', $row['kamar']['roomId'] ?? '',
            ])), $keyword)))
            ->when($this->filterKelas !== '', fn ($rows) => $rows->filter(fn ($row) => ($row['aplicares']['kodeKelas'] ?? '') === $this->filterKelas || ($row['kamar']['kodeKelasMapping'] ?? '') === $this->filterKelas))
            ->when($this->filterStatus !== '', fn ($rows) => $rows->where('status', $this->filterStatus))
            ->values()
            ->all();
    }

    /** Rekap: angka Aplicares (dari API) + jumlah per status + per kelas Aplicares. Tidak ikut filter. */
    #[Computed]
    public function rekap(): array
    {
        $semua = collect($this->barisPemetaan);
        $terdaftar = $semua->whereNotNull('aplicares')->pluck('aplicares');

        return [
            'ruang' => $terdaftar->count(),
            'kapasitas' => (int) $terdaftar->sum('kapasitas'),
            'tersedia' => (int) $terdaftar->sum('tersedia'),
            'status' => collect(array_keys(self::LABEL_STATUS))->mapWithKeys(fn ($status) => [$status => $semua->where('status', $status)->count()])->all(),
            'perKelas' => $terdaftar->groupBy('kodeKelas')->map(fn ($rows) => [
                'ruang' => $rows->count(),
                'kapasitas' => (int) $rows->sum('kapasitas'),
                'tersedia' => (int) $rows->sum('tersedia'),
            ])->sortKeys()->all(),
        ];
    }

    /** Simpan mapping kode kelas Aplicares kamar SIRUS langsung dari tabel (kosong = hapus mapping). Belum mengirim ke BPJS. */
    #[Authorize('master.kamar.ubah')]
    public function simpanKodeAplicares(string $roomId, string $kodeKelas): void
    {
        $kodeKelas = strtoupper(trim($kodeKelas));
        if ($kodeKelas !== '' && !array_key_exists($kodeKelas, TempatTidurKamar::LABEL_KELAS_APLICARES)) {
            $this->dispatch('toast', type: 'error', message: "Kode kelas {$kodeKelas} tidak dikenal.");
            return;
        }
        $kamar = $this->kamarSirus[$roomId] ?? null;
        if ($kamar === null) {
            return;
        }
        DB::table('rsmst_rooms')->where('room_id', $roomId)->update(['aplic_kodekelas' => $kodeKelas !== '' ? $kodeKelas : null]);
        unset($this->kamarSirus, $this->barisPemetaan, $this->rows, $this->rekap);
        $this->dispatch('toast', type: 'success', message: "Mapping Aplicares {$kamar['namaKamar']} → " . ($kodeKelas !== '' ? $kodeKelas : 'dikosongkan') . '.');
        $this->dispatch('master.kamar.saved', entity: 'kamar', roomId: $roomId);
    }

    /** Nama kelas Aplicares untuk kode (KL1 → Kelas I); kosong bila kode tak dikenal. */
    public function labelKelasAplicares(?string $kodeKelas): string
    {
        return TempatTidurKamar::LABEL_KELAS_APLICARES[strtoupper(trim((string) ($kodeKelas ?? '')))] ?? '';
    }

    /** Dipanggil wire:init saat tab dibuka — data API langsung tampil tanpa klik. */
    public function muatAwal(): void
    {
        if (!$this->sudahTarikAplicares) {
            $this->muatDaftarKamarTerdaftarAplicares(false);
        }
    }

    /* ═══════════════════════════════════════════════════════════════════
       DATA TERDAFTAR APLICARES (Section 3, tab Aplicares)
       Dipindah dari ⚡aplicares-actions.blade.php saat refactor unified.
       ═══════════════════════════════════════════════════════════════════ */
    public function muatDaftarKamarTerdaftarAplicares(bool $denganToast = true): void
    {
        $this->loadingAplicares = true;
        $this->aplicaresError   = '';

        try {
            // Tarik SEMUA halaman (maks 100 per panggilan; start = baris ke-, mulai 1) — pemetaan butuh daftar lengkap.
            $semua = [];
            $total = 0;
            for ($start = 1, $putaran = 0; $putaran < 20; $start += 100, $putaran++) {
                $respons  = $this->ketersediaanKamarRS($start, 100)->getOriginalContent();
                $body = $respons['response'] ?? [];
                $list = $body['list'] ?? ($body['data'] ?? []);
                $total = (int) ($body['total'] ?? 0);
                if (!is_array($list) || $list === []) {
                    break;
                }
                foreach ($list as $baris) {
                    // Kunci Aplicares = (kodekelas, koderuang): satu ruang bisa terdaftar di dua kelas (duplikat) — jangan digabung.
                    $kunci = ($baris['kodekelas'] ?? ($baris['kode_kelas'] ?? '')) . '|' . ($baris['koderuang'] ?? ($baris['kode_ruang'] ?? ''));
                    $semua[$kunci !== '|' ? $kunci : count($semua)] = $baris;
                }
                if (count($list) < 100 || count($semua) >= $total) {
                    break;
                }
            }
            $this->aplicaresData = array_values($semua);
            $this->aplicTotal    = max($total, count($this->aplicaresData));

            $this->bedCountLokal = DB::table('rsmst_beds')
                ->selectRaw('room_id, COUNT(*) AS jumlah_bed')
                ->groupBy('room_id')
                ->pluck('jumlah_bed', 'room_id')
                ->toArray();
            unset($this->barisPemetaan, $this->rows, $this->rekap);

            $jumlah = count($this->aplicaresData);
            if (!$denganToast) {
                // muat otomatis saat tab dibuka — tabel sudah cukup sebagai umpan balik
            } elseif ($jumlah === 0) {
                $this->dispatch('toast', type: 'info', message: 'Berhasil menarik data, tapi belum ada kamar yang terdaftar di Aplicares BPJS.');
            } else {
                $this->dispatch('toast', type: 'success', message: "Berhasil menarik {$jumlah} data kamar dari Aplicares.");
            }
        } catch (\Throwable $error) {
            $this->aplicaresError = $error->getMessage();
            $this->dispatch('toast', type: 'error', message: 'Gagal menarik data Aplicares: ' . $error->getMessage());
        }

        $this->sudahTarikAplicares = true;
        $this->loadingAplicares    = false;
    }

    #[Authorize('master.kamar.ubah')]
    public function hapusKamarDariAplicares(string $kodekelas, string $koderuang): void
    {
        try {
            $respons  = $this->hapusRuangan($kodekelas, $koderuang)->getOriginalContent();
            $code = $respons['metadata']['code'] ?? 500;
            $pesan  = $respons['metadata']['message'] ?? '-';

            if ($code == 1) {
                $this->dispatch('toast', type: 'success', message: "Ruangan {$koderuang} berhasil dihapus dari Aplicares.");
                $this->muatDaftarKamarTerdaftarAplicares();
            } else {
                $this->dispatch('toast', type: 'error', message: "Gagal hapus: {$pesan}");
            }
        } catch (\Throwable $error) {
            $this->dispatch('toast', type: 'error', message: 'Error: ' . $error->getMessage());
        }
    }

    /** Hapus SEMUA ruangan dari Aplicares BPJS — loop toleran, tidak stop saat ada yang gagal */
    #[Authorize('master.kamar.ubah')]
    public function hapusSemuaDariAplicares(): void
    {
        $this->hapusMassalAplicares($this->aplicaresData, 'Hapus massal Aplicares');
    }

    /** Hapus dari BPJS semua ruang yang kamarnya tidak ada / non aktif di master kamar RS (acuan = database RS). */
    #[Authorize('master.kamar.ubah')]
    public function hapusYangTakAdaDiRs(): void
    {
        unset($this->kamarSirus, $this->barisPemetaan);
        $daftar = collect($this->barisPemetaan)->where('status', 'tanpaKamar')
            ->map(fn ($row) => ['koderuang' => $row['aplicares']['kodeRuang'], 'kodekelas' => $row['aplicares']['kodeKelas']])
            ->values()->all();
        $this->hapusMassalAplicares($daftar, 'Hapus ruang yang tak ada di RS');
    }

    private function hapusMassalAplicares(array $daftarRuang, string $judul): void
    {
        if (empty($daftarRuang)) {
            $this->dispatch('toast', type: 'warning', message: 'Tidak ada data untuk dihapus.');
            return;
        }

        $ok = 0; $fail = 0; $gagalList = [];
        foreach ($daftarRuang as $ruangAplicares) {
            $koderuang = (string) ($ruangAplicares['koderuang'] ?? ($ruangAplicares['kode_ruang'] ?? ''));
            $kodekelas = (string) ($ruangAplicares['kodekelas'] ?? ($ruangAplicares['kode_kelas'] ?? ''));
            if ($koderuang === '' || $kodekelas === '') { $fail++; continue; }

            try {
                $respons  = $this->hapusRuangan($kodekelas, $koderuang)->getOriginalContent();
                $code = $respons['metadata']['code'] ?? 500;
                if ($code == 1) { $ok++; } else { $fail++; $gagalList[] = $koderuang; }
            } catch (\Throwable $error) {
                $fail++; $gagalList[] = $koderuang;
            }
        }

        $total = $ok + $fail;
        $pesan   = "{$judul} selesai: {$ok} berhasil, {$fail} gagal (dari {$total} ruangan).";
        if ($gagalList) {
            $pesan .= ' Gagal: ' . implode(', ', array_slice($gagalList, 0, 5)) . (count($gagalList) > 5 ? '…' : '');
        }
        $this->dispatch('toast', type: $fail === 0 ? 'success' : ($ok === 0 ? 'error' : 'warning'), message: $pesan);
        $this->muatDaftarKamarTerdaftarAplicares();
    }

    /** Samakan kapasitas online Aplicares dengan bed count lokal (rsmst_beds = source of truth) */
    /**
     * Alasan kamar belum bisa didaftarkan ke Aplicares ('' = siap). Dipakai tombol (tampil/sembunyi)
     * dan method daftarkan (jaga ulang di server).
     */
    public function alasanTakBisaDaftar(array $kamar): string
    {
        return match (true) {
            !$kamar['aktif'] => 'Kamar non aktif',
            $kamar['kodeKelasMapping'] === '' => 'Pilih mapping dulu',
            !array_key_exists($kamar['kodeKelasMapping'], TempatTidurKamar::LABEL_KELAS_APLICARES) => 'Kode mapping tak dikenal',
            $kamar['jumlahBed'] < 1 => 'Belum ada bed',
            default => '',
        };
    }

    /** Daftarkan kamar SIRUS yang belum ada di Aplicares (POST bed/create) — kode ruang = room_id, kelas = mapping. */
    #[Authorize('master.kamar.ubah')]
    public function daftarkanKeAplicares(string $roomId): void
    {
        unset($this->kamarSirus);
        $kamar = $this->kamarSirus[$roomId] ?? null;
        if ($kamar === null) {
            $this->dispatch('toast', type: 'error', message: 'Kamar tidak ditemukan di master.');
            return;
        }
        $sudahTerdaftar = collect($this->aplicaresData)->contains(fn ($ruangAplicares) =>
            (string) ($ruangAplicares['koderuang'] ?? ($ruangAplicares['kode_ruang'] ?? '')) === $roomId
        );
        if ($sudahTerdaftar) {
            $this->dispatch('toast', type: 'error', message: "Kamar {$kamar['namaKamar']} sudah terdaftar di Aplicares.");
            return;
        }
        $alasan = $this->alasanTakBisaDaftar($kamar);
        if ($alasan !== '') {
            $this->dispatch('toast', type: 'error', message: "{$kamar['namaKamar']} belum bisa didaftarkan: {$alasan}.");
            return;
        }

        $payload = TempatTidurKamar::payloadAplicares([
            'roomId' => $roomId,
            'namaBangsal' => $kamar['namaBangsal'],
            'namaKamar' => $kamar['namaKamar'],
            'namaKelas' => $kamar['kelasRs'],
            'kapasitas' => $kamar['jumlahBed'],
            'tersedia' => $kamar['tersediaRs'],
        ], $kamar['kodeKelasMapping']);

        try {
            $respons = $this->ruanganBaru($payload)->getOriginalContent();
            $code = $respons['metadata']['code'] ?? 500;
            $pesan = $respons['metadata']['message'] ?? '-';

            if ($code == 1) {
                $this->dispatch('toast', type: 'success', message: "{$kamar['namaKamar']} terdaftar di Aplicares ({$kamar['kodeKelasMapping']}, {$kamar['jumlahBed']} bed, {$kamar['tersediaRs']} tersedia).");
                $this->muatDaftarKamarTerdaftarAplicares(false);
            } else {
                $this->dispatch('toast', type: 'error', message: "Gagal mendaftarkan {$kamar['namaKamar']}: {$pesan}");
            }
        } catch (\Throwable $error) {
            $this->dispatch('toast', type: 'error', message: 'Error: ' . $error->getMessage());
        }
    }

    #[Authorize('master.kamar.ubah')]
    public function samakanKapasitasAplicares(string $kodekelas, string $koderuang): void
    {
        $bedLokal = (int) ($this->bedCountLokal[$koderuang] ?? 0);

        $online = collect($this->aplicaresData)->first(fn($ruangAplicares) =>
            (string) ($ruangAplicares['koderuang'] ?? ($ruangAplicares['kode_ruang'] ?? '')) === $koderuang
        );
        if (!$online) {
            $this->dispatch('toast', type: 'error', message: 'Data online tidak ditemukan, tarik ulang dulu.');
            return;
        }

        $terpakai = (int) DB::table('rstxn_rihdrs')
            ->where('room_id', $koderuang)
            ->where('ri_status', 'I')
            ->count();
        $tersedia = max(0, $bedLokal - $terpakai);

        $payload = [
            'kodekelas'          => $kodekelas,
            'koderuang'          => $koderuang,
            'namaruang'          => $online['namaruang'] ?? ($online['nama_ruang'] ?? ''),
            'kapasitas'          => $bedLokal,
            'tersedia'           => $tersedia,
            'tersediapria'       => 0,
            'tersediawanita'     => 0,
            'tersediapriawanita' => $tersedia,
        ];

        try {
            $respons  = $this->updateKetersediaanTempatTidur($payload)->getOriginalContent();
            $code = $respons['metadata']['code'] ?? 500;
            $pesan  = $respons['metadata']['message'] ?? '-';

            if ($code == 1) {
                $this->dispatch('toast', type: 'success', message: "Kapasitas {$koderuang} disamakan: {$bedLokal} bed ({$tersedia} tersedia).");
                $this->muatDaftarKamarTerdaftarAplicares();
            } else {
                $this->dispatch('toast', type: 'error', message: "Gagal samakan: {$pesan}");
            }
        } catch (\Throwable $error) {
            $this->dispatch('toast', type: 'error', message: 'Error: ' . $error->getMessage());
        }
    }

};
?>



<div class="flex flex-col flex-1 min-h-0" wire:init="muatAwal">
    @php
        $rekap = $this->rekap;
        $rows = $this->rows;
        $bolehUbah = auth()->user()->can('master.kamar.ubah');
        $targetMuat = 'muatAwal,muatDaftarKamarTerdaftarAplicares,hapusSemuaDariAplicares,hapusYangTakAdaDiRs';
        $labelKelasAplicares = \App\Support\Kamar\TempatTidurKamar::LABEL_KELAS_APLICARES;
        $gayaStatus = [
            'selisih' => ['chip' => 'text-amber-700 dark:text-amber-400', 'aktif' => 'bg-amber-500 text-white', 'titik' => 'bg-amber-500', 'baris' => 'bg-amber-50/60 dark:bg-amber-900/10'],
            'belum' => ['chip' => 'text-red-700 dark:text-red-400', 'aktif' => 'bg-red-600 text-white', 'titik' => 'bg-red-500', 'baris' => 'bg-red-50/60 dark:bg-red-900/10'],
            'bedaKelas' => ['chip' => 'text-violet-700 dark:text-violet-400', 'aktif' => 'bg-violet-600 text-white', 'titik' => 'bg-violet-500', 'baris' => 'bg-violet-50/60 dark:bg-violet-900/10'],
            'tanpaKamar' => ['chip' => 'text-muted dark:text-gray-400', 'aktif' => 'bg-gray-700 text-white', 'titik' => 'bg-gray-400', 'baris' => 'bg-surface-soft dark:bg-gray-800/40'],
        ];
    @endphp

    {{-- ══ TOOLBAR (pola standar list: cari · filter · aksi · refresh/reset) ══ --}}
    <div class="px-4 py-3 border-b bg-surface-soft border-hairline dark:bg-gray-900 dark:border-gray-700 shrink-0">
        <div class="flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
            <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                <div class="w-full sm:w-72">
                    <x-text-input type="text" wire:model.live.debounce.300ms="searchKeyword" placeholder="Cari ruang / bangsal / kamar..." class="block w-full" />
                </div>
                <div class="w-full sm:w-52">
                    <x-select-input wire:model.live="filterKelas">
                        <option value="">Semua kelas BPJS</option>
                        @foreach ($labelKelasAplicares as $kodeKelas => $namaKelas)
                            <option value="{{ $kodeKelas }}">{{ $kodeKelas }} — {{ $namaKelas }}</option>
                        @endforeach
                    </x-select-input>
                </div>
                <div class="w-full sm:w-52">
                    <x-select-input wire:model.live="filterStatus">
                        <option value="">Semua status</option>
                        @foreach ($this::LABEL_STATUS as $kodeStatus => $labelStatus)
                            <option value="{{ $kodeStatus }}">{{ $labelStatus }}</option>
                        @endforeach
                    </x-select-input>
                </div>
            </div>
            <div class="flex items-center justify-end gap-2">
                @if ($bolehUbah && $rekap['status']['tanpaKamar'] > 0)
                    <x-confirm-button variant="danger-soft" action="hapusYangTakAdaDiRs()" title="Hapus yang Tak Ada di RS"
                        :message="'Hapus ' . $rekap['status']['tanpaKamar'] . ' ruang dari Aplicares BPJS yang kamarnya tidak ada atau non aktif di master kamar RS? Acuannya database RS.'"
                        confirmText="Ya, hapus" cancelText="Batal">
                        <x-ikon nama="hapus" />
                        Hapus yang Tak Ada di RS ({{ $rekap['status']['tanpaKamar'] }})
                    </x-confirm-button>
                @endif
                @if (!empty($aplicaresData) && $bolehUbah)
                    <x-confirm-button variant="danger" action="hapusSemuaDariAplicares()" title="Hapus Semua dari Aplicares"
                        :message="'Yakin hapus SEMUA ' . count($aplicaresData) . ' ruangan dari Aplicares BPJS? Aksi ini TIDAK BISA DIBATALKAN — semua data ketersediaan kamar di sisi BPJS akan dihapus dan perlu didaftarkan ulang.'"
                        confirmText="Ya, hapus semua" cancelText="Batal">
                        <x-ikon nama="hapus" />
                        Hapus Semua
                    </x-confirm-button>
                @endif
                <x-secondary-button type="button" wire:click="muatDaftarKamarTerdaftarAplicares" wire:loading.attr="disabled" wire:target="{{ $targetMuat }}"
                    title="Tarik ulang data dari API Aplicares BPJS">
                    <x-loading size="xs" wire:loading wire:target="{{ $targetMuat }}" />
                    <x-ikon nama="muat-ulang" wire:loading.remove wire:target="{{ $targetMuat }}" />
                    Tarik Ulang dari BPJS
                </x-secondary-button>
                <x-toolbar-refresh-reset :label="null" />
            </div>
        </div>
    </div>

    {{-- ══ REKAP (strip ala daftar kamar; chip status & kelas bisa diklik = filter) ══ --}}
    @if ($sudahTarikAplicares && $aplicaresError === '')
        <div class="flex flex-wrap items-center gap-4 px-5 py-2 text-xs border-b border-hairline bg-surface-soft dark:border-gray-800 dark:bg-gray-800/40 shrink-0">
            <div class="flex items-center gap-2">
                <span class="px-1.5 py-0.5 rounded bg-surface-card dark:bg-gray-700/60 font-semibold text-[10px] uppercase tracking-wider text-muted dark:text-gray-300">Aplicares</span>
                <span class="text-muted dark:text-gray-400">Ruang</span>
                <span class="font-bold text-ink dark:text-gray-200">{{ $rekap['ruang'] }}</span>
                <span class="text-hairline dark:text-gray-600">|</span>
                <span class="text-muted dark:text-gray-400">Kapasitas</span>
                <span class="font-bold text-ink dark:text-gray-200">{{ $rekap['kapasitas'] }}</span>
                <span class="text-hairline dark:text-gray-600">|</span>
                <span class="inline-block w-2 h-2 rounded-full bg-success"></span>
                <span class="text-muted dark:text-gray-400">Tersedia</span>
                <span class="font-bold text-success dark:text-emerald-400">{{ $rekap['tersedia'] }}</span>
            </div>
            <span class="hidden w-px h-4 sm:inline-block bg-hairline dark:bg-gray-600"></span>
            <div class="flex flex-wrap items-center gap-1.5">
                <span class="px-1.5 py-0.5 rounded bg-surface-card dark:bg-gray-700/60 font-semibold text-[10px] uppercase tracking-wider text-muted dark:text-gray-300">Perlu Dicek</span>
                @foreach ($this::LABEL_STATUS as $kodeStatus => $labelStatus)
                    @if ($rekap['status'][$kodeStatus] > 0)
                        <button type="button" wire:click="pilihStatus('{{ $kodeStatus }}')" wire:key="chip-status-{{ $kodeStatus }}"
                            class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full transition {{ $filterStatus === $kodeStatus ? $gayaStatus[$kodeStatus]['aktif'] : $gayaStatus[$kodeStatus]['chip'] . ' hover:bg-surface-card dark:hover:bg-gray-700' }}">
                            <span class="inline-block w-2 h-2 rounded-full {{ $filterStatus === $kodeStatus ? 'bg-white' : $gayaStatus[$kodeStatus]['titik'] }}"></span>
                            {{ $labelStatus }} <span class="font-bold">{{ $rekap['status'][$kodeStatus] }}</span>
                        </button>
                    @endif
                @endforeach
                @if (array_sum($rekap['status']) === 0)
                    <span class="font-semibold text-success dark:text-emerald-400">Semua selaras</span>
                @endif
            </div>
            @if (!empty($rekap['perKelas']))
                <span class="hidden w-px h-4 sm:inline-block bg-hairline dark:bg-gray-600"></span>
                <div class="flex flex-wrap items-center gap-1.5">
                    <span class="px-1.5 py-0.5 rounded bg-surface-card dark:bg-gray-700/60 font-semibold text-[10px] uppercase tracking-wider text-muted dark:text-gray-300">Per Kelas</span>
                    @foreach ($rekap['perKelas'] as $kodeKelas => $rekapKelas)
                        @php $kelasAktif = $filterKelas !== '' && $filterKelas === (string) $kodeKelas; @endphp
                        <button type="button" wire:click="pilihKelas('{{ $kodeKelas }}')" wire:key="chip-kelas-{{ $kodeKelas }}"
                            title="{{ $labelKelasAplicares[$kodeKelas] ?? $kodeKelas }} — {{ $rekapKelas['ruang'] }} ruang, tersedia {{ $rekapKelas['tersedia'] }} dari {{ $rekapKelas['kapasitas'] }}"
                            class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full border transition {{ $kelasAktif ? 'bg-blue-600 border-blue-600 text-white' : 'border-blue-200 bg-canvas text-blue-700 hover:bg-blue-50 dark:border-blue-800 dark:bg-gray-800 dark:text-blue-300 dark:hover:bg-blue-900/20' }}">
                            <span class="font-mono font-bold">{{ $kodeKelas !== '' ? $kodeKelas : '-' }}</span>
                            <span class="{{ $kelasAktif ? 'text-white/80' : 'text-muted dark:text-gray-400' }}">{{ $rekapKelas['ruang'] }} · {{ $rekapKelas['tersedia'] }}/{{ $rekapKelas['kapasitas'] }}</span>
                        </button>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

    {{-- ══ GALAT API ══ --}}
    @if ($aplicaresError)
        <div class="px-5 py-4 border-l-4 border-red-500 bg-red-50 dark:bg-red-900/20 shrink-0">
            <div class="text-sm font-semibold text-red-700 dark:text-red-300">Gagal menarik data dari Aplicares</div>
            <div class="mt-1 text-xs text-red-700 break-words dark:text-red-400">{{ $aplicaresError }}</div>
            <div class="mt-2 text-xs text-red-700 dark:text-red-400">Cek koneksi ke API BPJS / kredensial, lalu klik <strong>Tarik Ulang dari BPJS</strong>.</div>
        </div>
    @endif

    {{-- ══ TABEL: kiri Aplicares BPJS (API) · kanan Master Kamar SIRUS + mapping (bisa diubah di sini) ══ --}}
    <div class="flex-1 min-h-0 overflow-auto">
        <div wire:loading.flex wire:target="{{ $targetMuat }}" class="flex-col items-center justify-center h-full gap-2 py-16 text-sm text-muted-soft">
            <x-loading size="md" />
            Memuat data dari Aplicares…
        </div>
        <table class="ds-table" wire:loading.remove wire:target="{{ $targetMuat }}">
            <thead class="sticky top-0 z-10">
                <tr class="text-left">
                    <th colspan="4">Aplicares BPJS</th>
                    <th colspan="5" class="border-l border-hairline dark:border-gray-700">Master Kamar SIRUS</th>
                    @if ($bolehUbah)
                        <th></th>
                    @endif
                </tr>
                <tr class="text-left">
                    <th>Ruang</th>
                    <th>Kelas BPJS</th>
                    <th class="ds-c">Kap.</th>
                    <th class="ds-c">Tersedia</th>
                    <th class="border-l border-hairline dark:border-gray-700">Bangsal / Kamar</th>
                    <th>Kelas RS</th>
                    <th class="ds-c" title="Jumlah bed kamar di master kamar">Kap. RS</th>
                    <th class="ds-c" title="Bed dikurangi pasien yang masih dirawat (status I)">Tersedia RS</th>
                    <th>Mapping Aplicares</th>
                    @if ($bolehUbah)
                        <th>Aksi</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $row)
                    @php
                        $aplicares = $row['aplicares'];
                        $kamar = $row['kamar'];
                        $status = $row['status'];
                    @endphp
                    <tr wire:key="pemetaan-aplicares-{{ $row['kunci'] }}" class="{{ $status !== '' ? $gayaStatus[$status]['baris'] : '' }}">
                        {{-- ── Sisi Aplicares ── --}}
                        @if ($aplicares)
                            <td>
                                <div class="font-semibold text-ink dark:text-white">{{ $aplicares['namaRuang'] !== '' ? $aplicares['namaRuang'] : '-' }}</div>
                                <div class="mt-0.5 text-xs font-mono text-muted dark:text-gray-400">{{ $aplicares['kodeRuang'] !== '' ? $aplicares['kodeRuang'] : '-' }}</div>
                            </td>
                            <td>
                                <span class="px-2 py-0.5 rounded-full text-xs font-mono bg-blue-50 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300 whitespace-nowrap">
                                    {{ $aplicares['kodeKelas'] !== '' ? $aplicares['kodeKelas'] : '-' }}{{ isset($labelKelasAplicares[$aplicares['kodeKelas']]) ? ' — ' . $labelKelasAplicares[$aplicares['kodeKelas']] : '' }}
                                </span>
                            </td>
                            @php
                                $kapasitasBeda = $kamar && $aplicares['kapasitas'] !== $kamar['jumlahBed'];
                                $tersediaBeda = $kamar && $aplicares['tersedia'] !== $kamar['tersediaRs'];
                            @endphp
                            <td class="ds-c font-mono font-semibold">
                                <span @class(['px-1.5 py-0.5 rounded', 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' => $kapasitasBeda])
                                    @if ($kapasitasBeda) title="Di BPJS {{ $aplicares['kapasitas'] }}, di RS {{ $kamar['jumlahBed'] }} bed" @endif>{{ $aplicares['kapasitas'] }}</span>
                            </td>
                            <td class="ds-c font-mono font-semibold">
                                <span @class(['px-1.5 py-0.5 rounded', 'text-success dark:text-emerald-400' => !$tersediaBeda, 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' => $tersediaBeda])
                                    @if ($tersediaBeda) title="Di BPJS {{ $aplicares['tersedia'] }}, di RS {{ $kamar['tersediaRs'] }} tersedia" @endif>{{ $aplicares['tersedia'] }}</span>
                            </td>
                        @else
                            <td colspan="4">
                                <span class="inline-flex items-center gap-1.5 text-sm font-semibold text-red-700 dark:text-red-400">
                                    <span class="inline-block w-2 h-2 bg-red-500 rounded-full"></span>
                                    Belum terdaftar di Aplicares
                                </span>
                            </td>
                        @endif

                        {{-- ── Sisi Master Kamar SIRUS ── --}}
                        @if ($kamar)
                            <td class="border-l border-hairline dark:border-gray-700">
                                <div class="text-xs text-muted dark:text-gray-400">{{ $kamar['namaBangsal'] !== '' ? $kamar['namaBangsal'] : '-' }}</div>
                                <div class="font-semibold text-ink dark:text-white">
                                    {{ $kamar['namaKamar'] }}
                                    <span class="ml-1 text-xs font-normal font-mono text-muted dark:text-gray-400">{{ $kamar['roomId'] }}</span>
                                    @unless ($kamar['aktif'])
                                        <x-badge variant="gray">Non Aktif</x-badge>
                                    @endunless
                                </div>
                                @if (!$kamar['aktif'] && $aplicares)
                                    <div class="mt-0.5 text-[11px] italic text-muted dark:text-gray-400">Non aktif di RS — hapus dari BPJS</div>
                                @endif
                            </td>
                            <td class="text-sm">{{ $kamar['kelasRs'] !== '' ? $kamar['kelasRs'] : '-' }}</td>
                            <td class="ds-c font-mono font-semibold">
                                <span @class(['px-1.5 py-0.5 rounded', 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' => $aplicares && $aplicares['kapasitas'] !== $kamar['jumlahBed']])>{{ $kamar['jumlahBed'] }}</span>
                            </td>
                            <td class="ds-c font-mono font-semibold">
                                <span @class(['px-1.5 py-0.5 rounded', 'text-success dark:text-emerald-400' => !($aplicares && $aplicares['tersedia'] !== $kamar['tersediaRs']), 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' => $aplicares && $aplicares['tersedia'] !== $kamar['tersediaRs']])>{{ $kamar['tersediaRs'] }}</span>
                            </td>
                            <td>
                                @if ($bolehUbah)
                                    <div class="w-44">
                                        <x-select-input wire:key="mapping-{{ $row['kunci'] }}-{{ $kamar['kodeKelasMapping'] }}"
                                            wire:change="simpanKodeAplicares('{{ $kamar['roomId'] }}', $event.target.value)"
                                            :error="$status === 'bedaKelas'">
                                            <option value="" @selected($kamar['kodeKelasMapping'] === '')>— Belum dipilih —</option>
                                            @if ($kamar['kodeKelasMapping'] !== '' && !isset($labelKelasAplicares[$kamar['kodeKelasMapping']]))
                                                <option value="{{ $kamar['kodeKelasMapping'] }}" selected>{{ $kamar['kodeKelasMapping'] }} (tak dikenal)</option>
                                            @endif
                                            @foreach ($labelKelasAplicares as $kodeKelas => $namaKelas)
                                                <option value="{{ $kodeKelas }}" @selected($kamar['kodeKelasMapping'] === $kodeKelas)>{{ $kodeKelas }} — {{ $namaKelas }}</option>
                                            @endforeach
                                        </x-select-input>
                                    </div>
                                @else
                                    <span class="font-mono text-sm">{{ $kamar['kodeKelasMapping'] !== '' ? $kamar['kodeKelasMapping'] : '-' }}</span>
                                @endif
                                @if ($status === 'bedaKelas')
                                    <div class="mt-1 text-[11px] text-violet-700 dark:text-violet-400">
                                        {{ $kamar['kodeKelasMapping'] === '' ? 'Mapping kosong' : 'Beda dengan kelas di BPJS' }} ({{ $aplicares['kodeKelas'] }})
                                    </div>
                                @endif
                            </td>
                        @else
                            <td colspan="5" class="border-l border-hairline dark:border-gray-700">
                                <span class="text-sm italic text-muted dark:text-gray-400">Kode ruang {{ $aplicares['kodeRuang'] }} tidak ada di master kamar RS — hapus dari BPJS</span>
                            </td>
                        @endif

                        {{-- ── Aksi ke Aplicares ── --}}
                        @if ($bolehUbah)
                            <td>
                                @if ($aplicares)
                                    {{-- Hapus selalu di kiri (lurus satu kolom), Samakan di kanannya bila ada selisih --}}
                                    <div class="flex items-center justify-start gap-1.5">
                                        <x-confirm-button variant="danger-soft"
                                            :action="'hapusKamarDariAplicares(\'' . $aplicares['kodeKelas'] . '\', \'' . $aplicares['kodeRuang'] . '\')'"
                                            title="Hapus dari Aplicares"
                                            :message="'Hapus ruangan ' . $aplicares['kodeRuang'] . ' (' . $aplicares['kodeKelas'] . ') dari Aplicares BPJS?'"
                                            confirmText="Ya, hapus" cancelText="Batal">
                                            <x-ikon nama="hapus" />
                                            Hapus
                                        </x-confirm-button>
                                        @if ($kamar && $status !== 'tanpaKamar' && ($aplicares['kapasitas'] !== $kamar['jumlahBed'] || $aplicares['tersedia'] !== $kamar['tersediaRs']))
                                            <x-confirm-button variant="secondary"
                                                :action="'samakanKapasitasAplicares(\'' . $aplicares['kodeKelas'] . '\', \'' . $aplicares['kodeRuang'] . '\')'"
                                                title="Samakan dengan RS"
                                                :message="'Kirim angka RS ke Aplicares untuk ruang ' . $aplicares['namaRuang'] . ' (' . $aplicares['kodeRuang'] . '): kapasitas ' . $aplicares['kapasitas'] . ' → ' . $kamar['jumlahBed'] . ', tersedia ' . $aplicares['tersedia'] . ' → ' . $kamar['tersediaRs'] . '?'"
                                                confirmText="Ya, samakan" cancelText="Batal">
                                                <x-ikon nama="muat-ulang" />
                                                Samakan
                                            </x-confirm-button>
                                        @endif
                                    </div>
                                @elseif ($kamar)
                                    @php $alasanTakBisa = $this->alasanTakBisaDaftar($kamar); @endphp
                                    @if ($alasanTakBisa === '')
                                        <x-confirm-button variant="primary"
                                            :action="'daftarkanKeAplicares(\'' . $kamar['roomId'] . '\')'"
                                            title="Daftarkan ke Aplicares BPJS"
                                            :message="'Daftarkan ' . $kamar['namaBangsal'] . ' - ' . $kamar['namaKamar'] . ' ke Aplicares BPJS sebagai ' . $kamar['kodeKelasMapping'] . ' (' . ($labelKelasAplicares[$kamar['kodeKelasMapping']] ?? '') . '), kode ruang ' . $kamar['roomId'] . ', kapasitas ' . $kamar['jumlahBed'] . ', tersedia ' . $kamar['tersediaRs'] . '?'"
                                            confirmText="Ya, daftarkan" cancelText="Batal">
                                            <x-ikon nama="kirim" />
                                            Daftarkan ke BPJS
                                        </x-confirm-button>
                                    @else
                                        <span class="text-xs italic text-muted dark:text-gray-400">{{ $alasanTakBisa }}</span>
                                    @endif
                                @endif
                            </td>
                        @endif
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $bolehUbah ? 10 : 9 }}" class="px-6 py-16 text-center text-muted dark:text-gray-400">
                            @if (!$sudahTarikAplicares)
                                Memuat data dari Aplicares…
                            @elseif ($aplicaresError !== '')
                                Data belum bisa ditampilkan.
                            @elseif (empty($this->barisPemetaan))
                                Belum ada ruangan di Aplicares maupun kamar aktif di master.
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
    @if ($sudahTarikAplicares && $aplicaresError === '')
        <div class="px-4 py-2 text-xs border-t bg-canvas border-hairline text-muted dark:bg-gray-900 dark:border-gray-700 dark:text-gray-400 shrink-0">
            Menampilkan {{ count($rows) }} dari {{ count($this->barisPemetaan) }} baris ·
            Mapping Aplicares tersimpan di master kamar begitu dipilih (belum dikirim ke BPJS).
        </div>
    @endif
</div>
