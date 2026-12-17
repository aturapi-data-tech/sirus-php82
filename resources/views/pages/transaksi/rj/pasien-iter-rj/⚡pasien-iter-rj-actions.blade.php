<?php

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Stock\StockBalanceTrait;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Support\NomorPelayanan;
use App\Support\ResepIter;

/**
 * Salin resep iter → kunjungan pengambilan ulangan.
 *
 * Kunjungan baru: klaim Kronis (KR), tanggal hari ini, pasien/poli/dokter dari resep asal, tanpa
 * biaya admin & tanpa antrean poli. Obat disalin dengan harga hari ini; stok, jumlah, dan Exp. Date
 * tetap diperiksa apotek di Administrasi. Tidak ada kiriman ke BPJS.
 */
new class extends Component {
    use EmrRJTrait, StockBalanceTrait, WithRenderVersioningTrait;

    /** Sumber obat resep RJ = Apotek. */
    private const SL_CODE_APOTEK = '02';

    private const KLAIM_KRONIS = 'KR';

    /** Nomor antrean kunjungan Kronis — di luar antrean poli, sama dengan Daftar RJ. */
    private const NO_ANTRIAN_KRONIS = 999;

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-pasien-iter-rj'];

    #[Locked]
    public ?int $rjNoAsal = null;

    /** Ringkasan resep asal untuk ditampilkan. */
    #[Locked]
    public array $resepAsal = [];

    /** Obat iter di resep asal; dibaca ulang dari DB saat menyimpan. */
    #[Locked]
    public array $obatIter = [];

    /** Isian petugas, kunci = rjobat_dtl resep asal. */
    public array $pilihanObat = [];
    public array $jumlahObat = [];

    public function mount(): void
    {
        $this->registerAreas($this->renderAreas);
    }

    #[On('pasien-iter-rj.salin.open')]
    #[Authorize('rj.pasien-iter.tambah')]
    public function openSalin(int $rjNoAsal): void
    {
        $this->resetErrorBag();
        $this->reset(['rjNoAsal', 'resepAsal', 'obatIter', 'pilihanObat', 'jumlahObat']);

        $pesanPenolakan = $this->alasanTidakBisaDisalin($rjNoAsal);
        if ($pesanPenolakan) {
            $this->dispatch('toast', type: 'error', message: $pesanPenolakan, duration: 8000);
            $this->dispatch('refresh-after-pasien-iter.saved');
            return;
        }

        $this->rjNoAsal = $rjNoAsal;
        $this->resepAsal = $this->muatResepAsal($rjNoAsal);
        $this->obatIter = $this->muatObatIter($rjNoAsal);
        $this->resepAsal['obatIterHabis'] = $this->obatIterHabis();

        $aktifSampai = Carbon::createFromFormat('!d/m/Y', $this->resepAsal['tanggalResep'])
            ->addDays((int) collect($this->obatIter)->max('iterQty') * ResepIter::HARI_AKTIF_PER_ITER);
        $this->resepAsal['aktifSampai'] = $aktifSampai->format('d/m/Y');
        $this->resepAsal['masaAktifLewat'] = $aktifSampai->lt(Carbon::today());

        foreach ($this->obatIter as $obat) {
            $this->pilihanObat[$obat['rjobatDtl']] = $obat['bisaDisalin'];
            $this->jumlahObat[$obat['rjobatDtl']] = $obat['jumlah'];
        }

        $this->incrementVersion('modal-pasien-iter-rj');
        $this->dispatch('open-modal', name: 'pasien-iter-rj-salin');
    }

    public function closeModal(): void
    {
        $this->dispatch('close-modal', name: 'pasien-iter-rj-salin');
        $this->reset(['rjNoAsal', 'resepAsal', 'obatIter', 'pilihanObat', 'jumlahObat']);
        $this->resetErrorBag();
    }

    /** Syarat Salin; dicek saat membuka dan sekali lagi di dalam transaksi simpan. */
    private function alasanTidakBisaDisalin(int $rjNoAsal): ?string
    {
        if (!ResepIter::siap()) {
            return 'Kolom resep asal belum dibuat di server ini. Hubungi bagian IT.';
        }

        $resep = DB::table('rstxn_rjhdrs as h')
            ->leftJoin('rsmst_klaimtypes as k', 'k.klaim_id', '=', 'h.klaim_id')
            ->where('h.rj_no', $rjNoAsal)
            ->first(['h.rj_status', 'h.status_iter', 'h.rj_no_iter_asal', 'k.klaim_status']);

        if (!$resep || $resep->status_iter !== 'Y' || $resep->rj_no_iter_asal) {
            return 'Kunjungan ini bukan resep iter asli.';
        }
        if ($resep->rj_status !== 'L') {
            return 'Resep asal belum selesai di kasir.';
        }
        if (!in_array($resep->klaim_status, ['BPJS', 'KRONIS'], true)) {
            return 'Salin hanya untuk pasien BPJS. Pasien umum didaftarkan seperti biasa.';
        }
        return null;
    }

    private function muatResepAsal(int $rjNoAsal): array
    {
        $row = DB::table('rstxn_rjhdrs as h')
            ->leftJoin('rsmst_polis as po', 'po.poli_id', '=', 'h.poli_id')
            ->leftJoin('rsmst_doctors as d', 'd.dr_id', '=', 'h.dr_id')
            ->where('h.rj_no', $rjNoAsal)
            ->first(['h.rj_date', 'h.vno_sep', 'po.poli_desc', 'd.dr_name']);

        $ulanganTerakhir = DB::table('rstxn_rjhdrs')
            ->where('rj_no_iter_asal', $rjNoAsal)
            ->where('rj_status', 'L')
            ->max('rj_date');

        $rjNoBerjalan = DB::table('rstxn_rjhdrs')
            ->where('rj_no_iter_asal', $rjNoAsal)
            ->whereRaw("nvl(rj_status, 'A') = 'A'")
            ->max('rj_no');

        $pengambilanTerakhir = Carbon::parse($ulanganTerakhir ?: $row->rj_date)->startOfDay();
        $bisaDiambil = $pengambilanTerakhir->copy()->addDays(ResepIter::JARAK_HARI);

        return [
            'tanggalResep' => Carbon::parse($row->rj_date)->format('d/m/Y'),
            'poliDesc' => $row->poli_desc ?? '-',
            'drName' => $row->dr_name ?? '-',
            'nomorSepUlangan' => ResepIter::nomorSepUlangan($row->vno_sep),
            'ulanganKe' => ResepIter::jumlahUlangan($rjNoAsal) + 1,
            'pengambilanTerakhir' => $pengambilanTerakhir->format('d/m/Y'),
            'bisaDiambil' => $bisaDiambil->format('d/m/Y'),
            'rjNoBerjalan' => $rjNoBerjalan,
            'belumWaktunya' => $bisaDiambil->gt(Carbon::today()),
        ];
    }

    /** Nama obat yang jatah iter-nya sudah habis; hanya untuk pemberitahuan, tidak mengunci Salin. */
    private function obatIterHabis(): array
    {
        return collect($this->obatIter)
            ->filter(fn($obat) => $obat['iterQty'] < $this->resepAsal['ulanganKe'])
            ->map(fn($obat) => "{$obat['productName']} (iter {$obat['iterQty']}x)")
            ->values()
            ->all();
    }

    /** Obat iter resep asal beserta harga hari ini dan stok apotek. */
    private function muatObatIter(int $rjNoAsal): array
    {
        return DB::table('rstxn_rjobats as o')
            ->join('immst_products as pr', 'pr.product_id', '=', 'o.product_id')
            ->where('o.rj_no', $rjNoAsal)
            ->where('o.status_iter', 'Y')
            ->where('o.iter_qty', '>', 0)
            ->orderBy('o.rjobat_dtl')
            ->get([
                'o.rjobat_dtl', 'o.product_id', 'o.qty', 'o.iter_qty', 'o.rj_carapakai', 'o.rj_kapsul', 'o.rj_takar',
                'o.rj_ket', 'o.catatan_khusus', 'o.etiket_status', 'pr.product_name', 'pr.sales_price', 'pr.active_status',
            ])
            ->map(function ($row) {
                $aktif = (string) $row->active_status === '1';

                return [
                    'rjobatDtl' => (int) $row->rjobat_dtl,
                    'productId' => (string) $row->product_id,
                    'productName' => (string) $row->product_name,
                    'jumlah' => (float) $row->qty,
                    'harga' => (int) $row->sales_price,
                    'caraPakai' => $row->rj_carapakai,
                    'kapsul' => $row->rj_kapsul,
                    'takar' => $row->rj_takar,
                    'keterangan' => $row->rj_ket,
                    'catatanKhusus' => $row->catatan_khusus,
                    'etiketStatus' => $row->etiket_status,
                    'iterQty' => (int) $row->iter_qty,
                    'stok' => $this->saldoStok(self::SL_CODE_APOTEK, (string) $row->product_id),
                    'bisaDisalin' => $aktif,
                    'alasanDitahan' => $aktif ? null : 'Obat nonaktif, tambahkan penggantinya di Administrasi',
                ];
            })
            ->all();
    }

    protected function rules(): array
    {
        $rules = [];
        foreach ($this->obatDipilih() as $obat) {
            $rules['jumlahObat.' . $obat['rjobatDtl']] = 'bail|required|numeric|min:1|max:9999';
        }

        return $rules;
    }

    protected function messages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'numeric' => ':attribute harus berupa angka.',
            'min' => ':attribute minimal :min.',
            'max' => ':attribute maksimal :max.',
        ];
    }

    protected function validationAttributes(): array
    {
        return ['jumlahObat.*' => 'Jumlah'];
    }

    private function obatDipilih(): array
    {
        return array_values(array_filter($this->obatIter, fn(array $obat) => $obat['bisaDisalin'] && !empty($this->pilihanObat[$obat['rjobatDtl']])));
    }

    #[Authorize('rj.pasien-iter.tambah')]
    public function buatKunjunganUlangan(): void
    {
        if (!$this->rjNoAsal) {
            return;
        }

        // Harga & status obat selalu dari DB saat ini, bukan dari saat modal dibuka.
        $this->obatIter = $this->muatObatIter($this->rjNoAsal);
        $obatDipilih = $this->obatDipilih();

        $adaYangBisaDisalin = collect($this->obatIter)->contains('bisaDisalin', true);
        if ($adaYangBisaDisalin && !$obatDipilih) {
            $this->dispatch('toast', type: 'error', message: 'Pilih minimal satu obat yang diserahkan.');
            return;
        }

        if ($obatDipilih) {
            $this->validate();
        }

        $obatStokKurang = [];
        foreach ($obatDipilih as $obat) {
            $kebijakanStok = $this->terapkanKebijakanStok(self::SL_CODE_APOTEK, $obat['productId'], (float) $this->jumlahObat[$obat['rjobatDtl']]);
            if (!$kebijakanStok['boleh']) {
                $this->dispatch('toast', type: 'error', message: "Stok {$obat['productName']} tidak cukup.");
                return;
            }
            if (!$kebijakanStok['cukup']) {
                $obatStokKurang[] = $obat['productName'];
            }
        }

        try {
            $rjNoBaru = $this->simpanKunjunganUlangan($obatDipilih);
        } catch (LockTimeoutException $e) {
            $this->dispatch('toast', type: 'error', message: 'Sistem sedang sibuk, silakan coba lagi.');
            return;
        } catch (\RuntimeException $e) {
            // QueryException turunan RuntimeException — pesan SQL mentah tidak ditampilkan ke petugas.
            if ($e instanceof \PDOException) {
                report($e);
                $this->dispatch('toast', type: 'error', message: 'Kunjungan ulangan gagal disimpan, silakan coba lagi.');
                return;
            }
            $this->dispatch('toast', type: 'error', message: $e->getMessage(), duration: 8000);
            return;
        }

        $ulanganKe = $this->resepAsal['ulanganKe'];
        $this->closeModal();
        $this->dispatch('refresh-after-pasien-iter.saved');
        $this->dispatch('toast', type: 'success', message: "Kunjungan iter ke-{$ulanganKe} dibuat (No. RJ {$rjNoBaru}). Periksa obat, lalu teruskan ke kasir.", duration: 8000);

        if ($obatStokKurang) {
            $this->dispatch('toast', type: 'warning', message: 'Stok apotek kurang: ' . implode(', ', $obatStokKurang) . '.', duration: 8000);
        }
        if (auth()->user()?->can('rj.pasien-iter.bukaAdministrasi')) {
            $this->dispatch('emr-rj.administrasi.open', rjNo: $rjNoBaru);
        }
    }

    /** Nomor RJ & nomor baris obat dibuat dengan kunci yang sama seperti Daftar RJ; bentrok dengan sistem lama diulang. */
    private function simpanKunjunganUlangan(array $obatDipilih): int
    {
        $nomorPelayanan = NomorPelayanan::buatNomorBaru(NomorPelayanan::LAYANAN_RJ);
        $maksimalPercobaan = 5;

        for ($percobaan = 1; ; $percobaan++) {
            try {
                return Cache::lock('lock:rjno-seq', 15)->block(5, fn() => DB::transaction(function () use ($nomorPelayanan, $obatDipilih) {
                    // Kunci baris resep asal: resepnya tidak bisa dibatalkan di tengah penyalinan.
                    $this->lockRJRow($this->rjNoAsal);
                    $pesanPenolakan = $this->alasanTidakBisaDisalin($this->rjNoAsal);
                    if ($pesanPenolakan) {
                        throw new \RuntimeException($pesanPenolakan);
                    }

                    $rjNoBaru = (int) DB::table('rstxn_rjhdrs')->max('rj_no') + 1;
                    $this->insertHeader($rjNoBaru, $nomorPelayanan);
                    $this->insertObat($rjNoBaru, $obatDipilih);

                    // findDataRJ membentuk JSON kunjungan dari header yang baru ditulis.
                    $this->updateJsonRJ($rjNoBaru, $this->findDataRJ($rjNoBaru));
                    $this->appendAdminLogRJ($rjNoBaru, "Salin resep iter dari No. RJ {$this->rjNoAsal} ({$this->resepAsal['tanggalResep']}), " . count($obatDipilih) . ' obat');

                    return $rjNoBaru;
                }));
            } catch (QueryException $e) {
                if (!str_contains($e->getMessage(), 'ORA-00001') || $percobaan >= $maksimalPercobaan) {
                    throw $e;
                }
                usleep(random_int(50_000, 200_000));
            }
        }
    }

    private function insertHeader(int $rjNoBaru, string $nomorPelayanan): void
    {
        $asal = DB::table('rstxn_rjhdrs')->where('rj_no', $this->rjNoAsal)->first(['reg_no', 'poli_id', 'dr_id', 'sl_codefrom', 'vno_sep']);
        $sekarang = Carbon::now(config('app.timezone'));
        $waktuMasuk = DB::raw("to_date('" . $sekarang->format('d/m/Y H:i:s') . "','dd/mm/yyyy hh24:mi:ss')");
        $shift = DB::table('rstxn_shiftctls')
            ->whereNotNull('shift_start')
            ->whereNotNull('shift_end')
            ->whereRaw('? between shift_start and shift_end', [$sekarang->format('H:i:s')])
            ->value('shift');

        DB::table('rstxn_rjhdrs')->insert([
            'rj_no' => $rjNoBaru,
            'rj_no_iter_asal' => $this->rjNoAsal,
            'rj_date' => $waktuMasuk,
            'waktu_masuk_pelayanan' => $waktuMasuk,
            'reg_no' => $asal->reg_no,
            'nobooking' => $nomorPelayanan,
            'no_antrian' => self::NO_ANTRIAN_KRONIS,
            'klaim_id' => self::KLAIM_KRONIS,
            'poli_id' => $asal->poli_id,
            'dr_id' => $asal->dr_id,
            'shift' => (string) ($shift ?? '1'),
            'pass_status' => 'O',
            'cek_lab' => '0',
            'sl_codefrom' => $asal->sl_codefrom ?? '02',
            'kunjungan_internal_status' => '0',
            'vno_sep' => ResepIter::nomorSepUlangan($asal->vno_sep),
            'txn_status' => 'A',
            'rj_status' => 'A',
            'erm_status' => 'A',
            // Pengambilan ulangan tidak bertemu dokter → tanpa biaya admin & uang periksa.
            'rs_admin' => 0,
            'rj_admin' => 0,
            'poli_price' => 0,
        ]);
    }

    /** status_iter 'N' di salinan: penanda iter hanya di resep asli, jadi salinan tidak masuk daftar. */
    private function insertObat(int $rjNoBaru, array $obatDipilih): void
    {
        $rjobatDtl = (int) DB::table('rstxn_rjobats')->max('rjobat_dtl');
        $expDate = Carbon::now(config('app.timezone'))->addDays(30)->format('Y-m-d');

        foreach ($obatDipilih as $obat) {
            DB::table('rstxn_rjobats')->insert([
                'rjobat_dtl' => ++$rjobatDtl,
                'rj_no' => $rjNoBaru,
                'product_id' => $obat['productId'],
                'qty' => $this->jumlahObat[$obat['rjobatDtl']],
                'price' => $obat['harga'],
                'rj_carapakai' => $obat['caraPakai'],
                'rj_kapsul' => $obat['kapsul'],
                'rj_takar' => $obat['takar'],
                'rj_ket' => $obat['keterangan'],
                'catatan_khusus' => $obat['catatanKhusus'] ?: '-',
                'exp_date' => DB::raw("to_date('{$expDate}','yyyy-mm-dd')"),
                'etiket_status' => $obat['etiketStatus'] ?? 0,
                'status_kronis' => 'N',
                'qty_kronis' => 0,
                'qty_bpjs' => 0,
                'status_iter' => 'N',
                'iter_qty' => 0,
            ]);
        }
    }
};
?>

