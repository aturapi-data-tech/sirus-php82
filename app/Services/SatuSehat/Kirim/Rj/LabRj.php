<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 4. Penunjang → ServiceRequest → Specimen → Observation → DiagnosticReport (lab)
// │ Jalur       : RJ
// │ Arah data   : lbtxn_checkuphdrs (ref_no = rj_no, status_rjri RJ, checkup_status <> 'P')
// │               → lbtxn_checkupdtls (lab_result) → lbmst_clabitems (loinc_code, unit_desc, unit_convert)
// │               — DB, bukan JSON EMR. Satu paket = SR + Specimen + DR; tiap item ber-LOINC berhasil = 1 Observation.
// │ Menunjuk ke : Patient · Encounter · Practitioner (pengirim) · PJ Laboratorium (performer SR)
// │ Urutan kirim: sesudah medication-dispense; sebelum radiologi
// │ Simpan key  : satusehat.labServiceRequestIds · labSpecimenIds · labObservationIds · labDiagnosticReportIds
// │               · labKirim (indeks per paket `{rjNo}-{checkupNo}` → sr/sp/obs/dr, lihat PenunjangKirimTrait)
// │ Dipakai oleh: kartu umum (modal SATUSEHAT RJ)
// │ Catatan     : item tanpa LOINC DILEWATI tapi dihitung (pratinjau + pesan). ASUMSI MVP: code panel SR/DR
// │               LOINC generik 26436-6, Specimen darah (SNOMED 119297000) metode puncture.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\DiagnosticReportTrait;
use App\Http\Traits\SATUSEHAT\ObservationTrait;
use App\Http\Traits\SATUSEHAT\PenunjangKirimTrait;
use App\Http\Traits\SATUSEHAT\ServiceRequestTrait;
use App\Http\Traits\SATUSEHAT\SpecimenTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Support\HasilLab;
use App\Support\PenanggungJawabPenunjang;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Hasil lab RJ per paket checkup. Kiriman ulang MENYUSUL yang bolong lewat indeks `labKirim`:
 *  - paket yang SR & DR-nya sudah ada dilewati tanpa memanggil API;
 *  - record lama (array datar terisi, indeks belum ada) dipulihkan sekali lewat identifier;
 *  - paket ber-SR tapi daftar Observation-nya tak diketahui TIDAK dikirim ulang (Observation tak ber-identifier,
 *    kirim ulang = hasil lab ganda di SATUSEHAT).
 * Galat di tengah jalan: id yang sudah terbentuk disimpan dulu, baru galatnya dilempar ke MesinKirim.
 */
class LabRj extends LangkahKirim
{
    use ServiceRequestTrait, SpecimenTrait, ObservationTrait, DiagnosticReportTrait, PenunjangKirimTrait;

    private const KEY_ID_LIST = ['labServiceRequestIds', 'labSpecimenIds', 'labObservationIds', 'labDiagnosticReportIds'];

    public function __construct(private SumberDataRj $sumberDataRj) {}

    public function nama(): string
    {
        return 'lab';
    }

    public function judul(): string
    {
        return 'Penunjang Lab';
    }

    public function keterangan(): string
    {
        return 'ServiceRequest · Specimen · Observation · DiagnosticReport.';
    }

