<?php

namespace App\Support\Casemix;

use Barryvdh\DomPDF\Facade\Pdf;

/**
 * Gabung beberapa berkas (PDF atau JPG ber-nama .pdf) menjadi SATU file PDF di disk.
 * Aturannya sama dengan tombol "Gabung" di modal Berkas BPJS / Berkas Kronis:
 * deteksi PDF lewat magic bytes '%PDF', selain itu dianggap gambar → 1 halaman A4 via dompdf,
 * lalu disatukan dengan pdfunite (1 file = cukup disalin).
 *
 * Ditulis langsung ke disk, tidak ditampung di memori — aman untuk proses massal.
 */
final class GabungPdf
{
    /**
     * @param  string[]  $sumber   path absolut berkas, urut sesuai halaman
     * @param  string    $keluaran path absolut PDF hasil
     * @param  string    $tmpDir   folder kerja (sudah ada) untuk hasil konversi gambar
     * @return int jumlah berkas yang masuk ke hasil (0 = tidak ada, file keluaran tidak dibuat)
     */
    public static function keFile(array $sumber, string $keluaran, string $tmpDir): int
    {
        $daftarPdf = [];
        $konversi = [];

        try {
            foreach (array_values($sumber) as $i => $path) {
                $fh = @fopen($path, 'rb');
                if (!$fh) {
                    continue;
                }
                $header = fread($fh, 4);
                fclose($fh);

                if ($header === '%PDF') {
                    $daftarPdf[] = $path;
                    continue;
                }

                $mime = @mime_content_type($path) ?: 'image/jpeg';
                $html = '<html><body style="margin:0;padding:0;text-align:center;">'
                    . '<img src="data:' . $mime . ';base64,' . base64_encode(file_get_contents($path)) . '" style="max-width:100%; height:auto;" />'
                    . '</body></html>';
                $hasil = $tmpDir . '/conv_' . $i . '_' . uniqid() . '.pdf';
                file_put_contents($hasil, Pdf::loadHTML($html)->setPaper('A4')->output());
                $daftarPdf[] = $hasil;
                $konversi[] = $hasil;
            }

            if (empty($daftarPdf)) {
                return 0;
            }

            if (count($daftarPdf) === 1) {
                copy($daftarPdf[0], $keluaran);
            } else {
                $cmd = 'pdfunite ' . implode(' ', array_map('escapeshellarg', $daftarPdf)) . ' ' . escapeshellarg($keluaran) . ' 2>&1';
                exec($cmd, $output, $exitCode);
                if ($exitCode !== 0 || !file_exists($keluaran)) {
                    throw new \RuntimeException('pdfunite gagal (exit ' . $exitCode . '): ' . implode(' | ', $output));
                }
            }

            return count($daftarPdf);
        } finally {
            foreach ($konversi as $f) {
                @unlink($f);
            }
        }
    }
}
