<?php

use Livewire\Component;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Illuminate\Support\Facades\DB;
use App\Support\MediaDisplay;
use Carbon\Carbon;

new #[Layout('layouts.app-fullscreen')] #[Title('Jadwal Poli Hari Ini')] class extends Component {
    /**
     * ════════════════════════════════════════════════════════════════════════
     *  DISPLAY PUBLIK — JADWAL POLI HARI INI + COUNTER PASIEN
     * ════════════════════════════════════════════════════════════════════════
     *
     *  TUJUAN
     *  ──────
     *  Layar TV di lobi RJ → pasien lihat jadwal dokter hari ini lengkap
     *  dengan status pelayanan (sudah berapa pasien? berapa sisa kuota?).
     *
     *  WORKFLOW DATA (3 sumber gabung)
     *  ───────────────────────────────
     *
     *  ┌──────────────────────────────────────────────────────────────────┐
     *  │ 1. JADWAL (scmst_scpolis)                                         │
     *  │    Master jadwal dokter per hari (day_id 1-7 = Senin-Minggu) +    │
     *  │    kuota harian. day_id sekarang = Carbon::dayOfWeekIso.          │
     *  │                                                                    │
     *  │ 2. PASIEN HARI INI (rsview_rjkasir)                               │
     *  │    Group by (poli_id, dr_id) → split berdasarkan tahap pelayanan: │
     *  │     • Proses Dilayani = rj_status='A' AND                         │
     *  │                 waktu_selesai_pelayanan IS NULL                   │
     *  │                 (baru daftar / sedang diperiksa)                  │
     *  │     • Selesai = waktu_selesai_pelayanan IS NOT NULL OR            │
     *  │                 rj_status='L' (keluar ruang periksa / sudah pulang)│
     *  │                                                                    │
     *  │ 3. BOOKING JKN (referensi_mobilejkn_bpjs)                         │
     *  │    Tabel pre-arrival booking dari BPJS Mobile JKN. Field penting: │
     *  │     • tanggalperiksa, kodepoli (=kd_poli_bpjs),                   │
     *  │       kodedokter (=kd_dr_bpjs), status                            │
     *  │     • status: 'Belum'   = booking belum checkin                   │
     *  │               'Checkin' = sudah datang & register                 │
     *  │               'Batal'   = dibatalkan (di-exclude)                 │
     *  │    Mapping kode BPJS → local lewat rsmst_polis.kd_poli_bpjs &     │
     *  │    rsmst_doctors.kd_dr_bpjs.                                      │
     *  └──────────────────────────────────────────────────────────────────┘
     *
     *  STATE SESI (jam sekarang vs jadwal)
     *  ───────────────────────────────────
     *  • BUKA  = mulai_praktek ≤ jam now ≤ selesai_praktek (ring brand-green)
     *  • AKAN  = jam now < mulai_praktek (amber badge)
     *  • TUTUP = jam now > selesai_praktek (gray, row di-dim)
     *
     *  HUNIAN
     *  ──────
     *  occ = (terdaftar / kuota) * 100
     *  Bar warna: <70% brand-green · 70-89% amber · ≥90% rose
     *  "Sisa" warning amber kalau ≤5 slot.
     *
     *  LAYOUT
     *  ──────
     *  Top: 5 stat box (Jadwal · Kuota · Booking · Proses Dilayani · Selesai)
     *  Grid card responsive: 1/2/3/4/5 cols (mobile → 2xl monitor)
     *  Per card: badge sesi · dokter · jam · bar hunian · 4-counter
     *  (Booking | Proses | Selesai | Sisa). Variable internal masih pakai
     *  $antri / n_antri supaya kode tetap ringkas.
     *
     *  PRIVASI
     *  ───────
     *  Aman — tidak ada nama pasien / NIK / EMR di display ini. Hanya
     *  agregat count + jadwal dokter (info publik).
     * ════════════════════════════════════════════════════════════════════════
     */
    public string $myTitle = 'Jadwal Poli Hari Ini';

    /** Panel video & foto (Media Display) di kanan; matikan per layar dengan ?media=0 di URL. */
    #[Locked]
    public bool $tampilMedia = true;

    public function mount(): void
    {
        $this->tampilMedia = request()->query('media') !== '0';
    }

    public function placeholder(): string
    {
        return '<div class="p-8 text-center text-muted-soft">Memuat jadwal…</div>';
    }

    public function with(): array
    {
        $now = Carbon::now(config('app.timezone'));
        $today = $now->format('Y-m-d');
        $dayId = $now->dayOfWeekIso; // 1=Senin .. 7=Minggu
        $nowTime = $now->format('H:i:s');

        // Count pasien per (poli_id, dr_id) hari ini, dipisah berdasarkan tahap pelayanan.
        // Bukan cuma pakai rj_status, tapi gabungkan dgn waktu_selesai_pelayanan supaya akurat:
        //   - Proses Dilayani (variabel: $antri / n_antri):
        //         rj_status='A' AND waktu_selesai_pelayanan IS NULL
        //         (mencakup yang baru daftar belum masuk ruang + yang sedang diperiksa)
        //   - Selesai = waktu_selesai_pelayanan IS NOT NULL OR rj_status='L'
        //             (sudah keluar ruang periksa — diperiksa selesai, atau sudah lunas/pulang)
        $counts = DB::table('rsview_rjkasir')->select('poli_id', 'dr_id', DB::raw("count(case when rj_status = 'A' and waktu_selesai_pelayanan is null then 1 end) as n_antri"), DB::raw("count(case when waktu_selesai_pelayanan is not null or rj_status = 'L' then 1 end) as n_selesai"), DB::raw('count(*) as n_total'))->where(DB::raw("to_char(rj_date,'yyyy-mm-dd')"), $today)->where('klaim_id', '!=', 'KR')->groupBy('poli_id', 'dr_id')->get()->keyBy(fn($r) => $r->poli_id . '|' . $r->dr_id);

        // Total booking JKN untuk pelayanan hari ini — termasuk yang belum datang.
        // Pola sumber sama dgn modul Daftar RJ (referensi_mobilejkn_bpjs).
        // Status: 'Belum' = belum checkin, 'Checkin' = sudah datang, 'Batal' = dibatalkan (di-exclude).
        $bookings = DB::table('referensi_mobilejkn_bpjs as b')->leftJoin('rsmst_polis as p', 'p.kd_poli_bpjs', '=', 'b.kodepoli')->leftJoin('rsmst_doctors as d', 'd.kd_dr_bpjs', '=', 'b.kodedokter')->where('b.tanggalperiksa', $today)->where('b.status', '!=', 'Batal')->select('p.poli_id', 'd.dr_id', 'b.status', DB::raw('count(*) as n'))->groupBy('p.poli_id', 'd.dr_id', 'b.status')->get()->groupBy(fn($r) => ($r->poli_id ?? '?') . '|' . ($r->dr_id ?? '?'));

        // Jadwal hari ini dari scmst_scpolis (status_=1 aktif).
        $jadwal = DB::table('scmst_scpolis as sc')
            ->leftJoin('rsmst_polis as p', 'sc.poli_id', '=', 'p.poli_id')
            ->leftJoin('rsmst_doctors as d', 'sc.dr_id', '=', 'd.dr_id')
            ->where('sc.day_id', $dayId)
            ->where('sc.sc_poli_status_', '1')
            ->select(['sc.poli_id', 'p.poli_desc', 'sc.dr_id', 'd.dr_name', 'sc.mulai_praktek', 'sc.selesai_praktek', 'sc.kuota', 'sc.sc_poli_ket'])
            ->orderBy('sc.mulai_praktek')
            ->orderBy('p.poli_desc')
            ->get()
            ->map(function ($r) use ($counts, $bookings, $nowTime) {
                $key = $r->poli_id . '|' . $r->dr_id;
                $c = $counts->get($key);
                $antri = (int) ($c->n_antri ?? 0);
                $selesai = (int) ($c->n_selesai ?? 0);
                $terdaftar = (int) ($c->n_total ?? 0);

                $b = $bookings->get($key, collect());
                $bookingBelum = (int) $b->where('status', 'Belum')->sum('n');
                $bookingCheckin = (int) $b->where('status', 'Checkin')->sum('n');
                $bookingTotal = $bookingBelum + $bookingCheckin;

                $kuota = (int) ($r->kuota ?: 0);
                $sisa = max(0, $kuota - $terdaftar);

                // Status sesi berdasarkan jam sekarang.
                $mulai = $r->mulai_praktek ?: '00:00:00';
                $selesaiJam = $r->selesai_praktek ?: '23:59:59';
                if ($nowTime < $mulai) {
                    $sesi = 'akan';
                } elseif ($nowTime > $selesaiJam) {
                    $sesi = 'tutup';
                } else {
                    $sesi = 'buka';
                }

                $occ = $kuota > 0 ? round(($terdaftar / $kuota) * 100) : 0;

                return [
                    'poli_id' => $r->poli_id,
                    'poli_desc' => $r->poli_desc,
                    'dr_id' => $r->dr_id,
                    'dr_name' => $r->dr_name ?: '(belum dipetakan)',
                    'mulai' => substr($mulai, 0, 5),
                    'selesai_jam' => substr($selesaiJam, 0, 5),
                    'kuota' => $kuota,
                    'antri' => $antri,
                    'selesai' => $selesai,
                    'booking' => $bookingTotal,
                    'booking_belum' => $bookingBelum,
                    'booking_checkin' => $bookingCheckin,
                    'terdaftar' => $terdaftar,
                    'sisa' => $sisa,
                    'occ' => $occ,
                    'sesi' => $sesi,
                ];
            });

        $totalAntri = $jadwal->sum('antri');
        $totalSelesai = $jadwal->sum('selesai');
        $totalBooking = $jadwal->sum('booking');
        $totalBookingBelum = $jadwal->sum('booking_belum');
        $totalKuota = $jadwal->sum('kuota');
        $totalTerdaftar = $jadwal->sum('terdaftar');

        return [
            'jadwal' => $jadwal->values(),
            'totalAntri' => $totalAntri,
            'totalSelesai' => $totalSelesai,
            'totalBooking' => $totalBooking,
            'totalBookingBelum' => $totalBookingBelum,
            'totalKuota' => $totalKuota,
            'totalTerdaftar' => $totalTerdaftar,
            'totalJadwal' => $jadwal->count(),
            'hariIni' => $now->locale('id')->isoFormat('dddd, D MMMM YYYY'),
            'jamNow' => $now->format('H:i:s'),
            'playlistMedia' => $this->tampilMedia ? MediaDisplay::playlist() : [],
        ];
    }
};
?>

    {{-- Diperbarui tiap 15 detik (angka pasien, status BUKA/TUTUP, jam) — sama dengan Antrian Poli RJ --}}
    <div class="relative overflow-hidden bg-canvas h-screen" wire:poll.15s.keep-alive>

        {{-- Watermark logogram brand (pola welcome) --}}
        <div class="absolute inset-0 z-0 overflow-hidden pointer-events-none">
            <img src="{{ asset('images/Logogram black solid.png') }}" alt=""
                class="absolute -right-[6%] -bottom-[12%] w-[34rem] opacity-5">
        </div>

        <div class="relative z-10 flex flex-col h-full w-full px-4 pt-4 pb-2" x-data="autoScroller({ step: 1, interval: 25, waitTop: 800, waitBottom: 1200 })" x-init="start()">

            {{-- Header — 3 kolom: TITLE kiri · INFO BAR tengah · JAM kanan --}}
            <div class="flex flex-wrap items-stretch justify-between gap-3 mb-3">
                {{-- KIRI: logo + title + tanggal --}}
                <div class="shrink-0 flex items-center gap-3">
                    <img src="{{ asset('images/Logo Persegi.png') }}" alt="RSI Madinah"
                        class="h-16 w-auto shrink-0">
                    <div>
                        <h1 class="text-2xl sm:text-3xl font-bold text-brand-green leading-tight">{{ $myTitle }}</h1>
                        <p class="text-sm text-body capitalize">{{ $hariIni }}</p>
                        {{-- Garis aksen brand: segmen lime (Graphic Standard Manual) --}}
                        <div class="mt-1.5 h-0.5 w-28 bg-brand-lime"></div>
                    </div>
                </div>

                {{-- TENGAH: stats (atas) + legend (bawah), grow ke kanan, isi rata tengah --}}
                <div class="flex-1 min-w-[280px] flex flex-col items-end justify-center gap-0.5 px-3 py-1.5">
                    {{-- Stats real-time — neutral gray, hanya angka bold mono (selaras gaya "Sekarang") --}}
                    <div class="flex flex-wrap items-center justify-end gap-x-4 gap-y-0.5 text-base text-muted">
                        <span>Jadwal <span class="font-bold font-mono text-body-strong">{{ $totalJadwal }}</span></span>
                        <span class="text-muted-soft">·</span>
                        <span>Kuota <span class="font-bold font-mono text-body-strong">{{ $totalKuota }}</span></span>
                        <span class="text-muted-soft">·</span>
                        <span title="Total booking JKN (Belum datang + Sudah Checkin)">
                            Booking <span class="font-bold font-mono text-body-strong">{{ $totalBooking }}</span>
                            @if ($totalBookingBelum > 0)
                                <span class="text-xs text-muted-soft">({{ $totalBookingBelum }} blm dtg)</span>
                            @endif
                        </span>
                        <span class="text-muted-soft">·</span>
                        <span title="Masih dalam proses (belum keluar ruang periksa)">
                            Proses Dilayani <span class="font-bold font-mono text-body-strong">{{ $totalAntri }}</span>
                        </span>
                        <span class="text-muted-soft">·</span>
                        <span title="Sudah selesai pelayanan / pulang">
                            Selesai <span class="font-bold font-mono text-body-strong">{{ $totalSelesai }}</span>
                        </span>
                    </div>

                    {{-- Legend ringkas (sub-row hint) — neutral --}}
                    <div class="flex flex-wrap items-center justify-end gap-x-3 gap-y-0.5 text-sm text-muted-soft">
                        <span class="font-semibold uppercase tracking-wide">Ket:</span>
                        <span><span class="font-semibold text-body">Booking Layanan</span> = daftar JKN</span>
                        <span class="text-muted-soft">·</span>
                        <span><span class="font-semibold text-body">Proses Dilayani</span> = antri / diperiksa</span>
                        <span class="text-muted-soft">·</span>
                        <span><span class="font-semibold text-body">Selesai Pelayanan</span> = sudah diperiksa</span>
                        <span class="text-muted-soft">·</span>
                        <span><span class="font-semibold text-body">Sisa Kuota</span> = slot tersisa</span>
                    </div>
                </div>

                {{-- KANAN: jam sekarang --}}
                <div class="shrink-0 text-right self-center">
                    <div class="text-sm text-muted">Sekarang</div>
                    <div class="text-xl font-mono font-semibold text-body-strong">{{ $jamNow }}</div>
                </div>
            </div>

            {{-- Grid cards (kiri) · panel media (kanan; layar tegak: bawah selebar layar — bila ada media tayang) --}}
            <div class="flex flex-1 min-h-0 gap-3 portrait:flex-col">
            <div class="flex-1 min-w-0 min-h-0 overflow-auto" x-ref="scroller" x-on:mouseenter="pause()"
                x-on:mouseleave="resume()">

                @if ($jadwal->isEmpty())
                    <div class="w-full p-8 text-center text-sm text-muted">
                        Tidak ada jadwal poli untuk hari ini.
                    </div>
                @else
                    @php
                        // Saat panel media tampil: satu kolom, kartu mendatar & huruf besar (terbaca dari jauh).
                        $kartuBesar = $playlistMedia !== [];
                        $kelasPoli = $kartuBesar ? 'text-base' : 'text-[11px]';
                        $kelasSesi = $kartuBesar ? 'px-2.5 py-1 text-xs' : 'px-1.5 py-0.5 text-[9px]';
                        $kelasDokter = $kartuBesar ? 'text-2xl line-clamp-2' : 'text-sm truncate';
                        $kelasJam = $kartuBesar ? 'text-lg mt-1' : 'text-[11px] mt-0.5';
                        $kelasLabel = $kartuBesar ? 'text-xs' : 'text-[10px]';
                        $kelasAngka = $kartuBesar ? 'text-4xl' : 'text-lg';
                        $kelasSubteks = $kartuBesar ? 'text-xs' : 'text-[10px]';
                    @endphp
                    <div class="grid {{ $kartuBesar ? 'grid-cols-1 gap-3' : 'gap-2 grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 2xl:grid-cols-5' }}">
                        @foreach ($jadwal as $it)
                            @php
                                $sesiClass = match ($it['sesi']) {
                                    'buka' => 'bg-brand-green text-white',
                                    'akan' => 'bg-warning text-white',
                                    'tutup' => 'bg-hairline text-body',
                                };
                                $sesiLabel = match ($it['sesi']) {
                                    'buka' => 'BUKA',
                                    'akan' => 'AKAN',
                                    'tutup' => 'TUTUP',
                                };
                                $occBar =
                                    $it['occ'] >= 90
                                        ? 'bg-error'
                                        : ($it['occ'] >= 70
                                            ? 'bg-warning'
                                            : 'bg-brand-green');
                                $occCls =
                                    $it['occ'] >= 90
                                        ? 'text-error-deep'
                                        : ($it['occ'] >= 70
                                            ? 'text-warning-deep'
                                            : 'text-brand-green');
                                $dim = $it['sesi'] === 'tutup';
                                $cardBg = $dim
                                    ? 'bg-surface-soft border-hairline'
                                    : ($it['sesi'] === 'buka'
                                        ? 'bg-surface-elevated border-brand-green/40 ring-1 ring-brand-green/10'
                                        : 'bg-surface-elevated border-hairline');
                            @endphp
                            <div class="rounded-lg border {{ $cardBg }} overflow-hidden flex flex-col">
                                {{-- Header card: poli + sesi --}}
                                <div class="flex items-center justify-between gap-2 border-b border-hairline-soft {{ $kartuBesar ? 'px-4 py-2' : 'px-3 py-1.5' }}">
                                    <h3 class="{{ $kelasPoli }} font-bold uppercase tracking-wide text-body-strong truncate"
                                        title="{{ $it['poli_desc'] }}">
                                        {{ $it['poli_desc'] ?: 'POLI -' }}
                                    </h3>
                                    <span
                                        class="shrink-0 rounded font-bold tracking-wider {{ $kelasSesi }} {{ $sesiClass }}">
                                        {{ $sesiLabel }}
                                    </span>
                                </div>

                                {{-- Body card: kartu besar = mendatar (dokter kiri · angka kanan) --}}
                                <div class="flex flex-1 {{ $kartuBesar ? 'flex-row items-center gap-6 px-4 py-3' : 'flex-col gap-1.5 px-3 py-2' }}">
                                    <div class="{{ $kartuBesar ? 'w-2/5 min-w-0 flex flex-col gap-2' : 'contents' }}">
                                    {{-- Dokter + jam --}}
                                    <div>
                                        <div class="{{ $kelasDokter }} font-semibold leading-tight {{ $dim ? 'text-muted' : 'text-ink' }}"
                                            title="{{ $it['dr_name'] }}">
                                            {{ $it['dr_name'] }}
                                        </div>
                                        <div class="{{ $kelasJam }} font-mono text-muted">
                                            {{ $it['mulai'] }} – {{ $it['selesai_jam'] }}
                                        </div>
                                    </div>

                                    {{-- Progress bar + terdaftar --}}
                                    <div class="flex items-center gap-1.5">
                                        <div class="flex-1 bg-surface-soft rounded-full min-w-[40px] {{ $kartuBesar ? 'h-2.5' : 'h-1.5' }}">
                                            <div class="{{ $occBar }} rounded-full transition-all {{ $kartuBesar ? 'h-2.5' : 'h-1.5' }}"
                                                style="width: {{ min(100, $it['occ']) }}%"></div>
                                        </div>
                                        <span
                                            class="{{ $kartuBesar ? 'text-sm' : 'text-[10px]' }} font-mono font-bold {{ $occCls }} shrink-0">{{ $it['occ'] }}%</span>
                                    </div>
                                    @if ($kartuBesar)
                                        <div class="text-xs text-muted-soft">
                                            Kuota: <span class="font-mono font-semibold text-muted">{{ $it['kuota'] }}</span>
                                        </div>
                                    @endif
                                    </div>

                                    {{-- 4 counter row: Booking · Proses · Selesai · Sisa
                                         Setiap cell pakai flex-col + justify-between + min-height supaya
                                         label rata atas · angka rata tengah · subteks rata bawah,
                                         konsisten lintas kolom meski ada/tidak subteks. --}}
                                    @php
                                        $sisaEfektif = max(0, $it['sisa'] - $it['booking_belum']);
                                        $tooltipSisa =
                                            $it['booking_belum'] > 0
                                                ? "Sisa kuota: {$it['sisa']} · Estimasi setelah {$it['booking_belum']} booking masuk: {$sisaEfektif}"
                                                : 'Slot kuota yang masih tersedia';
                                    @endphp
                                    <div class="grid grid-cols-4 gap-0.5 {{ $kartuBesar ? 'flex-1' : 'mt-1 pt-1.5 border-t border-hairline-soft' }}">

                                        {{-- Booking Layanan --}}
                                        <div class="flex flex-col items-center justify-between text-center min-h-[4rem] py-0.5"
                                            title="Pasien daftar online via aplikasi JKN — Belum datang: {{ $it['booking_belum'] }} · Sudah checkin: {{ $it['booking_checkin'] }}">
                                            <div
                                                class="{{ $kelasLabel }} uppercase tracking-wider text-info-deep/80 font-bold leading-tight">
                                                <span class="block">Booking</span><span class="block">Layanan</span>
                                            </div>
                                            <div
                                                class="my-2 {{ $kelasAngka }} font-bold font-mono leading-none {{ $it['booking'] > 0 ? 'text-info' : 'text-muted-soft' }}">
                                                {{ $it['booking'] }}
                                            </div>
                                            <div class="{{ $kelasSubteks }} text-info/80 leading-tight whitespace-nowrap">
                                                @if ($it['booking_belum'] > 0)
                                                    {{ $it['booking_belum'] }} blm dtg
                                                @else
                                                    &nbsp;
                                                @endif
                                            </div>
                                        </div>

                                        {{-- Proses Dilayani --}}
                                        <div class="flex flex-col items-center justify-between text-center min-h-[4rem] py-0.5 border-l border-hairline-soft"
                                            title="Proses Dilayani — sedang antri di poli atau sedang diperiksa dokter">
                                            <div
                                                class="{{ $kelasLabel }} uppercase tracking-wider text-error-deep/70 font-bold leading-tight">
                                                <span class="block">Proses</span><span class="block">Dilayani</span>
                                            </div>
                                            <div
                                                class="my-2 {{ $kelasAngka }} font-bold font-mono leading-none {{ $it['antri'] > 0 ? 'text-error-deep' : 'text-muted-soft' }}">
                                                {{ $it['antri'] }}
                                            </div>
                                            <div class="{{ $kelasSubteks }} leading-tight">&nbsp;</div>
                                        </div>

                                        {{-- Selesai Pelayanan --}}
                                        <div class="flex flex-col items-center justify-between text-center min-h-[4rem] py-0.5 border-l border-hairline-soft"
                                            title="Pasien yang sudah keluar ruang periksa (selesai diperiksa atau sudah lunas)">
                                            <div
                                                class="{{ $kelasLabel }} uppercase tracking-wider text-brand-green/80 font-bold leading-tight">
                                                <span class="block">Selesai</span><span class="block">Pelayanan</span>
                                            </div>
                                            <div
                                                class="my-2 {{ $kelasAngka }} font-bold font-mono leading-none {{ $it['selesai'] > 0 ? 'text-brand-green' : 'text-muted-soft' }}">
                                                {{ $it['selesai'] }}
                                            </div>
                                            <div class="{{ $kelasSubteks }} leading-tight">&nbsp;</div>
                                        </div>

                                        {{-- Sisa Kuota --}}
                                        <div class="flex flex-col items-center justify-between text-center min-h-[4rem] py-0.5 border-l border-hairline-soft"
                                            title="{{ $tooltipSisa }}">
                                            <div
                                                class="{{ $kelasLabel }} uppercase tracking-wider text-muted font-bold leading-tight">
                                                <span class="block">Sisa</span><span class="block">Kuota</span>
                                            </div>
                                            <div
                                                class="my-2 {{ $kelasAngka }} font-bold font-mono leading-none {{ $it['sisa'] <= 5 ? 'text-warning-deep' : 'text-body-strong' }}">
                                                {{ $it['sisa'] }}
                                            </div>
                                            <div class="{{ $kelasSubteks }} text-muted-soft leading-tight whitespace-nowrap">
                                                @if ($it['booking_belum'] > 0)
                                                    ≈ {{ $sisaEfektif }} efektif
                                                @else
                                                    &nbsp;
                                                @endif
                                            </div>
                                        </div>
                                    </div>

                                    {{-- Kuota footer (kartu besar: kuota sudah di kolom kiri) --}}
                                    @unless ($kartuBesar)
                                        <div class="text-[9px] text-muted-soft text-right mt-auto pt-1">
                                            Kuota: <span
                                                class="font-mono font-semibold text-muted">{{ $it['kuota'] }}</span>
                                        </div>
                                    @endunless
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif

            </div>

            <x-display.panel-media :playlist="$playlistMedia" />
            </div>

            {{-- Footer — garis hairline + segmen lime kiri (Graphic Standard Manual) --}}
            <div class="relative h-px bg-hairline mt-2">
                <div class="absolute left-0 -top-px h-0.5 w-20 bg-brand-lime"></div>
            </div>
            <div class="mt-1.5 flex items-center justify-between text-[11px] text-muted-soft">
                <span>SIRus · Jadwal Poli RJ · diperbarui tiap 15 detik</span>
                <span>© {{ date('Y') }} RSI Madinah</span>
            </div>
        </div>

        <script>
            document.addEventListener('alpine:init', () => {
                // re-use definisi yang sama dgn antrian-apotek-rj; aman didefinisikan ulang
                if (Alpine.$data?.autoScroller) return;
                Alpine.data('autoScroller', (opts = {}) => ({
                    step: opts.step ?? 1,
                    interval: opts.interval ?? 25,
                    waitTop: opts.waitTop ?? 800,
                    waitBottom: opts.waitBottom ?? 1200,
                    timer: null,
                    running: false,
                    start() {
                        const mql = window.matchMedia('(prefers-reduced-motion: reduce)');
                        if (mql.matches) return;
                        this.running = true;
                        // Poll 15 dtk TIDAK me-reset gulir: posisi dipertahankan sampai bawah, baru kembali ke atas.
                        this.scrollLoop(true);
                    },
                    restart() {
                        this.pause();
                        const el = this.$refs.scroller;
                        if (el) el.scrollTop = 0;
                        this.resume(true);
                    },
                    pause() {
                        this.running = false;
                        if (this.timer) {
                            clearTimeout(this.timer);
                            this.timer = null;
                        }
                    },
                    resume(fromTop = false) {
                        if (this.running) return;
                        this.running = true;
                        this.scrollLoop(fromTop);
                    },
                    scrollLoop(fromTop = false) {
                        if (!this.running) return;
                        const el = this.$refs.scroller;
                        if (!el) return;
                        if (fromTop) this.timer = setTimeout(() => this.tick(), this.waitTop);
                        else this.tick();
                    },
                    tick() {
                        if (!this.running) return;
                        const el = this.$refs.scroller;
                        if (!el) return;
                        const atBottom = Math.ceil(el.scrollTop + el.clientHeight) >= el.scrollHeight;
                        if (atBottom) {
                            this.timer = setTimeout(() => {
                                el.scrollTop = 0;
                                this.timer = setTimeout(() => {
                                    if (this.running) this.tick();
                                }, this.waitTop);
                            }, this.waitBottom);
                            return;
                        }
                        el.scrollTop += this.step;
                        this.timer = setTimeout(() => this.tick(), this.interval);
                    }
                }));
            });
        </script>

    </div>
