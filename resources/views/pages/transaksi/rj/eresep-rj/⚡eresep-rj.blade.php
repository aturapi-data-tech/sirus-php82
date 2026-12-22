<?php

use Livewire\Component;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\On;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Support\EresepTerapi;

new class extends Component {
    use EmrRJTrait, WithRenderVersioningTrait;

    public bool $isFormLocked = false;
    #[Locked] // kunci record — tak boleh diubah dari klien (celah ID)
    public ?int $rjNo = null;
    /**
     * IRISAN dokumen: hanya dua cabang status yang MEMANG dikelola induk ini
     * (toggle PRB & Iter beserta jejak userLog-nya), plus satu skalar untuk
     * komponen display rekam medis.
     *
     * Cabang `eresep`/`eresepRacikan` TIDAK ditahan di sini — anak non-racikan
     * & racikan memuat dan menyimpan cabangnya masing-masing.
     */
    public array $statusPRB = [];
    public array $statusIter = [];
    public string $regNoPasien = '';

    /** Penanda kunjungan sudah dimuat. */
    public bool $dokumenTermuat = false;
    public string $activeTab = 'NonRacikan'; // tab aktif, default Non Racikan

    /** Isi resep saat modal dibuka — pembanding waktu ditutup. */
    #[Locked]
    public string $sidikResepSaatBuka = '';

    // renderVersions
    public array $renderVersions = [];
    protected array $renderAreas = ['modal'];

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(): void
    {
        $this->registerAreas(['modal']);
    }
    /** Dokumen dibaca sebagai variabel LOKAL; hanya dua cabang status + regNo yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->statusPRB = $data['statusPRB'] ?? [];
        $this->statusIter = $data['statusIter'] ?? [];
        $this->regNoPasien = (string) ($data['regNo'] ?? '');
        $this->dokumenTermuat = true;
    }


    /* ===============================
     | OPEN ERESEP RJ
     =============================== */
    #[On('emr-rj.eresep.open')]
    #[Authorize('pintu.emr-rj.eresep.open')]
    public function openEresep(int $rjNo): void
    {
        $this->resetForm();
        $this->rjNo = $rjNo;
        $this->resetValidation();

        $data = $this->findDataRJ($rjNo);

        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data kunjungan tidak ditemukan.');
            return;
        }

        $this->muatDariDokumen($data);
        $this->sidikResepSaatBuka = EresepTerapi::sidik($data);

        // Cek status lock kunjungan
        if ($this->checkRJStatus($rjNo)) {
            $this->isFormLocked = true;
        }

        // Buka modal
        $this->dispatch('open-modal', name: 'emr-rj.eresep-rj');

        // 🔥 INCREMENT: Refresh komponen anak jika perlu
        $this->incrementVersion('modal');
    }

    /* ===============================
     | CLOSE MODAL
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
        $this->dispatch('close-modal', name: 'emr-rj.eresep-rj');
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
        if (EresepTerapi::sidik($this->findDataRJ($rjNo) ?? []) === $this->sidikResepSaatBuka) {
            return;
        }

        if ($this->checkEmrRJStatus($rjNo)) {
            $this->dispatch('toast', type: 'warning', message: 'Resep berubah, tetapi Terapi tidak diperbarui karena EMR sudah terkunci.');
            return;
        }

        try {
            DB::transaction(function () use ($rjNo) {
                $this->lockRJRow($rjNo);

                $data = $this->findDataRJ($rjNo) ?? [];
                if (empty($data)) {
                    throw new \RuntimeException('Data RJ tidak ditemukan.');
                }

                $data['perencanaan']['terapi']['terapi'] = EresepTerapi::gabung($data['perencanaan']['terapi']['terapi'] ?? '', $data);
                $this->updateJsonRJ($rjNo, $data);
            });

            $this->dispatch('open-rm-perencanaan-rj', $rjNo);
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Resep tersimpan, tetapi Terapi gagal diperbarui: ' . $e->getMessage());
        }
    }

    /* ===============================
     | TOGGLE STATUS PRB
     | Toggle flag statusPRB di JSON.
     | ON  → set perencanaan.tindakLanjut = 'PRB'
     | OFF → reset tindakLanjut hanya jika sebelumnya 'PRB' (jangan timpa pilihan user lain)
     =============================== */
    public function setStatusPRB(): void
    {
        if ($this->isFormLocked || empty($this->rjNo)) {
            return;
        }

        try {
            DB::transaction(function () {
                $this->lockRJRow($this->rjNo);

                $data = $this->findDataRJ($this->rjNo) ?? [];
                if (empty($data)) {
                    throw new \RuntimeException('Data RJ tidak ditemukan.');
                }

                $statusPRB = isset($data['statusPRB']['penanggungJawab']['statusPRB'])
                    ? !$data['statusPRB']['penanggungJawab']['statusPRB']
                    : 1;

                $data['statusPRB']['penanggungJawab'] = [
                    'statusPRB' => $statusPRB,
                    'userLog' => auth()->user()->myuser_name,
                    'userLogDate' => now()->format('d/m/Y H:i:s'),
                    'userLogCode' => auth()->user()->myuser_code,
                ];

                if ($statusPRB) {
                    $data['perencanaan']['tindakLanjut']['tindakLanjut'] = 'PRB';
                } else {
                    if (($data['perencanaan']['tindakLanjut']['tindakLanjut'] ?? '') === 'PRB') {
                        $data['perencanaan']['tindakLanjut']['tindakLanjut'] = null;
                    }
                }

                $this->updateJsonRJ($this->rjNo, $data);
                $this->muatDariDokumen($data);
            });

            $this->dispatch('toast', type: 'success', message: 'Status PRB berhasil diperbarui.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal memperbarui status PRB: ' . $e->getMessage());
        }
    }

    /* ===============================
     | TOGGLE STATUS ITER (dokter — intent)
     | Toggle flag statusIter di JSON + langsung update rstxn_rjhdrs.status_iter.
     | Apoteker nanti detail per-obat (qty iter) di obat-rj; sync header
     | otomatis dari obat-rj override flag ini saat ada perubahan obat.
     =============================== */
    public function setStatusIter(): void
    {
        if ($this->isFormLocked || empty($this->rjNo)) {
            return;
        }

        try {
            DB::transaction(function () {
                $this->lockRJRow($this->rjNo);

                $data = $this->findDataRJ($this->rjNo) ?? [];
                if (empty($data)) {
                    throw new \RuntimeException('Data RJ tidak ditemukan.');
                }

                $statusIter = isset($data['statusIter']['penanggungJawab']['statusIter'])
                    ? !$data['statusIter']['penanggungJawab']['statusIter']
                    : 1;

                $data['statusIter']['penanggungJawab'] = [
                    'statusIter' => $statusIter,
                    'userLog' => auth()->user()->myuser_name,
                    'userLogDate' => now()->format('d/m/Y H:i:s'),
                    'userLogCode' => auth()->user()->myuser_code,
                ];

                $this->updateJsonRJ($this->rjNo, $data);

                // Sinkron langsung ke rstxn_rjhdrs.status_iter
                DB::table('rstxn_rjhdrs')
                    ->where('rj_no', $this->rjNo)
                    ->update(['status_iter' => $statusIter ? 'Y' : 'N']);

                $this->muatDariDokumen($data);
            });

            $this->dispatch('toast', type: 'success', message: 'Status Iter berhasil diperbarui.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal memperbarui status Iter: ' . $e->getMessage());
        }
    }

    /* ===============================
     | SAVE ALL ERESEP → TERAPI
     | Dipanggil dari tombol Simpan di footer modal.
     | Membangun teks terapi dari eresep + eresepRacikan,
     | lalu menyimpannya ke key perencanaan.terapi.
     =============================== */
    public function saveAllEreseptoTerapi(): void
    {
        // 1. Guard: rjNo belum di-set
        if (empty($this->rjNo)) {
            $this->dispatch('toast', type: 'error', message: 'Transaksi tujuan belum ditentukan.');
            return;
        }

        // 2. Guard: EMR terkunci (erm_status) — bukan rj_status, agar terapi tetap bisa
        //    disalin walau kunjungan sudah pulang/lunas selama EMR-nya belum dikunci.
        if ($this->checkEmrRJStatus($this->rjNo)) {
            $this->dispatch('toast', type: 'error', message: 'EMR sudah terkunci, terapi tidak dapat disimpan.');
            return;
        }

        // 3. Guard: properti lokal belum ter-load
        if (!$this->dokumenTermuat) {
            $this->dispatch('toast', type: 'error', message: 'Data kunjungan tidak ditemukan, silakan buka ulang form.');
            return;
        }

        try {
            DB::transaction(function () {
                // 4. Lock row di DB (SELECT FOR UPDATE) — cegah race condition
                $this->lockRJRow($this->rjNo);

                // 5. Ambil data terkini dari DB (setelah lock)
                $data = $this->findDataRJ($this->rjNo) ?? [];

                // 6. Guard: data DB kosong — jangan overwrite JSON dengan array kosong
                if (empty($data)) {
                    $this->dispatch('toast', type: 'error', message: 'Data RJ tidak ditemukan, simpan dibatalkan.');
                    return;
                }

                // 7. Hanya baris resep yang diganti; ketikan dokter di Terapi dipertahankan
                $data['perencanaan']['terapi']['terapi'] = EresepTerapi::gabung($data['perencanaan']['terapi']['terapi'] ?? '', $data);

                // 8. Auto-isi waktu pemeriksaan jika belum diisi
                if (empty($data['perencanaan']['pengkajianMedis']['waktuPemeriksaan'])) {
                    $data['perencanaan']['pengkajianMedis']['waktuPemeriksaan'] = Carbon::now()->format('d/m/Y H:i:s');
                }

                // 9. Persist + sync properti lokal
                $this->updateJsonRJ($this->rjNo, $data);
                $this->muatDariDokumen($data);
            });

            // Silent: tutup modal + reopen rekam medis sudah jadi feedback visual; tak perlu toast.
            $this->dispatch('emr-rj.rekam-medis.open', $this->rjNo);
            // EMR masih terbuka untuk rjNo yang sama: wire:key-nya tidak berubah sehingga seksi
            // Perencanaan tidak di-mount ulang dari prop. Muat ulang seksi itu saja agar tab Terapi
            // menampilkan hasil salinan (handler #[On] di seksi masih ada).
            $this->dispatch('open-rm-perencanaan-rj', $this->rjNo);
            $this->tutupModal();
        } catch (\RuntimeException $e) {
            // lockRJRow() throws RuntimeException jika row tidak ditemukan
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan eresep: ' . $e->getMessage());
        }
    }

    /* ===============================
     | HELPERS
     =============================== */
    protected function resetForm(): void
    {
        $this->reset(['rjNo', 'statusPRB', 'statusIter', 'regNoPasien', 'dokumenTermuat', 'activeTab', 'sidikResepSaatBuka']);
        $this->resetVersion();
        $this->isFormLocked = false;
    }
};
?>

