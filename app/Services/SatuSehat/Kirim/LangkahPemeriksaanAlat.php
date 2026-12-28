<?php

namespace App\Services\SatuSehat\Kirim;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 4. Penunjang → ServiceRequest (+ACSN) → Observation → DiagnosticReport → gambar ke DICOM Router
// │ Jalur       : RJ · UGD · RI (kelas turunan Rj\PemeriksaanAlatRj, Ugd\PemeriksaanAlatUgd, Ri\PemeriksaanAlatRi)
// │ Arah data   : JSON kunjungan `pemeriksaanAlat[]` (nomor A1001, jenis, order, gambar, bacaan{tgl,hasil,ttd}, batal)
// │               + App\Support\Pacs\PemeriksaanAlat::loinc (LOINC dari detail pemeriksaan Master Alat PACS)
// │ Menunjuk ke : Patient · Encounter · Practitioner (requester = dokter kunjungan, performer = dokter TTD-E bacaan)
// │ Urutan kirim: sesudah Encounter
// │ Simpan key  : satusehat.alatKirim (indeks per nomor `alat-A1001` → sr/obs/dr, sidik, dikoreksi,
// │               gambarTerkirim{studyUid: jumlah foto terkirim}, fotoTerkirim{studyUid: [id foto Orthanc]},
// │               gambar = waktu kirim gambar terakhir)
// │               · alatServiceRequestIds · alatObservationIds · alatDiagnosticReportIds
// │ Dipakai oleh: kartu umum (modal SATUSEHAT RJ/UGD/RI) · antrean (pemicu `bacaan-alat` saat TTD-E)
// │ Satu tahap  : SEMUA dikirim sesudah TTD-E (beda dengan radiologi yang SR-nya saat order): nomor alat sering batal
// │               sebelum dipakai, dan gambar baru boleh pergi sesudah dokter melihatnya & No. RM-nya cocok —
// │               ImagingStudy tidak bisa dibatalkan (RuleNumber 10151). Urutan per nomor: SR+ACSN → Observation →
// │               DiagnosticReport → gambar Orthanc → DICOM Router (router mencocokkan lewat ACSN = nomor A…).
// │ Koreksi     : Buka Kunci → TTD-E ulang dengan isi berubah (sidik: bacaan, tgl, dokter) = PUT Observation & DR
// │               'corrected'. Buka kunci tanpa TTD ulang = menunggu, tidak ada yang dikirim. Laporan tanpa sidik
// │               (jaga-jaga) = aturan LangkahKirim::samakanItemTanpaSidik (manual PUT sekali, antrean dibiarkan).
// │ Kartu kuning: pola standar (bisaPeriksaPerubahan) — kirim() dijalankan tanpa HTTP & berhenti di laporPemeriksaan:
// │               baru = bacaan TTD-E belum terkirim; berubah = koreksi bacaan atau gambar tambahan belum terkirim.
// │ Batal       : tidak ada pembatalan sesudah terkirim — nomor yang sudah punya gambar tidak bisa dibatalkan di EMR,
// │               dan kirim mewajibkan gambar. Batal seluruh kunjungan = Task 99 (MesinKirim menahan langkah ini).
// │ Gambar baru : foto tambahan sesudah Buka Kunci (Cek Gambar ulang) → saat TTD-E ulang, studi yang baru / fotonya
// │               bertambah didorong lagi ke router (ACSN sama → ImagingStudy yang sama) — HANYA foto barunya; foto lama
// │               ikut terkirim = HTTP 409 dan foto baru tidak tersimpan. Dasarnya jumlah foto yang DILIHAT dokter
// │               (entri.gambar.jumlah), bukan sinkron PACS diam-diam. Studi tak berubah tidak dikirim. Jumlah yang sudah
// │               terkirim dihitung dari id foto Orthanc (fotoTerkirim), gambarTerkirim hanya cadangan data lama.
// │ Uji         : lokal dengan Http::fake (2026-12-22). Staging A99001 (22–23/12/2026): SR/Obs/DR/koreksi diterima;
// │               kirim studi utuh → ImagingStudy benar tapi berkas foto baru ditolak 409; kirim foto baru saja →
// │               berkas lengkap (4) tapi ImagingStudy hanya mencatat foto yang terakhir diterima router (2).
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\DiagnosticReportTrait;
use App\Http\Traits\SATUSEHAT\ObservationTrait;
use App\Http\Traits\SATUSEHAT\PenunjangKirimTrait;
use App\Http\Traits\SATUSEHAT\ServiceRequestTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Support\IhsPetugas;
use App\Support\Pacs\PemeriksaanAlat;
use App\Support\Pacs\StudiService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Pemeriksaan dengan alat (USG/echo/EKG dibaca dokter sendiri). Logika bersama RJ, UGD, RI. */
abstract class LangkahPemeriksaanAlat extends LangkahKirim
{
    use ServiceRequestTrait, DiagnosticReportTrait, ObservationTrait, PenunjangKirimTrait;

