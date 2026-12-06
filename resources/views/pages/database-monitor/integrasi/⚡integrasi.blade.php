<?php
// Sistem → Pengaturan Integrasi: koneksi ke aplikasi LUAR (BPJS, SATUSEHAT, iDRG, SIRS, DINKES, Orthanc, Mindray)
// diatur dari layar, disimpan di RSMST_INTEGRASIS dan menimpa .env. Logika: App\Support\Integrasi\{KatalogIntegrasi,
// PengaturanIntegrasi}. Pola sama dengan SIKLIK.
//
// Rahasia (password, secret key) TIDAK PERNAH dikirim ke browser: layar hanya menampilkan "terisi/kosong"; kolom
// isiannya kosong dan baru disimpan bila diketik. Kunci config mengandung titik, jadi isian memakai kunci berkode
// (titik → '__') supaya wire:model tak membacanya sebagai jalur bersarang.

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Computed;
use Illuminate\Support\Facades\DB;
use App\Support\Integrasi\KatalogIntegrasi;
use App\Support\Integrasi\PengaturanIntegrasi;

new class extends Component {
    /** kunci berkode => nilai isian (rahasia selalu mulai kosong) */
    public array $isian = [];

    /** Hasil tes koneksi terakhir per grup: ['ok' => bool, 'pesan' => string] */
    public array $hasilTes = [];

    public function mount(): void
    {
        $this->muatIsian();
    }

    private static function kode(string $kunci): string
    {
        return str_replace('.', '__', $kunci);
    }

    private function muatIsian(): void
    {
        $this->isian = [];
        foreach (KatalogIntegrasi::kolom() as $kunci => $def) {
            $nilai = config($kunci);
            $this->isian[self::kode($kunci)] = match ($def['tipe']) {
                'rahasia' => '',
                'bool' => filter_var($nilai, FILTER_VALIDATE_BOOL) ? '1' : '0',
                default => $nilai === null ? '' : (string) $nilai,
            };
        }
    }

    private function namaUser(): string
    {
        $user = auth()->user();

        return (string) ($user->myuser_name ?? $user->name ?? $user->id);
    }

    #[Computed]
    public function tabelAda(): bool
    {
        return PengaturanIntegrasi::tabelTersedia();
    }

    #[Computed]
    public function perubahanTerakhir(): array
    {
        if (!$this->tabelAda) {
            return [];
        }

        return DB::table(PengaturanIntegrasi::TABEL)
            ->get(['kunci', 'updated_by', 'updated_at'])
            ->keyBy('kunci')
            ->map(fn ($r) => $r->updated_by . ($r->updated_at ? ' · ' . \Carbon\Carbon::parse($r->updated_at)->format('d/m/Y H:i') : ''))
            ->all();
    }

    #[Authorize('database-monitor.integrasi.ubah')]
    public function simpanGrup(string $grup): void
    {
        $definisi = KatalogIntegrasi::grup()[$grup] ?? null;
        if ($definisi === null || !$this->tabelAda) {
            $this->dispatch('toast', type: 'error', message: 'Grup tidak dikenal atau tabel RSMST_INTEGRASIS belum dibuat.');
            return;
        }

        $diubah = 0;
        try {
            foreach ($definisi['kolom'] as $kunci => $def) {
                $baru = trim((string) ($this->isian[self::kode($kunci)] ?? ''));
                if ($def['tipe'] === 'rahasia') {
                    if ($baru === '') {
                        continue;   // kosong = tidak diubah
                    }
                } else {
                    $lama = config($kunci);
                    $lama = $def['tipe'] === 'bool' ? (filter_var($lama, FILTER_VALIDATE_BOOL) ? '1' : '0') : ($lama === null ? '' : (string) $lama);
                    if ($baru === $lama) {
                        continue;   // sama dengan yang berlaku → jangan buat baris (biar tetap ikut .env)
                    }
                }
                PengaturanIntegrasi::simpan($kunci, $baru, $this->namaUser());
                $diubah++;
            }
        } catch (\InvalidArgumentException $e) {
            $this->addError('grup.' . $grup, $e->getMessage());
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
            return;
        }

        $this->resetErrorBag('grup.' . $grup);
        $this->muatIsian();
        unset($this->perubahanTerakhir);
        unset($this->hasilTes[$grup]);
        $this->dispatch('toast', type: $diubah === 0 ? 'info' : 'success',
            message: $diubah === 0 ? 'Tidak ada yang berubah.' : "{$diubah} pengaturan {$definisi['judul']} disimpan — langsung berlaku.");
    }

    #[Authorize('database-monitor.integrasi.ubah')]
    public function kembalikanEnv(string $kunci): void
    {
        if (!KatalogIntegrasi::dikenal($kunci) || !$this->tabelAda) {
            return;
        }
        PengaturanIntegrasi::hapus($kunci, $this->namaUser());
        $this->muatIsian();
        unset($this->perubahanTerakhir);
        $this->dispatch('toast', type: 'success', message: KatalogIntegrasi::kolom()[$kunci]['label'] . ' kembali memakai nilai .env.');
    }

    /** Tes koneksi tanpa mengirim data: Mindray = SELECT 1 FROM dual. BPJS/SATUSEHAT/iDRG sengaja tanpa tes (layanan produksi). */
    #[Authorize('database-monitor.integrasi.ubah')]
    public function tes(string $grup): void
    {
        if ($grup !== 'mindray') {
            return;
        }
        $mulai = microtime(true);
        try {
            if (blank(config('database.connections.oracle_mindray.username')) || blank(config('database.connections.oracle_mindray.host'))) {
                throw new \RuntimeException('Host / username Mindray belum diisi.');
            }
            DB::purge('oracle_mindray');
            DB::connection('oracle_mindray')->selectOne('select 1 as x from dual');
            $this->hasilTes[$grup] = ['ok' => true, 'pesan' => sprintf('Tersambung (%.0f ms).', (microtime(true) - $mulai) * 1000)];
        } catch (\Throwable $e) {
            $pesan = preg_replace('/\s+/', ' ', $e->getMessage());
            $this->hasilTes[$grup] = ['ok' => false, 'pesan' => 'Gagal: ' . mb_substr($pesan, 0, 200)];
        } finally {
            DB::purge('oracle_mindray');
        }
    }
};
?>

