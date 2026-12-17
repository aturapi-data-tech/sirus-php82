<?php
// resources/views/pages/transaksi/ri/emr-ri/observasi-ri/rm-observasi-ri-actions.blade.php

use Livewire\Component;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use Livewire\Attributes\On;

new class extends Component {
    use EmrRITrait, WithRenderVersioningTrait;

    public bool $isFormLocked = false;
    public ?string $riHdrNo = null;

    /**
     * Hanya JUMLAH entri tiap sub-tab, bukan dokumen EMR-nya.
     *
     * Dokumen `datadaftarri_json` sengaja TIDAK disimpan di properti publik: properti publik
     * ikut snapshot Livewire dan dikirim bolak-balik tiap request, sedangkan induk ini cuma
     * butuh lima angka untuk badge tab. Dokumen dibaca sebagai variabel lokal di open(),
     * dihitung, lalu dilepas.
     */
    public int $jumlahObat = 0;
    public int $jumlahPengeluaran = 0;
    public int $jumlahOksigen = 0;
    public int $jumlahAlatInvasif = 0;
    public int $jumlahTandaVital = 0;

    public string $subTab = 'obat-cairan';

    public array $subDirty = [
        'obat-cairan' => false,
        'pengeluaran' => false,
        'oksigen' => false,
        'alat-invasif' => false,
        'ttv' => false,
    ];

    public array $renderVersions = [];

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->jumlahObat = count($data['observasi']['obatDanCairan']['pemberianObatDanCairan'] ?? []);
        $this->jumlahPengeluaran = count($data['observasi']['pengeluaranCairan']['pengeluaranCairan'] ?? []);
        $this->jumlahOksigen = count($data['observasi']['pemakaianOksigen']['pemakaianOksigenData'] ?? []);
        $this->jumlahAlatInvasif = count($data['observasi']['alatInvasif']['alatInvasifData'] ?? []);
        $this->jumlahTandaVital = count($data['observasi']['observasiLanjutan']['tandaVital'] ?? []);
    }
    protected array $renderAreas = ['modal-observasi-ri'];

    /**
     * riHdrNo datang lewat PROP dari induk (anak lahir di dalam @if($riHdrNo)), bukan lagi
     * lewat event open-rm-*: satu kali baca CLOB, tidak ada race urutan event.
     * Handler #[On] tetap dipertahankan untuk reloadEvent tab & pemanggil lain.
     */
    public function mount(?string $riHdrNo = null): void
    {
        $this->registerAreas(['modal-observasi-ri']);

        if (filled($riHdrNo)) {
            $this->open($riHdrNo);
        }
    }

    #[On('open-rm-observasi-ri')]
    public function open(string $riHdrNo): void
    {
        if (empty($riHdrNo)) {
            return;
        }
        $this->riHdrNo = $riHdrNo;
        $this->resetForm();
        $this->resetValidation();

        $data = $this->findDataRI($riHdrNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data RI tidak ditemukan.');
            return;
        }

        // $data TIDAK disimpan ke properti — cukup diambil jumlah entri tiap sub-tab.
        $this->muatDariDokumen($data);

        // Gunakan trait untuk cek status
        $this->isFormLocked = $this->checkEmrRIStatus($riHdrNo);

        // Dispatch ke semua sub-komponen observasi
        $this->dispatch('open-rm-obat-dan-cairan-ri', $riHdrNo);
        $this->dispatch('open-observasi-lanjutan-ri', $riHdrNo);
        $this->dispatch('open-pemakaian-oksigen-ri', $riHdrNo);
        $this->dispatch('open-alat-invasif-ri', $riHdrNo);
        $this->dispatch('open-pengeluaran-cairan-ri', $riHdrNo);

        $this->incrementVersion('modal-observasi-ri');
    }

    /** Angka di tab ikut berubah saat sub-tab menambah/menghapus entri; jumlahnya dikirim anak, tanpa baca CLOB lagi. */
    #[On('observasi-ri.jumlah-berubah')]
    public function perbaruiJumlah(string $subTab, int $jumlah): void
    {
        match ($subTab) {
            'obat-cairan' => $this->jumlahObat = $jumlah,
            'pengeluaran' => $this->jumlahPengeluaran = $jumlah,
            'oksigen' => $this->jumlahOksigen = $jumlah,
            'alat-invasif' => $this->jumlahAlatInvasif = $jumlah,
            'ttv' => $this->jumlahTandaVital = $jumlah,
            default => null,
        };
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->jumlahObat = 0;
        $this->jumlahPengeluaran = 0;
        $this->jumlahOksigen = 0;
        $this->jumlahAlatInvasif = 0;
        $this->jumlahTandaVital = 0;
        $this->subDirty = ['obat-cairan' => false, 'pengeluaran' => false, 'oksigen' => false, 'alat-invasif' => false, 'ttv' => false];
    }

    /**
     * Bridge: tombol Simpan di modal footer EMR RI (top tab Observasi)
     * dispatch event ini → forward ke save event untuk SEMUA sub-tab yg
     * dirty (sync dari Alpine via @entangle('subDirty').live). Fallback
     * ke sub-tab aktif kalau belum ada yg dirty.
     */
    #[On('save-active-rm-observasi-ri')]
    public function dispatchActiveSubTabSave(): void
    {
        $eventMap = [
            'obat-cairan' => 'save-rm-obat-dan-cairan-ri',
            'pengeluaran' => 'save-rm-pengeluaran-cairan-ri',
            'oksigen' => 'save-rm-pemakaian-oksigen-ri',
            'alat-invasif' => 'save-rm-alat-invasif-ri',
            // 'ttv' (Observasi Lanjutan) disimpan di modalnya sendiri
        ];

        $targets = array_keys(array_filter($this->subDirty));
        if (empty($targets)) {
            $targets = [$this->subTab];
        }

        foreach ($targets as $key) {
            if (isset($eventMap[$key])) {
                $this->dispatch($eventMap[$key]);
            }
        }
    }

};
?>

