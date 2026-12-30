<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 4. Penunjang → ServiceRequest → Observation → DiagnosticReport (radiologi)
// │ Jalur       : RI
// │ Arah data   : rstxn_riradiologs (rihdr_no; rirad_no, waktu_entry / rirad_date, tgl_bacaan, hasil_bacaan, radnum_no,
// │               dr_radiologi_id) + rsmst_radiologis (rad_desc, loinc_code) — DB, bukan JSON EMR.
// │               entryDate = cadangan waktu order yang jam entrinya kosong.
// │ Menunjuk ke : Patient · Encounter · Practitioner DPJP (requester SR)
// │               · dokter PJ Poli Radiologi (performer SR; kosong → ServiceRequestTrait memakai DPJP)
// │               · pelaksana bacaan = dr_radiologi_id (kode; dr_radiologi = nama) → DPJP (performer Obs/DR)
// │ Urutan kirim: sesudah lab
// │ Simpan key  : satusehat.radServiceRequestIds · radObservationIds · radDiagnosticReportIds · radImagingStudyIds
// │               · radKirim (indeks per order `ri-rad-{riHdrNo}-{riradNo}` → sr/obs/dr/is + baru: sidik/dikoreksi/
// │               batalSelesai/dibatalkan, lihat PenunjangKirimTrait) — key lama kartu RI, tetap
// │ Dipakai oleh: kartu umum (jalur RI)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-radiologi (2026-12-20), disamakan dengan RadiologiUgd
// │               (keputusan user 2026-12-20): hanya laporan ber-TTD-E (dr_radiologi_id) yang dikirim (kartu lama: semua
// │               order); performer Obs/DR = dokter radiolog (kartu lama: DPJP). radKirim.{order}.sidik (bacaan, LOINC,
// │               radiolog) → Buka Kunci lalu TTD-E ulang dengan isi berubah = PUT Observation & DR 'corrected'.
// │               Sidik versi awal model langkah (bacaan + LOINC, tanpa radiolog) yang isinya masih sama dinaikkan diam-
// │               diam ke rumus baru — tidak memicu PUT massal. Order lama tanpa sidik = patokan, tanpa PUT. Order
// │               terkirim yang dibuka kuncinya (TTD-E dicabut) dilewati sampai TTD-E ulang. Order terhapus (Batalkan
// │               Order) sesudah terkirim → DR/Obs 'entered-in-error', SR 'revoked'; ImagingStudy dibiarkan
// │               (RuleNumber 10151). Bacaan kosong → "Lihat hasil pada lampiran radiologi". Master tanpa LOINC → 18748-4.
// │ Dua tahap   : (2026-12-21) order dibuat → SR + ACSN saja; TTD-E → Observation, DiagnosticReport.
// │ ImagingStudy: dibuat DICOM Router dari gambar asli (menu PACS), bukan di sini — kalau keduanya mengirim, satu
// │               studi tercatat dua kali dan tidak bisa dibatalkan. radImagingStudyIds lama dibiarkan.
// │ Manual saja : (keputusan user 2026-12-30, pola diagnosa) mencabut (order terhapus) dan mengoreksi yang sudah terkirim HANYA lewat
// │               kirim manual (KonteksKirim::kirimManual: Kirim, Kirim Semua, Monitoring). Antrean hanya mengirim yang baru
// │               & melengkapi yang terputus; sisanya dicatat "menunggu Kirim manual", kartu tetap kuning.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\DiagnosticReportTrait;
use App\Http\Traits\SATUSEHAT\ObservationTrait;
use App\Http\Traits\SATUSEHAT\PenunjangKirimTrait;
use App\Http\Traits\SATUSEHAT\ServiceRequestTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\NomorRadiologi;
use App\Support\PenanggungJawabPenunjang;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Order radiologi RI (rstxn_riradiologs). Kiriman ulang MENYUSUL yang bolong lewat indeks `radKirim`:
 *  - order yang bagian wajibnya (sr, dr) sudah ada dan bacaannya tak berubah dilewati;
 *  - record lama (array datar terisi, indeks belum ada) dipulihkan sekali lewat identifier; yang tak ketemu TIDAK
 *    dikirim ulang (POST ulang pasti ditolak duplikat 20002);
 *  - Observation dibuat hanya bersama DiagnosticReport baru (tak ber-identifier → tak bisa dipulihkan).
 * Galat di tengah jalan: id yang sudah terbentuk disimpan dulu, baru galatnya dilempar ke MesinKirim.
 */
class RadiologiRi extends LangkahKirim
{
    use ServiceRequestTrait, DiagnosticReportTrait, ObservationTrait, PenunjangKirimTrait;

    private const KEY_ID_LIST = ['radServiceRequestIds', 'radObservationIds', 'radDiagnosticReportIds'];

    public function __construct(protected SumberDataRi $sumberDataRi) {}

    public function nama(): string
    {
        return 'radiologi';
    }

    public function judul(): string
    {
        return 'Penunjang Radiologi';
    }

    public function keterangan(): string
    {
        return 'Permintaan dan hasil bacaan. Gambar dikirim lewat menu PACS.';
    }

