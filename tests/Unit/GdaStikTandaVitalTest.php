<?php

namespace Tests\Unit;

use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\Ri\ObservationRi;
use App\Services\SatuSehat\Kirim\Ri\SumberDataRi;
use App\Services\SatuSehat\Kirim\Rj\ObservationRj;
use App\Services\SatuSehat\Kirim\Rj\SumberDataRj;
use App\Services\SatuSehat\Kirim\SumberDataKunjungan;
use App\Services\SatuSehat\Kirim\Ugd\ObservationUgd;
use App\Services\SatuSehat\Kirim\Ugd\SumberDataUgd;
use App\Support\Terminologi\Z01TampilanCodingObservasi;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** GDA stik di tanda vital RJ/UGD/RI → Observation SATUSEHAT. Tanpa DB & tanpa jaringan. */
class GdaStikTandaVitalTest extends TestCase
{
    private const GDA = '41653-7';

    #[DataProvider('jalur')]
    public function test_gda_terkirim_terakhir_dengan_waktunya_sendiri(string $jalur, array $waktuGdaList): void
    {
        [$langkah, $konteks, $sumberData] = $this->siapkan($jalur, '250');
        $langkah->kirim($konteks);

        $kodeList = array_map(fn($kiriman) => $kiriman['code']['code'], $langkah->kirimanList);
        $jumlahGda = count($waktuGdaList);
        $this->assertSame(array_fill(0, $jumlahGda, self::GDA), array_slice($kodeList, -$jumlahGda));
        $this->assertNotContains(self::GDA, array_slice($kodeList, 0, -$jumlahGda));
        foreach (array_slice($langkah->kirimanList, -$jumlahGda) as $urutan => $kiriman) {
            $this->assertSame(['value' => 250.0, 'unit' => 'mg/dL', 'system' => 'http://unitsofmeasure.org', 'code' => 'mg/dL'], $kiriman['valueQuantity']);
            $this->assertStringStartsWith($waktuGdaList[$urutan], $kiriman['effectiveDate']);
        }
        $barisGda = array_filter($langkah->pratinjau($konteks), fn($baris) => $baris['ket'] === 'LOINC ' . self::GDA);
        $this->assertCount($jumlahGda, $barisGda);

        $langkah->kirimanList = [];
        $langkah->kirim($konteks);
        $this->assertSame([], $langkah->kirimanList, 'Isi sama tidak dikirim ulang.');
    }

    public static function jalur(): array
    {
        return [
            'RJ' => ['RJ', ['2027-01-01T08:00:00']],
            'UGD + observasi lanjutan' => ['UGD', ['2027-01-01T08:10:00', '2027-01-01T09:00:00']],
            'RI + observasi lanjutan' => ['RI', ['2027-01-01T08:20:00', '2027-01-01T09:00:00']],
        ];
    }

    #[DataProvider('jalur')]
    public function test_gda_ditolak_tidak_menahan_tanda_vital_lain(string $jalur): void
    {
        [$langkah, $konteks, $sumberData] = $this->siapkan($jalur, '250');
        $langkah->tolakGda = true;
        try {
            $langkah->kirim($konteks);
            $this->fail('Penolakan harus diteruskan ke MesinKirim.');
        } catch (\RuntimeException $penolakan) {
            $this->assertSame('GDA ditolak', $penolakan->getMessage());
        }
        // Nadi pemeriksaan awal (+ BB) dan nadi tiap entri observasi lanjutan sudah tercatat.
        $idTersimpan = json_encode($sumberData->tersimpan);
        foreach ($langkah->kirimanList as $urutan => $kiriman) {
            $this->assertStringContainsString('"obs-' . ($urutan + 1) . '"', $idTersimpan);
        }
        $this->assertNotEmpty($langkah->kirimanList);
    }

