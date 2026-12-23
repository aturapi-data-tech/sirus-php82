<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 4. Penunjang → ServiceRequest → Observation → DiagnosticReport → ImagingStudy (radiologi)
// │ Jalur       : UGD
// │ Arah data   : rstxn_ugdrads (rj_no = rstxn_ugdhdrs.rj_no; rad_dtl, waktu_entry, tgl_bacaan, hasil_bacaan, radnum_no,
// │               rad_upload_pdf_foto, study_uid, dr_radiologi_id) + rsmst_radiologis (rad_desc, loinc_code) — DB, bukan JSON EMR.
// │               Berkas foto/PDF → PACS Orthanc (OrthancTrait::prosesOrthanc, tabel rstxn_ugdrads) → StudyInstanceUID.
// │ Menunjuk ke : Patient · Encounter · Practitioner (dokter UGD = requester) · PJ Radiologi (performer SR)
// │               · pelaksana bacaan = dr_radiologi_id (kode; dr_radiologi = nama) → dokter UGD (performer Obs/DR)
// │ Urutan kirim: sesudah lab
// │ Simpan key  : satusehat.radServiceRequestIds · radObservationIds · radDiagnosticReportIds · radImagingStudyIds
// │               · radKirim (indeks per order `ugd-rad-{rjNo}-{radDtl}` → sr/obs/dr/is/sidik/batalSelesai/dibatalkan/
// │               dikoreksi, lihat PenunjangKirimTrait) — key lama kartu UGD, tetap
// │ Dipakai oleh: kartu umum (jalur UGD)
// │ Catatan     : dipindah dari kartu Volt ugd/satu-sehat/⚡kirim-radiologi (2026-12-20), dibawa ke rancangan RadiologiRj:
// │               hanya order ber-TTD-E (dr_radiologi_id) yang dikirim (kartu lama: semua order); performer Obs/DR =
// │               dokter radiolog (kartu lama: dokter UGD). radKirim.{order}.sidik (bacaan, LOINC, radiolog) → Buka Kunci
// │               lalu TTD-E ulang dengan isi berubah = PUT Observation & DR 'corrected'. Batalkan Order (baris dihapus)
// │               sesudah terkirim → DR/Obs 'entered-in-error', SR 'revoked'; ImagingStudy dibiarkan (RuleNumber 10151).
// │               Order lama tanpa sidik = patokan, tanpa PUT. Master tanpa LOINC → kode generik 18748-4 (sama kartu lama).
// │               ImagingStudy hanya bila foto sudah diupload DAN radnum_no ada.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\DiagnosticReportTrait;
use App\Http\Traits\SATUSEHAT\ImagingStudyTrait;
use App\Http\Traits\SATUSEHAT\ObservationTrait;
use App\Http\Traits\SATUSEHAT\OrthancTrait;
use App\Http\Traits\SATUSEHAT\PenunjangKirimTrait;
use App\Http\Traits\SATUSEHAT\ServiceRequestTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Support\OracleLob;
use App\Support\PenanggungJawabPenunjang;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Order radiologi UGD (rstxn_ugdrads). Kiriman ulang MENYUSUL yang bolong lewat indeks `radKirim`:
 *  - order yang bagian wajibnya (sr, dr, + is bila ada foto) sudah ada dilewati tanpa memanggil API;
 *  - record lama (array datar terisi, indeks belum ada) dipulihkan sekali lewat identifier; yang tak ketemu
 *    TIDAK dikirim ulang (POST ulang pasti ditolak duplikat 20002);
 *  - Observation dibuat hanya bersama DiagnosticReport baru (tak ber-identifier → tak bisa dipulihkan).
 * Galat di tengah jalan: id yang sudah terbentuk disimpan dulu, baru galatnya dilempar ke MesinKirim.
 */
class RadiologiUgd extends LangkahKirim
{
    use ServiceRequestTrait, DiagnosticReportTrait, ObservationTrait, ImagingStudyTrait, OrthancTrait, PenunjangKirimTrait;

    private const KEY_ID_LIST = ['radServiceRequestIds', 'radObservationIds', 'radDiagnosticReportIds'];

