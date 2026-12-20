@props([
    'newForm' => [],
    'isFormLocked' => false,
    'tampilKematianPerempuan' => false,
    'tampilKematianBayi' => false,
    // Pembeda id checkbox bila dua formulir terbuka di satu halaman (mis. rjNo / riHdrNo).
    'idUnik' => '',
])
{{--
    Isian SERTIFIKAT MEDIS PENYEBAB KEMATIAN (SMPK, Lampiran 1 v1.5) — dipakai formulir Surat Kematian UGD & RI.
    wire:model menunjuk ke newForm.* milik komponen Livewire pemanggil; aturan validasi & nilai awal di
    App\Support\Options\SmpkOptions (aturanValidasi / isianKosong). Field "Penyebab langsung (a)" = newForm.sebabKematian.
--}}
<div class="space-y-4">
<div class="pt-4 border-t border-hairline dark:border-gray-700">
    <h4 class="text-sm font-semibold tracking-wide uppercase text-muted dark:text-gray-400">Informasi Kematian</h4>
    <p class="mt-1 text-sm text-muted dark:text-gray-400">Sertifikat Medis Penyebab Kematian (SMPK) — format Kemenkes, dikirim ke SATUSEHAT setelah ditandatangani dokter.</p>
</div>
<div class="grid grid-cols-1 gap-4 md:grid-cols-3">
    <div>
        <x-input-label value="Meninggal Sebelum Tiba" :required="true" />
        <x-select-input wire:model="newForm.deadOnArrival" :disabled="$isFormLocked" :error="$errors->has('newForm.deadOnArrival')" class="mt-1">
            <option value="">Pilih...</option>
            @foreach (\App\Support\Options\SmpkOptions::labelList(['ya' => ['label' => 'Ya — meninggal sebelum tiba (DoA)'], 'tidak' => ['label' => 'Tidak — meninggal saat dirawat']]) as $kunciPilihan => $labelPilihan)
                <option value="{{ $kunciPilihan }}">{{ $labelPilihan }}</option>
            @endforeach
        </x-select-input>
        <x-input-error :messages="$errors->get('newForm.deadOnArrival')" class="mt-1" />
    </div>
    <div>
        <x-input-label value="Cara Kematian" :required="true" />
        <x-select-input wire:model.live="newForm.caraKematian" :disabled="$isFormLocked" :error="$errors->has('newForm.caraKematian')" class="mt-1">
            <option value="">Pilih...</option>
            @foreach (\App\Support\Options\SmpkOptions::labelList(\App\Support\Options\SmpkOptions::CARA_KEMATIAN) as $kunciPilihan => $labelPilihan)
                <option value="{{ $kunciPilihan }}">{{ $labelPilihan }}</option>
            @endforeach
        </x-select-input>
        <x-input-error :messages="$errors->get('newForm.caraKematian')" class="mt-1" />
    </div>
    @if (($newForm['caraKematian'] ?? '') === 'lainnya')
    <div>
        <x-input-label value="Cara Kematian Lainnya" :required="true" />
        <x-text-input wire:model.blur="newForm.caraKematianLainnya" placeholder="Sebutkan..." :disabled="$isFormLocked"
            :error="$errors->has('newForm.caraKematianLainnya')" class="w-full mt-1" />
        <x-input-error :messages="$errors->get('newForm.caraKematianLainnya')" class="mt-1" />
    </div>
    @endif
</div>
<div class="pt-4 border-t border-hairline dark:border-gray-700">
    <h4 class="text-sm font-semibold tracking-wide uppercase text-muted dark:text-gray-400">Penyebab Kematian</h4>
    <p class="mt-1 text-sm text-muted dark:text-gray-400">Tulis dari penyebab langsung (a) mundur ke penyebab dasar (b, c, d). Selang waktu = perkiraan sejak kondisi itu mulai; pilih "tidak diketahui" bila tidak dapat diperkirakan.</p>
