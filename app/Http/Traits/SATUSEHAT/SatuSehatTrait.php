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

    /** Payload kiriman (bukan GET) terakhir bila GAGAL; null bila panggilan terakhir berhasil. Untuk menyebut item yang ditolak. */
    protected ?array $payloadGagalSatuSehat = null;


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
            $urlToken = config('satusehat.auth_url') . "accesstoken?grant_type=client_credentials";

            $responseToken = Http::timeout(10)
                ->withHeaders($headers)
                ->asForm()
                ->post($urlToken, [
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret
                ]);

            if ($responseToken->successful()) {
                return $responseToken->json()['access_token'];
            }

            throw new \Exception('Failed to get access token: ' . $responseToken->body());
        });
    }

    /**
     * Make API Request to SatuSehat
     */
    protected function makeRequest($method, $endpoint, $payloadRequest = [])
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
            if (!is_array($payloadRequest) || ($payloadRequest['resourceType'] ?? '') !== $resource || str_contains($resource, '/')) {
                throw new \LogicException("Pengait perbarui tidak cocok untuk POST {$endpoint}.");
            }
            $method = 'put';
            $endpoint = "/{$resource}/{$idPerbarui}";
            $payloadRequest = ['resourceType' => $resource, 'id' => $idPerbarui] + $payloadRequest;
        }

        $this->payloadGagalSatuSehat = null;
        $token = $this->getAccessToken();
        $urlRequest = $this->baseUrl . $endpoint;

        // Aturan main #1 SATUSEHAT: semua dateTime dikirim UTC+00. Sender menyusun waktu
        // dengan offset lokal (+07:00) — dikonversi di SATU tempat ini, bukan per sender.
        if (strtolower($method) !== 'get') {
            $payloadRequest = $this->waktuKeUtc($payloadRequest);
            $this->payloadGagalSatuSehat = is_array($payloadRequest) ? $payloadRequest : null; // dikosongkan lagi bila berhasil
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
                $responseSatuSehat = $client->get($urlRequest);
            } else {
                // Untuk POST/PUT/PATCH/DELETE: kirim $payloadRequest sebagai JSON-body
                $responseSatuSehat = $client
                    ->withHeaders(['Content-Type' => 'application/json'])
                    ->{$method}($urlRequest, $payloadRequest);
            }
        } catch (\Exception $exception) {
            // Network/timeout — tidak ada $responseSatuSehat, jadi $bodyTerkirim pakai $payloadRequest yang akan dikirim.
            $this->logSatuSehat($urlRequest, 0, null, $exception->getMessage(), strtolower($method) === 'get' ? null : json_encode($payloadRequest));
            throw $exception;
        }

        // Sniff request body dari Guzzle + log full call (sukses maupun error 4xx/5xx).
        $bodyTerkirim = $responseSatuSehat->transferStats?->getRequest()?->getBody()?->__toString();
        $this->logSatuSehat(
            $urlRequest,
            $responseSatuSehat->status(),
            $responseSatuSehat->transferStats?->getTransferTime(),
            $responseSatuSehat->body(),
            $bodyTerkirim
        );

        if ($responseSatuSehat->successful()) {
            $this->payloadGagalSatuSehat = null;

            return $responseSatuSehat->json();
        }
        throw new \Exception('API request failed: ' . $responseSatuSehat->body());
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
    protected function waktuKeUtc(mixed $nilaiPayload): mixed
    {
        if (is_array($nilaiPayload)) {
            foreach ($nilaiPayload as $kunciPayload => $nilaiAnakPayload) {
                $nilaiPayload[$kunciPayload] = $this->waktuKeUtc($nilaiAnakPayload);
            }
            return $nilaiPayload;
        }

        if (is_string($nilaiPayload) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})$/', $nilaiPayload)) {
            try {
                return Carbon::parse($nilaiPayload)->utc()->format('Y-m-d\TH:i:sP');
            } catch (\Throwable) {
                return $nilaiPayload;
            }
        }

        return $nilaiPayload;
    }

    private function logSatuSehat(string $urlRequest, ?int $code, ?float $durasiRequest, ?string $responseBody, ?string $bodyTerkirim): void
    {
        DB::table('web_log_status')->insert([
            'code'                => $code,
            'date_ref'            => Carbon::now(config('app.timezone')),
            'response'            => $responseBody,
            'http_req'            => $urlRequest,
            'http_payload'        => $bodyTerkirim,
            'requestTransferTime' => $durasiRequest,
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
    protected function ringkasErrorSatuSehat(\Throwable $exception): string
    {
        $pesanGalat = $exception->getMessage();

        if (preg_match('~\{.*\}~s', $pesanGalat, $cocokJson)) {
            $bodyGalat = json_decode($cocokJson[0], true);
            $teksGalat = $bodyGalat['issue'][0]['details']['text']
                ?? ($bodyGalat['issue'][0]['diagnostics'] ?? null);
            if (is_string($teksGalat) && $teksGalat !== '') {
                return Str::limit($teksGalat, 160);
            }
        }

        return Str::limit($pesanGalat, 160);
    }
}
