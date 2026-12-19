<?php

namespace App\Services\SatuSehat;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : — (pintu pemicu → antrean)
// │ Arah data   : titik alur pelayanan (mis. TaskId4 RJ) → jadwalkanKirimRj() → job KirimSatuSehatRj (Redis)
// │ Catatan     : TIDAK PERNAH melempar. SATUSEHAT_QUEUE_REDIS=false = tidak menaruh apa pun (tak konek Redis).
// │               Redis tak terjangkau = dicatat di log + RSTXN_SATUSEHAT_KIRIMS (GAGAL, muncul di tab Status
// │               Kirim) dan mengembalikan false → pemanggil menampilkan toast. Simpan petugas tetap berhasil.
// └─────────────────────────────────────────────────────────────────────────

use App\Jobs\SatuSehat\KirimSatuSehatRj;
use App\Services\SatuSehat\Kirim\DaftarLangkahKirim;
use Illuminate\Support\Facades\Log;

/**
 * Satu-satunya pintu yang dipakai alur pelayanan untuk menaruh kiriman SATUSEHAT ke antrean.
 * Panggil SESUDAH transaksi DB selesai (data yang akan dibaca worker sudah tersimpan).
 */
final class AntreanSatuSehat
{
    /**
     * @param  int $tundaDetik jeda sebelum dikerjakan — perubahan beruntun (MR menambah beberapa ICD-10)
     *                         terkumpul jadi satu kiriman yang membaca data terakhir
     * @return bool false = gagal ditaruh ke Redis (sudah dicatat ke tabel status); true = ditaruh / sengaja tak dipakai.
     */
    public static function jadwalkanKirimRj(string $rjNo, string $langkahKirim, int $tundaDetik = 0): bool
    {
        try {
            if (!DaftarLangkahKirim::ada('RJ', $langkahKirim)) {
                Log::warning("SATUSEHAT antrean: langkah RJ tidak dikenal '{$langkahKirim}' (RJ {$rjNo}) — tidak ditaruh.");

                return true;
            }
            if ($rjNo === '' || !config('satusehat.antrean_redis')) {
                return true;
            }

            // Satu pernyataan, tanpa variabel: PendingDispatch baru menaruh ke Redis saat objeknya
            // dihancurkan — harus terjadi DI DALAM try ini supaya Redis mati tetap tertangkap.
            KirimSatuSehatRj::dispatch($rjNo, $langkahKirim)
                ->delay($tundaDetik > 0 ? now()->addSeconds($tundaDetik) : null);

            return true;
        } catch (\Throwable $exception) {
            // Redis/Horizon mati atau bermasalah: jangan gagalkan pekerjaan petugas — catat supaya tampil di Status Kirim.
            Log::warning("SATUSEHAT antrean: RJ:{$rjNo}:{$langkahKirim} GAGAL ditaruh — " . rtrim($exception->getMessage(), ".") . ". Kirim lewat tombol modal.");
            StatusKirimSatuSehat::tandaiGagalAkhir('RJ', $rjNo, $langkahKirim, 'Antrean (Redis) tidak terjangkau - kirim manual.');

            return false;
        }
    }
}
