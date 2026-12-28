<x-pdf.layout-a4-with-out-background kode="RM-07.01 · Rev.0" title="RESEP RAWAT JALAN">

    {{-- IDENTITAS PASIEN — sejajar dengan logo --}}
    @php
        // BPJS termasuk KRONIS (hijau + baris No SEP), merah = selain itu (App\Support\WarnaKlaimCetak).
        $isBpjs = \App\Support\WarnaKlaimCetak::bpjs($klaim->klaim_status ?? ($dataDaftarPoliRJ['klaimStatus'] ?? ''));
        $klaimClass = $isBpjs ? 'text-brand-green' : 'text-red-600';
    @endphp
    {{-- Dua kolom: kiri identitas pasien (standar), kanan data kunjungan.
         Lebar dipatok 540px — melebihi jatah 50% dari layout — supaya memakai
         kolom kosong 45% di dalam sel kop; sisanya masih cukup untuk blok alamat
         RS. Porsi 50/50 (bukan 62/38 seperti kwitansi RI) karena nilai di kanan
         panjang: No. SEP. Huruf 10px supaya muat.
         Lebar pakai inline style karena kelas arbitrary Tailwind tak ter-render
         di dompdf. --}}
    <x-slot name="patientData">
        <table cellpadding="0" cellspacing="0" style="width:540px;">
            <tr>
                <td class="align-top" style="width:44%;">
                    <x-pdf.identitas-pasien
                        :rm="$dataPasien['pasien']['regNo'] ?? null"
                        :nama="$dataPasien['pasien']['regName'] ?? null"
                        :jenisKelamin="$dataPasien['pasien']['jenisKelamin']['jenisKelaminDesc'] ?? null"
                        :tempatLahir="$dataPasien['pasien']['tempatLahir'] ?? null"
                        :tglLahir="$dataPasien['pasien']['tglLahir'] ?? null"
                        :umur="$dataPasien['pasien']['thn'] ?? null"
                        :alamat="$dataPasien['pasien']['identitas']['alamat'] ?? null"
                        textClass="text-[10px]"
                        class="w-full" />
                </td>

                <td class="align-top pl-2" style="width:56%;">
                    <table class="w-full" cellpadding="0" cellspacing="0">
            <tr>
                <td class="py-0.5 text-[10px] text-gray-500 whitespace-nowrap">No. Antrian Apotek</td>
                <td class="py-0.5 text-[10px] px-1">:</td>
                <td class="py-0.5 text-base leading-none font-bold">{{ !empty($dataDaftarPoliRJ['noAntrianApotek']['noAntrian']) ? 'RJ-' . str_pad($dataDaftarPoliRJ['noAntrianApotek']['noAntrian'], 4, '0', STR_PAD_LEFT) : '-' }}</td>
            </tr>
            <tr>
                <td class="py-0.5 text-[10px] text-gray-500">Tgl. Pelayanan</td>
                <td class="py-0.5 text-[10px] px-1">:</td>
                <td class="py-0.5 text-[10px] font-bold text-gray-900">
                    {{ $dataDaftarPoliRJ['rjDate'] ?? '-' }}
                    @if ($dataDaftarPoliRJ['statusPRB']['penanggungJawab']['statusPRB'] ?? false)
                        <span style="color:#dc2626"> PRB</span>
                    @endif
                    @if (($dataDaftarPoliRJ['statusResep']['status'] ?? null) === 'DITINGGAL')
                        <span style="color:#dc2626; font-size:14px; font-weight:bold"> Ditinggal</span>
                    @endif
                    {{-- Iter — sumber sama dengan toggle "Status Iter" di modal e-resep
                         (setStatusIter menulis flag ini ke JSON lalu sinkron ke
                         rstxn_rjhdrs.status_iter). Detail per-obat & qty iter ada di
                         dokumen terpisah cetak-resep-iter-rj. --}}
                    @if ($dataDaftarPoliRJ['statusIter']['penanggungJawab']['statusIter'] ?? false)
                        <span style="color:#dc2626"> Iter</span>
                    @endif
                </td>
            </tr>
            <tr>
                <td class="py-0.5 text-[10px] text-gray-500">Klaim / Poli</td>
                <td class="py-0.5 text-[10px] px-1">:</td>
                <td class="py-0.5 text-[10px] font-bold">
                    <span class="font-bold {{ $klaimClass }}">{{ $klaim->klaim_desc ?? 'Asuransi Lain' }}</span>
                    / {{ $dataDaftarPoliRJ['poliDesc'] ?? '-' }}
                </td>
            </tr>
            @if ($isBpjs)
                <tr>
                    <td class="py-0.5 text-[10px] text-gray-500">No SEP</td>
                    <td class="py-0.5 text-[10px] px-1">:</td>
                    <td class="py-0.5 text-[10px] font-bold tracking-wide text-gray-900">
                        {{ $dataDaftarPoliRJ['sep']['noSep'] ?? '-' }}
                    </td>
                </tr>
            @endif
                    </table>
                </td>
            </tr>
        </table>
    </x-slot>

    {{-- KONTEN UTAMA: Obat (kiri) + Telaah (kanan) --}}
    <table class="w-full mb-4" cellpadding="0" cellspacing="0">
        <tr>

            {{-- KIRI: Daftar Obat --}}
            <td class="w-1/2 align-top" style="padding-right:12px;">

                {{-- Non Racikan --}}
                @isset($dataDaftarPoliRJ['eresep'])
                    <table class="w-full mb-3" cellpadding="0" cellspacing="0">
                        <thead>
                            <tr class="bg-gray-50 border-t border-b border-gray-400">
                                <th class="py-1 text-[10px] font-semibold text-gray-900 text-left w-8">Jenis</th>
                                <th class="py-1 text-[10px] font-semibold text-gray-900 text-left">Nama Obat</th>
                                <th class="py-1 text-[10px] font-semibold text-gray-900 text-center w-12">Jml</th>
                                <th class="py-1 text-[10px] font-semibold text-gray-900 text-center w-24">Signa</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($dataDaftarPoliRJ['eresep'] as $eresep)
                                <tr class="border-b border-gray-100">
                                    <td class="py-1 text-[10px] text-gray-700 text-center uppercase">R/</td>
                                    <td class="py-1 text-[10px] text-gray-900 uppercase">
                                        {{ $eresep['productName'] ?? '-' }}
                                    </td>
                                    <td class="py-1 text-[10px] text-gray-900 text-center uppercase">
                                        No. {{ $eresep['qty'] ?? '-' }}
                                    </td>
                                    <td class="py-1 text-[10px] text-gray-900 text-center uppercase">
                                        S {{ $eresep['signaX'] ?? '-' }}dd{{ $eresep['signaHari'] ?? '-' }}
                                        @if (!empty($eresep['catatanKhusus']))
                                            ({{ $eresep['catatanKhusus'] }})
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endisset

                {{-- Racikan --}}
                @isset($dataDaftarPoliRJ['eresepRacikan'])
                    @php $prevRacikan = null; @endphp
                    <table class="w-full" cellpadding="0" cellspacing="0">
                        <thead>
                            <tr class="bg-gray-50 border-t border-b border-gray-400">
                                <th class="py-1 text-[10px] font-semibold text-gray-900 text-left w-12">Racikan</th>
                                <th class="py-1 text-[10px] font-semibold text-gray-900 text-left">Nama Obat</th>
                                <th class="py-1 text-[10px] font-semibold text-gray-900 text-center w-16">Jml</th>
                                <th class="py-1 text-[10px] font-semibold text-gray-900 text-center w-24">Signa</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($dataDaftarPoliRJ['eresepRacikan'] as $eresep)
                                @isset($eresep['jenisKeterangan'])
                                    <tr
                                        class="{{ $prevRacikan !== ($eresep['noRacikan'] ?? null) ? 'border-t-2 border-gray-400' : 'border-t border-gray-100' }}">
                                        <td class="py-1 text-[10px] text-gray-700 text-center uppercase">
                                            {{ $eresep['noRacikan'] ?? '-' }}/
                                        </td>
                                        <td class="py-1 text-[10px] text-gray-900 uppercase">
                                            {{ $eresep['productName'] ?? '-' }}
                                            @if (!empty($eresep['dosis']))
                                                &mdash; {{ $eresep['dosis'] }}
                                            @endif
                                        </td>
                                        <td class="py-1 text-[10px] text-gray-900 text-center uppercase">
                                            @if (!empty($eresep['qty']))
                                                Jml Racikan {{ $eresep['qty'] }}{{ !empty($eresep['takar']) ? ' ' . $eresep['takar'] : '' }}
                                            @endif
                                        </td>
                                        <td class="py-1 text-[10px] text-gray-900 text-center uppercase">
                                            {{-- Tidak bergantung Jml: aturan pakai tetap tercetak walau Jml kosong --}}
                                            @if (!empty($eresep['catatan']))
                                                ({{ $eresep['catatan'] }})
                                            @endif
                                            {{ \App\Support\Options\RacikanOptions::teksSigna($eresep['catatanKhusus'] ?? '') }}
                                        </td>
                                    </tr>
                                    @php $prevRacikan = $eresep['noRacikan']; @endphp
                                @endisset
                            @endforeach
                        </tbody>
                    </table>
                @endisset

            </td>

            {{-- KANAN: Telaah Resep + Telaah Obat --}}
            <td class="w-1/2 align-top" style="padding-left:12px; border-left:1px solid #d1d5db;">

                {{-- Telaah Resep --}}
                <table class="w-full mb-3" cellpadding="0" cellspacing="0">
                    <thead>
                        <tr class="bg-gray-50 border-t border-b border-gray-400">
                            <th class="py-0.5 text-[9px] font-semibold text-gray-900 text-left">Pengkajian Resep</th>
                            <th class="py-0.5 text-[9px] font-semibold text-gray-900 text-center w-8">*</th>
                            <th class="py-0.5 text-[9px] font-semibold text-gray-900 text-left w-20">Ket.</th>
                        </tr>
                    </thead>
                    <tbody>
                        @php
                            $telaahResepFields = [
                                'kejelasanTulisanResep' => 'Kejelasan Tulisan Resep',
                                'tepatObat' => 'Tepat Obat',
                                'tepatDosis' => 'Tepat Dosis',
                                'tepatRute' => 'Tepat Rute',
                                'tepatWaktu' => 'Tepat Waktu',
                                'duplikasi' => 'Duplikasi',
                                'alergi' => 'Alergi',
                                'interaksiObat' => 'Interaksi Obat',
                                'bbPasienAnak' => 'Berat Badan Pasien Anak',
                                'kontraIndikasiLain' => 'Kontra Indikasi Lain',
                                // 5 butir tambahan (2026-08-21, Q0007 SATUSEHAT) — tampil di layar, wajib ikut tercetak
                                'identitasDokter' => 'Identitas & Paraf Dokter',
                                'tanggalResep' => 'Tanggal Resep',
                                'ruanganAsalResep' => 'Ruangan/Unit Asal Resep',
                                'stabilitasObat' => 'Stabilitas Obat',
                                'ketepatanIndikasi' => 'Ketepatan Indikasi & Waktu Penggunaan',
                            ];
                        @endphp
                        @foreach ($telaahResepFields as $key => $label)
                            <tr class="border-b border-gray-100">
                                <td class="py-0.5 text-[9px] leading-tight text-gray-700">{{ $label }}</td>
                                <td class="py-0.5 text-[9px] leading-tight text-gray-900 text-center">
                                    {{ $dataDaftarPoliRJ['telaahResep'][$key][$key] ?? '-' }}
                                </td>
                                <td class="py-0.5 text-[9px] leading-tight text-gray-700">
                                    {{ $dataDaftarPoliRJ['telaahResep'][$key]['desc'] ?? '-' }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>

                {{-- Telaah Obat --}}
                <table class="w-full" cellpadding="0" cellspacing="0">
                    <thead>
                        <tr class="bg-gray-50 border-t border-b border-gray-400">
                            <th class="py-0.5 text-[9px] font-semibold text-gray-900 text-left">Pengkajian Obat</th>
                            <th class="py-0.5 text-[9px] font-semibold text-gray-900 text-center w-8">*</th>
                            <th class="py-0.5 text-[9px] font-semibold text-gray-900 text-left w-20">Ket.</th>
                        </tr>
                    </thead>
                    <tbody>
                        @php
                            $telaahObatFields = [
                                'obatdgnResep' => 'Obat dgn Resep',
                                'jmlDosisdgnResep' => 'Jml / Dosis dgn Resep',
                                'rutedgnResep' => 'Rute dgn Resep',
                                'waktuFrekPemberiandgnResep' => 'Waktu dan Frekuensi Pemberian',
                            ];
                        @endphp
                        @foreach ($telaahObatFields as $key => $label)
                            <tr class="border-b border-gray-100">
                                <td class="py-0.5 text-[9px] leading-tight text-gray-700">{{ $label }}</td>
                                <td class="py-0.5 text-[9px] leading-tight text-gray-900 text-center">
                                    {{ $dataDaftarPoliRJ['telaahObat'][$key][$key] ?? '-' }}
                                </td>
                                <td class="py-0.5 text-[9px] leading-tight text-gray-700">
                                    {{ $dataDaftarPoliRJ['telaahObat'][$key]['desc'] ?? '-' }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>

            </td>
        </tr>
    </table>

    <hr class="mb-4 border-gray-300">

    {{-- TANDA TANGAN --}}
    <table class="w-full text-[10px]" cellpadding="0" cellspacing="0">
        <tr>

            {{-- Dokter Pemeriksa --}}
            <td class="w-1/4 text-center align-top">
                <p class="text-gray-700">
                    Tulungagung, {{ $dataDaftarPoliRJ['rjDate'] ?? \Carbon\Carbon::now()->translatedFormat('d F Y') }}
                </p>
                <p class="mb-1 text-gray-700">Dokter Pemeriksa</p>
                @php
                    $drId = $dataDaftarPoliRJ['drId'] ?? null;
                    $drUser = $drId ? \App\Models\User::where('myuser_code', $drId)->first() : null;
                @endphp
                @if ($drUser && $drUser->myuser_ttd_image)
                    <img class="h-16" src="@ttdSrc($drUser->myuser_ttd_image)" alt="">
                @else
                    <div class="h-16">&nbsp;</div>
                @endif
                <div class="inline-block pt-1 border-t border-gray-400" style="min-width:120px;">
                    <span class="text-gray-900">
                        {{ $dataDaftarPoliRJ['perencanaan']['pengkajianMedis']['drPemeriksa'] ?? ($dokter->dr_name ?? 'Dokter Pemeriksa') }}
                    </span>
                </div>
                @if ($drUser && $drUser->myuser_sip)
                    <div class="text-gray-500">SIP: {{ $drUser->myuser_sip }}</div>
                @endif
            </td>

            {{-- Pengkajian Resep --}}
            <td class="w-1/4 text-center align-top">
                <p class="mb-1 text-gray-700">Pengkajian Resep</p>
                @php
                    $trCode = $dataDaftarPoliRJ['telaahResep']['penanggungJawab']['userLogCode'] ?? null;
                    $trUser = $trCode ? \App\Models\User::where('myuser_code', $trCode)->first() : null;
                @endphp
                @if ($trUser && $trUser->myuser_ttd_image)
                    <img class="h-16" src="@ttdSrc($trUser->myuser_ttd_image)" alt="">
                @else
                    <div class="h-16">&nbsp;</div>
                @endif
                <div class="inline-block pt-1 border-t border-gray-400" style="min-width:120px;">
                    <span class="text-gray-900">
                        {{ $dataDaftarPoliRJ['telaahResep']['penanggungJawab']['userLog'] ?? 'Pengkajian Resep' }}
                    </span>
                </div>
            </td>

            {{-- Pengkajian Obat --}}
            <td class="w-1/4 text-center align-top">
                <p class="mb-1 text-gray-700">Pengkajian Obat</p>
                @php
                    $toCode = $dataDaftarPoliRJ['telaahObat']['penanggungJawab']['userLogCode'] ?? null;
                    $toUser = $toCode ? \App\Models\User::where('myuser_code', $toCode)->first() : null;
                @endphp
                @if ($toUser && $toUser->myuser_ttd_image)
                    <img class="h-16" src="@ttdSrc($toUser->myuser_ttd_image)" alt="">
                @else
                    <div class="h-16">&nbsp;</div>
                @endif
                <div class="inline-block pt-1 border-t border-gray-400" style="min-width:120px;">
                    <span class="text-gray-900">
                        {{ $dataDaftarPoliRJ['telaahObat']['penanggungJawab']['userLog'] ?? 'Pengkajian Obat' }}
                    </span>
                </div>
            </td>

            {{-- Tanda Tangan Pasien --}}
            <td class="w-1/4 text-center align-top">
                <p class="mb-1 text-gray-700">Tanda Tangan Pasien</p>
                <div class="h-16">&nbsp;</div>
                <div class="inline-block pt-1 border-t border-gray-400" style="min-width:120px;">
                    <span class="text-gray-900">
                        {{ strtoupper($dataPasien['pasien']['regName'] ?? '') }}
                    </span>
                </div>
            </td>

        </tr>
    </table>

</x-pdf.layout-a4-with-out-background>
