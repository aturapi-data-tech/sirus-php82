@props([
    // Nama event window yang membuka dialog. Detail event: { no, pesan }.
    'event',
    // Method Livewire host yang dijalankan sesudah "Ya, batalkan" — dipanggil dengan nomor kunjungan.
    'method',
    'title' => 'Batal Kunjungan (Task 99)',
    'confirmText' => 'Ya, batalkan',
])

{{--
    Dialog konfirmasi Batal Task 99 — dipasang SEKALI di host task-id-99 (RJ/UGD/RI).
    Tombol pemicunya ada di menu titik-3 tiap baris daftar. x-confirm-button tidak bisa dipakai di sana:
    dialognya ikut tersembunyi begitu menu titik-3 menutup. Tampilan disamakan dengan dialog x-confirm-button
    varian danger.
--}}
<div x-data="{
    show: false,
    noKunjungan: null,
    pesan: '',
    buka(detail) {
        this.noKunjungan = detail.no;
        this.pesan = detail.pesan;
        this.show = true;
        document.body.classList.add('overflow-hidden');
        this.$nextTick(() => this.$refs.tombolSetuju?.focus());
    },
    tutup() {
        this.show = false;
        document.body.classList.remove('overflow-hidden');
    },
    setuju() {
        const noKunjungan = this.noKunjungan;
        this.tutup();
        $wire.{{ $method }}(noKunjungan);
    }
}" x-on:{{ $event }}.window="buka($event.detail)" x-on:keydown.escape.window="if (show) tutup()">
    <div x-cloak x-show="show" class="fixed inset-0 z-[90]" role="dialog" aria-modal="true">
        <div class="fixed inset-0 bg-gray-900/50 dark:bg-gray-900/70" x-on:click="tutup()"
            x-transition:enter="ease-out duration-150" x-transition:enter-start="opacity-0"
            x-transition:enter-end="opacity-100" x-transition:leave="ease-in duration-120"
            x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"></div>

        <div class="fixed inset-0 flex items-center justify-center p-4">
            <div class="w-full max-w-sm overflow-hidden border shadow-2xl bg-canvas border-hairline rounded-2xl dark:bg-gray-900 dark:border-gray-700"
                x-on:click.stop x-transition:enter="ease-out duration-150"
                x-transition:enter-start="opacity-0 translate-y-2 sm:scale-95"
                x-transition:enter-end="opacity-100 translate-y-0 sm:scale-100"
                x-transition:leave="ease-in duration-120"
                x-transition:leave-start="opacity-100 translate-y-0 sm:scale-100"
                x-transition:leave-end="opacity-0 translate-y-2 sm:scale-95">
                <div class="flex items-center gap-3 px-5 py-2.5 border-b bg-surface-soft border-hairline dark:bg-gray-800 dark:border-gray-700">
                    <div class="flex items-center justify-center w-7 h-7 rounded-lg shrink-0 bg-red-50 text-red-600 dark:bg-red-900/20 dark:text-red-400">
                        <x-ikon nama="hapus" />
                    </div>
                    <h3 class="flex-1 min-w-0 text-sm font-semibold truncate text-ink dark:text-gray-100">{{ $title }}</h3>
                    <x-icon-button color="gray" type="button" x-on:click="tutup()" class="ml-auto shrink-0">
                        <span class="sr-only">Tutup</span>
                        <svg class="w-4 h-4" viewBox="0 0 20 20" fill="currentColor">
                            <path fill-rule="evenodd" d="M4.293 4.293a1 1 0 011.414 0L10 8.586l4.293-4.293a1 1 0 111.414 1.414L11.414 10l4.293 4.293a1 1 0 01-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 01-1.414-1.414L8.586 10 4.293 5.707a1 1 0 010-1.414z" clip-rule="evenodd" />
                        </svg>
                    </x-icon-button>
                </div>

                <div class="px-5 py-4 bg-canvas dark:bg-gray-900">
                    <p class="text-sm leading-relaxed text-ink dark:text-gray-200" x-text="pesan"></p>
                </div>

                <div class="flex items-center justify-end gap-2 px-5 py-3 border-t bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
                    <x-secondary-button type="button" x-on:click="tutup()">
                        <x-ikon nama="batal" />
                        Batal
                    </x-secondary-button>
                    <x-danger-button type="button" x-ref="tombolSetuju" x-on:click="setuju()">
                        <x-ikon nama="batalkan" />
                        {{ $confirmText }}
                    </x-danger-button>
                </div>
            </div>
        </div>
    </div>
</div>
