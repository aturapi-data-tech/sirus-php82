{{-- resources/views/pages/components/gudang/kartu-stock/cetak-kartu-stock-gudang-print.blade.php --}}
{{-- PDF "Unduh Mutasi Gudang" dari Kartu Stock Gudang / OKT Gudang. Data sudah dirakit di komponen
     transaksi/gudang/kartu-stock/kartu-stock-gudang-unduh (rekapKelompok) — sama dgn isi Excel-nya.
     Transfer tidak berharga: kolom Harga & Total kosong. Nomor transaksi internal tidak ditulis. --}}
<x-pdf.layout-a4-with-out-background title="MUTASI GUDANG">

    @php
        $angka = fn($nilai) => number_format((float) $nilai, 0, ',', '.');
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

    @foreach ($data['kelompokList'] ?? [] as $kelompok)
        <p class="mt-3 mb-1 font-bold">{{ $kelompok['judul'] }}</p>
        <table class="w-full border border-collapse border-black">
            <thead>
                <tr class="bg-gray-100">
                    {{-- Lebar dipatok 1/6 (keterangan = sisanya) supaya kolom antarkelompok sejajar. --}}
                    <th class="w-1/6 px-1 py-1 border border-black">Tanggal</th>
                    <th class="px-1 py-1 border border-black">{{ $kelompok['judulKeterangan'] }}</th>
                    <th class="w-1/6 px-1 py-1 border border-black">No Faktur</th>
                    <th class="w-1/6 px-1 py-1 border border-black">Harga</th>
                    <th class="w-1/6 px-1 py-1 border border-black">Jml</th>
                    <th class="w-1/6 px-1 py-1 border border-black">Total</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($kelompok['rows'] as $row)
                    <tr>
                        <td class="px-1 py-0.5 text-center align-top border border-black">{{ $row['tanggal'] }}</td>
                        <td class="px-1 py-0.5 align-top border border-black">{{ $row['keterangan'] }}</td>
                        <td class="px-1 py-0.5 align-top border border-black">{{ $row['faktur'] }}</td>
                        <td class="px-1 py-0.5 text-right align-top border border-black">{{ $kelompok['berharga'] ? $angka($row['harga']) : '' }}</td>
                        <td class="px-1 py-0.5 text-right align-top border border-black">{{ $angka($row['jumlah']) }}</td>
                        <td class="px-1 py-0.5 text-right align-top border border-black">{{ $kelompok['berharga'] ? $angka($row['total']) : '' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="px-1 py-0.5 text-center border border-black">Tidak ada mutasi</td>
                    </tr>
                @endforelse
                <tr class="font-bold">
                    <td colspan="4" class="px-1 py-0.5 text-right border border-black">TOTAL {{ $kelompok['judul'] }}</td>
                    <td class="px-1 py-0.5 text-right border border-black">{{ $angka($kelompok['jumlah']) }}</td>
                    <td class="px-1 py-0.5 text-right border border-black">{{ $kelompok['berharga'] ? $angka($kelompok['total']) : '' }}</td>
                </tr>
            </tbody>
        </table>
    @endforeach

</x-pdf.layout-a4-with-out-background>