</div>
<div class="space-y-3">
    @foreach (['a' => 'sebabKematian', 'b' => 'penyebabB', 'c' => 'penyebabC', 'd' => 'penyebabD', 'lain' => 'kondisiLain'] as $kunciBaris => $kunciPenyebab)
        @php $akhiranBaris = ucfirst($kunciBaris); @endphp
        <div class="grid grid-cols-1 gap-2 md:grid-cols-3" wire:key="smpk-baris-{{ $kunciBaris }}">
            <div class="md:col-span-2">
                <x-input-label :value="$kunciBaris === 'lain' ? 'Kondisi lain yang berkontribusi pada kematian' : \App\Support\Options\SmpkOptions::BARIS_PENYEBAB[$kunciBaris]['label']"
                    :required="$kunciBaris === 'a'" />
                <x-text-input wire:model.blur="newForm.{{ $kunciPenyebab }}" :disabled="$isFormLocked"
                    :error="$errors->has('newForm.' . $kunciPenyebab)" class="w-full mt-1" />
                <x-input-error :messages="$errors->get('newForm.' . $kunciPenyebab)" class="mt-1" />
            </div>
            <div>
                <x-input-label :value="$kunciBaris === 'lain' ? 'Selang waktu sampai kematian' : \App\Support\Options\SmpkOptions::BARIS_PENYEBAB[$kunciBaris]['labelInterval']" />
                <div class="flex gap-2 mt-1">
                    <div class="w-24 shrink-0">
                        <x-text-input wire:model.blur="newForm.intervalNilai{{ $akhiranBaris }}" :disabled="$isFormLocked"
                            :error="$errors->has('newForm.intervalNilai' . $akhiranBaris)" class="w-full" />
                    </div>
                    <x-select-input wire:model.blur="newForm.intervalSatuan{{ $akhiranBaris }}" :disabled="$isFormLocked"
                        :error="$errors->has('newForm.intervalSatuan' . $akhiranBaris)">
                        <option value="">Satuan...</option>
                        @foreach (\App\Support\Options\SmpkOptions::labelList(\App\Support\Options\SmpkOptions::SATUAN_INTERVAL) as $kunciSatuan => $labelSatuan)
                            <option value="{{ $kunciSatuan }}">{{ $labelSatuan }}</option>
                        @endforeach
                    </x-select-input>
                </div>
                <x-input-error :messages="array_merge($errors->get('newForm.intervalNilai' . $akhiranBaris), $errors->get('newForm.intervalSatuan' . $akhiranBaris))" class="mt-1" />
            </div>
        </div>
    @endforeach
</div>
@if (!in_array($newForm['caraKematian'] ?? '', \App\Support\Options\SmpkOptions::CARA_KEMATIAN_TANPA_PENYEBAB_EKSTERNAL, true))
<div class="pt-4 border-t border-hairline dark:border-gray-700">
    <h4 class="text-sm font-semibold tracking-wide uppercase text-muted dark:text-gray-400">Penyebab Eksternal</h4>
    <p class="mt-1 text-sm text-muted dark:text-gray-400">Muncul karena cara kematian bukan sakit: kecelakaan, kekerasan, keracunan, dan sebagainya.</p>
</div>
<div class="grid grid-cols-1 gap-4 md:grid-cols-3">
    <div>
        <x-input-label value="Tanggal / Jam Kejadian" />
        <x-text-input wire:model.blur="newForm.tanggalKejadianEksternal" placeholder="dd/mm/yyyy hh:mm:ss" :disabled="$isFormLocked"
            :error="$errors->has('newForm.tanggalKejadianEksternal')" class="w-full mt-1" />
        <x-input-error :messages="$errors->get('newForm.tanggalKejadianEksternal')" class="mt-1" />
    </div>
    <div>
        <x-input-label value="Deskripsi Penyebab / Jenis Racun" />
        <x-text-input wire:model.blur="newForm.deskripsiPenyebabEksternal" placeholder="" :disabled="$isFormLocked"
            :error="$errors->has('newForm.deskripsiPenyebabEksternal')" class="w-full mt-1" />
        <x-input-error :messages="$errors->get('newForm.deskripsiPenyebabEksternal')" class="mt-1" />
    </div>
    <div>
        <x-input-label value="Tempat Kejadian" />
        <x-select-input wire:model.live="newForm.tempatKejadianEksternal" :disabled="$isFormLocked" :error="$errors->has('newForm.tempatKejadianEksternal')" class="mt-1">
            <option value="">Pilih...</option>
            @foreach (\App\Support\Options\SmpkOptions::labelList(\App\Support\Options\SmpkOptions::TEMPAT_KEJADIAN) as $kunciPilihan => $labelPilihan)
                <option value="{{ $kunciPilihan }}">{{ $labelPilihan }}</option>
            @endforeach
        </x-select-input>
        <x-input-error :messages="$errors->get('newForm.tempatKejadianEksternal')" class="mt-1" />
    </div>
    @if (($newForm['tempatKejadianEksternal'] ?? '') === 'lainnya')
    <div>
        <x-input-label value="Tempat Kejadian Lainnya" />
        <x-text-input wire:model.blur="newForm.tempatKejadianEksternalLainnya" placeholder="Sebutkan..." :disabled="$isFormLocked"
            :error="$errors->has('newForm.tempatKejadianEksternalLainnya')" class="w-full mt-1" />
        <x-input-error :messages="$errors->get('newForm.tempatKejadianEksternalLainnya')" class="mt-1" />
    </div>
    @endif
