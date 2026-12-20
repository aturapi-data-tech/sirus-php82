{{-- pages/transaksi/ugd/emr-ugd/perencanaan/tabs/tindak-lanjut-tab.blade.php --}}
<x-border-form :title="__('Tindak Lanjut')" :align="__('start')" :bgcolor="__('bg-surface-soft')">
    <div class="space-y-4">

        {{-- Select Tindak Lanjut --}}
        <div>
            <x-select-input wire:model.live="perencanaan.tindakLanjut.tindakLanjut" :disabled="$isFormLocked"
                :error="$errors->has('perencanaan.tindakLanjut.tindakLanjut')">
                <option value="">Pilih Tindak Lanjut</option>
                @foreach ($perencanaan['tindakLanjut']['tindakLanjutOptions'] ?? [] as $option)
                    <option value="{{ $option['tindakLanjut'] }}">
                        {{ __($option['label'] ?? $option['tindakLanjut']) }}
                    </option>
                @endforeach
            </x-select-input>
            <x-input-error :messages="$errors->get('perencanaan.tindakLanjut.tindakLanjut')" class="mt-1" />
        </div>

        {{-- Keterangan --}}
        <div>
            <x-text-input placeholder="Keterangan Tindak Lanjut" :error="$errors->has('perencanaan.tindakLanjut.keteranganTindakLanjut')" :disabled="$isFormLocked"
                wire:model.live="perencanaan.tindakLanjut.keteranganTindakLanjut" />
            <x-input-error :messages="$errors->get('perencanaan.tindakLanjut.keteranganTindakLanjut')" class="mt-1" />
        </div>

        {{-- Kondisi Saat Keluar (Playbook IGD bab 25) — dikirim ke Satu Sehat. Buka-tutup seperti
             Status Psikiatri: tertutup, terbuka sendiri bila sudah dipilih. --}}
        <x-border-form :title="__('Kondisi Saat Keluar')" :collapsible="true" padding="p-3"
            :open="filled($perencanaan['kondisiPulang']['kondisiPulang'] ?? null)">
            <div class="grid grid-cols-2 gap-2">
                @foreach (array_keys(\App\Support\Terminologi\C09ConditionKondisiPulang::OPTIONS) as $kondisi)
                    <x-radio-button :label="$kondisi" :value="$kondisi" name="kondisiPulang-ugd"
                        wire:model.live="perencanaan.kondisiPulang.kondisiPulang" :disabled="$isFormLocked" />
                @endforeach
            </div>
        </x-border-form>

        {{-- Rujukan poli RS lain (SISRUTE) — menggantikan panel "Rujukan Antar RS"
             model lama (VClaim biasa): tujuan diketik sendiri, tanpa kriteria, dan
             tidak menerbitkan nomor SATUSEHAT. --}}
        @if (($perencanaan['tindakLanjut']['tindakLanjut'] ?? '') === 'Rujuk')
            <div class="pt-2 border-t border-hairline-soft dark:border-gray-700">
                <livewire:pages::transaksi.ugd.emr-ugd.rujukan-kompetensi.rm-rujukan-kompetensi-ugd-actions :rjNo="$rjNo"
                    wire:key="rm-rujukan-kompetensi-ugd-{{ $rjNo }}" />
            </div>
        @endif

        {{-- Rujukan Berbasis Kompetensi IGD (SATUSEHAT FHIR langsung) — Tindak Lanjut = Rujuk --}}
        @if (($perencanaan['tindakLanjut']['tindakLanjut'] ?? '') === 'Rujuk')
            <div class="pt-2 border-t border-hairline-soft dark:border-gray-700">
                <livewire:pages::transaksi.ugd.emr-ugd.rujukan-kompetensi.rm-rujukan-kompetensi-fhir-ugd-actions
                    :rjNo="$rjNo" wire:key="rm-rujukan-kompetensi-fhir-ugd-{{ $rjNo }}" />
            </div>
        @endif

        {{-- Pintasan ke dokumen yang sudah ada (x-tindak-lanjut.pintasan-dokumen) — membuka Modul Dokumen
             langsung di tab dokumennya, tidak memasang ulang komponennya. --}}
        @php $tindakLanjutUgd = $perencanaan['tindakLanjut']['tindakLanjut'] ?? ''; @endphp
        @if ($tindakLanjutUgd === 'MRS')
            <div class="pt-2 space-y-3 border-t border-hairline-soft dark:border-gray-700">
                <x-tindak-lanjut.pintasan-dokumen judul="Permintaan Rawat Inap"
                    deskripsi="Surat permintaan rawat inap (RM-08.03) di Modul Dokumen."
                    event="emr-ugd.modul-dokumen.open" :parameter="['rjNo' => $rjNo, 'tab' => 'permintaan-rawat-inap']"
                    :nonaktif="!$rjNo" />
                <x-tindak-lanjut.pintasan-dokumen judul="Form Transfer UGD → RI"
                    deskripsi="Serah terima pasien dari UGD ke ruang rawat inap."
                    event="emr-ugd.modul-dokumen.open" :parameter="['rjNo' => $rjNo, 'tab' => 'trf-ri']"
                    :nonaktif="!$rjNo" />
            </div>
        @endif
        @if ($tindakLanjutUgd === 'Meninggal')
            <div class="pt-2 border-t border-hairline-soft dark:border-gray-700">
                <x-tindak-lanjut.pintasan-dokumen judul="Surat Keterangan Kematian"
                    deskripsi="Surat kematian pasien di Modul Dokumen."
                    event="emr-ugd.modul-dokumen.open" :parameter="['rjNo' => $rjNo, 'tab' => 'surat-kematian']"
                    :nonaktif="!$rjNo" />
            </div>
        @endif
        @if ($tindakLanjutUgd === 'APS')
            <div class="pt-2 border-t border-hairline-soft dark:border-gray-700">
                <x-tindak-lanjut.pintasan-dokumen judul="Pulang APS"
                    deskripsi="Pernyataan pulang atas permintaan sendiri di Modul Dokumen."
                    event="emr-ugd.modul-dokumen.open" :parameter="['rjNo' => $rjNo, 'tab' => 'pulangAps']"
                    :nonaktif="!$rjNo" />
            </div>
        @endif

    </div>
</x-border-form>
