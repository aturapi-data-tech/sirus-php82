<?php

/**
 * Unduh Pemakaian Obat per pasien — tombol di header History Mutasi Kartu Stock Apotek
 * (juga Kartu Stock OKT — Apotek). Meniru laporan 6i "TANGGAL : dd/mm/yyyy · NAMA OBAT":
 * dikelompokkan RAWAT JALAN / UGD / RESEP RAWAT INAP, kolom No Pelayanan · No Reg · Pasien · Dokter · Harga · Jml · Total,
 * subtotal tiap kelompok lalu total semua. No Pelayanan = kolom nobooking (bukan PK rj_no/sls_no, yang tak boleh
 * keluar dari aplikasi); resep RI memakai nomor pelayanan rawat inapnya (rstxn_rihdrs).
 *
 * Sumber = tabel detail yang sama dgn view TKVIEW_IOSTOCKAPTS (status L), sehingga jumlahnya
 * sejalan dengan kolom Keluar di kartu stok:
 *   RJ  → rstxn_rjhdrs + rstxn_rjobats (price)
 *   UGD → rstxn_ugdhdrs + rstxn_ugdobats (price)
 *   RI  → imtxn_slshdrs + imtxn_slsdtls (sales_price)
 * Berkas = CSV siap-Excel (App\Support\Casemix\UnduhCsv), pola unduhan Excel lain di repo ini.
 */

use Livewire\Component;
use Livewire\Attributes\Locked;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use App\Support\Casemix\UnduhCsv;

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
        return ['required' => ':attribute wajib diisi.'];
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
        $this->dispatch('open-modal', name: 'unduh-pemakaian-obat');
    }

    public function tutupModal(): void
    {
        $this->resetValidation();
        $this->dispatch('close-modal', name: 'unduh-pemakaian-obat');
    }

    public function unduh(): mixed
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
        $periode = $satuHari ? $this->tanggalDari : $this->tanggalDari . ' s/d ' . $this->tanggalSampai;
        $namaBerkas = 'pemakaian-' . $this->productId . '-' . $dari->format('Ymd') . ($satuHari ? '' : '-' . $sampai->format('Ymd')) . '.csv';
        $identitasRs = DB::table('rsmst_identitases')->select('int_name', 'int_address', 'int_city', 'int_phone1', 'int_phone2')->first();

        return UnduhCsv::kirim(
            $namaBerkas,
            [$identitasRs->int_name ?? ''],
            $this->barisLaporan($identitasRs, $periode, $namaObat, $pemakaianPerKelompok, $satuHari),
        );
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

    /** Baris CSV mengikuti tata letak laporan kertas; kolom Tgl Pelayanan (setelah No Pelayanan) hanya bila rentang lebih dari sehari. */
    private function barisLaporan(?object $identitasRs, string $periode, string $namaObat, array $pemakaianPerKelompok, bool $satuHari): \Generator
    {
        $telepon = collect([$identitasRs->int_phone1 ?? '', $identitasRs->int_phone2 ?? ''])->map(fn($nomor) => trim((string) $nomor))->filter()->implode(' - ');
        yield [trim((string) ($identitasRs->int_address ?? ''))];
        if ($telepon !== '') {
            yield ['Telp. ' . $telepon];
        }
        yield [strtoupper(trim((string) ($identitasRs->int_city ?? '')))];
        yield [''];
        yield ['TANGGAL : ' . $periode];
        yield [$namaObat];

        $kolomTanggal = $satuHari ? [] : ['Tgl Pelayanan'];
        $jumlahSemua = 0;
        $totalSemua = 0;

        foreach (self::KELOMPOK as $kode => $judulKelompok) {
            yield [''];
            yield [$judulKelompok];
            yield ['No Pelayanan', ...$kolomTanggal, 'No Reg', 'Pasien', 'Dokter', 'Harga', 'Jml', 'Total'];

            $jumlahKelompok = 0;
            $totalKelompok = 0;
            foreach ($pemakaianPerKelompok[$kode] as $row) {
                $harga = (float) $row->harga;
                $jumlah = (float) $row->jumlah;
                $jumlahKelompok += $jumlah;
                $totalKelompok += $harga * $jumlah;

                yield [(string) ($row->no_pelayanan ?? ''), ...($satuHari ? [] : [$row->tanggal]), $row->reg_no, $row->reg_name ?? '', $row->dr_name ?? '', $harga, $jumlah, $harga * $jumlah];
            }

            yield [...($satuHari ? [] : ['']), '', '', '', 'TOTAL ' . $judulKelompok . ' :', '', $jumlahKelompok, $totalKelompok];
            $jumlahSemua += $jumlahKelompok;
            $totalSemua += $totalKelompok;
        }

        yield [''];
        yield [...($satuHari ? [] : ['']), '', '', '', 'TOTAL SEMUA :', '', $jumlahSemua, $totalSemua];
    }
};
?>

<div>
    <x-outline-button type="button" wire:click="bukaModal" class="!px-3"
        title="Unduh pemakaian obat ini per pasien (RJ, UGD, Resep RI) sebagai Excel">
        <x-ikon nama="unduh" />
        Unduh Excel
    </x-outline-button>

    <x-modal name="unduh-pemakaian-obat" size="md" focusable>
        <x-modul-dokumen.header judul="Unduh Pemakaian Obat" tutup="tutupModal"
            ikon="M4 16v2a2 2 0 002 2h12a2 2 0 002-2v-2M7 10l5 5 5-5M12 15V3">
            Per pasien, dikelompokkan Rawat Jalan, UGD, dan Resep Rawat Inap
        </x-modul-dokumen.header>

        <form wire:submit="unduh" class="p-6 space-y-4">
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
            <p class="text-xs text-muted dark:text-gray-400">
                Satu hari: isi tanggal yang sama di kedua kolom. Hanya transaksi yang sudah selesai (sama dengan kolom
                Keluar di kartu stok).
            </p>

            <div class="flex justify-end gap-2 pt-2">
                <x-secondary-button type="button" wire:click="tutupModal"><x-ikon nama="batal" /> Tutup</x-secondary-button>
                <x-primary-button type="submit" wire:loading.attr="disabled" wire:target="unduh">
                    <x-ikon nama="unduh" wire:loading.class="animate-pulse" wire:target="unduh" />
                    Unduh Excel
                </x-primary-button>
            </div>
        </form>
    </x-modal>
</div>
