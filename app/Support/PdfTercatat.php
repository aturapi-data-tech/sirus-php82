<?php

namespace App\Support;

use Barryvdh\DomPDF\PDF;

/**
 * Pembungkus Pdf::loadView yang mencatat setiap PDF ke RSTXN_LOG_CETAKS (App\Support\LogCetak).
 * Dipasang menggantikan binding 'dompdf.wrapper' di AppServiceProvider::register(), jadi
 * SEMUA `Pdf::loadView(...)` — termasuk cetakan baru — otomatis tercatat.
 * Pdf::loadHTML() sengaja tidak dicatat: dipakai mengubah berkas scan jadi PDF, bukan cetak data.
 */
class PdfTercatat extends PDF
{
    public function loadView(string $view, array $data = [], array $mergeData = [], ?string $encoding = null): self
    {
        LogCetak::mulaiCetak();
        $html = $this->view->make($view, $data, $mergeData)->render();
        LogCetak::catat($view, array_merge($data, $mergeData), $html);

        return $this->loadHTML($html, $encoding);
    }
}
