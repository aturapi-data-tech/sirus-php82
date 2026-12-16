{{-- Tabel hasil lab pasien, dikelompokkan per kelompok pemeriksaan. $hasilList = baris dari barisHasilLab(). --}}
<div class="overflow-x-auto border rounded-lg bg-canvas border-hairline">
    <table class="w-full min-w-[36rem]">
        <thead class="text-sm text-left uppercase bg-surface-soft text-muted">
            <tr>
                <th class="px-3 py-2 w-[40%]">Pemeriksaan</th>
                <th class="px-3 py-2 w-[20%]">Hasil</th>
                <th class="px-3 py-2 w-[25%]">Nilai Rujukan</th>
                <th class="px-3 py-2 w-[15%]">Keterangan</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-hairline">
            {{-- Rawat inap bisa punya kelompok sama di beberapa tanggal: tanggal ikut jadi kunci kelompok. --}}
            @foreach (collect($hasilList)->groupBy(fn($hasilLab) => $hasilLab['tglPeriksa'] . '|' . $hasilLab['kelompok']) as $hasilKelompokList)
                <tr class="bg-surface-soft">
                    <td colspan="4" class="px-3 py-1.5 text-sm font-semibold uppercase text-body">
                        {{ $hasilKelompokList->first()['kelompok'] }}
                        <span class="font-normal normal-case text-muted">· {{ $hasilKelompokList->first()['tglPeriksa'] }}</span>
                    </td>
                </tr>
                @foreach ($hasilKelompokList as $hasilLab)
                    <tr>
                        <td class="px-3 py-1.5 text-body">{{ $hasilLab['pemeriksaan'] }}</td>
                        <td @class(['px-3 py-1.5 font-mono', 'font-bold text-red-700' => $hasilLab['diLuarNormal'], 'text-ink' => !$hasilLab['diLuarNormal']])>{{ $hasilLab['hasil'] }}</td>
                        <td class="px-3 py-1.5 text-muted">{{ $hasilLab['nilaiRujukan'] }}</td>
                        <td @class(['px-3 py-1.5', 'font-semibold text-red-700' => $hasilLab['diLuarNormal'], 'text-body' => !$hasilLab['diLuarNormal']])>{{ $hasilLab['keterangan'] }}</td>
                    </tr>
                @endforeach
            @endforeach
        </tbody>
    </table>
</div>
