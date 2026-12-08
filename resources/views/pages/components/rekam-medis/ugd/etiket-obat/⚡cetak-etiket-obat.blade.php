<?php
// resources/views/pages/components/rekam-medis/ugd/etiket-obat/cetak-etiket-obat-ugd.blade.php

use Livewire\Component;
use Livewire\Attributes\On;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

new class extends Component {
    /* ═══════════════════════════════════════
     | CETAK SATU — per rjobat_dtl UGD (tombol ikon di baris tabel Obat)
    ═══════════════════════════════════════ */
    #[On('cetak-etiket-obat-ugd.open')]
    public function open(int $rjObatNo = 0): mixed
    {
        if (!$rjObatNo) {
            $this->dispatch('toast', type: 'error', message: 'ID obat tidak valid.');
            return null;
        }

        $daftarObat = $this->ambilObat('b.rjobat_dtl = :kunci', $rjObatNo);
        if (!$daftarObat) {
            $this->dispatch('toast', type: 'error', message: 'Data obat tidak ditemukan.');
            return null;
        }

        return $this->unduhPdf($daftarObat, 'etiket-ugd-' . ($daftarObat[0]->reg_no ?? $rjObatNo) . '.pdf');
    }

    /* ═══════════════════════════════════════
     | CETAK SEMUA via sirus-print-agent (silent, printer "etiket") — seluruh obat satu kunjungan UGD yang etiket_status = 1
    ═══════════════════════════════════════ */
    #[On('cetak-etiket-obat-ugd.open-semua')]
    public function openSemua(int $rjNo = 0): void
    {
        if (!$rjNo) {
            $this->dispatch('toast', type: 'error', message: 'Nomor transaksi tidak valid.');
            return;
        }

        $daftarObat = $this->ambilObat('b.rj_no = :kunci AND b.etiket_status = 1', $rjNo);
        if (!$daftarObat) {
            $this->dispatch('toast', type: 'warning', message: 'Tidak ada obat dengan toggle Etiket aktif.');
            return;
        }

        $this->kirimKeAgent($daftarObat, 'etiket-ugd-semua-' . ($daftarObat[0]->reg_no ?? $rjNo) . '.pdf');
    }

    /** @return array<int, object> baris obat + identitas pasien, urut nomor detail */
    private function ambilObat(string $syarat, int $kunci): array
    {
        return DB::select(
            "
            SELECT
                TO_CHAR(a.rj_date, 'DD/MM/YYYY')    AS rj_date,
                a.reg_no,
                d.reg_name,
                d.sex,
                d.birth_place,
                TO_CHAR(d.birth_date, 'DD/MM/YYYY') AS birth_date,
                d.address,
                b.product_id,
                c.product_name,
                b.ugd_carapakai,
                b.ugd_takar,
                b.ugd_kapsul,
                b.ugd_ket,
                TO_CHAR(b.exp_date, 'DD/MM/YYYY')   AS exp_date
            FROM  rstxn_ugdhdrs  a
            JOIN  rstxn_ugdobats  b ON b.rj_no      = a.rj_no
            JOIN  immst_products  c ON c.product_id  = b.product_id
            JOIN  rsmst_pasiens   d ON d.reg_no      = a.reg_no
            WHERE {$syarat}
            ORDER BY b.rjobat_dtl
            ",
            ['kunci' => $kunci],
        );
    }

    private function buatPdf(array $daftarObat): mixed
    {
        // ── Hitung umur realtime — tahun saja (format etiket pasien, mis. "63 tahun"); pasien sama untuk semua baris ──
        $umurTahun = null;
        if (!empty($daftarObat[0]->birth_date)) {
            try {
                $umurTahun = Carbon::createFromFormat('d/m/Y', $daftarObat[0]->birth_date)->diff(Carbon::now(config('app.timezone')))->y;
            } catch (\Throwable) {
            }
        }

        $data = [
            'umurTahun' => $umurTahun,
            'daftarObat' => $daftarObat, // satu etiket = satu halaman 6x4cm
        ];

        set_time_limit(300);

        // Paper 6x4cm dalam points — sama dengan layout-etiket (bukan A4!)
        return Pdf::loadView('pages.components.rekam-medis.ugd.etiket-obat.cetak-etiket-obat-print', ['data' => $data])->setPaper([0, 0, 170.08, 113.39]);
    }

    private function unduhPdf(array $daftarObat, string $filename): mixed
    {
        $pdf = $this->buatPdf($daftarObat);

        return response()->streamDownload(fn() => print $pdf->output(), $filename, ['Content-Type' => 'application/pdf']);
    }

    /**
     * Kirim PDF (base64) ke browser → Alpine di view ini POST ke http://localhost:9999/cetak-pdf
     * (sirus-print-agent di PC user, sama dengan cetak-etiket-auto) → print silent ke printer "etiket".
     */
    private function kirimKeAgent(array $daftarObat, string $filename): void
    {
        $pdf = $this->buatPdf($daftarObat);

        $this->dispatch('etiket-obat-ugd-kirim-agent', pdfBase64: base64_encode($pdf->output()), printerKey: 'etiket', filename: $filename, jumlah: count($daftarObat));
    }
};
?>
<div x-data="{
    async kirim(d) {
        try {
            const res = await fetch('http://localhost:9999/cetak-pdf', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ pdfBase64: d.pdfBase64, printerKey: d.printerKey, filename: d.filename })
            });
            const data = await res.json();
            Livewire.dispatch('toast', { type: data.ok ? 'success' : 'error', message: data.ok ? (d.jumlah + ' etiket dikirim ke printer. ' + (data.msg ?? '')) : data.msg });
        } catch (e) {
            Livewire.dispatch('toast', { type: 'error', message: 'Print agent tidak aktif di PC ini. Pastikan service SirusPrintAgent jalan (cek http://localhost:9999/health).' });
        }
    }
}" x-on:etiket-obat-ugd-kirim-agent.window="kirim($event.detail)"></div>
