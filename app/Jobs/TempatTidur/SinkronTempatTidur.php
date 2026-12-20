<?php

namespace App\Jobs\TempatTidur;

use App\Services\TempatTidur\UpdateTtAplicares;
use App\Services\TempatTidur\UpdateTtSatuSehat;
use App\Services\TempatTidur\UpdateTtSirs;
use App\Support\Integrasi\PengaturanIntegrasi;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Job antrean UPDATE TT sesudah kamar pasien rawat inap berubah — eksekutor tiga tujuan, BERURUTAN:
 *
 *   1. UpdateTtSatuSehat  — riwayat kamar Encounter RI   (hanya bila $riHdrNo diisi)
 *   2. UpdateTtSirs       — tempat tidur kamar $roomId    (saklar sirs.sinkron_otomatis)
 *   3. UpdateTtAplicares  — tempat tidur kamar $roomId    (saklar bpjs.aplicares.sinkron_otomatis)
 *
 * Satu job = satu kamar (+ kunjungan RI pemilik perubahan bila ada) supaya muat batas waktu worker (60 dtk);
 * pemicu App\Support\Kamar\PemicuSinkronKamar menaruh satu job per kamar terdampak. Unik SAMPAI DIPROSES per
 * kunjungan + kamar: pemicu beruntun selama jeda (hapus lalu entri ulang) cukup satu kiriman berisi keadaan
 * terakhir — isi dihitung dari DB saat job jalan, bukan dari pemicunya.
 *
 * Gagal satu tujuan TIDAK menghentikan tujuan lain. Ada yang gagal → dilempar → dicoba ulang semua (aman:
 * SATUSEHAT dilewati bila sidik sama, SIRS / Aplicares mengirim angka mutlak) → akhirnya daftar Failed Horizon.
 * Tanpa toast (keputusan user 2026-12-20): hasil per tujuan di log. Kirim ulang manual: halaman Update TT RI
 * (SIRS / Aplicares) dan kartu Encounter RI (SATUSEHAT).
 */
class SinkronTempatTidur implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Queueable;

    public int $tries = 3;

    /** Di bawah timeout supervisor antrean default (60 dtk). */
    public int $timeout = 58;

    /** Sedikit di atas jeda pemicu (600 dtk) — kunci unik tak lepas sebelum job jalan. */
    public int $uniqueFor = 900;

    /**
     * @param string $riHdrNo kunjungan RI yang riwayat kamarnya disamakan ke SATUSEHAT ('' = tanpa SATUSEHAT)
     * @param string $roomId  kamar yang jumlah terpakainya dikirim ke SIRS & Aplicares ('' = tanpa keduanya)
     */
    public function __construct(public string $riHdrNo, public string $roomId)
    {
        $this->onConnection('redis');
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return "TT:{$this->riHdrNo}:{$this->roomId}";
    }

    public function tags(): array
    {
        return array_values(array_filter(['tempat-tidur', $this->riHdrNo !== '' ? "ri:{$this->riHdrNo}" : null, $this->roomId !== '' ? "kamar:{$this->roomId}" : null]));
    }

    /** Jeda percobaan ulang: 5 lalu 15 menit. */
    public function backoff(): array
    {
        return [300, 900];
    }

    public function handle(UpdateTtSatuSehat $updateTtSatuSehat, UpdateTtSirs $updateTtSirs, UpdateTtAplicares $updateTtAplicares): void
    {
        // Worker hidup lama: kredensial & saklar dari Pengaturan Integrasi dibaca ulang tiap job.
        PengaturanIntegrasi::terapkan();

        $hasilPerTujuan = [];
        if ($this->riHdrNo !== '') {
            $hasilPerTujuan["SATUSEHAT RI {$this->riHdrNo}"] = $this->jalankan(fn() => $updateTtSatuSehat->update($this->riHdrNo));
        }
        if ($this->roomId !== '') {
            $hasilPerTujuan["SIRS kamar {$this->roomId}"] = config('sirs.sinkron_otomatis')
                ? $this->jalankan(fn() => $updateTtSirs->update($this->roomId))
                : ['status' => 'skip', 'pesan' => 'Saklar sinkron otomatis SIRS mati'];
            $hasilPerTujuan["Aplicares kamar {$this->roomId}"] = config('bpjs.aplicares.sinkron_otomatis')
                ? $this->jalankan(fn() => $updateTtAplicares->update($this->roomId))
                : ['status' => 'skip', 'pesan' => 'Saklar sinkron otomatis Aplicares mati'];
        }

        $gagalList = [];
        foreach ($hasilPerTujuan as $tujuan => $hasil) {
            $teks = "Update TT {$tujuan}: [{$hasil['status']}] {$hasil['pesan']}";
            if ($hasil['status'] === 'error') {
                Log::warning($teks);
                $gagalList[] = "{$tujuan}: {$hasil['pesan']}";

                continue;
            }
            Log::info($teks);
        }
        if ($gagalList !== []) {
            // Lempar → dicoba ulang (backoff), lalu masuk daftar Failed Horizon dengan pesan ini.
            throw new \RuntimeException('Update TT gagal — ' . implode(' · ', $gagalList));
        }
    }

    /** Galat tak terduga satu tujuan dijadikan hasil error — tujuan berikutnya tetap jalan. */
    private function jalankan(\Closure $kirim): array
    {
        try {
            return $kirim();
        } catch (\Throwable $exception) {
            return ['status' => 'error', 'pesan' => $exception->getMessage()];
        }
    }
}
