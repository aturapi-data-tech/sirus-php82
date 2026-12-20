{{-- resources/views/components/rujukan-kompetensi/kandidat-tabel.blade.php

    Tabel kandidat faskes tujuan — SATU bentuk untuk keenam panel Rujukan
    Berbasis Kompetensi (RJ/UGD/RI, jalur BPJS-SISRUTE maupun FHIR-SATUSEHAT).

    Dulu ada dua tabel berbeda: jalur BPJS menempelkan alamat, kelas, dan beban
    ke sel nama, sedangkan jalur FHIR memberi jarak kolomnya sendiri dan tak
    menampilkan alamat sama sekali. Angka yang sama pun bernama lain di tiap
    layar ("PPK/SATUSEHAT" vs "Org ID"). Sekarang keduanya memakai bentuk ini;
    keterangan yang tidak dipunyai suatu sumber sekadar tidak tampil.

    Semua meta dilebur ke sel Faskes (bukan kolom sendiri) karena panel ini
    hanya selebar sepertiga layar — kolom Aksi harus tetap terlihat tanpa
    menggulung ke samping.

    Prop:
      :rows          kandidatList apa adanya dari panel (bentuk SISRUTE atau FHIR)
      :selectedIndex kandidatIdx — indeks baris terpilih, null bila belum memilih
      :disabled      form terkunci
      :requireBpjs   true  = kandidat tanpa kode BPJS tak boleh dipilih (jalur
                             SISRUTE: rujukan BPJS butuh kode PPK tujuan)
                     false = jalur FHIR, kode BPJS boleh kosong
      action         nama method Livewire yang dipanggil, menerima INDEKS
--}}

@props([
    'rows' => [],
    'selectedIndex' => null,
    'disabled' => false,
    'requireBpjs' => false,
    'action' => 'pilihKandidat',
])

@use('App\Support\RujukanKompetensiTampil')

