<?php

namespace App\Support\Casemix;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * GABUNG BERKAS MASSAL — KRONIS RAWAT JALAN, satu bulan. Mesin prosesnya di GabungMassalLatar.
 *
 * Berkas yang diambil HANYA yang sudah ada di Berkas Kronis (rstxn_rjuploadbpjses slot 300–399, hasil upload
 * maupun Generate di modal), untuk kedua model. Proses massal TIDAK men-generate apa pun dan tidak mengambil
 * slot BPJS lain; kunjungan tanpa berkas kronis dilewati (hanya tercatat di daftar.csv).
 */
final class GabungKronisRjMassal
{
    public const JENIS = 'kronis-rj';

    public static function status(string $periode): ?array
    {
        return GabungMassalLatar::status(self::JENIS, $periode);
    }

    /** @return string|null pesan error, null bila berhasil dimulai */
    public static function mulai(string $bulan, string $model, string $rjStatus, string $oleh): ?string
    {
        return GabungMassalLatar::mulai(
            self::JENIS,
            $bulan,
            'casemix:gabung-berkas-kronis-rj',
            [$bulan, '--model=' . $model, '--status=' . $rjStatus, '--oleh=' . $oleh],
            self::catatan($model, $rjStatus, $oleh),
        );
    }

    private static function catatan(string $model, string $rjStatus, string $oleh): array
    {
        return [
            'model' => $model, 'rjStatus' => $rjStatus, 'oleh' => $oleh,
            'saringan' => $model !== '' ? 'model ' . $model : '',
        ];
    }

    /** Dipanggil dari artisan command (proses latar). */
    public static function jalankan(string $bulan, string $model, string $rjStatus, string $oleh, ?callable $lapor = null): array
    {
        return GabungMassalLatar::jalankan(
            jenis: self::JENIS,
            bulan: $bulan,
            catatan: self::catatan($model, $rjStatus, $oleh),
            ambilKunjungan: function () use ($bulan, $model, $rjStatus) {
                $awal = Carbon::createFromFormat('!m/Y', $bulan)->startOfMonth();
                return DB::table('rstxn_rjhdrs as h')
                    ->leftJoin('rsmst_pasiens as p', 'p.reg_no', '=', 'h.reg_no')
                    ->leftJoin('rsmst_klaimtypes as k', 'k.klaim_id', '=', 'h.klaim_id')
                    ->whereBetween('h.rj_date', [$awal, (clone $awal)->endOfMonth()])
                    ->whereRaw($model === 'BARU' ? KronisRj::SYARAT_BARU : ($model === 'LAMA' ? KronisRj::SYARAT_LAMA : KronisRj::syaratSemua()))
                    ->when($rjStatus !== '', fn($query) => $query->where('h.rj_status', $rjStatus))
                    ->select([
                        'h.rj_no', 'h.reg_no', 'p.reg_name', 'h.vno_sep', 'h.klaim_id',
                        DB::raw("to_char(h.rj_date,'dd/mm/yyyy') as tgl"),
                        DB::raw("to_char(h.rj_date,'ddmmyyyyhh24miss') as waktu_kunjungan"),
                        DB::raw('CASE WHEN ' . KronisRj::SYARAT_LAMA . " THEN 'LAMA' ELSE 'BARU' END as model_kronis"),
                    ])
                    ->orderBy('h.rj_date')
                    ->orderBy('h.rj_no')
                    ->get();
            },
            ambilBerkas: fn(object $row) => DB::table('rstxn_rjuploadbpjses')
                ->where('rj_no', (int) $row->rj_no)
                ->whereBetween('seq_file', [KronisRj::SLOT_KRONIS_AWAL, KronisRj::SLOT_KRONIS_AKHIR])
                ->orderBy('seq_file')
                ->pluck('uploadbpjs'),
            kolomDaftar: [
                'No RJ' => fn(object $row) => (int) $row->rj_no,
                'Tgl Kunjungan' => fn(object $row) => $row->tgl,
                'No RM' => fn(object $row) => $row->reg_no,
                'Nama Pasien' => fn(object $row) => $row->reg_name,
                'Model' => fn(object $row) => $row->model_kronis,
                'Klaim' => fn(object $row) => $row->klaim_id,
                'No SEP' => fn(object $row) => $row->vno_sep,
            ],
            akhiranPdf: '-KRONIS',
            pesanTanpaBerkas: 'Belum ada berkas kronis (dilewati)',
            namaZip: 'Berkas-Kronis-RJ-' . GabungMassalLatar::kodePeriode($bulan) . ($model !== '' ? '-' . $model : '') . '.zip',
            lapor: $lapor,
        );
    }
}
