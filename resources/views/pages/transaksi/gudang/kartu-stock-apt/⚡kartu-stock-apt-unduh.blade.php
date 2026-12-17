<?php

/**
 * Unduh Pemakaian Obat per pasien — tombol di header History Mutasi Kartu Stock Apotek
 * (juga Kartu Stock OKT — Apotek). Meniru laporan 6i "TANGGAL : dd/mm/yyyy · NAMA OBAT":
 * dikelompokkan RAWAT JALAN / UGD / RESEP RAWAT INAP, kolom Tgl Pelayanan · No Pelayanan · No Reg · Pasien · Dokter · Harga · Jml · Total,
 * subtotal tiap kelompok lalu total semua. Untuk pengecekan (keputusan user 12/12/2026): tanpa kop RS &
 * baris TANGGAL — baris pertama nama obat, tanggal selalu jadi kolom pertama, sebelum No Pelayanan. No Pelayanan = kolom nobooking (bukan PK rj_no/sls_no, yang tak boleh
 * keluar dari aplikasi); resep RI memakai nomor pelayanan rawat inapnya (rstxn_rihdrs).
 *
 * Sumber = tabel detail yang sama dgn view TKVIEW_IOSTOCKAPTS (status L), sehingga jumlahnya
 * sejalan dengan kolom Keluar di kartu stok:
 *   RJ  → rstxn_rjhdrs + rstxn_rjobats (price)
 *   UGD → rstxn_ugdhdrs + rstxn_ugdobats (price)
 *   RI  → imtxn_slshdrs + imtxn_slsdtls (sales_price)
 * Dua bentuk berkas dari data yang sama (rekapKelompok):
 *   Excel → CSV siap-Excel (App\Support\Casemix\UnduhCsv), tanpa kop — untuk pengecekan;
 *   PDF   → pages.components.gudang.kartu-stock-apt.cetak-kartu-stock-apt-print (x-pdf layout, kop RS).
 */

use Livewire\Component;
use Livewire\Attributes\Locked;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use App\Support\Casemix\UnduhCsv;
use Barryvdh\DomPDF\Facade\Pdf;

