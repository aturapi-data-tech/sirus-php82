<?php

namespace App\Jobs\SatuSehat;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : — (pengantar antrean; resource-nya ditentukan layanan per langkah)
// │ Jalur       : RJ
// │ Arah data   : pemicu di alur RJ → dispatch job (Redis, antrean `satusehat`) → worker Horizon
// │               → layanan App\Services\SatuSehat\Rj\* (SAMA dengan tombol modal) → SATUSEHAT
// │ Dipakai oleh: pemicu TaskId4 RJ (AntreanSatuSehat::jadwalkanKirimRj); status → RSTXN_SATUSEHAT_KIRIMS
// │ Catatan     : saklar SATUSEHAT_QUEUE_REDIS (.env, config satusehat.antrean_redis) dicek lagi saat job
// │               jalan — false = job selesai tanpa mengirim. Tombol modal tidak lewat sini.
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Rj\KirimEncounterRj;
use App\Services\SatuSehat\StatusKirimSatuSehat;
use App\Support\Integrasi\PengaturanIntegrasi;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Kirim satu langkah SATUSEHAT satu kunjungan RJ di belakang layar.
 *
 * Sikap per hasil layanan:
 *  - berhasil / info           → selesai.
 *  - sedang dikirim pihak lain → dikembalikan ke antrean, dicoba 30 detik lagi.
 *  - gagal sementara (jaringan / SATUSEHAT) → dicoba ulang dengan jeda makin panjang.
 *  - gagal data (IHS kosong, tanggal kosong, diagnosa belum dikirim, …) → langsung gagal permanen
 *    (masuk failed_jobs); mengulang tak menolong sampai datanya dibetulkan.
 */
class KirimLangkahRj implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    /**
     * Langkah yang dikenal → layanan + method. Langkah di luar daftar ditolak (tak ada cabang "lainnya").
     *
     * @var array<string, array{kelas: class-string, method: string}>
     */
    public const LANGKAH = [
        'encounter' => ['kelas' => KirimEncounterRj::class, 'method' => 'kirim'],
        'encounter-selesai' => ['kelas' => KirimEncounterRj::class, 'method' => 'selesai'],
    ];

    /** Percobaan maksimum (termasuk pengembalian karena kunci). */
    public int $tries = 6;

    /** Detik. Di bawah retry_after koneksi redis (90) dan kunci langkah (120). */
    public int $timeout = 80;

    /** Kembaran (kunjungan + langkah sama) yang masih antre tidak ditaruh lagi. */
    public int $uniqueFor = 600;

    public function __construct(public string $rjNo, public string $langkah)
    {
        if (!isset(self::LANGKAH[$langkah])) {
            throw new \InvalidArgumentException("Langkah SATUSEHAT RJ tidak dikenal: {$langkah}");
        }
        $this->onConnection('redis');
        $this->onQueue('satusehat');
    }

    public function uniqueId(): string
    {
        return "RJ:{$this->rjNo}:{$this->langkah}";
    }

    /** Tag Horizon — tampil di Monitoring SATUSEHAT tab Antrean (cari per kunjungan / langkah). */
    public function tags(): array
    {
        return ['satusehat', "RJ:{$this->rjNo}", "langkah:{$this->langkah}"];
    }

    /** Jeda sebelum percobaan ulang: 1, 5, 15, 30, 60 menit. */
    public function backoff(): array
    {
        return [60, 300, 900, 1800, 3600];
    }

    public function handle(): void
    {
        // Worker hidup lama: kredensial SATUSEHAT dari Pengaturan Integrasi dibaca ulang tiap job.
        PengaturanIntegrasi::terapkan();

        if (!config('satusehat.antrean_redis')) {
            Log::info("SATUSEHAT antrean: {$this->uniqueId()} dilewati — SATUSEHAT_QUEUE_REDIS=false.");

            return;
        }

        $langkahTerdaftar = self::LANGKAH[$this->langkah];

        /** @var HasilKirim $hasilKirim */
        $hasilKirim = app($langkahTerdaftar['kelas'])->{$langkahTerdaftar['method']}($this->rjNo);

        if ($hasilKirim->sedangDikirim) {
            $this->release(30);

            return;
        }
        if ($hasilKirim->berhasil) {
            Log::info("SATUSEHAT antrean: {$this->uniqueId()} [{$hasilKirim->tipe}] {$hasilKirim->pesan}");

            return;
        }
        if ($hasilKirim->bolehDiulang) {
            // Status GAGAL/SEMENTARA sudah dicatat layanan; bila masih ada jatah, tandai MENUNGGU + jadwalnya.
            if ($this->attempts() < $this->tries) {
                $jedaDetik = $this->backoff()[$this->attempts() - 1] ?? last($this->backoff());
                StatusKirimSatuSehat::tandaiMenunggu('RJ', $this->rjNo, $this->langkah, now()->addSeconds($jedaDetik));
            }
            throw new \RuntimeException($hasilKirim->pesan);   // dicoba ulang sesuai backoff()
        }

        // Gagal data: status GAGAL/DATA sudah dicatat layanan. DomainException = penanda bagi failed()
        // supaya tidak menimpanya menjadi SEMENTARA.
        $this->fail(new \DomainException($hasilKirim->pesan));
    }

    public function failed(?\Throwable $exception): void
    {
        Log::warning("SATUSEHAT antrean: {$this->uniqueId()} GAGAL — " . ($exception?->getMessage() ?? 'tanpa pesan'));

        if (!$exception instanceof \DomainException) {
            // Jatah percobaan habis / waktu habis / galat tak terduga — antrean berhenti, sisanya manual.
            StatusKirimSatuSehat::tandaiGagalAkhir('RJ', $this->rjNo, $this->langkah,
                'Antrean berhenti mencoba - kirim manual. ' . ($exception?->getMessage() ?? ''));
        }
    }
}
