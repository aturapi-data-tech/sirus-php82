{{--
    Badan modal Kelengkapan EMR RJ / UGD / RI — dua tab (keputusan user 2026-12-24, "biar nggak bingung"):
      Medis                     — % EMR, Coding SATUSEHAT, daftar periksa + isi tiap butir (x-kelengkapan-emr.isi),
                                  kelompok "Di Luar Hitungan %" (prosedur, kontrol, waktu pelayanan, kamar …).
      Pendaftaran & Administrasi — kartu ringkasan + kelompok lain (Pendaftaran/SEP, Administrasi/biaya).
    Terlihat SEMUA yang membuka modal (dokter/perawat/apoteker ikut mengecek tindakan yang belum dimasukkan).
    Pengganti modal Detail Kunjungan RJ (dihapus 2026-12-24).

    Props:
      pct, checklist, snomed, nama — diteruskan ke x-kelengkapan-emr.isi
      detail    — [kelompok => [judulBagian => [label => teks]]] (App\Support\DetailKunjungan::buangNilaiKosong)
      ringkasan — ['judul' => ?string, 'subjudul' => ?string, 'badgeList' => [['label','variant']], 'sisaTagihan' => ?int]
      namaModal — nama x-modal; tab kembali ke Medis setiap modal ini dibuka
    Slot `catatan` — catatan khusus jalur di panel Panduan Kriteria.
--}}
@props(['pct' => [], 'checklist' => [], 'snomed' => [], 'nama' => [], 'detail' => [], 'ringkasan' => [], 'namaModal' => ''])

@php
    $kelompokMedis = 'Di Luar Hitungan %';
    // Pita kelompok — gaya sama dgn pita SOAP di x-kelengkapan-emr.isi.
    $gayaKelompok = [
        $kelompokMedis => ['huruf' => 'L', 'pita' => 'bg-surface-strong dark:border-gray-600', 'bulat' => 'bg-surface-strong text-body dark:bg-gray-800 dark:text-gray-300'],
        'Pendaftaran' => ['huruf' => 'D', 'pita' => 'bg-blue-100 dark:border-blue-700', 'bulat' => 'text-blue-700 bg-blue-100 dark:bg-blue-900/40 dark:text-blue-300'],
        'Administrasi' => ['huruf' => 'A', 'pita' => 'bg-amber-100 dark:border-amber-700', 'bulat' => 'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300'],
    ];
    // Nomor/kode → huruf mono supaya mudah dicocokkan karakter per karakter.
    $labelMono = ['No Booking', 'No Referensi', 'No SEP', 'Peserta', 'Kode BPJS', 'Rujukan', 'No Surat Kontrol', 'No SKDP BPJS', 'No SPRI'];
    $labelTebal = ['Total', 'Pembayaran'];
@endphp

<div class="flex-1 overflow-y-auto bg-surface-soft/70 dark:bg-gray-950/20" x-data="{ tab: 'medis' }"
    x-on:open-modal.window="if ($event.detail?.name === @js($namaModal)) tab = 'medis'">
    <x-tabs variant="underline" class="sticky top-0 z-10 px-4 pt-2 bg-canvas dark:bg-gray-900">
        <x-tab active-expr="tab === 'medis'" x-on:click="tab = 'medis'">Medis</x-tab>
        <x-tab active-expr="tab === 'administrasi'" color="blue" x-on:click="tab = 'administrasi'">Pendaftaran &amp; Administrasi</x-tab>
    </x-tabs>

    {{-- TAB MEDIS --}}
    <div x-show="tab === 'medis'" class="px-4 py-4 space-y-5">
        <x-kelengkapan-emr.isi :pct="$pct" :checklist="$checklist" :snomed="$snomed" :nama="$nama">
            <x-slot:catatan>{{ $catatan ?? '' }}</x-slot:catatan>
        </x-kelengkapan-emr.isi>

        @foreach ($detail as $kelompok => $bagianList)
            @continue($kelompok !== $kelompokMedis)
            @include('components.kelengkapan-emr.kelompok-detail')
        @endforeach
    </div>

    {{-- TAB PENDAFTARAN & ADMINISTRASI --}}
    <div x-show="tab === 'administrasi'" x-cloak class="px-4 py-4 space-y-5">
        @if ($ringkasan)
            <div class="p-4 border shadow-sm bg-canvas border-hairline rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-center justify-between gap-4">
                    <div class="min-w-0">
                        <p class="ds-form-title">{{ $ringkasan['judul'] ?? '-' }}</p>
                        <p class="text-xs text-muted dark:text-gray-400">{{ $ringkasan['subjudul'] ?? '-' }}</p>
                        <div class="flex flex-wrap items-center gap-2 mt-2">
                            @foreach ($ringkasan['badgeList'] ?? [] as [$labelBadge, $variantBadge])
                                <x-badge :variant="$variantBadge">{{ $labelBadge }}</x-badge>
                            @endforeach
                        </div>
                    </div>
                    @isset($ringkasan['sisaTagihan'])
                        <div class="text-right">
                            <p class="text-xs text-muted dark:text-gray-400">Sisa Tagihan</p>
                            <p class="text-2xl font-bold tabular-nums {{ $ringkasan['sisaTagihan'] > 0 ? 'text-error dark:text-rose-400' : 'text-success dark:text-success' }}">
                                Rp {{ number_format($ringkasan['sisaTagihan'], 0, ',', '.') }}
                            </p>
                        </div>
                    @endisset
                </div>
            </div>
        @endif

        @forelse (collect($detail)->except($kelompokMedis) as $kelompok => $bagianList)
            @include('components.kelengkapan-emr.kelompok-detail')
        @empty
            <x-pesan-kosong :rapat="true" pesan="Data pendaftaran & administrasi tidak ditemukan." />
        @endforelse
    </div>
</div>
