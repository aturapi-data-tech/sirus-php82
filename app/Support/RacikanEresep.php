<?php

namespace App\Support;

use App\Support\Options\RacikanOptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * "Ambil dari Racikan" — komponen racikan e-resep dipindahkan apoteker ke daftar obat
 * (Administrasi Obat RJ/UGD, Administrasi Resep RI) supaya ikut tagihan & stok.
 *
 * Racikan e-resep tidak ikut tagihan/stok: RJ/UGD menyimpannya di rstxn_rjobatracikans /
 * rstxn_ugdobatracikans, RI hanya di JSON resep. Kelas ini menyiapkan daftar bahannya
 * (kode obat, harga, qty usulan); penulisan baris obat tetap di komponen tiap jalur.
 *
 * Penanda "sudah diambil" (DDL database/sql/2026_12_14_racikan_ambil_ke_administrasi_obat.sql):
 *   RJ  → rstxn_rjobatracikans.admin_rjobat_dtl  = rstxn_rjobats.rjobat_dtl
 *   UGD → rstxn_ugdobatracikans.admin_rjobat_dtl = rstxn_ugdobats.rjobat_dtl
 *   RI  → rstxn_riobatracikan_ambils (racikan_dtl = riObatDtl JSON, sls_no, sls_dtl)
 * Selama DDL belum dijalankan, strukturSiap() = false dan panelnya disembunyikan.
 */
class RacikanEresep
{
    /**
     * Apakah tabel / kolom penanda sudah ada di environment ini. Hanya hasil "ada" yang
     * di-cache selamanya, jadi begitu DDL dijalankan panel langsung muncul.
     */
    public static function strukturSiap(string $tabel, ?string $kolom = null): bool
    {
        $kunci = 'racikan-eresep:struktur:' . strtolower($tabel) . ($kolom ? '.' . strtolower($kolom) : '');
        if (Cache::get($kunci)) {
            return true;
        }

        $ada = $kolom
            ? DB::table('user_tab_columns')->where('table_name', strtoupper($tabel))->where('column_name', strtoupper($kolom))->exists()
            : DB::table('user_tables')->where('table_name', strtoupper($tabel))->exists();

        if ($ada) {
            Cache::forever($kunci, true);
        }

        return $ada;
    }

