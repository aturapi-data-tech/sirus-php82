{{-- resources/views/pages/components/rekam-medis/ugd/etiket-obat/cetak-etiket-obat-print.blade.php --}}
<x-pdf.layout-etiket>

    {{-- Satu etiket = satu halaman; banyak obat (Cetak Semua) → halaman berurutan --}}
    @foreach ($data['daftarObat'] as $item)
    @php
        $lp = ($item->sex ?? '') === 'L' ? 'L' : ((($item->sex ?? '') === 'P') ? 'P' : '-');
    @endphp
    {{-- Printer thermal: tepi kiri ±2–3 mm tak tercetak → isi digeser ke kanan (padding-left).
         Semua teks HITAM pekat (abu/merah jadi titik-titik pudar di thermal). Font Helvetica (Foxit
         memakai Arial — lebar sama); JANGAN DejaVu Sans: terlalu lebar, nama & ED meluber ke halaman berikut. --}}
    <div style="padding-left:3mm; font-family:Helvetica, Arial, sans-serif; color:#000;@if (!$loop->last) page-break-after: always;@endif">

    {{-- HEADER --}}
    <table class="w-full border-b border-black" style="padding-bottom:0.6mm; margin-bottom:0.8mm;" cellpadding="0" cellspacing="0">
        <tr>
            <td class="align-middle" style="width:6mm; padding-right:1mm;">
                <img src="{{ public_path('images/Logo Persegi.png') }}" alt="Logo RS" class="object-contain"
                    style="height:5.5mm; width:auto;">
            </td>
            <td class="text-left align-middle">
                <div class="font-bold" style="font-size:7pt; line-height:1.1;">RUMAH SAKIT ISLAM MADINAH</div>
                <div style="font-size:5.5pt; line-height:1.1;">Unit Gawat Darurat</div>
            </td>
        </tr>
    </table>

    {{-- IDENTITAS PASIEN — font-size inline (kelas arbitrary tak ada di CSS build PDF) --}}
    <div class="font-bold" style="font-size:9px; line-height:1.2;">
        No. RM : {{ $item->reg_no ?? '-' }}
    </div>
    <div class="font-bold" style="font-size:9.5px; line-height:1.2;">
        {{ strtoupper($item->reg_name ?? '-') }} / {{ $lp }}
    </div>
    <div style="font-size:7.5px; line-height:1.25;">
        {{ $item->birth_date ?? '-' }} / {{ isset($data['umurTahun']) ? $data['umurTahun'] . ' tahun' : '-' }} /
        {{ strtoupper($item->birth_place ?? '-') }}
    </div>
    <div style="font-size:7.5px; line-height:1.25;">
        {{ strtoupper(\Illuminate\Support\Str::limit($item->address ?? '-', 45)) }}
    </div>

    {{-- NAMA OBAT + CARA PAKAI.
         Nama obat selebar label; di bawahnya dua kolom: kiri takaran tiap minum + keterangan + ED,
         kanan KOTAK DOSIS besar ("3 x 1" / SEHARI) — mengisi ruang kanan yang dulu kosong. --}}
    @php
        $kaliSehari = trim((string) ($item->ugd_carapakai ?? ''));
        $perMinum = trim((string) ($item->ugd_kapsul ?? ''));
        $takar = trim((string) ($item->ugd_takar ?? ''));
        $ket = trim((string) ($item->ugd_ket ?? ''));
    @endphp
    <table class="w-full border-t border-dashed border-black" style="margin-top:0.8mm;" cellpadding="0" cellspacing="0">
        <tr>
            {{-- Nama panjang (>28 huruf) jadi 2 baris → huruf dikecilkan supaya label tak meluber ke halaman berikut --}}
            <td colspan="2" class="font-bold" style="font-size:{{ mb_strlen($item->product_name ?? '') > 28 ? '9px' : '11px' }}; line-height:1.15; padding-top:0.6mm; padding-bottom:0.6mm;">
                {{ $item->product_name ?? '-' }}
            </td>
        </tr>
        <tr>
            {{-- Kiri dibuat rapat (2 baris) supaya nama obat 2 baris pun label tetap 1 halaman --}}
            <td class="align-middle" colspan="{{ $kaliSehari !== '' ? 1 : 2 }}" style="padding-right:1.5mm;">
                @if ($perMinum !== '' || $takar !== '')
                    <div style="font-size:9.5px; line-height:1.2;">Tiap minum <span class="font-bold">{{ trim($perMinum . ' ' . $takar) }}</span></div>
                @endif
                <div style="font-size:7.5px; line-height:1.2;">
                    @if ($ket !== '')
                        ({{ $ket }})
                    @endif
                    <span class="font-bold">ED: {{ $item->exp_date ?? '-' }}</span>
                </div>
            </td>
            {{-- Kotak dosis hanya bila "x sehari" terisi (salep/obat luar tanpa aturan minum → tanpa kotak) --}}
            @if ($kaliSehari !== '')
            <td class="align-top" style="width:19mm;">
                <div class="text-center border border-black" style="border-width:0.35mm; border-radius:1.2mm; padding:0.6mm 0.5mm;">
                    <div class="font-bold" style="font-size:15px; line-height:1.05;">
                        {{ $kaliSehari }} x{{ $perMinum !== '' ? ' ' . $perMinum : '' }}
                    </div>
                    <div class="font-bold" style="font-size:7px; line-height:1.2; letter-spacing:0.3mm;">SEHARI</div>
                </div>
            </td>
            @endif
        </tr>
    </table>
    </div>
    @endforeach
</x-pdf.layout-etiket>
