{{--
    Tabel racikan di e-resep dokter (RJ/UGD/RI) — satu kepala per nomor racikan (Dosis untuk, Jml, Bentuk, Signa),
    di bawahnya bahan-bahannya (Dosis, Satuan). Pilihan & aturan: App\Support\Options\RacikanOptions.

    Komponen Livewire pemakai wajib punya: $isianRacikan, ubahPembagianDosis(), ubahNilaiRacikan(),
    updateProduct(), removeProduct(). Semua isian tersimpan sendiri saat berubah (pindah kotak / Enter).
--}}
@props([
    'bahanList' => [],
    'isianRacikan' => [],
    'kunciBahan', // rjObatDtl | riObatDtl
    'terkunci' => false,
    'izin', // Gate tombol hapus
])

@php
    use App\Support\Options\RacikanOptions;

    $racikanList = collect($bahanList)
        ->filter(fn($bahan) => filled($bahan['productName'] ?? ''))
        ->groupBy(fn($bahan) => (string) ($bahan['noRacikan'] ?? ''), preserveKeys: true);
@endphp

<div class="mt-4 overflow-x-auto border bg-canvas rounded-2xl border-hairline dark:border-gray-700">
    <table class="ds-table ds-table-entri [&_th+th]:border-l [&_td+td]:border-l [&_th+th]:border-hairline [&_td+td]:border-hairline">
        {{-- Judul kolom disamakan dengan daftar pasien (Pelayanan RJ), lebih besar dari bawaan ds-table --}}
        <thead class="[&_th]:!text-sm [&_th]:!font-bold [&_th]:!tracking-wide">
            <tr>
                <th class="ds-c">Obat</th>
                <th class="w-32 ds-c">Dosis</th>
                <th class="w-36 ds-c">Satuan</th>
                <th class="w-16 ds-c">Aksi</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($racikanList as $noRacikan => $anggotaList)
                @php
                    $urutanPertama = $anggotaList->keys()->first();
                    $nilaiRacikan = RacikanOptions::nilaiRacikan($bahanList, (string) $noRacikan);
                    $pembagianDosis = RacikanOptions::pembagianRacikan($bahanList, (string) $noRacikan);
                @endphp

                <tr wire:key="racikan-judul-{{ $urutanPertama }}" class="bg-surface-soft dark:bg-gray-800/40">
                    <td colspan="4" class="font-semibold text-ink dark:text-gray-100">Racikan {{ $noRacikan }}</td>
                </tr>
                {{-- Signa menempati kolom Dosis–Aksi supaya garisnya segaris dengan baris obat di bawahnya --}}
                <tr wire:key="racikan-{{ $urutanPertama }}" class="bg-surface-soft dark:bg-gray-800/40" x-data>
                    <td class="!p-0 align-top">
                        <div class="flex flex-wrap divide-x divide-hairline">
                            <div class="px-2.5 py-2 flex-1 min-w-[12rem]">
                                <div>
                                    <x-input-label value="Dosis untuk" />
                                    <x-select-input class="mt-1" :disabled="$terkunci" title="Dosis untuk"
                                        wire:change="ubahPembagianDosis({{ $urutanPertama }}, $event.target.value)">
                                        @if ($pembagianDosis === null)
                                            <option value="" selected>Belum dipilih</option>
                                        @endif
                                        @foreach (RacikanOptions::PEMBAGIAN_DOSIS as $nilaiPembagian => $namaPembagian)
                                            <option value="{{ $nilaiPembagian }}" @selected($pembagianDosis === $nilaiPembagian)>{{ $namaPembagian }}</option>
                                        @endforeach
                                    </x-select-input>
                                </div>
                            </div>
                            <div class="px-2.5 py-2 shrink-0">
                                <div class="w-16">
                                    <x-input-label value="Jml" />
                                    <x-text-input placeholder="Jml" class="w-full mt-1" :disabled="$terkunci"
                                        wire:model="isianRacikan.{{ $urutanPertama }}.qty"
                                        x-on:change="$nextTick(() => $wire.ubahNilaiRacikan({{ $urutanPertama }}))"
                                        x-on:keydown.enter.prevent="$refs.bentukRacikan.focus()" />
                                </div>
                            </div>
                            <div class="px-2.5 py-2 shrink-0">
                                <div class="w-28">
                                    <x-input-label value="Bentuk" />
                                    <x-select-input class="mt-1" :disabled="$terkunci" title="Bentuk racikan"
                                        wire:model="isianRacikan.{{ $urutanPertama }}.catatan" x-ref="bentukRacikan"
                                        x-on:change="$nextTick(() => $wire.ubahNilaiRacikan({{ $urutanPertama }}))"
                                        x-on:keydown.enter.prevent="$refs.signaRacikan.focus()">
                                        <option value="">-</option>
                                        @foreach (RacikanOptions::opsiBentuk($isianRacikan[$urutanPertama]['catatan'] ?? '') as $opsi)
                                            <option value="{{ $opsi }}">{{ $opsi }}</option>
                                        @endforeach
                                    </x-select-input>
                                </div>
                            </div>
                        </div>
                        <div x-cloak x-show="$wire.isianRacikan[{{ $urutanPertama }}]?.qty && !$wire.isianRacikan[{{ $urutanPertama }}]?.catatan"
                            class="px-2.5 pb-2 text-sm text-error dark:text-red-400">Pilih Bentuk dulu, Jml belum tersimpan.</div>
                    </td>
                    <td colspan="3" class="!px-2.5 !py-2 align-top">
                        <x-input-label value="Signa" />
                        <x-text-input placeholder="Signa" class="w-full mt-1" :disabled="$terkunci"
                            wire:model="isianRacikan.{{ $urutanPertama }}.catatanKhusus" x-ref="signaRacikan"
                            x-on:change="$nextTick(() => $wire.ubahNilaiRacikan({{ $urutanPertama }}))"
                            x-on:keydown.enter.prevent="$el.blur()" />
                    </td>
                </tr>

                @foreach ($anggotaList as $urutan => $bahan)
                    @php
                        // Racikan lama: tulisan asli yang tak terwakili kotak isian tetap diperlihatkan.
                        $tertulis = collect([
                            filled($bahan['takar'] ?? '') ? trim(($bahan['dosis'] ?? '') . ' ' . $bahan['takar']) : null,
                            filled($bahan['qty'] ?? '') && (string) $bahan['qty'] !== $nilaiRacikan['qty'] ? 'Jml ' . $bahan['qty'] : null,
                            filled($bahan['catatan'] ?? '') && trim($bahan['catatan']) !== $nilaiRacikan['catatan'] ? $bahan['catatan'] : null,
                        ])->filter()->implode(' · ');
                    @endphp
                    <tr wire:key="racikan-bahan-{{ $urutan }}" x-data>
                        <td>
                            <div class="ds-td-strong">{{ $bahan['productName'] }}</div>
                            @if ($tertulis !== '')
                                <div class="mt-0.5 text-xs text-muted">Tertulis: {{ $tertulis }}</div>
                            @endif
                            <div x-cloak class="mt-0.5 text-sm text-error dark:text-red-400"
                                x-show="$wire.isianRacikan[{{ $urutan }}]?.dosis && !$wire.isianRacikan[{{ $urutan }}]?.takar && $wire.isianRacikan[{{ $urutan }}].dosis !== @js(RacikanOptions::isianBahan($bahan)['dosis'])">
                                Pilih Satuan dulu, Dosis belum tersimpan.</div>
                        </td>
                        <td>
                            <x-text-input placeholder="Dosis" class="w-full" :disabled="$terkunci"
                                wire:model="isianRacikan.{{ $urutan }}.dosis"
                                x-on:change="$nextTick(() => $wire.updateProduct('{{ $bahan[$kunciBahan] ?? '' }}', $el.value, $refs.satuanBahan.value))"
                                x-on:keydown.enter.prevent="$el.blur()" />
                        </td>
                        <td>
                            <x-select-input :disabled="$terkunci" title="Satuan dosis"
                                wire:model="isianRacikan.{{ $urutan }}.takar" x-ref="satuanBahan"
                                x-on:change="$wire.updateProduct('{{ $bahan[$kunciBahan] ?? '' }}', $wire.isianRacikan[{{ $urutan }}].dosis, $event.target.value)">
                                <option value="">-</option>
                                @foreach (RacikanOptions::SATUAN_DOSIS as $opsi)
                                    <option value="{{ $opsi }}">{{ $opsi }}</option>
                                @endforeach
                            </x-select-input>
                        </td>
                        <td class="ds-c">
                            @can($izin)
                                @unless ($terkunci)
                                    <x-hapus-button wire:click.prevent="removeProduct('{{ $bahan[$kunciBahan] ?? '' }}')"
                                        confirm="Hapus obat racikan ini?" title="Hapus obat" />
                                @endunless
                            @endcan
                        </td>
                    </tr>
                @endforeach
            @empty
                <tr>
                    <td colspan="4" class="ds-c text-muted">Belum ada obat racikan.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
