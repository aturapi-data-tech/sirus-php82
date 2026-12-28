{{-- Tabel hasil lab pasien, dikelompokkan per kelompok pemeriksaan. $hasilList = baris dari barisHasilLab(). --}}
<div class="overflow-x-auto border rounded-lg bg-canvas border-hairline">
    <table class="ds-table ds-table-rapat min-w-[36rem]">
        <thead>
            <tr>
                <th class="w-[40%]">Pemeriksaan</th>
                <th class="w-[20%]">Hasil</th>
                <th class="w-[25%]">Nilai Rujukan</th>
                <th class="w-[15%]">Keterangan</th>
            </tr>
        </thead>
        <tbody class="text-base">
            {{-- Rawat inap bisa punya kelompok sama di beberapa tanggal: tanggal ikut jadi kunci kelompok. --}}
            @foreach (collect($hasilList)->groupBy(fn($hasilLab) => $hasilLab['tglPeriksa'] . '|' . $hasilLab['kelompok']) as $hasilKelompokList)
                <tr class="bg-surface-soft">
                    <td colspan="4" class="font-semibold uppercase">
                        {{ $hasilKelompokList->first()['kelompok'] }}
                        <span class="font-normal normal-case text-muted">· {{ $hasilKelompokList->first()['tglPeriksa'] }}</span>
                    </td>
                </tr>
                @foreach ($hasilKelompokList as $hasilLab)
                    <tr>
                        {{-- Warna di <span>, bukan di <td>: .ds-table tbody td menimpa warna teks sel. --}}
                        <td>{{ $hasilLab['pemeriksaan'] }}</td>
                        <td><span @class(['font-mono', 'font-bold text-red-700' => $hasilLab['diLuarNormal'], 'text-ink' => !$hasilLab['diLuarNormal']])>{{ $hasilLab['hasil'] }}</span></td>
                        <td><span class="text-muted">{{ $hasilLab['nilaiRujukan'] }}</span></td>
                        <td><span @class(['font-semibold text-red-700' => $hasilLab['diLuarNormal']])>{{ $hasilLab['keterangan'] }}</span></td>
                    </tr>
                @endforeach
            @endforeach
        </tbody>
    </table>
</div>
