<?php

namespace Tests\Unit;

use App\Support\Pacs\AlatPacs;
use App\Support\Pacs\OrthancClient;
use App\Support\Pacs\WorklistAlat;
use App\Support\Pacs\WorklistService;
use Tests\TestCase;

/** Worklist di layar alat: isi Orthanc disamakan dengan order yang belum difoto, per alat di Master Alat PACS. */
class WorklistAlatTest extends TestCase
{
    /** @var array<string, array> */
    private array $orthanc = [];

    /** @var array<string, array> DicomModalities Orthanc */
    private array $modalitas = [];

    private array $order = [];

    private array $entriAlat = [];

    private array $alat = [];

    /** @var list<array> poliIdList yang diminta ke alatBelumDifoto() */
    private array $permintaanAlat = [];

    private function sinkron(): array
    {
        return $this->worklistAlat()->sinkron();
    }

    private function worklistAlat(): WorklistAlat
    {
        $klien = $this->createMock(OrthancClient::class);
        $klien->method('worklistList')->willReturnCallback(fn () => array_map(fn ($id) => ['ID' => $id, 'Tags' => $this->orthanc[$id]], array_keys($this->orthanc)));
        $klien->method('simpanWorklist')->willReturnCallback(function ($id, $tag) { $this->orthanc[$id] = $tag; });
        $klien->method('hapusWorklist')->willReturnCallback(function ($id) { unset($this->orthanc[$id]); });
        $klien->method('modalitasList')->willReturnCallback(fn () => $this->modalitas);
        $klien->method('simpanModalitas')->willReturnCallback(function ($nama, $setelan) { $this->modalitas[$nama] = $setelan + ['Manufacturer' => 'Generic']; });
        $klien->method('hapusModalitas')->willReturnCallback(function ($nama) { unset($this->modalitas[$nama]); });
        $worklist = $this->createMock(WorklistService::class);
        $worklist->method('belumDifoto')->willReturnCallback(fn () => collect($this->order));
        $worklist->method('alatBelumDifoto')->willReturnCallback(function ($awal, $poliIdList) {
            $this->permintaanAlat[] = $poliIdList;

            return collect($this->entriAlat);
        });
        $alatPacs = $this->createMock(AlatPacs::class);
        $alatPacs->method('terdaftarList')->willReturnCallback(fn () => collect($this->alat));

        return new WorklistAlat($klien, $worklist, $alatPacs);
    }

    private function order(array $ubah = []): object
    {
        return (object) ($ubah + ['src' => 'RJ', 'ref_no' => 10, 'dtl_no' => 2, 'reg_no' => '000000', 'reg_name' => 'BELAKANG^DEPAN', 'sex' => 'L', 'birth_date' => '1990-02-01 00:00:00',
            'rad_desc' => 'THORAX PA', 'radnum_no' => 'R-261222-00001', 'cito_status' => '0', 'klinis_desc' => null, 'dr_pengirim' => 'DOKTER', 'waktu_order' => now()->toDateTimeString()]);
    }

    private function entriAlat(array $ubah = []): object
    {
        return (object) ($ubah + ['src' => 'RJ', 'ref_no' => '20', 'nomor' => 'A1001', 'modalitas' => 'US', 'alat_id' => null, 'pemeriksaan' => 'USG Kandungan', 'klinis' => 'G1P0',
            'poli_id' => '6', 'reg_no' => '000001', 'reg_name' => 'BELAKANG DEPAN', 'sex' => 'P', 'birth_date' => '1995-03-04 00:00:00', 'dr_pengirim' => 'DOKTER', 'waktu_order' => now()->toDateTimeString()]);
    }

    private function alat(int $alatId, string $modalitas, string $lokasi, ?string $poliId = null): object
    {
        return (object) ['alat_id' => $alatId, 'alat_name' => "Alat {$alatId}", 'ae_title' => "ALAT{$alatId}", 'ip_alat' => "10.0.0.{$alatId}", 'port_alat' => 104,
            'modalitas' => $modalitas, 'lokasi' => $lokasi, 'poli_id' => $poliId, 'poli_desc' => null];
    }

