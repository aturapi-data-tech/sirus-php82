<?php
// resources/views/pages/transaksi/ugd/eresep-ugd/eresep-ugd.blade.php

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Support\EresepTerapi;
use Livewire\Attributes\Locked;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;

new class extends Component {
    use EmrUGDTrait, WithRenderVersioningTrait;

    public bool $isFormLocked = false;
    public ?int $rjNo = null;
    /**
     * Penanda CITO + identitas pasien — bukan dokumennya.
     *
     * Cabang `eresep`/`eresepRacikan` TIDAK ditahan di sini: anak non-racikan & racikan
     * memuat dan menyimpan cabangnya masing-masing.
     */
    public string $eresepCito = '0';
    public string $regNoPasien = '';

    /** Dokumen dibaca sebagai variabel LOKAL; hanya dua nilai ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->eresepCito = (string) ($data['eresepCito'] ?? '0');
        $this->regNoPasien = (string) ($data['regNo'] ?? '');
    }
    public string $activeTab = 'NonRacikan';

    /** Isi resep saat modal dibuka — pembanding waktu ditutup. */
    #[Locked]
    public string $sidikResepSaatBuka = '';

    public array $renderVersions = [];
    protected array $renderAreas = ['modal'];

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(): void
    {
        $this->registerAreas(['modal']);
    }

    /* ===============================
     | OPEN
     =============================== */
    #[On('emr-ugd.eresep.open')]
    #[Authorize('pintu.emr-ugd.eresep.open')]
    public function openEresep(int $rjNo): void
    {
        $this->resetForm();
        $this->rjNo = $rjNo;
        $this->resetValidation();

        $data = $this->findDataUGD($rjNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data kunjungan tidak ditemukan.');
            return;
        }

        $this->muatDariDokumen($data);
        $this->sidikResepSaatBuka = EresepTerapi::sidik($data);

        if ($this->checkUGDStatus($rjNo)) {
            $this->isFormLocked = true;
        }

        $this->dispatch('open-modal', name: 'emr-ugd.eresep-ugd');
        $this->incrementVersion('modal');
    }

    /* ===============================
     | CLOSE
     =============================== */
    public function closeModal(): void
    {
        $this->perbaruiTerapiBilaResepBerubah();
        $this->tutupModal();
    }

    private function tutupModal(): void
    {
        $this->resetValidation();
        $this->resetForm();
        $this->dispatch('close-modal', name: 'emr-ugd.eresep-ugd');
    }

    /* ===============================
     | TERAPI IKUT RESEP SAAT MODAL DITUTUP (Tutup / X / Esc / klik luar)
     | Hanya bila resep berubah selama modal terbuka; membuka-menutup saja tidak menyentuh EMR.
     =============================== */
    private function perbaruiTerapiBilaResepBerubah(): void
    {
        if (empty($this->rjNo) || $this->sidikResepSaatBuka === '') {
            return;
        }

        $rjNo = $this->rjNo;
        if (EresepTerapi::sidik($this->findDataUGD($rjNo) ?? []) === $this->sidikResepSaatBuka) {
            return;
        }

        if ($this->checkEmrUGDStatus($rjNo)) {
            $this->dispatch('toast', type: 'warning', message: 'Resep berubah, tetapi Terapi tidak diperbarui karena EMR sudah terkunci.');
            return;
        }

        try {
            DB::transaction(function () use ($rjNo) {
                $this->lockUGDRow($rjNo);

                $data = $this->findDataUGD($rjNo) ?? [];
                if (empty($data)) {
                    throw new \RuntimeException('Data UGD tidak ditemukan.');
                }

                $data['perencanaan']['terapi']['terapi'] = EresepTerapi::gabung($data['perencanaan']['terapi']['terapi'] ?? '', $data);
                $this->updateJsonUGD($rjNo, $data);
            });

            $this->dispatch('open-rm-perencanaan-ugd', $rjNo);
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Resep tersimpan, tetapi Terapi gagal diperbarui: ' . $e->getMessage());
        }
    }

    /* ===============================
     | SAVE ALL ERESEP TO TERAPI
     =============================== */
    public function saveAllEreseptoTerapi(): void
    {
        if (empty($this->rjNo)) {
            $this->dispatch('toast', type: 'error', message: 'Transaksi tujuan belum ditentukan.');
            return;
        }

        // Kunci dicek dari erm_status (EMR), bukan status kunjungan — terapi tetap bisa
        // disalin walau pasien sudah pulang selama EMR-nya belum dikunci.
        if ($this->checkEmrUGDStatus($this->rjNo)) {
            $this->dispatch('toast', type: 'error', message: 'EMR sudah terkunci, terapi tidak dapat disimpan.');
            return;
        }

        try {
            DB::transaction(function () {
                // 1. Lock row dulu
                $this->lockUGDRow($this->rjNo);

                // 2. Baca data terkini setelah lock
                $data = $this->findDataUGD($this->rjNo) ?? [];

                if (empty($data)) {
                    throw new \RuntimeException('Data UGD tidak ditemukan, simpan dibatalkan.');
                }

                // 3. Hanya baris resep yang diganti; ketikan dokter di Terapi dipertahankan
                $data['perencanaan']['terapi']['terapi'] = EresepTerapi::gabung($data['perencanaan']['terapi']['terapi'] ?? '', $data);

                if (empty($data['perencanaan']['pengkajianMedis']['waktuPemeriksaan'])) {
                    $data['perencanaan']['pengkajianMedis']['waktuPemeriksaan'] = Carbon::now()->format('d/m/Y H:i:s');
                }

                // 4. Simpan JSON
                $this->updateJsonUGD($this->rjNo, $data);
                $this->muatDariDokumen($data);
            });

            // 5. Dispatch — di luar transaksi. Silent: tutup modal + reopen rekam medis
            //    sudah jadi feedback visual; tak perlu toast.
            $this->dispatch('emr-ugd.rekam-medis.open', $this->rjNo);
            // EMR masih terbuka untuk rjNo yang sama: wire:key-nya tidak berubah sehingga seksi
            // Perencanaan tidak di-mount ulang dari prop. Muat ulang seksi itu saja agar tab Terapi
            // menampilkan hasil salinan (handler #[On] di seksi masih ada).
            $this->dispatch('open-rm-perencanaan-ugd', $this->rjNo);
            $this->tutupModal();
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan eresep: ' . $e->getMessage());
        }
    }

    /* ===============================
     | CITO — prioritas e-resep kunjungan ini (eresepCito '1'/'0').
     | UGD memakai SATU daftar e-resep per kunjungan (bukan per header seperti RI),
     | jadi penandanya di level kunjungan. Disimpan langsung supaya tidak hilang
     | bila modal ditutup tanpa Simpan.
     =============================== */
    public function toggleEresepCito(): void
    {
        if (empty($this->rjNo) || $this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form terkunci.');
            return;
        }

        try {
            DB::transaction(function () {
                $this->lockUGDRow($this->rjNo);

                $data = $this->findDataUGD($this->rjNo) ?? [];
                if (empty($data)) {
                    throw new \RuntimeException('Data UGD tidak ditemukan, simpan dibatalkan.');
                }

                $cito = ($data['eresepCito'] ?? '0') === '1' ? '0' : '1';
                $data['eresepCito'] = $cito;

                $this->updateJsonUGD($this->rjNo, $data);
                $this->muatDariDokumen($data);
                $this->appendAdminLogUGD((int) $this->rjNo, $cito === '1' ? 'E-Resep ditandai CITO' : 'Tanda CITO e-resep dicabut', 'MR');
            });
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal mengubah prioritas: ' . $e->getMessage());
        }
    }

    /* ===============================
     | HELPERS
     =============================== */
    protected function resetForm(): void
    {
        $this->reset(['rjNo', 'eresepCito', 'regNoPasien', 'activeTab', 'sidikResepSaatBuka']);
        $this->resetVersion();
        $this->isFormLocked = false;
    }
};
?>