    #[DataProvider('nilaiTidakSah')]
    public function test_gda_kosong_nol_atau_bukan_angka_tidak_dikirim(string $nilaiGda): void
    {
        foreach (['RJ', 'UGD', 'RI'] as $jalur) {
            [$langkah, $konteks] = $this->siapkan($jalur, $nilaiGda);
            $langkah->kirim($konteks);
            $this->assertNotContains(self::GDA, array_map(fn($kiriman) => $kiriman['code']['code'], $langkah->kirimanList), $jalur);
            $this->assertNotContains('LOINC ' . self::GDA, array_column($langkah->pratinjau($konteks), 'ket'), $jalur);
        }
    }

    public static function nilaiTidakSah(): array
    {
        return ['kosong' => [''], 'nol' => ['0'], 'strip' => ['-'], 'HI' => ['HI']];
    }

    #[DataProvider('jalur')]
    public function test_kunjungan_lama_hanya_menambah_gda(string $jalur, array $waktuGdaList): void
    {
        [$langkah, $konteks, $sumberData] = $this->siapkan($jalur, '');
        $langkah->kirim($konteks);
        [$langkahSekarang, $konteksSekarang] = $this->siapkan($jalur, '250', $sumberData->tersimpan);
        $langkahSekarang->kirim($konteksSekarang);

        $this->assertSame(array_fill(0, count($waktuGdaList), self::GDA), array_map(fn($kiriman) => $kiriman['code']['code'], $langkahSekarang->kirimanList));
    }

    public function test_layar_coding_menampilkan_gda(): void
    {
        $baris = Z01TampilanCodingObservasi::barisTandaVital([['waktuPemeriksaan' => '01/01/2027 09:00:00', 'gda' => '250']], [])[0];

        $this->assertSame('GDA (stik) 250 mg/dL', $baris['isi']);
        $this->assertSame('LOINC ' . self::GDA, $baris['kode']);
    }

    private function siapkan(string $jalur, string $nilaiGda, array $satuSehat = []): array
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
        $langkah = match ($jalur) {
            'RJ' => new class(new SumberDataRj()) extends ObservationRj { use PencatatKirimanObservation; },
            'UGD' => new class(new SumberDataUgd()) extends ObservationUgd { use PencatatKirimanObservation; },
            'RI' => new class(new SumberDataRi()) extends ObservationRi { use PencatatKirimanObservation; },
        };

        $tandaVital = ['frekuensiNadi' => '90', 'gda' => $nilaiGda];
        $observasi = ['observasiLanjutan' => ['tandaVital' => [
            $tandaVital + ['waktuPemeriksaan' => '01/01/2027 09:00:00', 'pemeriksaCode' => 'pemeriksa'],
        ]]];
        $dataKunjungan = ['regNo' => 'reg', 'drId' => 'dokter', 'satusehat' => ['encounterId' => 'enc-1'] + $satuSehat] + match ($jalur) {
            'RJ' => ['rjDate' => '01/01/2027 08:00:00', 'pemeriksaan' => ['tandaVital' => $tandaVital, 'nutrisi' => ['bb' => '60']]],
            'UGD' => ['rjDate' => '01/01/2027 08:00:00', 'observasi' => $observasi,
                'pemeriksaan' => ['tandaVital' => $tandaVital + ['waktuPemeriksaan' => '01/01/2027 08:10:00'], 'nutrisi' => ['bb' => '60']]],
            'RI' => ['entryDate' => '01/01/2027 08:00:00', 'observasi' => $observasi, 'pengkajianAwalPasienRawatInap' => [
                'bagian4PemeriksaanFisik' => ['tandaVital' => $tandaVital + ['bb' => '60']],
                'bagian5CatatanDanTandaTangan' => ['jamPengkaji' => '01/01/2027 08:20:00'],
            ]],
        };

        return [$langkah, new KonteksKirim('1', $dataKunjungan, $sumberData, $langkah->keyMilik()), $sumberData];
    }
}

/** Mencatat kiriman Observation, tanpa jaringan. */
trait PencatatKirimanObservation
{
    public array $kirimanList = [];
    public bool $tolakGda = false;

    public function createObservation(array $data): array
    {
        if ($this->tolakGda && $data['code']['code'] === '41653-7') {
            throw new \RuntimeException('GDA ditolak');
        }
        $this->kirimanList[] = $data;

        return ['id' => 'obs-' . count($this->kirimanList)];
    }
}
