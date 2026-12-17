<?php

use Livewire\Component;
use Livewire\Attributes\Layout;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use App\Support\AksesRekamMedisPasien;

/*
 * PERMINTAAN AKSES REKAM MEDIS — halaman PUBLIK tanpa login (/rekam-medis-saya).
 * Pasien mengisi NIK + tgl lahir + nomor WA. Cocok ketiganya dengan RSMST_PASIENS → MENUNGGU
 * persetujuan Manager Medis; tidak cocok → dicatat TIDAK_COCOK saja.
 * JAWABAN DI LAYAR SELALU SAMA cocok atau tidak — jangan tambah pesan "NIK tidak ditemukan" /
 * "nomor salah": itu membuat halaman ini alat menebak siapa pasien RS. Aturan lengkap:
 * App\Support\AksesRekamMedisPasien.
 */
new #[Layout('layouts.app-fullscreen')] class extends Component {
    public string $nik = '';
    public string $tglLahir = '';
    public string $nomorWa = '';

    /** Isian jebakan bot (disembunyikan dari manusia). Terisi → permintaan diabaikan diam-diam. */
    public string $situsWeb = '';

    public bool $terkirim = false;

    /*
     * Batas HARIAN (reset pukul 00:00). SEMUA permintaan berformat benar dihitung, cocok ataupun
     * tidak: bila hanya yang salah dihitung, diblokir/tidaknya jadi petunjuk kombinasi mana yang
     * benar. Batas total menahan tebakan yang disebar ke banyak IP.
     */
    private const BATAS_HARIAN_PER_NIK = 3;
    private const BATAS_HARIAN_PER_IP = 10;
    private const BATAS_HARIAN_TOTAL = 100;

    protected function rules(): array
    {
        return [
            'nik' => ['required', 'regex:/^\d{16}$/'],
            'tglLahir' => [
                'required',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (!AksesRekamMedisPasien::tanggalValid(AksesRekamMedisPasien::tanggalBergaris((string) $value))) {
                        $fail(':attribute harus 8 angka ddmmyyyy, contoh 31011980.');
                    }
                },
            ],
            'nomorWa' => [
                'required',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (AksesRekamMedisPasien::seragamkanNomorWa((string) $value) === '') {
                        $fail(':attribute tidak tampak seperti nomor HP, contoh 081234567890.');
                    }
                },
            ],
        ];
    }

    protected function messages(): array
    {
        return [
            'nik.regex' => ':attribute harus 16 digit angka.',
            'nik.required' => ':attribute wajib diisi.',
            'tglLahir.required' => ':attribute wajib diisi.',
            'nomorWa.required' => ':attribute wajib diisi.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'nik' => 'NIK',
            'tglLahir' => 'Tanggal lahir',
            'nomorWa' => 'Nomor WhatsApp',
        ];
    }

    public function kirimPermintaan(): void
    {
        $this->nik = preg_replace('/\D+/', '', $this->nik);
        $this->tglLahir = preg_replace('/\D+/', '', $this->tglLahir);

        if ($this->situsWeb !== '') {
            $this->selesai();
            return;
        }

        $this->validate();

        // Kunci berakhiran tanggal + umur sampai tengah malam = hitungan per hari kalender.
        $hariIni = AksesRekamMedisPasien::sekarang();
        $detikSampaiBesok = max(60, (int) $hariIni->diffInSeconds($hariIni->copy()->addDay()->startOfDay(), true) + 60);
        $kunciBatas = [
            'per NIK' => ['akses-rekam-medis-pasien:nik:' . $this->nik . ':' . $hariIni->format('Ymd'), self::BATAS_HARIAN_PER_NIK],
            'per IP' => ['akses-rekam-medis-pasien:ip:' . request()->ip() . ':' . $hariIni->format('Ymd'), self::BATAS_HARIAN_PER_IP],
            'total semua pasien' => ['akses-rekam-medis-pasien:total:' . $hariIni->format('Ymd'), self::BATAS_HARIAN_TOTAL],
        ];

        $batasTerlewati = collect($kunciBatas)
            ->filter(fn($batas) => RateLimiter::tooManyAttempts($batas[0], $batas[1]))
            ->map(fn($batas, $jenis) => $batas[1] . '×/hari ' . $jenis);

        if ($batasTerlewati->isNotEmpty()) {
            AksesRekamMedisPasien::catatLog(AksesRekamMedisPasien::LOG_PERMINTAAN_DIBATASI, [
                'nik' => $this->nik,
                'keterangan' => 'Lewat batas ' . $batasTerlewati->implode(' & ') . ' · tgl lahir ' . AksesRekamMedisPasien::tanggalBergaris($this->tglLahir) . ' · WA ' . $this->nomorWa,
            ]);
            $this->addError('nik', 'Batas permintaan hari ini sudah tercapai. Silakan coba lagi besok, atau datang ke loket pendaftaran dengan membawa KTP.');
            return;
        }

        foreach ($kunciBatas as [$kunci]) {
            RateLimiter::hit($kunci, $detikSampaiBesok);
        }

        if (!AksesRekamMedisPasien::tabelTerpasang()) {
            $this->addError('nik', 'Layanan ini belum tersedia. Silakan hubungi loket pendaftaran.');
            return;
        }

        try {
            $this->catatPermintaan();
        } catch (\Throwable $galat) {
            Log::error('Akses rekam medis pasien: gagal mencatat permintaan — ' . $galat->getMessage());
            $this->addError('nik', 'Permintaan gagal diproses. Silakan coba lagi beberapa saat lagi.');
            return;
        }

        $this->selesai();
    }

    private function catatPermintaan(): void
    {
        $nomorWaSeragam = AksesRekamMedisPasien::seragamkanNomorWa($this->nomorWa);
        $pasienList = AksesRekamMedisPasien::cariPasien($this->nik, AksesRekamMedisPasien::tanggalBergaris($this->tglLahir));
        $pasienCocokList = $pasienList->filter(fn($pasien) => AksesRekamMedisPasien::nomorWaCocok($nomorWaSeragam, $pasien->phone))->values();

        $status = AksesRekamMedisPasien::STATUS_TIDAK_COCOK;
        $regNo = null;
        $keterangan = null;

        if ($pasienList->isEmpty()) {
            $keterangan = 'NIK + tgl lahir tidak ditemukan di master pasien';
        } elseif ($pasienCocokList->isEmpty()) {
            // Dibedakan untuk PETUGAS saja (layar pasien tetap sama): nomor kosong = hampir pasti pasien
            // asli yang datanya belum lengkap; nomor berbeda = patut dicurigai.
            [$tanpaNomorList, $nomorBedaList] = $pasienList->partition(fn($pasien) => !AksesRekamMedisPasien::punyaNomorHp($pasien->phone));
            $keterangan = collect([
                $tanpaNomorList->isNotEmpty() ? 'Nomor HP di master pasien kosong (No RM ' . $tanpaNomorList->pluck('reg_no')->implode(', ') . ')' : null,
                $nomorBedaList->isNotEmpty() ? 'Nomor WA berbeda dengan master pasien (No RM ' . $nomorBedaList->pluck('reg_no')->implode(', ') . ')' : null,
            ])->filter()->implode(' · ');
        } elseif ($pasienCocokList->count() > 1) {
            $keterangan = 'Data pasien ganda, No RM ' . $pasienCocokList->pluck('reg_no')->implode(', ');
        } else {
            $status = AksesRekamMedisPasien::STATUS_MENUNGGU;
            $regNo = (string) $pasienCocokList->first()->reg_no;

            // Permintaan sebelumnya yang masih menunggu cukup satu baris di antrean Manager Medis.
            $sudahMenunggu = DB::table(AksesRekamMedisPasien::TABEL)
                ->where('reg_no', $regNo)
                ->where('status', AksesRekamMedisPasien::STATUS_MENUNGGU)
                ->exists();
            if ($sudahMenunggu) {
                AksesRekamMedisPasien::catatLog(AksesRekamMedisPasien::LOG_PERMINTAAN_COCOK, [
                    'reg_no' => $regNo,
                    'nik' => $this->nik,
                    'keterangan' => 'Tidak dibuat baris baru: masih ada permintaan MENUNGGU untuk No RM ini',
                ]);
                return;
            }
        }

        $nomorAkses = (int) DB::selectOne('SELECT SEQ_AKSES_RM_PASIENS.NEXTVAL AS nomor FROM DUAL')->nomor;

        DB::table(AksesRekamMedisPasien::TABEL)->insert([
            'akses_no' => $nomorAkses,
            'minta_date' => AksesRekamMedisPasien::sekarang(),
            'nik' => $this->nik,
            'tgl_lahir' => AksesRekamMedisPasien::tanggalBergaris($this->tglLahir),
            'no_wa_isian' => AksesRekamMedisPasien::potong($nomorWaSeragam ?: $this->nomorWa, 30),
            'reg_no' => $regNo,
            'status' => $status,
            'keterangan' => AksesRekamMedisPasien::potong($keterangan, 300),
            'minta_ip' => AksesRekamMedisPasien::potong(request()->ip(), 45),
            'minta_ua' => AksesRekamMedisPasien::potong(request()->userAgent(), 300),
        ]);

        AksesRekamMedisPasien::catatLog(
            $status === AksesRekamMedisPasien::STATUS_MENUNGGU ? AksesRekamMedisPasien::LOG_PERMINTAAN_COCOK : AksesRekamMedisPasien::LOG_PERMINTAAN_TIDAK_COCOK,
            ['akses_no' => $nomorAkses, 'reg_no' => $regNo, 'nik' => $this->nik, 'keterangan' => $keterangan],
        );
    }

    private function selesai(): void
    {
        $this->reset(['nik', 'tglLahir', 'nomorWa', 'situsWeb']);
        $this->resetValidation();
        $this->terkirim = true;
    }
};
?>

