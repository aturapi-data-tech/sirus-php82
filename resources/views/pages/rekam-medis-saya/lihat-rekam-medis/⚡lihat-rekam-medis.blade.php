<?php

use Livewire\Component;
use Livewire\WithPagination;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use App\Support\AksesRekamMedisPasien;
use App\Support\OracleLob;
use Carbon\Carbon;

/*
 * LIHAT REKAM MEDIS — halaman PUBLIK dari link yang disetujui Manager Medis
 * (/rekam-medis-saya/{token}). Aturan: App\Support\AksesRekamMedisPasien.
 *
 * Keadaan link dihitung ulang di SETIAP request (render & ganti halaman), tidak disimpan di
 * properti klien. No RM dibaca dari baris akses di server — klien tidak pernah mengirim No RM
 * atau nomor kunjungan, jadi tidak ada celah mengganti pasien/kunjungan.
 *
 * Tampilan ini SENGAJA terpisah dari rekam-medis-display internal (keputusan user 12/12/2026):
 * hanya baca, tanpa aksi petugas, isinya ringkasan per kunjungan.
 */
new #[Layout('layouts.app-fullscreen')] class extends Component {
    use WithPagination;

    #[Locked]
    public string $token = '';

    public string $tglLahirUlang = '';

    /** Salah ketik tgl lahir sebanyak ini → link DICABUT otomatis (permanen, bukan sekadar jeda). */
    private const BATAS_SALAH_TGL = 3;
    private const KUNJUNGAN_PER_HALAMAN = 5;

    public function mount(string $token): void
    {
        $this->token = preg_match('/^[0-9a-f]{64}$/', $token) ? $token : '';

        // Dicatat sekali per buka halaman (bukan tiap render) — tanda link bocor / ditebak.
        $rowAkses = $this->rowAkses();
        $kejadianLog = match ($this->keadaan($rowAkses)) {
            'KEDALUWARSA' => AksesRekamMedisPasien::LOG_LINK_KEDALUWARSA,
            'PERANGKAT_LAIN' => AksesRekamMedisPasien::LOG_LINK_PERANGKAT_LAIN,
            'TIDAK_VALID' => AksesRekamMedisPasien::LOG_LINK_TIDAK_DIKENAL,
            default => null,
        };
        if ($kejadianLog !== null) {
            AksesRekamMedisPasien::catatLog($kejadianLog, [
                'akses_no' => $rowAkses->akses_no ?? null,
                'reg_no' => $rowAkses->reg_no ?? null,
                'keterangan' => $rowAkses ? 'Status ' . $rowAkses->status : 'Token tidak ada di tabel',
            ]);
        }
    }

    protected function rules(): array
    {
        return [
            'tglLahirUlang' => [
                'required',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (!AksesRekamMedisPasien::tanggalValid((string) $value)) {
                        $fail(':attribute harus berformat dd/mm/yyyy.');
                    }
                },
            ],
        ];
    }

    protected function messages(): array
    {
        return ['required' => ':attribute wajib diisi.'];
    }

    protected function validationAttributes(): array
    {
        return ['tglLahirUlang' => 'Tanggal lahir'];
    }

    private function rowAkses(): ?object
    {
        if ($this->token === '' || !AksesRekamMedisPasien::tabelTerpasang()) {
            return null;
        }

        return DB::table(AksesRekamMedisPasien::TABEL)
            ->select(
                'akses_no', 'reg_no', 'status', 'buka_sesi_hash',
                DB::raw("to_char(token_batas_date, 'yyyy-mm-dd hh24:mi:ss') as token_batas_date"),
                DB::raw("to_char(buka_batas_date, 'yyyy-mm-dd hh24:mi:ss') as buka_batas_date"),
            )
            ->where('token_hash', AksesRekamMedisPasien::hash($this->token))
            ->first();
    }

    /** TIDAK_VALID / SIAP_DIBUKA / AKTIF / PERANGKAT_LAIN / KEDALUWARSA */
    private function keadaan(?object $rowAkses): string
    {
        if (!$rowAkses || blank($rowAkses->reg_no)) {
            return 'TIDAK_VALID';
        }

        $statusTampil = AksesRekamMedisPasien::statusTampil($rowAkses);

        if ($statusTampil === 'KEDALUWARSA') {
            return 'KEDALUWARSA';
        }

        if ($statusTampil === AksesRekamMedisPasien::STATUS_DISETUJUI) {
            return 'SIAP_DIBUKA';
        }

        if ($statusTampil === AksesRekamMedisPasien::STATUS_DIBUKA) {
            $kunciSesi = (string) session(AksesRekamMedisPasien::KUNCI_SESI . '.' . $rowAkses->akses_no, '');

            return $kunciSesi !== '' && hash_equals((string) $rowAkses->buka_sesi_hash, AksesRekamMedisPasien::hash($kunciSesi))
                ? 'AKTIF'
                : 'PERANGKAT_LAIN';
        }

        return 'TIDAK_VALID';
    }

    public function bukaRekamMedis(): void
    {
        $rowAkses = $this->rowAkses();
        if ($this->keadaan($rowAkses) !== 'SIAP_DIBUKA') {
            return;
        }

        $this->tglLahirUlang = trim($this->tglLahirUlang);
        $this->validate();

        // Penghitung hidup selama umur link (24 jam); batasnya ditegakkan lewat status DICABUT di
        // tabel, jadi tetap berlaku walau cache dikosongkan saat deploy.
        $kunciPercobaan = 'akses-rekam-medis-pasien:buka:' . $rowAkses->akses_no;

        $tglLahirMaster = DB::table('rsmst_pasiens')
            ->where('reg_no', $rowAkses->reg_no)
            ->value(DB::raw("to_char(birth_date, 'dd/mm/yyyy')"));

        if ($tglLahirMaster === null || $tglLahirMaster !== $this->tglLahirUlang) {
            $percobaanKe = RateLimiter::hit($kunciPercobaan, AksesRekamMedisPasien::JAM_BATAS_LINK * 3600);
            AksesRekamMedisPasien::catatLog(AksesRekamMedisPasien::LOG_SALAH_TGL_LAHIR, [
                'akses_no' => $rowAkses->akses_no,
                'reg_no' => $rowAkses->reg_no,
                'keterangan' => 'Diketik ' . $this->tglLahirUlang . ' · salah ke-' . $percobaanKe . ' dari ' . self::BATAS_SALAH_TGL,
            ]);

            if ($percobaanKe >= self::BATAS_SALAH_TGL) {
                DB::table(AksesRekamMedisPasien::TABEL)
                    ->where('akses_no', $rowAkses->akses_no)
                    ->where('status', AksesRekamMedisPasien::STATUS_DISETUJUI)
                    ->update([
                        'status' => AksesRekamMedisPasien::STATUS_DICABUT,
                        'keterangan' => 'Dicabut otomatis: ' . self::BATAS_SALAH_TGL . '× salah tgl lahir saat membuka link',
                    ]);
                AksesRekamMedisPasien::catatLog(AksesRekamMedisPasien::LOG_BUKA_DIBATASI, [
                    'akses_no' => $rowAkses->akses_no,
                    'reg_no' => $rowAkses->reg_no,
                    'keterangan' => 'Link dicabut otomatis setelah ' . self::BATAS_SALAH_TGL . '× salah tgl lahir',
                ]);
                RateLimiter::clear($kunciPercobaan);
                return;
            }

            $this->addError('tglLahirUlang', 'Tanggal lahir tidak sesuai. Sisa percobaan: ' . (self::BATAS_SALAH_TGL - $percobaanKe) . '.');
            return;
        }

        $kunciSesi = bin2hex(random_bytes(32));
        $sekarang = AksesRekamMedisPasien::sekarang();

        // Bersyarat status + batas waktu: dua klik/perangkat bersamaan → hanya satu yang menang.
        $jumlahDiubah = DB::table(AksesRekamMedisPasien::TABEL)
            ->where('akses_no', $rowAkses->akses_no)
            ->where('status', AksesRekamMedisPasien::STATUS_DISETUJUI)
            ->where('token_batas_date', '>', $sekarang)
            ->update([
                'status' => AksesRekamMedisPasien::STATUS_DIBUKA,
                'buka_date' => $sekarang,
                'buka_batas_date' => $sekarang->copy()->addMinutes(AksesRekamMedisPasien::MENIT_AKTIF),
                'buka_sesi_hash' => AksesRekamMedisPasien::hash($kunciSesi),
                'buka_ip' => AksesRekamMedisPasien::potong(request()->ip(), 45),
                'buka_ua' => AksesRekamMedisPasien::potong(request()->userAgent(), 300),
            ]);

        if ($jumlahDiubah === 1) {
            session()->put(AksesRekamMedisPasien::KUNCI_SESI . '.' . $rowAkses->akses_no, $kunciSesi);
            RateLimiter::clear($kunciPercobaan);
            AksesRekamMedisPasien::catatLog(AksesRekamMedisPasien::LOG_DIBUKA, [
                'akses_no' => $rowAkses->akses_no,
                'reg_no' => $rowAkses->reg_no,
                'keterangan' => 'Aktif ' . AksesRekamMedisPasien::MENIT_AKTIF . ' menit',
            ]);
        }

        $this->reset('tglLahirUlang');
        $this->resetPage();
    }

    /** Ringkasan satu kunjungan dari JSON EMR — hanya field yang ditampilkan ke pasien. */
    private function ringkasanKunjungan(string $layanan, array $dataDaftar): array
    {
        $diagnosisList = collect($dataDaftar['diagnosis'] ?? [])
            ->filter(fn($diagnosis) => is_array($diagnosis))
            ->map(fn($diagnosis) => [
                'kode' => (string) ($diagnosis['icdX'] ?? ($diagnosis['diagId'] ?? '')),
                'nama' => (string) ($diagnosis['diagDesc'] ?? ''),
            ])
            ->values()
            ->all();

        $resumeMedis = '';
        if ($layanan === 'RI') {
            $resumeHtml = (string) data_get($dataDaftar, 'resumeMedis', '');
            $resumeHtml = preg_replace('#<\s*br\s*/{0,1}>|</\s*(p|div|li|h[1-6]|tr)\s*>#i', "\n", $resumeHtml);
            $resumeMedis = trim(preg_replace("/\n{3,}/", "\n\n", html_entity_decode(strip_tags($resumeHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        }

        return [
            'dokter' => (string) ($dataDaftar['drDesc'] ?? ''),
            'keluhanUtama' => trim((string) data_get($dataDaftar, 'anamnesa.keluhanUtama.keluhanUtama', '')),
            'diagnosisList' => $diagnosisList,
            'diagnosisFreeText' => trim((string) ($dataDaftar['diagnosisFreeText'] ?? '')),
            'terapi' => $layanan === 'RI' ? '' : trim((string) data_get($dataDaftar, 'perencanaan.terapi.terapi', '')),
            'tindakLanjut' => $layanan === 'RI' ? trim((string) data_get($dataDaftar, 'perencanaan.tindakLanjut.tindakLanjut', '')) : '',
            'tglPulang' => $layanan === 'RI' ? trim((string) data_get($dataDaftar, 'perencanaan.tindakLanjut.tglPulang', '')) : '',
            'resumeMedis' => $resumeMedis,
        ];
    }

    /** CLOB hanya dibaca untuk kunjungan di halaman aktif (pola OracleLob::readMany). */
    private function ringkasanHalaman($kunjunganList): array
    {
        $sumberJson = [
            'RJ' => ['rstxn_rjhdrs', 'rj_no', 'datadaftarpolirj_json'],
            'UGD' => ['rstxn_ugdhdrs', 'rj_no', 'datadaftarugd_json'],
            'RI' => ['rstxn_rihdrs', 'rihdr_no', 'datadaftarri_json'],
        ];

        $ringkasan = [];
        foreach ($sumberJson as $layanan => [$tabel, $kolomKunci, $kolomJson]) {
            $nomorList = collect($kunjunganList->items())->where('layanan_status', $layanan)->pluck('txn_no')->all();
            if (empty($nomorList)) {
                continue;
            }

            foreach (OracleLob::readMany($tabel, $kolomKunci, $nomorList, $kolomJson) as $nomor => $json) {
                $dataDaftar = json_decode($json ?: '[]', true);
                $ringkasan[$layanan . '-' . $nomor] = $this->ringkasanKunjungan($layanan, is_array($dataDaftar) ? $dataDaftar : []);
            }
        }

        return $ringkasan;
    }

    public function with(): array
    {
        $rowAkses = $this->rowAkses();
        $keadaan = $this->keadaan($rowAkses);

        if ($keadaan !== 'AKTIF') {
            return ['keadaan' => $keadaan];
        }

        $pasien = DB::table('rsmst_pasiens')
            ->select('reg_no', 'reg_name', DB::raw("to_char(birth_date, 'dd/mm/yyyy') as tgl_lahir"))
            ->where('reg_no', $rowAkses->reg_no)
            ->first();

        $kunjunganList = DB::table('rsview_ermstatus')
            ->select(
                'txn_no', 'layanan_status', 'poli',
                DB::raw("to_char(txn_date, 'dd/mm/yyyy hh24:mi') as tgl_kunjungan"),
            )
            ->where('reg_no', $rowAkses->reg_no)
            ->whereIn('layanan_status', ['RJ', 'UGD', 'RI'])
            ->orderByDesc('txn_date')
            ->orderByDesc('txn_no')
            ->paginate(self::KUNJUNGAN_PER_HALAMAN);

        return [
            'keadaan' => $keadaan,
            'pasien' => $pasien,
            'kunjunganList' => $kunjunganList,
            'ringkasanPerKunjungan' => $this->ringkasanHalaman($kunjunganList),
            'sisaDetik' => max(0, (int) AksesRekamMedisPasien::sekarang()->diffInSeconds(Carbon::parse($rowAkses->buka_batas_date, config('app.timezone')), false)),
        ];
    }
};
?>

<div class="relative min-h-screen bg-surface-soft">
    <div class="w-full max-w-3xl px-4 py-6 mx-auto">
        <div class="flex items-center gap-3 mb-6">
            <img src="{{ asset('images/Logo Persegi.png') }}" alt="Logo rumah sakit" class="w-auto h-14 shrink-0">
            <div class="flex-1">
                <h1 class="text-xl font-bold leading-tight text-brand-green">Rekam Medis Saya</h1>
                <div class="mt-1.5 h-0.5 w-24 bg-brand-lime"></div>
            </div>

            @if ($keadaan === 'AKTIF')
                {{-- Hitung mundur hanya tampilan; batas sebenarnya dicek server di setiap request. --}}
                <div wire:key="hitung-mundur" x-data="{ sisa: {{ (int) $sisaDetik }} }"
                    x-init="const pewaktu = setInterval(() => { if (sisa > 0) { sisa--; } if (sisa === 0) { clearInterval(pewaktu); $wire.$refresh(); } }, 1000)"
                    class="px-3 py-1.5 text-sm font-semibold rounded-lg bg-amber-50 text-amber-800 border border-amber-200">
                    Sisa waktu
                    <span class="font-mono"
                        x-text="String(Math.floor(sisa / 60)).padStart(2, '0') + ':' + String(sisa % 60).padStart(2, '0')"></span>
                </div>
            @endif
        </div>

        @if ($keadaan === 'SIAP_DIBUKA')
            <div class="max-w-md p-6 mx-auto border shadow-sm bg-canvas border-hairline rounded-2xl">
                <form wire:submit="bukaRekamMedis" class="space-y-4">
                    <p class="text-sm text-body">
                        Untuk keamanan, ketik ulang tanggal lahir Anda. Setelah tombol ditekan, rekam medis dapat
                        dilihat selama <span class="font-semibold">{{ \App\Support\AksesRekamMedisPasien::MENIT_AKTIF }} menit</span>
                        hanya di perangkat ini, lalu link tidak dapat dibuka lagi.
                    </p>
                    <div>
                        <x-input-label for="tglLahirUlang" value="Tanggal Lahir" />
                        <x-text-input id="tglLahirUlang" wire:model="tglLahirUlang" inputmode="numeric" maxlength="10"
                            autocomplete="off" placeholder="dd/mm/yyyy" class="mt-1" />
                        <x-input-error :messages="$errors->get('tglLahirUlang')" class="mt-1" />
                    </div>
                    <x-primary-button type="submit" class="w-full justify-center" wire:loading.attr="disabled"
                        wire:target="bukaRekamMedis">
                        <x-ikon nama="lihat" />
                        Lihat Rekam Medis
                    </x-primary-button>
                </form>
            </div>
        @elseif ($keadaan === 'AKTIF')
            <div class="p-4 mb-4 border shadow-sm bg-canvas border-hairline rounded-2xl">
                <div class="text-lg font-semibold text-ink">{{ $pasien->reg_name ?? '-' }}</div>
                <div class="text-sm text-muted">
                    No RM <span class="font-mono">{{ $pasien->reg_no ?? '-' }}</span>
                    · Tgl lahir {{ $pasien->tgl_lahir ?? '-' }}
                </div>
            </div>

            <div class="space-y-3">
                @forelse ($kunjunganList as $row)
                    @php
                        $ringkasan = $ringkasanPerKunjungan[$row->layanan_status . '-' . $row->txn_no] ?? [];
                        $namaLayanan = match ($row->layanan_status) {
                            'RJ' => 'Rawat Jalan',
                            'UGD' => 'Gawat Darurat',
                            'RI' => 'Rawat Inap',
                            default => $row->layanan_status,
                        };
                    @endphp
                    <div wire:key="kunjungan-{{ $row->layanan_status }}-{{ $row->txn_no }}"
                        class="p-4 border shadow-sm bg-canvas border-hairline rounded-2xl">
                        <div class="flex flex-wrap items-center gap-2 mb-3">
                            <x-badge variant="{{ $row->layanan_status === 'RI' ? 'purple' : ($row->layanan_status === 'UGD' ? 'danger' : 'info') }}">
                                {{ $namaLayanan }}
                            </x-badge>
                            <span class="font-mono text-sm text-muted">{{ $row->tgl_kunjungan }}</span>
                            <span class="text-sm font-semibold text-ink">{{ $row->poli ?: '-' }}</span>
                            @if (filled($ringkasan['dokter'] ?? ''))
                                <span class="text-sm text-body">· {{ $ringkasan['dokter'] }}</span>
                            @endif
                        </div>

                        <dl class="space-y-2 text-sm">
                            @if (filled($ringkasan['keluhanUtama'] ?? ''))
                                <div>
                                    <dt class="font-semibold text-ink">Keluhan Utama</dt>
                                    <dd class="whitespace-pre-line text-body">{{ $ringkasan['keluhanUtama'] }}</dd>
                                </div>
                            @endif

                            <div>
                                <dt class="font-semibold text-ink">Diagnosis</dt>
                                <dd class="text-body">
                                    @forelse ($ringkasan['diagnosisList'] ?? [] as $diagnosis)
                                        <div><span class="font-mono">{{ $diagnosis['kode'] }}</span> {{ $diagnosis['nama'] }}</div>
                                    @empty
                                        @if (blank($ringkasan['diagnosisFreeText'] ?? ''))
                                            <span class="text-muted">-</span>
                                        @endif
                                    @endforelse
                                    @if (filled($ringkasan['diagnosisFreeText'] ?? ''))
                                        <div class="whitespace-pre-line">{{ $ringkasan['diagnosisFreeText'] }}</div>
                                    @endif
                                </dd>
                            </div>

                            @if (filled($ringkasan['terapi'] ?? ''))
                                <div>
                                    <dt class="font-semibold text-ink">Terapi</dt>
                                    <dd class="break-words whitespace-pre-line text-body">{{ $ringkasan['terapi'] }}</dd>
                                </div>
                            @endif

                            @if (filled($ringkasan['tindakLanjut'] ?? ''))
                                <div>
                                    <dt class="font-semibold text-ink">Tindak Lanjut</dt>
                                    <dd class="text-body">
                                        {{ $ringkasan['tindakLanjut'] }}
                                        @if (filled($ringkasan['tglPulang'] ?? ''))
                                            — {{ $ringkasan['tglPulang'] }}
                                        @endif
                                    </dd>
                                </div>
                            @endif

                            @if (filled($ringkasan['resumeMedis'] ?? ''))
                                <div>
                                    <dt class="font-semibold text-ink">Resume Medis</dt>
                                    <dd class="break-words whitespace-pre-line text-body">{{ $ringkasan['resumeMedis'] }}</dd>
                                </div>
                            @endif
                        </dl>
                    </div>
                @empty
                    <div class="p-6 text-sm text-center border bg-canvas border-hairline rounded-2xl text-muted">
                        Belum ada data kunjungan.
                    </div>
                @endforelse
            </div>

            <div class="mt-4">
                {{ $kunjunganList->links() }}
            </div>
        @else
            <div class="max-w-md p-6 mx-auto space-y-3 text-sm border shadow-sm bg-canvas border-hairline rounded-2xl text-body">
                @if ($keadaan === 'KEDALUWARSA')
                    <div class="font-semibold text-ink">Link sudah tidak aktif</div>
                    <p>Masa berlaku link ini sudah habis. Untuk melihat rekam medis lagi, silakan ajukan permintaan baru.</p>
                @elseif ($keadaan === 'PERANGKAT_LAIN')
                    <div class="font-semibold text-ink">Link sedang dipakai di perangkat lain</div>
                    <p>Link ini sudah dibuka di perangkat atau browser lain dan hanya berlaku di sana.</p>
                @else
                    <div class="font-semibold text-ink">Link tidak valid</div>
                    <p>Link tidak dikenali atau sudah dicabut oleh rumah sakit.</p>
                @endif
                <a href="{{ route('rekam-medis-saya') }}"
                    class="inline-flex items-center gap-2 font-semibold text-brand-green hover:underline">
                    <x-ikon nama="kirim" />
                    Ajukan permintaan baru
                </a>
            </div>
        @endif
    </div>
</div>
