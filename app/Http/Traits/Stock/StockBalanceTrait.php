<?php

namespace App\Http\Traits\Stock;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Trait pengecekan saldo stok untuk lokasi yang punya ledger view di sirus.
 *
 * Pola sirus = LEDGER (bukan state snapshot di kolom STOCK_*):
 *   saldo akhir(tahun) = saldo awal + Σ qty_d - Σ qty_k
 *
 * Cara nambah lokasi / kategori baru:
 *   1. Tambah konstanta nama kategori (kalau kategori baru) — biar tidak ada magic string.
 *   2. Tambah entry di {@see self::LEDGER_CONFIG} dengan key sl_code → ['view', 'saldoTable', 'saldoCol', 'label', 'strict'].
 *   3. Selesai — semua method publik otomatis support lokasi baru tanpa modifikasi.
 *
 * Flag 'strict' per lokasi menentukan kebijakan saat stok kurang dari qty:
 *   strict=true  → insert DIBLOKIR  (mis. Gudang — sumber resmi, tidak boleh minus).
 *   strict=false → insert DIIZINKAN (mis. Apotek RJ/UGD — boleh warn saja,
 *                                    karena posting otoritatif terjadi di telaah resep apotek).
 *
 * Pemakaian:
 *   use App\Http\Traits\Stock\StockBalanceTrait;
 *
 *   // Default medis:
 *   $saldo  = $this->saldoStok('04', 'PROD123');
 *   $sum    = $this->ringkasanStok('02', 'PROD123');           // ['awal','masuk','keluar','akhir']
 *   [$cukup, $avail] = $this->cekStokCukup('02', 'PROD123', 50);
 *
 *   // One-shot policy check (cek saldo + terapkan flag strict):
 *   $r = $this->terapkanKebijakanStok('02', 'PROD123', 50);
 *   // $r = ['boleh' => bool, 'cukup' => bool, 'strict' => bool, 'tersedia' => float]
 *
 *   // Non-medis (pakai konstanta supaya aman dari typo):
 *   $saldo  = $this->saldoStok('04', 'PROD123', null, self::KATEGORI_NONMEDIS);
 *
 *   // Discovery:
 *   $this->daftarLokasi(self::KATEGORI_MEDIS);                 // ['04', '02']
 *   $this->namaLokasi('04');                                   // 'Gudang Medis'
 *   $this->lokasiTerlacak('20');                               // false
 *   $this->stokDiblokirSaatKurang('04');                       // true (gudang strict)
 */
trait StockBalanceTrait
{
    /* ═══════════════════════════════════════════════════════════════
     | Konstanta kategori — pakai ini di caller supaya tidak typo.
     ═══════════════════════════════════════════════════════════════ */
    public const KATEGORI_MEDIS = 'medis';
    public const KATEGORI_NONMEDIS = 'nonmedis';
    public const DEFAULT_KATEGORI = self::KATEGORI_MEDIS;

    /* ═══════════════════════════════════════════════════════════════
     | Single source of truth — mapping ledger per (kategori, sl_code).
     | Tambah lokasi baru → cukup tambah baris di array ini.
     ═══════════════════════════════════════════════════════════════ */
    private const LEDGER_CONFIG = [
        self::KATEGORI_MEDIS => [
            '04' => [
                'view' => 'tkview_iostockwhs',
                'saldoTable' => 'tktxn_saldoawalstocks',
                'saldoCol' => 'sa_stockwh',
                'label' => 'Gudang Medis',
                'strict' => false,  // sumber resmi — stok kurang = block insert
            ],
            '02' => [
                'view' => 'tkview_iostockapts',
                'saldoTable' => 'tktxn_saldoawalstocks',
                'saldoCol' => 'sa_stockapt',
                'label' => 'Apotek',
                'strict' => false, // posting otoritatif di telaah resep — warn saja
            ],
        ],
        self::KATEGORI_NONMEDIS => [
            '04' => [
                'view' => 'tkview_iostockwhsnon',
                'saldoTable' => 'tktxn_saldoawalstocksnon',
                'saldoCol' => 'sa_stockwh',
                'label' => 'Gudang Non-Medis',
                'strict' => false,
            ],
        ],
    ];

