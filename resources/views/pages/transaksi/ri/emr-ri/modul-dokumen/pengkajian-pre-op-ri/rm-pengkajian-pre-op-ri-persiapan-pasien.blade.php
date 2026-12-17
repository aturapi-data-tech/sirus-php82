                            {{-- ══ PERSIAPAN PASIEN ══ --}}
                            <section class="pt-6 space-y-4 border-t border-hairline dark:border-gray-700">
                                <h3 class="text-base font-semibold text-ink dark:text-gray-200">Persiapan Pasien</h3>
                                {{-- Pre Medikasi / Cairan / Obat — daftar array ala rekonsiliasi obat --}}
                                <x-border-form :title="__('Pre Medikasi / Cairan / Obat')" :align="__('start')" :bgcolor="__('bg-surface-soft')">
                                    <div class="space-y-3">
                                        @if (!$formReadOnly)
                                            <x-modul-dokumen.kotak-entri simpan="addPersiapan" batal="batalPersiapan" wire:key="pre-op-persiapan-entri" class="sm:grid-cols-[16rem_10rem_minmax(0,1fr)_auto]">
                                                <div>
                                                    <x-input-label value="Tgl / Jam Pemberian" required class="whitespace-nowrap" />
                                                    <div class="flex gap-1 mt-1">
                                                        <x-text-input wire:model="persiapanTglJam" x-on:keydown.enter="if (!$el.value.trim()) $wire.setPersiapanTglJamNow()" placeholder="dd/mm/yyyy HH:mm:ss" :error="$errors->has('persiapanTglJam')" class="w-full !px-2" />
                                                        <x-now-button wire:click="setPersiapanTglJamNow" x-on:click="fokus(1)" class="!p-2 shrink-0" />
                                                    </div>
                                                    <x-input-error :messages="$errors->get('persiapanTglJam')" class="mt-1" />
                                                </div>
                                                <div>
                                                    <x-input-label value="Jenis" required class="whitespace-nowrap" />
                                                    <x-select-input wire:model="persiapanJenis" :error="$errors->has('persiapanJenis')" class="mt-1 !pl-2 !pr-8">
                                                        <option value="">— pilih —</option>
                                                        @foreach (['Pre Medikasi', 'Cairan', 'Obat'] as $persiapanJenisOpsi)
                                                            <option value="{{ $persiapanJenisOpsi }}">{{ $persiapanJenisOpsi }}</option>
                                                        @endforeach
                                                    </x-select-input>
                                                    <x-input-error :messages="$errors->get('persiapanJenis')" class="mt-1" />
                                                </div>
                                                <div>
                                                    <x-input-label value="Nama / Keterangan" required class="whitespace-nowrap" />
                                                    <x-text-input wire:model="persiapanNama" placeholder="Midazolam 2 mg / RL 500 ml" :error="$errors->has('persiapanNama')" class="w-full mt-1 !px-2" />
                                                    <x-input-error :messages="$errors->get('persiapanNama')" class="mt-1" />
                                                </div>
                                                <x-slot:petunjuk>
                                                    <strong>Enter</strong> = pindah kolom (di Tgl / Jam yang kosong: isi waktu sekarang). <strong>Enter</strong> di kolom Nama / Keterangan = langsung tersimpan beserta nama petugasnya.
                                                </x-slot:petunjuk>
                                            </x-modul-dokumen.kotak-entri>
                                        @endif

                                        <div class="overflow-x-auto bg-canvas border rounded-2xl border-hairline dark:border-gray-700">
                                            <table class="ds-table">
                                                <thead>
                                                    <tr>
                                                        <th class="ds-c w-10">No</th>
                                                        <th class="w-56">Tgl / Jam &amp; Petugas</th>
                                                        <th>Jenis</th>
                                                        <th>Nama / Keterangan</th>
                                                        <th class="ds-c w-14">Aksi</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    @forelse ($newForm['persiapanObatCairan'] ?? [] as $persiapanIndex => $persiapanItem)
                                                        <tr wire:key="persiapan-pre-op-ri-{{ $riHdrNo ?? 'new' }}-{{ $persiapanIndex }}">
                                                            <td class="ds-c ds-td-meta">{{ $persiapanIndex + 1 }}</td>
                                                            <td>
                                                                <div class="ds-td-strong !text-base">{{ ($persiapanItem['tglJam'] ?? '') ?: '-' }}</div>
                                                                <div class="ds-td-meta !text-sm">{{ ($persiapanItem['petugas'] ?? '') ?: '-' }}</div>
                                                            </td>
                                                            <td class="!text-base">{{ ($persiapanItem['jenis'] ?? '') ?: '-' }}</td>
                                                            <td class="!text-base">{{ ($persiapanItem['nama'] ?? '') ?: '-' }}</td>
                                                            <td class="ds-c">
                                                                @if (!$formReadOnly)
                                                                    <x-hapus-button :action="'removePersiapan(' . $persiapanIndex . ')'" title="Hapus Baris" :message="'Yakin hapus ' . ($persiapanItem['nama'] ?? 'baris ini') . '? Baris langsung terhapus dari formulir tersimpan.'" />
                                                                @else
                                                                    <span class="text-muted-soft">—</span>
                                                                @endif
                                                            </td>
                                                        </tr>
                                                    @empty
                                                        <tr>
                                                            <td colspan="5" class="ds-c italic text-muted-soft">
                                                                Belum ada pre medikasi / cairan / obat.
                                                            </td>
                                                        </tr>
                                                    @endforelse
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </x-border-form>

                                <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                                    <div>
                                        <x-input-label value="Tgl/Jam Mulai Puasa" class="mb-1" />
                                        <div class="flex gap-1">
                                            <x-text-input wire:model.live="newForm.puasaMulaiJam" :error="$errors->has('newForm.puasaMulaiJam')" placeholder="dd/mm/yyyy HH:mm:ss"
                                                class="w-full" />
                                            <x-now-button wire:click="setNow('puasaMulaiJam')" :disabled="$formReadOnly" />
                                        </div>
                                    </div>
                                </div>

                                <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                                    <x-toggle wire:model.live="newForm.sudahDicukur" :trueValue="true" :falseValue="false"
                                        label="Sudah dicukur / dibersihkan daerah operasi" />
                                    <x-toggle wire:model.live="newForm.persiapanDarah" :trueValue="true" :falseValue="false"
                                        label="Persiapan darah" />
                                    <x-toggle wire:model.live="newForm.gigiPalsuDilepas" :trueValue="true" :falseValue="false"
                                        label="Gigi palsu / kontak lensa / perhiasan dilepas" />
                                    <x-toggle wire:model.live="newForm.pengosonganKandungKemih" :trueValue="true"
                                        :falseValue="false" label="Pengosongan kandung kemih" />
                                    <x-toggle wire:model.live="newForm.clysma" :trueValue="true" :falseValue="false"
                                        label="Clysma / glyserin" />
                                    <x-toggle wire:model.live="newForm.riwayatPenyakit" :trueValue="true" :falseValue="false"
                                        label="Ada riwayat penyakit" />
                                </div>
                                @if ($newForm['riwayatPenyakit'])
                                    <div>
                                        <x-input-label value="Keterangan Riwayat Penyakit" class="mb-1" />
                                        <x-text-input wire:model.live="newForm.riwayatPenyakitKet" :error="$errors->has('newForm.riwayatPenyakitKet')"
                                            class="w-full" />
                                    </div>
                                @endif
                                <div>
                                    <x-input-label value="Lain-lain" class="mb-1" />
                                    <x-textarea wire:model.live="newForm.lainLain" :error="$errors->has('newForm.lainLain')" rows="2"
                                        class="w-full" />
                                </div>
                            </section>
