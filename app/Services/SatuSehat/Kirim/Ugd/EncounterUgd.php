<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 2. Encounter → Encounter (class EMER)
// │ Jalur       : UGD
// │ Arah data   : datadaftarugd_json (regNo, drId, rjDate, anamnesa.pengkajianPerawatan.jamDatang,
// │               screening.tanggalPelayanan, perencanaan.pengkajianMedis.waktuPemeriksaan)
// │ Menunjuk ke : Patient · Practitioner · Location IGD · ServiceRequest rujukan RJ → IGD & rujukan masuk antar-RS
// │               (basedOn, bila ada — BasedOnRujukanMasukTrait)
// │ Urutan kirim: PERTAMA
// │ Simpan key  : satusehat.encounterId · encounterTriaged · encounterInProgress · encounterFinished · rujukanIgdId
// │               · encounterIsianAwal (sidik awal: dokter/jam berubah → koreksi lewat Kirim manual, 2026-12-23)
// │ Dipakai oleh: kartu umum (jalur UGD)
// │ Catatan     : dipindah dari kartu Volt ugd/satu-sehat/⚡kirim-encounter (2026-12-20), logika sama:
// │               arrived (rj_date) → triaged (TTD Screening / jam datang, hanya bila tingkat triase ada) →
// │               in-progress (waktu pemeriksaan dokter), tiap status dijepit agar tak mundur. Kelas layanan
// │               WAJIB di IGD (reguler). Tautan RJ → UGD lewat tabel kasir (RujukanIgdTrait). Tambahan model
// │               langkah: cari identifier `UGD-{rjNo}` sebelum POST.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\EncounterTrait;
use App\Http\Traits\SATUSEHAT\RujukanIgdTrait;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Services\SatuSehat\BatalLayanan\TundaBatalEncounterTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\BasedOnRujukanMasukTrait;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\SidikEncounterAwalTrait;
use App\Support\IhsPasienSatuSehat;
use App\Support\TaskIdAntrean;
use App\Support\Terminologi\C06ObservationKedatanganIgd;

/** Kunjungan UGD (Encounter EMER): arrived → triaged → in-progress. Sudah in-progress → tidak dikirim lagi. */
class EncounterUgd extends LangkahKirim
{
    // EmrRJTrait HANYA untuk RujukanIgdTrait (baca/tulis dokumen RJ asal).
    use EncounterTrait, RujukanIgdTrait, EmrRJTrait, BasedOnRujukanMasukTrait, SidikEncounterAwalTrait, TundaBatalEncounterTrait;

    /** Kelas layanan IGD — WAJIB di Playbook IGD (serviceClass bertanda *); IGD selalu reguler. */
    protected const KELAS_LAYANAN_IGD = [
        'system' => 'http://terminology.kemkes.go.id/CodeSystem/locationServiceClass-Outpatient',
        'code' => 'reguler',
        'display' => 'Kelas Reguler',
    ];

    public function __construct(protected SumberDataUgd $sumberDataUgd) {}

    public function nama(): string
    {
        return 'encounter';
    }

    public function judul(): string
    {
        return 'Kunjungan UGD (Encounter)';
    }

    public function keterangan(): string
    {
        return 'Kunjungan UGD — akar, wajib pertama.';
    }

    public function keyMilik(): array
    {
        return ['encounterId', 'encounterTriaged', 'encounterInProgress', 'encounterFinished', 'encounterSelesaiSidik', 'encounterIsianAwal', 'rujukanIgdId', 'encounterDibatalkan', 'rujukanInternalDicabutId', 'rujukanInternalDicabut'];
    }

