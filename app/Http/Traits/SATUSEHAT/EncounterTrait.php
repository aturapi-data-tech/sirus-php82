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
// │ Dipakai oleh: langkah Encounter RJ/UGD/RI & Kirim\Ri\EpisodeRi
// │ Terminologi : B01EncounterNovelty (status pengunjung), B02EncounterDischargeDisposition
// │ Catatan     : identifier WAJIB stabil (RJ-/UGD-/RI-{no}); statusHistory start+end (10122)
// └─────────────────────────────────────────────────────────────────────────

trait EncounterTrait
{
    use SatuSehatTrait;

    /**
     * Membuat encounter baru (Kunjungan Baru)
     *
     * @param array $isianEncounter  // pastikan 'locationId' disertakan
     * @return array
     */
    public function createNewEncounter(array $isianEncounter): array
    {
        // Cek wajib: lokasi harus ada
        if (empty($isianEncounter['locationId'])) {
            throw new \InvalidArgumentException('Parameter locationId wajib disertakan untuk membuat Encounter.');
        }

        // Build payload dasarnya
        $payloadEncounter = $this->buildBaseEncounterPayload($isianEncounter);

        // Set status awal dan tambahkan history
        $waktuMulaiEncounter = $payloadEncounter['period']['start'];
        $payloadEncounter['status'] = 'arrived';
        $payloadEncounter['statusHistory'][] = [
            'status' => 'arrived',
            'period' => ['start' => $waktuMulaiEncounter],
        ];

        // Opsional: kelas layanan di lokasi — ['system' => ..., 'code' => ..., 'display' => ...].
        if (!empty($isianEncounter['kelasLayanan'])) {
            $payloadEncounter = $this->pasangKelasLayanan($payloadEncounter, $isianEncounter['kelasLayanan']['system'],
                $isianEncounter['kelasLayanan']['code'], $isianEncounter['kelasLayanan']['display']);
        }

        // Opsional: status pengunjung baru/lama — ['EncounterToFacility' => 'new', ...]
        // (App\Support\Terminologi\B01EncounterNovelty).
        if (!empty($isianEncounter['statusPasienBaruLama'])) {
            $payloadEncounter = $this->pasangStatusPasienBaruLama($payloadEncounter, $isianEncounter['statusPasienBaruLama']);
        }

        // Opsional: Encounter ini terjadi karena permintaan resmi internal — id ServiceRequest
        // (mis. rujukan rawat inap dari IGD, lihat RujukanRawatInapTrait). DITAMBAHKAN ke
        // basedOn rujukan masuk dari buildBaseEncounterPayload(), bukan menimpanya: pasien
        // rujukan masuk yang lalu pindah UGD → RI membawa dua permintaan sekaligus.
        if (!empty($isianEncounter['basedOn'])) {
            $referensiBasedOnInternal = 'ServiceRequest/' . $isianEncounter['basedOn'];
            $referensiBasedOnTersimpan = array_column($payloadEncounter['basedOn'] ?? [], 'reference');
            if (!in_array($referensiBasedOnInternal, $referensiBasedOnTersimpan, true)) {
                $payloadEncounter['basedOn'][] = ['reference' => $referensiBasedOnInternal];
            }
        }

        // Jalankan request ke SatuSehat
        return $this->makeRequest('post', 'Encounter', $payloadEncounter);
    }

