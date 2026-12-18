<?php

namespace App\Services\SatuSehat;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : — (pintu pemicu → antrean)
// │ Arah data   : titik alur pelayanan (mis. TaskId4 RJ) → taruhRj() → job KirimLangkahRj (Redis)
// │ Catatan     : TIDAK PERNAH melempar. Saklar mati = tidak menaruh apa pun; Redis mati = dicatat
// │               di log, simpan petugas tetap berhasil, kirim tetap bisa lewat tombol modal.
// └─────────────────────────────────────────────────────────────────────────

use App\Jobs\SatuSehat\KirimLangkahRj;
use Illuminate\Support\Facades\Log;

/**
 * Satu-satunya pintu yang dipakai alur pelayanan untuk menaruh kiriman SATUSEHAT ke antrean.
 * Panggil SESUDAH transaksi DB selesai (data yang akan dibaca worker sudah tersimpan).
 */
final class AntreanSatuSehat
{
    public static function taruhRj(string $rjNo, string $langkah): void
    {
        try {
            $definisi = KirimLangkahRj::LANGKAH[$langkah] ?? null;
            if ($definisi === null) {
                Log::warning("SATUSEHAT antrean: langkah RJ tidak dikenal '{$langkah}' (RJ {$rjNo}) — tidak ditaruh.");

                return;
            }
            if ($rjNo === '' || !config($definisi['saklar'])) {
                return;
            }

            KirimLangkahRj::dispatch($rjNo, $langkah);
        } catch (\Throwable $e) {
            // Redis/Horizon mati atau bermasalah: jangan gagalkan pekerjaan petugas.
            Log::warning("SATUSEHAT antrean: RJ:{$rjNo}:{$langkah} GAGAL ditaruh — " . rtrim($e->getMessage(), ".") . ". Kirim lewat tombol modal.");
        }
    }
}
