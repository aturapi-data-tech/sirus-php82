<?php

namespace App\Support\Casemix;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * GABUNG BERKAS MASSAL — BERKAS BPJS RAWAT INAP, satu bulan PULANG. Mesin prosesnya di GabungMassalLatar.
 *
 * Isi tiap PDF sama dengan tombol "Gabung jadi 1 PDF" di modal Berkas BPJS RI: semua slot yang sudah ada
 * berkasnya, urut slot. Proses massal tidak men-generate apa pun; kunjungan tanpa berkas hanya
 * tercatat di daftar.csv.
 *
 * Saringannya sama dengan Daftar Bulanan RI: bulan PULANG (exit_date), status, dan klaim.
 */
final class GabungBpjsRiMassal
{
    public const JENIS = 'bpjs-ri';

    public static function status(string $periode): ?array
    {
        return GabungMassalLatar::status(self::JENIS, $periode);
    }

    /** @return string|null pesan error, null bila berhasil dimulai */
    public static function mulai(string $bulan, string $klaim, string $riStatus, string $oleh): ?string
    {
        return GabungMassalLatar::mulai(
            self::JENIS,
            $bulan,
            'casemix:gabung-berkas-bpjs',
            ['ri', $bulan, '--klaim=' . $klaim, '--status=' . $riStatus, '--oleh=' . $oleh],
            self::catatan($klaim, $riStatus, $oleh),
        );
    }

    private static function catatan(string $klaim, string $riStatus, string $oleh): array
    {
        return [
            'klaim' => $klaim, 'riStatus' => $riStatus, 'oleh' => $oleh,
            'saringan' => 'klaim ' . ($klaim !== '' ? $klaim : 'semua') . ', status ' . ($riStatus !== '' ? $riStatus : 'semua'),
        ];
    }

    /** Dipanggil dari artisan command (proses latar). */
    public static function jalankan(string $bulan, string $klaim, string $riStatus, string $oleh, ?callable $lapor = null): array
    {
        return GabungMassalLatar::jalankan(
            jenis: self::JENIS,
            bulan: $bulan,
            catatan: self::catatan($klaim, $riStatus, $oleh),
            ambilKunjungan: function () use ($bulan, $klaim, $riStatus) {
                $awal = Carbon::createFromFormat('!m/Y', $bulan)->startOfMonth();
                return DB::table('rstxn_rihdrs as h')
                    ->leftJoin('rsmst_pasiens as p', 'p.reg_no', '=', 'h.reg_no')
                    ->leftJoin('rsmst_klaimtypes as k', 'k.klaim_id', '=', 'h.klaim_id')
                    ->whereBetween('h.exit_date', [$awal, (clone $awal)->endOfMonth()])
                    ->when($riStatus !== '', fn($query) => $query->where(DB::raw("NVL(h.ri_status, 'A')"), $riStatus))
                    // Arti BPJS / UMUM sama dengan filter Klaim di daftar bulanan (JM = JKN Mobile dianggap BPJS).
                    ->when($klaim === 'BPJS', fn($query) => $query->whereRaw("(k.klaim_status = 'BPJS' OR h.klaim_id = 'JM')"))
                    ->when($klaim === 'UMUM', fn($query) => $query->whereRaw("((k.klaim_status != 'BPJS' OR k.klaim_status IS NULL) AND h.klaim_id != 'JM')"))
                    ->select([
                        'h.rihdr_no', 'h.nobooking', 'h.reg_no', 'p.reg_name', 'h.vno_sep', 'k.klaim_desc',
                        DB::raw("to_char(h.exit_date,'dd/mm/yyyy') as tgl"),
                        DB::raw("to_char(h.exit_date,'ddmmyyyyhh24miss') as waktu_kunjungan"),
                    ])
                    ->orderBy('h.exit_date')
                    ->orderBy('h.rihdr_no')
                    ->get();
            },
            ambilBerkas: fn(object $row) => DB::table('rstxn_riuploadbpjses')
                ->where('rihdr_no', (int) $row->rihdr_no)
                ->whereNotNull('uploadbpjs')
                ->orderBy('seq_file')
                ->pluck('uploadbpjs'),
            kolomDaftar: [
                'Tgl Pulang' => fn(object $row) => $row->tgl,
                'No Pelayanan' => fn(object $row) => $row->nobooking,
                'No RM' => fn(object $row) => $row->reg_no,
                'Nama Pasien' => fn(object $row) => $row->reg_name,
                'Klaim' => fn(object $row) => $row->klaim_desc,
                'No SEP' => fn(object $row) => $row->vno_sep,
            ],
            akhiranPdf: '',
            pesanTanpaBerkas: 'Belum ada berkas BPJS (dilewati)',
            namaZip: 'Berkas-BPJS-RI-' . GabungMassalLatar::kodePeriode($bulan) . ($klaim === 'BPJS' ? '' : '-' . ($klaim ?: 'SEMUA')) . '.zip',
            lapor: $lapor,
        );
    }
}
