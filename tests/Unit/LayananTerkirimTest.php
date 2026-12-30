<?php

namespace Tests\Unit;

use App\Services\SatuSehat\BatalLayanan\LangkahBatalLayanan;
use App\Services\SatuSehat\BatalLayanan\LayananTerkirim;
use App\Services\SatuSehat\Kirim\DaftarLangkahKirim;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\SumberDataKunjungan;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Batal Layanan SATUSEHAT: daftar layanan terkirim, isi PUT pembatalan, dan pengaman langkahnya. Tanpa DB & HTTP. */
class LayananTerkirimTest extends TestCase
{
    /** Key di keyMilik() yang memang bukan id layanan. */
    private const BUKAN_ID_LAYANAN = '/(Sidik|Dibatalkan|Finished|InProgress|Triaged|TeksKode|UrutanKode|IsianAwal|Rooms|BaruLama|Items|Dicabut|DicabutId)|^encounterId$/';

    public function test_semua_key_id_langkah_kirim_terdaftar(): void
    {
        foreach (['RJ' => DaftarLangkahKirim::RJ, 'UGD' => DaftarLangkahKirim::UGD, 'RI' => DaftarLangkahKirim::RI] as $jalur => $langkahList) {
            foreach (array_keys($langkahList) as $namaLangkah) {
                foreach (DaftarLangkahKirim::buat($jalur, $namaLangkah)->keyMilik() as $key) {
                    if (!preg_match(self::BUKAN_ID_LAYANAN, $key)) {
                        $this->assertContains($key, LayananTerkirim::keyDikenal(), "{$jalur} {$namaLangkah}: key '{$key}' belum didaftarkan di LayananTerkirim.");
                    }
                }
            }
        }
    }

    public function test_daftar_membedakan_resource_dan_membuang_id_kembar(): void
    {
        $daftar = LayananTerkirim::daftar('RI', [
            'encounterId' => 'enc',
            'observationIdPerKode' => ['8867-4' => 'o1'], 'observationIds' => ['o1', 'o2'],
            'asuhanKeperawatanIdPerItem' => ['goal|a' => 'g1', 'careplan|a' => 'c1'],
            'smpkIdPerItem' => ['composition' => 'k1', 'sebab' => 'k2'],
            'observasiLanjutanIdPerKunci' => ['obat|9' => 'm1', 'cairan|x' => 'o3'], 'observasiLanjutanIds' => ['m1', 'o3', 'lama1'],
            'labKirim' => ['P1' => ['sr' => 's1', 'sp' => 'p1', 'spPerJenis' => ['darah' => 'p1'], 'obs' => ['l1'], 'obsPerItem' => ['hb' => 'l1'], 'dr' => 'd1']],
            'radKirim' => ['R1' => ['sr' => 's2', 'is' => 'i1']],
            'rujukanRawatInapId' => 'milik-ugd',
        ]);

        $this->assertEqualsCanonicalizing(['Observation/o1', 'Observation/o2', 'Goal/g1', 'CarePlan/c1', 'Composition/k1', 'Observation/k2',
            'MedicationAdministration/m1', 'Observation/o3', 'Observation/lama1', 'ServiceRequest/s1', 'Specimen/p1', 'Observation/l1',
            'DiagnosticReport/d1', 'ServiceRequest/s2', 'ImagingStudy/i1'], array_keys($daftar));
        $this->assertTrue($daftar['Observation/lama1']['jenisBelumPasti']);
        $this->assertFalse($daftar['ImagingStudy/i1']['bisaDibatalkan']);
        $this->assertLessThan(array_search('ServiceRequest/s1', array_keys($daftar)), array_search('DiagnosticReport/d1', array_keys($daftar)));
    }

    public function test_yang_sudah_dicabut_langkahnya_tidak_muncul(): void
    {
        $daftar = LayananTerkirim::daftar('RJ', [
            'permintaanRawatInapIdPerEntri' => ['a' => 's1', 'b' => 's2'], 'permintaanRawatInapDibatalkan' => ['a' => '01/12/2026 10:00:00'],
            'labKirim' => ['P1' => ['sr' => 's3', 'dibatalkan' => '01/12/2026 10:00:00']], 'labServiceRequestIds' => ['s3'],
        ]);
        $this->assertSame(['ServiceRequest/s2'], array_keys($daftar));
    }

    public function test_rujukan_hanya_milik_jalur_asal(): void
    {
        $this->assertCount(1, LayananTerkirim::daftar('RJ', ['rujukanIgdId' => 'x']));
        $this->assertCount(0, LayananTerkirim::daftar('UGD', ['rujukanIgdId' => 'x']));
        $this->assertCount(1, LayananTerkirim::daftar('UGD', ['rujukanRawatInapId' => 'x']));
        $this->assertCount(0, LayananTerkirim::daftar('RI', ['rujukanRawatInapId' => 'x']));
    }

    public function test_layanan_belum_beres_mengikuti_keputusan_dan_yang_selesai(): void
    {
        $node = ['conditionIds' => ['c1', 'c2'], 'allergyIds' => ['kacang' => 'a1'], 'radKirim' => ['R' => ['is' => 'i1']],
            LayananTerkirim::KEY_SELESAI => ['Condition/c1' => 'x'], LayananTerkirim::KEY_KEPUTUSAN => ['AllergyIntolerance/a1' => LayananTerkirim::BIARKAN]];
        $this->assertSame(['Condition/c2'], array_keys(LayananTerkirim::layananBelumBeres('RJ', $node)));
        $this->assertSame([], LayananTerkirim::layananBelumBeres('RJ', ['encounterId' => 'enc']));
    }

