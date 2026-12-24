{{-- Template cetak: Hasil Pemeriksaan dengan Alat (USG poli, echo, EKG, ...) — per nomor A1001.
     Meniru radiologi-display-print: identitas pasien + nama pemeriksaan + hasil bacaan (HTML TinyMCE) + TTD-E dokter.
     Data: $pasien (rsmst_pasiens), $entri (JSON kunjungan, kunci pemeriksaanAlat), $dokterPengirim, $namaDokterPembaca, $ttdDokter (myuser_ttd_image). --}}

<x-pdf.layout-a4-with-out-background title="HASIL PEMERIKSAAN">

    <x-slot name="patientData">
        @php
            $sex = strtoupper($pasien->sex ?? '');
            $umur = null;
            $tglLahir = trim((string) ($pasien->birth_date ?? ''));
            if ($tglLahir !== '') {
                try {
                    $acuan = \Carbon\Carbon::createFromFormat('d/m/Y H:i:s', $entri['order']['waktu']);
                    $selisih = \Carbon\Carbon::createFromFormat('d/m/Y', $tglLahir)->startOfDay()->diff($acuan);
                    $umur = sprintf('%d Thn, %d Bln %d Hr', $selisih->y, $selisih->m, $selisih->d);
                } catch (\Throwable) {
                }
            }
        @endphp
        <x-pdf.identitas-pasien :rm="$pasien->reg_no ?? null" :nama="$pasien->reg_name ?? null" :jenisKelamin="$sex === 'L' ? 'Laki-laki' : ($sex === 'P' ? 'Perempuan' : null)" :tempatLahir="$pasien->birth_place ?? null"
            :tglLahir="$pasien->birth_date ?? null" :umur="$umur" :alamat="$pasien->address ?? null">
            <tr>
                <td class="py-0.5 text-[11px] text-gray-500 whitespace-nowrap">No. Pemeriksaan</td>
                <td class="py-0.5 text-[11px] px-1">:</td>
                <td class="py-0.5 text-[11px]">{{ $entri['nomor'] }}</td>
            </tr>
            <tr>
                <td class="py-0.5 text-[11px] text-gray-500 whitespace-nowrap">Tgl. Pemeriksaan</td>
                <td class="py-0.5 text-[11px] px-1">:</td>
                <td class="py-0.5 text-[11px]">{{ $entri['gambar']['waktu'] ?? '-' }}</td>
            </tr>
            <tr>
                <td class="py-0.5 text-[11px] text-gray-500 whitespace-nowrap">Dokter Pengirim</td>
                <td class="py-0.5 text-[11px] px-1">:</td>
                <td class="py-0.5 text-[11px]">{{ $dokterPengirim ?: '-' }}</td>
            </tr>
            <tr>
                <td class="py-0.5 text-[11px] text-gray-500 whitespace-nowrap">Tgl. Bacaan</td>
                <td class="py-0.5 text-[11px] px-1">:</td>
                <td class="py-0.5 text-[11px]">{{ $entri['bacaan']['tgl'] ?: '-' }}</td>
            </tr>
        </x-pdf.identitas-pasien>
    </x-slot>

    <div class="mb-3 text-center">
        <p class="text-[14px] font-bold uppercase">{{ $entri['pemeriksaan'] }}</p>
        @if (filled($entri['klinis'] ?? ''))
            <p class="text-[10px] text-gray-600 mt-0.5">Klinis: {{ $entri['klinis'] }}</p>
        @endif
    </div>

    <style>
        .alat-hasil-bacaan { font-size: 12px; line-height: 1.5; color: #1f2937; }
        .alat-hasil-bacaan p { margin: 0 0 6px 0; }
        .alat-hasil-bacaan ol, .alat-hasil-bacaan ul { padding-left: 24px; margin: 0 0 6px 0; }
        .alat-hasil-bacaan li { margin-bottom: 2px; }
        .alat-hasil-bacaan h1 { font-size: 14px; font-weight: bold; margin: 6px 0; }
        .alat-hasil-bacaan h2 { font-size: 13px; font-weight: bold; margin: 6px 0; }
        .alat-hasil-bacaan h3 { font-size: 12px; font-weight: bold; margin: 6px 0; }
        .alat-hasil-bacaan b, .alat-hasil-bacaan strong { font-weight: bold; }
        .alat-hasil-bacaan i, .alat-hasil-bacaan em { font-style: italic; }
        .alat-hasil-bacaan u { text-decoration: underline; }
        /* Ukuran piksel sisa editor ditimpa (!important), garis tabel dipasang eksplisit. */
        .alat-hasil-bacaan table { width: 100% !important; height: auto !important; border-collapse: collapse; margin: 0 0 8px 0; }
        .alat-hasil-bacaan table tr { height: auto !important; }
        .alat-hasil-bacaan table td, .alat-hasil-bacaan table th {
            width: auto !important; height: auto !important; vertical-align: top; word-wrap: break-word;
            border: 1px solid #6b7280 !important; padding: 4px 8px !important;
        }
        .alat-hasil-bacaan table td:first-child { font-weight: bold; width: 38% !important; }
    </style>
    <div class="alat-hasil-bacaan mb-6 px-2">
        {!! filled($entri['bacaan']['hasil'] ?? '') ? $entri['bacaan']['hasil'] : '<p>-</p>' !!}
    </div>

    <table class="w-full text-[10px] mt-4 border-collapse">
        <tr>
            <td class="w-2/3 px-1 align-top"></td>
            <td class="w-1/3 px-1 text-center" style="vertical-align: bottom;">
                <p class="mb-1">Dokter Pemeriksa,</p>
                @if (!empty($ttdDokter))
                    <img class="h-16" src="@ttdSrc($ttdDokter)" alt="">
                @else
                    <div class="h-20"></div>
                @endif
                <div class="inline-block min-w-[130px] pt-0.5">
                    <p class="font-semibold" style="text-decoration: underline;">{{ $namaDokterPembaca ?: '-' }}</p>
                    <p class="text-[9px] text-gray-500">TTD-E {{ $entri['bacaan']['ttd']['waktu'] ?? '' }}</p>
                </div>
            </td>
        </tr>
    </table>

</x-pdf.layout-a4-with-out-background>
