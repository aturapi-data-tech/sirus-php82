<?php

namespace Tests\Feature;

use App\Models\User;
use Closure;
use Illuminate\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Panel rujukan SATUSEHAT (UGD/RI/RJ): petugas diberi tahu bila Condition belum dikirim, tetapi
 * rujukan tidak pernah ditahan karenanya. Database sqlite di memori, HTTP dipalsukan.
 */
class RujukanDiagnosaBelumDikirimTest extends TestCase
{
    private const NO_KUNJUNGAN = 501;
    private const PERINGATAN = 'Diagnosa belum dikirim ke SATUSEHAT';
    private const TOAST_TANPA_DIAGNOSA = 'Rujukan terkirim tanpa diagnosa, karena Condition belum dikirim ke SATUSEHAT.';
    private const KETERANGAN_LAMA = 'Perubahan tersimpan otomatis ke kunjungan ini';

    /** modul => [komponen, prop kunci, tabel, view, kolom kunci, kolom JSON] */
    private const PANEL = [
        'ugd' => ['pages::transaksi.ugd.emr-ugd.rujukan-kompetensi.rm-rujukan-kompetensi-fhir-ugd-actions', 'rjNo', 'rstxn_ugdhdrs', 'rsview_ugdkasir', 'rj_no', 'datadaftarugd_json'],
        'ri' => ['pages::transaksi.ri.emr-ri.rujukan-kompetensi.rm-rujukan-kompetensi-fhir-ri-actions', 'riHdrNo', 'rstxn_rihdrs', 'rsview_rihdrs', 'rihdr_no', 'datadaftarri_json'],
        'rj' => ['pages::transaksi.rj.emr-rj.rujukan-kompetensi.rm-rujukan-kompetensi-fhir-rj-actions', 'rjNo', 'rstxn_rjhdrs', 'rsview_rjkasir', 'rj_no', 'datadaftarpolirj_json'],
    ];

    private const KOLOM_KUNJUNGAN = [
        'reg_no', 'reg_name', 'rj_status', 'ri_status', 'dr_id', 'dr_name', 'poli_id', 'poli_desc', 'rj_date', 'shift',
        'klaim_id', 'klaim_desc', 'txn_status', 'erm_status', 'vno_sep', 'no_antrian', 'no_sep', 'nobooking',
        'waktu_masuk_poli', 'waktu_masuk_apt', 'waktu_selesai_pelayanan', 'kd_dr_bpjs', 'kd_poli_bpjs', 'entry_id',
        'entry_desc', 'bangsal_id', 'bangsal_name', 'room_id', 'room_name', 'bed_no', 'admin_age', 'police_case',
        'entry_date', 'exit_date',
    ];

    /** Dijalankan saat panel menanyakan status Task, yaitu sesudah panel dibuka dan sebelum rujukan dikirim. */
    private ?Closure $saatTaskDibaca = null;
    private bool $taskTerbaca = true;
    private bool $bolehKirim = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        DB::connection()->getPdo()->sqliteCreateFunction('to_char', fn ($nilai) => $nilai);

        foreach (self::PANEL as [, , $tabel, $view, $kolomKunci, $kolomJson]) {
            Schema::create($tabel, function (Blueprint $table) use ($kolomKunci, $kolomJson) {
                $table->integer($kolomKunci);
                foreach ([...self::KOLOM_KUNJUNGAN, $kolomJson] as $kolom) {
                    $table->text($kolom)->nullable();
                }
            });
            DB::statement("create view {$view} as select * from {$tabel}");
        }
        foreach ([
            'web_log_status' => ['code', 'date_ref', 'response', 'http_req', 'http_payload', 'requestTransferTime'],
            'rsmst_pasiens' => [
                'reg_no', 'patient_uuid', 'reg_name', 'meta_data_pasien_json', 'reg_date', 'nokartu_bpjs', 'nik_bpjs', 'sex',
                'birth_date', 'birth_place', 'blood', 'marital_status', 'rel_id', 'edu_id', 'job_id', 'kk', 'nyonya', 'no_kk',
                'address', 'des_id', 'rt', 'rw', 'kec_id', 'kab_id', 'prop_id', 'phone',
            ],
            'rsmst_doctors' => ['dr_id', 'dr_uuid', 'dr_name'],
            // Dibaca komponen anak (data pasien & LOV); dibiarkan kosong.
            'rsmst_klaimtypes' => ['klaim_id', 'klaim_status', 'klaim_desc'],
            'rsmst_entrytypes' => ['entry_id', 'entry_desc'],
            'rsmst_religions' => ['rel_id', 'rel_desc'],
            'rsmst_educations' => ['edu_id', 'edu_desc'],
            'rsmst_jobs' => ['job_id', 'job_name'],
            'rsmst_desas' => ['des_id', 'des_name'],
            'rsmst_kecamatans' => ['kec_id', 'kec_name'],
            'rsmst_kabupatens' => ['kab_id', 'kab_name', 'prop_id'],
            'rsmst_propinsis' => ['prop_id', 'prop_name'],
            'rsmst_mstdiags' => ['diag_id', 'diag_desc', 'icdx'],
        ] as $tabel => $kolomList) {
            Schema::create($tabel, function (Blueprint $table) use ($kolomList) {
                foreach ($kolomList as $kolom) {
                    $table->text($kolom)->nullable();
                }
            });
        }
        DB::table('rsmst_pasiens')->insert(['reg_no' => 'RM001', 'patient_uuid' => 'P-UJI']);
        DB::table('rsmst_doctors')->insert(['dr_id' => 'D1', 'dr_uuid' => 'N-UJI', 'dr_name' => 'DOKTER UJI']);

