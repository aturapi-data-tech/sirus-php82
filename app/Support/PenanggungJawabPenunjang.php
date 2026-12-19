<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Dokter penanggung jawab unit penunjang (Laboratorium / Radiologi).
 *
 * RS ini belum punya mekanisme penunjukan PJ yang eksplisit, jadi PJ ditentukan
 * secara konvensi: dokter aktif pada poli unit tersebut, diurutkan alfabetik dan
 * diambil yang pertama. Konvensi itu sebelumnya ditulis ulang di cetakan hasil
 * lab; dikumpulkan di sini supaya cetakan dan kiriman SATUSEHAT tidak bisa
 * menyebut orang yang berbeda untuk pemeriksaan yang sama.
 *
 * Begitu ada master penunjukan PJ yang sesungguhnya, hanya berkas ini yang
 * perlu diubah.
 */
class PenanggungJawabPenunjang
{
    public const POLI_LABORATORIUM = 22;
    public const POLI_RADIOLOGI = 15;

    /** Cache per-request: satu poli cukup ditanyakan sekali per permintaan. */
    private static array $cache = [];

    /**
     * Baris dokter PJ, atau null bila poli itu tidak punya dokter aktif.
     *
     * @return object|null {dr_id, dr_name, dr_uuid}
     */
    public static function dokter(int $poliId): ?object
    {
        if (!array_key_exists($poliId, self::$cache)) {
            self::$cache[$poliId] = DB::table('rsmst_doctors')
                ->where('poli_id', $poliId)
                ->where('active_status', '1')
                ->orderBy('dr_name')
                ->first(['dr_id', 'dr_name', 'dr_uuid']);
        }

        return self::$cache[$poliId];
    }

    /**
     * Dokter penanggung jawab SATU paket lab: yang dipilih lewat TTD-E (lbtxn_checkuphdrs.dr_penanggung_jawab_id);
     * paket yang belum dipilih → dokter aktif pertama Poli Laboratorium (perilaku lama). Satu sumber untuk
     * layar hasil, cetak hasil, dan SATUSEHAT.
     *
     * @return object|null {dr_id, dr_name, dr_uuid}
     */
    public static function dokterPaketLab(string $nomorCheckup): ?object
    {
        $kodeDokter = trim((string) (DB::table('lbtxn_checkuphdrs')->where('checkup_no', $nomorCheckup)->value('dr_penanggung_jawab_id') ?? ''));
        if ($kodeDokter !== '') {
            $dokter = DB::table('rsmst_doctors')->where('dr_id', $kodeDokter)->first(['dr_id', 'dr_name', 'dr_uuid']);
            if ($dokter) {
                return $dokter;
            }
        }

        return self::dokter(self::POLI_LABORATORIUM);
    }

    /** Daftar pilihan TTD-E dokter penanggung jawab: dokter aktif poli tersebut. */
    public static function daftarDokter(int $poliId): \Illuminate\Support\Collection
    {
        return DB::table('rsmst_doctors')->where('poli_id', $poliId)->where('active_status', '1')->orderBy('dr_name')->get(['dr_id', 'dr_name']);
    }

    /**
     * Referensi FHIR Practitioner untuk dipakai sebagai ServiceRequest.performer.
     *
     * Mengembalikan array KOSONG bila PJ-nya tidak ada atau dr_uuid-nya belum
     * diisi — kondisi nyata, bukan teoretis: per 16/08/2026 dokter PJ radiologi
     * belum punya dr_uuid sementara PJ laboratorium sudah. Pemanggil yang menerima
     * array kosong sebaiknya tidak mengirim performer sama sekali, biar
     * ServiceRequestTrait memakai dokter pengirim sebagai pengganti.
     *
     * @return array{reference?: string, display?: string}
     */
    public static function practitionerRef(int $poliId): array
    {
        $dokter = self::dokter($poliId);
        $uuid = trim((string) ($dokter->dr_uuid ?? ''));

        if ($uuid === '') {
            return [];
        }

        return [
            'reference' => 'Practitioner/' . $uuid,
            'display' => (string) ($dokter->dr_name ?? ''),
        ];
    }
}
