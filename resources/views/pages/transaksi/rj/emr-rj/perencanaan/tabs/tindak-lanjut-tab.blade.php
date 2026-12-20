<x-border-form :title="__('Tindak Lanjut')" :align="__('start')" :bgcolor="__('bg-surface-soft')">
    <div class="space-y-4">

        {{-- Select Tindak Lanjut --}}
        <div>
            <x-select-input id="tindakLanjut" wire:model.live="perencanaan.tindakLanjut.tindakLanjut"
                :disabled="$isFormLocked" :error="$errors->has('perencanaan.tindakLanjut.tindakLanjut')">
                <option value="">Pilih Tindak Lanjut</option>
                @foreach ($perencanaan['tindakLanjut']['tindakLanjutOptions'] ?? [] as $option)
                    <option value="{{ $option['tindakLanjut'] }}">
                        {{ __($option['tindakLanjut']) }}
                    </option>
                @endforeach
            </x-select-input>
            <x-input-error :messages="$errors->get('perencanaan.tindakLanjut.tindakLanjut')" class="mt-1" />
        </div>

        {{-- Kondisi Saat Pulang (bab 25) & Prognosis (bab 22) — dikirim ke Satu Sehat. Buka-tutup seperti
             Status Psikiatri: tertutup, terbuka sendiri bila salah satunya sudah dipilih. --}}
        <x-border-form :title="__('Kondisi Pulang & Prognosis')" :collapsible="true" padding="p-3"
            :open="filled($perencanaan['kondisiPulang']['kondisiPulang'] ?? null) || filled($perencanaan['prognosis']['prognosis'] ?? null)">
        <div class="space-y-3">
        <div>
            <x-input-label value="Kondisi Saat Pulang" />
            <div class="grid grid-cols-2 gap-2 mt-1">
                @foreach (array_keys(\App\Support\Terminologi\C09ConditionKondisiPulang::OPTIONS) as $kondisi)
                    <x-radio-button :label="$kondisi" :value="$kondisi" name="kondisiPulang-rj"
                        wire:model.live="perencanaan.kondisiPulang.kondisiPulang" :disabled="$isFormLocked" />
                @endforeach
            </div>
        </div>

        {{-- Prognosis (Playbook RJ bab 22) — dikirim ke Satu Sehat sebagai ClinicalImpression SNOMED --}}
        <div>
            <x-input-label value="Prognosis" />
            <div class="grid grid-cols-2 gap-2 mt-1">
                @foreach (array_keys(\App\Support\Terminologi\C11ClinicalImpressionPrognosis::OPTIONS) as $prognosis)
                    <x-radio-button :label="$prognosis" :value="$prognosis" name="prognosis-rj"
                        wire:model.live="perencanaan.prognosis.prognosis" :disabled="$isFormLocked" />
                @endforeach
            </div>
            <x-text-input wire:model.live="perencanaan.prognosis.keteranganPrognosis" :disabled="$isFormLocked"
                placeholder="Keterangan prognosis (opsional), mis. baik bila patuh minum obat" class="w-full mt-2" />
        </div>
        </div>
        </x-border-form>

        {{-- Keterangan --}}
        <div>
            <x-text-input id="keteranganTindakLanjut" placeholder="Keterangan Tindak Lanjut" :error="$errors->has('perencanaan.tindakLanjut.keteranganTindakLanjut')"
                :disabled="$isFormLocked" wire:model.live="perencanaan.tindakLanjut.keteranganTindakLanjut" />
            <x-input-error :messages="$errors->get('perencanaan.tindakLanjut.keteranganTindakLanjut')" class="mt-1" />
        </div>

        {{-- Status PRB toggle dipindah ke modal E-Resep --}}

        {{-- SKDP — tampil hanya jika Tindak Lanjut = Kontrol --}}
        @if (($perencanaan['tindakLanjut']['tindakLanjut'] ?? '') === 'Kontrol')
            <div class="pt-2 border-t border-hairline-soft dark:border-gray-700">
                <livewire:pages::transaksi.rj.emr-rj.skdp.rm-skdp-rj-actions :rjNo="$rjNo"
                    wire:key="rm-skdp-rj-{{ $rjNo }}" />
            </div>
        @endif

        {{-- Rujukan Berbasis Kompetensi — tampil hanya jika Tindak Lanjut = Rujuk --}}
        @if (($perencanaan['tindakLanjut']['tindakLanjut'] ?? '') === 'Rujuk')
            <div class="pt-2 border-t border-hairline-soft dark:border-gray-700">
                <livewire:pages::transaksi.rj.emr-rj.rujukan-kompetensi.rm-rujukan-kompetensi-rj-actions
                    :rjNo="$rjNo" wire:key="rm-rujukan-kompetensi-rj-{{ $rjNo }}" />
            </div>
        @endif

        {{-- Rujukan IGD/Ranap RS lain (SATUSEHAT FHIR langsung) — Tindak Lanjut = Rujuk --}}
        @if (($perencanaan['tindakLanjut']['tindakLanjut'] ?? '') === 'Rujuk')
            <div class="pt-2 border-t border-hairline-soft dark:border-gray-700">
                <livewire:pages::transaksi.rj.emr-rj.rujukan-kompetensi.rm-rujukan-kompetensi-fhir-rj-actions
                    :rjNo="$rjNo" wire:key="rm-rujukan-kompetensi-fhir-rj-{{ $rjNo }}" />
            </div>
        @endif

        {{-- Pintasan ke dokumen yang sudah ada (x-tindak-lanjut.pintasan-dokumen) — membuka Modul Dokumen
             langsung di tab dokumennya, tidak memasang ulang komponennya. --}}
        @if (($perencanaan['tindakLanjut']['tindakLanjut'] ?? '') === 'MRS')
            <div class="pt-2 border-t border-hairline-soft dark:border-gray-700">
                <x-tindak-lanjut.pintasan-dokumen judul="Permintaan Rawat Inap"
                    deskripsi="Surat permintaan rawat inap (RM-08.03) di Modul Dokumen."
                    event="emr-rj.modul-dokumen.open" :parameter="['rjNo' => $rjNo, 'tab' => 'permintaan-rawat-inap']"
                    :nonaktif="!$rjNo" />
            </div>
        @endif

        {{-- PRB (daftar SRB ke BPJS) ada di Administrasi RJ → tombol "PRB BPJS" (administrasi-rj/prb-rj-actions) --}}
        @if (($perencanaan['tindakLanjut']['tindakLanjut'] ?? '') === 'PRB')
            <p class="pt-2 text-sm border-t text-body border-hairline-soft dark:border-gray-700 dark:text-gray-300">
                Pendaftaran PRB ke BPJS dilanjutkan di <span class="font-semibold text-ink dark:text-gray-100">Administrasi → PRB BPJS</span>.
            </p>
        @endif

    </div>
</x-border-form>
