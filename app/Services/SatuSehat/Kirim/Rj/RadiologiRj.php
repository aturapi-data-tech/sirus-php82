<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 4. Penunjang → ServiceRequest → Observation → DiagnosticReport → ImagingStudy (radiologi)
// │ Jalur       : RJ
// │ Arah data   : rstxn_rjrads (rad_dtl, waktu_entry, tgl_bacaan, hasil_bacaan, radnum_no, rad_upload_pdf_foto,
// │               study_uid) + rsmst_radiologis (rad_desc, loinc_code) — DB, bukan JSON EMR.
// │               Berkas foto/PDF → PACS Orthanc (OrthancTrait::prosesOrthanc) → StudyInstanceUID.
// │ Menunjuk ke : Patient · Encounter · Practitioner (pengirim) · PJ Radiologi (performer SR)
// │ Urutan kirim: sesudah lab
// │ Simpan key  : satusehat.radServiceRequestIds · radObservationIds · radDiagnosticReportIds · radImagingStudyIds
// │               · radKirim (indeks per order `rad-{rjNo}-{radDtl}` → sr/obs/dr/is, lihat PenunjangKirimTrait)
// │ Dipakai oleh: kartu umum (modal SATUSEHAT RJ)
// │ Catatan     : master tanpa LOINC → kode generik 18748-4 (Diagnostic imaging study). ImagingStudy hanya bila
// │               foto sudah diupload DAN radnum_no ada. radImagingStudyIds baru ditulis begitu ada ImagingStudy.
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
use App\Support\PenanggungJawabPenunjang;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Order radiologi RJ. Kiriman ulang MENYUSUL yang bolong lewat indeks `radKirim`:
 *  - order yang bagian wajibnya (sr, dr, + is bila ada foto) sudah ada dilewati tanpa memanggil API;
 *  - record lama (array datar terisi, indeks belum ada) dipulihkan sekali lewat identifier; yang tak ketemu
 *    TIDAK dikirim ulang (POST ulang pasti ditolak duplikat 20002);
 *  - Observation dibuat hanya bersama DiagnosticReport baru (tak ber-identifier → tak bisa dipulihkan).
 * Galat di tengah jalan: id yang sudah terbentuk disimpan dulu, baru galatnya dilempar ke MesinKirim.
 */
class RadiologiRj extends LangkahKirim
{
    use ServiceRequestTrait, DiagnosticReportTrait, ObservationTrait, ImagingStudyTrait, OrthancTrait, PenunjangKirimTrait;

    private const KEY_ID_LIST = ['radServiceRequestIds', 'radObservationIds', 'radDiagnosticReportIds'];

