{{-- resources/views/pages/components/gudang/kartu-stock-apt/cetak-kartu-stock-apt-print.blade.php --}}
{{-- PDF "Unduh Pemakaian Obat" dari Kartu Stock Apotek / OKT Apotek. Data sudah dirakit di komponen
     transaksi/gudang/kartu-stock-apt/kartu-stock-apt-unduh (rekapKelompok) — sama dgn isi Excel-nya.
     No Pelayanan = nobooking (bukan PK transaksi). --}}
<x-pdf.layout-a4-with-out-background title="PEMAKAIAN OBAT PER PASIEN">

    @php
        $angka = fn($nilai) => number_format((float) $nilai, 0, ',', '.');
        $kelompokList = $data['kelompokList'] ?? [];
    @endphp

    <table class="w-full mb-2">
        <tr>
            <td class="py-0.5 w-1/6">Obat</td>
            <td class="py-0.5 font-bold">: {{ $data['namaObat'] ?? '-' }} ({{ $data['kodeObat'] ?? '-' }})</td>
        </tr>
        <tr>
            <td class="py-0.5">Tanggal</td>
            <td class="py-0.5">: {{ $data['periode'] ?? '-' }}</td>
        </tr>
    </table>

    @foreach ($kelompokList as $kelompok)
        <p class="mt-3 mb-1 font-bold">{{ $kelompok['judul'] }}</p>
        <table class="w-full border border-collapse border-black">
            <thead>
                <tr class="bg-gray-100">
                    <th class="px-1 py-1 border border-black">Tgl Pelayanan</th>
                    <th class="px-1 py-1 border border-black">No Pelayanan</th>
                    <th class="px-1 py-1 border border-black">No Reg</th>
                    {{-- Pasien & Dokter dipatok 1/5 supaya kolom antarkelompok sejajar. --}}
                    <th class="w-1/5 px-1 py-1 border border-black">Pasien</th>
                    <th class="w-1/5 px-1 py-1 border border-black">Dokter</th>
                    <th class="px-1 py-1 border border-black">Harga</th>
                    <th class="px-1 py-1 border border-black">Jml</th>
                    <th class="px-1 py-1 border border-black">Total</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($kelompok['rows'] as $row)
                    <tr>
                        <td class="px-1 py-0.5 text-center align-top border border-black">{{ $row['tanggal'] }}</td>
                        <td class="px-1 py-0.5 align-top border border-black">{{ $row['noPelayanan'] }}</td>
                        <td class="px-1 py-0.5 align-top border border-black">{{ $row['regNo'] }}</td>
                        <td class="px-1 py-0.5 align-top border border-black">{{ $row['regName'] }}</td>
                        <td class="px-1 py-0.5 align-top border border-black">{{ $row['drName'] }}</td>
                        <td class="px-1 py-0.5 text-right align-top border border-black">{{ $angka($row['harga']) }}</td>
                        <td class="px-1 py-0.5 text-right align-top border border-black">{{ $angka($row['jumlah']) }}</td>
                        <td class="px-1 py-0.5 text-right align-top border border-black">{{ $angka($row['total']) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="px-1 py-0.5 text-center border border-black">Tidak ada pemakaian</td>
                    </tr>
                @endforelse
                <tr class="font-bold">
                    <td colspan="6" class="px-1 py-0.5 text-right border border-black">TOTAL {{ $kelompok['judul'] }}</td>
                    <td class="px-1 py-0.5 text-right border border-black">{{ $angka($kelompok['jumlah']) }}</td>
                    <td class="px-1 py-0.5 text-right border border-black">{{ $angka($kelompok['total']) }}</td>
                </tr>
            </tbody>
        </table>
    @endforeach

    <table class="w-full mt-3 border border-collapse border-black">
        <tr class="font-bold bg-gray-100">
            <td class="px-1 py-1 text-right border border-black">TOTAL SEMUA</td>
            <td class="w-1/6 px-1 py-1 text-right border border-black">{{ $angka(array_sum(array_column($kelompokList, 'jumlah'))) }}</td>
            <td class="w-1/6 px-1 py-1 text-right border border-black">{{ $angka(array_sum(array_column($kelompokList, 'total'))) }}</td>
        </tr>
    </table>

</x-pdf.layout-a4-with-out-background>
