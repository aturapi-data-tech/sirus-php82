{{--
    Surat Pengantar Rujukan + Resume Klinis — VERSI KEMENKES (jalur SATUSEHAT langsung / format: 'kemenkes').
    Meniru contoh Kemkes 10/11/26: halaman 1 daftar isian, halaman 2 tabel I–IX ("Rujuk Balik" → "Rujukan").

    Memakai STANDAR DOKUMEN CETAK RS: x-pdf.layout-a4-with-out-background (kop x-logo.identitas
    + CSS Tailwind hasil build ter-inline). Tanpa kode formulir RM — belum ada di daftar
    /panduan-dev/koding-formulir-rm (jangan mengarang kode).

    Dasar isi: PMK 16/2024 Pasal 17. Data dari normalkan() di ⚡cetak-surat-rujukan; isi I–IX harus sama
    dengan versi BPJS (cetak-surat-rujukan-bpjs-print).

    Catatan dompdf: <table> untuk kolom (flex/grid tak didukung); kelas `underline` tak ter-render
    (Tailwind menulis text-decoration-line) → inline style; DejaVu agar °, —, · tercetak.
--}}
<x-pdf.layout-a4-with-out-background>
    <style>

        .surat-rujukan {
            margin: 0;
            font-family: 'DejaVu Serif', serif;
            font-size: 11px;
            line-height: 1.35;
            color: #000;
        }

        .judul {
            text-align: center;
            font-weight: bold;
            font-size: 13px;
            margin-bottom: 16px;
        }

        table {
            border-collapse: collapse;
        }

        td {
            vertical-align: top;
        }

        /* Daftar isian "Label : nilai" halaman 1 */
        .isian {
            width: 100%;
            margin-bottom: 12px;
        }

        .isian td {
            padding: 1px 0;
        }

        .isian .label {
            width: 200px;
        }

        .isian .titik {
            width: 12px;
        }

        .paragraf {
            text-align: justify;
            margin-bottom: 14px;
        }


        /* Halaman 2 versi Kemkes: tabel bergaris I–IX */
        .resume {
            width: 100%;
        }

        .resume > tbody > tr > td,
        .resume > tr > td {
            border: 1px solid #000;
            padding: 3px 6px;
        }

        .resume .nomor {
            width: 28px;
        }

        .resume .tebal {
            font-weight: bold;
        }

        .resume .teks {
            white-space: pre-line;
        }

        .rincian {
            width: 100%;
        }

        .rincian .nama-isian {
            width: 215px;
        }

        .rincian .titik {
            width: 12px;
        }

        .ttd td {
            text-align: center;
            padding: 1px 0;
        }
    </style>

    <div class="surat-rujukan">
    @php
        $isi = fn($nilai) => filled($nilai) ? $nilai : '-';
        $tempatTanggal = ($data['perujuk']['kota'] ? $data['perujuk']['kota'] . ', ' : '') . 'Tanggal ' . ($data['tanggal'] ?: '');
    @endphp

    {{-- ══════════════════ HALAMAN 1 — SURAT PENGANTAR RUJUKAN ══════════════════ --}}
    <div class="judul">SURAT PENGANTAR RUJUKAN</div>

    <table class="isian">
        <tr>
            <td class="label">Nomor Rujukan (SSR)</td>
            <td class="titik">:</td>
            <td style="font-weight:bold;">{{ $isi($data['noRujukan']) }}</td>
        </tr>
        <tr>
            <td class="label">Nomor Rujukan BPJS</td>
            <td class="titik">:</td>
            <td style="font-weight:bold;">{{ $isi($data['noRujukanBpjs']) }}</td>
        </tr>
        <tr>
            <td class="label">Tanggal Rujukan</td>
            <td class="titik">:</td>
            <td>{{ $isi($data['tanggal']) }}</td>
        </tr>
    </table>

    <table class="isian">
        <tr>
            <td class="label">Asal Fasyankes Perujuk</td>
            <td class="titik">:</td>
            <td>{{ $isi($data['perujuk']['nama']) }}</td>
        </tr>
        <tr>
            <td class="label">Kode Fasyankes</td>
            <td class="titik">:</td>
            <td>{{ $isi($data['perujuk']['kode']) }}</td>
        </tr>
        <tr>
            <td class="label">Alamat</td>
            <td class="titik">:</td>
            <td>{{ $isi($data['perujuk']['alamat']) }}</td>
        </tr>
    </table>

    <table class="isian" style="margin-bottom:20px;">
        <tr>
            <td class="label">Fasyankes Penerima Rujukan</td>
            <td class="titik">:</td>
            <td style="font-weight:bold;">{{ $isi($data['tujuan']['nama']) }}</td>
        </tr>
        <tr>
            <td class="label">Kode Fasyankes</td>
            <td class="titik">:</td>
            <td>{{ $isi($data['tujuan']['kode']) }}</td>
        </tr>
        <tr>
            <td class="label">Alamat</td>
            <td class="titik">:</td>
            <td>{{ $isi($data['tujuan']['alamat']) }}</td>
        </tr>
    </table>

    <div>Dengan hormat,</div>
    <div style="margin-bottom:4px;">Mohon untuk dilakukan pemeriksaan dan penanganan lebih lanjut pada pasien.</div>

    <table class="isian" style="margin-bottom:16px;">
        <tr>
            <td class="label">Nama Pasien</td>
            <td class="titik">:</td>
            <td style="font-weight:bold;">{{ $isi($data['pasien']['nama']) }}</td>
        </tr>
        <tr>
            <td class="label">No. Medical Record (MR)</td>
            <td class="titik">:</td>
            <td>{{ $isi($data['pasien']['noRm']) }}</td>
        </tr>
        <tr>
            <td class="label">Nomor Jaminan</td>
            <td class="titik">:</td>
            <td>
                {{ $isi($data['pasien']['nomorJaminan']) }}
                @if (filled($data['pasien']['jenisJaminan']))
                    ({{ $data['pasien']['jenisJaminan'] }})
                @endif
            </td>
        </tr>
        <tr>
            <td class="label">Umur</td>
            <td class="titik">:</td>
            <td>{{ $isi($data['pasien']['umur']) }}</td>
        </tr>
        <tr>
            <td class="label">Alamat Rumah</td>
            <td class="titik">:</td>
            <td>{{ $isi($data['pasien']['alamat']) }}</td>
        </tr>
        <tr>
            <td class="label">Jenis Kelamin</td>
            <td class="titik">:</td>
            <td>{{ $isi($data['pasien']['jenisKelamin']) }}</td>
        </tr>
        <tr>
            <td class="label">Diagnosis Rujukan</td>
            <td class="titik">:</td>
            <td>{{ $isi($data['diagnosaSementara']) }}</td>
        </tr>
    </table>

    <div class="paragraf">
        Rujukan telah dijelaskan kepada pasien dan atau keluarga pasien, dan telah mendapatkan persetujuan
        baik lisan maupun tertulis dari pasien dan atau keluarga pasien untuk dirujuk guna mendapatkan
        pemeriksaan dan atau pengobatan lanjutan sesuai kebutuhan pasien. Demikian kami sampaikan, atas
        perhatian saudara, kami ucapkan terima kasih.
    </div>

    {{-- Tanda tangan: tinggi tetap, tanpa flex/br (jebakan dompdf) --}}
    <table class="ttd" style="width:100%; margin-top:10px;">
        <tr>
            <td style="width:50%;">&nbsp;</td>
            <td style="width:50%;">{{ $tempatTanggal }}</td>
        </tr>
        <tr>
            <td>Nakes Fasyankes Penerima Rujukan</td>
            <td>Dokter Penanggung Jawab Pasien</td>
        </tr>
        <tr>
            <td>(Penerima Rujukan)</td>
            <td>(Perujuk)</td>
        </tr>
        <tr>
            <td style="height:70px;">&nbsp;</td>
            <td style="height:70px;">&nbsp;</td>
        </tr>
        <tr>
            <td>..................................................</td>
            <td>
                @if (filled($data['dpjp']))
                    <span style="text-decoration:underline;">{{ $data['dpjp'] }}</span>
                @else
                    ..................................................
                @endif
            </td>
        </tr>
    </table>

    <div style="margin-top:26px;">
        Nb: Data pasien rujukan telah disampaikan ke
        <strong>{{ $data['respon']['faskes'] ?: '..............................' }}</strong>
        melalui sistem informasi rujukan terintegrasi
        @if (filled($data['respon']['noRujukan']))
            dengan No. Rujukan <strong>{{ $data['respon']['noRujukan'] }}</strong>
        @endif
        dan telah mendapat persetujuan dari Dokter Penanggung Jawab Pasien (DPJP).
    </div>

    {{-- ══════════════════ HALAMAN 2 — DATA MEDIS (RESUME KLINIS) ══════════════════ --}}
    @php
        $resume = $data['resume'];
        $ttv = $resume['ttv'];
        // Daftar berhuruf a., b., c. — kosong dicetak '-'.
        $hurufList = fn(array $baris) => $baris === []
            ? '-'
            : collect($baris)->values()->map(fn($b, $i) => chr(97 + ($i % 26)) . '. ' . $b)->implode("\n");
        $angkaList = fn(array $baris) => $baris === []
            ? '-'
            : collect($baris)->values()->map(fn($b, $i) => ($i + 1) . '. ' . $b)->implode("\n");

        // Penunjang = teks bebas EMR, dipecah per baris lalu diberi huruf.
        $penunjang = collect(preg_split('/\r\n|\r|\n/', (string) $resume['penunjang']))
            ->map(fn($b) => trim($b))->filter()->values()->all();
    @endphp

    {{-- Tabel I–IX persis contoh Kemkes 10/11/26 "Data Medis (Resume Klinis)", kata "Rujuk Balik" → "Rujukan". --}}
    <div style="page-break-before:always;"></div>
    <div class="judul">DATA MEDIS (RESUME KLINIS) PASIEN RUJUKAN</div>
    <table class="resume">
        @php
            $barisIdentitas = [
                'a. Nama Pasien' => $data['pasien']['nama'],
                'b. Umur' => $data['pasien']['umur'],
                'c. Jenis Kelamin' => $data['pasien']['jenisKelamin'],
                'd. Alamat' => $data['pasien']['alamat'],
                'e. No. BPJS' => $data['pasien']['noBpjs'],
            ];
            $tandaVitalTeks = collect(['TD' => $ttv['tensi'], 'Nadi' => $ttv['nadi'], 'Suhu' => $ttv['suhu'], 'Frek. Nafas' => $ttv['nafas']])
                ->map(fn($nilai, $nama) => $nama . ': ' . $isi($nilai))->implode('   ')
                . (filled($ttv['spo2']) ? '   SpO2: ' . $ttv['spo2'] : '');
            $barisFisik = [
                'a. Keadaan Umum' => $resume['keadaanUmum'],
                'b. Tingkat Kesadaran Kualitatif' => $resume['kesadaran'],
                '    dan Kuantitatif (GCS)' => $resume['gcs'],
                'c. Tanda-Tanda Vital' => $tandaVitalTeks,
                'd. Kondisi Kelainan Bermasalah' => $resume['kelainan'],
                'e. Alergi (Ada/Tidak) Sebutkan' => $resume['alergi'],
            ];
            $bagianDaftar = [
                'VI' => ['Prosedur Diagnostik/Pemeriksaan Penunjang yang Sudah Dilakukan dan Hasilnya', $hurufList($penunjang)],
                'VII' => ['Terapi yang Telah Diberikan', $hurufList($resume['terapi'])],
                'VIII' => ['Tindakan Medis yang Telah Dilakukan', $hurufList($resume['tindakan'])],
                'IX' => ['Alasan Merujuk & Rencana Tindak Lanjut Pengobatan & Perawatan', $isi($resume['alasan'])],
            ];
        @endphp
        @foreach (['I' => ['IDENTITAS PASIEN', $barisIdentitas], 'III' => ['Pemeriksaan Fisik', $barisFisik]] as $nomorBagian => [$judulTabel, $barisTabel])
            <tr>
                <td class="nomor">{{ $nomorBagian }}</td>
                <td>
                    <div class="tebal">{{ $judulTabel }}</div>
                    <table class="rincian">
                        @foreach ($barisTabel as $namaIsian => $nilaiIsian)
                            <tr>
                                <td class="nama-isian">{!! str_replace('    ', '&nbsp;&nbsp;&nbsp;&nbsp;', e($namaIsian)) !!}</td>
                                <td class="titik">:</td>
                                <td class="teks">{{ $isi($nilaiIsian) }}</td>
                            </tr>
                        @endforeach
                    </table>
                </td>
            </tr>
            @if ($nomorBagian === 'I')
                <tr>
                    <td class="nomor">II</td>
                    <td><span class="tebal">Keluhan Pasien :</span><div class="teks">{{ $isi($resume['keluhanUtama']) }}</div></td>
                </tr>
            @endif
        @endforeach
        @foreach (['IV' => ['Diagnosa Saat Rujukan', $resume['diagnosa']], 'V' => ['Kriteria Rujukan', $resume['kriteria']]] as $nomorBagian => [$judulTabel, $daftarIsian])
            <tr>
                <td class="nomor">{{ $nomorBagian }}</td>
                <td>
                    <table class="rincian">
                        <tr>
                            <td class="nama-isian tebal">{{ $judulTabel }}</td>
                            <td class="titik">:</td>
                            <td class="teks">{{ $angkaList($daftarIsian) }}</td>
                        </tr>
                    </table>
                </td>
            </tr>
        @endforeach
        @foreach ($bagianDaftar as $nomorBagian => [$judulTabel, $teksBagian])
            <tr>
                <td class="nomor">{{ $nomorBagian }}</td>
                <td><div class="tebal">{{ $judulTabel }}</div><div class="teks">{{ $teksBagian }}</div></td>
            </tr>
        @endforeach
    </table>
    <table class="ttd" style="width:100%; margin-top:14px; page-break-inside:avoid;">
        <tr>
            <td style="width:45%;">&nbsp;</td>
            <td>{{ $tempatTanggal }}</td>
        </tr>
        <tr>
            <td>&nbsp;</td>
            <td>Dokter Penanggung Jawab Pasien (Perujuk)</td>
        </tr>
        <tr>
            <td style="height:60px;">&nbsp;</td>
            <td style="height:60px;">&nbsp;</td>
        </tr>
        <tr>
            <td>&nbsp;</td>
            <td>
                @if (filled($data['dpjp']))
                    <span style="text-decoration:underline;">{{ $data['dpjp'] }}</span>
                @else
                    ..................................................
                @endif
            </td>
        </tr>
    </table>
    </div>
</x-pdf.layout-a4-with-out-background>
