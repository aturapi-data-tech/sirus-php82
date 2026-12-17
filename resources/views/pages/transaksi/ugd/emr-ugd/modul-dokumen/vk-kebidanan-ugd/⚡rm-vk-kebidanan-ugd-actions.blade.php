<?php
// resources/views/pages/transaksi/ugd/emr-ugd/modul-dokumen/vk-kebidanan-ugd/rm-vk-kebidanan-ugd-actions.blade.php
//
// Umbrella "VK / Kebidanan" — wadah sub-navigasi seluruh dokumen kebidanan UGD.
// Port dari RI (vk-kebidanan-ri): 12 dokumen yang sama, data di datadaftarugd_json (key …UGD).
// Urutan sub-nav mengikuti alur: Obstetri (kehamilan→bersalin→nifas) → Ginekologi → Neonatal.
// Tambah dokumen berikutnya sebagai entri baru pada array $subForms (posisi alur sesuai).

use Livewire\Component;

new class extends Component {
    public ?string $rjNo = null;
    public bool $disabled = false;

    public function mount(?string $rjNo = null, bool $disabled = false): void
    {
        $this->rjNo = $rjNo ?: null;
        $this->disabled = $disabled;
    }
};
?>

@php
    $iconDoc  = 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z';
    $iconTbl  = 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2';
    $iconChart = 'M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z';
    $iconCheck = 'M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z';
    $iconHeart = 'M4.318 6.318a4.5 4.5 0 000 6.364L12 20.364l7.682-7.682a4.5 4.5 0 00-6.364-6.364L12 7.636l-1.318-1.318a4.5 4.5 0 00-6.364 0z';
    $iconBaby  = 'M12 14l9-5-9-5-9 5 9 5zm0 0l6.16-3.422a12.083 12.083 0 01.665 6.479A11.952 11.952 0 0012 20.055a11.952 11.952 0 00-6.824-2.998 12.078 12.078 0 01.665-6.479L12 14z';

    // Definisi sub-nav (urut alur kebidanan). key = subTab. livewire di-include per key di bawah.
    $subForms = [
        ['key' => 'pengkajianObstetri', 'label' => 'Pengkajian Awal Obstetri', 'fase' => 'Obstetri', 'pengisi' => 'Bidan / Dokter', 'ket' => 'Identitas, status obstetri (G-P-A), riwayat persalinan, pemeriksaan dalam, skrining PP 1.2', 'icon' => $iconDoc],
        ['key' => 'riwayatObstetri', 'label' => 'Riwayat Obstetri', 'fase' => 'Obstetri', 'pengisi' => 'Bidan', 'ket' => 'Tabel riwayat kehamilan & persalinan yang lalu', 'icon' => $iconTbl],
        ['key' => 'observasiPersalinan', 'label' => 'Observasi Persalinan', 'fase' => 'Intranatal', 'pengisi' => 'Bidan', 'ket' => 'Pemantauan Kala I–II berulang (TD/N/RR/S/DJJ/His/EWS)', 'icon' => $iconChart],
        ['key' => 'laporanPersalinan', 'label' => 'Laporan Tindakan Persalinan', 'fase' => 'Intranatal', 'pengisi' => 'Dokter / Bidan', 'ket' => 'Partus, bayi, plasenta, perlukaan, Kala IV, IMD/rawat gabung', 'icon' => $iconDoc],
        ['key' => 'kriteriaRobson', 'label' => 'Kriteria Robson', 'fase' => 'Audit', 'pengisi' => 'Dokter / Bidan', 'ket' => 'Klasifikasi 10 kelompok Robson (WHO) — kelompok ditentukan otomatis dari variabel obstetri', 'icon' => $iconChart],
        ['key' => 'indikatorSc', 'label' => 'Indikator Proses SC', 'fase' => 'Audit', 'pengisi' => 'Dokter', 'ket' => 'Checklist mutu 15 indikator + klasifikasi + indikasi SC', 'icon' => $iconCheck],
        ['key' => 'observasiNifas', 'label' => 'Observasi Nifas', 'fase' => 'Postnatal', 'pengisi' => 'Bidan', 'ket' => 'Pemantauan masa nifas (TFU, lochia, laktasi, luka, EWS)', 'icon' => $iconHeart],
        ['key' => 'pengkajianGinekologi', 'label' => 'Pengkajian Awal Ginekologi', 'fase' => 'Ginekologi', 'pengisi' => 'Bidan / Dokter', 'ket' => 'Keluhan, riwayat haid/KB, pemeriksaan dalam (VT/RT/Inspeculo), diagnosa', 'icon' => $iconDoc],
        ['key' => 'pengkajianBayi', 'label' => 'Pengkajian Awal Bayi', 'fase' => 'Neonatal', 'pengisi' => 'Dokter', 'ket' => 'APGAR, pemeriksaan fisik, antropometri, diagnosa & rencana', 'icon' => $iconBaby],
        ['key' => 'pengkajianNeonatalPerawat', 'label' => 'Pengkajian Keperawatan Neonatal', 'fase' => 'Neonatal', 'pengisi' => 'Perawat / Bidan', 'ket' => 'Head-to-toe, review sistem B1–B6, skala nyeri NIPS, diagnosa keperawatan', 'icon' => $iconBaby],
        ['key' => 'identifikasiBayi', 'label' => 'Identifikasi Bayi', 'fase' => 'Neonatal', 'pengisi' => 'Perawat / Bidan', 'ket' => 'Gelang bayi, identitas ibu-bayi, serah-terima', 'icon' => $iconBaby],
        ['key' => 'catatanTerapiNeonatal', 'label' => 'Catatan Terapi & Perencanaan', 'fase' => 'Neonatal', 'pengisi' => 'Dokter / Perawat', 'ket' => 'Terapi dokter + perencanaan & tindakan keperawatan', 'icon' => $iconTbl],
    ];
