{{-- Tab Racikan: panduan langkah demi langkah + sub-tab per racikan (R1, R2, … dan + untuk racikan baru).
     Tabel di bawahnya hanya menampilkan bahan racikan yang tabnya aktif.
     Panel biru standar (panduan); terbuka sendiri selama belum ada racikan. Butuh $daftarNoRacikan, $racikanAktifBaru dari induk. --}}
<div x-data="{ open: {{ empty($formApotek['obatRacikan']) ? 'true' : 'false' }} }"
    class="overflow-hidden border rounded-2xl bg-blue-50 border-blue-200 dark:bg-blue-900/20 dark:border-blue-700">
    <button type="button" @click="open = !open"
        class="flex items-center justify-between w-full px-4 py-3 text-base font-semibold text-blue-900 transition-colors hover:bg-blue-100 dark:text-blue-200 dark:hover:bg-blue-900/30">
        <span class="flex items-center gap-2">
            <svg class="w-5 h-5 text-blue-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
            </svg>
            Cara Mengisi Racikan
        </span>
        <svg class="w-4 h-4 text-blue-600 transition-transform" :class="open ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
        </svg>
    </button>
    <div x-show="open" x-collapse class="px-4 pb-4 text-base text-blue-900 dark:text-blue-200">
        <ol class="ml-6 space-y-1 list-decimal">
            <li>Pilih tab racikan di bawah — mulai dari <strong>R1</strong>. Tabel hanya menampilkan bahan racikan itu.</li>
            <li>Cari &amp; pilih <strong>obat DPHO</strong> bahan pertama.</li>
            <li>Racikan baru: isi <strong>Permintaan</strong> (jumlah bungkus) → Jml bahan → Signa → Catatan → <strong>Enter</strong>.</li>
            <li>Bahan berikutnya di racikan yang sama: cari obat lagi → Jml → Signa → Catatan → <strong>Enter</strong> (Permintaan tidak ditanya lagi).</li>
            <li>Racikan kedua: klik tab <strong>+</strong> (jadi R2), lalu ulangi langkah 2–4. Klik tab R1 / R2 untuk berpindah.</li>
            <li><strong>JHO dihitung otomatis</strong> = Permintaan ÷ (Signa1 × Signa2), sama untuk semua bahan satu racikan. Ubah Permintaan di atas tabel racikan bila perlu.</li>
            <li>Klik <strong>Kirim</strong> — tiap bahan dikirim ke BPJS dengan No. Racikan yang sama.</li>
        </ol>
    </div>
</div>

{{-- Sub-tab racikan: R1 · n bahan | R2 · n bahan | R3 (baru) | + --}}
<x-tabs variant="pill" class="flex-wrap">
    @foreach ($daftarNoRacikan as $noRacikanPilihan)
        <x-tab :active="$noRacikanPilihan === $formEntriObat['noRacikan']" wire:click="pilihRacikanAktif('{{ $noRacikanPilihan }}')">
            {{ $noRacikanPilihan }}
            <span class="ml-1 text-xs font-normal opacity-80">· {{ count(array_filter($formApotek['obatRacikan'], fn($bahan) => $bahan['noRacikan'] === $noRacikanPilihan)) }} bahan</span>
        </x-tab>
    @endforeach
    @if ($racikanAktifBaru)
        <x-tab :active="true">{{ $formEntriObat['noRacikan'] }} (baru)</x-tab>
    @elseif (!$isFormLocked)
        <x-tab wire:click="siapkanRacikanBaru" title="Racikan baru">
            <x-ikon nama="tambah" ukuran="w-4 h-4" />
        </x-tab>
    @endif
</x-tabs>
