<x-pdf.layout-etiket>

    {{-- Printer thermal: tepi kiri ±2–3 mm tak tercetak → isi digeser ke kanan (padding-left).
         Semua teks HITAM pekat (abu jadi titik-titik pudar di thermal). Font Helvetica (Foxit memakai
         Arial — lebar sama); JANGAN DejaVu Sans: terlalu lebar. Isi wajib muat 1 label (1 halaman PDF):
         halaman kedua = label kedua terbuang. --}}
    <div style="padding-left:3mm; font-family:Helvetica, Arial, sans-serif; color:#000;">

    {{-- HEADER --}}
    <table class="w-full border-b border-black" style="padding-bottom:0.6mm; margin-bottom:0.8mm;" cellpadding="0" cellspacing="0">
        <tr>
            <td class="align-middle" style="width:6mm; padding-right:1mm;">
                <img src="{{ public_path('images/Logo Persegi.png') }}" alt="Logo RS" class="object-contain"
                    style="height:5.5mm; width:auto;">
            </td>
            <td class="text-left align-middle">
                <div class="font-bold" style="font-size:7pt;">RUMAH SAKIT ISLAM MADINAH</div>
            </td>
        </tr>
    </table>

    {{-- INFO PASIEN — format mengikuti etiket SIMRS lama --}}
    @php
        // L/P satu huruf — mapping eksplisit 3 cabang (jenisKelaminOptions > 2 nilai)
        $jkDesc = strtoupper($data['jenisKelamin']['jenisKelaminDesc'] ?? '');
        $lp = str_starts_with($jkDesc, 'LAKI') ? 'L' : (str_starts_with($jkDesc, 'PEREMPUAN') ? 'P' : '-');

        $nik = $data['identitas']['nik'] ?? '';
        $phone = $data['kontak']['nomerTelponSelulerPasien'] ?? '';

        // Alamat singkat: alamat + rt/rw + desa (tanpa kecamatan, model lama 1 baris).
        // Skip rt/rw & desa kalau sudah tertulis di field alamat (hindari dobel).
        $alamat = $data['identitas']['alamat'] ?? '-';
        $rt = $data['identitas']['rt'] ?? '';
        $rw = $data['identitas']['rw'] ?? '';
        $desa = $data['identitas']['desaName'] ?? '';
        $rtRw = $rt !== '' && $rw !== '' ? ltrim($rt, '0') . '/' . ltrim($rw, '0') : '';
        $adaRtRw = preg_match('#\d+\s*/\s*\d+#', $alamat);
        $adaDesa = $desa !== '' && stripos($alamat, $desa) !== false;
        $full = trim($alamat . (!$adaRtRw && $rtRw !== '' ? ' ' . $rtRw : '') . (!$adaDesa && $desa !== '' ? ' ' . $desa : ''));
    @endphp

    {{-- font-size pakai inline style — kelas arbitrary (text-[..px]) belum tentu ada di CSS build PDF --}}
    @php
        // Nama panjang (>24 huruf) dikecilkan supaya tetap 1 baris & label tak meluber ke halaman kedua
        $nama = strtoupper($data['regName'] ?? '-') . ' / ' . $lp;
    @endphp
    <div class="font-bold" style="font-size:10.5px; line-height:1.2;">
        No. RM : {{ $data['regNo'] ?? '-' }}
    </div>
    <div class="font-bold" style="font-size:9.5px; line-height:1.2;">
        NIK : {{ $nik !== '' ? $nik : '-' }}
    </div>
    <div class="font-bold" style="font-size:{{ mb_strlen($nama) > 28 ? '9.5px' : '12px' }}; line-height:1.2; margin-top:0.5mm;">
        {{ $nama }}
    </div>
    <div style="font-size:8.5px; line-height:1.25; margin-top:0.5mm;">
        {{ $data['tglLahir'] ?? '-' }} / {{ isset($data['umurTahun']) ? $data['umurTahun'] . ' tahun' : '-' }} /
        {{ strtoupper($data['tempatLahir'] ?? '-') }}
    </div>
    <div style="font-size:8.5px; line-height:1.25;">
        {{-- maks ±2 baris; lebih dari itu label meluber ke halaman kedua --}}
        {{ strtoupper(\Illuminate\Support\Str::limit($full, 70)) }}
    </div>
    {{-- No HP di bawah alamat, diberi jarak sedikit --}}
    @if ($phone !== '')
        <div style="font-size:8.5px; line-height:1.25; margin-top:1mm;">({{ $phone }})</div>
    @endif

    {{-- BARCODE: di-off dulu — space dipakai memperbesar tulisan.
         Nyalakan lagi: {!! DNS1D::getBarcodeHTML($data['regNo'] ?? '0', 'C39', 1.1, 16, 'black', false) !!} --}}

    </div>

</x-pdf.layout-etiket>