    public function keyMilik(): array
    {
        return [...self::KEY_ID_LIST, 'labKirim'];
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
        $penanggungJawab = PenanggungJawabPenunjang::practitionerRef(PenanggungJawabPenunjang::POLI_LABORATORIUM);

        $paketList = $this->paketSelesai($noKunjungan, false);
        if ($paketList->isEmpty()) {
            throw new \DomainException('Tidak ada hasil lab (paket selesai) untuk dikirim.');
        }

        $idPerKey = [];
        foreach (self::KEY_ID_LIST as $keyIdList) {
            $idPerKey[$keyIdList] = $konteks->satuSehat($keyIdList, []);
        }

        // Indeks per paket — penentu paket mana yang masih bolong. Lihat PenunjangKirimTrait.
        $sistemServiceRequest = "http://sys-ids.kemkes.go.id/servicerequest/{$organizationId}";
        $sistemSpecimen = "http://sys-ids.kemkes.go.id/specimen/{$organizationId}";
        $sistemDiagnosticReport = "http://sys-ids.kemkes.go.id/diagnostic/{$organizationId}/lab";
        // Sebelum RuleNumber 10432 identifier DiagnosticReport TANPA akhiran. Record yang sudah terkirim memakai
        // system lama itu, jadi pemulihan mencoba keduanya — kalau tidak, DR lama tak ketemu lalu dibuatkan DR KEDUA.
        $sistemDiagnosticReportLama = "http://sys-ids.kemkes.go.id/diagnostic/{$organizationId}";
        $nodeSatuSehat = $this->nodeSatuSehat($konteks);
        $indeks = $this->indeksKirim($nodeSatuSehat, 'labKirim');
        $pulihkan = $this->perluPulihIndeks($nodeSatuSehat, 'labKirim', ['labServiceRequestIds', 'labDiagnosticReportIds']);

        $jumlahTanpaLoinc = 0;
        $jumlahObservation = 0;
        $paketBaru = 0;           // paket yang benar-benar dikirim putaran ini
        $disusul = 0;             // paket lama yang bagian bolongnya baru dilengkapi sekarang
        $tuntas = 0;              // paket yang memang sudah lengkap — dilewati tanpa memanggil API
        $gagalServiceRequest = 0; // ServiceRequest tak terbentuk → paket ini tak bisa dilanjut
        $takTerpetakan = 0;       // paket yang daftar Observation-nya tak bisa dipulihkan (pencarian gagal)

        try {
            foreach ($paketList as $paket) {
                $nomorPaket = trim((string) $paket->checkup_no);
                $waktu = $this->sumberDataRj->tanggal((string) ($paket->checkup_date ?? ($data['rjDate'] ?? '')), "Tanggal pemeriksaan lab paket {$nomorPaket}")->toIso8601String();

                $itemList = $this->itemPaket($paket->checkup_no);
                $itemBerLoincList = $itemList->filter(fn($itemLab) => trim((string) ($itemLab->loinc_code ?? '')) !== '');
                $jumlahTanpaLoinc += $itemList->count() - $itemBerLoincList->count();
                if ($itemBerLoincList->isEmpty()) {
                    continue;   // paket ini tak punya item ber-LOINC
                }

                $kunciOrder = "{$noKunjungan}-{$nomorPaket}";

                // Record lama belum punya indeks — pulihkan id yang SUDAH ada di SATUSEHAT lewat identifier.
                if ($pulihkan) {
                    $this->catatKirim($indeks, $kunciOrder, 'sr', $this->cariIdLewatIdentifier('ServiceRequest', $sistemServiceRequest, $kunciOrder));
                    $this->catatKirim($indeks, $kunciOrder, 'sp', $this->cariIdLewatIdentifier('Specimen', $sistemSpecimen, $kunciOrder));
                    $this->catatKirim($indeks, $kunciOrder, 'dr',
                        $this->cariIdLewatIdentifier('DiagnosticReport', $sistemDiagnosticReport, $kunciOrder)
                        ?? $this->cariIdLewatIdentifier('DiagnosticReport', $sistemDiagnosticReportLama, $kunciOrder));
                }

                if ($this->orderTuntas($indeks, $kunciOrder, ['sr', 'dr'])) {
                    $tuntas++;
                    continue;
                }

                $serviceRequestTersimpan = $this->idKirim($indeks, $kunciOrder, 'sr');
                $observationTersimpanList = $this->daftarIdKirim($indeks, $kunciOrder, 'obs');
                // PETA PER ITEM paket ini: clabitem_id → id Observation. Hanya item yang belum ada di peta yang dikirim.
                $observationPerItem = (array) ($indeks[$kunciOrder]['obsPerItem'] ?? []);

                // SR sudah ada tapi Observation-nya tak tercatat (gagal sebelum peta ada / respons hilang):
                // pulihkan dari SATUSEHAT lewat based-on, jangan kirim ulang buta (menggandakan hasil lab).
                if (filled($serviceRequestTersimpan) && empty($observationTersimpanList) && $observationPerItem === []) {
                    $observationPerItem = $this->pulihkanObservationPaket($serviceRequestTersimpan, $itemBerLoincList);
                    if ($observationPerItem === null) {
                        $takTerpetakan++;
                        continue;
                    }
                    $indeks[$kunciOrder]['obsPerItem'] = $observationPerItem;
                }

                $sudahAdaSebagian = filled($serviceRequestTersimpan);

                // 1) ServiceRequest (order) — code panel LOINC generik.
                $serviceRequestId = $serviceRequestTersimpan;
                if (empty($serviceRequestId)) {
                    $serviceRequest = $this->postServiceRequest([
                        'identifier' => ['system' => $sistemServiceRequest, 'value' => $kunciOrder],
                        'status' => 'active', 'intent' => 'original-order', 'priority' => 'routine',
                        'category' => ['system' => 'http://snomed.info/sct', 'code' => '108252007', 'display' => 'Laboratory procedure'],
                        'code' => ['system' => 'http://loinc.org', 'code' => '26436-6', 'display' => 'Laboratory studies'],
                        'subject' => "Patient/{$ihsPasien}", 'encounter' => "Encounter/{$encounterId}",
                        'occurrenceDateTime' => $waktu, 'authoredOn' => $waktu,
                        'requester' => "Practitioner/{$ihsDokter}", 'requesterDisplay' => $namaDokter,
                        'performer' => $penanggungJawab['reference'] ?? null,
                        'performerDisplay' => $penanggungJawab['display'] ?? null,
                    ]);
                    $serviceRequestId = $serviceRequest['id'] ?? null;
                    if (empty($serviceRequestId)) {
                        $gagalServiceRequest++;
                        continue;
                    }
                    $idPerKey['labServiceRequestIds'][] = $serviceRequestId;
                    $this->catatKirim($indeks, $kunciOrder, 'sr', $serviceRequestId);
                }

                // 2) Specimen — darah, venipuncture.
                $specimenId = $this->idKirim($indeks, $kunciOrder, 'sp');
                if (empty($specimenId)) {
                    $specimen = $this->postSpecimen([
                        'identifier' => ['system' => $sistemSpecimen, 'value' => $kunciOrder, 'assigner' => "Organization/{$organizationId}"],
                        'status' => 'available', 'subject' => "Patient/{$ihsPasien}",
                        'type' => ['system' => 'http://snomed.info/sct', 'code' => '119297000', 'display' => 'Blood specimen'],
                        'collection' => ['collectedDateTime' => $waktu, 'method' => ['system' => 'http://snomed.info/sct', 'code' => '129300006', 'display' => 'Puncture - action']],
                        'receivedTime' => $waktu, 'request' => ["ServiceRequest/{$serviceRequestId}"],
                    ]);
                    $specimenId = $specimen['id'] ?? null;
                    if (!empty($specimenId)) {
                        $idPerKey['labSpecimenIds'][] = $specimenId;
                        $this->catatKirim($indeks, $kunciOrder, 'sp', $specimenId);
                    }
                }

                // 3) Observation per item ber-LOINC, lewat peta per item: yang sudah terbentuk dilewati.
                //    Data lama (daftar 'obs' tanpa peta) = dianggap lengkap, tidak dikirim ulang.
                $observationPaketList = $observationTersimpanList;
                if (empty($observationPaketList) || $observationPerItem !== []) {
                    foreach ($itemBerLoincList as $itemLab) {
                        $hasilPemeriksaan = trim((string) ($itemLab->lab_result ?? ''));
                        $kunciItem = (string) $itemLab->clabitem_id;
                        if ($hasilPemeriksaan === '' || isset($observationPerItem[$kunciItem])) {
                            continue;
                        }
                        $observation = $this->createObservation($this->payloadObservation(
                            $itemLab, $hasilPemeriksaan, $ihsPasien, $encounterId, $ihsDokter, $waktu, $serviceRequestId, $specimenId
                        ));
                        if (!empty($observation['id'])) {
                            $observationPerItem[$kunciItem] = $observation['id'];
                            // Dicatat SEGERA ke indeks: galat di item berikutnya tetap menyimpan yang ini.
                            $indeks[$kunciOrder]['obsPerItem'] = $observationPerItem;
                            $idPerKey['labObservationIds'][] = $observation['id'];
                            $jumlahObservation++;
                        }
                    }
                    $observationPaketList = array_values($observationPerItem);
                }

                if (empty($observationPaketList)) {
                    continue;
                }
                $this->catatKirim($indeks, $kunciOrder, 'obs', $observationPaketList);

                // 4) DiagnosticReport — merangkum paket.
                if (empty($this->idKirim($indeks, $kunciOrder, 'dr'))) {
                    $diagnosticReport = $this->createDiagnosticReport([
                        'identifier' => [['system' => $sistemDiagnosticReport, 'use' => 'official', 'value' => $kunciOrder]],
                        'status' => 'final', 'categoryCode' => 'LAB', 'categoryDisplay' => 'Laboratory',
                        'codeSystem' => 'http://loinc.org', 'code' => '26436-6', 'display' => 'Laboratory studies',
                        'patientId' => $ihsPasien, 'encounterId' => $encounterId,
                        'effectiveDate' => $waktu, 'issued' => $waktu,
                        'performer' => ["Practitioner/{$ihsDokter}"],
                        'specimen' => $specimenId ? ["Specimen/{$specimenId}"] : [],
                        'observationIds' => $observationPaketList, 'basedOn' => [$serviceRequestId],
                    ]);
                    if (!empty($diagnosticReport['id'])) {
                        $idPerKey['labDiagnosticReportIds'][] = $diagnosticReport['id'];
                        $this->catatKirim($indeks, $kunciOrder, 'dr', $diagnosticReport['id']);
                    }
                }

                $sudahAdaSebagian ? $disusul++ : $paketBaru++;
            }
        } catch (\Throwable $exception) {
            // Simpan dulu yang sudah TERLANJUR terbentuk di SATUSEHAT sebelum galat dilempar ke MesinKirim —
            // tanpa ini id-nya hangus dan percobaan berikutnya menumpuk resource yatim. Kegagalan menyimpan
            // tidak boleh menutupi galat aslinya.
            try {
                $konteks->simpan($idPerKey + ['labKirim' => $indeks]);
            } catch (\Throwable) {
            }
            throw $exception;
        }

        // Selalu disimpan (indeks juga) — record lama tak perlu dipulihkan lagi.
        $konteks->simpan($idPerKey + ['labKirim' => $indeks]);

        if ($paketBaru === 0 && $disusul === 0 && $gagalServiceRequest === 0) {
            if ($takTerpetakan > 0) {
                // Pencarian Observation lama gagal (jaringan/SATUSEHAT) — antrean/petugas mencoba lagi.
                return HasilKirim::gagalSementara("{$takTerpetakan} paket lab belum bisa dilanjutkan: daftar observasi lama gagal dicari di SATUSEHAT — coba kirim lagi.");
            }
            if ($tuntas === 0 && $jumlahTanpaLoinc > 0) {
                throw new \DomainException("Gagal: {$jumlahTanpaLoinc} item lab belum punya kode LOINC di Master Lab.");
            }

            // Tak ada yang dikerjakan DAN tak ada yang gagal → memang semuanya sudah pernah dikirim.
            return HasilKirim::sudahTerkirim('Lab sudah pernah dikirim.');
        }

        if (empty($idPerKey['labDiagnosticReportIds'])) {
            throw new \DomainException($jumlahTanpaLoinc > 0
                ? "Gagal: {$jumlahTanpaLoinc} item lab belum punya kode LOINC di Master Lab."
                : 'Tidak ada hasil lab yang bisa dikirim.');
        }

        $jumlahLaporan = count($idPerKey['labDiagnosticReportIds']);
        $catatanTanpaLoinc = $jumlahTanpaLoinc > 0 ? " ({$jumlahTanpaLoinc} item tanpa LOINC dilewati)" : '';
        $catatanDisusul = $disusul > 0 ? " — {$disusul} paket lama dilengkapi" : '';
        $catatanTuntas = $tuntas > 0 ? ", {$tuntas} sudah lengkap dilewati" : '';
        $catatanGagal = $gagalServiceRequest > 0 ? ", {$gagalServiceRequest} paket GAGAL (ServiceRequest tak terbentuk)" : '';
        $catatanTakTerpetakan = $takTerpetakan > 0 ? ", {$takTerpetakan} paket ditunda (daftar observasi lama gagal dicari — kirim lagi)" : '';
        $pesan = "Lab terkirim: {$jumlahLaporan} laporan, {$jumlahObservation} observasi"
            . "{$catatanTanpaLoinc}{$catatanDisusul}{$catatanTuntas}{$catatanGagal}{$catatanTakTerpetakan}.";

        if ($takTerpetakan > 0) {
            return HasilKirim::gagalSementara($pesan);
        }

        return $gagalServiceRequest > 0 ? HasilKirim::peringatan($pesan) : HasilKirim::sukses($pesan);
    }

