<?php

namespace App\Http\Traits\SATUSEHAT;

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Support\Options\RujukanKompetensiOptions;

/**
 * SATUSEHAT Rujukan (SRBK) — jalur FHIR LANGSUNG untuk Rawat Inap & Rawat Darurat.
 * Rawat Jalan TIDAK lewat sini (lewat BPJS vclaim-sisrute-rest, lihat SisruteTrait).
 *
 * Alur (Postman "30. Use Case - Rujukan Pasien V30062026"):
 *   1. POST Task referral-pre-request            → pra permintaan kandidat
 *   2. POST Task request-referral-candidate      → pencarian kandidat (Q100 kriteria + Q101 wilayah)
 *   3. GET  Task?_id=...                         → poll kandidat di output[]
 *   4. POST Bundle Task+CarePlan referral-approval → tugas rujukan ke faskes tujuan (Task.owner = tujuan)
 *   5. POST ServiceRequest                       → rujukan; sukses = identifier referral-number-satusehat
 *
 * Sisi FASKES TUJUAN (kotak masuk, lihat §7 di bawah):
 *   6. GET   Task?owner=<org kita>&code=referral-approval-request&_include=Task:based-on
 *   7. PATCH Task/<id>                           → status completed + output accepted/rejected
 *
 * Jebakan terdokumentasi (docs/rujukan-kompetensi.md §3):
 * - Task.identifier.value WAJIB unik SETIAP POST, termasuk retry (reuse → response
 *   tanpa contained/output yang menyesatkan, atau "Found duplicate: Task").
 * - Jejaring wilayah pakai valueCoding (valueString = 0 kandidat); kode wilayah tanpa titik.
 * - Jangan meng-echo extension providerAtribute kandidat ke resource yang dikirim.
 * - Field kosong jangan dikirim (validator menolak objek/field kosong).
 * - Memakai env SATUSEHAT_* yang sama dengan modul SATUSEHAT lain (satu blok, ganti
 *   lingkungan dgn mengomentari blok prod/dto di .env — pola yang sama dipakai VCLAIM,
 *   ANTRIAN, ICARE, APLICARES). Token di-cache terpisah ('satusehat_rujukan_access_token')
 *   supaya menyegarkan token rujukan tidak mengganggu modul lain.
 */
trait SatuSehatRujukanTrait
{
    /** Batas satu kali baca kotak masuk: SATUSEHAT membagi hasilnya per halaman (link "next"). */
    private const KOTAK_MASUK_MAKS_HALAMAN = 10;
    private const KOTAK_MASUK_MAKS_DETIK = 20;

    /** Lebih lama dari ini tidak lagi dihitung permintaan baru. */
    private const PERMINTAAN_BARU_DETIK = 86400;

    /** Catatan Task tersembunyi dibuang bila tidak pernah muncul lagi selama ini. */
    private const TERSEMBUNYI_DIINGAT_DETIK = 30 * 86400;

    /* ═══════════════════════════════════════
     | TOKEN & REQUEST
    ═══════════════════════════════════════ */
    protected function rujukanAccessToken()
    {
        return Cache::remember('satusehat_rujukan_access_token', 3500, function () {
            $url = config('satusehat.auth_url') . "accesstoken?grant_type=client_credentials";

            $response = Http::timeout(10)
                ->withHeaders(['Content-Type' => 'application/x-www-form-urlencoded'])
                ->asForm()
                ->post($url, [
                    'client_id' => config('satusehat.client_id'),
                    'client_secret' => config('satusehat.secret_id'),
                ]);

            if ($response->successful()) {
                return $response->json()['access_token'];
            }

            throw new \Exception('Gagal ambil token SATUSEHAT Rujukan: ' . $response->body());
        });
    }

    /**
     * Request FHIR rujukan. Return ['code' => int, 'body' => array|string] —
     * TIDAK melempar pada 4xx/5xx supaya komponen bisa memetakan pesan error.
     * Payload & response mentah terekam di web_log_status. $catatSukses = false hanya untuk
     * pengecekan berkala (tombol Permintaan Rujukan): yang gagal tetap dicatat.
     * $endpoint boleh URL penuh (link "next" dari SATUSEHAT), tapi hanya ke host yang sama
     * dengan base_url: token kita tidak boleh terkirim ke tempat lain.
     */
    protected function rujukanRequest(string $method, string $endpoint, ?array $data = null, string $contentType = 'application/json', bool $catatSukses = true, float $batasDetik = 10): array
    {
        $urlPenuh = preg_match('~^[a-z][a-z0-9+.\-]*:~i', $endpoint) === 1;
        if ($urlPenuh && !$this->rujukanUrlHostSatuSehat($endpoint)) {
            return ['code' => 0, 'body' => 'Alamat di luar server SATUSEHAT, tidak dibuka.'];
        }
        $url = $urlPenuh ? $endpoint : config('satusehat.base_url') . ltrim($endpoint, '/');

        try {
            $token = $this->rujukanAccessToken();
        } catch (\Throwable $e) {
            $this->logRujukan($url, 0, null, $e->getMessage(), null);
            return ['code' => 0, 'body' => $e->getMessage()];
        }

        try {
            $client = Http::timeout($batasDetik)->connectTimeout(min(3, $batasDetik))->withToken($token);
            if (strtolower($method) === 'get') {
                $response = $client->get($url);
            } else {
                // display/text kosong dibuang: FHIR menolak string kosong, dan nilai
                // ini diisi dinamis (nama kandidat/pasien/dokter) yang bisa kosong.
                $data = is_array($data) ? $this->rujukanHapusTeksKosong($data) : $data;
                $response = $client
                    ->withHeaders(['Content-Type' => $contentType])
                    ->withBody(json_encode($data), $contentType)
                    ->send(strtoupper($method), $url);
            }
        } catch (\Throwable $e) {
            $this->logRujukan($url, 0, null, $e->getMessage(), $data !== null ? json_encode($data) : null);
            return ['code' => 0, 'body' => 'Koneksi SATUSEHAT gagal: ' . $e->getMessage()];
        }

        if ($catatSukses || !$response->successful()) {
            $this->logRujukan(
                $url,
                $response->status(),
                $response->transferStats?->getTransferTime(),
                $response->body(),
                $response->transferStats?->getRequest()?->getBody()?->__toString()
            );
        }

        return ['code' => $response->status(), 'body' => $response->json() ?? $response->body()];
    }

    /** Skema, host, dan port harus persis sama dengan satusehat.base_url. */
    private function rujukanUrlHostSatuSehat(string $url): bool
    {
        // Garis miring terbalik & spasi dibaca beda-beda oleh tiap pustaka URL.
        if (preg_match('~[\\\\\s]~', $url)) {
            return false;
        }

        $tujuan = parse_url($url);
        $satuSehat = parse_url((string) config('satusehat.base_url'));
        if (!is_array($tujuan) || !is_array($satuSehat) || empty($tujuan['host']) || empty($satuSehat['host']) || isset($tujuan['user'])) {
            return false;
        }

        $asal = function (array $bagian): array {
            $skema = strtolower($bagian['scheme'] ?? '');

            return [$skema, strtolower($bagian['host']), $bagian['port'] ?? ($skema === 'http' ? 80 : 443)];
        };

        return $asal($tujuan) === $asal($satuSehat);
    }

    /**
     * Buang kunci `display` dan `text` yang isinya string kosong/spasi, rekursif.
     * Hanya dua kunci itu — keduanya opsional di semua resource FHIR yang kita
     * kirim; kunci lain dibiarkan supaya kesalahan data tetap terlihat di validator.
     */
    protected function rujukanHapusTeksKosong(array $data): array
    {
        foreach ($data as $kunci => $nilai) {
            if (is_array($nilai)) {
                $data[$kunci] = $this->rujukanHapusTeksKosong($nilai);
            } elseif (in_array($kunci, ['display', 'text'], true) && is_string($nilai) && trim($nilai) === '') {
                unset($data[$kunci]);
            }
        }
        return $data;
    }

    private function logRujukan(string $url, ?int $code, ?float $requestTransferTime, ?string $responseBody, ?string $payload): void
    {
        DB::table('web_log_status')->insert([
            'code' => $code,
            'date_ref' => Carbon::now(config('app.timezone')),
            'response' => $responseBody,
            'http_req' => $url,
            'http_payload' => $payload,
            'requestTransferTime' => $requestTransferTime,
        ]);
    }

    protected function rujukanOrgId(): string
    {
        return (string) config('satusehat.organization_id');
    }

    private function rujukanNowIso(): string
    {
        return Carbon::now('UTC')->format('Y-m-d\TH:i:sP');
    }

    /**
     * Tanggal rencana kunjungan (dd/mm/yyyy dari form) → ISO 8601 zona WIB,
     * dipakai ServiceRequest.occurrenceDateTime.
     *
     * Jamnya sengaja 00:00 waktu setempat mengikuti contoh resmi: yang dijanjikan
     * ke faskes tujuan adalah TANGGAL layanan, bukan jam persis. Tanggal tak
     * terbaca → kembalikan string kosong supaya pemanggil jatuh ke now(), bukan
     * diam-diam mengirim epoch 1970.
     */
    protected function rujukanTanggalRencanaIso(?string $tanggal): string
    {
        $tanggal = trim((string) $tanggal);
        if ($tanggal === '') {
            return '';
        }

        // checkdate() DULU, jangan bersandar pada Carbon::createFromFormat: mode
        // lenient-nya menggulung tanggal mustahil tanpa melempar — '31/02/2026'
        // berubah diam-diam jadi 3 Maret, dan rujukan terkirim dengan tanggal
        // rencana yang tidak pernah diketik petugas.
        if (!preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $tanggal, $bagian)) {
            return '';
        }
        [, $hari, $bulan, $tahun] = $bagian;
        if (!checkdate((int) $bulan, (int) $hari, (int) $tahun)) {
            return '';
        }

