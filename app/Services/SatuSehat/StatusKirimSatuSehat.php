<?php

namespace App\Services\SatuSehat;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : — (catatan hasil kirim, bukan resource)
// │ Jalur       : RJ, UGD (RI menyusul saat layanannya dipindah)
// │ Arah data   : HasilKirim tiap langkah → RSTXN_SATUSEHAT_KIRIMS (satu baris per jalur+kunjungan+langkah,
// │               ditimpa) → Monitoring Pengiriman SATUSEHAT, tab Status Kirim
// │ Dipakai oleh: MesinKirim::jalankan() (kartu, worker, Kirim Ulang), job KirimSatuSehatRj/Ugd (MENUNGGU/GAGAL akhir)
// │ Catatan     : TIDAK PERNAH melempar — tabel belum dipasang / Oracle sibuk = dilewati + log.
// │               Sumber kebenaran "sudah terkirim" tetap node `satusehat` di JSON kunjungan.
// │               DDL: docs/ddl-satusehat-kirim.sql
// └─────────────────────────────────────────────────────────────────────────

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Status terakhir kirim SATUSEHAT per kunjungan + langkah, supaya petugas tahu apa yang harus
 * dikirim manual (keputusan user 2026-12-19: gagal data & surat hilang ditutup lewat tombol,
 * tanpa penyapu terjadwal).
 */
final class StatusKirimSatuSehat
{
    /** Penyebab baris GAGAL / MENUNGGU, untuk saringan di tab Status Kirim. Kunci = hasil sqlPenyebab(). */
    public const LABEL_PENYEBAB = [
        'data-pasien' => 'Encounter: data pasien belum cocok / lengkap',
        'ihs-petugas' => 'IHS dokter / petugas / poli kosong',
        'isian' => 'Isian EMR / apotek belum lengkap',
        'ditolak' => 'Ditolak SATUSEHAT (kode / format)',
        'tertahan' => 'Tertahan langkah lain (Encounter / Resep)',
        'gangguan' => 'Gangguan jaringan / lainnya',
    ];

    /**
     * Penyebab dibaca dari pesan: tabel tidak menyimpannya terpisah. Tanpa binding, supaya bisa dipakai di
     * SELECT, GROUP BY, dan WHERE yang sama. Urutan WHEN menentukan: satu baris masuk satu penyebab.
     */
    public static function sqlPenyebab(string $alias): string
    {
        return "CASE
            WHEN {$alias}.pesan LIKE 'Kirim Encounter%' OR {$alias}.pesan LIKE 'Encounter belum terkirim%'
              OR {$alias}.pesan LIKE 'Selesaikan Encounter%' OR {$alias}.pesan LIKE 'Kirim Resep%' THEN 'tertahan'
            WHEN {$alias}.pesan LIKE '%Patient IHS%' THEN 'data-pasien'
            WHEN {$alias}.pesan LIKE '%RuleNumber%' THEN 'ditolak'
            WHEN {$alias}.pesan LIKE '%IHS%' THEN 'ihs-petugas'
            WHEN {$alias}.jenis_gagal = 'DATA' THEN 'isian'
            ELSE 'gangguan' END";
    }

    public const TABEL = 'rstxn_satusehat_kirims';

    /**
     * Baris balasan BPJS atas Task 99 (hanya RJ poli spesialis), ditulis task-id-99 RJ dan dibaca menu Batal Layanan
     * SATUSEHAT. Bukan langkah kirim SATUSEHAT, jadi tidak ikut Monitoring Pengiriman.
     */
    public const BATAL_ANTREAN_BPJS = 'batal-antrean-bpjs';

    public const BERHASIL = 'BERHASIL';
    public const GAGAL = 'GAGAL';
    public const MENUNGGU = 'MENUNGGU';
    /** Data opsional kosong — tidak ada yang dikirim, tapi bukan kegagalan (mis. prognosis tak dipilih, belum di-coding). */
    public const DILEWATI = 'DILEWATI';

    public const JENIS_DATA = 'DATA';
    public const JENIS_SEMENTARA = 'SEMENTARA';

    public const OTOMATIS = 'OTOMATIS';
    public const MANUAL = 'MANUAL';

    /**
     * Catat hasil satu langkah. Hasil "sedang dikirim proses lain" tidak dicatat — itu bukan hasil.
     * Sumber dibaca dari cara proses berjalan: worker antrean = konsol (OTOMATIS), tombol = web (MANUAL).
     */
    public static function catat(string $jalur, string $noKunjungan, string $langkahKirim, HasilKirim $hasilKirim): void
    {
        if ($hasilKirim->sedangDikirim) {
            return;
        }
        // "Sudah pernah dikirim" bukan kiriman baru: baris yang sudah BERHASIL dibiarkan (pesan & waktu kirim
        // aslinya tetap terlihat). Baris lain (gagal/menunggu/dilewati/belum ada) tetap dicatat BERHASIL.
        if ($hasilKirim->sudahTerkirim && self::statusTerakhir($jalur, $noKunjungan, $langkahKirim) === self::BERHASIL) {
            return;
        }

        $sumberKirim = app()->runningInConsole() ? self::OTOMATIS : self::MANUAL;
        $statusKirim = match (true) {
            $hasilKirim->dilewati => self::DILEWATI,
            $hasilKirim->berhasil => self::BERHASIL,
            default => self::GAGAL,
        };
        $jenisGagal = $hasilKirim->berhasil ? null : ($hasilKirim->bolehDiulang ? self::JENIS_SEMENTARA : self::JENIS_DATA);

        self::timpaAtauSisipkan($jalur, $noKunjungan, $langkahKirim, [
            'status_kirim' => $statusKirim,
            'jenis_gagal' => $jenisGagal,
            'pesan' => self::teksLatin1($hasilKirim->pesan),
            'sumber' => $sumberKirim,
            'user_name' => $sumberKirim === self::MANUAL ? mb_substr((string) (auth()->user()?->myuser_name ?? ''), 0, 100) : null,
            'ulang_berikut' => null,
        ], true);
    }