    /**
     * Observation paket yang SUDAH ada di SATUSEHAT (dicari lewat based-on ServiceRequest), dipetakan ke
     * clabitem_id lewat kode LOINC. null = pencarian gagal → paket ditunda, bukan dikirim ulang buta.
     *
     * @return array<string, string>|null
     */
    private function pulihkanObservationPaket(string $serviceRequestId, Collection $itemBerLoincList): ?array
    {
        try {
            $bundle = $this->makeRequest('get', '/Observation?based-on=' . rawurlencode("ServiceRequest/{$serviceRequestId}"));
        } catch (\Throwable) {
            return null;
        }
        // Jawaban yang bukan Bundle utuh = anggap pencarian gagal (lebih aman ditunda daripada kirim ganda).
        if (($bundle['resourceType'] ?? '') !== 'Bundle' || !is_array($bundle['entry'] ?? [])) {
            return null;
        }
        $idPerLoinc = [];
        foreach ($bundle['entry'] ?? [] as $entri) {
            $observation = $entri['resource'] ?? [];
            foreach ($observation['code']['coding'] ?? [] as $coding) {
                if (!empty($observation['id']) && !empty($coding['code'])) {
                    $idPerLoinc[(string) $coding['code']] = (string) $observation['id'];
                }
            }
        }
        $observationPerItem = [];
        foreach ($itemBerLoincList as $itemLab) {
            $idObservation = $idPerLoinc[trim((string) $itemLab->loinc_code)] ?? null;
            if ($idObservation !== null) {
                $observationPerItem[(string) $itemLab->clabitem_id] = $idObservation;
            }
        }

        return $observationPerItem;
    }

