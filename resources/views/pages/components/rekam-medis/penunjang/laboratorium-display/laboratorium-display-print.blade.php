{{-- resources/views/pages/components/rekam-medis/rekam-medis/penunjang/laboratorium-display/laboratorium-display-print.blade.php --}}

<x-pdf.layout-a4-with-out-background kode="RM-06.01 · Rev.0" title="HASIL PEMERIKSAAN LABORATORIUM">

    {{-- ================================================================ --}}
    {{-- IDENTITAS PASIEN                                                   --}}
    {{-- ================================================================ --}}
    <x-slot name="patientData">
        @php
            $sex = strtoupper($header->sex ?? '');
            // Umur dihitung dari birth_date (dd/mm/yyyy) terhadap tgl periksa.
            $umur = null;
            $bd = trim((string) ($header->birth_date ?? ''));
            if ($bd !== '') {
                try {
                    $b = \Carbon\Carbon::createFromFormat('d/m/Y', $bd)->startOfDay();
                    $ref = \Carbon\Carbon::now();
                    $cd = trim((string) ($header->checkup_date ?? ''));
                    if ($cd !== '') {
                        try {
                            $ref = \Carbon\Carbon::createFromFormat('d/m/Y H:i:s', $cd);
                        } catch (\Throwable) {
                        }
                    }
                    $diff = $b->diff($ref);
                    $umur = sprintf('%d Thn, %d Bln %d Hr', $diff->y, $diff->m, $diff->d);
                } catch (\Throwable) {
                }
            }
        @endphp
        <x-pdf.identitas-pasien
            :rm="$header->reg_no ?? null"
            :nama="$header->reg_name ?? null"
            :jenisKelamin="$sex === 'L' ? 'Laki-laki' : ($sex === 'P' ? 'Perempuan' : null)"
            :tempatLahir="$header->birth_place ?? null"
            :tglLahir="$header->birth_date ?? null"
            :umur="$umur"
            :alamat="$header->address ?? null">
            <tr>
                <td class="py-0.5 text-[11px] text-gray-500 whitespace-nowrap">No. Pelayanan</td>
                <td class="py-0.5 text-[11px] px-1">:</td>
                <td class="py-0.5 text-[11px] font-bold">{{ $header->no_booking ?? '-' }}</td>
            </tr>
            <tr>
                <td class="py-0.5 text-[11px] text-gray-500 whitespace-nowrap">Tgl. Pelayanan</td>
                <td class="py-0.5 text-[11px] px-1">:</td>
                <td class="py-0.5 text-[11px]">{{ $header->tgl_pelayanan ?? '-' }}</td>
            </tr>
            <tr>
                <td class="py-0.5 text-[11px] text-gray-500 whitespace-nowrap">Tgl. Pemeriksaan</td>
                <td class="py-0.5 text-[11px] px-1">:</td>
                <td class="py-0.5 text-[11px]">{{ $header->checkup_date ?? '-' }}</td>
            </tr>
        </x-pdf.identitas-pasien>
    </x-slot>

    {{-- ================================================================ --}}
    {{-- JUDUL                                                              --}}
    {{-- ================================================================ --}}
    <div class="mb-3 text-center">

        <p class="text-[10px] text-gray-500 mt-0.5">
            Dokter Pengirim: <span class="font-semibold">{{ $header->dr_name ?? '-' }}</span>
            &nbsp;|&nbsp;
            Petugas: <span class="font-semibold">{{ $header->emp_name ?? '-' }}</span>
        </p>
    </div>

    {{-- ================================================================ --}}
    {{-- HASIL LAB INTERNAL — dikelompokkan per panel                       --}}
    {{-- ================================================================ --}}
    @if (!empty($txn))
        @php
            $grouped = collect($txn)->groupBy('clab_desc');
            $sex = strtoupper($header->sex ?? 'L');
        @endphp

        @foreach ($grouped as $panelName => $items)
            <div class="mb-3">
                {{-- Panel Header --}}
                <div class="bg-gray-800 text-white text-[10px] font-bold uppercase px-2 py-0.5 mb-0">
                    {{ $panelName }}
                </div>

                <table class="w-full text-[11px] border-collapse">
                    <thead>
                        <tr class="bg-gray-100">
                            <th class="border border-gray-400 px-2 py-0.5 text-left w-[45%]">Pemeriksaan</th>
                            <th class="border border-gray-400 px-2 py-0.5 text-center w-[20%]">Hasil</th>
                            <th class="border border-gray-400 px-2 py-0.5 text-center w-[25%]">Nilai Normal</th>
                            <th class="border border-gray-400 px-2 py-0.5 text-center w-[10%]">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($items as $item)
                            @php
                                $itemId = trim($item->clabitem_id ?? '');
                                $itemDesc = trim($item->clabitem_desc ?? '');
                                // Prefix "*" di master dipakai untuk DUA hal: judul sub-seksi yang memang tak
                                // pernah diisi (*SEDIMEN, *JENIS LEUKOSIT) DAN item hasil beneran (*BAU, *WARNA,
                                // *LENDIR, *PARASIT, ...). Penentunya ADA/TIDAKNYA hasil, bukan namanya.
                                $isHeader = $itemId === '' || (str_starts_with($itemDesc, '*') && trim((string) ($item->lab_result ?? '')) === '');

                                $useConvert = ($item->lowhigh_status ?? '') === 'Y';
                                $unitConvert = $useConvert ? (floatval($item->unit_convert ?? 1) ?: 1) : 1;
                                $unitDesc = $item->unit_desc ?? '';

                                $labResult = $useConvert
                                    ? (fmod(floatval($item->lab_result ?? 0) * $unitConvert, 1) !== 0.0
                                        ? floatval($item->lab_result) * $unitConvert
                                        : number_format(floatval($item->lab_result ?? 0) * $unitConvert))
                                    : $item->lab_result ?? '-';

                                $flagStatus = strtoupper(trim($item->lab_result_status ?? ''));
                                $isHigh = in_array($flagStatus, ['H', 'HH', 'HIGH']);
                                $isLow = in_array($flagStatus, ['L', 'LL', 'LOW']);

                                // Nilai Kritis = flag Y DAN hasil melewati AMBANG KRITIS (critical_low/high per
                                // jenis kelamin). Fallback ke perilaku lama (flag Y + abnormal) bila ambang belum diisi.
                                $genderSuffix = $sex === 'P' ? 'f' : 'm';
                                $criticalLow = $item->{'critical_low_' . $genderSuffix} ?? null;
                                $criticalHigh = $item->{'critical_high_' . $genderSuffix} ?? null;
                                $hasCriticalThreshold = ($criticalLow !== null && $criticalLow !== '') || ($criticalHigh !== null && $criticalHigh !== '');
                                $isKritis = false;
                                if (($item->nilai_kritis ?? 'N') === 'Y') {
                                    if ($hasCriticalThreshold && is_numeric($item->lab_result ?? null)) {
                                        $numericResult = floatval($item->lab_result);
                                        $isKritis =
                                            ($criticalLow !== null && $criticalLow !== '' && $numericResult <= floatval($criticalLow)) ||
                                            ($criticalHigh !== null && $criticalHigh !== '' && $numericResult >= floatval($criticalHigh));
                                    } else {
                                        $isKritis = $isHigh || $isLow;
                                    }
                                }

                                // Jenis Nilai Rujukan Kategori (lowhigh_status 'K', mis. TUBEX): kritis dari centang
                                // kategori yang cocok, label status = label kategori (NEGATIF / BORDERLINE / POSITIF).
                                $labelKategori = '';
                                if (($item->lowhigh_status ?? '') === \App\Support\KategoriNilaiRujukanLab::JENIS) {
                                    $isKritis = \App\Support\KategoriNilaiRujukanLab::kritis((string) ($item->clabitem_id ?? ''), (string) ($item->lab_result ?? ''));
                                    $labelKategori = \App\Support\KategoriNilaiRujukanLab::labelHasil((string) ($item->clabitem_id ?? ''), (string) ($item->lab_result ?? ''));
                                }

                                $normalLow = $sex === 'P' ? $item->low_limit_f ?? '' : $item->low_limit_m ?? '';
                                $normalHigh = $sex === 'P' ? $item->high_limit_f ?? '' : $item->high_limit_m ?? '';

                                if ($useConvert && $normalLow !== '' && $normalHigh !== '') {
                                    $normalLow =
                                        fmod(floatval($normalLow) * $unitConvert, 1) !== 0.0
                                            ? floatval($normalLow) * $unitConvert
                                            : number_format(floatval($normalLow) * $unitConvert);
                                    $normalHigh =
                                        fmod(floatval($normalHigh) * $unitConvert, 1) !== 0.0
                                            ? floatval($normalHigh) * $unitConvert
                                            : number_format(floatval($normalHigh) * $unitConvert);
                                }

                                // Nilai Normal + Satuan digabung. Rentang angka HANYA untuk Kuantitatif (lowhigh_status Y), sama
                                // dengan tampilan layar — item teks/kategori lama banyak menyimpan batas 0-0 (Widal, sedimen,
                                // HBsAg) yang dulu tercetak "0–0" alih-alih teks normal (NEGATIF, 0-3, NON-REACTIVE).
                                if (!$useConvert) {
                                    $normalVal = $sex === 'P' ? $item->normal_f ?? '' : $item->normal_m ?? '';
                                    $normalText = $normalVal !== '' ? "{$normalVal}  {$unitDesc}" : '-';
                                } elseif ($normalLow !== '' && $normalHigh !== '') {
                                    $normalText = "{$normalLow} – {$normalHigh}  {$unitDesc}";
                                } elseif ($normalLow !== '' && $normalHigh === '') {
                                    $normalText = "< {$normalLow}  {$unitDesc}";
                                } elseif ($normalLow === '' && $normalHigh !== '') {
                                    $normalText = "> {$normalHigh}  {$unitDesc}";
                                } else {
                                    $normalVal = $sex === 'P' ? $item->normal_f ?? '' : $item->normal_m ?? '';
                                    $normalText = $normalVal !== '' ? "{$normalVal}  {$unitDesc}" : '-';
                                }

                                $rowBg = $isHeader
                                    ? 'bg-gray-50 font-semibold'
                                    : ($isKritis
                                        ? 'bg-rose-100 ring-1 ring-rose-300'
                                        : ($isHigh
                                            ? 'bg-red-50'
                                            : ($isLow
                                                ? 'bg-blue-50'
                                                : '')));

                                $hasilClass = $isHigh
                                    ? 'font-bold text-red-700'
                                    : ($isLow
                                        ? 'font-bold text-blue-700'
                                        : '');
                            @endphp
                            <tr class="{{ $rowBg }}">
                                <td
                                    class="border border-gray-300 px-2 py-0.5 {{ $isHeader ? 'font-semibold text-gray-700' : 'text-gray-800' }}">
                                    {{ $itemDesc }}
                                </td>
                                @if ($isHeader)
                                    <td class="border border-gray-300 px-2 py-0.5" colspan="3"></td>
                                @else
                                    <td class="border border-gray-300 px-2 py-0.5 text-center {{ $hasilClass }}">
                                        {{ $labResult }}{{ $unitDesc ? '  ' . $unitDesc : '' }}
                                    </td>
                                    <td class="border border-gray-300 px-2 py-0.5 text-center text-gray-600">
                                        {{ trim($normalText) }}
                                    </td>
                                    <td class="border border-gray-300 px-2 py-0.5 text-center">
                                        @if ($isHigh)
                                            <span class="font-bold text-red-700">Tinggi</span>
                                        @elseif ($isLow)
                                            <span class="font-bold text-blue-700">Rendah</span>
                                        @elseif ($labelKategori !== '')
                                            <span class="font-bold {{ $flagStatus === 'R' ? 'text-orange-600' : ($flagStatus === 'B' ? 'text-amber-700' : 'text-green-700') }}">{{ $labelKategori }}</span>
                                        @elseif ($flagStatus === 'R')
                                            <span class="font-bold text-orange-600">Abnormal</span>
                                        @elseif ($flagStatus === 'B')
                                            <span class="font-bold text-amber-700">Borderline</span>
                                        @endif
                                        @if ($isKritis)
                                            <div class="mt-0.5">
                                                <span class="inline-flex items-center px-1 rounded text-[9px] font-bold bg-rose-700 text-white"
                                                    title="NILAI KRITIS">
                                                    KRITIS
                                                </span>
                                            </div>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endforeach
    @endif

    {{-- ================================================================ --}}
    {{-- HASIL LAB LUAR                                                     --}}
    {{-- ================================================================ --}}
    @if (!empty($txnLuar))
        <div class="mb-3">
            <div class="bg-orange-700 text-white text-[10px] font-bold uppercase px-2 py-0.5 mb-0">
                Laboratorium Luar / Rujukan
            </div>
            <table class="w-full text-[11px] border-collapse">
                <thead>
                    <tr class="bg-gray-100">
                        <th class="border border-gray-400 px-2 py-0.5 text-left w-[50%]">Pemeriksaan</th>
                        <th class="border border-gray-400 px-2 py-0.5 text-center w-[25%]">Hasil</th>
                        <th class="border border-gray-400 px-2 py-0.5 text-left w-[25%]">Nilai Normal</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($txnLuar as $luar)
                        <tr>
                            <td class="border border-gray-300 px-2 py-0.5 text-gray-800">
                                {{ trim($luar->labout_desc ?? '-') }}
                            </td>
                            <td class="border border-gray-300 px-2 py-0.5 text-center font-medium text-gray-800">
                                {{ $luar->labout_result ?? '-' }}
                            </td>
                            <td class="border border-gray-300 px-2 py-0.5 text-gray-600">
                                {{ $luar->labout_normal ?? '-' }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    {{-- ================================================================ --}}
    {{-- KESIMPULAN                                                          --}}
    {{-- ================================================================ --}}
    @if (!empty($header->checkup_kesimpulan))
        <div class="p-2 mb-3 border border-gray-400 rounded">
            <p class="text-[10px] font-bold mb-0.5">Kesimpulan:</p>
            <p class="text-[10px] text-gray-800">{!! nl2br(e($header->checkup_kesimpulan)) !!}</p>
        </div>
    @endif

    {{-- ================================================================ --}}
    {{-- FOOTER: PETUGAS & DOKTER PENANGGUNG JAWAB                          --}}
    {{-- ================================================================ --}}
    @php
        // Dokter Penanggung Jawab Lab — satu sumber dgn layar display & SATUSEHAT: dokter TTD-E paket ini,
        // belum dipilih → dokter aktif pertama Poli LABORATORIUM (App\Support\PenanggungJawabPenunjang).
        $drJawabLab = \App\Support\PenanggungJawabPenunjang::dokterPaketLab((string) ($header->checkup_no ?? ''));

        $ttdDrJawab = !empty($drJawabLab->dr_id)
            ? \App\Models\User::where('myuser_code', $drJawabLab->dr_id)->value('myuser_ttd_image')
            : null;
    @endphp

    <table class="w-full text-[10px] mt-4 border-collapse">
        <tr>
            {{-- Kiri: Waktu selesai --}}
            <td class="w-1/3 px-1 align-top">
                <p class="text-gray-600">Selesai Pemeriksaan:</p>
                <p class="font-semibold">{{ $header->waktu_selesai_pelayanan ?? '-' }}</p>
            </td>

            {{-- Tengah: Petugas Laboratorium --}}
            <td class="w-1/3 px-1 text-center" style="vertical-align: bottom;">
                <p class="mb-1">Petugas Laboratorium,</p>
                @php
                    $ttdPetugas = !empty($header->emp_id)
                        ? \App\Models\User::where('emp_id', $header->emp_id)->value('myuser_ttd_image')
                        : null;
                @endphp
                @if (!empty($ttdPetugas))
                    <img class="h-16" src="@ttdSrc($ttdPetugas)" alt="">
                @else
                    <div class="h-16">&nbsp;</div>
                @endif
                <div class="inline-block min-w-[130px] border-t border-black pt-0.5">
                    <p class="font-semibold">{{ strtoupper($header->emp_name ?? '-') }}</p>
                </div>
            </td>

            {{-- Kanan: Dokter Penanggung Jawab Lab (poli_id=22, aktif). --}}
            <td class="w-1/3 px-1 text-center" style="vertical-align: bottom;">
                <p class="mb-1">Dokter Penanggung Jawab,</p>
                @if (!empty($ttdDrJawab))
                    <img class="h-16" src="@ttdSrc($ttdDrJawab)" alt="">
                @else
                    <div class="h-16">&nbsp;</div>
                @endif
                <div class="inline-block min-w-[130px] border-t border-black pt-0.5">
                    <p class="font-semibold">{{ $drJawabLab->dr_name ?? '-' }}</p>
                </div>
            </td>
        </tr>
    </table>

</x-pdf.layout-a4-with-out-background>
