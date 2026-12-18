{{-- Footer modal Apotek Online RJ (pola PRB): kiri Hapus Resep + status, tengah Cek di BPJS, kanan Tutup + Kirim. Butuh $sudahAdaSjp dari induk. --}}
                {{-- FOOTER — tiga kelompok (sama dengan PRB, cegah salah klik):
                       [Hapus Resep di BPJS · ⓘ status]        [Cek di BPJS]        [Tutup · Kirim] --}}
                <div class="sticky bottom-0 z-10 px-6 py-4 border-t bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
                    <div class="flex flex-wrap items-center gap-3">
                        <div class="flex items-center flex-1 min-w-0 gap-3">
                            @if ($sudahAdaSjp && !$isFormLocked)
                                <x-confirm-button variant="danger" action="hapusResepDiBpjs()" title="Hapus Resep di BPJS"
                                    message="Hapus seluruh resep SJP {{ $formApotek['noSjp'] }} di BPJS? Data di SIRUS kembali jadi draf."
                                    confirmText="Ya, hapus" cancelText="Batal">
                                    <x-ikon nama="hapus" /> Hapus Resep
                                </x-confirm-button>
                            @endif
                            <p class="flex items-center gap-1.5 text-sm text-muted dark:text-gray-400">
                                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                                @if ($isFormLocked)
                                    <span>Mode lihat — kunjungan batal, data terkunci.</span>
                                @elseif (!$sudahAdaSjp)
                                    <span>Belum dikirim. Periksa obat, lalu Kirim ke Apotek Online.</span>
                                @elseif ($this->jumlahObatBelumTerkirim() > 0)
                                    <span>SJP <b class="font-mono text-ink dark:text-gray-100">{{ $formApotek['noSjp'] }}</b> — {{ $this->jumlahObatBelumTerkirim() }} obat belum terkirim.</span>
                                @else
                                    <span>SJP <b class="font-mono text-ink dark:text-gray-100">{{ $formApotek['noSjp'] }}</b> — semua obat terkirim.</span>
                                @endif
                            </p>
                        </div>

                        <div class="flex items-center gap-3 shrink-0">
                            {{-- Riwayat obat peserta: cek obat yang masih dalam masa pakai sebelum kirim (hanya membaca) --}}
                            <x-secondary-button type="button" wire:click="tarikRiwayatObatPeserta" wire:loading.attr="disabled" wire:target="tarikRiwayatObatPeserta">
                                <span wire:loading.remove wire:target="tarikRiwayatObatPeserta" class="flex items-center gap-1.5"><x-ikon nama="riwayat" ukuran="w-5 h-5" /> Riwayat Obat Peserta</span>
                                <span wire:loading wire:target="tarikRiwayatObatPeserta"><x-loading class="w-4 h-4" /> Menarik...</span>
                            </x-secondary-button>
                            @if ($sudahAdaSjp)
                                <x-secondary-button type="button" wire:click="tarikDaftarObatDiBpjs" wire:loading.attr="disabled" wire:target="tarikDaftarObatDiBpjs">
                                    <x-ikon nama="cari" ukuran="w-5 h-5" /> Cek di BPJS
                                </x-secondary-button>
                            @endif
                        </div>

                        <div class="flex flex-wrap items-center justify-end flex-1 gap-3">
                            <x-secondary-button type="button" x-on:click="tryClose()"><x-ikon nama="batal" ukuran="w-5 h-5" /> Tutup</x-secondary-button>

                            @if (!$isFormLocked && $this->jumlahObatBelumTerkirim() > 0)
                                <x-primary-button wire:click.prevent="kirimKlaim" wire:loading.attr="disabled" wire:target="kirimKlaim"
                                    class="gap-2 min-w-[160px] justify-center">
                                    <span wire:loading.remove wire:target="kirimKlaim" class="flex items-center gap-1.5">
                                        <x-ikon nama="kirim" ukuran="w-5 h-5" />
                                        {{ $sudahAdaSjp ? 'Kirim Obat yang Belum' : 'Kirim ke Apotek Online' }}
                                    </span>
                                    <span wire:loading wire:target="kirimKlaim"><x-loading class="w-4 h-4" /> Mengirim...</span>
                                </x-primary-button>
                            @endif
                        </div>
                    </div>
                </div>
