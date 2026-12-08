<?php

namespace App\Http\Traits\SIRS;

use App\Support\Kamar\TempatTidurKamar;
use Illuminate\Support\Facades\DB;

/**
 * Kirim SATU kamar ke SIRS Kemenkes (satu baris SIRS per kamar), lalu simpan id_t_tt hasilnya ke kamar itu.
 * Dipakai Kelola Kamar → Sinkronkan dan Update TT RI.
 *
 * Pemanggil mengisi $kamar['idTTtSirs'] dengan id_t_tt hasil TempatTidurKamar::petakanSirs() ('' = belum ada di SIRS)
 * — JANGAN langsung dari rsmst_rooms: data lama menyimpan satu id_t_tt untuk banyak kamar, kiriman per kamar
 * ke id itu saling menimpa.
 *
 * Urutan: PUT ke id_t_tt → bila "tidak ditemukan", POST baru → bila "sudah ada" / id_t_tt tak dikembalikan,
 * tarik daftar SIRS dan cari baris kamar ini (nama kamar) lalu PUT.
 *
 * Kelas pemakai WAJIB juga memakai SirsTrait.
 */
trait KirimTempatTidurSirsTrait
{
    /** @return array{ok: bool, pesan: string, idTTt: string} */
    protected function kirimTempatTidurSirs(array $kamar): array
    {
        $payload = TempatTidurKamar::payloadSirs($kamar);
        $idTTt = (string) ($kamar['idTTtSirs'] ?? '');

        if ($idTTt !== '') {
            [$status, $pesan] = $this->statusSirs($this->sirsUpdateTempaTidur($payload + ['id_t_tt' => $idTTt]));
            if ($status === '200') {
                return $this->tautkanKamarSirs($kamar, $idTTt, 'Diperbarui');
            }
            if (!str_contains($pesan, 'tidak ditemukan')) {
                return ['ok' => false, 'pesan' => $pesan, 'idTTt' => $idTTt];
            }
            // id_t_tt lama sudah hilang di SIRS → daftar baru di bawah
        }

        $respons = $this->sirsKirimTempaTidur($payload + ['id_tt' => $kamar['idTtSirs']])->getOriginalContent();
        $pertama = $respons['fasyankes'][0] ?? [];
        $status = (string) ($pertama['status'] ?? '');
        $pesan = (string) ($pertama['message'] ?? '-');
        if ($status !== '200') {
            return ['ok' => false, 'pesan' => $pesan, 'idTTt' => ''];
        }
        $sudahAda = str_contains($pesan, 'sudah ada');
        $idBaru = (string) ($pertama['id_t_tt'] ?? '');
        if (!$sudahAda && $idBaru !== '') {
            return $this->tautkanKamarSirs($kamar, $idBaru, 'Didaftarkan');
        }

        // Cari baris kamar ini di daftar SIRS (POST "sudah ada", atau berhasil tapi tak mengembalikan id_t_tt).
        $online = $this->sirsGetTempaTidur()->getOriginalContent()['fasyankes'] ?? [];
        $row = TempatTidurKamar::petakanSirs([$kamar['roomId'] => ['idTTtSirs' => ''] + $kamar], $online)['perKamar'][$kamar['roomId']] ?? null;
        if ($row === null) {
            return ['ok' => false, 'pesan' => $sudahAda
                ? "SIRS menjawab \u{201C}{$pesan}\u{201D}, tapi baris bernama kamar ini tidak ditemukan di daftar SIRS."
                : 'SIRS menerima tapi tidak mengembalikan id_t_tt, dan baris kamar ini tidak ditemukan — tarik ulang data SIRS.', 'idTTt' => ''];
        }
        if (!$sudahAda) {
            return $this->tautkanKamarSirs($kamar, $row['idTTt'], 'Didaftarkan');
        }
        [$statusUpdate, $pesanUpdate] = $this->statusSirs($this->sirsUpdateTempaTidur($payload + ['id_t_tt' => $row['idTTt']]));

        return $statusUpdate === '200'
            ? $this->tautkanKamarSirs($kamar, $row['idTTt'], 'Sudah ada, diperbarui')
            : ['ok' => false, 'pesan' => $pesanUpdate, 'idTTt' => $row['idTTt']];
    }

    /** @return array{0: string, 1: string} [status, pesan] dari respons SIRS */
    private function statusSirs($respons): array
    {
        $pertama = $respons->getOriginalContent()['fasyankes'][0] ?? [];

        return [(string) ($pertama['status'] ?? ''), (string) ($pertama['message'] ?? '-')];
    }

    private function tautkanKamarSirs(array $kamar, string $idTTt, string $pesan): array
    {
        DB::table('rsmst_rooms')->where('room_id', $kamar['roomId'])->update(['sirs_id_t_tt' => $idTTt]);

        return ['ok' => true, 'pesan' => $pesan, 'idTTt' => $idTTt];
    }
}