    /**
     * Pasang extension kelas layanan (ServiceClass) pada setiap Encounter.location yang belum
     * memilikinya. WAJIB di IGD (serviceClass.value & .upgradeClassIndicator bertanda *),
     * opsional di RJ/RI. Canonical dari SATUSEHAT FHIR R4 IG (Simplifier, Extensions/ServiceClass).
     *
     * @param  string $kelasSystem  …/locationServiceClass-Outpatient | …/locationServiceClass-Inpatient
     */
    public function pasangKelasLayanan(array $encounter, string $kelasSystem, string $kodeKelasLayanan, string $display,
        string $indikator = 'kelas-tetap', string $indikatorDisplay = 'Kelas Tetap Perawatan'): array
    {
        $urlServiceClass = 'https://fhir.kemkes.go.id/r4/StructureDefinition/ServiceClass';
        $extension = [
            'url' => $urlServiceClass,
            'extension' => [
                ['url' => 'value', 'valueCodeableConcept' => ['coding' => [[
                    'system' => $kelasSystem, 'code' => $kodeKelasLayanan, 'display' => $display,
                ]]]],
                ['url' => 'upgradeClassIndicator', 'valueCodeableConcept' => ['coding' => [[
                    'system' => 'http://terminology.kemkes.go.id/CodeSystem/locationUpgradeClass',
                    'code' => $indikator, 'display' => $indikatorDisplay,
                ]]]],
            ],
        ];

        foreach ($encounter['location'] ?? [] as $urutanLokasi => $lokasiEncounter) {
            $sudahAda = collect($lokasiEncounter['extension'] ?? [])->contains(fn($extensionTersimpan) => ($extensionTersimpan['url'] ?? '') === $urlServiceClass);
            if (!$sudahAda) {
                $encounter['location'][$urutanLokasi]['extension'][] = $extension;
            }
        }

        return $encounter;
    }

    /**
     * Pasang/ganti extension status pengunjung (EncounterToFacility / EncounterToSpecialty /
     * EncounterToEpisode, valueCode new|returning|unknown). Dipakai saat create dan saat
     * finish (Encounter lama yang terbentuk sebelum extension ini ada ikut dilengkapi).
     *
     * @param  array<string, string> $statusPasienBaruLama nama extension => valueCode
     */
    public function pasangStatusPasienBaruLama(array $encounter, array $statusPasienBaruLama): array
    {
        $urlDasar = \App\Support\Terminologi\B01EncounterNovelty::URL_DASAR;
        $urlBaruList = array_map(fn($namaExtension) => $urlDasar . $namaExtension, array_keys($statusPasienBaruLama));

        $extensionList = array_values(array_filter(
            $encounter['extension'] ?? [],
            fn($extensionTersimpan) => !in_array($extensionTersimpan['url'] ?? '', $urlBaruList, true)
        ));
        foreach ($statusPasienBaruLama as $namaExtension => $nilaiExtension) {
            $extensionList[] = ['url' => $urlDasar . $namaExtension, 'valueCode' => $nilaiExtension];
        }
        $encounter['extension'] = $extensionList;

        return $encounter;
    }

    /**
     * Pindahkan Encounter ke status berikutnya tanpa mengubah lokasi (mis. 'triaged' di IGD).
     * PUT berisi seluruh Encounter hasil GET — FHIR tak mengenal partial update.
     */
    public function tambahStatusEncounter(string $encounterId, string $statusEncounter, string $mulaiIso): array
    {
        $encounterTersimpan = $this->getEncounter($encounterId);
        $encounterTersimpan['status'] = $statusEncounter;
        $encounterTersimpan['statusHistory'][] = [
            'status' => $statusEncounter,
            'period' => ['start' => $mulaiIso],
        ];

        return $this->makeRequest('put', "Encounter/{$encounterId}", $encounterTersimpan);
    }