    /** Ber-sidik per order (koreksi bacaan/dokter = PUT); kartu kuning menghitung order yang akan dikirim/dikoreksi. */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return [...self::KEY_ID_LIST, 'radImagingStudyIds', 'radKirim'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $dataKunjunganRi = $konteks->dataKunjungan;
        $noKunjungan = $konteks->noKunjungan;
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDpjp = $this->sumberDataRi->ihsDokter($dataKunjunganRi) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong.');
        $namaDpjp = (string) ($dataKunjunganRi['drDesc'] ?? '');
        $organizationId = config('satusehat.organization_id');

        // performer ServiceRequest = dokter penanggung jawab unit penunjang. Array kosong bila dr_uuid-nya belum diisi;
        // ServiceRequestTrait lalu memakai dokter pengirim sebagai pengganti.
        $penanggungJawab = PenanggungJawabPenunjang::practitionerRef(PenanggungJawabPenunjang::POLI_RADIOLOGI);
        // Cadangan waktu order yang jam entrinya kosong (dibaca di depan seperti kartu lama).
        $waktuMasukRi = $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)')->toIso8601String();

        // Order dikirim begitu dibuat (ServiceRequest + ACSN), supaya DICOM Router menemukannya saat gambar dikirim.
        // Observation & DiagnosticReport menyusul sesudah TTD-E (dr_radiologi_id); draft bacaan belum boleh sampai SATUSEHAT.
        $orderSemuaList = $this->orderRadiologi($noKunjungan);

        $idResourceRadiologiPerKey = [];
        foreach (self::KEY_ID_LIST as $keyIdList) {
            $idResourceRadiologiPerKey[$keyIdList] = $konteks->satuSehat($keyIdList, []);
        }

        $sistemServiceRequest = "http://sys-ids.kemkes.go.id/servicerequest/{$organizationId}";
        $sistemDiagnosticReport = "http://sys-ids.kemkes.go.id/diagnostic/{$organizationId}/rad";
        // Sebelum RuleNumber 10432 identifier DiagnosticReport TANPA akhiran. Record yang sudah terkirim memakai system
        // lama itu, jadi pemulihan mencoba keduanya — kalau tidak, DR lama tak ketemu lalu dibuatkan DR KEDUA.
        $sistemDiagnosticReportLama = "http://sys-ids.kemkes.go.id/diagnostic/{$organizationId}";
        $nodeSatuSehat = $this->nodeSatuSehat($konteks);
        $indeksKirimRadiologi = $this->indeksKirim($nodeSatuSehat, 'radKirim');
        $pulihkan = $this->perluPulihIndeks($nodeSatuSehat, 'radKirim', ['radServiceRequestIds', 'radDiagnosticReportIds']);

        // Order yang barisnya sudah DIHAPUS (Batalkan Order) padahal pernah terkirim → dicabut dari SATUSEHAT.
        $orderBatalList = $this->orderBatalTerkirim($noKunjungan, $indeksKirimRadiologi, $orderSemuaList);
        // Antrean tidak pernah mencabut: order batal hanya dihitung, menunggu Kirim manual.
        $hanyaOtomatis = !$konteks->kirimManual && !$this->modePeriksaPerubahan;
        $jumlahMenungguBatal = $hanyaOtomatis ? count($orderBatalList) : 0;
        if ($hanyaOtomatis) {
            $orderBatalList = [];
        }
        if ($jumlahMenungguBatal > 0 && $orderSemuaList->isEmpty()) {
            return HasilKirim::sudahTerkirim('Tidak ada order radiologi baru.' . $this->catatanMenungguKirimManual($jumlahMenungguBatal, 0, 'order radiologi'));
        }
        if ($orderSemuaList->isEmpty() && $orderBatalList === []) {
            if (collect($indeksKirimRadiologi)->contains(fn($entriKirimOrderRadiologi) => !empty(((array) $entriKirimOrderRadiologi)['dibatalkan']))) {
                return HasilKirim::sudahTerkirim('Order radiologi kunjungan ini sudah dibatalkan di SATUSEHAT.');
            }

            // Bisa terjadi bila order dibatalkan sebelum antreannya sempat jalan — bukan kekurangan data.
            return HasilKirim::dilewati('Tidak ada order radiologi untuk dikirim.');
        }

        $orderBaru = 0;                 // order yang benar-benar dikirim putaran ini
        $menungguBacaan = 0;      // order yang sudah di SATUSEHAT tapi bacaannya belum TTD-E
        $jumlahMenungguKoreksi = 0; // order terkirim yang bacaannya berubah, ditemukan antrean → menunggu Kirim manual
        $jumlahDisusul = 0;             // order lama yang bagian bolongnya baru dilengkapi sekarang
        $jumlahTuntas = 0;              // order yang memang sudah lengkap — dilewati tanpa memanggil API
        $gagalServiceRequest = 0;       // ServiceRequest tak terbentuk → order ini tak bisa dilanjut
        $takTerpetakan = 0;             // record lama yang id-nya tak ketemu saat dipulihkan
        $dikoreksi = 0;                 // order terkirim yang bacaannya / dokternya berubah (Buka Kunci → TTD-E ulang) → PUT
        $dibatalkan = 0;                // order terhapus yang laporannya dicabut dari SATUSEHAT putaran ini
        // Mode periksa perubahan (kartu kuning): order yang AKAN dikirim/dikoreksi/dibatalkan hanya dihitung, tanpa HTTP.
        $jumlahOrderBaruPeriksa = 0;
        $jumlahOrderBerubahPeriksa = 0;
        if ($this->modePeriksaPerubahan && $pulihkan) {
            throw new \RuntimeException('Indeks kirim radiologi lama perlu dipulihkan lewat SATUSEHAT — tidak bisa diperiksa tanpa HTTP.');
        }
        if ($this->modePeriksaPerubahan) {
            $jumlahOrderBerubahPeriksa += count($orderBatalList);
            $orderBatalList = [];
        }