<div>
    <x-page-title title="Pengaturan Integrasi"
        subtitle="Koneksi ke aplikasi luar — BPJS, SATUSEHAT, iDRG, SIRS, DINKES, Orthanc, Mindray. Nilai di sini menimpa .env dan langsung berlaku." />

    <div class="w-full px-6 pt-2 pb-10 space-y-4 bg-white dark:bg-gray-800">

        @if (!$this->tabelAda)
            <div class="px-4 py-3 text-sm border rounded-lg bg-amber-50 border-amber-200 text-amber-800 dark:bg-amber-900/20 dark:border-amber-900/50 dark:text-amber-300">
                <b>Tabel belum dibuat.</b> Jalankan <code>database/sql/2026_12_06_create_rsmst_integrasis.sql</code>.
                Sampai itu, semua nilai di bawah berasal dari <code>.env</code> dan tidak bisa diubah dari layar.
            </div>
        @endif

        <div class="px-4 py-3 text-sm text-blue-800 border border-blue-200 rounded-lg bg-blue-50 dark:bg-blue-900/20 dark:border-blue-900/50 dark:text-blue-300">
            Label sumber: <x-badge variant="success">DB</x-badge> diatur dari layar ini ·
            <x-badge variant="gray">.env</x-badge> masih dari file .env ·
            <x-badge variant="gray">bawaan</x-badge> nilai bawaan aplikasi ·
            <x-badge variant="warning">kosong</x-badge> belum diisi.
            Kolom rahasia tidak pernah ditampilkan — kosongkan untuk tidak mengubah, ketik untuk mengganti.
            <code>APP_KEY</code> &amp; koneksi database SIRUS tetap di .env. Mengganti <code>APP_KEY</code> membuat rahasia di sini harus diisi ulang.
            API SIKEU / SIAP / Mobile JKN tetap diatur di .env.
        </div>

        @foreach (KatalogIntegrasi::grup() as $kodeGrup => $grup)
            <x-border-form :title="$grup['judul']" align="start" bgcolor="bg-gray-50" wire:key="grup-{{ $kodeGrup }}">
                <div class="mt-3 space-y-3">
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ $grup['ket'] }}</p>

                    <div class="grid grid-cols-1 gap-x-6 gap-y-3 md:grid-cols-2">
                        @foreach ($grup['kolom'] as $kunci => $def)
                            @php
                                $kode = str_replace('.', '__', $kunci);
                                $sumber = PengaturanIntegrasi::sumber($kunci);
                                $rahasiaTerisi = $def['tipe'] === 'rahasia' && filled(config($kunci));
                            @endphp
                            <div wire:key="kolom-{{ $kode }}">
                                <div class="flex items-center justify-between gap-2">
                                    <x-input-label :for="$kode" :value="$def['label']" />
                                    @if ($sumber === 'db')
                                        <x-badge variant="success">DB</x-badge>
                                    @elseif ($sumber === 'rusak')
                                        <x-badge variant="danger">tak terbaca</x-badge>
                                    @elseif ($sumber === 'env')
                                        <x-badge variant="gray">.env</x-badge>
                                    @elseif ($sumber === 'bawaan')
                                        <x-badge variant="gray">bawaan</x-badge>
                                    @else
                                        <x-badge variant="warning">kosong</x-badge>
                                    @endif
                                </div>

                                @if ($def['tipe'] === 'bool')
                                    <div class="mt-1">
                                        <x-toggle wire:model="isian.{{ $kode }}" trueValue="1" falseValue="0" label="Aktif" />
                                    </div>
                                @else
                                    <div class="mt-1">
                                        <x-text-input :id="$kode" wire:model="isian.{{ $kode }}"
                                            :type="$def['tipe'] === 'rahasia' ? 'password' : ($def['tipe'] === 'angka' ? 'number' : 'text')"
                                            autocomplete="off"
                                            :placeholder="$def['tipe'] === 'rahasia' ? ($rahasiaTerisi ? '•••••• terisi — ketik untuk mengganti' : 'belum diisi') : ''" />
                                    </div>
                                @endif

                                <div class="flex items-center justify-between gap-2 mt-1">
                                    <p class="text-xs text-gray-500 dark:text-gray-400">
                                        <code>{{ $def['env'] }}</code>
                                        @isset($this->perubahanTerakhir[$kunci]) · diubah {{ $this->perubahanTerakhir[$kunci] }} @endisset
                                        @isset($def['ket']) · {{ $def['ket'] }} @endisset
                                    </p>
                                    @if ($sumber === 'db')
                                        @can('database-monitor.integrasi.ubah')
                                            <x-confirm-button variant="warning-soft" action="kembalikanEnv('{{ $kunci }}')"
                                                title="Kembalikan ke .env" message="{{ $def['label'] }} kembali memakai nilai di file .env?"
                                                confirmText="Ya, ke .env" wire:key="ke-env-{{ $kode }}">
                                                <x-ikon nama="kembalikan" /> ke .env
                                            </x-confirm-button>
                                        @endcan
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>

                    <x-input-error :messages="$errors->get('grup.' . $kodeGrup)" />

                    @can('database-monitor.integrasi.ubah')
                        <div class="flex flex-wrap items-center justify-end gap-2 pt-1">
                            @isset($hasilTes[$kodeGrup])
                                <span class="text-sm {{ $hasilTes[$kodeGrup]['ok'] ? 'text-emerald-700' : 'text-red-700' }}">{{ $hasilTes[$kodeGrup]['pesan'] }}</span>
                            @endisset
                            @isset($grup['tes'])
                                <x-outline-button type="button" wire:click="tes('{{ $kodeGrup }}')" wire:loading.attr="disabled" wire:target="tes('{{ $kodeGrup }}')">
                                    <x-ikon nama="proses" /> Tes koneksi
                                </x-outline-button>
                            @endisset
                            <x-primary-button type="button" wire:click="simpanGrup('{{ $kodeGrup }}')" wire:loading.attr="disabled"
                                wire:target="simpanGrup('{{ $kodeGrup }}')" :disabled="!$this->tabelAda">
                                <x-ikon nama="simpan" /> Simpan {{ $grup['judul'] }}
                            </x-primary-button>
                        </div>
                    @endcan
                </div>
            </x-border-form>
        @endforeach
    </div>
</div>
