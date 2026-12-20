<?php

use Livewire\Component;
use Livewire\Attributes\Url;

/*
 * MONITORING PENGIRIMAN SATUSEHAT — bingkai halaman (judul + tab). Isi tiap tab = komponen sendiri:
 *  - capaian  → ⚡capaian-satu-sehat      : skor bulanan + centang resource per kunjungan
 *  - status   → ⚡status-kirim-satu-sehat : hasil kirim per langkah (RSTXN_SATUSEHAT_KIRIMS) — daftar kerja kirim manual
 *  - antrean  → ⚡antrean-satu-sehat      : isi antrean Redis/Horizon (khusus Admin, Gate viewHorizon)
 * Tata letak baku Pelayanan RJ: kolom setinggi layar, toolbar di atas, tabel kartu mengisi sisa tinggi.
 */
new class extends Component {
    #[Url(as: 'tab', history: true)]
    public string $tabAktif = 'capaian';
};
?>

<div>
    <x-page-title title="Monitoring Pengiriman SATUSEHAT"
        subtitle="Capaian kirim harian & bulanan, status kirim per kunjungan, dan antrean otomatis" />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-0 pb-6">

            {{-- TAB — menyatu dengan toolbar komponen di bawahnya --}}
            <div class="px-4 pt-1 bg-surface-soft dark:bg-gray-900">
                <x-tabs variant="underline">
                    <x-tab :active="$tabAktif === 'capaian'" wire:click="$set('tabAktif', 'capaian')">Capaian Kirim</x-tab>
                    <x-tab :active="$tabAktif === 'status'" wire:click="$set('tabAktif', 'status')">Status Kirim</x-tab>
                    @can('viewHorizon')
                        <x-tab :active="$tabAktif === 'antrean'" wire:click="$set('tabAktif', 'antrean')">Antrean (Horizon)</x-tab>
                    @endcan
                </x-tabs>
            </div>

            @if ($tabAktif === 'status')
                <livewire:pages::manajemen.rs.satu-sehat.monitoring-satu-sehat.status-kirim-satu-sehat wire:key="tab-status-kirim" />
            @elseif ($tabAktif === 'antrean' && auth()->user()?->can('viewHorizon'))
                <livewire:pages::manajemen.rs.satu-sehat.monitoring-satu-sehat.antrean-satu-sehat wire:key="tab-antrean" />
            @else
                <livewire:pages::manajemen.rs.satu-sehat.monitoring-satu-sehat.capaian-satu-sehat wire:key="tab-capaian" />
            @endif

        </div>
    </div>
</div>
