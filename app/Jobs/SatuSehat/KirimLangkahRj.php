<?php

namespace App\Jobs\SatuSehat;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : — (pengantar antrean; resource-nya ditentukan layanan per langkah)
// │ Jalur       : RJ
// │ Arah data   : pemicu di alur RJ → dispatch job (Redis, antrean `satusehat`) → worker Horizon
// │               → layanan App\Services\SatuSehat\Rj\* (SAMA dengan tombol modal) → SATUSEHAT
// │ Dipakai oleh: (nanti) pemicu Simpan Daftar / TaskId4 / pulang; saat ini belum ada pemicu
// │ Catatan     : saklar per langkah di Pengaturan Integrasi (satusehat.otomatis.*) dibaca ulang
// │               tiap job — mati = job selesai tanpa mengirim. Tombol modal tidak lewat sini.
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Rj\KirimEncounterRj;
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
     * Langkah yang dikenal → layanan, method, saklar. Langkah di luar daftar ditolak (tak ada cabang "lainnya").
     *
     * @var array<string, array{kelas: class-string, method: string, saklar: string}>
     */
    public const LANGKAH = [
        'encounter' => ['kelas' => KirimEncounterRj::class, 'method' => 'kirim', 'saklar' => 'satusehat.otomatis.encounter_rj'],
        'encounter-selesai' => ['kelas' => KirimEncounterRj::class, 'method' => 'selesai', 'saklar' => 'satusehat.otomatis.encounter_rj'],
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
        $this->onConnection(config('satusehat.antrean_koneksi', 'redis'));
        $this->onQueue('satusehat');
    }

    public function uniqueId(): string
    {
        return "RJ:{$this->rjNo}:{$this->langkah}";
    }

    /** Jeda sebelum percobaan ulang: 1, 5, 15, 30, 60 menit. */
    public function backoff(): array
    {
        return [60, 300, 900, 1800, 3600];
    }

    public function handle(): void
    {
        // Worker hidup lama: pengaturan dari layar (saklar, kredensial) dibaca ulang tiap job.
        PengaturanIntegrasi::terapkan();

        $definisi = self::LANGKAH[$this->langkah];
        if (!config($definisi['saklar'])) {
            Log::info("SATUSEHAT antrean: {$this->uniqueId()} dilewati — saklar {$definisi['saklar']} mati.");

            return;
        }

        /** @var HasilKirim $hasil */
        $hasil = app($definisi['kelas'])->{$definisi['method']}($this->rjNo);

        if ($hasil->sedangDikirim) {
            $this->release(30);

            return;
        }
        if ($hasil->berhasil) {
            Log::info("SATUSEHAT antrean: {$this->uniqueId()} [{$hasil->tipe}] {$hasil->pesan}");

            return;
        }
        if ($hasil->bolehDiulang) {
            throw new \RuntimeException($hasil->pesan);   // dicoba ulang sesuai backoff()
        }

        $this->fail(new \RuntimeException($hasil->pesan));
    }

    public function failed(?\Throwable $e): void
    {
        Log::warning("SATUSEHAT antrean: {$this->uniqueId()} GAGAL — " . ($e?->getMessage() ?? 'tanpa pesan'));
    }
}
