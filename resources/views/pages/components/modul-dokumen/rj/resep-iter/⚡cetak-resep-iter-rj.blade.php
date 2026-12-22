<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Support\ResepIter;
use App\Support\TtdUser;

new class extends Component {
    use EmrRJTrait;

    #[On('cetak-resep-iter-rj.open')]
    public function open(int $rjNo): mixed
    {
        $hdr = DB::selectOne(
            "
            SELECT
                a.rj_no,
                TO_CHAR(a.rj_date, 'DD/MM/YYYY HH24:MI:SS') AS rj_date,
                a.nobooking,
                a.reg_no,
                b.reg_name,
                b.address,
                b.sex,
                b.birth_place,
                TO_CHAR(b.birth_date, 'DD/MM/YYYY') AS birth_date,
                a.dr_id,
                a.klaim_id,
                a.poli_id,
                a.vno_sep
            FROM  rstxn_rjhdrs  a
            JOIN  rsmst_pasiens b ON b.reg_no = a.reg_no
            WHERE a.rj_no = :rjno
            ",
            ['rjno' => $rjNo],
        );

        if (!$hdr) {
            $this->dispatch('toast', type: 'error', message: 'Data Rawat Jalan tidak ditemukan.');
            return null;
        }

        // Kunjungan ulangan: obat & jumlah iter dibaca dari resep ASLI.
        $statusUlangan = ResepIter::statusUlangan($rjNo);
        $rjNoResep = $statusUlangan['rjNoAsal'] ?? $rjNo;
        $ulanganKe = $statusUlangan['ulanganKe'] ?? 0;

        $obatIter = DB::table('rstxn_rjobats as a')
            ->join('immst_products as b', 'b.product_id', '=', 'a.product_id')
            ->where('a.rj_no', $rjNoResep)
            ->where('a.status_iter', 'Y')
            ->orderBy('a.rjobat_dtl')
            ->select([
                'a.product_id',
                'b.product_name',
                'a.qty',
                'a.iter_qty',
                'a.rj_carapakai',
                'a.rj_kapsul',
                'a.rj_takar',
                'a.rj_ket',
            ])
            ->get();

        if ($statusUlangan) {
            // Jumlah mengikuti yang diserahkan di kunjungan ini (apotek boleh mengoreksinya).
            $jumlahDiserahkan = DB::table('rstxn_rjobats')->where('rj_no', $rjNo)->pluck('qty', 'product_id');

            $obatIter->each(fn($row) => $row->qty = $jumlahDiserahkan[$row->product_id] ?? $row->qty);
        }

        if ($obatIter->isEmpty()) {
            $this->dispatch('toast', type: 'info', message: 'Tidak ada obat iter untuk kunjungan ini.');
            return null;
        }

        $drName = DB::table('rsmst_doctors')->where('dr_id', $hdr->dr_id ?? '')->value('dr_name') ?? ($hdr->dr_id ?? '-');
        $poliDesc = DB::table('rsmst_polis')->where('poli_id', $hdr->poli_id ?? '')->value('poli_desc') ?? '-';

        // Umur dihitung ulang dari birth_date (kolom thn/bln/hari snapshot, jangan dipakai)
        $umurLabel = '-';
        if (!empty($hdr->birth_date)) {
            try {
                $diff = Carbon::createFromFormat('d/m/Y', $hdr->birth_date)->diff(now());
                $umurLabel = "{$diff->y} Thn {$diff->m} Bln {$diff->d} Hr";
            } catch (\Throwable $e) {
                $umurLabel = '-';
            }
        }

        // TTD apoteker = TTD-E Telaah Resep kunjungan INI. Kunjungan ulangan sengaja tidak memakai
        // telaah resep asal (penyerahnya bisa orang lain) → kosong, ditandatangani basah.
        $ttdTelaahResep = $this->findDataRJ($rjNo)['telaahResep']['penanggungJawab'] ?? [];

        $data = [
            'apotekerName'    => $ttdTelaahResep['userLog'] ?? null,
            'tglTelaahResep'  => substr($ttdTelaahResep['userLogDate'] ?? '', 0, 10),
            'ttdApotekerPath' => TtdUser::pathBerkasDariKode($ttdTelaahResep['userLogCode'] ?? null),
            'regNo'      => $hdr->reg_no,
            'regName'    => $hdr->reg_name,
            'address'    => $hdr->address,
            'sex'        => $hdr->sex,
            'birthPlace' => $hdr->birth_place,
            'birthDate'  => $hdr->birth_date ?? '-',
            'umur'       => $umurLabel,
            'rjNo'       => $rjNo,
            'rjDate'     => $hdr->rj_date ?? '-',
            'noBooking'  => $hdr->nobooking,
            'vnoSep'     => $hdr->vno_sep,
            'drName'     => $drName,
            'poliName'   => $poliDesc,
            'obat'       => $obatIter,
            'ulanganKe'  => $ulanganKe,
            'tglResepAsal' => $statusUlangan
                ? DB::table('rstxn_rjhdrs')->where('rj_no', $rjNoResep)->selectRaw("to_char(rj_date, 'dd/mm/yyyy') as tanggal")->value('tanggal')
                : null,
            'tglCetak'   => Carbon::now(config('app.timezone'))->translatedFormat('d/m/Y'),
            'jamCetak'   => Carbon::now(config('app.timezone'))->format('H:i'),
            'cetakOleh'  => auth()->user()->myuser_name ?? '-',
        ];

        $pdf = Pdf::loadView('pages.components.modul-dokumen.rj.resep-iter.cetak-resep-iter-rj-print', ['data' => $data])->setPaper('A4');

        $filename = 'resep-iter-' . ($hdr->reg_no ?? $rjNo) . '.pdf';

        return response()->streamDownload(fn() => print $pdf->output(), $filename, ['Content-Type' => 'application/pdf']);
    }
};
?>

<div></div>
