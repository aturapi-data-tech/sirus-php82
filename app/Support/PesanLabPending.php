<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Pesan toast saat kasir/transfer tertahan karena pemeriksaan Laboratorium
 * kunjungan ini masih berstatus `P` (terdaftar, belum diproses petugas Lab).
 *
 * Pesan lama hanya "Hasil Laborat belum selesai ..." sehingga kasir tidak tahu
 * pemeriksaan yang mana dan sejak kapan. Di sini tiap nomor checkup dirangkai
 * dengan tanggal pemeriksaan, status lab, dan item pemeriksaannya.
 *
 * Isi berupa HTML (toastr tidak meng-escape) — semua nilai dari DB lewat e().
 */
final class PesanLabPending
{
    /** Item yang ditampilkan per checkup; sisanya diringkas "+N lainnya". */
    private const MAKS_ITEM = 3;

    public const OPSI_TOAST = ['timeOut' => 20000, 'extendedTimeOut' => 8000];

    /** Arti `lbtxn_checkuphdrs.checkup_status` (lihat docs/laborat-modul.md). */
    private const LABEL_STATUS = [
        'P' => 'Terdaftar — belum diproses petugas Lab',
        'C' => 'Input hasil',
        'H' => 'Selesai',
        'F' => 'Dibatalkan',
    ];

    /**
     * @param  string  $sumber  'RJ' | 'UGD' | 'RI' (= lbtxn_checkuphdrs.status_rjri)
     * @param  int|string  $refNo  rj_no / rihdr_no kunjungan induk
     * @param  string  $akibat  mis. "Pembayaran tidak bisa diproses."
     */
    public static function rangkai(string $sumber, int|string $refNo, string $akibat): string
    {
        $baris = ['<b>Hasil Laborat belum selesai. ' . e($akibat) . '</b>'];

        $daftar = self::rincianLab($sumber, $refNo);

        foreach ($daftar as $lab) {
            $baris[] = '• <b>Lab No. ' . e($lab['checkup_no']) . '</b>'
                . ($lab['tanggal'] ? ' — tgl periksa ' . e($lab['tanggal']) : '')
                . '<br>&nbsp;&nbsp;Status: ' . e($lab['status'])
                . ($lab['item'] !== '' ? '<br>&nbsp;&nbsp;Pemeriksaan: ' . e($lab['item']) : '');
        }

        $baris[] = 'Hubungi petugas <b>Laboratorium</b> untuk memproses atau membatalkan pemeriksaan tersebut, lalu ulangi proses ini.';

        return implode('<br>', $baris);
    }

    /** @return array<int,array{checkup_no:string,tanggal:?string,status:string,item:string}> */
    private static function rincianLab(string $sumber, int|string $refNo): array
    {
        $header = DB::table('lbtxn_checkuphdrs')
            ->select(
                'checkup_no',
                'checkup_status',
                DB::raw("to_char(checkup_date,'dd/mm/yyyy hh24:mi') as tanggal"),
            )
            ->where('status_rjri', $sumber)
            ->where('checkup_status', 'P')
            ->where('ref_no', $refNo)
            ->orderBy('checkup_no')
            ->get();

        if ($header->isEmpty()) {
            return [];
        }

        $itemPerCheckup = DB::table('lbtxn_checkupdtls as d')
            ->leftJoin('lbmst_clabitems as i', 'i.clabitem_id', '=', 'd.clabitem_id')
            ->select('d.checkup_no', 'i.clabitem_desc')
            ->whereIn('d.checkup_no', $header->pluck('checkup_no')->all())
            ->orderBy('d.checkup_dtl')
            ->get()
            ->groupBy(fn($item) => (string) $item->checkup_no);

        return $header->map(function ($lab) use ($itemPerCheckup) {
            $daftar = ($itemPerCheckup[(string) $lab->checkup_no] ?? collect())
                ->pluck('clabitem_desc')
                ->filter()
                ->values();

            $item = $daftar->take(self::MAKS_ITEM)->implode(', ');
            if ($daftar->count() > self::MAKS_ITEM) {
                $item .= ' +' . ($daftar->count() - self::MAKS_ITEM) . ' lainnya';
            }

            return [
                'checkup_no' => (string) $lab->checkup_no,
                'tanggal' => $lab->tanggal,
                'status' => self::LABEL_STATUS[$lab->checkup_status] ?? (string) $lab->checkup_status,
                'item' => $item,
            ];
        })->all();
    }
}
