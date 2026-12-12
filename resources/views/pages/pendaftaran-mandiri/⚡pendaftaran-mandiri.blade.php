<?php

use Livewire\Component;
use Livewire\Attributes\Layout;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use App\Support\AksesRekamMedisPasien;
use App\Support\BookingMandiriUmum;

/*
 * PENDAFTARAN MANDIRI PASIEN UMUM — halaman PUBLIK tanpa login (/pendaftaran-mandiri),
 * alur meniru Mobile JKN untuk pasien NON JKN (keputusan user 12/12/2026):
 *   1. Verifikasi NIK + tgl lahir dengan master pasien (pasien lama saja; baru → loket).
 *   2. Pilih poli SPESIALIS → tanggal (H+1 s/d H+35, aturan JKN) → dokter (sisa kuota).
 *   3. Kode booking + nomor antrean tampil untuk di-screenshot pasien.
 *   4. Check-in HANYA oleh petugas di halaman Booking RJ (klaim UM, tarif umum).
 * Aturan booking: App\Support\BookingMandiriUmum.
 *
 * No RM hasil verifikasi disimpan di SESI server (bukan properti publik), berumur
 * MENIT_SESI — klien tidak pernah mengirim No RM.
 */
new #[Layout('layouts.app-fullscreen')] class extends Component {
    public string $nik = '';
    public string $tglLahir = '';

    /** Isian jebakan bot (disembunyikan dari manusia). */
    public string $situsWeb = '';

    public string $kodePoli = '';
    public string $tanggal = '';
    /** "kodeDokter|jamPraktek" dari daftar jadwal; dicek ulang di server saat simpan. */
    public string $jadwalDipilih = '';

    private const KUNCI_SESI = 'pendaftaran_mandiri';
    private const MENIT_SESI = 15;

    /* Batas HARIAN (reset 00:00): semua verifikasi berformat benar dihitung, cocok atau tidak. */
    private const BATAS_HARIAN_PER_NIK = 5;
    private const BATAS_HARIAN_PER_IP = 20;
    private const BATAS_HARIAN_TOTAL = 500;

    protected function rules(): array
    {
        return [
            'nik' => ['required', 'regex:/^\d{16}$/'],
            'tglLahir' => [
                'required',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (!AksesRekamMedisPasien::tanggalValid(self::tanggalBergaris((string) $value))) {
                        $fail(':attribute harus 8 angka ddmmyyyy, contoh 31011980.');
                    }
                },
            ],
        ];
    }

    protected function messages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'nik.regex' => ':attribute harus 16 digit angka.',
        ];
    }

    protected function validationAttributes(): array
    {
        return ['nik' => 'NIK', 'tglLahir' => 'Tanggal lahir'];
    }

    /**
     * Pasien mengetik tgl lahir 8 angka tanpa garis miring (ddmmyyyy, keputusan user 12/12/2026);
     * diubah ke dd/mm/yyyy untuk validasi & query. Isian bergaris (tempelan) tetap terbaca.
     */
    private static function tanggalBergaris(string $tanggal): string
    {
        $angka = preg_replace('/\D+/', '', $tanggal);

        return strlen($angka) === 8 ? substr($angka, 0, 2) . '/' . substr($angka, 2, 2) . '/' . substr($angka, 4) : $tanggal;
    }

    /** No RM terverifikasi di sesi ini, null bila belum / kedaluwarsa. */
    private function regNoSesi(): ?string
    {
        $sesi = session(self::KUNCI_SESI);
        if (!is_array($sesi) || ($sesi['batas'] ?? 0) < time()) {
            return null;
        }

        return (string) $sesi['reg_no'];
    }

    public function verifikasi(): void
    {
        $this->nik = preg_replace('/\D+/', '', $this->nik);
        $this->tglLahir = preg_replace('/\D+/', '', $this->tglLahir);

        if ($this->situsWeb !== '') {
            return;
        }

        $this->validate();

        $hariIni = BookingMandiriUmum::sekarang();
        $detikSampaiBesok = max(60, (int) $hariIni->diffInSeconds($hariIni->copy()->addDay()->startOfDay(), true) + 60);
        $kunciBatas = [
            ['pendaftaran-mandiri:nik:' . $this->nik . ':' . $hariIni->format('Ymd'), self::BATAS_HARIAN_PER_NIK],
            ['pendaftaran-mandiri:ip:' . request()->ip() . ':' . $hariIni->format('Ymd'), self::BATAS_HARIAN_PER_IP],
            ['pendaftaran-mandiri:total:' . $hariIni->format('Ymd'), self::BATAS_HARIAN_TOTAL],
        ];

        foreach ($kunciBatas as [$kunci, $batas]) {
            if (RateLimiter::tooManyAttempts($kunci, $batas)) {
                Log::warning('Pendaftaran mandiri: batas harian tercapai', ['nik' => $this->nik, 'ip' => request()->ip(), 'kunci' => $kunci]);
                $this->addError('nik', 'Batas percobaan hari ini sudah tercapai. Silakan coba lagi besok atau daftar di loket.');
                return;
            }
        }
        foreach ($kunciBatas as [$kunci]) {
            RateLimiter::hit($kunci, $detikSampaiBesok);
        }

        $pasienList = DB::table('rsmst_pasiens')
            ->select('reg_no')
            ->where('nik_bpjs', $this->nik)
            ->whereRaw("trunc(birth_date) = to_date(?, 'dd/mm/yyyy')", [self::tanggalBergaris($this->tglLahir)])
            ->get();

        if ($pasienList->count() !== 1) {
            Log::info('Pendaftaran mandiri: verifikasi tidak cocok', ['nik' => $this->nik, 'jumlah' => $pasienList->count(), 'ip' => request()->ip()]);
            $this->addError('nik', $pasienList->isEmpty()
                ? 'Data tidak ditemukan. Pastikan NIK & tanggal lahir sesuai KTP, atau daftar di loket bila Anda pasien baru.'
                : 'Data Anda perlu dicek petugas. Silakan daftar di loket pendaftaran.');
            return;
        }

        session()->put(self::KUNCI_SESI, ['reg_no' => (string) $pasienList->first()->reg_no, 'batas' => time() + self::MENIT_SESI * 60]);
        $this->reset(['nik', 'tglLahir', 'kodePoli', 'tanggal', 'jadwalDipilih']);
    }

    public function updatedKodePoli(): void
    {
        $this->reset(['tanggal', 'jadwalDipilih']);
    }

    public function updatedTanggal(): void
    {
        $this->reset('jadwalDipilih');
    }

    public function simpanBooking(): void
    {
        $regNo = $this->regNoSesi();
        if ($regNo === null) {
            return;
        }

        if ($this->kodePoli === '' || $this->tanggal === '' || !str_contains($this->jadwalDipilih, '|')) {
            $this->addError('jadwalDipilih', 'Pilih poli, tanggal, dan dokter terlebih dahulu.');
            return;
        }

        [$kodeDokter, $jamPraktek] = explode('|', $this->jadwalDipilih, 2);
        $pasien = DB::table('rsmst_pasiens')
            ->select('reg_no', 'nik_bpjs as nik', 'phone')
            ->where('reg_no', $regNo)
            ->first();

        try {
            $noBooking = BookingMandiriUmum::buatBooking($pasien, $this->kodePoli, $kodeDokter, $this->tanggal, $jamPraktek);
        } catch (\RuntimeException $galat) {
            $this->addError('jadwalDipilih', $galat->getMessage());
            return;
        } catch (\Throwable $galat) {
            Log::error('Pendaftaran mandiri: gagal membuat booking — ' . $galat->getMessage(), ['reg_no' => $regNo]);
            $this->addError('jadwalDipilih', 'Booking gagal diproses. Silakan coba lagi beberapa saat lagi.');
            return;
        }

        Log::info('Pendaftaran mandiri: booking dibuat', ['reg_no' => $regNo, 'nobooking' => $noBooking, 'ip' => request()->ip()]);
    }

    public function keluar(): void
    {
        session()->forget(self::KUNCI_SESI);
        $this->reset();
    }

    public function with(): array
    {
        $regNo = $this->regNoSesi();
        if ($regNo === null) {
            return ['langkah' => 'verifikasi'];
        }

        // Identitas untuk meyakinkan pasien (keputusan user 12/12/2026): nama TERSAMAR, No RM,
        // tgl lahir, dan wilayah (desa + kecamatan saja — jalan/RT/RW tidak ditampilkan, karena
        // halaman ini cukup dibuka dengan NIK + tgl lahir).
        $pasien = DB::table('rsmst_pasiens as ps')
            ->leftJoin('rsmst_desas as ds', 'ds.des_id', '=', 'ps.des_id')
            ->leftJoin('rsmst_kecamatans as kc', 'kc.kec_id', '=', 'ps.kec_id')
            ->select('ps.reg_no', 'ps.reg_name', 'ds.des_name', 'kc.kec_name', DB::raw("to_char(ps.birth_date, 'dd/mm/yyyy') as tgl_lahir"))
            ->where('ps.reg_no', $regNo)
            ->first();
        $data = [
            'pasien' => $pasien,
            'namaTersamar' => AksesRekamMedisPasien::samarkanNama($pasien->reg_name ?? ''),
            'wilayah' => collect([$pasien->des_name ?? '', filled($pasien->kec_name ?? '') ? 'Kec. ' . $pasien->kec_name : ''])
                ->map(fn($bagian) => trim((string) $bagian))
                ->filter()
                ->implode(', '),
        ];

        // Booking yang menunggu check-in (sumber apa pun) → tampilkan buktinya, bukan form baru.
        $bookingAktif = BookingMandiriUmum::bookingAktif($regNo);
        if ($bookingAktif) {
            return $data + ['langkah' => 'selesai', 'bukti' => BookingMandiriUmum::buktiBooking((string) $bookingAktif->nobooking)];
        }

        return $data + [
            'langkah' => 'pilih',
            'poliList' => BookingMandiriUmum::poliTersedia(),
            'tanggalList' => $this->kodePoli !== '' ? BookingMandiriUmum::tanggalTersedia($this->kodePoli) : [],
            'jadwalList' => $this->kodePoli !== '' && $this->tanggal !== '' ? BookingMandiriUmum::jadwalDokter($this->kodePoli, $this->tanggal) : collect(),
            'hariMinimal' => BookingMandiriUmum::hariMinimal(),
        ];
    }
};
?>

