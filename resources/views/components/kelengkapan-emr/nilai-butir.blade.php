{{-- Isi tersimpan satu butir daftar periksa Kelengkapan EMR ($item['nilai'], opsional — saat ini diisi RJ). --}}
@if (filled($item['nilai'] ?? null))
    <p class="mt-0.5 text-xs font-normal break-words whitespace-pre-line text-body dark:text-gray-300">{{ $item['nilai'] }}</p>
@endif
