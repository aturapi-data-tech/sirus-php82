<?php

/**
 * Unduh Mutasi Gudang per transaksi — tombol di header History Mutasi Kartu Stock (Gudang), juga
 * Kartu Stock OKT — Gudang. Pasangan "Unduh Pemakaian Obat" di Kartu Stock Apotek: gudang tidak
 * melayani pasien, jadi kelompoknya mengikuti mutasi gudang:
 *   PENERIMAAN PBF  → imtxn_receivehdrs + imtxn_receivedtls (status bukan A/F; total = setelah diskon
 *                     baris dtl_persen/dtl_diskon/dtl_persen1/dtl_diskon1, SEBELUM diskon faktur & PPN —
 *                     rumus sama dgn daftar Penerimaan Medis)
 *   RETUR KE PBF    → imtxn_rtnrcvhdrs + imtxn_rtnrcvdtls (status bukan A/F, harga rtnrcv_price)
 *   TRANSFER KELUAR → imtxn_trfhdrs + imtxn_trfdtls (L, sl_codefrom gudang) — tanpa harga
 *   TRANSFER MASUK  → idem (L, sl_codeto gudang)
 *   BEBAN           → imtxn_bebanwhhdrs + imtxn_bebanwhdtls (L, cost_price)
 * Filter = view TKVIEW_IOSTOCKWHS, sehingga jumlahnya sejalan dgn kolom Masuk/Keluar kartu stok.
 * Opname (SOD/SOK) tidak ikut. Nomor transaksi internal (rcv_no, trf_no, beban_no) TIDAK ditulis;
 * penerimaan & retur memakai No Faktur.
 * Berkas = CSV siap-Excel (App\Support\Casemix\UnduhCsv). Untuk pengecekan: tanpa kop RS & baris TANGGAL,
 * baris pertama nama obat, tanggal selalu jadi kolom pertama (sama dgn unduhan Apotek).
 * PDF dari data yang sama (rekapKelompok) → pages.components.gudang.kartu-stock.cetak-kartu-stock-gudang-print.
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

    /** Kode lokasi gudang di immst_stocklocations (sama dgn view TKVIEW_IOSTOCKWHS). */
    private const SL_CODE_GUDANG = '04';

    private const KELOMPOK = [
        'RCV' => 'PENERIMAAN PBF',
        'RTN' => 'RETUR KE PBF',
        'TRF_OUT' => 'TRANSFER KELUAR',
        'TRF_IN' => 'TRANSFER MASUK',
        'B' => 'BEBAN',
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
        $this->dispatch('open-modal', name: 'kartu-stock-gudang-unduh');
    }

    public function tutupModal(): void
    {
        $this->resetValidation();
        $this->dispatch('close-modal', name: 'kartu-stock-gudang-unduh');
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

        $pdf = Pdf::loadView('pages.components.gudang.kartu-stock.cetak-kartu-stock-gudang-print', ['data' => $laporan])->setPaper('A4', 'portrait');

        return response()->streamDownload(fn() => print $pdf->output(), $laporan['namaBerkas'] . '.pdf');
    }

    /** Validasi tanggal + ambil mutasi per kelompok; null = gagal (error/toast sudah dikirim). */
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
        $mutasiPerKelompok = [
            'RCV' => $this->penerimaanPbf($rentang),
            'RTN' => $this->returKePbf($rentang),
            'TRF_OUT' => $this->transfer($rentang, keluar: true),
            'TRF_IN' => $this->transfer($rentang, keluar: false),
            'B' => $this->beban($rentang),
        ];

        if (collect($mutasiPerKelompok)->every(fn(Collection $rows) => $rows->isEmpty())) {
            $this->dispatch('toast', type: 'warning', message: "Tidak ada mutasi gudang {$namaObat} pada tanggal itu.");
            return null;
        }

        $satuHari = $dari->equalTo($sampai);

        return [
            'namaObat' => $namaObat,
            'kodeObat' => $this->productId,
            'periode' => $satuHari ? $this->tanggalDari : $this->tanggalDari . ' s/d ' . $this->tanggalSampai,
            'namaBerkas' => 'mutasi-gudang-' . $this->productId . '-' . $dari->format('Ymd') . ($satuHari ? '' : '-' . $sampai->format('Ymd')),
            'kelompokList' => $this->rekapKelompok($mutasiPerKelompok),
        ];
    }

    /** Baris + subtotal per kelompok — satu sumber untuk Excel dan PDF. Transfer tak berharga (berharga=false). */
    private function rekapKelompok(array $mutasiPerKelompok): array
    {
        $kelompokList = [];
        foreach (self::KELOMPOK as $kode => $judulKelompok) {
            $rows = $mutasiPerKelompok[$kode]->map(fn($row) => [
                'tanggal' => $row->tanggal,
                'keterangan' => (string) ($row->keterangan ?? ''),
                'faktur' => (string) ($row->faktur ?? ''),
                'harga' => (float) ($row->harga ?? 0),
                'jumlah' => (float) $row->jumlah,
                'total' => round((float) ($row->total ?? 0), 2),
            ])->all();

            $kelompokList[] = [
                'judul' => $judulKelompok,
                'judulKeterangan' => match ($kode) {
                    'RCV', 'RTN' => 'Supplier',
                    'TRF_OUT' => 'Tujuan',
                    'TRF_IN' => 'Asal',
                    default => 'Keterangan',
                },
                'berharga' => !in_array($kode, ['TRF_OUT', 'TRF_IN'], true),
                'rows' => $rows,
                'jumlah' => array_sum(array_column($rows, 'jumlah')),
                'total' => round(array_sum(array_column($rows, 'total')), 2),
            ];
        }

        return $kelompokList;
    }

    private function penerimaanPbf(array $rentang): Collection
    {
        $nilaiSetelahDiskonBaris = "(NVL(ob.qty,0)*NVL(ob.cost_price,0))
            - ((NVL(ob.qty,0)*NVL(ob.cost_price,0)) * NVL(ob.dtl_persen,0)/100)
            - NVL(ob.dtl_diskon,0)
            - (((NVL(ob.qty,0)*NVL(ob.cost_price,0))
                - ((NVL(ob.qty,0)*NVL(ob.cost_price,0)) * NVL(ob.dtl_persen,0)/100)
                - NVL(ob.dtl_diskon,0))
              * NVL(ob.dtl_persen1,0)/100)
            - NVL(ob.dtl_diskon1,0)";

        return DB::table('imtxn_receivehdrs as hd')
            ->join('imtxn_receivedtls as ob', 'ob.rcv_no', '=', 'hd.rcv_no')
            ->leftJoin('immst_suppliers as sp', 'sp.supp_id', '=', 'hd.supp_id')
            ->where('ob.product_id', $this->productId)
            ->whereNotIn('hd.rcv_status', ['A', 'F'])
            ->whereRaw("hd.rcv_date >= TO_DATE(?,'YYYY-MM-DD') AND hd.rcv_date < TO_DATE(?,'YYYY-MM-DD')", $rentang)
            ->groupBy('hd.rcv_no', 'hd.rcv_date', 'sp.supp_name', 'hd.faktur', 'ob.cost_price')
            ->select([
                DB::raw("TO_CHAR(hd.rcv_date,'dd/mm/yyyy') as tanggal"),
                DB::raw('sp.supp_name as keterangan'),
                'hd.faktur',
                DB::raw('NVL(ob.cost_price,0) as harga'),
                DB::raw('SUM(NVL(ob.qty,0)) as jumlah'),
                DB::raw("SUM({$nilaiSetelahDiskonBaris}) as total"),
            ])
            ->orderBy('hd.rcv_date')
            ->orderBy('hd.rcv_no')
            ->get();
    }

    private function returKePbf(array $rentang): Collection
    {
        return DB::table('imtxn_rtnrcvhdrs as hd')
            ->join('imtxn_rtnrcvdtls as ob', 'ob.rcv_no', '=', 'hd.rcv_no')
            ->leftJoin('imtxn_receivehdrs as rc', 'rc.rcv_no', '=', 'hd.rcv_no')
            ->leftJoin('immst_suppliers as sp', 'sp.supp_id', '=', 'rc.supp_id')
            ->where('ob.product_id', $this->productId)
            ->whereNotIn('hd.rtnrcv_status', ['A', 'F'])
            ->whereRaw("hd.rtnrcv_date >= TO_DATE(?,'YYYY-MM-DD') AND hd.rtnrcv_date < TO_DATE(?,'YYYY-MM-DD')", $rentang)
            ->groupBy('hd.rcv_no', 'hd.rtnrcv_date', 'sp.supp_name', 'rc.faktur', 'ob.rtnrcv_price')
            ->select([
                DB::raw("TO_CHAR(hd.rtnrcv_date,'dd/mm/yyyy') as tanggal"),
                DB::raw('sp.supp_name as keterangan'),
                'rc.faktur',
                DB::raw('NVL(ob.rtnrcv_price,0) as harga'),
                DB::raw('SUM(NVL(ob.qty,0)) as jumlah'),
                DB::raw('SUM(NVL(ob.qty,0) * NVL(ob.rtnrcv_price,0)) as total'),
            ])
            ->orderBy('hd.rtnrcv_date')
            ->orderBy('hd.rcv_no')
            ->get();
    }

    /** Transfer antar lokasi: keterangan = lokasi lawan ("ke …" / "dari …"); transfer tidak berharga. */
    private function transfer(array $rentang, bool $keluar): Collection
    {
        $kolomGudang = $keluar ? 'hd.sl_codefrom' : 'hd.sl_codeto';
        $kolomLawan = $keluar ? 'hd.sl_codeto' : 'hd.sl_codefrom';
        $awalan = $keluar ? 'ke ' : 'dari ';

        return DB::table('imtxn_trfhdrs as hd')
            ->join('imtxn_trfdtls as ob', 'ob.trf_no', '=', 'hd.trf_no')
            ->leftJoin('immst_stocklocations as lk', 'lk.sl_code', '=', $kolomLawan)
            ->where('ob.product_id', $this->productId)
            ->where('hd.trf_status', 'L')
            ->where($kolomGudang, self::SL_CODE_GUDANG)
            ->whereRaw("hd.trf_date >= TO_DATE(?,'YYYY-MM-DD') AND hd.trf_date < TO_DATE(?,'YYYY-MM-DD')", $rentang)
            ->groupBy('hd.trf_no', 'hd.trf_date', 'lk.sl_name', $kolomLawan)
            ->select([
                DB::raw("TO_CHAR(hd.trf_date,'dd/mm/yyyy') as tanggal"),
                DB::raw("'{$awalan}' || NVL(lk.sl_name, {$kolomLawan}) as keterangan"),
                DB::raw('NULL as faktur'),
                DB::raw('NULL as harga'),
                DB::raw('SUM(NVL(ob.qty,0)) as jumlah'),
                DB::raw('NULL as total'),
            ])
            ->orderBy('hd.trf_date')
            ->orderBy('hd.trf_no')
            ->get();
    }

    private function beban(array $rentang): Collection
    {
        return DB::table('imtxn_bebanwhhdrs as hd')
            ->join('imtxn_bebanwhdtls as ob', 'ob.beban_no', '=', 'hd.beban_no')
            ->where('ob.product_id', $this->productId)
            ->where('hd.beban_status', 'L')
            ->whereRaw("hd.beban_date >= TO_DATE(?,'YYYY-MM-DD') AND hd.beban_date < TO_DATE(?,'YYYY-MM-DD')", $rentang)
            ->groupBy('hd.beban_no', 'hd.beban_date', 'hd.beban_desc', 'ob.cost_price')
            ->select([
                DB::raw("TO_CHAR(hd.beban_date,'dd/mm/yyyy') as tanggal"),
                DB::raw('hd.beban_desc as keterangan'),
                DB::raw('NULL as faktur'),
                DB::raw('NVL(ob.cost_price,0) as harga'),
                DB::raw('SUM(NVL(ob.qty,0)) as jumlah'),
                DB::raw('SUM(NVL(ob.qty,0) * NVL(ob.cost_price,0)) as total'),
            ])
            ->orderBy('hd.beban_date')
            ->orderBy('hd.beban_no')
            ->get();
    }

    /** Baris CSV per kelompok + subtotal — setelah baris nama obat yang jadi kepala berkas. */
    private function barisLaporan(array $kelompokList): \Generator
    {
        foreach ($kelompokList as $kelompok) {
            $berharga = $kelompok['berharga'];
            yield [''];
            yield [$kelompok['judul']];
            yield ['Tanggal', $kelompok['judulKeterangan'], 'No Faktur', ...($berharga ? ['Harga', 'Jml', 'Total'] : ['', 'Jml'])];
            foreach ($kelompok['rows'] as $row) {
                yield [$row['tanggal'], $row['keterangan'], $row['faktur'], ...($berharga ? [$row['harga'], $row['jumlah'], $row['total']] : ['', $row['jumlah']])];
            }
            yield ['', 'TOTAL ' . $kelompok['judul'] . ' :', '', ...($berharga ? ['', $kelompok['jumlah'], $kelompok['total']] : ['', $kelompok['jumlah']])];
        }
    }
};
?>