    /** encounter & encounter-selesai sama-sama mengubah Encounter → satu kunci. */
    public function namaKunci(): string
    {
        return 'encounter';
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        // Kunjungan dibatalkan (Task 99 UGD) — patokan batal di SATUSEHAT, sama dengan RJ (Batal Transaksi kasir
        // hanya administrasi & bisa dikembalikan). Belum terkirim → tak dikirim; sudah terkirim → PUT cancelled.
        if (TaskIdAntrean::waktuTask99($konteks->dataKunjungan) !== '') {
            return $this->batalkanLewatTask99Ugd($konteks);
        }

        // Pasien rujukan masuk dikirim RS perujuk sebelum nomor rujukannya terbit → Encounter terkirim tanpa
        // basedOn. Ditautkan belakangan di sini (kartu kuning "Perlu update" → Kirim) lewat PUT Encounter.
        $hasilTautanRujukanMasuk = null;
        if ($konteks->satuSehat('encounterId') && $this->rujukanMasukBelumTertaut($konteks->dataKunjungan)) {
            // Mode periksa (kartu dibuka): kuningnya sudah dari keadaan(). Jangan mencari / mencatat rujukan di sini —
            // dulu nomornya tercatat tanpa PUT, kartu jadi hijau padahal Encounter tetap tanpa basedOn.
            if ($this->modePeriksaPerubahan) {
                return HasilKirim::sudahTerkirim('');
            }
            $hasilTautanRujukanMasuk = $this->tautkanRujukanMasukKeEncounterTerkirim((string) $konteks->satuSehat('encounterId'), $konteks->dataKunjungan,
                fn(string $serviceRequestId, string $noRujukan) => $this->sumberDataUgd->catatRujukanResmi($konteks->noKunjungan, $serviceRequestId, $noRujukan));
        }

        if ($konteks->satuSehat('encounterId') && $konteks->satuSehat('encounterInProgress')) {
            if ($hasilTautanRujukanMasuk !== null) {
                return $hasilTautanRujukanMasuk['tertaut']
                    ? HasilKirim::sukses('Encounter UGD: ' . $hasilTautanRujukanMasuk['pesan'] . '.')
                    : HasilKirim::peringatan('Encounter UGD sudah terkirim, ' . $hasilTautanRujukanMasuk['pesan']);
            }

            // Dokter/jam berubah sesudah terkirim → koreksi lewat Kirim manual (SidikEncounterAwalTrait).
            return $this->perbaruiEncounterAwal($konteks, (string) $konteks->satuSehat('encounterId'), $this->isianAwalUgd($konteks))
                ?? HasilKirim::sudahTerkirim('Encounter UGD sudah terkirim (sampai in-progress).');
        }
        if ($hasilTautanRujukanMasuk !== null && !$hasilTautanRujukanMasuk['tertaut']) {
            $peringatanRujukanMasukAwal = $hasilTautanRujukanMasuk['pesan'];
        }

        $dataKunjunganUgd = $konteks->dataKunjungan;
        $ihsPasien = $this->pastikanIhsPasien($dataKunjunganUgd);
        $ihsDokter = $this->sumberDataUgd->ihsDokter($dataKunjunganUgd) ?: throw new \DomainException('Dokter IHS (dr_uuid) kosong.');
        $ihsLokasiIgd = $this->sumberDataUgd->ihsLokasiIgd();
        // period.start wajib — kosong ditolak, bukan diisi jam sekarang. Salah jam sesudah terkirim → koreksi manual.
        $tanggalMasukUgd = $this->sumberDataUgd->tanggal((string) ($dataKunjunganUgd['rjDate'] ?? ''), 'Tanggal masuk UGD (rj_date)');

        $catatanTautanRj = '';
        $peringatanRujukanMasuk = $peringatanRujukanMasukAwal ?? '';
        $catatanPulih = '';
        if (!$konteks->satuSehat('encounterId')) {
            $encounterLama = $this->cariEncounterLewatIdentifier($konteks->noKunjungan);
            if ($encounterLama !== null) {
                $statusEncounterLama = (string) ($encounterLama['status'] ?? '');
                $konteks->simpan([
                    'encounterId' => $encounterLama['id'],
                    'encounterTriaged' => in_array('triaged', array_column((array) ($encounterLama['statusHistory'] ?? []), 'status'), true),
                    'encounterInProgress' => in_array($statusEncounterLama, ['in-progress', 'finished'], true),
                    'encounterFinished' => $statusEncounterLama === 'finished',
                ]);
                $catatanPulih = ' (dipulihkan dari SATUSEHAT, tidak dikirim ulang)';
            } else {
                // Pasien pindahan RJ → basedOn rujukan ke IGD dari Encounter RJ; tidak → Encounter biasa.
                $tautanRujukanRj = $this->rujukanIgdDariRj($konteks->noKunjungan, $this->sumberDataUgd->waktuMasukUgd($dataKunjunganUgd)->toIso8601String(),
                    $ihsDokter, (string) ($dataKunjunganUgd['drDesc'] ?? ''));
                $catatanTautanRj = $tautanRujukanRj['catatan'];
                if ($tautanRujukanRj['id'] !== null) {
                    $konteks->simpan(['rujukanIgdId' => $tautanRujukanRj['id']]);
                    $catatanTautanRj = 'tertaut ke Rawat Jalan (RJ #' . $tautanRujukanRj['rjNo'] . ')';
                }
                // Pasien rujukan masuk antar-RS → basedOn rujukan resminya (ditambahkan di samping tautan RJ).
                $rujukanMasukUgd = $this->serviceRequestRujukanMasuk($dataKunjunganUgd,
                    fn(string $serviceRequestId, string $noRujukan) => $this->sumberDataUgd->catatRujukanResmi($konteks->noKunjungan, $serviceRequestId, $noRujukan));
                $peringatanRujukanMasuk = $rujukanMasukUgd['peringatan'];
                $responsEncounterBaru = $this->createNewEncounter([
                    'basedOn' => $tautanRujukanRj['id'],
                    'serviceRequestId' => $rujukanMasukUgd['serviceRequestId'],
                    'encounterId' => 'UGD-' . $konteks->noKunjungan,
                    'patientId' => $ihsPasien,
                    'patientName' => (string) ($dataKunjunganUgd['regName'] ?? ''),
                    'practitionerId' => $ihsDokter,
                    'practitionerName' => (string) ($dataKunjunganUgd['drDesc'] ?? ''),
                    'locationId' => $ihsLokasiIgd,
                    'class_code' => 'EMER',
                    'startDate' => $tanggalMasukUgd->toIso8601String(),
                    'kelasLayanan' => self::KELAS_LAYANAN_IGD,
                ]);
                // Simpan SEGERA: bila triaged/in-progress di bawah gagal, id ini tetap tercatat.
                $konteks->simpan(['encounterId' => $responsEncounterBaru['id'] ?? throw new \RuntimeException('SATUSEHAT tidak mengembalikan id Encounter.')]);
            }
        }

        $encounterId = (string) $konteks->satuSehat('encounterId');
        $catatanTriase = '';
        if (!$konteks->satuSehat('encounterInProgress')) {
            $waktuDatangIso = $tanggalMasukUgd->toIso8601String();
            $waktuTriaseIso = '';
            if (!$konteks->satuSehat('encounterTriaged')) {
                [$waktuTriaseIso, $catatanTriase] = $this->kirimTriase($konteks, $encounterId, $waktuDatangIso);
            }
            $this->kirimMasukRuang($konteks, $waktuTriaseIso ?: $waktuDatangIso, $ihsLokasiIgd);
        }

        $tautanRjBelum = $catatanTautanRj !== '' && !$konteks->satuSehat('rujukanIgdId');
        $pesanHasilEncounter = "Encounter UGD dikirim: {$encounterId}{$catatanPulih}{$catatanTriase}" . ($catatanTautanRj !== '' ? " — {$catatanTautanRj}" : '')
            . ($peringatanRujukanMasuk !== '' ? " — {$peringatanRujukanMasuk}" : '');

        return ($catatanTriase === '' && !$tautanRjBelum && $peringatanRujukanMasuk === '') ? HasilKirim::sukses($pesanHasilEncounter . '.') : HasilKirim::peringatan($pesanHasilEncounter);
    }