<div class="relative min-h-screen bg-surface-soft">
    <div class="flex flex-col items-center min-h-screen px-4 py-8">
        <div class="w-full max-w-lg">
            <div class="flex items-center gap-3 mb-6">
                <img src="{{ asset('images/Logo Persegi.png') }}" alt="Logo rumah sakit" class="w-auto h-14 shrink-0">
                <div>
                    <h1 class="text-xl font-bold leading-tight text-brand-green">Pendaftaran Mandiri</h1>
                    <p class="text-sm text-body">Booking poli spesialis untuk pasien umum</p>
                    <div class="mt-1.5 h-0.5 w-24 bg-brand-lime"></div>
                </div>
            </div>

            <div class="p-6 border shadow-sm bg-canvas border-hairline rounded-2xl">
                @if ($langkah === 'verifikasi')
                    <form wire:submit="verifikasi" class="space-y-4">
                        <p class="text-sm text-body">
                            Khusus <span class="font-semibold">pasien lama</span> rumah sakit dengan pembayaran
                            <span class="font-semibold">umum</span>. Pasien BPJS silakan memakai aplikasi Mobile JKN;
                            pasien baru silakan mendaftar di loket.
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
                        {{-- Jebakan bot: disembunyikan dari manusia & pembaca layar. --}}
                        <div class="hidden" aria-hidden="true">
                            <input type="text" wire:model="situsWeb" tabindex="-1" autocomplete="off">
                        </div>
                        <x-primary-button type="submit" class="justify-center w-full" wire:loading.attr="disabled" wire:target="verifikasi">
                            <x-ikon nama="kirim" />
                            Lanjut
                        </x-primary-button>
                    </form>
                @elseif ($langkah === 'pilih')
                    <div class="flex items-start justify-between gap-3 p-3 mb-4 rounded-lg bg-surface-soft">
                        @include('pages.pendaftaran-mandiri.identitas-pasien')
                        <button type="button" wire:click="keluar" class="text-sm font-semibold shrink-0 text-brand-green hover:underline">Bukan saya</button>
                    </div>

                    <form wire:submit="simpanBooking" class="space-y-4">
                        <div>
                            <x-input-label for="kodePoli" value="Poli" />
                            <div class="mt-1">
                                <x-select-input id="kodePoli" wire:model.live="kodePoli">
                                    <option value="">— Pilih poli —</option>
                                    @foreach ($poliList as $kodePoliPilihan => $namaPoli)
                                        <option value="{{ $kodePoliPilihan }}">{{ $namaPoli }}</option>
                                    @endforeach
                                </x-select-input>
                            </div>
                        </div>

                        @if ($kodePoli !== '')
                            <div>
                                <x-input-label for="tanggal" value="Tanggal Periksa" />
                                <div class="mt-1">
                                    <x-select-input id="tanggal" wire:model.live="tanggal">
                                        <option value="">— Pilih tanggal —</option>
                                        @foreach ($tanggalList as $tanggalPilihan => $labelTanggal)
                                            <option value="{{ $tanggalPilihan }}">{{ $labelTanggal }}</option>
                                        @endforeach
                                    </x-select-input>
                                </div>
                                <div class="mt-1 text-xs text-muted">
                                    Booking paling cepat {{ $hariMinimal === 0 ? 'hari ini' : 'H+' . $hariMinimal }}, paling lambat
                                    H+{{ \App\Support\BookingMandiriUmum::HARI_MAKSIMAL }}. Hanya hari yang ada jadwal praktek.
                                </div>
                            </div>
                        @endif

                        @if ($tanggal !== '')
                            <div>
                                <x-input-label value="Dokter" />
                                <div class="mt-1 space-y-2">
                                    @forelse ($jadwalList as $jadwal)
                                        @php $nilaiJadwal = $jadwal->kd_dr_bpjs . '|' . $jadwal->jam_praktek; @endphp
                                        <label wire:key="jadwal-{{ $nilaiJadwal }}" @class([
                                            'flex items-center gap-3 p-3 border rounded-lg',
                                            'cursor-pointer hover:bg-surface-soft border-hairline' => $jadwal->sisa_kuota > 0,
                                            'opacity-60 border-hairline' => $jadwal->sisa_kuota <= 0,
                                        ])>
                                            <input type="radio" wire:model="jadwalDipilih" value="{{ $nilaiJadwal }}"
                                                @disabled($jadwal->sisa_kuota <= 0) class="text-brand-green focus:ring-brand-green">
                                            <div class="flex-1 min-w-0">
                                                <div class="font-semibold text-ink">{{ $jadwal->dr_name }}</div>
                                                <div class="text-sm text-muted">Jam {{ $jadwal->jam_praktek }}</div>
                                            </div>
                                            <div @class(['text-sm font-semibold', 'text-brand-green' => $jadwal->sisa_kuota > 0, 'text-red-700' => $jadwal->sisa_kuota <= 0])>
                                                {{ $jadwal->sisa_kuota > 0 ? 'Sisa ' . $jadwal->sisa_kuota : 'Penuh' }}
                                            </div>
                                        </label>
                                    @empty
                                        <div class="text-sm text-muted">Tidak ada jadwal dokter pada tanggal ini.</div>
                                    @endforelse
                                </div>
                                <x-input-error :messages="$errors->get('jadwalDipilih')" class="mt-1" />
                            </div>

                            <x-primary-button type="submit" class="justify-center w-full" wire:loading.attr="disabled" wire:target="simpanBooking">
                                <x-ikon nama="setujui" />
                                Buat Booking
                            </x-primary-button>
                        @endif
                    </form>
                @else
                    <div class="space-y-4 text-sm">
                        <div class="p-3 rounded-lg bg-surface-soft">
                            @include('pages.pendaftaran-mandiri.identitas-pasien')
                        </div>
                        @if ($bukti)
                            <div class="p-4 text-center border-2 border-dashed rounded-xl border-brand-green/40">
                                <div class="text-xs font-semibold uppercase text-muted">Kode Booking</div>
                                <div class="mt-1 font-mono text-2xl font-bold tracking-wider text-brand-green">{{ $bukti['noBooking'] }}</div>
                                <div class="mt-3 text-xs font-semibold uppercase text-muted">Nomor Antrean</div>
                                <div class="font-mono text-xl font-bold text-ink">{{ $bukti['nomorAntrean'] }}</div>
                            </div>
                            <dl class="grid grid-cols-3 gap-y-1">
                                <dt class="text-muted">Poli</dt>
                                <dd class="col-span-2 font-semibold text-ink">{{ $bukti['poli'] }}</dd>
                                <dt class="text-muted">Dokter</dt>
                                <dd class="col-span-2 font-semibold text-ink">{{ $bukti['dokter'] }}</dd>
                                <dt class="text-muted">Tanggal</dt>
                                <dd class="col-span-2 text-ink">{{ $bukti['tanggal'] }}</dd>
                                <dt class="text-muted">Jam praktek</dt>
                                <dd class="col-span-2 text-ink">{{ $bukti['jamPraktek'] }}</dd>
                                @if ($bukti['estimasi'] !== '')
                                    <dt class="text-muted">Perkiraan dilayani</dt>
                                    <dd class="col-span-2 text-ink">± {{ $bukti['estimasi'] }}</dd>
                                @endif
                            </dl>
                            <div class="p-3 rounded-lg bg-amber-50 text-amber-800">
                                <span class="font-semibold">Simpan layar ini (screenshot).</span>
                                Pada hari periksa, datang ke loket pendaftaran paling lambat 30 menit sebelum jam praktek,
                                tunjukkan kode booking untuk check-in. Pembayaran umum di kasir.
                            </div>
                        @endif
                        <button type="button" wire:click="keluar" class="font-semibold text-brand-green hover:underline">Selesai</button>
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>