    public function __construct(private SumberDataRj $sumberDataRj) {}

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
        return 'ServiceRequest + DiagnosticReport + ImagingStudy (kalau ada foto).';
    }

    public function keyMilik(): array
    {
        return [...self::KEY_ID_LIST, 'radImagingStudyIds', 'radKirim'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $data = $konteks->dataKunjungan;
        $noKunjungan = $konteks->noKunjungan;
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $ihsPasien = $this->sumberDataRj->ihsPasien($data) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDokter = $this->sumberDataRj->ihsDokter($data) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong.');
        $namaDokter = (string) ($data['drDesc'] ?? '');
        $organizationId = config('satusehat.organization_id');

        // performer ServiceRequest = dokter penanggung jawab unit penunjang. Array kosong bila dr_uuid-nya
        // belum diisi; ServiceRequestTrait lalu memakai dokter pengirim sebagai pengganti.
        $penanggungJawab = PenanggungJawabPenunjang::practitionerRef(PenanggungJawabPenunjang::POLI_RADIOLOGI);
        // Cadangan waktu order yang jam entrinya kosong.
        $waktuKunjungan = $this->sumberDataRj->tanggal((string) ($data['rjDate'] ?? ''), 'Tanggal kunjungan (rj_date)')->toIso8601String();

        $orderList = $this->orderRadiologi($noKunjungan);
        $noRm = $data['regNo'] ?? '';
        $namaPasien = $data['regName'] ?? '';
        if ($orderList->isEmpty()) {
            throw new \DomainException('Tidak ada order radiologi untuk dikirim.');
        }

        $idPerKey = [];
        foreach (self::KEY_ID_LIST as $keyIdList) {
            $idPerKey[$keyIdList] = $konteks->satuSehat($keyIdList, []);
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
        $indeks = $this->indeksKirim($nodeSatuSehat, 'radKirim');
        $pulihkan = $this->perluPulihIndeks($nodeSatuSehat, 'radKirim', ['radServiceRequestIds', 'radDiagnosticReportIds']);

        $orderBaru = 0;           // order yang benar-benar dikirim putaran ini
        $disusul = 0;             // order lama yang bagian bolongnya baru dilengkapi sekarang
        $tuntas = 0;              // order yang memang sudah lengkap — dilewati tanpa memanggil API
        $gagalServiceRequest = 0; // ServiceRequest tak terbentuk → order ini tak bisa dilanjut
        $takTerpetakan = 0;       // record lama yang id-nya tak ketemu saat dipulihkan

        try {
            foreach ($orderList as $order) {
                $nomorDetail = trim((string) ($order->rad_dtl ?? ''));
                $deskripsi = trim((string) ($order->rad_desc ?? 'Pemeriksaan Radiologi'));
                $kunciOrder = "rad-{$noKunjungan}-{$nomorDetail}";
                // Waktu per order: jam order dientri, bacaan = tgl_bacaan; kosong → tanggal kunjungan.
                $jamOrder = trim((string) ($order->waktu_entry ?? ''));
                $waktuOrder = $jamOrder !== ''
                    ? $this->sumberDataRj->tanggal($jamOrder, "Jam entri order radiologi {$nomorDetail}")->toIso8601String()
                    : $waktuKunjungan;
                $waktuBacaan = filled($order->tgl_bacaan ?? null)
                    ? $this->sumberDataRj->tanggal((string) $order->tgl_bacaan, "Tanggal bacaan radiologi {$nomorDetail}")->toIso8601String()
                    : $waktuOrder;

                $kodeLoinc = trim((string) ($order->loinc_code ?? ''));
                $namaLoinc = trim((string) ($order->loinc_display ?? ''));
                if ($kodeLoinc === '') {
                    $kodeLoinc = '18748-4';
                    $namaLoinc = $deskripsi;
                }
                $namaPemeriksaan = $namaLoinc ?: $deskripsi;

                // ImagingStudy hanya relevan kalau fotonya memang sudah ada.
                $berkasFoto = $order->rad_upload_pdf_foto ?? '';
                $nomorRadiologi = $order->radnum_no ?? '';
                $adaFoto = filled($berkasFoto) && filled($nomorRadiologi);
                $bagianWajib = $adaFoto ? ['sr', 'dr', 'is'] : ['sr', 'dr'];

                // Record lama belum punya indeks — pulihkan id yang SUDAH ada di SATUSEHAT lewat identifier.
                if ($pulihkan) {
                    $this->catatKirim($indeks, $kunciOrder, 'sr', $this->cariIdLewatIdentifier('ServiceRequest', $sistemServiceRequest, $kunciOrder));
                    $this->catatKirim($indeks, $kunciOrder, 'dr',
                        $this->cariIdLewatIdentifier('DiagnosticReport', $sistemDiagnosticReport, $kunciOrder)
                        ?? $this->cariIdLewatIdentifier('DiagnosticReport', $sistemDiagnosticReportLama, $kunciOrder));
                    if ($adaFoto) {
                        $uidTersimpan = trim((string) ($order->study_uid ?? '')) ?: $this->uidStudi($kunciOrder);
                        $this->catatKirim($indeks, $kunciOrder, 'is', $this->cariIdLewatIdentifier('ImagingStudy', 'urn:dicom:uid', 'urn:oid:' . $uidTersimpan));
                    }
                }

                if ($this->orderTuntas($indeks, $kunciOrder, $bagianWajib)) {
                    $tuntas++;
                    continue;
                }

                // Record lama yang id-nya TAK berhasil dipetakan — jangan dikirim ulang (pasti ditolak duplikat).
                if ($pulihkan && blank($this->idKirim($indeks, $kunciOrder, 'sr'))) {
                    $takTerpetakan++;
                    continue;
                }

                $sudahAdaSebagian = filled($this->idKirim($indeks, $kunciOrder, 'sr'));

                // 1) ServiceRequest — order radiologi.
                $serviceRequestId = $this->idKirim($indeks, $kunciOrder, 'sr');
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
                    $idPerKey['radServiceRequestIds'][] = $serviceRequestId;
                    $this->catatKirim($indeks, $kunciOrder, 'sr', $serviceRequestId);
                }

                // Bacaan dokter radiologi (HTML) — kosong → teks pengganti (hasil di lampiran PDF).
                $bacaan = $this->teksBacaan((string) ($order->hasil_bacaan ?? ''));

                // 2) DiagnosticReport — pelaporan (hasil = bacaan bila ada, PDF terlampir).
                if (empty($this->idKirim($indeks, $kunciOrder, 'dr'))) {
                    // Observation dibuat DI DALAM cabang ini: DiagnosticReport.result wajib (Rule 10385), tapi
                    // Observation tak ber-identifier — dibuat di luar = observasi yatim tiap kali tombol ditekan.
                    $observationId = $this->idKirim($indeks, $kunciOrder, 'obs');
                    if (empty($observationId)) {
                        $observation = $this->createObservation([
                            'patientId' => $ihsPasien, 'encounterId' => $encounterId, 'performerId' => $ihsDokter,
                            'effectiveDate' => $waktuBacaan,
                            'category' => [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/observation-category', 'code' => 'imaging', 'display' => 'Imaging']]]],
                            'code' => ['system' => 'http://loinc.org', 'code' => $kodeLoinc, 'display' => $namaPemeriksaan],
                            'valueString' => $bacaan !== '' ? $bacaan : 'Lihat hasil pada lampiran radiologi',
                            // Playbook RJ 11.5: bacaan menunjuk order-nya.
                            'basedOn' => ["ServiceRequest/{$serviceRequestId}"],
                            'issued' => $waktuBacaan,   // Observation.issued WAJIB (Rule 10296)
                        ]);
                        $observationId = $observation['id'] ?? null;
                        if (!empty($observationId)) {
                            $idPerKey['radObservationIds'][] = $observationId;
                            $this->catatKirim($indeks, $kunciOrder, 'obs', $observationId);
                        }
                    }

                    $payloadDiagnosticReport = [
                        'identifier' => [['system' => $sistemDiagnosticReport, 'use' => 'official', 'value' => $kunciOrder]],
                        'status' => 'final', 'categoryCode' => 'RAD', 'categoryDisplay' => 'Radiology',
                        'codeSystem' => 'http://loinc.org', 'code' => $kodeLoinc, 'display' => $namaPemeriksaan,
                        'patientId' => $ihsPasien, 'encounterId' => $encounterId,
                        'effectiveDate' => $waktuBacaan, 'issued' => $waktuBacaan,
                        'performer' => ["Practitioner/{$ihsDokter}"], 'basedOn' => [$serviceRequestId],
                    ];
                    if (!empty($observationId)) {
                        $payloadDiagnosticReport['observationIds'] = [$observationId];
                    }
                    if ($bacaan !== '') {
                        $payloadDiagnosticReport['conclusion'] = $bacaan;   // Playbook RJ 11.6: kesan
                    }
                    $diagnosticReport = $this->createDiagnosticReport($payloadDiagnosticReport);
                    if (!empty($diagnosticReport['id'])) {
                        $idPerKey['radDiagnosticReportIds'][] = $diagnosticReport['id'];
                        $this->catatKirim($indeks, $kunciOrder, 'dr', $diagnosticReport['id']);
                    }
                }

                // 3) ImagingStudy — kirim kalau ada file foto/PDF yang sudah diupload.
                if ($adaFoto && empty($this->idKirim($indeks, $kunciOrder, 'is'))) {
                    $modalitas = $this->modalitasDariDeskripsi($deskripsi);
                    $studyUid = $this->prosesOrthanc(
                        'rstxn_rjrads',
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
                        $this->catatKirim($indeks, $kunciOrder, 'is', $imagingStudy['id']);
                    }
                }

                $sudahAdaSebagian ? $disusul++ : $orderBaru++;
            }
        } catch (\Throwable $exception) {
            // Simpan dulu yang sudah TERLANJUR terbentuk di SATUSEHAT (indeks per order ikut) sebelum galat
            // dilempar ke MesinKirim. Kegagalan menyimpan tidak boleh menutupi galat aslinya.
            try {
                $konteks->simpan($this->nilaiSimpan($idPerKey, $imagingStudyIdList, $indeks));
            } catch (\Throwable) {
            }
            throw $exception;
        }

        // Selalu disimpan (indeks juga) — record lama tak perlu dipulihkan lagi.
        $konteks->simpan($this->nilaiSimpan($idPerKey, $imagingStudyIdList, $indeks));

        // Tak ada yang dikerjakan DAN tak ada yang gagal → memang semuanya sudah pernah dikirim.
        if ($orderBaru === 0 && $disusul === 0 && $gagalServiceRequest === 0) {
            return HasilKirim::sudahTerkirim('Radiologi sudah pernah dikirim.');
        }

        if (empty($idPerKey['radServiceRequestIds'])) {
            throw new \DomainException('Tidak ada order radiologi yang bisa dikirim.');
        }

        $jumlahOrder = count($idPerKey['radServiceRequestIds']);
        $jumlahLaporan = count($idPerKey['radDiagnosticReportIds']);
        $jumlahImagingStudy = count($imagingStudyIdList ?? []);
        $catatanImagingStudy = $jumlahImagingStudy > 0 ? ", {$jumlahImagingStudy} ImagingStudy" : ' (ImagingStudy dilewati — belum ada foto)';
        $catatanDisusul = $disusul > 0 ? " — {$disusul} order lama dilengkapi" : '';
        $catatanTuntas = $tuntas > 0 ? ", {$tuntas} sudah lengkap dilewati" : '';
        $catatanGagal = $gagalServiceRequest > 0 ? ", {$gagalServiceRequest} order GAGAL (ServiceRequest tak terbentuk)" : '';
        $catatanTakTerpetakan = $takTerpetakan > 0 ? ", {$takTerpetakan} order lama tak terpetakan (dilewati)" : '';
        $pesan = "Radiologi terkirim: {$jumlahOrder} order, {$jumlahLaporan} laporan"
            . "{$catatanImagingStudy}{$catatanDisusul}{$catatanTuntas}{$catatanGagal}{$catatanTakTerpetakan}.";

        return $gagalServiceRequest > 0 ? HasilKirim::peringatan($pesan) : HasilKirim::sukses($pesan);
    }

    /** Order radiologi yang AKAN dikirim, dari tabel & kolom yang SAMA dengan kirim(). */
    public function teksPratinjauKosong(): string
    {
        return 'Belum ada order radiologi untuk kunjungan ini — Kirim akan ditolak.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $orderList = DB::table('rstxn_rjrads as a')
            ->leftJoin('rsmst_radiologis as m', 'a.rad_id', '=', 'm.rad_id')
            ->where('a.rj_no', $konteks->noKunjungan)
            ->orderBy('a.rad_dtl')
            ->get(['a.rad_dtl as urutan', 'a.rad_id', 'm.rad_desc']);

        $barisList = [];
        foreach ($orderList as $order) {
            $barisList[] = [
                'label' => 'Pemeriksaan ' . $order->urutan,
                'nilai' => (string) ($order->rad_desc ?? '-'),
                'ket' => 'kode ' . ($order->rad_id ?? '-'),
            ];
        }

        return $barisList;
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

    private function orderRadiologi(string $noKunjungan): Collection
    {
        return DB::table('rstxn_rjrads as a')
            ->leftJoin('rsmst_radiologis as m', 'a.rad_id', '=', 'm.rad_id')
            ->where('a.rj_no', $noKunjungan)
            ->select('a.rad_dtl', 'a.rad_id', 'm.rad_desc', 'm.loinc_code', 'm.loinc_display', 'a.radnum_no', 'a.rad_upload_pdf_foto', 'a.study_uid', 'a.hasil_bacaan', 'a.waktu_entry', 'a.tgl_bacaan')
            ->get();
    }

    /** rstxn_rjrads.hasil_bacaan (HTML) → teks satu baris. */
    private function teksBacaan(string $hasilBacaan): string
    {
        $teks = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", $hasilBacaan)), ENT_QUOTES | ENT_HTML5);

        return trim(preg_replace('/\s+/', ' ', $teks) ?? '');
    }

    // ───────────────────────────────────────── bantuan ─────────────────────────────────────────

    /** Key yang disimpan; radImagingStudyIds hanya bila sudah pernah ada (sama dengan kartu lama). */
    private function nilaiSimpan(array $idPerKey, ?array $imagingStudyIdList, array $indeks): array
    {
        return $idPerKey
            + ($imagingStudyIdList === null ? [] : ['radImagingStudyIds' => $imagingStudyIdList])
            + ['radKirim' => $indeks];
    }

    /** Bentuk node `satusehat` yang dibaca alat bantu PenunjangKirimTrait (indeks + array datar). */
    private function nodeSatuSehat(KonteksKirim $konteks): array
    {
        $nodeSatuSehat = [];
        foreach ($this->keyMilik() as $key) {
            $nilai = $konteks->satuSehat($key);
            if ($nilai !== null) {
                $nodeSatuSehat[$key] = $nilai;
            }
        }

        return $nodeSatuSehat;
    }
}
