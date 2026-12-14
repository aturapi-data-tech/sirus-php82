@props([
    // Playlist awal (App\Support\MediaDisplay::playlist()); sesudahnya diambil sendiri tiap 60 detik.
    'playlist' => [],
    // true = mulai tanpa suara (pratinjau backoffice) — suara lewat tombol "Nyalakan Suara".
    'bisu' => false,
])

{{--
    Pemutar playlist video & foto — panel media di layar antrian TV (x-display.panel-media)
    dan pratinjau di /master/media-display.
    wire:ignore: halaman antrian ber-wire:poll tidak boleh me-render ulang pemutar (video terputus).
    Logika di resources/js/app.js (Alpine.data "pemutarMedia"); aturan tayang di App\Support\MediaDisplay.
--}}
<div wire:ignore
    x-data="pemutarMedia({ playlistAwal: @js($playlist), urlDaftar: @js(route('display.media.daftar')), bisuAwal: @js((bool) $bisu) })"
    {{ $attributes->class(['relative overflow-hidden select-none']) }}>

    {{-- Tanpa latar hitam: sisa ruang (media beda rasio) mengikuti latar layar --}}
    <video x-ref="video" playsinline preload="auto"
        x-show="aktif && aktif.jenis === 'VIDEO'"
        x-on:ended="berikutnya()"
        x-on:error="if (aktif && aktif.jenis === 'VIDEO') lewati()"
        class="absolute inset-0 object-contain w-full h-full"></video>

    <img x-ref="foto" alt=""
        x-show="aktif && aktif.jenis === 'FOTO'"
        x-on:error="if (aktif && aktif.jenis === 'FOTO') lewati()"
        class="absolute inset-0 object-contain w-full h-full">

    {{-- Belum ada media tayang --}}
    <div x-show="!aktif" class="absolute inset-0 flex flex-col items-center justify-center gap-3 bg-surface-soft">
        <img src="{{ asset('images/Logo Persegi.png') }}" alt="RSI Madinah" class="w-auto h-16">
        <p class="text-sm text-muted">Belum ada media yang ditayangkan.</p>
    </div>

    {{-- Autoplay bersuara ditolak browser (atau pratinjau dibisukan) → perlu satu klik --}}
    <button type="button" x-show="perluKlikSuara && aktif && aktif.jenis === 'VIDEO'"
        x-on:click="nyalakanSuara()"
        class="absolute inline-flex items-center gap-2 px-3 py-1.5 text-sm font-semibold text-white rounded-lg left-3 bottom-3 bg-black/60 hover:bg-black/80">
        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M19.114 5.636a9 9 0 010 12.728M16.463 8.288a5.25 5.25 0 010 7.424M6.75 8.25l4.72-4.72a.75.75 0 011.28.53v15.88a.75.75 0 01-1.28.53l-4.72-4.72H4.51c-.88 0-1.704-.507-1.938-1.354A9.01 9.01 0 012.25 12c0-.83.112-1.633.322-2.396C2.806 8.756 3.63 8.25 4.51 8.25H6.75z" />
        </svg>
        Nyalakan Suara
    </button>
</div>
