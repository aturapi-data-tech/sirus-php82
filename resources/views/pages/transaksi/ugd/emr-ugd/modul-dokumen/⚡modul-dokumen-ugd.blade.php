<?php
// resources/views/pages/transaksi/ugd/emr-ugd/modul-dokumen/modul-dokumen-ugd.blade.php

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\On;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Support\BerkasLuar;

new class extends Component {
    use EmrUGDTrait, WithRenderVersioningTrait;

    public bool $isFormLocked = false;
    public ?int $rjNo = null;
    /**
     * Jumlah entri per dokumen (key menu => jumlah) — RINGKASAN, bukan isinya. Menyimpan
     * `datadaftarugd_json` utuh berarti mengirim seluruh dokumen bolak-balik tiap request.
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
                ['key' => 'inform-consent', 'label' => 'Inform Consent', 'node' => 'informConsentPasienUGD', 'cari' => 'persetujuan tindakan', 'ikon' => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4'],
                ['key' => 'form-penjaminan', 'label' => 'Form Penjaminan & Orientasi Kamar', 'node' => 'formPenjaminanOrientasiKamar', 'ikon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
                ['key' => 'secondOpinion', 'label' => 'Second Opinion', 'node' => 'secondOpinionUGD', 'ikon' => 'M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z'],
                ['key' => 'penundaan-pelayanan', 'label' => 'Penundaan Pelayanan', 'node' => 'penundaanPelayananUGD', 'ikon' => 'M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z'],
                ['key' => 'penolakan-obat', 'label' => 'Penolakan Obat', 'node' => 'penolakanObatUGD', 'ikon' => 'M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728A9 9 0 015.636 5.636m12.728 12.728L5.636 5.636'],
                ['key' => 'penolakan-resusitasi', 'label' => 'Penolakan Resusitasi (DNR)', 'node' => 'penolakanResusitasiUGD', 'ikon' => 'M4.318 6.318a4.5 4.5 0 000 6.364L12 20.364l7.682-7.682a4.5 4.5 0 00-6.364-6.364L12 7.636l-1.318-1.318a4.5 4.5 0 00-6.364 0z'],
                ['key' => 'pulangAps', 'label' => 'Pulang APS', 'node' => 'pulangApsUGD', 'cari' => 'atas permintaan sendiri paksa', 'ikon' => 'M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6'],
            ]],
            ['nama' => 'Pelayanan', 'dokumen' => [
                ['key' => 'edukasi-terintegrasi', 'label' => 'Edukasi Terintegrasi', 'node' => 'edukasiPasienTerintegrasiUGD', 'cari' => 'edukasi pasien keluarga informasi', 'ikon' => 'M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z'],
                ['key' => 'permintaan-rawat-inap', 'label' => 'Permintaan Rawat Inap', 'node' => 'permintaanRawatInapUGD', 'cari' => 'spri', 'ikon' => 'M9 13h6m-3-3v6m5 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
                ['key' => 'trf-ri', 'label' => 'Form Transfer UGD → RI', 'cari' => 'pindah rawat inap', 'ikon' => 'M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4'],
                ['key' => 'suket', 'label' => 'Surat Keterangan', 'cari' => 'sehat sakit istirahat', 'ikon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
                ['key' => 'akhir-hayat', 'label' => 'Akhir Hayat', 'node' => 'pengkajianAkhirHayatUGD', 'ikon' => 'M4.318 6.318a4.5 4.5 0 000 6.364L12 20.364l7.682-7.682a4.5 4.5 0 00-6.364-6.364L12 7.636l-1.318-1.318a4.5 4.5 0 00-6.364 0z'],
                ['key' => 'surat-kematian', 'label' => 'Surat Kematian', 'ikon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
            ]],
            ['nama' => 'Darah & Obat', 'dokumen' => [
                ['key' => 'reaksi-transfusi', 'label' => 'Reaksi Transfusi', 'node' => 'reaksiTransfusiUGD', 'ikon' => 'M12 3l5.5 6.5a5.5 5.5 0 11-11 0L12 3z'],
                ['key' => 'pelaporan-eso', 'label' => 'Pelaporan ESO', 'node' => 'pelaporanEsoUGD', 'cari' => 'efek samping obat', 'ikon' => 'M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z'],
            ]],
            ['nama' => 'Pelayanan Bedah', 'tab' => 'pelayanan-bedah', 'dokumen' => [
                ['key' => 'pengkajianPreOp', 'label' => 'Pengkajian Pre Operasi', 'node' => 'pengkajianPreOpUGD', 'cari' => 'pre op', 'ikon' => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4'],
                ['key' => 'praAnestesi', 'label' => 'Pengkajian Pra Anestesi', 'node' => 'praAnestesiUGD', 'ikon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
                ['key' => 'praInduksi', 'label' => 'Asesmen Pra Induksi', 'node' => 'praInduksiUGD', 'ikon' => 'M13 10V3L4 14h7v7l9-11h-7z'],
                ['key' => 'surgicalSafetyChecklist', 'label' => 'Surgical Safety Checklist', 'node' => 'surgicalSafetyChecklistUGD', 'cari' => 'ssc', 'ikon' => 'M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z'],
                ['key' => 'laporanOperasi', 'label' => 'Laporan Operasi (DPJP)', 'node' => 'laporanOperasiUGD', 'ikon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
                ['key' => 'laporanAnestesi', 'label' => 'Laporan Anestesi', 'node' => 'laporanAnestesiUGD', 'ikon' => 'M3 12h4l2 5 4-10 2 5h6'],
                ['key' => 'pascaAnestesi', 'label' => 'Monitoring Pasca Anestesi', 'node' => 'pascaAnestesiUGD', 'ikon' => 'M3 12h4l2 5 4-10 2 5h6'],
                ['key' => 'instruksiPascaBedah', 'label' => 'Instruksi Pasca Bedah', 'node' => 'instruksiPascaBedahUGD', 'ikon' => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01'],
            ]],
            ['nama' => 'VK / Kebidanan', 'tab' => 'vk-kebidanan', 'dokumen' => [
                ['key' => 'pengkajianObstetri', 'label' => 'Pengkajian Awal Obstetri', 'node' => 'pengkajianAwalObstetriUGD', 'ikon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
                ['key' => 'riwayatObstetri', 'label' => 'Riwayat Obstetri', 'node' => 'riwayatObstetriUGD', 'ikon' => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2'],
                ['key' => 'observasiPersalinan', 'label' => 'Observasi Persalinan', 'node' => 'observasiPersalinanUGD', 'ikon' => 'M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z'],
                ['key' => 'laporanPersalinan', 'label' => 'Laporan Tindakan Persalinan', 'node' => 'laporanPersalinanUGD', 'ikon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
                ['key' => 'kriteriaRobson', 'label' => 'Kriteria Robson', 'node' => 'kriteriaRobsonUGD', 'ikon' => 'M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z'],
                ['key' => 'indikatorSc', 'label' => 'Indikator Proses SC', 'node' => 'indikatorScUGD', 'cari' => 'sesar', 'ikon' => 'M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z'],
                ['key' => 'observasiNifas', 'label' => 'Observasi Nifas', 'node' => 'observasiNifasUGD', 'ikon' => 'M4.318 6.318a4.5 4.5 0 000 6.364L12 20.364l7.682-7.682a4.5 4.5 0 00-6.364-6.364L12 7.636l-1.318-1.318a4.5 4.5 0 00-6.364 0z'],
                ['key' => 'pengkajianGinekologi', 'label' => 'Pengkajian Awal Ginekologi', 'node' => 'pengkajianAwalGinekologiUGD', 'ikon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
                ['key' => 'pengkajianBayi', 'label' => 'Pengkajian Awal Bayi', 'node' => 'pengkajianAwalBayiUGD', 'ikon' => 'M12 14l9-5-9-5-9 5 9 5zm0 0l6.16-3.422a12.083 12.083 0 01.665 6.479A11.952 11.952 0 0012 20.055a11.952 11.952 0 00-6.824-2.998 12.078 12.078 0 01.665-6.479L12 14z'],
                ['key' => 'pengkajianNeonatalPerawat', 'label' => 'Pengkajian Keperawatan Neonatal', 'node' => 'pengkajianNeonatalPerawatUGD', 'ikon' => 'M12 14l9-5-9-5-9 5 9 5zm0 0l6.16-3.422a12.083 12.083 0 01.665 6.479A11.952 11.952 0 0012 20.055a11.952 11.952 0 00-6.824-2.998 12.078 12.078 0 01.665-6.479L12 14z'],
                ['key' => 'identifikasiBayi', 'label' => 'Identifikasi Bayi', 'node' => 'identifikasiBayiUGD', 'ikon' => 'M12 14l9-5-9-5-9 5 9 5zm0 0l6.16-3.422a12.083 12.083 0 01.665 6.479A11.952 11.952 0 0012 20.055a11.952 11.952 0 00-6.824-2.998 12.078 12.078 0 01.665-6.479L12 14z'],
                ['key' => 'catatanTerapiNeonatal', 'label' => 'Catatan Terapi & Perencanaan', 'node' => 'catatanTerapiNeonatalUGD', 'ikon' => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2'],
            ]],
            ['nama' => 'Berkas', 'dokumen' => [
                ['key' => 'berkas-luar', 'label' => 'Berkas Scan Luar', 'ikon' => 'M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12'],
            ]],
        ];
    }

    /** Dokumen dibaca sebagai variabel LOKAL, diperas jadi jumlah entri, lalu dilepas. */
    private function hitungRingkasan(array $data): void
    {
        $this->jumlahDokumen = collect($this->menuDokumen())->pluck('dokumen')->flatten(1)
            ->mapWithKeys(fn($dokumen) => [$dokumen['key'] => match ($dokumen['key']) {
                'suket' => count(array_filter([$data['suket']['suketSehat'] ?? null, $data['suket']['suketIstirahat'] ?? null])),
                'trf-ri' => empty($data['trfUgd']['petugasPengirim']) ? 0 : 1,
                'general-consent' => empty($data['generalConsentPasienUGD']['signature']) ? 0 : 1,
                'surat-kematian' => empty($data['suratKematianUGD']['isFinal']) ? 0 : 1,
                'berkas-luar' => count($data[BerkasLuar::NODE['UGD']] ?? []),
                default => count($data[$dokumen['node']] ?? []),
            }])->all();
    }

    public array $renderVersions = [];
    protected array $renderAreas = ['modal'];

    public function mount(): void
    {
        $this->registerAreas(['modal']);
    }

    /**
     * Tab yang langsung terbuka. Default General Consent (sama dengan RI). Pemanggil dari
     * luar EMR boleh meminta tab tertentu — mis. worklist Kamar Operasi membuka
     * langsung ke 'pelayanan-bedah' supaya petugas OK tak perlu menyusuri tab.
     */
    public string $tabAwal = 'general-consent';

    /** Tab yang boleh diminta pemanggil lewat event open. */
    private const TAB_BOLEH = ['suket', 'edukasi-terintegrasi', 'permintaan-rawat-inap', 'trf-ri', 'general-consent', 'inform-consent', 'form-penjaminan', 'penundaan-pelayanan', 'akhir-hayat', 'surat-kematian', 'pulangAps', 'pelayanan-bedah', 'vk-kebidanan', 'berkas-luar'];

    #[On('emr-ugd.modul-dokumen.open')]
    #[Authorize('pintu.emr-ugd.modul-dokumen.open')]
    public function openModulDokumen(int $rjNo, string $tab = 'general-consent'): void
    {
        $this->resetForm();
        $this->rjNo = $rjNo;

        // SESUDAH resetForm — fungsi itu mengembalikan tabAwal ke default,
        // jadi menaruhnya di atas membuat permintaan tab pemanggil terhapus.
        $this->tabAwal = in_array($tab, self::TAB_BOLEH, true) ? $tab : 'general-consent';
        $this->resetValidation();

        $data = $this->findDataUGD($rjNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data UGD tidak ditemukan.');
            return;
        }

        $this->hitungRingkasan($data);

        if ($this->checkEmrUGDStatus($rjNo)) {
            $this->isFormLocked = true;
        }

        $this->dispatch('open-modal', name: 'modul-dokumen-ugd');
        // Anak memuat datanya sendiri di mount dari prop rjNo (isi modal dibungkus @if($rjNo)),
        // jadi tidak perlu lagi memancarkan open-rm-suket-ugd / form-trf-ugd-ri / form-penjaminan.
    }

    public function closeModal(): void
    {
        $this->resetValidation();
        $this->resetForm();
        $this->dispatch('close-modal', name: 'modul-dokumen-ugd');
    }

    public function save(): void
    {
        // General Consent, Inform Consent, dan Form Penjaminan punya tombol simpan sendiri
    }

    #[On('refresh-modul-dokumen-ugd-data')]
    public function refreshDataDaftarUGD(int $rjNo): void
    {
        if ($this->rjNo !== $rjNo) {
            return;
        }

        $sebelum = $this->all();
        $data = $this->findDataUGD($rjNo);
        if ($data) {
            $this->hitungRingkasan($data);
        }

        // Angka tab tidak berubah (mis. menyimpan ulang draft) — tidak perlu menggambar ulang.
        if ($sebelum === $this->all()) {
            $this->skipRender();
        }
    }

    protected function resetForm(): void
    {
        $this->tabAwal = 'general-consent';
        $this->reset(['rjNo', 'jumlahDokumen']);
        $this->resetVersion();
        $this->isFormLocked = false;
    }
};
?>

