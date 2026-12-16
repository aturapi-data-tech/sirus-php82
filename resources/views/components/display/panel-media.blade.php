@props([
    // App\Support\MediaDisplay::playlist(); kosong = panel tidak dirender (layar antrian memakai lebar penuh).
    'playlist' => [],
])

{{--
    Panel video & foto di sisi kanan layar antrian TV. Halaman memberi $playlistMedia kosong bila
    ?media=0 di URL atau tak ada media tayang. wire:key tetap supaya poll 15 detik tidak membuat ulang pemutar.
--}}
@if ($playlist !== [])
    {{-- Setinggi media 16:9 (bukan setinggi layar) supaya tak ada pita hitam atas-bawah --}}
    <aside wire:key="panel-media-display" {{ $attributes->class(['shrink-0 w-[42%]']) }}>
        <x-display.pemutar-media :playlist="$playlist" class="w-full aspect-video rounded-xl" />
    </aside>
@endif