    /** Antrean akan mencoba ulang langkah yang baru gagal sementara pada $jadwalUlang. */
    public static function tandaiMenunggu(string $jalur, string $noKunjungan, string $langkahKirim, Carbon $jadwalUlang): void
    {
        self::timpaAtauSisipkan($jalur, $noKunjungan, $langkahKirim, [
            'status_kirim' => self::MENUNGGU,
            'ulang_berikut' => $jadwalUlang,
        ], false);
    }

    /** Antrean berhenti mencoba (jatah percobaan habis / job dibatalkan) — pesan terakhir dipertahankan. */
    public static function tandaiGagalAkhir(string $jalur, string $noKunjungan, string $langkahKirim, string $pesanGagal): void
    {
        self::timpaAtauSisipkan($jalur, $noKunjungan, $langkahKirim, [
            'status_kirim' => self::GAGAL,
            'jenis_gagal' => self::JENIS_SEMENTARA,
            'pesan' => self::teksLatin1($pesanGagal),
            'sumber' => self::OTOMATIS,
            'ulang_berikut' => null,
        ], false);
    }

    /** Encounter pernah dicoba kirim? Id-nya bisa tak tersimpan (balasan terputus), jadi pembatalannya tetap perlu dijalankan. */
    public static function encounterPernahDicoba(string $jalur, string $noKunjungan): bool
    {
        return self::statusTerakhir($jalur, $noKunjungan, 'encounter') !== null;
    }

    public static function statusTerakhir(string $jalur, string $noKunjungan, string $langkahKirim): ?string
    {
        try {
            return DB::table(self::TABEL)
                ->where(['jalur' => $jalur, 'no_kunjungan' => (int) $noKunjungan, 'langkah' => $langkahKirim])
                ->value('status_kirim');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Charset Oracle Latin-1: — ≤ ≥ dsb. tersimpan sebagai ¿. Tanda yang lazim di pesan diganti padanan ASCII,
     * sisanya di luar Latin-1 jadi '?'. Dipotong 1000 karakter (lebar kolom PESAN).
     */
    private static function teksLatin1(string $teksAsli): string
    {
        $teksAsli = strtr($teksAsli, ['—' => '-', '–' => '-', '…' => '...', '≤' => '<=', '≥' => '>=', '→' => '->', '·' => '-', '‘' => "'", '’' => "'", '“' => '"', '”' => '"']);
        $teksAsli = preg_replace('/[^\x{0000}-\x{00FF}]/u', '?', $teksAsli) ?? $teksAsli;

        return mb_substr($teksAsli, 0, 1000);
    }

    /**
     * Timpa baris (jalur, kunjungan, langkah); belum ada → sisipkan. Dua penulis bersamaan
     * yang sama-sama menyisipkan → yang kalah (ORA-00001) mengulang sebagai timpa.
     *
     * @param  array<string, mixed> $nilaiKolom
     * @param  bool $hitungPercobaan true = hasil kirim baru (PERCOBAAN + 1); false = hanya ubah status
     */
    private static function timpaAtauSisipkan(string $jalur, string $noKunjungan, string $langkahKirim, array $nilaiKolom, bool $hitungPercobaan): void
    {
        try {
            $kunciBaris = ['jalur' => $jalur, 'no_kunjungan' => (int) $noKunjungan, 'langkah' => $langkahKirim];
            $waktuSekarang = Carbon::now();

            $nilaiKolomTimpa = $nilaiKolom + ['waktu_terakhir' => $waktuSekarang];
            if ($hitungPercobaan) {
                $nilaiKolomTimpa['percobaan'] = DB::raw('percobaan + 1');
            }

            if (DB::table(self::TABEL)->where($kunciBaris)->update($nilaiKolomTimpa) > 0) {
                return;
            }

            try {
                DB::table(self::TABEL)->insert($kunciBaris + $nilaiKolom + [
                    'sumber' => $nilaiKolom['sumber'] ?? self::OTOMATIS,
                    'percobaan' => 1,
                    'waktu_pertama' => $waktuSekarang,
                    'waktu_terakhir' => $waktuSekarang,
                ]);
            } catch (\Throwable $exception) {
                if (!str_contains($exception->getMessage(), 'ORA-00001')) {
                    throw $exception;
                }
                DB::table(self::TABEL)->where($kunciBaris)->update($nilaiKolomTimpa);
            }
        } catch (\Throwable $exception) {
            Log::warning("SATUSEHAT status kirim {$jalur}:{$noKunjungan}:{$langkahKirim} tidak tercatat — " . mb_substr($exception->getMessage(), 0, 200));
        }
    }
}
