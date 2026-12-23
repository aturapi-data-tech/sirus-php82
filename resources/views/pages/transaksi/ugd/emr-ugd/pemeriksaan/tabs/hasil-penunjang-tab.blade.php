{{-- pages/transaksi/ugd/emr-ugd/pemeriksaan/tabs/hasil-penunjang-tab.blade.php --}}
<div x-data="{ activeTab: 'laboratorium' }">

    {{-- TAB NAV --}}
    <x-scrollable-tabs class="border-b border-hairline dark:border-gray-700 mb-4">
        <div class="flex flex-nowrap gap-2 -mb-px">

            <x-tab variant="underline" active-expr="activeTab === 'laboratorium'"
                x-on:click="activeTab = 'laboratorium'" class="inline-flex items-center gap-2">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19.428 15.428a2 2 0 00-1.022-.547l-2.387-.477a6 6 0 00-3.86.517l-.318.158a6
                         6 0 01-3.86.517L6.05 15.21a2 2 0 00-1.806.547M8 4h8l-1 1v5.172a2 2 0 00.586
                         1.414l5 5c1.26 1.26.367 3.414-1.415 3.414H4.828c-1.78 0-2.674-2.154-1.414-3.414l5-5A2
                         2 0 009 10.172V5L8 4z" />
                </svg>
                Laboratorium
            </x-tab>

            <x-tab variant="underline" active-expr="activeTab === 'radiologi'"
                x-on:click="activeTab = 'radiologi'" class="inline-flex items-center gap-2">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 4v16M17 4v16M3 8h4m10 0h4M3 12h18M3 16h4m10 0h4M4 20h16a1 1 0
                         001-1V5a1 1 0 00-1-1H4a1 1 0 00-1 1v14a1 1 0 001 1z" />
                </svg>
                Radiologi
            </x-tab>

            <x-tab variant="underline" active-expr="activeTab === 'alat'"
                x-on:click="activeTab = 'alat'" class="inline-flex items-center gap-2">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                </svg>
                Pemeriksaan Alat
            </x-tab>

            <x-tab variant="underline" active-expr="activeTab === 'upload'"
                x-on:click="activeTab = 'upload'" class="inline-flex items-center gap-2">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                </svg>
                Upload Penunjang
            </x-tab>

            <x-tab variant="underline" active-expr="activeTab === 'berkas-luar'"
                x-on:click="activeTab = 'berkas-luar'" class="inline-flex items-center gap-2">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12" />
                </svg>
                Berkas Scan Luar
            </x-tab>

        </div>
    </x-scrollable-tabs>

    {{-- TAB CONTENT --}}

    <div x-show="activeTab === 'laboratorium'" x-cloak class="space-y-4">
        <livewire:pages::components.rekam-medis.penunjang.laboratorium-display.laboratorium-display :regNo="$regNoPasien"
            wire:key="emr-ugd.laboratorium-display-{{ $regNoPasien ?: 'new' }}" />

        <livewire:pages::components.rekam-medis.penunjang.lab-luar-display.lab-luar-display
            :regNo="$regNoPasien"
            wire:key="emr-ugd.lab-luar-display-{{ $regNoPasien ?: 'new' }}" />
    </div>

    <div x-show="activeTab === 'radiologi'" x-cloak>
        <livewire:pages::components.rekam-medis.penunjang.radiologi-display.radiologi-display :regNo="$regNoPasien"
            wire:key="emr-ugd.radiologi-display-{{ $regNoPasien ?: 'new' }}" />
    </div>

    {{-- USG / echo / EKG yang dikerjakan & dibaca dokter sendiri (nomor A1001) — riwayat lintas kunjungan RJ/UGD/RI --}}
    <div x-show="activeTab === 'alat'" x-cloak>
        <livewire:pages::components.rekam-medis.penunjang.pemeriksaan-alat-display.pemeriksaan-alat-display
            :regNo="$regNoPasien" wire:key="emr-ugd.pemeriksaan-alat-display-{{ $regNoPasien ?: 'new' }}" />
    </div>

    <div x-show="activeTab === 'upload'" x-cloak>
        <livewire:pages::components.rekam-medis.penunjang.upload-penunjang-display.upload-penunjang-display
            :regNo="$regNoPasien" wire:key="emr-ugd.upload-penunjang-display-{{ $regNoPasien ?: 'new' }}" />
    </div>

    {{-- Berkas Scan Luar (diupload di Modul Dokumen) — riwayat lintas kunjungan RJ/UGD/RI --}}
    <div x-show="activeTab === 'berkas-luar'" x-cloak>
        <livewire:pages::components.rekam-medis.berkas-luar-display.berkas-luar-display
            :regNo="$regNoPasien" wire:key="emr-ugd.berkas-luar-display-{{ $regNoPasien ?: 'new' }}" />
    </div>

</div>
