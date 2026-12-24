<?php

namespace App\Support\Pacs;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** REST API Orthanc. Semua method melempar exception HTTP client bila Orthanc mati / menolak. */
class OrthancClient
{
    private function http(int $timeout = 15): PendingRequest
    {
        return Http::baseUrl(rtrim(config('services.orthanc.url'), '/'))
            ->withBasicAuth((string) config('services.orthanc.user'), (string) config('services.orthanc.password'))
            ->connectTimeout(5)
            ->timeout($timeout)
            ->throw();
    }

    public function sistem(): array
    {
        return $this->http(5)->get('/system')->json();
    }

    /** C-ECHO: apakah node DICOM itu menjawab? Tidak mengirim data. */
    public function echo(string $modality): void
    {
        $this->http()->withBody('{}', 'application/json')->post('/modalities/'.rawurlencode($modality).'/echo');
    }

    /** Satu halaman studi lengkap dengan tag modalitas dan jumlah gambar. */
    public function studiList(int $mulai, int $jumlah): array
    {
        return $this->http(60)->get('/studies', [
            'expand' => 'true',
            'since' => $mulai,
            'limit' => $jumlah,
            'requested-tags' => 'ModalitiesInStudy;NumberOfStudyRelatedInstances',
        ])->json();
    }

    /** Studi dengan Accession Number itu, bentuknya sama dengan studiList(). */
    public function cariNomor(string $nomor): array
    {
        return $this->http()->post('/tools/find', [
            'Level' => 'Study',
            'Expand' => true,
            'Query' => ['AccessionNumber' => $nomor],
            'RequestedTags' => ['ModalitiesInStudy', 'NumberOfStudyRelatedInstances'],
        ])->json() ?? [];
    }

    /** GET apa adanya untuk viewer: isi dialirkan, status galat dikembalikan (tidak dilempar). */
    public function ambilMentah(string $path, string $query, array $header): Response
    {
        return $this->http(120)
            ->throwIf(fn () => false)
            ->withHeaders($header)
            ->withOptions(['stream' => true, 'allow_redirects' => false])
            ->get('/'.$path.($query === '' ? '' : '?'.$query));
    }

    /** Semua entri worklist: [['ID' => ..., 'Tags' => [...]], ...]. 404 = plugin worklist belum aktif di Orthanc. */
    public function worklistList(): array
    {
        return $this->http()->get('/worklists', ['format' => 'Simplify'])->json() ?? [];
    }

    /** Buat atau timpa satu entri worklist dengan id pilihan kita. */
    public function simpanWorklist(string $id, array $tag): void
    {
        $this->http()->put('/worklists/'.rawurlencode($id), ['Tags' => $tag]);
    }

    public function hapusWorklist(string $id): void
    {
        $this->http()->delete('/worklists/'.rawurlencode($id));
    }

    /** Node DICOM terdaftar: [nama => setelan (AET, Host, Port, Allow...)]. */
    public function modalitasList(): array
    {
        return $this->http()->get('/modalities', ['expand' => ''])->json() ?? [];
    }

    /**
     * Daftarkan atau timpa satu node DICOM. Tanpa DicomModalitiesInDatabase di Orthanc, daftar ini hilang saat
     * Orthanc restart; WorklistAlat::sinkronModalitas() memasangnya lagi.
     */
    public function simpanModalitas(string $nama, array $setelan): void
    {
        $this->http()->put('/modalities/'.rawurlencode($nama), $setelan);
    }

    public function hapusModalitas(string $nama): void
    {
        $this->http()->delete('/modalities/'.rawurlencode($nama));
    }

    /** C-STORE satu studi ke node DICOM yang terdaftar di Orthanc; selesai = semua gambar diterima node itu. */
    public function kirimStudi(string $orthancId, string $modality): array
    {
        return $this->kirimResource([$orthancId], $modality);
    }

    /** C-STORE resource Orthanc mana saja (studi, seri, atau foto satu per satu) ke node DICOM. */
    public function kirimResource(array $orthancIdList, string $modality): array
    {
        return $this->http((int) config('services.dicom_router.timeout') ?: 300)
            ->post('/modalities/'.rawurlencode($modality).'/store', [
                'Resources' => array_values($orthancIdList),
                'Synchronous' => true,
            ])->json() ?? [];
    }

    /** Id Orthanc semua foto (instance) dalam satu studi. */
    public function fotoList(string $orthancStudyId): array
    {
        return array_values(array_map(fn ($foto) => (string) $foto['ID'],
            $this->http(60)->get('/studies/'.rawurlencode($orthancStudyId).'/instances')->json() ?? []));
    }
}