<div>
    <x-modal name="pasien-iter-rj-salin" size="full" height="full" focusable>
        {{-- Isi modal hanya di-mount saat ada resep dipilih --}}
        @if ($rjNoAsal)
        <div class="flex flex-col min-h-full" wire:key="{{ $this->renderKey('modal-pasien-iter-rj', [$rjNoAsal]) }}">

            <x-modul-dokumen.header judul="Salin Resep Iter"
                ikon="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"
                jalur="RJ">
                Membuat kunjungan iter ke-{{ $resepAsal['ulanganKe'] }}
            </x-modul-dokumen.header>

            <div class="px-6 pt-3">
                <livewire:pages::transaksi.rj.display-pasien-rj.display-pasien-rj :rjNo="$rjNoAsal"
                    wire:key="pasien-iter-rj-display-pasien-{{ $rjNoAsal }}" />
            </div>

            <div class="flex-1 px-6 py-4 space-y-4 bg-surface-soft/70 dark:bg-gray-950/20">

                @if ($resepAsal['obatIterHabis'])
                    <div class="px-4 py-2.5 text-sm border rounded-lg text-amber-800 bg-amber-50 border-amber-200 dark:text-amber-300 dark:bg-amber-900/20 dark:border-amber-700">
                        <strong>Iter sudah habis:</strong> {{ implode(', ', $resepAsal['obatIterHabis']) }}, sudah diambil
                        <strong>{{ $resepAsal['ulanganKe'] - 1 }} kali</strong>. Pengambilan ini melebihi resep dokter. Tetap bisa dilanjutkan bila memang perlu.
                    </div>
                @endif

                @if ($resepAsal['masaAktifLewat'])
                    <div class="px-4 py-2.5 text-sm border rounded-lg text-amber-800 bg-amber-50 border-amber-200 dark:text-amber-300 dark:bg-amber-900/20 dark:border-amber-700">
                        <strong>Masa iter sudah lewat:</strong> resep {{ $resepAsal['tanggalResep'] }} aktif sampai
                        <strong>{{ $resepAsal['aktifSampai'] }}</strong>. Tetap bisa dilanjutkan bila memang perlu.
                    </div>
                @endif

                @if ($resepAsal['rjNoBerjalan'])
                    <div class="px-4 py-2.5 text-sm border rounded-lg text-amber-800 bg-amber-50 border-amber-200 dark:text-amber-300 dark:bg-amber-900/20 dark:border-amber-700">
                        Pengambilan sebelumnya (No. RJ <strong>{{ $resepAsal['rjNoBerjalan'] }}</strong>) masih antri, belum diposting kasir, jadi belum dihitung. Pastikan tidak menyalin dua kali.
                    </div>
                @endif

                @if ($resepAsal['belumWaktunya'])
                    <div class="px-4 py-2.5 text-sm border rounded-lg text-amber-800 bg-amber-50 border-amber-200 dark:text-amber-300 dark:bg-amber-900/20 dark:border-amber-700">
                        Belum waktunya: pengambilan terakhir {{ $resepAsal['pengambilanTerakhir'] }}, berikutnya
                        <strong>{{ $resepAsal['bisaDiambil'] }}</strong>. Tetap bisa dilanjutkan bila memang perlu.
                    </div>
                @endif

                {{-- KUNJUNGAN YANG AKAN DIBUAT --}}
                <dl class="grid grid-cols-2 gap-4 p-4 text-sm bg-canvas border border-hairline shadow-sm rounded-2xl lg:grid-cols-5 dark:bg-gray-900 dark:border-gray-700">
                    @foreach ([
                        'Tanggal Resep Asal' => $resepAsal['tanggalResep'],
                        'Poli' => $resepAsal['poliDesc'],
                        'Dokter' => $resepAsal['drName'],
                        'Klaim Kunjungan Baru' => 'KRONIS',
                        'No SEP Kunjungan Baru' => $resepAsal['nomorSepUlangan'],
                    ] as $label => $isi)
                        <div class="min-w-0">
                            <dt class="text-muted dark:text-gray-400">{{ $label }}</dt>
                            <dd class="font-semibold break-words text-ink dark:text-gray-100">{{ $isi }}</dd>
                        </div>
                    @endforeach
                </dl>

                {{-- OBAT --}}
                <div class="overflow-x-auto bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                    <table class="min-w-full text-sm">
                        <thead class="bg-surface-card dark:bg-gray-800">
                            <tr class="text-sm font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                                <th class="px-4 py-3">Serahkan</th>
                                <th class="px-4 py-3">Obat</th>
                                <th class="px-4 py-3">Signa</th>
                                <th class="px-4 py-3 text-right">Jumlah</th>
                                <th class="px-4 py-3 text-right">Stok Apotek</th>
                                <th class="px-4 py-3 text-right">Harga Hari Ini</th>
                                <th class="px-4 py-3">Iter Resep</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-hairline dark:divide-gray-700">
                            @foreach ($obatIter as $obat)
                                <tr wire:key="pasien-iter-obat-{{ $obat['rjobatDtl'] }}">
                                    <td class="px-4 py-3">
                                        <x-toggle wire:model.live="pilihanObat.{{ $obat['rjobatDtl'] }}" :trueValue="true" :falseValue="false"
                                            :disabled="!$obat['bisaDisalin']"
                                            label="{{ !empty($pilihanObat[$obat['rjobatDtl']]) ? 'Ya' : 'Tidak' }}" />
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="font-semibold text-ink dark:text-gray-100">{{ $obat['productName'] }}</div>
                                        @if ($obat['alasanDitahan'])
                                            <div class="text-sm text-error">{{ $obat['alasanDitahan'] }}</div>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-body dark:text-gray-300">
                                        {{ $obat['caraPakai'] }}x{{ $obat['kapsul'] }} {{ $obat['takar'] }}
                                        @if ($obat['keterangan'])
                                            <div class="text-muted dark:text-gray-400">{{ $obat['keterangan'] }}</div>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="w-28 ml-auto">
                                            <x-text-input type="text" inputmode="decimal" wire:model.blur="jumlahObat.{{ $obat['rjobatDtl'] }}"
                                                class="w-full text-right tabular-nums"
                                                :disabled="!$obat['bisaDisalin'] || empty($pilihanObat[$obat['rjobatDtl']])"
                                                :error="$errors->has('jumlahObat.' . $obat['rjobatDtl'])" />
                                            <x-input-error :messages="$errors->get('jumlahObat.' . $obat['rjobatDtl'])" class="mt-1" />
                                        </div>
                                    </td>
                                    <td @class([
                                        'px-4 py-3 text-right tabular-nums',
                                        'font-semibold text-error' => $obat['stok'] < (float) ($jumlahObat[$obat['rjobatDtl']] ?? 0),
                                        'text-body dark:text-gray-300' => $obat['stok'] >= (float) ($jumlahObat[$obat['rjobatDtl']] ?? 0),
                                    ])>{{ number_format($obat['stok'], 0, ',', '.') }}</td>
                                    <td class="px-4 py-3 text-right tabular-nums text-body dark:text-gray-300">Rp {{ number_format($obat['harga'], 0, ',', '.') }}</td>
                                    <td class="px-4 py-3 whitespace-nowrap text-body dark:text-gray-300">iter {{ $obat['iterQty'] }}x</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <p class="text-sm text-muted dark:text-gray-400">
                    Periksa <strong>Jumlah</strong>: resep lama yang dibagi dua kunjungan (JKN 7 + Kronis 23) harus diubah menjadi jumlah
                    sebulan penuh.
                </p>
            </div>

            <div class="sticky bottom-0 flex flex-wrap items-center justify-between gap-3 px-6 py-4 border-t border-hairline bg-canvas dark:bg-gray-900 dark:border-gray-700">
                <p class="text-sm text-muted dark:text-gray-400">Sesudah dibuat, Administrasi kunjungan baru langsung terbuka.</p>
                <div class="flex items-center gap-3">
                    <x-secondary-button type="button" wire:click="closeModal">
                        <x-ikon nama="batal" />
                        Batal
                    </x-secondary-button>
                    <x-primary-button type="button" wire:click="buatKunjunganUlangan"
                        wire:loading.attr="disabled" wire:target="buatKunjunganUlangan" class="gap-2">
                        <span wire:loading.remove wire:target="buatKunjunganUlangan" class="inline-flex items-center gap-2">
                            <x-ikon nama="salin" />
                            Buat Kunjungan Ulangan
                        </span>
                        <span wire:loading wire:target="buatKunjunganUlangan" class="inline-flex items-center gap-2">
                            <x-loading class="w-4 h-4" />
                            Menyimpan...
                        </span>
                    </x-primary-button>
                </div>
            </div>
        </div>
        @endif
    </x-modal>
</div>