    /**
     * Update encounter status ke 'in-progress' (Pasien Masuk Ruang)
     */
    public function startRoomEncounter(string $encounterId, array $isianMasukRuang = []): array
    {
        // Dapatkan encounter existing
        $encounterTersimpan = $this->getEncounter($encounterId);

        // Mulai periode dari tanggal RJ (ISO8601)
        $waktuMasukRuang = isset($isianMasukRuang['startDate'])
            ? (\Carbon\Carbon::parse($isianMasukRuang['startDate']))->toIso8601String()
            : throw new \RuntimeException('Encounter.startDate: tanggal mulai tidak dikirim dari data — tidak diisi jam sekarang.');

        // Update status dan history
        $encounterTersimpan['status'] = 'in-progress';
        $encounterTersimpan['statusHistory'][] = [
            'status' => 'in-progress',
            'period' => ['start' => $waktuMasukRuang],
        ];

        // Lokasi baru hanya ditambahkan bila BERBEDA dari lokasi terakhir — dulu lokasi yang sama
        // (poli/IGD saat arrived) tercatat dua kali begitu Encounter masuk in-progress.
        $lokasiList = $encounterTersimpan['location'] ?? [];
        $lokasiTerakhir = end($lokasiList) ?: [];
        $referensiBaru = 'Location/' . ($isianMasukRuang['locationId'] ?? '');
        if (!empty($isianMasukRuang['locationId']) && ($lokasiTerakhir['location']['reference'] ?? '') !== $referensiBaru) {
            $encounterTersimpan['location'][] = [
                'location' => ['reference' => 'Location/' . $isianMasukRuang['locationId']],
                'status'   => 'active',
                'period'   => ['start' => $waktuMasukRuang],
            ];
        }

        return $this->makeRequest('put', "Encounter/{$encounterId}", $encounterTersimpan);
    }

    /**
     * Batalkan Encounter yang sudah terkirim (Task 99): GET → tutup riwayat status → status cancelled → PUT utuh
     * (diuji staging 2026-12-19). Jam batal dijepit agar tak mendahului riwayat status sebelumnya. Sudah cancelled = diam.
     */
    public function batalkanEncounterTerkirim(string $encounterId, \Carbon\Carbon $jamBatal): void
    {
        $encounterTersimpan = $this->makeRequest('get', "/Encounter/{$encounterId}");
        if (($encounterTersimpan['resourceType'] ?? '') !== 'Encounter') {
            throw new \RuntimeException("Encounter/{$encounterId} tidak terbaca dari SATUSEHAT — pembatalan ditunda.");
        }
        if (($encounterTersimpan['status'] ?? '') === 'cancelled') {
            return;
        }
        foreach ((array) ($encounterTersimpan['statusHistory'] ?? []) as $riwayatStatusEncounter) {
            $mulaiStatusEncounter = (string) ($riwayatStatusEncounter['period']['start'] ?? '');
            if ($mulaiStatusEncounter !== '' && \Carbon\Carbon::parse($mulaiStatusEncounter)->greaterThan($jamBatal)) {
                $jamBatal = \Carbon\Carbon::parse($mulaiStatusEncounter);
            }
        }
        $waktuBatal = $jamBatal->toIso8601String();
        unset($encounterTersimpan['meta']);
        foreach ($encounterTersimpan['statusHistory'] ?? [] as $urutanRiwayatStatus => $riwayatStatusEncounter) {
            $encounterTersimpan['statusHistory'][$urutanRiwayatStatus]['period']['end'] ??= $waktuBatal;
        }
        $encounterTersimpan['statusHistory'][] = ['status' => 'cancelled', 'period' => ['start' => $waktuBatal, 'end' => $waktuBatal]];
        $encounterTersimpan['status'] = 'cancelled';
        $encounterTersimpan['period']['end'] = $waktuBatal;
        $this->makeRequest('put', "/Encounter/{$encounterId}", $encounterTersimpan);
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
     * @param array $isianEncounter
     * @return array
     */
    protected function buildBaseEncounterPayload(array $isianEncounter): array
    {
        // Mulai periode dari tanggal RJ (ISO8601)
        $waktuMulaiEncounter = isset($isianEncounter['startDate'])
            ? (\Carbon\Carbon::parse($isianEncounter['startDate']))->toIso8601String()
            : throw new \RuntimeException('Encounter.startDate: tanggal mulai tidak dikirim dari data — tidak diisi jam sekarang.');

        // Identifier dengan sistem resmi SatuSehat
        $identifierSystem = 'http://sys-ids.kemkes.go.id/encounter/' . $this->organizationId;
        // Nilai identifier WAJIB stabil per kunjungan (RJ-{rj_no}, UGD-{rj_no}, RI-{rihdr_no}):
        // dulu cadangan uniqid() membuat kirim ulang tercatat sebagai kunjungan baru (dobel).
        $identifierValue  = filled($isianEncounter['encounterId'] ?? null)
            ? (string) $isianEncounter['encounterId']
            : throw new \InvalidArgumentException('Parameter encounterId (identifier lokal kunjungan) wajib disertakan.');

        // Bangun payload
        $payloadEncounter = [
            'resourceType'  => 'Encounter',
            'identifier'    => [[
                'system' => $identifierSystem,
                'value'  => $identifierValue,
            ]],
            'status'        => 'planned',
            'statusHistory' => [[
                'status' => 'planned',
                'period' => ['start' => $waktuMulaiEncounter],
            ]],
            'class'         => [
                'system'  => 'http://terminology.hl7.org/CodeSystem/v3-ActCode',
                'code'    => $isianEncounter['class_code'] ?? 'AMB',
                'display' => $this->getClassDisplay($isianEncounter['class_code'] ?? 'AMB'),
            ],
            'subject'       => [
                'reference' => 'Patient/' . $isianEncounter['patientId'],
                'display'   => $isianEncounter['patientName'] ?? '',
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
                    'reference' => 'Practitioner/' . $isianEncounter['practitionerId'],
                    'display'  => $isianEncounter['practitionerName'] ?? '',
                ],
            ]],
            'period'        => ['start' => $waktuMulaiEncounter],
            'serviceProvider' => [
                'reference' => 'Organization/' . $this->organizationId,
            ],
            // Lokasi wajib
            'location'      => [[
                'location' => ['reference' => 'Location/' . $isianEncounter['locationId']],
                'status'   => 'active',
                'period'   => ['start' => $waktuMulaiEncounter],
            ]],
        ];