    /* ═══════════════════════════════════════════════════════════════
     | Public API — discovery
     ═══════════════════════════════════════════════════════════════ */

    /**
     * Daftar sl_code yang punya ledger view untuk kategori tertentu.
     * Berguna untuk filter LOV / dropdown.
     *
     * @return string[]  Contoh: ['04', '02']
     */
    public function daftarLokasi(string $kategori = self::DEFAULT_KATEGORI): array
    {
        return array_keys(self::LEDGER_CONFIG[$kategori] ?? []);
    }

    /** Apakah sl_code punya ledger view di kategori tersebut. */
    public function lokasiTerlacak(string $slCode, string $kategori = self::DEFAULT_KATEGORI): bool
    {
        return isset(self::LEDGER_CONFIG[$kategori][$slCode]);
    }

    /**
     * Barang yang stoknya di lokasi TUJUAN akan minus bila transfer $trfNo dibatalkan (saldo kini − qty transfer < 0).
     * Dipanggil SEBELUM status diubah ke Batal. Lokasi tak terlacak → tidak dicek.
     *
     * @return list<string>  "NAMA BARANG (sisa −3)"
     */
    public function stokTujuanMinusSetelahBatal(string $tabelDtl, string $tabelProduk, int $trfNo, string $slCodeTo, string $kategori = self::DEFAULT_KATEGORI): array
    {
        if (!$this->lokasiTerlacak($slCodeTo, $kategori)) {
            return [];
        }

        $baris = DB::table($tabelDtl . ' as d')
            ->leftJoin($tabelProduk . ' as p', 'p.product_id', '=', 'd.product_id')
            ->where('d.trf_no', $trfNo)
            ->groupBy('d.product_id', 'p.product_name')
            ->selectRaw('d.product_id, p.product_name, SUM(d.qty) AS qty')
            ->get();

        $minus = [];
        foreach ($baris as $b) {
            $sisa = $this->saldoStok($slCodeTo, (string) $b->product_id, null, $kategori) - (float) $b->qty;
            if ($sisa < 0) {
                $minus[] = ($b->product_name ?: $b->product_id) . ' (sisa ' . rtrim(rtrim(number_format($sisa, 2, ',', '.'), '0'), ',') . ')';
            }
        }

        return $minus;
    }

    /** Label deskriptif lokasi (mis. 'Gudang Medis'), atau null kalau belum terdaftar. */
    public function namaLokasi(string $slCode, string $kategori = self::DEFAULT_KATEGORI): ?string
    {
        return self::LEDGER_CONFIG[$kategori][$slCode]['label'] ?? null;
    }

    /**
     * Apakah lokasi pakai mode strict — stok kurang dari qty harus memblokir insert/posting.
     * Lokasi tidak terdaftar → dianggap strict (fail-safe: jangan izinkan minus di lokasi misterius).
     */
    public function stokDiblokirSaatKurang(string $slCode, string $kategori = self::DEFAULT_KATEGORI): bool
    {
        return (bool) (self::LEDGER_CONFIG[$kategori][$slCode]['strict'] ?? true);
    }

    /* ═══════════════════════════════════════════════════════════════
     | Public API — saldo & mutasi
     ═══════════════════════════════════════════════════════════════ */

    /** Saldo akhir produk di lokasi pada tahun tertentu (default: tahun berjalan). */
    public function saldoStok(
        string $slCode,
        string $productId,
        ?int $year = null,
        string $kategori = self::DEFAULT_KATEGORI,
    ): float {
        return $this->ringkasanStok($slCode, $productId, $year, $kategori)['akhir'];
    }

