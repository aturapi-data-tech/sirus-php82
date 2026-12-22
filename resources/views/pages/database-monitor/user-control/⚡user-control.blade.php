<?php

use Livewire\Component;
use Livewire\WithPagination;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\SATUSEHAT\PractitionerTrait;
use App\Support\CakupanIhsPetugas;

new class extends Component {
    use WithPagination, PractitionerTrait;

    public string $searchKeyword = '';
    public string $filterRole = '';
    public int $itemsPerPage = 10;

    /** 'sudah' / 'belum' = petugas non-dokter aktif dengan / tanpa IHS ('belum' = tautan Lengkapi di Mapping SATUSEHAT). */
    #[Url(as: 'ihs')]
    public string $filterIhs = '';

    public function updatedFilterIhs(): void
    {
        $this->resetPage();
    }

    public function updatedSearchKeyword(): void
    {
        $this->resetPage();
    }
    public function updatedItemsPerPage(): void
    {
        $this->resetPage();
    }
    public function updatedFilterRole(): void
    {
        $this->resetPage();
    }

    public function openCreate(): void
    {
        $this->dispatch('userControl.openCreate');
    }

    public function openEdit(int $userId): void
    {
        $this->dispatch('userControl.openEdit', userId: $userId);
    }

    public function openKasManage(int $userId): void
    {
        $this->dispatch('kasUserControl.openManage', userId: $userId);
    }

    public function requestDelete(int $userId): void
    {
        $this->dispatch('userControl.requestDelete', userId: $userId);
    }

    /* Toggle status aktif/nonaktif user langsung dari list. Nonaktif = tak bisa login.
       Guard: tidak boleh menonaktifkan akun sendiri (cegah lockout). */
    public function toggleActive(int $userId): void
    {
        if ($userId === (int) auth()->id()) {
            $this->dispatch('toast', type: 'error', message: 'Tidak bisa menonaktifkan akun sendiri.');
            return;
        }

        $user = DB::table('users')->select('active_status', 'myuser_name')->where('id', $userId)->first();
        if (!$user) {
            $this->dispatch('toast', type: 'error', message: 'User tidak ditemukan.');
            return;
        }

        $new = ((string) ($user->active_status ?? '1')) === '1' ? '0' : '1';
        DB::table('users')->where('id', $userId)->update([
            'active_status' => $new,
            'updated_at' => DB::raw('SYSDATE'),
        ]);

        CakupanIhsPetugas::lupakan();

        $this->dispatch('toast', type: 'success', message: 'User ' . ($user->myuser_name ?? '') . ' → ' . ($new === '1' ? 'Aktif' : 'Nonaktif') . '.');
    }

    #[On('refresh-after-user-control.saved')]
    public function refreshAfterSaved(): void
    {
        $this->resetPage();
    }

    #[Computed]
    public function baseQuery()
    {
        $searchKeyword = trim($this->searchKeyword);

        $query = DB::table('users as u')
            ->leftJoin('immst_employers as e', 'u.emp_id', '=', 'e.emp_id')
            ->select('u.id', 'u.myuser_code', 'u.myuser_name', 'u.email', 'u.myuser_sip', 'u.myuser_nik', 'u.myuser_ihs', 'u.myuser_profesi', 'u.myuser_ttd_image', 'u.emp_id', 'e.emp_name', 'u.active_status', DB::raw("TO_CHAR(u.created_at, 'dd/mm/yyyy HH24:MI:SS') as created_at"))
            ->orderBy('u.myuser_name', 'asc');

        if ($this->filterRole !== '') {
            $query->whereIn('u.id', function ($sub) {
                $sub->select('model_id')->from('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')->where('roles.name', $this->filterRole);
            });
        }

        if (in_array($this->filterIhs, ['sudah', 'belum'], true)) {
            $query
                ->where('u.active_status', '1')
                ->whereIn('u.myuser_profesi', CakupanIhsPetugas::PROFESI)
                ->whereRaw($this->filterIhs === 'sudah' ? 'TRIM(u.myuser_ihs) IS NOT NULL' : 'TRIM(u.myuser_ihs) IS NULL');
        }

        if ($searchKeyword !== '') {
            $upper = mb_strtoupper($searchKeyword);
            $query->where(function ($q) use ($upper, $searchKeyword) {
                if (ctype_digit($searchKeyword)) {
                    $q->orWhere('u.id', $searchKeyword);
                }
                $q->orWhereRaw('UPPER(u.myuser_name) LIKE ?', ["%{$upper}%"])
                    ->orWhereRaw('UPPER(u.email) LIKE ?', ["%{$upper}%"])
                    ->orWhereRaw('UPPER(u.myuser_code) LIKE ?', ["%{$upper}%"]);
            });
        }

        return $query;
    }

    /** Teks jumlah di pilihan saringan IHS; kosong bila ringkasannya gagal dihitung. */
    #[Computed]
    public function jumlahPetugasIhs(): array
    {
        $ringkasan = CakupanIhsPetugas::ringkasan();

        return [
            'sudah' => $ringkasan ? " ({$ringkasan['berkode']})" : '',
            'belum' => $ringkasan ? ' (' . ($ringkasan['total'] - $ringkasan['berkode']) . ')' : '',
        ];
    }

    #[Computed]
    public function allRoles(): array
    {
        return DB::table('roles')->where('guard_name', 'web')->orderBy('name')->pluck('name')->all();
    }

    #[Computed]
    public function rows()
    {
        $users = $this->baseQuery()->paginate($this->itemsPerPage);

        foreach ($users as $user) {
            $user->role_list = DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')->where('model_has_roles.model_id', $user->id)->pluck('roles.name')->all();

            $user->kas_count = DB::table('user_kas')->where('user_id', $user->id)->count();
        }

        return $users;
    }

    public function toggleRole(int $userId, string $roleName): void
    {
        $user = \App\Models\User::find($userId);
        if (!$user) {
            $this->dispatch('toast', type: 'error', message: 'User tidak ditemukan.');
            return;
        }

        if ($user->hasRole($roleName)) {
            $user->removeRole($roleName);
            $this->dispatch('toast', type: 'info', message: "Role {$roleName} dicabut.");
        } else {
            $user->assignRole($roleName);
            $this->dispatch('toast', type: 'success', message: "Role {$roleName} diberikan.");
        }

        $this->dispatch('refresh-after-user-control.saved');
    }

    /* -------------------------
     | Ambil IHS massal: user aktif ber-NIK 16 digit yang IHS-nya kosong. Pola Master Pasien:
     | antrean & laporan di Cache, tiap putaran dipicu wire:poll dan dibatasi waktunya.
     | Hanya mencari (nakes tidak bisa didaftarkan lewat API) dan hanya mengisi IHS yang kosong.
     * ------------------------- */
    private const IHS_DETIK_PER_PUTARAN = 15;
    public const IHS_BATAS_STAGING = 5;
    /** Galat beruntun sebanyak ini = SATUSEHAT sedang bermasalah, proses dihentikan. */
    private const IHS_BATAS_GALAT_BERUNTUN = 3;
    public const IHS_LABEL = [
        'terisi' => 'IHS terisi',
        'tidak_ditemukan' => 'Tidak terdaftar',
        'ganda' => 'Lebih dari satu IHS',
        'dilewati' => 'Dilewati',
        'gagal' => 'Gagal',
    ];

    public bool $ihsBerjalan = false;
    public int $ihsTotal = 0;
    public int $ihsSelesai = 0;
    public array $ihsRekap = [];

    public function ihsDiStaging(): bool
    {
        return str_contains((string) config('satusehat.base_url'), '-stg');
    }

    private function kunciIhs(string $bagian): string
    {
        return 'ihs-user-massal.' . auth()->id() . '.' . $bagian;
    }

    private function queryUserBelumIhs()
    {
        return DB::table('users')
            ->where('active_status', '1')
            ->whereRaw('TRIM(myuser_ihs) IS NULL')
            ->whereRaw("REGEXP_LIKE(TRIM(myuser_nik), '^[0-9]{16}$')");
    }

    #[Computed]
    public function jumlahUserBelumIhs(): int
    {
        return $this->queryUserBelumIhs()->count();
    }

    public function mulaiAmbilIhs(): void
    {
        if ($this->ihsBerjalan) {
            return;
        }

        // Apoteker dulu: IHS mereka wajib untuk kirim Telaah Resep.
        $antrean = $this->queryUserBelumIhs()
            ->orderByRaw("CASE WHEN myuser_profesi = 'Apoteker' THEN 0 ELSE 1 END")
            ->orderBy('myuser_name')
            ->pluck('id')
            ->all();

        if ($antrean === []) {
            $this->dispatch('toast', type: 'info', message: 'Tidak ada user aktif ber-NIK yang IHS-nya kosong.');
            return;
        }

        if ($this->ihsDiStaging()) {
            $antrean = array_slice($antrean, 0, self::IHS_BATAS_STAGING);
        }

        Cache::put($this->kunciIhs('antrean'), $antrean, now()->addHours(6));
        Cache::put($this->kunciIhs('laporan'), [], now()->addHours(6));
        Cache::forget($this->kunciIhs('galat'));
        $this->ihsTotal = count($antrean);
        $this->ihsSelesai = 0;
        $this->ihsRekap = [];
        $this->ihsBerjalan = true;
    }

    public function hentikanAmbilIhs(): void
    {
        $this->ihsBerjalan = false;
        Cache::forget($this->kunciIhs('antrean'));
    }

    public function putaranAmbilIhs(): void
    {
        if (!$this->ihsBerjalan) {
            return;
        }

        // Poll berikutnya bisa datang saat putaran ini belum selesai: yang kedua langsung pulang.
        $kunci = Cache::lock($this->kunciIhs('kunci'), self::IHS_DETIK_PER_PUTARAN + 45);
        if (!$kunci->get()) {
            return;
        }

        try {
            $antrean = Cache::get($this->kunciIhs('antrean'), []);
            $laporan = Cache::get($this->kunciIhs('laporan'), []);
            $galatBeruntun = (int) Cache::get($this->kunciIhs('galat'), 0);
            $mulai = microtime(true);

            while ($antrean !== [] && microtime(true) - $mulai < self::IHS_DETIK_PER_PUTARAN) {
                $entriLaporan = $this->ambilIhsSatuUser((int) array_shift($antrean));
                $status = $entriLaporan['status'];
                $laporan[] = $entriLaporan;
                $this->ihsSelesai++;
                $this->ihsRekap[$status] = ($this->ihsRekap[$status] ?? 0) + 1;

                $galatBeruntun = $status === 'gagal' ? $galatBeruntun + 1 : 0;
                if ($galatBeruntun >= self::IHS_BATAS_GALAT_BERUNTUN) {
                    $antrean = [];
                    $this->dispatch('toast', type: 'error', message: 'SATUSEHAT sedang bermasalah, Ambil IHS dihentikan. Yang sudah terisi tetap tersimpan; coba lagi nanti.');
                }
            }

            Cache::put($this->kunciIhs('antrean'), $antrean, now()->addHours(6));
            Cache::put($this->kunciIhs('laporan'), $laporan, now()->addHours(6));
            Cache::put($this->kunciIhs('galat'), $galatBeruntun, now()->addHours(6));
            $this->ihsBerjalan = $antrean !== [];
            CakupanIhsPetugas::lupakan();
        } finally {
            $kunci->release();
        }
    }

    /** @return array{userId: int, nama: string, status: string, pesan: string} */
    private function ambilIhsSatuUser(int $userId): array
    {
        $user = $this->queryUserBelumIhs()->where('id', $userId)->first(['id', 'myuser_name', 'myuser_nik']);
        if (!$user) {
            return ['userId' => $userId, 'nama' => '#' . $userId, 'status' => 'dilewati', 'pesan' => 'Data user sudah berubah.'];
        }

        $laporkan = fn(string $status, string $pesan): array => [
            'userId' => $userId,
            'nama' => (string) $user->myuser_name,
            'status' => $status,
            'pesan' => $pesan,
        ];

        try {
            $this->initializeSatuSehat();
            $nakesList = collect($this->searchPractitioner(['nik' => trim((string) $user->myuser_nik)])['entry'] ?? [])
                ->pluck('resource')
                ->filter(fn($nakes) => !empty($nakes['id']))
                ->unique('id')
                ->values();

            if ($nakesList->isEmpty()) {
                return $laporkan('tidak_ditemukan', 'Tidak ada nakes dengan NIK ini. Periksa NIK-nya, atau daftarkan di SISDMK/SATUSEHAT.');
            }
            if ($nakesList->count() > 1) {
                return $laporkan('ganda', 'SATUSEHAT mengembalikan ' . $nakesList->count() . ' IHS. Isi lewat Edit user.');
            }

            $nakes = $nakesList->first();
            $namaNakes = trim((string) ($nakes['name'][0]['text'] ?? '')) ?: '(nama tidak dikirim)';

            // Syarat diulang saat menulis: isian petugas lain di tengah proses tidak ditimpa.
            $jumlahTersimpan = $this->queryUserBelumIhs()
                ->where('id', $userId)
                ->where('myuser_nik', $user->myuser_nik)
                ->update(['myuser_ihs' => (string) $nakes['id'], 'updated_at' => DB::raw('SYSDATE')]);

            return $jumlahTersimpan === 1
                ? $laporkan('terisi', "Nama di SATUSEHAT: {$namaNakes}")
                : $laporkan('dilewati', 'Data user sudah berubah.');
        } catch (\Throwable $exception) {
            return $laporkan('gagal', mb_substr($exception->getMessage(), 0, 200));
        }
    }

    /** Hasil proses terakhir per user, yang perlu dibereskan lebih dulu. */
    #[Computed]
    public function ihsLaporan(): array
    {
        return collect(Cache::get($this->kunciIhs('laporan'), []))
            ->sortBy(fn(array $entriLaporan) => $entriLaporan['status'] === 'terisi' ? 1 : 0)
            ->values()
            ->all();
    }

    protected function rolePalette(string $role): string
    {
        return match ($role) {
            'Tu' => 'gray',
            'Dokter' => 'emerald',
            'Apoteker' => 'amber',
            'Admin' => 'red',
            'Perawat' => 'blue',
            'Mr' => 'violet',
            'Gizi' => 'teal',
            'Casemix' => 'pink',
            default => $this->hashPalette($role),
        };
    }

    protected function hashPalette(string $role): string
    {
        $palettes = ['orange', 'yellow', 'lime', 'green', 'cyan', 'sky', 'indigo', 'purple', 'fuchsia', 'rose'];
        return $palettes[abs(crc32($role)) % count($palettes)];
    }

    public function roleBadgeClass(string $role): string
    {
        $base = 'inline-flex items-center px-2 py-0.5 rounded text-xs font-medium';
        $color = match ($this->rolePalette($role)) {
            'gray' => 'bg-surface-soft text-body dark:bg-gray-800 dark:text-gray-200',
            'emerald' => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/30 dark:text-emerald-200',
            'amber' => 'bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-200',
            'red' => 'bg-red-100 text-red-800 dark:bg-red-900/30 dark:text-red-200',
            'blue' => 'bg-blue-100 text-blue-800 dark:bg-blue-900/30 dark:text-blue-200',
            'violet' => 'bg-violet-100 text-violet-800 dark:bg-violet-900/30 dark:text-violet-200',
            'teal' => 'bg-teal-100 text-teal-800 dark:bg-teal-900/30 dark:text-teal-200',
            'pink' => 'bg-pink-100 text-pink-800 dark:bg-pink-900/30 dark:text-pink-200',
            'orange' => 'bg-orange-100 text-orange-800 dark:bg-orange-900/30 dark:text-orange-200',
            'yellow' => 'bg-yellow-100 text-yellow-800 dark:bg-yellow-900/30 dark:text-yellow-200',
            'lime' => 'bg-lime-100 text-lime-800 dark:bg-lime-900/30 dark:text-lime-200',
            'green' => 'bg-green-100 text-green-800 dark:bg-green-900/30 dark:text-green-200',
            'cyan' => 'bg-cyan-100 text-cyan-800 dark:bg-cyan-900/30 dark:text-cyan-200',
            'sky' => 'bg-sky-100 text-sky-800 dark:bg-sky-900/30 dark:text-sky-200',
            'indigo' => 'bg-indigo-100 text-indigo-800 dark:bg-indigo-900/30 dark:text-indigo-200',
            'purple' => 'bg-purple-100 text-purple-800 dark:bg-purple-900/30 dark:text-purple-200',
            'fuchsia' => 'bg-fuchsia-100 text-fuchsia-800 dark:bg-fuchsia-900/30 dark:text-fuchsia-200',
            'rose' => 'bg-rose-100 text-rose-800 dark:bg-rose-900/30 dark:text-rose-200',
            default => 'bg-slate-100 text-slate-800 dark:bg-slate-800 dark:text-slate-200',
        };
        return "{$base} {$color}";
    }

    public function roleDropdownActiveClass(string $role): string
    {
        return match ($this->rolePalette($role)) {
            'gray' => 'text-body dark:text-gray-300',
            'emerald' => 'text-emerald-700 dark:text-emerald-400',
            'amber' => 'text-amber-700 dark:text-amber-400',
            'red' => 'text-red-700 dark:text-red-400',
            'blue' => 'text-blue-700 dark:text-blue-400',
            'violet' => 'text-violet-700 dark:text-violet-400',
            'teal' => 'text-teal-700 dark:text-teal-400',
            'pink' => 'text-pink-700 dark:text-pink-400',
            'orange' => 'text-orange-700 dark:text-orange-400',
            'yellow' => 'text-yellow-700 dark:text-yellow-400',
            'lime' => 'text-lime-700 dark:text-lime-400',
            'green' => 'text-green-700 dark:text-green-400',
            'cyan' => 'text-cyan-700 dark:text-cyan-400',
            'sky' => 'text-sky-700 dark:text-sky-400',
            'indigo' => 'text-indigo-700 dark:text-indigo-400',
            'purple' => 'text-purple-700 dark:text-purple-400',
            'fuchsia' => 'text-fuchsia-700 dark:text-fuchsia-400',
            'rose' => 'text-rose-700 dark:text-rose-400',
            default => 'text-body dark:text-gray-300',
        };
    }

    public function roleFilterDotClass(string $role): string
    {
        return match ($this->rolePalette($role)) {
            'gray' => 'bg-gray-400',
            'emerald' => 'bg-emerald-500',
            'amber' => 'bg-amber-500',
            'red' => 'bg-red-500',
            'blue' => 'bg-blue-500',
            'violet' => 'bg-violet-500',
            'teal' => 'bg-teal-500',
            'pink' => 'bg-pink-500',
            'orange' => 'bg-orange-500',
            'yellow' => 'bg-yellow-500',
            'lime' => 'bg-lime-500',
            'green' => 'bg-green-500',
            'cyan' => 'bg-cyan-500',
            'sky' => 'bg-sky-500',
            'indigo' => 'bg-indigo-500',
            'purple' => 'bg-purple-500',
            'fuchsia' => 'bg-fuchsia-500',
            'rose' => 'bg-rose-500',
            default => 'bg-gray-400',
        };
    }
};
?>