        // Sambungan ke rujukan masuk. Aturan SATUSEHAT 19/08/26: faskes TUJUAN yang
        // membuat kunjungan untuk pasien rujukan WAJIB menyertakan ServiceRequest
        // rujukannya di Encounter.basedOn — tanpa itu kunjungan yang kita buat tidak
        // pernah tersambung ke rujukan yang kita terima, dan perujuk tak bisa melihat
        // pasiennya sudah dilayani.
        //
        // Ditulis HANYA bila id-nya ada, jadi kunjungan biasa (mayoritas) sama sekali
        // tidak berubah bentuk payload-nya.
        if (!empty($isianEncounter['serviceRequestId'])) {
            $payloadEncounter['basedOn'] = [[
                'reference' => 'ServiceRequest/' . $isianEncounter['serviceRequestId'],
            ]];
        }

        return $payloadEncounter;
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
    public function searchEncounterByPatient(string $patientId, string $statusEncounter = ''): array
    {
        $endpoint = "Encounter?subject=Patient/{$patientId}";
        if ($statusEncounter !== '') {
            $endpoint .= '&status=' . $statusEncounter;
        }

        return $this->makeRequest('get', $endpoint);
    }

    /**
     * Update encounter status
     */
    public function updateEncounterStatus(string $encounterId, string $statusEncounter): array
    {
        $payloadStatusEncounter = [
            'resourceType' => 'Encounter',
            'id'           => $encounterId,
            'status'       => $statusEncounter,
        ];

        return $this->makeRequest('put', "Encounter/{$encounterId}", $payloadStatusEncounter);
    }

