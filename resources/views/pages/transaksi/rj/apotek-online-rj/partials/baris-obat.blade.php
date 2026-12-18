{{-- Satu baris obat (non racikan & racikan). Butuh $obat, $indeksObat, $nodeAktif, $kolomObat dari tabel pemanggil. Baris terkirim dikunci; hapusnya lewat BPJS.
     Kolom digabung supaya nama obat lega: Obat (+kode DPHO +status) | Jml · Signa · JHO | Catatan | Aksi. --}}
@php $barisTerkunci = $isFormLocked || $obat['terkirim']; @endphp
<tr class="border-b border-hairline dark:border-gray-700 hover:bg-surface-soft dark:hover:bg-gray-800/40">
    <td class="px-4 py-3">
        <div class="text-base font-semibold text-ink dark:text-gray-100">{{ $obat['nama'] }}</div>
        <div class="flex flex-wrap items-center mt-1 gap-x-2 gap-y-1">
            @if ($obat['kodeDpho'] !== '')
                <span class="font-mono text-sm text-muted">{{ $obat['kodeDpho'] }}</span>
            @else
                <x-badge variant="danger">Belum ada kode DPHO</x-badge>
            @endif
            @if ($obat['terkirim'])
                <x-badge variant="success">Terkirim</x-badge>
            @else
                <x-badge variant="warning">Belum terkirim</x-badge>
            @endif
        </div>
    </td>
    <td class="px-4 py-3">
        {{-- Jml · Signa1 dd Signa2 · JHO hari --}}
        <div class="flex items-center justify-center gap-1 whitespace-nowrap">
            <div class="w-14 shrink-0" title="Jumlah"><x-text-input class="text-center" :disabled="$barisTerkunci" wire:model="formApotek.{{ $nodeAktif }}.{{ $indeksObat }}.jml" /></div>
            <span class="px-1 text-muted">·</span>
            <div class="w-14 shrink-0" title="Signa 1"><x-text-input class="text-center" :disabled="$barisTerkunci" wire:model="formApotek.{{ $nodeAktif }}.{{ $indeksObat }}.signa1" /></div>
            <span class="text-sm text-muted shrink-0">dd</span>
            <div class="w-14 shrink-0" title="Signa 2"><x-text-input class="text-center" :disabled="$barisTerkunci" wire:model="formApotek.{{ $nodeAktif }}.{{ $indeksObat }}.signa2" /></div>
            <span class="px-1 text-muted">·</span>
            <div class="w-14 shrink-0" title="{{ $obat['jenis'] === 'racikan' ? 'JHO racikan otomatis = Permintaan ÷ (Signa1 × Signa2)' : 'JHO — jumlah hari obat' }}"><x-text-input class="text-center" :disabled="$barisTerkunci || $obat['jenis'] === 'racikan'" wire:model="formApotek.{{ $nodeAktif }}.{{ $indeksObat }}.jho" /></div>
            <span class="text-sm text-muted shrink-0">hr</span>
        </div>
    </td>
    <td class="px-4 py-3">
        <x-text-input :disabled="$barisTerkunci" wire:model="formApotek.{{ $nodeAktif }}.{{ $indeksObat }}.catatan" />
    </td>
    @if (!$isFormLocked)
        <td class="px-4 py-3 text-center">
            @if ($obat['terkirim'])
                <x-confirm-button variant="danger-soft" action="hapusObatDiBpjs('{{ $nodeAktif }}', {{ $indeksObat }})"
                    title="Hapus obat di BPJS" message="Hapus {{ $obat['nama'] }} dari SJP {{ $formApotek['noSjp'] }} di BPJS?"
                    confirmText="Ya, hapus" cancelText="Batal">
                    <x-ikon nama="hapus" /> BPJS
                </x-confirm-button>
            @else
                {{-- Dialog modal (x-confirm-button lewat prop action), bukan dialog bawaan browser --}}
                <x-hapus-button action="hapusObatBelumTerkirim('{{ $nodeAktif }}', {{ $indeksObat }})" title="Hapus Obat"
                    message="Hapus {{ $obat['nama'] }} dari daftar? Obat ini belum terkirim ke BPJS." />
            @endif
        </td>
    @endif
</tr>
