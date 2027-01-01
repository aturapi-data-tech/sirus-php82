<?php

namespace Tests\Feature;

use App\Http\Traits\SATUSEHAT\SatuSehatRujukanTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Task yang tidak ada di SATUSEHAT harus dibedakan dari gangguan. Tanpa database & jaringan. */
class RujukanTugasTidakAdaTest extends TestCase
{
    private const TASK_ID = '11111111-aaaa-4bbb-8ccc-222222222222';

    private function rujukan(array $respon): object
    {
        return new class($respon) {
            use SatuSehatRujukanTrait {
                rujukanBacaTask as public;
                rujukanTaskTidakAda as public;
            }

            public function __construct(private array $respon)
            {
            }

            protected function rujukanGetTask(string $taskId): array
            {
                return $this->respon;
            }
        };
    }

    private static function outcome(array $issue): array
    {
        return ['resourceType' => 'OperationOutcome', 'issue' => [['severity' => 'error', 'code' => 'value'] + $issue]];
    }

    public static function balasanBatal(): array
    {
        $tidakAda = 'Resource not found Task/' . self::TASK_ID . ' (RuleNumber: 20007)';

        return [
            '400 RuleNumber 20007' => [400, self::outcome(['details' => ['text' => $tidakAda]]), true],
            '404 not found' => [404, self::outcome(['diagnostics' => 'Task not found']), true],
            '400 Task lain' => [400, self::outcome(['details' => ['text' => 'Resource not found Task/lain']]), false],
            '400 penolakan lain' => [400, self::outcome(['diagnostics' => 'Invalid status']), false],
            '500 berisi kalimat yang sama' => [500, $tidakAda, false],
            'koneksi putus' => [0, 'Koneksi SATUSEHAT gagal: host not found', false],
            'berhasil' => [200, ['resourceType' => 'Task', 'id' => self::TASK_ID], false],
        ];
    }

    #[DataProvider('balasanBatal')]
    public function test_balasan_batal(int $kode, mixed $body, bool $harapan): void
    {
        $respon = ['code' => $kode, 'body' => $body];

        $this->assertSame($harapan, $this->rujukan($respon)->rujukanTaskTidakAda($respon, self::TASK_ID));
    }

    public static function balasanBaca(): array
    {
        $task = ['resourceType' => 'Task', 'id' => self::TASK_ID];
        $disensor = self::outcome(['code' => 'suppressed', 'diagnostics' => 'No consent available for Task/' . self::TASK_ID]);

        return [
            'ada' => [200, ['resourceType' => 'Bundle', 'entry' => [['resource' => $task]]], true, false],
            'pencarian kosong' => [200, ['resourceType' => 'Bundle', 'total' => 0], false, true],
            'disensor consent' => [200, ['resourceType' => 'Bundle', 'entry' => [['resource' => $disensor]]], false, false],
            '200 bukan Bundle' => [200, 'gateway', false, false],
            'gangguan server' => [503, 'Service Unavailable', false, false],
            'koneksi putus' => [0, 'Koneksi SATUSEHAT gagal', false, false],
        ];
    }

    #[DataProvider('balasanBaca')]
    public function test_baca_task(int $kode, mixed $body, bool $terbaca, bool $tidakAda): void
    {
        $hasil = $this->rujukan(['code' => $kode, 'body' => $body])->rujukanBacaTask(self::TASK_ID);

        $this->assertSame($terbaca, $hasil['task'] !== null);
        $this->assertSame($tidakAda, $hasil['tidakAda']);
    }
}