    private const KEY_ID_LIST = ['alatServiceRequestIds', 'alatObservationIds', 'alatDiagnosticReportIds'];

    private const KEY_INDEKS = 'alatKirim';

    abstract protected function ihsPasien(array $dataKunjungan): string;

    abstract protected function ihsDokter(array $dataKunjungan): string;

    abstract protected function tanggal(string $teksTanggal, string $namaData): Carbon;

    public function nama(): string
    {
        return 'pemeriksaan-alat';
    }

    public function judul(): string
    {
        return 'Pemeriksaan dengan Alat';
    }

    public function keterangan(): string
    {
        return 'USG/alat lain yang dibaca dokter sendiri: permintaan, bacaan, dan gambar — dikirim sesudah TTD-E.';
    }

    public function keyMilik(): array
    {
        return [...self::KEY_ID_LIST, self::KEY_INDEKS];
    }

    /** Ber-sidik per nomor (koreksi bacaan = PUT, gambar tambahan = dorong ke router) → kartu kuning pola standar. */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $dataKunjungan = $konteks->dataKunjungan;
        $entriSiapList = $this->entriTtdList($dataKunjungan);
        $entriAktifList = $this->entriAktifList($dataKunjungan);
        $entriDitahanList = array_filter($entriAktifList, fn($entri) => !PemeriksaanAlat::dikirimKeSatuSehat($entri));
        $jumlahMenungguTtd = count($entriAktifList) - count($entriDitahanList) - count($entriSiapList);
        if ($entriSiapList === []) {
            return HasilKirim::dilewati(match (true) {
                $jumlahMenungguTtd > 0 => "Belum ada bacaan pemeriksaan alat yang di-TTD-E ({$jumlahMenungguTtd} menunggu).",
                $entriDitahanList !== [] => implode(', ', array_unique(array_map(fn($entri) => ($entri['pemeriksaan'] ?? '-') . ' (' . PemeriksaanAlat::alasanDitahan($entri) . ')', $entriDitahanList))) . ' tersimpan di PACS saja.',
                default => 'Tidak ada pemeriksaan dengan alat di kunjungan ini.',
            });
        }

        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $ihsPasien = $this->ihsPasien($dataKunjungan) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDokterKunjungan = $this->ihsDokter($dataKunjungan) ?: throw new \DomainException('IHS dokter kunjungan (dr_uuid) kosong.');
        $namaDokterKunjungan = (string) ($dataKunjungan['drDesc'] ?? '');
        $organizationId = config('satusehat.organization_id');
        $sistemServiceRequest = "http://sys-ids.kemkes.go.id/servicerequest/{$organizationId}";
        $sistemDiagnosticReport = "http://sys-ids.kemkes.go.id/diagnostic/{$organizationId}/rad";

        $idPerKey = [];
        foreach (self::KEY_ID_LIST as $keyIdList) {
            $idPerKey[$keyIdList] = (array) $konteks->satuSehat($keyIdList, []);
        }
        $indeksKirimAlat = (array) $konteks->satuSehat(self::KEY_INDEKS, []);

        $jumlahBaru = 0;
        $jumlahDikoreksi = 0;
        $jumlahTuntas = 0;
        $jumlahGambarTambahan = 0;
        $catatanGambarList = [];
        // Mode periksa (kartu kuning): hanya dihitung, tanpa HTTP & tanpa simpan.
        $jumlahBaruPeriksa = 0;
        $jumlahBerubahPeriksa = 0;

