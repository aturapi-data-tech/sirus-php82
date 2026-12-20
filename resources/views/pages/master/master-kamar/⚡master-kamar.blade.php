<?php
// resources/views/pages/master/master-kamar/⚡master-kamar.blade.php
// Halaman /master/kamar — pembungkus bertab (pola halaman Kasir):
//   bangsal   → bangsal/⚡master-bangsal          Bangsal → Kamar → Detail (tiga lapis)
//   aplicares → kelola-kamar/aplicares/⚡tab-aplicares  BPJS Aplicares
//   sirs      → kelola-kamar/sirs/⚡tab-sirs            SIRS Kemenkes
//   satusehat      → kelola-kamar/satusehat/⚡tab-satusehat jenis=kamar  Location SATUSEHAT kamar (rawat inap)
//   satusehat-poli → kelola-kamar/satusehat/⚡tab-satusehat jenis=poli   Location SATUSEHAT poli (rawat jalan)
//                    (satu komponen dipasang dua kali; poli ditaruh di sini supaya semua pemetaan Location satu halaman)
// Tiap tab dipasang hanya saat aktif, jadi query/API tab lain tidak ikut jalan.
// Tab tersimpan di URL (?tab=) supaya refresh tetap di tab yang sama; tautan lama
// /master/kamar?location=belum (Mapping SATUSEHAT) tetap membuka tab Bangsal.

use Livewire\Component;
use Livewire\Attributes\Url;

new class extends Component {
    public const DAFTAR_TAB = ['bangsal', 'aplicares', 'sirs', 'satusehat', 'satusehat-poli'];

    #[Url(as: 'tab', except: 'bangsal')]
    public string $activeTab = 'bangsal';

    public function mount(): void
    {
        $this->pastikanTabSah();
    }

    public function setTab(string $tab): void
    {
        $this->activeTab = $tab;
        $this->pastikanTabSah();
    }

    /** Nilai ?tab= datang dari URL/klien: selain daftar tab, kembali ke Bangsal. */
    private function pastikanTabSah(): void
    {
        if (!in_array($this->activeTab, self::DAFTAR_TAB, true)) {
            $this->activeTab = 'bangsal';
        }
    }
};
?>

<div class="min-h-screen bg-surface-soft dark:bg-gray-900">
    <div class="px-4 py-4 mx-auto max-w-[1920px]">

        <x-page-title title="Master Kamar" subtitle="Bangsal, kamar & bed rawat inap · Aplicares · SIRS · Location SATUSEHAT kamar & poli" />

        {{-- TAB NAV --}}
        <x-tabs variant="underline" class="flex-wrap">
            <x-tab :active="$activeTab === 'bangsal'" color="brand" wire:click="setTab('bangsal')">Master Bangsal</x-tab>
            <x-tab :active="$activeTab === 'aplicares'" color="blue" wire:click="setTab('aplicares')">Aplicares BPJS</x-tab>
            <x-tab :active="$activeTab === 'sirs'" color="emerald" wire:click="setTab('sirs')">SIRS Kemenkes</x-tab>
            <x-tab :active="$activeTab === 'satusehat'" color="purple" wire:click="setTab('satusehat')">SATUSEHAT Kamar</x-tab>
            <x-tab :active="$activeTab === 'satusehat-poli'" color="purple" wire:click="setTab('satusehat-poli')">SATUSEHAT Poli</x-tab>
        </x-tabs>

        {{-- TAB CONTENT --}}
        <div class="mt-4">
            @if ($activeTab === 'bangsal')
                <livewire:pages::master.master-kamar.bangsal.master-bangsal wire:key="master-kamar-tab-bangsal" />
            @else
                {{-- Bingkai tinggi tetap: tab integrasi mengisi sisa layar & menggulir di dalam --}}
                <div class="flex flex-col h-[calc(100vh-8rem)] overflow-hidden border border-hairline rounded-2xl bg-canvas dark:border-gray-700 dark:bg-gray-900">
                    @if ($activeTab === 'aplicares')
                        <livewire:pages::master.master-kamar.kelola-kamar.aplicares.tab-aplicares wire:key="master-kamar-tab-aplicares" />
                    @elseif ($activeTab === 'sirs')
                        <livewire:pages::master.master-kamar.kelola-kamar.sirs.tab-sirs wire:key="master-kamar-tab-sirs" />
                    @elseif ($activeTab === 'satusehat')
                        <livewire:pages::master.master-kamar.kelola-kamar.satusehat.tab-satusehat jenis="kamar" wire:key="master-kamar-tab-satusehat" />
                    @elseif ($activeTab === 'satusehat-poli')
                        <livewire:pages::master.master-kamar.kelola-kamar.satusehat.tab-satusehat jenis="poli" wire:key="master-kamar-tab-satusehat-poli" />
                    @endif
                </div>
            @endif
        </div>

    </div>
</div>
