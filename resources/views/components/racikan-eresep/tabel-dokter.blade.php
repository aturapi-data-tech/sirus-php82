{{--
    Tabel racikan di e-resep dokter (RJ/UGD/RI) — satu kepala per nomor racikan (Dosis untuk, Jml, Bentuk, Signa),
    di bawahnya bahan-bahannya (Dosis, Satuan). Pilihan & aturan: App\Support\Options\RacikanOptions.

    Komponen Livewire pemakai wajib punya: $isianRacikan, ubahPembagianDosis(), ubahNilaiRacikan(),
    updateProduct(), removeProduct().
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
    <table class="ds-table ds-table-entri">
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

                <tr wire:key="racikan-{{ $urutanPertama }}" class="bg-surface-soft dark:bg-gray-800/40" x-data>
                    <td colspan="4">
                        <div class="mb-1 font-semibold text-ink dark:text-gray-100">Racikan {{ $noRacikan }}</div>
                        <div class="flex flex-wrap items-end gap-2">
                            <div class="w-52 shrink-0">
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
                            <div class="w-20 shrink-0">
                                <x-input-label value="Jml" />
                                <x-text-input placeholder="Jml" class="w-full mt-1" :disabled="$terkunci"
                                    wire:model="isianRacikan.{{ $urutanPertama }}.qty"
                                    x-on:keydown.enter.prevent="$refs.bentukRacikan.focus()" />
                            </div>
                            <div class="w-32 shrink-0">
                                <x-input-label value="Bentuk" />
                                <x-select-input class="mt-1" :disabled="$terkunci" title="Bentuk racikan"
                                    wire:model="isianRacikan.{{ $urutanPertama }}.catatan" x-ref="bentukRacikan"
                                    x-on:keydown.enter.prevent="$refs.signaRacikan.focus()">
                                    <option value="">-</option>
                                    @foreach (RacikanOptions::opsiBentuk($isianRacikan[$urutanPertama]['catatan'] ?? '') as $opsi)
                                        <option value="{{ $opsi }}">{{ $opsi }}</option>
                                    @endforeach
                                </x-select-input>
                            </div>
                            <div class="flex-1 min-w-[12rem]">
                                <x-input-label value="Signa" />
                                <x-text-input placeholder="Signa" class="w-full mt-1" :disabled="$terkunci"
                                    wire:model="isianRacikan.{{ $urutanPertama }}.catatanKhusus" x-ref="signaRacikan"
                                    x-on:keydown.enter.prevent="$wire.ubahNilaiRacikan({{ $urutanPertama }})" />
                            </div>
                            @unless ($terkunci)
                                <x-primary-button type="button" class="shrink-0" title="Simpan Jml, Bentuk & Signa"
                                    wire:click="ubahNilaiRacikan({{ $urutanPertama }})">
                                    <x-ikon nama="simpan" />
                                    Simpan
                                </x-primary-button>
                            @endunless
                        </div>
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
                        </td>
                        <td>
                            <x-text-input placeholder="Dosis" class="w-full" :disabled="$terkunci"
                                wire:model="isianRacikan.{{ $urutan }}.dosis"
                                x-on:keydown.enter.prevent="$wire.updateProduct('{{ $bahan[$kunciBahan] ?? '' }}', $event.target.value, $refs.satuanBahan.value)" />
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