    public function test_order_ditambah_diperbarui_dan_dihapus(): void
    {
        config(['services.orthanc.worklist_aktif' => true]);
        $this->alat = [$this->alat(1, 'DX', 'RAD')];
        $this->orthanc = ['milik-lain' => []];
        $this->order = [$this->order()];

        $this->assertSame(['tampil' => 1, 'ditulis' => 1, 'dihapus' => 0, 'alat' => 1], $this->sinkron());
        $this->assertSame(0, $this->sinkron()['ditulis']);
        $tag = $this->orthanc['sirus-RJ-10-2-1'];
        $this->assertSame(['R-261222-00001', '000000', 'BELAKANG DEPAN', '19900201', 'M'], [$tag['AccessionNumber'], $tag['PatientID'], $tag['PatientName'], $tag['PatientBirthDate'], $tag['PatientSex']]);
        $this->assertMatchesRegularExpression('/^2\.25\.[1-9]\d{0,58}$/', $tag['StudyInstanceUID']);

        $this->order = [$this->order(['cito_status' => '1'])];
        $this->assertSame(1, $this->sinkron()['ditulis']);
        $this->assertSame($tag['StudyInstanceUID'], $this->orthanc['sirus-RJ-10-2-1']['StudyInstanceUID']);

        $this->order = [];
        $this->assertSame(1, $this->sinkron()['dihapus']);
        $this->assertSame(['milik-lain'], array_keys($this->orthanc));
    }

    public function test_saklar_mati_mengosongkan_daftar(): void
    {
        config(['services.orthanc.worklist_aktif' => false]);
        $this->alat = [$this->alat(1, 'DX', 'RAD')];
        $this->orthanc = ['sirus-RJ-10-2-1' => [], 'sirus-RJ-10-2' => []];
        $this->order = [$this->order()];

        $this->assertSame(['tampil' => 0, 'ditulis' => 0, 'dihapus' => 2, 'alat' => 1], $this->sinkron());
    }

    public function test_tanpa_alat_tidak_ada_worklist(): void
    {
        config(['services.orthanc.worklist_aktif' => true]);
        $this->order = [$this->order()];

        $this->assertSame(0, $this->sinkron()['tampil']);
        $this->assertSame([], $this->permintaanAlat);
    }

    public function test_order_radiologi_ke_alat_radiologi_sesuai_modalitas(): void
    {
        config(['services.orthanc.worklist_aktif' => true]);
        $this->alat = [$this->alat(1, 'CR', 'RAD'), $this->alat(2, 'DX', 'RAD'), $this->alat(3, 'US', 'RAD'), $this->alat(4, 'US', 'ALAT', '6')];
        $this->order = [$this->order(['dtl_no' => 1, 'waktu_order' => now()->subDay()->toDateTimeString()]), $this->order(['dtl_no' => 2, 'rad_desc' => 'USG ABDOMEN'])];
        $this->sinkron();

        // Foto rontgen tampil di kedua alat rontgen (CR & DX) dengan kode modalitas alatnya masing-masing.
        $this->assertEqualsCanonicalizing(['sirus-RJ-10-1-1', 'sirus-RJ-10-1-2', 'sirus-RJ-10-2-3'], array_keys($this->orthanc));
        $rontgenCr = $this->orthanc['sirus-RJ-10-1-1']['ScheduledProcedureStepSequence'][0];
        $rontgenDx = $this->orthanc['sirus-RJ-10-1-2']['ScheduledProcedureStepSequence'][0];
        $usg = $this->orthanc['sirus-RJ-10-2-3']['ScheduledProcedureStepSequence'][0];
        $this->assertSame(['CR', 'ALAT1', now()->format('Ymd')], [$rontgenCr['Modality'], $rontgenCr['ScheduledStationAETitle'], $rontgenCr['ScheduledProcedureStepStartDate']]);
        $this->assertSame(['DX', 'ALAT2'], [$rontgenDx['Modality'], $rontgenDx['ScheduledStationAETitle']]);
        $this->assertSame(['US', 'ALAT3'], [$usg['Modality'], $usg['ScheduledStationAETitle']]);
    }

