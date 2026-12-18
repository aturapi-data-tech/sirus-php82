{{-- Tabel obat RACIKAN modal Apotek Online RJ — hanya bahan racikan yang sub-tabnya aktif ($formEntriObat['noRacikan']).
     Indeks asli obatRacikan dipertahankan (wire:model & hapus memakai indeks itu). Butuh $kolomObat, $sudahAdaSjp, $racikanAktifBaru dari induk. --}}
@php
    $noRacikanAktif = $formEntriObat['noRacikan'];
    $bahanRacikanAktif = array_filter($formApotek['obatRacikan'] ?? [], fn($bahan) => $bahan['noRacikan'] === $noRacikanAktif);
@endphp
<x-modul-dokumen.tabel-daftar :kolom="$kolomObat">
    @if (!$racikanAktifBaru)
        {{-- Kepala racikan: PERMINTAAN milik racikan (bukan per bahan); JHO bahan dihitung darinya --}}
        <tbody>
            <tr class="border-b bg-surface-soft border-hairline dark:bg-gray-800/60 dark:border-gray-700">
                <td colspan="{{ count($kolomObat) }}" class="px-4 py-2">
                    <div class="flex flex-wrap items-center gap-3 text-sm">
                        <span class="font-semibold text-ink dark:text-gray-100">Racikan {{ $noRacikanAktif }}</span>
                        <span class="text-muted">Permintaan (bungkus)</span>
                        <div class="w-20">
                            <x-text-input class="text-center" :disabled="$isFormLocked || $sudahAdaSjp"
                                wire:model.blur="formApotek.permintaanRacikan.{{ $noRacikanAktif }}" />
                        </div>
                        <span class="text-muted">JHO otomatis = bungkus ÷ dosis sehari</span>
                    </div>
                </td>
            </tr>
        </tbody>
    @endif
    @forelse ($bahanRacikanAktif as $indeksObat => $obat)
        <tbody wire:key="apotek-obat-obatRacikan-{{ $indeksObat }}">
            @include('pages::transaksi.rj.apotek-online-rj.partials.baris-obat', ['nodeAktif' => 'obatRacikan'])
        </tbody>
    @empty
        <x-modul-dokumen.baris-kosong :kolom="count($kolomObat)"
            :pesan="'Racikan ' . $noRacikanAktif . ' belum punya bahan. Cari obat DPHO di atas, isi Permintaan (bungkus), lalu Jml dan Signa.'" />
    @endforelse
</x-modul-dokumen.tabel-daftar>
