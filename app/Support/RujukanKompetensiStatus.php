<?php

namespace App\Support;

/**
 * Apakah sebuah jalur Rujukan Kompetensi di satu kunjungan sudah membentuk rujukan di
 * SATUSEHAT. Dua jalur dalam satu kunjungan TIDAK boleh berjalan bersamaan (keputusan
 * user 2026-11-30): selama satu jalur aktif, kartu jalur lain disembunyikan dan
 * pengirimannya ditolak; setelah jalur itu dibatalkan, keduanya terbuka lagi.
 *
 *   - BPJS (SISRUTE, poli RS lain)  → node JSON `rujukanKompetensi`
 *   - FHIR (IGD/Ranap RS lain)      → node JSON `rujukanKompetensiFhir`
 *
 * Acuannya "sudah ada di SATUSEHAT", bukan "nomor rujukan sudah terbit": tugas rujukan
 * FHIR yang terkirim sudah masuk kotak masuk RS tujuan walau ServiceRequest-nya belum.
 */
final class RujukanKompetensiStatus
{
    /** Rujukan lewat BPJS: BPJS meneruskan ke SATUSEHAT dan nomornya terbit. */
    public static function rujukanPoliSudahAda($nodeRujukan): bool
    {
        return is_array($nodeRujukan) && filled($nodeRujukan['hasil']['noRujukanSatuSehat'] ?? '');
    }

    /** Rujukan FHIR: tugas rujukan terkirim, atau ServiceRequest / nomor rujukan sudah terbentuk. */
    public static function rujukanIgdRanapSudahAda($nodeRujukan): bool
    {
        if (!is_array($nodeRujukan)) {
            return false;
        }

        return filled($nodeRujukan['taskApprovalId'] ?? '')
            || filled($nodeRujukan['hasil']['serviceRequestId'] ?? '')
            || filled($nodeRujukan['hasil']['noRujukanSatuSehat'] ?? '');
    }
}