<div class="relative min-h-screen overflow-hidden bg-surface-soft">
    <div class="absolute inset-0 z-0 overflow-hidden pointer-events-none">
        <img src="{{ asset('images/Logogram black solid.png') }}" alt=""
            class="absolute -right-[10%] -bottom-[10%] w-[28rem] opacity-5">
    </div>

    <div class="relative z-10 flex flex-col items-center justify-center min-h-screen px-4 py-8">
        <div class="w-full max-w-md">
            <div class="flex items-center gap-3 mb-6">
                <img src="{{ asset('images/Logo Persegi.png') }}" alt="Logo rumah sakit" class="w-auto h-14 shrink-0">
                <div>
                    <h1 class="text-xl font-bold leading-tight text-brand-green">Rekam Medis Saya</h1>
                    <p class="text-sm text-body">Permintaan melihat rekam medis secara daring</p>
                    <div class="mt-1.5 h-0.5 w-24 bg-brand-lime"></div>
                </div>
            </div>

            <div class="p-6 border shadow-sm bg-canvas border-hairline rounded-2xl">
                @if ($terkirim)
                    <div class="space-y-3 text-sm text-body">
                        <div class="flex items-center gap-2 font-semibold text-ink">
                            <x-ikon nama="setujui" ukuran="w-5 h-5" class="text-brand-green" />
                            Permintaan diterima
                        </div>
                        <p>
                            Jika data yang Anda isi sesuai dengan data rumah sakit, permintaan akan diperiksa petugas.
                            Setelah disetujui, link untuk melihat rekam medis dikirim ke
                            <span class="font-semibold">nomor WhatsApp yang terdaftar</span> di rumah sakit.
                        </p>
                        <p>
                            Link hanya dapat dibuka satu kali dan aktif {{ \App\Support\AksesRekamMedisPasien::MENIT_AKTIF }} menit.
                            Bila dalam 1×24 jam belum menerima link, silakan datang ke loket pendaftaran dengan membawa KTP.
                        </p>
                    </div>
                @else
                    <form wire:submit="kirimPermintaan" class="space-y-4">
                        <p class="text-sm text-body">
                            Isi data sesuai KTP dan nomor WhatsApp yang terdaftar di rumah sakit.
                        </p>

                        <div>
                            <x-input-label for="nik" value="NIK" />
                            <x-text-input id="nik" wire:model="nik" inputmode="numeric" maxlength="16"
                                autocomplete="off" placeholder="16 digit NIK" class="mt-1" />
                            <x-input-error :messages="$errors->get('nik')" class="mt-1" />
                        </div>

                        <div>
                            <x-input-label for="tglLahir" value="Tanggal Lahir" />
                            <x-text-input id="tglLahir" wire:model="tglLahir" inputmode="numeric" maxlength="8"
                                autocomplete="off" placeholder="ddmmyyyy, contoh 31011980" class="mt-1" />
                            <x-input-error :messages="$errors->get('tglLahir')" class="mt-1" />
                        </div>

                        <div>
                            <x-input-label for="nomorWa" value="Nomor WhatsApp" />
                            <x-text-input id="nomorWa" wire:model="nomorWa" inputmode="tel" maxlength="20"
                                autocomplete="off" placeholder="contoh 081234567890" class="mt-1" />
                            <x-input-error :messages="$errors->get('nomorWa')" class="mt-1" />
                        </div>

                        {{-- Jebakan bot: disembunyikan dari manusia & pembaca layar. --}}
                        <div class="hidden" aria-hidden="true">
                            <label for="situsWeb">Situs web</label>
                            <input id="situsWeb" type="text" wire:model="situsWeb" tabindex="-1" autocomplete="off">
                        </div>

                        <x-primary-button type="submit" class="w-full justify-center" wire:loading.attr="disabled"
                            wire:target="kirimPermintaan">
                            <x-ikon nama="kirim" />
                            <span wire:loading.remove wire:target="kirimPermintaan">Kirim Permintaan</span>
                            <span wire:loading wire:target="kirimPermintaan">Mengirim…</span>
                        </x-primary-button>
                    </form>
                @endif
            </div>
        </div>
    </div>
</div>