        try {
            foreach ($entriSiapList as $entri) {
                $nomor = (string) $entri['nomor'];
                $kunciOrder = "alat-{$nomor}";
                $loinc = PemeriksaanAlat::loinc($entri);
                if ($loinc === null) {
                    throw new \DomainException("Pemeriksaan {$nomor} tidak dikenal atau tidak punya kode LOINC.");
                }
                // Gambar wajib ada & No. RM cocok — pengaman kedua (TTD-E di EMR sudah menolaknya).
                if (empty($entri['gambar']['studyUid']) || empty($entri['gambar']['rmSama'])) {
                    throw new \DomainException("Pemeriksaan {$nomor}: gambar belum ada atau No. RM-nya berbeda — tidak dikirim.");
                }
                $ttd = (array) $entri['bacaan']['ttd'];
                // Dokter pembaca = bacaan.drId/drName (pola dr_radiologi_id); entri lama tanpa drId → penekan TTD-E.
                $drIdPembaca = (string) ($entri['bacaan']['drId'] ?? '');
                $namaPembaca = (string) (($entri['bacaan']['drName'] ?? '') ?: ($ttd['nama'] ?? ''));
                $ihsPembaca = ($drIdPembaca !== '' ? trim((string) (DB::table('rsmst_doctors')->where('dr_id', $drIdPembaca)->value('dr_uuid') ?? '')) : '')
                    ?: IhsPetugas::dariKodeUser($drIdPembaca !== '' ? $drIdPembaca : (string) ($ttd['kode'] ?? ''))
                    ?: throw new \DomainException("IHS dokter pembaca {$nomor} ({$namaPembaca}) kosong — isi di master dokter / User Control.");
                $waktuOrder = $this->tanggal((string) ($entri['order']['waktu'] ?? ''), "Waktu order {$nomor}")->toIso8601String();
                $waktuBacaan = $this->tanggal((string) (($entri['bacaan']['tgl'] ?? '') ?: ($ttd['waktu'] ?? '')), "Tgl bacaan {$nomor}")->toIso8601String();
                $kodePemeriksaan = ['system' => 'http://loinc.org', 'code' => $loinc['code'], 'display' => $loinc['display']];
                $bacaan = $this->teksBacaan((string) ($entri['bacaan']['hasil'] ?? ''));
                $sidikSekarang = $this->sidik(['bacaan' => $bacaan, 'tgl' => $waktuBacaan, 'dokter' => $drIdPembaca !== '' ? $drIdPembaca : (string) ($ttd['kode'] ?? '')]);
                $sidikBacaanAlatTerkirim = $indeksKirimAlat[$kunciOrder]['sidik'] ?? null;
                $laporanSudahTerkirim = filled($this->idKirim($indeksKirimAlat, $kunciOrder, 'dr'));
                // Laporan terkirim tanpa sidik (jaga-jaga; langkah ini bersidik sejak awal): manual = disamakan sekali.
                $bacaanBerubah = $laporanSudahTerkirim && ($sidikBacaanAlatTerkirim === null
                    ? $this->samakanItemTanpaSidik()
                    : $sidikBacaanAlatTerkirim !== $sidikSekarang);

                $studiKirimList = $this->studiPerluDikirim($entri, (array) ($indeksKirimAlat[$kunciOrder] ?? []), (string) ($dataKunjungan['regNo'] ?? ''));
                if ($this->orderTuntas($indeksKirimAlat, $kunciOrder, ['sr', 'dr']) && !$bacaanBerubah && $studiKirimList === []) {
                    $jumlahTuntas++;
                    continue;
                }
                if ($this->modePeriksaPerubahan) {
                    $laporanSudahTerkirim ? $jumlahBerubahPeriksa++ : $jumlahBaruPeriksa++;
                    continue;
                }

                $gambarPernahTerkirim = filled($indeksKirimAlat[$kunciOrder]['fotoTerkirim'] ?? null) || filled($indeksKirimAlat[$kunciOrder]['gambarTerkirim'] ?? null);

                // 1) ServiceRequest + ACSN (= nomor A… yang diketik di alat).
                $serviceRequestId = $this->idKirim($indeksKirimAlat, $kunciOrder, 'sr');
                if (empty($serviceRequestId)) {
                    $serviceRequest = $this->postServiceRequest([
                        'identifier' => ['system' => $sistemServiceRequest, 'value' => $kunciOrder],
                        'acsn' => $nomor,
                        'status' => 'active', 'intent' => 'original-order', 'priority' => 'routine',
                        'category' => ['system' => 'http://snomed.info/sct', 'code' => '363679005', 'display' => 'Imaging'],
                        'code' => $kodePemeriksaan,
                        'subject' => "Patient/{$ihsPasien}", 'encounter' => "Encounter/{$encounterId}",
                        'occurrenceDateTime' => $waktuOrder, 'authoredOn' => $waktuOrder,
                        'requester' => "Practitioner/{$ihsDokterKunjungan}", 'requesterDisplay' => $namaDokterKunjungan,
                        'performer' => "Practitioner/{$ihsPembaca}", 'performerDisplay' => $namaPembaca,
                    ]);
                    $serviceRequestId = $serviceRequest['id'] ?? null;
                    if (empty($serviceRequestId)) {
                        throw new \RuntimeException("ServiceRequest {$nomor} tidak terbentuk.");
                    }
                    $idPerKey['alatServiceRequestIds'][] = $serviceRequestId;
                    $this->catatKirim($indeksKirimAlat, $kunciOrder, 'sr', $serviceRequestId);
                }

                // 2) Observation + DiagnosticReport dari bacaan TTD-E.
                $payloadObservation = [
                    'patientId' => $ihsPasien, 'encounterId' => $encounterId, 'performerId' => $ihsPembaca,
                    'effectiveDate' => $waktuBacaan, 'issued' => $waktuBacaan,
                    'category' => [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/observation-category', 'code' => 'imaging', 'display' => 'Imaging']]]],
                    'code' => $kodePemeriksaan,
                    'valueString' => $bacaan !== '' ? $bacaan : '-',
                    'basedOn' => ["ServiceRequest/{$serviceRequestId}"],
                ];
                $susunPayloadDiagnosticReport = fn(?string $observationId): array => array_filter([
                    'identifier' => [['system' => $sistemDiagnosticReport, 'use' => 'official', 'value' => $kunciOrder]],
                    'status' => 'final', 'categoryCode' => 'RAD', 'categoryDisplay' => 'Radiology',
                    'codeSystem' => 'http://loinc.org', 'code' => $kodePemeriksaan['code'], 'display' => $kodePemeriksaan['display'],
                    'patientId' => $ihsPasien, 'encounterId' => $encounterId,
                    'effectiveDate' => $waktuBacaan, 'issued' => $waktuBacaan,
                    'performer' => ["Practitioner/{$ihsPembaca}"], 'basedOn' => [$serviceRequestId],
                    'observationIds' => $observationId ? [$observationId] : null,
                    'conclusion' => $bacaan !== '' ? $bacaan : null,
                ], fn($nilai) => $nilai !== null);

                $diagnosticReportId = $this->idKirim($indeksKirimAlat, $kunciOrder, 'dr');
                if (empty($diagnosticReportId)) {
                    // DiagnosticReport.result wajib (Rule 10385) → Observation dibuat di cabang ini saja.
                    $observationId = $this->idKirim($indeksKirimAlat, $kunciOrder, 'obs');
                    if (empty($observationId)) {
                        $observationId = $this->createObservation($payloadObservation)['id'] ?? null;
                        if (!empty($observationId)) {
                            $idPerKey['alatObservationIds'][] = $observationId;
                            $this->catatKirim($indeksKirimAlat, $kunciOrder, 'obs', $observationId);
                        }
                    }
                    $diagnosticReportId = $this->createDiagnosticReport($susunPayloadDiagnosticReport($observationId))['id'] ?? null;
                    if (empty($diagnosticReportId)) {
                        throw new \RuntimeException("DiagnosticReport {$nomor} tidak terbentuk.");
                    }
                    $idPerKey['alatDiagnosticReportIds'][] = $diagnosticReportId;
                    $this->catatKirim($indeksKirimAlat, $kunciOrder, 'dr', $diagnosticReportId);
                    $indeksKirimAlat[$kunciOrder]['sidik'] = $sidikSekarang;
                    $jumlahBaru++;
                } elseif ($bacaanBerubah) {
                    // Buka Kunci → TTD-E ulang dengan isi berubah → PUT ke id yang sama, status 'corrected'.
                    $observationId = $this->idKirim($indeksKirimAlat, $kunciOrder, 'obs');
                    if (!empty($observationId)) {
                        $this->perbaruiLewat($observationId, fn() => $this->createObservation(['status' => 'corrected'] + $payloadObservation));
                    }
                    $this->perbaruiLewat($diagnosticReportId,
                        fn() => $this->createDiagnosticReport(['status' => 'corrected'] + $susunPayloadDiagnosticReport($observationId)));
                    $indeksKirimAlat[$kunciOrder]['sidik'] = $sidikSekarang;
                    $indeksKirimAlat[$kunciOrder]['dikoreksi'] = now()->format('d/m/Y H:i:s');
                    $jumlahDikoreksi++;
                }

                // 3) Gambar → DICOM Router (membuat/menambah ImagingStudy, dicocokkan lewat ACSN). Per studi: yang baru atau
                //    fotonya bertambah. Gagal = dicoba lagi di kiriman berikutnya (SR/DR yang sudah ada tidak dikirim ulang).
                //    Yang dikirim HANYA foto yang belum pernah terkirim (fotoTerkirim): unggahan yang memuat foto lama
                //    ditolak SATUSEHAT dengan HTTP 409, sehingga foto barunya ikut tidak tersimpan (uji staging A99001).
                foreach ($studiKirimList as $studiKirim) {
                    $uid = $studiKirim['studyUid'];
                    $fotoSemuaList = app(StudiService::class)->fotoList($uid);
                    $fotoBaruList = array_values(array_diff($fotoSemuaList, (array) ($indeksKirimAlat[$kunciOrder]['fotoTerkirim'][$uid] ?? [])));
                    if ($fotoBaruList === []) {
                        // Semua foto di Orthanc sudah pernah terkirim: catat jumlahnya supaya kartu tidak terus menagih.
                        $indeksKirimAlat[$kunciOrder]['gambarTerkirim'][$uid] = count($fotoSemuaList);
                        continue;
                    }
                    $hasilRouter = app(StudiService::class)->kirimKeRouter($uid, auth()->user()?->myuser_name ?? 'SATUSEHAT', $studiKirim['ulang'], true, $fotoBaruList);
                    if ($hasilRouter['berhasil']) {
                        $fotoTerkirimList = array_values(array_unique([...(array) ($indeksKirimAlat[$kunciOrder]['fotoTerkirim'][$uid] ?? []), ...$fotoBaruList]));
                        $indeksKirimAlat[$kunciOrder]['fotoTerkirim'][$uid] = $fotoTerkirimList;
                        $indeksKirimAlat[$kunciOrder]['gambarTerkirim'][$uid] = count($fotoTerkirimList);
                        $indeksKirimAlat[$kunciOrder]['gambar'] = now()->format('d/m/Y H:i:s');
                        if ($gambarPernahTerkirim) {
                            $jumlahGambarTambahan++;
                        }
                    } else {
                        $catatanGambarList[] = "gambar {$nomor} belum terkirim: {$hasilRouter['pesan']}";
                    }
                }
            }
        } catch (\Throwable $exception) {
            if ($this->modePeriksaPerubahan) {
                throw $exception;   // mode periksa tak pernah menyimpan
            }
            // Simpan dulu id yang TERLANJUR terbentuk sebelum galat dilempar ke MesinKirim.
            try {
                $konteks->simpan($idPerKey + [self::KEY_INDEKS => $indeksKirimAlat]);
            } catch (\Throwable) {
            }
            throw $exception;
        }
        if ($this->modePeriksaPerubahan) {
            if ($jumlahBaruPeriksa + $jumlahBerubahPeriksa > 0) {
                $this->laporPemeriksaan($jumlahBaruPeriksa, $jumlahBerubahPeriksa);
            }

            return HasilKirim::sudahTerkirim('Pemeriksaan dengan alat tidak berubah.');
        }
        $konteks->simpan($idPerKey + [self::KEY_INDEKS => $indeksKirimAlat]);

        $catatanMenunggu = $jumlahMenungguTtd > 0 ? " — {$jumlahMenungguTtd} menunggu TTD-E" : '';
        $catatanGambar = $catatanGambarList !== [] ? ' — ' . implode('; ', $catatanGambarList) : '';
        if ($jumlahBaru === 0 && $jumlahDikoreksi === 0 && $jumlahGambarTambahan === 0 && $catatanGambarList === [] && $jumlahTuntas === count($entriSiapList)) {
            return HasilKirim::sudahTerkirim("Pemeriksaan dengan alat sudah terkirim{$catatanMenunggu}.");
        }
        $pesan = "Pemeriksaan dengan alat terkirim: {$jumlahBaru} baru"
            . ($jumlahDikoreksi > 0 ? ", {$jumlahDikoreksi} dikoreksi" : '')
            . ($jumlahGambarTambahan > 0 ? ", {$jumlahGambarTambahan} studi gambar tambahan" : '')
            . ($jumlahTuntas > 0 ? ", {$jumlahTuntas} sudah lengkap" : '')
            . "{$catatanMenunggu}{$catatanGambar}.";

        return $catatanGambarList !== [] ? HasilKirim::peringatan($pesan) : HasilKirim::sukses($pesan);
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada pemeriksaan dengan alat di kunjungan ini — tidak ada yang dikirim.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $pratinjauList = [];
        foreach ($this->entriAktifList($konteks->dataKunjungan) as $entri) {
            $sudahTtd = !empty($entri['bacaan']['ttd']);
            $alasanDitahan = PemeriksaanAlat::alasanDitahan($entri);
            $pratinjauList[] = [
                'label' => (string) $entri['nomor'],
                'nilai' => (string) ($entri['pemeriksaan'] ?? '-'),
                'ket' => $alasanDitahan !== null ? "{$alasanDitahan} — tersimpan di PACS saja" : ($sudahTtd
                    ? 'TTD-E ' . (($entri['bacaan']['drName'] ?? '') ?: ($entri['bacaan']['ttd']['nama'] ?? '')) . ' — order, bacaan, dan ' . ($entri['gambar']['jumlah'] ?? 0) . ' gambar dikirim'
                    : 'belum TTD-E — belum dikirim'),
            ];
        }

        return $pratinjauList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $indeksKirimAlat = (array) $konteks->satuSehat(self::KEY_INDEKS, []);
        $jumlahTerkirim = count(array_filter($indeksKirimAlat, fn($entriKirim) => filled(((array) $entriKirim)['dr'] ?? null)));
        $jumlahTtd = count($this->entriTtdList($konteks->dataKunjungan));

        return new KeadaanKartu(
            terkirim: $jumlahTerkirim > 0 && $jumlahTerkirim >= $jumlahTtd,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $jumlahTerkirim > 0 && $jumlahTerkirim >= $jumlahTtd ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahTerkirim > 0 ? [KeadaanKartu::catatan("{$jumlahTerkirim} pemeriksaan terkirim", 'sukses')]
                : ($jumlahTtd > 0 ? [KeadaanKartu::catatan("{$jumlahTtd} bacaan TTD-E belum terkirim", 'biasa')] : []),
        );
    }