    /**
     * Ringkasan saldo tahun berjalan / tahun X.
     *
     * @return array{awal: float, masuk: float, keluar: float, akhir: float}
     */
    public function ringkasanStok(
        string $slCode,
        string $productId,
        ?int $year = null,
        string $kategori = self::DEFAULT_KATEGORI,
    ): array {
        $ledger = $this->ambilKonfigLedger($slCode, $kategori);
        if (!$ledger) {
            return $this->ringkasanKosong();
        }

        $year = $this->tahunDefault($year);

        $awal = (float) (DB::table($ledger['saldoTable'])
            ->where('product_id', $productId)
            ->where('sa_year', $year)
            ->value($ledger['saldoCol']) ?? 0);

        $mut = DB::table($ledger['view'])
            ->where('product_id', $productId)
            ->whereRaw("TO_CHAR(txn_date,'YYYY') = ?", [$year])
            ->selectRaw('NVL(SUM(qty_d),0) as masuk, NVL(SUM(qty_k),0) as keluar')
            ->first();

        $masuk = (float) ($mut->masuk ?? 0);
        $keluar = (float) ($mut->keluar ?? 0);

        return [
            'awal' => $awal,
            'masuk' => $masuk,
            'keluar' => $keluar,
            'akhir' => $awal + $masuk - $keluar,
        ];
    }

    /**
     * Daftar mutasi (untuk kartu stock). Urut ASC (oldest first).
     *
     * Setiap row punya: txn_date_display, txn_date, txn_no, txn_status, qty_d, qty_k.
     */
    public function mutasiStok(
        string $slCode,
        string $productId,
        ?int $year = null,
        string $kategori = self::DEFAULT_KATEGORI,
    ): Collection {
        $ledger = $this->ambilKonfigLedger($slCode, $kategori);
        if (!$ledger) {
            return collect();
        }

        $year = $this->tahunDefault($year);

        return DB::table($ledger['view'])
            ->select([
                DB::raw("TO_CHAR(txn_date,'dd/mm/yyyy hh24:mi:ss') as txn_date_display"),
                'txn_date',
                'txn_no',
                'txn_status',
                DB::raw('NVL(qty_d,0) as qty_d'),
                DB::raw('NVL(qty_k,0) as qty_k'),
            ])
            ->where('product_id', $productId)
            ->whereRaw("TO_CHAR(txn_date,'YYYY') = ?", [$year])
            ->orderBy('txn_date')
            ->orderBy('txn_no')
            ->get();
    }

    /**
     * Cek apakah saldo cukup untuk qty yang dibutuhkan.
     * Lokasi tanpa ledger view → cukup=false, tersedia=0.
     *
     * @return array{0: bool, 1: float}  [cukup, tersedia]
     */
    public function cekStokCukup(
        string $slCode,
        string $productId,
        float $qty,
        ?int $year = null,
        string $kategori = self::DEFAULT_KATEGORI,
    ): array {
        if (!$this->lokasiTerlacak($slCode, $kategori)) {
            return [false, 0.0];
        }
        $tersedia = $this->saldoStok($slCode, $productId, $year, $kategori);
        return [$tersedia >= $qty, $tersedia];
    }

    /**
     * Terapkan kebijakan stok berdasarkan flag 'strict' di LEDGER_CONFIG.
     * Dipakai oleh caller agar tidak perlu mengulang logika boleh/tidaknya insert
     * di tiap modul (RJ/UGD/RI/Apotek).
     *
     * Hasil:
     *   - 'boleh'    = true → insert/proses diizinkan (cukup, ATAU strict=false).
     *   - 'boleh'    = false → insert/proses harus diblokir (kurang & strict=true).
     *   - 'cukup'    = tersedia >= qty.
     *   - 'strict'   = mode lokasi (true=block-on-shortage).
     *   - 'tersedia' = saldo akhir produk di lokasi.
     *
     * Caller cukup:
     *   $r = $this->terapkanKebijakanStok($sl, $pid, $qty);
     *   if (!$r['boleh']) { $this->dispatch('toast', type:'error', ...); return; }
     *   if (!$r['cukup']) { $this->dispatch('toast', type:'warning', ...); }   // warn-mode
     *
     * @return array{boleh: bool, cukup: bool, strict: bool, tersedia: float}
     */
    public function terapkanKebijakanStok(
        string $slCode,
        string $productId,
        float $qty,
        ?int $year = null,
        string $kategori = self::DEFAULT_KATEGORI,
    ): array {
        [$cukup, $tersedia] = $this->cekStokCukup($slCode, $productId, $qty, $year, $kategori);
        $strict = $this->stokDiblokirSaatKurang($slCode, $kategori);

        return [
            'boleh' => $cukup || !$strict,
            'cukup' => $cukup,
            'strict' => $strict,
            'tersedia' => $tersedia,
        ];
    }

