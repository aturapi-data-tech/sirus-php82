<?php

namespace App\Support;

/**
 * WARNA JENIS KLAIM di cetakan (e-resep, kwitansi, salinan resep) — satu aturan untuk semua cetakan:
 *   HIJAU (text-brand-green) = BPJS, termasuk KRONIS (obat kronis = tanggungan BPJS) & PRB;
 *   MERAH (text-red-600)     = selain itu (umum, asuransi lain berstatus UMUM, dokel).
 *
 * Patokan = rsmst_klaimtypes.klaim_status, bukan klaim_id (JM/JK/PB/JS… semuanya BPJS).
 */
final class WarnaKlaimCetak
{
    public const STATUS_BPJS = ['BPJS', 'KRONIS'];

    public static function kelasTeks(?string $klaimStatus): string
    {
        return self::bpjs($klaimStatus) ? 'text-brand-green' : 'text-red-600';
    }

    public static function bpjs(?string $klaimStatus): bool
    {
        return in_array(strtoupper(trim((string) $klaimStatus)), self::STATUS_BPJS, true);
    }
}