<div>
    <x-modal name="emr-rj.eresep-rj" size="full" height="full" focusable>
        {{-- CONTAINER UTAMA --}}
        {{-- Anak hanya di-mount saat ada pasien: tertutup = nol komponen, buka = mount sekali (non-racikan/
             racikan findData() dari properti rjNo di mount), tutup = dihapus tanpa mount ulang. --}}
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
            <x-modul-dokumen.header judul="E-Resep Rawat Jalan"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                jalur="RJ" :readOnly="$isFormLocked" tutupAlpine="sesudahTersimpan('closeModal')">
                Penulisan resep obat racikan dan non racikan
            </x-modul-dokumen.header>

            <div class="px-6 pt-3">
                <livewire:pages::transaksi.rj.display-pasien-rj.display-pasien-rj :rjNo="$rjNo"
                    wire:key="eresep-rj-display-pasien-rj-header-{{ $rjNo }}" />
            </div>

            <div class="flex flex-wrap items-center gap-2 px-6 py-2 border-b border-hairline dark:border-gray-700">
                {{-- Toggle Status PRB --}}
                <x-toggle :current="$statusPRB['penanggungJawab']['statusPRB'] ?? 0"
                    :trueValue="1" :falseValue="0"
                    wireClick="setStatusPRB"
                    :disabled="$isFormLocked">
                    Status PRB
                    @if (!empty($statusPRB['penanggungJawab']['userLog'] ?? null))
                        <span class="ml-1 text-xs text-muted dark:text-gray-400">
                            — {{ $statusPRB['penanggungJawab']['userLog'] }}
                            @if (!empty($statusPRB['penanggungJawab']['userLogDate'] ?? null))
                                · {{ $statusPRB['penanggungJawab']['userLogDate'] }}
                            @endif
                        </span>
                    @endif
                </x-toggle>

                {{-- Toggle Status Iter --}}
                <x-toggle :current="$statusIter['penanggungJawab']['statusIter'] ?? 0"
                    :trueValue="1" :falseValue="0"
                    wireClick="setStatusIter"
                    :disabled="$isFormLocked">
                    Status Iter
                    @if (!empty($statusIter['penanggungJawab']['userLog'] ?? null))
                        <span class="ml-1 text-xs text-muted dark:text-gray-400">
                            — {{ $statusIter['penanggungJawab']['userLog'] }}
                            @if (!empty($statusIter['penanggungJawab']['userLogDate'] ?? null))
                                · {{ $statusIter['penanggungJawab']['userLogDate'] }}
                            @endif
                        </span>
                    @endif
                </x-toggle>
            </div>

            {{-- BODY --}}
            <div class="flex-1 px-4 pt-3 pb-4 bg-surface-soft/70 dark:bg-gray-950/20">
                <div class="grid max-w-full grid-cols-3 gap-4 mx-auto">
                    <div
                        class="col-span-2 p-4 space-y-2.5 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">

                        {{-- Tab Navigasi Racikan / Non Racikan --}}
                        <div x-data="{ activeTab: @entangle('activeTab') }" class="w-full">
                            <div class="px-2 mb-0 overflow-auto border-b border-hairline">
                                <div class="flex flex-wrap justify-center gap-1 -mb-px">

                                    {{-- Non Racikan Tab --}}
                                    <x-tab variant="underline" active-expr="activeTab === 'NonRacikan'"
                                        x-on:click="activeTab = 'NonRacikan'" wire:click="$set('activeTab', 'NonRacikan')">
                                        Non Racikan
                                    </x-tab>

                                    {{-- Racikan Tab --}}
                                    <x-tab variant="underline" active-expr="activeTab === 'Racikan'"
                                        x-on:click="activeTab = 'Racikan'" wire:click="$set('activeTab', 'Racikan')">
                                        Racikan
                                    </x-tab>

                                </div>
                            </div>

                            {{-- Konten Tab Non Racikan --}}
                            <div class="w-full mt-2 rounded-lg bg-surface-soft" x-show="activeTab === 'NonRacikan'"
                                x-transition:enter="transition ease-out duration-300"
                                x-transition:enter-start="opacity-0 transform scale-95"
                                x-transition:enter-end="opacity-100 transform scale-100">
                                <livewire:pages::transaksi.rj.eresep-rj.eresep-rj-non-racikan
                                    wire:key="{{ $this->renderKey('modal', ['non-racikan', $rjNo ?? 'new']) }}"
                                    :rjNo="$rjNo" />
                            </div>

                            {{-- Konten Tab Racikan --}}
                            <div class="w-full mt-2 rounded-lg bg-surface-soft" x-show="activeTab === 'Racikan'"
                                x-transition:enter="transition ease-out duration-300"
                                x-transition:enter-start="opacity-0 transform scale-95"
                                x-transition:enter-end="opacity-100 transform scale-100">
                                <livewire:pages::transaksi.rj.eresep-rj.eresep-rj-racikan
                                    wire:key="{{ $this->renderKey('modal', ['racikan', $rjNo ?? 'new']) }}"
                                    :rjNo="$rjNo" />
                            </div>
                        </div>
                    </div>

                    {{-- REKAM MEDIS --}}
                    <div>
                        <livewire:pages::components.rekam-medis.rekam-medis-display.rekam-medis-display
                            :regNo="$regNoPasien" :rjNoRefCopyTo="$rjNo ?? 0"
                            wire:key="eresep-rj-rekam-medis-display-rj-{{ $regNoPasien ?: 'new' }}-{{ $rjNo ?? 'none' }}" />
                    </div>
                </div>
            </div>

            {{-- FOOTER --}}
            <div
                class="sticky bottom-0 z-10 px-6 py-4 bg-canvas border-t border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex justify-end gap-3">
                    <x-secondary-button type="button" x-on:click="sesudahTersimpan('closeModal')">
                        <x-ikon nama="batal" />
                        Tutup
                    </x-secondary-button>

                    {{-- Selalu tampil: kunci dicek di saveAllEreseptoTerapi() via checkEmrRJStatus(). --}}
                        <x-primary-button type="button" x-on:click="sesudahTersimpan('saveAllEreseptoTerapi')" class="min-w-[120px]"
                            wire:loading.attr="disabled">
                            <span wire:loading.remove>
                                <x-ikon nama="simpan" class="inline mr-1 -ml-1" />
                                Simpan
                            </span>
                            <span wire:loading>
                                <x-loading />
                                Menyimpan...
                            </span>
                        </x-primary-button>
                </div>
            </div>

        </div>
        @endif
    </x-modal>
</div>
