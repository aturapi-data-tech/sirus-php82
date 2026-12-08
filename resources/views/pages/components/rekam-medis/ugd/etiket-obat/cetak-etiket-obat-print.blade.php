{{-- resources/views/pages/components/rekam-medis/ugd/etiket-obat/cetak-etiket-obat-print.blade.php --}}
<x-pdf.layout-etiket>

    {{-- Satu etiket = satu halaman; banyak obat (Cetak Semua) → halaman berurutan.
         Model mengikuti etiket botol lama: kop RS, Tanggal di kanan, lalu baris "Label : isi"
         (Nama / Ttl / Obat / Sehari / ED) dengan titik dua sejajar. --}}
    @foreach ($data['daftarObat'] as $item)
    @php
        $lp = ($item->sex ?? '') === 'L' ? 'L' : ((($item->sex ?? '') === 'P') ? 'P' : '-');
        $kaliSehari = trim((string) ($item->ugd_carapakai ?? ''));
        $perMinum = trim((string) ($item->ugd_kapsul ?? ''));
        $takar = trim((string) ($item->ugd_takar ?? ''));
        $ket = trim((string) ($item->ugd_ket ?? ''));
        $tanggal = $item->rj_date ?? '-';

        // "2 X SEHARI 1 Sendok Makan" — salep/obat luar tanpa x/hari → hanya takaran
        $aturan = trim(($kaliSehari !== '' ? $kaliSehari . ' X SEHARI ' : '') . trim($perMinum . ' ' . $takar));
        $namaPasien = strtoupper($item->reg_name ?? '-');
        $lpRm = $lp . ' / ' . ($item->reg_no ?? '-');

        // Ttl model etiket pendaftaran: "tgl lahir / umur tahun / KOTA LAHIR"
        $ttl = ($item->birth_date ?? '-') . ' / '
            . (isset($data['umurTahun']) ? $data['umurTahun'] . ' tahun' : '-') . ' / '
            . strtoupper($item->birth_place ?? '-');
        $hurufTtl = mb_strlen($ttl) <= 32 ? '9px' : (mb_strlen($ttl) <= 37 ? '8px' : '7.5px');

        // Teks panjang → huruf dikecilkan supaya etiket tetap 1 halaman (6x4 cm)
        $panjangNama = mb_strlen($namaPasien . ' / ' . $lpRm);
        $panjangObat = mb_strlen($item->product_name ?? '');
        // ≤28 huruf muat 1 baris di 10px; lebih panjang → 9px dan boleh 2 baris
        // ("L / No RM" tak pernah dipenggal, lihat span nowrap); >40 huruf → 7.5px + jarak ke Obat dirapatkan
        // (3 baris + obat & keterangan panjang = ED meluber ke halaman berikut)
        $hurufNamaPasien = $panjangNama <= 28 ? '10px' : ($panjangNama <= 40 ? '9px' : '7.5px');
        $hurufObat = $panjangObat > 30 ? '8.5px' : ($panjangObat > 22 ? '9px' : '10.5px');
        $hurufAturan = mb_strlen($aturan) > 26 ? '9px' : '10.5px';
        $hurufKet = mb_strlen($ket) > 30 ? '8px' : '9.5px';
    @endphp
    {{-- Printer thermal: tepi kiri ±2–3 mm tak tercetak → isi digeser ke kanan (padding-left).
         Semua teks HITAM pekat (abu/merah jadi titik-titik pudar di thermal). Font Helvetica (Foxit
         memakai Arial — lebar sama); JANGAN DejaVu Sans: terlalu lebar, isi meluber ke halaman berikut. --}}
    <div style="padding-left:3mm; font-family:Helvetica, Arial, sans-serif; color:#000;@if (!$loop->last) page-break-after: always;@endif">

    {{-- KOP --}}
    <table class="w-full border-b border-black" style="padding-bottom:0.5mm;" cellpadding="0" cellspacing="0">
        <tr>
            <td class="align-middle" style="width:6mm; padding-right:1mm;">
                <img src="{{ public_path('images/Logo Persegi.png') }}" alt="Logo RS" class="object-contain"
                    style="height:5mm; width:auto;">
            </td>
            <td class="text-center align-middle">
                <div class="font-bold" style="font-size:9px; line-height:1.1;">"RUMAH SAKIT ISLAM MADINAH"</div>
                <div style="font-size:7px; line-height:1.1;">Unit Gawat Darurat</div>
            </td>
        </tr>
    </table>

    <div class="text-right" style="font-size:8px; line-height:1.3; margin-top:0.3mm;">
        Tanggal : {{ $tanggal }}
    </div>

    {{-- BARIS "Label : isi" — kolom label & titik dua lebar tetap supaya isi sejajar --}}
    <table class="w-full" style="font-size:9px; line-height:1.2;" cellpadding="0" cellspacing="0">
        <tr>
            <td class="align-top" style="width:8.5mm;">Nama</td>
            <td class="align-top" style="width:2mm;">:</td>
            <td class="align-top font-bold" style="font-size:{{ $hurufNamaPasien }}; line-height:1.15;">{{ $namaPasien }} / <span style="white-space:nowrap;">{{ $lpRm }}</span></td>
        </tr>
        <tr>
            <td class="align-top">Ttl</td>
            <td class="align-top">:</td>
            <td class="align-top" style="font-size:{{ $hurufTtl }};">{{ $ttl }}</td>
        </tr>
        <tr>
            {{-- jarak pemisah identitas pasien ↔ obat --}}
            <td colspan="3" style="height:{{ $panjangNama > 40 ? '0.8mm' : '2mm' }};"></td>
        </tr>
        <tr>
            <td class="align-top">Obat</td>
            <td class="align-top">:</td>
            <td class="align-top font-bold" style="font-size:{{ $hurufObat }}; line-height:1.15;">{{ $item->product_name ?? '-' }}</td>
        </tr>
        <tr>
            <td class="align-top">Sehari</td>
            <td class="align-top">:</td>
            <td class="align-top font-bold" style="font-size:{{ $hurufAturan }}; line-height:1.15;">
                @if ($aturan !== '')
                    {{ $aturan }}
                @elseif ($ket === '')
                    -
                @endif
                @if ($ket !== '')
                    <div style="font-size:{{ $hurufKet }};">( {{ strtoupper($ket) }} )</div>
                @endif
            </td>
        </tr>
    </table>

    {{-- ED rata kanan, sejajar "Tanggal" di atas --}}
    <div class="text-right" style="font-size:9px; line-height:1.2; margin-top:0.3mm;">
        ED : {{ $item->exp_date ?? '-' }}
    </div>
    </div>
    @endforeach
</x-pdf.layout-etiket>