    public function teksPratinjauKosong(): string
    {
        return 'Data kunjungan belum lengkap — lihat pesan saat menekan Kirim.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $tanggalMasukUgdTeks = trim((string) ($dataKunjunganUgd['rjDate'] ?? ''));
        $tingkatTriase = C06ObservationKedatanganIgd::tingkatTriase($dataKunjunganUgd)['tingkat'];
        $jamTriase = $this->jamTriase($dataKunjunganUgd);
        $jamPeriksaDokter = trim((string) ($dataKunjunganUgd['perencanaan']['pengkajianMedis']['waktuPemeriksaan'] ?? ''));

        return [
            ['label' => 'Pasien', 'nilai' => (string) ($dataKunjunganUgd['regName'] ?? '-'), 'ket' => 'No. RM ' . ($dataKunjunganUgd['regNo'] ?? '-')],
            ['label' => 'Dokter', 'nilai' => (string) ($dataKunjunganUgd['drDesc'] ?? '-')],
            ['label' => 'Waktu mulai (period.start)', 'nilai' => $tanggalMasukUgdTeks ?: '(KOSONG — Kirim akan ditolak)',
             'ket' => $tanggalMasukUgdTeks ? 'salah jam sesudah terkirim → dikoreksi lewat Kirim manual' : 'betulkan dulu di pendaftaran'],
            ['label' => 'Triase (triaged)', 'nilai' => ($tingkatTriase !== '' && $jamTriase !== '') ? "{$tingkatTriase} · {$jamTriase}" : '(tidak dikirim)',
             'ket' => ($tingkatTriase !== '' && $jamTriase !== '') ? 'TTD Screening / jam datang' : 'tingkat/jam triase belum diisi (Screening / Pengkajian Perawat)'],
            ['label' => 'Diperiksa dokter (in-progress)', 'nilai' => $jamPeriksaDokter ?: '(belum diisi — pakai jam triase/datang)'],
            ['label' => 'Kelas kunjungan', 'nilai' => 'EMER (gawat darurat)', 'ket' => 'kelas layanan: Reguler'],
        ];
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '');
        $waktuTask99 = TaskIdAntrean::waktuTask99($konteks->dataKunjungan);
        if ($waktuTask99 !== '') {
            // Batal Transfer: rujukan internal yang ditunjuk kunjungan ini harus dicabut (revoked) dulu.
            $rujukanInternalDicabutId = (string) $konteks->satuSehat('rujukanInternalDicabutId', '');
            if ($rujukanInternalDicabutId !== '' && !$konteks->satuSehat('rujukanInternalDicabut')) {
                return new KeadaanKartu(terkirim: $encounterId !== '', labelTombol: 'Batalkan', perluUpdate: true, teksBadge: 'Perlu dibatalkan', catatanList: [
                    KeadaanKartu::catatan("Transfer dibatalkan (Batal Layanan, {$waktuTask99}) — rujukan internal {$rujukanInternalDicabutId} perlu dicabut"
                        . ($encounterId !== '' ? " dan Encounter {$encounterId} perlu dibatalkan" : '') . ' di SATUSEHAT.', 'peringatan'),
                ]);
            }
            if ($encounterId === '') {
                return new KeadaanKartu(bisaDikirim: false, labelTombol: 'Tidak dikirim',
                    catatanList: [KeadaanKartu::catatan("Kunjungan dibatalkan (Batal Layanan, {$waktuTask99}) — Encounter tidak dikirim.", 'biasa')]);
            }
            if ($konteks->satuSehat('encounterDibatalkan')) {
                return new KeadaanKartu(terkirim: true, bisaDikirim: false, labelTombol: 'Dibatalkan', catatanList: [
                    KeadaanKartu::catatan("ID: {$encounterId}", 'sukses'),
                    KeadaanKartu::catatan('Dibatalkan di SATUSEHAT (cancelled) karena Batal Layanan.', 'biasa'),
                ]);
            }

            return new KeadaanKartu(terkirim: true, labelTombol: 'Batalkan', perluUpdate: true, teksBadge: 'Perlu dibatalkan', catatanList: [
                KeadaanKartu::catatan("ID: {$encounterId}", 'sukses'),
                KeadaanKartu::catatan("Kunjungan dibatalkan (Batal Layanan, {$waktuTask99}) — Encounter perlu dibatalkan di SATUSEHAT.", 'peringatan'),
            ]);
        }
        $sudahTriase = (bool) $konteks->satuSehat('encounterTriaged');
        $masukRuang = (bool) $konteks->satuSehat('encounterInProgress');
        $catatanList = [];
        if ($encounterId !== '') {
            $statusTerakhir = $konteks->satuSehat('encounterFinished') ? 'finished' : ($masukRuang ? 'in-progress' : ($sudahTriase ? 'triaged' : 'arrived'));
            $catatanList[] = KeadaanKartu::catatan("ID: {$encounterId} · {$statusTerakhir}", 'sukses');
            if ($masukRuang && !$sudahTriase) {
                $catatanList[] = KeadaanKartu::catatan('tanpa status triaged', 'peringatan');
            }
        }