    public function test_pemeriksaan_alat_ke_alat_poli_sesuai_poli(): void
    {
        config(['services.orthanc.worklist_aktif' => true]);
        $this->alat = [$this->alat(1, 'US', 'ALAT', '6'), $this->alat(2, 'US', 'ALAT', '7'), $this->alat(3, 'US', 'RAD'), $this->alat(4, 'DX', 'ALAT', '6')];
        $this->entriAlat = [$this->entriAlat(), $this->entriAlat(['src' => 'UGD', 'nomor' => 'A1002', 'poli_id' => null])];
        $this->sinkron();

        $this->assertSame([['6', '7']], $this->permintaanAlat);
        // RJ poli 6 hanya ke USG poli 6; UGD ke semua USG poli. Alat radiologi & alat poli DX tidak menerima.
        $this->assertEqualsCanonicalizing(['sirus-A1001-1', 'sirus-A1002-1', 'sirus-A1002-2'], array_keys($this->orthanc));
        $tag = $this->orthanc['sirus-A1001-1'];
        $this->assertSame(['A1001', '000001', 'F', 'USG Kandungan', 'G1P0'], [$tag['AccessionNumber'], $tag['PatientID'], $tag['PatientSex'], $tag['RequestedProcedureDescription'], $tag['ReasonForTheRequestedProcedure']]);
        $this->assertSame(['US', 'ALAT1', 'A1001'], [$tag['ScheduledProcedureStepSequence'][0]['Modality'], $tag['ScheduledProcedureStepSequence'][0]['ScheduledStationAETitle'], $tag['RequestedProcedureID']]);
    }

    public function test_alat_tanpa_poli_menerima_rj_semua_poli_dan_nilai_lama_poli_tetap_dibaca(): void
    {
        config(['services.orthanc.worklist_aktif' => true]);
        $this->alat = [$this->alat(1, 'US', 'ALAT'), $this->alat(2, 'US', 'POLI', '7')];
        $this->entriAlat = [$this->entriAlat(['poli_id' => '6'])];
        $this->sinkron();

        $this->assertSame([null], $this->permintaanAlat);
        $this->assertSame(['sirus-A1001-1'], array_keys($this->orthanc));
    }

    public function test_worklist_hanya_ke_alat_yang_dipilih_dokter(): void
    {
        config(['services.orthanc.worklist_aktif' => true]);
        $this->alat = [$this->alat(3, 'US', 'ALAT'), $this->alat(4, 'US', 'ALAT')];
        $this->entriAlat = [$this->entriAlat(['alat_id' => 4]), $this->entriAlat(['nomor' => 'A1002', 'alat_id' => 99])];
        $this->sinkron();

        // A1002: alat pilihannya sudah tidak ada, jadi ke semua alat bermodalitas sama.
        $this->assertEqualsCanonicalizing(['sirus-A1001-4', 'sirus-A1002-3', 'sirus-A1002-4'], array_keys($this->orthanc));
    }

    public function test_alat_didaftarkan_di_orthanc_tanpa_menyentuh_node_lain(): void
    {
        config(['services.orthanc.worklist_aktif' => false]);
        $this->modalitas = ['satusehat-router' => ['AET' => 'DCMROUTER'], 'sirus-alat-9' => ['AET' => 'LAMA']];
        $this->alat = [$this->alat(1, 'US', 'ALAT', '6')];

        $this->assertSame(['didaftarkan' => 1, 'dihapus' => 1], $this->worklistAlat()->sinkronModalitas());
        $this->assertEqualsCanonicalizing(['satusehat-router', 'sirus-alat-1'], array_keys($this->modalitas));
        $this->assertSame(['ALAT1', '10.0.0.1', 104, true], [$this->modalitas['sirus-alat-1']['AET'], $this->modalitas['sirus-alat-1']['Host'], $this->modalitas['sirus-alat-1']['Port'], $this->modalitas['sirus-alat-1']['AllowFindWorklist']]);
        // Orthanc menambah setelan sendiri (Manufacturer); tidak dianggap berubah.
        $this->assertSame(['didaftarkan' => 0, 'dihapus' => 0], $this->worklistAlat()->sinkronModalitas());
    }
}
