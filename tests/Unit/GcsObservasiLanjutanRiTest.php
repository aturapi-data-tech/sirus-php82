<?php

namespace Tests\Unit;

use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\Ri\ObservationRi;
use App\Services\SatuSehat\Kirim\Ri\SumberDataRi;
use App\Services\SatuSehat\Kirim\SumberDataKunjungan;
use App\Services\SatuSehat\Kirim\Ugd\ObservationUgd;
use App\Services\SatuSehat\Kirim\Ugd\SumberDataUgd;
use App\Support\Terminologi\C03ObservationNyeriKesadaran as C03;
use App\Support\Terminologi\Z01TampilanCodingObservasi;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** GCS Pengkajian Awal RI & Observasi Lanjutan UGD/RI → Observation SATUSEHAT. Tanpa DB & tanpa jaringan. */
class GcsObservasiLanjutanRiTest extends TestCase
{
    private const TOTAL = '9269-2';
    private const SEMUA_KODE = ['9269-2', '9267-6', '9270-0', '9268-4'];

    #[DataProvider('teksGcs')]
    public function test_teks_gcs_pengkajian_awal_dibaca_ketat(string $teksGcs, string $teksDikirim): void
    {
        $this->assertSame($teksDikirim, C03::teksGcs(C03::komponenGcsTeks($teksGcs)));
    }

    public static function teksGcs(): array
    {
        return [
            ['E4V5M6', '15 (E4 V5 M6)'], ['e4 v5 m6', '15 (E4 V5 M6)'], ['4/5/6', '15 (E4 V5 M6)'], ['4-5-6', '15 (E4 V5 M6)'],
            ['456', '15 (E4 V5 M6)'], ['GCS: E3V4M5', '12 (E3 V4 M5)'], ['E4 V5 M6 = 15', '15 (E4 V5 M6)'], ['15 (E4V5M6)', '15 (E4 V5 M6)'],
            ['111', '3 (E1 V1 M1)'], ['E2VTM4', 'E2 VT M4'], ['15', '15'], ['3', '3'],
            // Meragukan → tidak dikirim.
            ['', ''], ['-', ''], ['2', ''], ['16', ''], ['E5V5M6', ''], ['E4V5M6 = 14', ''], ['Composmentis', ''], ['E4V5', ''], ['4x5x6', ''], ['12-15', ''],
        ];
    }

    public function test_entri_intensif_memakai_evm_dan_entri_umum_hanya_total(): void
    {
        $kodeGcs = fn(array $entri) => array_column(array_column(C03::gcs(C03::komponenGcsObservasi($entri)), 'code'), 'code');

        $this->assertSame([self::TOTAL], $kodeGcs(['gcs' => 12]));
        $this->assertSame(self::SEMUA_KODE, $kodeGcs(['gcs' => 12, 'intensif' => ['gcs' => ['e' => '3', 'v' => '4', 'm' => '5']]]));
        $this->assertSame(['9267-6', '9268-4'], $kodeGcs(['gcs' => null, 'intensif' => ['gcs' => ['e' => '3', 'v' => 'T', 'm' => '5']]]), 'Terintubasi: tanpa verbal & total.');
        foreach ([null, '', 0, 2, 16, '-'] as $gcsTidakSah) {
            $this->assertSame([], $kodeGcs(['gcs' => $gcsTidakSah]));
        }
    }

    public function test_ugd_gcs_observasi_lanjutan_sekali_dan_gcs_pemeriksaan_tidak_dobel(): void
    {
        [$langkah, $konteks, $sumberData] = $this->siapkan('UGD', ['gcs' => 12]);
        $langkah->kirim($konteks);

        $gcsList = $this->kirimanGcs($langkah);
        $this->assertCount(1, $gcsList, 'GCS Pemeriksaan UGD milik langkah nyeri-kesadaran, bukan langkah ini.');
        $this->assertSame(12, $gcsList[0]['valueQuantity']['value']);
        $this->assertStringStartsWith('2027-01-01T09:00:00', $gcsList[0]['effectiveDate']);
        $this->assertSame('ihs-pemeriksa', $gcsList[0]['performerId']);
        $this->assertArrayHasKey('01/01/2027 09:00:00|' . self::TOTAL, $sumberData->tersimpan['observasiLanjutanIdPerKunci']);
        // Id GCS ikut daftar entri, jadi entri yang dihapus membatalkan GCS-nya juga.
        $this->assertCount(2, $sumberData->tersimpan['observasiLanjutanIds']['01/01/2027 09:00:00']);

        $langkah->kirimanList = [];
        $langkah->kirim($konteks);
        $this->assertSame([], $langkah->kirimanList);
    }

    public function test_ri_pengkajian_awal_dan_observasi_intensif(): void
    {
        [$langkah, $konteks] = $this->siapkan('RI', ['gcs' => 9, 'intensif' => ['gcs' => ['e' => '2', 'v' => '3', 'm' => '4']]], 'E4V5M6');
        $langkah->kirim($konteks);

        $gcsList = $this->kirimanGcs($langkah);
        $this->assertSame([...self::SEMUA_KODE, ...self::SEMUA_KODE], array_map(fn($kiriman) => $kiriman['code']['code'], $gcsList));
        $this->assertSame([15, 9], [$gcsList[0]['valueQuantity']['value'], $gcsList[4]['valueQuantity']['value']]);
        $this->assertStringStartsWith('2027-01-01T08:20:00', $gcsList[0]['effectiveDate']);
        $this->assertStringStartsWith('2027-01-01T09:00:00', $gcsList[4]['effectiveDate']);
        $this->assertSame(['15 (E4 V5 M6)', '9 (E2 V3 M4)'], array_values(array_column(array_filter($langkah->pratinjau($konteks),
            fn($baris) => str_ends_with($baris['label'], 'GCS')), 'nilai')));
    }