        try {
            // 0) Pembatalan: DR & Observation → entered-in-error, SR → revoked. ImagingStudy TIDAK bisa dibatalkan
            //    (validator hanya kenal registered/available) — dibiarkan, tetap menunjuk SR yang sudah revoked.
            foreach ($orderBatalList as $kunciOrder) {
                $entriKirimOrderRadiologi = (array) $indeksKirimRadiologi[$kunciOrder];
                $resourceRadiologiBatalList = [];
                if (filled($entriKirimOrderRadiologi['dr'] ?? null)) {
                    $resourceRadiologiBatalList[] = ['DiagnosticReport', (string) $entriKirimOrderRadiologi['dr'], 'entered-in-error'];
                }
                if (filled($entriKirimOrderRadiologi['obs'] ?? null)) {
                    $resourceRadiologiBatalList[] = ['Observation', (string) $entriKirimOrderRadiologi['obs'], 'entered-in-error'];
                }
                if (filled($entriKirimOrderRadiologi['sr'] ?? null)) {
                    $resourceRadiologiBatalList[] = ['ServiceRequest', (string) $entriKirimOrderRadiologi['sr'], 'revoked'];
                }
                foreach ($resourceRadiologiBatalList as [$resource, $idSatuSehat, $statusBaru]) {
                    if (in_array("{$resource}/{$idSatuSehat}", (array) ($indeksKirimRadiologi[$kunciOrder]['batalSelesai'] ?? []), true)) {
                        continue;
                    }
                    $this->ubahStatusResource($resource, $idSatuSehat, $statusBaru);
                    $indeksKirimRadiologi[$kunciOrder]['batalSelesai'][] = "{$resource}/{$idSatuSehat}";
                }
                // Waktu pencabutan = jam proses (satu-satunya pengecualian aturan "tanggal dari data").
                $indeksKirimRadiologi[$kunciOrder]['dibatalkan'] = now()->format('d/m/Y H:i:s');
                $idDicabutList = array_map(fn($resourceRadiologiBatal) => $resourceRadiologiBatal[1], $resourceRadiologiBatalList);
                foreach (self::KEY_ID_LIST as $keyIdList) {
                    $idResourceRadiologiPerKey[$keyIdList] = array_values(array_diff((array) ($idResourceRadiologiPerKey[$keyIdList] ?? []), $idDicabutList));
                }
                $dibatalkan++;
            }

            foreach ($orderSemuaList as $orderRadiologi) {
                $nomorDetail = trim((string) ($orderRadiologi->rirad_no ?? ''));
                $deskripsi = trim((string) ($orderRadiologi->rad_desc ?? 'Pemeriksaan Radiologi'));
                $kunciOrder = "ri-rad-{$noKunjungan}-{$nomorDetail}";
                $ihsPelaksana = $this->ihsPelaksana($orderRadiologi) ?: $ihsDpjp;
                // Waktu per order: jam order dientri (cadangan rirad_date), bacaan = tgl_bacaan; kosong → tanggal masuk.
                $jamOrder = (string) ($orderRadiologi->waktu_entry ?? $orderRadiologi->rirad_date ?? '');
                $waktuOrder = $jamOrder !== ''
                    ? $this->sumberDataRi->tanggal($jamOrder, "Jam entri order radiologi {$nomorDetail}")->toIso8601String()
                    : $waktuMasukRi;
                $waktuBacaan = filled($orderRadiologi->tgl_bacaan ?? null)
                    ? $this->sumberDataRi->tanggal((string) $orderRadiologi->tgl_bacaan, "Tanggal bacaan radiologi {$nomorDetail}")->toIso8601String()
                    : $waktuOrder;

                // LOINC spesifik bila master terisi, else generik 18748-4.
                $kodeLoinc = trim((string) ($orderRadiologi->loinc_code ?? ''));
                $namaLoinc = trim((string) ($orderRadiologi->loinc_display ?? ''));
                if ($kodeLoinc === '') {
                    $kodeLoinc = '18748-4';
                    $namaLoinc = $deskripsi;
                }
                $namaPemeriksaan = $namaLoinc ?: $deskripsi;

                $nomorRadiologi = $orderRadiologi->radnum_no ?? '';
                $sudahTtd = trim((string) ($orderRadiologi->dr_radiologi_id ?? '')) !== '';

                // Record lama belum punya indeks — pulihkan id yang SUDAH ada di SATUSEHAT lewat identifier.
                if ($pulihkan) {
                    $this->catatKirim($indeksKirimRadiologi, $kunciOrder, 'sr', $this->cariIdLewatIdentifier('ServiceRequest', $sistemServiceRequest, $kunciOrder));
                    $this->catatKirim($indeksKirimRadiologi, $kunciOrder, 'dr',
                        $this->cariIdLewatIdentifier('DiagnosticReport', $sistemDiagnosticReport, $kunciOrder)
                        ?? $this->cariIdLewatIdentifier('DiagnosticReport', $sistemDiagnosticReportLama, $kunciOrder));
                }

                // Belum TTD-E (atau dibuka kuncinya) & ordernya sudah ada → tak ada yang dikirim. Sidik JANGAN disentuh:
                // bacaan yang berubah harus tetap terbaca sebagai koreksi sesudah TTD-E ulang.
                if (!$sudahTtd && filled($this->idKirim($indeksKirimRadiologi, $kunciOrder, 'sr'))) {
                    $menungguBacaan++;
                    continue;
                }

                // KOREKSI: sidik isi bacaan saat terakhir dikirim. Order lengkap yang sidiknya sama → dilewati; order
                // lama tanpa sidik → sidiknya dicatat sebagai patokan, TANPA PUT.
                $sidikSekarang = $this->sidik($this->isiSidikOrder($orderRadiologi));
                $sidikOrderRadiologiTerkirim = $this->sidikTersimpan($indeksKirimRadiologi[$kunciOrder]['sidik'] ?? null, $orderRadiologi);
                if ($this->orderTuntas($indeksKirimRadiologi, $kunciOrder, ['sr', 'dr']) && ($sidikOrderRadiologiTerkirim === null || $sidikOrderRadiologiTerkirim === $sidikSekarang)) {
                    $indeksKirimRadiologi[$kunciOrder]['sidik'] = $sidikSekarang;
                    $jumlahTuntas++;
                    continue;
                }
                if ($hanyaOtomatis && $sidikOrderRadiologiTerkirim !== null && $sidikOrderRadiologiTerkirim !== $sidikSekarang
                    && filled($this->idKirim($indeksKirimRadiologi, $kunciOrder, 'dr'))) {
                    $jumlahMenungguKoreksi++;   // sidik lama dibiarkan supaya kartu tetap kuning
                    continue;
                }
                if ($this->modePeriksaPerubahan) {
                    filled($this->idKirim($indeksKirimRadiologi, $kunciOrder, 'sr')) ? $jumlahOrderBerubahPeriksa++ : $jumlahOrderBaruPeriksa++;
                    continue;
                }
                $orderDikoreksi = false;

                // Record lama yang id-nya TAK berhasil dipetakan — jangan dikirim ulang (pasti ditolak duplikat).
                if ($pulihkan && blank($this->idKirim($indeksKirimRadiologi, $kunciOrder, 'sr'))) {
                    $takTerpetakan++;
                    continue;
                }

                $sudahAdaSebagian = filled($this->idKirim($indeksKirimRadiologi, $kunciOrder, 'sr'));

                // 1) ServiceRequest — order radiologi.
                $serviceRequestId = $this->idKirim($indeksKirimRadiologi, $kunciOrder, 'sr');
                if (empty($serviceRequestId)) {
                    $serviceRequest = $this->postServiceRequest([
                        'identifier' => ['system' => $sistemServiceRequest, 'value' => $kunciOrder],
                        'acsn' => NomorRadiologi::untukAcsn($nomorRadiologi),
                        'status' => 'active', 'intent' => 'original-order',
                        'priority' => trim((string) ($orderRadiologi->cito_status ?? '')) === '1' ? 'stat' : 'routine',   // CITO = didahulukan
                        'category' => ['system' => 'http://snomed.info/sct', 'code' => '363679005', 'display' => 'Imaging'],
                        'code' => ['system' => 'http://loinc.org', 'code' => $kodeLoinc, 'display' => $namaPemeriksaan],
                        'subject' => "Patient/{$ihsPasien}", 'encounter' => "Encounter/{$encounterId}",
                        'occurrenceDateTime' => $waktuOrder, 'authoredOn' => $waktuOrder,
                        'requester' => "Practitioner/{$ihsDpjp}", 'requesterDisplay' => $namaDpjp,
                        'performer' => $penanggungJawab['reference'] ?? null,
                        'performerDisplay' => $penanggungJawab['display'] ?? null,
                    ]);
                    $serviceRequestId = $serviceRequest['id'] ?? null;
                    if (empty($serviceRequestId)) {
                        $gagalServiceRequest++;
                        continue;
                    }
                    $idResourceRadiologiPerKey['radServiceRequestIds'][] = $serviceRequestId;
                    $this->catatKirim($indeksKirimRadiologi, $kunciOrder, 'sr', $serviceRequestId);
                }

                // Belum TTD-E → cukup ordernya dulu; laporan menyusul lewat pemicu TTD-E.
                if (!$sudahTtd) {
                    $orderBaru++;
                    $menungguBacaan++;
                    continue;
                }

                // Bacaan dokter radiologi (HTML) — kosong → teks pengganti (hasil di lampiran PDF).
                $bacaan = $this->teksBacaan((string) ($orderRadiologi->hasil_bacaan ?? ''));

                // 2) DiagnosticReport — pelaporan (hasil = bacaan bila ada, PDF terlampir).
                $payloadObservation = [
                    'patientId' => $ihsPasien, 'encounterId' => $encounterId, 'performerId' => $ihsPelaksana,
                    'effectiveDate' => $waktuBacaan,
                    'category' => [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/observation-category', 'code' => 'imaging', 'display' => 'Imaging']]]],
                    'code' => ['system' => 'http://loinc.org', 'code' => $kodeLoinc, 'display' => $namaPemeriksaan],
                    'valueString' => $bacaan !== '' ? $bacaan : 'Lihat hasil pada lampiran radiologi',
                    // Playbook RI 11.5: bacaan menunjuk order-nya.
                    'basedOn' => ["ServiceRequest/{$serviceRequestId}"],
                    'issued' => $waktuBacaan,   // Observation.issued WAJIB (Rule 10296)
                ];
                $susunPayloadDiagnosticReport = function (?string $observationId) use ($sistemDiagnosticReport, $kunciOrder, $kodeLoinc, $namaPemeriksaan,
                    $ihsPasien, $encounterId, $waktuBacaan, $ihsPelaksana, $serviceRequestId, $bacaan): array {
                    $payloadDiagnosticReport = [
                        'identifier' => [['system' => $sistemDiagnosticReport, 'use' => 'official', 'value' => $kunciOrder]],
                        'status' => 'final', 'categoryCode' => 'RAD', 'categoryDisplay' => 'Radiology',
                        'codeSystem' => 'http://loinc.org', 'code' => $kodeLoinc, 'display' => $namaPemeriksaan,
                        'patientId' => $ihsPasien, 'encounterId' => $encounterId,
                        'effectiveDate' => $waktuBacaan, 'issued' => $waktuBacaan,
                        'performer' => ["Practitioner/{$ihsPelaksana}"], 'basedOn' => [$serviceRequestId],
                    ];
                    if (!empty($observationId)) {
                        $payloadDiagnosticReport['observationIds'] = [$observationId];
                    }
                    if ($bacaan !== '') {
                        $payloadDiagnosticReport['conclusion'] = $bacaan;   // Playbook RI 11.6: kesan
                    }

                    return $payloadDiagnosticReport;
                };

                $idDiagnosticReport = $this->idKirim($indeksKirimRadiologi, $kunciOrder, 'dr');
                if (empty($idDiagnosticReport)) {
                    // Observation dibuat DI DALAM cabang ini: DiagnosticReport.result wajib (Rule 10385), tapi Observation
                    // tak ber-identifier — dibuat di luar = observasi yatim tiap kali tombol ditekan.
                    $observationId = $this->idKirim($indeksKirimRadiologi, $kunciOrder, 'obs');
                    if (empty($observationId)) {
                        $observation = $this->createObservation($payloadObservation);
                        $observationId = $observation['id'] ?? null;
                        if (!empty($observationId)) {
                            $idResourceRadiologiPerKey['radObservationIds'][] = $observationId;
                            $this->catatKirim($indeksKirimRadiologi, $kunciOrder, 'obs', $observationId);
                        }
                    }

                    $diagnosticReport = $this->createDiagnosticReport($susunPayloadDiagnosticReport($observationId));
                    if (!empty($diagnosticReport['id'])) {
                        $idResourceRadiologiPerKey['radDiagnosticReportIds'][] = $diagnosticReport['id'];
                        $this->catatKirim($indeksKirimRadiologi, $kunciOrder, 'dr', $diagnosticReport['id']);
                        $indeksKirimRadiologi[$kunciOrder]['sidik'] = $sidikSekarang;
                    }
                } elseif ($sidikOrderRadiologiTerkirim !== null && $sidikOrderRadiologiTerkirim !== $sidikSekarang) {
                    // Bacaan / LOINC / dokter radiolog berubah sesudah terkirim → PUT ke id yang sama, status 'corrected'.
                    $observationId = $this->idKirim($indeksKirimRadiologi, $kunciOrder, 'obs');
                    if (!empty($observationId)) {
                        $this->perbaruiLewat($observationId, fn() => $this->createObservation(['status' => 'corrected'] + $payloadObservation));
                    }
                    $this->perbaruiLewat($idDiagnosticReport,
                        fn() => $this->createDiagnosticReport(['status' => 'corrected'] + $susunPayloadDiagnosticReport($observationId)));
                    $indeksKirimRadiologi[$kunciOrder]['sidik'] = $sidikSekarang;
                    $indeksKirimRadiologi[$kunciOrder]['dikoreksi'] = now()->format('d/m/Y H:i:s');
                    $orderDikoreksi = true;
                } elseif ($sidikOrderRadiologiTerkirim === null) {
                    $indeksKirimRadiologi[$kunciOrder]['sidik'] = $sidikSekarang;   // record lama: patokan, tanpa PUT
                }

                if ($orderDikoreksi) {
                    $dikoreksi++;
                } else {
                    $sudahAdaSebagian ? $jumlahDisusul++ : $orderBaru++;
                }
            }
        } catch (\Throwable $exception) {
            // Simpan dulu yang sudah TERLANJUR terbentuk di SATUSEHAT (indeks per order ikut) sebelum galat dilempar
            // ke MesinKirim. Kegagalan menyimpan tidak boleh menutupi galat aslinya.
            try {
                $konteks->simpan($this->nilaiSimpan($idResourceRadiologiPerKey, $indeksKirimRadiologi));
            } catch (\Throwable) {
            }
            throw $exception;
        }

        if ($this->modePeriksaPerubahan) {
            $this->laporPemeriksaan($jumlahOrderBaruPeriksa, $jumlahOrderBerubahPeriksa);
        }

        // Selalu disimpan (indeks juga) — record lama tak perlu dipulihkan lagi.
        $konteks->simpan($this->nilaiSimpan($idResourceRadiologiPerKey, $indeksKirimRadiologi));

        $catatanMenungguManual = $this->catatanMenungguKirimManual($jumlahMenungguBatal, $jumlahMenungguKoreksi, 'order radiologi');
        $catatanBatal = $dibatalkan > 0 ? "{$dibatalkan} order radiologi dibatalkan di SATUSEHAT" : '';
        if ($orderBaru === 0 && $jumlahDisusul === 0 && $dikoreksi === 0 && $gagalServiceRequest === 0 && $dibatalkan > 0) {
            return HasilKirim::sukses("{$catatanBatal}.");
        }
        // Tak ada yang dikerjakan DAN tak ada yang gagal → memang semuanya sudah pernah dikirim.
        if ($orderBaru === 0 && $jumlahDisusul === 0 && $dikoreksi === 0 && $gagalServiceRequest === 0) {
            return HasilKirim::sudahTerkirim(($menungguBacaan > 0
                ? "Order radiologi sudah terkirim — {$menungguBacaan} menunggu bacaan di-TTD-E."
                : 'Radiologi sudah pernah dikirim.') . $catatanMenungguManual);
        }

        if (empty($idResourceRadiologiPerKey['radServiceRequestIds'])) {
            throw new \DomainException('Tidak ada order radiologi yang bisa dikirim.');
        }

        $jumlahOrder = count($idResourceRadiologiPerKey['radServiceRequestIds']);
        $jumlahLaporan = count($idResourceRadiologiPerKey['radDiagnosticReportIds']);
        $catatanDisusul = $jumlahDisusul > 0 ? " — {$jumlahDisusul} order lama dilengkapi" : '';
        $catatanTuntas = $jumlahTuntas > 0 ? ", {$jumlahTuntas} sudah lengkap dilewati" : '';
        $catatanGagal = $gagalServiceRequest > 0 ? ", {$gagalServiceRequest} order GAGAL (ServiceRequest tak terbentuk)" : '';
        $catatanTakTerpetakan = $takTerpetakan > 0 ? ", {$takTerpetakan} order lama tak terpetakan (dilewati)" : '';
        $catatanKoreksi = $dikoreksi > 0 ? " — {$dikoreksi} order dikoreksi (bacaan/dokter radiolog berubah)" : '';
        $pesanHasilKirimRadiologi = "Radiologi terkirim: {$jumlahOrder} order, {$jumlahLaporan} laporan"
            . "{$catatanDisusul}{$catatanKoreksi}{$catatanTuntas}{$catatanGagal}{$catatanTakTerpetakan}"
            . ($menungguBacaan > 0 ? " — {$menungguBacaan} order menunggu bacaan di-TTD-E" : '')
            . ($catatanBatal !== '' ? " — {$catatanBatal}" : '') . '.' . $catatanMenungguManual;

        return $gagalServiceRequest > 0 ? HasilKirim::peringatan($pesanHasilKirimRadiologi) : HasilKirim::sukses($pesanHasilKirimRadiologi);
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada order radiologi untuk kunjungan ini — tidak ada yang dikirim.';
    }

