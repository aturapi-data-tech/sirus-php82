<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Playlist video & foto untuk panel media di layar antrian TV publik (x-display.panel-media).
 *
 * Data: RSMST_MEDIA_DISPLAYS (docs/ddl-media-display.sql), dikelola di /master/media-display.
 * Berkas: disk 'local' folder FOLDER_UPLOAD; dilayani tanpa login lewat route display.media.berkas,
 * HANYA untuk media yang sedang tayang (lihat playlist()) — berkas yang dinonaktifkan tak bisa diambil publik.
 *
 * Selama tabel belum dibuat di suatu environment, pembacaan mengembalikan daftar kosong
 * (tidak melempar ORA-00942); halaman backoffice menampilkan peringatan lewat tabelAda().
 */
class MediaDisplay
{
    public const TABEL = 'rsmst_media_displays';
    public const FOLDER_UPLOAD = 'upload/display/media';

    public const JENIS_VIDEO = 'VIDEO';
    public const JENIS_FOTO = 'FOTO';

    /** Batas ukuran (KB) — sama dengan aturan validasi di backoffice & config livewire temporary upload. */
    public const MAKS_VIDEO_KB = 204800; // 200 MB
    public const MAKS_FOTO_KB = 10240;   // 10 MB

    public const EKSTENSI_VIDEO = ['mp4', 'webm'];
    public const EKSTENSI_FOTO = ['jpg', 'jpeg', 'png', 'webp'];

    public const DURASI_FOTO_BAWAAN = 10;

    public static function tabelAda(): bool
    {
        try {
            DB::table(self::TABEL)->limit(1)->count();
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Media yang sedang tayang hari ini, urut putar. Bentuk siap dipakai pemutar (Alpine):
     * list<array{no:int, jenis:string, url:string, durasi:int}>
     */
    public static function playlist(): array
    {
        try {
            $hariIni = Carbon::now(config('app.timezone'))->startOfDay();

            return self::queryTayang($hariIni)
                ->select('media_no', 'jenis', 'durasi_detik', 'updated_date')
                ->orderBy('urutan')
                ->orderBy('media_no')
                ->get()
                ->map(fn($row) => [
                    'no' => (int) $row->media_no,
                    'jenis' => (string) $row->jenis,
                    // ?v= agar berkas yang diganti tidak tertahan cache browser TV
                    'url' => route('display.media.berkas', ['mediaNo' => (int) $row->media_no])
                        . '?v=' . ($row->updated_date ? Carbon::parse($row->updated_date)->format('YmdHis') : '0'),
                    'durasi' => max(1, (int) ($row->durasi_detik ?: self::DURASI_FOTO_BAWAAN)),
                ])
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /** Path absolut berkas media yang SEDANG TAYANG; null bila tidak tayang / tak ada / berkas hilang. */
    public static function pathBerkasTayang(int $mediaNo): ?array
    {
        try {
            $row = self::queryTayang(Carbon::now(config('app.timezone'))->startOfDay())
                ->where('media_no', $mediaNo)
                ->select('nama_berkas', 'mime_type')
                ->first();
        } catch (\Throwable) {
            return null;
        }

        if (!$row || !self::namaBerkasValid((string) $row->nama_berkas)) {
            return null;
        }

        $relatif = self::FOLDER_UPLOAD . '/' . $row->nama_berkas;
        if (!Storage::disk('local')->exists($relatif)) {
            return null;
        }

        return [
            'path' => Storage::disk('local')->path($relatif),
            'mime' => (string) ($row->mime_type ?: 'application/octet-stream'),
        ];
    }

    public static function namaBerkasValid(string $namaBerkas): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9._-]+$/', $namaBerkas);
    }

    public static function jenisDariEkstensi(string $ekstensi): ?string
    {
        $ekstensi = strtolower($ekstensi);
        if (in_array($ekstensi, self::EKSTENSI_VIDEO, true)) {
            return self::JENIS_VIDEO;
        }
        if (in_array($ekstensi, self::EKSTENSI_FOTO, true)) {
            return self::JENIS_FOTO;
        }
        return null;
    }

    public static function ukuranTerbaca(?int $byte): string
    {
        if (!$byte) {
            return '-';
        }
        if ($byte >= 1048576) {
            return number_format($byte / 1048576, 1) . ' MB';
        }
        return number_format($byte / 1024, 0) . ' KB';
    }

    private static function queryTayang(Carbon $hariIni)
    {
        return DB::table(self::TABEL)
            ->where('active_status', '1')
            ->where(fn($subQuery) => $subQuery->whereNull('tgl_mulai')->orWhere('tgl_mulai', '<=', $hariIni))
            ->where(fn($subQuery) => $subQuery->whereNull('tgl_selesai')->orWhere('tgl_selesai', '>=', $hariIni));
    }
}