    /**
     * Paket yang AKAN dikirim, kriteria SAMA dengan kirim(). Item tanpa LOINC ikut dihitung karena kirim()
     * melewatinya — itu yang perlu dilihat petugas sebelum menekan tombol.
     */
    public function teksPratinjauKosong(): string
    {
        return 'Belum ada paket lab selesai (checkup_status masih P) — Kirim akan ditolak.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $barisList = [];
        foreach ($this->paketSelesai($konteks->noKunjungan, true) as $paket) {
            $itemList = $this->itemPaket($paket->checkup_no);
            $jumlahBerLoinc = $itemList->filter(fn($itemLab) => trim((string) ($itemLab->loinc_code ?? '')) !== '')->count();
            $jumlahTanpaLoinc = $itemList->count() - $jumlahBerLoinc;
            $barisList[] = [
                'label' => 'Paket ' . $paket->checkup_no,
                'nilai' => $jumlahBerLoinc . ' pemeriksaan ber-LOINC',
                'ket' => trim(($paket->checkup_date ?? '') . ($jumlahTanpaLoinc > 0 ? " · {$jumlahTanpaLoinc} item tanpa LOINC DILEWATI" : '')),
            ];
        }

        return $barisList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahLaporan = count($konteks->satuSehat('labDiagnosticReportIds', []));

        return new KeadaanKartu(
            terkirim: $jumlahLaporan > 0,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $jumlahLaporan > 0 ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahLaporan > 0 ? [KeadaanKartu::catatan("{$jumlahLaporan} laporan terkirim", 'sukses')] : [],
        );
    }

