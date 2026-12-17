<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Support\RacikanEresep;

/**
 * Salinan Resep PRB — dibawa pasien rujuk balik ke puskesmas/klinik sebagai acuan dokter FKTP.
 * Beda dari "Copy Resep" di Rekam Medis, yang menyalin resep lama ke kunjungan baru.
 */
new class extends Component {
    use EmrRJTrait;

    #[On('cetak-salinan-resep-prb-rj.open')]
    public function open(int $rjNo): mixed
    {
        $hdr = DB::selectOne(
            "
            SELECT
                a.rj_no,
                TO_CHAR(a.rj_date, 'DD/MM/YYYY HH24:MI:SS') AS rj_date,
                a.rj_status,
                a.nobooking,
                a.reg_no,
                b.reg_name,
                b.address,
                b.sex,
                b.birth_place,
                TO_CHAR(b.birth_date, 'DD/MM/YYYY') AS birth_date,
                a.vno_sep,
                c.dr_name,
                d.poli_desc
            FROM  rstxn_rjhdrs  a
            JOIN  rsmst_pasiens b ON b.reg_no = a.reg_no
            LEFT JOIN rsmst_doctors c ON c.dr_id = a.dr_id
            LEFT JOIN rsmst_polis d ON d.poli_id = a.poli_id
            WHERE a.rj_no = :rjno
            ",
            ['rjno' => $rjNo],
        );

        if (!$hdr) {
            $this->dispatch('toast', type: 'error', message: 'Data Rawat Jalan tidak ditemukan.');
            return null;
        }

        if (in_array($hdr->rj_status, ['A', 'F'], true)) {
            $this->dispatch('toast', type: 'warning', message: 'Salinan Resep PRB dicetak setelah kasir memposting transaksi.');
            return null;
        }

        $dataDaftarPoliRJ = $this->findDataRJ($rjNo) ?? [];
        if (empty($dataDaftarPoliRJ['statusPRB']['penanggungJawab']['statusPRB'])) {
            $this->dispatch('toast', type: 'warning', message: 'Status PRB belum dinyalakan dokter di E-Resep.');
            return null;
        }

        $obatList = $this->obatDiserahkan($rjNo);
        $racikanList = DB::table('rstxn_rjobatracikans')
            ->where('rj_no', $rjNo)
            ->orderBy('no_racikan')
            ->orderBy('rjobat_dtl')
            ->select(['no_racikan', 'product_name', 'dosis', 'qty', 'rj_takar', 'catatan', 'catatan_khusus'])
            ->get()
            ->groupBy('no_racikan');

        if ($obatList->isEmpty() && $racikanList->isEmpty()) {
            $this->dispatch('toast', type: 'info', message: 'Tidak ada obat untuk kunjungan ini.');
            return null;
        }

        $data = [
            'regNo' => $hdr->reg_no,
            'regName' => $hdr->reg_name,
            'address' => $hdr->address,
            'sex' => $hdr->sex,
            'birthPlace' => $hdr->birth_place,
            'birthDate' => $hdr->birth_date ?? '-',
            'umur' => $this->umurPasien($hdr->birth_date),
            'rjDate' => $hdr->rj_date ?? '-',
            'noBooking' => $hdr->nobooking,
            'vnoSep' => $hdr->vno_sep,
            'drName' => $hdr->dr_name ?? '-',
            'poliName' => $hdr->poli_desc ?? '-',
            'obatList' => $obatList,
            'racikanList' => $racikanList,
            'tglCetak' => Carbon::now(config('app.timezone'))->format('d/m/Y'),
        ];

        $pdf = Pdf::loadView('pages.components.modul-dokumen.rj.salinan-resep-prb.cetak-salinan-resep-prb-rj-print', ['data' => $data])->setPaper('A4');

        return response()->streamDownload(fn() => print $pdf->output(), 'salinan-resep-prb-' . ($hdr->reg_no ?? $rjNo) . '.pdf', ['Content-Type' => 'application/pdf']);
    }

    /** Obat yang diserahkan apotek; bahan yang diambil dari racikan dilewati karena tercetak di racikannya. */
    private function obatDiserahkan(int $rjNo): \Illuminate\Support\Collection
    {
        $query = DB::table('rstxn_rjobats as a')
            ->join('immst_products as b', 'b.product_id', '=', 'a.product_id')
            ->where('a.rj_no', $rjNo)
            ->orderBy('a.rjobat_dtl')
            ->select(['b.product_name', 'a.qty', 'a.rj_carapakai', 'a.rj_kapsul', 'a.rj_takar', 'a.rj_ket']);

        if (RacikanEresep::strukturSiap('rstxn_rjobatracikans', 'admin_rjobat_dtl')) {
            $query->whereNotExists(
                fn($subQuery) => $subQuery
                    ->selectRaw('1')
                    ->from('rstxn_rjobatracikans as c')
                    ->whereColumn('c.rj_no', 'a.rj_no')
                    ->whereColumn('c.admin_rjobat_dtl', 'a.rjobat_dtl'),
            );
        }

        return $query->get();
    }

    private function umurPasien(?string $tglLahir): string
    {
        if (empty($tglLahir)) {
            return '-';
        }

        $selisih = Carbon::createFromFormat('d/m/Y', $tglLahir)->diff(now());

        return "{$selisih->y} Thn {$selisih->m} Bln {$selisih->d} Hr";
    }
};
?>

<div></div>
