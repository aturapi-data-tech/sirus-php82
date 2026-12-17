{{-- resources/views/pages/components/modul-dokumen/ri/reaksi-transfusi-ri/cetak-reaksi-transfusi-ri-print.blade.php --}}
{{-- Dipakai BERSAMA UGD & RI (satu formulir satu kode). Payload disiapkan cetak() di actions dan buildData() di viewer. --}}

<x-pdf.layout-a4-with-out-background kode="RM-06.04 · Rev.0" title="LAPORAN REAKSI TRANSFUSI DARAH">

    <x-slot name="patientData">
        @php
            $identitas = $data['identitas'] ?? [];
            $alamatPasien = trim(
                ($identitas['alamat'] ?? '-') .
                    (!empty($identitas['rt']) ? ' RT ' . $identitas['rt'] : '') .
                    (!empty($identitas['rw']) ? '/RW ' . $identitas['rw'] : '') .
                    (!empty($identitas['desaName']) ? ', ' . $identitas['desaName'] : '') .
                    (!empty($identitas['kecamatanName']) ? ', ' . $identitas['kecamatanName'] : ''),
            );
        @endphp
        <x-pdf.identitas-pasien
            :rm="$data['regNo'] ?? null"
            :nama="$data['regName'] ?? null"
            :jenisKelamin="$data['jenisKelamin']['jenisKelaminDesc'] ?? null"
            :tempatLahir="$data['tempatLahir'] ?? null"
            :tglLahir="$data['tglLahir'] ?? null"
            :umur="$data['thn'] ?? null"
            :alamat="$alamatPasien">
            <tr>
                <td class="py-0.5 text-[11px] text-gray-500 whitespace-nowrap">No. Pelayanan</td>
                <td class="py-0.5 text-[11px] px-1">:</td>
                <td class="py-0.5 text-[11px] font-bold">{{ ($data['noPelayanan'] ?? '') ?: '-' }}</td>
            </tr>
            <tr>
                <td class="py-0.5 text-[11px] text-gray-500 whitespace-nowrap">Tgl. Pelayanan</td>
                <td class="py-0.5 text-[11px] px-1">:</td>
                <td class="py-0.5 text-[11px]">{{ ($data['tglPelayanan'] ?? '') ?: '-' }}</td>
            </tr>
        </x-pdf.identitas-pasien>
    </x-slot>

    @php
        $form = $data['entry']['form'] ?? [];
        $sudahTtd = !empty($data['entry']['finalized']);
        $isiAtauStrip = fn($nilai) => filled($nilai) ? $nilai : '-';
        // Laporan yang belum dikunci boleh dicetak untuk dilengkapi tangan: jawaban kosong = kedua kotak kosong.
        // Glyph centang tidak ada di font bawaan dompdf, jadi wajib DejaVu Sans.
        $kotak = fn(bool $dicentang) => '<span style="font-family:\'DejaVu Sans\',sans-serif;">' . ($dicentang ? '&#9745;' : '&#9744;') . '</span>';
        $demamSebelum = $form['demamSebelumTransfusi'] ?? '';
        $riwayatTransfusi = $form['riwayatTransfusi'] ?? [];
        $gejalaPerKolom = array_chunk(\App\Support\Options\ReaksiTransfusiOptions::GEJALA, 4, true);
        $sel = 'border:1px solid #000; padding:3px 5px;';
    @endphp

    <div style="font-size:11px; color:#111;">
        <div style="text-align:center; margin:-8px 0 8px;">(Untuk data dan investigasi reaksi transfusi produk darah WB, PRC, TC)</div>

        <table style="width:100%; border-collapse:collapse; margin-bottom:8px;">
            <tr>
                <td style="width:3%; vertical-align:top;">1.</td>
                <td>Mohon formulir diisi lengkap dan dikembalikan ke Bank Darah setelah pemberian transfusi selesai.</td>
            </tr>
            <tr>
                <td style="vertical-align:top;">2.</td>
                <td>Bila terjadi reaksi transfusi, formulir reaksi transfusi diisi lengkap dan dikembalikan ke BANK DARAH, disertai kantong darah yang sudah diberikan.</td>
            </tr>
        </table>

        {{-- DATA TRANSFUSI --}}
        <table style="width:100%; border-collapse:collapse;">
            @foreach ([
                ['Bangsal / Unit', $form['bangsalUnit'] ?? '', 'Tanggal', $form['tglLaporan'] ?? ''],
                ['Diagnosa Klinis', $form['diagnosaKlinis'] ?? '', 'Jenis Darah', $form['jenisDarah'] ?? ''],
                ['Jam Transfusi', $form['mulaiTransfusi'] ?? '', 'Selesai Transfusi', $form['selesaiTransfusi'] ?? ''],
                ['No. Kantong Darah', $form['nomorKantong'] ?? '', 'Volume yang sudah ditransfusikan', filled($form['volumeDitransfusikan'] ?? '') ? $form['volumeDitransfusikan'] . ' cc' : ''],
            ] as [$labelKiri, $nilaiKiri, $labelKanan, $nilaiKanan])
                <tr>
                    <td style="{{ $sel }} width:18%;">{{ $labelKiri }}</td>
                    <td style="{{ $sel }} width:32%; font-weight:bold;">{{ $isiAtauStrip($nilaiKiri) }}</td>
                    <td style="{{ $sel }} width:20%;">{{ $labelKanan }}</td>
                    <td style="{{ $sel }} width:30%; font-weight:bold;">{{ $isiAtauStrip($nilaiKanan) }}</td>
                </tr>
            @endforeach
        </table>

        {{-- DAFTAR PERIKSA --}}
        <div style="font-weight:bold; margin:10px 0 4px;">Daftar Periksa</div>
        <table style="width:100%; border-collapse:collapse;">
            @foreach (\App\Support\Options\ReaksiTransfusiOptions::DAFTAR_PERIKSA as $kunci => $label)
                @php $jawaban = $form['daftarPeriksa'][$kunci] ?? ''; @endphp
                <tr>
                    <td style="{{ $sel }}">{{ $label }}</td>
                    <td style="{{ $sel }} width:20%;">{!! $kotak($jawaban === 'Ya') !!} Ya</td>
                    <td style="{{ $sel }} width:20%;">{!! $kotak($jawaban === 'Tidak') !!} Tidak</td>
                </tr>
            @endforeach
            <tr>
                <td style="{{ $sel }}">Sebelum transfusi</td>
                <td style="{{ $sel }}">{!! $kotak($demamSebelum === 'Ya') !!} Demam</td>
                <td style="{{ $sel }}">{!! $kotak($demamSebelum === 'Tidak') !!} Tidak Demam</td>
            </tr>
        </table>

        {{-- TANDA VITAL --}}
        <table style="width:100%; border-collapse:collapse; margin-top:10px;">
            <tr style="background:#f2f2f2; font-weight:bold; text-align:center;">
                <td style="{{ $sel }}">&nbsp;</td>
                <td style="{{ $sel }} width:14%;">Jam</td>
                <td style="{{ $sel }} width:14%;">Suhu</td>
                <td style="{{ $sel }} width:16%;">Frek. Nafas</td>
                <td style="{{ $sel }} width:14%;">Nadi</td>
            </tr>
            @foreach (\App\Support\Options\ReaksiTransfusiOptions::WAKTU_TANDA_VITAL as $waktu => $label)
                @php $tandaVital = $form['tandaVital'][$waktu] ?? []; @endphp
                <tr>
                    <td style="{{ $sel }}">{{ $label }}</td>
                    <td style="{{ $sel }} text-align:center;">{{ $isiAtauStrip($tandaVital['jam'] ?? '') }}</td>
                    <td style="{{ $sel }} text-align:center;">{{ \App\Support\NilaiBersatuan::teks($tandaVital['suhu'] ?? '', '°C') }}</td>
                    <td style="{{ $sel }} text-align:center;">{{ \App\Support\NilaiBersatuan::teks($tandaVital['frekuensiNafas'] ?? '', 'x/mnt') }}</td>
                    <td style="{{ $sel }} text-align:center;">{{ \App\Support\NilaiBersatuan::teks($tandaVital['nadi'] ?? '', 'x/mnt') }}</td>
                </tr>
            @endforeach
        </table>

        {{-- GEJALA --}}
        <div style="font-weight:bold; margin:10px 0 4px;">Gejala dan Tanda Klinis</div>
        <table style="width:100%; border-collapse:collapse;">
            <tr>
                @foreach ($gejalaPerKolom as $gejalaKolom)
                    <td style="{{ $sel }} width:33%; vertical-align:top;">
                        @foreach ($gejalaKolom as $kunci => $label)
                            <div style="margin:2px 0;">{!! $kotak(!empty($form['gejala'][$kunci])) !!} {{ $label }}</div>
                        @endforeach
                    </td>
                @endforeach
            </tr>
        </table>

        {{-- PRODUK DARAH 12 JAM SEBELUMNYA --}}
        <div style="font-weight:bold; margin:10px 0 4px;">Produk darah yang diberikan 12 jam sebelumnya</div>
        <table style="width:100%; border-collapse:collapse;">
            <tr style="background:#f2f2f2; font-weight:bold; text-align:center;">
                <td rowspan="2" style="{{ $sel }}">No. Kantong Darah</td>
                <td rowspan="2" style="{{ $sel }}">Jenis Darah</td>
                <td rowspan="2" style="{{ $sel }}">Tanggal</td>
                <td colspan="2" style="{{ $sel }}">Lama Pemberian</td>
                <td rowspan="2" style="{{ $sel }}">Volume</td>
                <td rowspan="2" style="{{ $sel }}">Reaksi Transfusi</td>
            </tr>
            <tr style="background:#f2f2f2; font-weight:bold; text-align:center;">
                <td style="{{ $sel }}">Mulai</td>
                <td style="{{ $sel }}">Berhenti</td>
            </tr>
            @forelse ($riwayatTransfusi as $row)
                <tr style="text-align:center;">
                    <td style="{{ $sel }}">{{ $isiAtauStrip($row['nomorKantong'] ?? '') }}</td>
                    <td style="{{ $sel }}">{{ $isiAtauStrip($row['jenisDarah'] ?? '') }}</td>
                    <td style="{{ $sel }}">{{ $isiAtauStrip($row['tanggal'] ?? '') }}</td>
                    <td style="{{ $sel }}">{{ $isiAtauStrip($row['jamMulai'] ?? '') }}</td>
                    <td style="{{ $sel }}">{{ $isiAtauStrip($row['jamBerhenti'] ?? '') }}</td>
                    <td style="{{ $sel }}">{{ \App\Support\NilaiBersatuan::teks($row['volume'] ?? '', 'cc') }}</td>
                    <td style="{{ $sel }}">{{ $isiAtauStrip($row['reaksi'] ?? '') }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="7" style="{{ $sel }} text-align:center;">Tidak ada</td>
                </tr>
            @endforelse
        </table>

        {{-- TANDA TANGAN --}}
        <table style="width:100%; border-collapse:collapse; margin-top:12px; page-break-inside:avoid;">
            <tr>
                <td style="width:60%;">&nbsp;</td>
                <td style="text-align:center;">
                    {{ $data['identitasRs']->int_city ?? 'Tulungagung' }}, {{ $sudahTtd ? ($form['ttd']['petugasDate'] ?? '') : '........................' }}<br>
                    Mengetahui,
                    <div style="height:56px; text-align:center;">
                        @if ($sudahTtd && !empty($data['ttdPetugasPath']))
                            <img src="{{ $data['ttdPetugasPath'] }}" style="height:52px;" alt="Tanda Tangan Petugas">
                        @else
                            &nbsp;
                        @endif
                    </div>
                    ( {{ $sudahTtd ? $isiAtauStrip($form['ttd']['petugasName'] ?? '') : '........................................' }} )
                </td>
            </tr>
        </table>
    </div>
</x-pdf.layout-a4-with-out-background>