        try {
            return Carbon::create((int) $tahun, (int) $bulan, (int) $hari, 0, 0, 0, config('app.timezone'))
                ->format('Y-m-d\TH:i:sP');
        } catch (\Throwable) {
            return '';
        }
    }

    /* ═══════════════════════════════════════
     | 1. TASK PRA PERMINTAAN RUJUKAN
     | $konteks: jalur ('ranap'|'igd'), identifier, encounterId, diagnosaKode, diagnosaDesc
     |
     | Beda ranap vs IGD di Postman V30062026: jalur IGD menambah input
     | "Management procedure" 119270007 → 385868005 Emergency treatment
     | management SEBELUM primary-diagnosis; ranap hanya primary-diagnosis.
    ═══════════════════════════════════════ */
    protected function rujukanTaskPraPermintaan(array $konteks): array
    {
        $now = $this->rujukanNowIso();
        $input = [];
        if (($konteks['jalur'] ?? 'ranap') === 'igd') {
            $input[] = [
                'type' => ['coding' => [[
                    'system' => 'http://snomed.info/sct',
                    'code' => '119270007',
                    'display' => 'Management procedure',
                ]]],
                'valueCoding' => [
                    'system' => 'http://snomed.info/sct',
                    'code' => '385868005',
                    'display' => 'Emergency treatment management',
                ],
            ];
        }
        $input[] = [
            'type' => ['coding' => [[
                'system' => 'http://terminology.kemkes.go.id',
                'code' => 'primary-diagnosis',
                'display' => 'Primary Diagnosis',
            ]]],
            'valueCoding' => [
                'system' => 'http://hl7.org/fhir/sid/icd-10',
                'code' => $konteks['diagnosaKode'],
                'display' => $konteks['diagnosaDesc'],
            ],
        ];
        $task = [
            'resourceType' => 'Task',
            'identifier' => [[
                'system' => 'http://sys-ids.kemkes.go.id/task/' . $this->rujukanOrgId(),
                'value' => $konteks['identifier'],
            ]],
            'status' => 'requested',
            'intent' => 'instance-order',
            'priority' => 'routine',
            'code' => ['coding' => [[
                'system' => 'http://terminology.kemkes.go.id',
                'code' => 'referral-pre-request',
                'display' => 'Referral pre request',
            ]]],
            'authoredOn' => $now,
            'lastModified' => $now,
            'requester' => ['reference' => 'Organization/' . $this->rujukanOrgId()],
            'owner' => ['reference' => 'Organization/' . $this->rujukanOrgId()],
            'encounter' => ['reference' => 'Encounter/' . $konteks['encounterId']],
            'input' => $input,
        ];

        return $this->rujukanRequest('POST', 'Task', $task);
    }

    /* ═══════════════════════════════════════
     | 2. TASK PENCARIAN KANDIDAT
     | $konteks: jalur ('ranap'|'igd'), identifier, encounterId, patientUuid,
     |     diagnosaKode, diagnosaDesc, wilayah{kodePropinsi,namaPropinsi,kodeKabupaten,namaKabupaten},
     |     kriteria — ranap: {terapi:bool, tindakanIcd9:string, upayaDiagnosis:bool}
     |               — igd:   {q1..q5: bool} (5 pertanyaan GAWAT DARURAT)
     |     kriteriaServer — ranap saja: hasil rujukanKriteriaRanapDariPraPermintaan()
     |     diagnosaSekunderKode/Desc (opsional)
    ═══════════════════════════════════════ */
    protected function rujukanTaskPencarianKandidat(array $konteks): array
    {
        $now = $this->rujukanNowIso();
        $idKriteria = 'qr-kriteria-' . $konteks['identifier'];
        $idArea = 'qr-area-' . $konteks['identifier'];

        // ── Q100 kriteria — struktur beda per jalur (Postman V30062026)
        if ($konteks['jalur'] === 'igd') {
            // Pertanyaan dari Questionnaire balasan Pra Permintaan
            // (rujukanPertanyaanIgdDariPraPermintaan); daftar resmi hanya cadangan.
            $pertanyaanIgd = !empty($konteks['pertanyaanIgdServer'])
                ? $konteks['pertanyaanIgdServer']
                : RujukanKompetensiOptions::PERTANYAAN_IGD;
            $itemQ100 = [[
                'linkId' => '0',
                'text' => 'GAWAT DARURAT',
                'item' => collect($pertanyaanIgd)->map(fn($teks, $linkId) => [
                    'linkId' => $linkId,
                    'text' => $teks,
                    'answer' => [['valueBoolean' => (bool) ($konteks['kriteria'][$linkId] ?? false)]],
                ])->values()->all(),
            ]];
        } else {
            // Ranap: linkId & teks item DINAMIS per ICD-10 — diambil dari
            // Questionnaire balasan Pra Permintaan ($konteks['kriteriaServer'],
            // lihat rujukanKriteriaRanapDariPraPermintaan). linkId contoh Postman
            // (3216/3215/3214) hanya sah untuk I61.9; diagnosa lain ditolak
            // "linkId … tidak valid" sebagai OperationOutcome ber-HTTP 201.
            // Tindakan Medis: valueString "" TIDAK sah di FHIR (string wajib
            // berisi) dan bisa terbaca "dua kriteria terisi" → kandidat kosong
            // tanpa pesan. Kosong = item dikirim TANPA answer (bukan string kosong).
            $tindakanIcd9 = trim((string) ($konteks['kriteria']['tindakanIcd9'] ?? ''));
            $jawaban = [
                'terapi' => (bool) ($konteks['kriteria']['terapi'] ?? false),
                'upaya' => (bool) ($konteks['kriteria']['upayaDiagnosis'] ?? false),
            ];
            $itemQ100 = [];
            foreach ($konteks['kriteriaServer'] ?? [] as $kunci => $itemServer) {
                $item = ['linkId' => $itemServer['linkId'], 'text' => $itemServer['text']];
                if ($kunci === 'tindakan') {
                    if ($tindakanIcd9 !== '') {
                        $item['answer'] = [['valueString' => $tindakanIcd9]];
                    }
                } else {
                    $item['answer'] = [['valueBoolean' => $jawaban[$kunci]]];
                }
                $itemQ100[] = $item;
            }
        }

        // ── Q101 jejaring wilayah — WAJIB valueCoding, kode tanpa titik
        $itemQ101 = [[
            'linkId' => '1',
            'text' => 'Jejaring wilayah rujukan',
            'item' => [
                [
                    'linkId' => '1.1',
                    'text' => 'Provinsi',
                    'answer' => [['valueCoding' => [
                        'system' => 'http://sys-ids.kemkes.go.id/administrative-area',
                        'code' => $konteks['wilayah']['kodePropinsi'],
                        'display' => $konteks['wilayah']['namaPropinsi'],
                    ]]],
                ],
                [
                    'linkId' => '1.2',
                    'text' => 'Kabupaten/Kota',
                    'answer' => [['valueCoding' => [
                        'system' => 'http://sys-ids.kemkes.go.id/administrative-area',
                        'code' => $konteks['wilayah']['kodeKabupaten'],
                        'display' => $konteks['wilayah']['namaKabupaten'],
                    ]]],
                ],
            ],
        ]];

        $managementProcedure = $konteks['jalur'] === 'igd'
            ? ['code' => '385868005', 'display' => 'Emergency treatment management']
            : ['code' => '737481003', 'display' => 'Inpatient care management'];

        $input = [
            [
                'type' => ['coding' => [[
                    'system' => 'http://terminology.kemkes.go.id',
                    'code' => 'referral-criteria',
                    'display' => 'Referral Criteria',
                ]]],
                'valueReference' => ['reference' => '#' . $idKriteria, 'display' => 'Referral Criteria Response'],
            ],
            [
                'type' => ['coding' => [[
                    'system' => 'http://terminology.kemkes.go.id',
                    'code' => 'area',
                    'display' => 'Area',
                ]]],
                'valueReference' => ['reference' => '#' . $idArea, 'display' => 'Jejaring Wilayah Rujukan'],
            ],
            [
                'type' => ['coding' => [[
                    'system' => 'http://snomed.info/sct',
                    'code' => '119270007',
                    'display' => 'Management procedure',
                ]]],
                'valueCoding' => array_merge(['system' => 'http://snomed.info/sct'], $managementProcedure),
            ],
            [
                'type' => ['coding' => [[
                    'system' => 'http://terminology.kemkes.go.id',
                    'code' => 'primary-diagnosis',
                    'display' => 'Primary Diagnosis',
                ]]],
                'valueCoding' => [
                    'system' => 'http://hl7.org/fhir/sid/icd-10',
                    'code' => $konteks['diagnosaKode'],
                    'display' => $konteks['diagnosaDesc'],
                ],
            ],
        ];
        if (!empty($konteks['diagnosaSekunderKode'])) {
            $input[] = [
                'type' => ['coding' => [[
                    'system' => 'http://terminology.kemkes.go.id',
                    'code' => 'secondary-diagnosis',
                    'display' => 'Secondary diagnosis',
                ]]],
                'valueCoding' => [
                    'system' => 'http://hl7.org/fhir/sid/icd-10',
                    'code' => $konteks['diagnosaSekunderKode'],
                    'display' => $konteks['diagnosaSekunderDesc'] ?? '',
                ],
            ];
        }

        // Kelompok Layanan — variabel playbook v6.0 (Lampiran 4). Mempersempit
        // kandidat ke faskes yang melayani kelompok itu. Opsional: kalau petugas
        // tidak memilih, jangan kirim — kelompok yang salah menyaring kandidat
        // secara diam-diam, dan itu lebih buruk daripada tidak menyaring.
        if (!empty($konteks['kelompokLayananKode'])) {
            $input[] = [
                'type' => ['coding' => [[
                    'system' => 'http://terminology.kemkes.go.id',
                    'code' => 'TK000562',
                    'display' => 'Kelompok Layanan',
                ]]],
                'valueCoding' => [
                    'system' => 'http://terminology.kemkes.go.id',
                    'code' => $konteks['kelompokLayananKode'],
                    'display' => RujukanKompetensiOptions::kelompokLayananDisplay($konteks['kelompokLayananKode']),
                ],
            ];
        }

        $task = [
            'resourceType' => 'Task',
            'contained' => [
                [
                    'resourceType' => 'QuestionnaireResponse',
                    'id' => $idKriteria,
                    'questionnaire' => 'https://fhir.kemkes.go.id/Questionnaire/Q100',
                    'status' => 'completed',
                    'subject' => ['reference' => 'Patient/' . $konteks['patientUuid']],
                    'encounter' => ['reference' => 'Encounter/' . $konteks['encounterId']],
                    'item' => $itemQ100,
                ],
                [
                    'resourceType' => 'QuestionnaireResponse',
                    'id' => $idArea,
                    'questionnaire' => 'https://fhir.kemkes.go.id/Questionnaire/Q101',
                    'status' => 'completed',
                    'subject' => ['reference' => 'Patient/' . $konteks['patientUuid']],
                    'encounter' => ['reference' => 'Encounter/' . $konteks['encounterId']],
                    'item' => $itemQ101,
                ],
            ],
            'identifier' => [[
                'system' => 'http://sys-ids.kemkes.go.id/task/' . $this->rujukanOrgId(),
                'value' => $konteks['identifier'],
            ]],
            'status' => 'requested',
            'intent' => 'instance-order',
            'priority' => 'routine',
            'code' => ['coding' => [[
                'system' => 'http://terminology.kemkes.go.id',
                'code' => 'request-referral-candidate',
                'display' => 'Request for referral candidate',
            ]]],
            'for' => ['reference' => 'Patient/' . $konteks['patientUuid']],
            'authoredOn' => $now,
            'lastModified' => $now,
            'requester' => ['reference' => 'Organization/' . $this->rujukanOrgId()],
            'owner' => ['reference' => 'Organization/' . $this->rujukanOrgId()],
            'encounter' => ['reference' => 'Encounter/' . $konteks['encounterId']],
            'input' => $input,
        ];

        return $this->rujukanRequest('POST', 'Task', $task);
    }

    /* ═══════════════════════════════════════
     | 3. GET TASK (poll kandidat / status) + parser kandidat
    ═══════════════════════════════════════ */
    protected function rujukanGetTask(string $taskId): array
    {
        return $this->rujukanRequest('GET', 'Task?_id=' . urlencode($taskId));
    }

    /**
     * Penolakan yang berarti Task itu TIDAK ADA di SATUSEHAT, bukan gangguan.
     * Dulu dibalas 404; per 01/01/2027 PATCH-nya berbalas 400 "Resource not found
     * Task/<id> (RuleNumber 20007)". 400 dipakai juga untuk penolakan lain, jadi
     * kalimatnya harus menyebut Task yang ditanyakan.
     */
    protected function rujukanTaskTidakAda(array $respon, string $taskId): bool
    {
        $isiBalasan = is_array($respon['body'])
            ? (string) json_encode($respon['body'], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
            : (string) $respon['body'];
        $isiBalasan = strtolower($isiBalasan);

        if ($respon['code'] === 404) {
            return str_contains($isiBalasan, 'not found');
        }

        return $respon['code'] === 400
            && $taskId !== ''
            && str_contains($isiBalasan, 'resource not found task/' . strtolower($taskId));
    }

    /**
     * Baca satu Task sambil membedakan "tidak ada" dari "tidak terbaca".
     * Pencarian `_id` yang tidak ketemu dibalas 200 dengan Bundle tanpa entri. Entri
     * OperationOutcome (disensor consent) bukan berarti tidak ada.
     *
     * @return array{task:?array, tidakAda:bool}
     */
    protected function rujukanBacaTask(string $taskId): array
    {
        $respon = $this->rujukanGetTask($taskId);
        $berhasilHttp = $respon['code'] >= 200 && $respon['code'] < 300;
        $task = $berhasilHttp ? $this->rujukanTaskDariResponse($respon['body']) : null;
        $pencarianKosong = $berhasilHttp
            && is_array($respon['body'])
            && ($respon['body']['resourceType'] ?? '') === 'Bundle'
            && empty($respon['body']['entry']);

        return [
            'task' => $task,
            'tidakAda' => $task === null && ($pencarianKosong || $this->rujukanTaskTidakAda($respon, $taskId)),
        ];
    }

    /**
     * Ambil resource Task pertama dari response GET (Bundle searchset atau resource langsung).
     */
    /**
     * Kriteria ranap dari Questionnaire "Kriteria Rujukan" yang di-contained
     * balasan Task Pra Permintaan: ['terapi'|'tindakan'|'upaya' => {linkId, text}].
     * linkId DAN teks-nya per ICD-10 (K56.7: Terapi 67627, Tindakan Medis 42718,
     * Upaya Diagnosis 17809; teks "Terapi", di contoh Postman "Terapy/Pengobatan").
     * Kunci yang tak ada = diagnosa itu memang tidak punya kriteria tersebut.
     */
    protected function rujukanKriteriaRanapDariPraPermintaan($body): array
    {
        $kuesioner = collect(is_array($body) ? $body['contained'] ?? [] : [])->firstWhere('resourceType', 'Questionnaire');
        $kriteria = [];
        foreach ($kuesioner['item'] ?? [] as $item) {
            $teks = (string) ($item['text'] ?? '');
            $linkId = (string) ($item['linkId'] ?? '');
            $kunci = match (true) {
                stripos($teks, 'terap') !== false => 'terapi',
                stripos($teks, 'tindakan') !== false => 'tindakan',
                stripos($teks, 'upaya') !== false => 'upaya',
                default => null,
            };
            if ($kunci !== null && $linkId !== '') {
                $kriteria[$kunci] = ['linkId' => $linkId, 'text' => $teks];
            }
        }

        return $kriteria;
    }

    /**
     * Pertanyaan GAWAT DARURAT dari Questionnaire balasan Pra Permintaan jalur IGD:
     * [linkId => teks], dari item grup (linkId "0") — saat ini 000001–000005.
     */
    protected function rujukanPertanyaanIgdDariPraPermintaan($body): array
    {
        $kuesioner = collect(is_array($body) ? $body['contained'] ?? [] : [])->firstWhere('resourceType', 'Questionnaire');
        $pertanyaan = [];
        foreach ($kuesioner['item'] ?? [] as $grup) {
            foreach ($grup['item'] ?? [] as $item) {
                $linkId = (string) ($item['linkId'] ?? '');
                if ($linkId !== '') {
                    $pertanyaan[$linkId] = (string) ($item['text'] ?? '');
                }
            }
        }

        return $pertanyaan;
    }

    /**
     * Penolakan yang datang sebagai sukses HTTP: Task Pra Permintaan & Pencarian
     * Kandidat bisa berbalas 201 berisi OperationOutcome (mis. "linkId … tidak
     * valid"). Tanpa pemeriksaan ini panel menyangka kandidat "belum keluar".
     */
    protected function rujukanOperationOutcomeGagal($body): string
    {
        if (!is_array($body) || ($body['resourceType'] ?? '') !== 'OperationOutcome') {
            return '';
        }
        $issue = collect($body['issue'] ?? [])->first(fn($issue) => in_array($issue['severity'] ?? '', ['error', 'fatal'], true));
        if (!$issue) {
            return '';
        }
        $pesan = (string) ($issue['diagnostics'] ?? ($issue['details']['text'] ?? ($issue['code'] ?? 'ditolak')));

        return preg_replace('/;\s*resource=.*$/s', '', $pesan);
    }

    protected function rujukanTaskDariResponse($body): ?array
    {
        if (!is_array($body)) {
            return null;
        }
        if (($body['resourceType'] ?? '') === 'Task') {
            return $body;
        }
        foreach ($body['entry'] ?? [] as $entry) {
            if (($entry['resource']['resourceType'] ?? '') === 'Task') {
                return $entry['resource'];
            }
        }
        return null;
    }

    /**
     * Parse kandidat faskes dari Task.output[] — tiap kandidat membawa extension
     * providerAtribute (distance, estimated-time, strata, bpjs-code, kemkes-code,
     * bed-availability). Parser toleran terhadap variasi bentuk.
     *
     * `bed-availability` BERULANG, satu per jenis ruang, dan bersarang satu lapis
     * lebih dalam dari atribut lain (log staging 10/11/26):
     *   { url: bed-availability, extension: [ category "Non Intensif"|"Intensif"|"isolasi",
     *     name "Kelas I"|"ICU"|..., total, occupied, available (valueInteger) ] }
     * Dulu dibaca sebagai nilai tunggal sehingga selalu kosong. Nama ruang masih
     * kelas lama (VIP/Kelas I–III/ICU…); TIDAK ada ruang berlabel KRIS di log.
     * Hanya sebagian kandidat membawanya (19 dari 209 output di log 30 hari).
     */
    protected function rujukanParseKandidat(?array $task): array
    {
        $kandidatList = [];
        foreach ($task['output'] ?? [] as $output) {
            $referensi = $output['valueReference'] ?? null;
            if (!$referensi) {
                continue;
            }
            $kandidat = [
                'orgId' => str_replace('Organization/', '', (string) ($referensi['reference'] ?? '')),
                'nama' => (string) ($referensi['display'] ?? ''),
                'distance' => '',
                'estimatedTime' => '',
                'strata' => '',
                'bpjsCode' => '',
                'tempatTidur' => [],
            ];
            $extensions = array_merge($output['extension'] ?? [], $referensi['extension'] ?? []);
            foreach ($extensions as $extension) {
                $daftar = isset($extension['extension']) && is_array($extension['extension']) ? $extension['extension'] : [$extension];
                foreach ($daftar as $subExtension) {
                    $urlKey = strtolower((string) ($subExtension['url'] ?? ''));
                    if ($urlKey === 'bed-availability' && is_array($subExtension['extension'] ?? null)) {
                        $kandidat['tempatTidur'][] = $this->rujukanParseTempatTidur($subExtension['extension']);
                        continue;
                    }
                    $nilai = $subExtension['valueString']
                        ?? ($subExtension['valueCode'] ?? ($subExtension['valueDecimal'] ?? ($subExtension['valueInteger'] ?? ($subExtension['valueQuantity']['value'] ?? null))));
                    if ($nilai === null) {
                        continue;
                    }
                    if (str_contains($urlKey, 'distance')) {
                        $kandidat['distance'] = (string) $nilai;
                    } elseif (str_contains($urlKey, 'time')) {
                        $kandidat['estimatedTime'] = (string) $nilai;
                    } elseif (str_contains($urlKey, 'strata')) {
                        $kandidat['strata'] = (string) $nilai;
                    } elseif (str_contains($urlKey, 'bpjs')) {
                        $kandidat['bpjsCode'] = (string) $nilai;
                    }
                }
            }
            if ($kandidat['orgId'] !== '' && $kandidat['orgId'] !== 'accepted') {
                $kandidatList[] = $kandidat;
            }
        }
        return $kandidatList;
    }

    /**
     * Satu entri bed-availability → [kategori, nama, total, terisi, tersedia].
     * Angka yang tak dikirim dibiarkan null (bukan 0) supaya "tidak tahu" tak
     * terbaca sebagai "penuh".
     */
    private function rujukanParseTempatTidur(array $atributList): array
    {
        $tempatTidur = ['kategori' => '', 'nama' => '', 'total' => null, 'terisi' => null, 'tersedia' => null];
        $petaAngka = ['total' => 'total', 'occupied' => 'terisi', 'available' => 'tersedia'];
        foreach ($atributList as $atribut) {
            $urlKey = strtolower((string) ($atribut['url'] ?? ''));
            $nilai = $atribut['valueString'] ?? ($atribut['valueInteger'] ?? ($atribut['valueDecimal'] ?? null));
            if ($nilai === null) {
                continue;
            }
            if ($urlKey === 'category') {
                $tempatTidur['kategori'] = trim((string) $nilai);
            } elseif ($urlKey === 'name') {
                $tempatTidur['nama'] = trim((string) $nilai);
            } elseif (isset($petaAngka[$urlKey]) && is_numeric($nilai)) {
                $tempatTidur[$petaAngka[$urlKey]] = (int) $nilai;
            }
        }
        return $tempatTidur;
    }

    /* ═══════════════════════════════════════
     | 4. BUNDLE TASK + CAREPLAN (referral-approval)
     | $konteks: identifierTask, identifierCarePlan, encounterId, patientUuid, patientName,
     |     practitionerUuid, practitionerName, orgTujuanId, orgTujuanNama,
     |     deskripsi, specialityCode, specialityDisplay, jalur ('ranap'|'igd')
     | Task.owner = Organization TUJUAN (kunci alur approval).
    ═══════════════════════════════════════ */

    /**
     * Kategori CarePlan penentu LAYANAN yang diminta — inilah satu-satunya beda
     * bundle ranap vs gawat darurat di Postman V30062026, dan yang dibaca faskes
     * tujuan untuk tahu permintaan ini masuk ke Ranap atau IGD.
     */
    protected function rujukanKategoriRencana(string $jalur): array
    {
        return $jalur === 'ranap'
            ? ['system' => 'http://snomed.info/sct', 'code' => '736353004', 'display' => 'Inpatient care plan']
            : ['system' => 'http://terminology.kemkes.go.id', 'code' => 'TK000068', 'display' => 'Emergency care plan'];
    }

    protected function rujukanBundleApproval(array $konteks): array
    {
        $now = $this->rujukanNowIso();
        $uuidTask = (string) Str::uuid();
        $uuidCarePlan = (string) Str::uuid();

        $bundle = [
            'resourceType' => 'Bundle',
            'type' => 'transaction',
            'meta' => ['tag' => [[
                'system' => 'http://terminology.kemkes.go.id',
                'code' => 'referral-approval',
                'display' => 'Referral approval',
            ]]],
            'entry' => [
                [
                    'fullUrl' => 'urn:uuid:' . $uuidTask,
                    'resource' => [
                        'resourceType' => 'Task',
                        'identifier' => [[
                            'system' => 'http://sys-ids.kemkes.go.id/task/' . $this->rujukanOrgId(),
                            'value' => $konteks['identifierTask'],
                        ]],
                        'basedOn' => [['reference' => 'urn:uuid:' . $uuidCarePlan]],
                        'status' => 'requested',
                        'intent' => 'instance-order',
                        'priority' => 'routine',
                        'code' => ['coding' => [[
                            'system' => 'http://terminology.kemkes.go.id',
                            'code' => 'referral-approval-request',
                            'display' => 'Referral approval request',
                        ]]],
                        'for' => ['reference' => 'Patient/' . $konteks['patientUuid']],
                        'executionPeriod' => ['start' => $now],
                        'authoredOn' => $now,
                        'lastModified' => $now,
                        'requester' => ['reference' => 'Organization/' . $this->rujukanOrgId()],
                        'owner' => ['reference' => 'Organization/' . $konteks['orgTujuanId']],
                        'encounter' => ['reference' => 'Encounter/' . $konteks['encounterId']],
                        'input' => [[
                            'type' => [
                                'coding' => [[
                                    'system' => 'http://terminology.kemkes.go.id',
                                    'code' => 'referral-task',
                                    'display' => 'Referral Task',
                                ]],
                                'text' => 'Penugasan Task Rujukan',
                            ],
                            'valueReference' => [
                                'reference' => 'Organization/' . $konteks['orgTujuanId'],
                                'display' => $konteks['orgTujuanNama'],
                            ],
                        ]],
                    ],
                    'request' => ['method' => 'POST', 'url' => 'Task'],
                ],
                [
                    'fullUrl' => 'urn:uuid:' . $uuidCarePlan,
                    'resource' => [
                        'resourceType' => 'CarePlan',
                        'identifier' => [
                            [
                                'system' => 'http://sys-ids.kemkes.go.id/careplan/' . $this->rujukanOrgId(),
                                'value' => $konteks['identifierCarePlan'],
                            ],
                            [
                                'system' => 'http://sys-ids.kemkes.go.id/careplan/authoring-organization',
                                'value' => $this->rujukanOrgId(),
                            ],
                        ],
                        'status' => 'active',
                        'intent' => 'plan',
                        'category' => [
                            ['coding' => [$this->rujukanKategoriRencana($konteks['jalur'] ?? 'igd')]],
                            ['coding' => [[
                                'system' => 'http://snomed.info/sct',
                                'code' => '3457005',
                                'display' => 'Patient referral',
                            ]]],
                        ],
                        'title' => 'Rencana Rujukan Pasien',
                        'description' => $konteks['deskripsi'],
                        'subject' => [
                            'reference' => 'Patient/' . $konteks['patientUuid'],
                            'display' => $konteks['patientName'],
                        ],
                        'encounter' => ['reference' => 'Encounter/' . $konteks['encounterId']],
                        // Aturan staging 22/09/26 (belum ada di Postman V30062026): tanpa
                        // rujukan ke Task pencarian kandidat, entri Task bundle ditolak 400
                        // "supportingInfo CarePlan … wajib mereferensikan Task
                        // request-referral-candidate" — padahal Bundle-nya tetap HTTP 200.
                        'supportingInfo' => [['reference' => 'Task/' . $konteks['taskKandidatId']]],
                        'created' => $now,
                        'author' => [
                            'reference' => 'Practitioner/' . $konteks['practitionerUuid'],
                            'display' => $konteks['practitionerName'],
                        ],
                        'contributor' => [['reference' => 'Organization/' . $this->rujukanOrgId()]],
                        'activity' => [[
                            'detail' => [
                                'kind' => 'ServiceRequest',
                                'code' => [
                                    'coding' => [[
                                        'system' => 'http://terminology.kemkes.go.id/CodeSystem/clinical-speciality',
                                        'code' => $konteks['specialityCode'],
                                        'display' => $konteks['specialityDisplay'],
                                    ]],
                                    'text' => trim('Permintaan Layanan ' . ($konteks['specialityDisplay'] ?? '')),
                                ],
                                'status' => 'not-started',
                            ],
                        ]],
                    ],
                    'request' => ['method' => 'POST', 'url' => 'CarePlan'],
                ],
            ],
        ];

        // CarePlan yang sama: Bundle hanya berisi Task yang menunjuk CarePlan kunjungan
        // ini (absolut, bukan urn:uuid) — lihat rujukanKirimTugas().
        $carePlanIdTetap = trim((string) ($konteks['carePlanIdTetap'] ?? ''));
        if ($carePlanIdTetap !== '') {
            $bundle['entry'] = [$bundle['entry'][0]];
            $bundle['entry'][0]['resource']['basedOn'] = [['reference' => 'CarePlan/' . $carePlanIdTetap]];
        }

        return $this->rujukanRequest('POST', '', $bundle);
    }

    /**
     * Hash isi CarePlan — CarePlan yang sama hanya sah dipakai lagi bila yang
     * DIRENCANAKAN tidak berubah. Faskes tujuan & identifier sengaja tidak ikut:
     * justru itu yang berganti antar Task.
     */
    protected function rujukanHashIsiCarePlan(array $konteks): string
    {
        return md5(json_encode(array_map(
            fn($kunci) => (string) ($konteks[$kunci] ?? ''),
            ['taskKandidatId', 'jalur', 'deskripsi', 'specialityCode', 'specialityDisplay', 'encounterId', 'patientUuid', 'practitionerUuid']
        )));
    }

    /**
     * Kirim tugas rujukan. Satu kunjungan = SATU CarePlan; yang berganti hanya Task.
     *
     * Tim SATUSEHAT 21/09/26: saat semua tujuan menolak lalu permintaan dikirim ke
     * faskes lain, "seharusnya tetap merefer ke 1 careplan". Contoh resminya hanya
     * N Task + 1 CarePlan dalam SATU Bundle; bentuk "Task saja menunjuk CarePlan
     * yang sudah ada" belum pernah dicontohkan. Maka: bila kunjungan sudah punya
     * CarePlan dan hash isinya sama, kirim Task saja; bila server MENOLAK bentuk itu,
     * jatuh ke Bundle lengkap (CarePlan baru) sambil membawa alasannya. Gangguan
     * koneksi/5xx TIDAK dijatuhkan — status kirimnya tak pasti.
     *
     * @return array{respon:array,hashIsi:string,carePlanIdTetap:string,catatan:string}
     *         carePlanIdTetap terisi = CarePlan yang ada dipakai (Bundle tanpa entri CarePlan)
     */
    protected function rujukanKirimTugas(array $konteks, string $carePlanId, string $hashIsiCarePlan): array
    {
        $hashIsi = $this->rujukanHashIsiCarePlan($konteks);
        $hasil = ['hashIsi' => $hashIsi, 'carePlanIdTetap' => '', 'catatan' => ''];

        $carePlanId = trim($carePlanId);
        if ($carePlanId !== '' && $hashIsiCarePlan === $hashIsi) {
            $respon = $this->rujukanBundleApproval($konteks + ['carePlanIdTetap' => $carePlanId]);
            $berhasilHttp = $respon['code'] >= 200 && $respon['code'] < 300;
            $entriGagal = $berhasilHttp ? $this->rujukanEntriBundleGagal($respon['body']) : '';

            if ($berhasilHttp && $entriGagal === '') {
                return ['respon' => $respon, 'carePlanIdTetap' => $carePlanId] + $hasil;
            }
            if ($respon['code'] === 0 || $respon['code'] >= 500) {
                return ['respon' => $respon] + $hasil;
            }

            $alasan = $entriGagal !== '' ? $entriGagal : ('HTTP ' . $respon['code']);
            $hasil['catatan'] = 'Task baru tidak diterima menunjuk CarePlan ' . $carePlanId . ' — ' . mb_substr($alasan, 0, 200) . ' — dibuat CarePlan baru.';
        }

        return ['respon' => $this->rujukanBundleApproval($konteks)] + $hasil;
    }

    /**
     * Pesan entri Bundle transaction-response yang GAGAL; '' bila semua 2xx.
     *
     * SATUSEHAT membalas HTTP 200 walau salah satu entri ditolak — penolakannya
     * hanya ada di entry[].response.status + OperationOutcome di entry[].resource,
     * lengkap dengan resourceID yang TIDAK PERNAH tersimpan. Memungut id itu
     * membuat ServiceRequest berikutnya mentok "reference target(s) not found".
     */
    protected function rujukanEntriBundleGagal($body): string
    {
        foreach ((is_array($body) ? $body['entry'] ?? [] : []) as $entry) {
            $status = trim((string) ($entry['response']['status'] ?? ''));
            if ($status === '' || str_starts_with($status, '2')) {
                continue;
            }
            $pesan = collect($entry['resource']['issue'] ?? [])->pluck('diagnostics')->filter()->first();
            // Ekor teknis "; resource=… sisrute_operation=…" memakan jatah toast
            // sampai alasan aslinya terpotong; jejak lengkapnya tetap di web_log_status.
            $pesan = $pesan ? preg_replace('/;\s*resource=.*$/s', '', (string) $pesan) : $pesan;

            return ($entry['response']['resourceType'] ?? 'Entri') . ' ' . $status . ($pesan ? ': ' . $pesan : '');
        }

        return '';
    }

    /**
     * Ambil id resource hasil Bundle transaction-response per tipe.
     */
    protected function rujukanIdDariBundleResponse($body, string $resourceType): string
    {
        foreach ((is_array($body) ? $body['entry'] ?? [] : []) as $entry) {
            $resource = $entry['resource'] ?? [];
            if (($resource['resourceType'] ?? '') === $resourceType && !empty($resource['id'])) {
                return (string) $resource['id'];
            }

            // location bisa datang tiga bentuk: relatif ('CarePlan/<id>'), relatif
            // ber-riwayat ('CarePlan/<id>/_history/1'), atau URL absolut
            // ('https://…/fhir-r4/v1/CarePlan/<id>/_history/1'). Pencocokan lama
            // hanya menangani bentuk pertama, sehingga id-nya hilang diam-diam
            // padahal Bundle-nya sukses.
            $idResource = $this->rujukanIdDariLokasi((string) ($entry['response']['location'] ?? ''), $resourceType)
                ?: $this->rujukanIdDariLokasi((string) ($entry['fullUrl'] ?? ''), $resourceType);
            if ($idResource !== '') {
                return $idResource;
            }
        }

        return '';
    }

    /** Pungut '<id>' dari referensi '<Tipe>/<id>[/_history/n]', relatif maupun URL penuh. */
    private function rujukanIdDariLokasi(string $lokasi, string $resourceType): string
    {
        $lokasi = trim($lokasi);
        if ($lokasi === '') {
            return '';
        }

        // urn:uuid: dipakai untuk referensi INTERNAL bundle (belum id server) —
        // memungutnya akan menghasilkan id palsu yang tidak pernah ada di SATUSEHAT.
        if (str_starts_with($lokasi, 'urn:uuid:')) {
            return '';
        }

        if (!preg_match('#(?:^|/)' . preg_quote($resourceType, '#') . '/([A-Za-z0-9._-]+)#', $lokasi, $bagian)) {
            return '';
        }

        return $bagian[1] === '_history' ? '' : $bagian[1];
    }

    /* ═══════════════════════════════════════
     | 5. SERVICEREQUEST (pengiriman rujukan)
     | $konteks: identifier, carePlanId, jalur, deskripsi, patientUuid, encounterId,
     |     orgTujuanId, orgTujuanNama, taskKandidatId + taskApprovalId (masuk supportingInfo)
    ═══════════════════════════════════════ */
    protected function rujukanServiceRequest(array $konteks): array
    {
        $kode = $konteks['jalur'] === 'igd'
            ? ['code' => '385868005', 'display' => 'Emergency treatment management']
            : ['code' => '737481003', 'display' => 'Inpatient care management'];

        $serviceRequest = [
            'resourceType' => 'ServiceRequest',
            'identifier' => [[
                'system' => 'http://sys-ids.kemkes.go.id/servicerequest/' . $this->rujukanOrgId(),
                'value' => $konteks['identifier'],
            ]],
            'basedOn' => [['reference' => 'CarePlan/' . $konteks['carePlanId']]],
            'status' => 'active',
            'intent' => 'original-order',
            'priority' => 'stat',
            'category' => [['coding' => [[
                'system' => 'http://snomed.info/sct',
                'code' => '3457005',
                'display' => 'Patient referral',
            ]]]],
            'code' => [
                'coding' => [array_merge(['system' => 'http://snomed.info/sct'], $kode)],
                'text' => $konteks['deskripsi'],
            ],
            'subject' => ['reference' => 'Patient/' . $konteks['patientUuid']],
            'encounter' => ['reference' => 'Encounter/' . $konteks['encounterId']],
            // occurrenceDateTime = KAPAN PASIEN DIRENCANAKAN DILAYANI di faskes
            // tujuan, bukan jam kita menekan kirim. Contoh resmi memakai tanggal
            // sesudah authoredOn Task/CarePlan-nya, jadi mengisinya dengan now()
            // membuat rujukan terbaca "dilayani saat ini juga" untuk pasien yang
            // dijadwalkan besok. Fallback ke now() hanya kalau pemanggil lupa.
            'occurrenceDateTime' => $konteks['occurrenceDateTime'] ?? $this->rujukanNowIso(),
            'requester' => [
                'reference' => 'Organization/' . $this->rujukanOrgId(),
                'display' => (string) config('satusehat.organization_name'),
            ],
            'performer' => [[
                'reference' => 'Organization/' . $konteks['orgTujuanId'],
                'display' => $konteks['orgTujuanNama'],
            ]],
            'locationCode' => [['coding' => [[
                'system' => 'http://terminology.hl7.org/CodeSystem/v3-RoleCode',
                'code' => 'HOSP',
                'display' => 'Hospital',
            ]]]],
            'patientInstruction' => 'Rujukan ke ' . $konteks['orgTujuanNama'],
        ];

        // Jenis Tenaga Kesehatan Pelaksana Rujukan (playbook v6.0). Opsional —
        // lihat RujukanKompetensiOptions::PERFORMER_TYPE kenapa daftarnya belum lengkap.
        if (!empty($konteks['performerTypeKode'])) {
            $serviceRequest['performerType'] = ['coding' => [[
                'system' => 'http://snomed.info/sct',
                'code' => $konteks['performerTypeKode'],
                'display' => RujukanKompetensiOptions::PERFORMER_TYPE[$konteks['performerTypeKode']] ?? '',
            ]]];
        }

        // Diagnosis Rujukan = ServiceRequest.reasonReference → resource Condition.
        // Dipungut dari Condition yang SUDAH terkirim di kunjungan ini; kalau modul
        // SATUSEHAT Condition belum dijalankan, daftarnya kosong dan field ini
        // tidak dikirim — jangan mengarang reference ke resource yang tak ada,
        // itu ditolak validator sebagai reference_not_found.
        $conditionIds = array_values(array_filter((array) ($konteks['conditionIds'] ?? [])));
        if ($conditionIds !== []) {
            $serviceRequest['reasonReference'] = array_map(
                fn($conditionId) => ['reference' => 'Condition/' . $conditionId],
                $conditionIds
            );
        }

        // Aturan staging 22/09/26: supportingInfo WAJIB memuat Task
        // request-referral-candidate — tanpa itu balasannya 201 berisi Bundle yang
        // entrinya 400, dan nomor rujukan tak pernah terbit.
        $supportingInfo = [];
        if (!empty($konteks['taskKandidatId'])) {
            $supportingInfo[] = [
                'display' => 'Task Pencarian Kandidat Faskes Rujukan',
                'reference' => 'Task/' . $konteks['taskKandidatId'],
            ];
        }
        if (!empty($konteks['taskApprovalId'])) {
            $supportingInfo[] = [
                'display' => 'Task Respon Kandidat Faskes Rujukan',
                'reference' => 'Task/' . $konteks['taskApprovalId'],
            ];
        }
        if ($supportingInfo !== []) {
            $serviceRequest['supportingInfo'] = $supportingInfo;
        }

        return $this->rujukanRequest('POST', 'ServiceRequest', $serviceRequest);
    }

    /**
     * Nomor rujukan SATUSEHAT dari identifier ServiceRequest response.
     * Tanpa nomor ini = GAGAL walau resource terbentuk.
     */
    protected function rujukanNomorDariServiceRequest($body): string
    {
        foreach ((is_array($body) ? $body['identifier'] ?? [] : []) as $identifier) {
            if (str_contains((string) ($identifier['system'] ?? ''), 'referral-number-satusehat')) {
                return (string) ($identifier['value'] ?? '');
            }
        }
        return '';
    }

    /* ═══════════════════════════════════════
     | 6. BATAL — PATCH Task status=cancelled (JSON Patch)
    ═══════════════════════════════════════ */
    protected function rujukanTaskCancel(string $taskId): array
    {
        return $this->rujukanRequest(
            'PATCH',
            'Task/' . $taskId,
            [['op' => 'replace', 'path' => '/status', 'value' => 'cancelled']],
            'application/json-patch+json'
        );
    }

    /* ═══════════════════════════════════════
     | 7. SISI FASKES TUJUAN — persetujuan/penolakan tugas rujukan MASUK
     | Postman: "Faskes Rujukan - Persetujuan/Penolakan Tugas Rujukan"
     | (ada di use case Rawat Inap & Rawat Darurat; Rawat Jalan tidak lewat sini)
    ═══════════════════════════════════════ */

    /**
     * Kotak masuk permintaan rujukan: Task yang owner-nya RS kita, SEMUA halaman.
     * `_include=Task:based-on` menarik sekalian CarePlan-nya — di situlah nama
     * pasien, deskripsi klinis, layanan yang diminta, dan penanda jalur berada.
     *
     * Halaman berikutnya diikuti lewat link "next" lalu digabung jadi satu Bundle. Bila
     * batas tercapai atau halaman lanjutan gagal, yang sudah terbaca tetap dikembalikan
     * dengan `lengkap` = false + `sebabBelumLengkap`; pemanggil WAJIB menampilkannya.
     * `terbaca` = false: halaman pertama pun tidak terbaca (termasuk HTTP 200 yang bukan Bundle).
     *
     * @return array{code:int, body:mixed, terbaca:bool, lengkap:bool, sebabBelumLengkap:string}
     */
    protected function rujukanTaskMasuk(bool $catatSukses = true): array
    {
        $endpoint = 'Task?owner=' . urlencode($this->rujukanOrgId())
            . '&code=referral-approval-request&_include=Task:based-on';
        $batasWaktu = microtime(true) + self::KOTAK_MASUK_MAKS_DETIK;

        $halamanPertama = null;
        $daftarEntry = [];
        $endpointDibaca = [];
        $sebabBelumLengkap = '';

        while (true) {
            $endpointDibaca[] = $endpoint;
            $sisaDetik = max(1, min(10, $batasWaktu - microtime(true)));
            $hasil = $this->rujukanRequest('GET', $endpoint, catatSukses: $catatSukses, batasDetik: $sisaDetik);
            $terbaca = $hasil['code'] >= 200 && $hasil['code'] < 300
                && is_array($hasil['body']) && ($hasil['body']['resourceType'] ?? '') === 'Bundle';

            if (!$terbaca) {
                if ($halamanPertama === null) {
                    return $hasil + ['terbaca' => false, 'lengkap' => false, 'sebabBelumLengkap' => ''];
                }
                $sebabBelumLengkap = 'halaman ' . count($endpointDibaca) . ' gagal dibaca [' . $hasil['code'] . ']';
                break;
            }

            $halamanPertama ??= $hasil;
            foreach ($hasil['body']['entry'] ?? [] as $entry) {
                $resource = $entry['resource'] ?? [];
                // Isi bisa bergeser antar halaman sehingga Task yang sama terbaca dua kali:
                // disimpan sekali, memakai bacaan terakhir (paling segar).
                if (!empty($resource['id']) && ($resource['resourceType'] ?? '') !== 'OperationOutcome') {
                    $daftarEntry[($resource['resourceType'] ?? '') . '/' . $resource['id']] = $entry;
                } else {
                    $daftarEntry[] = $entry;
                }
            }

            $berikutnya = $this->rujukanHalamanBerikutnya($hasil['body']);
            if ($berikutnya === '') {
                break;
            }
            if (in_array($berikutnya, $endpointDibaca, true)) {
                $sebabBelumLengkap = 'SATUSEHAT mengulang halaman yang sama';
                break;
            }
            if (!str_starts_with($berikutnya, 'Task?') && !$this->rujukanUrlHostSatuSehat($berikutnya)) {
                $sebabBelumLengkap = 'alamat halaman berikutnya di luar server SATUSEHAT';
                break;
            }
            if (count($endpointDibaca) >= self::KOTAK_MASUK_MAKS_HALAMAN) {
                $sebabBelumLengkap = 'dibatasi ' . self::KOTAK_MASUK_MAKS_HALAMAN . ' halaman';
                break;
            }
            if (microtime(true) >= $batasWaktu) {
                $sebabBelumLengkap = 'SATUSEHAT lambat, dibatasi ' . self::KOTAK_MASUK_MAKS_DETIK . ' detik';
                break;
            }
            $endpoint = $berikutnya;
        }

        $halamanPertama['body']['entry'] = array_values($daftarEntry);
        unset($halamanPertama['body']['link']);

        return $halamanPertama + [
            'terbaca' => true,
            'lengkap' => $sebabBelumLengkap === '',
            'sebabBelumLengkap' => $sebabBelumLengkap,
        ];
    }

    /** URL link "next" sebuah Bundle; '' = halaman terakhir. */
    private function rujukanHalamanBerikutnya(array $bundle): string
    {
        foreach ($bundle['link'] ?? [] as $tautan) {
            if (($tautan['relation'] ?? '') === 'next') {
                return trim((string) ($tautan['url'] ?? ''));
            }
        }

        return '';
    }

    /** Belum dijawab = belum ada output keputusan DAN belum dibatalkan perujuk. */
    protected function rujukanBelumDijawab(array $permintaan): bool
    {
        return $permintaan['keputusan'] === '' && $permintaan['statusTask'] !== 'cancelled';
    }

    /** Detik sejak permintaan dibuat; null = waktunya kosong/tak terbaca. */
    protected function rujukanUmurDetik(string $waktu): ?int
    {
        // Tanpa jam ("2026-12-31", "2026") umurnya tidak bisa dipastikan.
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $waktu)) {
            return null;
        }

        try {
            return Carbon::now()->timestamp - Carbon::parse($waktu, config('app.timezone'))->timestamp;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Waktu yang tidak terbaca dihitung BARU, supaya permintaannya tidak hilang dari perhatian. */
    protected function rujukanPermintaanLama(array $permintaan): bool
    {
        return ($this->rujukanUmurDetik($permintaan['waktu']) ?? 0) > self::PERMINTAAN_BARU_DETIK;
    }

    /**
     * Simpan jumlah permintaan yang BELUM DIJAWAB di cache bersama, dibaca tombol
     * "Permintaan Rujukan" semua komputer. Selalu dihitung ulang dari isi kotak masuk
     * (tidak ditambah/dikurangi), jadi yang dijawab atau dibatalkan hilang sendiri.
     * $baris null = gagal membaca SATUSEHAT: angka terakhir dipertahankan + ditandai gagal,
     * supaya gangguan tidak tampil sebagai "0 permintaan".
     *
     * igd/ranap/lain/total hanya yang masuk 24 jam terakhir; sisanya di `lama`.
     * `taskIdBaruList` = semua yang layak dibunyikan (baru + tersembunyi baru).
     *
     * @param array<string, string> $tersensor hasil rujukanPermintaanTersensor()
     */
    protected function rujukanSimpanJumlahMenunggu(?array $baris, array $tersensor = [], bool $lengkap = true): void
    {
        $sekarang = Carbon::now(config('app.timezone'));

        if ($baris === null) {
            $jumlah = ['gagal' => true, 'dicekPada' => $sekarang->timestamp] + $this->rujukanJumlahMenunggu();
        } else {
            $perJalur = ['igd' => 0, 'ranap' => 0, 'lain' => 0];
            $lama = 0;
            $taskIdBaruList = [];
            foreach ($baris as $permintaan) {
                if (!$this->rujukanBelumDijawab($permintaan)) {
                    continue;
                }
                if ($this->rujukanPermintaanLama($permintaan)) {
                    $lama++;
                    continue;
                }
                $perJalur[in_array($permintaan['jalur'], ['igd', 'ranap'], true) ? $permintaan['jalur'] : 'lain']++;
                $taskIdBaruList[] = $permintaan['taskId'];
            }

            // Task yang terbaca di halaman lain tidak benar-benar tersembunyi.
            $tersembunyiList = array_values(array_diff(
                array_map(fn (string $referensi) => str_replace('Task/', '', $referensi), array_keys($tersensor)),
                array_column($baris, 'taskId')
            ));
            $tersembunyiBaruList = $this->rujukanTersembunyiBaru($tersembunyiList);

            $jumlah = $perJalur + [
                'total' => array_sum($perJalur),
                'lama' => $lama,
                'tersembunyiBaru' => count($tersembunyiBaruList),
                'tersembunyiLama' => count($tersembunyiList) - count($tersembunyiBaruList),
                'taskIdBaruList' => array_values(array_filter(array_merge($taskIdBaruList, $tersembunyiBaruList))),
                'lengkap' => $lengkap,
                'waktu' => $sekarang->format('d/m/Y H:i'),
                'terbacaPada' => $sekarang->timestamp,
                'dicekPada' => $sekarang->timestamp,
                'gagal' => false,
            ];
        }

        Cache::put('rujukan-masuk.jumlah-menunggu', $jumlah, now()->addDay());
    }

    /**
     * Task tersembunyi yang baru dikenal SIRUS dalam 24 jam terakhir. SATUSEHAT tidak
     * memberi tahu waktu maupun statusnya, jadi patokannya saat pertama kali terlihat di
     * sini. Tanpa batas ini satu Task tersembunyi membuat peringatan merah menyala terus.
     *
     * @param array<int, string> $taskIdList
     * @return array<int, string>
     */
    private function rujukanTersembunyiBaru(array $taskIdList): array
    {
        $kunci = 'rujukan-masuk.tersembunyi-terlihat';
        $sekarang = Carbon::now()->timestamp;
        $catatanAwal = (array) Cache::get($kunci, []);

        $catatan = array_filter($catatanAwal, fn (array $terlihat) => $sekarang - $terlihat['terakhir'] <= self::TERSEMBUNYI_DIINGAT_DETIK);
        foreach ($taskIdList as $taskId) {
            $catatan[$taskId] = ['pertama' => $catatan[$taskId]['pertama'] ?? $sekarang, 'terakhir' => $sekarang];
        }
        if ($catatan !== $catatanAwal) {
            Cache::put($kunci, $catatan, self::TERSEMBUNYI_DIINGAT_DETIK);
        }

        return array_values(array_filter($taskIdList, fn (string $taskId) => $sekarang - $catatan[$taskId]['pertama'] <= self::PERMINTAAN_BARU_DETIK));
    }

    /**
     * Hasil cek terakhir; `waktu` kosong = belum pernah berhasil dibaca.
     * Cache dari versi sebelumnya (tanpa kunci baru) dianggap perlu dicek ulang segera.
     */
    protected function rujukanJumlahMenunggu(): array
    {
        $tersimpan = Cache::get('rujukan-masuk.jumlah-menunggu');
        $tersimpan = is_array($tersimpan) ? $tersimpan : [];
        if (!array_key_exists('terbacaPada', $tersimpan)) {
            $tersimpan['dicekPada'] = 0;
        }

        return $tersimpan + [
            'igd' => 0, 'ranap' => 0, 'lain' => 0, 'total' => 0, 'lama' => 0,
            'tersembunyiBaru' => 0, 'tersembunyiLama' => 0, 'taskIdBaruList' => [],
            'lengkap' => true, 'waktu' => '', 'terbacaPada' => 0, 'dicekPada' => 0, 'gagal' => false,
        ];
    }

    /**
     * Satu permintaan masuk berdasarkan Task ID — untuk Task yang tidak ikut
     * termuat di kotak masuk. Tetap dikunci `owner` = RS kita + code approval,
     * jadi Task milik RS lain / jenis lain tidak bisa ditarik lewat layar ini.
     * Bentuk body sama dengan rujukanTaskMasuk() → parser yang sama dipakai.
     */
    protected function rujukanTaskMasukById(string $taskId): array
    {
        return $this->rujukanRequest(
            'GET',
            'Task?_id=' . urlencode($taskId)
                . '&owner=' . urlencode($this->rujukanOrgId())
                . '&code=referral-approval-request&_include=Task:based-on'
        );
    }

    /**
     * Sisi PERUJUK — baca keputusan accepted/rejected dari faskes tujuan.
     * Parameter `encounter` sah sebagai filter (konfirmasi tim SATUSEHAT 14/08/26),
     * jadi tak perlu menyapu seluruh Task RS untuk memantau satu kunjungan.
     *
     * `_include=Task:based-on` ikut seperti di kotak masuk: nama pasien, layanan yang
     * diminta, dan penanda jalur hanya ada di CarePlan, tidak pernah di Task. Di arah
     * KELUAR ini CarePlan-nya kita sendiri yang membuat, jadi mestinya tidak kena
     * sensor consent seperti rujukan masuk — tapi penanganan tersensor tetap dipakai
     * supaya layar tidak bohong kalau ternyata kena juga.
     */
    protected function rujukanTaskByRequester(?string $encounterId = null): array
    {
        $endpoint = 'Task?code=referral-approval-request&requester=' . urlencode($this->rujukanOrgId())
            . '&_include=Task:based-on';
        if (!empty($encounterId)) {
            $endpoint .= '&encounter=' . urlencode($encounterId);
        }

        return $this->rujukanRequest('GET', $endpoint);
    }

    /**
     * Temukan kembali tugas rujukan yang SUDAH terkirim untuk satu kunjungan.
     *
     * Dipakai memulihkan keadaan ketika Bundle diterima SATUSEHAT tapi id-nya
     * gagal dibaca dari response: Task & CarePlan-nya sudah ada di sana, jadi
     * mengirim ulang hanya akan menumpuk duplikat di faskes tujuan.
     *
     * @return array{taskId:string,carePlanId:string,ownerOrgId:string,ditemukan:bool}
     */
    protected function rujukanPulihkanTugasTerakhir(string $encounterId): array
    {
        $tidakDitemukan = ['taskId' => '', 'carePlanId' => '', 'ownerOrgId' => '', 'ditemukan' => false];
        if ($encounterId === '') {
            return $tidakDitemukan;
        }

        $respon = $this->rujukanTaskByRequester($encounterId);
        if ($respon['code'] < 200 || $respon['code'] >= 300) {
            return $tidakDitemukan;
        }

        $kandidatTask = [];
        foreach (($respon['body']['entry'] ?? []) as $entry) {
            $resource = $entry['resource'] ?? [];
            if (($resource['resourceType'] ?? '') === 'Task' && !empty($resource['id'])) {
                $kandidatTask[] = $resource;
            }
        }
        if ($kandidatTask === []) {
            return $tidakDitemukan;
        }

        // Satu kunjungan bisa punya beberapa percobaan; ambil yang PALING BARU.
        usort($kandidatTask, fn($tugasPertama, $tugasKedua) => strcmp((string) ($tugasKedua['authoredOn'] ?? ''), (string) ($tugasPertama['authoredOn'] ?? '')));
        $task = $kandidatTask[0];

        $status = (string) ($task['status'] ?? '');
        // Ditolak tercatat sebagai status 'completed' + output 'rejected' — statusnya
        // saja tidak cukup. Tugas yang ditolak sudah final; mengadopsinya akan
        // mengunci kunjungan dari pengiriman ke faskes lain.
        $keputusan = $this->rujukanKeputusanDariTask($task);

        return [
            'taskId' => (string) $task['id'],
            'carePlanId' => str_replace('CarePlan/', '', (string) ($task['basedOn'][0]['reference'] ?? '')),
            'ownerOrgId' => str_replace('Organization/', '', (string) ($task['owner']['reference'] ?? '')),
            'status' => $status,
            // 'aktif' = tugas ini masih mewakili kunjungan tsb, jadi TIDAK boleh
            // ditimpa tugas baru. 'completed' ikut aktif: sudah dijawab faskes
            // tujuan, dan mengirim tugas kedua justru menganulir jawabannya.
            // Yang mati cuma yang memang sudah ditutup/rusak.
            'aktif' => !in_array($status, ['cancelled', 'entered-in-error', 'failed', 'rejected'], true) && $keputusan !== 'rejected',
            'ditemukan' => true,
        ];
    }

    /**
     * Jawab satu tugas rujukan: status jadi completed + output berisi keputusan.
     * JSON Patch, content-type application/json-patch+json (sama dengan pembatalan).
     */
    protected function rujukanTaskRespon(string $taskId, string $keputusan): array
    {
        $keputusan = $keputusan === 'accepted' ? 'accepted' : 'rejected';

        $patch = [
            ['op' => 'replace', 'path' => '/status', 'value' => 'completed'],
            [
                'op' => 'add',
                'path' => '/output',
                'value' => [[
                    'type' => [
                        'coding' => [[
                            'system' => 'http://terminology.kemkes.go.id',
                            'code' => 'response-referral-task',
                            'display' => 'Response referral task',
                        ]],
                        'text' => 'Respon atas Task Rujukan',
                    ],
                    'valueCoding' => [
                        'system' => 'http://hl7.org/fhir/task-status',
                        'code' => $keputusan,
                        'display' => ucfirst($keputusan),
                    ],
                ]],
            ],
        ];

        $hasil = $this->rujukanRequest('PATCH', 'Task/' . $taskId, $patch, 'application/json-patch+json');

        $sukses = $hasil['code'] >= 200 && $hasil['code'] < 300 && $this->rujukanOperationOutcomeGagal($hasil['body']) === '';
        if ($sukses || $hasil['code'] === 0) {
            return $hasil;
        }

        // Balasan GAGAL BELUM TENTU GAGAL. Sejak 28/09/26 SATUSEHAT membalas PATCH
        // ini "duplicate — Task … sudah ada" (sisrute_status=409, kadang HTTP 409,
        // kadang HTTP 200 berisi OperationOutcome), padahal GET Task sesudahnya
        // sudah completed + keputusan kita. Kalau dipercaya mentah, petugas
        // menekan Setujui lagi dan janji rujukan tak pernah tercatat. Jadi Task-nya
        // dibaca ulang: keputusan kita sudah tercatat = sukses; selain itu balasan
        // aslinya diteruskan (2xx dijadikan 422 supaya pemanggil tahu gagal).
        $task = $this->rujukanTaskDariResponse($this->rujukanGetTask($taskId)['body'] ?? null);
        if ($task && ($task['status'] ?? '') === 'completed' && $this->rujukanKeputusanDariTask($task) === $keputusan) {
            return ['code' => 200, 'body' => $task];
        }

        return ['code' => $hasil['code'] >= 300 ? $hasil['code'] : 422, 'body' => $hasil['body']];
    }

    /**
     * Rujukan resmi (ServiceRequest) atas permintaan yang SUDAH kita setujui.
     *
     * KENAPA HARUS DICARI, bukan diterima. Saat kita menekan Setujui, rujukan
     * resminya BELUM ADA: perujuk baru menerbitkan ServiceRequest sesudah melihat
     * jawaban kita. Jadi nomornya mustahil ikut di permintaan, dan satu-satunya
     * cara mendapatkannya adalah menariknya belakangan — persis saat kita butuh,
     * yaitu ketika membuat Encounter untuk pasien itu (`Encounter.basedOn` wajib
     * menunjuk ServiceRequest rujukan sejak aturan 19/08/26).
     *
     * DUA JALAN CARI, KEDUANYA BELUM PERNAH DIUJI KE SATUSEHAT. Parameter
     * pencarian ServiceRequest tidak ada di Postman V30062026 (di sana rujukan
     * cuma dibuat, tak pernah dicari), jadi keduanya dicoba berurutan dan
     * kegagalan salah satunya bukan error:
     *   1. `based-on=CarePlan/<rencanaId>` — paling tepat: satu permintaan rujukan
     *      punya tepat satu CarePlan, dan ServiceRequest-nya menunjuk balik ke situ.
     *   2. `subject=Patient/<ihs>` lalu disaring di sini — dipakai kalau (1) ditolak.
     *
     * TIDAK PERNAH MENEBAK. Yang diterima hanya ServiceRequest yang menunjuk
     * CarePlan atau Task permintaan ini; kecocokan lemah (pasien + faskes tujuan
     * sama) SENGAJA ditolak, karena satu pasien bisa punya lebih dari satu rujukan
     * dan salah tempel berarti kunjungan kita tersambung ke rujukan orang lain —
     * kesalahan yang tak terlihat di layar mana pun.
     *
     * @param  array{rencanaId?: string, taskId?: string, pasienIhs?: string}  $petunjuk
     * @return array{ditemukan: bool, serviceRequestId: string, noRujukan: string, pesan: string}
     */
    protected function rujukanCariServiceRequestMasuk(array $petunjuk): array
    {
        $rencanaId = trim((string) ($petunjuk['rencanaId'] ?? ''));
        $taskId = trim((string) ($petunjuk['taskId'] ?? ''));
        $pasienIhs = trim((string) ($petunjuk['pasienIhs'] ?? ''));

        $kosong = ['ditemukan' => false, 'serviceRequestId' => '', 'noRujukan' => '', 'pesan' => ''];

        if ($rencanaId === '' && $taskId === '') {
            return array_merge($kosong, ['pesan' => 'Permintaan rujukan tidak menyimpan id CarePlan maupun Task.']);
        }

        $pencarian = [];
        if ($rencanaId !== '') {
            $pencarian[] = 'ServiceRequest?based-on=' . urlencode('CarePlan/' . $rencanaId);
        }
        if ($pasienIhs !== '') {
            $pencarian[] = 'ServiceRequest?subject=' . urlencode('Patient/' . $pasienIhs);
        }

        if ($pencarian === []) {
            // Punya taskId tapi tak punya satu pun kunci yang bisa dicari: Task
            // bukan parameter pencarian ServiceRequest, ia cuma penyaring hasil.
            return array_merge($kosong, ['pesan' => 'Janji rujukan tidak menyimpan id CarePlan maupun IHS pasien, jadi tak ada yang bisa dicari.']);
        }

        $pesanTerakhir = 'Rujukan resmi belum terbit di SATUSEHAT.';

        foreach ($pencarian as $endpoint) {
            $respon = $this->rujukanRequest('GET', $endpoint);

            if ($respon['code'] < 200 || $respon['code'] >= 300) {
                // Parameter ditolak / gangguan pusat: coba jalan berikutnya.
                $pesanTerakhir = 'Pencarian rujukan resmi ditolak [' . $respon['code'] . '].';
                continue;
            }

            $cocok = $this->rujukanServiceRequestCocok($respon['body'], $rencanaId, $taskId);

            if ($cocok !== null) {
                return [
                    'ditemukan' => true,
                    'serviceRequestId' => (string) ($cocok['id'] ?? ''),
                    'noRujukan' => $this->rujukanNomorDariServiceRequest($cocok),
                    'pesan' => '',
                ];
            }

            $pesanTerakhir = 'Rujukan resmi belum terbit di SATUSEHAT.';
        }

        return array_merge($kosong, ['pesan' => $pesanTerakhir]);
    }

    /**
     * Semua rujukan resmi (ServiceRequest) aktif yang DITUJUKAN ke RS kita.
     *
     * Satu panggilan untuk seluruh janji, bukan satu per janji — kuota staging
     * pernah habis (429). Bentuk parameter ini TERBUKTI dipakai RS lain di grup
     * resmi (22/05/26, RSIA Masyita: `performer=Organization/<org>&status=active
     * &_count=100`, isinya muncul lengkap dengan supportingInfo → Task); Postman
     * V30062026 sendiri hanya mencontohkan cari per nomor rujukan.
     *
     * Hasilnya disaring pemanggil lewat rujukanServiceRequestCocok() — performer
     * kita saja tidak cukup untuk menempelkan rujukan ke janji tertentu.
     * Batas 100 entri tanpa paging: cukup selama rujukan aktif ke kita masih
     * puluhan; kalau Bundle membawa link 'next', sisanya belum terbaca.
     */
    protected function rujukanServiceRequestMasukAktif(): array
    {
        return $this->rujukanRequest(
            'GET',
            'ServiceRequest?performer=' . urlencode('Organization/' . $this->rujukanOrgId())
                . '&status=active&_count=100'
        );
    }

    /**
     * ServiceRequest dalam Bundle yang benar-benar milik permintaan ini.
     *
     * Kecocokan diukur pada tautan yang dibuat perujuk sendiri saat mengirim
     * rujukan: `basedOn` → CarePlan permintaan, `supportingInfo` → Task
     * persetujuan. Selain itu tidak dianggap cocok.
     */
    private function rujukanServiceRequestCocok($body, string $rencanaId, string $taskId): ?array
    {
        if (! is_array($body)) {
            return null;
        }

        // Bundle hasil pencarian, atau resource tunggal.
        $daftar = isset($body['entry'])
            ? array_map(fn($entry) => $entry['resource'] ?? [], (array) $body['entry'])
            : [$body];

        foreach ($daftar as $resource) {
            if (($resource['resourceType'] ?? '') !== 'ServiceRequest') {
                continue;
            }

            $referensi = [];
            foreach ((array) ($resource['basedOn'] ?? []) as $satu) {
                $referensi[] = (string) ($satu['reference'] ?? '');
            }
            foreach ((array) ($resource['supportingInfo'] ?? []) as $satu) {
                $referensi[] = (string) ($satu['reference'] ?? '');
            }

            $cocokRencana = $rencanaId !== '' && in_array('CarePlan/' . $rencanaId, $referensi, true);
            $cocokTugas = $taskId !== '' && in_array('Task/' . $taskId, $referensi, true);

            if ($cocokRencana || $cocokTugas) {
                return $resource;
            }
        }

        return null;
    }

    /**
     * Bundle searchset (Task + CarePlan hasil _include) → baris siap tampil.
     * Dipakai DUA layar: kotak masuk `Task?owner=<kita>` dan pemantauan rujukan
     * keluar `Task?requester=<kita>`. Bentuk bundle-nya identik, yang berbeda hanya
     * organisasi mana yang menarik untuk ditampilkan — karena itu tidak dipecah dua.
     * Terbaru di atas. Tahan bentuk: CarePlan boleh tidak ikut (baris tetap muncul,
     * kolomnya kosong) supaya permintaan tidak hilang dari kotak masuk hanya
     * karena rencana perawatannya gagal di-include.
     *
     * PENTING — CarePlan sering TIDAK ikut bukan karena perujuk lalai, melainkan
     * karena SATUSEHAT menyensornya: entry pengganti bertipe OperationOutcome
     * berbunyi "No consent available for CarePlan/<id>". Referensi yang disensor
     * dikumpulkan ke `diblokir` supaya UI bisa membedakan "perujuk tidak mengisi"
     * dari "kita tidak boleh membaca" — dua hal yang menuntut tindak lanjut beda.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function rujukanParsePermintaanMasuk($body): array
    {
        if (!is_array($body)) {
            return [];
        }

        $daftarRencana = [];
        $daftarTask = [];
        $diblokir = [];
        foreach ($body['entry'] ?? [] as $entry) {
            $resource = $entry['resource'] ?? [];
            $tipe = $resource['resourceType'] ?? '';
            if ($tipe === 'Task') {
                $daftarTask[] = $resource;
            } elseif ($tipe === 'CarePlan') {
                $daftarRencana[(string) ($resource['id'] ?? '')] = $resource;
            } elseif ($tipe === 'OperationOutcome') {
                $diblokir += $this->rujukanReferensiTersensor($resource);
            }
        }

        $baris = [];
        foreach ($daftarTask as $task) {
            $rencanaId = str_replace('CarePlan/', '', (string) ($task['basedOn'][0]['reference'] ?? ''));
            $rencana = $daftarRencana[$rencanaId] ?? [];
            $layanan = $rencana['activity'][0]['detail']['code'] ?? [];

            $baris[] = [
                'taskId' => (string) ($task['id'] ?? ''),
                'noPermintaan' => (string) ($task['identifier'][0]['value'] ?? ''),
                'statusTask' => (string) ($task['status'] ?? ''),
                'keputusan' => $this->rujukanKeputusanDariTask($task),
                'waktu' => (string) ($task['authoredOn'] ?? ($task['lastModified'] ?? '')),
                'pasienId' => str_replace('Patient/', '', (string) ($task['for']['reference'] ?? '')),
                'pasienNama' => (string) ($rencana['subject']['display'] ?? ''),
                // Dua sisi sekaligus: kotak masuk memakai perujukOrgId (requester),
                // pemantauan rujukan keluar memakai tujuanOrgId (owner). Task yang sama
                // dibaca dari dua arah, jadi keduanya dipungut di satu tempat.
                'perujukOrgId' => str_replace('Organization/', '', (string) ($task['requester']['reference'] ?? '')),
                'tujuanOrgId' => str_replace('Organization/', '', (string) ($task['owner']['reference'] ?? '')),
                'encounterId' => str_replace('Encounter/', '', (string) ($task['encounter']['reference'] ?? '')),
                'diagnosaId' => str_replace('Condition/', '', (string) ($task['reasonReference']['reference'] ?? '')),
                'rencanaId' => $rencanaId,
                'jalur' => $this->rujukanJalurDariRencana($rencana),
                'layananKode' => (string) ($layanan['coding'][0]['code'] ?? ''),
                'layananNama' => (string) ($layanan['coding'][0]['display'] ?? ($layanan['text'] ?? '')),
                'deskripsi' => (string) ($rencana['description'] ?? ''),
                'dokterPerujuk' => (string) ($rencana['author']['display'] ?? ''),
                // Semua kolom di atas yang bersumber CarePlan kosong berjamaah kalau
                // rencananya disensor. Penanda ini yang dipakai blade untuk memilih
                // kalimat "diblokir consent" alih-alih menuduh perujuk tidak mengisi.
                'rencanaDiblokir' => $rencanaId !== '' && !$rencana && isset($diblokir['CarePlan/' . $rencanaId]),
            ];
        }

        usort($baris, fn($barisPertama, $barisKedua) => strcmp($barisKedua['waktu'], $barisPertama['waktu']));

        return $baris;
    }

    /**
     * PERMINTAAN yang hilang seluruhnya karena consent — bukan sekadar rencananya.
     *
     * Bundle bisa menyensor Task-nya sendiri, bukan cuma CarePlan:
     *   "No consent available for Task/7a974c5c-…"   (contoh resmi Postman V30062026)
     * Bedanya besar. CarePlan tersensor cuma mengosongkan kolom — barisnya tetap ada
     * dan petugas masih bisa menjawab. TASK tersensor tidak menyisakan baris apa pun:
     * permintaan itu tak pernah tampil, tak bisa dijawab, dan tanpa penanda di layar
     * tidak ada yang tahu ia pernah datang — padahal perujuk menunggu dan disarankan
     * pindah kandidat setelah ±15 menit. Karena itu jumlahnya wajib dimunculkan.
     *
     * @return array<string, string> ['Task/<id>' => alasan]
     */
    protected function rujukanPermintaanTersensor($body): array
    {
        if (!is_array($body)) {
            return [];
        }

        $hasil = [];
        foreach ($body['entry'] ?? [] as $entry) {
            $resource = $entry['resource'] ?? [];
            if (($resource['resourceType'] ?? '') !== 'OperationOutcome') {
                continue;
            }

            foreach ($this->rujukanReferensiTersensor($resource) as $referensi => $alasan) {
                if (str_starts_with($referensi, 'Task/')) {
                    $hasil[$referensi] = $alasan;
                }
            }
        }

        return $hasil;
    }

    /**
     * Referensi yang DISENSOR SATUSEHAT dari sebuah OperationOutcome.
     * Bentuk yang dikirim (diamati langsung 15/08/2026):
     *   issue[].code       = "suppressed"
     *   issue[].details.text = "The operation did not return any information due to consent or privacy rules."
     *   issue[].diagnostics  = "No consent available for CarePlan/a71523c5-…"
     * Referensinya hanya ada di kalimat bebas `diagnostics`, jadi terpaksa dipungut
     * dengan regex — tak ada field terstruktur yang menyebut resource mana.
     * Tipe resource-nya TIDAK selalu CarePlan (Task juga disensor), karena itu
     * regexnya sengaja generik dan penyaringan tipe dikerjakan pemanggil.
     *
     * @return array<string, string> ['<Tipe>/<id>' => alasan]
     */
    protected function rujukanReferensiTersensor(array $outcome): array
    {
        $hasil = [];
        foreach ($outcome['issue'] ?? [] as $issue) {
            $diagnostics = (string) ($issue['diagnostics'] ?? '');
            $alasan = (string) ($issue['details']['text'] ?? $diagnostics);

            if (preg_match('~\b([A-Z][A-Za-z]+)/([A-Za-z0-9\-\.]{1,64})~', $diagnostics, $cocok)) {
                $hasil[$cocok[1] . '/' . $cocok[2]] = $alasan;
            }
        }

        return $hasil;
    }

    /**
     * Jalur yang diminta perujuk, dibaca dari kategori CarePlan
     * (736353004 Inpatient care plan vs TK000068 Emergency care plan).
     */
    protected function rujukanJalurDariRencana(array $rencana): string
    {
        foreach ($rencana['category'] ?? [] as $kategori) {
            foreach ($kategori['coding'] ?? [] as $coding) {
                $kode = (string) ($coding['code'] ?? '');
                if ($kode === '736353004') {
                    return 'ranap';
                }
                if ($kode === 'TK000068') {
                    return 'igd';
                }
            }
        }

        return '';
    }

    /**
     * Keputusan yang sudah tercatat di Task.output — '' berarti belum dijawab.
     */
    protected function rujukanKeputusanDariTask(array $task): string
    {
        foreach ($task['output'] ?? [] as $output) {
            $kode = strtolower((string) ($output['valueCoding']['code'] ?? ''));
            if ($kode === 'accepted' || $kode === 'rejected') {
                return $kode;
            }
        }

        return '';
    }

    /**
     * Nama RS dari Organization. Di-cache 1 hari; kegagalan TIDAK di-cache
     * supaya gangguan sesaat tidak membuat kolom perujuk kosong seharian.
     */
    protected function rujukanNamaOrganisasi(string $orgId): string
    {
        if ($orgId === '') {
            return '';
        }

        $kunci = 'satusehat_rujukan_org_' . $orgId;
        $tersimpan = Cache::get($kunci);
        if (is_string($tersimpan) && $tersimpan !== '') {
            return $tersimpan;
        }

        $hasil = $this->rujukanRequest('GET', 'Organization/' . urlencode($orgId));
        $nama = $hasil['code'] === 200 && is_array($hasil['body']) ? (string) ($hasil['body']['name'] ?? '') : '';
        if ($nama !== '') {
            Cache::put($kunci, $nama, 86400);
        }

        return $nama;
    }

    /**
     * Alamat RS dari Organization.address (line, kecamatan, kab/kota, provinsi, kode pos).
     * Dipakai surat pengantar rujukan — PMK 16/2024 Pasal 17 mensyaratkan identitas
     * fasyankes penerima. Cache & aturan kegagalan sama dengan rujukanNamaOrganisasi().
     */
    protected function rujukanAlamatOrganisasi(string $orgId): string
    {
        if ($orgId === '') {
            return '';
        }

        $kunci = 'satusehat_rujukan_org_alamat_' . $orgId;
        $tersimpan = Cache::get($kunci);
        if (is_string($tersimpan) && $tersimpan !== '') {
            return $tersimpan;
        }

        $hasil = $this->rujukanRequest('GET', 'Organization/' . urlencode($orgId));
        $alamat = $hasil['code'] === 200 && is_array($hasil['body']) ? ($hasil['body']['address'][0] ?? []) : [];
        $district = trim((string) ($alamat['district'] ?? ''));
        $teks = collect(array_merge(
            (array) ($alamat['line'] ?? []),
            [$district !== '' ? 'Kec. ' . $district : '', $alamat['city'] ?? '', $alamat['state'] ?? '', $alamat['postalCode'] ?? ''],
        ))->map(fn ($bagian) => trim((string) $bagian))->filter()->implode(', ');
        if ($teks !== '') {
            Cache::put($kunci, $teks, 86400);
        }

        return $teks;
    }
}
