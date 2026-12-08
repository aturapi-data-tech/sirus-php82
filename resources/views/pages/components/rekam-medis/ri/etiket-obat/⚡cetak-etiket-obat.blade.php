<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

new class extends Component {
    /* ═══════════════════════════════════════
     | CETAK SATU — per imtxn_slsdtls.sls_dtl (tombol ikon di baris tabel Obat)
    ═══════════════════════════════════════ */
    #[On('cetak-etiket-obat-ri.open')]
    public function open(int $slsDtl = 0): mixed
    {
        if (!$slsDtl) {
            $this->dispatch('toast', type: 'error', message: 'ID obat tidak valid.');
            return null;
        }

        $daftarObat = $this->ambilObat('b.sls_dtl = :kunci', $slsDtl);
        if (!$daftarObat) {
            $this->dispatch('toast', type: 'error', message: 'Data obat tidak ditemukan.');
            return null;
        }

        return $this->unduhPdf($daftarObat, 'etiket-ri-' . ($daftarObat[0]->reg_no ?? $slsDtl) . '-' . $slsDtl . '.pdf');
    }

    /* ═══════════════════════════════════════
     | CETAK SEMUA via sirus-print-agent (silent, printer "etiket") — seluruh obat satu resep (sls_no) yang etiket_status = 1
    ═══════════════════════════════════════ */
    #[On('cetak-etiket-obat-ri.open-semua')]
    public function openSemua(int $slsNo = 0): void
    {
        if (!$slsNo) {
            $this->dispatch('toast', type: 'error', message: 'Nomor transaksi tidak valid.');
            return;
        }

        $daftarObat = $this->ambilObat('b.sls_no = :kunci AND b.etiket_status = 1', $slsNo);
        if (!$daftarObat) {
            $this->dispatch('toast', type: 'warning', message: 'Tidak ada obat dengan toggle Etiket aktif.');
            return;
        }

        $this->kirimKeAgent($daftarObat, 'etiket-ri-semua-' . ($daftarObat[0]->reg_no ?? $slsNo) . '-' . $slsNo . '.pdf');
    }

    /** @return array<int, object> baris obat + identitas pasien, urut nomor detail */
    private function ambilObat(string $syarat, int $kunci): array
    {
        return DB::select(
            "
            SELECT
                TO_CHAR(s.sls_date, 'DD/MM/YYYY')   AS sls_date,
                s.reg_no,
                d.reg_name,
                d.sex,
                d.birth_place,
                TO_CHAR(d.birth_date, 'DD/MM/YYYY') AS birth_date,
                d.address,
                b.product_id,
                c.product_name,
                b.resep_carapakai,
                b.resep_takar,
                b.resep_kapsul,
                b.resep_ket,
                TO_CHAR(b.exp_date, 'DD/MM/YYYY')   AS exp_date
            FROM  imtxn_slshdrs  s
            JOIN  imtxn_slsdtls  b ON b.sls_no     = s.sls_no
            JOIN  immst_products c ON c.product_id = b.product_id
            JOIN  rsmst_pasiens  d ON d.reg_no     = s.reg_no
            WHERE {$syarat}
            ORDER BY b.sls_dtl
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
        return Pdf::loadView('pages.components.rekam-medis.ri.etiket-obat.cetak-etiket-obat-print', ['data' => $data])->setPaper([0, 0, 170.08, 113.39]);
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

        $this->dispatch('etiket-obat-ri-kirim-agent', pdfBase64: base64_encode($pdf->output()), printerKey: 'etiket', filename: $filename, jumlah: count($daftarObat));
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
}" x-on:etiket-obat-ri-kirim-agent.window="kirim($event.detail)"></div>
