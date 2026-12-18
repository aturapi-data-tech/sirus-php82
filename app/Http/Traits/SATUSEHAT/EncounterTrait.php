<?php
// app/Http/Traits/SATUSEHATEncounterTrait.php

namespace App\Http\Traits\SATUSEHAT;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 2. Encounter → Encounter (kunjungan: pusat semua data)
// │ Jalur       : RJ · UGD · RI
// │ Arah data   : JSON kunjungan + IHS master (pasien, dokter, poli/kamar) dari kartu pemanggil
// │               → createNewEncounter() POST · startRoomEncounter()/tambahStatusEncounter() PUT
// │               · siapkanFinishEncounter() lalu PUT finished
// │ Menunjuk ke : Patient (subject) · Practitioner (participant) · Location (location)
// │               · Organization (serviceProvider) · ServiceRequest (basedOn)
// │               · Condition (diagnosis, saat finish)
// │ Urutan kirim: PERTAMA (create); finish sesudah Condition, sebelum Composition
// │ Dipakai oleh: rj|ugd|ri/satu-sehat/⚡kirim-encounter, ri/⚡kirim-episode
// │ Terminologi : B01EncounterNovelty (status pengunjung), B02EncounterDischargeDisposition
// │ Catatan     : identifier WAJIB stabil (RJ-/UGD-/RI-{no}); statusHistory start+end (10122)
// └─────────────────────────────────────────────────────────────────────────

trait EncounterTrait
{
    use SatuSehatTrait;

    /**
     * Membuat encounter baru (Kunjungan Baru)
     *
     * @param array $data  // pastikan 'locationId' disertakan
     * @return array
     */
    public function createNewEncounter(array $data): array
    {
        // Cek wajib: lokasi harus ada
        if (empty($data['locationId'])) {
            throw new \InvalidArgumentException('Parameter locationId wajib disertakan untuk membuat Encounter.');
        }

        // Build payload dasarnya
        $payload = $this->buildBaseEncounterPayload($data);

        // Set status awal dan tambahkan history
        $start = $payload['period']['start'];
        $payload['status'] = 'arrived';
        $payload['statusHistory'][] = [
            'status' => 'arrived',
            'period' => ['start' => $start],
        ];

        // Opsional: kelas layanan di lokasi — ['system' => ..., 'code' => ..., 'display' => ...].
        if (!empty($data['kelasLayanan'])) {
            $payload = $this->pasangKelasLayanan($payload, $data['kelasLayanan']['system'],
                $data['kelasLayanan']['code'], $data['kelasLayanan']['display']);
        }

        // Opsional: status pengunjung baru/lama — ['EncounterToFacility' => 'new', ...]
        // (App\Support\Terminologi\B01EncounterNovelty).
        if (!empty($data['kebaruan'])) {
            $payload = $this->pasangKebaruan($payload, $data['kebaruan']);
        }

        // Opsional: Encounter ini terjadi karena permintaan resmi — id ServiceRequest
        // (mis. rujukan rawat inap dari IGD, lihat RujukanRawatInapTrait).
        if (!empty($data['basedOn'])) {
            $payload['basedOn'] = [['reference' => 'ServiceRequest/' . $data['basedOn']]];
        }

        // Jalankan request ke SatuSehat
        return $this->makeRequest('post', 'Encounter', $payload);
    }

