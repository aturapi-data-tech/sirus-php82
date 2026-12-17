@props([
    // label => nilai, atau label => [nilai, satuan], mis. ['TD' => ['120/80', 'mmHg'], 'EWS' => 0].
    // Nilai 0 tetap tampil; kosong = "-" tanpa satuan.
    'isi' => [],
])

{{-- Beberapa nilai pendek dalam SATU sel tabel ("TD 120/80 mmHg  Nadi 88 x/mnt"), pengganti satu kolom per nilai.
     Lebar tiap nilai sama dan yang kosong tetap "-", supaya antar baris tetap lurus dan mudah dibandingkan. --}}
<div {{ $attributes->class('flex flex-wrap gap-x-3 gap-y-1 text-base') }}>
    @foreach ($isi as $label => $nilaiSatuan)
        @php([$nilai, $satuan] = array_pad((array) $nilaiSatuan, 2, ''))
        <span @class(['min-w-28', 'whitespace-nowrap' => mb_strlen((string) $nilai) <= 18])><span class="text-sm text-muted-soft">{{ $label }}</span>
            <span @class(['text-ink dark:text-gray-200' => filled($nilai), 'text-muted-soft' => blank($nilai)])>{{ filled($nilai) ? $nilai : '-' }}</span>
            @if (filled($nilai) && $satuan)
                <span class="text-sm text-muted-soft">{{ $satuan }}</span>
            @endif
        </span>
    @endforeach
</div>
