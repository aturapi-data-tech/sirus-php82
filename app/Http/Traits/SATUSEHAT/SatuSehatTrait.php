<?php

namespace App\Http\Traits\SATUSEHAT;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : — (alat bantu: dasar HTTP semua resource)
// │ Jalur       : RJ · UGD · RI · master
// │ Arah data   : config satusehat.* → token OAuth2 (cache 3500 dtk) → makeRequest()
// │               → waktu dikonversi UTC → log ke web_log_status
// │ Menunjuk ke : —
// │ Dipakai oleh: semua trait SATUSEHAT lain (use SatuSehatTrait)
// │ Catatan     : batas waktu 10 dtk, sinkron, tanpa coba ulang
// └─────────────────────────────────────────────────────────────────────────

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

use Exception;

trait SatuSehatTrait
{

    // OAuth2 Configuration
    protected $authUrl;
    protected $clientId;
    protected $clientSecret;
    protected $baseUrl;
    protected $organizationId;
    protected $organizationName;

    /**
     * Pengait PERBARUI (sekali pakai): bila terisi, POST berikutnya ke resource yang sama diubah menjadi
     * PUT ke id ini. Dipakai model langkah kirim (LangkahKirim::perbaruiLewat) supaya pembaruan memakai
     * builder create*() yang sama persis dengan kiriman pertama. Di luar itu selalu null → perilaku tetap.
     */
    protected ?string $idPerbaruiSatuSehat = null;


    public function initializeSatuSehat()
    {
        $this->authUrl         = config('satusehat.auth_url');
        $this->clientId        = config('satusehat.client_id');
        $this->clientSecret    = config('satusehat.secret_id');
        $this->baseUrl         = config('satusehat.base_url');
        $this->organizationId  = config('satusehat.organization_id');
        $this->organizationName = config('satusehat.organization_name');
    }

    /**
     * Get OAuth2 Token
     */
    protected function getAccessToken()
    {
        return Cache::remember('satusehat_access_token', 3500, function () {
            $headers = ['Content-Type' => 'application/x-www-form-urlencoded'];
            $url = config('satusehat.auth_url') . "accesstoken?grant_type=client_credentials";

            $response = Http::timeout(10)
                ->withHeaders($headers)
                ->asForm()
                ->post($url, [
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret
                ]);

            if ($response->successful()) {
                return $response->json()['access_token'];
            }

            throw new \Exception('Failed to get access token: ' . $response->body());
        });
    }

    /**
     * Make API Request to SatuSehat
     */
    protected function makeRequest($method, $endpoint, $data = [])
    {
        // LangkahKirim::periksaPerubahan(): kirim() dijalankan hanya untuk menghitung — tak boleh ada HTTP sama sekali.
        if (property_exists($this, 'modePeriksaPerubahan') && $this->modePeriksaPerubahan) {
            throw new \LogicException("Mode periksa perubahan: {$method} {$endpoint} tidak dijalankan.");
        }

        if ($this->idPerbaruiSatuSehat !== null && strtolower($method) === 'post') {
            $idPerbarui = $this->idPerbaruiSatuSehat;
            $this->idPerbaruiSatuSehat = null; // sekali pakai: POST lain sesudahnya tetap POST
            $resource = trim((string) $endpoint, '/');
            // Pengaman: payload harus resource yang sama dengan endpoint, kalau tidak lebih baik gagal daripada
            // diam-diam POST (menggandakan) atau PUT ke resource lain.
            if (!is_array($data) || ($data['resourceType'] ?? '') !== $resource || str_contains($resource, '/')) {
                throw new \LogicException("Pengait perbarui tidak cocok untuk POST {$endpoint}.");
            }
            $method = 'put';
            $endpoint = "/{$resource}/{$idPerbarui}";
            $data = ['resourceType' => $resource, 'id' => $idPerbarui] + $data;
        }

        $token = $this->getAccessToken();
        $url = $this->baseUrl . $endpoint;

        // Aturan main #1 SATUSEHAT: semua dateTime dikirim UTC+00. Sender menyusun waktu
        // dengan offset lokal (+07:00) — dikonversi di SATU tempat ini, bukan per sender.
        if (strtolower($method) !== 'get') {
            $data = $this->waktuKeUtc($data);
        }

        // Base client: timeout, bearer token, common headers
        $client = Http::timeout(10)
            ->withToken($token)
            ->withHeaders([
                'Organization-Id' => $this->organizationId,
            ]);

        // Eksekusi HTTP — bungkus try/catch supaya koneksi gagal pun tetap ke-log.
        try {
            if (strtolower($method) === 'get') {
                $response = $client->get($url);
            } else {
                // Untuk POST/PUT/PATCH/DELETE: kirim $data sebagai JSON-body
                $response = $client
                    ->withHeaders(['Content-Type' => 'application/json'])
                    ->{$method}($url, $data);
            }
        } catch (\Exception $e) {
            // Network/timeout — tidak ada $response, jadi $payload pakai $data yang akan dikirim.
            $this->logSatuSehat($url, 0, null, $e->getMessage(), strtolower($method) === 'get' ? null : json_encode($data));
            throw $e;
        }

        // Sniff request body dari Guzzle + log full call (sukses maupun error 4xx/5xx).
        $payload = $response->transferStats?->getRequest()?->getBody()?->__toString();
        $this->logSatuSehat(
            $url,
            $response->status(),
            $response->transferStats?->getTransferTime(),
            $response->body(),
            $payload
        );

        if ($response->successful()) {
            return $response->json();
        }
        throw new \Exception('API request failed: ' . $response->body());
    }