</div>
@endif
@if ($tampilKematianPerempuan)
<div class="pt-4 border-t border-hairline dark:border-gray-700">
    <h4 class="text-sm font-semibold tracking-wide uppercase text-muted dark:text-gray-400">Kematian Perempuan</h4>
    <p class="mt-1 text-sm text-muted dark:text-gray-400">Untuk perempuan usia 10–54 tahun.</p>
</div>
<div class="grid grid-cols-1 gap-4 md:grid-cols-3">
    <div>
        <x-input-label value="Hamil dalam 1 tahun terakhir" />
        <x-select-input wire:model="newForm.riwayatHamilSetahun" :disabled="$isFormLocked" :error="$errors->has('newForm.riwayatHamilSetahun')" class="mt-1">
            <option value="">Pilih...</option>
            @foreach (\App\Support\Options\SmpkOptions::labelList(\App\Support\Options\SmpkOptions::YA_TIDAK) as $kunciPilihan => $labelPilihan)
                <option value="{{ $kunciPilihan }}">{{ $labelPilihan }}</option>
            @endforeach
        </x-select-input>
        <x-input-error :messages="$errors->get('newForm.riwayatHamilSetahun')" class="mt-1" />
    </div>
    <div>
        <x-input-label value="Kondisi saat meninggal (bila pernah hamil)" />
        <x-select-input wire:model="newForm.kondisiSaatMeninggal" :disabled="$isFormLocked" :error="$errors->has('newForm.kondisiSaatMeninggal')" class="mt-1">
            <option value="">Pilih...</option>
            @foreach (\App\Support\Options\SmpkOptions::labelList(\App\Support\Options\SmpkOptions::KONDISI_PEREMPUAN) as $kunciPilihan => $labelPilihan)
                <option value="{{ $kunciPilihan }}">{{ $labelPilihan }}</option>
            @endforeach
        </x-select-input>
        <x-input-error :messages="$errors->get('newForm.kondisiSaatMeninggal')" class="mt-1" />
    </div>
    <div>
        <x-input-label value="Kehamilan berkontribusi pada kematian" />
        <x-select-input wire:model="newForm.kehamilanBerkontribusi" :disabled="$isFormLocked" :error="$errors->has('newForm.kehamilanBerkontribusi')" class="mt-1">
            <option value="">Pilih...</option>
            @foreach (\App\Support\Options\SmpkOptions::labelList(\App\Support\Options\SmpkOptions::YA_TIDAK) as $kunciPilihan => $labelPilihan)
                <option value="{{ $kunciPilihan }}">{{ $labelPilihan }}</option>
            @endforeach
        </x-select-input>
        <x-input-error :messages="$errors->get('newForm.kehamilanBerkontribusi')" class="mt-1" />
    </div>
</div>
@endif
@if ($tampilKematianBayi)
<div class="pt-4 border-t border-hairline dark:border-gray-700">
    <h4 class="text-sm font-semibold tracking-wide uppercase text-muted dark:text-gray-400">Kematian Janin / Bayi</h4>
    <p class="mt-1 text-sm text-muted dark:text-gray-400">Untuk bayi di bawah 1 tahun. Data ibu dikirim dengan rujukan ke pasien ibu bila ibu tercatat ber-IHS.</p>
