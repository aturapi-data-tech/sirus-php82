<?php

namespace App\Support\Kamar;

use App\Jobs\TempatTidur\SinkronTempatTidur;
use App\Services\SatuSehat\Kirim\DaftarLangkahKirim;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Pemicu Update TT sesudah kamar pasien rawat inap berubah — menaruh job App\Jobs\TempatTidur\SinkronTempatTidur
 * yang menjalankan BERURUTAN: UpdateTtSatuSehat (riwayat kamar Encounter RI) → UpdateTtSirs → UpdateTtAplicares.
 * Satu job per kamar terdampak; SATUSEHAT ikut di job kamar PERTAMA saja (cukup sekali per kunjungan).
 *
 * Semua ditaruh di antrean dengan JEDA supaya koreksi Administrasi Kamar (hapus lalu entri ulang) dalam
 * jendela itu cukup terkirim sekali, berisi keadaan terakhir. Panggil SESUDAH transaksi DB selesai.
 *
 * TIDAK PERNAH toast dan tidak pernah melempar (keputusan user 2026-12-20): Redis mati / galat apa pun
 * cukup dicatat di log; simpan petugas tetap berhasil.
 */
final class PemicuSinkronKamar
{
    /** Jeda sebelum kirim — jendela penggabungan koreksi kamar. */
    public const JEDA_DETIK = 600;

    /**
     * Kamar kunjungan RI ini (rstxn_rihdrs.room_id) — status kunjungan berubah (pulang, batal, kembalikan),
     * jumlah terpakai kamarnya ikut berubah. $sertakanSatuSehat: ikut samakan riwayat kamar Encounter RI.
     */
    public static function jadwalkanKamarKunjungan(string $riHdrNo, bool $sertakanSatuSehat = false): void
    {
        try {
            $roomId = (string) (DB::table('rstxn_rihdrs')->where('rihdr_no', (int) $riHdrNo)->value('room_id') ?? '');
        } catch (\Throwable $exception) {
            Log::warning("Update TT RI {$riHdrNo}: kamar tak terbaca — " . $exception->getMessage());

            return;
        }
        self::jadwalkan($sertakanSatuSehat ? $riHdrNo : '', [$roomId]);
    }

    /**
     * @param string       $riHdrNo    kunjungan RI yang riwayat kamarnya berubah ('' = tanpa SATUSEHAT)
     * @param list<string> $roomIdList kamar yang jumlah terpakainya bisa berubah ([] = tanpa SIRS / Aplicares)
     */
    public static function jadwalkan(string $riHdrNo, array $roomIdList = []): void
    {
        $riHdrNo = self::perluSatuSehat(trim($riHdrNo)) ? trim($riHdrNo) : '';
        $roomIdList = array_values(array_unique(array_filter(array_map(fn($roomId) => trim((string) $roomId), $roomIdList))));
        if ($roomIdList === []) {
            $roomIdList = [''];
        }

        foreach ($roomIdList as $indeks => $roomId) {
            $riHdrNoJob = $indeks === 0 ? $riHdrNo : '';
            if ($riHdrNoJob === '' && $roomId === '') {
                continue;
            }
            try {
                // Satu pernyataan: PendingDispatch menaruh ke Redis saat dihancurkan — harus di dalam try.
                SinkronTempatTidur::dispatch($riHdrNoJob, $roomId)->delay(now()->addSeconds(self::JEDA_DETIK));
            } catch (\Throwable $exception) {
                Log::warning("Update TT RI {$riHdrNoJob} kamar {$roomId}: GAGAL ditaruh di antrean — " . $exception->getMessage());
            }
        }
    }

    /**
     * SATUSEHAT ikut hanya bila antreannya aktif DAN Encounter RI sudah ada — Encounter dibuat pemicu klinis
     * (TTD pengkajian), bukan oleh pindah kamar. Dicek lagi saat job jalan (UpdateTtSatuSehat::update).
     */
    private static function perluSatuSehat(string $riHdrNo): bool
    {
        if ($riHdrNo === '' || !config('satusehat.antrean_redis')) {
            return false;
        }
        try {
            return !blank(DaftarLangkahKirim::sumberData('RI')->baca($riHdrNo)['satusehat']['encounterId'] ?? '');
        } catch (\Throwable $exception) {
            Log::warning("Update TT SATUSEHAT RI {$riHdrNo}: data kunjungan tak terbaca — " . $exception->getMessage());

            return false;
        }
    }
}
