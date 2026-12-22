<?php

namespace App\Support\Pacs;

use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Pemeriksaan beralat DICOM yang dikerjakan dan dibaca dokter poli sendiri (RSTXN_ALAT_PERIKSAS), mis. USG kandungan.
 * Gambarnya lewat Orthanc seperti radiologi, dicocokkan lewat RADNUM_NO = Accession Number.
 * Awalan P- (radiologi R-) menjamin nomornya tidak pernah sama dengan order radiologi. DDL: docs/ddl-pemeriksaan-alat.sql.
 */
class PemeriksaanAlat
{
    private const POLA_NOMOR = '/^P-\d{6}-\d{5}$/D';

    /**
     * Pemeriksaan yang dikenal. kolom: kunci => [label, satuan, tipe (angka|bulat|tanggal|pilihan), batas bawah/daftar pilihan, batas atas].
     */
    public const JENIS = [
        'usg-kandungan' => [
            'nama' => 'USG Kandungan',
            'modalitas' => 'US',
            'aet' => 'services.orthanc.aet_usg_poli',
            'kolom' => [
                'usiaMinggu' => ['Usia hamil', 'minggu', 'bulat', 0, 45],
                'usiaHari' => ['Lebih', 'hari', 'bulat', 0, 6],
                'hpl' => ['Perkiraan lahir (HPL)', '', 'tanggal'],
                'letakJanin' => ['Letak kehamilan', '', 'pilihan', ['Dalam rahim', 'Di luar rahim (ektopik)']],
                'djj' => ['Detak jantung janin', 'x/menit', 'bulat', 0, 300],
                'beratJanin' => ['Taksiran berat janin', 'gram', 'bulat', 0, 8000],
                'gs' => ['Kantong kehamilan (GS)', 'mm', 'angka', 0, 200],
                'crl' => ['Panjang janin (CRL)', 'mm', 'angka', 0, 200],
                'bpd' => ['Lebar kepala (BPD)', 'mm', 'angka', 0, 150],
                'hc' => ['Lingkar kepala (HC)', 'mm', 'angka', 0, 500],
                'ac' => ['Lingkar perut (AC)', 'mm', 'angka', 0, 500],
                'fl' => ['Panjang paha (FL)', 'mm', 'angka', 0, 150],
            ],
        ],
    ];

    public static function tabelTersedia(): bool
    {
        try {
            return Schema::hasTable('rstxn_alat_periksas');
        } catch (Throwable) {
            return false;
        }
    }

    public static function nomorAlat(?string $nomor): bool
    {
        return preg_match(self::POLA_NOMOR, trim((string) $nomor)) === 1;
    }

    /** Buat order baru dan kembalikan nomornya. $catatLog dijalankan dalam transaksi yang sama. */
    public function mulai(object $kunjungan, string $jenis, string $klinis, string $userName, callable $catatLog): string
    {
        abort_unless(isset(self::JENIS[$jenis]), 422, 'Jenis pemeriksaan tidak dikenal.');

        for ($percobaan = 1; ; $percobaan++) {
            $awalan = 'P-'.now()->format('ymd').'-';
            $terakhir = DB::table('rstxn_alat_periksas')->where('radnum_no', 'like', $awalan.'%')->max('radnum_no');
            $nomor = $awalan.str_pad((string) ((int) substr((string) $terakhir, -5) + 1), 5, '0', STR_PAD_LEFT);
            try {
                DB::transaction(function () use ($nomor, $kunjungan, $jenis, $klinis, $userName, $catatLog) {
                    DB::table('rstxn_alat_periksas')->insert([
                        'radnum_no' => $nomor, 'rj_no' => $kunjungan->rj_no, 'reg_no' => $kunjungan->reg_no, 'jenis' => $jenis,
                        'klinis_desc' => $klinis ?: null, 'dr_id' => $kunjungan->dr_id, 'dr_name' => $kunjungan->dr_name,
                        'waktu_entry' => now(), 'user_entry' => $userName, 'batal_status' => '0',
                    ]);
                    $catatLog($nomor);
                });

                return $nomor;
            } catch (QueryException $galat) {
                // ORA-00001: poli lain mengambil nomor yang sama di saat bersamaan → ambil nomor berikutnya.
                if (! str_contains($galat->getMessage(), 'ORA-00001') || $percobaan >= 5) {
                    throw $galat;
                }
            }
        }
    }