        // Pasien rujukan masuk yang Encounter-nya terkirim tanpa basedOn ke rujukan resmi (pasien dikirim sebelum
        // nomor rujukan terbit) → kuning sampai rujukan itu ditautkan.
        $rujukanMasukBelumTertaut = $encounterId !== '' && $this->rujukanMasukBelumTertaut($konteks->dataKunjungan);
        if ($rujukanMasukBelumTertaut) {
            $catatanList[] = KeadaanKartu::catatan('Rujukan resmi RS perujuk belum tertaut (basedOn) — kirim ulang setelah nomor rujukannya terbit.', 'peringatan');
        }

        return new KeadaanKartu(
            terkirim: $encounterId !== '' && $masukRuang,
            labelTombol: $rujukanMasukBelumTertaut ? 'Tautkan Rujukan' : ($encounterId === '' ? 'Kirim' : ($masukRuang ? 'Terkirim' : 'Kirim Lanjutan')),
            catatanList: $catatanList,
            perluUpdate: $rujukanMasukBelumTertaut,
        );
    }

    /** Task 99 UGD: Encounter terkirim → cancelled (helper bersama EncounterTrait::batalkanEncounterTerkirim). */
    private function batalkanLewatTask99Ugd(KonteksKirim $konteks): HasilKirim
    {
        // Batal Transfer: rujukan internal (ServiceRequest di Encounter asal) dicabut lebih dulu — Batal Transfer
        // memindahkan id-nya ke `rujukanInternalDicabutId` kunjungan ini. Tetap dijalankan walau Encounter tujuan
        // belum pernah terkirim (rujukan terbit tapi POST Encounter-nya gagal).
        $catatanRujukanDicabut = '';
        $rujukanInternalDicabutId = (string) $konteks->satuSehat('rujukanInternalDicabutId', '');
        if ($rujukanInternalDicabutId !== '' && !$konteks->satuSehat('rujukanInternalDicabut')) {
            $this->cabutServiceRequest($rujukanInternalDicabutId);
            $konteks->simpan(['rujukanInternalDicabut' => now()->format('d/m/Y H:i:s')]);
            $catatanRujukanDicabut = " Rujukan internal {$rujukanInternalDicabutId} dicabut (revoked).";
        }

        $hasilTundaBatalEncounter = $this->tundaBatalEncounterBilaLayananBelumBeres($konteks);
        if ($hasilTundaBatalEncounter !== null) {
            return $hasilTundaBatalEncounter;
        }

        $encounterId = (string) $konteks->satuSehat('encounterId', '');
        if ($encounterId === '') {
            // Terkirim tapi id-nya tak sempat tersimpan → dipulihkan dulu supaya ikut dibatalkan.
            $encounterId = (string) ($this->cariEncounterLewatIdentifier($konteks->noKunjungan)['id'] ?? '');
            if ($encounterId !== '') {
                $konteks->simpan(['encounterId' => $encounterId]);
            }
        }
        if ($encounterId === '') {
            return $catatanRujukanDicabut !== ''
                ? HasilKirim::sukses('Kunjungan dibatalkan (Batal Layanan) — Encounter UGD belum pernah dikirim.' . $catatanRujukanDicabut)
                : HasilKirim::dilewati('Kunjungan dibatalkan (Batal Layanan) — Encounter UGD tidak dikirim ke SATUSEHAT.');
        }
        if ($konteks->satuSehat('encounterDibatalkan')) {
            return HasilKirim::sudahTerkirim('Encounter UGD sudah dibatalkan di SATUSEHAT (Batal Layanan).');
        }

        $this->batalkanEncounterTerkirim($encounterId, $this->sumberDataUgd->tanggal(TaskIdAntrean::waktuTask99($konteks->dataKunjungan), 'Waktu Task 99'));
        $konteks->simpan(['encounterDibatalkan' => now()->format('d/m/Y H:i:s')]);

        return HasilKirim::sukses("Encounter UGD {$encounterId} dibatalkan di SATUSEHAT (Batal Layanan)." . $catatanRujukanDicabut);
    }

    // ───────────────────────────── dipakai juga EncounterSelesaiUgd ─────────────────────────────

    /**
     * Status triaged = penanda khas IGD. Jam = TTD Screening (instrumen triase); cadangan jam datang Pengkajian
     * Perawat — jam yang sama dipakai Observation triase di langkah Kedatangan. Tak boleh mendahului arrived.
     * Tanpa tingkat/jam triase → dilewati + dilaporkan.
     *
     * @return array{0: string, 1: string} [waktu triase ISO ('' = tidak dikirim), catatan untuk pesan]
     */
    protected function kirimTriase(KonteksKirim $konteks, string $encounterId, string $waktuDatangIso): array
    {
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $tingkatTriase = C06ObservationKedatanganIgd::tingkatTriase($dataKunjunganUgd)['tingkat'];
        $jamTriase = $this->jamTriase($dataKunjunganUgd);
        if ($tingkatTriase === '' || $jamTriase === '') {
            return ['', ' — TANPA status triaged: tingkat/jam triase belum diisi (Screening / Pengkajian Perawat)'];
        }
        // Sumber sama dengan Observation triase di langkah Kedatangan; tetap dijepit tak mendahului arrived.
        $waktuTriaseIso = $this->waktuTerakhir($waktuDatangIso, $this->sumberDataUgd->waktuTriaseUgd($dataKunjunganUgd));
        $this->tambahStatusEncounter($encounterId, 'triaged', $waktuTriaseIso);
        // Simpan segera: bila in-progress gagal, kirim ulang tak menambah triaged dobel.
        $konteks->simpan(['encounterTriaged' => true]);

        return [$waktuTriaseIso, ''];
    }

    /** in-progress = jam dokter memeriksa; belum ada → jam triase/datang. Tak boleh mendahului status sebelumnya. */
    protected function kirimMasukRuang(KonteksKirim $konteks, string $waktuSebelumnyaIso, string $ihsLokasiIgd): void
    {
        $jamPeriksaDokter = trim((string) ($konteks->dataKunjungan['perencanaan']['pengkajianMedis']['waktuPemeriksaan'] ?? ''));
        $waktuMulaiIso = $this->waktuTerakhir($waktuSebelumnyaIso,
            $jamPeriksaDokter !== '' ? $this->sumberDataUgd->tanggal($jamPeriksaDokter, 'Waktu pemeriksaan dokter')->toIso8601String() : '');
        $this->startRoomEncounter((string) $konteks->satuSehat('encounterId'), ['startDate' => $waktuMulaiIso, 'locationId' => $ihsLokasiIgd]);
        $konteks->simpan(['encounterInProgress' => true]);
        $konteks->simpan(['encounterIsianAwal' => $this->isianAwalUgd($konteks)]);
    }

    /**
     * Isian EMR pembentuk Encounter awal UGD — dicatat saat masuk ruang terkirim, dibandingkan untuk koreksi.
     * Aturan jepit sama dengan pengiriman; jam triase hanya bila status triaged memang terkirim.
     */
    protected function isianAwalUgd(KonteksKirim $konteks): array
    {
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $waktuDatangIso = $this->sumberDataUgd->waktuMasukUgd($dataKunjunganUgd)->toIso8601String();
        $waktuTriaseIso = $konteks->satuSehat('encounterTriaged') ? $this->waktuTerakhir($waktuDatangIso, $this->sumberDataUgd->waktuTriaseUgd($dataKunjunganUgd)) : '';
        $jamPeriksaDokter = trim((string) ($dataKunjunganUgd['perencanaan']['pengkajianMedis']['waktuPemeriksaan'] ?? ''));

        return [
            'ihsDokter' => $this->sumberDataUgd->ihsDokter($dataKunjunganUgd),
            'namaDokter' => (string) ($dataKunjunganUgd['drDesc'] ?? ''),
            'ihsLokasi' => $this->sumberDataUgd->ihsLokasiIgd(),
            'namaLokasi' => 'IGD',
            'waktuDatang' => $waktuDatangIso,
            'waktuTriase' => $waktuTriaseIso,
            'waktuMasukRuang' => $this->waktuTerakhir($waktuTriaseIso ?: $waktuDatangIso,
                $jamPeriksaDokter !== '' ? $this->sumberDataUgd->tanggal($jamPeriksaDokter, 'Waktu pemeriksaan dokter')->toIso8601String() : ''),
        ];
    }

    protected function jamTriase(array $dataKunjunganUgd): string
    {
        return trim((string) ($dataKunjunganUgd['screening']['tanggalPelayanan'] ?? ''))
            ?: trim((string) ($dataKunjunganUgd['anamnesa']['pengkajianPerawatan']['jamDatang'] ?? ''));
    }

    // ───────────────────────────────────────── bantuan ─────────────────────────────────────────

    /** IHS pasien; kosong → cari/daftarkan dengan aturan pengaman Master Pasien. Gangguan = sementara, data = berhenti. */
    private function pastikanIhsPasien(array $dataKunjunganUgd): string
    {
        $ihsPasien = $this->sumberDataUgd->ihsPasien($dataKunjunganUgd);
        $regNo = (string) ($dataKunjunganUgd['regNo'] ?? '');
        if ($ihsPasien !== '' || $regNo === '') {
            return $ihsPasien ?: throw new \DomainException('Patient IHS Number kosong — No. RM tidak ada.');
        }

        $hasilCariIhsPasien = (new IhsPasienSatuSehat())->pastikanDariMaster($regNo);
        $ihsPasien = (string) ($hasilCariIhsPasien['ihs'] ?? '');
        if ($ihsPasien !== '') {
            return $ihsPasien;
        }
        if (($hasilCariIhsPasien['status'] ?? null) === IhsPasienSatuSehat::GAGAL) {
            throw new \RuntimeException('Patient IHS Number belum didapat - ' . $hasilCariIhsPasien['pesan']);
        }
        throw new \DomainException('Patient IHS Number kosong. ' . ($hasilCariIhsPasien['pesan'] ?? 'Daftarkan pasien ke SATUSEHAT dulu via Master Pasien.'));
    }

    /** Encounter ber-identifier `UGD-{rjNo}` yang SUDAH ada di SATUSEHAT, atau null. Hanya GET. */
    private function cariEncounterLewatIdentifier(string $noKunjungan): ?array
    {
        $sistemIdentifier = 'http://sys-ids.kemkes.go.id/encounter/' . $this->organizationId;
        $nilaiIdentifier = 'UGD-' . $noKunjungan;
        try {
            $bundleEncounterIdentifier = $this->makeRequest('get', 'Encounter?identifier=' . rawurlencode("{$sistemIdentifier}|{$nilaiIdentifier}"));
        } catch (\Throwable) {
            return null;
        }
        foreach ($bundleEncounterIdentifier['entry'] ?? [] as $entriBundleEncounter) {
            $encounter = $entriBundleEncounter['resource'] ?? [];
            foreach ($encounter['identifier'] ?? [] as $identifierEncounter) {
                if (($identifierEncounter['system'] ?? '') === $sistemIdentifier && ($identifierEncounter['value'] ?? '') === $nilaiIdentifier && !empty($encounter['id'])) {
                    return $encounter;
                }
            }
        }

        return null;
    }
}
