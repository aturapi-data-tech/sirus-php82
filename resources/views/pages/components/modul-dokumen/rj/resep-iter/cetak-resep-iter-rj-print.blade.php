<x-pdf.layout-kwitansi kode="RM-07.02 · Rev.0" title="RESEP ITER — Rawat Jalan">

    {{-- ══════════════════════════════════════
         IDENTITAS PASIEN
    ══════════════════════════════════════ --}}
    @php
        $sexLabel = ($data['sex'] ?? '') === 'L' ? 'Laki-laki' : (($data['sex'] ?? '') === 'P' ? 'Perempuan' : null);
    @endphp
    {{-- Dua kolom seperti kwitansi — kiri identitas pasien, kanan data kunjungan —
         supaya muat di kotak seperempat A4. Tabel biasa: dompdf tidak mendukung flex/grid. --}}
    <table class="w-full mb-2" cellpadding="0" cellspacing="0">
        <tr>
            <td class="w-1/2 align-top">
                <x-pdf.identitas-pasien
                    :rm="$data['regNo'] ?? null"
                    :nama="$data['regName'] ?? null"
                    :jenisKelamin="$sexLabel"
                    :tempatLahir="$data['birthPlace'] ?? null"
                    :tglLahir="$data['birthDate'] ?? null"
                    :umur="$data['umur'] ?? null"
                    :alamat="$data['address'] ?? null"
                    textClass="text-[8px]"
                    class="w-full" />
            </td>

            <td class="w-1/2 align-top pl-2">
                <table class="w-full" cellpadding="0" cellspacing="0">
                    <tr>
                        <td class="py-0 text-[8px] text-gray-500 whitespace-nowrap">No. Pelayanan</td>
                        <td class="py-0 text-[8px] px-1">:</td>
                        <td class="py-0 text-[8px] font-bold">{{ ($data['noBooking'] ?? null) ?: '-' }}</td>
                    </tr>
                    <tr>
                        <td class="py-0 text-[8px] text-gray-500 whitespace-nowrap">Tgl. Pelayanan</td>
                        <td class="py-0 text-[8px] px-1">:</td>
                        <td class="py-0 text-[8px] font-bold">{{ $data['rjDate'] }}</td>
                    </tr>
                    @if ($data['tglResepAsal'] ?? null)
                        <tr>
                            <td class="py-0 text-[8px] text-gray-500 whitespace-nowrap">Tgl. Resep Asal</td>
                            <td class="py-0 text-[8px] px-1">:</td>
                            <td class="py-0 text-[8px] font-bold">{{ $data['tglResepAsal'] }}</td>
                        </tr>
                    @endif
                    <tr>
                        <td class="py-0 text-[8px] text-gray-500 whitespace-nowrap">Poli</td>
                        <td class="py-0 text-[8px] px-1">:</td>
                        <td class="py-0 text-[8px]">{{ $data['poliName'] }}</td>
                    </tr>
                    <tr>
                        <td class="py-0 text-[8px] text-gray-500 whitespace-nowrap align-top">Dokter</td>
                        <td class="py-0 text-[8px] px-1 align-top">:</td>
                        <td class="py-0 text-[8px]">{{ $data['drName'] }}</td>
                    </tr>
                    @if ($data['vnoSep'] ?? null)
                        <tr>
                            <td class="py-0 text-[8px] text-gray-500 whitespace-nowrap">No. SEP</td>
                            <td class="py-0 text-[8px] px-1">:</td>
                            <td class="py-0 text-[8px] font-bold">{{ $data['vnoSep'] }}</td>
                        </tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>

    {{-- ══════════════════════════════════════
         DAFTAR OBAT ITER
    ══════════════════════════════════════ --}}
    <table class="w-full mb-1 text-[8px]" cellpadding="0" cellspacing="0">
        <thead>
            <tr class="border-b border-gray-400">
                <th class="py-0 text-left font-bold text-gray-900 w-5">No.</th>
                <th class="py-0 text-left font-bold text-gray-900">Nama Obat</th>
                <th class="py-0 text-right font-bold text-gray-900 w-8">Qty</th>
                <th class="py-0 text-left font-bold text-gray-900 w-10 pl-1">Satuan</th>
                <th class="py-0 text-left font-bold text-gray-900 w-16">Signa</th>
                <th class="py-0 text-right font-bold text-gray-900 w-20">Iter</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($data['obat'] as $index => $obat)
                <tr class="border-b border-gray-100">
                    <td class="py-0 text-gray-700">{{ $index + 1 }}.</td>
                    <td class="py-0 text-gray-900">
                        {{ $obat->product_name }}
                        @if (!empty($obat->rj_ket))
                            <div class="text-[7px] text-gray-500 italic">{{ $obat->rj_ket }}</div>
                        @endif
                    </td>
                    <td class="py-0 text-right tabular-nums text-gray-900">
                        {{ rtrim(rtrim(number_format((float) $obat->qty, 2, ',', '.'), '0'), ',') }}
                    </td>
                    <td class="py-0 pl-1 text-gray-700">{{ $obat->rj_takar }}</td>
                    <td class="py-0 text-gray-700">
                        {{ $obat->rj_carapakai }}x{{ $obat->rj_kapsul }} {{ $obat->rj_takar }}
                    </td>
                    {{-- det orig (detur originale) = obat resep asli sudah diserahkan; det iter 1x = ulangan ke-1 sudah diserahkan --}}
                    <td class="py-0 text-right tabular-nums text-gray-900 font-bold whitespace-nowrap">
                        {{ \App\Support\ResepIter::tulisanDetur((int) $obat->iter_qty, (int) $data['ulanganKe']) }}
                        @if ($data['ulanganKe'] > 0 && $data['ulanganKe'] < (int) $obat->iter_qty)
                            <div class="text-[7px] font-normal text-gray-600">sisa {{ \App\Support\ResepIter::hitungSisa((int) $obat->iter_qty, (int) $data['ulanganKe']) }}x</div>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <p class="mt-1 text-[7px] text-gray-600 italic">
        Resep ini dapat diulang sebanyak iterasi yang tercantum tanpa konsultasi ulang dokter,
        kecuali ada perubahan kondisi pasien.
    </p>

    {{-- ══════════════════════════════════════
         TANDA TANGAN — apoteker, dari TTD-E Telaah Resep; belum ditelaah = garis kosong (TTD basah)
    ══════════════════════════════════════ --}}
    <table class="w-full mt-2 text-[8px]" cellpadding="0" cellspacing="0">
        <tr>
            <td class="text-center">
                <p class="text-gray-700">Tulungagung, {{ $data['tglTelaahResep'] ?: $data['tglCetak'] }}</p>
                <p class="text-gray-700">Apoteker,</p>
                @if ($data['ttdApotekerPath'])
                    <img src="{{ $data['ttdApotekerPath'] }}" class="h-10" alt="">
                @else
                    <div class="h-10">&nbsp;</div>
                @endif
                @if ($data['apotekerName'])
                    <p class="font-bold text-gray-900">{{ $data['apotekerName'] }}</p>
                @else
                    <p class="text-gray-900">( ................................ )</p>
                @endif
            </td>
            <td class="w-2/3"></td>
        </tr>
    </table>

</x-pdf.layout-kwitansi>
