<?php

namespace App\Http\Traits\BPJS;

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use App\Support\Bpjs\BpjsHttp;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;


use Exception;

trait iCareTrait
{
    public static function sendResponse($message, $data, $code = 200, $url = null, $requestTransferTime = null, $payload = null)
    {
        $response = [
            'response' => $data,
            'metadata' => [
                'message' => $message,
                'code' => $code,
            ],
        ];

        // Insert webLogStatus
        DB::table('web_log_status')->insert([
            'code' =>  $code,
            'date_ref' => Carbon::now(config('app.timezone')),
            'response' => json_encode($response, true),
            'http_req' => $url,
            'http_payload' => $payload,
            'requestTransferTime' => $requestTransferTime
        ]);

        return response()->json($response, $code);
    }

    public static function sendError($error, $errorMessages = [], $code = 404, $url = null, $requestTransferTime = null, $payload = null)
    {
        $response = [
            'metadata' => [
                'message' => $error,
                'code' => $code,
            ],
        ];
        if (!empty($errorMessages)) {
            $response['response'] = $errorMessages;
        }
        // Insert webLogStatus
        DB::table('web_log_status')->insert([
            'code' =>  $code,
            'date_ref' => Carbon::now(config('app.timezone')),
            'response' => json_encode($response, true),
            'http_req' => $url,
            'http_payload' => $payload,
            'requestTransferTime' => $requestTransferTime
        ]);

        return response()->json($response, $code);
    }


    // API VCLAIM
    public static function signature()
    {
        $cons_id =  config('bpjs.icare.cons_id');
        $secretKey = config('bpjs.icare.secret_key');
        $userkey = config('bpjs.icare.user_key');

        // time() sudah detik UTC sejak epoch. JANGAN date_default_timezone_set('UTC'):
        // itu menggeser zona waktu sisa request, Carbon::now() di log jadi UTC (mundur 7 jam).
        $tStamp = strval(time());
        $signature = hash_hmac('sha256', $cons_id . "&" . $tStamp, $secretKey, true);
        $encodedSignature = base64_encode($signature);

        $response = array(
            'user_key' => $userkey,
            'x-cons-id' => $cons_id,
            'x-timestamp' => $tStamp,
            'x-signature' => $encodedSignature,
            'decrypt_key' => $cons_id . $secretKey . $tStamp,
            'Content-Type' => 'application/json'

        );
        return $response;
    }
    public static function stringDecrypt($key, $string)
    {
        $encrypt_method = 'AES-256-CBC';
        $key_hash = hex2bin(hash('sha256', $key));
        $iv = substr(hex2bin(hash('sha256', $key)), 0, 16);
        $output = openssl_decrypt(base64_decode($string), $encrypt_method, $key_hash, OPENSSL_RAW_DATA, $iv);
        $output = \LZCompressor\LZString::decompressFromEncodedURIComponent($output);
        return $output;
    }
    public static function response_decrypt($response, $signature, $url, $requestTransferTime)
    {
        // Sniff request body dari Guzzle (lewat $response->transferStats yg di-set Laravel HTTP client).
        $payload = $response->transferStats?->getRequest()?->getBody()?->__toString();

        if ($response->failed()) {
            return self::sendError($response->reason(),  $response->json('response'), $response->status(), $url, $requestTransferTime, $payload);
        } else {
            // Check Response !200           -> metaData D besar
            $code = $response->json('metaData.code'); //code 200 -201 500 dll

            if ($code == 200) {
                $decrypt = self::stringDecrypt($signature['decrypt_key'], $response->json('response'));
                $data = json_decode($decrypt, true);
            } else {

                $data = json_decode($response, true);
            }

            return self::sendResponse($response->json('metaData.message'), $data, $code, $url, $requestTransferTime, $payload);
        }
    }
    public static function response_no_decrypt($response)
    {
        if ($response->failed()) {
            return self::sendError($response->reason(),  $response->json('response'), $response->status(), null, null);
        } else {
            return self::sendResponse($response->json('metaData.message'), $response->json('response'), $response->json('metaData.code'), null, null);
        }
    }



    // icare

    public function icare($nomorKartu, $kodeDokter)
    {


        $messages = [
            'param.required'      => 'Nomor kartu BPJS wajib diisi.',
            'param.digits'        => 'Nomor kartu BPJS harus 13 digit.',
            'kodedokter.required' => 'Kode dokter wajib diisi.',
            'kodedokter.numeric'  => 'Kode dokter harus berupa angka.',
        ];

        $attributes = [
            'param'      => 'Nomor Kartu BPJS',
            'kodedokter' => 'Kode Dokter',
        ];



        // Masukkan Nilai dari parameter
        $r = [
            'param' => $nomorKartu,
            'kodedokter' => $kodeDokter,

        ];
        // lakukan validasis
        $validator = Validator::make($r, [
            'param'      => 'required|digits:13',
            'kodedokter' => 'required|numeric',
        ], $messages, $attributes);

        if ($validator->fails()) {
            return self::sendError($validator->errors()->first(), $validator->errors(), 201, null, null);
        }


        // handler when time out and off line mode
        try {
            $url = config('bpjs.icare.url') . "api/rs/validate";
            $signature = self::signature();
            $data = $r;

            $start = microtime(true);
            $response = BpjsHttp::mulai()
                ->withHeaders($signature)
                // ->send('POST', $url, [
                //     'body' => json_encode($data)
                // ]);
                ->send('POST', $url, [
                    'body' => '{
                    "param": "' . $data['param'] . '",
                    "kodedokter": ' . $data['kodedokter'] . '
                }'
                ]);

            $transferTime = microtime(true) - $start;
            return self::response_decrypt($response, $signature, $url, $transferTime);
            /////////////////////////////////////////////////////////////////////////////
        } catch (Exception $e) {
            return self::sendError($e->getMessage(), $validator->errors(), 408, $url, null);
        }
    }
}