    /**
     * Insert satu baris log ke web_log_status (audit trail call SatuSehat).
     */
    /**
     * Ubah setiap nilai dateTime ISO8601 berzona (mis. 2023-08-23T17:35:00+07:00) di payload
     * menjadi UTC (2023-08-23T10:35:00+00:00). Titik waktunya sama — hanya penulisannya.
     *
     * Yang disentuh hanya string yang SELURUHNYA berbentuk dateTime dengan offset/Z;
     * tanggal saja (Y-m-d), teks bebas, dan key array dibiarkan.
     */
    protected function waktuKeUtc(mixed $data): mixed
    {
        if (is_array($data)) {
            foreach ($data as $key => $nilai) {
                $data[$key] = $this->waktuKeUtc($nilai);
            }
            return $data;
        }

        if (is_string($data) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})$/', $data)) {
            try {
                return Carbon::parse($data)->utc()->format('Y-m-d\TH:i:sP');
            } catch (\Throwable) {
                return $data;
            }
        }

        return $data;
    }

    private function logSatuSehat(string $url, ?int $code, ?float $rtt, ?string $responseBody, ?string $payload): void
    {
        DB::table('web_log_status')->insert([
            'code'                => $code,
            'date_ref'            => Carbon::now(config('app.timezone')),
            'response'            => $responseBody,
            'http_req'            => $url,
            'http_payload'        => $payload,
            'requestTransferTime' => $rtt,
        ]);
    }

    /**
     * Kalimat pendek dan terpakai dari Exception makeRequest(), untuk toast.
     *
     * makeRequest() melempar "API request failed: <body OperationOutcome mentah>".
     * Body itu utuh dan berguna di web_log_status, tapi kalau ditempel apa adanya
     * ke toast, petugas cuma melihat pagar JSON dan pesan aslinya justru terpotong
     * di tengah. Nama diberi akhiran SatuSehat supaya tidak bentrok dengan method
     * ringkasError milik komponen Livewire yang memakai trait ini.
     */
    protected function ringkasErrorSatuSehat(\Throwable $e): string
    {
        $pesan = $e->getMessage();

        if (preg_match('~\{.*\}~s', $pesan, $cocok)) {
            $body = json_decode($cocok[0], true);
            $teks = $body['issue'][0]['details']['text']
                ?? ($body['issue'][0]['diagnostics'] ?? null);
            if (is_string($teks) && $teks !== '') {
                return Str::limit($teks, 160);
            }
        }

        return Str::limit($pesan, 160);
    }
}