    public function __construct(private SumberDataUgd $sumberDataUgd) {}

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
        return 'Permintaan, hasil bacaan, dan foto (kalau ada).';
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
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $noKunjungan = $konteks->noKunjungan;
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $ihsPasien = $this->sumberDataUgd->ihsPasien($dataKunjunganUgd) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDokter = $this->sumberDataUgd->ihsDokter($dataKunjunganUgd) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong.');
        $namaDokter = (string) ($dataKunjunganUgd['drDesc'] ?? '');
        $organizationId = config('satusehat.organization_id');

        // performer ServiceRequest = dokter penanggung jawab unit penunjang. Array kosong bila dr_uuid-nya
        // belum diisi; ServiceRequestTrait lalu memakai dokter pengirim sebagai pengganti.
        $penanggungJawab = PenanggungJawabPenunjang::practitionerRef(PenanggungJawabPenunjang::POLI_RADIOLOGI);
        // Cadangan waktu order yang jam entrinya kosong.
        $waktuKunjungan = $this->sumberDataUgd->tanggal((string) ($dataKunjunganUgd['rjDate'] ?? ''), 'Tanggal kunjungan (rj_date)')->toIso8601String();

        // Semua baris order kunjungan (penentu order yang DIHAPUS lewat Batalkan Order) — yang dikirim hanya
        // yang sudah TTD-E (dr_radiologi_id terisi); draft bacaan belum boleh sampai SATUSEHAT.
        $orderSemuaList = $this->orderRadiologi($noKunjungan);
        $orderList = $orderSemuaList->filter(fn($orderRadiologi) => trim((string) ($orderRadiologi->dr_radiologi_id ?? '')) !== '')->values();
        $noRm = $dataKunjunganUgd['regNo'] ?? '';
        $namaPasien = $dataKunjunganUgd['regName'] ?? '';

        $idResourceRadiologiPerKey = [];
        foreach (self::KEY_ID_LIST as $keyIdList) {
            $idResourceRadiologiPerKey[$keyIdList] = $konteks->satuSehat($keyIdList, []);
        }
        // radImagingStudyIds sengaja tidak diinisialisasi: key baru muncul begitu ImagingStudy pertama terbentuk.
        $imagingStudyIdList = $konteks->satuSehat('radImagingStudyIds');

        // Indeks per order — penentu order mana yang masih bolong. Lihat PenunjangKirimTrait.
        $sistemServiceRequest = "http://sys-ids.kemkes.go.id/servicerequest/{$organizationId}";
        $sistemDiagnosticReport = "http://sys-ids.kemkes.go.id/diagnostic/{$organizationId}/rad";
        // Sebelum RuleNumber 10432 identifier DiagnosticReport TANPA akhiran. Record yang sudah terkirim memakai
        // system lama itu, jadi pemulihan mencoba keduanya — kalau tidak, DR lama tak ketemu lalu dibuatkan DR KEDUA.
        $sistemDiagnosticReportLama = "http://sys-ids.kemkes.go.id/diagnostic/{$organizationId}";
        $nodeSatuSehat = $this->nodeSatuSehat($konteks);
        $indeksKirimRadiologi = $this->indeksKirim($nodeSatuSehat, 'radKirim');
        $pulihkan = $this->perluPulihIndeks($nodeSatuSehat, 'radKirim', ['radServiceRequestIds', 'radDiagnosticReportIds']);

        // Order yang barisnya sudah DIHAPUS (Batalkan Order) padahal pernah terkirim → dicabut dari SATUSEHAT.
        $orderBatalList = $this->orderBatalTerkirim($noKunjungan, $indeksKirimRadiologi, $orderSemuaList);
        if ($orderList->isEmpty() && $orderBatalList === []) {
            $entriAktifList = collect($indeksKirimRadiologi)->filter(fn($entriKirimOrderRadiologi, $kunciIndeksRadiologi) => str_starts_with((string) $kunciIndeksRadiologi, "ugd-rad-{$noKunjungan}-")
                && empty(((array) $entriKirimOrderRadiologi)['dibatalkan']) && filled(((array) $entriKirimOrderRadiologi)['dr'] ?? null));
            if ($entriAktifList->isNotEmpty()) {
                return HasilKirim::sudahTerkirim('Radiologi sudah pernah dikirim — order yang dibuka kuncinya menunggu TTD-E ulang.');
            }
            if (collect($indeksKirimRadiologi)->contains(fn($entriKirimOrderRadiologi) => !empty(((array) $entriKirimOrderRadiologi)['dibatalkan']))) {
                return HasilKirim::sudahTerkirim('Order radiologi kunjungan ini sudah dibatalkan di SATUSEHAT.');
            }
            throw new \DomainException($orderSemuaList->isEmpty()
                ? 'Tidak ada order radiologi untuk dikirim.'
                : 'Belum ada bacaan radiologi yang di-TTD-E untuk dikirim.');
        }

