<?php

namespace App\Support\Pacs;

use App\Http\Traits\SATUSEHAT\SatuSehatTrait;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Hanya membaca: apakah studi yang diteruskan DICOM Router sudah ada di SATUSEHAT, beserta berkas gambarnya? */
class ImagingStudySatuSehat
{
    use SatuSehatTrait;

    /** @return array{id: string, diubah: Carbon, jumlah: int, berkas: int}|null  null = ImagingStudy belum ada */
    public function cari(string $studyUid): ?array
    {
        $this->initializeSatuSehat();
        $hasil = $this->makeRequest('get', '/ImagingStudy?identifier='.urlencode("urn:dicom:uid|urn:oid:{$studyUid}"));
        $resource = $hasil['entry'][0]['resource'] ?? null;
        if (! $resource) {
            return null;
        }

        return [
            'id' => $resource['id'],
            'diubah' => Carbon::parse($resource['meta']['lastUpdated'])->setTimezone(config('app.timezone')),
            'jumlah' => (int) ($resource['numberOfInstances'] ?? 1),
            'berkas' => $this->jumlahBerkas($studyUid),
        ];
    }

    /** Router mengirim berkas gambar belakangan (terjadwal), jadi ImagingStudy bisa ada sebelum gambarnya sampai. */
    private function jumlahBerkas(string $studyUid): int
    {
        $url = parse_url((string) $this->baseUrl);
        $respons = Http::timeout(60)->withToken($this->getAccessToken())->withHeaders(['Accept' => 'application/dicom+json'])
            ->get("{$url['scheme']}://{$url['host']}/dicom/v1/dicomWeb/studies/{$studyUid}/metadata");
        if ($respons->status() === 404) {
            return 0;
        }
        if ($respons->failed()) {
            throw new RuntimeException("Berkas gambar tidak bisa diperiksa (HTTP {$respons->status()}).");
        }

        return count($respons->json() ?? []);
    }
}