    /** Order radiologi yang AKAN dikirim, dari tabel & kolom yang SAMA dengan kirim(). */
    public function pratinjau(KonteksKirim $konteks): array
    {
        $orderList = DB::table('rstxn_riradiologs as a')
            ->leftJoin('rsmst_radiologis as m', 'a.rad_id', '=', 'm.rad_id')
            ->where('a.rihdr_no', $konteks->noKunjungan)
            ->orderBy('a.rirad_no')
            ->get(['a.rirad_no as urutan', 'a.rad_id', 'm.rad_desc', 'a.dr_radiologi_id']);

        $pratinjauOrderRadiologiList = [];
        foreach ($orderList as $orderRadiologi) {
            $pratinjauOrderRadiologiList[] = [
                'label' => 'Pemeriksaan ' . $orderRadiologi->urutan,
                'nilai' => (string) ($orderRadiologi->rad_desc ?? '-'),
                'ket' => 'kode ' . ($orderRadiologi->rad_id ?? '-')
                    . (trim((string) ($orderRadiologi->dr_radiologi_id ?? '')) === '' ? ' — belum TTD-E, hanya ordernya yang dikirim' : ''),
            ];
        }

        return $pratinjauOrderRadiologiList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahLaporan = count((array) $konteks->satuSehat('radDiagnosticReportIds', []));

        $jumlahOrder = count((array) $konteks->satuSehat('radServiceRequestIds', []));
        // Baru ordernya yang terkirim lalu dibatalkan → kartu kuning, supaya petugas tahu harus menekan Kirim.
        $hanyaPerluBatal = $jumlahLaporan === 0 && $jumlahOrder > 0
            && $this->orderBatalTerkirim($konteks->noKunjungan, $this->indeksKirim($this->nodeSatuSehat($konteks), 'radKirim'),
                $this->orderRadiologi($konteks->noKunjungan)) !== [];

        return new KeadaanKartu(
            terkirim: $jumlahLaporan > 0 || $hanyaPerluBatal,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $jumlahLaporan > 0 ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahLaporan > 0 ? [KeadaanKartu::catatan("{$jumlahLaporan} laporan terkirim", 'sukses')]
                : ($jumlahOrder > 0 ? [KeadaanKartu::catatan("{$jumlahOrder} order terkirim, laporan menunggu TTD-E", 'biasa')] : []),
            perluUpdate: $hanyaPerluBatal,
            teksBadge: $hanyaPerluBatal ? 'Perlu dibatalkan' : 'Perlu update',
        );
    }

