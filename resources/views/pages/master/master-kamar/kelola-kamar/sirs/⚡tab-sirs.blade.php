<?php
// TAB SIRS KEMENKES — status, Sinkronkan dari Master Kamar per KAMAR (rencana → jalankan), pemetaan dua arah, data terdaftar.
// Bagian dari modal "Kelola Kamar": ../⚡kelola-kamar.blade.php = cangkang modal + bar tab;
// satu tab = satu komponen = satu file, state & aksinya sendiri.
// Root <div> ber-x-show="tab === '…'": `tab` milik x-data cangkang (scope Alpine diwarisi lewat DOM).
// Tabel pemetaan dua arah: App\Support\Kamar\PemetaanKamar + partial pemetaan-kamar.blade.php (dipakai 3 tab).

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\SIRS\SirsTrait;
use App\Http\Traits\SIRS\KirimTempatTidurSirsTrait;
use App\Support\Kamar\PemetaanKamar;
use App\Support\Kamar\RencanaSinkronKamar;
use App\Support\Kamar\TempatTidurKamar;

new class extends Component {
    use SirsTrait, KirimTempatTidurSirsTrait;

    /* --- Sinkronkan dari Master Kamar (App\Support\Kamar\RencanaSinkronKamar) — SIRS per KAMAR ---
       Rencana & hasil dikunci (#[Locked]): yang dijalankan hanya langkah susunan server, browser cuma memilih. */
    #[Locked]
    public array $rencanaSinkron = [];
    #[Locked]
    public int $rencanaSesuai = 0;
    #[Locked]
    public array $hasilSinkron = [];
    #[Locked]
    public bool $sudahSusunRencana = false;
    /** indeks langkah => dicentang */
    public array $pilihanSinkron = [];

    /* --- Data Terdaftar SIRS (Section 3 tab SIRS) --- */
    public bool   $loadingSirs          = false;
    public string $sirsError            = '';
    public array  $sirsData             = [];
    public bool   $sudahTarikSirs       = false;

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

    /* ═══════════════════════════════════════════════════════════════════
       DATA TERDAFTAR SIRS (Section 3, tab SIRS)
       Dipindah dari ⚡sirs-actions.blade.php saat refactor unified.
       ═══════════════════════════════════════════════════════════════════ */
    public function muatDaftarTempatTidurTerdaftarSirs(bool $denganToast = true): void
    {
        $this->loadingSirs = true;
        $this->sirsError   = '';

        try {
            $respons  = $this->sirsGetTempaTidur()->getOriginalContent();
            $list = $respons['fasyankes'] ?? ($respons['response'] ?? ($respons['data'] ?? []));
            // GET juga mengembalikan tipe TT yang belum dipakai RS (id_t_tt kosong) — bukan data terdaftar.
            $this->sirsData = is_array($list)
                ? array_values(array_filter($list, fn ($tempatTidurSirs) => trim((string) ($tempatTidurSirs['id_t_tt'] ?? '')) !== ''))
                : [];

            $jumlah = count($this->sirsData);
            if (!$denganToast) {
                // dipanggil dari sinkron — toast hasil sinkron sudah cukup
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

    #[On('registrasi.openKelolaAplicaresSirs')]
    public function bersihkanRencanaSinkron(): void
    {
        $this->rencanaSinkron = [];
        $this->pilihanSinkron = [];
        $this->hasilSinkron = [];
        $this->rencanaSesuai = 0;
        $this->sudahSusunRencana = false;
    }

    /** Tarik ulang data SIRS lalu bandingkan per kamar dengan master kamar. Belum mengirim apa pun. */
    #[Authorize('master.kamar.ubah')]
    public function susunRencanaSinkron(): void
    {
        $this->bersihkanRencanaSinkron();
        $this->muatDaftarTempatTidurTerdaftarSirs();
        if ($this->sirsError !== '') {
            return;
        }
        $rencana = RencanaSinkronKamar::sirs($this->sirsData);
        $this->rencanaSinkron = $rencana['langkah'];
        $this->rencanaSesuai = $rencana['sesuai'];
        $this->pilihanSinkron = array_map(fn ($langkah) => $langkah['dicentang'], $rencana['langkah']);
        $this->sudahSusunRencana = true;
    }

    #[Authorize('master.kamar.ubah')]
    public function jalankanRencanaSinkron(): void
    {
        if (!$this->sudahSusunRencana || $this->hasilSinkron !== []) {
            return;
        }
        @set_time_limit(900);
        @ignore_user_abort(true);

        // Isi kiriman dihitung dari master TERKINI (jumlah bed / terpakai bisa berubah sejak rencana disusun).
        $kamarList = TempatTidurKamar::semuaKamar();
        $hasil = [];
        foreach ($this->rencanaSinkron as $indeks => $langkah) {
            if (!$langkah['bolehDipilih'] || empty($this->pilihanSinkron[$indeks])) {
                continue;
            }
            try {
                $hasil[$indeks] = $this->jalankanLangkahSirs($langkah, $kamarList);
            } catch (\Throwable $error) {
                $hasil[$indeks] = ['ok' => false, 'pesan' => $error->getMessage()];
            }
            usleep(200_000);   // jeda supaya tidak di-throttle SIRS
        }
        if ($hasil === []) {
            $this->dispatch('toast', type: 'warning', message: 'Tidak ada langkah yang dicentang.');
            return;
        }
        $this->hasilSinkron = $hasil;

        $gagal = count(array_filter($hasil, fn ($hasilLangkah) => !$hasilLangkah['ok']));
        $berhasil = count($hasil) - $gagal;
        $this->dispatch('toast', type: $gagal === 0 ? 'success' : ($berhasil === 0 ? 'error' : 'warning'),
            message: "Sinkron SIRS selesai: {$berhasil} berhasil" . ($gagal ? ", {$gagal} gagal" : '') . '.');
        $this->muatDaftarTempatTidurTerdaftarSirs(false);
        unset($this->pemetaanSirs, $this->rekapStatusSirs);
    }

    /** @return array{ok: bool, pesan: string} */
    private function jalankanLangkahSirs(array $langkah, array $kamarList): array
    {
        $data = $langkah['data'];
        if ($langkah['jenis'] === 'hapus') {
            return $this->hapusBarisSirs($data['idTTt']);
        }

        $kamar = $kamarList[$data['roomId']] ?? null;
        if ($kamar === null || !$kamar['aktif'] || $kamar['kapasitas'] < 1 || $kamar['idTtSirs'] === '') {
            return ['ok' => false, 'pesan' => 'Kamar berubah sejak rencana disusun (nonaktif / tanpa bed / tipe kosong) — susun ulang rencana.'];
        }
        if ($langkah['jenis'] === 'gantiKelas') {
            $hapusLama = $this->hapusBarisSirs($data['idTTtLama']);
            if (!$hapusLama['ok']) {
                return ['ok' => false, 'pesan' => 'Gagal menghapus baris tipe lama: ' . $hapusLama['pesan']];
            }
        }
        // tambah / gantiKelas: belum ada baris → POST; perbarui: PUT ke baris yang cocok
        $kamar['idTTtSirs'] = $langkah['jenis'] === 'perbarui' ? $data['idTTt'] : '';
        $hasil = $this->kirimTempatTidurSirs($kamar);

        return ['ok' => $hasil['ok'], 'pesan' => $hasil['pesan']];
    }

    /** @return array{ok: bool, pesan: string} — "tidak ditemukan" dihitung berhasil (sudah hilang) */
    private function hapusBarisSirs(string $idTTt): array
    {
        $pertama = $this->sirsHapusTempaTidur($idTTt)->getOriginalContent()['fasyankes'][0] ?? [];
        $pesan = (string) ($pertama['message'] ?? '-');
        $sudahHilang = str_contains($pesan, 'tidak ditemukan');
        if ((string) ($pertama['status'] ?? '') !== '200' && !$sudahHilang) {
            return ['ok' => false, 'pesan' => $pesan];
        }
        DB::table('rsmst_rooms')->where('sirs_id_t_tt', $idTTt)->update(['sirs_id_t_tt' => null]);

        return ['ok' => true, 'pesan' => $sudahHilang ? 'Sudah tidak ada di SIRS' : 'Dihapus'];
    }

};
?>

<div x-show="tab === 'sirs'" class="flex flex-col flex-1 overflow-hidden">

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

    {{-- SINKRONKAN dari master kamar per kamar (rencana → jalankan) --}}
    @include('pages.master.master-kamar.kelola-kamar.rencana-sinkron', [
        'namaSistem' => 'SIRS',
        'penjelasan' => 'SIRS per kamar — tiap kamar aktif ber-bed satu baris dengan tipe TT pilihan di Edit Kamar (mis. KRIS A/B/C); baris SIRS dicocokkan ke kamar lewat id_t_tt & nama kamar.',
    ])

    {{-- SECTION 3 — Data Terdaftar SIRS Online --}}
    <div class="flex-1 overflow-hidden flex flex-col">
        @unless ($sudahTarikSirs)
            <div class="px-5 py-3 bg-green-50/60 dark:bg-green-900/10 border-b border-green-100 dark:border-green-900/40 shrink-0">
                <div class="flex items-start gap-2 text-[11px] text-green-700 dark:text-green-300">
                    <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    <span>Klik <strong>Ambil Data SIRS</strong> di bawah untuk tarik daftar tempat tidur yang sudah terdaftar di Kemenkes. Untuk mendaftarkan / merapikan, pakai <strong>Sinkronkan dari Master Kamar</strong> di atas.</span>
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
                                                Pakai <strong>Sinkronkan dari Master Kamar</strong> di atas untuk mendaftarkan.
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