new class extends Component {
    /** Obat yang sedang dibuka di kartu stok; komponen dipasang ulang (wire:key) saat obat berganti. */
    #[Locked]
    public string $productId = '';

    public string $tanggalDari = '';
    public string $tanggalSampai = '';

    private const KELOMPOK = [
        'RJ' => 'RAWAT JALAN',
        'UGD' => 'UGD',
        'RI' => 'RESEP / RAWAT INAP',
    ];

    private const HARI_MAKSIMAL = 366;

    protected function rules(): array
    {
        $formatTanggal = function (string $attribute, mixed $value, \Closure $fail) {
            if (!preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', (string) $value, $bagian) || !checkdate((int) $bagian[2], (int) $bagian[1], (int) $bagian[3])) {
                $fail(':attribute harus berformat dd/mm/yyyy, contoh 07/12/2026.');
            }
        };

        return [
            'tanggalDari' => ['required', $formatTanggal],
            'tanggalSampai' => ['required', $formatTanggal],
        ];
    }

    protected function messages(): array
    {
        return [
            'tanggalDari.required' => ':attribute wajib diisi.',
            'tanggalSampai.required' => ':attribute wajib diisi.',
        ];
    }

    protected function validationAttributes(): array
    {
        return ['tanggalDari' => 'Tanggal dari', 'tanggalSampai' => 'Tanggal sampai'];
    }

    public function bukaModal(): void
    {
        $hariIni = Carbon::now(config('app.timezone'))->format('d/m/Y');
        $this->tanggalDari = $hariIni;
        $this->tanggalSampai = $hariIni;
        $this->resetValidation();
        $this->dispatch('open-modal', name: 'kartu-stock-apt-unduh');
    }

    public function tutupModal(): void
    {
        $this->resetValidation();
        $this->dispatch('close-modal', name: 'kartu-stock-apt-unduh');
    }

    public function unduhExcel(): mixed
    {
        $laporan = $this->ambilLaporan();
        if ($laporan === null) {
            return null;
        }

        return UnduhCsv::kirim($laporan['namaBerkas'] . '.csv', [$laporan['namaObat']], $this->barisLaporan($laporan['kelompokList']));
    }

    public function unduhPdf(): mixed
    {
        $laporan = $this->ambilLaporan();
        if ($laporan === null) {
            return null;
        }

        $pdf = Pdf::loadView('pages.components.gudang.kartu-stock-apt.cetak-kartu-stock-apt-print', ['data' => $laporan])->setPaper('A4', 'portrait');

        return response()->streamDownload(fn() => print $pdf->output(), $laporan['namaBerkas'] . '.pdf');
    }

    /** Validasi tanggal + ambil pemakaian per kelompok; null = gagal (error/toast sudah dikirim). */
    private function ambilLaporan(): ?array
    {
        $this->tanggalDari = trim($this->tanggalDari);
        $this->tanggalSampai = trim($this->tanggalSampai);
        $this->validate();

        $dari = Carbon::createFromFormat('d/m/Y', $this->tanggalDari, config('app.timezone'))->startOfDay();
        $sampai = Carbon::createFromFormat('d/m/Y', $this->tanggalSampai, config('app.timezone'))->startOfDay();
        if ($sampai->lt($dari)) {
            $this->addError('tanggalSampai', 'Tanggal sampai tidak boleh sebelum tanggal dari.');
            return null;
        }
        if ($dari->diffInDays($sampai, true) >= self::HARI_MAKSIMAL) {
            $this->addError('tanggalSampai', 'Rentang paling lama ' . self::HARI_MAKSIMAL . ' hari.');
            return null;
        }

        $namaObat = (string) DB::table('immst_products')->where('product_id', $this->productId)->value('product_name');
        if ($namaObat === '') {
            $this->dispatch('toast', type: 'error', message: 'Obat tidak ditemukan.');
            return null;
        }

        $rentang = [$dari->format('Y-m-d'), $sampai->copy()->addDay()->format('Y-m-d')];
        $pemakaianPerKelompok = [
            'RJ' => $this->pemakaianKunjungan('rstxn_rjhdrs', 'rstxn_rjobats', $rentang),
            'UGD' => $this->pemakaianKunjungan('rstxn_ugdhdrs', 'rstxn_ugdobats', $rentang),
            'RI' => $this->pemakaianResepRawatInap($rentang),
        ];

        if (collect($pemakaianPerKelompok)->every(fn(Collection $rows) => $rows->isEmpty())) {
            $this->dispatch('toast', type: 'warning', message: "Tidak ada pemakaian {$namaObat} pada tanggal itu.");
            return null;
        }

        $satuHari = $dari->equalTo($sampai);

        return [
            'namaObat' => $namaObat,
            'kodeObat' => $this->productId,
            'periode' => $satuHari ? $this->tanggalDari : $this->tanggalDari . ' s/d ' . $this->tanggalSampai,
            'namaBerkas' => 'pemakaian-' . $this->productId . '-' . $dari->format('Ymd') . ($satuHari ? '' : '-' . $sampai->format('Ymd')),
            'kelompokList' => $this->rekapKelompok($pemakaianPerKelompok),
        ];
    }

    /** Baris + subtotal per kelompok — satu sumber untuk Excel dan PDF. */
    private function rekapKelompok(array $pemakaianPerKelompok): array
    {
        $kelompokList = [];
        foreach (self::KELOMPOK as $kode => $judulKelompok) {
            $rows = $pemakaianPerKelompok[$kode]->map(function ($row) {
                $harga = (float) $row->harga;
                $jumlah = (float) $row->jumlah;
                return [
                    'tanggal' => $row->tanggal,
                    'noPelayanan' => (string) ($row->no_pelayanan ?? ''),
                    'regNo' => (string) $row->reg_no,
                    'regName' => (string) ($row->reg_name ?? ''),
                    'drName' => (string) ($row->dr_name ?? ''),
                    'harga' => $harga,
                    'jumlah' => $jumlah,
                    'total' => $harga * $jumlah,
                ];
            })->all();

            $kelompokList[] = [
                'judul' => $judulKelompok,
                'rows' => $rows,
                'jumlah' => array_sum(array_column($rows, 'jumlah')),
                'total' => array_sum(array_column($rows, 'total')),
            ];
        }

        return $kelompokList;
    }

    /** RJ & UGD: satu baris per kunjungan + harga (struktur header/obat kedua jalur sama). */
    private function pemakaianKunjungan(string $tabelHeader, string $tabelObat, array $rentang): Collection
    {
        return DB::table("{$tabelHeader} as hd")
            ->join("{$tabelObat} as ob", 'ob.rj_no', '=', 'hd.rj_no')
            ->leftJoin('rsmst_pasiens as ps', 'ps.reg_no', '=', 'hd.reg_no')
            ->leftJoin('rsmst_doctors as dk', 'dk.dr_id', '=', 'hd.dr_id')
            ->where('ob.product_id', $this->productId)
            ->where('hd.rj_status', 'L')
            ->whereRaw("hd.rj_date >= TO_DATE(?,'YYYY-MM-DD') AND hd.rj_date < TO_DATE(?,'YYYY-MM-DD')", $rentang)
            ->groupBy('hd.rj_no', 'hd.rj_date', 'hd.nobooking', 'hd.reg_no', 'ps.reg_name', 'dk.dr_name', 'ob.price')
            ->select([
                DB::raw("TO_CHAR(hd.rj_date,'dd/mm/yyyy') as tanggal"),
                'hd.nobooking as no_pelayanan',
                'hd.reg_no',
                'ps.reg_name',
                'dk.dr_name',
                DB::raw('NVL(ob.price,0) as harga'),
                DB::raw('SUM(NVL(ob.qty,0)) as jumlah'),
            ])
            ->orderBy('hd.rj_date')
            ->orderBy('hd.rj_no')
            ->get();
    }

    /** Resep rawat inap (penjualan apotek ber-rihdr): satu baris per resep + harga jual. */
    private function pemakaianResepRawatInap(array $rentang): Collection
    {
        return DB::table('imtxn_slshdrs as hd')
            ->join('imtxn_slsdtls as ob', 'ob.sls_no', '=', 'hd.sls_no')
            ->leftJoin('rsmst_pasiens as ps', 'ps.reg_no', '=', 'hd.reg_no')
            ->leftJoin('rsmst_doctors as dk', 'dk.dr_id', '=', 'hd.dr_id')
            ->leftJoin('rstxn_rihdrs as ri', 'ri.rihdr_no', '=', 'hd.rihdr_no')
            ->where('ob.product_id', $this->productId)
            ->where('hd.status', 'L')
            ->whereRaw("hd.sls_date >= TO_DATE(?,'YYYY-MM-DD') AND hd.sls_date < TO_DATE(?,'YYYY-MM-DD')", $rentang)
            ->groupBy('hd.sls_no', 'hd.sls_date', 'ri.nobooking', 'hd.reg_no', 'ps.reg_name', 'dk.dr_name', 'ob.sales_price')
            ->select([
                DB::raw("TO_CHAR(hd.sls_date,'dd/mm/yyyy') as tanggal"),
                'ri.nobooking as no_pelayanan',
                'hd.reg_no',
                'ps.reg_name',
                'dk.dr_name',
                DB::raw('NVL(ob.sales_price,0) as harga'),
                DB::raw('SUM(NVL(ob.qty,0)) as jumlah'),
            ])
            ->orderBy('hd.sls_date')
            ->orderBy('hd.sls_no')
            ->get();
    }

    /** Baris CSV per kelompok (tata letak laporan kertas) — setelah baris nama obat yang jadi kepala berkas. */
    private function barisLaporan(array $kelompokList): \Generator
    {
        foreach ($kelompokList as $kelompok) {
            yield [''];
            yield [$kelompok['judul']];
            yield ['Tgl Pelayanan', 'No Pelayanan', 'No Reg', 'Pasien', 'Dokter', 'Harga', 'Jml', 'Total'];
            foreach ($kelompok['rows'] as $row) {
                yield [$row['tanggal'], $row['noPelayanan'], $row['regNo'], $row['regName'], $row['drName'], $row['harga'], $row['jumlah'], $row['total']];
            }
            yield ['', '', '', '', 'TOTAL ' . $kelompok['judul'] . ' :', '', $kelompok['jumlah'], $kelompok['total']];
        }

        yield [''];
        yield ['', '', '', '', 'TOTAL SEMUA :', '', array_sum(array_column($kelompokList, 'jumlah')), array_sum(array_column($kelompokList, 'total'))];
    }
};
?>

