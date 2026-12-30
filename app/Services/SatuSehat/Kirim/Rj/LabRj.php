<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 4. Penunjang → ServiceRequest → Specimen → Observation → DiagnosticReport (lab)
// │ Jalur       : RJ
// │ Arah data   : lbtxn_checkuphdrs (ref_no = rj_no, status_rjri RJ, checkup_status P/C/H)
// │               → lbtxn_checkupdtls (lab_result) → lbmst_clabitems (loinc_code, unit_desc, unit_convert)
// │               — DB, bukan JSON EMR. Satu paket = SR + Specimen + DR; tiap item ber-LOINC berhasil = 1 Observation.
// │ Menunjuk ke : Patient · Encounter · Practitioner (pengirim) · PJ Laboratorium (performer SR)
// │               · validator hasil lbtxn_checkuphdrs.ttd_validasi_kode (performer Observation, cadangan dokter poli)
// │               · dokter PJ paket dr_penanggung_jawab_id (TTD-E; belum → dokter aktif pertama Poli Lab):
// │                 performer ServiceRequest & DiagnosticReport
// │ Urutan kirim: sesudah medication-dispense; sebelum radiologi
// │ Simpan key  : satusehat.labServiceRequestIds · labSpecimenIds · labObservationIds · labDiagnosticReportIds
// │               · labKirim (indeks per paket `{rjNo}-{checkupNo}` → sr/sp/obs/dr, lihat PenunjangKirimTrait)
// │ Dipakai oleh: kartu umum (modal SATUSEHAT RJ)
// │ Catatan     : item tanpa LOINC DILEWATI tapi dihitung (pratinjau + pesan). ASUMSI MVP: code panel SR/DR
// │               LOINC generik 26436-6. Specimen: SATU PER JENIS per paket, jenis dari master item
// │               lbmst_clabitems.spesimen_kode (kosong → darah 119297000, lihat App\Support\Terminologi\D01SpecimenJenisLab);
// │               Observation menunjuk Specimen jenisnya.
// │               Indeks: labKirim.{paket}.spPerJenis {kodeSnomed → id}; 'sp' lama = darah.
// │               Hasil hanya dari paket H (sudah TTD-E). KOREKSI: indeks obsSidik {clabitem_id → sidik isi}; paket terkirim yang
// │               berubah sesudah Buka Kunci / Batal Transaksi → TTD-E ulang → Observation berubah PUT 'corrected', item
// │               baru POST, item hilang 'entered-in-error' (obsBatal), DR PUT 'corrected'. Diterima staging 2026-12-19.
// │               Ganti Dokter PJ saat TTD-E ulang (pjSidik) → DR PUT 'corrected' walau nilai sama; SR & Obs tetap.
// │               BATAL (F) sesudah terkirim: SR 'revoked', DR/Observation/Specimen 'entered-in-error' (dibatalkan).
// │ Dua tahap   : (2026-12-30, pola radiologi) order dibuat (P/C) → ServiceRequest saja + penanda labKirim.{paket}.menungguHasil;
// │               TTD-E (H) → Specimen, Observation, DiagnosticReport ke SR yang sama. performer SR saat order = dokter
// │               aktif pertama Poli Lab (Dokter PJ baru dipilih saat TTD-E); SR tidak dikoreksi sesudahnya.
// │ Manual saja : (keputusan user 2026-12-30, pola diagnosa) mencabut (paket F) dan mengoreksi yang sudah terkirim HANYA lewat
// │               kirim manual (KonteksKirim::kirimManual: Kirim, Kirim Semua, Monitoring). Antrean hanya mengirim yang baru
// │               & melengkapi yang terputus; sisanya dicatat "menunggu Kirim manual", kartu tetap kuning.
// └─────────────────────────────────────────────────────────────────────────

