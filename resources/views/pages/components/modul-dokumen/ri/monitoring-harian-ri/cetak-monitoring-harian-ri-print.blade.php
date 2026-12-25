{{-- resources/views/pages/components/modul-dokumen/ri/monitoring-harian-ri/cetak-monitoring-harian-ri-print.blade.php --}}
{{-- A3 mendatar, 2 halaman (depan–belakang). Dipakai RI & UGD; semua angka disusun di MonitoringHarianTrait.

     SENGAJA TIDAK memakai x-pdf.layout-a4*: layout itu menyisipkan seluruh CSS aplikasi, dan untuk
     ±1.600 sel di lembar ini dompdf butuh ±30 detik (dengan CSS kecil di bawah: ±2 detik).
     Kelas Tailwind tidak berlaku di sini — hanya kelas yang ditulis di <style>; beberapa di antaranya
     bernama sama dengan Tailwind karena dipakai komponen x-pdf.identitas-pasien. --}}
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="utf-8">
    <title>MONITORING HARIAN {{ $judulUnit }}</title>
    <style>
        @page { size: A3 landscape; margin: 20px 28px 26px 28px; }
        body { margin: 0; padding: 0; font-family: sans-serif; font-size: 10px; color: #111827; }
        table { border-collapse: collapse; border-spacing: 0; }
        td { padding: 0; }

        .kaki { position: fixed; bottom: -16px; right: 0; font-size: 8px; color: #6b7280; }
        .judul-dokumen { margin: 6px 0 8px 0; font-size: 14px; font-weight: bold; text-align: center; text-decoration: underline; }
        .halaman-baru { page-break-before: always; }

        /* Lembar jam */
        .lembar { position: relative; }
        .sel, .label, .judul { border: 1px solid #6b7280; height: 18px; line-height: 1; }
        .sel { text-align: center; }
        .label { text-align: left; padding: 0 4px; }
        .judul { height: 16px; padding: 0 4px; background: #e5e7eb; font-weight: bold; }
        .tinggi { height: 27px; }
        .tengah { text-align: center; }
        .judul.tengah { padding: 0; }
        .biasa { font-weight: normal; }
        .tebal { font-weight: bold; }
        .kecil { font-size: 8px; }
        .pudar { color: #6b7280; }
        .warna-nafas { color: #15803d; }
        .warna-suhu { color: #1d4ed8; }
        .warna-nadi { color: #dc2626; }
        .keterangan { border: 1px solid #6b7280; padding: 4px; vertical-align: top; line-height: 1.5; }
        .grafik { border: 1px solid #6b7280; vertical-align: top; }
        .grafik img { display: block; width: 1088px; height: 216px; }

        /* Kolom keterangan kanan */
        .samping { position: absolute; top: 0; left: 1346px; width: 184px; }
        .samping td.kotak { border: 1px solid #6b7280; padding: 3px 6px; vertical-align: top; font-size: 11px; }

        /* Kelas yang dipakai x-pdf.identitas-pasien */
        .py-0\.5 { padding-top: 2px; padding-bottom: 2px; }
        .px-1 { padding-left: 4px; padding-right: 4px; }
        .text-\[11px\] { font-size: 11px; }
        .text-gray-500 { color: #6b7280; }
        .font-bold { font-weight: bold; }
        .whitespace-nowrap { white-space: nowrap; }
        .align-top { vertical-align: top; }

        /* Ukuran: lewat CSS, bukan atribut width/height — dompdf membaca atribut itu sebagai pt.
           Lebar sel = lebar kolom dikurangi garis 1px dan padding: kolom label 250/300, skala 32, jam 40/48. */
        .kolom-32 { width: 31px; }
        .kolom-40 { width: 39px; }
        .kolom-48 { width: 47px; }
        .kolom-78 { width: 77px; }
        .lebar-184 { width: 184px; }
        .kolom-250 { width: 241px; }
        .kolom-300 { width: 291px; }
        .lebar-765 { width: 765px; }
        .lebar-1338 { width: 1338px; }
        .lebar-1530 { width: 1530px; }
        .tinggi-22 { height: 22px; }
        .tinggi-24 { height: 24px; }
        .tinggi-70 { height: 70px; }
        .tinggi-90 { height: 90px; }
        .tinggi-150 { height: 150px; }
    </style>
</head>

<body>
    {{-- Jejak pencetak di setiap halaman, sama seperti layout PDF bersama --}}
    <div class="kaki">
        Dicetak: {{ \Carbon\Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s') }}
        @if (filled(auth()->user()?->myuser_name))
            oleh {{ auth()->user()->myuser_name }}
        @endif
    </div>

        @php
            $identitas = $pasien['identitas'] ?? [];
            $alamatPasien = trim(
                ($identitas['alamat'] ?? '-') .
                    (!empty($identitas['rt']) ? ' RT ' . $identitas['rt'] : '') .
                    (!empty($identitas['rw']) ? '/RW ' . $identitas['rw'] : '') .
                    (!empty($identitas['desaName']) ? ', ' . $identitas['desaName'] : '') .
                    (!empty($identitas['kecamatanName']) ? ', ' . $identitas['kecamatanName'] : ''),
            );
        @endphp
    <table class="lebar-1530">
        <tr>
            <td class="lebar-765" valign="bottom">
        <x-pdf.identitas-pasien
            :rm="$pasien['regNo'] ?? null"
            :nama="$pasien['regName'] ?? null"
            :jenisKelamin="$pasien['jenisKelamin']['jenisKelaminDesc'] ?? null"
            :tempatLahir="$pasien['tempatLahir'] ?? null"
            :tglLahir="$pasien['tglLahir'] ?? null"
            :umur="$pasien['thn'] ?? null"
            :alamat="$alamatPasien">
            <tr>
                <td class="py-0.5 text-[11px] text-gray-500 whitespace-nowrap">{{ $perawatan['labelRuang'] }}</td>
                <td class="py-0.5 text-[11px] px-1">:</td>
                <td class="py-0.5 text-[11px]">{{ $perawatan['ruang'] ?: '-' }} / {{ $perawatan['kelas'] ?: '-' }}</td>
            </tr>
            <tr>
                <td class="py-0.5 text-[11px] text-gray-500 whitespace-nowrap">Tgl. Masuk</td>
                <td class="py-0.5 text-[11px] px-1">:</td>
                <td class="py-0.5 text-[11px]">{{ $perawatan['tglMasuk'] ?: '-' }}</td>
            </tr>
        </x-pdf.identitas-pasien>
            </td>
            <td class="lebar-765" valign="bottom"><x-logo.identitas :showGaris="false" /></td>
        </tr>
    </table>
    <div class="judul-dokumen">MONITORING HARIAN {{ $judulUnit }}</div>

    @php
        $angka = fn($nilai) => is_float($nilai) || is_int($nilai) ? rtrim(rtrim(number_format($nilai, 1, '.', ''), '0'), '.') : $nilai;
        $periode = $mulai->format('d/m/Y H:i') . ' s/d ' . $selesai->copy()->subMinute()->format('d/m/Y H:i');
    @endphp

    {{-- ═════════ HALAMAN 1 ═════════ --}}
    <div class="lembar">
        {{-- Kolom keterangan kanan, seperti formulir kertas. Sengaja blok tersendiri, bukan tabel
             bersarang: tabel bersarang membuat dompdf menghitung ulang ribuan sel. --}}
        <div class="samping">
                <table class="lebar-184">
                    @foreach ([
                        ['Tanggal observasi', $periode],
                        ['Masuk ruang ini', $perawatan['tglMasukRuang']],
                        ['Tanggal operasi', $perawatan['tglOperasi']],
                        ['Berat badan', filled($perawatan['beratBadan']) ? $perawatan['beratBadan'] . ' kg' : ''],
                    ] as [$labelKeterangan, $isiKeterangan])
                        <tr>
                            <td class="kotak">
                                <div class="pudar">{{ $labelKeterangan }}</div>
                                <div class="font-bold">{!! filled($isiKeterangan) ? e($isiKeterangan) : '&nbsp;' !!}</div>
                            </td>
                        </tr>
                    @endforeach
                    <tr>
                        <td class="tinggi-150 kotak">
                            <div class="pudar">Diagnosa</div>
                            <div>{!! nl2br(e(\Illuminate\Support\Str::limit($perawatan['diagnosa'], 400))) !!}</div>
                        </td>
                    </tr>
                    <tr>
                        <td class="tinggi-70 kotak">
                            <div class="pudar">Dokter primer (DPJP)</div>
                            <div class="font-bold">{{ $perawatan['dpjp'] }}</div>
                        </td>
                    </tr>
                    <tr>
                        <td class="tinggi-90 kotak">
                            <div class="pudar">Dokter konsultan</div>
                            @foreach ($perawatan['konsultanList'] as $namaKonsultan)
                                <div>{{ $namaKonsultan }}</div>
                            @endforeach
                        </td>
                    </tr>
                    <tr><td class="judul">BALANCE CAIRAN (cc)</td></tr>
                    @foreach (['Input' => $balance['input'], 'Output' => $balance['output'], 'Exces' => $balance['exces'], 'Defisit' => $balance['defisit']] as $labelBalance => $nilaiBalance)
                        <tr>
                            <td class="tinggi-24 kotak">{{ $labelBalance }} : <span class="font-bold">{{ $nilaiBalance === null ? '' : $angka($nilaiBalance) }}</span></td>
                        </tr>
                    @endforeach
                </table>
        </div>

                <table class="lebar-1338">
                    <tr>
                        <td class="kolom-250 judul">KETERANGAN</td>
                        @foreach (['R', 'S', 'TD', 'N'] as $judulSkala)
                            <td class="kolom-32 judul tengah">{{ $judulSkala }}</td>
                        @endforeach
                        @foreach ($daftarJam as $jam)
                            <td class="kolom-40 judul tengah">{{ $jam }}</td>
                        @endforeach
                    </tr>
                    <tr>
                        <td class="keterangan">
                            <div class="tebal">TANDA VITAL</div>
                            <div class="warna-nafas">R = Nafas (hijau)</div>
                            <div class="warna-suhu">S = Suhu (biru)</div>
                            <div>TD = Tekanan darah (hitam)</div>
                            <div class="warna-nadi">N = Nadi (merah)</div>
                            <div class="pudar">Kolom 7 = pukul 07:00–07:59, dan seterusnya sampai kolom 6 = pukul 06:00–06:59 besoknya.</div>
                        </td>
                        <td colspan="28" class="grafik">
                            <img src="{{ $grafik }}">
                        </td>
                    </tr>

                    @foreach ([
                        ['Nafas (x/menit)', 'nafas'],
                        ['Suhu (°C)', 'suhu'],
                        ['Tekanan darah (mmHg)', 'tekananDarah'],
                        ['Nadi (x/menit)', 'nadi'],
                    ] as [$labelBaris, $kunciBaris])
                        <tr>
                            <td colspan="5" class="label">{{ $labelBaris }}</td>
                            @foreach ($daftarJam as $kolom => $jam)
                                <td class="sel">{{ $angka($barisTandaVital[$kunciBaris][$kolom] ?? '') }}</td>
                            @endforeach
                        </tr>
                    @endforeach

                    <tr><td colspan="29" class="judul">PENUNJANG</td></tr>
                    @foreach ([
                        ['CVP (cmH2O)', 'cvp', true],
                        ['MAP (mmHg)', 'map', false],
                        ['EKG (* = catatan di halaman 2)', 'ekg', true],
                        ['Gula darah acak (mg/dL)', 'gulaDarah', false],
                    ] as [$labelBaris, $kunciBaris, $khususIntensif])
                        @continue($khususIntensif && !$intensif)
                        <tr>
                            <td colspan="5" class="label">{{ $labelBaris }}</td>
                            @foreach ($daftarJam as $kolom => $jam)
                                <td class="sel {{ $kunciBaris === 'ekg' ? 'kecil' : '' }}">{{ $khususIntensif ? $intensif['baris'][$kunciBaris][$kolom] ?? '' : $angka($barisTandaVital[$kunciBaris][$kolom] ?? '') }}</td>
                            @endforeach
                        </tr>
                    @endforeach

                    <tr><td colspan="29" class="judul">RESPON PASIEN</td></tr>
                    <tr>
                        <td colspan="5" class="label">GCS</td>
                        @foreach ($daftarJam as $kolom => $jam)
                            <td class="sel">{{ $angka($barisTandaVital['gcs'][$kolom] ?? '') }}</td>
                        @endforeach
                    </tr>
                    @if ($intensif)
                        @foreach ([
                            'GCS rinci E-V-M (T = terintubasi)' => 'gcsRinci',
                            'Posisi: 1. Miring kanan  2. Miring kiri  3. Telentang' => 'posisi',
                            'Ukuran (mm) dan reaksi pupil kanan' => 'pupil.kanan',
                            'Ukuran (mm) dan reaksi pupil kiri' => 'pupil.kiri',
                        ] as $labelBaris => $kunciBaris)
                            <tr>
                                <td colspan="5" class="label">{{ $labelBaris }}</td>
                                @foreach ($daftarJam as $kolom => $jam)
                                    <td class="sel">{{ $intensif['baris'][$kunciBaris][$kolom] ?? '' }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    @endif

                    <tr>
                        <td class="judul">CAIRAN MASUK: KOLOID / KRISTALOID</td>
                        <td colspan="4" class="judul tengah">PARAF DOKTER</td>
                        <td colspan="24" class="judul biasa">Isi sel = tetesan (Observasi Lanjutan) atau cc (Obat &amp; Cairan)</td>
                    </tr>
                    @foreach ($barisCairanMasuk as $namaCairan => $tetesanPerKolom)
                        <tr>
                            <td class="label">{{ $namaCairan }}</td>
                            <td colspan="4" class="sel"></td>
                            @foreach ($daftarJam as $kolom => $jam)
                                <td class="sel kecil">{{ $tetesanPerKolom[$kolom] ?? '' }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                    @foreach ($cairanMasuk['barisParenteral'] as $namaCairan => $volumePerKolom)
                        <tr>
                            <td class="label">{{ $namaCairan }} (cc)</td>
                            <td colspan="4" class="sel"></td>
                            @foreach ($daftarJam as $kolom => $jam)
                                <td class="sel">{{ $angka($volumePerKolom[$kolom] ?? '') }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                    @for ($barisKosong = count($barisCairanMasuk) + count($cairanMasuk['barisParenteral']); $barisKosong < 4; $barisKosong++)
                        <tr>
                            <td class="label"></td>
                            <td colspan="4" class="sel"></td>
                            @foreach ($daftarJam as $jam)
                                <td class="sel"></td>
                            @endforeach
                        </tr>
                    @endfor
                    @foreach (['Oral (cc)' => 'oral', 'NGT / Sonde (cc)' => 'ngt', 'Jumlah masuk (cc)' => 'jumlah', 'Kumulatif masuk (cc)' => 'kumulatif'] as $labelBaris => $kunciBaris)
                        @php $barisTotal = in_array($kunciBaris, ['jumlah', 'kumulatif'], true); @endphp
                        <tr>
                            <td colspan="5" @class(['label', 'tebal' => $barisTotal])>{{ $labelBaris }}</td>
                            @foreach ($daftarJam as $kolom => $jam)
                                <td @class(['sel', 'tebal' => $barisTotal])>{{ $angka($cairanMasuk[$kunciBaris][$kolom] ?? '') }}</td>
                            @endforeach
                        </tr>
                    @endforeach

                    <tr><td colspan="29" class="judul">CAIRAN KELUAR</td></tr>
                    @foreach ($cairanKeluar['baris'] as $jenisKeluar => $volumePerKolom)
                        <tr>
                            <td colspan="5" class="label">{{ $jenisKeluar }} (cc)</td>
                            @foreach ($daftarJam as $kolom => $jam)
                                <td class="sel">{{ $angka($volumePerKolom[$kolom] ?? '') }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                    @foreach (['Jumlah keluar (cc)' => 'jumlah', 'Kumulatif keluar (cc)' => 'kumulatif'] as $labelBaris => $kunciBaris)
                        <tr>
                            <td colspan="5" class="label tebal">{{ $labelBaris }}</td>
                            @foreach ($daftarJam as $kolom => $jam)
                                <td class="sel tebal">{{ $angka($cairanKeluar[$kunciBaris][$kolom] ?? '') }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </table>
    </div>

    {{-- ═════════ HALAMAN 2 ═════════ --}}
    <table class="lebar-1530 halaman-baru">
        <tr>
            <td class="tinggi-22 tebal">MONITORING HARIAN {{ $judulUnit }} (lanjutan)</td>
            <td class="tinggi-22" align="right">
                No. RM <span class="font-bold">{{ $pasien['regNo'] ?? '-' }}</span> ·
                <span class="font-bold">{{ strtoupper($pasien['regName'] ?? '-') }}</span> ·
                Tgl. Lahir {{ $pasien['tglLahir'] ?? '-' }} · Observasi {{ $periode }}
            </td>
        </tr>
    </table>

    <table class="lebar-1530">
        <thead>
            <tr>
                <td class="kolom-300 judul">KETERANGAN</td>
                <td class="kolom-78 judul tengah"></td>
                @foreach ($daftarJam as $jam)
                    <td class="kolom-48 judul tengah">{{ $jam }}</td>
                @endforeach
            </tr>
        </thead>
        <tbody>
            <tr>
                <td colspan="2" class="label">Skala nyeri (metode dan skor)</td>
                @foreach ($daftarJam as $kolom => $jam)
                    <td class="sel kecil">{{ $barisNyeri[$kolom] ?? '' }}</td>
                @endforeach
            </tr>
            @if ($intensif)
                @foreach (['superior', 'inferior'] as $ekstremitas)
                    @foreach (['Kanan', 'Kiri'] as $sisi)
                        <tr>
                            <td class="label">Kekuatan motorik: Ekstremitas {{ $ekstremitas }}</td>
                            <td class="sel">{{ $sisi }}</td>
                            @foreach ($daftarJam as $kolom => $jam)
                                <td class="sel">{{ $intensif['baris']["motorik.{$ekstremitas}{$sisi}"][$kolom] ?? '' }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                @endforeach
            @endif
            @foreach (['Terapi oksigen: cara pemberian' => 'alat', 'Terapi oksigen: aliran per menit' => 'aliran'] as $labelBaris => $kunciBaris)
                <tr>
                    <td colspan="2" class="label">{{ $labelBaris }}</td>
                    @foreach ($oksigen[$kunciBaris] as $ruas)
                        <td colspan="{{ $ruas['lebar'] }}" class="sel kecil">{{ $ruas['isi'] }}</td>
                    @endforeach
                </tr>
            @endforeach

            @if ($intensif)
                <tr><td colspan="26" class="judul">PARAMETER VENTILATOR</td></tr>
            @endif
            <tr>
                <td colspan="2" class="label">SpO2 (%)</td>
                @foreach ($daftarJam as $kolom => $jam)
                    <td class="sel">{{ $angka($barisTandaVital['spo2'][$kolom] ?? '') }}</td>
                @endforeach
            </tr>
            @if ($intensif)
                @foreach (\App\Support\Options\ObservasiIntensifOptions::VENTILATOR as $kunciBaris => $isian)
                    <tr>
                        <td colspan="2" class="label">{{ $isian['label'] }}{{ $isian['satuan'] !== '' ? ' (' . $isian['satuan'] . ')' : '' }}</td>
                        @foreach ($daftarJam as $kolom => $jam)
                            <td class="sel {{ isset($isian['min']) ? '' : 'kecil' }}">{{ $intensif['baris']["ventilator.{$kunciBaris}"][$kolom] ?? '' }}</td>
                        @endforeach
                    </tr>
                @endforeach
            @endif

            @if (!empty($intensif['catatanEkg']))
                <tr>
                    <td colspan="2" class="label">Catatan EKG (* di halaman 1)</td>
                    <td colspan="24" class="label kecil">
                        @foreach ($intensif['catatanEkg'] as $catatan)
                            <span class="font-bold">{{ $catatan['waktu'] }}</span> {{ $catatan['isi'] }}{{ $loop->last ? '' : ' · ' }}
                        @endforeach
                    </td>
                </tr>
            @endif

            <tr>
                <td class="judul">OBAT, CAIRAN &amp; TRANSFUSI DARAH (nama dan rute)</td>
                <td class="judul tengah">PARAF DOKTER</td>
                <td colspan="24" class="judul biasa">Isi sel = pukul pemberian dan dosis</td>
            </tr>
            @foreach ($barisObat as $obat)
                <tr>
                    <td class="label tinggi">{{ $obat['nama'] }}{{ $obat['rute'] !== '' ? ' (' . $obat['rute'] . ')' : '' }}</td>
                    <td class="sel"></td>
                    @foreach ($daftarJam as $kolom => $jam)
                        <td class="sel kecil">
                            @foreach ($obat['jam'][$kolom] ?? [] as $pemberian)
                                <div class="font-bold">{{ $pemberian['waktu'] }}</div>
                                <div>{{ $pemberian['dosis'] }}</div>
                            @endforeach
                        </td>
                    @endforeach
                </tr>
            @endforeach
            @for ($barisKosong = count($barisObat); $barisKosong < 18; $barisKosong++)
                <tr>
                    <td class="label tinggi"></td>
                    <td class="sel"></td>
                    @foreach ($daftarJam as $jam)
                        <td class="sel"></td>
                    @endforeach
                </tr>
            @endfor
        </tbody>
    </table>

</body>

</html>
