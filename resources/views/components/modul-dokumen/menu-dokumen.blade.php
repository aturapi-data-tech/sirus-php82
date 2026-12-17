@props([
    // Kelompok urut tampil: [['nama', 'tab' (opsional), 'dokumen' => [['key', 'label', 'ikon', 'cari' (opsional)], ...]], ...].
    // 'tab' diisi bila formulirnya berada di satu panel bersama (Pelayanan Bedah, VK, Surveilans): key dokumen = subTab-nya.
    'kelompok' => [],
    // Jumlah entri per key dokumen; 0 / tidak ada = belum terisi.
    'jumlah' => [],
])

{{-- Menu kiri Modul Dokumen: kotak pencarian, kelompok "Sudah Terisi" di atas, lalu dokumen yang belum
     terisi per kelompok (kelompok yang semuanya terisi tidak tampil). Hanya satu kelompok terbuka sekaligus;
     "Sudah Terisi" dibuka-tutup sendiri.
     Membaca & mengubah activeTab dan subTab milik pembungkusnya (x-data di modul-dokumen-{jalur}).
     Pencarian membaca data-teks dari elemennya, bukan dari x-data: x-data tidak ikut berubah saat menu
     digambar ulang sesudah simpan. Gulir ke dokumen aktif menunggu animasi buka modal selesai. --}}
@php
    $semuaDokumen = collect($kelompok)->flatMap(fn($satuKelompok) => collect($satuKelompok['dokumen'])->map(fn($dokumen) => [
        'key' => $dokumen['key'],
        'label' => $dokumen['label'],
        'ikon' => $dokumen['ikon'],
        'tab' => $satuKelompok['tab'] ?? $dokumen['key'],
        'subTab' => isset($satuKelompok['tab']) ? $dokumen['key'] : '',
        'kelompok' => $satuKelompok['nama'],
        'teks' => mb_strtolower($dokumen['label'] . ' ' . $satuKelompok['nama'] . ' ' . ($dokumen['cari'] ?? '')),
        'jumlah' => (int) ($jumlah[$dokumen['key']] ?? 0),
    ]));
    [$sudahTerisi, $belumTerisi] = $semuaDokumen->partition(fn($dokumen) => $dokumen['jumlah'] > 0);
    $bagian = collect(['Sudah Terisi' => $sudahTerisi])->merge($belumTerisi->groupBy('kelompok'))->filter->isNotEmpty();
@endphp

