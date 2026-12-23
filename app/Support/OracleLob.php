<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Pembaca CLOB Oracle yang tahan ORA-01555 / ORA-22924 ("snapshot too old").
 *
 * Query list (mis. pelayanan-rj / daftar-rj) men-SELECT kolom CLOB sebagai
 * locator lazy (OCILob); pemanggilan ->load() ditunda sampai .map(). Sementara
 * itu UPDATE pada kolom yang sama (mis. simpan SKDP save-all) me-recycle versi
 * LOB lama, sehingga snapshot baca locator lama tak bisa direkonstruksi lagi
 * → ORA-01555 / ORA-22924 saat ->load().
 *
 * Tidak bisa diakali dengan materialize CLOB ke VARCHAR2 di SQL (TO_CHAR /
 * DBMS_LOB.SUBSTR) karena sebagian JSON EMR > 32767 byte → terpotong & rusak.
 *
 * Strategi: coba baca locator; bila gagal karena snapshot-too-old, ambil ULANG
 * nilai kolom lewat statement segar lalu baca langsung (jendela baca minimal).
 *
 * Helper statis (bukan trait) supaya bisa dipakai lintas komponen tanpa risiko
 * tabrakan method trait — pola yang sama seperti [[LogText]].
 */
class OracleLob
{
    /** Normalisasi nilai CLOB (OCILob | resource | string | null) ke string. */
    public static function toString(mixed $raw): string
    {
        if ($raw === null) {
            return '';
        }
        if (\is_object($raw) && method_exists($raw, 'load')) {
            return (string) $raw->load();
        }
        if (\is_resource($raw)) {
            return (string) stream_get_contents($raw);
        }
        return (string) $raw;
    }

    /**
     * Baca CLOB jadi string; retry fetch segar bila kena snapshot-too-old.
     *
     * @param  mixed   $raw     nilai kolom dari row hasil select (locator/string)
     * @param  string  $table   tabel sumber untuk re-fetch
     * @param  string  $keyCol  kolom kunci unik (mis. rj_no)
     * @param  mixed   $keyVal  nilai kunci row ini
     * @param  string  $lobCol  nama kolom CLOB
     */
    public static function read(mixed $raw, string $table, string $keyCol, $keyVal, string $lobCol): string
    {
        try {
            return self::toString($raw);
        } catch (\Throwable $e) {
            if (! self::isSnapshotTooOld($e)) {
                throw $e;
            }
        }

        // Snapshot too old → ambil ulang lewat statement segar, baca langsung.
        return self::readFresh($table, $keyCol, $keyVal, $lobCol);
    }

    /**
     * Baca CLOB banyak baris sekaligus → [kunci => string] (gagal = '').
     *
     * Untuk layar DAFTAR: query besar jangan memuat CLOB (ORA-01555 di oci_fetch_array
     * menjatuhkan seluruh daftar, kasus Pelayanan RJ 2026-10-26); CLOB dibaca lewat
     * method ini hanya untuk kunci yang dibutuhkan. Dibaca per potongan 500 (batas IN
     * Oracle 1000); potongan gagal → ambil ulang per baris; satu baris gagal = ''.
     */
    public static function readMany(string $table, string $keyCol, array $keyList, string $lobCol): array
    {
        $hasil = [];

        foreach (array_chunk(array_values(array_unique($keyList)), 500) as $potonganKunci) {
            $rawPerKunci = [];
            try {
                $rawPerKunci = DB::table($table)->whereIn($keyCol, $potonganKunci)->pluck($lobCol, $keyCol)->all();
            } catch (\Throwable $e) {
            }

            foreach ($potonganKunci as $kunci) {
                $hasil[$kunci] = array_key_exists($kunci, $rawPerKunci)
                    ? self::read($rawPerKunci[$kunci], $table, $keyCol, $kunci, $lobCol)
                    : self::readFresh($table, $keyCol, $kunci, $lobCol);
            }
        }

        return $hasil;
    }

    /**
     * Kondisi SQL "kunci JSON ada dan bernilai string TIDAK kosong" di kolom CLOB — untuk
     * dirangkai di CASE WHEN penandaMany(). Contoh: sqlKunciTerisi('datadaftarpolirj_json', 'taskId5')
     * → benar bila ada "taskId5":"…" dan bukan "taskId5":"".
     *
     * Pencarian teks biasa: kunci yang sama di node JSON LAIN ikut terhitung. Pilih nama kunci
     * yang hanya dipakai satu node. Nama kolom & kunci disisipkan langsung ke SQL → hanya huruf,
     * angka, garis bawah (selain itu dilempar).
     */
    public static function sqlKunciTerisi(string $kolomLob, string $kunciJson): string
    {
        foreach ([$kolomLob, $kunciJson] as $nama) {
            if (!preg_match('/^[A-Za-z0-9_]+$/', $nama)) {
                throw new \InvalidArgumentException("Nama kolom/kunci tidak sah untuk SQL: {$nama}");
            }
        }

        return "DBMS_LOB.INSTR({$kolomLob}, '\"{$kunciJson}\":\"') > 0"
            . " AND DBMS_LOB.INSTR({$kolomLob}, '\"{$kunciJson}\":\"\"') = 0";
    }

