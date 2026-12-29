<?php
// Sistem → Pengaturan Integrasi: koneksi ke aplikasi LUAR (BPJS, SATUSEHAT, iDRG, SIRS, DINKES, Orthanc, Mindray)
// diatur dari layar, disimpan di RSMST_INTEGRASIS. Logika: App\Support\Integrasi\{KatalogIntegrasi,PengaturanIntegrasi}.
// Pola SIKLIK, tetapi SENGAJA tanpa tombol "kembali ke .env" (keputusan user 2026-12-06): setup integrasi cukup di
// layar ini. .env tinggal cadangan diam-diam (sebelum DDL / sebelum dipindah); Simpan grup ikut MEMINDAHKAN nilai
// yang masih dari .env ke tabel, jadi sesudahnya variabelnya aman dihapus dari .env.
//
// Rahasia (password, secret key) TIDAK PERNAH dikirim ke browser: layar hanya menampilkan "terisi/kosong"; kolom
// isiannya kosong dan baru disimpan bila diketik. Kunci config mengandung titik, jadi isian memakai kunci berkode
// (titik → '__') supaya wire:model tak membacanya sebagai jalur bersarang.

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Computed;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use App\Support\Integrasi\KatalogIntegrasi;
use App\Support\Pacs\BerkasAlat;
use App\Support\Pacs\OrthancClient;
use App\Support\Pacs\WorklistAlat;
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
        $worklistTadinyaAktif = WorklistAlat::aktif();
        try {
            foreach ($definisi['kolom'] as $kunci => $def) {
                $baru = trim((string) ($this->isian[self::kode($kunci)] ?? ''));
                $sumber = PengaturanIntegrasi::sumber($kunci);
                if ($def['tipe'] === 'rahasia') {
                    if ($baru === '') {
                        // Kosong = tidak diubah. Rahasia yang masih dari .env ikut dipindah apa adanya.
                        if (in_array($sumber, ['db', 'kosong', 'rusak'], true)) {
                            continue;
                        }
                        $baru = (string) config($kunci);
                    }
                } else {
                    $lama = config($kunci);
                    $lama = $def['tipe'] === 'bool' ? (filter_var($lama, FILTER_VALIDATE_BOOL) ? '1' : '0') : ($lama === null ? '' : (string) $lama);
                    // Sama dengan yang berlaku: lewati bila sudah di tabel / memang kosong; bila masih dari .env → dipindah.
                    if ($baru === $lama && in_array($sumber, ['db', 'kosong'], true)) {
                        continue;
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

        if ($grup === 'orthanc' && ($worklistTadinyaAktif || WorklistAlat::aktif())) {
            $this->samakanWorklistAlat();
        }
    }

    /** Saklar worklist dinyalakan → daftar langsung muncul di alat; dimatikan → daftarnya dikosongkan. */
    private function samakanWorklistAlat(): void
    {
        try {
            $hasil = app(WorklistAlat::class)->sinkron();
            $this->dispatch('toast', type: 'success', message: WorklistAlat::aktif()
                ? "Worklist alat menyala: {$hasil['tampil']} order tampil di layar alat."
                : "Worklist alat dimatikan: {$hasil['dihapus']} order dihapus dari layar alat.");
        } catch (\Throwable $e) {
            report($e);
            $this->dispatch('toast', type: 'error', message: $e instanceof RequestException && $e->response->status() === 404
                ? 'Pengaturan tersimpan, tetapi plugin worklist belum aktif di Orthanc.'
                : 'Pengaturan tersimpan, tetapi worklist belum bisa dikirim ke Orthanc.');
        }
    }

    /** Tes koneksi tanpa mengirim data: Mindray = SELECT 1 FROM dual, Orthanc = GET /system, FTP Alat = berkas kecil di _arsip, DICOM Router = C-ECHO dari Orthanc. BPJS/SATUSEHAT/iDRG sengaja tanpa tes (layanan produksi). */
    #[Authorize('database-monitor.integrasi.ubah')]
    public function tes(string $grup): void
    {
        if (in_array($grup, ['orthanc', 'dicom_router'], true)) {
            $this->tesPacs($grup);

            return;
        }
        if ($grup === 'ftp_alat') {
            $this->tesFtpAlat();

            return;
        }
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

    /** Memakai nilai yang TERSIMPAN: masuk, lalu tulis, baca, dan hapus berkas kecil di folder _arsip. */
    private function tesFtpAlat(): void
    {
        $mulai = microtime(true);
        try {
            app(BerkasAlat::class)->tes();
            $this->hasilTes['ftp_alat'] = ['ok' => true, 'pesan' => sprintf('Tersambung, _arsip bisa ditulis dan dihapus (%.0f ms).', (microtime(true) - $mulai) * 1000)];
        } catch (\Throwable $e) {
            // Flysystem membungkus galat sambungan / login di dalam galat tulis: sebab aslinya yang dilaporkan.
            for ($sebab = $e; $sebab !== null; $sebab = $sebab->getPrevious()) {
                if ($sebab instanceof \League\Flysystem\Ftp\FtpConnectionException) {
                    $e = $sebab;
                    break;
                }
            }
            $this->hasilTes['ftp_alat'] = ['ok' => false, 'pesan' => 'Gagal: ' . match (true) {
                $e instanceof \League\Flysystem\Ftp\UnableToConnectToFtpHost => 'server FTP tidak bisa dihubungi. Periksa alamat, port, dan firewall.',
                $e instanceof \League\Flysystem\Ftp\UnableToAuthenticate => 'username atau password FTP ditolak.',
                $e instanceof \League\Flysystem\UnableToWriteFile => 'folder _arsip tidak ada atau tidak bisa ditulis.',
                default => mb_substr($e->getMessage(), 0, 200),
            }];
        }
    }

    /** Memakai nilai yang TERSIMPAN. C-ECHO router tidak menguji sambungan router ke SATUSEHAT. */
    private function tesPacs(string $grup): void
    {
        $orthanc = app(OrthancClient::class);
        $mulai = microtime(true);
        try {
            if ($grup === 'orthanc') {
                $rincian = 'Orthanc ' . ($orthanc->sistem()['Version'] ?? '?');
                if (filled(config('services.orthanc.ohif_url'))) {
                    if (!$orthanc->viewerMenjawab()) {
                        $this->hasilTes[$grup] = ['ok' => false, 'pesan' => "{$rincian} tersambung, tetapi Alamat OHIF tidak menjawab dengan benar di /ohif. Tombol Lihat tidak akan jalan; kosongkan untuk memakai OHIF bawaan Orthanc."];
                        return;
                    }
                    $rincian .= ', OHIF menjawab';
                }
            } else {
                $orthanc->echo((string) config('services.dicom_router.modality'));
                $rincian = 'router menjawab';
            }
            $this->hasilTes[$grup] = ['ok' => true, 'pesan' => sprintf('Tersambung: %s (%.0f ms).', $rincian, (microtime(true) - $mulai) * 1000)];
        } catch (\Throwable $e) {
            $status = $e instanceof RequestException ? $e->response->status() : null;
            $this->hasilTes[$grup] = ['ok' => false, 'pesan' => 'Gagal: ' . match (true) {
                $e instanceof ConnectionException => 'Orthanc tidak bisa dihubungi. Periksa URL dan pastikan Orthanc menyala.',
                $status === 401 => 'username atau password Orthanc ditolak.',
                $grup === 'dicom_router' && $status === 404 => 'nama router tidak terdaftar di Orthanc.',
                $grup === 'dicom_router' && $status !== null => 'router tidak menjawab. Pastikan DICOM Router menyala.',
                default => mb_substr($e->getMessage(), 0, 200),
            }];
        }
    }
};
?>

<div>
    <x-page-title title="Pengaturan Integrasi"
        subtitle="Koneksi ke aplikasi luar — BPJS, SATUSEHAT, iDRG, SIRS, DINKES, Orthanc, FTP alat, Mindray. Disimpan di database dan langsung berlaku." />

    <div class="w-full px-6 pt-2 pb-10 space-y-4 bg-white dark:bg-gray-800">

        @if (!$this->tabelAda)
            <div class="px-4 py-3 text-sm border rounded-lg bg-amber-50 border-amber-200 text-amber-800 dark:bg-amber-900/20 dark:border-amber-900/50 dark:text-amber-300">
                <b>Tabel belum dibuat.</b> Jalankan <code>database/sql/2026_12_06_create_rsmst_integrasis.sql</code>.
                Sampai itu, nilai di bawah masih dari file konfigurasi server dan belum bisa diubah dari layar.
            </div>
        @endif

        <div class="px-4 py-3 text-sm text-blue-800 border border-blue-200 rounded-lg bg-blue-50 dark:bg-blue-900/20 dark:border-blue-900/50 dark:text-blue-300">
            <x-badge variant="success">Tersimpan</x-badge> diatur dari layar ini ·
            <x-badge variant="warning">Belum dipindah</x-badge> masih memakai nilai lama di server — tekan Simpan grupnya untuk memindahkan ·
            <x-badge variant="gray">Kosong</x-badge> belum diisi.
            Kolom rahasia tidak pernah ditampilkan — kosongkan untuk tidak mengubah, ketik untuk mengganti.
            Mengganti <code>APP_KEY</code> server membuat rahasia di sini harus diisi ulang.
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
                                        <x-badge variant="success">Tersimpan</x-badge>
                                    @elseif ($sumber === 'rusak')
                                        <x-badge variant="danger">Tak terbaca — isi ulang</x-badge>
                                    @elseif ($sumber === 'kosong')
                                        <x-badge variant="gray">Kosong</x-badge>
                                    @else
                                        <x-badge variant="warning">Belum dipindah</x-badge>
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

                                @if (isset($this->perubahanTerakhir[$kunci]) || isset($def['ket']))
                                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                        @isset($this->perubahanTerakhir[$kunci]) diubah {{ $this->perubahanTerakhir[$kunci] }} @endisset
                                        @if (isset($this->perubahanTerakhir[$kunci]) && isset($def['ket'])) · @endif
                                        @isset($def['ket']) {{ $def['ket'] }} @endisset
                                    </p>
                                @endif
                            </div>
                        @endforeach
                    </div>

                    <x-input-error :messages="$errors->get('grup.' . $kodeGrup)" />

                    @can('database-monitor.integrasi.ubah')
                        <div class="flex flex-wrap items-center justify-end gap-2 pt-1">
                            @isset($hasilTes[$kodeGrup])
                                <span class="text-sm {{ $hasilTes[$kodeGrup]['ok'] ? 'text-emerald-700' : 'text-red-700' }}">{{ $hasilTes[$kodeGrup]['pesan'] }}</span>
                            @endisset
                            {{-- Alat penerima worklist diatur di master tersendiri; tombol ini hanya membukanya. --}}
                            @if (in_array($kodeGrup, ['orthanc', 'ftp_alat'], true))
                                @can('master.pacs-alat.lihat')
                                    <x-outline-button type="button" x-on:click="Livewire.navigate('{{ route('master.pacs-alat') }}')">
                                        <x-ikon nama="lihat" /> Daftar Alat PACS
                                    </x-outline-button>
                                @endcan
                            @endif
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
