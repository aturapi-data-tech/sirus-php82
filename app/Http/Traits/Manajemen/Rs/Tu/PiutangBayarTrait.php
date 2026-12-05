<?php

namespace App\Http\Traits\Manajemen\Rs\Tu;

use Illuminate\Support\Facades\DB;

/**
 * Penulisan SATU pembayaran piutang per nota — dipakai bersama oleh modal Pembayaran Piutang
 * (per pasien, akun kas pilihan kasir) dan Pelunasan Klaim Bulanan BPJS (akun konfigurasi GRR).
 * Format baris sengaja sama dengan kasir/Forms: RJ/UGD rjc_desc 'PIUT reg_no / no', RI baris
 * rstxn_ripaymentpdtls + ri_titip bertambah. Dipanggil di dalam DB::transaction setelah baris
 * header dikunci. Komponen pemakai wajib memakai EmrRJTrait / EmrUGDTrait / EmrRITrait (log admin).
 */
trait PiutangBayarTrait
{
    protected function simpanBayarRj(int $rjNo, int $nominal, string $empId, string $tanggalDb, string $shift, bool $lunas, string $catatan, string $accId): void
    {
        $hdr = DB::table('rstxn_rjhdrs')->select('reg_no')->where('rj_no', $rjNo)->first();

        DB::table('rstxn_rjcashins')->insert([
            'acc_id' => $accId,
            'rjc_dtl' => DB::raw('rjcdtl_seq.nextval'),
            'rjc_date' => DB::raw($tanggalDb),
            // Format sengaja mengikuti kasir (reg_no / no_transaksi) + penanda PIUT,
            // rjc_desc VARCHAR2(100); isi ini ±24 karakter (reg_no ≤10, rj_no ≤6) — aman.
            'rjc_desc' => 'PIUT ' . ($hdr->reg_no ?? '') . ' / ' . $rjNo,
            'emp_id' => $empId,
            'rj_no' => $rjNo,
            'shift' => $shift,
            'rjc_nominal' => $nominal,
        ]);

        if ($lunas) {
            DB::table('rstxn_rjhdrs')->where('rj_no', $rjNo)->update([
                'txn_status' => 'L',
                'pay_date' => DB::raw($tanggalDb),
            ]);

            DB::table('rsmst_pasiens')->where('reg_no', $hdr->reg_no)->update(['lockstatus' => null]);
        }

        $this->appendAdminLogRJ($rjNo, $catatan);
    }

    protected function simpanBayarUgd(int $rjNo, int $nominal, string $empId, string $tanggalDb, string $shift, bool $lunas, string $catatan, string $accId): void
    {
        $hdr = DB::table('rstxn_ugdhdrs')->select('reg_no')->where('rj_no', $rjNo)->first();

        DB::table('rstxn_ugdcashins')->insert([
            'acc_id' => $accId,
            'rjc_dtl' => DB::raw('rjcdtl_seq.nextval'),
            'rjc_date' => DB::raw($tanggalDb),
            'rjc_desc' => 'PIUT ' . ($hdr->reg_no ?? '') . ' / ' . $rjNo,
            'emp_id' => $empId,
            'rj_no' => $rjNo,
            'shift' => $shift,
            'rjc_nominal' => $nominal,
        ]);

        if ($lunas) {
            DB::table('rstxn_ugdhdrs')->where('rj_no', $rjNo)->update([
                'txn_status' => 'L',
                'pay_date' => DB::raw($tanggalDb),
            ]);

            DB::table('rsmst_pasiens')->where('reg_no', $hdr->reg_no)->update(['lockstatus' => null]);
        }

        $this->appendAdminLogUGD($rjNo, $catatan);
    }

    protected function simpanBayarRi(int $riHdrNo, int $nominal, string $empId, string $tanggalDb, string $shift, bool $lunas, string $catatan, string $accId): void
    {
        DB::table('rstxn_ripaymentpdtls')->insert([
            'ripay_no' => DB::raw('ripayp_seq.nextval'),
            'ripay_date' => DB::raw($tanggalDb),
            'ripay_bayar' => $nominal,
            'rihdr_no' => $riHdrNo,
            'emp_id' => $empId,
            'acc_id' => $accId,
            'shift' => $shift,
        ]);

        // ri_titip = akumulasi uang yang sudah diterima (keputusan user).
        $ubah = ['ri_titip' => DB::raw('NVL(ri_titip,0) + ' . $nominal)];

        if ($lunas) {
            $ubah['status_pulang'] = 'L';
            $ubah['payment_date'] = DB::raw($tanggalDb);
        }

        DB::table('rstxn_rihdrs')->where('rihdr_no', $riHdrNo)->update($ubah);

        $this->appendAdminLogRI($riHdrNo, $catatan);
    }
}
