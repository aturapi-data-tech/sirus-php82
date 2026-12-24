{{-- Pelayanan Penunjang: chip per jenis (satu tampil per waktu). Semua komponen tetap dirender (x-show), jadi
     isi tidak hilang saat pindah chip. Angka = jumlah order (jumlahPenunjangList di rm-pemeriksaan-rj-actions).
     Chip awal = jenis pertama yang berisi, atau Laboratorium; pilihan diingat per kunjungan (sessionStorage) karena
     isi modal dirender ulang tiap versi naik (order lab/rad). --}}
@php($jenisPenunjangAwal = collect(['lab', 'labLuar', 'radiologi', 'alat', 'operasi'])->first(fn($jenis) => ($jumlahPenunjangList[$jenis] ?? 0) > 0) ?? 'lab')
<div class="w-full mb-1 space-y-3"
    x-data="{ jenisPenunjang: sessionStorage.getItem('jenisPenunjang-rj-{{ $rjNo }}') || @js($jenisPenunjangAwal) }"
    x-effect="sessionStorage.setItem('jenisPenunjang-rj-{{ $rjNo }}', jenisPenunjang)">
    <x-tabs variant="chip">
        @foreach (['lab' => 'Lab', 'labLuar' => 'Lab Luar', 'radiologi' => 'Radiologi', 'alat' => 'Alat', 'operasi' => 'Operasi'] as $jenisPenunjang => $labelPenunjang)
            <x-tab active-expr="jenisPenunjang === '{{ $jenisPenunjang }}'" x-on:click="jenisPenunjang = '{{ $jenisPenunjang }}'">
                {{ $labelPenunjang }}
                <span @class([
                    'ml-1.5 inline-flex items-center justify-center min-w-5 px-1.5 text-xs font-semibold rounded-full',
                    'bg-brand-green text-white dark:bg-brand-lime dark:text-gray-900' => ($jumlahPenunjangList[$jenisPenunjang] ?? 0) > 0,
                    'bg-gray-200 text-gray-600 dark:bg-gray-700 dark:text-gray-300' => ($jumlahPenunjangList[$jenisPenunjang] ?? 0) === 0,
                ])>{{ $jumlahPenunjangList[$jenisPenunjang] ?? 0 }}</span>
            </x-tab>
        @endforeach
    </x-tabs>

    <div x-show="jenisPenunjang === 'lab'" x-cloak class="p-4 bg-canvas border border-hairline rounded-xl shadow-sm dark:bg-gray-900 dark:border-gray-700">
        <livewire:pages::transaksi.rj.emr-rj.pemeriksaan.penunjang.laborat.rm-laborat-rj-actions
            :rjNo="$rjNo" :disabled="$isFormLocked"
            wire:key="laborat-actions-{{ $rjNo ?: 'new' }}" />

        <div class="mt-3">
            <livewire:pages::transaksi.rj.emr-rj.pemeriksaan.penunjang.laborat.rm-daftar-laborat-rj
                :rjNo="$rjNo"
                wire:key="daftar-laborat-rj-{{ $rjNo ?: 'new' }}" />
        </div>
    </div>

    <div x-show="jenisPenunjang === 'labLuar'" x-cloak class="p-4 bg-canvas border border-hairline rounded-xl shadow-sm dark:bg-gray-900 dark:border-gray-700">
        <livewire:pages::transaksi.rj.emr-rj.pemeriksaan.penunjang.laborat.rm-laborat-luar-rj-actions
            :rjNo="$rjNo" :disabled="$isFormLocked"
            wire:key="laborat-luar-actions-{{ $rjNo ?: 'new' }}" />

        <div class="mt-3">
            <livewire:pages::transaksi.rj.emr-rj.pemeriksaan.penunjang.laborat.rm-daftar-laborat-luar-rj
                :rjNo="$rjNo"
                wire:key="daftar-lab-luar-rj-{{ $rjNo ?: 'new' }}" />
        </div>
    </div>

    <div x-show="jenisPenunjang === 'radiologi'" x-cloak class="p-4 bg-canvas border border-hairline rounded-xl shadow-sm dark:bg-gray-900 dark:border-gray-700">
        <livewire:pages::transaksi.rj.emr-rj.pemeriksaan.penunjang.radiologi.rm-radiologi-rj-actions
            :rjNo="$rjNo" :disabled="$isFormLocked"
            wire:key="radiologi-actions-{{ $rjNo ?: 'new' }}" />

        <div class="mt-3">
            <livewire:pages::transaksi.rj.emr-rj.pemeriksaan.penunjang.radiologi.rm-daftar-radiologi-rj
                :rjNo="$rjNo"
                wire:key="daftar-radiologi-rj-{{ $rjNo ?: 'new' }}" />
        </div>
    </div>

    <div x-show="jenisPenunjang === 'alat'" x-cloak class="p-4 bg-canvas border border-hairline rounded-xl shadow-sm dark:bg-gray-900 dark:border-gray-700">
        <livewire:pages::transaksi.rj.emr-rj.pemeriksaan.penunjang.alat.rm-pemeriksaan-alat-rj
            :rjNo="$rjNo" :disabled="$isFormLocked"
            wire:key="pemeriksaan-alat-rj-{{ $rjNo ?: 'new' }}" />
    </div>

    <div x-show="jenisPenunjang === 'operasi'" x-cloak class="p-4 bg-canvas border border-hairline rounded-xl shadow-sm dark:bg-gray-900 dark:border-gray-700">
        <livewire:pages::transaksi.rj.emr-rj.pemeriksaan.penunjang.kamar-operasi.rm-kamar-operasi-rj-actions
            :rjNo="$rjNo" :disabled="$isFormLocked"
            wire:key="kamar-operasi-rj-actions-{{ $rjNo ?: 'new' }}" />

        <div class="mt-3">
            <livewire:pages::transaksi.rj.emr-rj.pemeriksaan.penunjang.kamar-operasi.rm-daftar-kamar-operasi-rj
                :rjNo="$rjNo"
                wire:key="daftar-kamar-operasi-rj-{{ $rjNo ?: 'new' }}" />
        </div>
    </div>

</div>