<div wire:key="{{ $this->renderKey('modal-observasi-ri', [$riHdrNo ?? 'new']) }}">

    {{-- Locked banner --}}
    @if ($isFormLocked)
        <div
            class="flex items-center gap-2 px-4 py-2.5 mb-3 rounded-lg text-sm
                    bg-amber-50 border border-amber-200 text-amber-800
                    dark:bg-amber-900/20 dark:border-amber-700 dark:text-amber-300">
            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                    d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" />
            </svg>
            Pasien sudah pulang — semua form dalam mode <strong>read-only</strong>.
        </div>
    @endif

    {{-- ══ 4 TAB OBSERVASI ══ --}}
    <div x-data="{
        sectionDirty: false,
        openedAt: 0,
        topTab: 'observasi',
        tab: @entangle('subTab').live,
        subDirty: @entangle('subDirty').live,
        saveLabels: {
            'obat-cairan': 'Pemberian Obat, Cairan & Darah',
            'pengeluaran': 'Pengeluaran Cairan',
            'oksigen': 'Pemakaian Oksigen',
            'alat-invasif': 'Alat Invasif & Tirah Baring',
            'ttv': 'Observasi Lanjutan',
        },
        markDirty() {
            if (Date.now() - this.openedAt <= 300) return;
            if (!this.subDirty[this.tab]) {
                this.subDirty[this.tab] = true;
            }
            if (!this.sectionDirty) {
                this.sectionDirty = true;
                this.$dispatch('section-dirty', { tab: this.topTab });
            }
        },
    }"
        x-init="
            openedAt = Date.now();
            window.addEventListener('refresh-after-ri.saved', (e) => {
                const savedSub = e.detail?.subTab;
                if (savedSub && subDirty.hasOwnProperty(savedSub)) {
                    subDirty[savedSub] = false;
                } else {
                    subDirty[tab] = false;
                }
                if (!Object.values(subDirty).some(v => v)) {
                    sectionDirty = false;
                    openedAt = Date.now();
                    $dispatch('section-clean', { tab: topTab });
                }
            });
        "
        x-on:input="markDirty()"
        x-on:change="markDirty()"
        x-effect="if (typeof saveMap !== 'undefined' && saveMap.observasi) { saveMap.observasi.label = saveLabels[tab]; saveMap.observasi.tanpaSimpan = tab === 'ttv' }">

        {{-- Tab header --}}
        <div class="border-b border-hairline dark:border-gray-700">
            <div class="flex flex-wrap gap-1 -mb-px">
                @php
                    $obsTabs = [
                        [
                            'key' => 'obat-cairan',
                            // Nama pendek supaya enam tab tetap sebaris di layar 1440px.
                            'label' => 'Obat, Cairan & Darah',
                            'count' => $this->jumlahObat,
                            'icon' =>
                                'M19.428 15.428a2 2 0 00-1.022-.547l-2.387-.477a6 6 0 00-3.86.517l-.318.158a6 6 0 01-3.86.517L6.05 15.21a2 2 0 00-1.806.547M8 4h8l-1 1v5.172a2 2 0 00.586 1.414l5 5c1.26 1.26.367 3.414-1.415 3.414H4.828c-1.782 0-2.674-2.154-1.414-3.414l5-5A2 2 0 009 10.172V5L8 4z',
                        ],
                        [
                            'key' => 'pengeluaran',
                            'label' => 'Pengeluaran Cairan',
                            'count' => $this->jumlahPengeluaran,
                            'icon' =>
                                'M9 13h6m-3-3v6m-9 1V7a2 2 0 012-2h6l2 2h6a2 2 0 012 2v8a2 2 0 01-2 2H5a2 2 0 01-2-2z',
                        ],
                        [
                            'key' => 'oksigen',
                            'label' => 'Pemakaian Oksigen',
                            'count' => $this->jumlahOksigen,
                            'icon' =>
                                'M9.663 17h4.673M12 3v1m6.364 1.636l-.707.707M21 12h-1M4 12H3m3.343-5.657l-.707-.707m2.828 9.9a5 5 0 117.072 0l-.548.547A3.374 3.374 0 0014 18.469V19a2 2 0 11-4 0v-.531c0-.895-.356-1.754-.988-2.386l-.548-.547z',
                        ],
                        [
                            'key' => 'alat-invasif',
                            'label' => 'Alat Invasif & Tirah Baring',
                            'count' => $this->jumlahAlatInvasif,
                            'icon' =>
                                'M13 10V3L4 14h7v7l9-11h-7z',
                        ],
                        [
                            'key' => 'ttv',
                            'label' => 'Observasi Lanjutan',
                            'count' => $this->jumlahTandaVital,
                            'icon' =>
                                'M4.318 6.318a4.5 4.5 0 000 6.364L12 20.364l7.682-7.682a4.5 4.5 0 00-6.364-6.364L12 7.636l-1.318-1.318a4.5 4.5 0 00-6.364 0z',
                        ],
                    ];
                @endphp

                @foreach ($obsTabs as $t)
                    <x-tab variant="underline" active-expr="tab === '{{ $t['key'] }}'"
                        x-on:click="tab = '{{ $t['key'] }}'" class="inline-flex items-center gap-2">
                        <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="{{ $t['icon'] }}" />
                        </svg>
                        {{ $t['label'] }}
                        @if ($t['count'] > 0)
                            <span
                                class="px-1.5 py-0.5 rounded-full text-[10px] font-bold
                                bg-brand-green text-white dark:bg-brand-lime dark:text-gray-900">
                                {{ $t['count'] }}
                            </span>
                        @endif
                    </x-tab>
                @endforeach

                {{-- Monitoring Harian: bertampilan tab, tapi membuka modal lihat & cetak (tab aktif tidak berpindah) --}}
                @if ($riHdrNo)
                    <livewire:pages::components.modul-dokumen.ri.monitoring-harian-ri.monitoring-harian-ri :riHdrNo="$riHdrNo"
                        wire:key="{{ $this->renderKey('modal-observasi-ri', ['monitoring-harian', $riHdrNo]) }}" />
                @endif
            </div>
        </div>

        {{-- Tab 1: Pemberian Obat, Cairan & Darah --}}
        <div x-show="tab === 'obat-cairan'" x-transition.opacity.duration.150ms class="pt-3">
            <livewire:pages::transaksi.ri.emr-ri.observasi-ri.obat-dan-cairan-ri.rm-obat-dan-cairan-ri-actions
                :riHdrNo="$riHdrNo" wire:key="obat-cairan-{{ $riHdrNo }}" />
        </div>

        {{-- Tab 2: Pengeluaran Cairan --}}
        <div x-show="tab === 'pengeluaran'" x-transition.opacity.duration.150ms class="pt-4" style="display:none">
            <livewire:pages::transaksi.ri.emr-ri.observasi-ri.pengeluaran-cairan-ri.rm-pengeluaran-cairan-ri-actions
                :riHdrNo="$riHdrNo" wire:key="pengeluaran-{{ $riHdrNo }}" />
        </div>

        {{-- Tab 3: Pemakaian Oksigen --}}
        <div x-show="tab === 'oksigen'" x-transition.opacity.duration.150ms class="pt-4" style="display:none">
            <livewire:pages::transaksi.ri.emr-ri.observasi-ri.pemakaian-oksigen-ri.rm-pemakaian-oksigen-ri-actions
                :riHdrNo="$riHdrNo" wire:key="oksigen-{{ $riHdrNo }}" />
        </div>

        {{-- Tab 4: Alat Invasif (penyebut Laporan Surveilans HAIs) --}}
        <div x-show="tab === 'alat-invasif'" x-transition.opacity.duration.150ms class="pt-4" style="display:none">
            <livewire:pages::transaksi.ri.emr-ri.observasi-ri.alat-invasif-ri.rm-alat-invasif-ri-actions
                :riHdrNo="$riHdrNo" wire:key="alat-invasif-{{ $riHdrNo }}" />
        </div>

        {{-- Tab 5: Observasi Lanjutan (Tanda Vital) --}}
        <div x-show="tab === 'ttv'" x-transition.opacity.duration.150ms class="pt-4" style="display:none">
            <livewire:pages::transaksi.ri.emr-ri.observasi-ri.observasi-lanjutan-ri.rm-observasi-lanjutan-ri-actions
                :riHdrNo="$riHdrNo" wire:key="ttv-{{ $riHdrNo }}" />
        </div>

    </div>{{-- end x-data tab --}}
</div>