<nav aria-label="Daftar dokumen"
    x-data="{
        kataKunci: '',
        terisiTerbuka: true,
        kelompokTerbuka: '',
        mencari() { return this.kataKunci.trim() !== '' },
        cocok(teks) { return this.kataKunci.toLowerCase().trim().split(/\s+/).every(kata => teks.includes(kata)) },
        hasil(wadah) { return [...wadah.querySelectorAll('[data-teks]')].filter(baris => this.cocok(baris.dataset.teks)) },
        aktif() { return this.$root.querySelector(`[data-dokumen='${this.activeTab}/${this.subTab}']`) },
        terbuka(nama) { return this.mencari() || (nama === 'Sudah Terisi' ? this.terisiTerbuka : this.kelompokTerbuka === nama) },
        bukaTutup(nama, bagian) {
            if (nama === 'Sudah Terisi') { this.terisiTerbuka = !this.terisiTerbuka; return; }
            this.kelompokTerbuka = this.kelompokTerbuka === nama ? '' : nama;
            this.$nextTick(() => this.gulirKe(bagian));
        },
        bukaKelompokAktif() {
            const nama = this.aktif()?.closest('[data-bagian]').dataset.bagian;
            if (nama === 'Sudah Terisi') this.terisiTerbuka = true;
            else if (nama) this.kelompokTerbuka = nama;
        },
        gulirKe(elemen) {
            if (!elemen) return;
            const posisi = elemen.getBoundingClientRect(), wadah = this.$refs.daftar.getBoundingClientRect();
            if (posisi.top < wadah.top || posisi.bottom > wadah.bottom) this.$refs.daftar.scrollTop += posisi.top - wadah.top;
        },
        pilih(tab, subTab) {
            this.activeTab = tab;
            this.subTab = subTab;
            if (!this.mencari()) return;
            this.kataKunci = '';
            this.bukaKelompokAktif();
            this.$nextTick(() => this.gulirKe(this.aktif()));
        },
        pilihPertama() {
            if (this.mencari()) this.hasil(this.$root)[0]?.querySelector('button').click();
        },
    }"
    x-init="bukaKelompokAktif()" x-intersect.once="setTimeout(() => gulirKe(aktif()), 400)"
    {{ $attributes->class('flex flex-col max-h-80 border rounded-2xl border-hairline bg-canvas lg:sticky lg:top-3 lg:max-h-[calc(100vh-12rem)] dark:bg-gray-800/60 dark:border-gray-700') }}>

    <div class="p-2 border-b border-hairline dark:border-gray-700">
        <x-text-input type="search" x-model="kataKunci" x-on:keydown.enter.prevent="pilihPertama()"
            x-on:keydown.escape.stop.prevent="kataKunci = ''" placeholder="Cari dokumen..." aria-label="Cari dokumen" />
    </div>

    <div x-ref="daftar" class="flex-1 min-h-0 p-1.5 space-y-1 overflow-y-auto">
        @foreach ($bagian as $namaBagian => $daftarDokumen)
            <div wire:key="menu-dokumen-bagian-{{ $namaBagian }}" data-bagian="{{ $namaBagian }}"
                x-show="!mencari() || hasil($el).length > 0">
                <button type="button" x-on:click="bukaTutup(@js($namaBagian), $el.parentElement)"
                    x-bind:aria-expanded="terbuka(@js($namaBagian))"
                    x-bind:class="@js($daftarDokumen->map(fn($dokumen) => $dokumen['tab'] . '/' . $dokumen['subTab'])->values()).includes(activeTab + '/' + subTab) ? 'text-brand dark:text-brand-lime' : 'text-ink dark:text-gray-200'"
                    class="flex items-center w-full gap-2 px-3 py-2 text-base font-semibold text-left transition-colors rounded-md hover:bg-surface-soft dark:hover:bg-gray-700">
                    <svg class="w-3.5 h-3.5 transition-transform shrink-0" x-bind:class="terbuka(@js($namaBagian)) && 'rotate-90'"
                        fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                    </svg>
                    <span class="flex-1">{{ $namaBagian }}</span>
                    <span x-show="!mencari()" class="font-medium text-muted dark:text-gray-400">{{ $daftarDokumen->count() }}</span>
                </button>

                <div x-show="terbuka(@js($namaBagian))">
                    @foreach ($daftarDokumen as $dokumen)
                        <div wire:key="menu-dokumen-{{ $dokumen['key'] }}" class="py-0.5 border-b border-hairline dark:border-gray-700" data-teks="{{ $dokumen['teks'] }}"
                            data-dokumen="{{ $dokumen['tab'] }}/{{ $dokumen['subTab'] }}" x-show="cocok($el.dataset.teks)">
                            <x-tab variant="pill" active-expr="activeTab === '{{ $dokumen['tab'] }}' && subTab === '{{ $dokumen['subTab'] }}'"
                                x-on:click="pilih('{{ $dokumen['tab'] }}', '{{ $dokumen['subTab'] }}')"
                                class="flex items-center w-full gap-2 text-left min-h-10 !px-3 !text-base !whitespace-normal">
                                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="{{ $dokumen['ikon'] }}" />
                                </svg>
                                <span class="flex-1">{{ $dokumen['label'] }}</span>
                                @if ($dokumen['jumlah'] > 0)
                                    <x-badge variant="success">{{ $dokumen['jumlah'] }}</x-badge>
                                @endif
                            </x-tab>
                        </div>
                    @endforeach
                </div>
            </div>
        @endforeach

        <p x-show="mencari() && hasil($root).length === 0" x-cloak class="px-3 py-4 text-sm text-center text-muted dark:text-gray-400">
            Dokumen tidak ditemukan.
        </p>
    </div>
</nav>
