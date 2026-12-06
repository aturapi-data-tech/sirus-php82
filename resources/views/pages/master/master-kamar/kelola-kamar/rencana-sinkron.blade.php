{{--
    SINKRONKAN DARI MASTER KAMAR — tombol Susun Rencana → tabel langkah (centang) → Jalankan → hasil per langkah.
    Dipakai tab Aplicares & SIRS. Rencana dari App\Support\Kamar\RencanaSinkronKamar; komponen pemakai wajib punya:
      $rencanaSinkron, $rencanaSesuai, $pilihanSinkron, $hasilSinkron, $sudahSusunRencana,
      susunRencanaSinkron(), jalankanRencanaSinkron().

    Variabel: $namaSistem — 'Aplicares' | 'SIRS'; $penjelasan — satu kalimat model data sistem itu.
--}}
@php
    $daftarJenis = \App\Support\Kamar\RencanaSinkronKamar::JENIS;
    $bolehUbah = auth()->user()?->can('master.kamar.ubah') ?? false;
    $jumlahPerJenis = collect($rencanaSinkron)->countBy('jenis')->all();
    $jumlahDipilih = collect($rencanaSinkron)->keys()->filter(fn ($indeks) => $rencanaSinkron[$indeks]['bolehDipilih'] && !empty($pilihanSinkron[$indeks]))->count();
@endphp

