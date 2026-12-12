<?php

namespace App\Support\Keuangan;

use Illuminate\Support\Facades\DB;

/**
 * Riwayat pembayaran SATU nota hutang supplier — satu sumber untuk Pembayaran Hutang PBF/Non-Medis
 * (jendela Riwayat + modal proses) dan tab Pembayaran di Penerimaan Medis/Non-Medis.
 *
 * Baris = imtxn_receivepayments[non] (sumber "titipan"/sisa hutang), terbaru di atas. Akun kas, shift,
 * dan no kas keluar diambil dari pasangannya: cashoutdtls rcv_no sama + cashout_date = rcvp_date (detik
 * sama), karena receivepayments tidak menyimpan cashout_no. Pembayaran lama tanpa pasangan tetap tampil
 * dengan akun "-". Pembayaran dari Saldo DP ditandai accName 'Saldo DP' (acc_id kas diabaikan).
 *
 * Hak hapus (bolehHapus) TIDAK dihitung di sini — itu urusan layar Pembayaran Hutang.
 * Nama tabel ditulis literal per jenis (keputusan user: auditor membaca SELECT dengan jelas).
 */
final class RiwayatBayarHutang
{
    /**
     * @param  string  $jenis  SaldoDpSupplier::JENIS_PBF | SaldoDpSupplier::JENIS_NON_MEDIS
     * @return array<int, array{id:int, tgl:string, nominal:int, petugas:string, cashoutNo:string, shift:string,
     *               accId:string, accName:string, keterangan:string, notaSekas:array<int,string>, angsuranAwal:bool}>
     */
    public static function nota(string $jenis, string $rcvNo): array
    {
        if ($jenis === SaldoDpSupplier::JENIS_NON_MEDIS) {
            $bayar = DB::table('imtxn_receivepaymentsnon as p')
                ->leftJoin('immst_employers as e', 'p.emp_id', '=', 'e.emp_id')
                ->select(['p.rcvp_no', 'p.rcvp_value', DB::raw("to_char(p.rcvp_date,'dd/mm/yyyy hh24:mi:ss') as tgl"), 'e.emp_name'])
                ->where('p.rcv_no', $rcvNo)
                ->orderByDesc('p.rcvp_date')
                ->orderByDesc('p.rcvp_no')
                ->get();

            $cashout = DB::table('imtxn_cashoutdtlsnon as d')
                ->join('imtxn_cashouthdrsnon as h', 'h.cashout_no', '=', 'd.cashout_no')
                ->leftJoin('acmst_accounts as a', 'a.acc_id', '=', 'h.acc_id')
                ->select([
                    DB::raw("to_char(h.cashout_date,'dd/mm/yyyy hh24:mi:ss') as tgl"),
                    'h.cashout_no', 'h.shift', 'h.acc_id', 'a.acc_name', 'h.cashout_desc',
                    DB::raw('NVL(h.cashout_value_topup,0) as nilai_dp'),
                ])
                ->where('d.rcv_no', $rcvNo)
                ->get()
                ->groupBy('tgl');

            $notaSekas = DB::table('imtxn_cashoutdtlsnon')
                ->whereIn('cashout_no', $cashout->flatten()->pluck('cashout_no')->unique()->all() ?: [-1])
                ->get(['cashout_no', 'rcv_no']);
        } else {
            $bayar = DB::table('imtxn_receivepayments as p')
                ->leftJoin('immst_employers as e', 'p.emp_id', '=', 'e.emp_id')
                ->select(['p.rcvp_no', 'p.rcvp_value', DB::raw("to_char(p.rcvp_date,'dd/mm/yyyy hh24:mi:ss') as tgl"), 'e.emp_name'])
                ->where('p.rcv_no', $rcvNo)
                ->orderByDesc('p.rcvp_date')
                ->orderByDesc('p.rcvp_no')
                ->get();

            $cashout = DB::table('imtxn_cashoutdtls as d')
                ->join('imtxn_cashouthdrs as h', 'h.cashout_no', '=', 'd.cashout_no')
                ->leftJoin('acmst_accounts as a', 'a.acc_id', '=', 'h.acc_id')
                ->select([
                    DB::raw("to_char(h.cashout_date,'dd/mm/yyyy hh24:mi:ss') as tgl"),
                    'h.cashout_no', 'h.shift', 'h.acc_id', 'a.acc_name', 'h.cashout_desc',
                    DB::raw('NVL(h.cashout_value_topup,0) as nilai_dp'),
                ])
                ->where('d.rcv_no', $rcvNo)
                ->get()
                ->groupBy('tgl');

            $notaSekas = DB::table('imtxn_cashoutdtls')
                ->whereIn('cashout_no', $cashout->flatten()->pluck('cashout_no')->unique()->all() ?: [-1])
                ->get(['cashout_no', 'rcv_no']);
        }

        // Nota lain yang ikut ditutup kas keluar yang sama — untuk pesan konfirmasi hapus.
        $notaSekas = $notaSekas
            ->groupBy('cashout_no')
            ->map(fn ($baris) => $baris->pluck('rcv_no')->map(fn ($no) => (string) $no)->unique()->values()->all());

        return $bayar->map(function ($row) use ($cashout, $notaSekas) {
            $pasangan = $cashout->get($row->tgl)?->first();
            $cashoutNo = (string) ($pasangan->cashout_no ?? '');
            $pakaiDp = (float) ($pasangan->nilai_dp ?? 0) > 0;
            $keterangan = (string) ($pasangan->cashout_desc ?? '');

            return [
                'id'           => (int) $row->rcvp_no,
                'tgl'          => (string) $row->tgl,
                'nominal'      => (int) round((float) $row->rcvp_value),
                'petugas'      => (string) ($row->emp_name ?? ''),
                'cashoutNo'    => $cashoutNo,
                'shift'        => (string) ($pasangan->shift ?? ''),
                'accId'        => $pakaiDp ? '' : (string) ($pasangan->acc_id ?? ''),
                'accName'      => $pakaiDp ? 'Saldo DP' : (string) ($pasangan->acc_name ?? ''),
                'keterangan'   => $keterangan,
                'notaSekas'    => $cashoutNo !== '' ? ($notaSekas[$cashoutNo] ?? []) : [],
                'angsuranAwal' => str_starts_with($keterangan, 'Angsuran Awal'),
            ];
        })->all();
    }
}