</div>
<div class="grid grid-cols-1 gap-4 md:grid-cols-3">
    <div>
        <x-input-label value="Kehamilan kembar" />
        <x-select-input wire:model="newForm.kehamilanKembar" :disabled="$isFormLocked" :error="$errors->has('newForm.kehamilanKembar')" class="mt-1">
            <option value="">Pilih...</option>
            @foreach (\App\Support\Options\SmpkOptions::labelList(\App\Support\Options\SmpkOptions::YA_TIDAK) as $kunciPilihan => $labelPilihan)
                <option value="{{ $kunciPilihan }}">{{ $labelPilihan }}</option>
            @endforeach
        </x-select-input>
        <x-input-error :messages="$errors->get('newForm.kehamilanKembar')" class="mt-1" />
    </div>
    <div>
        <x-input-label value="Lahir mati" />
        <x-select-input wire:model="newForm.lahirMati" :disabled="$isFormLocked" :error="$errors->has('newForm.lahirMati')" class="mt-1">
            <option value="">Pilih...</option>
            @foreach (\App\Support\Options\SmpkOptions::labelList(\App\Support\Options\SmpkOptions::YA_TIDAK) as $kunciPilihan => $labelPilihan)
                <option value="{{ $kunciPilihan }}">{{ $labelPilihan }}</option>
            @endforeach
        </x-select-input>
        <x-input-error :messages="$errors->get('newForm.lahirMati')" class="mt-1" />
    </div>
    <div>
        <x-input-label value="Lama bertahan hidup bila kurang dari 24 jam (jam)" />
        <x-text-input wire:model.blur="newForm.lamaHidupJam" placeholder="" :disabled="$isFormLocked"
            :error="$errors->has('newForm.lamaHidupJam')" class="w-full mt-1" />
        <x-input-error :messages="$errors->get('newForm.lamaHidupJam')" class="mt-1" />
    </div>
    <div>
        <x-input-label value="Berat lahir (gram)" />
        <x-text-input wire:model.blur="newForm.beratLahirGram" placeholder="" :disabled="$isFormLocked"
            :error="$errors->has('newForm.beratLahirGram')" class="w-full mt-1" />
        <x-input-error :messages="$errors->get('newForm.beratLahirGram')" class="mt-1" />
    </div>
    <div>
        <x-input-label value="Usia kehamilan (minggu)" />
        <x-text-input wire:model.blur="newForm.usiaKehamilanMinggu" placeholder="" :disabled="$isFormLocked"
            :error="$errors->has('newForm.usiaKehamilanMinggu')" class="w-full mt-1" />
        <x-input-error :messages="$errors->get('newForm.usiaKehamilanMinggu')" class="mt-1" />
    </div>
    <div>
        <x-input-label value="Usia ibu (tahun)" />
        <x-text-input wire:model.blur="newForm.usiaIbuTahun" placeholder="" :disabled="$isFormLocked"
            :error="$errors->has('newForm.usiaIbuTahun')" class="w-full mt-1" />
        <x-input-error :messages="$errors->get('newForm.usiaIbuTahun')" class="mt-1" />
    </div>
    <div>
        <x-input-label value="Kondisi ibu yang mempengaruhi janin/neonatal" />
        <x-select-input wire:model.live="newForm.kondisiIbu" :disabled="$isFormLocked" :error="$errors->has('newForm.kondisiIbu')" class="mt-1">
            <option value="">Pilih...</option>
            @foreach (\App\Support\Options\SmpkOptions::labelList(\App\Support\Options\SmpkOptions::KONDISI_IBU) as $kunciPilihan => $labelPilihan)
                <option value="{{ $kunciPilihan }}">{{ $labelPilihan }}</option>
            @endforeach
        </x-select-input>
        <x-input-error :messages="$errors->get('newForm.kondisiIbu')" class="mt-1" />
    </div>
    @if (($newForm['kondisiIbu'] ?? '') === 'M6')
    <div>
        <x-input-label value="Kondisi/penyakit ibu lainnya" />
        <x-text-input wire:model.blur="newForm.kondisiIbuLainnya" placeholder="Sebutkan..." :disabled="$isFormLocked"
            :error="$errors->has('newForm.kondisiIbuLainnya')" class="w-full mt-1" />
        <x-input-error :messages="$errors->get('newForm.kondisiIbuLainnya')" class="mt-1" />
    </div>
    @endif
