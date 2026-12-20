<?php

namespace App\Jobs\SatuSehat;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : — (pengantar antrean; resource-nya ditentukan layanan per langkah)
// │ Jalur       : RI (semua langkah DaftarLangkahKirim::RI)
// │ Arah data   : pemicu di alur RI → dispatch job (Redis, antrean `satusehat`) → worker Horizon
// │               → MesinKirim (SAMA dengan tombol kartu) → SATUSEHAT
// │ Dipakai oleh: AntreanSatuSehat::jadwalkanKirimRi / jadwalkanPemicuRi (PEMICU_RI: TTD Pengkajian, Coding, lab, radiologi,
// │               TaskId7, Kasir Pulang; CPPT/observasi/penilaian/edukasi/diagnosa; Persalinan, Bayi, Surat Kematian RI);
// │               status → RSTXN_SATUSEHAT_KIRIMS (JALUR = 'RI')
// │ Catatan     : kembaran KirimSatuSehatRj (RJ sudah di produksi — sengaja kelas terpisah, bukan parameter
// │               jalur). Saklar SATUSEHAT_QUEUE_REDIS dicek lagi saat job jalan. Tombol modal tidak lewat sini.
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\Kirim\DaftarLangkahKirim;
use App\Services\SatuSehat\Kirim\MesinKirim;
use App\Services\SatuSehat\StatusKirimSatuSehat;
use App\Support\Integrasi\PengaturanIntegrasi;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Job antrean: kirim SATU langkah SATUSEHAT untuk SATU kunjungan RI di belakang layar.
 *
 * "Langkah kirim" = satu pekerjaan kirim ke SATUSEHAT, sama dengan satu kartu model langkah di modal SATUSEHAT RI
 * (`persalinan` = data persalinan ibu, `bayi-baru-lahir` = data bayi, `smpk` = sertifikat kematian).
 * Nama langkah yang sama dipakai di kunci kirim, kolom LANGKAH tabel RSTXN_SATUSEHAT_KIRIMS, dan tag Horizon.
 *
 * Sikap per hasil layanan:
 *  - berhasil / info           → selesai.
 *  - sedang dikirim pihak lain → dikembalikan ke antrean, dicoba 30 detik lagi.
 *  - gagal sementara (jaringan / SATUSEHAT) → dicoba ulang dengan jeda makin panjang.
 *  - gagal data (IHS kosong, tanggal kosong, diagnosa belum dikirim, …) → langsung gagal permanen
 *    (masuk failed_jobs); mengulang tak menolong sampai datanya dibetulkan.
 *
 * Unik SAMPAI DIPROSES: kembaran yang masih antre tidak ditaruh lagi, tapi perubahan data saat job
 * sedang berjalan (mis. dokter menambah ICD-10) tetap bisa menaruh job baru. Pengiriman dobel dicegah
 * kunci langkah + pencarian/peta id di layanan.
 */
class KirimSatuSehatRi implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Queueable;

    /** Percobaan maksimum (termasuk pengembalian karena kunci). */
    public int $tries = 6;

    /** Detik. Di bawah retry_after koneksi redis (90) dan kunci langkah (120). */
    public int $timeout = 80;

    /** Kembaran (kunjungan + langkah sama) yang masih antre tidak ditaruh lagi. */
    public int $uniqueFor = 600;

    /**
     * @param  string $langkahKirim  nama langkah di DaftarLangkahKirim::RI
     */
    public function __construct(public string $rjNo, public string $langkahKirim)
    {
        if (!DaftarLangkahKirim::ada('RI', $langkahKirim)) {
            throw new \InvalidArgumentException("Langkah SATUSEHAT RI tidak dikenal: {$langkahKirim}");
        }
        $this->onConnection('redis');
        $this->onQueue('satusehat');
    }

    public function uniqueId(): string
    {
        return "RI:{$this->rjNo}:{$this->langkahKirim}";
    }

    /** Tag Horizon — tampil di Monitoring SATUSEHAT tab Antrean (cari per kunjungan / langkah). */
    public function tags(): array
    {
        return ['satusehat', "RI:{$this->rjNo}", "langkah:{$this->langkahKirim}"];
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

        // Mesin yang SAMA dengan tombol Kirim di kartu — antrean tidak punya logika kirim sendiri.
        $hasilKirim = app(MesinKirim::class)->jalankan('RI', $this->langkahKirim, $this->rjNo);

        if ($hasilKirim->sedangDikirim) {
            $this->release(30);

            return;
        }
        if ($hasilKirim->berhasil) {
            Log::info("SATUSEHAT antrean: {$this->uniqueId()} [{$hasilKirim->tipe}] {$hasilKirim->pesan}");

            return;
        }
        if ($hasilKirim->prasyaratBelum && $this->attempts() < $this->tries) {
            // Langkah syarat (Encounter / Resep) belum ada — bisa jadi masih antre atau sedang dikirim, karena
            // urutan antar-job tidak dijamin saat antrean menumpuk. Tunda (release, bukan throw: tidak masuk
            // daftar Failed Horizon) mengikuti jeda backoff yang sama dengan langkah syaratnya.
            $jedaDetik = $this->backoff()[$this->attempts() - 1] ?? last($this->backoff());
            StatusKirimSatuSehat::tandaiMenunggu('RI', $this->rjNo, $this->langkahKirim, now()->addSeconds($jedaDetik));
            $this->release($jedaDetik);

            return;
        }
        if ($hasilKirim->bolehDiulang) {
            // Status GAGAL/SEMENTARA sudah dicatat layanan; bila masih ada jatah, tandai MENUNGGU + jadwalnya.
            if ($this->attempts() < $this->tries) {
                $jedaDetik = $this->backoff()[$this->attempts() - 1] ?? last($this->backoff());
                StatusKirimSatuSehat::tandaiMenunggu('RI', $this->rjNo, $this->langkahKirim, now()->addSeconds($jedaDetik));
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
            StatusKirimSatuSehat::tandaiGagalAkhir('RI', $this->rjNo, $this->langkahKirim,
                'Antrean berhenti mencoba - kirim manual. ' . ($exception?->getMessage() ?? ''));
        }
    }
}