    // ───────────────────────────────────────── data lab ─────────────────────────────────────────

    /** Paket checkup lab internal RJ yang SUDAH ada hasilnya (checkup_status <> 'P'). */
    private function paketSelesai(string $noKunjungan, bool $urutNomor): Collection
    {
        $query = DB::table('lbtxn_checkuphdrs')
            ->where('ref_no', $noKunjungan)
            ->where('status_rjri', 'RJ')
            ->where('checkup_status', '<>', 'P');
        if ($urutNomor) {
            $query->orderBy('checkup_no');   // pratinjau berurutan; kirim memakai urutan bawaan seperti kartu lama
        }

        return $query->get(['checkup_no', 'checkup_date']);
    }

    /** Item hasil satu paket (kecuali yang disembunyikan & group header). */
    private function itemPaket(mixed $nomorPaket): Collection
    {
        return DB::table('lbtxn_checkupdtls as b')
            ->join('lbmst_clabitems as d', 'b.clabitem_id', '=', 'd.clabitem_id')
            ->where('b.checkup_no', $nomorPaket)
            ->whereRaw("nvl(d.hidden_status,'N') = 'N'")
            ->whereRaw("nvl(d.is_group,'N') <> 'Y'")
            ->get(['b.clabitem_id', 'd.clabitem_desc', 'd.loinc_code', 'd.loinc_display', 'd.unit_desc', 'd.unit_convert', 'd.lowhigh_status', 'b.lab_result']);
    }

