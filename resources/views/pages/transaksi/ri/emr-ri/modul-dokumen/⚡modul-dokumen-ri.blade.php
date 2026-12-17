<?php
// resources/views/pages/transaksi/ri/emr-ri/modul-dokumen/rm-modul-dokumen-ri-actions.blade.php

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\On;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Support\BerkasLuar;

new class extends Component {
    use EmrRITrait, WithRenderVersioningTrait;

    public bool $isFormLocked = false;
    public ?string $riHdrNo = null;
    /**
     * Jumlah entri per dokumen (key menu => jumlah) — RINGKASAN, bukan isinya. Hub perlu tahu
     * keadaan SEMUA dokumen untuk menyalakan badge di menu.
     */
    public array $jumlahDokumen = [];

    /**
     * Susunan menu kiri: kelompok urut alur perawatan, dokumen urut pemakaian. 'node' = simpul JSON
     * entrinya. Kelompok ber-'tab' membuka panel bersama; key dokumennya = subTab di panel itu
     * (sama dengan 'key' di $subForms modulnya).
     */
    private function menuDokumen(): array
    {
        $menu = [
            ['nama' => 'Persetujuan & Penolakan', 'dokumen' => [
                ['key' => 'generalConsent', 'label' => 'General Consent', 'cari' => 'persetujuan umum', 'ikon' => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4'],
                ['key' => 'informConsent', 'label' => 'Inform Consent', 'node' => 'informConsentPasienRI', 'cari' => 'persetujuan tindakan', 'ikon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
                ['key' => 'secondOpinion', 'label' => 'Second Opinion', 'node' => 'secondOpinionRI', 'ikon' => 'M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z'],
                ['key' => 'penundaanPelayanan', 'label' => 'Penundaan Pelayanan', 'node' => 'penundaanPelayananRI', 'ikon' => 'M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z'],
                ['key' => 'penolakanObat', 'label' => 'Penolakan Obat', 'node' => 'penolakanObatRI', 'ikon' => 'M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728A9 9 0 015.636 5.636m12.728 12.728L5.636 5.636'],
                ['key' => 'penolakanResusitasi', 'label' => 'Penolakan Resusitasi (DNR)', 'node' => 'penolakanResusitasiRI', 'ikon' => 'M4.318 6.318a4.5 4.5 0 000 6.364L12 20.364l7.682-7.682a4.5 4.5 0 00-6.364-6.364L12 7.636l-1.318-1.318a4.5 4.5 0 00-6.364 0z'],
                ['key' => 'pulangAps', 'label' => 'Pulang APS', 'node' => 'pulangApsRI', 'cari' => 'atas permintaan sendiri paksa', 'ikon' => 'M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6'],
            ]],
            ['nama' => 'Pelayanan', 'dokumen' => [
                ['key' => 'edukasiTerintegrasi', 'label' => 'Edukasi Terintegrasi', 'node' => 'edukasiPasienTerintegrasi', 'ikon' => 'M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z'],
                ['key' => 'caseManager', 'label' => 'Case Manager (MPP)', 'ikon' => 'M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z'],
                ['key' => 'pindahRuang', 'label' => 'Pindah Antar Ruang', 'node' => 'formPindahAntarRuangRI', 'cari' => 'transfer', 'ikon' => 'M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4'],
                ['key' => 'permintaanKerohanian', 'label' => 'Kerohanian', 'node' => 'permintaanKerohanianRI', 'cari' => 'rohaniwan', 'ikon' => 'M5 3v4M3 5h4M6 17v4m-2-2h4m5-16l2.286 6.857L21 12l-5.714 2.143L13 21l-2.286-6.857L5 12l5.714-2.143L13 3z'],
                ['key' => 'akhirHayat', 'label' => 'Akhir Hayat', 'node' => 'pengkajianAkhirHayatRI', 'ikon' => 'M4.318 6.318a4.5 4.5 0 000 6.364L12 20.364l7.682-7.682a4.5 4.5 0 00-6.364-6.364L12 7.636l-1.318-1.318a4.5 4.5 0 00-6.364 0z'],
                ['key' => 'suratKematian', 'label' => 'Surat Kematian', 'ikon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
            ]],
            ['nama' => 'Darah & Obat', 'dokumen' => [
                ['key' => 'permintaanDarah', 'label' => 'Permintaan Darah', 'node' => 'permintaanDarahRI', 'ikon' => 'M12 3l5.5 6.5a5.5 5.5 0 11-11 0L12 3z'],
                ['key' => 'reaksiTransfusi', 'label' => 'Reaksi Transfusi', 'node' => 'reaksiTransfusiRI', 'ikon' => 'M12 3l5.5 6.5a5.5 5.5 0 11-11 0L12 3z'],
                ['key' => 'pelaporanEso', 'label' => 'Pelaporan ESO', 'node' => 'pelaporanEsoRI', 'cari' => 'efek samping obat', 'ikon' => 'M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z'],
            ]],
            ['nama' => 'Pelayanan Bedah', 'tab' => 'pelayananBedah', 'tertutup' => true, 'dokumen' => [
                ['key' => 'pengkajianPreOp', 'label' => 'Pengkajian Pre Operasi', 'node' => 'pengkajianPreOpRI', 'cari' => 'pre op', 'ikon' => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4'],
                ['key' => 'praAnestesi', 'label' => 'Pengkajian Pra Anestesi', 'node' => 'praAnestesiRI', 'ikon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
                ['key' => 'praInduksi', 'label' => 'Asesmen Pra Induksi', 'node' => 'praInduksiRI', 'ikon' => 'M13 10V3L4 14h7v7l9-11h-7z'],
                ['key' => 'surgicalSafetyChecklist', 'label' => 'Surgical Safety Checklist', 'node' => 'surgicalSafetyChecklistRI', 'cari' => 'ssc', 'ikon' => 'M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z'],
                ['key' => 'laporanOperasi', 'label' => 'Laporan Operasi (DPJP)', 'node' => 'laporanOperasiRI', 'ikon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
                ['key' => 'laporanAnestesi', 'label' => 'Laporan Anestesi', 'node' => 'laporanAnestesiRI', 'ikon' => 'M3 12h4l2 5 4-10 2 5h6'],
                ['key' => 'pascaAnestesi', 'label' => 'Monitoring Pasca Anestesi', 'node' => 'pascaAnestesiRI', 'ikon' => 'M3 12h4l2 5 4-10 2 5h6'],
                ['key' => 'instruksiPascaBedah', 'label' => 'Instruksi Pasca Bedah', 'node' => 'instruksiPascaBedahRI', 'ikon' => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01'],
            ]],
            ['nama' => 'VK / Kebidanan', 'tab' => 'vkKebidanan', 'tertutup' => true, 'dokumen' => [
                ['key' => 'pengkajianObstetri', 'label' => 'Pengkajian Awal Obstetri', 'node' => 'pengkajianAwalObstetriRI', 'ikon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
                ['key' => 'riwayatObstetri', 'label' => 'Riwayat Obstetri', 'node' => 'riwayatObstetriRI', 'ikon' => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2'],
                ['key' => 'observasiPersalinan', 'label' => 'Observasi Persalinan', 'node' => 'observasiPersalinanRI', 'ikon' => 'M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z'],
                ['key' => 'laporanPersalinan', 'label' => 'Laporan Tindakan Persalinan', 'node' => 'laporanPersalinanRI', 'ikon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
                ['key' => 'kriteriaRobson', 'label' => 'Kriteria Robson', 'node' => 'kriteriaRobsonRI', 'ikon' => 'M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z'],
                ['key' => 'indikatorSc', 'label' => 'Indikator Proses SC', 'node' => 'indikatorScRI', 'cari' => 'sesar', 'ikon' => 'M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z'],
                ['key' => 'observasiNifas', 'label' => 'Observasi Nifas', 'node' => 'observasiNifasRI', 'ikon' => 'M4.318 6.318a4.5 4.5 0 000 6.364L12 20.364l7.682-7.682a4.5 4.5 0 00-6.364-6.364L12 7.636l-1.318-1.318a4.5 4.5 0 00-6.364 0z'],
                ['key' => 'pengkajianGinekologi', 'label' => 'Pengkajian Awal Ginekologi', 'node' => 'pengkajianAwalGinekologiRI', 'ikon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
                ['key' => 'pengkajianBayi', 'label' => 'Pengkajian Awal Bayi', 'node' => 'pengkajianAwalBayiRI', 'ikon' => 'M12 14l9-5-9-5-9 5 9 5zm0 0l6.16-3.422a12.083 12.083 0 01.665 6.479A11.952 11.952 0 0012 20.055a11.952 11.952 0 00-6.824-2.998 12.078 12.078 0 01.665-6.479L12 14z'],
                ['key' => 'pengkajianNeonatalPerawat', 'label' => 'Pengkajian Keperawatan Neonatal', 'node' => 'pengkajianNeonatalPerawatRI', 'ikon' => 'M12 14l9-5-9-5-9 5 9 5zm0 0l6.16-3.422a12.083 12.083 0 01.665 6.479A11.952 11.952 0 0012 20.055a11.952 11.952 0 00-6.824-2.998 12.078 12.078 0 01.665-6.479L12 14z'],
                ['key' => 'identifikasiBayi', 'label' => 'Identifikasi Bayi', 'node' => 'identifikasiBayiRI', 'ikon' => 'M12 14l9-5-9-5-9 5 9 5zm0 0l6.16-3.422a12.083 12.083 0 01.665 6.479A11.952 11.952 0 0012 20.055a11.952 11.952 0 00-6.824-2.998 12.078 12.078 0 01.665-6.479L12 14z'],
                ['key' => 'catatanTerapiNeonatal', 'label' => 'Catatan Terapi & Perencanaan', 'node' => 'catatanTerapiNeonatalRI', 'ikon' => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2'],
            ]],
            ['nama' => 'Surveilans HAIs', 'tab' => 'surveilansHais', 'tertutup' => true, 'dokumen' => [
                ['key' => 'plebitis', 'label' => 'IADP & Plebitis', 'node' => 'surveilansPlebitisRI', 'ikon' => 'M12 3l5.5 6.5a5.5 5.5 0 11-11 0L12 3z'],
                ['key' => 'isk', 'label' => 'Infeksi Saluran Kemih', 'node' => 'surveilansIskRI', 'cari' => 'isk', 'ikon' => 'M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z'],
                ['key' => 'vap', 'label' => 'Pneumonia Ventilator', 'node' => 'surveilansVapRI', 'cari' => 'vap', 'ikon' => 'M3 12h4l2 5 4-10 2 5h6'],
                ['key' => 'hap', 'label' => 'Pneumonia Non-Ventilator', 'node' => 'surveilansHapRI', 'cari' => 'hap', 'ikon' => 'M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253'],
                ['key' => 'ilo', 'label' => 'Infeksi Luka Operasi', 'node' => 'surveilansIloRI', 'cari' => 'ilo', 'ikon' => 'M13 10V3L4 14h7v7l9-11h-7z'],
            ]],
            ['nama' => 'Berkas', 'dokumen' => [
                ['key' => 'berkasLuar', 'label' => 'Berkas Scan Luar', 'ikon' => 'M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12'],
            ]],
        ];

        if (!auth()->user()?->can('ri.caseManager')) {
            $menu[1]['dokumen'] = array_values(array_filter($menu[1]['dokumen'], fn($dokumen) => $dokumen['key'] !== 'caseManager'));
        }

        return $menu;
    }

    /** Dokumen dibaca sebagai variabel LOKAL, diperas jadi jumlah entri, lalu dilepas. */
    private function hitungRingkasan(array $data): void
    {
        $this->jumlahDokumen = collect($this->menuDokumen())->pluck('dokumen')->flatten(1)
            ->mapWithKeys(fn($dokumen) => [$dokumen['key'] => match ($dokumen['key']) {
                'generalConsent' => empty($data['generalConsentPasienRI']['signature']) ? 0 : 1,
                'suratKematian' => empty($data['suratKematianRI']['isFinal']) ? 0 : 1,
                'caseManager' => count($data['formMPP']['formA'] ?? []) + count($data['formMPP']['formB'] ?? []),
                'berkasLuar' => count($data[BerkasLuar::NODE['RI']] ?? []),
                default => count($data[$dokumen['node']] ?? []),
            }])->all();
    }

    /**
     * Tab yang langsung terbuka. Default General Consent (perilaku lama).
     * Pemanggil dari luar EMR boleh meminta tab tertentu — mis. modul Kamar
     * Operasi membuka langsung ke 'pelayananBedah' supaya petugas OK tidak
     * perlu menyusuri tab dulu.
     */
    public string $tabAwal = 'generalConsent';

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-modul-dokumen-ri'];

    /** Tab yang boleh diminta pemanggil lewat event open(). */
    private const TAB_BOLEH = ['generalConsent', 'informConsent', 'pelayananBedah', 'vkKebidanan', 'surveilansHais', 'berkasLuar'];

    public function mount(): void
    {
        $this->registerAreas(['modal-modul-dokumen-ri']);
    }

    #[On('emr-ri.modul-dokumen.open')]
    #[Authorize('pintu.emr-ri.modul-dokumen.open')]
    public function open(string $riHdrNo, string $tab = 'generalConsent'): void
    {
        if (empty($riHdrNo)) {
            return;
        }

        $this->riHdrNo = $riHdrNo;
        $this->resetForm();
        $this->resetValidation();

        // SESUDAH resetForm — fungsi itu mengembalikan tabAwal ke default,
        // jadi menaruhnya di atas membuat permintaan tab pemanggil terhapus.
        // Whitelist: nilai tak dikenal jangan membuat modal terbuka tanpa tab aktif.
        $this->tabAwal = in_array($tab, self::TAB_BOLEH, true) ? $tab : 'generalConsent';

        $data = $this->findDataRI($riHdrNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data RI tidak ditemukan.');
            return;
        }

        $this->hitungRingkasan($data);
        $this->isFormLocked = $this->checkEmrRIStatus($riHdrNo);

        $this->incrementVersion('modal-modul-dokumen-ri');

        $this->dispatch('open-modal', name: 'modul-dokumen-ri'); // ← WAJIB ada ini
    }

    /** Penanda tab disegarkan saat anak mengubah datanya (Berkas Scan Luar: upload/hapus). */
    #[On('refresh-modul-dokumen-ri-data')]
    public function refreshDataDaftarRI(string $riHdrNo): void
    {
        if ($this->riHdrNo !== $riHdrNo) {
            return;
        }

        $sebelum = $this->all();
        $data = $this->findDataRI($riHdrNo);
        if ($data) {
            $this->hitungRingkasan($data);
        }

        // Angka tab tidak berubah (mis. menyimpan ulang draft) — tidak perlu menggambar ulang.
        if ($sebelum === $this->all()) {
            $this->skipRender();
        }
    }

    public function closeModal(): void
    {
        $this->resetValidation();
        $this->resetForm();
        // Kosongkan penanda supaya guard if($riHdrNo) di template menghapus isi modal (anak ikut hilang).
        // Tidak di resetForm(): open() memanggil resetForm() SESUDAH mengisi riHdrNo.
        $this->riHdrNo = null;
        $this->dispatch('close-modal', name: 'modul-dokumen-ri');
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->tabAwal = 'generalConsent';
        $this->reset('jumlahDokumen');
    }
};
?>

<div>
    <x-modal name="modul-dokumen-ri" size="full" height="full" focusable>
        {{-- Isi modal hanya di-mount saat ada pasien: tertutup = nol komponen, buka = mount sekali
             (anak memuat datanya dari prop), tutup = dihapus tanpa mount ulang. --}}
        @if ($riHdrNo)
        <div class="flex flex-col min-h-full"
            wire:key="{{ $this->renderKey('modal-modul-dokumen-ri', [$riHdrNo ?? 'new']) }}">

            <x-modul-dokumen.header judul="Modul Dokumen"
                ikon="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"
                jalur="RI" :readOnly="$isFormLocked">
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
                    <livewire:pages::transaksi.ri.display-pasien-ri.display-pasien-ri :riHdrNo="$riHdrNo"
                        wire:key="modul-dokumen-display-pasien-ri-header-{{ $riHdrNo }}" />
                </div>

                {{-- Surat Kematian sengaja selalu tersedia tanpa memeriksa status pasien (keputusan user
                     2026-12-17): pengisiannya diatur lewat alur kerja, bukan dikunci sistem. --}}
                {{-- DOKUMEN: SURAT KEMATIAN --}}
                <div x-show="activeTab === 'suratKematian'" x-transition.opacity.duration.200ms
                    style="display:none">
                    <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.surat-kematian-ri.rm-surat-kematian-ri-actions
                        :riHdrNo="$riHdrNo" :disabled="$isFormLocked"
                        wire:key="surat-kematian-ri-{{ $riHdrNo ?? 'init' }}" />
                </div>

                {{-- DOKUMEN: INFORM CONSENT --}}
                <div x-show="activeTab === 'informConsent'" x-transition.opacity.duration.200ms style="display:none">
                    <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.inform-consent-ri.rm-inform-consent-ri-actions
                        :riHdrNo="$riHdrNo" :disabled="$isFormLocked"
                        wire:key="inform-consent-ri-{{ $riHdrNo ?? 'init' }}" />
                </div>

                {{-- DOKUMEN: GENERAL CONSENT --}}
                <div x-show="activeTab === 'generalConsent'" x-transition.opacity.duration.200ms>
                    <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.general-consent-ri.rm-general-consent-ri-actions
                        :riHdrNo="$riHdrNo" :disabled="$isFormLocked"
                        wire:key="general-consent-ri-{{ $riHdrNo ?? 'init' }}" />
                </div>

                {{-- DOKUMEN: PENUNDAAN PELAYANAN --}}
                <div x-show="activeTab === 'penundaanPelayanan'" x-transition.opacity.duration.200ms
                    style="display:none">
                    <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.penundaan-pelayanan-ri.rm-penundaan-pelayanan-ri-actions
                        :riHdrNo="$riHdrNo" :disabled="$isFormLocked"
                        wire:key="penundaan-pelayanan-ri-{{ $riHdrNo ?? 'init' }}" />
                </div>

                {{-- DOKUMEN: SECOND OPINION --}}
                <div x-show="activeTab === 'secondOpinion'" x-transition.opacity.duration.200ms
                    style="display:none">
                    <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.second-opinion-ri.rm-second-opinion-ri-actions
                        :riHdrNo="$riHdrNo" :disabled="$isFormLocked"
                        wire:key="second-opinion-ri-{{ $riHdrNo ?? 'init' }}" />
                </div>

                {{-- DOKUMEN: PENGKAJIAN PASIEN MENJELANG AKHIR HAYAT (RM.RI.62) --}}
                <div x-show="activeTab === 'akhirHayat'" x-transition.opacity.duration.200ms style="display:none">
                    <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.akhir-hayat-ri.rm-akhir-hayat-ri-actions
                        :riHdrNo="$riHdrNo" :disabled="$isFormLocked"
                        wire:key="akhir-hayat-ri-{{ $riHdrNo ?? 'init' }}" />
                </div>

                {{-- DOKUMEN: PELAPORAN EFEK SAMPING OBAT (RM 37) --}}
                <div x-show="activeTab === 'pelaporanEso'" x-transition.opacity.duration.200ms style="display:none">
                    <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.pelaporan-eso-ri.rm-pelaporan-eso-ri-actions
                        :riHdrNo="$riHdrNo" :disabled="$isFormLocked"
                        wire:key="pelaporan-eso-ri-{{ $riHdrNo ?? 'init' }}" />
                </div>

                {{-- DOKUMEN: LAPORAN REAKSI TRANSFUSI DARAH --}}
                <div x-show="activeTab === 'reaksiTransfusi'" x-transition.opacity.duration.200ms style="display:none">
                    <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.reaksi-transfusi-ri.rm-reaksi-transfusi-ri-actions
                        :riHdrNo="$riHdrNo" :disabled="$isFormLocked"
                        wire:key="reaksi-transfusi-ri-{{ $riHdrNo ?? 'init' }}" />
                </div>

                {{-- DOKUMEN: PERMINTAAN KEROHANIAN --}}
                <div x-show="activeTab === 'permintaanKerohanian'" x-transition.opacity.duration.200ms
                    style="display:none">
                    <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.permintaan-kerohanian-ri.rm-permintaan-kerohanian-ri-actions
                        :riHdrNo="$riHdrNo" :disabled="$isFormLocked"
                        wire:key="permintaan-kerohanian-ri-{{ $riHdrNo ?? 'init' }}" />
                </div>

                {{-- DOKUMEN: PENOLAKAN PENGOBATAN / OBAT TERTENTU --}}
                <div x-show="activeTab === 'penolakanObat'" x-transition.opacity.duration.200ms
                    style="display:none">
                    <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.penolakan-obat-ri.rm-penolakan-obat-ri-actions
                        :riHdrNo="$riHdrNo" :disabled="$isFormLocked"
                        wire:key="penolakan-obat-ri-{{ $riHdrNo ?? 'init' }}" />
                </div>

                {{-- DOKUMEN: PENOLAKAN TINDAKAN RESUSITASI (DNR) --}}
                <div x-show="activeTab === 'penolakanResusitasi'" x-transition.opacity.duration.200ms
                    style="display:none">
                    <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.penolakan-resusitasi-ri.rm-penolakan-resusitasi-ri-actions
                        :riHdrNo="$riHdrNo" :disabled="$isFormLocked"
                        wire:key="penolakan-resusitasi-ri-{{ $riHdrNo ?? 'init' }}" />
                </div>

                {{-- DOKUMEN: PULANG ATAS PERMINTAAN SENDIRI (APS) --}}
                <div x-show="activeTab === 'pulangAps'" x-transition.opacity.duration.200ms
                    style="display:none">
                    <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.pulang-aps-ri.rm-pulang-aps-ri-actions
                        :riHdrNo="$riHdrNo" :disabled="$isFormLocked"
                        wire:key="pulang-aps-ri-{{ $riHdrNo ?? 'init' }}" />
                </div>

                {{-- DOKUMEN: FORMULIR PERMINTAAN DARAH (transfusi) --}}
                <div x-show="activeTab === 'permintaanDarah'" x-transition.opacity.duration.200ms style="display:none">
                    <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.permintaan-darah-ri.rm-permintaan-darah-ri-actions
                        :riHdrNo="$riHdrNo" :disabled="$isFormLocked"
                        wire:key="permintaan-darah-ri-{{ $riHdrNo ?? 'init' }}" />
                </div>

                {{-- DOKUMEN: CASE MANAGER --}}
                @can('ri.caseManager')
                    <div x-show="activeTab === 'caseManager'" x-transition.opacity.duration.200ms style="display:none">
                        <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.case-manager-ri.rm-case-manager-ri-actions
                            :riHdrNo="$riHdrNo" :disabled="$isFormLocked"
                            wire:key="case-manager-ri-{{ $riHdrNo ?? 'init' }}" />
                    </div>
                @endcan

                {{-- DOKUMEN: EDUKASI TERINTEGRASI (gabungan — termasuk entri form Edukasi Pasien lama) --}}
                <div x-show="activeTab === 'edukasiTerintegrasi'" x-transition.opacity.duration.200ms style="display:none">
                    <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.edukasi-terintegrasi-ri.rm-edukasi-terintegrasi-ri-actions
                        :riHdrNo="$riHdrNo" :disabled="$isFormLocked"
                        wire:key="edukasi-terintegrasi-ri-{{ $riHdrNo ?? 'init' }}" />
                </div>

                {{-- DOKUMEN: PINDAH ANTAR RUANG --}}
                <div x-show="activeTab === 'pindahRuang'" x-transition.opacity.duration.200ms
                    style="display:none">
                    <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.form-pindah-antar-ruang-ri.rm-form-pindah-antar-ruang-ri-actions
                        :riHdrNo="$riHdrNo" :disabled="$isFormLocked"
                        wire:key="form-pindah-ri-{{ $riHdrNo ?? 'init' }}" />
                </div>

                {{-- DOKUMEN: PELAYANAN BEDAH (PAB) --}}
                <div x-show="activeTab === 'pelayananBedah'" x-transition.opacity.duration.200ms
                    style="display:none">
                    <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.pelayanan-bedah-ri.rm-pelayanan-bedah-ri-actions
                        :riHdrNo="$riHdrNo" :disabled="$isFormLocked"
                        wire:key="pelayanan-bedah-ri-{{ $riHdrNo ?? 'init' }}" />
                </div>

                {{-- DOKUMEN: SURVEILANS HAIs (umbrella sub-tab per jenis infeksi) --}}
                <div x-show="activeTab === 'surveilansHais'" x-transition.opacity.duration.200ms style="display:none">
                    <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.surveilans-hais-ri.rm-surveilans-hais-ri-actions
                        :riHdrNo="$riHdrNo" :disabled="$isFormLocked"
                        wire:key="surveilans-hais-ri-{{ $riHdrNo ?? 'init' }}" />
                </div>

                {{-- DOKUMEN: VK / KEBIDANAN (umbrella sub-tab semua dokumen kebidanan) --}}
                <div x-show="activeTab === 'vkKebidanan'" x-transition.opacity.duration.200ms style="display:none">
                    <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.vk-kebidanan-ri.rm-vk-kebidanan-ri-actions
                        :riHdrNo="$riHdrNo" :disabled="$isFormLocked"
                        wire:key="vk-kebidanan-ri-{{ $riHdrNo ?? 'init' }}" />
                </div>

                {{-- DOKUMEN: BERKAS SCAN LUAR --}}
                <div x-show="activeTab === 'berkasLuar'" x-transition.opacity.duration.200ms style="display:none">
                    <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.berkas-luar-ri.rm-berkas-luar-ri-actions
                        :riHdrNo="$riHdrNo" :disabled="$isFormLocked"
                        wire:key="berkas-luar-ri-{{ $riHdrNo ?? 'init' }}" />
                </div>

                </div>
            </div>{{-- end body --}}

            {{-- FOOTER --}}
            <div
                class="sticky bottom-0 z-10 px-6 py-2.5 border-t bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex justify-end gap-3">
                    <x-secondary-button wire:click="closeModal"><x-ikon nama="batal" /> Tutup</x-secondary-button>
                </div>
            </div>

        </div>
        @endif
    </x-modal>
</div>
