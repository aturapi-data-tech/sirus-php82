<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Support\KamarOperasiTarif;

new class extends Component {
    use EmrRITrait;

    #[On('cetak-kwitansi-ri-detail.open')]
    public function open(int $riHdrNo): mixed
    {
        $hdr = DB::selectOne(
            "
            SELECT
                a.rihdr_no,
                a.reg_no,
                b.reg_name,
                b.address,
                b.sex,
                b.birth_place,
                TO_CHAR(b.birth_date, 'DD/MM/YYYY') AS birth_date,
                a.nobooking,
                TO_CHAR(a.entry_date, 'DD/MM/YYYY HH24:MI:SS') AS entry_date,
                TO_CHAR(a.exit_date,  'DD/MM/YYYY HH24:MI:SS') AS exit_date,
                a.emp_id,
                a.ri_diskon,
                a.klaim_id,
                a.dr_id,
                a.vno_sep,
                a.status_pulang,
                a.ri_status,
                a.out_no,
                o.out_desc
            FROM  rstxn_rihdrs  a
            JOIN  rsmst_pasiens b ON b.reg_no = a.reg_no
            LEFT JOIN rsmst_outs o ON o.out_no = a.out_no
            WHERE a.rihdr_no = :rihdr
            ",
            ['rihdr' => $riHdrNo],
        );

        if (!$hdr) {
            $this->dispatch('toast', type: 'error', message: 'Data RI tidak ditemukan.');
            return null;
        }

        $costs = $this->calculateRICosts($riHdrNo);

        // ─── Section A: transfer kamar ───
        $trfrooms = DB::table('rsmst_trfrooms as t')
            ->leftJoin('rsmst_rooms as r', 'r.room_id', '=', 't.room_id')
            ->leftJoin('rsmst_bangsals as b', 'b.bangsal_id', '=', 'r.bangsal_id')
            ->where('t.rihdr_no', $riHdrNo)
            ->orderBy('t.trfr_no')
            ->select(
                'b.bangsal_name', 'r.room_name', 't.bed_no', 't.room_price', 't.day',
                DB::raw("TO_CHAR(t.start_date, 'DD/MM/YYYY HH24:MI') AS start_date"),
                DB::raw("TO_CHAR(t.end_date,   'DD/MM/YYYY HH24:MI') AS end_date"),
                DB::raw("ROUND(NVL(t.day, NVL(t.end_date, sysdate+1) - NVL(t.start_date, sysdate))) AS effective_day"),
            )
            ->get()
            ->map(function ($kamar) {
                $days  = (int) ($kamar->effective_day ?? 0);
                $price = (int) ($kamar->room_price ?? 0);
                $room  = $kamar->room_name ?? '-';
                return (object) [
                    'start_date'   => $kamar->start_date,
                    'end_date'     => $kamar->end_date,
                    'room_label'   => $room,
                    'day'          => $days,
                    'room_price'   => $price,
                    'room_total'   => $price * $days,
                ];
            });

        // ─── Section B per-item ───
        // Pola: tiap entry {desc, qty (nullable), nominal}
        $bItems = collect();

        // KONSUL per dokter
        $konsulGrp = DB::table('rstxn_rikonsuls as k')
            ->leftJoin('rsmst_doctors as d', 'd.dr_id', '=', 'k.dr_id')
            ->where('k.rihdr_no', $riHdrNo)
            ->selectRaw('k.dr_id, d.dr_name, COUNT(*) as qty, SUM(NVL(k.konsul_price,0)) as total')
            ->groupBy('k.dr_id', 'd.dr_name')
            ->orderBy('d.dr_name')
            ->get();
        foreach ($konsulGrp as $grup) {
            $bItems->push((object) [
                'desc'  => 'KONSUL - ' . ($grup->dr_name ?: $grup->dr_id),
                'qty'   => (int) $grup->qty,
                'total' => (int) $grup->total,
            ]);
        }

        // VISITE per dokter
        $visitGrp = DB::table('rstxn_rivisits as v')
            ->leftJoin('rsmst_doctors as d', 'd.dr_id', '=', 'v.dr_id')
            ->where('v.rihdr_no', $riHdrNo)
            ->selectRaw('v.dr_id, d.dr_name, COUNT(*) as qty, SUM(NVL(v.visit_price,0)) as total')
            ->groupBy('v.dr_id', 'd.dr_name')
            ->orderBy('d.dr_name')
            ->get();
        foreach ($visitGrp as $grup) {
            $bItems->push((object) [
                'desc'  => 'VISITE - ' . ($grup->dr_name ?: $grup->dr_id),
                'qty'   => (int) $grup->qty,
                'total' => (int) $grup->total,
            ]);
        }

        // TINDAKAN DOKTER per accdoc_id — qty = SUM(actd_qty)
        $tdGrp = DB::table('rstxn_riactdocs as a')
            ->leftJoin('rsmst_accdocs as m', 'm.accdoc_id', '=', 'a.accdoc_id')
            ->where('a.rihdr_no', $riHdrNo)
            ->selectRaw('a.accdoc_id, m.accdoc_desc, SUM(NVL(a.actd_qty,0)) as qty, SUM(NVL(a.actd_price,0) * NVL(a.actd_qty,0)) as total')
            ->groupBy('a.accdoc_id', 'm.accdoc_desc')
            ->orderBy('m.accdoc_desc')
            ->get();
        foreach ($tdGrp as $grup) {
            $bItems->push((object) [
                'desc'  => 'TINDAKAN DOKTER - ' . ($grup->accdoc_desc ?: $grup->accdoc_id),
                'qty'   => (int) $grup->qty,
                'total' => (int) $grup->total,
            ]);
        }

        // PARAMEDIS per pact_id — qty = SUM(actp_qty)
        $pmGrp = DB::table('rstxn_riactparams as a')
            ->leftJoin('rsmst_actparamedics as m', 'm.pact_id', '=', 'a.pact_id')
            ->where('a.rihdr_no', $riHdrNo)
            ->selectRaw('a.pact_id, m.pact_desc, SUM(NVL(a.actp_qty,0)) as qty, SUM(NVL(a.actp_price,0) * NVL(a.actp_qty,0)) as total')
            ->groupBy('a.pact_id', 'm.pact_desc')
            ->orderBy('m.pact_desc')
            ->get();
        foreach ($pmGrp as $grup) {
            $bItems->push((object) [
                'desc'  => 'PARAMEDIS - ' . ($grup->pact_desc ?: $grup->pact_id),
                'qty'   => (int) $grup->qty,
                'total' => (int) $grup->total,
            ]);
        }

        // Summary line — JASA PERAWATAN / PELAYANAN UMUM / ADMINISTRASI RI (tanpa qty)
        if (($nilai = (int) $costs['perawatan']) > 0) {
            $bItems->push((object) ['desc' => 'JASA PERAWATAN', 'qty' => null, 'total' => $nilai]);
        }
        if (($nilai = (int) $costs['commonService']) > 0) {
            $bItems->push((object) ['desc' => 'PELAYANAN UMUM', 'qty' => null, 'total' => $nilai]);
        }
        // Dijabarkan: dulu keduanya digabung jadi satu baris "ADMINISTRASI RAWAT INAP",
        // jadi pasien tak bisa menelusuri asal angkanya. Dua tarif berbeda di master
        // (rsmst_parameters par_id=2 "ADMIN STATUS RI" & par_id=3 "ADMIN USIA 14+"),
        // dan admin usia hanya dikenakan pada sebagian pasien.
        if (($nilai = (int) $costs['adminStatus']) > 0) {
            $bItems->push((object) ['desc' => 'ADMINISTRASI RAWAT INAP', 'qty' => null, 'total' => $nilai]);
        }
        if (($nilai = (int) $costs['adminAge']) > 0) {
            $bItems->push((object) ['desc' => 'ADMINISTRASI USIA 14+', 'qty' => null, 'total' => $nilai]);
        }
        $bTotal = (int) $bItems->sum('total');

        // ─── Section C/D/E ───
        $cLab = (int) $costs['lab'];
        $cRad = (int) $costs['rad'];
        $cTotal = $cLab + $cRad;

        $dObatPinjam = (int) $costs['obatPinjam'];
        $dBonResep   = (int) $costs['bonResep'];
        // RESEP LUNAS = porsi resep yg sudah dibayar tunai di apotek (imtxn_slshdrs.sls_bayar).
        // Masuk subtotal sebagai rincian, lalu dibalik lagi di footer supaya tagihan tetap benar.
        $dResepLunas = (int) $costs['resepLunas'];
        $dTotal      = $dObatPinjam + $dBonResep + $dResepLunas;

        $eOperasi = (int) $costs['ok'];

        // E. OPERASI dijabarkan per pos (ok_desc) seperti cetakan 6i — casemix butuh rinciannya
        // untuk klaim; dulu hanya satu baris "KAMAR OPERASI (OK)". Lebih dari satu operasi →
        // pos yang sama dijumlah. Urutan = KamarOperasiTarif::urutanCetak() (urutan legacy).
        $eItems = DB::table('rstxn_rioks')
            ->where('rihdr_no', $riHdrNo)
            ->selectRaw('ok_desc, SUM(NVL(ok_price,0)) as total')
            ->groupBy('ok_desc')
            ->get()
            ->map(fn($pos) => (object) [
                'desc'  => trim((string) $pos->ok_desc) ?: 'KAMAR OPERASI (OK)',
                'total' => (int) $pos->total,
            ])
            ->sortBy(fn($pos) => sprintf('%02d|%s', KamarOperasiTarif::urutanCetak($pos->desc), $pos->desc))
            ->values();

        // ─── Section F: BIAYA RJ/UGD + per-item LAIN-LAIN ───
        $fTrfRjUgd = (int) $costs['trfUgdRj'];
        $fOthers = DB::table('rstxn_riothers as o')
            ->leftJoin('rsmst_others as m', 'm.other_id', '=', 'o.other_id')
            ->where('o.rihdr_no', $riHdrNo)
            ->selectRaw('o.other_id, m.other_desc, COUNT(*) as qty, SUM(NVL(o.other_price,0)) as total')
            ->groupBy('o.other_id', 'm.other_desc')
            ->orderBy('m.other_desc')
            ->get()
            ->map(fn($transaksi) => (object) [
                'desc'  => $transaksi->other_desc ?: ('LAIN-LAIN - ' . $transaksi->other_id),
                'qty'   => (int) $transaksi->qty,
                'total' => (int) $transaksi->total,
            ]);
        $fTotal = $fTrfRjUgd + (int) $fOthers->sum('total');

        // ─── Section G ───
        $gRetur = (int) $costs['rtnObat'];

        // ─── Total / pembayaran ───
        $aRoom = (int) $costs['room'];
        $subtotal   = $aRoom + $bTotal + $cTotal + $dTotal + $eOperasi + $fTotal - $gRetur;
        $subsidi    = (int) ($hdr->ri_diskon ?? 0);
        // Resep lunas dibalik: sudah dibayar di apotek, jangan ditagih lagi di kasir RI.
        $resepLunasFooter = $dResepLunas;
        $grandTotal = max(0, $subtotal - $subsidi - $resepLunasFooter);

        $sudahBayar = (int) DB::table('rstxn_ripaymentpdtls')->where('rihdr_no', $riHdrNo)->sum('ripay_bayar');
        // Angsuran awal (titipan) selama dirawat — ditampilkan di footer bila ada.
        $angsuranAwal = (int) DB::table('rstxn_ripaymentdtls')->where('rihdr_no', $riHdrNo)->sum('ripay_bayar');
        $sisa       = max(0, $grandTotal - $sudahBayar);

        $kasirName = !empty($hdr->emp_id)
            ? DB::table('immst_employers')->where('emp_id', $hdr->emp_id)->value('emp_name')
            : null;

        $klaimRow  = DB::table('rsmst_klaimtypes')->where('klaim_id', $hdr->klaim_id ?? '')->select('klaim_desc', 'klaim_status')->first();
        $klaimName = $klaimRow->klaim_desc ?? ($hdr->klaim_id ?? '-');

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

        $data = [
            'regNo'      => $hdr->reg_no,
            'regName'    => $hdr->reg_name,
            'address'    => $hdr->address,
            'sex'        => $hdr->sex,
            'birthPlace' => $hdr->birth_place,
            'birthDate'  => $hdr->birth_date,
            'umur'       => $umurLabel,
            'riHdrNo'    => $riHdrNo,
            'noBooking'  => $hdr->nobooking,
            'entryDate'  => $hdr->entry_date ?? '-',
            'exitDate'   => $hdr->exit_date ?? '-',
            'outDesc'    => $hdr->out_desc ?? '-',
            'vnoSep'     => $hdr->vno_sep,
            'klaimName'  => $klaimName,
            'klaimStatus' => $klaimRow->klaim_status ?? '',

            'trfrooms'   => $trfrooms,
            'aTotal'     => $aRoom,

            'bItems'     => $bItems,
            'bTotal'     => $bTotal,

            'cLab'   => $cLab,
            'cRad'   => $cRad,
            'cTotal' => $cTotal,

            'dObatPinjam' => $dObatPinjam,
            'dBonResep'   => $dBonResep,
            'dResepLunas' => $dResepLunas,
            'dTotal'      => $dTotal,

            'eOperasi' => $eOperasi,
            'eItems'   => $eItems,

            'fTrfRjUgd' => $fTrfRjUgd,
            'fOthers'   => $fOthers,
            'fTotal'    => $fTotal,

            'gReturObat' => $gRetur,

            'subtotal'   => $subtotal,
            'subsidi'    => $subsidi,
            'resepLunasFooter' => $resepLunasFooter,
            'grandTotal' => $grandTotal,
            'sudahBayar' => $sudahBayar,
            'angsuranAwal' => $angsuranAwal,
            'sisa'       => $sisa,

            'kasirName' => $kasirName,
            'tglCetak'  => Carbon::now(config('app.timezone'))->translatedFormat('d F Y'),
            'jamCetak'  => Carbon::now(config('app.timezone'))->format('H:i'),
            'cetakOleh' => auth()->user()->myuser_name ?? '-',
        ];

        $pdf = Pdf::loadView('pages.components.modul-dokumen.ri.kwitansi.cetak-kwitansi-ri-detail-print', ['data' => $data])->setPaper('A4');

        $filename = 'kwitansi-ri-detail-' . ($hdr->reg_no ?? $riHdrNo) . '.pdf';

        return response()->streamDownload(fn() => print $pdf->output(), $filename, ['Content-Type' => 'application/pdf']);
    }
};
?>

<div></div>
