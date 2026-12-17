@props([
    // Baris antibiotik yang sudah tersimpan di form.
    'barisList' => [],
    // Baris staging yang sedang disusun ($barisObat).
    'barisBaru' => [],
    // Read-only (form terkunci / mode lihat).
    'formReadOnly' => false,
    // Peta opsi dari App\Support\Options\SurveilansHaisOptions.
    'opsiRute' => [],
    'opsiIndikasi' => [],
])

{{-- Daftar pemakaian antibiotik pada modul Surveilans HAIs.
     Kotak isian di atas (Enter di kolom terakhir = langsung tersimpan), tabel hanya berisi baris tersimpan.
     Komponen induk wajib punya method tambahAntibiotik(): bool / batalAntibiotik() / hapusAntibiotik($index) /
     setNowObat($field) dan properti $barisObat. --}}
<div class="space-y-3">
    @unless ($formReadOnly)
        <x-modul-dokumen.kotak-entri simpan="tambahAntibiotik" batal="batalAntibiotik" wire:key="antibiotik-entri"
            class="sm:grid-cols-2 min-[1360px]:grid-cols-[minmax(0,1fr)_15.5rem_15.5rem_9rem_8.5rem_9.5rem_auto]">
            <div>
                <x-input-label value="Nama Obat" required />
                <x-text-input wire:model="barisObat.namaObat" :error="$errors->has('barisObat.namaObat')" class="w-full mt-1 !px-2" placeholder="mis. Ceftriaxone" />
                <x-input-error :messages="$errors->get('barisObat.namaObat')" class="mt-1" />
            </div>
            <div>
                <x-input-label value="Tgl Mulai" class="whitespace-nowrap" />
                <div class="flex gap-1 mt-1">
                    <x-text-input wire:model="barisObat.tglMulai" x-on:keydown.enter="if (!$el.value.trim()) $wire.setNowObat('tglMulai')"
                        placeholder="dd/mm/yyyy HH:mm:ss" :error="$errors->has('barisObat.tglMulai')" class="w-full !px-2" />
                    <x-now-button wire:click="setNowObat('tglMulai')" x-on:click="fokus(2)" class="!p-2 shrink-0" />
                </div>
                <x-input-error :messages="$errors->get('barisObat.tglMulai')" class="mt-1" />
            </div>
            <div>
                <x-input-label value="s/d Tgl" class="whitespace-nowrap" />
                <div class="flex gap-1 mt-1">
                    <x-text-input wire:model="barisObat.tglSelesai"
                        placeholder="dd/mm/yyyy HH:mm:ss" :error="$errors->has('barisObat.tglSelesai')" class="w-full !px-2" />
                    <x-now-button wire:click="setNowObat('tglSelesai')" x-on:click="fokus(3)" class="!p-2 shrink-0" />
                </div>
                <x-input-error :messages="$errors->get('barisObat.tglSelesai')" class="mt-1" />
            </div>
            <div>
                <x-input-label value="Dosis" />
                <x-text-input wire:model="barisObat.dosis" class="w-full mt-1 !px-2" placeholder="2 x 1 gr" />
            </div>
            <div>
                <x-input-label value="Rute" />
                <x-select-input wire:model="barisObat.rute" class="mt-1 !pl-2 !pr-8">
                    <option value="">— pilih —</option>
                    @foreach ($opsiRute as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </x-select-input>
            </div>
            <div>
                <x-input-label value="Indikasi" />
                <x-select-input wire:model="barisObat.indikasi" class="mt-1 !pl-2 !pr-8">
                    <option value="">— pilih —</option>
                    @foreach ($opsiIndikasi as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </x-select-input>
            </div>
            <x-slot:petunjuk>
                <strong>Enter</strong> = pindah kolom (di Tgl Mulai yang kosong: isi waktu sekarang). Panah atas / bawah = ganti pilihan. <strong>Enter</strong> di kolom Indikasi = langsung tersimpan beserta nama petugasnya.
            </x-slot:petunjuk>
        </x-modul-dokumen.kotak-entri>
    @endunless

    <div class="overflow-x-auto bg-canvas border rounded-2xl border-hairline dark:border-gray-700">
        <table class="ds-table ds-table-entri">
            <thead>
                <tr>
                    <th class="ds-c w-10">No</th>
                    <th>Obat &amp; Petugas</th>
                    <th>Waktu</th>
                    <th>Pemberian</th>
                    <th class="ds-c w-24">Aksi</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($barisList as $indeks => $baris)
                    <tr wire:key="obat-{{ $indeks }}">
                        <td class="ds-c ds-td-meta">{{ $indeks + 1 }}</td>
                        <td>
                            <div class="ds-td-strong !text-base">{{ ($baris['namaObat'] ?? '') ?: '-' }}</div>
                            <div class="ds-td-meta !text-sm">{{ ($baris['petugas'] ?? '') ?: '-' }}</div>
                        </td>
                        <td>
                            <x-modul-dokumen.nilai-berlabel :isi="['Mulai' => $baris['tglMulai'] ?? '', 's/d' => $baris['tglSelesai'] ?? '']" />
                        </td>
                        <td>
                            <x-modul-dokumen.nilai-berlabel :isi="[
                                'Dosis' => $baris['dosis'] ?? '',
                                'Rute' => $opsiRute[$baris['rute'] ?? ''] ?? '',
                                'Indikasi' => $opsiIndikasi[$baris['indikasi'] ?? ''] ?? '',
                            ]" />
                        </td>
                        <td class="ds-c">
                            @if (!$formReadOnly)
                                <x-hapus-button :action="'hapusAntibiotik(' . $indeks . ')'" title="Hapus Baris" message="Yakin hapus antibiotik ini? Baris langsung terhapus dari formulir tersimpan." />
                            @else
                                <span class="text-muted-soft">—</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="ds-c italic text-muted-soft">Belum ada antibiotik pada daftar.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
