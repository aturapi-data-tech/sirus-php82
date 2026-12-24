{{-- Satu kelompok detail kunjungan (kartu label → nilai) di modal Kelengkapan EMR RJ / UGD / RI.
     Mewarisi dari x-kelengkapan-emr.tab-medis-administrasi: $kelompok, $bagianList, $gayaKelompok, $labelMono, $labelTebal. --}}
<section>
    <div class="flex items-center gap-2 p-2 mb-3 border-2 rounded-t-lg {{ $gayaKelompok[$kelompok]['pita'] ?? 'bg-surface-soft dark:border-gray-600' }}">
        <span class="inline-flex items-center justify-center w-8 h-8 text-base font-bold rounded-full {{ $gayaKelompok[$kelompok]['bulat'] ?? '' }}">{{ $gayaKelompok[$kelompok]['huruf'] ?? '•' }}</span>
        <span class="text-base font-semibold text-body dark:text-gray-300">{{ $kelompok }}</span>
    </div>
    <div class="grid items-start grid-cols-1 gap-4 xl:grid-cols-2">
        @foreach ($bagianList as $judulBagian => $isiBagian)
            <div class="overflow-hidden border shadow-sm bg-canvas border-hairline rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                <p class="px-4 pt-3 pb-2 ds-form-title">{{ $judulBagian }}</p>
                <ul class="border-t divide-y border-hairline-soft divide-hairline-soft dark:border-gray-700 dark:divide-gray-700">
                    @foreach ($isiBagian as $label => $nilai)
                        @php
                            $isPanjang = str_contains((string) $nilai, "\n") || mb_strlen((string) $nilai) > 60;
                            $isTebal = in_array($label, $labelTebal, true);
                        @endphp
                        @if ($isPanjang)
                            <li class="px-4 py-2 text-sm">
                                <p class="text-xs text-muted dark:text-gray-400">{{ $label }}</p>
                                <p class="mt-0.5 break-words whitespace-pre-line text-body dark:text-gray-200">{{ $nilai }}</p>
                            </li>
                        @else
                            <li @class(['flex items-start justify-between gap-4 px-4 py-2 text-sm', 'bg-surface-soft dark:bg-gray-800' => $isTebal])>
                                <span class="text-muted shrink-0 dark:text-gray-400">{{ $label }}</span>
                                <span @class([
                                    'text-right break-words min-w-0 text-ink dark:text-gray-100',
                                    'font-mono text-xs' => in_array($label, $labelMono, true),
                                    'tabular-nums' => str_contains((string) $nilai, 'Rp '),
                                    'font-semibold' => $isTebal,
                                    'font-medium' => !$isTebal,
                                ])>{{ $nilai }}</span>
                            </li>
                        @endif
                    @endforeach
                </ul>
            </div>
        @endforeach
    </div>
</section>