<div>
    <x-modal name="modul-dokumen-ugd" size="full" height="full" focusable>
        {{-- Anak hanya di-mount saat ada pasien: tertutup = nol komponen, buka = mount sekali (baca CLOB
             dari prop rjNo di mount masing-masing), tutup = dihapus. Tidak ada event open-rm-* lagi. --}}
        @if ($rjNo)
        <div class="flex flex-col min-h-full" wire:key="{{ $this->renderKey('modal', [$rjNo ?? 'new']) }}">

            <x-modul-dokumen.header judul="Modul Dokumen"
                ikon="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"
                jalur="UGD" :readOnly="$isFormLocked">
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
                        <livewire:pages::transaksi.ugd.display-pasien-ugd.display-pasien-ugd :rjNo="$rjNo"
                            wire:key="modul-dokumen-display-pasien-ugd-header-{{ $rjNo }}" />
                    </div>

                    {{-- Surat Kematian sengaja selalu tersedia tanpa memeriksa status pasien (keputusan user
                         2026-12-17): pengisiannya diatur lewat alur kerja, bukan dikunci sistem. --}}

                    {{-- Panel: Surat Keterangan --}}
                    <div x-show="activeTab === 'suket'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.suket-ugd.rm-suket-ugd-actions
                            :rjNo="$rjNo" wire:key="suket-ugd-{{ $rjNo }}" />
                    </div>

                    {{-- Panel: Edukasi Terintegrasi --}}
                    <div x-show="activeTab === 'edukasi-terintegrasi'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.edukasi-terintegrasi-ugd.rm-edukasi-terintegrasi-ugd-actions
                            :rjNo="$rjNo" :disabled="$isFormLocked"
                            wire:key="edukasi-terintegrasi-ugd-{{ $rjNo ?? 'init' }}" />
                    </div>

                    {{-- Panel: Surat Permintaan Rawat Inap --}}
                    <div x-show="activeTab === 'permintaan-rawat-inap'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.permintaan-rawat-inap-ugd.rm-permintaan-rawat-inap-ugd-actions
                            :rjNo="$rjNo" :disabled="$isFormLocked"
                            wire:key="permintaan-rawat-inap-ugd-{{ $rjNo ?? 'init' }}" />
                    </div>

                    {{-- Panel: Form Transfer UGD → RI --}}
                    <div x-show="activeTab === 'trf-ri'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.form-trf-ugd-ri.rm-form-trf-ugd-ri-actions
                            :rjNo="$rjNo" wire:key="form-trf-ugd-ri-{{ $rjNo }}" />
                    </div>

                    {{-- Panel: General Consent --}}
                    <div x-show="activeTab === 'general-consent'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.general-consent-ugd.rm-general-consent-ugd-actions
                            :rjNo="$rjNo" :disabled="$isFormLocked"
                            wire:key="general-consent-ugd-{{ $rjNo ?? 'init' }}" />
                    </div>

                    {{-- Panel: Inform Consent --}}
                    <div x-show="activeTab === 'inform-consent'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.inform-consent-ugd.rm-inform-consent-ugd-actions
                            :rjNo="$rjNo" :disabled="$isFormLocked"
                            wire:key="inform-consent-ugd-{{ $rjNo ?? 'init' }}" />
                    </div>

                    {{-- Panel: Form Penjaminan & Orientasi Kamar --}}
                    <div x-show="activeTab === 'form-penjaminan'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.form-penjaminan-ugd.rm-form-penjaminan-ugd-actions
                            :rjNo="$rjNo" wire:key="form-penjaminan-ugd-{{ $rjNo }}" />
                    </div>

                    {{-- Panel: Penundaan Pelayanan --}}
                    <div x-show="activeTab === 'penundaan-pelayanan'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.penundaan-pelayanan-ugd.rm-penundaan-pelayanan-ugd-actions
                            :rjNo="$rjNo" :disabled="$isFormLocked"
                            wire:key="penundaan-pelayanan-ugd-{{ $rjNo ?? 'init' }}" />
                    </div>

                    {{-- Panel: Penolakan Pengobatan / Obat Tertentu --}}
                    <div x-show="activeTab === 'penolakan-obat'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.penolakan-obat-ugd.rm-penolakan-obat-ugd-actions
                            :rjNo="$rjNo" :disabled="$isFormLocked"
                            wire:key="penolakan-obat-ugd-{{ $rjNo ?? 'init' }}" />
                    </div>

                    {{-- TAB: PENOLAKAN TINDAKAN RESUSITASI (DNR) --}}
                    <div x-show="activeTab === 'penolakan-resusitasi'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.penolakan-resusitasi-ugd.rm-penolakan-resusitasi-ugd-actions
                            :rjNo="$rjNo" :disabled="$isFormLocked"
                            wire:key="penolakan-resusitasi-ugd-{{ $rjNo ?? 'init' }}" />
                    </div>

                    {{-- Panel: Pulang Atas Permintaan Sendiri --}}
                    <div x-show="activeTab === 'pulangAps'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.pulang-aps-ugd.rm-pulang-aps-ugd-actions
                            :rjNo="$rjNo" :disabled="$isFormLocked"
                            wire:key="pulang-aps-ugd-{{ $rjNo ?? 'init' }}" />
                    </div>

                    {{-- Panel: Permintaan Second Opinion --}}
                    <div x-show="activeTab === 'secondOpinion'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.second-opinion-ugd.rm-second-opinion-ugd-actions
                            :rjNo="$rjNo" :disabled="$isFormLocked"
                            wire:key="second-opinion-ugd-{{ $rjNo ?? 'init' }}" />
                    </div>

                    {{-- Panel: Pelayanan Bedah — 8 form operasi (pola sama dengan EMR RI). --}}
                    <div x-show="activeTab === 'pelayanan-bedah'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.pelayanan-bedah-ugd.rm-pelayanan-bedah-ugd-actions
                            :rjNo="$rjNo" :disabled="$isFormLocked"
                            wire:key="pelayanan-bedah-ugd-{{ $rjNo ?? 'init' }}" />
                    </div>

                    {{-- Panel: VK / Kebidanan — 12 dokumen obstetri, ginekologi & neonatal (pola sama dengan EMR RI). --}}
                    <div x-show="activeTab === 'vk-kebidanan'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.vk-kebidanan-ugd.rm-vk-kebidanan-ugd-actions
                            :rjNo="$rjNo" :disabled="$isFormLocked"
                            wire:key="vk-kebidanan-ugd-{{ $rjNo ?? 'init' }}" />
                    </div>

                    {{-- Panel: Pelaporan Efek Samping Obat (RM 37) --}}
                    <div x-show="activeTab === 'pelaporan-eso'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.pelaporan-eso-ugd.rm-pelaporan-eso-ugd-actions
                            :rjNo="$rjNo" :disabled="$isFormLocked"
                            wire:key="pelaporan-eso-ugd-{{ $rjNo ?? 'init' }}" />
                    </div>

                    {{-- Panel: Laporan Reaksi Transfusi Darah --}}
                    <div x-show="activeTab === 'reaksi-transfusi'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.reaksi-transfusi-ugd.rm-reaksi-transfusi-ugd-actions
                            :rjNo="$rjNo" :disabled="$isFormLocked"
                            wire:key="reaksi-transfusi-ugd-{{ $rjNo ?? 'init' }}" />
                    </div>

                    <div x-show="activeTab === 'akhir-hayat'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.akhir-hayat-ugd.rm-akhir-hayat-ugd-actions
                            :rjNo="$rjNo" :disabled="$isFormLocked"
                            wire:key="akhir-hayat-ugd-{{ $rjNo ?? 'init' }}" />
                    </div>

                    {{-- Panel: Berkas Scan Luar --}}
                    <div x-show="activeTab === 'berkas-luar'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.berkas-luar-ugd.rm-berkas-luar-ugd-actions
                            :rjNo="$rjNo" :disabled="$isFormLocked"
                            wire:key="berkas-luar-ugd-{{ $rjNo ?? 'init' }}" />
                    </div>

                    {{-- Panel: Surat Keterangan Kematian --}}
                    <div x-show="activeTab === 'surat-kematian'" x-transition.opacity.duration.300ms>
                        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.surat-kematian-ugd.rm-surat-kematian-ugd-actions
                            :rjNo="$rjNo" :disabled="$isFormLocked"
                            wire:key="surat-kematian-ugd-{{ $rjNo ?? 'init' }}" />
                    </div>
                </div>
            </div>

            {{-- FOOTER --}}
            <div
                class="sticky bottom-0 z-10 px-6 py-2.5 border-t bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex justify-end gap-3">
                    <x-secondary-button wire:click="closeModal"><x-ikon nama="batal" /> Tutup</x-secondary-button>
                    {{-- @if (!$isFormLocked)
                        <x-primary-button wire:click.prevent="save()" class="min-w-[120px]"
                            wire:loading.attr="disabled">
                            <span wire:loading.remove>
                                <x-ikon nama="simpan" class="inline mr-1 -ml-1" />
                                Simpan
                            </span>
                            <span wire:loading><x-loading /> Menyimpan...</span>
                        </x-primary-button>
                    @endif --}}
                </div>
            </div>

        </div>
        @endif
    </x-modal>
</div>