    public static function bentukBatal(): array
    {
        return [['Observation', 'status', 'entered-in-error'], ['ServiceRequest', 'status', 'revoked'], ['Goal', 'lifecycleStatus', 'entered-in-error'], ['Specimen', 'status', 'entered-in-error']];
    }

    #[DataProvider('bentukBatal')]
    public function test_payload_batal(string $resource, string $keyStatus, string $statusBatal): void
    {
        $payload = LayananTerkirim::payloadBatal(['resourceType' => $resource, 'id' => 'x', 'meta' => ['v' => 1], $keyStatus => 'active']);
        $this->assertSame(['resourceType' => $resource, 'id' => 'x', $keyStatus => $statusBatal], $payload);
        $this->assertNull(LayananTerkirim::payloadBatal($payload));
    }

    public function test_payload_batal_kondisi_dan_alergi_membuang_clinical_status(): void
    {
        foreach (['Condition', 'AllergyIntolerance'] as $resource) {
            $payload = LayananTerkirim::payloadBatal(['resourceType' => $resource, 'clinicalStatus' => ['x'], 'id' => 'x']);
            $this->assertArrayNotHasKey('clinicalStatus', $payload);
            $this->assertSame('entered-in-error', $payload['verificationStatus']['coding'][0]['code']);
            $this->assertNull(LayananTerkirim::payloadBatal($payload));
        }
        $this->expectException(\DomainException::class);
        LayananTerkirim::payloadBatal(['resourceType' => 'ImagingStudy', 'status' => 'available']);
    }

    /** Langkah dengan HTTP & penyimpanan palsu. $resourcePerUrl: isi jawaban GET. */
    private function jalankan(array $dataKunjungan, array $resourcePerUrl): array
    {
        $langkah = new class extends LangkahBatalLayanan {
            public array $resourcePerUrl = [];
            public array $putList = [];

            protected function makeRequest($method, $endpoint, $payloadRequest = [])
            {
                if ($method === 'put') {
                    $this->putList[] = $endpoint;

                    return $payloadRequest;
                }

                return $this->resourcePerUrl[$endpoint] ?? throw new \RuntimeException('404');
            }
        };
        $langkah->resourcePerUrl = $resourcePerUrl;
        $sumberData = new class implements SumberDataKunjungan {
            public array $tersimpan = [];

            public function jalur(): string { return 'RJ'; }

            public function baca(string $noKunjungan): array { return []; }

            public function simpanKeySatuSehat(string $noKunjungan, array $nilaiPerKey): void { $this->tersimpan = array_merge($this->tersimpan, $nilaiPerKey); }

            public function ihsPasien(array $dataKunjungan): string { return ''; }

            public function tanggal(string $teksTanggal, string $namaData): Carbon { return Carbon::now(); }
        };
        $hasil = $langkah->kirim(new KonteksKirim('1', $dataKunjungan, $sumberData, $langkah->keyMilik()));

        return [$hasil, $langkah->putList, array_keys($sumberData->tersimpan[LayananTerkirim::KEY_SELESAI] ?? [])];
    }

    private function kunjungan(array $keputusan): array
    {
        return ['rjStatus' => 'F', 'taskIdPelayanan' => ['taskId99' => '30/12/2026 10:00:00'],
            'satusehat' => ['encounterId' => 'enc', 'observationIds' => ['o1', 'o2'], LayananTerkirim::KEY_KEPUTUSAN => $keputusan]];
    }

    public function test_langkah_hanya_membatalkan_yang_disetujui(): void
    {
        $observation = fn(string $id, string $encounter) => ['resourceType' => 'Observation', 'id' => $id, 'status' => 'final', 'encounter' => ['reference' => "Encounter/{$encounter}"]];

        [$hasil, $putList] = $this->jalankan($this->kunjungan([]), []);
        $this->assertTrue($hasil->dilewati);
        $this->assertSame([], $putList);

        [$hasil, $putList, $selesaiList] = $this->jalankan($this->kunjungan(['Observation/o1' => 'batalkan']), ['/Observation/o1' => $observation('o1', 'enc')]);
        $this->assertTrue($hasil->dilewati, 'o2 belum diputuskan → belum beres');
        $this->assertSame(['/Observation/o1'], $putList);
        $this->assertSame(['Observation/o1'], $selesaiList);

        // o1 milik kunjungan lain → ditolak; o2 tetap jalan.
        [$hasil, $putList, $selesaiList] = $this->jalankan($this->kunjungan(['Observation/o1' => 'batalkan', 'Observation/o2' => 'batalkan']),
            ['/Observation/o1' => $observation('o1', 'lain'), '/Observation/o2' => $observation('o2', 'enc')]);
        $this->assertFalse($hasil->berhasil);
        $this->assertSame(['/Observation/o2'], $putList);
        $this->assertSame(['Observation/o2'], $selesaiList);
    }

    public function test_langkah_menolak_kunjungan_tanpa_task_99(): void
    {
        $this->expectException(\DomainException::class);
        $this->jalankan(['satusehat' => ['observationIds' => ['o1']]], []);
    }

    public function test_langkah_menolak_transaksi_yang_belum_batal(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('belum berstatus Batal');
        $this->jalankan(['rjStatus' => 'L'] + $this->kunjungan(['Observation/o1' => 'batalkan']), []);
    }
}
