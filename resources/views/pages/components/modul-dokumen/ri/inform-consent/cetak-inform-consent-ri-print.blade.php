{{-- resources/views/pages/components/modul-dokumen/ri/inform-consent/cetak-inform-consent-ri-print.blade.php --}}

@php
    $isSetuju = ($data['consent']['agreement'] ?? '1') === '1';
    $jcTitle = $data['consent']['jenisConsent'] ?? 'umum';
    $jcLabelTitle = match ($jcTitle) {
        'operasi' => 'OPERASI / PROSEDUR INVASIF',
        'anestesi' => 'ANESTESI & SEDASI',
        'transfusi' => 'TRANSFUSI DARAH & PRODUK DARAH',
        default => 'TINDAKAN MEDIS',
    };
    $cetakTitle = ($isSetuju ? 'FORMULIR PERSETUJUAN ' : 'FORMULIR PENOLAKAN ') . $jcLabelTitle . ' — RAWAT INAP';
@endphp

<x-pdf.layout-a4-with-out-background kode="RM-02.02 · Rev.0" :title="$cetakTitle">

    {{-- ── IDENTITAS PASIEN ── --}}
    <x-slot name="patientData">
        @php
            $id = $data['identitas'] ?? [];
            $alamatPasien = trim(
                ($id['alamat'] ?? '-') .
                    (!empty($id['rt']) ? ' RT ' . $id['rt'] : '') .
                    (!empty($id['rw']) ? '/RW ' . $id['rw'] : '') .
                    (!empty($id['desaName']) ? ', ' . $id['desaName'] : '') .
                    (!empty($id['kecamatanName']) ? ', ' . $id['kecamatanName'] : ''),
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
                <td class="py-0.5 text-[11px] font-bold">{{ data_get($data, 'dataRi.noBooking') ?: '-' }}</td>
            </tr>
            <tr>
                <td class="py-0.5 text-[11px] text-gray-500 whitespace-nowrap">Tgl. Pelayanan</td>
                <td class="py-0.5 text-[11px] px-1">:</td>
                <td class="py-0.5 text-[11px]">{{ data_get($data, 'dataRi.entryDate') ?: '-' }}</td>
            </tr>
        </x-pdf.identitas-pasien>
    </x-slot>

    @php
        $consent = $data['consent'] ?? [];
        $identitasRs = $data['identitasRs'] ?? null;
        $rsCity = $identitasRs->int_city ?? 'Tulungagung';
        $isSetuju = ($consent['agreement'] ?? '1') === '1';
        $agreementText = $isSetuju ? 'MENYETUJUI' : 'MENOLAK';
        $agreementClass = $isSetuju ? 'font-bold' : 'font-bold text-red-700';

        $hubunganMap = [
            'pasien' => 'Pasien Sendiri',
            'suami' => 'Suami',
            'istri' => 'Istri',
            'ayah' => 'Ayah',
            'ibu' => 'Ibu',
            'anak' => 'Anak',
            'saudara' => 'Saudara',
            'wali_hukum' => 'Wali Hukum',
            'lainnya' => 'Lainnya',
        ];
        $hubunganKey = $consent['waliHubungan'] ?? '';
        $hubunganText = $hubunganMap[$hubunganKey] ?? '-';
        $isPasienSendiri = $hubunganKey === 'pasien';
        $waliRoleText = $isPasienSendiri ? 'Pasien sendiri' : 'Wali — ' . $hubunganText;
    @endphp

    <table class="w-full text-[10px] border-collapse">

        {{-- PPA (Profesional Pemberi Asuhan) — sebelumnya "Dokter Tindakan" --}}
        <tr>
            <td class="border border-black px-1.5 py-0.5 font-bold align-top w-36">Profesional Pemberi Asuhan</td>
            <td class="border border-black px-1.5 py-0.5 align-top">
                {{ strtoupper($data['dokterTindakanName'] ?? '-') }}
                @if (!empty($consent['petugasPemeriksaCode']))
                    <span class="text-gray-500">(ID: {{ $consent['petugasPemeriksaCode'] }})</span>
                @endif
            </td>
        </tr>

        @php
            $jc = $consent['jenisConsent'] ?? 'umum';
            $tindakanLabelPrint = match ($jc) {
                'operasi' => 'NAMA OPERASI / PROSEDUR INVASIF',
                'anestesi' => 'TINDAKAN ANESTESI',
                'transfusi' => 'TINDAKAN TRANSFUSI / PRODUK DARAH',
                default => 'NAMA TINDAKAN / TERAPI',
            };
        @endphp

        {{-- 1) Diagnosis (WD & DD) --}}
        @if (!empty($consent['diagnosa']))
            <tr>
                <td class="border border-black px-1.5 py-0.5 font-bold align-top w-36">DIAGNOSIS (WD &amp; DD)</td>
                <td class="border border-black px-1.5 py-0.5 align-top">{{ strtoupper($consent['diagnosa']) }}</td>
            </tr>
        @endif

        {{-- 2) Dasar Diagnosis --}}
        @if (!empty($consent['dasarDiagnosis']))
            <tr>
                <td class="border border-black px-1.5 py-0.5 font-bold align-top w-36">DASAR DIAGNOSIS</td>
                <td class="border border-black px-1.5 py-0.5 align-top">{!! nl2br(e($consent['dasarDiagnosis'])) !!}</td>
            </tr>
        @endif

        {{-- 3) Tindakan (+ jenis anestesi) --}}
        <tr>
            <td class="border border-black px-1.5 py-0.5 font-bold align-top w-36">{{ $tindakanLabelPrint }}</td>
            <td class="border border-black px-1.5 py-0.5 align-top">
                {{ strtoupper($consent['tindakan'] ?? '-') }}
                @if ($jc === 'anestesi' && !empty($consent['jenisAnestesi']))
                    <span class="font-bold">— {{ strtoupper($consent['jenisAnestesi']) }}</span>
                @endif
            </td>
        </tr>

        {{-- 4) Indikasi Kedokteran --}}
        @if (!empty($consent['indikasi']))
            <tr>
                <td class="border border-black px-1.5 py-0.5 font-bold align-top w-36">INDIKASI KEDOKTERAN</td>
                <td class="border border-black px-1.5 py-0.5 align-top">{!! nl2br(e($consent['indikasi'])) !!}</td>
            </tr>
        @endif

        {{-- 5) Tata Cara --}}
        @if (!empty($consent['tataCara']))
            <tr>
                <td class="border border-black px-1.5 py-0.5 font-bold align-top">TATA CARA</td>
                <td class="border border-black px-1.5 py-0.5 align-top">{!! nl2br(e($consent['tataCara'])) !!}</td>
            </tr>
        @endif

        {{-- 6) Tujuan --}}
        @if (!empty($consent['tujuan']))
            <tr>
                <td class="border border-black px-1.5 py-0.5 font-bold align-top">TUJUAN TINDAKAN / TERAPI</td>
                <td class="border border-black px-1.5 py-0.5 align-top">{!! nl2br(e($consent['tujuan'])) !!}</td>
            </tr>
        @endif

        {{-- 7) Risiko --}}
        @if (!empty($consent['resiko']))
            <tr>
                <td class="border border-black px-1.5 py-0.5 font-bold align-top">RISIKO TINDAKAN / TERAPI</td>
                <td class="border border-black px-1.5 py-0.5 align-top">{!! nl2br(e($consent['resiko'])) !!}</td>
            </tr>
        @endif

        {{-- 8) Komplikasi --}}
        @if (!empty($consent['komplikasi']))
            <tr>
                <td class="border border-black px-1.5 py-0.5 font-bold align-top w-36">KOMPLIKASI</td>
                <td class="border border-black px-1.5 py-0.5 align-top">{!! nl2br(e($consent['komplikasi'])) !!}</td>
            </tr>
        @endif

        {{-- 9) Prognosis --}}
        @if (!empty($consent['prognosis']))
            <tr>
                <td class="border border-black px-1.5 py-0.5 font-bold align-top w-36">PROGNOSIS</td>
                <td class="border border-black px-1.5 py-0.5 align-top">{!! nl2br(e($consent['prognosis'])) !!}</td>
            </tr>
        @endif

        {{-- 10) Alternatif & Risiko --}}
        @if (!empty($consent['alternatif']))
            <tr>
                <td class="border border-black px-1.5 py-0.5 font-bold align-top">ALTERNATIF TINDAKAN &amp; RISIKO</td>
                <td class="border border-black px-1.5 py-0.5 align-top">{!! nl2br(e($consent['alternatif'])) !!}</td>
            </tr>
        @endif

        {{-- 11) Analgesia Pasca (khusus anestesi) --}}
        @if ($jc === 'anestesi' && !empty($consent['analgesiaPasca']))
            <tr>
                <td class="border border-black px-1.5 py-0.5 font-bold align-top">ANALGESIA PASCA TINDAKAN</td>
                <td class="border border-black px-1.5 py-0.5 align-top">{!! nl2br(e($consent['analgesiaPasca'])) !!}</td>
            </tr>
        @endif

        {{-- Pernyataan --}}
        <tr>
            <td colspan="2" class="border border-black px-2 py-2 text-[10px] leading-relaxed">
                <p>
                    Saya yang bertanda tangan di bawah ini,
                    <strong>{{ strtoupper($consent['wali'] ?? '-') }}</strong>
                    @if ($isPasienSendiri)
                        selaku <strong>pasien sendiri</strong>,
                    @else
                        selaku <strong>{{ $hubunganText }}</strong> dari pasien tersebut di atas,
                    @endif
                    dengan ini menyatakan bahwa saya telah mendapatkan penjelasan yang cukup
                    mengenai tindakan medis di atas dari dokter / petugas yang berwenang,
                    dengan bahasa yang saya pahami.
                </p>
                <br>
                @if ($isSetuju)
                    <p>
                        Setelah mempertimbangkan dengan seksama, saya dengan penuh kesadaran
                        <strong class="{{ $agreementClass }}">MENYETUJUI</strong>
                        dilakukannya tindakan tersebut pada diri saya / pasien, beserta segala konsekuensi medis yang
                        mungkin timbul.
                    </p>
                @else
                    <p>
                        Setelah mempertimbangkan dengan seksama, saya dengan penuh kesadaran
                        <strong class="{{ $agreementClass }}">MENOLAK</strong>
                        dilakukannya tindakan tersebut pada diri saya / pasien. Saya memahami sepenuhnya risiko medis
                        yang dapat timbul akibat penolakan ini, dan dengan ini membebaskan dokter, petugas, serta pihak
                        rumah sakit dari segala tuntutan atas akibat dari penolakan tersebut. Saya menandatangani
                        dokumen ini sebagai bukti penolakan yang sah.
                    </p>
                @endif
            </td>
        </tr>

        {{-- TTD 3 kolom (standar): Pasien/Wali | Saksi | Pemberi Informasi --}}
        <tr>
            <td colspan="2" class="border border-black px-1.5 py-1">
                <table class="w-full text-[10px]" cellpadding="0" cellspacing="0">
                    <tr>

                        {{-- Kolom 1: Pasien / Wali --}}
                        <td class="w-1/3 align-top text-center px-2 py-2">
                            <p class="font-bold mb-1">Pasien / Wali</p>
                            <p class="text-[9px] text-gray-500 mb-2">{{ $consent['signatureDate'] ?? '-' }}</p>

                            <div class="text-center my-1">
                                @if (!empty($consent['signature']))
                                    {{-- TTD BASAH: gambar TTD sengaja tidak dicetak; ditandatangani manual setelah dicetak lalu dipindai & diunggah. Aslinya: <img src="{{ \App\Support\TtdPasien::sumberGambar($consent['signature']) }}" class="h-16" alt="TTD Pasien/Wali" /> --}}<div class="h-16">&nbsp;</div>
                                @else
                                    <div class="h-16">&nbsp;</div>
                                @endif
                            </div>

                            <div
                                class="border-t border-black pt-[3px] mt-1 min-w-[120px] inline-block">
                                <p class="font-bold">{{ strtoupper($consent['wali'] ?? '-') }}</p>
                                <p class="text-[9px] text-gray-500">{{ $waliRoleText }}</p>
                                @if (!empty($consent['signatureDate']))
                                    <p class="text-[9px] text-gray-500">{{ $consent['signatureDate'] }}</p>
                                @endif
                            </div>
                        </td>

                        {{-- Garis pemisah --}}
                        <td style="border-left:1px solid #d1d5db;width:1px;"></td>

                        {{-- Kolom 2: Saksi --}}
                        <td class="w-1/3 align-top text-center px-2 py-2">
                            <p class="font-bold mb-1">Saksi</p>
                            <p class="text-[9px] text-gray-500 mb-2">{{ $consent['signatureSaksiDate'] ?? '-' }}</p>

                            <div class="text-center my-1">
                                @if (!empty($consent['signatureSaksi']))
                                    {{-- TTD BASAH: gambar TTD sengaja tidak dicetak; ditandatangani manual setelah dicetak lalu dipindai & diunggah. Aslinya: <img src="{{ \App\Support\TtdPasien::sumberGambar($consent['signatureSaksi']) }}" class="h-16" alt="TTD Saksi" /> --}}<div class="h-16">&nbsp;</div>
                                @else
                                    <div class="h-16">&nbsp;</div>
                                @endif
                            </div>

                            <div
                                class="border-t border-black pt-[3px] mt-1 min-w-[120px] inline-block">
                                <p>{{ strtoupper($consent['saksi'] ?? '..............................') }}</p>
                            </div>
                        </td>

                        {{-- Garis pemisah --}}
                        <td style="border-left:1px solid #d1d5db;width:1px;"></td>

                        {{-- Kolom 3: Pemberi Informasi --}}
                        <td class="w-1/3 align-top text-center px-2 py-2">
                            <p class="font-bold mb-1">Pemberi Informasi</p>
                            <p class="text-[9px] text-gray-500 mb-2">{{ $consent['dokterDate'] ?? '-' }}</p>

                            <div class="text-center my-1">
                                @if (!empty($data['ttdDokterPath']))
                                    <img src="{{ $data['ttdDokterPath'] }}" class="h-16" alt="TTD Dokter" />
                                @else
                                    <div class="h-16">&nbsp;</div>
                                @endif
                            </div>

                            <div
                                class="border-t border-black pt-[3px] mt-1 min-w-[120px] inline-block">
                                <p class="font-bold">
                                    {{ strtoupper($consent['dokter'] ?? '..............................') }}</p>
                                @if (!empty($consent['dokterCode']))
                                    <p class="text-[9px] text-gray-500">Kode: {{ $consent['dokterCode'] }}</p>
                                @endif
                            </div>
                        </td>

                    </tr>
                </table>
            </td>
        </tr>

    </table>

</x-pdf.layout-a4-with-out-background>
