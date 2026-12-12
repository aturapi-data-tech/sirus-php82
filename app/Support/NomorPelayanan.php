<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Nomor pelayanan satu kunjungan — tersimpan di kolom `nobooking` / kunci JSON `noBooking`,
 * dan untuk RJ dikirim ke Antrean BPJS sebagai `kodebooking`.
 *
 * Format: yyyymmddhh24 + 4 karakter acak + kode layanan, mis. 2026121114K7QXRJ.
 * Jamnya tetap terbaca, ujungnya tidak bisa diurutkan/ditebak seperti rj_no. Nomor ini
 * BUKAN pengaman akses: data pasien tetap wajib dijaga login & hak akses.
 *
 * Nomor yang sudah keluar dipakai terus: kolom tabel acuannya, JSON hanya salinan. Simpan
 * ulang pendaftaran wajib lewat ambilNomorYangSudahAda(), jangan memercayai nomor dari form.
 *
 * Nomor lama (YmdHis + RSIM/JKN/RSIMRI) sengaja tidak diubah — sudah terkirim ke BPJS.
 */
class NomorPelayanan
{
    public const LAYANAN_RJ = 'RJ';
    public const LAYANAN_JKN = 'JKN';
    /** Booking Pendaftaran Mandiri pasien umum — tabel sama dengan JKN (App\Support\BookingMandiriUmum). */
    public const LAYANAN_BOOKING_UMUM = 'BU';
    public const LAYANAN_UGD = 'UGD';
    public const LAYANAN_RI = 'RI';

    /** 32 karakter tanpa 0, O, 1, I supaya tidak salah baca di cetakan. */
    private const KARAKTER_ACAK = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    private const PANJANG_ACAK = 4;

    private const MAKSIMAL_PERCOBAAN = 10;

    /** Tabel tempat nomor tiap layanan disimpan (kolom nobooking). */
    private const TABEL_LAYANAN = [
        self::LAYANAN_RJ => 'rstxn_rjhdrs',
        self::LAYANAN_JKN => 'referensi_mobilejkn_bpjs',
        self::LAYANAN_BOOKING_UMUM => 'referensi_mobilejkn_bpjs',
        self::LAYANAN_UGD => 'rstxn_ugdhdrs',
        self::LAYANAN_RI => 'rstxn_rihdrs',
    ];

    /** Kunci utama tabel header kunjungan (JKN tidak ada: belum jadi kunjungan). */
    private const KUNCI_KUNJUNGAN = [
        self::LAYANAN_RJ => 'rj_no',
        self::LAYANAN_UGD => 'rj_no',
        self::LAYANAN_RI => 'rihdr_no',
    ];

    /** Nomor yang sudah tercatat di tabel untuk satu kunjungan, null bila belum ada. */
    public static function ambilNomorYangSudahAda(string $layanan, int|string|null $nomorKunjungan): ?string
    {
        if (! array_key_exists($layanan, self::KUNCI_KUNJUNGAN)) {
            throw new \InvalidArgumentException("Kode layanan kunjungan tidak dikenal: {$layanan}");
        }

        if (blank($nomorKunjungan)) {
            return null;
        }

        $nomor = DB::table(self::TABEL_LAYANAN[$layanan])
            ->where(self::KUNCI_KUNJUNGAN[$layanan], $nomorKunjungan)
            ->value('nobooking') ?: null;

        // Perawatan RI lama: kolomnya baru ditambahkan, nomornya masih hanya di JSON.
        if ($nomor === null && $layanan === self::LAYANAN_RI) {
            $clob = DB::table('rstxn_rihdrs')->where('rihdr_no', $nomorKunjungan)->value('datadaftarri_json');
            $json = OracleLob::read($clob, 'rstxn_rihdrs', 'rihdr_no', $nomorKunjungan, 'datadaftarri_json');
            $nomor = json_decode($json, true)['noBooking'] ?? null;
        }

        return $nomor ?: null;
    }

    /**
     * Nomor dari form pendaftaran BARU boleh dipakai lagi (simpan ulang setelah gagal)?
     * Form bisa diubah dari browser, jadi formatnya harus benar dan belum terpakai.
     */
    public static function nomorFormBolehDipakai(string $layanan, ?string $nomor): bool
    {
        $pola = '/^\d{10}[' . self::KARAKTER_ACAK . ']{' . self::PANJANG_ACAK . '}' . $layanan . '$/D';

        return preg_match($pola, (string) $nomor) === 1
            && ! self::nomorSudahTerpakai($nomor, self::TABEL_LAYANAN[$layanan]);
    }

    /**
     * Buat nomor baru yang belum terpakai. Aman dipanggil di luar transaksi/lock:
     * Cache::add() atomik memesan nomor, jadi dua loket tidak bisa mendapat nomor sama
     * walau barisnya belum tersimpan.
     */
    public static function buatNomorBaru(string $layanan): string
    {
        if (! array_key_exists($layanan, self::TABEL_LAYANAN)) {
            throw new \InvalidArgumentException("Kode layanan nomor pelayanan tidak dikenal: {$layanan}");
        }

        for ($percobaan = 1; $percobaan <= self::MAKSIMAL_PERCOBAAN; $percobaan++) {
            $nomor = Carbon::now(config('app.timezone'))->format('YmdH') . self::karakterAcak() . $layanan;

            // Jam ikut di dalam nomor, jadi pemesanan cukup bertahan melewati jam berjalan.
            if (! Cache::add("nomor-pelayanan:{$nomor}", true, now()->addHours(2))) {
                continue;
            }

            if (! self::nomorSudahTerpakai($nomor, self::TABEL_LAYANAN[$layanan])) {
                return $nomor;
            }
        }

        throw new \RuntimeException('Nomor pelayanan gagal dibuat, silakan simpan ulang.');
    }

    private static function karakterAcak(): string
    {
        $acak = '';
        for ($posisi = 0; $posisi < self::PANJANG_ACAK; $posisi++) {
            $acak .= self::KARAKTER_ACAK[random_int(0, strlen(self::KARAKTER_ACAK) - 1)];
        }

        return $acak;
    }

    private static function nomorSudahTerpakai(string $nomor, string $tabel): bool
    {
        return DB::table($tabel)->where('nobooking', $nomor)->exists();
    }
}