    /** Order radiologi RI ini pernah terkirim ke SATUSEHAT (ada SR/DR di indeks)? Dipakai sebelum Batalkan Order. */
    public function pernahTerkirim(string $noKunjungan, string $nomorDetail): bool
    {
        $radKirim = (array) ($this->sumberDataRi->baca($noKunjungan)['satusehat']['radKirim'] ?? []);
        $entriKirimOrderRadiologi = (array) ($radKirim["ri-rad-{$noKunjungan}-{$nomorDetail}"] ?? []);

        return filled($entriKirimOrderRadiologi['sr'] ?? null) || filled($entriKirimOrderRadiologi['dr'] ?? null);
    }

    /** Kartu kirim: order yang perlu koreksi / perlu dibatalkan (baris terhapus) / belum terkirim (hanya baca). */
    public function periksaPerubahan(KonteksKirim $konteks): ?array
    {
        try {
            $indeksKirimRadiologi = $this->indeksKirim($this->nodeSatuSehat($konteks), 'radKirim');
            $orderList = $this->orderRadiologi($konteks->noKunjungan);
            $jumlahPerluKoreksi = 0;
            $jumlahBelum = 0;
            foreach ($orderList as $orderRadiologi) {
                $entriKirimOrderRadiologi = (array) ($indeksKirimRadiologi["ri-rad-{$konteks->noKunjungan}-" . trim((string) $orderRadiologi->rirad_no)] ?? []);
                // Belum TTD-E: belum dikirim / sudah terkirim tapi dibuka kuncinya (menunggu TTD-E ulang) — bukan tugas kartu.
                if (trim((string) ($orderRadiologi->dr_radiologi_id ?? '')) === '') {
                    continue;
                }
                if (blank($entriKirimOrderRadiologi['dr'] ?? null)) {
                    $jumlahBelum++;
                    continue;
                }
                $sidikOrderRadiologiTerkirim = $this->sidikTersimpan($entriKirimOrderRadiologi['sidik'] ?? null, $orderRadiologi);
                if ($sidikOrderRadiologiTerkirim !== null && $sidikOrderRadiologiTerkirim !== $this->sidik($this->isiSidikOrder($orderRadiologi))) {
                    $jumlahPerluKoreksi++;
                }
            }
            $jumlahPerluBatal = count($this->orderBatalTerkirim($konteks->noKunjungan, $indeksKirimRadiologi, $orderList));
        } catch (\Throwable) {
            return null;
        }
        $bagianPesanList = array_filter([
            $jumlahPerluKoreksi > 0 ? "Perlu kirim koreksi: {$jumlahPerluKoreksi} order" : '',
            $jumlahPerluBatal > 0 ? "Perlu dibatalkan: {$jumlahPerluBatal} order" : '',
            $jumlahBelum > 0 ? "{$jumlahBelum} order baru belum terkirim" : '',
        ]);

        return $bagianPesanList === [] ? null : ['jumlah' => count($bagianPesanList), 'teks' => implode(' · ', $bagianPesanList)];
    }

