<?php
// TAB APLICARES BPJS — status, Daftarkan Massal, data terdaftar, pemetaan dua arah.
// Bagian dari modal "Kelola Kamar": ../⚡kelola-kamar.blade.php = cangkang modal + bar tab;
// satu tab = satu komponen = satu file, state & aksinya sendiri.
// Root <div> ber-x-show="tab === '…'": `tab` milik x-data cangkang (scope Alpine diwarisi lewat DOM).
// Tabel pemetaan dua arah: App\Support\PemetaanKamar + partial pemetaan-kamar.blade.php (dipakai 3 tab).

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Computed;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\BPJS\AplicaresTrait;
use App\Support\PemetaanKamar;

new class extends Component {
    use AplicaresTrait;

    /* --- Daftarkan Massal --- */
    public array  $aplBulkResults  = [];
    public array  $aplClassMap     = [];
    public array  $aplRefList      = [];
    public bool   $loadingAplRef   = false;
    public string $aplRefError     = '';
    public bool   $sudahTarikAplRef = false;

    /* --- Data Terdaftar Aplicares (Section 3 tab Aplicares) --- */
    public bool   $loadingAplicares     = false;
    public string $aplicaresError       = '';
    public array  $aplicaresData        = [];
    public int    $aplicTotal           = 0;
    public bool   $sudahTarikAplicares  = false;
    /** map room_id => jumlah bed lokal, untuk deteksi mismatch kapasitas Aplicares */
    public array  $bedCountLokal        = [];

    public function mount(): void
    {
        $this->siapkanPetaKelas();
    }

    /** Tiap modal dibuka: hasil bulk lama dibuang, peta kelas Aplicares dibaca ulang dari master. */
    #[On('registrasi.openKelolaAplicaresSirs')]
    public function siapkanPetaKelas(): void
    {
        $this->aplBulkResults = [];
        $this->aplClassMap = DB::table('rsmst_rooms')
            ->whereRaw('TRIM(aplic_kodekelas) IS NOT NULL')   // Oracle: '' = NULL → "!= ''" tak pernah benar
            ->selectRaw('class_id, MIN(aplic_kodekelas) as aplic_kodekelas')
            ->groupBy('class_id')->pluck('aplic_kodekelas', 'class_id')->toArray();
    }

    /** Rekap status Aplicares — lokal aktif vs online, belum terdaftar, mismatch kapasitas */
    #[Computed]
    public function rekapStatusAplicares(): array
    {
        $lokalAktif = DB::table('rsmst_rooms as r')
            ->leftJoin('rsmst_beds as bd', 'r.room_id', '=', 'bd.room_id')
            ->selectRaw('r.room_id, COUNT(bd.bed_no) AS jumlah_bed')
            ->where('r.active_status', '1')
            ->groupBy('r.room_id')
            ->pluck('jumlah_bed', 'room_id')
            ->toArray();

        $koderuangOnline = collect($this->aplicaresData)
            ->map(fn($ruangAplicares) => (string) ($ruangAplicares['koderuang'] ?? ($ruangAplicares['kode_ruang'] ?? '')))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $totalLokal  = count($lokalAktif);
        $totalOnline = count($this->aplicaresData);
        $belumDaftar = count(array_diff(array_keys($lokalAktif), $koderuangOnline));

        return [
            'totalLokal'  => $totalLokal,
            'totalOnline' => $totalOnline,
            'belumDaftar' => $belumDaftar,
        ];
    }


    #[Computed]
    public function pemetaanAplicares(): ?array
    {
        if (!$this->sudahTarikAplicares || $this->aplicaresError !== '') {
            return null;
        }

        return PemetaanKamar::susun('aplicares', collect($this->aplicaresData)->map(fn ($ruangAplicares) => [
            'kunci' => $kode = (string) ($ruangAplicares['koderuang'] ?? ($ruangAplicares['kode_ruang'] ?? '')),
            'kode' => $kode . ' · ' . ($ruangAplicares['kodekelas'] ?? ($ruangAplicares['kode_kelas'] ?? '-')),
            'ekstra' => ['kodekelas' => (string) ($ruangAplicares['kodekelas'] ?? ($ruangAplicares['kode_kelas'] ?? ''))],
            'nama' => (string) ($ruangAplicares['namaruang'] ?? ($ruangAplicares['nama_ruang'] ?? '')),
            'aktif' => true,
            'jumlah' => isset($ruangAplicares['kapasitas']) ? (int) $ruangAplicares['kapasitas'] : null,
        ])->all());
    }


    public function muatReferensiKamarAplicares(): void
    {
        $this->loadingAplRef = true;
        $this->aplRefList    = [];
        $this->aplRefError   = '';

        try {
            $respons  = $this->referensiKamar()->getOriginalContent();
            $list = $respons['response']['list'] ?? ($respons['list'] ?? ($respons['data'] ?? []));
            $this->aplRefList = is_array($list) ? array_values($list) : [];

            $jumlah = count($this->aplRefList);
            if ($jumlah === 0) {
                $this->dispatch('toast', type: 'info', message: 'Berhasil menarik, tapi referensi kamar dari Aplicares BPJS kosong.');
            } else {
                $this->dispatch('toast', type: 'success', message: "Berhasil menarik {$jumlah} referensi kelas dari Aplicares.");
            }
        } catch (\Throwable $error) {
            $this->aplRefError = $error->getMessage();
            $this->dispatch('toast', type: 'error', message: 'Gagal menarik referensi Aplicares: ' . $error->getMessage());
        }

        $this->sudahTarikAplRef = true;
        $this->loadingAplRef    = false;
    }


    /* ═══════════════════════════════════════════════════════════════════
       DATA TERDAFTAR APLICARES (Section 3, tab Aplicares)
       Dipindah dari ⚡aplicares-actions.blade.php saat refactor unified.
       ═══════════════════════════════════════════════════════════════════ */
    public function muatDaftarKamarTerdaftarAplicares(): void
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
                    $kode = (string) ($baris['koderuang'] ?? ($baris['kode_ruang'] ?? ''));
                    $semua[$kode !== '' ? $kode : count($semua)] = $baris;   // dedupe by koderuang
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

            $jumlah = count($this->aplicaresData);
            if ($jumlah === 0) {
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
        if (empty($this->aplicaresData)) {
            $this->dispatch('toast', type: 'warning', message: 'Tidak ada data untuk dihapus.');
            return;
        }

        $ok = 0; $fail = 0; $gagalList = [];
        foreach ($this->aplicaresData as $ruangAplicares) {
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
        $pesan   = "Hapus massal Aplicares selesai: {$ok} berhasil, {$fail} gagal (dari {$total} ruangan).";
        if ($gagalList) {
            $pesan .= ' Gagal: ' . implode(', ', array_slice($gagalList, 0, 5)) . (count($gagalList) > 5 ? '…' : '');
        }
        $this->dispatch('toast', type: $fail === 0 ? 'success' : ($ok === 0 ? 'error' : 'warning'), message: $pesan);
        $this->muatDaftarKamarTerdaftarAplicares();
    }

    /** Samakan kapasitas online Aplicares dengan bed count lokal (rsmst_beds = source of truth) */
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
    public function sinkronBulkKamarKeAplicares(): void
    {
        $rooms   = $this->ambilKamarAktifUntukSinkronBulk('r.aplic_kodekelas');
        $results = [];

        foreach ($rooms as $room) {
            $namaRuang = trim(($room->bangsal_name ?? '') . ' - ' . ($room->room_name ?? '') . ' - ' . ($room->class_desc ?? ''));
            $bedCount  = (int) ($room->jumlah_bed ?? 0);
            $row       = ['room_id' => $room->room_id, 'namaRuang' => $namaRuang, 'ok' => null, 'msg' => 'Kode Aplicares belum diisi'];

            $kodekelas = $room->aplic_kodekelas ?: ($this->aplClassMap[$room->class_id] ?? null);

            if ($kodekelas) {
                if (!$room->aplic_kodekelas) {
                    DB::table('rsmst_rooms')->where('room_id', $room->room_id)->update(['aplic_kodekelas' => $kodekelas]);
                }
                $payload = [
                    'kodekelas'          => $kodekelas,
                    'koderuang'          => $room->room_id,
                    'namaruang'          => $namaRuang,
                    'kapasitas'          => $bedCount,
                    'tersedia'           => $bedCount,
                    'tersediapria'       => 0,
                    'tersediawanita'     => 0,
                    'tersediapriawanita' => 0,
                ];
                try {
                    $respons  = $this->ruanganBaru($payload)->getOriginalContent();
                    $code = $respons['metadata']['code'] ?? 500;
                    if ($code == 1) {
                        $row['ok']  = true;
                        $row['msg'] = 'Berhasil didaftarkan';
                    } else {
                        $responsUpdate  = $this->updateKetersediaanTempatTidur($payload)->getOriginalContent();
                        $kodeUpdate = $responsUpdate['metadata']['code'] ?? 500;
                        $row['ok']  = $kodeUpdate == 1;
                        $row['msg'] = $kodeUpdate == 1 ? 'Diperbarui' : ($responsUpdate['metadata']['message'] ?? 'Gagal');
                    }
                } catch (\Throwable $error) {
                    $row['ok']  = false;
                    $row['msg'] = $error->getMessage();
                }
            }

            $results[] = $row;
        }

        $this->aplBulkResults = $results;
    }

};
?>

<div x-data="{ showBulk: false }" x-show="tab === 'aplicares'" class="flex flex-col flex-1 overflow-hidden">

    {{-- SECTION 1 — Status Aplicares --}}
    @php $statApl = $this->rekapStatusAplicares; @endphp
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
                    <div class="text-lg font-bold text-body dark:text-gray-200 leading-tight">{{ $statApl['totalLokal'] }}</div>
                </div>
            </div>
            {{-- Terdaftar Aplicares --}}
            <div class="flex items-center gap-2.5 px-3 py-2 rounded-lg bg-blue-50 dark:bg-blue-900/20 border border-blue-200 dark:border-blue-800"
                 title="Jumlah ruang yang sudah terdaftar di Aplicares BPJS (dari hasil tarik data online)">
                <svg class="w-5 h-5 text-blue-600 dark:text-blue-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/>
                </svg>
                <div>
                    <div class="text-[10px] uppercase tracking-wider text-blue-600 dark:text-blue-400 font-semibold">Terdaftar Aplicares</div>
                    <div class="text-lg font-bold text-blue-700 dark:text-blue-300 leading-tight">
                        @if ($sudahTarikAplicares){{ $statApl['totalOnline'] }}@else<span class="text-xs italic font-normal text-blue-400">belum ditarik</span>@endif
                    </div>
                </div>
            </div>
            {{-- Belum di Aplicares --}}
            <div class="flex items-center gap-2.5 px-3 py-2 rounded-lg {{ $sudahTarikAplicares && $statApl['belumDaftar'] > 0 ? 'bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800' : 'bg-emerald-50 dark:bg-emerald-900/20 border border-emerald-200 dark:border-emerald-800' }}"
                 title="Kamar aktif di RS yang belum ada di daftar ruang Aplicares BPJS (perlu didaftarkan)">
                <svg class="w-5 h-5 {{ $sudahTarikAplicares && $statApl['belumDaftar'] > 0 ? 'text-red-500 dark:text-red-400' : 'text-emerald-500 dark:text-emerald-400' }}" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
                </svg>
                <div>
                    <div class="text-[10px] uppercase tracking-wider {{ $sudahTarikAplicares && $statApl['belumDaftar'] > 0 ? 'text-red-600 dark:text-red-400' : 'text-emerald-600 dark:text-emerald-400' }} font-semibold">Belum di Aplicares</div>
                    <div class="text-lg font-bold {{ $sudahTarikAplicares && $statApl['belumDaftar'] > 0 ? 'text-red-700 dark:text-red-300' : 'text-emerald-700 dark:text-emerald-300' }} leading-tight">
                        @if ($sudahTarikAplicares){{ $statApl['belumDaftar'] }}@else<span class="text-xs italic font-normal text-muted-soft">—</span>@endif
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- PEMETAAN dua arah SIRUS ⇄ Aplicares (muncul setelah data online ditarik) --}}
    @php $peta = $this->pemetaanAplicares; @endphp
    @if ($peta !== null)
        @php $perluPeta = array_sum($peta['rekap']) - $peta['rekap']['cocok']; @endphp
        <div x-data="{ buka: false }" class="border-b border-hairline-soft dark:border-gray-800 shrink-0">
            <button type="button" @click="buka = !buka"
                class="w-full px-5 py-3 flex items-center justify-between hover:bg-surface-soft dark:hover:bg-gray-800/40 transition">
                <div class="flex items-center gap-2">
                    <x-ikon nama="cari" class="text-blue-600 dark:text-blue-400" />
                    <span class="text-sm font-semibold text-body dark:text-gray-200">Pemetaan Kamar SIRUS ⇄ Aplicares</span>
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
                @include('pages.master.master-kamar.kelola-kamar.pemetaan-kamar', ['peta' => $peta, 'namaSana' => 'Aplicares', 'labelKode' => 'Kode Ruang · Kelas', 'labelJumlah' => 'Kapasitas', 'sumber' => 'aplicares'])
            </div>
        </div>
    @endif

    {{-- SECTION 2 — Daftarkan Massal Aplicares (muncul setelah user tarik Data Terdaftar) --}}
    @if ($sudahTarikAplicares)
    <div class="border-b border-hairline-soft dark:border-gray-800 shrink-0">
        <button type="button" @click="showBulk = !showBulk"
            class="w-full px-5 py-3 flex items-center justify-between hover:bg-surface-soft dark:hover:bg-gray-800/40 transition">
            <div class="flex items-center gap-2">
                <svg class="w-4 h-4 text-emerald-600 dark:text-emerald-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                </svg>
                <span class="text-sm font-semibold text-body dark:text-gray-200">Daftarkan Massal ke Aplicares</span>
                @if (!empty($aplBulkResults))
                    @php
                        $aplOk2   = collect($aplBulkResults)->where('ok', true)->count();
                        $aplFail2 = collect($aplBulkResults)->where('ok', false)->count();
                    @endphp
                    <span class="text-[11px] text-emerald-600 dark:text-emerald-400 font-mono font-semibold">{{ $aplOk2 }} ok</span>
                    @if ($aplFail2)<span class="text-[11px] text-red-600 dark:text-red-400 font-mono font-semibold">{{ $aplFail2 }} gagal</span>@endif
                @else
                    <span class="text-[11px] text-muted-soft dark:text-gray-500">(klik untuk expand — mapping kelas + tombol daftarkan)</span>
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
                        <div class="text-[11px] text-muted dark:text-gray-400"><strong class="text-body dark:text-gray-200">Tarik referensi</strong> kode kelas dari BPJS</div>
                    </div>
                    <div class="flex items-center gap-2 pr-4">
                        <div class="flex items-center justify-center w-6 h-6 rounded-full bg-blue-600 text-white text-[11px] font-bold shrink-0">2</div>
                        <div class="text-[11px] text-muted dark:text-gray-400"><strong class="text-body dark:text-gray-200">Mapping</strong> tiap kelas RS ke kode Aplicares</div>
                    </div>
                    <div class="flex items-center gap-2">
                        <div class="flex items-center justify-center w-6 h-6 rounded-full bg-blue-600 text-white text-[11px] font-bold shrink-0">3</div>
                        <div class="text-[11px] text-muted dark:text-gray-400"><strong class="text-body dark:text-gray-200">Klik Daftarkan</strong> — proses semua kamar aktif</div>
                    </div>
                </div>
            </div>

            {{-- Mapping Kelas → Kode Aplicares --}}
            <div class="px-5 py-3 border-b border-hairline-soft dark:border-gray-800 bg-blue-50/60 dark:bg-blue-900/10">
                <div class="flex items-center justify-between gap-3 mb-2">
                    <span class="text-xs font-semibold text-blue-700 dark:text-blue-300">
                        Mapping Kelas RS &rarr; Kode Aplicares
                        <span class="font-normal text-blue-500 dark:text-blue-400 ml-1">(untuk kamar yang belum punya kode)</span>
                    </span>
                    <x-secondary-button wire:click="muatReferensiKamarAplicares" wire:loading.attr="disabled"
                        wire:target="muatReferensiKamarAplicares" class="!py-1 !px-2.5 !text-xs shrink-0">
                        <x-loading size="xs" wire:loading wire:target="muatReferensiKamarAplicares" class="mr-1" />
                        <x-ikon nama="muat-ulang" ukuran="w-3 h-3" class="mr-1" wire:loading.remove wire:target="muatReferensiKamarAplicares" />
                        <span wire:loading.remove wire:target="muatReferensiKamarAplicares">Tarik Data Aplicares</span>
                        <span wire:loading wire:target="muatReferensiKamarAplicares">Menarik&hellip;</span>
                    </x-secondary-button>
                </div>

                {{-- Feedback error / empty --}}
                @if ($aplRefError)
                    <div class="mb-2 px-3 py-2 rounded border-l-4 border-red-500 bg-red-50 dark:bg-red-900/20">
                        <div class="flex items-start gap-2">
                            <svg class="w-4 h-4 text-red-500 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                            <div class="flex-1 min-w-0">
                                <div class="text-xs font-semibold text-red-700 dark:text-red-300">Gagal tarik referensi Aplicares</div>
                                <div class="text-[11px] text-red-600 dark:text-red-400 break-words mt-0.5">{{ $aplRefError }}</div>
                                <div class="text-[10px] text-red-500/80 mt-0.5">Cek koneksi API BPJS atau kredensial, lalu klik Tarik Data lagi.</div>
                            </div>
                        </div>
                    </div>
                @elseif ($sudahTarikAplRef && empty($aplRefList))
                    <div class="mb-2 px-3 py-2 rounded border-l-4 border-amber-400 bg-amber-50 dark:bg-amber-900/20">
                        <div class="flex items-start gap-2">
                            <svg class="w-4 h-4 text-amber-500 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                            <div class="text-[11px] text-amber-700 dark:text-amber-400">
                                <span class="font-semibold">Referensi kosong.</span> Berhasil terhubung ke Aplicares tapi tidak ada data kode kelas yang dikembalikan.
                            </div>
                        </div>
                    </div>
                @endif

                @php $kelasList = DB::table('rsmst_class')->select('class_id', 'class_desc')->orderBy('class_id')->get(); @endphp
                <div class="grid grid-cols-5 gap-3">
                    @foreach ($kelasList as $kelas)
                        <div>
                            <x-input-label :value="$kelas->class_desc" class="truncate" :title="$kelas->class_desc" />
                            <x-select-input wire:model.live="aplClassMap.{{ $kelas->class_id }}" class="mt-1 w-full">
                                <option value="">—</option>
                                @foreach ($aplRefList as $referensi)
                                    <option value="{{ $referensi['kodekelas'] ?? '' }}">{{ $referensi['kodekelas'] ?? '' }}</option>
                                @endforeach
                                @if (empty($aplRefList) && !empty($aplClassMap[$kelas->class_id]))
                                    <option value="{{ $aplClassMap[$kelas->class_id] }}" selected>{{ $aplClassMap[$kelas->class_id] }}</option>
                                @endif
                            </x-select-input>
                        </div>
                    @endforeach
                </div>
            </div>

            {{-- Toolbar Aplicares + tombol Daftarkan --}}
            <div class="px-5 py-3 border-b border-hairline-soft dark:border-gray-800 flex items-center justify-between gap-4 bg-surface-soft dark:bg-gray-800/60">
                @if (!empty($aplBulkResults))
                    @php
                        $aplOk   = collect($aplBulkResults)->where('ok', true)->count();
                        $aplFail = collect($aplBulkResults)->where('ok', false)->count();
                        $aplSkip = collect($aplBulkResults)->where('ok', null)->count();
                    @endphp
                    <div class="flex items-center gap-3 text-xs">
                        <span class="text-emerald-600 dark:text-emerald-400 font-mono font-semibold">{{ $aplOk }} ok</span>
                        @if ($aplFail)<span class="text-red-600 dark:text-red-400 font-mono font-semibold">{{ $aplFail }} gagal</span>@endif
                        @if ($aplSkip)<span class="text-muted-soft dark:text-gray-500 font-mono">{{ $aplSkip }} dilewati</span>@endif
                        <span class="text-gray-300 dark:text-gray-600">&middot;</span>
                        <span class="text-muted-soft dark:text-gray-500">{{ count($aplBulkResults) }} kamar</span>
                    </div>
                @else
                    <span class="text-xs text-muted-soft dark:text-gray-500 italic">Belum diproses</span>
                @endif
                @can('master.kamar.ubah')
                <x-info-button wire:click="sinkronBulkKamarKeAplicares" wire:loading.attr="disabled" wire:target="sinkronBulkKamarKeAplicares" class="shrink-0 gap-2">
                    <x-loading size="xs" wire:loading wire:target="sinkronBulkKamarKeAplicares" />
                    <x-ikon nama="setujui" wire:loading.remove wire:target="sinkronBulkKamarKeAplicares" />
                    <span wire:loading.remove wire:target="sinkronBulkKamarKeAplicares">Daftarkan ke Aplicares</span>
                    <span wire:loading wire:target="sinkronBulkKamarKeAplicares">Memproses&hellip;</span>
                </x-info-button>
                @endcan
            </div>

            {{-- Loading proses bulk --}}
            <div wire:loading wire:target="sinkronBulkKamarKeAplicares" class="flex flex-col items-center justify-center py-10 text-sm text-muted-soft">
                <x-loading size="md" class="block mb-2" />
                Mendaftarkan semua kamar ke Aplicares&hellip;
            </div>

            {{-- Hasil bulk --}}
            <div wire:loading.remove wire:target="sinkronBulkKamarKeAplicares">
                @if (!empty($aplBulkResults))
                    @include('pages.master.master-kamar.kelola-kamar.bulk-results', ['rows' => $aplBulkResults])
                @endif
            </div>
        </div>
    </div>

    @endif

    {{-- SECTION 3 — Data Terdaftar Aplicares Online --}}
    <div class="flex-1 overflow-hidden flex flex-col">
        @unless ($sudahTarikAplicares)
            <div class="px-5 py-3 bg-blue-50/60 dark:bg-blue-900/10 border-b border-blue-100 dark:border-blue-900/40 shrink-0">
                <div class="flex items-start gap-2 text-[11px] text-blue-700 dark:text-blue-300">
                    <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    <span>Klik <strong>Ambil Data Aplicares</strong> di bawah untuk tarik daftar kamar yang sudah terdaftar di BPJS. Setelah ditarik, opsi <strong>Daftarkan Massal</strong> akan muncul di atas untuk tambah kamar yang belum terdaftar.</span>
                </div>
            </div>
        @endunless
        {{-- Toolbar: Ambil Data + Hapus Semua --}}
        <div class="flex items-center justify-between px-5 py-3 border-b border-hairline-soft dark:border-gray-800 shrink-0">
            <span class="text-sm font-semibold text-body dark:text-gray-200">Data Kamar Terdaftar di Aplicares BPJS</span>
            <div class="flex items-center gap-2">
                @if (!empty($aplicaresData) && auth()->user()->can('master.kamar.ubah'))
                    <x-confirm-button variant="danger"
                        action="hapusSemuaDariAplicares()"
                        title="Hapus Semua dari Aplicares"
                        :message="'Yakin hapus SEMUA ' . count($aplicaresData) . ' ruangan dari Aplicares BPJS? Aksi ini TIDAK BISA DIBATALKAN — semua data ketersediaan kamar di sisi BPJS akan dihapus dan perlu didaftarkan ulang.'"
                        confirmText="Ya, hapus semua" cancelText="Batal"
                        class="text-xs">
                        <x-ikon nama="hapus" ukuran="w-3 h-3" class="mr-1" />
                        Hapus Semua ({{ count($aplicaresData) }})
                    </x-confirm-button>
                @endif
                <x-secondary-button wire:click="muatDaftarKamarTerdaftarAplicares" wire:loading.attr="disabled" wire:target="muatDaftarKamarTerdaftarAplicares,hapusSemuaDariAplicares">
                    <x-loading size="xs" wire:loading wire:target="muatDaftarKamarTerdaftarAplicares,hapusSemuaDariAplicares" class="mr-1" />
                    <x-ikon nama="muat-ulang" ukuran="w-3 h-3" class="mr-1" wire:loading.remove wire:target="muatDaftarKamarTerdaftarAplicares,hapusSemuaDariAplicares" />
                    <span wire:loading.remove wire:target="muatDaftarKamarTerdaftarAplicares,hapusSemuaDariAplicares">
                        {{ empty($aplicaresData) ? 'Ambil Data Aplicares' : 'Perbarui Data' }}
                    </span>
                    <span wire:loading wire:target="muatDaftarKamarTerdaftarAplicares">Mengambil data…</span>
                    <span wire:loading wire:target="hapusSemuaDariAplicares">Menghapus semua…</span>
                </x-secondary-button>
            </div>
        </div>

        @if ($aplicaresError)
            <div class="px-5 py-4 bg-red-50 dark:bg-red-900/20 shrink-0 border-l-4 border-red-500">
                <div class="flex items-start gap-3">
                    <svg class="w-5 h-5 text-red-500 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                    <div class="flex-1 min-w-0">
                        <div class="text-sm font-semibold text-red-700 dark:text-red-300">Gagal menarik data dari Aplicares</div>
                        <div class="mt-1 text-xs text-red-600 dark:text-red-400 break-words">{{ $aplicaresError }}</div>
                        <div class="mt-2 text-xs text-red-500/80 dark:text-red-400/80">Cek koneksi ke API BPJS, kredensial, atau coba klik <strong>Ambil Data Aplicares</strong> lagi.</div>
                    </div>
                </div>
            </div>
        @else
            {{-- Loading --}}
            <div wire:loading wire:target="muatDaftarKamarTerdaftarAplicares" class="flex-1 flex flex-col items-center justify-center text-sm text-muted-soft">
                <x-loading size="md" class="block mb-2" />
                Memuat data dari Aplicares…
            </div>

            {{-- Rekap per kelas + Mismatch badge --}}
            @if (!empty($aplicaresData))
                @php
                    $aplRekap = collect($aplicaresData)
                        ->groupBy(fn($ruangAplicares) => $ruangAplicares['kodekelas'] ?? ($ruangAplicares['kode_kelas'] ?? '-'))
                        ->map(fn($ruangPerKelas) => [
                            'jumlah_ruang'    => $ruangPerKelas->count(),
                            'total_kapasitas' => $ruangPerKelas->sum('kapasitas'),
                            'total_tersedia'  => $ruangPerKelas->sum('tersedia'),
                        ]);
                    $aplTotalRuang     = collect($aplicaresData)->count();
                    $aplTotalKapasitas = collect($aplicaresData)->sum('kapasitas');
                    $aplTotalTersedia  = collect($aplicaresData)->sum('tersedia');
                    $aplMismatchCount  = collect($aplicaresData)->filter(function ($ruangAplicares) {
                        $kodeRuang = (string) ($ruangAplicares['koderuang'] ?? ($ruangAplicares['kode_ruang'] ?? ''));
                        $online = (int) ($ruangAplicares['kapasitas'] ?? 0);
                        $lokal  = (int) ($this->bedCountLokal[$kodeRuang] ?? 0);
                        return $kodeRuang !== '' && $online !== $lokal;
                    })->count();
                @endphp
                <div wire:loading.remove wire:target="muatDaftarKamarTerdaftarAplicares"
                    class="px-5 py-2.5 border-b border-blue-100 dark:border-blue-900/40 bg-blue-50/60 dark:bg-blue-900/10 shrink-0 flex flex-wrap gap-3 items-center">
                    <span class="text-[11px] font-semibold text-blue-600 dark:text-blue-400 self-center mr-1">Rekap per Kelas:</span>
                    @foreach ($aplRekap as $kode => $ruangAplicares)
                        <div class="flex items-center gap-1.5 bg-canvas dark:bg-gray-800 border border-blue-200 dark:border-blue-800 rounded-lg px-2.5 py-1 text-[11px]">
                            <span class="font-mono font-bold text-blue-700 dark:text-blue-300">{{ $kode }}</span>
                            <span class="text-gray-300 dark:text-gray-600">·</span>
                            <span class="text-muted dark:text-gray-400">{{ $ruangAplicares['jumlah_ruang'] }} ruang</span>
                            <span class="text-gray-300 dark:text-gray-600">·</span>
                            <span class="text-body dark:text-gray-200">Kap: <span class="font-semibold">{{ $ruangAplicares['total_kapasitas'] }}</span></span>
                            <span class="text-gray-300 dark:text-gray-600">·</span>
                            <span class="text-emerald-600 dark:text-emerald-400">Tersedia: <span class="font-semibold">{{ $ruangAplicares['total_tersedia'] }}</span></span>
                        </div>
                    @endforeach
                    <div class="ml-auto flex items-center gap-2">
                        @if ($aplMismatchCount > 0)
                            <div class="flex items-center gap-1.5 bg-amber-500 dark:bg-amber-600 rounded-lg px-2.5 py-1 text-[11px] text-white font-semibold" title="Kamar yang kapasitas online-nya beda dengan jumlah bed lokal">
                                <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>
                                <span>{{ $aplMismatchCount }} Selisih Kapasitas</span>
                            </div>
                        @endif
                        <div class="flex items-center gap-1.5 bg-blue-600 dark:bg-blue-700 rounded-lg px-2.5 py-1 text-[11px] text-white font-semibold">
                            <span>Total:</span>
                            <span>{{ $aplTotalRuang }} ruang</span>
                            <span class="opacity-60">·</span>
                            <span>Kap: {{ $aplTotalKapasitas }}</span>
                            <span class="opacity-60">·</span>
                            <span>Tersedia: {{ $aplTotalTersedia }}</span>
                        </div>
                    </div>
                </div>
            @endif

            {{-- Tabel --}}
            @php
                $aplicaresDataSorted = collect($aplicaresData)
                    ->sortBy(fn($ruangAplicares) => $ruangAplicares['namaruang'] ?? ($ruangAplicares['nama_ruang'] ?? ''))
                    ->values()
                    ->all();
            @endphp
            <div wire:loading.remove wire:target="muatDaftarKamarTerdaftarAplicares" class="flex-1 overflow-auto">
                <table class="min-w-full text-sm">
                    <thead class="sticky top-0 z-10 bg-surface-card dark:bg-gray-800 text-xs uppercase text-muted dark:text-gray-400">
                        <tr>
                            <th class="px-5 py-3 text-left font-semibold">Kode Ruang</th>
                            <th class="px-5 py-3 text-left font-semibold">Nama Ruang</th>
                            <th class="px-5 py-3 text-center font-semibold">Kelas</th>
                            <th class="px-5 py-3 text-center font-semibold">Kapasitas</th>
                            <th class="px-5 py-3 text-center font-semibold">Tersedia</th>
                            <th class="px-5 py-3 text-center font-semibold">Pria</th>
                            <th class="px-5 py-3 text-center font-semibold">Wanita</th>
                            <th class="px-5 py-3 text-center font-semibold">Campuran</th>
                            <th class="px-5 py-3 text-center font-semibold">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-700 text-muted dark:text-gray-400">
                        @forelse ($aplicaresDataSorted as $aplic)
                            @php
                                $koderuang       = $aplic['koderuang'] ?? ($aplic['kode_ruang'] ?? '');
                                $kodekelas       = $aplic['kodekelas'] ?? ($aplic['kode_kelas'] ?? '');
                                $kapasitasOnline = (int) ($aplic['kapasitas'] ?? 0);
                                $kapasitasLokal  = (int) ($this->bedCountLokal[$koderuang] ?? 0);
                                $isMismatch      = $koderuang !== '' && $kapasitasOnline !== $kapasitasLokal;
                            @endphp
                            <tr wire:key="aplicares-{{ $koderuang ?: $loop->index }}" class="hover:bg-surface-soft dark:hover:bg-gray-800/50 transition {{ $isMismatch ? 'bg-amber-50/40 dark:bg-amber-900/10' : '' }}">
                                <td class="px-5 py-3 font-mono font-semibold">{{ $koderuang ?: '-' }}</td>
                                <td class="px-5 py-3">{{ $aplic['namaruang'] ?? ($aplic['nama_ruang'] ?? '-') }}</td>
                                <td class="px-5 py-3 text-center">
                                    <span class="px-2 py-0.5 rounded-full text-xs font-mono bg-blue-50 text-blue-600 dark:bg-blue-900/30 dark:text-blue-400">
                                        {{ $kodekelas ?: '-' }}
                                    </span>
                                </td>
                                <td class="px-5 py-3 text-center font-mono font-semibold">
                                    @if ($isMismatch)
                                        <div class="inline-flex items-center gap-1.5" title="Online: {{ $kapasitasOnline }} · Lokal (rsmst_beds): {{ $kapasitasLokal }}">
                                            <span class="text-amber-600 dark:text-amber-400">{{ $kapasitasOnline }}</span>
                                            <span class="text-muted-soft">/</span>
                                            <span class="text-body dark:text-gray-200">{{ $kapasitasLokal }}</span>
                                            <svg class="w-3.5 h-3.5 text-amber-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>
                                        </div>
                                    @else
                                        {{ $kapasitasOnline }}
                                    @endif
                                </td>
                                <td class="px-5 py-3 text-center font-mono font-semibold text-emerald-600 dark:text-emerald-400">{{ $aplic['tersedia'] ?? '-' }}</td>
                                <td class="px-5 py-3 text-center font-mono text-muted dark:text-gray-400">{{ $aplic['tersediapria'] ?? '-' }}</td>
                                <td class="px-5 py-3 text-center font-mono text-muted dark:text-gray-400">{{ $aplic['tersediawanita'] ?? '-' }}</td>
                                <td class="px-5 py-3 text-center font-mono text-muted dark:text-gray-400">{{ $aplic['tersediapriawanita'] ?? '-' }}</td>
                                <td class="px-5 py-3 text-center">
                                    <div class="flex items-center justify-center gap-1.5">
                                        @can('master.kamar.ubah')
                                        @if ($isMismatch)
                                            <x-confirm-button variant="secondary"
                                                :action="'samakanKapasitasAplicares(\'' . $kodekelas . '\', \'' . $koderuang . '\')'"
                                                title="Samakan Kapasitas"
                                                :message="'Samakan kapasitas ruangan ' . $koderuang . ' di Aplicares dari ' . $kapasitasOnline . ' menjadi ' . $kapasitasLokal . ' (sesuai rsmst_beds)?'"
                                                confirmText="Ya, samakan" cancelText="Batal">
                                                <x-ikon nama="muat-ulang" ukuran="w-3 h-3" />
                                                Samakan
                                            </x-confirm-button>
                                        @endif
                                        <x-confirm-button variant="danger-soft"
                                            :action="'hapusKamarDariAplicares(\'' . $kodekelas . '\', \'' . $koderuang . '\')'"
                                            title="Hapus Aplicares"
                                            :message="'Hapus ruangan ' . $koderuang . ' (' . $kodekelas . ') dari Aplicares BPJS?'"
                                            confirmText="Ya, hapus" cancelText="Batal"
                                            class="text-xs">
                                            <x-ikon nama="hapus" ukuran="w-3 h-3" />
                                            Hapus
                                        </x-confirm-button>
                                        @endcan
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="px-5 py-16">
                                    @if ($sudahTarikAplicares)
                                        <div class="flex flex-col items-center gap-2 text-center">
                                            <svg class="w-8 h-8 text-amber-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                                            </svg>
                                            <div class="text-sm font-semibold text-amber-700 dark:text-amber-400">Data tidak tersedia</div>
                                            <p class="text-xs text-muted dark:text-gray-400 max-w-md">
                                                Berhasil terhubung ke Aplicares BPJS, tapi belum ada kamar yang terdaftar di sisi BPJS.
                                                Buka <strong>Section Daftarkan Massal</strong> di atas untuk mulai mendaftarkan kamar.
                                            </p>
                                        </div>
                                    @else
                                        <div class="flex flex-col items-center gap-2 text-center text-muted-soft dark:text-gray-500 italic text-sm">
                                            Belum ada data. Klik <strong>Ambil Data Aplicares</strong> untuk memuat.
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if (!empty($aplicaresData))
                <div wire:loading.remove wire:target="muatDaftarKamarTerdaftarAplicares"
                    class="px-5 py-2 border-t border-hairline-soft dark:border-gray-800 text-xs text-muted-soft dark:text-gray-500 shrink-0">
                    {{ count($aplicaresData) }} data ruangan
                </div>
            @endif
        @endif
    </div>
</div>
