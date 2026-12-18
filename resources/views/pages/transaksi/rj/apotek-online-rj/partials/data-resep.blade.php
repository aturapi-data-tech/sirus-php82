{{-- Kolom kiri modal Apotek Online RJ: data resep + obat kronis kunjungan (rujukan). Dipakai @include dari apotek-online-rj-actions; variabel & $this milik komponen induk. --}}
                    {{-- ══ KIRI: Data Resep + Obat kronis kunjungan (rujukan) ══ --}}
                    <div class="space-y-4 lg:col-span-4">
                        <div class="p-4 space-y-4 border shadow-sm bg-canvas border-hairline rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                            <h3 class="text-base font-semibold text-ink dark:text-gray-100">Data Resep</h3>

                            {{-- SEP 19 karakter → 2/3 lebar; No. Resep cuma 5 digit → 1/3 (selaras Jenis Obat · Iterasi) --}}
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                <div class="sm:col-span-2">
                                    <x-input-label value="No. SEP Asal" class="mb-1" />
                                    {{-- Apa adanya dari kolom SEP kunjungan; user membuang tambahan (mis. /ITER). Dikunci setelah No. SJP terbit. --}}
                                    <x-text-input wire:model.live.debounce.500ms="formApotek.noSepAsal" :disabled="$isFormLocked || $sudahAdaSjp" />
                                    @if (!$sudahAdaSjp && !preg_match('/^[A-Za-z0-9]{19}$/', trim($formApotek['noSepAsal'] ?? '')))
                                        <p class="mt-1 text-sm text-error">Harus 19 karakter huruf/angka — hapus tambahan seperti /ITER.</p>
                                    @endif
                                </div>
                                <div>
                                    <x-input-label value="No. Resep" class="mb-1" />
                                    <x-text-input :value="($formApotek['noResep'] ?? '') ?: 'otomatis'" :disabled="true"
                                        title="Nomor urut per bulan (00001, 00002, …), diambil saat Kirim; mulai lagi dari 00001 tiap bulan" />
                                </div>
                            </div>

                            {{-- Jenis obat & iterasi ikut resep induk di BPJS → dikunci setelah No. SJP terbit --}}
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                <div class="sm:col-span-2">
                                    <x-input-label value="Jenis Obat" :required="true" class="mb-1" />
                                    <x-select-input wire:model="formApotek.kdJnsObat" :disabled="$isFormLocked || $sudahAdaSjp">
                                        @foreach ($this::JENIS_OBAT as $kodeJenis => $namaJenis)
                                            <option value="{{ $kodeJenis }}">{{ $kodeJenis }} - {{ $namaJenis }}</option>
                                        @endforeach
                                    </x-select-input>
                                </div>
                                <div>
                                    <x-input-label value="Iterasi" class="mb-1" />
                                    <x-select-input wire:model="formApotek.iterasi" :disabled="$isFormLocked || $sudahAdaSjp">
                                        <option value="0">Tidak</option>
                                        <option value="1">Iterasi</option>
                                    </x-select-input>
                                </div>
                            </div>

                            {{-- Dokter, poli & tgl resep DIKIRIM ke BPJS (KdDokter, POLIRSP, TGLRSP). Bawaan = kunjungan RJ;
                                 boleh diubah (mis. SEP UGD, resep poli lain) sampai No. SJP terbit. --}}
                            @php
                                $bisaUbahResep = !$isFormLocked && !$sudahAdaSjp;
                                $bedaDariKunjungan = ($formApotek['drId'] ?? '') !== ($infoKunjungan['drId'] ?? '')
                                    || ($formApotek['poliId'] ?? '') !== ($infoKunjungan['poliId'] ?? '')
                                    || ($formApotek['tglResep'] ?? '') !== substr((string) ($infoKunjungan['rjDateTampil'] ?? ''), 0, 10);
                            @endphp
                            <div class="space-y-3">
                                <div>
                                    <livewire:lov.dokter.lov-dokter target="apotekOnlineDokter" label="Dokter Resep *"
                                        :initialDrId="($formApotek['drId'] ?? '') ?: null" :disabled="!$bisaUbahResep"
                                        wire:key="{{ $this->renderKey('modal-apotek-online', ['lov-dokter-resep', $formApotek['drId'] ?? '']) }}" />
                                    <p class="mt-1 text-sm {{ ($formApotek['kdDokterBpjs'] ?? '') === '' ? 'text-error' : 'text-muted' }}">
                                        Kode BPJS dikirim: <span class="font-mono font-semibold">{{ ($formApotek['kdDokterBpjs'] ?? '') ?: 'kosong — lengkapi master Dokter' }}</span>
                                    </p>
                                </div>
                                <div>
                                    <livewire:lov.poli.lov-poli target="apotekOnlinePoli" label="Poli Resep *"
                                        :initialPoliId="($formApotek['poliId'] ?? '') ?: null" :disabled="!$bisaUbahResep"
                                        wire:key="{{ $this->renderKey('modal-apotek-online', ['lov-poli-resep', $formApotek['poliId'] ?? '']) }}" />
                                    {{-- LOV poli sudah menampilkan "Kode BPJS: …"; peringatan hanya bila kosong --}}
                                    @if (($formApotek['kdPoliBpjs'] ?? '') === '')
                                        <p class="mt-1 text-sm text-error">Kode BPJS poli kosong — lengkapi master Poli.</p>
                                    @endif
                                </div>
                                <div>
                                    <x-input-label value="Tgl Resep" :required="true" class="mb-1" />
                                    <x-text-input wire:model.live.debounce.500ms="formApotek.tglResep" placeholder="dd/mm/yyyy" :disabled="!$bisaUbahResep" />
                                    @if ($bisaUbahResep && !preg_match('#^\d{2}/\d{2}/\d{4}$#', $formApotek['tglResep'] ?? ''))
                                        <p class="mt-1 text-sm text-error">Format dd/mm/yyyy.</p>
                                    @endif
                                </div>
                                @if ($bisaUbahResep && $bedaDariKunjungan)
                                    <button type="button" wire:click="dokterPoliTglDariKunjungan" class="text-sm font-medium text-brand-green hover:underline dark:text-brand-lime">
                                        Kembalikan dokter, poli &amp; tgl ke data kunjungan
                                    </button>
                                @endif
                            </div>

                            <div class="space-y-1 text-base">
                                <div class="flex gap-3"><span class="w-28 shrink-0 text-muted">Model</span>
                                    <span class="text-ink dark:text-gray-100">{{ ($infoKunjungan['modelLama'] ?? false) ? 'Kronis lama (klaim KR, seluruh obat)' : 'Split BPJS + kronis (porsi kronis)' }}</span></div>
                            </div>

                            {{-- Obat kronis kunjungan (rstxn_rjobats): RUJUKAN saja — apoteker mengentri kiriman manual di kanan --}}
                            <div class="border rounded-lg border-hairline dark:border-gray-700">
                                <div class="px-3 py-2 text-sm font-semibold tracking-wide uppercase border-b rounded-t-lg text-muted bg-surface-soft border-hairline dark:bg-gray-800 dark:border-gray-700 dark:text-gray-300">
                                    {{ ($infoKunjungan['modelLama'] ?? false) ? 'Obat kunjungan' : 'Obat kronis kunjungan' }}
                                </div>
                                <ul class="overflow-y-auto divide-y max-h-72 divide-hairline dark:divide-gray-700">
                                    @forelse ($obatRujukan as $obatKronis)
                                        <li class="px-3 py-2 text-base">
                                            <div class="flex items-center gap-2">
                                                <span class="flex-1 min-w-0 truncate text-ink dark:text-gray-100" title="{{ $obatKronis['nama'] }}">{{ $obatKronis['nama'] }}</span>
                                                <span class="font-mono text-sm shrink-0 text-muted">{{ $obatKronis['jml'] }} · {{ $obatKronis['signa1'] }}dd{{ $obatKronis['signa2'] }} · {{ $obatKronis['jho'] }} hr</span>
                                            </div>
                                            @if ($obatKronis['catatan'] !== '')
                                                <p class="text-sm truncate text-muted" title="{{ $obatKronis['catatan'] }}">{{ $obatKronis['catatan'] }}</p>
                                            @endif
                                        </li>
                                    @empty
                                        <li class="px-3 py-3 text-base text-muted">Tidak ada obat kronis di kunjungan ini.</li>
                                    @endforelse
                                </ul>
                            </div>
                        </div>
                    </div>