@if (!empty($rows))
    {{-- Daftar kartu, bukan tabel (keputusan user 2026-12-20): kolom "Pilih" terpisah memakan
         ±100px dari panel selebar sepertiga layar sehingga tiap keterangan turun baris. Kini sakelar
         menempel di kiri nama, keterangan memakai seluruh lebar, dan tiap potong keterangan
         whitespace-nowrap — yang turun ke baris berikut satu potong utuh, bukan terpotong di tengah. --}}
    <div class="mt-2 overflow-hidden border divide-y bg-canvas rounded-2xl border-hairline divide-hairline dark:border-gray-700 dark:divide-gray-700">
        @foreach ($rows as $indexKandidat => $kandidatMentah)
            @php
                $kandidat = RujukanKompetensiTampil::kandidatBaris($kandidatMentah);
                $terpilih = $selectedIndex === $indexKandidat;
                $tanpaBpjs = $requireBpjs && $kandidat['bpjs'] === '';
                $estimasi = RujukanKompetensiTampil::waktu($kandidat['estimasi']);
                // Kuota habis (terpakai ≥ kapasitas) → merah sebagai peringatan; selain itu gelap seperti jarak & jadwal.
                $kuotaPenuh = is_numeric($kandidat['kapasitas'] ?? null) && is_numeric($kandidat['terpakai'] ?? null)
                    && (int) $kandidat['terpakai'] >= (int) $kandidat['kapasitas'];
            @endphp
            {{-- Terpilih = garis kiri hijau + latar tipis: pilihan tetap jelas walau latar hijau 5% samar di layar redup.
                 Baris lain diberi garis transparan selebar sama supaya isinya tak bergeser saat dipilih. --}}
            <div class="flex items-start gap-3 px-3 py-2.5 border-l-4 {{ $terpilih ? 'border-brand-green bg-brand-green/5 dark:border-brand-lime dark:bg-brand-lime/5' : 'border-transparent' }}">
                {{-- wireClick dikirim INDEKS angka: nama faskes ber-& akan ter-escape ganda dan aksinya gagal diam-diam. --}}
                <div class="pt-0.5 shrink-0"
                    title="{{ $terpilih ? 'Dipilih' : ($tanpaBpjs ? 'Tak bisa dipilih: faskes non-BPJS' : 'Pilih faskes ini') }}">
                    <x-toggle :current="$terpilih ? 'Ya' : 'Tidak'" trueValue="Ya" falseValue="Tidak"
                        :disabled="$disabled || $tanpaBpjs"
                        wireClick="{{ $action }}({{ $indexKandidat }})" />
                </div>
                <div class="flex-1 min-w-0 text-sm">
                    <p class="font-semibold truncate text-ink dark:text-gray-100" title="{{ $kandidat['nama'] }}">
                        <span class="font-normal text-body dark:text-gray-300">{{ $indexKandidat + 1 }}.</span> {{ $kandidat['nama'] }}
                    </p>
                    @if (filled($kandidat['alamat']))
                        <p class="truncate text-body dark:text-gray-400" title="{{ $kandidat['alamat'] }}">{{ $kandidat['alamat'] }}</p>
                    @endif
                    {{-- Dua kode dari DUA SISTEM, dikirim bersama dan WAJIB milik RS yang sama — tertukar berarti
                         rujukan nyasar. Strata tampil HANYA bila server mengisinya. --}}
                    {{-- Kode = rujukan teknis → kecil; info yang dipakai memutuskan (jarak, jadwal, kuota) justru ditonjolkan di baris berikut. --}}
                    <div class="flex flex-wrap items-center mt-0.5 gap-x-3 gap-y-0.5 text-xs text-body dark:text-gray-400">
                        @if ($kandidat['bpjs'] === '')
                            <x-badge variant="gray">non-BPJS</x-badge>
                        @else
                            <span class="whitespace-nowrap">BPJS <span class="font-mono text-ink dark:text-gray-200">{{ $kandidat['bpjs'] }}</span></span>
                        @endif
                        <span class="whitespace-nowrap" title="Kode faskes di SATUSEHAT (Organization ID) — dipakai memasangkan faskes BPJS dengan SATUSEHAT">Org <span class="font-mono text-ink dark:text-gray-200">{{ $kandidat['orgId'] ?: '—' }}</span></span>
                        @if (filled($kandidat['strata']))
                            <x-badge variant="info" title="Strata kompetensi faskes menurut SATUSEHAT">Strata {{ $kandidat['strata'] }}</x-badge>
                        @endif
                    </div>
                    {{-- Kelas · jarak · waktu tempuh · jadwal · kapasitas dalam SATU baris lentur. Jadwal kosong = poli tak
                         praktik pada tanggal rencana padahal RS-nya tetap kandidat → ditandai supaya tak terpilih tanpa sadar. --}}
                    <div class="flex flex-wrap items-center mt-1 gap-x-3 gap-y-0.5 text-body dark:text-gray-400">
                        @if (filled($kandidat['kelas']))
                            <span class="whitespace-nowrap">Kelas {{ $kandidat['kelas'] }}</span>
                        @endif
                        <span class="font-semibold whitespace-nowrap tabular-nums text-ink dark:text-gray-100">{{ RujukanKompetensiTampil::jarak($kandidat['jarak']) }}@if ($estimasi !== '—') · {{ $estimasi }}@endif</span>
                        @if ($kandidat['jadwal'] === '')
                            <x-badge variant="warning" title="BPJS tidak mengirim jadwal praktik poli tujuan untuk tanggal rencana kunjungan">Jadwal kosong{{ filled($kandidat['tglJadwal']) ? ' ' . $kandidat['tglJadwal'] : '' }}</x-badge>
                        @elseif ($kandidat['jadwal'] !== null)
                            <span class="font-semibold whitespace-nowrap tabular-nums text-ink dark:text-gray-100" title="Jadwal praktik poli tujuan pada tanggal rencana">{{ $kandidat['jadwal'] }}</span>
                        @endif
                        @if (filled($kandidat['kapasitas']))
                            {{-- Label biasa seperti "Kelas"; hanya angkanya tebal (merah bila kuota habis). --}}
                            @php $warnaAngkaKuota = $kuotaPenuh ? 'text-red-700 dark:text-red-300' : 'text-ink dark:text-gray-100'; @endphp
                            <span class="whitespace-nowrap tabular-nums" title="Kuota rujukan poli tujuan pada tanggal rencana (semua sesi) dan yang sudah terpakai, menurut BPJS">kuota <span class="font-semibold {{ $warnaAngkaKuota }}">{{ $kandidat['kapasitas'] }}</span>@if (filled($kandidat['terpakai'])), terpakai <span class="font-semibold {{ $warnaAngkaKuota }}">{{ $kandidat['terpakai'] }}</span>@endif</span>
                        @endif
                    </div>
                    {{-- Ketersediaan tempat tidur per ruang (jalur FHIR, bed-availability): tersedia/total. --}}
                    @if (!empty($kandidat['tempatTidur']))
                        <div class="flex flex-wrap items-center mt-0.5 gap-x-3 gap-y-0.5 text-body dark:text-gray-400"
                            title="Tempat tidur tersedia / total per ruang, menurut SATUSEHAT">
                            <span class="whitespace-nowrap">Bed kosong:</span>
                            @foreach ($kandidat['tempatTidur'] as $tempatTidur)
                                <span class="whitespace-nowrap tabular-nums" title="{{ $tempatTidur['kategori'] }}">{{ $tempatTidur['nama'] }}
                                    <span class="{{ $tempatTidur['tersedia'] === 0 ? 'text-error-deep dark:text-red-300' : 'text-ink dark:text-gray-200' }}">{{ RujukanKompetensiTampil::angkaTempatTidur($tempatTidur) }}</span>
                                </span>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
        @endforeach
    </div>
@endif
