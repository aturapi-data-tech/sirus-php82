<?php

namespace Tests\Unit;

use App\Support\Pacs\OrthancClient;
use App\Support\Pacs\WorklistAlat;
use App\Support\Pacs\WorklistService;
use Tests\TestCase;

/** Worklist di layar alat: isi Orthanc disamakan dengan order yang belum difoto. */
class WorklistAlatTest extends TestCase
{
    /** @var array<string, array> */
    private array $orthanc = [];

    private array $order = [];

    private function sinkron(): array
    {
        $klien = $this->createMock(OrthancClient::class);
        $klien->method('worklistList')->willReturnCallback(fn () => array_map(fn ($id) => ['ID' => $id, 'Tags' => $this->orthanc[$id]], array_keys($this->orthanc)));
        $klien->method('simpanWorklist')->willReturnCallback(function ($id, $tag) { $this->orthanc[$id] = $tag; });
        $klien->method('hapusWorklist')->willReturnCallback(function ($id) { unset($this->orthanc[$id]); });
        $worklist = $this->createMock(WorklistService::class);
        $worklist->method('belumDifoto')->willReturnCallback(fn () => collect($this->order));

        return (new WorklistAlat($klien, $worklist))->sinkron();
    }

    private function order(array $ubah = []): object
    {
        return (object) ($ubah + ['src' => 'RJ', 'ref_no' => 10, 'dtl_no' => 2, 'reg_no' => '000000', 'reg_name' => 'BELAKANG^DEPAN', 'sex' => 'L', 'birth_date' => '1990-02-01 00:00:00',
            'rad_desc' => 'THORAX PA', 'radnum_no' => 'R-261222-00001', 'cito_status' => '0', 'klinis_desc' => null, 'dr_pengirim' => 'DOKTER', 'waktu_order' => now()->toDateTimeString()]);
    }

    public function test_order_ditambah_diperbarui_dan_dihapus(): void
    {
        config(['services.orthanc.worklist_aktif' => true]);
        $this->orthanc = ['milik-lain' => []];
        $this->order = [$this->order()];

        $this->assertSame(['tampil' => 1, 'ditulis' => 1, 'dihapus' => 0], $this->sinkron());
        $this->assertSame(0, $this->sinkron()['ditulis']);
        $tag = $this->orthanc['sirus-RJ-10-2'];
        $this->assertSame(['R-261222-00001', '000000', 'BELAKANG DEPAN', '19900201', 'M'], [$tag['AccessionNumber'], $tag['PatientID'], $tag['PatientName'], $tag['PatientBirthDate'], $tag['PatientSex']]);
        $this->assertMatchesRegularExpression('/^2\.25\.[1-9]\d{0,58}$/', $tag['StudyInstanceUID']);

        $this->order = [$this->order(['cito_status' => '1'])];
        $this->assertSame(1, $this->sinkron()['ditulis']);
        $this->assertSame($tag['StudyInstanceUID'], $this->orthanc['sirus-RJ-10-2']['StudyInstanceUID']);

        $this->order = [];
        $this->assertSame(1, $this->sinkron()['dihapus']);
        $this->assertSame(['milik-lain'], array_keys($this->orthanc));
    }

    public function test_saklar_mati_mengosongkan_daftar(): void
    {
        config(['services.orthanc.worklist_aktif' => false]);
        $this->orthanc = ['sirus-RJ-10-2' => []];
        $this->order = [$this->order()];

        $this->assertSame(['tampil' => 0, 'ditulis' => 0, 'dihapus' => 1], $this->sinkron());
    }

    public function test_modalitas_ae_title_dan_jadwal(): void
    {
        config(['services.orthanc.worklist_aktif' => true, 'services.orthanc.modalitas_rontgen' => 'CR', 'services.orthanc.aet_rontgen' => 'XRAY1', 'services.orthanc.aet_usg' => 'USG1']);
        $this->order = [$this->order(['dtl_no' => 1, 'waktu_order' => now()->subDay()->toDateTimeString()]), $this->order(['dtl_no' => 2, 'rad_desc' => 'USG ABDOMEN'])];
        $this->sinkron();

        $rontgen = $this->orthanc['sirus-RJ-10-1']['ScheduledProcedureStepSequence'][0];
        $usg = $this->orthanc['sirus-RJ-10-2']['ScheduledProcedureStepSequence'][0];
        $this->assertSame(['CR', 'XRAY1', now()->format('Ymd')], [$rontgen['Modality'], $rontgen['ScheduledStationAETitle'], $rontgen['ScheduledProcedureStepStartDate']]);
        $this->assertSame(['US', 'USG1'], [$usg['Modality'], $usg['ScheduledStationAETitle']]);
    }
}
