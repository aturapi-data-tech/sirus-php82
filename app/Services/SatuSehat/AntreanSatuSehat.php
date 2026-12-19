<?php

namespace App\Services\SatuSehat;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : — (pintu pemicu → antrean)
// │ Arah data   : titik alur pelayanan (mis. TaskId4 RJ) → jadwalkanKirimRj() → job KirimLangkahRj (Redis)
// │ Catatan     : TIDAK PERNAH melempar. SATUSEHAT_QUEUE_REDIS=false = tidak menaruh apa pun (tak konek Redis).
// │               Redis tak terjangkau = dicatat di log + RSTXN_SATUSEHAT_KIRIMS (GAGAL, muncul di tab Status
// │               Kirim) dan mengembalikan false → pemanggil menampilkan toast. Simpan petugas tetap berhasil.
// └─────────────────────────────────────────────────────────────────────────

use App\Jobs\SatuSehat\KirimLangkahRj;
use Illuminate\Support\Facades\Log;

/**
 * Satu-satunya pintu yang dipakai alur pelayanan untuk menaruh kiriman SATUSEHAT ke antrean.
 * Panggil SESUDAH transaksi DB selesai (data yang akan dibaca worker sudah tersimpan).
 */
final class AntreanSatuSehat
{
    /** @return bool false = gagal ditaruh ke Redis (sudah dicatat ke tabel status); true = ditaruh / sengaja tak dipakai. */
    public static function jadwalkanKirimRj(string $rjNo, string $langkah): bool
    {
        try {
            $langkahTerdaftar = KirimLangkahRj::LANGKAH[$langkah] ?? null;
            if ($langkahTerdaftar === null) {
                Log::warning("SATUSEHAT antrean: langkah RJ tidak dikenal '{$langkah}' (RJ {$rjNo}) — tidak ditaruh.");

                return true;
            }
            if ($rjNo === '' || !config('satusehat.antrean_redis')) {
                return true;
            }

            KirimLangkahRj::dispatch($rjNo, $langkah);

            return true;
        } catch (\Throwable $exception) {
            // Redis/Horizon mati atau bermasalah: jangan gagalkan pekerjaan petugas — catat supaya tampil di Status Kirim.
            Log::warning("SATUSEHAT antrean: RJ:{$rjNo}:{$langkah} GAGAL ditaruh — " . rtrim($exception->getMessage(), ".") . ". Kirim lewat tombol modal.");
            StatusKirimSatuSehat::tandaiGagalAkhir('RJ', $rjNo, $langkah, 'Antrean (Redis) tidak terjangkau - kirim manual.');

            return false;
        }
    }
}
