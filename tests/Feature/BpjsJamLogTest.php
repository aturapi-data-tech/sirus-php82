<?php

namespace Tests\Feature;

use App\Http\Traits\BPJS\ApotekTrait;
use App\Http\Traits\BPJS\SisruteTrait;
use App\Http\Traits\BPJS\VclaimTrait;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Membuat tanda tangan BPJS tidak boleh menggeser zona waktu: jam di web_log_status harus tetap WIB. */
class BpjsJamLogTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::getDriverName());
        date_default_timezone_set('Asia/Jakarta');
        Schema::create('web_log_status', function (Blueprint $table) {
            foreach (['code', 'date_ref', 'response', 'http_req', 'http_payload', 'requestTransferTime'] as $kolom) {
                $table->text($kolom)->nullable();
            }
        });
    }

    public static function panggilanBpjs(): array
    {
        return [
            'SISRUTE' => [fn() => SisruteTrait::sisrute_get_spesialistik()],
            'Apotek Online' => [fn() => ApotekTrait::apotek_referensi_dpho()],
            'VClaim' => [fn() => VclaimTrait::ref_poliklinik('INT')],
        ];
    }

    #[DataProvider('panggilanBpjs')]
    public function test_jam_log_tetap_wib_dan_timestamp_tetap_utc(\Closure $panggil): void
    {
        config(['bpjs.sisrute.url' => 'https://bpjs.test', 'bpjs.apotek.url' => 'https://bpjs.test/', 'bpjs.vclaim.url' => 'https://bpjs.test/']);
        $timestampKirim = null;
        Http::fake(function ($request) use (&$timestampKirim) {
            $timestampKirim = (int) $request->header('x-timestamp')[0];

            return Http::response(['metaData' => ['code' => 500, 'message' => 'uji']], 500);
        });

        $panggil();

        $this->assertSame('Asia/Jakarta', date_default_timezone_get());
        $this->assertEqualsWithDelta(time(), $timestampKirim, 5);
        $jamLog = new \DateTimeImmutable((string) DB::table('web_log_status')->value('date_ref'), new \DateTimeZone('Asia/Jakarta'));
        $this->assertEqualsWithDelta(time(), $jamLog->getTimestamp(), 5);
    }
}
