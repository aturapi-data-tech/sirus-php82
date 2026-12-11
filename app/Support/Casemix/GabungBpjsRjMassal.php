<?php

namespace App\Support\Casemix;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * GABUNG BERKAS MASSAL — BERKAS BPJS RAWAT JALAN, satu bulan. Mesin prosesnya di GabungMassalLatar.
 *
 * Isi tiap PDF sama dengan tombol "Gabung jadi 1 PDF" di modal Berkas BPJS RJ: semua slot yang sudah ada
 * berkasnya, urut slot. Slot 300–399 (Berkas Kronis) TIDAK ikut — punya gabungan sendiri di tab Obat Kronis. Proses massal tidak men-generate apa pun; kunjungan tanpa berkas hanya
 * tercatat di daftar.csv.
 *
 * Saringannya sama dengan Daftar Bulanan RJ: bulan kunjungan, status, dan klaim.
 */
final class GabungBpjsRjMassal
{
    public const JENIS = 'bpjs-rj';

    public static function status(string $periode): ?array
    {
        return GabungMassalLatar::status(self::JENIS, $periode);
    }

    /** @return string|null pesan error, null bila berhasil dimulai */
    public static function mulai(string $bulan, string $klaim, string $rjStatus, string $oleh): ?string
    {
        return GabungMassalLatar::mulai(
            self::JENIS,
            $bulan,
            'casemix:gabung-berkas-bpjs',
            ['rj', $bulan, '--klaim=' . $klaim, '--status=' . $rjStatus, '--oleh=' . $oleh],
            self::catatan($klaim, $rjStatus, $oleh),
        );
    }

    private static function catatan(string $klaim, string $rjStatus, string $oleh): array
    {
        return [
            'klaim' => $klaim, 'rjStatus' => $rjStatus, 'oleh' => $oleh,
            'saringan' => 'klaim ' . ($klaim !== '' ? $klaim : 'semua') . ', status ' . ($rjStatus !== '' ? $rjStatus : 'semua'),
        ];
    }

    /** Dipanggil dari artisan command (proses latar). */
    public static function jalankan(string $bulan, string $klaim, string $rjStatus, string $oleh, ?callable $lapor = null): array
    {
        return GabungMassalLatar::jalankan(
            jenis: self::JENIS,
            bulan: $bulan,
            catatan: self::catatan($klaim, $rjStatus, $oleh),
            ambilKunjungan: function () use ($bulan, $klaim, $rjStatus) {
                $awal = Carbon::createFromFormat('!m/Y', $bulan)->startOfMonth();
                return DB::table('rstxn_rjhdrs as h')
                    ->leftJoin('rsmst_pasiens as p', 'p.reg_no', '=', 'h.reg_no')
                    ->leftJoin('rsmst_klaimtypes as k', 'k.klaim_id', '=', 'h.klaim_id')
                    ->whereBetween('h.rj_date', [$awal, (clone $awal)->endOfMonth()])
                    ->when($rjStatus !== '', fn($query) => $query->where(DB::raw("NVL(h.rj_status, 'A')"), $rjStatus))
                    // Arti BPJS / UMUM sama dengan filter Klaim di daftar bulanan (JM = JKN Mobile dianggap BPJS).
                    ->when($klaim === 'BPJS', fn($query) => $query->whereRaw("(k.klaim_status = 'BPJS' OR h.klaim_id = 'JM')"))
                    ->when($klaim === 'UMUM', fn($query) => $query->whereRaw("((k.klaim_status != 'BPJS' OR k.klaim_status IS NULL) AND h.klaim_id != 'JM')"))
                    ->select([
                        'h.rj_no', 'h.nobooking', 'h.reg_no', 'p.reg_name', 'h.vno_sep', 'k.klaim_desc',
                        DB::raw("to_char(h.rj_date,'dd/mm/yyyy') as tgl"),
                        DB::raw("to_char(h.rj_date,'ddmmyyyyhh24miss') as waktu_kunjungan"),
                    ])
                    ->orderBy('h.rj_date')
                    ->orderBy('h.rj_no')
                    ->get();
            },
            ambilBerkas: fn(object $row) => DB::table('rstxn_rjuploadbpjses')
                ->where('rj_no', (int) $row->rj_no)
                ->whereNotNull('uploadbpjs')
                ->whereNotBetween('seq_file', [KronisRj::SLOT_KRONIS_AWAL, KronisRj::SLOT_KRONIS_AKHIR])
                ->orderBy('seq_file')
                ->pluck('uploadbpjs'),
            kolomDaftar: [
                'Tgl Kunjungan' => fn(object $row) => $row->tgl,
                'No Pelayanan' => fn(object $row) => $row->nobooking,
                'No RM' => fn(object $row) => $row->reg_no,
                'Nama Pasien' => fn(object $row) => $row->reg_name,
                'Klaim' => fn(object $row) => $row->klaim_desc,
                'No SEP' => fn(object $row) => $row->vno_sep,
            ],
            akhiranPdf: '',
            pesanTanpaBerkas: 'Belum ada berkas BPJS (dilewati)',
            namaZip: 'Berkas-BPJS-RJ-' . GabungMassalLatar::kodePeriode($bulan) . ($klaim === 'BPJS' ? '' : '-' . ($klaim ?: 'SEMUA')) . '.zip',
            lapor: $lapor,
        );
    }
}
