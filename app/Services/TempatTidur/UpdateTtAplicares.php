<?php

namespace App\Services\TempatTidur;

use App\Http\Traits\BPJS\AplicaresTrait;
use App\Support\Kamar\TempatTidurKamar;

/**
 * UPDATE TT → APLICARES BPJS: ketersediaan tempat tidur SATU kamar (kunci kodekelas + koderuang = room_id).
 *
 * Satu-satunya pengirim Aplicares per kamar — dipakai tombol halaman Update TT RI dan job SinkronTempatTidur
 * (urutan job: SATUSEHAT → SIRS → Aplicares). Isi dihitung dari DB saat kirim, jadi kiriman tertunda tetap
 * membawa keadaan terakhir; kirim ulang aman (angka mutlak, bukan selisih).
 * Tidak pernah toast: hasil ['status' => ok|error|skip, 'pesan' => …].
 */
class UpdateTtAplicares
{
    use AplicaresTrait;

    /** Dari room_id (job antrean). @return array{status: string, pesan: string} */
    public function update(string $roomId): array
    {
        $kamar = TempatTidurKamar::satuKamar($roomId);
        if ($kamar === null || !$kamar['aktif']) {
            return ['status' => 'skip', 'pesan' => 'Kamar tidak ada / nonaktif'];
        }

        return $this->kirim($kamar);
    }

    /** @return array{status: string, pesan: string} */
    public function kirim(array $kamar): array
    {
        if (($kamar['kodeKelasAplicares'] ?? '') === '') {
            return ['status' => 'skip', 'pesan' => 'Kode Aplicares belum diisi'];
        }
        if ((int) ($kamar['kapasitas'] ?? 0) < 1) {
            // Dulu dikirim kapasitas palsu 1 — kamar tanpa bed tidak dilaporkan ke Aplicares.
            return ['status' => 'skip', 'pesan' => 'Kamar belum punya bed'];
        }

        try {
            $respons = $this->updateKetersediaanTempatTidur(TempatTidurKamar::payloadAplicares($kamar, $kamar['kodeKelasAplicares']))->getOriginalContent();
        } catch (\Throwable $exception) {
            return ['status' => 'error', 'pesan' => $exception->getMessage()];
        }

        return [
            'status' => ($respons['metadata']['code'] ?? 500) == 1 ? 'ok' : 'error',
            'pesan' => (string) ($respons['metadata']['message'] ?? '-'),
        ];
    }
}
