<?php
// resources/views/pages/transaksi/ri/emr-ri/modul-dokumen/pelayanan-bedah-ri/rm-pelayanan-bedah-ri-actions.blade.php
//
// Umbrella "Pelayanan Bedah (PAB)" — wadah sub-navigasi form bedah/anestesi RI.
// Urutan sub-nav mengikuti alur episode bedah: pra-operasi → operasi → pasca-operasi.
// Tambahkan form berikutnya sebagai entri baru pada array $subForms (posisi fase sesuai).

use Livewire\Component;

new class extends Component {
    public ?string $riHdrNo = null;
    public bool $disabled = false;

    public function mount(?string $riHdrNo = null, bool $disabled = false): void
    {
        $this->riHdrNo = $riHdrNo ?: null;
        $this->disabled = $disabled;
    }
};
?>

@php
    // Definisi sub-nav (urut kronologis). icon = path SVG. step/pengisi dipakai panduan.
    $subForms = [
        ['key' => 'pengkajianPreOp', 'label' => 'Pengkajian Pre Operasi', 'fase' => 'Pra-operasi', 'pengisi' => 'Perawat ruangan + Perawat OK + Operator', 'ket' => 'Persiapan pasien (puasa/cukur/premedikasi), penandaan lokasi (site marking) & serah-terima ke OK — kunci = TTD 3 pihak', 'icon' => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4'],
        ['key' => 'praAnestesi', 'label' => 'Pengkajian Pra Anestesi', 'fase' => 'Pra-operasi', 'pengisi' => 'Dokter anestesi', 'ket' => 'Anamnese, jalan nafas (Mallampati), status ASA, rencana teknik anestesi', 'icon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
        ['key' => 'praInduksi', 'label' => 'Asesmen Pra Induksi', 'fase' => 'Pra-induksi', 'pengisi' => 'Dokter anestesi', 'ket' => 'Re-cek kondisi terkini sesaat sebelum induksi + obat pre-medikasi', 'icon' => 'M13 10V3L4 14h7v7l9-11h-7z'],
        ['key' => 'surgicalSafetyChecklist', 'label' => 'Surgical Safety Checklist', 'fase' => 'Pra-insisi', 'pengisi' => 'Dokter Anestesi + Perawat Instrumen + Operator', 'ket' => 'WHO SSC: Sign In, Time Out, Sign Out — terkunci otomatis setelah 3 TTD lengkap', 'icon' => 'M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z'],
        ['key' => 'laporanOperasi', 'label' => 'Laporan Operasi (DPJP)', 'fase' => 'Pasca-operasi', 'pengisi' => 'dr. Operator', 'ket' => 'Isi LENGKAP segera setelah operasi, sebelum pasien dipindah ke ruang lain', 'icon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
        ['key' => 'laporanAnestesi', 'label' => 'Laporan Anestesi', 'fase' => 'Pasca-operasi', 'pengisi' => 'Ahli anestesiologi', 'ket' => 'Teknik anestesi, monitoring sistem organ, masalah & keadaan akhir', 'icon' => 'M3 12h4l2 5 4-10 2 5h6'],
        ['key' => 'pascaAnestesi', 'label' => 'Monitoring Pasca Anestesi', 'fase' => 'Pasca-operasi', 'pengisi' => 'Petugas Recovery Room', 'ket' => 'Skor Aldrete (umum) / Bromage (regional-spinal), nyeri, rekomendasi pindah', 'icon' => 'M3 12h4l2 5 4-10 2 5h6'],
        ['key' => 'instruksiPascaBedah', 'label' => 'Instruksi Pasca Bedah', 'fase' => 'Pasca-operasi', 'pengisi' => 'Ahli anestesiologi', 'ket' => 'Penanganan nyeri/mual, antibiotik, obat, minum, infus, monitor tanda vital', 'icon' => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01'],
    ];
@endphp

<x-modul-dokumen.kelompok-formulir :menu="false" :formulir="$subForms" alur="alur episode bedah">
    <x-slot:caraIsi>
        <li>Pilih form di menu kiri, lalu klik <b>Isi Formulir Baru</b>.</li>
        <li>Isi kolom bertanda <b>*</b> (wajib). Untuk tanggal/jam, klik tombol <b>jam</b> agar terisi waktu sekarang.</li>
        <li>Bubuhkan <b>Tanda Tangan</b> (tombol "TTD sebagai …") — otomatis mengambil nama & TTD user yang login. Pengkajian Pre Operasi butuh TTD 3 pihak (Perawat Ruangan, Perawat Kamar Bedah, Dokter Operator) dan terkunci otomatis saat ketiganya lengkap.</li>
        <li>Klik <b>Simpan</b>. Satu pasien bisa punya lebih dari satu entri (mis. operasi berulang).</li>
        <li>Entri tersimpan bisa di-<b>Cetak</b> (PDF) atau <b>Hapus</b> dari tabel di kartunya.</li>
        <li>Jika EMR sudah <b>terkunci</b> (Read Only), form hanya bisa dilihat & dicetak, tidak bisa diubah.</li>
    </x-slot:caraIsi>

    {{-- ① PRA-OPERASI ───────────────────────────────────────── --}}

    {{-- Pengkajian Pre Operasi (keperawatan) --}}
    <div x-show="subTab === 'pengkajianPreOp'" x-transition.opacity.duration.200ms>
        <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.pengkajian-pre-op-ri.rm-pengkajian-pre-op-ri-actions
            :riHdrNo="$riHdrNo" :disabled="$disabled"
            wire:key="pengkajian-pre-op-ri-{{ $riHdrNo ?? 'init' }}" />
    </div>

    {{-- Pengkajian Pra Anestesi --}}
    <div x-show="subTab === 'praAnestesi'" x-transition.opacity.duration.200ms style="display:none">
        <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.pra-anestesi-ri.rm-pra-anestesi-ri-actions
            :riHdrNo="$riHdrNo" :disabled="$disabled"
            wire:key="pra-anestesi-ri-{{ $riHdrNo ?? 'init' }}" />
    </div>

    {{-- Asesmen Pra Induksi --}}
    <div x-show="subTab === 'praInduksi'" x-transition.opacity.duration.200ms style="display:none">
        <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.pra-induksi-ri.rm-pra-induksi-ri-actions
            :riHdrNo="$riHdrNo" :disabled="$disabled"
            wire:key="pra-induksi-ri-{{ $riHdrNo ?? 'init' }}" />
    </div>

    {{-- Surgical Safety Checklist --}}
    <div x-show="subTab === 'surgicalSafetyChecklist'" x-transition.opacity.duration.200ms style="display:none">
        <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.surgical-safety-checklist-ri.rm-surgical-safety-checklist-ri-actions
            :riHdrNo="$riHdrNo" :disabled="$disabled"
            wire:key="surgical-safety-checklist-ri-{{ $riHdrNo ?? 'init' }}" />
    </div>

    {{-- ② / ③ OPERASI & PASCA-OPERASI ────────────────────────── --}}

    {{-- Laporan Operasi (DPJP) --}}
    <div x-show="subTab === 'laporanOperasi'" x-transition.opacity.duration.200ms style="display:none">
        <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.laporan-operasi-ri.rm-laporan-operasi-ri-actions
            :riHdrNo="$riHdrNo" :disabled="$disabled"
            wire:key="laporan-operasi-ri-{{ $riHdrNo ?? 'init' }}" />
    </div>

    {{-- Laporan Anestesi --}}
    <div x-show="subTab === 'laporanAnestesi'" x-transition.opacity.duration.200ms style="display:none">
        <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.laporan-anestesi-ri.rm-laporan-anestesi-ri-actions
            :riHdrNo="$riHdrNo" :disabled="$disabled"
            wire:key="laporan-anestesi-ri-{{ $riHdrNo ?? 'init' }}" />
    </div>

    {{-- Monitoring Pasca Anestesi --}}
    <div x-show="subTab === 'pascaAnestesi'" x-transition.opacity.duration.200ms style="display:none">
        <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.pasca-anestesi-ri.rm-pasca-anestesi-ri-actions
            :riHdrNo="$riHdrNo" :disabled="$disabled"
            wire:key="pasca-anestesi-ri-{{ $riHdrNo ?? 'init' }}" />
    </div>

    {{-- Instruksi Pasca Bedah --}}
    <div x-show="subTab === 'instruksiPascaBedah'" x-transition.opacity.duration.200ms style="display:none">
        <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.instruksi-pasca-bedah-ri.rm-instruksi-pasca-bedah-ri-actions
            :riHdrNo="$riHdrNo" :disabled="$disabled"
            wire:key="instruksi-pasca-bedah-ri-{{ $riHdrNo ?? 'init' }}" />
    </div>
</x-modul-dokumen.kelompok-formulir>
