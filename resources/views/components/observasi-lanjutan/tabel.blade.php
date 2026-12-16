@props([
    // Entri observasi.observasiLanjutan.tandaVital[] (RI & UGD bentuknya sama); diurutkan terbaru di atas di sini.
    'daftar' => [],
    // true → kartu di tab EMR: semua entri tetap tampil, tingginya dibatasi & bisa digulir, kepala tabel menempel.
    'kartu' => false,
    // Method Livewire hapus, menerima waktuPemeriksaan. null = tanpa kolom Aksi (form terkunci).
    'hapus' => null,
])

@php
    $entriTerurut = collect($daftar)
        ->sortByDesc(fn($entri) => strtotime(str_replace('/', '-', $entri['waktuPemeriksaan'] ?? '')) ?: 0)
        ->values();
    $kelasKepala = 'px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700 bg-surface-card dark:bg-gray-800' . ($kartu ? ' sticky top-0 z-10' : '');
    $jumlahKolom = $hapus ? 6 : 5;
@endphp

{{-- Tabel Observasi Lanjutan, dipakai RI & UGD (kartu di tab EMR dan layar daftar di modal).
     Satu baris = satu pemeriksaan; isian intensif & skor EWS per parameter ada di rincian (panah). --}}
<div {{ $attributes->merge(['class' => ($kartu ? 'overflow-auto max-h-96' : 'overflow-x-auto') . ' border rounded-2xl border-hairline bg-canvas dark:border-gray-700 dark:bg-gray-900']) }}>
    <table class="min-w-full text-sm">
        <thead>
            <tr class="text-xs font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                <th class="{{ $kelasKepala }} w-10"><span class="sr-only">Rincian</span></th>
                <th class="{{ $kelasKepala }}">Waktu / Pemeriksa</th>
                <th class="{{ $kelasKepala }}">Tanda Vital</th>
                <th class="{{ $kelasKepala }}">EWS / Pantau Ulang</th>
                <th class="{{ $kelasKepala }}">Cairan / Tetesan</th>
                @if ($hapus)
                    <th class="{{ $kelasKepala }} text-right">Aksi</th>
                @endif
            </tr>
        </thead>
        @forelse ($entriTerurut as $entri)
            @php
                $ews = is_array($entri['ews'] ?? null) && !empty($entri['ews']['tersedia']) ? $entri['ews'] : null;
                $skorPer = $ews['per'] ?? [];
                $intensif = \App\Support\Options\ObservasiIntensifOptions::ringkas($entri['intensif'] ?? null);
                $isi = fn(string $kunci) => filled($entri[$kunci] ?? null) ? $entri[$kunci] : '-';
                $oksigen = match ($entri['oksigen'] ?? '') {
                    'O2' => trim('O₂ ' . ($entri['alatOksigen'] ?? '')),
                    'ROOM_AIR' => 'Room air',
                    default => '-',
                };
                // [label, nilai, satuan, kunci skor EWS yang ditempel di sebelahnya]
                $tandaVital = [
                    ['Tekanan darah', $isi('sistolik') . '/' . $isi('distolik'), 'mmHg', ['sistolik', 'distolik']],
                    ['Nadi', $isi('frekuensiNadi'), 'x/mnt', ['frekuensiNadi']],
                    ['Nafas', $isi('frekuensiNafas'), 'x/mnt', ['frekuensiNafas']],
                    ['Suhu', $isi('suhu'), '°C', ['suhu']],
                    ['SpO₂', $isi('spo2') . (filled($entri['spo2Skala2'] ?? null) ? ' (S2 ' . $entri['spo2Skala2'] . ')' : ''), '%', filled($entri['spo2Skala2'] ?? null) ? ['spo2Skala2'] : ['spo2']],
                    ['Oksigen', $oksigen, '', ['oksigen']],
                    ['GDA', $isi('gda'), 'mg/dL', []],
                    ['GCS', $isi('gcs'), '', []],
                    ['Kesadaran', $isi('kesadaran'), '', ['kesadaran']],
                ];
            @endphp
            <tbody x-data="{ terbuka: false }" wire:key="observasi-{{ $kartu ? 'kartu' : 'daftar' }}-{{ $entri['waktuPemeriksaan'] ?? $loop->index }}"
                class="border-b border-hairline dark:border-gray-700">
                <tr x-on:click="terbuka = !terbuka" class="cursor-pointer hover:bg-surface-soft dark:hover:bg-gray-800/60">
                        <td class="px-4 py-3 text-muted dark:text-gray-400">
                            <button type="button" x-bind:aria-expanded="terbuka" aria-label="Rincian observasi">
                                <svg class="w-4 h-4 transition-transform" x-bind:class="terbuka && 'rotate-90'" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                </svg>
                            </button>
                        </td>
                    <td class="px-4 py-3 whitespace-nowrap">
                        <div class="font-mono">{{ $entri['waktuPemeriksaan'] ?? '-' }}</div>
                        <div class="text-sm text-muted dark:text-gray-400">{{ $entri['pemeriksa'] ?? '-' }}</div>
                        @if (($entri['jenisObservasi'] ?? '') === \App\Support\Options\ObservasiIntensifOptions::INTENSIF)
                            <x-badge variant="info">Intensif</x-badge>
                        @endif
                    </td>
                    <td class="px-4 py-3">
                        <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                            @foreach ($tandaVital as [$label, $nilai, $satuan, $kunciSkor])
                                <span class="whitespace-nowrap">{{ $label }} <b>{{ $nilai }}</b>
                                    @if ($satuan !== '')
                                        <span class="text-xs text-muted dark:text-gray-400">{{ $satuan }}</span>
                                    @endif
                                    @foreach ($kunciSkor as $kunci)
                                        @if (array_key_exists($kunci, $skorPer))
                                            <span class="inline-block px-1 text-xs font-semibold rounded {{ \App\Support\Ews\EwsSkor::skorKelas($skorPer[$kunci]['skor'] ?? null) }}"
                                                title="skor EWS {{ $skorPer[$kunci]['desc'] ?? '' }}">{{ $skorPer[$kunci]['skor'] ?? '?' }}</span>
                                        @endif
                                    @endforeach
                                </span>
                            @endforeach
                        </div>
                    </td>
                    <td class="px-4 py-3 whitespace-nowrap">
                        @if ($ews)
                            <span class="inline-flex items-center justify-center min-w-8 h-7 px-2 rounded font-bold {{ \App\Support\Ews\EwsSkor::warnaKelas($ews['warna'] ?? null) }}">{{ $ews['total'] }}</span>
                            <span class="text-sm text-muted dark:text-gray-400">{{ $ews['kategori'] ?? '-' }}{{ ($ews['varian'] ?? '') !== 'DEWASA' ? ' · ' . ($ews['varian'] ?? '') : '' }}</span>
                            @if (!empty($ews['pantauUlang']))
                                <div class="text-sm text-muted dark:text-gray-400">ulang <span class="font-mono">{{ $ews['pantauUlang'] }}</span> ({{ $ews['frekuensi'] ?? '' }})</div>
                            @endif
                            @if (empty($ews['lengkap']))
                                <div class="text-sm text-warning-deep" title="{{ implode(', ', $ews['kurang'] ?? []) }}">belum lengkap</div>
                            @endif
                        @else
                            -
                        @endif
                    </td>
                    <td class="px-4 py-3 whitespace-nowrap">
                        <div>{{ $isi('cairan') }}</div>
                        <div class="text-sm text-muted dark:text-gray-400">{{ $isi('tetesan') }}{{ is_numeric($entri['tetesan'] ?? null) ? ' gtt/mnt' : '' }}</div>
                    </td>
                    @if ($hapus)
                        <td class="px-4 py-3 text-right whitespace-nowrap" x-on:click.stop>
                            <x-hapus-button wire:click.prevent="{{ $hapus }}('{{ $entri['waktuPemeriksaan'] ?? '' }}')" confirm="Hapus data observasi ini?" />
                        </td>
                    @endif
                </tr>
                    <tr x-show="terbuka" x-cloak class="bg-surface-soft dark:bg-gray-800/40">
                        <td></td>
                        <td colspan="{{ $jumlahKolom - 1 }}" class="px-4 py-3">
                            <dl class="grid gap-x-6 gap-y-2 md:grid-cols-2">
                                @foreach ($intensif as $judul => $nilai)
                                    <div>
                                        <dt class="text-xs font-semibold text-muted dark:text-gray-400">{{ $judul }}</dt>
                                        <dd class="text-ink dark:text-gray-100">{{ $nilai }}</dd>
                                    </div>
                                @endforeach
                                <div class="md:col-span-2">
                                    <dt class="text-xs font-semibold text-muted dark:text-gray-400">Skor EWS per parameter</dt>
                                    <dd class="text-ink dark:text-gray-100">
                                        {{ $skorPer === [] ? 'Tidak ada skor EWS pada entri ini.' : collect($skorPer)->filter(fn($skor) => isset($skor['skor']))->map(fn($skor) => ($skor['desc'] ?? '-') . ': ' . $skor['skor'])->implode(' · ') }}
                                    </dd>
                                </div>
                            </dl>
                        </td>
                    </tr>
            </tbody>
        @empty
            <tbody>
                <tr>
                    <td colspan="{{ $jumlahKolom }}" class="px-4 py-8 text-center text-muted dark:text-gray-400">Belum ada data observasi lanjutan</td>
                </tr>
            </tbody>
        @endforelse
    </table>
</div>