    /**
     * Koreksi Encounter yang SUDAH finished (sidik Encounter selesai, 2026-12-23): jam selesai baru dipasang di
     * period.end, entri statusHistory 'finished' (start = end = jam selesai) beserta akhir status sebelumnya, serta
     * lokasi/classHistory yang berakhir di jam selesai lama. Tidak menambah entri statusHistory baru (beda dengan
     * siapkanFinishEncounter yang dipakai saat finish pertama). diagnosis tidak disentuh — milik langkah Diagnosa.
     */
    public function koreksiSelesaiEncounter(array $encounter, string $akhirIso): array
    {
        $akhirEncounterLama = (string) ($encounter['period']['end'] ?? '');
        $encounter['period']['end'] = $this->waktuTerakhir((string) ($encounter['period']['start'] ?? ''), $akhirIso);
        $akhirEncounterBaru = $encounter['period']['end'];

        $riwayatStatusList = array_values(array_filter($encounter['statusHistory'] ?? [], 'is_array'));
        foreach (array_reverse(array_keys($riwayatStatusList)) as $urutanRiwayat) {
            if (($riwayatStatusList[$urutanRiwayat]['status'] ?? '') !== 'finished') {
                continue;
            }
            $riwayatStatusList[$urutanRiwayat]['period'] = ['start' => $akhirIso, 'end' => $akhirIso];
            if (isset($riwayatStatusList[$urutanRiwayat - 1])) {
                $mulaiStatusSebelum = (string) ($riwayatStatusList[$urutanRiwayat - 1]['period']['start'] ?? $akhirIso);
                $riwayatStatusList[$urutanRiwayat - 1]['period']['end'] = $this->waktuTerakhir($mulaiStatusSebelum, $akhirIso);
            }
            break;
        }
        if (!empty($riwayatStatusList)) {
            $encounter['statusHistory'] = $riwayatStatusList;
        }

        foreach (['location', 'classHistory'] as $kunciBerperiode) {
            $entriBerperiodeList = array_values(array_filter($encounter[$kunciBerperiode] ?? [], 'is_array'));
            foreach ($entriBerperiodeList as $urutanEntri => $entriBerperiode) {
                if ($akhirEncounterLama !== '' && (string) ($entriBerperiode['period']['end'] ?? '') === $akhirEncounterLama) {
                    $entriBerperiodeList[$urutanEntri]['period']['end'] = $this->waktuTerakhir((string) ($entriBerperiode['period']['start'] ?? ''), $akhirEncounterBaru);
                }
            }
            if (!empty($entriBerperiodeList)) {
                $encounter[$kunciBerperiode] = $entriBerperiodeList;
            }
        }
        unset($encounter['meta']);

        return $encounter;
    }