<div>
    <x-modal name="emr-ugd.eresep-ugd" size="full" height="full" focusable>
        {{-- Anak hanya di-mount saat ada pasien: tertutup = nol komponen, buka = mount sekali (anak
             non-racikan/racikan memuat dari prop rjNo di mount), tutup = dihapus. --}}
        @if ($rjNo)
        {{-- Terapi disusun dari resep yang TERSIMPAN: Tutup / X / Simpan menunggu isian tabel anak selesai disimpan dulu
             (Jml diubah lalu langsung klik Tutup). Esc hanya menyembunyikan modal di browser, closeModal() tetap dipanggil. --}}
        <div class="flex flex-col min-h-[calc(100vh-8rem)]"
            x-data="{
                simpanBerjalan: 0,
                menutup: false,
                lepasPemantau: null,
                init() {
                    this.lepasPemantau = Livewire.interceptMessage(({ message, onFinish }) => {
                        if (message.component.el === $wire.$el || !this.$root.contains(message.component.el)) return;
                        this.simpanBerjalan++;
                        onFinish(() => this.simpanBerjalan--);
                    });
                    this.$watch('show', terbuka => { if (!terbuka && $wire.rjNo) this.sesudahTersimpan('closeModal') });
                },
                destroy() { this.lepasPemantau?.() },
                async sesudahTersimpan(aksi) {
                    if (this.menutup) return;
                    this.menutup = true;
                    const batas = Date.now() + 10000;
                    do { await new Promise(selesai => setTimeout(selesai, 50)) } while (this.simpanBerjalan > 0 && Date.now() < batas);
                    try { await $wire[aksi]() } finally { this.menutup = false }
                },
            }"
            wire:key="{{ $this->renderKey('modal', [$rjNo ?? 'new']) }}">

            {{-- HEADER --}}
            <x-modul-dokumen.header judul="E-Resep UGD"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                jalur="UGD" :readOnly="$isFormLocked" tutupAlpine="sesudahTersimpan('closeModal')">
                Penulisan resep obat racikan dan non racikan
                <x-slot:badge>
                    @if ($eresepCito === '1')
                        <x-badge variant="danger" class="font-bold">CITO</x-badge>
                    @endif
                </x-slot:badge>
            </x-modul-dokumen.header>

            <div class="px-6 pt-3">
                <livewire:pages::transaksi.ugd.display-pasien-ugd.display-pasien-ugd :rjNo="$rjNo"
                    wire:key="eresep-ugd-display-pasien-ugd-header-{{ $rjNo }}" />
            </div>

            <div class="flex flex-wrap items-center gap-2 px-6 py-2 border-b border-hairline dark:border-gray-700">
                {{-- Prioritas CITO — pola sama order lab/radiologi: apotek mendahulukan resep ini --}}
                <x-toggle :current="$eresepCito" trueValue="1" falseValue="0" onColor="bg-error"
                    wireClick="toggleEresepCito" :disabled="$isFormLocked" label="CITO — didahulukan apotek" class="ml-2" />
            </div>

            {{-- BODY --}}
            <div class="flex-1 px-4 pt-3 pb-4 bg-surface-soft/70 dark:bg-gray-950/20">
                <div class="grid max-w-full grid-cols-3 gap-4 mx-auto">
                    <div
                        class="col-span-2 p-4 space-y-2.5 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">

                        {{-- Tab Navigasi --}}
                        <div x-data="{ activeTab: @entangle('activeTab') }" class="w-full">
                            <div class="px-2 mb-0 overflow-auto border-b border-hairline">
                                <div class="flex flex-wrap justify-center gap-1 -mb-px">
                                    <x-tab variant="underline" active-expr="activeTab === 'NonRacikan'"
                                        x-on:click="activeTab = 'NonRacikan'" wire:click="$set('activeTab', 'NonRacikan')">
                                        Non Racikan
                                    </x-tab>
                                    <x-tab variant="underline" active-expr="activeTab === 'Racikan'"
                                        x-on:click="activeTab = 'Racikan'" wire:click="$set('activeTab', 'Racikan')">
                                        Racikan
                                    </x-tab>
                                </div>
                            </div>

                            <div class="w-full mt-2 rounded-lg bg-surface-soft" x-show="activeTab === 'NonRacikan'"
                                x-transition:enter="transition ease-out duration-300"
                                x-transition:enter-start="opacity-0 transform scale-95"
                                x-transition:enter-end="opacity-100 transform scale-100">
                                <livewire:pages::transaksi.ugd.eresep-ugd.eresep-ugd-non-racikan
                                    wire:key="{{ $this->renderKey('modal', ['non-racikan', $rjNo ?? 'new']) }}"
                                    :rjNo="$rjNo" />
                            </div>

                            <div class="w-full mt-2 rounded-lg bg-surface-soft" x-show="activeTab === 'Racikan'"
                                x-transition:enter="transition ease-out duration-300"
                                x-transition:enter-start="opacity-0 transform scale-95"
                                x-transition:enter-end="opacity-100 transform scale-100">
                                <livewire:pages::transaksi.ugd.eresep-ugd.eresep-ugd-racikan
                                    wire:key="{{ $this->renderKey('modal', ['racikan', $rjNo ?? 'new']) }}"
                                    :rjNo="$rjNo" />
                            </div>
                        </div>
                    </div>

                    {{-- REKAM MEDIS — kolom ke-3 grid (dulu di LUAR grid → jatuh ke bawah) --}}
                    <div>
                        <livewire:pages::components.rekam-medis.rekam-medis-display.rekam-medis-display :regNo="$regNoPasien"
                            :rjNo="$rjNo ?? 0"
                            wire:key="eresep-ugd-rekam-medis-display-ugd-{{ $regNoPasien ?: 'new' }}" />
                    </div>
                </div>
            </div>

            {{-- FOOTER --}}
            <div
                class="sticky bottom-0 z-10 px-6 py-4 bg-canvas border-t border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex justify-end gap-3">
                    <x-secondary-button type="button" x-on:click="sesudahTersimpan('closeModal')"><x-ikon nama="batal" /> Tutup</x-secondary-button>
                    {{-- Selalu tampil: kunci dicek di saveAllEreseptoTerapi() via checkEmrUGDStatus(). --}}
                        <x-primary-button type="button" x-on:click="sesudahTersimpan('saveAllEreseptoTerapi')" class="min-w-[120px]"
                            wire:loading.attr="disabled">
                            <span wire:loading.remove>
                                <x-ikon nama="simpan" class="inline mr-1 -ml-1" />
                                Simpan
                            </span>
                            <span wire:loading><x-loading /> Menyimpan...</span>
                        </x-primary-button>
                </div>
            </div>

        </div>
        @endif
    </x-modal>
</div>
