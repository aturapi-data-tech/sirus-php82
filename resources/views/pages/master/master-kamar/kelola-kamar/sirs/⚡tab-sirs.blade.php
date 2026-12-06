<?php
// TAB SIRS KEMENKES — status, Daftarkan Massal, data terdaftar, pemetaan dua arah.
// Bagian dari modal "Kelola Kamar": ../⚡kelola-kamar.blade.php = cangkang modal + bar tab;
// satu tab = satu komponen = satu file, state & aksinya sendiri.
// Root <div> ber-x-show="tab === '…'": `tab` milik x-data cangkang (scope Alpine diwarisi lewat DOM).
// Tabel pemetaan dua arah: App\Support\PemetaanKamar + partial pemetaan-kamar.blade.php (dipakai 3 tab).

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Computed;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\SIRS\SirsTrait;
use App\Support\PemetaanKamar;

new class extends Component {
    use SirsTrait;

    /* --- Daftarkan Massal --- */
    public array  $sirsBulkResults = [];
    public array  $sirsClassMap    = [];
    public array  $sirsRefList     = [];
    public bool   $loadingSirsRef  = false;
    public string $sirsRefError    = '';
    public bool   $sudahTarikSirsRef = false;

    /* --- Data Terdaftar SIRS (Section 3 tab SIRS) --- */
    public bool   $loadingSirs          = false;
    public string $sirsError            = '';
    public array  $sirsData             = [];
    public bool   $sudahTarikSirs       = false;

    public function mount(): void
    {
        $this->siapkanPetaKelas();
    }

    /** Tiap modal dibuka: hasil bulk lama dibuang, peta tipe TT SIRS dibaca ulang dari master. */
    #[On('registrasi.openKelolaAplicaresSirs')]
    public function siapkanPetaKelas(): void
    {
        $this->sirsBulkResults = [];
        $this->sirsClassMap = DB::table('rsmst_rooms')
            ->whereRaw('TRIM(sirs_id_tt) IS NOT NULL')   // Oracle: '' = NULL → "!= ''" tak pernah benar
            ->selectRaw('class_id, MIN(sirs_id_tt) as sirs_id_tt')
            ->groupBy('class_id')->pluck('sirs_id_tt', 'class_id')->toArray();
    }

    /** Rekap status SIRS — lokal aktif vs online, belum terdaftar (pakai sirs_id_t_tt) */
    #[Computed]
    public function rekapStatusSirs(): array
    {
        $totalLokal = (int) DB::table('rsmst_rooms')->where('active_status', '1')->count();

        // Kamar yang punya sirs_id_t_tt dianggap terdaftar (bukti sudah upload ke SIRS)
        $terdaftarLokal = (int) DB::table('rsmst_rooms')
            ->where('active_status', '1')
            ->whereRaw('TRIM(sirs_id_t_tt) IS NOT NULL')   // Oracle: '' = NULL
            ->count();

        $belumDaftar = max(0, $totalLokal - $terdaftarLokal);

        return [
            'totalLokal'     => $totalLokal,
            'terdaftarLokal' => $terdaftarLokal,
            'belumDaftar'    => $belumDaftar,
        ];
    }


    #[Computed]
    public function pemetaanSirs(): ?array
    {
        if (!$this->sudahTarikSirs || $this->sirsError !== '') {
            return null;
        }

        return PemetaanKamar::susun('sirs', collect($this->sirsData)->map(fn ($tempatTidurSirs) => [
            'kunci' => $idTempatTidur = (string) ($tempatTidurSirs['id_t_tt'] ?? ''),
            'kode' => $idTempatTidur . ' · ' . ($tempatTidurSirs['tt'] ?? ($tempatTidurSirs['id_tt'] ?? '-')),
            'nama' => (string) ($tempatTidurSirs['ruang'] ?? ''),
            'aktif' => true,
            'jumlah' => isset($tempatTidurSirs['jumlah']) ? (int) $tempatTidurSirs['jumlah'] : null,
        ])->all());
    }


    /**
     * Lepas kode yang tersimpan di master kamar tapi sudah tak ada di SIRS (status "putus") — supaya kamar
     * bisa didaftarkan ulang. Hanya menulis rsmst_rooms; tidak memanggil API.
     */
    #[Authorize('master.kamar.ubah')]
    public function kosongkanKodeKamar(string $roomId): void
    {
        if ($roomId === '') {
            return;
        }
        DB::table('rsmst_rooms')->where('room_id', $roomId)->update(['sirs_id_t_tt' => null]);
        $this->dispatch('toast', type: 'success', message: "Kode SIRS kamar {$roomId} dikosongkan — kamar siap didaftarkan ulang.");
        unset($this->pemetaanSirs, $this->rekapStatusSirs);
    }

    public function muatReferensiTempatTidurSirs(): void
    {
        $this->loadingSirsRef = true;
        $this->sirsRefList    = [];
        $this->sirsRefError   = '';

        try {
            $respons  = $this->sirsRefTempaTidur()->getOriginalContent();
            $list = $respons['tempat_tidur'] ?? ($respons['response'] ?? ($respons['data'] ?? []));
            $this->sirsRefList = is_array($list) ? array_values($list) : [];

            $jumlah = count($this->sirsRefList);
            if ($jumlah === 0) {
                $this->dispatch('toast', type: 'info', message: 'Berhasil menarik, tapi referensi tempat tidur dari SIRS Kemenkes kosong.');
            } else {
                $this->dispatch('toast', type: 'success', message: "Berhasil menarik {$jumlah} referensi tipe TT dari SIRS.");
            }
        } catch (\Throwable $error) {
            $this->sirsRefError = $error->getMessage();
            $this->dispatch('toast', type: 'error', message: 'Gagal menarik referensi SIRS: ' . $error->getMessage());
        }

        $this->sudahTarikSirsRef = true;
        $this->loadingSirsRef    = false;
    }

    /* ═══════════════════════════════════════════════════════════════════
       DATA TERDAFTAR SIRS (Section 3, tab SIRS)
       Dipindah dari ⚡sirs-actions.blade.php saat refactor unified.
       ═══════════════════════════════════════════════════════════════════ */
    public function muatDaftarTempatTidurTerdaftarSirs(): void
    {
        $this->loadingSirs = true;
        $this->sirsError   = '';

        try {
            $respons  = $this->sirsGetTempaTidur()->getOriginalContent();
            $list = $respons['fasyankes'] ?? ($respons['response'] ?? ($respons['data'] ?? []));
            $this->sirsData = is_array($list) ? array_values($list) : [];

            $jumlah = count($this->sirsData);
            if ($jumlah === 0) {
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

    #[Authorize('master.kamar.ubah')]
    public function hapusTempatTidurDariSirs(string $idTTt): void
    {
        try {
            $respons    = $this->sirsHapusTempaTidur($idTTt)->getOriginalContent();
            $first  = $respons['fasyankes'][0] ?? [];
            $status = (string) ($first['status'] ?? '500');
            $pesan    = $first['message'] ?? '-';

            // "tidak ditemukan" = sudah hilang di SIRS → tujuan tercapai, treat as success
            $sudahHilang = str_contains($pesan, 'tidak ditemukan');

            if ($status === '200' || $sudahHilang) {
                DB::table('rsmst_rooms')
                    ->where('sirs_id_t_tt', $idTTt)
                    ->update(['sirs_id_t_tt' => null]);

                $toastMsg = $sudahHilang
                    ? "Data TT {$idTTt} sudah tidak ada di SIRS — referensi lokal dibersihkan."
                    : ($pesan ?: "Data TT {$idTTt} berhasil dihapus dari SIRS.");
                $this->dispatch('toast', type: $sudahHilang ? 'info' : 'success', message: $toastMsg);
                $this->muatDaftarTempatTidurTerdaftarSirs();
            } else {
                $this->dispatch('toast', type: 'error', message: "Gagal hapus SIRS: {$pesan}");
            }
        } catch (\Throwable $error) {
            $this->dispatch('toast', type: 'error', message: 'Error SIRS: ' . $error->getMessage());
        }
    }

    /** Hapus SEMUA tempat tidur dari SIRS Kemenkes — loop toleran; clear sirs_id_t_tt lokal per sukses */
    #[Authorize('master.kamar.ubah')]
    public function hapusSemuaDariSirs(): void
    {
        if (empty($this->sirsData)) {
            $this->dispatch('toast', type: 'warning', message: 'Tidak ada data untuk dihapus.');
            return;
        }

        $ok = 0; $stale = 0; $fail = 0; $skip = 0; $gagalList = [];
        foreach ($this->sirsData as $tempatTidurSirs) {
            $idTTt = (string) ($tempatTidurSirs['id_t_tt'] ?? '');
            if ($idTTt === '') { $skip++; continue; }

            try {
                $respons    = $this->sirsHapusTempaTidur($idTTt)->getOriginalContent();
                $first  = $respons['fasyankes'][0] ?? [];
                $status = (string) ($first['status'] ?? '500');
                $pesan    = (string) ($first['message'] ?? '');

                // "tidak ditemukan" = sudah hilang di SIRS → tujuan tercapai
                $sudahHilang = str_contains($pesan, 'tidak ditemukan');

                if ($status === '200' || $sudahHilang) {
                    DB::table('rsmst_rooms')
                        ->where('sirs_id_t_tt', $idTTt)
                        ->update(['sirs_id_t_tt' => null]);
                    $sudahHilang ? $stale++ : $ok++;
                } else {
                    $fail++; $gagalList[] = $idTTt;
                }
            } catch (\Throwable $error) {
                $fail++; $gagalList[] = $idTTt;
            }
        }

        $total = $ok + $stale + $fail + $skip;
        $parts = ["{$ok} berhasil"];
        if ($stale) { $parts[] = "{$stale} sudah hilang (dibersihkan lokal)"; }
        $parts[] = "{$fail} gagal";
        if ($skip)  { $parts[] = "{$skip} dilewati (tanpa id_t_tt)"; }
        $pesan = 'Hapus massal SIRS selesai: ' . implode(', ', $parts) . " (dari {$total} TT).";
        if ($gagalList) {
            $pesan .= ' Gagal: ' . implode(', ', array_slice($gagalList, 0, 5)) . (count($gagalList) > 5 ? '…' : '');
        }
        $sukses = $ok + $stale;
        $this->dispatch('toast', type: $fail === 0 ? 'success' : ($sukses === 0 ? 'error' : 'warning'), message: $pesan);
        $this->muatDaftarTempatTidurTerdaftarSirs();
    }

    private function ambilKamarAktifUntukSinkronBulk(string $select): \Illuminate\Support\Collection
    {
        return DB::table('rsmst_rooms as r')
            ->leftJoin('rsmst_class as c', 'r.class_id', '=', 'c.class_id')
            ->leftJoin('rsmst_bangsals as b', 'r.bangsal_id', '=', 'b.bangsal_id')
            ->selectRaw("r.room_id, r.room_name, r.class_id, c.class_desc, b.bangsal_name,
                         (SELECT COUNT(*) FROM rsmst_beds bd WHERE bd.room_id = r.room_id) AS jumlah_bed, {$select}")
            ->where('r.active_status', '1')
            ->orderBy('b.bangsal_name')
            ->orderBy('r.room_name')
            ->get();
    }

    #[Authorize('master.kamar.ubah')]
    public function sinkronBulkKamarKeSirs(): void
    {
        $rooms = $this->ambilKamarAktifUntukSinkronBulk('r.sirs_id_tt, r.sirs_id_t_tt');

        $sirsCache = [];
        try {
            $responsSirs       = $this->sirsGetTempaTidur()->getOriginalContent();
            $sirsCache = $responsSirs['fasyankes'] ?? [];
        } catch (\Throwable) {}

        $results = [];

        foreach ($rooms as $room) {
            $namaRuang = trim(($room->bangsal_name ?? '') . ' - ' . ($room->room_name ?? '') . ' - ' . ($room->class_desc ?? ''));
            $bedCount  = (int) ($room->jumlah_bed ?? 0);
            $sirsIdTt  = $room->sirs_id_tt ?: ($this->sirsClassMap[$room->class_id] ?? null);
            $row       = ['room_id' => $room->room_id, 'namaRuang' => $namaRuang, 'ok' => null, 'msg' => 'id_tt SIRS belum diisi'];

            if ($sirsIdTt) {
                if (!$room->sirs_id_tt) {
                    DB::table('rsmst_rooms')->where('room_id', $room->room_id)->update(['sirs_id_tt' => $sirsIdTt]);
                }
                $payload = [
                    'ruang'               => $namaRuang,
                    'jumlah_ruang'        => 1,
                    'jumlah'              => $bedCount,
                    'terpakai'            => 0,
                    'terpakai_suspek'     => 0,
                    'terpakai_konfirmasi' => 0,
                    'antrian'             => 0,
                    'prepare'             => 0,
                    'prepare_plan'        => 0,
                    'covid'               => 0,
                ];
                try {
                    $localIdTTt = $room->sirs_id_t_tt;

                    // 1) Coba update dulu kalau punya id_t_tt lokal
                    if ($localIdTTt) {
                        $respons    = $this->sirsUpdateTempaTidur(array_merge($payload, ['id_t_tt' => $localIdTTt]))->getOriginalContent();
                        $first  = $respons['fasyankes'][0] ?? [];
                        $status = (string) ($first['status'] ?? '500');
                        $pesan    = $first['message'] ?? 'Gagal';

                        if ($status === '200') {
                            $row['ok']  = true;
                            $row['msg'] = 'Diperbarui';
                        } elseif (str_contains($pesan, 'tidak ditemukan')) {
                            // Stale → null-kan lokal & fallback ke insert
                            DB::table('rsmst_rooms')->where('room_id', $room->room_id)->update(['sirs_id_t_tt' => null]);
                            $localIdTTt = null;
                        } else {
                            $row['ok']  = false;
                            $row['msg'] = $pesan;
                        }
                    }

                    // 2) Insert baru — juga jalan sebagai fallback kalau update balas "tidak ditemukan"
                    if (!$localIdTTt && $row['ok'] === null) {
                        $respons    = $this->sirsKirimTempaTidur(array_merge($payload, ['id_tt' => $sirsIdTt]))->getOriginalContent();
                        $first  = $respons['fasyankes'][0] ?? [];
                        $status = (string) ($first['status'] ?? '500');
                        $pesan    = $first['message'] ?? '-';

                        if ($status === '200' && !str_contains($pesan, 'sudah ada')) {
                            $idTTt = (string) ($first['id_t_tt'] ?? '');
                            DB::table('rsmst_rooms')->where('room_id', $room->room_id)->update(['sirs_id_t_tt' => $idTTt ?: null]);
                            $row['ok']  = true;
                            $row['msg'] = 'Berhasil didaftarkan';
                        } elseif ($status === '200' && str_contains($pesan, 'sudah ada')) {
                            $match = collect($sirsCache)->first(fn($tempatTidurSirs) =>
                                (string) ($tempatTidurSirs['id_tt'] ?? '') === (string) $sirsIdTt &&
                                ($tempatTidurSirs['id_t_tt'] ?? null) !== null
                            );
                            if ($match) {
                                $idTTt  = (string) $match['id_t_tt'];
                                $responsUpdate   = $this->sirsUpdateTempaTidur(array_merge($payload, ['id_t_tt' => $idTTt]))->getOriginalContent();
                                $firstUpdate = $responsUpdate['fasyankes'][0] ?? [];
                                $statusUpdate  = (string) ($firstUpdate['status'] ?? '500');
                                if ($statusUpdate === '200') {
                                    DB::table('rsmst_rooms')->where('room_id', $room->room_id)->update(['sirs_id_t_tt' => $idTTt]);
                                    $row['ok']  = true;
                                    $row['msg'] = 'Sudah ada, berhasil diperbarui';
                                } else {
                                    $row['ok']  = false;
                                    $row['msg'] = 'Gagal update: ' . ($firstUpdate['message'] ?? '-');
                                }
                            } else {
                                $row['ok']  = null;
                                $row['msg'] = 'Sudah ada di SIRS, id_t_tt tidak ditemukan';
                            }
                        } else {
                            $row['ok']  = false;
                            $row['msg'] = $pesan;
                        }
                    }
                } catch (\Throwable $error) {
                    $row['ok']  = false;
                    $row['msg'] = $error->getMessage();
                }
            }

            $results[] = $row;
        }

        $this->sirsBulkResults = $results;
    }
};
?>

<div x-data="{ showBulk: false }" x-show="tab === 'sirs'" class="flex flex-col flex-1 overflow-hidden">

    {{-- SECTION 1 — Status SIRS --}}
    @php $statSirs = $this->rekapStatusSirs; @endphp
    <div class="px-5 py-3 border-b border-hairline-soft dark:border-gray-800 bg-surface-soft/50 dark:bg-gray-800/30 shrink-0">
        <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
            {{-- Kamar Aktif (RS) --}}
            <div class="flex items-center gap-2.5 px-3 py-2 rounded-lg bg-canvas dark:bg-gray-800 border border-hairline dark:border-gray-700"
                 title="Jumlah kamar aktif di master lokal RS (rsmst_rooms.active_status = '1')">
                <svg class="w-5 h-5 text-muted dark:text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6a2 2 0 012-2h12a2 2 0 012 2v4a2 2 0 00-2 2H6a2 2 0 00-2-2V6zM14 14a2 2 0 012-2h2a2 2 0 012 2v4a2 2 0 01-2 2h-2a2 2 0 01-2-2v-4zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2z"/>
                </svg>
                <div>
                    <div class="text-[10px] uppercase tracking-wider text-muted dark:text-gray-400 font-semibold">Kamar Aktif (RS)</div>
                    <div class="text-lg font-bold text-body dark:text-gray-200 leading-tight">{{ $statSirs['totalLokal'] }}</div>
                </div>
            </div>
            {{-- Terdaftar SIRS --}}
            <div class="flex items-center gap-2.5 px-3 py-2 rounded-lg bg-green-50 dark:bg-green-900/20 border border-green-200 dark:border-green-800"
                 title="Kamar yang sudah terdaftar di SIRS Kemenkes (punya sirs_id_t_tt di master lokal)">
                <svg class="w-5 h-5 text-green-600 dark:text-green-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/>
                </svg>
                <div>
                    <div class="text-[10px] uppercase tracking-wider text-green-600 dark:text-green-400 font-semibold">Terdaftar SIRS</div>
                    <div class="text-lg font-bold text-green-700 dark:text-green-300 leading-tight">{{ $statSirs['terdaftarLokal'] }}</div>
                </div>
            </div>
            {{-- Belum di SIRS --}}
            <div class="flex items-center gap-2.5 px-3 py-2 rounded-lg {{ $statSirs['belumDaftar'] > 0 ? 'bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800' : 'bg-emerald-50 dark:bg-emerald-900/20 border border-emerald-200 dark:border-emerald-800' }}"
                 title="Kamar aktif di RS yang belum punya mapping SIRS (perlu dikirim ke SIRS Kemenkes)">
                <svg class="w-5 h-5 {{ $statSirs['belumDaftar'] > 0 ? 'text-red-500 dark:text-red-400' : 'text-emerald-500 dark:text-emerald-400' }}" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
                </svg>
                <div>
                    <div class="text-[10px] uppercase tracking-wider {{ $statSirs['belumDaftar'] > 0 ? 'text-red-600 dark:text-red-400' : 'text-emerald-600 dark:text-emerald-400' }} font-semibold">Belum di SIRS</div>
                    <div class="text-lg font-bold {{ $statSirs['belumDaftar'] > 0 ? 'text-red-700 dark:text-red-300' : 'text-emerald-700 dark:text-emerald-300' }} leading-tight">{{ $statSirs['belumDaftar'] }}</div>
                </div>
            </div>
        </div>
    </div>

    {{-- PEMETAAN dua arah SIRUS ⇄ SIRS (muncul setelah data online ditarik) --}}
    @php $peta = $this->pemetaanSirs; @endphp
    @if ($peta !== null)
        @php $perluPeta = array_sum($peta['rekap']) - $peta['rekap']['cocok']; @endphp
        <div x-data="{ buka: false }" class="border-b border-hairline-soft dark:border-gray-800 shrink-0">
            <button type="button" @click="buka = !buka"
                class="w-full px-5 py-3 flex items-center justify-between hover:bg-surface-soft dark:hover:bg-gray-800/40 transition">
                <div class="flex items-center gap-2">
                    <x-ikon nama="cari" class="text-blue-600 dark:text-blue-400" />
                    <span class="text-sm font-semibold text-body dark:text-gray-200">Pemetaan Kamar SIRUS ⇄ SIRS</span>
                    @if ($perluPeta > 0)
                        <x-badge variant="warning">{{ $perluPeta }} perlu ditindaklanjuti</x-badge>
                    @else
                        <x-badge variant="success">semua selaras</x-badge>
                    @endif
                </div>
                <svg :class="buka ? 'rotate-180' : ''" class="w-4 h-4 text-muted-soft transition-transform" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
                </svg>
            </button>
            <div x-show="buka" x-transition.opacity x-cloak class="border-t border-hairline-soft dark:border-gray-800 max-h-[55vh] overflow-auto">
                @include('pages.master.master-kamar.kelola-kamar.pemetaan-kamar', ['peta' => $peta, 'namaSana' => 'SIRS', 'labelKode' => 'id_t_tt · Tipe TT', 'labelJumlah' => 'Jumlah TT', 'sumber' => 'sirs'])
            </div>
        </div>
    @endif

    {{-- SECTION 2 — Daftarkan Massal SIRS (muncul setelah user tarik Data Terdaftar) --}}
    @if ($sudahTarikSirs)
    <div class="border-b border-hairline-soft dark:border-gray-800 shrink-0">
        <button type="button" @click="showBulk = !showBulk"
            class="w-full px-5 py-3 flex items-center justify-between hover:bg-surface-soft dark:hover:bg-gray-800/40 transition">
            <div class="flex items-center gap-2">
                <svg class="w-4 h-4 text-emerald-600 dark:text-emerald-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                </svg>
                <span class="text-sm font-semibold text-body dark:text-gray-200">Daftarkan Massal ke SIRS</span>
                @if (!empty($sirsBulkResults))
                    @php
                        $srsOk2   = collect($sirsBulkResults)->where('ok', true)->count();
                        $srsFail2 = collect($sirsBulkResults)->where('ok', false)->count();
                    @endphp
                    <span class="text-[11px] text-emerald-600 dark:text-emerald-400 font-mono font-semibold">{{ $srsOk2 }} ok</span>
                    @if ($srsFail2)<span class="text-[11px] text-red-600 dark:text-red-400 font-mono font-semibold">{{ $srsFail2 }} gagal</span>@endif
                @else
                    <span class="text-[11px] text-muted-soft dark:text-gray-500">(klik untuk expand — mapping tipe TT + tombol daftarkan)</span>
                @endif
            </div>
            <svg :class="showBulk ? 'rotate-180' : ''" class="w-4 h-4 text-muted-soft transition-transform" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
            </svg>
        </button>

        <div x-show="showBulk" x-transition.opacity x-cloak class="border-t border-hairline-soft dark:border-gray-800 max-h-[55vh] overflow-auto">
            {{-- Panduan 3-step --}}
            <div class="px-5 py-3 border-b border-blue-200 dark:border-blue-700 bg-blue-50 dark:bg-blue-900/20">
                <div class="flex items-start gap-0 flex-wrap">
                    <div class="flex items-center gap-2 pr-4">
                        <div class="flex items-center justify-center w-6 h-6 rounded-full bg-blue-600 text-white text-[11px] font-bold shrink-0">1</div>
                        <div class="text-[11px] text-muted dark:text-gray-400"><strong class="text-body dark:text-gray-200">Tarik referensi</strong> tipe TT dari Kemenkes</div>
                    </div>
                    <div class="flex items-center gap-2 pr-4">
                        <div class="flex items-center justify-center w-6 h-6 rounded-full bg-blue-600 text-white text-[11px] font-bold shrink-0">2</div>
                        <div class="text-[11px] text-muted dark:text-gray-400"><strong class="text-body dark:text-gray-200">Mapping</strong> tiap kelas RS ke tipe TT SIRS</div>
                    </div>
                    <div class="flex items-center gap-2">
                        <div class="flex items-center justify-center w-6 h-6 rounded-full bg-blue-600 text-white text-[11px] font-bold shrink-0">3</div>
                        <div class="text-[11px] text-muted dark:text-gray-400"><strong class="text-body dark:text-gray-200">Klik Daftarkan</strong> — proses semua kamar aktif</div>
                    </div>
                </div>
            </div>

            {{-- Mapping Kelas → Tipe TT SIRS --}}
            <div class="px-5 py-3 border-b border-hairline-soft dark:border-gray-800 bg-green-50/60 dark:bg-green-900/10">
                <div class="flex items-center justify-between gap-3 mb-2">
                    <span class="text-xs font-semibold text-green-700 dark:text-green-300">
                        Mapping Kelas RS &rarr; Kode Tipe TT SIRS
                        <span class="font-normal text-green-500 dark:text-green-400 ml-1">(untuk kamar yang belum punya id_tt)</span>
                    </span>
                    <x-secondary-button wire:click="muatReferensiTempatTidurSirs" wire:loading.attr="disabled"
                        wire:target="muatReferensiTempatTidurSirs" class="!py-1 !px-2.5 !text-xs shrink-0">
                        <x-loading size="xs" wire:loading wire:target="muatReferensiTempatTidurSirs" class="mr-1" />
                        <x-ikon nama="muat-ulang" ukuran="w-3 h-3" class="mr-1" wire:loading.remove wire:target="muatReferensiTempatTidurSirs" />
                        <span wire:loading.remove wire:target="muatReferensiTempatTidurSirs">Tarik Data SIRS</span>
                        <span wire:loading wire:target="muatReferensiTempatTidurSirs">Menarik&hellip;</span>
                    </x-secondary-button>
                </div>

                {{-- Feedback error / empty --}}
                @if ($sirsRefError)
                    <div class="mb-2 px-3 py-2 rounded border-l-4 border-red-500 bg-red-50 dark:bg-red-900/20">
                        <div class="flex items-start gap-2">
                            <svg class="w-4 h-4 text-red-500 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                            <div class="flex-1 min-w-0">
                                <div class="text-xs font-semibold text-red-700 dark:text-red-300">Gagal tarik referensi SIRS</div>
                                <div class="text-[11px] text-red-600 dark:text-red-400 break-words mt-0.5">{{ $sirsRefError }}</div>
                                <div class="text-[10px] text-red-500/80 mt-0.5">Cek koneksi API SIRS Kemenkes atau kredensial, lalu klik Tarik Data lagi.</div>
                            </div>
                        </div>
                    </div>
                @elseif ($sudahTarikSirsRef && empty($sirsRefList))
                    <div class="mb-2 px-3 py-2 rounded border-l-4 border-amber-400 bg-amber-50 dark:bg-amber-900/20">
                        <div class="flex items-start gap-2">
                            <svg class="w-4 h-4 text-amber-500 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                            <div class="text-[11px] text-amber-700 dark:text-amber-400">
                                <span class="font-semibold">Referensi kosong.</span> Berhasil terhubung ke SIRS tapi tidak ada data tipe tempat tidur yang dikembalikan.
                            </div>
                        </div>
                    </div>
                @endif

                <div class="grid grid-cols-5 gap-3">
                    @foreach (DB::table('rsmst_class')->select('class_id', 'class_desc')->orderBy('class_id')->get() as $kelas)
                        <div>
                            <x-input-label :value="$kelas->class_desc" class="truncate" :title="$kelas->class_desc" />
                            <x-select-input wire:model.live="sirsClassMap.{{ $kelas->class_id }}" class="mt-1 w-full">
                                <option value="">—</option>
                                @foreach ($sirsRefList as $referensi)
                                    <option value="{{ $referensi['kode_tt'] ?? '' }}">{{ $referensi['kode_tt'] ?? '' }} – {{ $referensi['nama_tt'] ?? '' }}</option>
                                @endforeach
                                @if (empty($sirsRefList) && !empty($sirsClassMap[$kelas->class_id]))
                                    <option value="{{ $sirsClassMap[$kelas->class_id] }}" selected>{{ $sirsClassMap[$kelas->class_id] }}</option>
                                @endif
                            </x-select-input>
                        </div>
                    @endforeach
                </div>
            </div>

            {{-- Toolbar SIRS + tombol Daftarkan --}}
            <div class="px-5 py-3 border-b border-hairline-soft dark:border-gray-800 flex items-center justify-between gap-4 bg-surface-soft dark:bg-gray-800/60">
                @if (!empty($sirsBulkResults))
                    @php
                        $srsOk   = collect($sirsBulkResults)->where('ok', true)->count();
                        $srsFail = collect($sirsBulkResults)->where('ok', false)->count();
                        $srsSkip = collect($sirsBulkResults)->where('ok', null)->count();
                    @endphp
                    <div class="flex items-center gap-3 text-xs">
                        <span class="text-emerald-600 dark:text-emerald-400 font-mono font-semibold">{{ $srsOk }} ok</span>
                        @if ($srsFail)<span class="text-red-600 dark:text-red-400 font-mono font-semibold">{{ $srsFail }} gagal</span>@endif
                        @if ($srsSkip)<span class="text-muted-soft dark:text-gray-500 font-mono">{{ $srsSkip }} dilewati</span>@endif
                        <span class="text-gray-300 dark:text-gray-600">&middot;</span>
                        <span class="text-muted-soft dark:text-gray-500">{{ count($sirsBulkResults) }} kamar</span>
                    </div>
                @else
                    <span class="text-xs text-muted-soft dark:text-gray-500 italic">Belum diproses</span>
                @endif
                @can('master.kamar.ubah')
                <x-primary-button wire:click="sinkronBulkKamarKeSirs" wire:loading.attr="disabled" wire:target="sinkronBulkKamarKeSirs" class="shrink-0 gap-2">
                    <x-loading size="xs" wire:loading wire:target="sinkronBulkKamarKeSirs" />
                    <x-ikon nama="setujui" wire:loading.remove wire:target="sinkronBulkKamarKeSirs" />
                    <span wire:loading.remove wire:target="sinkronBulkKamarKeSirs">Daftarkan ke SIRS</span>
                    <span wire:loading wire:target="sinkronBulkKamarKeSirs">Memproses&hellip;</span>
                </x-primary-button>
                @endcan
            </div>

            {{-- Loading proses bulk --}}
            <div wire:loading wire:target="sinkronBulkKamarKeSirs" class="flex flex-col items-center justify-center py-10 text-sm text-muted-soft">
                <x-loading size="md" class="block mb-2" />
                Mendaftarkan semua kamar ke SIRS Kemenkes&hellip;
            </div>

            {{-- Hasil bulk --}}
            <div wire:loading.remove wire:target="sinkronBulkKamarKeSirs">
                @if (!empty($sirsBulkResults))
                    @include('pages.master.master-kamar.kelola-kamar.bulk-results', ['rows' => $sirsBulkResults])
                @endif
            </div>
        </div>
    </div>

    @endif

    {{-- SECTION 3 — Data Terdaftar SIRS Online --}}
    <div class="flex-1 overflow-hidden flex flex-col">
        @unless ($sudahTarikSirs)
            <div class="px-5 py-3 bg-green-50/60 dark:bg-green-900/10 border-b border-green-100 dark:border-green-900/40 shrink-0">
                <div class="flex items-start gap-2 text-[11px] text-green-700 dark:text-green-300">
                    <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    <span>Klik <strong>Ambil Data SIRS</strong> di bawah untuk tarik daftar tempat tidur yang sudah terdaftar di Kemenkes. Setelah ditarik, opsi <strong>Daftarkan Massal</strong> akan muncul di atas untuk tambah kamar yang belum terdaftar.</span>
                </div>
            </div>
        @endunless
        {{-- Toolbar: Ambil Data SIRS + Hapus Semua --}}
        <div class="flex items-center justify-between px-5 py-3 border-b border-hairline-soft dark:border-gray-800 shrink-0">
            <span class="text-sm font-semibold text-body dark:text-gray-200">Data Tempat Tidur Terdaftar di SIRS Kemenkes</span>
            <div class="flex items-center gap-2">
                @if (!empty($sirsData) && auth()->user()->can('master.kamar.ubah'))
                    <x-confirm-button variant="danger"
                        action="hapusSemuaDariSirs()"
                        title="Hapus Semua dari SIRS"
                        :message="'Yakin hapus SEMUA ' . count($sirsData) . ' tempat tidur dari SIRS Kemenkes? Aksi ini TIDAK BISA DIBATALKAN — semua id_t_tt akan dihapus dari sisi Kemenkes dan di-null-kan di rsmst_rooms lokal; perlu didaftarkan ulang untuk pelaporan.'"
                        confirmText="Ya, hapus semua" cancelText="Batal"
                        class="text-xs">
                        <x-ikon nama="hapus" ukuran="w-3 h-3" class="mr-1" />
                        Hapus Semua ({{ count($sirsData) }})
                    </x-confirm-button>
                @endif
                <x-secondary-button wire:click="muatDaftarTempatTidurTerdaftarSirs" wire:loading.attr="disabled" wire:target="muatDaftarTempatTidurTerdaftarSirs,hapusTempatTidurDariSirs,hapusSemuaDariSirs">
                    <x-loading size="xs" wire:loading wire:target="muatDaftarTempatTidurTerdaftarSirs,hapusTempatTidurDariSirs,hapusSemuaDariSirs" class="mr-1" />
                    <x-ikon nama="muat-ulang" ukuran="w-3 h-3" class="mr-1" wire:loading.remove wire:target="muatDaftarTempatTidurTerdaftarSirs,hapusTempatTidurDariSirs,hapusSemuaDariSirs" />
                    <span wire:loading.remove wire:target="muatDaftarTempatTidurTerdaftarSirs,hapusTempatTidurDariSirs,hapusSemuaDariSirs">
                        {{ empty($sirsData) ? 'Ambil Data SIRS' : 'Perbarui Data' }}
                    </span>
                    <span wire:loading wire:target="muatDaftarTempatTidurTerdaftarSirs">Mengambil data…</span>
                    <span wire:loading wire:target="hapusSemuaDariSirs">Menghapus semua…</span>
                </x-secondary-button>
            </div>
        </div>

        @if ($sirsError)
            <div class="px-5 py-4 bg-red-50 dark:bg-red-900/20 shrink-0 border-l-4 border-red-500">
                <div class="flex items-start gap-3">
                    <svg class="w-5 h-5 text-red-500 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                    <div class="flex-1 min-w-0">
                        <div class="text-sm font-semibold text-red-700 dark:text-red-300">Gagal menarik data dari SIRS Kemenkes</div>
                        <div class="mt-1 text-xs text-red-600 dark:text-red-400 break-words">{{ $sirsError }}</div>
                        <div class="mt-2 text-xs text-red-500/80 dark:text-red-400/80">Cek koneksi ke API SIRS, kredensial, atau coba klik <strong>Ambil Data SIRS</strong> lagi.</div>
                    </div>
                </div>
            </div>
        @else
            {{-- Loading --}}
            <div wire:loading wire:target="muatDaftarTempatTidurTerdaftarSirs,hapusTempatTidurDariSirs" class="flex-1 flex flex-col items-center justify-center text-sm text-muted-soft">
                <x-loading size="md" class="block mb-2" />
                Memuat data dari SIRS Kemenkes…
            </div>

            {{-- Rekap Total --}}
            @if (!empty($sirsData))
                @php
                    $sirsTotalRuang    = collect($sirsData)->sum('jumlah_ruang');
                    $sirsTotalJumlah   = collect($sirsData)->sum('jumlah');
                    $sirsTotalKosong   = collect($sirsData)->sum('kosong');
                    $sirsTotalTerpakai = collect($sirsData)->sum('terpakai');
                @endphp
                <div wire:loading.remove wire:target="muatDaftarTempatTidurTerdaftarSirs,hapusTempatTidurDariSirs"
                    class="px-5 py-2.5 border-b border-green-100 dark:border-green-900/40 bg-green-50/60 dark:bg-green-900/10 shrink-0 flex items-center justify-end">
                    <div class="flex items-center gap-1.5 bg-green-600 dark:bg-green-700 rounded-lg px-2.5 py-1 text-[11px] text-white font-semibold">
                        <span>Total:</span>
                        <span>{{ $sirsTotalRuang }} ruang</span>
                        <span class="opacity-60">·</span>
                        <span>Jml: {{ $sirsTotalJumlah }}</span>
                        <span class="opacity-60">·</span>
                        <span>Kosong: {{ $sirsTotalKosong }}</span>
                        <span class="opacity-60">·</span>
                        <span>Pakai: {{ $sirsTotalTerpakai }}</span>
                    </div>
                </div>
            @endif

            {{-- Tabel --}}
            @php
                $sirsDataSorted = collect($sirsData)->sortBy('ruang')->values()->all();
            @endphp
            <div wire:loading.remove wire:target="muatDaftarTempatTidurTerdaftarSirs,hapusTempatTidurDariSirs" class="flex-1 overflow-auto">
                <table class="min-w-full text-sm">
                    <thead class="sticky top-0 z-10 bg-surface-card dark:bg-gray-800 text-xs uppercase text-muted dark:text-gray-400">
                        <tr>
                            <th class="px-4 py-3 text-left font-semibold">Tipe TT</th>
                            <th class="px-4 py-3 text-left font-semibold">Ruang</th>
                            <th class="px-4 py-3 text-center font-semibold">Jml Ruang</th>
                            <th class="px-4 py-3 text-center font-semibold">Jumlah</th>
                            <th class="px-4 py-3 text-center font-semibold">Kosong</th>
                            <th class="px-4 py-3 text-center font-semibold">Terpakai</th>
                            <th class="px-4 py-3 text-center font-semibold">COVID</th>
                            <th class="px-4 py-3 text-left font-semibold">Update</th>
                            <th class="px-4 py-3 text-center font-semibold">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-700 text-muted dark:text-gray-400">
                        @forelse ($sirsDataSorted as $tempatTidurSirs)
                            @php
                                $idTTt    = (string) ($tempatTidurSirs['id_t_tt'] ?? '');
                                $kosong   = (int) ($tempatTidurSirs['kosong'] ?? 0);
                                $terpakai = (int) ($tempatTidurSirs['terpakai'] ?? 0);
                            @endphp
                            <tr wire:key="sirs-{{ $idTTt ?: $loop->index }}" class="hover:bg-surface-soft dark:hover:bg-gray-800/50 transition">
                                <td class="px-4 py-3">
                                    <div class="flex items-center gap-1.5">
                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-mono font-bold bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300">
                                            {{ $tempatTidurSirs['id_tt'] ?? '-' }}
                                        </span>
                                        <span class="text-xs text-muted dark:text-gray-400 truncate max-w-[120px]" title="{{ $tempatTidurSirs['tt'] ?? '' }}">
                                            {{ $tempatTidurSirs['tt'] ?? '-' }}
                                        </span>
                                    </div>
                                </td>
                                <td class="px-4 py-3 font-medium text-ink dark:text-white">{{ $tempatTidurSirs['ruang'] ?? '-' }}</td>
                                <td class="px-4 py-3 text-center font-mono text-muted dark:text-gray-400">{{ $tempatTidurSirs['jumlah_ruang'] ?? '-' }}</td>
                                <td class="px-4 py-3 text-center font-mono font-semibold">{{ $tempatTidurSirs['jumlah'] ?? '-' }}</td>
                                <td class="px-4 py-3 text-center font-mono font-semibold {{ $kosong > 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-muted-soft dark:text-gray-500' }}">{{ $kosong }}</td>
                                <td class="px-4 py-3 text-center font-mono font-semibold {{ $terpakai > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-muted-soft dark:text-gray-500' }}">{{ $terpakai }}</td>
                                <td class="px-4 py-3 text-center">
                                    @if (!empty($tempatTidurSirs['covid']))
                                        <x-badge variant="danger">COVID</x-badge>
                                    @else
                                        <x-badge variant="gray">Non</x-badge>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-xs text-muted-soft dark:text-gray-500 whitespace-nowrap">{{ $tempatTidurSirs['tglupdate'] ?? '-' }}</td>
                                <td class="px-4 py-3 text-center">
                                    @if ($idTTt !== '')
                                        @can('master.kamar.ubah')
                                        <x-hapus-button :action="'hapusTempatTidurDariSirs(\'' . $idTTt . '\')'" title="Hapus Data SIRS" :message="'Hapus data TT ' . $idTTt . ' dari SIRS Kemenkes?'" />
                                        @endcan
                                    @else
                                        <span class="text-[10px] text-muted-soft dark:text-gray-500 italic">Belum terdaftar</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="px-5 py-16">
                                    @if ($sudahTarikSirs)
                                        <div class="flex flex-col items-center gap-2 text-center">
                                            <svg class="w-8 h-8 text-amber-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                                            </svg>
                                            <div class="text-sm font-semibold text-amber-700 dark:text-amber-400">Data tidak tersedia</div>
                                            <p class="text-xs text-muted dark:text-gray-400 max-w-md">
                                                Berhasil terhubung ke SIRS Kemenkes, tapi belum ada tempat tidur yang terdaftar.
                                                Buka <strong>Section Daftarkan Massal</strong> di atas untuk mulai mendaftarkan.
                                            </p>
                                        </div>
                                    @else
                                        <div class="flex flex-col items-center gap-2 text-center text-muted-soft dark:text-gray-500 italic text-sm">
                                            Belum ada data. Klik <strong>Ambil Data SIRS</strong> untuk memuat.
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if (!empty($sirsData))
                <div class="px-5 py-2 border-t border-hairline-soft dark:border-gray-800 text-xs text-muted-soft dark:text-gray-500 shrink-0">
                    {{ count($sirsData) }} data tempat tidur
                </div>
            @endif
        @endif
    </div>
</div>