    public function test_ri_teks_tak_terbaca_dilaporkan_di_kartu(): void
    {
        [$langkah, $konteks] = $this->siapkan('RI', [], 'sulit dinilai');
        $this->assertStringContainsString('sulit dinilai', json_encode($langkah->keadaan($konteks)));
        $langkah->kirim($konteks);
        $this->assertSame([], $this->kirimanGcs($langkah));

        [$langkahTerbaca, $konteksTerbaca] = $this->siapkan('RI', [], 'E4V5M6');
        $this->assertStringNotContainsString('tidak terbaca', json_encode($langkahTerbaca->keadaan($konteksTerbaca)));
    }

    #[DataProvider('jalur')]
    public function test_gcs_ditolak_tidak_menahan_tanda_vital(string $jalur): void
    {
        [$langkah, $konteks, $sumberData] = $this->siapkan($jalur, ['gcs' => 12], 'E4V5M6');
        $langkah->tolakGcs = true;
        try {
            $langkah->kirim($konteks);
            $this->fail('Penolakan harus diteruskan.');
        } catch (\RuntimeException $penolakan) {
            $this->assertSame('GCS ditolak', $penolakan->getMessage());
        }
        $this->assertCount(2, $langkah->kirimanList, 'Nadi pemeriksaan awal dan nadi observasi lanjutan tetap berangkat.');
        $this->assertStringContainsString('"obs-2"', json_encode($sumberData->tersimpan));
    }

    public static function jalur(): array
    {
        return [['UGD'], ['RI']];
    }

    public function test_layar_coding_menampilkan_gcs(): void
    {
        $baris = Z01TampilanCodingObservasi::barisTandaVital([['waktuPemeriksaan' => '01/01/2027 09:00:00', 'gcs' => 12]], [])[0];

        $this->assertSame('GCS 12', $baris['isi']);
        $this->assertSame('LOINC ' . self::TOTAL, $baris['kode']);
    }

    private function kirimanGcs(object $langkah): array
    {
        return array_values(array_filter($langkah->kirimanList, fn($kiriman) => in_array($kiriman['code']['code'], self::SEMUA_KODE, true)));
    }

    private function siapkan(string $jalur, array $gcsEntri, string $teksGcsPengkajianAwal = ''): array
    {
        // DB palsu: kolom IHS dijawab dari nilai pencariannya, tanpa koneksi.
        DB::swap(new class {
            private string $nilaiDicari = '';
            public function table(string $tabel): static { return $this; }
            public function where(string $kolom, string $nilai): static { $this->nilaiDicari = $nilai; return $this; }
            public function value(string $kolom): string { return 'ihs-' . $this->nilaiDicari; }
        });
        $sumberData = new class implements SumberDataKunjungan {
            public array $tersimpan = [];
            public function simpanKeySatuSehat(string $noKunjungan, array $nilaiPerKey): void { $this->tersimpan = array_merge($this->tersimpan, $nilaiPerKey); }
            public function jalur(): string { throw new \LogicException('tidak dipakai'); }
            public function baca(string $noKunjungan): array { throw new \LogicException('tidak dipakai'); }
            public function ihsPasien(array $dataKunjungan): string { throw new \LogicException('tidak dipakai'); }
            public function tanggal(string $teksTanggal, string $namaData): Carbon { throw new \LogicException('tidak dipakai'); }
        };
        $langkah = $jalur === 'UGD'
            ? new class(new SumberDataUgd()) extends ObservationUgd { use PencatatKirimanGcs; }
            : new class(new SumberDataRi()) extends ObservationRi { use PencatatKirimanGcs; };

        $entri = ['frekuensiNadi' => 90, 'waktuPemeriksaan' => '01/01/2027 09:00:00', 'pemeriksaCode' => 'pemeriksa'] + $gcsEntri;
        $dataKunjungan = ['regNo' => 'reg', 'drId' => 'dokter', 'satusehat' => ['encounterId' => 'enc-1'],
            'observasi' => ['observasiLanjutan' => ['tandaVital' => [$entri]]]] + ($jalur === 'UGD'
            ? ['rjDate' => '01/01/2027 08:00:00', 'pemeriksaan' => ['tandaVital' => ['frekuensiNadi' => '90', 'e' => '4', 'v' => '5', 'm' => '6', 'gcs' => 15]]]
            : ['entryDate' => '01/01/2027 08:00:00', 'pengkajianAwalPasienRawatInap' => [
                'bagian4PemeriksaanFisik' => ['tandaVital' => ['frekuensiNadi' => '90'],
                    'pemeriksaanSistemOrgan' => ['neurologi' => ['tingkatKesadaran' => ['pilihan' => ''], 'gcs' => $teksGcsPengkajianAwal]]],
                'bagian5CatatanDanTandaTangan' => ['jamPengkaji' => '01/01/2027 08:20:00'],
            ]]);

        return [$langkah, new KonteksKirim('1', $dataKunjungan, $sumberData, $langkah->keyMilik()), $sumberData];
    }
}

/** Mencatat kiriman Observation, tanpa jaringan. */
trait PencatatKirimanGcs
{
    public array $kirimanList = [];
    public bool $tolakGcs = false;

    public function createObservation(array $data): array
    {
        if ($this->tolakGcs && str_starts_with($data['code']['display'], 'Glasgow')) {
            throw new \RuntimeException('GCS ditolak');
        }
        $this->kirimanList[] = $data;

        return ['id' => 'obs-' . count($this->kirimanList)];
    }
}