    // ───────────────────────────────────────── data radiologi ─────────────────────────────────────────

    /**
     * Pelaksana bacaan (performer Observation & DiagnosticReport): dokter radiolog yang dipilih di modal Tulis Hasil
     * Bacaan (dr_radiologi_id → rsmst_doctors.dr_uuid; baris lama yang sempat menyimpan kode di dr_radiologi tetap
     * dikenali, nama teks tidak) → '' (pemanggil memakai DPJP). Radiografer (ttd_petugas_*) hanya yang MEWAKILKAN TTD,
     * bukan pembaca hasil → tidak dipakai sebagai performer.
     */
    private function ihsPelaksana(object $orderRadiologi): string
    {
        $drRadiologi = trim((string) (($orderRadiologi->dr_radiologi_id ?? '') ?: ($orderRadiologi->dr_radiologi ?? '')));

        return $drRadiologi === '' ? '' : trim((string) (DB::table('rsmst_doctors')->where('dr_id', $drRadiologi)->value('dr_uuid') ?? ''));
    }

    /** Semua order radiologi kunjungan RI (tanpa urutan, sama dengan kartu lama). */
    private function orderRadiologi(string $noKunjungan): Collection
    {
        return DB::table('rstxn_riradiologs as a')
            ->leftJoin('rsmst_radiologis as m', 'a.rad_id', '=', 'm.rad_id')
            ->where('a.rihdr_no', $noKunjungan)
            ->select('a.rirad_no', 'a.rad_id', 'm.rad_desc', 'm.loinc_code', 'm.loinc_display', 'a.radnum_no', 'a.hasil_bacaan', 'a.waktu_entry', 'a.cito_status', 'a.tgl_bacaan', 'a.rirad_date',
                'a.dr_radiologi', 'a.dr_radiologi_id')
            ->get();
    }

