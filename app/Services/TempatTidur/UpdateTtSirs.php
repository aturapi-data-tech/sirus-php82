<?php

namespace App\Services\TempatTidur;

use App\Http\Traits\SIRS\KirimTempatTidurSirsTrait;
use App\Http\Traits\SIRS\SirsTrait;
use App\Support\Kamar\TempatTidurKamar;

/**
 * UPDATE TT → SIRS KEMENKES: satu baris tempat tidur per kamar (id_t_tt dari pemetaan baris SIRS ↔ kamar,
 * bukan langsung rsmst_rooms — data lama berbagi id).
 *
 * Satu-satunya pengirim SIRS per kamar — dipakai tombol halaman Update TT RI dan job SinkronTempatTidur
 * (urutan job: SATUSEHAT → SIRS → Aplicares). Kirim ulang aman (angka mutlak).
 * Tidak pernah toast: hasil ['status' => ok|error|skip, 'pesan' => …, 'idTTt' => …].
 */
class UpdateTtSirs
{
    use SirsTrait, KirimTempatTidurSirsTrait;

    /** Dari room_id (job antrean). @return array{status: string, pesan: string, idTTt: string} */
    public function update(string $roomId): array
    {
        $kamar = TempatTidurKamar::satuKamar($roomId);
        if ($kamar === null || !$kamar['aktif']) {
            return ['status' => 'skip', 'pesan' => 'Kamar tidak ada / nonaktif', 'idTTt' => ''];
        }

        return $this->kirim($kamar, $this->peta([$kamar['roomId'] => $kamar]));
    }

    /**
     * Pemetaan baris SIRS ↔ kamar (TempatTidurKamar::petakanSirs) — sekali tarik untuk banyak kamar.
     * null = tarik SIRS gagal.
     */
    public function peta(array $kamarList): ?array
    {
        try {
            $online = $this->sirsGetTempaTidur()->getOriginalContent()['fasyankes'] ?? null;
        } catch (\Throwable) {
            $online = null;
        }

        return is_array($online) ? TempatTidurKamar::petakanSirs($kamarList, $online) : null;
    }

    /** @return array{status: string, pesan: string, idTTt: string} */
    public function kirim(array $kamar, ?array $peta): array
    {
        if (($kamar['idTtSirs'] ?? '') === '') {
            return ['status' => 'skip', 'pesan' => 'Tipe TT SIRS belum dipilih di detail kamar (Master Kamar)', 'idTTt' => ''];
        }
        if ((int) ($kamar['kapasitas'] ?? 0) < 1) {
            return ['status' => 'skip', 'pesan' => 'Kamar belum punya bed', 'idTTt' => ''];
        }
        if ($peta === null) {
            return ['status' => 'error', 'pesan' => 'Gagal menarik data SIRS — coba lagi', 'idTTt' => ''];
        }
        $rowSirs = $peta['perKamar'][$kamar['roomId']] ?? null;
        if ($rowSirs !== null && $rowSirs['idTt'] !== $kamar['idTtSirs']) {
            return ['status' => 'skip', 'pesan' => "Tipe di SIRS ({$rowSirs['tipe']}) beda dengan master — rapikan lewat Master Kamar → tab SIRS Kemenkes → Sinkronkan", 'idTTt' => ''];
        }
        $kamar['idTTtSirs'] = $rowSirs['idTTt'] ?? '';

        try {
            $hasil = $this->kirimTempatTidurSirs($kamar);
        } catch (\Throwable $exception) {
            $hasil = ['ok' => false, 'pesan' => $exception->getMessage(), 'idTTt' => ''];
        }

        return ['status' => $hasil['ok'] ? 'ok' : 'error', 'pesan' => $hasil['pesan'], 'idTTt' => (string) $hasil['idTTt']];
    }
}
