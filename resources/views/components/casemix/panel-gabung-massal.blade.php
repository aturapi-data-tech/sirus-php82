@props([
    'bulan',            // mm/yyyy — dipakai di judul
    'kunci',            // pembeda wire:key (jenis + periode)
    'status' => null,   // isi status.json, null = belum pernah dijalankan
    'urlUnduh',         // route unduh ZIP
    'judul' => 'Gabung Berkas Massal',
])

{{--
    Panel progres Gabung Berkas Massal (proses latar App\Support\Casemix\GabungMassalLatar).
    Hanya tampil bila sudah pernah dijalankan: progres / Unduh ZIP / gagal. Dipakai tab Casemix
    RJ, UGD, RI, dan Obat Kronis. Komponen Livewire pemakainya wajib punya method Renderless
    statusGabungMassal() dan mengirim event gabung-massal-status sesudah proses dimulai.
--}}
<div wire:key="gabung-massal-{{ $kunci }}"
    x-data="{
        s: @js($status),
        timer: null,
        init() {
            this.timer = setInterval(async () => {
                if (this.s?.status === 'berjalan') { this.s = await $wire.statusGabungMassal(); }
            }, 5000);
        },
        destroy() { clearInterval(this.timer); },
        persen() { return this.s?.total ? Math.floor(this.s.diproses * 100 / this.s.total) : 0; },
        ukuran() { const b = this.s?.ukuran || 0; return b > 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.ceil(b / 1024) + ' KB'; },
    }"
    x-on:gabung-massal-status.window="s = $event.detail.status"
    x-show="s" x-cloak
    {{ $attributes->class('flex flex-wrap items-center gap-3 px-6 py-2 text-sm border-b border-hairline bg-surface-soft dark:border-gray-700 dark:bg-gray-800/40') }}>
    <span class="font-semibold text-body dark:text-gray-200">{{ $judul }} {{ $bulan }}</span>

    <template x-if="s?.status === 'berjalan'">
        <span class="flex items-center gap-2 text-muted dark:text-gray-300">
            <progress class="w-40 h-2 accent-brand" max="100" x-bind:value="persen()"></progress>
            <span x-text="s.diproses + ' / ' + s.total + ' kunjungan — ' + s.pesan"></span>
        </span>
    </template>

    <template x-if="s?.status === 'selesai'">
        <span class="flex flex-wrap items-center gap-3 text-muted dark:text-gray-300">
            <span x-text="'Selesai ' + s.selesai + ' (' + s.oleh + ') — ' + s.total + ' kunjungan: ' + s.adaBerkas + ' ada berkas, ' + s.kosong + ' kosong' + (s.saringan ? ', ' + s.saringan : '')"></span>
            <a href="{{ $urlUnduh }}"
                class="inline-flex items-center gap-1 px-3 py-1 text-xs font-medium text-white rounded-lg bg-brand hover:bg-brand/90 dark:bg-brand-lime dark:text-gray-900">
                <x-ikon nama="unduh" /> <span x-text="'Unduh ZIP (' + ukuran() + ')'"></span>
            </a>
        </span>
    </template>

    <span x-show="s?.status === 'gagal'" class="text-red-600 dark:text-red-400" x-text="s?.pesan"></span>
</div>