    /**
     * Lengkapi bahan racikan untuk panel "Racikan dari e-Resep".
     *
     * Masukan per bahan (urut seperti di resep):
     *   kunci (int|string id bahan), noRacikan, productId (?), productName, dosis, qty (jumlah
     *   racikan, biasanya hanya di salah satu bahan), catatan (satuan racikan: "kapsul"/"puyer"),
     *   catatanKhusus (signa racikan yang ditulis dokter), signaX, signaHari, sudahDiambil (bool)
     *
     * Keluaran menambah: productId (terverifikasi di master, null = tak dikenali), productName
     * (nama master), price, takar, jumlahRacikan, satuanRacikan, signaRacikan, qtyUsulan.
     */
    public static function susun(array $bahanList): array
    {
        if (empty($bahanList)) {
            return [];
        }

        // Racikan lama: kode obat tak tersimpan → nama persis yang cocok TEPAT SATU obat di master.
        $namaTanpaKode = collect($bahanList)
            ->filter(fn($bahan) => empty($bahan['productId']) && trim((string) ($bahan['productName'] ?? '')) !== '')
            ->map(fn($bahan) => mb_strtoupper(trim((string) $bahan['productName'])))
            ->unique()
            ->values()
            ->all();

        $kodeDariNama = [];
        if (!empty($namaTanpaKode)) {
            DB::table('immst_products')
                ->select('product_id', DB::raw('upper(product_name) as nama_upper'))
                ->whereIn(DB::raw('upper(product_name)'), $namaTanpaKode)
                ->get()
                ->groupBy('nama_upper')
                ->each(function ($kandidat, $nama) use (&$kodeDariNama) {
                    if ($kandidat->count() === 1) {
                        $kodeDariNama[$nama] = (string) $kandidat->first()->product_id;
                    }
                });
        }

        foreach ($bahanList as &$bahan) {
            $bahan['productId'] = !empty($bahan['productId'])
                ? (string) $bahan['productId']
                : $kodeDariNama[mb_strtoupper(trim((string) ($bahan['productName'] ?? '')))] ?? null;
        }
        unset($bahan);

        $master = DB::table('immst_products')
            ->select('product_id', 'product_name', 'sales_price', 'takar')
            ->whereIn('product_id', collect($bahanList)->pluck('productId')->filter()->unique()->values()->all() ?: ['-'])
            ->get()
            ->keyBy('product_id');

        // Jumlah racikan (kapsul/bungkus) & satuannya tercatat di salah satu bahan tiap noRacikan.
        $grupList = collect($bahanList)->groupBy(fn($bahan) => (string) ($bahan['noRacikan'] ?? '-'));

        return collect($bahanList)
            ->map(function ($bahan) use ($master, $grupList) {
                $grup = $grupList[(string) ($bahan['noRacikan'] ?? '-')];
                $jumlahRacikan = (int) $grup->max(fn($anggota) => (int) preg_replace('/\D/', '', (string) ($anggota['qty'] ?? ''))) ?: null;
                // Satuan racikan ("kapsul", "puyer") — hanya teks huruf pendek; catatan berisi angka/kalimat diabaikan.
                $satuanRacikan = (string) ($grup
                    ->map(fn($anggota) => trim((string) ($anggota['catatan'] ?? '')))
                    ->first(fn($catatan) => preg_match('/^[\p{L} ]{2,20}$/u', $catatan) === 1) ?? '');
                $produk = $bahan['productId'] ? $master[$bahan['productId']] ?? null : null;
                $namaObat = $produk->product_name ?? (string) ($bahan['productName'] ?? '');

                return [
                    'kunci' => $bahan['kunci'],
                    'noRacikan' => (string) ($bahan['noRacikan'] ?? '') ?: '-',
                    'productId' => $produk ? (string) $produk->product_id : null,
                    'productName' => $namaObat,
                    'dosis' => (string) ($bahan['dosis'] ?? ''),
                    'jumlahRacikan' => $jumlahRacikan,
                    'satuanRacikan' => $satuanRacikan,
                    'signaRacikan' => RacikanOptions::nilaiRacikan($grup->all(), (string) ($bahan['noRacikan'] ?? ''))['catatanKhusus'],
                    'signaX' => trim((string) ($bahan['signaX'] ?? '')),
                    'signaHari' => trim((string) ($bahan['signaHari'] ?? '')),
                    'price' => (int) ($produk->sales_price ?? 0),
                    'takar' => $produk->takar ?? 'Tablet',
                    'qtyUsulan' => $produk ? self::hitungQtyUsulan((string) ($bahan['dosis'] ?? ''), $namaObat, $jumlahRacikan) : null,
                    'sudahDiambil' => (bool) ($bahan['sudahDiambil'] ?? false),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Qty tablet usulan = dosis per racikan × jumlah racikan, dibulatkan ke atas.
     * Hanya bila dosis terbaca pasti; selain itu null (apoteker isi sendiri):
     *   "1/3 tab", "1/2", "0.5 tab"  → pecahan tablet
     *   "3 tablet dibagi rata"       → total, tidak dikali jumlah racikan
     *   "5", "5 mg", "0,5"           → mg, dibagi kekuatan tablet dari nama obat ("CLOBAZAM TAB 10MG")
     */
    public static function hitungQtyUsulan(string $dosis, string $namaObat, ?int $jumlahRacikan): ?int
    {
        if (!$jumlahRacikan || $jumlahRacikan <= 0) {
            return null;
        }

        // "3 tablet dibagi rata" = total untuk seluruh racikan, tidak dikali jumlahnya.
        $hasilUrai = RacikanOptions::uraiDosis($dosis);
        $pengali = $hasilUrai['dibagiRata'] ? 1 : $jumlahRacikan;

        $teks = str_replace(',', '.', mb_strtolower(trim($hasilUrai['nilai'] . ' ' . $hasilUrai['satuan'])));
        $tabletPerRacikan = null;

        if (preg_match('/^(\d+)\s*\/\s*(\d+)\s*(tab|tablet|tabl|kapsul)?$/', $teks, $cocok) && (int) $cocok[2] > 0) {
            $tabletPerRacikan = (int) $cocok[1] / (int) $cocok[2];
        } elseif (preg_match('/^(\d+(?:\.\d+)?)\s*(tab|tablet|tabl|kapsul)$/', $teks, $cocok)) {
            $tabletPerRacikan = (float) $cocok[1];
        } elseif (preg_match('/^(\d+(?:\.\d+)?)\s*(mg)?$/', $teks, $cocok)) {
            // Kekuatan tablet: angka pertama yang diikuti "MG" di nama obat.
            if (!preg_match('/(\d+(?:[.,]\d+)?)\s*MG\b/i', $namaObat, $kekuatan)) {
                return null;
            }
            $mgPerTablet = (float) str_replace(',', '.', $kekuatan[1]);
            if ($mgPerTablet <= 0) {
                return null;
            }
            $tabletPerRacikan = (float) $cocok[1] / $mgPerTablet;
        }

        if (!$tabletPerRacikan || $tabletPerRacikan <= 0) {
            return null;
        }

        $qty = (int) ceil($tabletPerRacikan * $pengali - 1e-9);

        return $qty > 0 && $qty <= 999 ? $qty : null;
    }

    /** Takaran baris obat hasil ambil: satuan racikan ("kapsul", "puyer") bila ada, selain itu takar master. */
    public static function takaran(array $bahan): string
    {
        $satuan = (string) ($bahan['satuanRacikan'] ?? '');

        return $satuan !== '' ? $satuan : (string) ($bahan['takar'] ?? 'Tablet');
    }

    /** Qty dari isian apoteker: bilangan bulat 1–999, selain itu null. */
    public static function qtyValid(mixed $qty): ?int
    {
        $teks = trim((string) $qty);

        return ctype_digit($teks) && (int) $teks >= 1 && (int) $teks <= 999 ? (int) $teks : null;
    }
}