<div>
    <x-outline-button type="button" wire:click="bukaModal" class="!px-3"
        title="Unduh pemakaian obat ini per pasien (RJ, UGD, Resep RI) sebagai Excel atau PDF">
        <x-ikon nama="unduh" />
        Unduh
    </x-outline-button>

    <x-modal name="kartu-stock-apt-unduh" size="md" height="auto" focusable>
        <form wire:submit="unduhExcel" class="flex flex-col min-h-0">
            {{-- HEADER --}}
            <x-modul-dokumen.header judul="Unduh Pemakaian Obat" tutup="tutupModal"
                ikon="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4">
                Per pasien · RJ, UGD, Resep RI
            </x-modul-dokumen.header>

            {{-- BODY --}}
            <div class="flex-1 px-6 py-5 bg-surface-soft dark:bg-gray-950/20">
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <x-input-label for="tanggalDari" value="Dari Tanggal" />
                        <x-text-input id="tanggalDari" wire:model="tanggalDari" inputmode="numeric" maxlength="10"
                            autocomplete="off" placeholder="dd/mm/yyyy" class="mt-1" />
                        <x-input-error :messages="$errors->get('tanggalDari')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="tanggalSampai" value="Sampai Tanggal" />
                        <x-text-input id="tanggalSampai" wire:model="tanggalSampai" inputmode="numeric" maxlength="10"
                            autocomplete="off" placeholder="dd/mm/yyyy" class="mt-1" />
                        <x-input-error :messages="$errors->get('tanggalSampai')" class="mt-1" />
                    </div>
                </div>
            </div>

            {{-- FOOTER --}}
            <div class="sticky bottom-0 z-10 px-6 py-4 mt-auto border-t bg-surface-soft border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p class="text-xs text-muted dark:text-gray-400">
                        Satu hari: isi tanggal yang sama. Hanya transaksi selesai (= kolom Keluar kartu stok).
                    </p>
                    <div class="flex justify-end gap-2 ml-auto">
                        <x-secondary-button type="button" wire:click="tutupModal"><x-ikon nama="batal" /> Tutup</x-secondary-button>
                        <x-cetak-button type="button" wire:click="unduhPdf" label="Unduh PDF" />
                        <x-primary-button type="submit" wire:loading.attr="disabled" wire:target="unduhExcel">
                            <x-ikon nama="unduh" wire:loading.class="animate-pulse" wire:target="unduhExcel" />
                            Unduh Excel
                        </x-primary-button>
                    </div>
                </div>
            </div>
        </form>
    </x-modal>
</div>
