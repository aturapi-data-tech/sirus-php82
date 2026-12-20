<x-pdf.layout-kwitansi kode="RM-07.05 · Rev.0" title="SALINAN RESEP PRB — Rawat Jalan">

    @php
        $sexLabel = ($data['sex'] ?? '') === 'L' ? 'Laki-laki' : (($data['sex'] ?? '') === 'P' ? 'Perempuan' : null);
        $nomorObat = 0;
    @endphp

    {{-- IDENTITAS — dua kolom seperti Resep Iter: kiri pasien, kanan kunjungan --}}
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
                        <td class="py-0 text-[8px] text-gray-500 whitespace-nowrap">Program</td>
                        <td class="py-0 text-[8px] px-1">:</td>
                        <td class="py-0 text-[8px] font-bold text-brand-green">PRB (Rujuk Balik)</td>
                    </tr>
                    <tr>
                        <td class="py-0 text-[8px] text-gray-500 whitespace-nowrap">No. Pelayanan</td>
                        <td class="py-0 text-[8px] px-1">:</td>
                        <td class="py-0 text-[8px] font-bold">{{ ($data['noBooking'] ?? null) ?: '-' }}</td>
                    </tr>
                    <tr>
                        <td class="py-0 text-[8px] text-gray-500 whitespace-nowrap">Tgl. Resep</td>
                        <td class="py-0 text-[8px] px-1">:</td>
                        <td class="py-0 text-[8px] font-bold">{{ $data['rjDate'] }}</td>
                    </tr>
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

    {{-- DAFTAR OBAT — jumlah = yang diserahkan apotek; det (detur) = obat sudah diserahkan --}}
    <table class="w-full mb-1 text-[8px]" cellpadding="0" cellspacing="0">
        <thead>
            <tr class="border-b border-gray-400">
                <th class="py-0 text-left font-bold text-gray-900 w-5">No.</th>
                <th class="py-0 text-left font-bold text-gray-900">Nama Obat</th>
                <th class="py-0 text-right font-bold text-gray-900 w-8">Qty</th>
                <th class="py-0 text-left font-bold text-gray-900 w-10 pl-1">Satuan</th>
                <th class="py-0 text-left font-bold text-gray-900 w-20">Signa</th>
                <th class="py-0 text-right font-bold text-gray-900 w-8">Ket.</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($data['obatList'] as $obat)
                <tr class="border-b border-gray-100">
                    <td class="py-0 text-gray-700 align-top">{{ ++$nomorObat }}.</td>
                    <td class="py-0 text-gray-900">
                        {{ $obat->product_name }}
                        @if (!empty($obat->rj_ket))
                            <div class="text-[7px] text-gray-500 italic">{{ $obat->rj_ket }}</div>
                        @endif
                    </td>
                    <td class="py-0 text-right tabular-nums text-gray-900 align-top">
                        {{ rtrim(rtrim(number_format((float) $obat->qty, 2, ',', '.'), '0'), ',') }}
                    </td>
                    <td class="py-0 pl-1 text-gray-700 align-top">{{ $obat->rj_takar }}</td>
                    <td class="py-0 text-gray-700 align-top">
                        @if (filled($obat->rj_carapakai) && filled($obat->rj_kapsul))
                            {{ $obat->rj_carapakai }}x{{ $obat->rj_kapsul }} {{ $obat->rj_takar }}
                        @else
                            -
                        @endif
                    </td>
                    <td class="py-0 text-right font-bold text-gray-900 align-top">det</td>
                </tr>
            @endforeach

            {{-- Racikan: satu nomor per racikan; jumlah & signa ada di salah satu baris bahannya --}}
            @foreach ($data['racikanList'] as $noRacikan => $bahanList)
                @php $rowJumlah = $bahanList->first(fn($bahan) => filled($bahan->qty)); @endphp
                <tr class="border-b border-gray-100">
                    <td class="py-0 text-gray-700 align-top">{{ ++$nomorObat }}.</td>
                    <td class="py-0 text-gray-900">
                        Racikan {{ $noRacikan }}
                        @foreach ($bahanList as $bahan)
                            <div class="pl-2 text-[7px] text-gray-700">
                                {{ $bahan->product_name }}{{ filled($bahan->dosis) ? ' — ' . $bahan->dosis : '' }}
                            </div>
                        @endforeach
                    </td>
                    <td class="py-0 text-right tabular-nums text-gray-900 align-top">{{ $rowJumlah->qty ?? '-' }}</td>
                    <td class="py-0 pl-1 text-gray-700 align-top">{{ $rowJumlah->catatan ?? '' }}</td>
                    <td class="py-0 text-gray-700 align-top">{{ ($rowJumlah->catatan_khusus ?? null) ?: '-' }}</td>
                    <td class="py-0 text-right font-bold text-gray-900 align-top">det</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <p class="mt-1 text-[7px] text-gray-600 italic">
        det = obat sudah diserahkan. Salinan ini untuk acuan dokter puskesmas/klinik menulis resep PRB berikutnya,
        bukan untuk mengambil obat ulang di apotek rumah sakit.
    </p>

    {{-- TANDA TANGAN — basah, apoteker yang menyerahkan salinan --}}
    <table class="w-full mt-2 text-[8px]" cellpadding="0" cellspacing="0">
        <tr>
            <td class="w-2/3"></td>
            <td class="text-center">
                <p class="text-gray-700">Tulungagung, {{ $data['tglCetak'] }}</p>
                <p class="mb-6 text-gray-700">Apoteker,</p>
                <p class="text-gray-900">( ................................ )</p>
            </td>
        </tr>
    </table>

</x-pdf.layout-kwitansi>