    /**
     * Pasang extension kelas layanan (ServiceClass) pada setiap Encounter.location yang belum
     * memilikinya. WAJIB di IGD (serviceClass.value & .upgradeClassIndicator bertanda *),
     * opsional di RJ/RI. Canonical dari SATUSEHAT FHIR R4 IG (Simplifier, Extensions/ServiceClass).
     *
     * @param  string $kelasSystem  …/locationServiceClass-Outpatient | …/locationServiceClass-Inpatient
     */
    public function pasangKelasLayanan(array $encounter, string $kelasSystem, string $kode, string $display,
        string $indikator = 'kelas-tetap', string $indikatorDisplay = 'Kelas Tetap Perawatan'): array
    {
        $url = 'https://fhir.kemkes.go.id/r4/StructureDefinition/ServiceClass';
        $extension = [
            'url' => $url,
            'extension' => [
                ['url' => 'value', 'valueCodeableConcept' => ['coding' => [[
                    'system' => $kelasSystem, 'code' => $kode, 'display' => $display,
                ]]]],
                ['url' => 'upgradeClassIndicator', 'valueCodeableConcept' => ['coding' => [[
                    'system' => 'http://terminology.kemkes.go.id/CodeSystem/locationUpgradeClass',
                    'code' => $indikator, 'display' => $indikatorDisplay,
                ]]]],
            ],
        ];

        foreach ($encounter['location'] ?? [] as $indeks => $lokasi) {
            $sudahAda = collect($lokasi['extension'] ?? [])->contains(fn($ext) => ($ext['url'] ?? '') === $url);
            if (!$sudahAda) {
                $encounter['location'][$indeks]['extension'][] = $extension;
            }
        }

        return $encounter;
    }

    /**
     * Pasang/ganti extension status pengunjung (EncounterToFacility / EncounterToSpecialty /
     * EncounterToEpisode, valueCode new|returning|unknown). Dipakai saat create dan saat
     * finish (Encounter lama yang terbentuk sebelum extension ini ada ikut dilengkapi).
     *
     * @param  array<string, string> $kebaruan nama extension => valueCode
     */
    public function pasangKebaruan(array $encounter, array $kebaruan): array
    {
        $urlDasar = \App\Support\Terminologi\B01EncounterNovelty::URL_DASAR;
        $urlBaruList = array_map(fn($nama) => $urlDasar . $nama, array_keys($kebaruan));

        $extensionList = array_values(array_filter(
            $encounter['extension'] ?? [],
            fn($ext) => !in_array($ext['url'] ?? '', $urlBaruList, true)
        ));
        foreach ($kebaruan as $nama => $nilai) {
            $extensionList[] = ['url' => $urlDasar . $nama, 'valueCode' => $nilai];
        }
        $encounter['extension'] = $extensionList;

        return $encounter;
    }

    /**
     * Pindahkan Encounter ke status berikutnya tanpa mengubah lokasi (mis. 'triaged' di IGD).
     * PUT berisi seluruh Encounter hasil GET — FHIR tak mengenal partial update.
     */
    public function tambahStatusEncounter(string $encounterId, string $status, string $mulaiIso): array
    {
        $existing = $this->getEncounter($encounterId);
        $existing['status'] = $status;
        $existing['statusHistory'][] = [
            'status' => $status,
            'period' => ['start' => $mulaiIso],
        ];

        return $this->makeRequest('put', "Encounter/{$encounterId}", $existing);
    }

    /**
     * Update encounter status ke 'in-progress' (Pasien Masuk Ruang)
     */
    public function startRoomEncounter(string $encounterId, array $data = []): array
    {
        // Dapatkan encounter existing
        $existing = $this->getEncounter($encounterId);

        // Mulai periode dari tanggal RJ (ISO8601)
        $start = isset($data['startDate'])
            ? (\Carbon\Carbon::parse($data['startDate']))->toIso8601String()
            : throw new \RuntimeException('Encounter.startDate: tanggal mulai tidak dikirim dari data — tidak diisi jam sekarang.');

        // Update status dan history
        $existing['status'] = 'in-progress';
        $existing['statusHistory'][] = [
            'status' => 'in-progress',
            'period' => ['start' => $start],
        ];

        // Lokasi baru hanya ditambahkan bila BERBEDA dari lokasi terakhir — dulu lokasi yang sama
        // (poli/IGD saat arrived) tercatat dua kali begitu Encounter masuk in-progress.
        $lokasiList = $existing['location'] ?? [];
        $lokasiTerakhir = end($lokasiList) ?: [];
        $referensiBaru = 'Location/' . ($data['locationId'] ?? '');
        if (!empty($data['locationId']) && ($lokasiTerakhir['location']['reference'] ?? '') !== $referensiBaru) {
            $existing['location'][] = [
                'location' => ['reference' => 'Location/' . $data['locationId']],
                'status'   => 'active',
                'period'   => ['start' => $start],
            ];
        }

        return $this->makeRequest('put', "Encounter/{$encounterId}", $existing);
    }