        config([
            'satusehat.base_url' => 'https://satusehat.test/fhir/',
            'satusehat.auth_url' => 'https://satusehat.test/oauth/',
            'satusehat.client_id' => 'uji',
            'satusehat.secret_id' => 'uji',
            'satusehat.organization_id' => 'ORG-KITA',
        ]);
        Cache::put('satusehat_rujukan_access_token', 'token-uji', 300);
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/Task?_id=')) {
                ($this->saatTaskDibaca ?? fn () => null)();

                return $this->taskTerbaca
                    ? Http::response(['resourceType' => 'Bundle', 'entry' => [['resource' => ['resourceType' => 'Task', 'id' => 'TASK-1', 'output' => [['valueCoding' => ['code' => 'accepted']]]]]]])
                    : Http::response('gangguan', 503);
            }
            if (str_contains($request->url(), '/Organization/')) {
                return Http::response(['resourceType' => 'Organization', 'address' => [['city' => 'KOTA UJI']]]);
            }
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/ServiceRequest')) {
                return Http::response(['resourceType' => 'ServiceRequest', 'id' => 'SR-1', 'identifier' => [['system' => 'http://sys-ids.kemkes.go.id/referral-number-satusehat', 'value' => 'NO-UJI-1']]], 201);
            }

            return Http::response('tidak dikenal', 500);
        });

        $gate = new Gate($this->app, fn () => auth()->user());
        $gate->before(fn ($user, string $izin) => $this->bolehKirim || !str_ends_with($izin, 'kirimRujukanKompetensi'));
        $this->app->instance(GateContract::class, $gate);
        $this->actingAs(new class extends User {
            public function hasRole($roles, ?string $guard = null): bool
            {
                return false;
            }
        });
    }

    public static function modul(): array
    {
        return ['UGD' => ['ugd'], 'RI' => ['ri'], 'RJ' => ['rj']];
    }

    private function simpanKunjungan(string $modul, array $conditionIds, array $rujukan = []): void
    {
        [, $kunci, $tabel, , $kolomKunci, $kolomJson] = self::PANEL[$modul];
        $dokumen = [
            $kunci => self::NO_KUNJUNGAN,
            'satusehat' => ['encounterId' => 'ENC-1', 'conditionIds' => $conditionIds],
            'rujukanKompetensiFhir' => $rujukan + [
                'jalur' => 'igd', 'kodeDiagnosa' => 'I21.9', 'kandidatIdx' => 0,
                'kandidatList' => [['orgId' => 'ORG-TUJUAN', 'nama' => 'RS TUJUAN UJI']],
                'taskKandidatId' => 'TASK-0', 'carePlanId' => 'CP-1', 'taskApprovalId' => 'TASK-1',
                'approvalOrgId' => 'ORG-TUJUAN', 'statusApproval' => 'accepted',
            ],
        ];
        DB::table($tabel)->where($kolomKunci, self::NO_KUNJUNGAN)->delete();
        DB::table($tabel)->insert([$kolomKunci => self::NO_KUNJUNGAN, 'reg_no' => 'RM001', 'dr_id' => 'D1', $kolomJson => json_encode($dokumen)]);
    }

    /** Meniru menu Satu Sehat yang mengirim Condition: hanya conditionIds yang berubah. */
    private function kirimCondition(string $modul, array $conditionIds): void
    {
        [, , $tabel, , $kolomKunci, $kolomJson] = self::PANEL[$modul];
        $dokumen = json_decode(DB::table($tabel)->where($kolomKunci, self::NO_KUNJUNGAN)->value($kolomJson), true);
        $dokumen['satusehat']['conditionIds'] = $conditionIds;
        DB::table($tabel)->where($kolomKunci, self::NO_KUNJUNGAN)->update([$kolomJson => json_encode($dokumen)]);
    }

    private function panel(string $modul): Testable
    {
        [$komponen, $kunci] = self::PANEL[$modul];

        return Livewire::withoutLazyLoading()->test($komponen, [$kunci => self::NO_KUNJUNGAN]);
    }

    private function rujukanTerkirim(): array
    {
        $terkirimList = Http::recorded(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/ServiceRequest'));
        $this->assertCount(1, $terkirimList);

        return json_decode($terkirimList->first()[0]->body(), true);
    }

    #[DataProvider('modul')]
    public function test_diagnosa_kosong_diperingatkan_dan_rujukan_tetap_terkirim(string $modul): void
    {
        $this->simpanKunjungan($modul, []);

        $panel = $this->panel($modul)->call('openModal')
            ->assertSee(self::PERINGATAN)->assertSee('Kirim Condition dulu, baru rujukan.')
            ->assertSeeHtml('wire:click="kirimRujukan"')
            ->assertDontSee(self::KETERANGAN_LAMA)
            ->call('kirimRujukan')
            ->assertDispatched('toast', fn ($nama, $isi) => $isi['type'] === 'success' && str_contains($isi['message'], 'NO-UJI-1'))
            ->assertDispatched('toast', type: 'warning', message: self::TOAST_TANPA_DIAGNOSA)
            ->assertDontSee(self::PERINGATAN)->assertSee(self::KETERANGAN_LAMA);

        $this->assertSame('NO-UJI-1', $panel->get('formRujukan.hasil.noRujukanSatuSehat'));
        $this->assertArrayNotHasKey('reasonReference', $this->rujukanTerkirim());
    }

    #[DataProvider('modul')]
    public function test_diagnosa_ada_ikut_terkirim(string $modul): void
    {
        $this->simpanKunjungan($modul, ['C-1', 'C-2']);

        $this->panel($modul)->call('openModal')
            ->assertSee('2 diagnosa akan ikut terkirim')->assertDontSee(self::PERINGATAN)
            ->call('kirimRujukan')
            ->assertNotDispatched('toast', type: 'warning', message: self::TOAST_TANPA_DIAGNOSA);

        $this->assertSame([['reference' => 'Condition/C-1'], ['reference' => 'Condition/C-2']], $this->rujukanTerkirim()['reasonReference']);
    }

    #[DataProvider('modul')]
    public function test_condition_yang_dikirim_setelah_panel_dibuka_ikut_terbaca(string $modul): void
    {
        $this->simpanKunjungan($modul, []);
        $panel = $this->panel($modul)->call('openModal')->assertSee(self::PERINGATAN);

        // Tepat sebelum kirim: dokumen berubah saat status Task sedang ditanyakan.
        $this->saatTaskDibaca = fn () => $this->kirimCondition($modul, ['C-BARU']);
        $panel->call('kirimRujukan')->assertNotDispatched('toast', type: 'warning', message: self::TOAST_TANPA_DIAGNOSA);

        $this->assertSame([['reference' => 'Condition/C-BARU']], $this->rujukanTerkirim()['reasonReference']);
    }

    #[DataProvider('modul')]
    public function test_cek_status_dan_buka_panel_menyegarkan_peringatan(string $modul): void
    {
        $this->simpanKunjungan($modul, []);
        $panel = $this->panel($modul)->assertSee(self::PERINGATAN);

        $this->kirimCondition($modul, ['C-1']);
        $panel->call('openModal')->assertSee('1 diagnosa akan ikut terkirim');

        // Juga saat status Task-nya sendiri gagal dibaca.
        $this->taskTerbaca = false;
        $this->kirimCondition($modul, []);
        $panel->call('cekStatusApproval')->assertSee(self::PERINGATAN);

        $this->taskTerbaca = true;
        $this->kirimCondition($modul, ['C-1', 'C-2', 'C-3']);
        $panel->call('cekStatusApproval')->assertSee('3 diagnosa akan ikut terkirim');
    }

    public static function bacaUlangGagal(): array
    {
        $kasusList = [];
        foreach (self::modul() as $nama => [$modul]) {
            $kasusList["{$nama}, database gagal"] = [$modul, true];
            $kasusList["{$nama}, dokumen terpotong"] = [$modul, false];
        }

        return $kasusList;
    }

    #[DataProvider('bacaUlangGagal')]
    public function test_baca_ulang_gagal_memakai_nilai_yang_ada(string $modul, bool $databaseGagal): void
    {
        [, , $tabel, $view, , $kolomJson] = self::PANEL[$modul];
        $this->simpanKunjungan($modul, ['C-1']);
        $panel = $this->panel($modul)->call('openModal');

        $this->saatTaskDibaca = fn () => $databaseGagal
            ? DB::statement("drop view {$view}")
            : DB::table($tabel)->update([$kolomJson => '{"terpotong":']);
        $panel->call('kirimRujukan')
            ->assertDispatched('toast', fn ($nama, $isi) => $isi['type'] === 'success' && str_contains($isi['message'], 'NO-UJI-1'))
            ->assertNotDispatched('toast', type: 'warning', message: self::TOAST_TANPA_DIAGNOSA);

        $this->assertSame([['reference' => 'Condition/C-1']], $this->rujukanTerkirim()['reasonReference']);
    }

    #[DataProvider('modul')]
    public function test_keadaan_lain_memakai_keterangan_lama(string $modul): void
    {
        $this->simpanKunjungan($modul, [], ['taskApprovalId' => '']);
        $this->panel($modul)->assertSee(self::KETERANGAN_LAMA)->assertDontSee(self::PERINGATAN);

        $this->simpanKunjungan($modul, []);
        $this->panel($modul)->set('isFormLocked', true)->assertSee(self::KETERANGAN_LAMA)->assertDontSee(self::PERINGATAN);

        $this->bolehKirim = false;
        $this->panel($modul)->assertSee(self::KETERANGAN_LAMA)->assertDontSee(self::PERINGATAN);
    }
}