    /** rstxn_riradiologs.hasil_bacaan (HTML) → teks satu baris (rumus kartu lama). */
    private function teksBacaan(string $hasilBacaan): string
    {
        $teksBacaanBersih = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", $hasilBacaan)), ENT_QUOTES | ENT_HTML5);

        return trim(preg_replace('/\s+/', ' ', $teksBacaanBersih) ?? '');
    }

    /** Isi yang disidik per order (= isian yang dikirim): bila berubah sesudah terkirim, Observation & DR dikoreksi. */
    private function isiSidikOrder(object $orderRadiologi): array
    {
        return [
            'bacaan' => $this->teksBacaan((string) ($orderRadiologi->hasil_bacaan ?? '')),
            'loinc' => trim((string) ($orderRadiologi->loinc_code ?? '')),
            'dokter' => trim((string) (($orderRadiologi->dr_radiologi_id ?? '') ?: ($orderRadiologi->dr_radiologi ?? ''))),
        ];
    }

    /**
     * Sidik tersimpan, dinaikkan ke rumus sekarang bila masih memakai rumus versi awal (bacaan + LOINC, tanpa radiolog)
     * DAN isi bacaan/LOINC-nya sama — supaya pergantian rumus tidak membuat semua order terkirim di-PUT ulang. Sidik
     * yang berbeda (isi memang berubah) / null (record lama tanpa sidik) dikembalikan apa adanya.
     */
    private function sidikTersimpan(mixed $sidikOrderRadiologiTerkirim, object $orderRadiologi): ?string
    {
        if ($sidikOrderRadiologiTerkirim === null) {
            return null;
        }
        $isiSidikVersiAwal = array_diff_key($this->isiSidikOrder($orderRadiologi), ['dokter' => true]);

        return $sidikOrderRadiologiTerkirim === $this->sidik($isiSidikVersiAwal) ? $this->sidik($this->isiSidikOrder($orderRadiologi)) : (string) $sidikOrderRadiologiTerkirim;
    }