    // ───────────────────────────────────────── bantuan ─────────────────────────────────────────

    /** Jumlah foto yang dilihat dokter (Cek Gambar) lebih banyak daripada yang sudah dikirim ke router. */
    private function adaGambarBelumTerkirim(array $entri, array $entriKirim): bool
    {
        $uidList = array_unique([...array_keys((array) ($entriKirim['fotoTerkirim'] ?? [])), ...array_keys((array) ($entriKirim['gambarTerkirim'] ?? []))]);
        $jumlahTerkirim = array_sum(array_map(fn(string $uid) => $this->jumlahFotoTerkirim($entriKirim, $uid), $uidList));

        return (int) ($entri['gambar']['jumlah'] ?? 0) > $jumlahTerkirim;
    }

    /**
     * Foto studi ini yang sudah sampai router: dihitung dari id foto Orthanc (fotoTerkirim). gambarTerkirim (angka)
     * hanya cadangan untuk data sebelum fotoTerkirim ada, atau saat Orthanc tak punya foto baru (lihat kirim()).
     */
    private function jumlahFotoTerkirim(array $entriKirim, string $uid): int
    {
        return max(count((array) ($entriKirim['fotoTerkirim'][$uid] ?? [])), (int) ($entriKirim['gambarTerkirim'][$uid] ?? 0));
    }