    /** Pemeriksaan satu kunjungan (terbaru dulu) beserta gambarnya. */
    public function daftar(string $rjNo): Collection
    {
        $rows = DB::table('rstxn_alat_periksas')->where('rj_no', $rjNo)->where('batal_status', '0')->orderByDesc('radnum_no')->get();
        $studiPerNomor = StudiService::tabelTersedia()
            ? DB::table('rstxn_pacs_studis')->whereIn('accession_no', $rows->pluck('radnum_no')->all())->orderByDesc('studi_date')->get()->groupBy('accession_no')
            : collect();

        return $rows->each(function (object $row) use ($studiPerNomor) {
            $studiList = $studiPerNomor->get($row->radnum_no, collect());
            // Gambar dengan No. RM lain ditampilkan dulu: itu yang harus dibereskan.
            $row->studi = $studiList->first(fn (object $studi) => ! self::rmSama($row, $studi)) ?? $studiList->first();
            $row->rm_beda = $row->studi !== null && ! self::rmSama($row, $row->studi);
            $row->hasil = json_decode((string) $row->hasil_json, true) ?: [];
        });
    }

    private static function rmSama(object $row, object $studi): bool
    {
        return trim((string) $row->reg_no) === trim((string) $studi->reg_no);
    }

    /** Order sejak $awal yang belum ada gambarnya, berbentuk sama dengan WorklistService::belumDifoto. */
    public function belumDiperiksa(CarbonInterface $awal): Collection
    {
        return DB::table('rstxn_alat_periksas as t')
            ->join('rstxn_rjhdrs as h', 't.rj_no', '=', 'h.rj_no')
            ->leftJoin('rsmst_pasiens as p', 't.reg_no', '=', 'p.reg_no')
            ->where('t.waktu_entry', '>=', $awal)->where('t.batal_status', '0')->whereNull('t.ttd_waktu')
            ->whereRaw("COALESCE(h.rj_status, '-') <> 'F'")
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('rstxn_pacs_studis as s')->whereColumn('s.accession_no', 't.radnum_no'))
            ->get(['t.radnum_no', 't.jenis', 't.reg_no', 't.klinis_desc', 't.dr_name', 't.waktu_entry', 'p.reg_name', 'p.sex', 'p.birth_date'])
            ->filter(fn (object $row) => isset(self::JENIS[$row->jenis]))
            ->map(function (object $row) {
                [$src, $refNo, $dtlNo] = explode('-', $row->radnum_no);
                $jenis = self::JENIS[$row->jenis];

                return (object) [
                    'src' => $src, 'ref_no' => $refNo, 'dtl_no' => $dtlNo, 'radnum_no' => $row->radnum_no, 'acsn' => $row->radnum_no,
                    'reg_no' => $row->reg_no, 'reg_name' => $row->reg_name, 'sex' => $row->sex, 'birth_date' => $row->birth_date,
                    'rad_desc' => $jenis['nama'], 'modalitas' => $jenis['modalitas'], 'aet' => (string) config($jenis['aet']),
                    'cito_status' => '0', 'klinis_desc' => $row->klinis_desc, 'dr_pengirim' => $row->dr_name, 'waktu_order' => $row->waktu_entry,
                ];
            })->values();
    }

    /** Aturan validasi isian satu jenis, untuk properti "hasil". @return array{rules: array, attributes: array} */
    public static function validasi(string $jenis): array
    {
        $rules = $attributes = [];
        foreach (self::JENIS[$jenis]['kolom'] as $kunci => $kolom) {
            $rules["hasil.{$kunci}"] = match ($kolom[2]) {
                'bulat' => ['nullable', 'integer', "between:{$kolom[3]},{$kolom[4]}"],
                'angka' => ['nullable', 'numeric', "between:{$kolom[3]},{$kolom[4]}"],
                'tanggal' => ['nullable', 'date_format:d/m/Y'],
                'pilihan' => ['nullable', \Illuminate\Validation\Rule::in($kolom[3])],
            };
            $attributes["hasil.{$kunci}"] = $kolom[0];
        }

        return ['rules' => $rules, 'attributes' => $attributes];
    }
}
