<?php

namespace Tests\Feature;

use App\Http\Traits\BPJS\SisruteTrait;
use App\Http\Traits\BPJS\VclaimTrait;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Di branch ini semua layanan BPJS lewat BpjsHttp: satu saklar proxy untuk SISRUTE maupun VClaim. */
class SisruteProxyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Trait BPJS mencatat tiap panggilan ke tabel ini.
        $this->assertSame('sqlite', DB::getDriverName());
        Schema::create('web_log_status', function (Blueprint $table) {
            foreach (['code', 'date_ref', 'response', 'http_req', 'http_payload', 'requestTransferTime'] as $kolom) {
                $table->text($kolom)->nullable();
            }
        });
    }

    /** @return array<string, ?string> host => proxy yang dipakai */
    private function proxyPerHost(bool $aktif, string $url): array
    {
        config(['bpjs.sisrute.url' => 'https://sisrute.test', 'bpjs.vclaim.url' => 'https://vclaim.test/',
            'bpjs.proxy_aktif' => $aktif, 'bpjs.proxy_url' => $url]);
        $proxyPerHost = [];
        Http::fake(function ($request, array $options) use (&$proxyPerHost) {
            $proxyPerHost[parse_url($request->url(), PHP_URL_HOST)] = $options['proxy'] ?? null;

            return Http::response(['metaData' => ['code' => 500, 'message' => 'uji']], 500);
        });
        SisruteTrait::sisrute_get_spesialistik();
        VclaimTrait::ref_poliklinik('INT');

        return $proxyPerHost;
    }

    public function test_semua_layanan_lewat_proxy(): void
    {
        $this->assertSame(['sisrute.test' => 'http://proxy.test:3128', 'vclaim.test' => 'http://proxy.test:3128'], $this->proxyPerHost(true, 'http://proxy.test:3128'));
    }

    public function test_saklar_mati_atau_url_kosong_berarti_langsung(): void
    {
        $this->assertSame(['sisrute.test' => null, 'vclaim.test' => null], $this->proxyPerHost(false, 'http://proxy.test:3128'));
        $this->assertSame(['sisrute.test' => null, 'vclaim.test' => null], $this->proxyPerHost(true, ''));
    }
}