    /**
     * Studi bernomor ini yang perlu didorong ke router: belum pernah, atau fotonya bertambah sejak terakhir dikirim.
     * Hanya bila dokter sudah melihat foto lebih banyak (adaGambarBelumTerkirim) — sinkron PACS saja tidak memicu.
     * Semua studi wajib No. RM pasien kunjungan ini (pengaman kedua; ImagingStudy tak bisa dibatalkan).
     *
     * @return list<array{studyUid: string, jumlah: int, ulang: bool}>
     */
    private function studiPerluDikirim(array $entri, array $entriKirim, string $regNo): array
    {
        if (!$this->adaGambarBelumTerkirim($entri, $entriKirim)) {
            return [];
        }
        $studiKirimList = [];
        foreach (DB::table('rstxn_pacs_studis')->where('accession_no', (string) $entri['nomor'])->orderBy('studi_date')->get() as $studi) {
            if (trim((string) $studi->reg_no) !== trim($regNo)) {
                throw new \DomainException("Pemeriksaan {$entri['nomor']}: ada studi dengan No. RM {$studi->reg_no} (bukan pasien ini) — gambar tidak dikirim. Cek Gambar ulang.");
            }
            $jumlah = (int) $studi->jml_gambar;
            $uid = (string) $studi->study_uid;
            $pernahDikirim = isset($entriKirim['fotoTerkirim'][$uid]) || isset($entriKirim['gambarTerkirim'][$uid]);
            if (!$pernahDikirim || $jumlah > $this->jumlahFotoTerkirim($entriKirim, $uid)) {
                $studiKirimList[] = ['studyUid' => $uid, 'jumlah' => $jumlah, 'ulang' => $studi->router_status === 'T'];
            }
        }

        return $studiKirimList;
    }

