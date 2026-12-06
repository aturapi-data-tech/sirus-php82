<?php

namespace App\Support\Integrasi;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * PENGATURAN INTEGRASI — nilai di RSMST_INTEGRASIS menimpa config() (yang aslinya dari .env) saat aplikasi berjalan.
 * Pola sama dengan SIKLIK (SKMST_INTEGRASIS).
 *
 * Kode BPJS/SATUSEHAT/iDRG/SIRS/… tetap membaca config() seperti biasa — tak ada yang perlu diubah. terapkan()
 * dipanggil sekali di awal AppServiceProvider::boot(). Baris DB di-cache (masih TERENKRIPSI untuk rahasia — cache
 * tak pernah memuat rahasia polos), dekripsi terjadi di memori proses.
 *
 * CACHE: store bawaan = tabel CACHE Oracle, yang pernah bentrok MERGE (ORA-00001 CACHE_KEY_PK, insiden 2026-11-26)
 * saat banyak request membangunnya bersamaan. Karena itu baca/tulis cache dibungkus try: gagal cache → baca tabel
 * langsung. JANGAN diganti Cache::rememberForever — kegagalan tulis cache di situ menggagalkan seluruh terapkan()
 * dan request itu diam-diam memakai .env.
 *
 * Aman sebelum tabel dibuat: kegagalan baca → diam, semua tetap dari .env.
 * APP_KEY berganti → rahasia tak bisa dibuka: dilewati (nilai .env yang berlaku) + dicatat di log, isi ulang dari layar.
 */
final class PengaturanIntegrasi
{
    public const TABEL = 'rsmst_integrasis';

    private const KUNCI_CACHE = 'integrasi:baris';

    /** @var array<string, mixed> nilai config SEBELUM ditimpa (= dari .env / bawaan config) */
    private static array $asli = [];

    /** @var array<string, true> kunci yang sedang ditimpa DB */
    private static array $dariDb = [];

    /** @var array<string, true> kunci rahasia yang gagal didekripsi (APP_KEY berganti) */
    private static array $rusak = [];

    public static function terapkan(): void
    {
        $baris = self::bacaBaris();
        if ($baris === null) {
            return;   // tabel belum dibuat / DB tak terjangkau — tetap .env
        }

        foreach ($baris as $r) {
            $kunci = (string) $r['kunci'];
            if (!KatalogIntegrasi::dikenal($kunci)) {
                continue;   // baris liar tak boleh menimpa config apa pun
            }
            if (!array_key_exists($kunci, self::$asli)) {
                self::$asli[$kunci] = config($kunci);
            }
            $nilai = $r['nilai'];
            if ($r['rahasia'] === '1' && $nilai !== null && $nilai !== '') {
                try {
                    $nilai = Crypt::decryptString($nilai);
                } catch (DecryptException) {
                    self::$rusak[$kunci] = true;
                    Log::warning("Pengaturan integrasi {$kunci} tak bisa didekripsi (APP_KEY berganti?) — memakai nilai .env.");
                    continue;
                }
            }
            config([$kunci => self::bentuk($kunci, $nilai)]);
            self::$dariDb[$kunci] = true;
        }
    }

    /** @return array<int, array{kunci: string, nilai: ?string, rahasia: string}>|null null = tabel tak terbaca */
    private static function bacaBaris(): ?array
    {
        try {
            $tersimpan = Cache::get(self::KUNCI_CACHE);
            if (is_array($tersimpan)) {
                return $tersimpan;
            }
        } catch (Throwable) {
            // cache tak terbaca — lanjut ke tabel
        }

        try {
            $baris = DB::table(self::TABEL)->get(['kunci', 'nilai', 'rahasia'])
                ->map(fn ($r) => ['kunci' => (string) $r->kunci, 'nilai' => $r->nilai, 'rahasia' => trim((string) $r->rahasia)])
                ->all();
        } catch (Throwable) {
            return null;
        }

        try {
            Cache::forever(self::KUNCI_CACHE, $baris);
        } catch (Throwable) {
            // bentrok tulis cache (request lain sedang membangunnya) — tak apa, request berikut mengulang
        }

        return $baris;
    }

    /** Ubah teks tersimpan ke tipe yang diharapkan kode pemakai (bool/int seperti di config/*.php). */
    private static function bentuk(string $kunci, ?string $nilai): mixed
    {
        return match (KatalogIntegrasi::kolom()[$kunci]['tipe']) {
            'bool' => filter_var($nilai, FILTER_VALIDATE_BOOL),
            'angka' => $nilai === null || $nilai === '' ? null : (int) $nilai,
            default => $nilai,
        };
    }