    /* ═══════════════════════════════════════════════════════════════
     | Public API — stok habis (0 / minus) sejak kapan
     ═══════════════════════════════════════════════════════════════ */

    /**
     * Barang yang saldonya SEKARANG ≤ 0 di lokasi, beserta sejak kapan habis — dihitung dari ledger,
     * tanpa tabel pencatatan (mutasi juga ditulis Oracle Forms 6i & bisa berubah mundur karena batal).
     *
     *   habisSejak     = tanggal mutasi TERAKHIR yang membuat saldo berjalan turun dari > 0 ke ≤ 0.
     *                    Opname tidak mereset hitungan; kalau opname itu sendiri yang membuat saldo 0,
     *                    tanggal opname itulah awal habis.
     *   sejakAwalTahun = true bila saldo sudah ≤ 0 sejak saldo awal & tak pernah > 0 tahun ini →
     *                    habisSejak = 1 Januari tahun berjalan. Ledger tahun lalu SENGAJA tidak ditelusuri (berat).
     *   opnameTerakhir = mutasi SO (SOD/SOK) terakhir yang terjadi sejak habis, null = belum opname.
     *
     * Hanya ledger tahun berjalan yang dibaca. Barang ber-saldo 0 yang tidak bergerak tahun ini dianggap
     * tak beredar → tidak ikut (yang minus tetap ikut).
     * Hasil daftar penuh disimpan di cache 5 menit (scan ledger apotek ~3 dtk); lupakanStokHabis() menghapusnya.
     * $productId diisi → hanya barang itu, tanpa cache (dipakai panel detail).
     *
     * @return Collection<string, array{product_id: string, saldo: float, habisSejak: string, sejakAwalTahun: bool, opnameTerakhir: ?string}>
     */
    public function daftarStokHabis(string $slCode, string $kategori = self::DEFAULT_KATEGORI, ?string $productId = null): Collection
    {
        $ledger = $this->ambilKonfigLedger($slCode, $kategori);
        if (!$ledger) {
            return collect();
        }

        if ($productId !== null) {
            return $this->hitungStokHabis($ledger, $productId);
        }

        $stokHabisList = Cache::remember(
            $this->kunciCacheStokHabis($slCode, $kategori),
            now()->addMinutes(5),
            fn () => $this->hitungStokHabis($ledger, null)->all(),
        );

        return collect($stokHabisList);
    }

    /** Hapus cache daftarStokHabis() — panggil sesudah opname / saat pengguna minta muat ulang. */
    public function lupakanStokHabis(string $slCode, string $kategori = self::DEFAULT_KATEGORI): void
    {
        Cache::forget($this->kunciCacheStokHabis($slCode, $kategori));
    }

    /** Lama habis dalam hari kalender (hari ini − tanggal habis), minimal 0. */
    public static function lamaHabisHari(?string $habisSejak): ?int
    {
        if (!$habisSejak) {
            return null;
        }
        $selisihDetik = Carbon::today()->getTimestamp() - Carbon::parse($habisSejak)->startOfDay()->getTimestamp();

        return max(0, intdiv($selisihDetik, 86400));
    }