</div>
@endif
<div class="pt-4 border-t border-hairline dark:border-gray-700">
    <h4 class="text-sm font-semibold tracking-wide uppercase text-muted dark:text-gray-400">Data Medis Lainnya</h4>
</div>
<div class="grid grid-cols-1 gap-4 md:grid-cols-3">
    <div>
        <x-input-label value="Operasi dalam 4 minggu sebelum kematian" />
        <x-select-input wire:model.live="newForm.operasiEmpatMinggu" :disabled="$isFormLocked" :error="$errors->has('newForm.operasiEmpatMinggu')" class="mt-1">
            <option value="">Pilih...</option>
            @foreach (\App\Support\Options\SmpkOptions::labelList(\App\Support\Options\SmpkOptions::YA_TIDAK) as $kunciPilihan => $labelPilihan)
                <option value="{{ $kunciPilihan }}">{{ $labelPilihan }}</option>
            @endforeach
        </x-select-input>
        <x-input-error :messages="$errors->get('newForm.operasiEmpatMinggu')" class="mt-1" />
    </div>
    @if (($newForm['operasiEmpatMinggu'] ?? '') === 'ya')
    <div>
        <x-input-label value="Tanggal operasi" />
        <x-text-input wire:model.blur="newForm.tanggalOperasi" placeholder="dd/mm/yyyy" :disabled="$isFormLocked"
            :error="$errors->has('newForm.tanggalOperasi')" class="w-full mt-1" />
        <x-input-error :messages="$errors->get('newForm.tanggalOperasi')" class="mt-1" />
    </div>
    <div>
        <x-input-label value="Alasan operasi" />
        <x-text-input wire:model.blur="newForm.alasanOperasi" placeholder="" :disabled="$isFormLocked"
            :error="$errors->has('newForm.alasanOperasi')" class="w-full mt-1" />
        <x-input-error :messages="$errors->get('newForm.alasanOperasi')" class="mt-1" />
    </div>
    @endif
</div>
<div>
    <x-input-label value="Dasar diagnosis penyebab kematian" />
    <div class="grid grid-cols-1 gap-2 mt-2 md:grid-cols-4">
        @foreach (\App\Support\Options\SmpkOptions::DASAR_DIAGNOSIS as $kunciDasar => $dasarDiagnosis)
            <x-check-box :label="$dasarDiagnosis['label']" wire:model="newForm.dasarDiagnosis{{ ucfirst($kunciDasar) }}"
                :checked="(bool) ($newForm['dasarDiagnosis' . ucfirst($kunciDasar)] ?? false)" :disabled="$isFormLocked"
                id="smpk-dasar-{{ $kunciDasar }}-{{ $idUnik }}" />
        @endforeach
    </div>
</div>
<div class="grid grid-cols-1 gap-4 md:grid-cols-3">
    <div>
        <x-input-label value="Dasar diagnosis lainnya" />
        <x-text-input wire:model.blur="newForm.dasarDiagnosisLainnya" placeholder="Opsional..." :disabled="$isFormLocked"
            :error="$errors->has('newForm.dasarDiagnosisLainnya')" class="w-full mt-1" />
        <x-input-error :messages="$errors->get('newForm.dasarDiagnosisLainnya')" class="mt-1" />
    </div>
    <div>
        <x-input-label value="Hasil autopsi digunakan untuk SMPK" />
        <x-select-input wire:model="newForm.hasilAutopsiDipakai" :disabled="$isFormLocked" :error="$errors->has('newForm.hasilAutopsiDipakai')" class="mt-1">
            <option value="">Pilih...</option>
            @foreach (\App\Support\Options\SmpkOptions::labelList(\App\Support\Options\SmpkOptions::YA_TIDAK) as $kunciPilihan => $labelPilihan)
                <option value="{{ $kunciPilihan }}">{{ $labelPilihan }}</option>
            @endforeach
        </x-select-input>
        <x-input-error :messages="$errors->get('newForm.hasilAutopsiDipakai')" class="mt-1" />
    </div>
</div>
</div>