@endphp

<x-modul-dokumen.kelompok-formulir :menu="false" :formulir="$subForms" alur="alur kebidanan">
    <x-slot:caraIsi>
        <li>Pilih form di menu kiri, lalu klik <b>Isi Formulir Baru</b>.</li>
        <li>Isi kolom wajib; untuk tanggal/jam gunakan tombol <b>jam</b> agar terisi waktu sekarang.</li>
        <li>Klik <b>Simpan Draft</b> untuk menyicil. Satu pasien bisa punya beberapa entri (mis. observasi berulang).</li>
        <li>Setelah lengkap, klik <b>TTD Saya</b> — entri ditandatangani atas nama Anda sekaligus <b>terkunci</b>.</li>
        <li>Entri terkunci bisa di-<b>Lihat</b> (read-only) & di-<b>Cetak</b> (PDF) dari tabel di kartunya.</li>
        <li>Salah TTD? <b>Buka Kunci</b> (bagi yang berwenang) mencabut TTD & mengembalikan entri ke Draft — tercatat di log rekam medis.</li>
        <li>Jika EMR sudah <b>terkunci</b> (Read Only), form hanya bisa dilihat & dicetak.</li>
    </x-slot:caraIsi>

    {{-- ══ KONTEN PER SUB-TAB ══ --}}

    {{-- ① OBSTETRI ─────────────────────────── --}}
    <div x-show="subTab === 'pengkajianObstetri'" x-transition.opacity.duration.200ms>
        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.pengkajian-awal-obstetri-ugd.rm-pengkajian-awal-obstetri-ugd-actions
            :rjNo="$rjNo" :disabled="$disabled" wire:key="vk-pengkajian-obstetri-{{ $rjNo ?? 'init' }}" />
    </div>
    <div x-show="subTab === 'riwayatObstetri'" x-transition.opacity.duration.200ms style="display:none">
        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.riwayat-obstetri-ugd.rm-riwayat-obstetri-ugd-actions
            :rjNo="$rjNo" :disabled="$disabled" wire:key="vk-riwayat-obstetri-{{ $rjNo ?? 'init' }}" />
    </div>
    <div x-show="subTab === 'observasiPersalinan'" x-transition.opacity.duration.200ms style="display:none">
        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.observasi-persalinan-ugd.rm-observasi-persalinan-ugd-actions
            :rjNo="$rjNo" :disabled="$disabled" wire:key="vk-observasi-persalinan-{{ $rjNo ?? 'init' }}" />
    </div>
    <div x-show="subTab === 'laporanPersalinan'" x-transition.opacity.duration.200ms style="display:none">
        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.laporan-persalinan-ugd.rm-laporan-persalinan-ugd-actions
            :rjNo="$rjNo" :disabled="$disabled" wire:key="vk-laporan-persalinan-{{ $rjNo ?? 'init' }}" />
    </div>
    <div x-show="subTab === 'kriteriaRobson'" x-transition.opacity.duration.200ms style="display:none">
        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.kriteria-robson-ugd.rm-kriteria-robson-ugd-actions
            :rjNo="$rjNo" :disabled="$disabled" wire:key="vk-kriteria-robson-{{ $rjNo ?? 'init' }}" />
    </div>
    <div x-show="subTab === 'indikatorSc'" x-transition.opacity.duration.200ms style="display:none">
        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.indikator-sc-ugd.rm-indikator-sc-ugd-actions
            :rjNo="$rjNo" :disabled="$disabled" wire:key="vk-indikator-sc-{{ $rjNo ?? 'init' }}" />
    </div>
    <div x-show="subTab === 'observasiNifas'" x-transition.opacity.duration.200ms style="display:none">
        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.observasi-nifas-ugd.rm-observasi-nifas-ugd-actions
            :rjNo="$rjNo" :disabled="$disabled" wire:key="vk-observasi-nifas-{{ $rjNo ?? 'init' }}" />
    </div>

    {{-- ② GINEKOLOGI ─────────────────────────── --}}
    <div x-show="subTab === 'pengkajianGinekologi'" x-transition.opacity.duration.200ms style="display:none">
        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.pengkajian-awal-ginekologi-ugd.rm-pengkajian-awal-ginekologi-ugd-actions
            :rjNo="$rjNo" :disabled="$disabled" wire:key="vk-pengkajian-ginekologi-{{ $rjNo ?? 'init' }}" />
    </div>

    {{-- ③ NEONATAL ─────────────────────────── --}}
    <div x-show="subTab === 'pengkajianBayi'" x-transition.opacity.duration.200ms style="display:none">
        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.pengkajian-awal-bayi-ugd.rm-pengkajian-awal-bayi-ugd-actions
            :rjNo="$rjNo" :disabled="$disabled" wire:key="vk-pengkajian-bayi-{{ $rjNo ?? 'init' }}" />
    </div>
    <div x-show="subTab === 'pengkajianNeonatalPerawat'" x-transition.opacity.duration.200ms style="display:none">
        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.pengkajian-neonatal-perawat-ugd.rm-pengkajian-neonatal-perawat-ugd-actions
            :rjNo="$rjNo" :disabled="$disabled" wire:key="vk-pengkajian-neonatal-perawat-{{ $rjNo ?? 'init' }}" />
    </div>
    <div x-show="subTab === 'identifikasiBayi'" x-transition.opacity.duration.200ms style="display:none">
        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.identifikasi-bayi-ugd.rm-identifikasi-bayi-ugd-actions
            :rjNo="$rjNo" :disabled="$disabled" wire:key="vk-identifikasi-bayi-{{ $rjNo ?? 'init' }}" />
    </div>
    <div x-show="subTab === 'catatanTerapiNeonatal'" x-transition.opacity.duration.200ms style="display:none">
        <livewire:pages::transaksi.ugd.emr-ugd.modul-dokumen.catatan-terapi-neonatal-ugd.rm-catatan-terapi-neonatal-ugd-actions
            :rjNo="$rjNo" :disabled="$disabled" wire:key="vk-catatan-terapi-neonatal-{{ $rjNo ?? 'init' }}" />
    </div>
</x-modul-dokumen.kelompok-formulir>