    /* ═══════════════════════════════════════════════════════════════
     | Internal helpers — extracted biar single-purpose & gampang dites.
     ═══════════════════════════════════════════════════════════════ */

    private function kunciCacheStokHabis(string $slCode, string $kategori): string
    {
        return "stok-habis:{$kategori}:{$slCode}:" . Carbon::today()->format('Ymd');
    }

    /**
     * Inti daftarStokHabis(). Dua tahap, hanya tahun berjalan:
     *   1. Saldo akhir tahun ini per barang (saldo awal + mutasi) → ambil yang ≤ 0 & masih beredar.
     *   2. Saldo berjalan tahun ini (SUM() OVER) hanya utk barang itu → titik habis terakhir + opname.
     *      Tak ada titik habis = ≤ 0 sejak saldo awal → habis sejak 1 Januari.
     */
    private function hitungStokHabis(array $ledger, ?string $productId): Collection
    {
        $tahunIni = (int) Carbon::now()->year;

        $saldoList = $this->saldoAkhirMaksimalNol($ledger, $tahunIni, $productId);
        if ($saldoList->isEmpty()) {
            return collect();
        }

        $productIds = $saldoList->pluck('product_id')->map(fn ($id) => (string) $id)->all();
        $titikList = $this->titikHabisDanOpname($ledger, $tahunIni, $productIds);

        return $saldoList->mapWithKeys(function ($row) use ($titikList, $tahunIni) {
            $id = (string) $row->product_id;
            $titik = $titikList[$id] ?? ['habisSejak' => null, 'opname' => []];
            $habisSejak = $titik['habisSejak'] ?? "{$tahunIni}-01-01 00:00:00";
            $opnameSejakHabis = array_filter($titik['opname'], fn ($tanggal) => $tanggal >= $habisSejak);

            return [$id => [
                'product_id' => $id,
                'saldo' => (float) $row->saldo,
                'habisSejak' => $habisSejak,
                'sejakAwalTahun' => $titik['habisSejak'] === null,
                'opnameTerakhir' => $opnameSejakHabis ? max($opnameSejakHabis) : null,
            ]];
        });
    }

    /**
     * Tahap 1: product_id + saldo akhir tahun ini yang ≤ 0, hanya barang aktif yang bergerak
     * tahun ini atau saldonya minus. Satu scan ledger tahun berjalan.
     */
    private function saldoAkhirMaksimalNol(array $ledger, int $tahunIni, ?string $productId): Collection
    {
        $awalTahunIni = "{$tahunIni}-01-01";
        $awalTahunDepan = ($tahunIni + 1) . '-01-01';
        $tabelProduk = $this->tabelProduk($ledger);

        $saringBarang = $productId !== null ? 'AND product_id = ?' : '';
        $bindingBarang = $productId !== null ? [$productId] : [];

        $sql = "
            SELECT x.product_id, SUM(x.qty) AS saldo
            FROM (
                SELECT product_id, NVL({$ledger['saldoCol']}, 0) AS qty, 0 AS bergerak
                FROM {$ledger['saldoTable']}
                WHERE sa_year = ? {$saringBarang}
                UNION ALL
                SELECT product_id, NVL(qty_d, 0) - NVL(qty_k, 0), 1
                FROM {$ledger['view']}
                WHERE txn_date >= TO_DATE(?, 'YYYY-MM-DD') AND txn_date < TO_DATE(?, 'YYYY-MM-DD') {$saringBarang}
            ) x
            JOIN {$tabelProduk} p ON p.product_id = x.product_id AND p.active_status = '1'
            GROUP BY x.product_id
            HAVING SUM(x.qty) <= 0 AND (SUM(x.bergerak) > 0 OR SUM(x.qty) < 0)
        ";

        return collect(DB::select($sql, [
            (string) $tahunIni, ...$bindingBarang,
            $awalTahunIni, $awalTahunDepan, ...$bindingBarang,
        ]));
    }

