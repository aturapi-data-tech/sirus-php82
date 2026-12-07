{{--
    Tabel PEMETAAN DUA ARAH master kamar SIRUS ⇄ sistem luar (App\Support\Kamar\PemetaanKamar).
    Dipakai tab Aplicares, SIRS, SATUSEHAT di halaman Master Kamar.

    Variabel:
      $peta      — hasil PemetaanKamar::susun(): ['baris' => [...], 'rekap' => [status => jumlah]]
      $namaSana  — nama sistem luar untuk label, mis. 'Aplicares'
      $labelKode — judul kolom kode di sana, mis. 'Kode Ruang · Kelas'
      $labelJumlah — judul kolom jumlah bed di sana (null = kolom disembunyikan)
      $sumber    — 'aplicares' | 'sirs' | 'satusehat' — menentukan tombol Aksi:
                   Aplicares/SIRS: Hapus di sana (metode lama hapusKamarDariAplicares / hapusTempatTidurDariSirs);
                   SATUSEHAT: Nonaktifkan / Aktifkan Location (tak bisa dihapus) + Samakan nama bila nama
                   Location beda dengan nama kamar SIRUS;
                   status "putus" (SIRS/SATUSEHAT): Kosongkan kode di master kamar.

    Saring status lewat Alpine (data kecil, tak perlu round-trip). Partial tak mewarisi `use`
    → kelas ditulis FQCN.
--}}
@php
    $bolehUbah = auth()->user()?->can('master.kamar.ubah') ?? false;
    $kutip = fn ($nilai) => "'" . addslashes((string) $nilai) . "'";
    $daftarStatus = \App\Support\Kamar\PemetaanKamar::STATUS;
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
                @if ($bolehUbah)
                    <th class="px-4 py-2.5 text-center font-semibold">Aksi</th>
                @endif
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-100 dark:divide-gray-700 text-body dark:text-gray-200">
            @forelse ($peta['baris'] as $row)
                @php [$labelStatus, $varianStatus] = $daftarStatus[$row['status']]; @endphp
                <tr wire:key="peta-{{ $namaSana }}-{{ $loop->index }}" x-show="saring === '' || saring === '{{ $row['status'] }}'"
                    class="hover:bg-surface-soft dark:hover:bg-gray-800/50">
                    <td class="px-4 py-2.5">
                        <x-badge :variant="$varianStatus">{{ str_replace('di sana', 'di ' . $namaSana, $labelStatus) }}</x-badge>
                        @if ($row['catatan'] !== '')
                            <div class="mt-1 text-xs text-muted dark:text-gray-400">{{ $row['catatan'] }}</div>
                        @endif
                    </td>
                    <td class="px-4 py-2.5">
                        @if ($row['roomId'] !== '')
                            <div class="font-medium">{{ $row['kamar'] }}</div>
                            <div class="text-xs text-muted dark:text-gray-400"><span class="font-mono">{{ $row['roomId'] }}</span> · {{ $row['bangsal'] }}</div>
                        @else
                            <span class="text-xs italic text-muted dark:text-gray-400">tidak ada di master kamar</span>
                        @endif
                    </td>
                    <td class="px-4 py-2.5 text-center">
                        @if ($row['aktifKita'] === null)
                            <span class="text-muted-soft">—</span>
                        @elseif ($row['aktifKita'])
                            <x-badge variant="success">Aktif</x-badge>
                        @else
                            <x-badge variant="gray">Nonaktif</x-badge>
                        @endif
                    </td>
                    <td class="px-4 py-2.5 text-center font-mono {{ ($row['dipakai'] ?? 0) > 0 && !$row['aktifKita'] ? 'font-semibold text-red-700 dark:text-red-400' : '' }}">
                        {{ $row['dipakai'] ?? '—' }}
                    </td>
                    <td class="px-4 py-2.5 text-center font-mono">{{ $row['bedKita'] ?? '—' }}</td>
                    <td class="px-4 py-2.5">
                        @if ($row['aktifSana'] === null)
                            <span class="text-xs italic text-muted dark:text-gray-400">tidak ada</span>
                        @else
                            <div class="font-medium">{{ $row['namaSana'] ?: '-' }}</div>
                            @unless ($row['aktifSana'])
                                <x-badge variant="gray">Nonaktif di {{ $namaSana }}</x-badge>
                            @endunless
                        @endif
                    </td>
                    <td class="px-4 py-2.5 font-mono text-xs text-muted dark:text-gray-400 break-all">{{ $row['kodeSana'] ?: '—' }}</td>
                    @if ($labelJumlah)
                        @php $selisih = $row['jumlahSana'] !== null && $row['bedKitaGrup'] !== null && $row['jumlahSana'] !== $row['bedKitaGrup']; @endphp
                        <td class="px-4 py-2.5 text-center font-mono {{ $selisih ? 'font-semibold text-amber-700 dark:text-amber-400' : '' }}"
                            @if ($selisih) title="Beda dengan total bed SIRUS untuk kode ini ({{ $row['bedKitaGrup'] }})" @endif>
                            {{ $row['jumlahSana'] ?? '—' }}
                        </td>
                    @endif
                    @if ($bolehUbah)
                        <td class="px-4 py-2.5 text-center whitespace-nowrap">
                            @if ($row['aktifSana'] !== null && $sumber === 'aplicares')
                                <x-confirm-button variant="danger-soft"
                                    :action="'hapusKamarDariAplicares(' . $kutip($row['ekstra']['kodekelas'] ?? '') . ', ' . $kutip($row['kunciSana']) . ')'"
                                    title="Hapus dari Aplicares"
                                    :message="'Hapus ruangan ' . $row['kunciSana'] . ' dari Aplicares BPJS? Bisa didaftarkan ulang lewat Sinkronkan dari Master Kamar.'"
                                    confirmText="Ya, hapus" cancelText="Batal" class="text-xs">
                                    <x-ikon nama="hapus" ukuran="w-3 h-3" /> Hapus
                                </x-confirm-button>
                            @elseif ($row['aktifSana'] !== null && $sumber === 'sirs')
                                <x-confirm-button variant="danger-soft"
                                    :action="'hapusTempatTidurDariSirs(' . $kutip($row['kunciSana']) . ')'"
                                    title="Hapus dari SIRS"
                                    :message="'Hapus TT ' . $row['kunciSana'] . ' dari SIRS Kemenkes? Kode ini juga dikosongkan di SEMUA kamar SIRUS yang memakainya, lalu bisa didaftarkan ulang lewat Sinkronkan dari Master Kamar.'"
                                    confirmText="Ya, hapus" cancelText="Batal" class="text-xs">
                                    <x-ikon nama="hapus" ukuran="w-3 h-3" /> Hapus
                                </x-confirm-button>
                            @elseif ($row['aktifSana'] !== null && $sumber === 'satusehat')
                                @php $statusBaru = $row['aktifSana'] ? 'inactive' : 'active'; @endphp
                                <x-confirm-button :variant="$row['aktifSana'] ? 'danger-soft' : 'secondary'"
                                    :action="'ubahStatusLocationSatuSehat(' . $kutip($row['kunciSana']) . ', ' . $kutip($statusBaru) . ')'"
                                    :title="$row['aktifSana'] ? 'Nonaktifkan Location' : 'Aktifkan Location'"
                                    :message="($row['aktifSana'] ? 'Nonaktifkan' : 'Aktifkan lagi') . ' Location ' . $row['kunciSana'] . ' di SATUSEHAT? Location tidak bisa dihapus — hanya status aktif/nonaktif.'"
                                    confirmText="Ya" cancelText="Batal" class="text-xs">
                                    {{ $row['aktifSana'] ? 'Nonaktifkan' : 'Aktifkan' }}
                                </x-confirm-button>
                                @if ($row['roomId'] !== '' && trim($row['namaSana']) !== trim($row['kamar']))
                                    <x-confirm-button variant="secondary"
                                        :action="'samakanNamaLocation(' . $kutip($row['kunciSana']) . ', ' . $kutip($row['roomId']) . ')'"
                                        title="Samakan Nama Location"
                                        :message="'Ganti nama Location di SATUSEHAT dari “' . ($row['namaSana'] ?: '-') . '” menjadi “' . $row['kamar'] . '” (nama kamar di SIRUS)? UUID tetap, kunjungan lama tidak terpengaruh.'"
                                        confirmText="Ya, samakan" cancelText="Batal" class="text-xs">
                                        Samakan nama
                                    </x-confirm-button>
                                @endif
                            @elseif ($row['status'] === 'putus')
                                <x-confirm-button variant="secondary"
                                    :action="'kosongkanKodeKamar(' . $kutip($row['roomId']) . ')'"
                                    title="Kosongkan Kode"
                                    :message="'Kosongkan kode ' . $row['kunciLokal'] . ' di master kamar ' . $row['roomId'] . '? Kode ini sudah tidak ada di ' . $namaSana . '; setelah dikosongkan kamar bisa didaftarkan ulang.'"
                                    confirmText="Ya, kosongkan" cancelText="Batal" class="text-xs">
                                    Kosongkan kode
                                </x-confirm-button>
                            @endif
                        </td>
                    @endif
                </tr>
            @empty
                <tr>
                    <td colspan="9" class="px-5 py-8 text-sm text-center text-muted dark:text-gray-400">Tidak ada kamar untuk dipetakan.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