        $orderBaru = 0;           // order yang benar-benar dikirim putaran ini
        $jumlahDisusul = 0;             // order lama yang bagian bolongnya baru dilengkapi sekarang
        $jumlahTuntas = 0;              // order yang memang sudah lengkap — dilewati tanpa memanggil API
        $gagalServiceRequest = 0; // ServiceRequest tak terbentuk → order ini tak bisa dilanjut
        $takTerpetakan = 0;       // record lama yang id-nya tak ketemu saat dipulihkan
        $dikoreksi = 0;           // order terkirim yang bacaannya / dokternya berubah (Buka Kunci → TTD-E ulang) → PUT
        $dibatalkan = 0;          // order terhapus yang laporannya dicabut dari SATUSEHAT putaran ini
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
                $indeksKirimRadiologi[$kunciOrder]['dibatalkan'] = now()->format('d/m/Y H:i:s');
                $idDicabutList = array_map(fn($resourceRadiologiBatal) => $resourceRadiologiBatal[1], $resourceRadiologiBatalList);
                foreach (self::KEY_ID_LIST as $keyIdList) {
                    $idResourceRadiologiPerKey[$keyIdList] = array_values(array_diff((array) ($idResourceRadiologiPerKey[$keyIdList] ?? []), $idDicabutList));
                }
                $dibatalkan++;
            }

            foreach ($orderList as $orderRadiologi) {
                $nomorDetail = trim((string) ($orderRadiologi->rad_dtl ?? ''));
                $deskripsi = trim((string) ($orderRadiologi->rad_desc ?? 'Pemeriksaan Radiologi'));
                $kunciOrder = "ugd-rad-{$noKunjungan}-{$nomorDetail}";
                $ihsPelaksana = $this->ihsPelaksana($orderRadiologi) ?: $ihsDokter;
                // Waktu per order: jam order dientri, bacaan = tgl_bacaan; kosong → tanggal kunjungan.
                $jamOrder = trim((string) ($orderRadiologi->waktu_entry ?? ''));
                $waktuOrder = $jamOrder !== ''
                    ? $this->sumberDataUgd->tanggal($jamOrder, "Jam entri order radiologi {$nomorDetail}")->toIso8601String()
                    : $waktuKunjungan;
                $waktuBacaan = filled($orderRadiologi->tgl_bacaan ?? null)
                    ? $this->sumberDataUgd->tanggal((string) $orderRadiologi->tgl_bacaan, "Tanggal bacaan radiologi {$nomorDetail}")->toIso8601String()
                    : $waktuOrder;

                $kodeLoinc = trim((string) ($orderRadiologi->loinc_code ?? ''));
                $namaLoinc = trim((string) ($orderRadiologi->loinc_display ?? ''));
                if ($kodeLoinc === '') {
                    $kodeLoinc = '18748-4';
                    $namaLoinc = $deskripsi;
                }
                $namaPemeriksaan = $namaLoinc ?: $deskripsi;

                // ImagingStudy hanya relevan kalau fotonya memang sudah ada.
                $berkasFoto = $orderRadiologi->rad_upload_pdf_foto ?? '';
                $nomorRadiologi = $orderRadiologi->radnum_no ?? '';
                $adaFoto = filled($berkasFoto) && filled($nomorRadiologi);
                $bagianWajib = $adaFoto ? ['sr', 'dr', 'is'] : ['sr', 'dr'];

                // Record lama belum punya indeks — pulihkan id yang SUDAH ada di SATUSEHAT lewat identifier.
                if ($pulihkan) {
                    $this->catatKirim($indeksKirimRadiologi, $kunciOrder, 'sr', $this->cariIdLewatIdentifier('ServiceRequest', $sistemServiceRequest, $kunciOrder));
                    $this->catatKirim($indeksKirimRadiologi, $kunciOrder, 'dr',
                        $this->cariIdLewatIdentifier('DiagnosticReport', $sistemDiagnosticReport, $kunciOrder)
                        ?? $this->cariIdLewatIdentifier('DiagnosticReport', $sistemDiagnosticReportLama, $kunciOrder));
                    if ($adaFoto) {
                        $uidTersimpan = trim((string) ($orderRadiologi->study_uid ?? '')) ?: $this->uidStudi($kunciOrder);
                        $this->catatKirim($indeksKirimRadiologi, $kunciOrder, 'is', $this->cariIdLewatIdentifier('ImagingStudy', 'urn:dicom:uid', 'urn:oid:' . $uidTersimpan));
                    }
                }

                // KOREKSI: sidik isi bacaan saat terakhir dikirim. Order lengkap yang sidiknya sama → dilewati;
                // order lama tanpa sidik → sidiknya dicatat sebagai patokan, TANPA PUT.
                $sidikSekarang = $this->sidik($this->isiSidikOrder($orderRadiologi));
                $sidikOrderRadiologiTerkirim = $indeksKirimRadiologi[$kunciOrder]['sidik'] ?? null;
                if ($this->orderTuntas($indeksKirimRadiologi, $kunciOrder, $bagianWajib) && ($sidikOrderRadiologiTerkirim === null || $sidikOrderRadiologiTerkirim === $sidikSekarang)) {
                    $indeksKirimRadiologi[$kunciOrder]['sidik'] = $sidikSekarang;
                    $jumlahTuntas++;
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
                        'status' => 'active', 'intent' => 'original-order', 'priority' => 'routine',
                        'category' => ['system' => 'http://snomed.info/sct', 'code' => '363679005', 'display' => 'Imaging'],
                        'code' => ['system' => 'http://loinc.org', 'code' => $kodeLoinc, 'display' => $namaPemeriksaan],
                        'subject' => "Patient/{$ihsPasien}", 'encounter' => "Encounter/{$encounterId}",
                        'occurrenceDateTime' => $waktuOrder, 'authoredOn' => $waktuOrder,
                        'requester' => "Practitioner/{$ihsDokter}", 'requesterDisplay' => $namaDokter,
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

                // Bacaan dokter radiologi (HTML) — kosong → teks pengganti (hasil di lampiran PDF).
                $bacaan = $this->teksBacaan((string) ($orderRadiologi->hasil_bacaan ?? ''));

                // 2) DiagnosticReport — pelaporan (hasil = bacaan bila ada, PDF terlampir).
                $payloadObservation = [
                    'patientId' => $ihsPasien, 'encounterId' => $encounterId, 'performerId' => $ihsPelaksana,
                    'effectiveDate' => $waktuBacaan,
                    'category' => [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/observation-category', 'code' => 'imaging', 'display' => 'Imaging']]]],
                    'code' => ['system' => 'http://loinc.org', 'code' => $kodeLoinc, 'display' => $namaPemeriksaan],
                    'valueString' => $bacaan !== '' ? $bacaan : 'Lihat hasil pada lampiran radiologi',
                    // Playbook IGD 13.5: bacaan menunjuk order-nya.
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
                        $payloadDiagnosticReport['conclusion'] = $bacaan;   // Playbook IGD 13.6: kesan
                    }

                    return $payloadDiagnosticReport;
                };

                $idDiagnosticReport = $this->idKirim($indeksKirimRadiologi, $kunciOrder, 'dr');
                if (empty($idDiagnosticReport)) {
                    // Observation dibuat DI DALAM cabang ini: DiagnosticReport.result wajib (Rule 10385), tapi
                    // Observation tak ber-identifier — dibuat di luar = observasi yatim tiap kali tombol ditekan.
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

                // 3) ImagingStudy — kirim kalau ada file foto/PDF yang sudah diupload.
                if ($adaFoto && empty($this->idKirim($indeksKirimRadiologi, $kunciOrder, 'is'))) {
                    $modalitas = $this->modalitasDariDeskripsi($deskripsi);
                    $studyUid = $this->prosesOrthanc(
                        'rstxn_ugdrads',
                        ['rj_no' => $noKunjungan, 'rad_dtl' => $nomorDetail],
                        [
                            'radnum_no' => $nomorRadiologi,
                            'rad_upload_pdf_foto' => $berkasFoto,
                            'rad_desc' => $deskripsi,
                            'reg_no' => $noRm,
                            'reg_name' => $namaPasien,
                            'modality' => $modalitas['code'],
                        ]
                    );
                    $imagingStudy = $this->postImagingStudy([
                        'kunci' => $kunciOrder,
                        'studyUid' => $studyUid,
                        'patientId' => $ihsPasien,
                        'encounterId' => $encounterId,
                        'started' => $waktuOrder,
                        'modalityCode' => $modalitas['code'],
                        'modalityDisplay' => $modalitas['display'],
                        'procedureCode' => $kodeLoinc,
                        'procedureDisplay' => $namaPemeriksaan,
                        'referrerId' => $ihsDokter,
                        'basedOn' => $serviceRequestId,
                        'description' => $deskripsi,
                    ]);
                    if (!empty($imagingStudy['id'])) {
                        $imagingStudyIdList = $imagingStudyIdList ?? [];
                        $imagingStudyIdList[] = $imagingStudy['id'];
                        $this->catatKirim($indeksKirimRadiologi, $kunciOrder, 'is', $imagingStudy['id']);
                    }
                }

                if ($orderDikoreksi) {
                    $dikoreksi++;
                } else {
                    $sudahAdaSebagian ? $jumlahDisusul++ : $orderBaru++;
                }
            }
        } catch (\Throwable $exception) {
            // Simpan dulu yang sudah TERLANJUR terbentuk di SATUSEHAT (indeks per order ikut) sebelum galat
            // dilempar ke MesinKirim. Kegagalan menyimpan tidak boleh menutupi galat aslinya.
            try {
                $konteks->simpan($this->nilaiSimpan($idResourceRadiologiPerKey, $imagingStudyIdList, $indeksKirimRadiologi));
            } catch (\Throwable) {
            }
            throw $exception;
        }

        if ($this->modePeriksaPerubahan) {
            $this->laporPemeriksaan($jumlahOrderBaruPeriksa, $jumlahOrderBerubahPeriksa);
        }

        // Selalu disimpan (indeks juga) — record lama tak perlu dipulihkan lagi.
        $konteks->simpan($this->nilaiSimpan($idResourceRadiologiPerKey, $imagingStudyIdList, $indeksKirimRadiologi));

        $catatanBatal = $dibatalkan > 0 ? "{$dibatalkan} order radiologi dibatalkan di SATUSEHAT" : '';
        if ($orderBaru === 0 && $jumlahDisusul === 0 && $dikoreksi === 0 && $gagalServiceRequest === 0 && $dibatalkan > 0) {
            return HasilKirim::sukses("{$catatanBatal}.");
        }
        // Tak ada yang dikerjakan DAN tak ada yang gagal → memang semuanya sudah pernah dikirim.
        if ($orderBaru === 0 && $jumlahDisusul === 0 && $dikoreksi === 0 && $gagalServiceRequest === 0) {
            return HasilKirim::sudahTerkirim('Radiologi sudah pernah dikirim.');
        }

        if (empty($idResourceRadiologiPerKey['radServiceRequestIds'])) {
            throw new \DomainException('Tidak ada order radiologi yang bisa dikirim.');
        }

        $jumlahOrder = count($idResourceRadiologiPerKey['radServiceRequestIds']);
        $jumlahLaporan = count($idResourceRadiologiPerKey['radDiagnosticReportIds']);
        $jumlahImagingStudy = count($imagingStudyIdList ?? []);
        $catatanImagingStudy = $jumlahImagingStudy > 0 ? ", {$jumlahImagingStudy} ImagingStudy" : ' (ImagingStudy dilewati — belum ada foto)';
        $catatanDisusul = $jumlahDisusul > 0 ? " — {$jumlahDisusul} order lama dilengkapi" : '';
        $catatanTuntas = $jumlahTuntas > 0 ? ", {$jumlahTuntas} sudah lengkap dilewati" : '';
        $catatanGagal = $gagalServiceRequest > 0 ? ", {$gagalServiceRequest} order GAGAL (ServiceRequest tak terbentuk)" : '';
        $catatanTakTerpetakan = $takTerpetakan > 0 ? ", {$takTerpetakan} order lama tak terpetakan (dilewati)" : '';
        $catatanKoreksi = $dikoreksi > 0 ? " — {$dikoreksi} order dikoreksi (bacaan/dokter radiolog berubah)" : '';
        $pesanHasilKirimRadiologi = "Radiologi terkirim: {$jumlahOrder} order, {$jumlahLaporan} laporan"
            . "{$catatanImagingStudy}{$catatanDisusul}{$catatanKoreksi}{$catatanTuntas}{$catatanGagal}{$catatanTakTerpetakan}"
            . ($catatanBatal !== '' ? " — {$catatanBatal}" : '') . '.';

        return $gagalServiceRequest > 0 ? HasilKirim::peringatan($pesanHasilKirimRadiologi) : HasilKirim::sukses($pesanHasilKirimRadiologi);
    }

    /** Order radiologi yang AKAN dikirim, dari tabel & kolom yang SAMA dengan kirim(). */
    public function teksPratinjauKosong(): string
    {
        return 'Belum ada order radiologi untuk kunjungan ini — Kirim akan ditolak.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $orderList = DB::table('rstxn_ugdrads as a')
            ->leftJoin('rsmst_radiologis as m', 'a.rad_id', '=', 'm.rad_id')
            ->where('a.rj_no', $konteks->noKunjungan)
            ->orderBy('a.rad_dtl')
            ->get(['a.rad_dtl as urutan', 'a.rad_id', 'm.rad_desc', 'a.dr_radiologi_id']);

        $pratinjauBacaanRadiologiList = [];
        foreach ($orderList as $orderRadiologi) {
            $pratinjauBacaanRadiologiList[] = [
                'label' => 'Pemeriksaan ' . $orderRadiologi->urutan,
                'nilai' => (string) ($orderRadiologi->rad_desc ?? '-'),
                'ket' => 'kode ' . ($orderRadiologi->rad_id ?? '-')
                    . (trim((string) ($orderRadiologi->dr_radiologi_id ?? '')) === '' ? ' — belum TTD-E, tidak dikirim' : ''),
            ];
        }

        return $pratinjauBacaanRadiologiList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahLaporan = count($konteks->satuSehat('radDiagnosticReportIds', []));

        return new KeadaanKartu(
            terkirim: $jumlahLaporan > 0,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $jumlahLaporan > 0 ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahLaporan > 0 ? [KeadaanKartu::catatan("{$jumlahLaporan} laporan terkirim", 'sukses')] : [],
        );
    }

    // ───────────────────────────────────────── data radiologi ─────────────────────────────────────────

    /**
     * Pelaksana bacaan (performer Observation & DiagnosticReport): dokter radiolog yang dipilih di modal
     * Tulis Hasil Bacaan (dr_radiologi_id → rsmst_doctors.dr_uuid; baris lama yang sempat menyimpan kode di
     * dr_radiologi tetap dikenali, nama teks tidak) → '' (pemanggil memakai dokter UGD). Radiografer
     * (ttd_petugas_*) hanya yang MEWAKILKAN TTD, bukan pembaca hasil → tidak dipakai sebagai performer.
     */
    private function ihsPelaksana(object $orderRadiologi): string
    {
        $drRadiologi = trim((string) (($orderRadiologi->dr_radiologi_id ?? '') ?: ($orderRadiologi->dr_radiologi ?? '')));
        $ihsRadiolog = $drRadiologi === '' ? '' : (string) (DB::table('rsmst_doctors')->where('dr_id', $drRadiologi)->value('dr_uuid') ?? '');

        return $ihsRadiolog;
    }

    private function orderRadiologi(string $noKunjungan): Collection
    {
        return DB::table('rstxn_ugdrads as a')
            ->leftJoin('rsmst_radiologis as m', 'a.rad_id', '=', 'm.rad_id')
            ->where('a.rj_no', $noKunjungan)
            ->select('a.rad_dtl', 'a.rad_id', 'm.rad_desc', 'm.loinc_code', 'm.loinc_display', 'a.radnum_no', 'a.rad_upload_pdf_foto', 'a.study_uid', 'a.hasil_bacaan', 'a.waktu_entry', 'a.tgl_bacaan', 'a.dr_radiologi', 'a.dr_radiologi_id')
            ->get();
    }

    /** rstxn_ugdrads.hasil_bacaan (HTML) → teks satu baris. */
    private function teksBacaan(string $hasilBacaan): string
    {
        $teksBacaanBersih = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", $hasilBacaan)), ENT_QUOTES | ENT_HTML5);

        return trim(preg_replace('/\s+/', ' ', $teksBacaanBersih) ?? '');
    }

    /** Isi yang disidik per order: bila berubah sesudah terkirim, Observation & DR dikoreksi (PUT). */
    private function isiSidikOrder(object $orderRadiologi): array
    {
        return [
            'bacaan' => $this->teksBacaan((string) ($orderRadiologi->hasil_bacaan ?? '')),
            'loinc' => trim((string) ($orderRadiologi->loinc_code ?? '')),
            'dokter' => trim((string) (($orderRadiologi->dr_radiologi_id ?? '') ?: ($orderRadiologi->dr_radiologi ?? ''))),
        ];
    }

    /**
     * Kunci indeks order radiologi kunjungan ini yang PERNAH terkirim (SR/DR ada) tapi barisnya sudah tidak
     * ada di rstxn_ugdrads (Batalkan Order menghapus baris) dan belum dicabut dari SATUSEHAT.
     *
     * @return array<int, string>
     */
    private function orderBatalTerkirim(string $noKunjungan, array $indeksKirimRadiologi, Collection $orderSemuaList): array
    {
        $kunciAdaList = $orderSemuaList->map(fn($orderRadiologi) => "ugd-rad-{$noKunjungan}-" . trim((string) $orderRadiologi->rad_dtl))->all();
        $kunciList = [];
        foreach ($indeksKirimRadiologi as $kunciOrder => $entriKirimOrderRadiologi) {
            $entriKirimOrderRadiologi = (array) $entriKirimOrderRadiologi;
            if (str_starts_with((string) $kunciOrder, "ugd-rad-{$noKunjungan}-") && !in_array($kunciOrder, $kunciAdaList, true)
                && (filled($entriKirimOrderRadiologi['sr'] ?? null) || filled($entriKirimOrderRadiologi['dr'] ?? null)) && empty($entriKirimOrderRadiologi['dibatalkan'])) {
                $kunciList[] = (string) $kunciOrder;
            }
        }

        return $kunciList;
    }

    /**
     * Status SATUSEHAT per order radiologi UGD untuk layar Upload Radiologi (hanya baca, tidak mengirim).
     * Dipanggil untuk baris HALAMAN AKTIF saja; JSON kunjungan & CLOB bacaan lewat OracleLob::readMany.
     *
     * @param  array<int, string|int>  $nomorDetailList  rstxn_ugdrads.rad_dtl
     * @return array<string, array{kode: string, label: string, keterangan: string}>  rad_dtl → status
     */
    public function statusOrderList(array $nomorDetailList): array
    {
        $nomorDetailList = array_values(array_unique(array_filter(array_map(fn($nomorDetailMentah) => trim((string) $nomorDetailMentah), $nomorDetailList))));
        if ($nomorDetailList === []) {
            return [];
        }
        $orderList = DB::table('rstxn_ugdrads as a')->leftJoin('rsmst_radiologis as m', 'a.rad_id', '=', 'm.rad_id')
            ->whereIn('a.rad_dtl', $nomorDetailList)->get(['a.rad_dtl', 'a.rj_no', 'm.loinc_code', 'a.dr_radiologi', 'a.dr_radiologi_id']);
        if ($orderList->isEmpty()) {
            return [];
        }
        $jsonPerKunjungan = OracleLob::readMany('rstxn_ugdhdrs', 'rj_no', $orderList->pluck('rj_no')->map(fn($nomorDetailMentah) => (string) $nomorDetailMentah)->all(),
            'datadaftarugd_json');
        $bacaanPerDetail = OracleLob::readMany('rstxn_ugdrads', 'rad_dtl', $orderList->pluck('rad_dtl')->map(fn($nomorDetailMentah) => (string) $nomorDetailMentah)->all(),
            'hasil_bacaan');

        $statusList = [];
        foreach ($orderList as $orderRadiologi) {
            $nomorDetail = trim((string) $orderRadiologi->rad_dtl);
            $noKunjungan = trim((string) $orderRadiologi->rj_no);
            $radKirim = (array) ((json_decode($jsonPerKunjungan[$noKunjungan] ?? '', true) ?: [])['satusehat']['radKirim'] ?? []);
            $entriKirimOrderRadiologi = (array) ($radKirim["ugd-rad-{$noKunjungan}-{$nomorDetail}"] ?? []);
            $sudahTtd = trim((string) ($orderRadiologi->dr_radiologi_id ?? '')) !== '';

            if (blank($entriKirimOrderRadiologi['dr'] ?? null)) {
                if ($sudahTtd) {
                    $statusList[$nomorDetail] = ['kode' => 'belum', 'label' => 'Belum terkirim', 'keterangan' => 'Sudah TTD-E, laporan radiologi belum ada di SATUSEHAT.'];
                }
                continue;
            }
            if (!$sudahTtd) {
                $statusList[$nomorDetail] = ['kode' => 'menungguTtd', 'label' => 'Menunggu TTD-E ulang',
                    'keterangan' => 'Laporan sudah di SATUSEHAT; perubahan bacaan dikirim sebagai koreksi sesudah TTD-E ulang.'];
                continue;
            }
            $orderRadiologi->hasil_bacaan = $bacaanPerDetail[$nomorDetail] ?? '';
            if (isset($entriKirimOrderRadiologi['sidik']) && $entriKirimOrderRadiologi['sidik'] !== $this->sidik($this->isiSidikOrder($orderRadiologi))) {
                $statusList[$nomorDetail] = ['kode' => 'perluKoreksi', 'label' => 'Perlu kirim koreksi',
                    'keterangan' => 'Bacaan berubah sesudah terkirim; SATUSEHAT masih memuat versi lama.'];
                continue;
            }
            $dikoreksi = trim((string) ($entriKirimOrderRadiologi['dikoreksi'] ?? ''));
            $statusList[$nomorDetail] = $dikoreksi !== ''
                ? ['kode' => 'dikoreksi', 'label' => 'Terkirim (dikoreksi)', 'keterangan' => "Koreksi terakhir terkirim {$dikoreksi}."]
                : ['kode' => 'terkirim', 'label' => 'Terkirim', 'keterangan' => 'Laporan radiologi sama dengan yang ada di SATUSEHAT.'];
        }

        return $statusList;
    }

    /** Kartu kirim: order yang perlu koreksi / perlu dibatalkan (baris terhapus) / belum terkirim. */
    public function periksaPerubahan(KonteksKirim $konteks): ?array
    {
        $orderSemuaList = $this->orderRadiologi($konteks->noKunjungan);
        $jumlahPerKode = array_count_values(array_column($this->statusOrderList($orderSemuaList->pluck('rad_dtl')->all()), 'kode'));
        $jumlahBatal = count($this->orderBatalTerkirim($konteks->noKunjungan,
            $this->indeksKirim($this->nodeSatuSehat($konteks), 'radKirim'), $orderSemuaList));
        $bagianPesanList = array_filter([
            ($jumlahPerKode['perluKoreksi'] ?? 0) > 0 ? "Perlu kirim koreksi: {$jumlahPerKode['perluKoreksi']} order" : '',
            $jumlahBatal > 0 ? "Perlu dibatalkan: {$jumlahBatal} order" : '',
            ($jumlahPerKode['belum'] ?? 0) > 0 ? "{$jumlahPerKode['belum']} order baru belum terkirim" : '',
        ]);

        return $bagianPesanList === [] ? null : ['jumlah' => count($bagianPesanList), 'teks' => implode(' · ', $bagianPesanList)];
    }

    /** Order radiologi UGD ini pernah terkirim ke SATUSEHAT (ada SR/DR di indeks)? Dipakai sebelum Batalkan Order. */
    public function pernahTerkirim(string $noKunjungan, string $nomorDetail): bool
    {
        $jsonKunjunganUgd = OracleLob::readMany('rstxn_ugdhdrs', 'rj_no', [$noKunjungan], 'datadaftarugd_json')[$noKunjungan] ?? '';
        $entriKirimOrderRadiologi = (array) (((json_decode($jsonKunjunganUgd, true) ?: [])['satusehat']['radKirim'] ?? [])["ugd-rad-{$noKunjungan}-{$nomorDetail}"] ?? []);

        return filled($entriKirimOrderRadiologi['sr'] ?? null) || filled($entriKirimOrderRadiologi['dr'] ?? null);
    }

    // ───────────────────────────────────────── bantuan ─────────────────────────────────────────

    /** Key yang disimpan; radImagingStudyIds hanya bila sudah pernah ada (sama dengan kartu lama). */
    private function nilaiSimpan(array $idResourceRadiologiPerKey, ?array $imagingStudyIdList, array $indeksKirimRadiologi): array
    {
        return $idResourceRadiologiPerKey
            + ($imagingStudyIdList === null ? [] : ['radImagingStudyIds' => $imagingStudyIdList])
            + ['radKirim' => $indeksKirimRadiologi];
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