<div>

    <x-page-title
        title="User Control"
        subtitle="Kelola user, hak akses, & akun kas" />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-2 pb-6">

            {{-- TOOLBAR --}}
            <div
                class="sticky z-30 px-4 py-3 bg-surface-soft border-b border-hairline top-20 dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">

                    {{-- Kiri: search --}}
                    <div class="flex flex-wrap items-end gap-2">
                        <div class="w-full lg:w-72">
                            <x-input-label for="searchKeyword" value="Cari User" class="sr-only" />
                            <x-text-input id="searchKeyword" type="text"
                                wire:model.live.debounce.300ms="searchKeyword" placeholder="Cari kode / nama / email..."
                                class="block w-full" />
                        </div>
                    </div>

                    {{-- Kanan: filter IHS + per halaman + aksi --}}
                    <div class="flex flex-wrap items-center justify-end gap-2">
                        <div class="w-60">
                            <x-select-input wire:model.live="filterIhs" aria-label="Filter IHS">
                                <option value="">Semua user</option>
                                <option value="sudah">Petugas sudah IHS{{ $this->jumlahPetugasIhs['sudah'] }}</option>
                                <option value="belum">Petugas belum IHS{{ $this->jumlahPetugasIhs['belum'] }}</option>
                            </x-select-input>
                        </div>
                        <div class="w-28">
                            <x-input-label for="itemsPerPage" value="Per halaman" class="sr-only" />
                            <x-select-input id="itemsPerPage" wire:model.live="itemsPerPage">
                                <option value="5">5</option>
                                <option value="10">10</option>
                                <option value="25">25</option>
                                <option value="50">50</option>
                                <option value="100">100</option>
                            </x-select-input>
                        </div>
                        @if ($ihsBerjalan)
                            <x-danger-button type="button" wire:click="hentikanAmbilIhs"><x-ikon nama="hentikan" /> Hentikan Ambil IHS</x-danger-button>
                        @else
                            <x-confirm-button variant="secondary" action="mulaiAmbilIhs()" title="Ambil IHS Massal"
                                message="Cari IHS di SATUSEHAT untuk {{ $this->jumlahUserBelumIhs }} user aktif yang NIK-nya terisi dan IHS-nya kosong? IHS yang ditemukan langsung tersimpan."
                                confirmText="Ya, lanjutkan" cancelText="Batal">
                                <x-ikon nama="muat-ulang" /> Ambil IHS Massal ({{ $this->jumlahUserBelumIhs }})
                            </x-confirm-button>
                        @endif
                        {{-- ✅ Tambah: x-primary-button --}}
                        <x-primary-button type="button" wire:click="openCreate">
                            <x-ikon nama="tambah" />
                            Tambah User
                        </x-primary-button>
                    </div>
                </div>

                {{-- Filter role pill --}}
                <div class="flex flex-wrap gap-1.5 mt-3">
                    <button type="button" wire:click="$set('filterRole', '')"
                        class="inline-flex items-center px-2.5 py-1 rounded-lg text-xs font-medium transition border
                            {{ $filterRole === ''
                                ? 'bg-gray-800 text-white border-gray-800 dark:bg-gray-200 dark:text-gray-900 dark:border-gray-200'
                                : 'bg-canvas text-muted border-hairline hover:border-gray-400 dark:bg-gray-900 dark:text-gray-400 dark:border-gray-700 dark:hover:border-gray-500' }}">
                        Semua
                    </button>
                    @foreach ($this->allRoles as $role)
                        <button type="button" wire:click="$set('filterRole', '{{ $role }}')"
                            class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-xs font-medium transition border
                                {{ $filterRole === $role
                                    ? $this->roleBadgeClass($role) . ' border-transparent ring-2 ring-offset-1 ring-current'
                                    : 'bg-canvas text-muted border-hairline hover:border-gray-400 dark:bg-gray-900 dark:text-gray-400 dark:border-gray-700 dark:hover:border-gray-500' }}">
                            <span
                                class="w-1.5 h-1.5 rounded-full shrink-0 {{ $this->roleFilterDotClass($role) }}"></span>
                            {{ $role }}
                        </button>
                    @endforeach
                </div>

                {{-- Indikator filter aktif --}}
                @if ($filterRole !== '')
                    <div class="flex items-center gap-2 mt-2">
                        <span class="text-xs text-muted dark:text-gray-400">Menampilkan role:</span>
                        <span class="{{ $this->roleBadgeClass($filterRole) }}">{{ $filterRole }}</span>
                        <button type="button" wire:click="$set('filterRole', '')"
                            class="text-xs text-muted-soft hover:text-muted dark:hover:text-gray-200 transition">
                            ✕ hapus filter
                        </button>
                    </div>
                @endif
            </div>

            {{-- Hasil Ambil IHS massal --}}
            @if ($ihsTotal > 0)
                <div class="px-4 py-3 mt-3 border rounded-xl bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700"
                    @if ($ihsBerjalan) wire:poll.1s="putaranAmbilIhs" @endif>
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-body dark:text-gray-300">
                        <span class="font-semibold text-ink dark:text-gray-100">Ambil IHS massal: {{ $ihsSelesai }} dari {{ $ihsTotal }} user</span>
                        @if ($ihsBerjalan) <x-loading /> @endif
                        @foreach ($ihsRekap as $status => $jumlah)
                            <span class="text-muted">{{ $this::IHS_LABEL[$status] ?? $status }}: {{ $jumlah }}</span>
                        @endforeach
                        @if ($this->ihsDiStaging())
                            <span class="font-semibold text-amber-700">Mode staging: dibatasi {{ $this::IHS_BATAS_STAGING }} user.</span>
                        @endif
                    </div>

                    @if (!$ihsBerjalan && $this->ihsLaporan !== [])
                        <details class="mt-2 text-sm">
                            <summary class="cursor-pointer text-brand">Lihat hasil per user (cocokkan namanya dengan nama di SATUSEHAT)</summary>
                            <ul class="mt-2 space-y-1 overflow-y-auto max-h-48">
                                @foreach ($this->ihsLaporan as $entriLaporan)
                                    <li wire:key="ihs-laporan-{{ $entriLaporan['userId'] }}">
                                        {{ $entriLaporan['nama'] }}:
                                        <span class="font-semibold">{{ $this::IHS_LABEL[$entriLaporan['status']] ?? $entriLaporan['status'] }}</span>.
                                        <span class="text-muted">{{ $entriLaporan['pesan'] }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        </details>
                    @endif
                </div>
            @endif

            {{-- TABLE --}}
            <div
                class="mt-4 flex flex-col flex-1 min-h-0 bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                    <table class="w-full min-w-full text-sm border-separate border-spacing-y-3 -mt-3 table-fixed">
                        <thead
                            class="sticky top-0 z-10 text-muted bg-surface-card dark:bg-gray-800 dark:text-gray-200 [&_th]:bg-surface-card dark:[&_th]:bg-gray-800">
                            <tr class="text-left text-xs font-semibold tracking-wide uppercase">
                                <th class="px-5 py-3 w-[26%]">User</th>
                                <th class="px-5 py-3 w-[26%]">Setup</th>
                                <th class="px-5 py-3 w-[14%]">Role</th>
                                <th class="px-5 py-3 w-[34%]">Aksi & Status</th>
                            </tr>
                        </thead>
                        <tbody class="text-body dark:text-gray-200">
                            @forelse($this->rows as $row)
                                @php
                                    $allRoles = $this->allRoles;
                                    $userRoles = $row->role_list ?? [];
                                    $isAktif = (string) ($row->active_status ?? '1') === '1';
                                @endphp
                                <tr wire:key="user-row-{{ $row->id }}"
                                    class="transition rounded-2xl shadow-sm ring-1 ring-hairline dark:ring-gray-700
                                    {{ $isAktif
                                        ? 'bg-canvas dark:bg-gray-900 hover:shadow-lg hover:bg-surface-soft dark:hover:bg-gray-800'
                                        : 'bg-error/5 dark:bg-red-900/10 hover:bg-error/10 dark:hover:bg-red-900/20 border-l-4 border-error' }}">

                                    {{-- USER — identitas dasar (nama, email) + TTD; "Dibuat" rata bawah --}}
                                    <td class="px-5 py-4 rounded-l-2xl">
                                        <div class="flex justify-between h-full gap-4">
                                            <div class="flex flex-col justify-between min-w-0">
                                                <div>
                                                    <div class="text-lg font-semibold text-brand dark:text-white">{{ $row->myuser_name ?? '-' }}</div>
                                                    <div class="mt-0.5 text-sm font-semibold break-all text-body dark:text-gray-300">{{ $row->email ?? '-' }}</div>
                                                </div>
                                                <div class="pt-3 ds-caption text-muted-soft">Dibuat {{ $row->created_at ?? '-' }}</div>
                                            </div>

                                            {{-- TTD (besar, di samping) — dua format kolom diselesaikan App\Support\TtdUser. --}}
                                            @if ($row->myuser_ttd_image)
                                                <img src="{{ \App\Support\TtdUser::url($row->myuser_ttd_image) }}"
                                                    class="self-start w-auto border rounded-lg h-16 border-hairline dark:border-gray-600 shrink-0 bg-white" alt="TTD">
                                            @endif
                                        </div>
                                    </td>

                                    {{-- SETUP / INTEGRASI — data penghubung user ke master & transaksi (bukan identitas biasa) --}}
                                    <td class="px-5 py-4 align-top">
                                        <dl class="space-y-1">
                                            <div class="flex gap-2">
                                                <dt class="w-20 pt-0.5 shrink-0 ds-caption-up text-muted-soft">Kode</dt>
                                                <dd class="ds-td-token dark:text-gray-200">{{ $row->myuser_code ?? '-' }}</dd>
                                            </div>
                                            <div class="flex gap-2">
                                                <dt class="w-20 pt-0.5 shrink-0 ds-caption-up text-muted-soft">Karyawan</dt>
                                                <dd class="ds-caption text-body dark:text-gray-300">{{ $row->emp_id ? ($row->emp_name ?? ('EMP ' . $row->emp_id)) : '—' }}</dd>
                                            </div>
                                            <div class="flex gap-2">
                                                <dt class="w-20 pt-0.5 shrink-0 ds-caption-up text-muted-soft">SIP</dt>
                                                <dd class="ds-caption text-body dark:text-gray-300">{{ $row->myuser_sip ?: '—' }}</dd>
                                            </div>
                                            <div class="flex gap-2">
                                                <dt class="w-20 pt-0.5 shrink-0 ds-caption-up text-muted-soft">IHS</dt>
                                                <dd class="font-mono ds-caption text-body dark:text-gray-300">
                                                    {{ $row->myuser_ihs ?: '—' }}
                                                    @if ($filterIhs === 'belum' && trim((string) $row->myuser_nik) === '')
                                                        <span class="ml-1 font-sans text-red-600 dark:text-red-400">NIK belum diisi</span>
                                                    @endif
                                                </dd>
                                            </div>
                                            <div class="flex gap-2">
                                                <dt class="w-20 pt-0.5 shrink-0 ds-caption-up text-muted-soft">Profesi</dt>
                                                <dd>
                                                    @if (!empty($row->myuser_profesi))
                                                        <span class="{{ $this->roleBadgeClass($row->myuser_profesi) }}">{{ $row->myuser_profesi }}</span>
                                                    @else
                                                        <span class="ds-caption text-muted-soft">—</span>
                                                    @endif
                                                </dd>
                                            </div>
                                        </dl>
                                        <p class="mt-2 text-[11px] leading-snug text-muted-soft">
                                            🔗 <b>Kode</b> = kaitan master dokter · <b>Karyawan</b> = atribusi transaksi (emp_id) ·
                                            <b>SIP/Profesi</b> = dokter &amp; TTD CPPT/SBAR · <b>IHS</b> = PPA nakes non-dokter di SATUSEHAT
                                        </p>
                                    </td>

                                    {{-- Role — badge berwarna + dropdown --}}
                                    <td class="px-5 py-4 align-top">
                                        <div class="relative" x-data="{ open: false }">
                                            <button type="button" @click="open = !open" @click.outside="open = false"
                                                class="flex items-center gap-1.5 group">
                                                <div class="flex flex-wrap gap-1">
                                                    @if (count($userRoles) > 0)
                                                        @foreach ($userRoles as $r)
                                                            <span
                                                                class="{{ $this->roleBadgeClass($r) }}">{{ $r }}</span>
                                                        @endforeach
                                                    @else
                                                        <span class="text-xs italic text-muted-soft">Belum ada</span>
                                                    @endif
                                                </div>
                                                <svg class="w-3.5 h-3.5 text-gray-300 group-hover:text-brand-green dark:group-hover:text-brand-lime shrink-0 transition"
                                                    fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round"
                                                        stroke-width="2"
                                                        d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                                                </svg>
                                            </button>

                                            <div x-show="open" x-transition:enter="transition ease-out duration-100"
                                                x-transition:enter-start="opacity-0 scale-95"
                                                x-transition:enter-end="opacity-100 scale-100"
                                                x-transition:leave="transition ease-in duration-75"
                                                x-transition:leave-start="opacity-100 scale-100"
                                                x-transition:leave-end="opacity-0 scale-95"
                                                class="absolute left-0 z-50 mt-1 w-48 bg-canvas border border-hairline rounded-xl shadow-lg dark:bg-gray-900 dark:border-gray-700"
                                                style="display: none;">
                                                <div class="px-3 py-2 border-b border-hairline-soft dark:border-gray-800">
                                                    <p
                                                        class="text-[10px] font-semibold uppercase tracking-wide text-muted-soft">
                                                        Kelola Role</p>
                                                </div>
                                                <ul class="py-1">
                                                    @foreach ($allRoles as $role)
                                                        @php $active = in_array($role, $userRoles); @endphp
                                                        <li>
                                                            {{-- ✅ Toggle role: raw <button> (inline list item) --}}
                                                            <button type="button"
                                                                wire:click="toggleRole({{ $row->id }}, '{{ $role }}')"
                                                                @click="open = false"
                                                                class="flex items-center w-full gap-2 px-3 py-1.5 text-sm transition
                                                                    hover:bg-surface-soft dark:hover:bg-gray-800
                                                                    {{ $active ? 'font-semibold ' . $this->roleDropdownActiveClass($role) : 'text-muted dark:text-gray-400' }}">
                                                                @if ($active)
                                                                    <span
                                                                        class="{{ $this->roleBadgeClass($role) }} !px-1.5 !py-0 text-[10px]">✓</span>
                                                                @else
                                                                    <span
                                                                        class="w-5 h-5 flex items-center justify-center">
                                                                        <span
                                                                            class="w-1.5 h-1.5 rounded-full bg-gray-300 dark:bg-gray-600"></span>
                                                                    </span>
                                                                @endif
                                                                {{ $role }}
                                                            </button>
                                                        </li>
                                                    @endforeach
                                                </ul>
                                            </div>
                                        </div>
                                    </td>

                                    {{-- Aksi + Status (digabung 1 kolom) --}}
                                    <td class="px-5 py-4 align-top rounded-r-2xl">
                                        {{-- Satu baris: status → aksi → Hapus di ujung kanan (dijauhkan
                                             supaya tak tersalah klik). Tombol diringkas (!px-3) khusus di sel ini. --}}
                                        <div class="flex flex-wrap items-center gap-2">
                                            {{-- Status akun — toggle Aktif/Nonaktif --}}
                                            <x-toggle wire:key="toggle-active-{{ $row->id }}-{{ (string) ($row->active_status ?? '1') }}"
                                                :current="(string) ($row->active_status ?? '1')" trueValue="1" falseValue="0"
                                                wireClick="toggleActive({{ $row->id }})">
                                                {{ (string) ($row->active_status ?? '1') === '1' ? 'Aktif' : 'Nonaktif' }}
                                            </x-toggle>

                                            <x-secondary-button type="button" class="!px-3"
                                                wire:click="openEdit({{ $row->id }})">
                                                <x-ikon nama="ubah" />
                                                Edit User
                                            </x-secondary-button>

                                            {{-- Kelola Kas: mati bila EMP ID kosong & belum punya kas; yang sudah
                                                 punya kas tetap bisa dibuka untuk mencabut. --}}
                                            <x-secondary-button type="button" class="!px-3"
                                                :disabled="!$row->emp_id && $row->kas_count == 0"
                                                :title="!$row->emp_id && $row->kas_count == 0 ? 'Isi EMP ID dulu lewat Edit User' : null"
                                                wire:click="openKasManage({{ $row->id }})">
                                                <x-ikon nama="dokumen" />
                                                Kelola Kas
                                                @if ($row->kas_count > 0)
                                                    <span
                                                        class="ml-1 px-1.5 py-0.5 rounded-full text-[10px] font-bold bg-brand-green text-white dark:bg-brand-lime dark:text-gray-900">
                                                        {{ $row->kas_count }}
                                                    </span>
                                                @endif
                                            </x-secondary-button>

                                            <div class="pl-3 ml-auto border-l border-hairline dark:border-gray-700">
                                                <x-confirm-button variant="danger" class="!px-3" :action="'requestDelete(' . $row->id . ')'" title="Hapus User"
                                                    message="Yakin hapus user {{ $row->myuser_name }}? Semua data terkait termasuk akses kas akan dihapus."
                                                    confirmText="Ya, hapus" cancelText="Batal">
                                                    <x-ikon nama="hapus" />
                                                    Hapus
                                                </x-confirm-button>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <x-baris-kosong :kolom="4">
                                    @if ($filterRole !== '')
                                    Tidak ada user dengan role
                                    <span
                                    class="{{ $this->roleBadgeClass($filterRole) }}">{{ $filterRole }}</span>.
                                    @else
                                    Data user belum ada.
                                    @endif
                                </x-baris-kosong>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <div
                    class="sticky bottom-0 z-10 px-4 py-3 bg-canvas border-t border-hairline rounded-b-2xl dark:bg-gray-900 dark:border-gray-700">
                    {{ $this->rows->links() }}
                </div>
            </div>

            {{-- Modals --}}
            <livewire:pages::database-monitor.user-control.user-control-actions wire:key="user-control-actions" />

            <livewire:pages::database-monitor.user-control.kas-user-control.kas-user-control-actions
                wire:key="kas-user-control-actions" />

        </div>
    </div>
</div>