    /**
     * Get encounter by ID
     */
    public function getEncounter(string $encounterId): array
    {
        return $this->makeRequest('get', "Encounter/{$encounterId}");
    }

    /**
     * Build payload dasar untuk Encounter
     *
     * @param array $data
     * @return array
     */
    protected function buildBaseEncounterPayload(array $data): array
    {
        // Mulai periode dari tanggal RJ (ISO8601)
        $start = isset($data['startDate'])
            ? (\Carbon\Carbon::parse($data['startDate']))->toIso8601String()
            : throw new \RuntimeException('Encounter.startDate: tanggal mulai tidak dikirim dari data — tidak diisi jam sekarang.');

        // Identifier dengan sistem resmi SatuSehat
        $identifierSystem = 'http://sys-ids.kemkes.go.id/encounter/' . $this->organizationId;
        // Nilai identifier WAJIB stabil per kunjungan (RJ-{rj_no}, UGD-{rj_no}, RI-{rihdr_no}):
        // dulu cadangan uniqid() membuat kirim ulang tercatat sebagai kunjungan baru (dobel).
        $identifierValue  = filled($data['encounterId'] ?? null)
            ? (string) $data['encounterId']
            : throw new \InvalidArgumentException('Parameter encounterId (identifier lokal kunjungan) wajib disertakan.');

        // Bangun payload
        $payload = [
            'resourceType'  => 'Encounter',
            'identifier'    => [[
                'system' => $identifierSystem,
                'value'  => $identifierValue,
            ]],
            'status'        => 'planned',
            'statusHistory' => [[
                'status' => 'planned',
                'period' => ['start' => $start],
            ]],
            'class'         => [
                'system'  => 'http://terminology.hl7.org/CodeSystem/v3-ActCode',
                'code'    => $data['class_code'] ?? 'AMB',
                'display' => $this->getClassDisplay($data['class_code'] ?? 'AMB'),
            ],
            'subject'       => [
                'reference' => 'Patient/' . $data['patientId'],
                'display'   => $data['patientName'] ?? '',
            ],
            'participant'   => [[
                'type'      => [[
                    'coding' => [[
                        'system'  => 'http://terminology.hl7.org/CodeSystem/v3-ParticipationType',
                        'code'    => 'ATND',
                        'display' => 'attender',
                    ]],
                ]],
                'individual' => [
                    'reference' => 'Practitioner/' . $data['practitionerId'],
                    'display'  => $data['practitionerName'] ?? '',
                ],
            ]],
            'period'        => ['start' => $start],
            'serviceProvider' => [
                'reference' => 'Organization/' . $this->organizationId,
            ],
            // Lokasi wajib
            'location'      => [[
                'location' => ['reference' => 'Location/' . $data['locationId']],
                'status'   => 'active',
                'period'   => ['start' => $start],
            ]],
        ];

        return $payload;
    }

    /**
     * Get display text untuk encounter class
     */
    protected function getClassDisplay(string $code): string
    {
        $classes = [
            'IMP'  => 'inpatient encounter',
            'AMB'  => 'ambulatory',
            'EMER' => 'emergency',
            'VR'   => 'virtual',
        ];

        return $classes[$code] ?? 'ambulatory';
    }





















    ////////////////////////////////////blm di explore
    /**
     * Search encounter by patient
     */
    public function searchEncounterByPatient(string $patientId, string $status = ''): array
    {
        $endpoint = "Encounter?subject=Patient/{$patientId}";
        if ($status !== '') {
            $endpoint .= '&status=' . $status;
        }

        return $this->makeRequest('get', $endpoint);
    }

