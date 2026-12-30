<?php
// resources/views/pages/transaksi/rj/emr-rj/modul-dokumen/modul-dokumen-rj.blade.php

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\On;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Support\BerkasLuar;

new class extends Component {
    use EmrRJTrait, WithRenderVersioningTrait;

    public bool $isFormLocked = false;
    public ?int $rjNo = null;

    /**
     * Jumlah entri per dokumen (key menu => jumlah) — RINGKASAN, bukan isinya. Menyimpan
     * `datadaftarpolirj_json` utuh berarti mengirim seluruh dokumen bolak-balik tiap request.
     */
    public array $jumlahDokumen = [];

    /**
     * Susunan menu kiri: kelompok urut alur pelayanan, dokumen urut pemakaian. 'node' = simpul JSON
     * entrinya. Kelompok ber-'tab' membuka panel bersama; key dokumennya = subTab di panel itu
     * (sama dengan 'key' di $subForms modulnya).
     */
    private function menuDokumen(): array
    {
        return [
            ['nama' => 'Persetujuan & Penolakan', 'dokumen' => [
                ['key' => 'general-consent', 'label' => 'General Consent', 'cari' => 'persetujuan umum', 'ikon' => 'M15.232 5.232l3.536 3.536M9 13l6.586-6.586a2 2 0 012.828 2.828L11.828 15.828a4 4 0 01-2.828 1.172H7v-2a4 4 0 011.172-2.828z'],
                ['key' => 'inform-consent', 'label' => 'Inform Consent', 'node' => 'informConsentPasienRJ', 'cari' => 'persetujuan tindakan', 'ikon' => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4'],
                ['key' => 'penundaan-pelayanan', 'label' => 'Penundaan Pelayanan', 'node' => 'penundaanPelayananRJ', 'ikon' => 'M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z'],
            ]],
            ['nama' => 'Pelayanan', 'dokumen' => [
                ['key' => 'edukasi-terintegrasi', 'label' => 'Edukasi Terintegrasi', 'node' => 'edukasiPasienTerintegrasiRJ', 'cari' => 'edukasi pasien keluarga informasi', 'ikon' => 'M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z'],
                ['key' => 'permintaan-rawat-inap', 'label' => 'Permintaan Rawat Inap', 'node' => 'permintaanRawatInapRJ', 'cari' => 'spri', 'ikon' => 'M9 13h6m-3-3v6m5 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
                ['key' => 'suket', 'label' => 'Surat Keterangan', 'cari' => 'sehat sakit istirahat', 'ikon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
            ]],
            ['nama' => 'Pelayanan Bedah', 'tab' => 'pelayanan-bedah', 'dokumen' => [
                ['key' => 'pengkajianPreOp', 'label' => 'Pengkajian Pre Operasi', 'node' => 'pengkajianPreOpRJ', 'cari' => 'pre op', 'ikon' => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4'],
                ['key' => 'praAnestesi', 'label' => 'Pengkajian Pra Anestesi', 'node' => 'praAnestesiRJ', 'ikon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
                ['key' => 'praInduksi', 'label' => 'Asesmen Pra Induksi', 'node' => 'praInduksiRJ', 'ikon' => 'M13 10V3L4 14h7v7l9-11h-7z'],
                ['key' => 'surgicalSafetyChecklist', 'label' => 'Surgical Safety Checklist', 'node' => 'surgicalSafetyChecklistRJ', 'cari' => 'ssc', 'ikon' => 'M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z'],
                ['key' => 'laporanOperasi', 'label' => 'Laporan Operasi (DPJP)', 'node' => 'laporanOperasiRJ', 'ikon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
                ['key' => 'laporanAnestesi', 'label' => 'Laporan Anestesi', 'node' => 'laporanAnestesiRJ', 'ikon' => 'M3 12h4l2 5 4-10 2 5h6'],
                ['key' => 'pascaAnestesi', 'label' => 'Monitoring Pasca Anestesi', 'node' => 'pascaAnestesiRJ', 'ikon' => 'M3 12h4l2 5 4-10 2 5h6'],
                ['key' => 'instruksiPascaBedah', 'label' => 'Instruksi Pasca Bedah', 'node' => 'instruksiPascaBedahRJ', 'ikon' => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01'],
            ]],
            ['nama' => 'Berkas', 'dokumen' => [
                ['key' => 'berkas-luar', 'label' => 'Berkas Scan Luar', 'ikon' => 'M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12'],
            ]],
        ];
    }

    // renderVersions
    public array $renderVersions = [];
    protected array $renderAreas = ['modal'];

    /* ===============================
     | OPEN MODUL DOKUMEN RJ
     =============================== */
    /**
     * Tab yang langsung terbuka. Default General Consent (sama dengan RI & UGD). Pemanggil dari
     * luar EMR boleh meminta tab tertentu — mis. worklist Kamar Operasi membuka
     * langsung ke 'pelayanan-bedah' supaya petugas OK tak perlu menyusuri tab.
     */
    public string $tabAwal = 'general-consent';

    /** Tab yang boleh diminta pemanggil lewat event open. */
    private const TAB_BOLEH = ['suket', 'edukasi-terintegrasi', 'permintaan-rawat-inap', 'general-consent', 'inform-consent', 'penundaan-pelayanan', 'pelayanan-bedah', 'berkas-luar'];

    #[On('emr-rj.modul-dokumen.open')]
    #[Authorize('pintu.emr-rj.modul-dokumen.open')]
    public function openModulDokumen(int $rjNo, string $tab = 'general-consent'): void
    {
        $this->resetForm();
        $this->rjNo = $rjNo;

        // SESUDAH resetForm — fungsi itu mengembalikan tabAwal ke default,
        // jadi menaruhnya di atas membuat permintaan tab pemanggil terhapus.
        $this->tabAwal = in_array($tab, self::TAB_BOLEH, true) ? $tab : 'general-consent';
        $this->resetValidation();

        $data = $this->findDataRJ($rjNo);

        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data Rawat Jalan tidak ditemukan.');
            return;
        }

        $this->hitungRingkasan($data);

        if ($this->checkEmrRJStatus($rjNo)) {
            $this->isFormLocked = true;
        }

        $this->dispatch('open-modal', name: 'modul-dokumen-rj');
        // Anak memuat datanya sendiri di mount dari prop rjNo (isi modal dibungkus @if($rjNo)),
        // jadi tidak perlu lagi memancarkan open-rm-suket-rj.
    }

    /* ===============================
     | CLOSE MODAL
     =============================== */
    public function closeModal(): void
    {
        $this->resetValidation();
        $this->resetForm();
        $this->dispatch('close-modal', name: 'modul-dokumen-rj');
    }

    public function save(): void
    {
        // Suket / General Consent / Inform Consent punya tombol simpan sendiri
    }

    #[On('refresh-modul-dokumen-rj-data')]
    public function refreshDataDaftarRJ(int $rjNo): void
    {
        if ($this->rjNo !== $rjNo) {
            return;
        }

        $sebelum = $this->all();
        $data = $this->findDataRJ($rjNo);
        if ($data) {
            $this->hitungRingkasan($data);
        }

        // Angka tab tidak berubah (mis. menyimpan ulang draft) — tidak perlu menggambar ulang.
        if ($sebelum === $this->all()) {
            $this->skipRender();
        }
    }

    /** Dokumen dibaca sebagai variabel LOKAL, diperas jadi jumlah entri, lalu dilepas. */
    private function hitungRingkasan(array $data): void
    {
        $this->jumlahDokumen = collect($this->menuDokumen())->pluck('dokumen')->flatten(1)
            ->mapWithKeys(fn($dokumen) => [$dokumen['key'] => match ($dokumen['key']) {
                'suket' => count(array_filter([$data['suket']['suketSehat'] ?? null, $data['suket']['suketIstirahat'] ?? null])),
                'general-consent' => empty($data['generalConsentPasienRJ']['signature']) ? 0 : 1,
                'berkas-luar' => count($data[BerkasLuar::NODE['RJ']] ?? []),
                default => count($data[$dokumen['node']] ?? []),
            }])->all();
    }

    protected function resetForm(): void
    {
        $this->tabAwal = 'general-consent';
        $this->reset(['rjNo', 'jumlahDokumen']);
        $this->resetVersion();
        $this->isFormLocked = false;
    }

    public function mount(): void
    {
        $this->registerAreas(['modal']);
    }
};

?>

<div>
    <x-modal name="modul-dokumen-rj" size="full" height="full" focusable>
        {{-- CONTAINER UTAMA --}}
        {{-- Anak hanya di-mount saat ada pasien: tertutup = nol komponen, buka = mount sekali (baca CLOB
             dari prop rjNo di mount masing-masing), tutup = dihapus. Tidak ada event open-rm-* lagi. --}}
        @if ($rjNo)
        <div class="flex flex-col min-h-full" wire:key="{{ $this->renderKey('modal', [$rjNo ?? 'new']) }}">

            <x-modul-dokumen.header judul="Modul Dokumen"
                ikon="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"
                jalur="RJ" :readOnly="$isFormLocked">
                Formulir &amp; dokumen bertanda tangan pasien — consent, surat keterangan, laporan, dan pengkajian.
            </x-modul-dokumen.header>

            {{-- BODY: menu dokumen di kiri, pasien + dokumen terpilih di kanan --}}
            @php
                $menuDokumen = $this->menuDokumen();
                $subTabAwal = collect($menuDokumen)->firstWhere('tab', $tabAwal)['dokumen'][0]['key'] ?? '';
            @endphp
            <div class="grid items-start flex-1 grid-cols-1 gap-4 px-4 py-3 bg-surface-soft lg:grid-cols-[18rem_minmax(0,1fr)] dark:bg-gray-950/20"
                x-data="{ activeTab: @js($tabAwal), subTab: @js($subTabAwal) }">

                <x-modul-dokumen.menu-dokumen :kelompok="$menuDokumen" :jumlah="$jumlahDokumen" />

                <div class="min-w-0">
                    <div class="mb-3">
                        <livewire:pages::transaksi.rj.display-pasien-rj.display-pasien-rj :rjNo="$rjNo"
                            wire:key="modul-dokumen-display-pasien-rj-header-{{ $rjNo }}" />
                    </div>

                    {{-- Panel: Surat Keterangan --}}
                    <div x-show="activeTab === 'suket'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.rj.emr-rj.modul-dokumen.suket-rj.rm-suket-rj-actions
                            :rjNo="$rjNo" wire:key="suket-rj-{{ $rjNo }}" />
                    </div>

                    {{-- Panel: Edukasi Terintegrasi --}}
                    <div x-show="activeTab === 'edukasi-terintegrasi'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.rj.emr-rj.modul-dokumen.edukasi-terintegrasi-rj.rm-edukasi-terintegrasi-rj-actions
                            :rjNo="$rjNo" :disabled="$isFormLocked"
                            wire:key="edukasi-terintegrasi-rj-{{ $rjNo ?? 'init' }}" />
                    </div>

                    {{-- Panel: Surat Permintaan Rawat Inap --}}
                    <div x-show="activeTab === 'permintaan-rawat-inap'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.rj.emr-rj.modul-dokumen.permintaan-rawat-inap-rj.rm-permintaan-rawat-inap-rj-actions
                            :rjNo="$rjNo" :disabled="$isFormLocked"
                            wire:key="permintaan-rawat-inap-rj-{{ $rjNo ?? 'init' }}" />
                    </div>

                    {{-- Panel: General Consent --}}
                    <div x-show="activeTab === 'general-consent'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.rj.emr-rj.modul-dokumen.general-consent-rj.rm-general-consent-rj-actions
                            :rjNo="$rjNo" :disabled="$isFormLocked"
                            wire:key="general-consent-rj-{{ $rjNo ?? 'init' }}" />
                    </div>

                    {{-- Panel: Inform Consent --}}
                    <div x-show="activeTab === 'inform-consent'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.rj.emr-rj.modul-dokumen.inform-consent-rj.rm-inform-consent-rj-actions
                            :rjNo="$rjNo" :disabled="$isFormLocked"
                            wire:key="inform-consent-rj-{{ $rjNo ?? 'init' }}" />
                    </div>

                    {{-- Panel: Penundaan Pelayanan --}}
                    <div x-show="activeTab === 'penundaan-pelayanan'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.rj.emr-rj.modul-dokumen.penundaan-pelayanan-rj.rm-penundaan-pelayanan-rj-actions
                            :rjNo="$rjNo" :disabled="$isFormLocked"
                            wire:key="penundaan-pelayanan-rj-{{ $rjNo ?? 'init' }}" />
                    </div>

                    {{-- Panel: Pelayanan Bedah — 8 form operasi (pola sama dengan EMR RI). --}}
                    <div x-show="activeTab === 'pelayanan-bedah'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.rj.emr-rj.modul-dokumen.pelayanan-bedah-rj.rm-pelayanan-bedah-rj-actions
                            :rjNo="$rjNo" :disabled="$isFormLocked"
                            wire:key="pelayanan-bedah-rj-{{ $rjNo ?? 'init' }}" />
                    </div>

                    {{-- Panel: Berkas Scan Luar --}}
                    <div x-show="activeTab === 'berkas-luar'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.rj.emr-rj.modul-dokumen.berkas-luar-rj.rm-berkas-luar-rj-actions
                            :rjNo="$rjNo" :disabled="$isFormLocked"
                            wire:key="berkas-luar-rj-{{ $rjNo ?? 'init' }}" />
                    </div>
                </div>
            </div>

            {{-- FOOTER --}}
            <div
                class="sticky bottom-0 z-10 px-6 py-2.5 border-t bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex justify-end gap-3">
                    <x-secondary-button wire:click="closeModal">
                        <x-ikon nama="batal" />
                        Tutup
                    </x-secondary-button>
                </div>
            </div>

        </div>
        @endif
    </x-modal>
</div>
