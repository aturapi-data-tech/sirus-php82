{{--
    Panel "Racikan dari e-Resep" — Administrasi Obat RJ / UGD dan Administrasi Resep RI.
    Data dari App\Support\RacikanEresep::susun(); komponen Livewire pemakainya wajib punya:
      - public array $qtyAmbilRacikan  (kunci = 'kunci' bahan)
      - public function ambilRacikan(int|string $kunci)
--}}
@props(['racikanList' => [], 'kunciWire' => 'racikan'])

@if (!empty($racikanList))
    <div class="p-4 border border-hairline rounded-2xl dark:border-gray-700 bg-canvas dark:bg-gray-900">
        <div class="mb-3">
            <h3 class="text-sm font-semibold text-ink dark:text-gray-100">Racikan dari e-Resep</h3>
            <p class="text-xs text-muted dark:text-gray-400">
                Cek qty tiap bahan lalu <span class="font-semibold">Ambil</span> — masuk ke daftar obat (tagihan &amp; stok).
                Qty usulan = dosis × jumlah racikan, dibulatkan ke atas.
            </p>
        </div>

        <div class="space-y-3">
            @foreach (collect($racikanList)->groupBy('noRacikan') as $noRacikan => $bahanList)
                @php
                    $bahanPertama = $bahanList->first();
                    $signaRacikan = $bahanPertama['signaX'] !== ''
                        ? trim($bahanPertama['signaX'] . ' X SEHARI ' . $bahanPertama['signaHari'] . ' ' . $bahanPertama['satuanRacikan'])
                        : '';
                @endphp
                <div wire:key="{{ $kunciWire }}-grup-{{ $noRacikan }}">
                    <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5 mb-1 text-xs">
                        <span class="px-1.5 py-0.5 font-semibold rounded bg-brand-green/10 text-brand-green dark:bg-brand-lime/10 dark:text-brand-lime">{{ $noRacikan }}</span>
                        <span class="text-body dark:text-gray-300">
                            {{ $bahanPertama['jumlahRacikan'] ? $bahanPertama['jumlahRacikan'] . ' ' . ($bahanPertama['satuanRacikan'] ?: 'racikan') : 'jumlah racikan belum diisi' }}
                        </span>
                        @if ($signaRacikan !== '')
                            <span class="text-muted dark:text-gray-400">&middot;&nbsp;{{ $signaRacikan }}</span>
                        @endif
                    </div>

                    <div class="divide-y divide-hairline-soft dark:divide-gray-800 border border-hairline rounded-xl dark:border-gray-700">
                        @foreach ($bahanList as $bahan)
                            <div class="flex items-center gap-2 px-3 py-2" wire:key="{{ $kunciWire }}-bahan-{{ $bahan['kunci'] }}">
                                <div class="flex-1 min-w-0 leading-tight">
                                    <div class="font-mono text-[11px] text-muted dark:text-gray-400">{{ $bahan['productId'] ?? 'kode tak dikenali' }}</div>
                                    <div class="text-sm uppercase text-ink dark:text-gray-200">{{ $bahan['productName'] }}</div>
                                    <div class="text-xs text-muted dark:text-gray-400">dosis {{ $bahan['dosis'] !== '' ? $bahan['dosis'] : '-' }}</div>
                                </div>

                                @if ($bahan['sudahDiambil'])
                                    <span class="inline-flex items-center gap-1 px-2 py-1 text-xs font-semibold rounded-lg whitespace-nowrap bg-emerald-50 text-emerald-700 dark:bg-emerald-900/20 dark:text-emerald-300"
                                        title="Sudah masuk daftar obat. Hapus barisnya di daftar obat bila ingin mengambil ulang.">
                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7" />
                                        </svg>
                                        Sudah diambil
                                    </span>
                                @elseif (!$bahan['productId'])
                                    <span class="text-xs text-right text-amber-800 dark:text-amber-300">Tambah manual<br>lewat Cari Obat</span>
                                @else
                                    <div class="w-16">
                                        <x-text-input wire:model="qtyAmbilRacikan.{{ $bahan['kunci'] }}" placeholder="Qty"
                                            class="w-full text-sm text-right" :error="$errors->has('qtyAmbilRacikan.' . $bahan['kunci'])"
                                            x-on:keydown.enter.prevent="$el.blur(); $wire.ambilRacikan({{ Js::from($bahan['kunci']) }})" />
                                    </div>
                                    <x-secondary-button type="button" class="!px-3 !py-1.5"
                                        wire:click="ambilRacikan({{ Js::from($bahan['kunci']) }})"
                                        wire:loading.attr="disabled"
                                        title="Masukkan ke daftar obat dengan qty ini">
                                        <x-ikon nama="tambah" />
                                        Ambil
                                    </x-secondary-button>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>
    </div>
@endif