    /**
     * Update encounter status
     */
    public function updateEncounterStatus(string $encounterId, string $status): array
    {
        $payload = [
            'resourceType' => 'Encounter',
            'id'           => $encounterId,
            'status'       => $status,
        ];

        return $this->makeRequest('put', "Encounter/{$encounterId}", $payload);
    }

    /**
     * Siapkan Encounter untuk di-finish: status, period.end, statusHistory yang lengkap,
     * dan diagnosis. Dipakai bersama RJ/UGD/RI supaya aturannya tak beda-beda.
     *
     * Dua aturan SATUSEHAT yang gampang kena:
     *  - "every statusHistory period start and end must be filled (Rule 10122)" — entri
     *    yang ditulis createNewEncounter()/startRoomEncounter() hanya punya `start`,
     *    jadi `end` tiap entri diisi dari `start` entri BERIKUTNYA (entri terakhir
     *    memakai waktu selesai).
     *  - "Element not found: Encounter.diagnosis (RuleNumber: 10457)" — wajib merujuk
     *    Condition yang sudah dikirim; pemanggil harus menolak lebih dulu bila
     *    conditionIdList kosong, jangan mengirim tanpa diagnosis.
     *
     * @param  array  $encounter  hasil getEncounter()
     * @param  string $akhirIso   waktu pasien benar-benar selesai dilayani
     * @param  array  $conditionIdList  id Condition hasil kirim diagnosa
     * @param  string|null $keluhanUtamaId  id Condition chief-complaint (satuSehat.chiefComplaintId); kosong = dilewati
     */
    public function siapkanFinishEncounter(array $encounter, string $akhirIso, array $conditionIdList, ?string $keluhanUtamaId = null): array
    {
        $encounter['status'] = 'finished';

        // period.end TIDAK BOLEH mendahului period.start. SATUSEHAT menegakkannya sebagai
        // constraint FHIRPath, dan pelanggarannya dibalas menyesatkan — bukan pesan soal
        // waktu, melainkan "unparseable_resource" + fhirpath-constraint-violation-Encounter.period.
        //
        // Ini bukan kasus teoretis: period.start dibekukan di SATUSEHAT saat Encounter
        // DIBUAT, sedangkan akhirIso datang dari taskId7/taskId5 (jam obat diserahkan /
        // keluar poli). Bila Encounter baru dikirim BELAKANGAN — dan parseDate() jatuh ke
        // now() karena tanggal kunjungannya tak terbaca — start bisa lebih baru daripada
        // jam layanan yang sesungguhnya. Penjagaan yang sudah lama ada di statusHistory
        // di bawah ternyata tak pernah diterapkan ke period induknya.
        $encounter['period']['end'] = $this->waktuTerakhir(
            (string) ($encounter['period']['start'] ?? ''),
            $akhirIso
        );

        $riwayat = array_values(array_filter($encounter['statusHistory'] ?? [], 'is_array'));
        $riwayat[] = ['status' => 'finished', 'period' => ['start' => $akhirIso]];

        foreach ($riwayat as $indeks => $entri) {
            $mulai = $entri['period']['start'] ?? $akhirIso;
            $selesai = $entri['period']['end'] ?? null;
            if (empty($selesai)) {
                // Satu status berakhir saat status berikutnya dimulai.
                $selesai = $riwayat[$indeks + 1]['period']['start'] ?? $akhirIso;
            }
            // Jaga urutan: end tak boleh mendahului start (data waktu bisa tak rapi).
            $riwayat[$indeks]['period'] = ['start' => $mulai, 'end' => $this->waktuTerakhir($mulai, $selesai)];
        }
        $encounter['statusHistory'] = $riwayat;

        // Lokasi yang masih terbuka ditutup: end = start lokasi berikutnya, yang terakhir = waktu
        // selesai; status completed. Tanpa ini kamar/poli terakhir tercatat 'active' selamanya.
        $lokasiList = array_values(array_filter($encounter['location'] ?? [], 'is_array'));
        foreach ($lokasiList as $indeks => $lokasi) {
            if (empty($lokasi['period']['end'])) {
                $mulai = (string) ($lokasi['period']['start'] ?? '');
                $selesai = $lokasiList[$indeks + 1]['period']['start'] ?? $encounter['period']['end'];
                $lokasiList[$indeks]['period']['end'] = $this->waktuTerakhir($mulai, $selesai);
            }
            $lokasiList[$indeks]['status'] = 'completed';
        }
        if (!empty($lokasiList)) {
            $encounter['location'] = $lokasiList;
        }

        // classHistory[i].class & .period WAJIB (Pemetaan Nilai Encounter RJ, bertanda *) — riwayat
        // JENIS kunjungan (AMB/EMER/IMP), bukan kelas perawatan 1/2/3. Satu Encounter SATUSEHAT tak
        // pernah ganti jenis (IGD→RI = Encounter baru), jadi cukup satu entri sepanjang periode.
        $riwayatKelas = array_values(array_filter($encounter['classHistory'] ?? [], 'is_array'));
        if (empty($riwayatKelas) && !empty($encounter['class'])) {
            $riwayatKelas[] = ['class' => $encounter['class'], 'period' => $encounter['period']];
        }
        foreach ($riwayatKelas as $indeks => $entri) {
            if (empty($entri['period']['end'])) {
                $riwayatKelas[$indeks]['period']['end'] = $encounter['period']['end'];
            }
        }
        if (!empty($riwayatKelas)) {
            $encounter['classHistory'] = $riwayatKelas;
        }

        $encounter['diagnosis'] = [];
        foreach (array_values($conditionIdList) as $indeks => $conditionId) {
            $encounter['diagnosis'][] = [
                'condition' => ['reference' => "Condition/{$conditionId}"],
                'use' => [
                    'coding' => [[
                        'system' => 'http://terminology.hl7.org/CodeSystem/diagnosis-role',
                        'code' => 'DD',
                        'display' => 'Discharge diagnosis',
                    ]],
                ],
                'rank' => $indeks + 1,
            ];
        }

        // Keluhan utama ikut di diagnosis dengan use = CC (Playbook RJ bab 3 & 27) —
        // tanpa ini Condition chief-complaint terkirim tapi tak tertaut balik ke Encounter.
        if (!empty($keluhanUtamaId) && !in_array($keluhanUtamaId, $conditionIdList, true)) {
            $encounter['diagnosis'][] = [
                'condition' => ['reference' => "Condition/{$keluhanUtamaId}"],
                'use' => [
                    'coding' => [[
                        'system' => 'http://terminology.hl7.org/CodeSystem/diagnosis-role',
                        'code' => 'CC',
                        'display' => 'Chief complaint',
                    ]],
                ],
                'rank' => count($encounter['diagnosis']) + 1,
            ];
        }

        return $encounter;
    }

    /**
     * Yang paling belakangan dari dua waktu ISO8601; '' dianggap tidak ada.
     *
     * Dibandingkan sebagai WAKTU, bukan sebagai teks: perbandingan string hanya benar
     * bila kedua nilai memakai offset zona yang sama, padahal `period.start` berasal
     * dari SATUSEHAT sedangkan pembandingnya kita susun sendiri. Bila salah satu tak
     * bisa diurai, jatuh ke perbandingan teks — tetap benar untuk offset seragam, dan
     * tetap lebih baik daripada melempar di tengah penyusunan payload.
     */
    private function waktuTerakhir(string $pertama, string $kedua): string
    {
        if ($pertama === '') {
            return $kedua;
        }
        if ($kedua === '') {
            return $pertama;
        }

        try {
            return \Carbon\Carbon::parse($pertama)->greaterThan(\Carbon\Carbon::parse($kedua))
                ? $pertama
                : $kedua;
        } catch (\Throwable) {
            return max($pertama, $kedua);
        }
    }
}