<div x-data="{ buka: true }" class="border-b border-hairline-soft dark:border-gray-800 shrink-0">
    <div class="flex flex-wrap items-center justify-between gap-3 px-5 py-3">
        <button type="button" @click="buka = !buka" class="flex items-center gap-2 text-left">
            <x-ikon nama="muat-ulang" class="text-brand dark:text-brand-lime" />
            <span class="text-sm font-semibold text-body dark:text-gray-200">Sinkronkan dari Master Kamar</span>
            @if ($sudahSusunRencana)
                <x-badge variant="gray">{{ count($rencanaSinkron) }} langkah · {{ $rencanaSesuai }} sudah sesuai</x-badge>
            @endif
            <svg :class="buka ? 'rotate-180' : ''" class="w-4 h-4 text-muted-soft transition-transform" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
            </svg>
        </button>
        @if ($bolehUbah)
            <div class="flex items-center gap-2">
                <x-secondary-button wire:click="susunRencanaSinkron" wire:loading.attr="disabled" wire:target="susunRencanaSinkron,jalankanRencanaSinkron">
                    <x-loading size="xs" wire:loading wire:target="susunRencanaSinkron" class="mr-1" />
                    <span wire:loading.remove wire:target="susunRencanaSinkron">{{ $sudahSusunRencana ? 'Susun Ulang Rencana' : 'Susun Rencana' }}</span>
                    <span wire:loading wire:target="susunRencanaSinkron">Menyusun&hellip;</span>
                </x-secondary-button>
                @if ($sudahSusunRencana && $hasilSinkron === [])
                    <x-confirm-button variant="primary" action="jalankanRencanaSinkron()"
                        title="Jalankan Sinkron {{ $namaSistem }}"
                        :message="'Jalankan ' . $jumlahDipilih . ' langkah yang dicentang ke ' . $namaSistem . '? Proses bisa beberapa menit; jangan tutup halaman.'"
                        confirmText="Ya, jalankan" cancelText="Batal" :disabled="$jumlahDipilih === 0">
                        Jalankan ({{ $jumlahDipilih }})
                    </x-confirm-button>
                @endif
            </div>
        @endif
    </div>

    <div x-show="buka" x-transition.opacity class="border-t border-hairline-soft dark:border-gray-800">
        <div class="px-5 py-2.5 text-xs text-muted dark:text-gray-400 bg-surface-soft/50 dark:bg-gray-800/30">
            Master kamar SIRUS adalah acuan: {{ $penjelasan }}
            Langkah <strong>Hapus</strong> tidak dicentang otomatis, dan kamar yang masih ada pasien / dipakai 90 hari terakhir tidak dihapus.
        </div>

        <div wire:loading wire:target="jalankanRencanaSinkron" class="px-5 py-6 text-sm text-center text-muted dark:text-gray-400">
            <x-loading size="md" class="block mx-auto mb-2" />
            Menjalankan sinkron ke {{ $namaSistem }}&hellip; jangan tutup halaman.
        </div>

        @if ($sudahSusunRencana)
            <div wire:loading.remove wire:target="jalankanRencanaSinkron" class="max-h-[45vh] overflow-auto">
                @if ($rencanaSinkron === [])
                    <div class="px-5 py-6 text-sm text-center font-semibold text-emerald-700 dark:text-emerald-400">
                        Semua sudah sesuai master kamar — tidak ada yang perlu dikirim.
                    </div>
                @else
                    <div class="flex flex-wrap gap-2 px-5 py-2">
                        @foreach ($daftarJenis as $kodeJenis => $isiJenis)
                            @if (($jumlahPerJenis[$kodeJenis] ?? 0) > 0)
                                <x-badge :variant="$isiJenis[1]">{{ $isiJenis[0] }} {{ $jumlahPerJenis[$kodeJenis] }}</x-badge>
                            @endif
                        @endforeach
                    </div>
                    <table class="min-w-full text-sm">
                        <thead class="sticky top-0 z-10 bg-surface-card dark:bg-gray-800 text-xs uppercase text-muted dark:text-gray-400">
                            <tr>
                                <th class="w-10 px-4 py-2.5"></th>
                                <th class="px-4 py-2.5 text-left font-semibold">Langkah</th>
                                <th class="px-4 py-2.5 text-left font-semibold">Kamar / Tipe</th>
                                <th class="px-4 py-2.5 text-left font-semibold">Rincian</th>
                                @if ($hasilSinkron !== [])
                                    <th class="px-4 py-2.5 text-left font-semibold">Hasil</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-700 text-body dark:text-gray-200">
                            @foreach ($rencanaSinkron as $indeks => $langkah)
                                @php $hasil = $hasilSinkron[$indeks] ?? null; @endphp
                                <tr wire:key="rencana-{{ $namaSistem }}-{{ $indeks }}" class="{{ $langkah['bolehDipilih'] ? '' : 'opacity-70' }}">
                                    <td class="px-4 py-2.5 text-center">
                                        @if ($langkah['bolehDipilih'] && $hasilSinkron === [] && $bolehUbah)
                                            <input type="checkbox" wire:model.live="pilihanSinkron.{{ $indeks }}"
                                                class="rounded border-gray-300 text-brand focus:ring-brand dark:bg-gray-800 dark:border-gray-600">
                                        @endif
                                    </td>
                                    <td class="px-4 py-2.5"><x-badge :variant="$daftarJenis[$langkah['jenis']][1]">{{ $daftarJenis[$langkah['jenis']][0] }}</x-badge></td>
                                    <td class="px-4 py-2.5 font-medium">{{ $langkah['judul'] }}</td>
                                    <td class="px-4 py-2.5 text-xs text-muted dark:text-gray-400">{{ $langkah['rincian'] }}</td>
                                    @if ($hasilSinkron !== [])
                                        <td class="px-4 py-2.5 text-xs">
                                            @if ($hasil === null)
                                                <span class="text-muted-soft">tidak dijalankan</span>
                                            @elseif ($hasil['ok'])
                                                <x-badge variant="success">{{ $hasil['pesan'] }}</x-badge>
                                            @else
                                                <x-badge variant="danger">Gagal</x-badge>
                                                <div class="mt-1 text-red-700 dark:text-red-400 break-words">{{ $hasil['pesan'] }}</div>
                                            @endif
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </div>
        @else
            <div class="px-5 py-4 text-sm italic text-muted-soft dark:text-gray-500">
                Klik <strong>Susun Rencana</strong>: data {{ $namaSistem }} ditarik lalu dibandingkan dengan master kamar. Belum ada yang dikirim sampai Anda klik Jalankan.
            </div>
        @endif
    </div>
</div>
