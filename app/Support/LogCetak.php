<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;

/**
 * Jejak cetak: SATU baris RSTXN_LOG_CETAKS per PDF yang dibuat server (keputusan user
 * 30/11/2026 — mencegah & menelusuri kebocoran data). DDL: docs/ddl-log-cetak.sql.
 *
 * Alur (tanpa mengubah berkas cetak satu per satu):
 *   1. App\Support\PdfTercatat::loadView() memanggil mulaiCetak() sebelum view dirender.
 *   2. View composer layout PDF (AppServiceProvider) memanggil tandaiLayout() dengan
 *      judul & kode formulir RM dari prop layout.
 *   3. Sesudah render, PdfTercatat memanggil catat() dengan nama view + data cetak.
 *
 * Pencatatan TIDAK BOLEH menggagalkan cetak: semua galat ditelan (tabel belum dipasang,
 * DB sibuk) dan cukup ditulis ke log Laravel.
 */
class LogCetak
{
    /**
     * Nama kunci yang dikenali di data cetak: camelCase (JSON EMR) DAN snake_case (baris DB
     * mentah, mis. $header cetak Laboratorium = stdClass reg_no/reg_name).
     */
    private const KUNCI_NO_RM = ['regNo', 'reg_no'];

    private const KUNCI_NAMA_PASIEN = ['regName', 'reg_name'];

    /** Kunci nomor transaksi, urut prioritas => label yang disimpan di REF_KEY. */
    private const KUNCI_REFERENSI = ['riHdrNo' => 'riHdrNo', 'rihdr_no' => 'riHdrNo', 'rjNo' => 'rjNo', 'rj_no' => 'rjNo'];

    private static ?string $judulLayout = null;

    private static ?string $kodeFormulirLayout = null;

    public static function mulaiCetak(): void
    {
        self::$judulLayout = null;
        self::$kodeFormulirLayout = null;
    }

    /** Dipanggil composer layout PDF. Layout pertama yang terisi menang. */
    public static function tandaiLayout(?string $judul, ?string $kodeFormulir): void
    {
        if (self::$judulLayout === null && filled($judul)) {
            self::$judulLayout = $judul;
        }
        if (self::$kodeFormulirLayout === null && filled($kodeFormulir)) {
            self::$kodeFormulirLayout = $kodeFormulir;
        }
    }

