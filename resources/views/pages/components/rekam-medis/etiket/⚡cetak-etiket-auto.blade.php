<?php

/**
 * cetak-etiket-auto.blade.php
 *
 * Sibling component dari cetak-etiket.blade.php (yang download PDF).
 * Komponen ini khusus untuk AUTO-PRINT silent via local print agent
 * (sirus-print-agent.exe @ http://localhost:9999).
 *
 * Flow:
 *   Trigger event 'cetak-etiket-auto.print' dengan regNo
 *   → load data pasien
 *   → generate PDF (template sama dengan cetak-etiket-print.blade.php)
 *   → encode base64
 *   → dispatch 'cetak-etiket-auto-kirim-agent' ke browser
 *   → listener Alpine (.window) fetch ke http://localhost:9999/cetak-pdf
 *   → agent decode + simpan temp + print silent ke printer "etiket"
 *
 * Komponen ini invisible (rendered as <div> kosong ber-x-data).
 * Mount sekali per halaman: <livewire:pages::components.rekam-medis.etiket.cetak-etiket-auto wire:key="..." />
 */

use Livewire\Component;
use Livewire\Attributes\On;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;

new class extends Component {
    use MasterPasienTrait;

    public ?string $regNo = null;

    #[On('cetak-etiket-auto.print')]
    public function print(string $regNo): void
    {
        $this->regNo = $regNo;

        $pasienData = $this->findDataMasterPasien($regNo);
        if (empty($pasienData)) {
            $this->dispatch('toast', type: 'error', message: 'Data pasien tidak ditemukan.');
            return;
        }

        $dataPasien = $pasienData['pasien'];

        // Hitung umur realtime — sama dengan cetak-etiket (unduh): template memakai umurTahun ("63 tahun")
        if (!empty($dataPasien['tglLahir'])) {
            $umur = Carbon::createFromFormat('d/m/Y', $dataPasien['tglLahir'])->diff(Carbon::now(config('app.timezone')));
            $dataPasien['thn'] = $umur->format('%y Thn, %m Bln %d Hr');
            $dataPasien['umurTahun'] = $umur->y;
        }

        $pdf = Pdf::loadView('pages.components.rekam-medis.etiket.cetak-etiket-print', [
            'data' => $dataPasien,
        ])->setPaper([0, 0, 170.08, 113.39]); // 6cm x 4cm dalam points

        // Base64-encode PDF supaya dikirim langsung lewat HTTP body ke local agent.
        // Tidak butuh share/UNC — agent decode di sisi PC user, simpan ke temp,
        // lalu print via PDF reader di config agent (default Foxit Reader: /t file.pdf etiket).
        $base64 = base64_encode($pdf->output());
        $filename = 'etiket-' . ($dataPasien['regNo'] ?? $regNo) . '.pdf';

        // Nama event TANPA titik: di Alpine x-on, titik dibaca sebagai modifier.
        $this->dispatch('cetak-etiket-auto-kirim-agent', pdfBase64: $base64, printerKey: 'etiket', filename: $filename);
    }
};

?>

{{-- Listener Alpine .window (pola sama dengan Cetak Semua etiket obat): terpasang kapan pun komponen dirender,
     tidak bergantung pada 'livewire:init' yang hanya sekali di awal halaman. --}}
<div x-data="{
    async kirim(d) {
        try {
            const res = await fetch('http://localhost:9999/cetak-pdf', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ pdfBase64: d.pdfBase64, printerKey: d.printerKey, filename: d.filename })
            });
            const data = await res.json();
            Livewire.dispatch('toast', { type: data.ok ? 'success' : 'error', message: data.msg });
        } catch (e) {
            Livewire.dispatch('toast', { type: 'error', message: 'Print agent tidak aktif di PC ini. Pastikan service SirusPrintAgent jalan (cek http://localhost:9999/health).' });
        }
    }
}" x-on:cetak-etiket-auto-kirim-agent.window="kirim($event.detail)"></div>