    /** Entri yang tidak dibatalkan. */
    private function entriAktifList(array $dataKunjungan): array
    {
        return array_values(array_filter((array) ($dataKunjungan['pemeriksaanAlat'] ?? []),
            fn($entri) => is_array($entri) && empty($entri['batal']) && filled($entri['nomor'] ?? null)));
    }

    /** Entri aktif yang bacaannya sudah TTD-E dan jenisnya dikirim ke SATUSEHAT — hanya ini yang dikirim. */
    private function entriTtdList(array $dataKunjungan): array
    {
        return array_values(array_filter($this->entriAktifList($dataKunjungan), fn($entri) => !empty($entri['bacaan']['ttd']) && PemeriksaanAlat::dikirimKeSatuSehat($entri)));
    }

    /** Hasil bacaan (HTML, tabel TinyMCE) → teks: sel tabel dipisah " : ", baris dipisah "; ". */
    private function teksBacaan(string $hasilBacaan): string
    {
        $teks = str_ireplace(['</td>', '</th>'], ' : ', $hasilBacaan);
        $teks = str_ireplace(['</tr>', '<br>', '<br/>', '<br />', '</p>', '</li>'], '; ', $teks);
        $teks = html_entity_decode(strip_tags($teks), ENT_QUOTES | ENT_HTML5);
        $teks = preg_replace('/\s*:\s*;\s*/', '; ', $teks) ?? $teks;     // sel terakhir tiap baris
        $teks = preg_replace('/\s+/', ' ', $teks) ?? $teks;
        $teks = preg_replace('/(;\s*)+/', '; ', $teks) ?? $teks;

        return trim($teks, " ;:");
    }
}