    /**
     * @param string $namaView  view yang dicetak (argumen pertama Pdf::loadView)
     * @param array  $dataView  data yang dikirim ke view
     * @param string $html      hasil render — cadangan judul dari <title>
     */
    public static function catat(string $namaView, array $dataView, string $html): void
    {
        try {
            $pengguna = auth()->user();
            $pasien = self::cariIdentitasPasien($dataView);

            $judul = self::$judulLayout;
            if ($judul === null && preg_match('#<title>(.*?)</title>#is', $html, $cocok)) {
                $judul = html_entity_decode(trim(strip_tags($cocok[1])), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            if (blank($judul)) {
                // Layout tanpa judul (etiket): "…etiket.cetak-etiket-obat-print" → "Etiket Obat".
                $namaPendek = preg_replace(['/^cetak-/', '/-print$/'], '', last(explode('.', $namaView)));
                $judul = ucwords(str_replace('-', ' ', $namaPendek));
            }

            $nomorLog = (int) DB::selectOne('SELECT SEQ_LOG_CETAKS.NEXTVAL AS nomor FROM DUAL')->nomor;

            DB::table('rstxn_log_cetaks')->insert([
                'log_no' => $nomorLog,
                'log_date' => Carbon::now(config('app.timezone')),
                'user_id' => $pengguna?->id,
                'user_login' => self::potong($pengguna?->name, 100),
                'user_name' => self::potong($pengguna?->myuser_name, 100),
                'judul' => self::potong($judul, 200),
                'kode_formulir' => self::potong(self::$kodeFormulirLayout, 50),
                'view_cetak' => self::potong($namaView, 200),
                'sumber' => self::potong(self::sumberPermintaan(), 500),
                'reg_no' => self::potong($pasien['regNo'], 20),
                'reg_name' => self::potong($pasien['regName'], 100),
                'ref_key' => $pasien['refKey'],
                'ref_no' => self::potong($pasien['refNo'], 30),
                'ip_address' => self::potong(request()->ip(), 45),
            ]);
        } catch (\Throwable $galat) {
            Log::warning('LogCetak: gagal mencatat cetak ' . $namaView . ' — ' . $galat->getMessage());
        } finally {
            self::mulaiCetak();
        }
    }

    /**
     * Komponen Livewire + method + parameter yang memicu cetak, mis.
     * "pages::transaksi.rj.kasir-rj@cetakKwitansi([673465])". Di luar Livewire: "GET /url".
     */
    private static function sumberPermintaan(): string
    {
        $komponen = Livewire::current();
        if (!$komponen instanceof \Livewire\Component) {   // di luar Livewire: current() = false
            return request()->method() . ' /' . ltrim(request()->path(), '/');
        }

        $sumber = $komponen->getName();
        foreach ((array) request()->input('components', []) as $kiriman) {
            foreach ((array) ($kiriman['calls'] ?? []) as $panggilan) {
                $namaMethod = (string) ($panggilan['method'] ?? '');
                if ($namaMethod === '' || str_starts_with($namaMethod, '__')) {
                    continue;
                }
                $parameter = json_encode($panggilan['params'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                return $sumber . '@' . $namaMethod . '(' . $parameter . ')';
            }
        }

        return $sumber;
    }

    /**
     * Cari No RM / nama / nomor transaksi di data cetak: di puncak data, lalu di dalam
     * array/objek ASOSIATIF sampai 3 lapis (data, dataPasien.pasien, dataDaftarRi, ...).
     * Array berupa DAFTAR (baris laporan) sengaja tidak ditelusuri — baris pertama
     * laporan bukan "pasien yang dicetak".
     *
     * @return array{regNo: ?string, regName: ?string, refKey: ?string, refNo: ?string}
     */
    private static function cariIdentitasPasien(array $dataView): array
    {
        $hasil = ['regNo' => null, 'regName' => null, 'refKey' => null, 'refNo' => null];
        $antrean = [[$dataView, 0]];

        while ($antrean !== []) {
            [$simpul, $kedalaman] = array_shift($antrean);
            if ($simpul instanceof \Illuminate\Contracts\Support\Arrayable) {
                $simpul = $simpul->toArray();   // model Eloquent / koleksi
            } elseif (is_object($simpul)) {
                $simpul = get_object_vars($simpul);
            }
            if (!is_array($simpul) || array_is_list($simpul)) {
                continue;
            }

            $hasil['regNo'] ??= self::nilaiPertama($simpul, self::KUNCI_NO_RM);
            $hasil['regName'] ??= self::nilaiPertama($simpul, self::KUNCI_NAMA_PASIEN);
            if ($hasil['refKey'] === null) {
                foreach (self::KUNCI_REFERENSI as $kunci => $label) {
                    $nomor = self::nilaiPertama($simpul, [$kunci]);
                    if ($nomor !== null) {
                        $hasil['refKey'] = $label;
                        $hasil['refNo'] = $nomor;
                        break;
                    }
                }
            }

            if ($kedalaman >= 3) {
                continue;
            }
            foreach ($simpul as $nilai) {
                if (is_array($nilai) || $nilai instanceof \stdClass || $nilai instanceof \Illuminate\Database\Eloquent\Model) {
                    $antrean[] = [$nilai, $kedalaman + 1];
                }
            }
        }

        return $hasil;
    }

    /** Nilai skalar terisi pertama dari daftar kunci, atau null. */
    private static function nilaiPertama(array $simpul, array $daftarKunci): ?string
    {
        foreach ($daftarKunci as $kunci) {
            if (isset($simpul[$kunci]) && is_scalar($simpul[$kunci]) && filled($simpul[$kunci])) {
                return (string) $simpul[$kunci];
            }
        }

        return null;
    }

    /** Potong ke panjang kolom; em/en dash diganti '-' (charset DB Latin-1). */
    private static function potong(mixed $nilai, int $panjang): ?string
    {
        if ($nilai === null || $nilai === '') {
            return null;
        }
        $teks = str_replace(['—', '–'], '-', (string) $nilai);

        return mb_substr($teks, 0, $panjang);
    }
}
