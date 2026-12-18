{{-- Tab Racikan: SATU baris toolbar — sub-tab racikan (R1 · n bahan | R2 | R3 (baru) | +) · Permintaan (bungkus)
     racikan aktif · kotak cari DPHO (mengisi sisa lebar; turun ke baris kedua bila layar sempit). Tabel di bawahnya
     hanya menampilkan bahan racikan yang tabnya aktif. Cara mengisi: tutorial Bagian 28 §8 (/bantuan/tutorial).
     Permintaan: racikan lama → formApotek.permintaanRacikan.Rn (JHO dihitung ulang); racikan baru → formEntriObat.permintaan.
     Butuh $daftarNoRacikan, $racikanAktifBaru, $sudahAdaSjp dari induk. --}}
@php
    $noRacikanAktif = $formEntriObat['noRacikan'];
@endphp
<div class="flex flex-wrap items-center gap-3">
    <x-tabs variant="pill" class="flex-wrap">
        @foreach ($daftarNoRacikan as $noRacikanPilihan)
            <x-tab :active="$noRacikanPilihan === $noRacikanAktif" wire:click="pilihRacikanAktif('{{ $noRacikanPilihan }}')">
                {{ $noRacikanPilihan }}
                <span class="ml-1 text-xs font-normal opacity-80">· {{ count(array_filter($formApotek['obatRacikan'], fn($bahan) => $bahan['noRacikan'] === $noRacikanPilihan)) }} bahan</span>
            </x-tab>
        @endforeach
        @if ($racikanAktifBaru)
            <x-tab :active="true">{{ $noRacikanAktif }} (baru)</x-tab>
        @elseif (!$isFormLocked)
            <x-tab wire:click="siapkanRacikanBaru" title="Racikan baru">
                <x-ikon nama="tambah" ukuran="w-4 h-4" />
            </x-tab>
        @endif
    </x-tabs>

    <div class="flex items-center gap-2 shrink-0" title="Jumlah bungkus racikan {{ $noRacikanAktif }}. JHO otomatis = bungkus ÷ (Signa1 × Signa2)">
        <x-input-label value="Permintaan" :required="$racikanAktifBaru" />
        <div class="w-20">
            @if ($racikanAktifBaru)
                <x-text-input class="text-center" :disabled="$isFormLocked" wire:model="formEntriObat.permintaan" />
            @else
                <x-text-input class="text-center" :disabled="$isFormLocked || $sudahAdaSjp"
                    wire:model.blur="formApotek.permintaanRacikan.{{ $noRacikanAktif }}" />
            @endif
        </div>
        <span class="text-sm text-muted">bks</span>
    </div>

    @if (!$isFormLocked && $formEntriObat['kodeDpho'] === '')
        <div class="flex-1 min-w-[16rem]">
            <livewire:lov.dpho.lov-dpho target="apotekOnlineEntri" label="Obat DPHO (referensi BPJS)"
                wire:key="{{ $this->renderKey('modal-apotek-online', ['lov-dpho', $tabObat]) }}" />
        </div>
    @endif
</div>
