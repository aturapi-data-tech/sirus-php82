{{--
    Tabel PEMETAAN DUA ARAH master kamar SIRUS ⇄ sistem luar (App\Support\PemetaanKamar).
    Dipakai tab Aplicares, SIRS, SATUSEHAT di modal Kelola Kamar.

    Variabel:
      $peta      — hasil PemetaanKamar::susun(): ['baris' => [...], 'rekap' => [status => jumlah]]
      $namaSana  — nama sistem luar untuk label, mis. 'Aplicares'
      $labelKode — judul kolom kode di sana, mis. 'Kode Ruang · Kelas'
      $labelJumlah — judul kolom jumlah bed di sana (null = kolom disembunyikan)

    Saring status lewat Alpine (data kecil, tak perlu round-trip). Partial tak mewarisi `use`
    → kelas ditulis FQCN.
--}}
@php
    $daftarStatus = \App\Support\PemetaanKamar::STATUS;
    $perluTindakan = array_sum($peta['rekap']) - ($peta['rekap']['cocok'] ?? 0);
@endphp

<div x-data="{ saring: '' }" class="flex flex-col">
    {{-- Ringkasan + saringan per status --}}
    <div class="flex flex-wrap items-center gap-2 px-5 py-2.5 border-b border-hairline-soft dark:border-gray-800 bg-surface-soft/50 dark:bg-gray-800/30">
        <button type="button" @click="saring = ''"
            :class="saring === '' ? 'ring-2 ring-brand dark:ring-brand-lime' : ''"
            class="inline-flex items-center gap-1.5 px-2.5 py-1 text-xs font-semibold rounded-lg bg-canvas dark:bg-gray-800 border border-hairline dark:border-gray-700 text-body dark:text-gray-200">
            Semua <span class="font-mono">{{ array_sum($peta['rekap']) }}</span>
        </button>
        @foreach ($daftarStatus as $kodeStatus => $isiStatus)
            @php [$label, $varian] = $isiStatus; @endphp
            @if (($peta['rekap'][$kodeStatus] ?? 0) > 0)
                <button type="button" @click="saring = '{{ $kodeStatus }}'"
                    :class="saring === '{{ $kodeStatus }}' ? 'ring-2 ring-brand dark:ring-brand-lime' : ''"
                    class="rounded">
                    <x-badge :variant="$varian">
                        {{ str_replace('di sana', 'di ' . $namaSana, $label) }}
                        <span class="ml-1 font-mono">{{ $peta['rekap'][$kodeStatus] }}</span>
                    </x-badge>
                </button>
            @endif
        @endforeach
        <span class="ml-auto text-xs text-muted dark:text-gray-400">
            @if ($perluTindakan > 0)
                <span class="font-semibold text-amber-700 dark:text-amber-400">{{ $perluTindakan }} perlu ditindaklanjuti</span>
            @else
                <span class="font-semibold text-emerald-700 dark:text-emerald-400">Semua selaras</span>
            @endif
        </span>
    </div>

    <table class="min-w-full text-sm">
        <thead class="sticky top-0 z-10 bg-surface-card dark:bg-gray-800 text-xs uppercase text-muted dark:text-gray-400">
            <tr>
                <th class="px-4 py-2.5 text-left font-semibold">Status</th>
                <th class="px-4 py-2.5 text-left font-semibold">Kamar SIRUS</th>
                <th class="px-4 py-2.5 text-center font-semibold">Aktif SIRUS</th>
                <th class="px-4 py-2.5 text-center font-semibold" title="Masuk rawat 90 hari terakhir (tanpa Batal)">Dipakai 90 hr</th>
                <th class="px-4 py-2.5 text-center font-semibold">Bed SIRUS</th>
                <th class="px-4 py-2.5 text-left font-semibold">Di {{ $namaSana }}</th>
                <th class="px-4 py-2.5 text-left font-semibold">{{ $labelKode }}</th>
                @if ($labelJumlah)
                    <th class="px-4 py-2.5 text-center font-semibold">{{ $labelJumlah }}</th>
                @endif
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-100 dark:divide-gray-700 text-body dark:text-gray-200">
            @forelse ($peta['baris'] as $b)
                @php [$labelStatus, $varianStatus] = $daftarStatus[$b['status']]; @endphp
                <tr wire:key="peta-{{ $namaSana }}-{{ $loop->index }}" x-show="saring === '' || saring === '{{ $b['status'] }}'"
                    class="hover:bg-surface-soft dark:hover:bg-gray-800/50">
                    <td class="px-4 py-2.5">
                        <x-badge :variant="$varianStatus">{{ str_replace('di sana', 'di ' . $namaSana, $labelStatus) }}</x-badge>
                        @if ($b['catatan'] !== '')
                            <div class="mt-1 text-xs text-muted dark:text-gray-400">{{ $b['catatan'] }}</div>
                        @endif
                    </td>
                    <td class="px-4 py-2.5">
                        @if ($b['roomId'] !== '')
                            <div class="font-medium">{{ $b['kamar'] }}</div>
                            <div class="text-xs text-muted dark:text-gray-400"><span class="font-mono">{{ $b['roomId'] }}</span> · {{ $b['bangsal'] }}</div>
                        @else
                            <span class="text-xs italic text-muted dark:text-gray-400">tidak ada di master kamar</span>
                        @endif
                    </td>
                    <td class="px-4 py-2.5 text-center">
                        @if ($b['aktifKita'] === null)
                            <span class="text-muted-soft">—</span>
                        @elseif ($b['aktifKita'])
                            <x-badge variant="success">Aktif</x-badge>
                        @else
                            <x-badge variant="gray">Nonaktif</x-badge>
                        @endif
                    </td>
                    <td class="px-4 py-2.5 text-center font-mono {{ ($b['dipakai'] ?? 0) > 0 && !$b['aktifKita'] ? 'font-semibold text-red-700 dark:text-red-400' : '' }}">
                        {{ $b['dipakai'] ?? '—' }}
                    </td>
                    <td class="px-4 py-2.5 text-center font-mono">{{ $b['bedKita'] ?? '—' }}</td>
                    <td class="px-4 py-2.5">
                        @if ($b['aktifSana'] === null)
                            <span class="text-xs italic text-muted dark:text-gray-400">tidak ada</span>
                        @else
                            <div class="font-medium">{{ $b['namaSana'] ?: '-' }}</div>
                            @unless ($b['aktifSana'])
                                <x-badge variant="gray">Nonaktif di {{ $namaSana }}</x-badge>
                            @endunless
                        @endif
                    </td>
                    <td class="px-4 py-2.5 font-mono text-xs text-muted dark:text-gray-400 break-all">{{ $b['kodeSana'] ?: '—' }}</td>
                    @if ($labelJumlah)
                        @php $selisih = $b['jumlahSana'] !== null && $b['bedKitaGrup'] !== null && $b['jumlahSana'] !== $b['bedKitaGrup']; @endphp
                        <td class="px-4 py-2.5 text-center font-mono {{ $selisih ? 'font-semibold text-amber-700 dark:text-amber-400' : '' }}"
                            @if ($selisih) title="Beda dengan total bed SIRUS untuk kode ini ({{ $b['bedKitaGrup'] }})" @endif>
                            {{ $b['jumlahSana'] ?? '—' }}
                        </td>
                    @endif
                </tr>
            @empty
                <tr>
                    <td colspan="8" class="px-5 py-8 text-sm text-center text-muted dark:text-gray-400">Tidak ada kamar untuk dipetakan.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
