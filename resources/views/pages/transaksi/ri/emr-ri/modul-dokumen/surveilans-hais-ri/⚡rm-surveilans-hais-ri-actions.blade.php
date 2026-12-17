<?php
// resources/views/pages/transaksi/ri/emr-ri/modul-dokumen/surveilans-hais-ri/rm-surveilans-hais-ri-actions.blade.php
//
// Umbrella "Surveilans HAIs" — wadah sub-navigasi formulir surveilans infeksi RI
// (Formulir Surveilans HIPPII F/011/001/R/03), tiap jenis infeksi = modul sendiri.
// Tambahkan jenis surveilans berikutnya sebagai entri baru pada array $subForms.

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
    // Definisi sub-nav. icon = path SVG. pengisi/ket dipakai panduan & hint form aktif.
    $subForms = [
        ['key' => 'plebitis', 'label' => 'IADP & Plebitis', 'fase' => 'Infeksi aliran darah', 'pengisi' => 'IPCLN / Perawat ruangan', 'ket' => 'Kateter perifer / vena sentral / umbilikal — lokasi, lama pemasangan, tanda infeksi, kultur darah & pus', 'icon' => 'M12 3l5.5 6.5a5.5 5.5 0 11-11 0L12 3z'],
        ['key' => 'isk', 'label' => 'Infeksi Saluran Kemih', 'fase' => 'Infeksi saluran kemih', 'pengisi' => 'IPCLN / Perawat ruangan', 'ket' => 'Kateter SPP / douer / intermiten / kondom — tanda infeksi per kelompok usia, leukosit & biakan urin', 'icon' => 'M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z'],
        ['key' => 'vap', 'label' => 'Pneumonia Ventilator', 'fase' => 'Infeksi saluran napas', 'pengisi' => 'IPCLN / Perawat ICU', 'ket' => 'Lama pemakaian ventilator, demam, sekresi purulen, FiO2/PO2, foto toraks, kultur aspirat', 'icon' => 'M3 12h4l2 5 4-10 2 5h6'],
        ['key' => 'hap', 'label' => 'Pneumonia Non-Ventilator', 'fase' => 'Infeksi saluran napas', 'pengisi' => 'IPCLN / Perawat ruangan', 'ket' => 'Pneumonia >=48 jam sejak masuk TANPA ventilator — lama tirah baring, demam, leukosit, sputum purulen, kultur sputum', 'icon' => 'M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253'],
        ['key' => 'ilo', 'label' => 'Infeksi Luka Operasi', 'fase' => 'Infeksi daerah operasi', 'pengisi' => 'IPCLN / Perawat ruangan + tim OK', 'ket' => 'Data operasi (jenis, ASA, lama, implan), pemantauan luka hari ke-1 s/d 17, kultur', 'icon' => 'M13 10V3L4 14h7v7l9-11h-7z'],
    ];
@endphp

<x-modul-dokumen.kelompok-formulir :menu="false" :formulir="$subForms" alur="satu modul per jenis infeksi">
    <x-slot:caraIsi>
        <li>Pilih jenis surveilans di menu kiri, lalu klik <b>Isi Formulir Baru</b>.</li>
        <li>Isi <b>Data Dasar</b> (tanggal, cara masuk/keluar, tempat dirawat) dan <b>Faktor Risiko</b> pasien.</li>
        <li>Lengkapi bagian khusus jenis infeksinya, lalu <b>Pemakaian Antibiotik</b>.</li>
        <li>Klik <b>Simpan Draft</b> untuk mencicil; pantauan bisa dilanjutkan hari berikutnya lewat tombol <b>Lanjutkan Pengisian</b>.</li>
        <li><b>Tanda Tangan Petugas</b> adalah aksi terakhir — sekaligus <b>mengunci</b> entri. Setelah terkunci hanya bisa Lihat / Cetak.</li>
        <li>Satu pasien boleh punya lebih dari satu entri (mis. pemasangan ulang / operasi berulang).</li>
        <li>Ragu sebuah temuan dihitung insiden atau bukan? Buka panel <b>"Kriteria Kasus … — Kapan Dihitung Insiden"</b>
            di dalam formulir masing-masing; di situ ada definisi, kriteria klinis, dan centangan mana yang membuat
            entri terhitung sebagai insiden di laporan.</li>
        <li>Rekap angkanya (insiden rate per 1000 hari pemakaian alat) tampil di menu
            <b>Manajemen &rarr; Indikator Pelayanan &rarr; Laporan Surveilans HAIs</b>.</li>
    </x-slot:caraIsi>

    {{-- ① IADP & PLEBITIS --}}
    <div x-show="subTab === 'plebitis'" x-transition.opacity.duration.200ms>
        <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.surveilans-plebitis-ri.rm-surveilans-plebitis-ri-actions
            :riHdrNo="$riHdrNo" :disabled="$disabled"
            wire:key="surveilans-plebitis-ri-{{ $riHdrNo ?? 'init' }}" />
    </div>

    {{-- ② INFEKSI SALURAN KEMIH --}}
    <div x-show="subTab === 'isk'" x-transition.opacity.duration.200ms style="display:none">
        <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.surveilans-isk-ri.rm-surveilans-isk-ri-actions
            :riHdrNo="$riHdrNo" :disabled="$disabled"
            wire:key="surveilans-isk-ri-{{ $riHdrNo ?? 'init' }}" />
    </div>

    {{-- ③ PNEUMONIA VENTILATOR --}}
    <div x-show="subTab === 'vap'" x-transition.opacity.duration.200ms style="display:none">
        <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.surveilans-vap-ri.rm-surveilans-vap-ri-actions
            :riHdrNo="$riHdrNo" :disabled="$disabled"
            wire:key="surveilans-vap-ri-{{ $riHdrNo ?? 'init' }}" />
    </div>

    {{-- ④ PNEUMONIA NON-VENTILATOR (HAP) --}}
    <div x-show="subTab === 'hap'" x-transition.opacity.duration.200ms style="display:none">
        <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.surveilans-hap-ri.rm-surveilans-hap-ri-actions
            :riHdrNo="$riHdrNo" :disabled="$disabled"
            wire:key="surveilans-hap-ri-{{ $riHdrNo ?? 'init' }}" />
    </div>

    {{-- ⑤ INFEKSI LUKA OPERASI --}}
    <div x-show="subTab === 'ilo'" x-transition.opacity.duration.200ms style="display:none">
        <livewire:pages::transaksi.ri.emr-ri.modul-dokumen.surveilans-ilo-ri.rm-surveilans-ilo-ri-actions
            :riHdrNo="$riHdrNo" :disabled="$disabled"
            wire:key="surveilans-ilo-ri-{{ $riHdrNo ?? 'init' }}" />
    </div>
</x-modul-dokumen.kelompok-formulir>
