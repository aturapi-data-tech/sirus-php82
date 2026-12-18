{{-- Baris entri obat ala E-Resep. Non racikan: cari DPHO → Jml → Signa dd Signa → JHO → Catatan → Enter.
     Racikan: bahan masuk ke racikan yang dipilih di partial racikan-aktif; racikan baru → Permintaan dulu;
     JHO tidak ditanya (dihitung per grup). Enter di Catatan = tambahObat. Butuh $isTabRacikan dari induk. --}}
                            @if (!$isFormLocked)
                                <div class="p-2 rounded-lg bg-surface-soft dark:bg-gray-800/60">
                                    <div class="px-2">
                                        @if ($formEntriObat['kodeDpho'] === '')
                                            {{-- Cari obat DPHO lewat API referensi BPJS --}}
                                            <div class="mt-2">
                                                <livewire:lov.dpho.lov-dpho target="apotekOnlineEntri" label="Obat DPHO (referensi BPJS)"
                                                    wire:key="{{ $this->renderKey('modal-apotek-online', ['lov-dpho', $tabObat]) }}" />
                                            </div>
                                        @else
                                            {{-- Baris isian: [No. Racikan] → Jml → Signa dd Signa → JHO → Catatan → Enter tambah --}}
                                            <div class="flex items-end w-full gap-1 mt-2">
                                                <div class="flex-[3]">
                                                    <x-input-label value="Obat DPHO" :required="true" />
                                                    <x-text-input class="w-full mt-1" :disabled="true" :value="$formEntriObat['nama'] . ' (' . $formEntriObat['kodeDpho'] . ')'" />
                                                </div>
                                                @if ($isTabRacikan && $racikanAktifBaru)
                                                    {{-- Racikan baru: tanya jumlah bungkus dulu (sekali per racikan) --}}
                                                    <div class="flex-[1]">
                                                        <x-input-label value="Permintaan (bungkus)" :required="true" />
                                                        <x-text-input placeholder="Bungkus" class="w-full mt-1" wire:model="formEntriObat.permintaan"
                                                            x-init="$nextTick(() => $el.focus())" x-on:keydown.enter.prevent="$refs.jml.focus()" />
                                                    </div>
                                                @endif
                                                <div class="flex-[1]">
                                                    <x-input-label value="Jml" :required="true" />
                                                    <x-text-input placeholder="Jml" class="w-full mt-1" wire:model="formEntriObat.jml" x-ref="jml"
                                                        x-init="{{ $isTabRacikan && $racikanAktifBaru ? '' : '$nextTick(() => $el.focus())' }}" x-on:keydown.enter.prevent="$refs.signa1.focus()" />
                                                </div>
                                                <div class="flex-[1]">
                                                    <x-input-label value="Signa" :required="true" />
                                                    <x-text-input placeholder="Signa1" class="w-full mt-1" wire:model="formEntriObat.signa1" x-ref="signa1"
                                                        x-on:keydown.enter.prevent="$refs.signa2.focus()" />
                                                </div>
                                                <div class="pb-2 shrink-0"><span class="text-sm">dd</span></div>
                                                <div class="flex-[1]">
                                                    <x-input-label value="*" />
                                                    <x-text-input placeholder="Signa2" class="w-full mt-1" wire:model="formEntriObat.signa2" x-ref="signa2"
                                                        x-on:keydown.enter.prevent="{{ $isTabRacikan ? '$refs.catatan.focus()' : '$refs.jho.focus()' }}" />
                                                </div>
                                                @if (!$isTabRacikan)
                                                <div class="flex-[1]">
                                                    <x-input-label value="JHO" />
                                                    <x-text-input placeholder="otomatis" class="w-full mt-1" wire:model="formEntriObat.jho" x-ref="jho"
                                                        title="Jumlah hari obat. Kosong = Jml ÷ (Signa1 × Signa2)"
                                                        x-on:keydown.enter.prevent="$refs.catatan.focus()" />
                                                </div>
                                                @endif
                                                <div class="flex-[2]">
                                                    <x-input-label value="Catatan" />
                                                    <x-text-input placeholder="Catatan khusus" class="w-full mt-1" wire:model="formEntriObat.catatan" x-ref="catatan"
                                                        x-on:keydown.enter.prevent="$wire.tambahObat()" />
                                                </div>
                                                <div class="shrink-0">
                                                    <x-input-label value="" />
                                                    <x-secondary-button type="button" wire:click.prevent="batalEntriObat" class="mt-1"
                                                        title="Batal — kosongkan obat yang sedang diisi"><x-ikon nama="batal" ukuran="w-5 h-5" /></x-secondary-button>
                                                </div>
                                            </div>
                                        @endif
                                    </div>
                                </div>
                            @endif