    /**
     * Koreksi Encounter AWAL yang sudah terkirim (sidik Encounter awal, 2026-12-23): dokter, lokasi, jam datang,
     * jam triase, jam masuk ruang. Isian lama = yang tercatat waktu terkirim (satusehat.encounterIsianAwal), isian
     * baru = EMR sekarang. Diganti PER PERAN supaya jam yang kebetulan sama tak ikut tergeser:
     *   - dokter: participant yang menunjuk dokter lama → dokter baru;
     *   - lokasi: location yang menunjuk lokasi lama → lokasi baru (periode tetap);
     *   - jam datang: period.start, status planned/arrived (mulai), planned (akhir), lokasi pertama (mulai);
     *   - jam triase: status triaged (mulai), arrived (akhir);
     *   - jam masuk ruang: status in-progress (mulai), arrived/triaged (akhir), lokasi berikutnya (mulai).
     * Tidak menambah/menghapus entri. Diterima staging 23/12/2026 (ganti dokter, ganti poli, geser period.start).
     *
     * @param array{ihsDokter: string, namaDokter: string, ihsLokasi: string, namaLokasi: string, waktuDatang: string, waktuTriase: string, waktuMasukRuang: string} $isianAwalTerkirim
     * @param array{ihsDokter: string, namaDokter: string, ihsLokasi: string, namaLokasi: string, waktuDatang: string, waktuTriase: string, waktuMasukRuang: string} $isianAwalEmr
     */
    public function koreksiAwalEncounter(array $encounter, array $isianAwalTerkirim, array $isianAwalEmr): array
    {
        $samaWaktu = function (string $waktuSatu, string $waktuDua): bool {
            if ($waktuSatu === '' || $waktuDua === '') {
                return false;
            }
            try {
                return \Carbon\Carbon::parse($waktuSatu)->equalTo(\Carbon\Carbon::parse($waktuDua));
            } catch (\Throwable) {
                return false;
            }
        };
        $waktuBerubah = fn(string $kunciWaktu) => ($isianAwalTerkirim[$kunciWaktu] ?? '') !== '' && ($isianAwalEmr[$kunciWaktu] ?? '') !== ''
            && !$samaWaktu($isianAwalTerkirim[$kunciWaktu], $isianAwalEmr[$kunciWaktu]);

        $ihsDokterLama = (string) ($isianAwalTerkirim['ihsDokter'] ?? '');
        $ihsDokterBaru = (string) ($isianAwalEmr['ihsDokter'] ?? '');
        if ($ihsDokterLama !== '' && $ihsDokterBaru !== '' && $ihsDokterLama !== $ihsDokterBaru) {
            foreach ($encounter['participant'] ?? [] as $urutanPeserta => $pesertaEncounter) {
                if (($pesertaEncounter['individual']['reference'] ?? '') === "Practitioner/{$ihsDokterLama}") {
                    $encounter['participant'][$urutanPeserta]['individual'] = ['reference' => "Practitioner/{$ihsDokterBaru}", 'display' => (string) ($isianAwalEmr['namaDokter'] ?? '')];
                }
            }
        }

        $ihsLokasiLama = (string) ($isianAwalTerkirim['ihsLokasi'] ?? '');
        $ihsLokasiBaru = (string) ($isianAwalEmr['ihsLokasi'] ?? '');
        if ($ihsLokasiLama !== '' && $ihsLokasiBaru !== '' && $ihsLokasiLama !== $ihsLokasiBaru) {
            foreach ($encounter['location'] ?? [] as $urutanLokasi => $lokasiEncounter) {
                if (($lokasiEncounter['location']['reference'] ?? '') === "Location/{$ihsLokasiLama}") {
                    $encounter['location'][$urutanLokasi]['location'] = ['reference' => "Location/{$ihsLokasiBaru}", 'display' => (string) ($isianAwalEmr['namaLokasi'] ?? '')];
                }
            }
        }

        // [kunci isian, status yang MULAI di jam itu, status yang BERAKHIR di jam itu]
        foreach ([['waktuDatang', ['planned', 'arrived'], ['planned']], ['waktuTriase', ['triaged'], ['arrived']], ['waktuMasukRuang', ['in-progress'], ['arrived', 'triaged']]] as [$kunciWaktu, $statusMulaiList, $statusAkhirList]) {
            if (!$waktuBerubah($kunciWaktu)) {
                continue;
            }
            $waktuLama = (string) $isianAwalTerkirim[$kunciWaktu];
            $waktuBaru = (string) $isianAwalEmr[$kunciWaktu];
            foreach ($encounter['statusHistory'] ?? [] as $urutanRiwayat => $riwayatStatus) {
                $statusRiwayat = (string) ($riwayatStatus['status'] ?? '');
                if (in_array($statusRiwayat, $statusMulaiList, true) && $samaWaktu((string) ($riwayatStatus['period']['start'] ?? ''), $waktuLama)) {
                    $encounter['statusHistory'][$urutanRiwayat]['period']['start'] = $waktuBaru;
                }
                if (in_array($statusRiwayat, $statusAkhirList, true) && $samaWaktu((string) ($riwayatStatus['period']['end'] ?? ''), $waktuLama)) {
                    $encounter['statusHistory'][$urutanRiwayat]['period']['end'] = $waktuBaru;
                }
            }
            foreach ($encounter['location'] ?? [] as $urutanLokasi => $lokasiEncounter) {
                $lokasiPertama = $urutanLokasi === array_key_first($encounter['location']);
                if (($kunciWaktu === 'waktuDatang') === $lokasiPertama && $kunciWaktu !== 'waktuTriase'
                    && $samaWaktu((string) ($lokasiEncounter['period']['start'] ?? ''), $waktuLama)) {
                    $encounter['location'][$urutanLokasi]['period']['start'] = $waktuBaru;
                }
            }
            if ($kunciWaktu === 'waktuDatang' && $samaWaktu((string) ($encounter['period']['start'] ?? ''), $waktuLama)) {
                $encounter['period']['start'] = $waktuBaru;
            }
        }
        unset($encounter['meta']);

        return $encounter;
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

        $riwayatStatusList = array_values(array_filter($encounter['statusHistory'] ?? [], 'is_array'));
        $riwayatStatusList[] = ['status' => 'finished', 'period' => ['start' => $akhirIso]];

        foreach ($riwayatStatusList as $urutanRiwayat => $riwayatStatus) {
            $mulaiStatus = $riwayatStatus['period']['start'] ?? $akhirIso;
            $selesaiStatus = $riwayatStatus['period']['end'] ?? null;
            if (empty($selesaiStatus)) {
                // Satu status berakhir saat status berikutnya dimulai.
                $selesaiStatus = $riwayatStatusList[$urutanRiwayat + 1]['period']['start'] ?? $akhirIso;
            }
            // Jaga urutan: end tak boleh mendahului start (data waktu bisa tak rapi).
            $riwayatStatusList[$urutanRiwayat]['period'] = ['start' => $mulaiStatus, 'end' => $this->waktuTerakhir($mulaiStatus, $selesaiStatus)];
        }
        $encounter['statusHistory'] = $riwayatStatusList;

        // Lokasi yang masih terbuka ditutup: end = start lokasi berikutnya, yang terakhir = waktu
        // selesai; status completed. Tanpa ini kamar/poli terakhir tercatat 'active' selamanya.
        $lokasiList = array_values(array_filter($encounter['location'] ?? [], 'is_array'));
        foreach ($lokasiList as $urutanLokasi => $lokasiEncounter) {
            if (empty($lokasiEncounter['period']['end'])) {
                $mulaiLokasi = (string) ($lokasiEncounter['period']['start'] ?? '');
                $selesaiLokasi = $lokasiList[$urutanLokasi + 1]['period']['start'] ?? $encounter['period']['end'];
                $lokasiList[$urutanLokasi]['period']['end'] = $this->waktuTerakhir($mulaiLokasi, $selesaiLokasi);
            }
            $lokasiList[$urutanLokasi]['status'] = 'completed';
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
        foreach ($riwayatKelas as $urutanRiwayatKelas => $riwayatKelasEntri) {
            if (empty($riwayatKelasEntri['period']['end'])) {
                $riwayatKelas[$urutanRiwayatKelas]['period']['end'] = $encounter['period']['end'];
            }
        }
        if (!empty($riwayatKelas)) {
            $encounter['classHistory'] = $riwayatKelas;
        }

        $encounter['diagnosis'] = [];
        foreach (array_values($conditionIdList) as $urutanDiagnosa => $conditionId) {
            $encounter['diagnosis'][] = [
                'condition' => ['reference' => "Condition/{$conditionId}"],
                'use' => [
                    'coding' => [[
                        'system' => 'http://terminology.hl7.org/CodeSystem/diagnosis-role',
                        'code' => 'DD',
                        'display' => 'Discharge diagnosis',
                    ]],
                ],
                'rank' => $urutanDiagnosa + 1,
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
    private function waktuTerakhir(string $waktuSatu, string $waktuDua): string
    {
        if ($waktuSatu === '') {
            return $waktuDua;
        }
        if ($waktuDua === '') {
            return $waktuSatu;
        }

        try {
            return \Carbon\Carbon::parse($waktuSatu)->greaterThan(\Carbon\Carbon::parse($waktuDua))
                ? $waktuSatu
                : $waktuDua;
        } catch (\Throwable) {
            return max($waktuSatu, $waktuDua);
        }
    }
}
