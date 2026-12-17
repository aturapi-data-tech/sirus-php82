@props([
    // Key daftar di $newForm (mis. 'kulturDarahHasil') — dipakai sebagai argumen aksi server.
    'namaDaftar',
    // Judul kecil di atas daftar.
    'title',
    // Baris yang sudah tersimpan di form.
    'barisList' => [],
    // Baris staging yang sedang disusun — isi dari properti barisKultur milik komponen induk.
    'barisBaru' => ['tgl' => '', 'hasil' => ''],
    // Read-only (form terkunci / mode lihat).
    'formReadOnly' => false,
    // Label & placeholder kolom hasil (mis. "Leukosit urin").
    'hasilLabel' => 'Hasil',
    'hasilPlaceholder' => 'Hasil pemeriksaan',
    'kosongTeks' => 'Belum ada hasil pada daftar.',
])

{{-- Daftar hasil kultur/pemeriksaan penunjang pada modul Surveilans HAIs.
     Kotak isian di atas (Enter di kolom terakhir = langsung tersimpan), tabel hanya berisi baris tersimpan.
     Komponen induk wajib punya method tambahKultur($namaDaftar): bool / batalKultur($namaDaftar) /
     hapusKultur($namaDaftar, $index) / setNowKultur($namaDaftar) dan properti $barisKultur[$namaDaftar]. --}}
<div>
    <p class="mb-2 text-xs font-semibold tracking-wide uppercase text-muted-soft">{{ $title }}</p>

    <div class="space-y-3">
        @unless ($formReadOnly)
            <x-modul-dokumen.kotak-entri :simpan="'tambahKultur(\'' . $namaDaftar . '\')'" :batal="'batalKultur(\'' . $namaDaftar . '\')'"
                wire:key="kultur-{{ $namaDaftar }}-entri" class="sm:grid-cols-[16rem_minmax(0,1fr)_auto]">
                <div>
                    <x-input-label value="Tanggal" />
                    <div class="flex gap-1 mt-1">
                        <x-text-input wire:model="barisKultur.{{ $namaDaftar }}.tgl" x-on:keydown.enter="if (!$el.value.trim()) $wire.setNowKultur('{{ $namaDaftar }}')"
                            placeholder="dd/mm/yyyy HH:mm:ss" :error="$errors->has('barisKultur.' . $namaDaftar . '.tgl')" class="w-full !px-2" />
                        <x-now-button wire:click="setNowKultur('{{ $namaDaftar }}')" x-on:click="fokus(1)" class="!p-2 shrink-0" />
                    </div>
                    <x-input-error :messages="$errors->get('barisKultur.' . $namaDaftar . '.tgl')" class="mt-1" />
                </div>
                <div>
                    <x-input-label :value="$hasilLabel" />
                    <x-text-input wire:model="barisKultur.{{ $namaDaftar }}.hasil" class="w-full mt-1 !px-2" :placeholder="$hasilPlaceholder" />
                </div>
            </x-modul-dokumen.kotak-entri>
        @endunless

        <div class="overflow-x-auto bg-canvas border rounded-2xl border-hairline dark:border-gray-700">
            <table class="ds-table ds-table-entri">
                <thead>
                    <tr>
                        <th class="ds-c w-10">No</th>
                        <th class="w-48">Tanggal &amp; Petugas</th>
                        <th>{{ $hasilLabel }}</th>
                        <th class="ds-c w-24">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($barisList as $indeks => $baris)
                        <tr wire:key="kultur-{{ $namaDaftar }}-{{ $indeks }}">
                            <td class="ds-c ds-td-meta">{{ $indeks + 1 }}</td>
                            <td>
                                <div class="ds-td-strong !text-base">{{ ($baris['tgl'] ?? '') ?: '-' }}</div>
                                <div class="ds-td-meta !text-sm">{{ ($baris['petugas'] ?? '') ?: '-' }}</div>
                            </td>
                            <td class="!text-base">{{ ($baris['hasil'] ?? '') ?: '-' }}</td>
                            <td class="ds-c">
                                @if (!$formReadOnly)
                                    <x-hapus-button :action="'hapusKultur(\'' . $namaDaftar . '\', ' . $indeks . ')'" title="Hapus Baris" message="Yakin hapus hasil ini? Baris langsung terhapus dari formulir tersimpan." />
                                @else
                                    <span class="text-muted-soft">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="ds-c italic text-muted-soft">{{ $kosongTeks }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
