<?php

namespace Tests\Unit;

use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\SumberDataKunjungan;
use App\Services\SatuSehat\Kirim\Ugd\NyeriKesadaranUgd;
use App\Services\SatuSehat\Kirim\Ugd\SumberDataUgd;
use App\Support\Terminologi\C03ObservationNyeriKesadaran as C03;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** GCS & kesadaran UGD → Observation SATUSEHAT. Tanpa DB & tanpa jaringan. */
class GcsKesadaranUgdTest extends TestCase
{
    public function test_gcs_lengkap_mengirim_total_dan_tiga_komponen(): void
    {
        $gcs = C03::gcs(['e' => '2', 'v' => '3', 'm' => '4', 'gcs' => 15]);

        $this->assertSame(['9269-2', '9267-6', '9270-0', '9268-4'], array_column(array_column($gcs, 'code'), 'code'));
        $this->assertSame(9, $gcs[0]['valueQuantity']['value'], 'Total dihitung dari E+V+M, bukan dari kolom gcs.');
        $this->assertSame(['LA6554-5', 'LA6559-4', 'LA6565-1'], array_column(array_column(array_slice($gcs, 1), 'valueCodeableConcept'), 'code'));
        $this->assertSame('9 (E2 V3 M4)', C03::teksGcs(['e' => 2, 'v' => 3, 'm' => 4]));
    }

    public function test_gcs_belum_lengkap_atau_di_luar_skala_tanpa_total(): void
    {
        $this->assertSame(['9267-6', '9268-4'], array_column(array_column(C03::gcs(['e' => '4', 'v' => '', 'm' => '6']), 'code'), 'code'));
        $this->assertSame('E4 V- M6', C03::teksGcs(['e' => '4', 'v' => '', 'm' => '6']));
        $this->assertSame([], C03::gcs(['e' => '0', 'v' => 'T', 'm' => '7']));
        $this->assertSame([], C03::gcs([]));
        $this->assertSame('', C03::teksGcs([]));
    }

    #[DataProvider('kesadaran')]
    public function test_urutan_sumber_kesadaran(array $tandaVital, string $skrining, ?string $teks, ?string $snomed, bool $dariPemeriksaan): void
    {
        $observation = C03::kesadaranUgd($tandaVital, $skrining)[0] ?? null;

        $this->assertSame($teks, $observation['valueCodeableConcept']['text'] ?? null);
        $this->assertSame($snomed, $observation['valueCodeableConcept']['code'] ?? null);
        $this->assertSame($dariPemeriksaan, C03::kesadaranUgdDariPemeriksaan($tandaVital));
        if ($observation !== null) {
            $this->assertSame('exam', $observation['category'][0]['coding'][0]['code']);
        }
    }

    public static function kesadaran(): array
    {
        $sopor = ['disability' => ['disability' => 'Sopor']];

        return [
            'tingkat kesadaran didahulukan' => [['tingkatKesadaran' => 'Pasien Tidak Sadar / Unresponsive'] + $sopor, 'Gelisah', 'Pasien Tidak Sadar / Unresponsive', '422768004', true],
            'disability' => [$sopor, 'Gelisah', 'Sopor', '450847001', true],
            'disability coma' => [['disability' => ['disability' => 'Coma']], '', 'Coma', '422768004', true],
            'disability tanpa padanan' => [['disability' => ['disability' => 'Apatis']], '', 'Apatis', null, true],
            'cadangan skrining' => [['disability' => ['disability' => '']], 'Gelisah', 'Gelisah', null, false],
            'semua kosong' => [[], '', null, null, false],
        ];
    }

    public function test_kirim_memakai_waktu_pemeriksaan_dan_perbarui_id_lama(): void
    {
        $tandaVital = ['disability' => ['disability' => 'Sopor'], 'e' => '2', 'v' => '3', 'm' => '4', 'waktuPemeriksaan' => '01/01/2027 01:40:00', 'perawatPemeriksaCode' => 'pemeriksa'];
        [$langkah, $konteks, $sumberData] = $this->siapkan($tandaVital, [
            'nyeriKesadaranIdPerItem' => ['kesadaran|67775-7' => 'obs-lama'],
            'nyeriKesadaranObservationIds' => ['obs-lama'],
            'nyeriKesadaranSidikPerItem' => ['kesadaran|67775-7' => 'sidik-skrining'],
        ]);

        $langkah->kirim($konteks);

        $this->assertSame(['67775-7', '9269-2', '9267-6', '9270-0', '9268-4'], array_map(fn($kiriman) => $kiriman['code']['code'], $langkah->kirimanList));
        $this->assertSame('obs-lama', $langkah->kirimanList[0]['idDiperbarui'], 'Kesadaran yang sudah terkirim diperbarui, bukan dikirim dobel.');
        foreach ($langkah->kirimanList as $kiriman) {
            $this->assertStringStartsWith('2027-01-01T01:40:00', $kiriman['effectiveDate']);
            $this->assertSame('ihs-pemeriksa', $kiriman['performerId']);
        }
        $this->assertSame('obs-lama', $sumberData->tersimpan['nyeriKesadaranIdPerItem']['kesadaran|67775-7']);
        $this->assertCount(5, $sumberData->tersimpan['nyeriKesadaranObservationIds']);

        $langkah->kirimanList = [];
        $langkah->kirim($konteks);
        $this->assertSame([], $langkah->kirimanList, 'Isi sama tidak dikirim ulang.');
    }

    public function test_waktu_pemeriksaan_kosong_memakai_tanggal_masuk(): void
    {
        [$langkah, $konteks] = $this->siapkan(['e' => '4', 'v' => '5', 'm' => '6'], []);
        $langkah->kirim($konteks);

        $this->assertCount(4, $langkah->kirimanList);
        $this->assertStringStartsWith('2027-01-01T01:27:27', $langkah->kirimanList[0]['effectiveDate']);
        $this->assertSame('ihs-penerima', $langkah->kirimanList[0]['performerId']);
    }

    private function siapkan(array $tandaVital, array $satuSehat): array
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
        $langkah = new class(new SumberDataUgd()) extends NyeriKesadaranUgd {
            public array $kirimanList = [];
            public function createObservation(array $data): array
            {
                $this->kirimanList[] = $data + ['idDiperbarui' => $this->idPerbaruiSatuSehat];

                return ['id' => 'obs-' . count($this->kirimanList)];
            }
        };
        $dataKunjungan = ['regNo' => 'reg', 'drId' => 'dokter', 'anamnesa' => ['pengkajianPerawatan' => ['perawatPenerimaCode' => 'penerima']],
            'rjDate' => '01/01/2027 01:27:27', 'pemeriksaan' => ['tandaVital' => $tandaVital],
            'satusehat' => ['encounterId' => 'enc-1'] + $satuSehat];

        return [$langkah, new KonteksKirim('1', $dataKunjungan, $sumberData, $langkah->keyMilik()), $sumberData];
    }
}