    /**
     * Kunci indeks order radiologi kunjungan ini yang PERNAH terkirim (SR/DR ada) tapi barisnya sudah tidak ada di
     * rstxn_riradiologs (Batalkan Order menghapus baris) dan belum dicabut dari SATUSEHAT.
     *
     * @return array<int, string>
     */
    private function orderBatalTerkirim(string $noKunjungan, array $indeksKirimRadiologi, Collection $orderList): array
    {
        $kunciAdaList = $orderList->map(fn($orderRadiologi) => "ri-rad-{$noKunjungan}-" . trim((string) $orderRadiologi->rirad_no))->all();
        $kunciList = [];
        foreach ($indeksKirimRadiologi as $kunciOrder => $entriKirimOrderRadiologi) {
            $entriKirimOrderRadiologi = (array) $entriKirimOrderRadiologi;
            if (str_starts_with((string) $kunciOrder, "ri-rad-{$noKunjungan}-") && !in_array($kunciOrder, $kunciAdaList, true)
                && (filled($entriKirimOrderRadiologi['sr'] ?? null) || filled($entriKirimOrderRadiologi['dr'] ?? null)) && empty($entriKirimOrderRadiologi['dibatalkan'])) {
                $kunciList[] = (string) $kunciOrder;
            }
        }

        return $kunciList;
    }

    // ───────────────────────────────────────── bantuan ─────────────────────────────────────────

    /** Key yang disimpan. radImagingStudyIds lama tidak ikut ditulis, jadi nilainya tetap seperti semula. */
    private function nilaiSimpan(array $idResourceRadiologiPerKey, array $indeksKirimRadiologi): array
    {
        return $idResourceRadiologiPerKey + ['radKirim' => $indeksKirimRadiologi];
    }

    /** Bentuk node `satusehat` yang dibaca alat bantu PenunjangKirimTrait (indeks + array datar). */
    private function nodeSatuSehat(KonteksKirim $konteks): array
    {
        $nodeSatuSehat = [];
        foreach ($this->keyMilik() as $keyMilikLangkah) {
            $nilaiKeySatuSehat = $konteks->satuSehat($keyMilikLangkah);
            if ($nilaiKeySatuSehat !== null) {
                $nodeSatuSehat[$keyMilikLangkah] = $nilaiKeySatuSehat;
            }
        }

        return $nodeSatuSehat;
    }
}