<div>
    <x-outline-button type="button" wire:click="bukaModal" class="!px-3"
        title="Unduh mutasi gudang obat ini (penerimaan, retur, transfer, beban) sebagai Excel atau PDF">
        <x-ikon nama="unduh" />
        Unduh
    </x-outline-button>

    <x-modal name="kartu-stock-gudang-unduh" size="md" height="auto" focusable>
        <form wire:submit="unduhExcel" class="flex flex-col min-h-0">
            {{-- HEADER --}}
            <x-modul-dokumen.header judul="Unduh Mutasi Gudang" tutup="tutupModal"
                ikon="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4">
                PBF, retur, transfer, beban
            </x-modul-dokumen.header>

            {{-- BODY --}}
            <div class="flex-1 px-6 py-5 bg-surface-soft dark:bg-gray-950/20">
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <x-input-label for="tanggalDariGudang" value="Dari Tanggal" />
                        <x-text-input id="tanggalDariGudang" wire:model="tanggalDari" inputmode="numeric" maxlength="10"
                            autocomplete="off" placeholder="dd/mm/yyyy" class="mt-1" />
                        <x-input-error :messages="$errors->get('tanggalDari')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="tanggalSampaiGudang" value="Sampai Tanggal" />
                        <x-text-input id="tanggalSampaiGudang" wire:model="tanggalSampai" inputmode="numeric" maxlength="10"
                            autocomplete="off" placeholder="dd/mm/yyyy" class="mt-1" />
                        <x-input-error :messages="$errors->get('tanggalSampai')" class="mt-1" />
                    </div>
                </div>
                <p class="mt-3 text-xs text-muted dark:text-gray-400">
                    Total penerimaan = setelah diskon per baris, sebelum diskon faktur &amp; PPN. Stock opname tidak ikut.
                </p>
            </div>

            {{-- FOOTER --}}
            <div class="sticky bottom-0 z-10 px-6 py-4 mt-auto border-t bg-surface-soft border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p class="text-xs text-muted dark:text-gray-400">
                        Satu hari: isi tanggal yang sama.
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
