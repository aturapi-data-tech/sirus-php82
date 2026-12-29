<?php

namespace App\Http\Controllers;

use App\Support\Pacs\OrthancClient;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Perantara HANYA-BACA antara browser dan Orthanc, supaya viewer OHIF memakai login SIRUS dan
 * password Orthanc tidak pernah sampai ke browser. Route-nya hanya GET dan hanya dua awalan:
 * /ohif (berkas viewer) dan /dicom-web/studies (data studi). REST API Orthanc lainnya tidak terjangkau.
 */
class ViewerPacsController extends Controller
{
    /** COOP/COEP dibutuhkan OHIF untuk SharedArrayBuffer; Content-Range untuk video. */
    private const HEADER_DITERUSKAN = [
        'Content-Type', 'Content-Range', 'Accept-Ranges', 'X-Content-Type-Options',
        'Cross-Origin-Embedder-Policy', 'Cross-Origin-Opener-Policy', 'Cross-Origin-Resource-Policy',
    ];

    public function __construct(private OrthancClient $orthanc) {}

    public function ohif(Request $request, string $path = ''): StreamedResponse
    {
        // Berkas viewer tidak memuat data pasien, jadi boleh disimpan browser sehari. Pengaturannya (app-config.js) tidak:
        // namanya sama di setiap versi OHIF, sehingga Alamat OHIF yang diganti harus langsung berlaku.
        $disimpan = str_contains($path, '.') && $path !== 'app-config.js';

        return $this->teruskan($request, $path, $disimpan ? 'private, max-age=86400' : 'no-store', $this->orthanc->ambilViewer(...), 'OHIF');
    }

    public function dicomWeb(Request $request, string $path): StreamedResponse
    {
        return $this->teruskan($request, 'dicom-web/'.$path, 'no-store', $this->orthanc->ambilMentah(...), 'Orthanc');
    }

    /** @param  \Closure(string, string, array): Response  $ambil */
    private function teruskan(Request $request, string $path, string $cache, \Closure $ambil, string $namaServer): StreamedResponse
    {
        abort_if(str_contains($path, '..'), 404);

        try {
            $asal = $ambil($path, (string) $request->server('QUERY_STRING'), array_filter([
                'Accept' => $request->header('Accept'),
                'Range' => $request->header('Range'),
                // Orthanc memakai ini untuk menyusun URL di metadata, supaya menunjuk ke SIRUS.
                'Forwarded' => 'host='.$request->getHttpHost().';proto='.$request->getScheme(),
            ]));
        } catch (ConnectionException $e) {
            report($e);
            abort(502, $namaServer.' tidak bisa dihubungi.');
        }

        // 401 dari Orthanc = salah konfigurasi SIRUS; jangan sampai browser menampilkan dialog login Orthanc.
        abort_if($asal->status() === 401, 502, 'Login SIRUS ke Orthanc ditolak.');

        $header = ['Cache-Control' => $cache];
        foreach (self::HEADER_DITERUSKAN as $nama) {
            if ($asal->header($nama) !== '') {
                $header[$nama] = $asal->header($nama);
            }
        }

        $isi = $asal->toPsrResponse()->getBody();

        return response()->stream(function () use ($isi) {
            while (! $isi->eof()) {
                echo $isi->read(65536);
                flush();
            }
        }, $asal->status(), $header);
    }
}