use App\Support\IhsPetugas;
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
use App\Support\OracleLob;
use App\Support\Terminologi\D01SpecimenJenisLab;
use App\Support\Terminologi\D02ObservationSatuanLab;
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
        return 'Permintaan, spesimen, hasil per item, dan laporan lab.';
    }

    /** Ber-sidik per item + Dokter PJ (koreksi = PUT 'corrected'); kartu kuning menghitung paket yang akan dikirim/dikoreksi. */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return [...self::KEY_ID_LIST, 'labKirim'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $dataKunjunganRj = $konteks->dataKunjungan;
        $noKunjungan = $konteks->noKunjungan;

        // performer ServiceRequest = dokter penanggung jawab unit penunjang. Array kosong bila dr_uuid-nya
        // belum diisi; ServiceRequestTrait lalu memakai dokter pengirim sebagai pengganti.

        // Order dikirim begitu dibuat (P/C → ServiceRequest saja); hasil menyusul sesudah TTD-E (H), draf tak boleh terkirim.
        // Paket H didahulukan supaya order baru yang ditolak tidak menahan hasil yang sudah sah.
        $paketList = $this->paketLab($noKunjungan, false)
            ->sortBy(fn($paket) => (string) $paket->checkup_status === 'H' ? 0 : 1)->values();
        $nodeSatuSehat = $this->nodeSatuSehat($konteks);
        $indeksKirimLab = $this->indeksKirim($nodeSatuSehat, 'labKirim');
        // Paket yang DIBATALKAN (F) sesudah terkirim — laporannya dicabut dari SATUSEHAT.
        $paketBatalList = $this->paketBatalTerkirim($noKunjungan, $indeksKirimLab);
        // Antrean tidak pernah mencabut: paket batal hanya dihitung, menunggu Kirim manual.
        $hanyaOtomatis = !$konteks->kirimManual && !$this->modePeriksaPerubahan;
        $jumlahMenungguBatal = $hanyaOtomatis ? count($paketBatalList) : 0;
        if ($hanyaOtomatis) {
            $paketBatalList = [];
        }
        if ($jumlahMenungguBatal > 0 && $paketList->every(fn($paket) => $this->itemPaket($paket->checkup_no)->isEmpty())) {
            return HasilKirim::sudahTerkirim('Tidak ada paket lab baru.' . $this->catatanMenungguKirimManual($jumlahMenungguBatal, 0, 'paket lab'));
        }
        if ($paketList->isEmpty() && $paketBatalList === []
            && collect($indeksKirimLab)->contains(fn($entriKirimPaketLab) => !empty(((array) $entriKirimPaketLab)['dibatalkan']))) {
            return HasilKirim::sudahTerkirim('Paket lab kunjungan ini sudah dibatalkan di SATUSEHAT.');
        }
        // Bisa terjadi bila order dibatalkan sebelum antreannya sempat jalan, atau sisanya hanya lab luar — bukan kekurangan
        // data. Diperiksa SEBELUM syarat Encounter/IHS supaya kunjungan tanpa Encounter tidak tercatat gagal.
        if ($paketBatalList === [] && ($paketList->isEmpty() || (empty($konteks->satuSehat('labServiceRequestIds', []))
            && $paketList->every(fn($paket) => $this->itemPaket($paket->checkup_no)->isEmpty())))) {
            return HasilKirim::dilewati('Tidak ada order lab internal untuk dikirim.');
        }

        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $ihsPasien = $this->sumberDataRj->ihsPasien($dataKunjunganRj) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDokter = $this->sumberDataRj->ihsDokter($dataKunjunganRj) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong.');
        $namaDokter = (string) ($dataKunjunganRj['drDesc'] ?? '');
        $organizationId = config('satusehat.organization_id');

        $idResourceLabPerKey = [];
        foreach (self::KEY_ID_LIST as $keyIdList) {
            $idResourceLabPerKey[$keyIdList] = $konteks->satuSehat($keyIdList, []);
        }

        // Indeks per paket — penentu paket mana yang masih bolong. Lihat PenunjangKirimTrait.
        $sistemServiceRequest = "http://sys-ids.kemkes.go.id/servicerequest/{$organizationId}";
        $sistemSpecimen = "http://sys-ids.kemkes.go.id/specimen/{$organizationId}";
        $sistemDiagnosticReport = "http://sys-ids.kemkes.go.id/diagnostic/{$organizationId}/lab";
        // Sebelum RuleNumber 10432 identifier DiagnosticReport TANPA akhiran. Record yang sudah terkirim memakai
        // system lama itu, jadi pemulihan mencoba keduanya — kalau tidak, DR lama tak ketemu lalu dibuatkan DR KEDUA.
        $sistemDiagnosticReportLama = "http://sys-ids.kemkes.go.id/diagnostic/{$organizationId}";
        $pulihkan = $this->perluPulihIndeks($nodeSatuSehat, 'labKirim', ['labServiceRequestIds', 'labDiagnosticReportIds']);

        $jumlahTanpaLoinc = 0;
        $jumlahObservation = 0;
        $paketBaru = 0;           // paket yang benar-benar dikirim putaran ini
        $jumlahDisusul = 0;             // paket lama yang bagian bolongnya baru dilengkapi sekarang
        $jumlahTuntas = 0;              // paket yang memang sudah lengkap — dilewati tanpa memanggil API
        $gagalServiceRequest = 0; // ServiceRequest tak terbentuk → paket ini tak bisa dilanjut
        $takTerpetakan = 0;       // paket yang daftar Observation-nya tak bisa dipulihkan (pencarian gagal)
        $dikoreksi = 0;           // paket terkirim yang isinya berubah (Buka Kunci / Batal Transaksi → TTD-E ulang) → PUT
        $jumlahMenungguHasil = 0;       // paket yang ordernya sudah di SATUSEHAT tapi hasilnya belum TTD-E
        $jumlahMenungguKoreksi = 0;         // paket terkirim yang isinya berubah, ditemukan antrean → menunggu Kirim manual
        $jumlahObservationDikoreksi = 0;
        $jumlahObservationDibatalkan = 0;
        $dibatalkan = 0;
        $jumlahPenanggungJawabBerganti = 0;          // paket F yang laporannya dicabut dari SATUSEHAT putaran ini
        // Mode periksa perubahan (kartu kuning): paket yang AKAN dikirim/dikoreksi/dibatalkan hanya dihitung, tanpa HTTP.
        $jumlahPaketBaruPeriksa = 0;
        $jumlahPaketBerubahPeriksa = 0;
        if ($this->modePeriksaPerubahan && $pulihkan) {
            throw new \RuntimeException('Indeks kirim lab lama perlu dipulihkan lewat SATUSEHAT — tidak bisa diperiksa tanpa HTTP.');
        }
        if ($this->modePeriksaPerubahan) {
            $jumlahPaketBerubahPeriksa += count($paketBatalList);
            $paketBatalList = [];
        }

        try {
            // 0) Pembatalan: SR → revoked; DR, Observation, Specimen → entered-in-error. Tiap id yang selesai dicatat
            //    (batalSelesai) supaya percobaan ulang sesudah galat tidak mengulang dari awal.
            foreach ($paketBatalList as $kunciOrder) {
                $entriKirimPaketLab = (array) $indeksKirimLab[$kunciOrder];
                $resourceLabBatalList = [];
                if (filled($entriKirimPaketLab['dr'] ?? null)) {
                    $resourceLabBatalList[] = ['DiagnosticReport', (string) $entriKirimPaketLab['dr'], 'entered-in-error'];
                }
                $observationList = array_unique(array_merge(array_values((array) ($entriKirimPaketLab['obsPerItem'] ?? [])), (array) ($entriKirimPaketLab['obs'] ?? [])));
                foreach ($observationList as $idObservation) {
                    $resourceLabBatalList[] = ['Observation', (string) $idObservation, 'entered-in-error'];
                }
                $specimenList = array_unique(array_filter(array_merge(array_values((array) ($entriKirimPaketLab['spPerJenis'] ?? [])), [(string) ($entriKirimPaketLab['sp'] ?? '')])));
                foreach ($specimenList as $idSpecimen) {
                    $resourceLabBatalList[] = ['Specimen', (string) $idSpecimen, 'entered-in-error'];
                }
                if (filled($entriKirimPaketLab['sr'] ?? null)) {
                    $resourceLabBatalList[] = ['ServiceRequest', (string) $entriKirimPaketLab['sr'], 'revoked'];
                }
                foreach ($resourceLabBatalList as [$resource, $idSatuSehat, $statusBaru]) {
                    if (in_array("{$resource}/{$idSatuSehat}", (array) ($indeksKirimLab[$kunciOrder]['batalSelesai'] ?? []), true)) {
                        continue;
                    }
                    $this->ubahStatusResource($resource, $idSatuSehat, $statusBaru);
                    $indeksKirimLab[$kunciOrder]['batalSelesai'][] = "{$resource}/{$idSatuSehat}";
                }
                $indeksKirimLab[$kunciOrder]['dibatalkan'] = now()->format('d/m/Y H:i:s');
                // Id yang dicabut dikeluarkan dari daftar id kunjungan (dipakai hitungan Capaian); jejaknya tetap di indeks.
                $idDicabutList = array_map(fn($resourceLabBatal) => $resourceLabBatal[1], $resourceLabBatalList);
                foreach (self::KEY_ID_LIST as $keyIdList) {
                    $idResourceLabPerKey[$keyIdList] = array_values(array_diff((array) ($idResourceLabPerKey[$keyIdList] ?? []), $idDicabutList));
                }
                $dibatalkan++;
            }

            foreach ($paketList as $paket) {
                $nomorPaket = trim((string) $paket->checkup_no);
                $waktuPemeriksaanLab = $this->sumberDataRj->tanggal((string) ($paket->checkup_date ?? ($dataKunjunganRj['rjDate'] ?? '')), "Tanggal pemeriksaan lab paket {$nomorPaket}")->toIso8601String();

                $itemList = $this->itemPaket($paket->checkup_no);
                // performer hasil = petugas yang memvalidasi (TTD Simpan Hasil); belum TTD / belum ber-IHS → dokter poli.
                $ihsPelaksana = IhsPetugas::dariKodeUser((string) ($paket->ttd_validasi_kode ?? '')) ?: $ihsDokter;
                // Dokter penanggung jawab paket (TTD-E; belum dipilih → dokter aktif pertama Poli Laboratorium):
                // performer ServiceRequest & DiagnosticReport. dr_uuid kosong → SR tanpa performer, DR → pelaksana.
                $dokterPenanggungJawab = PenanggungJawabPenunjang::dokterPaketLab($nomorPaket);
                $ihsPenanggungJawab = trim((string) ($dokterPenanggungJawab->dr_uuid ?? ''));
                $penanggungJawab = $ihsPenanggungJawab === '' ? []
                    : ['reference' => "Practitioner/{$ihsPenanggungJawab}", 'display' => (string) ($dokterPenanggungJawab->dr_name ?? '')];
                $itemBerLoincList = $itemList->filter(fn($itemLab) => trim((string) ($itemLab->loinc_code ?? '')) !== '');
                $jumlahTanpaLoinc += $itemList->count() - $itemBerLoincList->count();
                if ($itemBerLoincList->isEmpty()) {
                    continue;   // paket ini tak punya item ber-LOINC
                }

                $kunciOrder = "{$noKunjungan}-{$nomorPaket}";

                // Record lama belum punya indeks — pulihkan id yang SUDAH ada di SATUSEHAT lewat identifier.
                if ($pulihkan) {
                    $this->catatKirim($indeksKirimLab, $kunciOrder, 'sr', $this->cariIdLewatIdentifier('ServiceRequest', $sistemServiceRequest, $kunciOrder));
                    $this->catatKirim($indeksKirimLab, $kunciOrder, 'sp', $this->cariIdLewatIdentifier('Specimen', $sistemSpecimen, $kunciOrder));
                    $this->catatKirim($indeksKirimLab, $kunciOrder, 'dr',
                        $this->cariIdLewatIdentifier('DiagnosticReport', $sistemDiagnosticReport, $kunciOrder)
                        ?? $this->cariIdLewatIdentifier('DiagnosticReport', $sistemDiagnosticReportLama, $kunciOrder));
                }

                // Belum TTD-E (atau dibuka kuncinya) & ordernya sudah ada → tak ada yang dikirim. Sidik JANGAN disentuh:
                // hasil yang berubah harus tetap terbaca sebagai koreksi sesudah TTD-E ulang.
                $sudahTtd = (string) $paket->checkup_status === 'H';
                if (!$sudahTtd && (filled($this->idKirim($indeksKirimLab, $kunciOrder, 'sr')) || filled($this->idKirim($indeksKirimLab, $kunciOrder, 'dr')))) {
                    $jumlahMenungguHasil++;
                    continue;
                }

                // Item yang dikirim = item ber-LOINC yang hasilnya terisi; kunci = clabitem_id (stabil antar-kiriman).
                $itemKirimPerKunci = [];
                foreach ($itemBerLoincList as $itemLab) {
                    if (trim((string) ($itemLab->lab_result ?? '')) !== '') {
                        $itemKirimPerKunci[(string) $itemLab->clabitem_id] = $itemLab;
                    }
                }
                $sidikSekarang = array_map(fn($itemLab) => $this->sidik($this->isiSidikItem($itemLab)), $itemKirimPerKunci);
                $sidikObservationLabTerkirim = isset($indeksKirimLab[$kunciOrder]['obsSidik']) ? (array) $indeksKirimLab[$kunciOrder]['obsSidik'] : null;
                // Dokter PJ ikut disidik di tingkat paket: ganti PJ saat TTD-E ulang → DR dikoreksi walau nilai sama.
                $sidikPenanggungJawab = $this->sidikPenanggungJawab($dokterPenanggungJawab);
                $sidikPenanggungJawabLama = $indeksKirimLab[$kunciOrder]['pjSidik'] ?? null;
                $penanggungJawabBerganti = $sidikPenanggungJawabLama !== null && $sidikPenanggungJawabLama !== $sidikPenanggungJawab;

                // KOREKSI (Buka Kunci / Batal Transaksi lalu TTD-E ulang): paket yang SR & DR-nya sudah ada tetap
                // diproses bila isinya berbeda dari sidik saat terakhir dikirim. Paket lama tanpa sidik → sidiknya
                // dicatat sebagai patokan, TANPA PUT (aturan yang sama dengan LangkahKirim::kirimPerItem).
                if ($this->orderTuntas($indeksKirimLab, $kunciOrder, ['sr', 'dr'])) {
                    $petaIdObservationLama = (array) ($indeksKirimLab[$kunciOrder]['obsPerItem'] ?? []);
                    if ($petaIdObservationLama === [] && $this->daftarIdKirim($indeksKirimLab, $kunciOrder, 'obs') !== []) {
                        $jumlahTuntas++;   // record sangat lama tanpa peta per item: tak bisa dibandingkan, dibiarkan
                        continue;
                    }
                    if ($sidikPenanggungJawabLama === null) {
                        $indeksKirimLab[$kunciOrder]['pjSidik'] = $sidikPenanggungJawab;   // paket lama: patokan, tanpa PUT
                    }
                    if ($sidikObservationLabTerkirim === null) {
                        $indeksKirimLab[$kunciOrder]['obsSidik'] = array_intersect_key($sidikSekarang, $petaIdObservationLama);
                        $jumlahTuntas++;
                        continue;
                    }
                    if (!$penanggungJawabBerganti
                        && !$this->paketBerubah($petaIdObservationLama, $sidikObservationLabTerkirim, $sidikSekarang, (array) ($indeksKirimLab[$kunciOrder]['spPerJenis'] ?? []), $itemKirimPerKunci)) {
                        $jumlahTuntas++;
                        continue;
                    }
                    if ($hanyaOtomatis) {
                        $jumlahMenungguKoreksi++;   // sidik lama dibiarkan supaya kartu tetap kuning
                        continue;
                    }
                }

                if ($this->modePeriksaPerubahan) {
                    $paketLabSudahTuntas = $this->orderTuntas($indeksKirimLab, $kunciOrder, ['sr', 'dr']);
                    if ($paketLabSudahTuntas) {
                        $jumlahPaketBerubahPeriksa++;
                    } elseif (!$sudahTtd || $itemKirimPerKunci !== []) {
                        $jumlahPaketBaruPeriksa++;
                    }
                    continue;
                }

                $serviceRequestTersimpan = $this->idKirim($indeksKirimLab, $kunciOrder, 'sr');
                $observationTersimpanList = $this->daftarIdKirim($indeksKirimLab, $kunciOrder, 'obs');
                // PETA PER ITEM paket ini: clabitem_id → id Observation. Hanya item yang belum ada di peta yang dikirim.
                $observationPerItem = (array) ($indeksKirimLab[$kunciOrder]['obsPerItem'] ?? []);
                // SR dari tahap order: Observation-nya pasti belum pernah dibuat → tak perlu dicari lewat based-on.
                $belumAdaObservation = !empty($indeksKirimLab[$kunciOrder]['menungguHasil']);

                // SR sudah ada tapi Observation-nya tak tercatat (gagal sebelum peta ada / respons hilang):
                // pulihkan dari SATUSEHAT lewat based-on, jangan kirim ulang buta (menggandakan hasil lab).
                if (filled($serviceRequestTersimpan) && !$belumAdaObservation && empty($observationTersimpanList) && $observationPerItem === []) {
                    $observationPerItem = $this->pulihkanObservationPaket($serviceRequestTersimpan, $ihsPasien, $itemBerLoincList);
                    if ($observationPerItem === null) {
                        $takTerpetakan++;
                        continue;
                    }
                    $indeksKirimLab[$kunciOrder]['obsPerItem'] = $observationPerItem;
                }

                // Kiriman terputus (laporan belum ada) yang hasilnya berubah / itemnya hilang sesudah sebagian Observation
                // terkirim: melengkapinya berarti mengoreksi → antrean menunggu Kirim manual.
                $observationPerluKoreksi = array_diff_key($observationPerItem, $itemKirimPerKunci) !== []
                    || collect($observationPerItem)->contains(fn($idObservation, $kunciItem) => isset($sidikObservationLabTerkirim[$kunciItem])
                        && $sidikObservationLabTerkirim[$kunciItem] !== $sidikSekarang[$kunciItem]);
                if ($hanyaOtomatis && ($observationPerluKoreksi || filled($this->idKirim($indeksKirimLab, $kunciOrder, 'dr')))) {
                    $jumlahMenungguKoreksi++;
                    continue;
                }

                $sudahAdaSebagian = filled($serviceRequestTersimpan) && !$belumAdaObservation;

                // 1) ServiceRequest (order) — code panel LOINC generik.
                $serviceRequestId = $serviceRequestTersimpan;
                if (empty($serviceRequestId)) {
                    $serviceRequest = $this->postServiceRequest([
                        'identifier' => ['system' => $sistemServiceRequest, 'value' => $kunciOrder],
                        'status' => 'active', 'intent' => 'original-order', 'priority' => 'routine',
                        'category' => ['system' => 'http://snomed.info/sct', 'code' => '108252007', 'display' => 'Laboratory procedure'],
                        'code' => ['system' => 'http://loinc.org', 'code' => '26436-6', 'display' => 'Laboratory studies'],
                        'subject' => "Patient/{$ihsPasien}", 'encounter' => "Encounter/{$encounterId}",
                        'occurrenceDateTime' => $waktuPemeriksaanLab, 'authoredOn' => $waktuPemeriksaanLab,
                        'requester' => "Practitioner/{$ihsDokter}", 'requesterDisplay' => $namaDokter,
                        'performer' => $penanggungJawab['reference'] ?? null,
                        'performerDisplay' => $penanggungJawab['display'] ?? null,
                    ]);
                    $serviceRequestId = $serviceRequest['id'] ?? null;
                    if (empty($serviceRequestId)) {
                        $gagalServiceRequest++;
                        continue;
                    }
                    $idResourceLabPerKey['labServiceRequestIds'][] = $serviceRequestId;
                    $this->catatKirim($indeksKirimLab, $kunciOrder, 'sr', $serviceRequestId);
                }

                // Belum TTD-E → cukup ordernya dulu; hasil menyusul lewat pemicu TTD-E.
                if (!$sudahTtd) {
                    $indeksKirimLab[$kunciOrder]['menungguHasil'] = true;
                    $paketBaru++;
                    $jumlahMenungguHasil++;
                    continue;
                }

                $perubahanPaket = 0;   // item baru / dikoreksi / dibatalkan / spesimen baru di paket yang DR-nya sudah ada

                // 2) Specimen — satu per JENIS spesimen item paket ini (urin, feses, darah, …).
                //    Paket lama (sebelum per jenis) punya 'sp' tunggal = darah → dipakai lagi, tidak dikirim ulang.
                $specimenPerJenis = (array) ($indeksKirimLab[$kunciOrder]['spPerJenis'] ?? []);
                $specimenLama = $this->idKirim($indeksKirimLab, $kunciOrder, 'sp');
                if ($specimenPerJenis === [] && filled($specimenLama)) {
                    $specimenPerJenis[D01SpecimenJenisLab::BAWAAN] = $specimenLama;
                }
                $jenisSpesimenList = $itemBerLoincList
                    ->filter(fn($itemLab) => trim((string) ($itemLab->lab_result ?? '')) !== '')
                    ->map(fn($itemLab) => $this->jenisSpesimenItem($itemLab))
                    ->unique()->values();
                foreach ($jenisSpesimenList as $kodeSpesimen) {
                    if (filled($specimenPerJenis[$kodeSpesimen] ?? null)) {
                        continue;
                    }
                    // Darah memakai identifier lama (= kunci paket) supaya pemulihan record lama tetap cocok.
                    $nilaiIdentifier = $kodeSpesimen === D01SpecimenJenisLab::BAWAAN ? $kunciOrder : "{$kunciOrder}-{$kodeSpesimen}";
                    $payloadSpecimen = [
                        'identifier' => ['system' => $sistemSpecimen, 'value' => $nilaiIdentifier, 'assigner' => "Organization/{$organizationId}"],
                        'status' => 'available', 'subject' => "Patient/{$ihsPasien}",
                        'type' => D01SpecimenJenisLab::jenis($kodeSpesimen),
                        'collection' => ['collectedDateTime' => $waktuPemeriksaanLab, 'method' => D01SpecimenJenisLab::metode($kodeSpesimen)],
                        'receivedTime' => $waktuPemeriksaanLab, 'request' => ["ServiceRequest/{$serviceRequestId}"],
                    ];
                    $specimen = $this->postSpecimen($payloadSpecimen);
                    if (!empty($specimen['id'])) {
                        $specimenPerJenis[$kodeSpesimen] = $specimen['id'];
                        $idResourceLabPerKey['labSpecimenIds'][] = $specimen['id'];
                        $perubahanPaket++;   // jenis spesimen baru → DR (bila sudah ada) perlu dikoreksi
                    }
                }
                if ($specimenPerJenis !== []) {
                    $indeksKirimLab[$kunciOrder]['spPerJenis'] = $specimenPerJenis;
                    $this->catatKirim($indeksKirimLab, $kunciOrder, 'sp', $specimenPerJenis[D01SpecimenJenisLab::BAWAAN] ?? reset($specimenPerJenis));
                }

                // Penanda dicabut & DISIMPAN sebelum Observation pertama: bila proses terputus sesudah ini, percobaan
                // berikutnya mencari dulu lewat based-on, bukan mengirim ulang buta (hasil lab ganda).
                if ($belumAdaObservation && $itemKirimPerKunci !== []) {
                    unset($indeksKirimLab[$kunciOrder]['menungguHasil']);
                    $konteks->simpan($idResourceLabPerKey + ['labKirim' => $indeksKirimLab]);
                }

                // 3) Observation per item, lewat peta per item + sidik:
                //    - belum ada di peta → POST;
                //    - sudah ada & sidik berubah (nilai/satuan/LOINC/spesimen) → PUT ke id yang sama, status 'corrected';
                //    - ada di peta tapi tak ada lagi di paket (item dihapus / hasil dikosongkan) → 'entered-in-error'.
                //    Data lama (daftar 'obs' tanpa peta) = dianggap lengkap, tidak dikirim ulang.
                $drSudahAda = filled($this->idKirim($indeksKirimLab, $kunciOrder, 'dr'));
                $sidikTersimpan = (array) ($sidikObservationLabTerkirim ?? []);
                $observationPaketList = $observationTersimpanList;
                if (empty($observationPaketList) || $observationPerItem !== []) {
                    foreach ($itemKirimPerKunci as $kunciItem => $itemLab) {
                        $kunciItem = (string) $kunciItem;
                        $payloadObservation = $this->payloadObservation(
                            $itemLab, trim((string) $itemLab->lab_result), $ihsPasien, $encounterId, $ihsPelaksana, $waktuPemeriksaanLab, $serviceRequestId,
                            $specimenPerJenis[$this->jenisSpesimenItem($itemLab)] ?? null
                        );
                        if (isset($observationPerItem[$kunciItem])) {
                            if ($sidikObservationLabTerkirim !== null && isset($sidikTersimpan[$kunciItem]) && $sidikTersimpan[$kunciItem] !== $sidikSekarang[$kunciItem]) {
                                $this->perbaruiLewat($observationPerItem[$kunciItem],
                                    fn() => $this->createObservation(['status' => 'corrected'] + $payloadObservation));
                                $jumlahObservationDikoreksi++;
                                $perubahanPaket++;
                            }
                            $sidikTersimpan[$kunciItem] = $sidikSekarang[$kunciItem];
                            $indeksKirimLab[$kunciOrder]['obsSidik'] = $sidikTersimpan;
                            continue;
                        }
                        $observation = $this->createObservation($payloadObservation);
                        if (!empty($observation['id'])) {
                            $observationPerItem[$kunciItem] = $observation['id'];
                            $sidikTersimpan[$kunciItem] = $sidikSekarang[$kunciItem];
                            // Dicatat SEGERA ke indeks: galat di item berikutnya tetap menyimpan yang ini.
                            $indeksKirimLab[$kunciOrder]['obsPerItem'] = $observationPerItem;
                            $indeksKirimLab[$kunciOrder]['obsSidik'] = $sidikTersimpan;
                            $idResourceLabPerKey['labObservationIds'][] = $observation['id'];
                            $jumlahObservation++;
                            if ($drSudahAda) {
                                $perubahanPaket++;   // item tambahan di paket yang laporannya sudah terkirim
                            }
                        }
                    }
                    foreach (array_diff_key($observationPerItem, $itemKirimPerKunci) as $kunciItem => $idObservation) {
                        $this->tandaiSalahEntri('Observation', (string) $idObservation);
                        unset($observationPerItem[$kunciItem], $sidikTersimpan[$kunciItem]);
                        $indeksKirimLab[$kunciOrder]['obsBatal'][] = (string) $idObservation;
                        $indeksKirimLab[$kunciOrder]['obsPerItem'] = $observationPerItem;
                        $indeksKirimLab[$kunciOrder]['obsSidik'] = $sidikTersimpan;
                        $jumlahObservationDibatalkan++;
                        $perubahanPaket++;
                    }
                    $observationPaketList = array_values($observationPerItem);
                }

                if (empty($observationPaketList)) {
                    continue;
                }
                // Langsung ditulis (bukan catatKirim): daftar bisa MENYUSUT bila ada item yang dibatalkan.
                $indeksKirimLab[$kunciOrder]['obs'] = $observationPaketList;

                // 4) DiagnosticReport — merangkum paket. Sudah ada & paket berubah → PUT, status 'corrected'.
                $payloadDiagnosticReport = [
                    'identifier' => [['system' => $sistemDiagnosticReport, 'use' => 'official', 'value' => $kunciOrder]],
                    'status' => 'final', 'categoryCode' => 'LAB', 'categoryDisplay' => 'Laboratory',
                    'codeSystem' => 'http://loinc.org', 'code' => '26436-6', 'display' => 'Laboratory studies',
                    'patientId' => $ihsPasien, 'encounterId' => $encounterId,
                    'effectiveDate' => $waktuPemeriksaanLab, 'issued' => $waktuPemeriksaanLab,
                    'performer' => ['Practitioner/' . ($ihsPenanggungJawab ?: $ihsPelaksana)],
                    // Hanya spesimen yang masih dipakai item paket (item urin dihapus → Specimen urin tak dicantumkan lagi).
                    'specimen' => array_values(array_map(fn($idSpecimen) => "Specimen/{$idSpecimen}",
                        array_intersect_key($specimenPerJenis, array_flip($jenisSpesimenList->all())))),
                    'observationIds' => $observationPaketList, 'basedOn' => [$serviceRequestId],
                ];
                $idDiagnosticReport = $this->idKirim($indeksKirimLab, $kunciOrder, 'dr');
                $paketDikoreksi = false;
                if (empty($idDiagnosticReport)) {
                    $diagnosticReport = $this->createDiagnosticReport($payloadDiagnosticReport);
                    if (!empty($diagnosticReport['id'])) {
                        $idResourceLabPerKey['labDiagnosticReportIds'][] = $diagnosticReport['id'];
                        $this->catatKirim($indeksKirimLab, $kunciOrder, 'dr', $diagnosticReport['id']);
                        $indeksKirimLab[$kunciOrder]['pjSidik'] = $sidikPenanggungJawab;
                    }
                } elseif ($perubahanPaket > 0 || $penanggungJawabBerganti) {
                    $this->perbaruiLewat($idDiagnosticReport,
                        fn() => $this->createDiagnosticReport(['status' => 'corrected'] + $payloadDiagnosticReport));
                    $paketDikoreksi = true;
                    $jumlahPenanggungJawabBerganti += $penanggungJawabBerganti ? 1 : 0;
                    $indeksKirimLab[$kunciOrder]['dikoreksi'] = now()->format('d/m/Y H:i:s');
                    $indeksKirimLab[$kunciOrder]['pjSidik'] = $sidikPenanggungJawab;
                }

                if ($paketDikoreksi) {
                    $dikoreksi++;
                    continue;
                }
                $sudahAdaSebagian ? $jumlahDisusul++ : $paketBaru++;
            }
        } catch (\Throwable $exception) {
            // Simpan dulu yang sudah TERLANJUR terbentuk di SATUSEHAT sebelum galat dilempar ke MesinKirim —
            // tanpa ini id-nya hangus dan percobaan berikutnya menumpuk resource yatim. Kegagalan menyimpan
            // tidak boleh menutupi galat aslinya.
            try {
                $konteks->simpan($idResourceLabPerKey + ['labKirim' => $indeksKirimLab]);
            } catch (\Throwable) {
            }
            throw $exception;
        }

        if ($this->modePeriksaPerubahan) {
            $this->laporPemeriksaan($jumlahPaketBaruPeriksa, $jumlahPaketBerubahPeriksa);
        }

        // Selalu disimpan (indeks juga) — record lama tak perlu dipulihkan lagi.
        $konteks->simpan($idResourceLabPerKey + ['labKirim' => $indeksKirimLab]);

        $catatanMenungguManual = $this->catatanMenungguKirimManual($jumlahMenungguBatal, $jumlahMenungguKoreksi, 'paket lab');
        $catatanBatal = $dibatalkan > 0 ? "{$dibatalkan} paket lab dibatalkan di SATUSEHAT" : '';
        if ($paketBaru === 0 && $jumlahDisusul === 0 && $dikoreksi === 0 && $gagalServiceRequest === 0 && $dibatalkan > 0 && $takTerpetakan === 0) {
            return HasilKirim::sukses("{$catatanBatal}.");
        }
        if ($paketBaru === 0 && $jumlahDisusul === 0 && $dikoreksi === 0 && $gagalServiceRequest === 0) {
            if ($takTerpetakan > 0) {
                // Pencarian Observation lama gagal (jaringan/SATUSEHAT) — antrean/petugas mencoba lagi.
                return HasilKirim::gagalSementara("{$takTerpetakan} paket lab belum bisa dilanjutkan: daftar observasi lama gagal dicari di SATUSEHAT — coba kirim lagi.");
            }
            if ($catatanMenungguManual !== '') {
                return HasilKirim::sudahTerkirim('Tidak ada paket lab baru.' . $catatanMenungguManual);
            }
            if ($jumlahTuntas === 0 && $jumlahMenungguHasil === 0 && $jumlahTanpaLoinc === 0 && empty($idResourceLabPerKey['labServiceRequestIds'])) {
                return HasilKirim::dilewati('Tidak ada pemeriksaan lab internal untuk dikirim.');   // mis. hanya lab luar
            }
            if ($jumlahTuntas === 0 && $jumlahMenungguHasil === 0 && $jumlahTanpaLoinc > 0) {
                throw new \DomainException("Gagal: {$jumlahTanpaLoinc} item lab belum punya kode LOINC di Master Lab.");
            }

            // Tak ada yang dikerjakan DAN tak ada yang gagal → memang semuanya sudah pernah dikirim.
            return HasilKirim::sudahTerkirim($jumlahMenungguHasil > 0
                ? "Order lab sudah terkirim — {$jumlahMenungguHasil} menunggu hasil di-TTD-E."
                : 'Lab sudah pernah dikirim.');
        }

        if (empty($idResourceLabPerKey['labDiagnosticReportIds']) && $jumlahMenungguHasil === 0) {
            throw new \DomainException($jumlahTanpaLoinc > 0
                ? "Gagal: {$jumlahTanpaLoinc} item lab belum punya kode LOINC di Master Lab."
                : 'Tidak ada hasil lab yang bisa dikirim.');
        }

        $jumlahOrder = count($idResourceLabPerKey['labServiceRequestIds']);
        $jumlahLaporan = count($idResourceLabPerKey['labDiagnosticReportIds']);
        $catatanTanpaLoinc = $jumlahTanpaLoinc > 0 ? " ({$jumlahTanpaLoinc} item tanpa LOINC dilewati)" : '';
        $catatanDisusul = $jumlahDisusul > 0 ? " — {$jumlahDisusul} paket lama dilengkapi" : '';
        $catatanTuntas = $jumlahTuntas > 0 ? ", {$jumlahTuntas} sudah lengkap dilewati" : '';
        $catatanGagal = $gagalServiceRequest > 0 ? ", {$gagalServiceRequest} paket GAGAL (ServiceRequest tak terbentuk)" : '';
        $catatanKoreksi = $dikoreksi > 0
            ? " — {$dikoreksi} paket dikoreksi ({$jumlahObservationDikoreksi} observasi diperbarui, {$jumlahObservationDibatalkan} dibatalkan"
                . ($jumlahPenanggungJawabBerganti > 0 ? ", Dokter PJ berganti di {$jumlahPenanggungJawabBerganti} paket" : '') . ')'
            : '';
        $catatanTakTerpetakan = $takTerpetakan > 0 ? ", {$takTerpetakan} paket ditunda (daftar observasi lama gagal dicari — kirim lagi)" : '';
        $pesanHasilKirimLab = "Lab terkirim: {$jumlahOrder} order, {$jumlahLaporan} laporan, {$jumlahObservation} observasi"
            . "{$catatanTanpaLoinc}{$catatanDisusul}{$catatanKoreksi}{$catatanTuntas}{$catatanGagal}{$catatanTakTerpetakan}"
            . ($jumlahMenungguHasil > 0 ? " — {$jumlahMenungguHasil} order menunggu hasil di-TTD-E" : '')
            . ($catatanBatal !== '' ? " — {$catatanBatal}" : '') . '.' . $catatanMenungguManual;

        if ($takTerpetakan > 0) {
            return HasilKirim::gagalSementara($pesanHasilKirimLab);
        }

        return $gagalServiceRequest > 0 ? HasilKirim::peringatan($pesanHasilKirimLab) : HasilKirim::sukses($pesanHasilKirimLab);
    }

    /**
     * Observation paket yang SUDAH ada di SATUSEHAT (dicari lewat based-on ServiceRequest), dipetakan ke
     * clabitem_id lewat kode LOINC. null = pencarian gagal → paket ditunda, bukan dikirim ulang buta.
     *
     * @return array<string, string>|null
     */
    private function pulihkanObservationPaket(string $serviceRequestId, string $ihsPasien, Collection $itemBerLoincList): ?array
    {
        try {
            // SATUSEHAT menolak pencarian Observation tanpa `subject` ("Missing query parameters: subject",
            // terbukti di staging 24/12/2026) — dulu tiap pemulihan gagal & paket lab tertunda terus.
            $bundleObservationPaket = $this->makeRequest('get', '/Observation?' . http_build_query([
                'subject' => $ihsPasien,
                'based-on' => "ServiceRequest/{$serviceRequestId}",
            ]));
        } catch (\Throwable) {
            return null;
        }
        // Jawaban yang bukan Bundle utuh = anggap pencarian gagal (lebih aman ditunda daripada kirim ganda).
        if (($bundleObservationPaket['resourceType'] ?? '') !== 'Bundle' || !is_array($bundleObservationPaket['entry'] ?? [])) {
            return null;
        }
        $idPerLoinc = [];
        foreach ($bundleObservationPaket['entry'] ?? [] as $entriBundleObservation) {
            $observation = $entriBundleObservation['resource'] ?? [];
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
        return 'Belum ada order lab untuk kunjungan ini — tidak ada yang dikirim.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $pratinjauHasilLabList = [];
        foreach ($this->paketLab($konteks->noKunjungan, true) as $paket) {
            $itemList = $this->itemPaket($paket->checkup_no);
            $jumlahBerLoinc = $itemList->filter(fn($itemLab) => trim((string) ($itemLab->loinc_code ?? '')) !== '')->count();
            $jumlahTanpaLoinc = $itemList->count() - $jumlahBerLoinc;
            $pratinjauHasilLabList[] = [
                'label' => 'Paket ' . $paket->checkup_no,
                'nilai' => $jumlahBerLoinc . ' pemeriksaan ber-LOINC',
                'ket' => trim(($paket->checkup_date ?? '') . ($jumlahTanpaLoinc > 0 ? " · {$jumlahTanpaLoinc} item tanpa LOINC DILEWATI" : '')
                    . ((string) $paket->checkup_status !== 'H' && $jumlahBerLoinc > 0 ? ' · belum TTD-E, hanya ordernya yang dikirim' : '')),
            ];
        }

        return $pratinjauHasilLabList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahLaporan = count($konteks->satuSehat('labDiagnosticReportIds', []));
        $jumlahOrder = count((array) $konteks->satuSehat('labServiceRequestIds', []));
        // Baru ordernya yang terkirim lalu dibatalkan → kartu kuning, supaya petugas tahu harus menekan Kirim.
        $hanyaPerluBatal = $jumlahLaporan === 0 && $jumlahOrder > 0
            && $this->paketBatalTerkirim($konteks->noKunjungan, $this->indeksKirim($this->nodeSatuSehat($konteks), 'labKirim')) !== [];

        return new KeadaanKartu(
            terkirim: $jumlahLaporan > 0 || $hanyaPerluBatal,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $jumlahLaporan > 0 ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahLaporan > 0 ? [KeadaanKartu::catatan("{$jumlahLaporan} laporan terkirim", 'sukses')]
                : ($jumlahOrder > 0 ? [KeadaanKartu::catatan("{$jumlahOrder} order terkirim, hasil menunggu TTD-E", 'biasa')] : []),
            perluUpdate: $hanyaPerluBatal,
            teksBadge: $hanyaPerluBatal ? 'Perlu dibatalkan' : 'Perlu update',
        );
    }

    // ───────────────────────────────────────── data lab ─────────────────────────────────────────

    /**
     * Paket checkup lab RJ yang masih berlaku (checkup_status P/C/H). P/C (belum TTD-E, hasil bisa berubah) hanya dikirim
     * ordernya; F (dibatalkan) tidak ikut — yang sudah terkirim dicabut lewat paketBatalTerkirim.
     */
    private function paketLab(string $noKunjungan, bool $urutNomor): Collection
    {
        $queryPaketLab = DB::table('lbtxn_checkuphdrs')
            ->where('ref_no', $noKunjungan)
            ->where('status_rjri', 'RJ')
            ->whereIn('checkup_status', ['P', 'C', 'H']);
        if ($urutNomor) {
            $queryPaketLab->orderBy('checkup_no');   // pratinjau berurutan; kirim memakai urutan bawaan seperti kartu lama
        }

        return $queryPaketLab->get(['checkup_no', 'checkup_date', 'checkup_status', 'ttd_validasi_kode']);
    }

    /** Item hasil satu paket (kecuali yang disembunyikan & group header). */
    private function itemPaket(mixed $nomorPaket): Collection
    {
        return DB::table('lbtxn_checkupdtls as b')
            ->join('lbmst_clabitems as d', 'b.clabitem_id', '=', 'd.clabitem_id')
            ->where('b.checkup_no', $nomorPaket)
            ->whereRaw("nvl(d.hidden_status,'N') = 'N'")
            ->whereRaw("nvl(d.is_group,'N') <> 'Y'")
            ->get(['b.clabitem_id', 'd.clabitem_desc', 'd.loinc_code', 'd.loinc_display', 'd.unit_desc', 'd.unit_convert', 'd.lowhigh_status', 'b.lab_result',
                'd.spesimen_kode']);
    }

    /** Kartu kirim: paket yang perlu koreksi / perlu dibatalkan / belum terkirim (status sama dengan badge layar lab). */
    public function periksaPerubahan(KonteksKirim $konteks): ?array
    {
        $nomorPaketList = DB::table('lbtxn_checkuphdrs')->where('ref_no', $konteks->noKunjungan)->where('status_rjri', 'RJ')
            ->pluck('checkup_no')->all();
        $jumlahPerKode = array_count_values(array_column($this->statusPaketList($nomorPaketList), 'kode'));
        $bagianPesanList = array_filter([
            ($jumlahPerKode['perluKoreksi'] ?? 0) > 0 ? "Perlu kirim koreksi: {$jumlahPerKode['perluKoreksi']} paket" : '',
            ($jumlahPerKode['perluBatal'] ?? 0) > 0 ? "Perlu dibatalkan: {$jumlahPerKode['perluBatal']} paket" : '',
            ($jumlahPerKode['belum'] ?? 0) > 0 ? "{$jumlahPerKode['belum']} paket baru belum terkirim" : '',
        ]);

        return $bagianPesanList === [] ? null : ['jumlah' => count($bagianPesanList), 'teks' => implode(' · ', $bagianPesanList)];
    }

    /**
     * Status SATUSEHAT per paket lab RJ untuk ditampilkan di layar Laboratorium (hanya baca, tidak mengirim).
     * Dipanggil untuk baris HALAMAN AKTIF saja: JSON kunjungan dibaca lewat OracleLob::readMany (ORA-01555).
     *
     * @param  array<int, string|int>  $nomorPaketList  checkup_no
     * @return array<string, array{kode: string, label: string, keterangan: string}>  checkup_no → status;
     *         paket non-RJ / belum ada yang perlu ditampilkan tidak masuk hasil.
     */
    public function statusPaketList(array $nomorPaketList): array
    {
        $nomorPaketList = array_values(array_unique(array_filter(array_map(fn($nomorPaketMentah) => trim((string) $nomorPaketMentah), $nomorPaketList))));
        if ($nomorPaketList === []) {
            return [];
        }
        $paketList = DB::table('lbtxn_checkuphdrs')->whereIn('checkup_no', $nomorPaketList)->where('status_rjri', 'RJ')
            ->get(['checkup_no', 'ref_no', 'checkup_status']);
        if ($paketList->isEmpty()) {
            return [];
        }
        $jsonPerKunjungan = OracleLob::readMany('rstxn_rjhdrs', 'rj_no', $paketList->pluck('ref_no')->map(fn($nomorPaketMentah) => (string) $nomorPaketMentah)->all(),
            'datadaftarpolirj_json');

        $statusList = [];
        foreach ($paketList as $paket) {
            $nomorPaket = trim((string) $paket->checkup_no);
            $noKunjungan = trim((string) $paket->ref_no);
            $labKirim = (array) ((json_decode($jsonPerKunjungan[$noKunjungan] ?? '', true) ?: [])['satusehat']['labKirim'] ?? []);
            $entriKirimPaketLab = (array) ($labKirim["{$noKunjungan}-{$nomorPaket}"] ?? []);
            $sudahTerkirim = filled($entriKirimPaketLab['dr'] ?? null);
            $statusPaket = (string) $paket->checkup_status;

            if ($statusPaket === 'F') {
                if (!empty($entriKirimPaketLab['dibatalkan'])) {
                    $statusList[$nomorPaket] = ['kode' => 'dibatalkan', 'label' => 'Dibatalkan',
                        'keterangan' => "Laporan dicabut dari SATUSEHAT {$entriKirimPaketLab['dibatalkan']}."];
                } elseif ($sudahTerkirim || filled($entriKirimPaketLab['sr'] ?? null)) {
                    $statusList[$nomorPaket] = ['kode' => 'perluBatal', 'label' => 'Perlu dibatalkan',
                        'keterangan' => 'Pemeriksaan batal, tapi masih berlaku di SATUSEHAT — tekan Kirim di kartu SATUSEHAT.'];
                }
                continue;
            }
            if (!$sudahTerkirim) {
                if ($statusPaket === 'H') {
                    $adaLoinc = $this->itemPaket($nomorPaket)->contains(fn($itemLab) => trim((string) ($itemLab->loinc_code ?? '')) !== '');
                    $statusList[$nomorPaket] = $adaLoinc
                        ? ['kode' => 'belum', 'label' => 'Belum terkirim', 'keterangan' => 'Sudah TTD-E, laporan lab belum ada di SATUSEHAT.']
                        : ['kode' => 'tanpaLoinc', 'label' => 'Tak dikirim', 'keterangan' => 'Tak ada item ber-LOINC — lengkapi di Master Laborat.'];
                } elseif (filled($entriKirimPaketLab['sr'] ?? null)) {
                    $statusList[$nomorPaket] = ['kode' => 'menungguTtd', 'label' => 'Order terkirim',
                        'keterangan' => 'Order sudah di SATUSEHAT; hasil menyusul sesudah TTD-E.'];
                }
                continue;
            }
            if ($statusPaket !== 'H') {
                $statusList[$nomorPaket] = ['kode' => 'menungguTtd', 'label' => 'Menunggu TTD-E ulang',
                    'keterangan' => 'Laporan sudah di SATUSEHAT; perubahan dikirim lewat Kirim manual sesudah TTD-E ulang.'];
                continue;
            }
            if ($this->entriBerubah($entriKirimPaketLab, $nomorPaket)) {
                $statusList[$nomorPaket] = ['kode' => 'perluKoreksi', 'label' => 'Perlu kirim koreksi',
                    'keterangan' => 'Hasil berubah sesudah terkirim; SATUSEHAT masih memuat versi lama — tekan Kirim di kartu SATUSEHAT.'];
                continue;
            }
            $dikoreksi = trim((string) ($entriKirimPaketLab['dikoreksi'] ?? ''));
            $statusList[$nomorPaket] = $dikoreksi !== '' || !empty($entriKirimPaketLab['obsBatal'])
                ? ['kode' => 'dikoreksi', 'label' => 'Terkirim (dikoreksi)', 'keterangan' => 'Koreksi terakhir terkirim' . ($dikoreksi !== '' ? " {$dikoreksi}" : '') . '.']
                : ['kode' => 'terkirim', 'label' => 'Terkirim', 'keterangan' => 'Laporan lab sama dengan yang ada di SATUSEHAT.'];
        }

        return $statusList;
    }

    /** Isi paket sekarang berbeda dari sidik saat terakhir dikirim? Paket lama tanpa sidik/peta = dianggap sama. */
    private function entriBerubah(array $entriKirimPaketLab, string $nomorPaket): bool
    {
        if (isset($entriKirimPaketLab['pjSidik'])
            && $entriKirimPaketLab['pjSidik'] !== $this->sidikPenanggungJawab(PenanggungJawabPenunjang::dokterPaketLab($nomorPaket))) {
            return true;
        }
        $petaIdObservationLama = (array) ($entriKirimPaketLab['obsPerItem'] ?? []);
        if ($petaIdObservationLama === [] || !isset($entriKirimPaketLab['obsSidik'])) {
            return false;
        }
        $itemKirimPerKunci = [];
        foreach ($this->itemPaket($nomorPaket) as $itemLab) {
            if (trim((string) ($itemLab->loinc_code ?? '')) !== '' && trim((string) ($itemLab->lab_result ?? '')) !== '') {
                $itemKirimPerKunci[(string) $itemLab->clabitem_id] = $itemLab;
            }
        }
        $sidikSekarang = array_map(fn($itemLab) => $this->sidik($this->isiSidikItem($itemLab)), $itemKirimPerKunci);

        return $this->paketBerubah($petaIdObservationLama, (array) $entriKirimPaketLab['obsSidik'], $sidikSekarang, (array) ($entriKirimPaketLab['spPerJenis'] ?? []), $itemKirimPerKunci);
    }

    /** Sidik Dokter PJ paket (= performer DR). SR tidak dikoreksi saat PJ berganti: SR catatan permintaan. */
    private function sidikPenanggungJawab(?object $dokterPenanggungJawab): string
    {
        return $this->sidik([
            'dokter' => trim((string) ($dokterPenanggungJawab->dr_id ?? '')),
            'ihs' => trim((string) ($dokterPenanggungJawab->dr_uuid ?? '')),
        ]);
    }

    /** Isi yang disidik per item: bila salah satunya berubah sesudah terkirim, Observation-nya dikoreksi (PUT). */
    private function isiSidikItem(object $itemLab): array
    {
        return [
            'hasil' => trim((string) ($itemLab->lab_result ?? '')),
            'satuan' => trim((string) ($itemLab->unit_desc ?? '')),
            'konversi' => trim((string) ($itemLab->unit_convert ?? '')),
            'jenisNilai' => trim((string) ($itemLab->lowhigh_status ?? '')),
            'loinc' => trim((string) ($itemLab->loinc_code ?? '')),
            'spesimen' => $this->jenisSpesimenItem($itemLab),
        ];
    }

    /** Paket yang sudah terkirim berubah? Item baru, item hilang, isi berubah, atau jenis spesimen baru. */
    private function paketBerubah(array $petaIdObservationLama, array $sidikObservationLabTerkirim, array $sidikSekarang, array $specimenPerJenis, array $itemKirimPerKunci): bool
    {
        if (array_diff_key($sidikSekarang, $petaIdObservationLama) !== [] || array_diff_key($petaIdObservationLama, $sidikSekarang) !== []) {
            return true;
        }
        foreach ($sidikSekarang as $kunciItem => $sidikItem) {
            if (isset($sidikObservationLabTerkirim[$kunciItem]) && $sidikObservationLabTerkirim[$kunciItem] !== $sidikItem) {
                return true;
            }
        }
        if ($specimenPerJenis !== []) {
            foreach ($itemKirimPerKunci as $itemLab) {
                if (!isset($specimenPerJenis[$this->jenisSpesimenItem($itemLab)])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Tandai resource yang sudah terkirim sebagai salah entri: ambil versi di SATUSEHAT, ganti status, PUT balik.
     * Dipakai untuk Observation item yang dihapus dari paket / hasilnya dikosongkan sesudah terkirim.
     */
    private function tandaiSalahEntri(string $resource, string $idSatuSehat): void
    {
        $this->ubahStatusResource($resource, $idSatuSehat, 'entered-in-error');
    }

    /**
     * Kunci indeks paket lab RJ kunjungan ini yang berstatus F (dibatalkan), PERNAH terkirim (SR/DR ada di indeks),
     * dan belum dicabut dari SATUSEHAT.
     *
     * @return array<int, string>
     */
    private function paketBatalTerkirim(string $noKunjungan, array $indeksKirimLab): array
    {
        $kunciList = [];
        $nomorBatalList = DB::table('lbtxn_checkuphdrs')->where('ref_no', $noKunjungan)->where('status_rjri', 'RJ')
            ->where('checkup_status', 'F')->pluck('checkup_no');
        foreach ($nomorBatalList as $nomorPaket) {
            $kunciOrder = "{$noKunjungan}-" . trim((string) $nomorPaket);
            $entriKirimPaketLab = (array) ($indeksKirimLab[$kunciOrder] ?? []);
            if ((filled($entriKirimPaketLab['sr'] ?? null) || filled($entriKirimPaketLab['dr'] ?? null)) && empty($entriKirimPaketLab['dibatalkan'])) {
                $kunciList[] = $kunciOrder;
            }
        }

        return $kunciList;
    }

    /** Kode SNOMED jenis spesimen satu item (master item; kosong → darah). */
    private function jenisSpesimenItem(object $itemLab): string
    {
        return D01SpecimenJenisLab::kodeItem($itemLab->spesimen_kode ?? null);
    }

    // ───────────────────────────────────────── payload ─────────────────────────────────────────

    private function payloadObservation(object $itemLab, string $hasilPemeriksaan, string $ihsPasien, string $encounterId,
        string $ihsPelaksana, string $waktuPemeriksaanLab, string $serviceRequestId, ?string $specimenId): array
    {
        $payloadObservationLab = [
            'patientId' => $ihsPasien, 'encounterId' => $encounterId, 'performerId' => $ihsPelaksana,
            'effectiveDate' => $waktuPemeriksaanLab,
            'category' => [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/observation-category', 'code' => 'laboratory', 'display' => 'Laboratory']]]],
            'code' => ['system' => 'http://loinc.org', 'code' => trim((string) $itemLab->loinc_code), 'display' => $itemLab->loinc_display ?: $itemLab->clabitem_desc],
            // Playbook RJ 10.4: hasil menunjuk order & spesimennya.
            'basedOn' => ["ServiceRequest/{$serviceRequestId}"],
            'specimen' => $specimenId ? "Specimen/{$specimenId}" : null,
            'issued' => $waktuPemeriksaanLab,   // Observation.issued WAJIB (Rule 10296)
        ];
        // Nilai yang dikirim = hasil × unit_convert, sama dengan yang dibaca dokter di layar.
        $nilaiKirim = HasilLab::nilaiKirim($hasilPemeriksaan, $itemLab->unit_convert ?? null, $itemLab->lowhigh_status ?? null);
        if ($nilaiKirim !== null) {
            // unit = teks master (tampilan); code = kode UCUM yang diterima SATUSEHAT ("MG/DL" ditolak 10012).
            $satuanMaster = trim((string) ($itemLab->unit_desc ?? ''));
            $payloadObservationLab['valueQuantity'] = [
                'value' => $nilaiKirim,
                'unit' => $satuanMaster !== '' ? $satuanMaster : D02ObservationSatuanLab::TANPA_SATUAN,
                'system' => D02ObservationSatuanLab::SISTEM,
                'code' => D02ObservationSatuanLab::kodeUcum($satuanMaster),
            ];
        } else {
            $payloadObservationLab['valueString'] = $hasilPemeriksaan;
        }

        return $payloadObservationLab;
    }

    // ───────────────────────────────────────── bantuan ─────────────────────────────────────────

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