    /**
     * Hitung penanda angka dari isi CLOB (mis. CASE WHEN DBMS_LOB.INSTR(...)) untuk banyak
     * baris → [kunci => [alias => int]]. Baris yang gagal dibaca TIDAK ada di hasil
     * (pemanggil memakai nilai bawaan).
     *
     * DBMS_LOB.INSTR tetap membaca LOB: bila dipasang di query besar daftar, ORA-22924
     * saat kunjungan lain disimpan menjatuhkan seluruh daftar (Kasir RJ 2026-11-21).
     * Di sini dihitung per potongan 200 kunci (jendela baca pendek); potongan gagal →
     * ulang per baris; satu baris gagal dilewati.
     *
     * @param  array<string, string>  $penandaSql  [alias => ekspresi SQL bernilai angka]
     */
    public static function penandaMany(string $table, string $keyCol, array $keyList, array $penandaSql): array
    {
        $kolom = collect($penandaSql)->map(fn($sql, $alias) => "{$sql} AS {$alias}")->implode(', ');
        $ambil = fn(array $kunci) => DB::table($table)
            ->whereIn($keyCol, $kunci)
            ->selectRaw("{$keyCol} AS kunci_penanda, {$kolom}")
            ->get();

        $hasil = [];
        $simpan = function ($rows) use (&$hasil, $penandaSql) {
            foreach ($rows as $row) {
                foreach (array_keys($penandaSql) as $alias) {
                    $hasil[$row->kunci_penanda][$alias] = (int) $row->{$alias};
                }
            }
        };

        foreach (array_chunk(array_values(array_unique($keyList)), 200) as $potonganKunci) {
            try {
                $simpan($ambil($potonganKunci));
                continue;
            } catch (\Throwable $e) {
            }

            foreach ($potonganKunci as $kunci) {
                try {
                    $simpan($ambil([$kunci]));
                } catch (\Throwable $e) {
                    // satu baris gagal → pakai nilai bawaan di pemanggil
                }
            }
        }

        return $hasil;
    }

    /**
     * Seperti penandaMany(), tetapi hasilnya TEKS: potongan kecil CLOB (mis. DBMS_LOB.SUBSTR di sekitar
     * satu node JSON) untuk banyak baris → [kunci => [alias => string]]. Baris yang gagal dibaca TIDAK ada
     * di hasil (pemanggil memakai nilai bawaan).
     *
     * DBMS_LOB.SUBSTR/INSTR di query besar laporan tetap membaca LOB → ORA-01555 saat kunjungan lain
     * disimpan menjatuhkan seluruh laporan. Di sini dihitung per potongan 200 kunci; potongan gagal →
     * ulang per baris; satu baris gagal dilewati.
     *
     * @param  array<string, string>  $potonganSql  [alias => ekspresi SQL bernilai VARCHAR2]
     */
    public static function potonganMany(string $table, string $keyCol, array $keyList, array $potonganSql): array
    {
        $kolom = collect($potonganSql)->map(fn($sql, $alias) => "{$sql} AS {$alias}")->implode(', ');
        $ambil = fn(array $kunci) => DB::table($table)
            ->whereIn($keyCol, $kunci)
            ->selectRaw("{$keyCol} AS kunci_potongan, {$kolom}")
            ->get();

        $hasil = [];
        $simpan = function ($rows) use (&$hasil, $potonganSql) {
            foreach ($rows as $row) {
                foreach (array_keys($potonganSql) as $alias) {
                    $hasil[$row->kunci_potongan][$alias] = (string) ($row->{$alias} ?? '');
                }
            }
        };

        foreach (array_chunk(array_values(array_unique($keyList)), 200) as $potonganKunci) {
            try {
                $simpan($ambil($potonganKunci));
                continue;
            } catch (\Throwable $e) {
            }

            foreach ($potonganKunci as $kunci) {
                try {
                    $simpan($ambil([$kunci]));
                } catch (\Throwable $e) {
                    // satu baris gagal → pakai nilai bawaan di pemanggil
                }
            }
        }

        return $hasil;
    }

    /** Ambil ulang satu baris lewat statement segar; gagal apa pun → ''. */
    private static function readFresh(string $table, string $keyCol, $keyVal, string $lobCol): string
    {
        try {
            return self::toString(DB::table($table)->where($keyCol, $keyVal)->value($lobCol));
        } catch (\Throwable $e) {
            // Jangan jatuhkan seluruh list hanya karena 1 row LOB gagal dibaca.
            return '';
        }
    }

    private static function isSnapshotTooOld(\Throwable $e): bool
    {
        $msg = $e->getMessage();

        return str_contains($msg, 'ORA-01555') || str_contains($msg, 'ORA-22924');
    }
}