    // ───────────────────────────────────────── payload ─────────────────────────────────────────

    private function payloadObservation(object $itemLab, string $hasilPemeriksaan, string $ihsPasien, string $encounterId,
        string $ihsDokter, string $waktu, string $serviceRequestId, ?string $specimenId): array
    {
        $payload = [
            'patientId' => $ihsPasien, 'encounterId' => $encounterId, 'performerId' => $ihsDokter,
            'effectiveDate' => $waktu,
            'category' => [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/observation-category', 'code' => 'laboratory', 'display' => 'Laboratory']]]],
            'code' => ['system' => 'http://loinc.org', 'code' => trim((string) $itemLab->loinc_code), 'display' => $itemLab->loinc_display ?: $itemLab->clabitem_desc],
            // Playbook RJ 10.4: hasil menunjuk order & spesimennya.
            'basedOn' => ["ServiceRequest/{$serviceRequestId}"],
            'specimen' => $specimenId ? "Specimen/{$specimenId}" : null,
            'issued' => $waktu,   // Observation.issued WAJIB (Rule 10296)
        ];
        // Nilai yang dikirim = hasil × unit_convert, sama dengan yang dibaca dokter di layar.
        $nilaiKirim = HasilLab::nilaiKirim($hasilPemeriksaan, $itemLab->unit_convert ?? null, $itemLab->lowhigh_status ?? null);
        if ($nilaiKirim !== null) {
            $satuan = trim((string) ($itemLab->unit_desc ?? '')) ?: '1';
            $payload['valueQuantity'] = ['value' => $nilaiKirim, 'unit' => $satuan, 'system' => 'http://unitsofmeasure.org', 'code' => $satuan];
        } else {
            $payload['valueString'] = $hasilPemeriksaan;
        }

        return $payload;
    }

    // ───────────────────────────────────────── bantuan ─────────────────────────────────────────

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
