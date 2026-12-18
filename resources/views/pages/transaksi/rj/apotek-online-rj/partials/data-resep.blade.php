{{-- Kolom kiri modal Apotek Online RJ: data resep + e-resep dokter (rujukan). Dipakai @include dari apotek-online-rj-actions; variabel & $this milik komponen induk. --}}
                    {{-- ══ KIRI: Data Resep + E-Resep dokter (rujukan) ══ --}}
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

                            <div class="space-y-1 text-base">
                                <div class="flex gap-3"><span class="w-28 shrink-0 text-muted">Dokter</span><span class="text-ink dark:text-gray-100">{{ $infoKunjungan['drName'] ?? '-' }}</span></div>
                                <div class="flex gap-3"><span class="w-28 shrink-0 text-muted">Poli</span><span class="text-ink dark:text-gray-100">{{ $infoKunjungan['poliDesc'] ?? '-' }}</span></div>
                                <div class="flex gap-3"><span class="w-28 shrink-0 text-muted">Tgl Resep</span><span class="font-mono text-ink dark:text-gray-100">{{ ($infoKunjungan['rjDateTampil'] ?? '') ?: '-' }}</span></div>
                                <div class="flex gap-3"><span class="w-28 shrink-0 text-muted">Model</span>
                                    <span class="text-ink dark:text-gray-100">{{ ($infoKunjungan['modelLama'] ?? false) ? 'Kronis lama (klaim KR, seluruh obat)' : 'Split BPJS + kronis (porsi kronis)' }}</span></div>
                            </div>

                            {{-- E-resep dokter: pembanding yang diresepkan vs yang diklaim --}}
                            <div class="border rounded-lg border-hairline dark:border-gray-700">
                                <div class="px-3 py-2 text-sm font-semibold tracking-wide uppercase border-b rounded-t-lg text-muted bg-surface-soft border-hairline dark:bg-gray-800 dark:border-gray-700 dark:text-gray-300">
                                    E-Resep dokter
                                </div>
                                <ul class="overflow-y-auto divide-y max-h-48 divide-hairline dark:divide-gray-700">
                                    @forelse ($eresepLembar as $lembar)
                                        @foreach ($lembar['nonRacikan'] as $obatEresep)
                                            <li class="flex items-center gap-2 px-3 py-2 text-base">
                                                <span class="w-4 shrink-0 text-success">{{ in_array((string) ($obatEresep['productId'] ?? ''), $productIdDiklaim, true) ? '✓' : '' }}</span>
                                                <span class="flex-1 min-w-0 truncate text-ink dark:text-gray-100" title="{{ $obatEresep['productName'] ?? '-' }}">{{ $obatEresep['productName'] ?? '-' }}</span>
                                                <span class="font-mono text-sm shrink-0 text-muted">{{ ($obatEresep['signaX'] ?? '-') . 'x' . ($obatEresep['signaHari'] ?? '-') }} · {{ $obatEresep['qty'] ?? '-' }}</span>
                                            </li>
                                        @endforeach
                                        @foreach ($lembar['racikan'] as $noRacikanEresep => $daftarBahan)
                                            <li class="px-3 py-2 text-base">
                                                <span class="font-semibold text-ink dark:text-gray-100">Racikan {{ $noRacikanEresep }}</span>
                                                <span class="text-sm text-muted">— {{ collect($daftarBahan)->pluck('productName')->filter()->implode(', ') }}</span>
                                            </li>
                                        @endforeach
                                    @empty
                                        <li class="px-3 py-3 text-base text-muted">Tidak ada e-resep dokter.</li>
                                    @endforelse
                                </ul>
                            </div>
                        </div>
                    </div>