    /** 'db' | 'env' | 'bawaan' | 'kosong' | 'rusak' */
    public static function sumber(string $kunci): string
    {
        if (isset(self::$rusak[$kunci])) {
            return 'rusak';
        }
        if (isset(self::$dariDb[$kunci])) {
            return 'db';
        }
        $nilai = config($kunci);
        if ($nilai === null || $nilai === '') {
            return 'kosong';
        }
        $env = KatalogIntegrasi::kolom()[$kunci]['env'] ?? null;

        // Hanya untuk LABEL di layar. Tak ada di .env tapi config punya nilai → nilai bawaan config/*.php.
        // (Bila config:cache aktif env() selalu null → tampil 'bawaan'; nilainya sendiri tetap benar.)
        return $env !== null && env($env) !== null ? 'env' : 'bawaan';
    }

    public static function tabelTersedia(): bool
    {
        try {
            DB::table(self::TABEL)->limit(1)->count();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Simpan satu nilai (menimpa .env). Rahasia dienkripsi. Langsung berlaku di proses ini & request berikutnya.
     */
    public static function simpan(string $kunci, ?string $nilai, string $oleh): void
    {
        $def = KatalogIntegrasi::kolom()[$kunci] ?? throw new InvalidArgumentException("Kunci {$kunci} tidak ada di katalog integrasi.");
        $nilai = $nilai === null ? null : trim($nilai);
        self::validasi($def, $nilai);

        $rahasia = $def['tipe'] === 'rahasia';
        $simpan = $rahasia && $nilai !== null && $nilai !== '' ? Crypt::encryptString($nilai) : $nilai;
        $isi = ['nilai' => $simpan, 'rahasia' => $rahasia ? '1' : '0', 'updated_at' => now(), 'updated_by' => mb_substr($oleh, 0, 100)];

        DB::transaction(function () use ($kunci, $isi) {
            $ada = DB::table(self::TABEL)->where('kunci', $kunci)->lockForUpdate()->exists();
            $ada
                ? DB::table(self::TABEL)->where('kunci', $kunci)->update($isi)
                : DB::table(self::TABEL)->insert($isi + ['kunci' => $kunci]);
        });

        if (!array_key_exists($kunci, self::$asli)) {
            self::$asli[$kunci] = config($kunci);
        }
        config([$kunci => self::bentuk($kunci, $nilai)]);
        self::$dariDb[$kunci] = true;
        unset(self::$rusak[$kunci]);
        self::setelahUbah($kunci, $oleh, 'diubah');
    }

    /**
     * Hapus baris (nilai kembali ke .env / bawaan). SENGAJA tanpa tombol di layar (keputusan 2026-12-06: bila
     * variabel .env sudah dihapus, ini mengosongkan pengaturan) — hanya untuk perawatan teknis.
     */
    public static function hapus(string $kunci, string $oleh): void
    {
        if (!KatalogIntegrasi::dikenal($kunci)) {
            throw new InvalidArgumentException("Kunci {$kunci} tidak ada di katalog integrasi.");
        }
        DB::table(self::TABEL)->where('kunci', $kunci)->delete();
        if (array_key_exists($kunci, self::$asli)) {
            config([$kunci => self::$asli[$kunci]]);
        }
        unset(self::$dariDb[$kunci], self::$rusak[$kunci]);
        self::setelahUbah($kunci, $oleh, 'dikembalikan ke .env');
    }

    private static function validasi(array $def, ?string $nilai): void
    {
        if ($nilai === null || $nilai === '') {
            return;
        }
        if (mb_strlen($nilai) > 1000) {
            throw new InvalidArgumentException("{$def['label']}: maksimal 1000 karakter.");
        }
        // Kolom Oracle berkarakter Latin-1: huruf di luarnya berubah jadi '¿' diam-diam.
        if (!mb_check_encoding($nilai, 'ASCII')) {
            throw new InvalidArgumentException("{$def['label']}: hanya huruf/angka/simbol ASCII.");
        }
        match ($def['tipe']) {
            'url' => filter_var($nilai, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $nilai)
                ?: throw new InvalidArgumentException("{$def['label']}: harus URL http(s)://…"),
            'angka' => ctype_digit($nilai) ?: throw new InvalidArgumentException("{$def['label']}: harus angka bulat ≥ 0."),
            'bool' => in_array($nilai, ['0', '1'], true) ?: throw new InvalidArgumentException("{$def['label']}: 0 atau 1."),
            default => true,
        };
    }

    private static function setelahUbah(string $kunci, string $oleh, string $aksi): void
    {
        try {
            Cache::forget(self::KUNCI_CACHE);
            foreach (KatalogIntegrasi::grup()[KatalogIntegrasi::kolom()[$kunci]['grup']]['lupakanCache'] ?? [] as $kunciCache) {
                Cache::forget($kunciCache);   // mis. token SATUSEHAT lama dari kredensial sebelumnya
            }
        } catch (Throwable $e) {
            Log::warning("Pengaturan integrasi: cache gagal dibuang ({$e->getMessage()}).");
        }
        if (str_starts_with($kunci, 'database.connections.')) {
            DB::purge(explode('.', $kunci)[2]);   // koneksi berikutnya memakai nilai baru
        }
        // Nilai TIDAK dicatat (bisa rahasia) — cukup siapa & kunci apa.
        Log::info("Pengaturan integrasi {$kunci} {$aksi} oleh {$oleh}.");
    }
}