    /**
     * Tahap 2: saldo berjalan satu tahun utk barang terpilih (urutan sama dgn kartu stock).
     * Hanya baris penting yang ditarik: titik habis (saldo sebelum > 0, sesudah ≤ 0) & mutasi SO.
     *
     * @return array<string, array{habisSejak: ?string, opname: list<string>}>
     */
    private function titikHabisDanOpname(array $ledger, int $tahun, array $productIds): array
    {
        $hasilList = [];

        foreach (array_chunk($productIds, 500) as $potongan) {
            $tandaTanya = implode(',', array_fill(0, count($potongan), '?'));
            $sql = "
                SELECT product_id, TO_CHAR(txn_date, 'YYYY-MM-DD HH24:MI:SS') AS tanggal, txn_status,
                       saldo_sesudah - qty AS saldo_sebelum, saldo_sesudah
                FROM (
                    SELECT v.product_id, v.txn_date, v.txn_status, NVL(v.qty_d, 0) - NVL(v.qty_k, 0) AS qty,
                           NVL(sa.saldo_awal, 0) + SUM(NVL(v.qty_d, 0) - NVL(v.qty_k, 0)) OVER (
                               PARTITION BY v.product_id ORDER BY v.txn_date, v.txn_no, v.txn_status
                               ROWS UNBOUNDED PRECEDING) AS saldo_sesudah
                    FROM {$ledger['view']} v
                    LEFT JOIN (
                        SELECT product_id, SUM(NVL({$ledger['saldoCol']}, 0)) AS saldo_awal
                        FROM {$ledger['saldoTable']}
                        WHERE sa_year = ? AND product_id IN ({$tandaTanya})
                        GROUP BY product_id
                    ) sa ON sa.product_id = v.product_id
                    WHERE v.product_id IN ({$tandaTanya})
                      AND v.txn_date >= TO_DATE(?, 'YYYY-MM-DD') AND v.txn_date < TO_DATE(?, 'YYYY-MM-DD')
                )
                WHERE (saldo_sesudah - qty > 0 AND saldo_sesudah <= 0)
                   OR txn_status IN ('SOD', 'SOK')
            ";

            $rows = DB::select($sql, [
                (string) $tahun, ...$potongan,
                ...$potongan,
                "{$tahun}-01-01", ($tahun + 1) . '-01-01',
            ]);

            foreach ($rows as $row) {
                $id = (string) $row->product_id;
                $hasilList[$id] ??= ['habisSejak' => null, 'opname' => []];

                if ((float) $row->saldo_sebelum > 0 && (float) $row->saldo_sesudah <= 0
                    && ($hasilList[$id]['habisSejak'] === null || $row->tanggal >= $hasilList[$id]['habisSejak'])) {
                    $hasilList[$id]['habisSejak'] = $row->tanggal;
                }
                if (in_array($row->txn_status, ['SOD', 'SOK'], true)) {
                    $hasilList[$id]['opname'][] = $row->tanggal;
                }
            }
        }

        return $hasilList;
    }

    /** Master barang per kategori ledger (medis / non-medis). */
    private function tabelProduk(array $ledger): string
    {
        return $ledger['saldoTable'] === 'tktxn_saldoawalstocksnon' ? 'immst_productsnon' : 'immst_products';
    }

    /** Ambil konfigurasi ledger untuk (sl_code, kategori), atau null bila tidak ada. */
    private function ambilKonfigLedger(string $slCode, string $kategori): ?array
    {
        return self::LEDGER_CONFIG[$kategori][$slCode] ?? null;
    }

    /** Normalisasi tahun (null → tahun berjalan), return sebagai string 4-digit. */
    private function tahunDefault(?int $year): string
    {
        return (string) ($year ?? Carbon::now()->year);
    }

    /** Default ringkasan saat lokasi tidak ter-track. */
    private function ringkasanKosong(): array
    {
        return ['awal' => 0.0, 'masuk' => 0.0, 'keluar' => 0.0, 'akhir' => 0.0];
    }
}
