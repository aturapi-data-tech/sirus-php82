<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 2. Encounter → Encounter (class IMP, lokasi = kamar)
// │ Jalur       : RI
// │ Arah data   : datadaftarri_json (regNo, drId DPJP, entryDate, roomId) · rsmst_rooms.room_uuid ·
// │               rsmst_trfrooms (jam masuk kamar saat pindah kamar)
// │ Menunjuk ke : Patient · Practitioner DPJP · Location kamar · ServiceRequest rujukan IGD → RI & rujukan masuk
// │               antar-RS (basedOn, bila ada — BasedOnRujukanMasukTrait)
// │ Urutan kirim: PERTAMA
// │ Simpan key  : satusehat.encounterId · encounterInProgress · encounterRooms · encounterFinished · rujukanRawatInapId
// │ Dipakai oleh: kartu umum (jalur RI)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-encounter (2026-12-20), logika sama: buat (arrived,
// │               start = entryDate) → in-progress di kamar pertama → tiap PINDAH KAMAR kamar lama ditutup
// │               (completed, end = jam masuk kamar baru) & kamar baru ditambahkan. Tautan UGD → RI lewat tabel kasir
// │               (RujukanRawatInapTrait). Tambahan model langkah: cari identifier `RI-{riHdrNo}` sebelum POST.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\EncounterTrait;
use App\Http\Traits\SATUSEHAT\RujukanRawatInapTrait;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\BasedOnRujukanMasukTrait;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Support\IhsPasienSatuSehat;
use App\Support\TaskIdAntrean;
use Carbon\Carbon;

/** Kunjungan rawat inap (Encounter IMP): dibuat → in-progress di kamar → kamar baru tiap pindah kamar. */
class EncounterRi extends LangkahKirim
{
    // EmrUGDTrait HANYA untuk RujukanRawatInapTrait (baca/tulis dokumen UGD asal).
    use EncounterTrait, RujukanRawatInapTrait, EmrUGDTrait, BasedOnRujukanMasukTrait;

    public function __construct(protected SumberDataRi $sumberDataRi) {}

    public function nama(): string
    {
        return 'encounter';
    }

    public function judul(): string
    {
        return 'Encounter (IMP)';
    }

    public function keterangan(): string
    {
        return 'Kunjungan rawat inap — akar, wajib pertama. Pindah kamar dikirim lewat kartu ini.';
    }

    public function keyMilik(): array
    {
        return ['encounterId', 'encounterInProgress', 'encounterRooms', 'encounterFinished', 'rujukanRawatInapId', 'encounterDibatalkan'];
    }

    /** encounter & encounter-selesai sama-sama mengubah Encounter → satu kunci. */
    public function namaKunci(): string
    {
        return 'encounter';
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        // Kunjungan dibatalkan (Task 99 RI, padanan UGD) — patokan batal di SATUSEHAT; Batal kasir RI hanya
        // administrasi & bisa dikembalikan. Belum terkirim → tak dikirim; sudah terkirim → PUT cancelled.
        if (TaskIdAntrean::waktuTask99($konteks->dataKunjungan) !== '') {
            return $this->batalkanLewatTask99Ri($konteks);
        }

        $dataKunjunganRi = $konteks->dataKunjungan;
        $kamarSekarang = (string) ($dataKunjunganRi['roomId'] ?? '');
        $kamarTercatatList = (array) $konteks->satuSehat('encounterRooms', []);
        if ($konteks->satuSehat('encounterId') && $konteks->satuSehat('encounterInProgress')
            && ($kamarSekarang === '' || in_array($kamarSekarang, $kamarTercatatList, true))) {
            return HasilKirim::sudahTerkirim('Encounter RI sudah terkirim (in-progress, kamar sekarang sudah tercatat).');
        }
        if ($konteks->satuSehat('encounterFinished')) {
            return HasilKirim::sudahTerkirim('Encounter RI sudah finished — pindah kamar tidak dikirim lagi.');
        }

        $ihsPasien = $this->pastikanIhsPasien($dataKunjunganRi);
        $ihsDpjp = $this->sumberDataRi->ihsDokter($dataKunjunganRi) ?: throw new \DomainException('Dokter (DPJP) IHS Number kosong.');
        $ihsKamar = $this->sumberDataRi->ihsKamar($kamarSekarang)
            ?: throw new \DomainException('Kamar belum punya Location UUID. Daftarkan kamar sebagai Location SATUSEHAT dulu di Master Kamar.');
        // period.start dibekukan SATUSEHAT begitu Encounter terbentuk — kosong ditolak, bukan diisi jam sekarang.
        $tanggalMasukRi = $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)');

        $catatanTautanUgd = '';
        $peringatanRujukanMasuk = '';
        $catatanPulih = '';
        if (!$konteks->satuSehat('encounterId')) {
            $encounterLama = $this->cariEncounterLewatIdentifier($konteks->noKunjungan);
            if ($encounterLama !== null) {
                $statusEncounterLama = (string) ($encounterLama['status'] ?? '');
                $konteks->simpan([
                    'encounterId' => $encounterLama['id'],
                    'encounterInProgress' => in_array($statusEncounterLama, ['in-progress', 'finished'], true),
                    'encounterFinished' => $statusEncounterLama === 'finished',
                    // Kamar yang sudah tercatat di Encounter itu — supaya tidak dikira pindah kamar.
                    'encounterRooms' => $this->sumberDataRi->kamarDariLokasi(array_map(
                        fn($lokasiEncounter) => basename((string) ($lokasiEncounter['location']['reference'] ?? '')), (array) ($encounterLama['location'] ?? []))),
                ]);
                $catatanPulih = ' (dipulihkan dari SATUSEHAT, tidak dikirim ulang)';
            } else {
                // Pasien pindahan UGD → basedOn rujukan rawat inap dari Encounter UGD; tidak → Encounter biasa.
                $tautanRujukanUgd = $this->rujukanRawatInapDariUgd($konteks->noKunjungan, $tanggalMasukRi->toIso8601String(),
                    $ihsDpjp, (string) ($dataKunjunganRi['drDesc'] ?? ''));
                $catatanTautanUgd = $tautanRujukanUgd['catatan'];
                if ($tautanRujukanUgd['id'] !== null) {
                    $konteks->simpan(['rujukanRawatInapId' => $tautanRujukanUgd['id']]);
                    $catatanTautanUgd = 'tertaut ke IGD (UGD #' . $tautanRujukanUgd['ugdRjNo'] . ')';
                }
                // Pasien rujukan masuk antar-RS (node rujukanMasuk disalin dari UGD saat transfer inap) → basedOn
                // rujukan resminya, ditambahkan di samping tautan IGD → RI.
                $rujukanMasukRi = $this->serviceRequestRujukanMasuk($dataKunjunganRi,
                    fn(string $serviceRequestId, string $noRujukan) => $this->sumberDataRi->catatRujukanResmi($konteks->noKunjungan, $serviceRequestId, $noRujukan));
                $peringatanRujukanMasuk = $rujukanMasukRi['peringatan'];
                $responsEncounterBaru = $this->createNewEncounter([
                    'basedOn' => $tautanRujukanUgd['id'],
                    'serviceRequestId' => $rujukanMasukRi['serviceRequestId'],
                    'encounterId' => 'RI-' . $konteks->noKunjungan,
                    'patientId' => $ihsPasien,
                    'patientName' => (string) ($dataKunjunganRi['regName'] ?? ''),
                    'practitionerId' => $ihsDpjp,
                    'practitionerName' => (string) ($dataKunjunganRi['drDesc'] ?? ''),
                    'locationId' => $ihsKamar,
                    'class_code' => 'IMP',
                    'startDate' => $tanggalMasukRi->toIso8601String(),
                ]);
                // Simpan SEGERA: bila in-progress di bawah gagal, id ini tetap tercatat.
                $konteks->simpan(['encounterId' => $responsEncounterBaru['id'] ?? throw new \RuntimeException('SATUSEHAT tidak mengembalikan id Encounter.')]);
            }
        }

        $encounterId = (string) $konteks->satuSehat('encounterId');
        $catatanKamar = '';
        if (!$konteks->satuSehat('encounterInProgress')) {
            $this->kirimMasukKamarPertama($konteks, $tanggalMasukRi, $ihsKamar, $kamarSekarang);
        } elseif ($kamarSekarang !== '' && !in_array($kamarSekarang, (array) $konteks->satuSehat('encounterRooms', []), true)) {
            $this->tambahKamarEncounter($encounterId, $ihsKamar, $this->sumberDataRi->jamMasukKamar($konteks->noKunjungan, $kamarSekarang));
            $konteks->simpan(['encounterRooms' => [...(array) $konteks->satuSehat('encounterRooms', []), $kamarSekarang]]);
            $catatanKamar = ' — pindah kamar ke ' . ((string) ($dataKunjunganRi['roomDesc'] ?? '') ?: $kamarSekarang);
        }

        $tautanUgdBelum = $catatanTautanUgd !== '' && !$konteks->satuSehat('rujukanRawatInapId');
        $pesanHasilEncounter = "Encounter RI dikirim: {$encounterId}{$catatanPulih}{$catatanKamar}" . ($catatanTautanUgd !== '' ? " — {$catatanTautanUgd}" : '')
            . ($peringatanRujukanMasuk !== '' ? " — {$peringatanRujukanMasuk}" : '');

        return ($tautanUgdBelum || $peringatanRujukanMasuk !== '') ? HasilKirim::peringatan($pesanHasilEncounter) : HasilKirim::sukses($pesanHasilEncounter . '.');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Data kunjungan belum lengkap — lihat pesan saat menekan Kirim.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $dataKunjunganRi = $konteks->dataKunjungan;
        $tanggalMasukRiTeks = trim((string) ($dataKunjunganRi['entryDate'] ?? ''));
        $kamarSekarang = (string) ($dataKunjunganRi['roomId'] ?? '');

        return [
            ['label' => 'Pasien', 'nilai' => (string) ($dataKunjunganRi['regName'] ?? '-'), 'ket' => 'No. RM ' . ($dataKunjunganRi['regNo'] ?? '-')],
            ['label' => 'DPJP', 'nilai' => (string) ($dataKunjunganRi['drDesc'] ?? '-')],
            ['label' => 'Waktu mulai (period.start)', 'nilai' => $tanggalMasukRiTeks ?: '(KOSONG — Kirim akan ditolak)',
             'ket' => $tanggalMasukRiTeks ? 'dibekukan di SATUSEHAT begitu Encounter terbentuk' : 'betulkan dulu di pendaftaran'],
            ['label' => 'Kamar sekarang', 'nilai' => ((string) ($dataKunjunganRi['roomDesc'] ?? '') ?: '-'),
             'ket' => $this->sumberDataRi->ihsKamar($kamarSekarang) !== '' ? 'Location terdaftar' : 'Location UUID kosong — daftarkan di Master Kamar'],
            ['label' => 'Kelas kunjungan', 'nilai' => 'IMP (rawat inap)'],
        ];
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '');
        $waktuTask99 = TaskIdAntrean::waktuTask99($konteks->dataKunjungan);
        if ($waktuTask99 !== '') {
            if ($encounterId === '') {
                return new KeadaanKartu(bisaDikirim: false, labelTombol: 'Tidak dikirim',
                    catatanList: [KeadaanKartu::catatan("Kunjungan dibatalkan (Task 99, {$waktuTask99}) — Encounter tidak dikirim.", 'biasa')]);
            }
            if ($konteks->satuSehat('encounterDibatalkan')) {
                return new KeadaanKartu(terkirim: true, bisaDikirim: false, labelTombol: 'Dibatalkan', catatanList: [
                    KeadaanKartu::catatan("ID: {$encounterId}", 'sukses'),
                    KeadaanKartu::catatan('Dibatalkan di SATUSEHAT (cancelled) karena Task 99.', 'biasa'),
                ]);
            }

            return new KeadaanKartu(terkirim: true, labelTombol: 'Batalkan', perluUpdate: true, teksBadge: 'Perlu dibatalkan', catatanList: [
                KeadaanKartu::catatan("ID: {$encounterId}", 'sukses'),
                KeadaanKartu::catatan("Kunjungan dibatalkan (Task 99, {$waktuTask99}) — Encounter perlu dibatalkan di SATUSEHAT.", 'peringatan'),
            ]);
        }
        $masukKamar = (bool) $konteks->satuSehat('encounterInProgress');
        $kamarSekarang = (string) ($konteks->dataKunjungan['roomId'] ?? '');
        $kamarTercatatList = (array) $konteks->satuSehat('encounterRooms', []);
        $pindahKamarBelumDikirim = $encounterId !== '' && $masukKamar && !$konteks->satuSehat('encounterFinished')
            && $kamarSekarang !== '' && !in_array($kamarSekarang, $kamarTercatatList, true);

        $catatanList = [];
        if ($encounterId !== '') {
            $statusTerakhir = $konteks->satuSehat('encounterFinished') ? 'finished' : ($masukKamar ? 'in-progress' : 'arrived');
            $catatanList[] = KeadaanKartu::catatan("ID: {$encounterId} · {$statusTerakhir} · " . count($kamarTercatatList) . ' kamar tercatat', 'sukses');
        }
        if ($pindahKamarBelumDikirim) {
            $catatanList[] = KeadaanKartu::catatan('Pasien pindah ke ' . ((string) ($konteks->dataKunjungan['roomDesc'] ?? '') ?: $kamarSekarang) . ' — kamar baru belum dikirim.', 'peringatan');
        }

        return new KeadaanKartu(
            terkirim: $encounterId !== '' && $masukKamar,
            labelTombol: match (true) {
                $encounterId === '' => 'Kirim',
                !$masukKamar => 'Kirim Lanjutan',
                $pindahKamarBelumDikirim => 'Kirim Pindah Kamar',
                default => 'Terkirim',
            },
            catatanList: $catatanList,
            perluUpdate: $pindahKamarBelumDikirim,
        );
    }

    /** Task 99 RI: Encounter terkirim → cancelled (helper bersama EncounterTrait::batalkanEncounterTerkirim). */
    private function batalkanLewatTask99Ri(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '');
        if ($encounterId === '') {
            return HasilKirim::dilewati('Kunjungan dibatalkan (Task 99) — Encounter RI tidak dikirim ke SATUSEHAT.');
        }
        if ($konteks->satuSehat('encounterDibatalkan')) {
            return HasilKirim::sudahTerkirim('Encounter RI sudah dibatalkan di SATUSEHAT (Task 99).');
        }

        $this->batalkanEncounterTerkirim($encounterId, $this->sumberDataRi->tanggal(TaskIdAntrean::waktuTask99($konteks->dataKunjungan), 'Waktu Task 99'));
        $konteks->simpan(['encounterDibatalkan' => now()->format('d/m/Y H:i:s')]);

        return HasilKirim::sukses("Encounter RI {$encounterId} dibatalkan di SATUSEHAT (Task 99).");
    }

    // ───────────────────────────── dipakai juga EncounterSelesaiRi ─────────────────────────────

    /** in-progress di kamar pertama, mulai = tgl masuk; kamar dicatat supaya pindah kamar terdeteksi. */
    protected function kirimMasukKamarPertama(KonteksKirim $konteks, Carbon $tanggalMasukRi, string $ihsKamar, string $kamarSekarang): void
    {
        $this->startRoomEncounter((string) $konteks->satuSehat('encounterId'), ['startDate' => $tanggalMasukRi->toIso8601String(), 'locationId' => $ihsKamar]);
        $konteks->simpan(['encounterInProgress' => true, 'encounterRooms' => $kamarSekarang !== '' ? [$kamarSekarang] : []]);
    }

    /**
     * Pindah kamar: kamar aktif sebelumnya DITUTUP (completed, end = jam masuk kamar baru) lalu kamar baru
     * ditambahkan sebagai location[] aktif — tanpa mengubah status Encounter.
     */
    protected function tambahKamarEncounter(string $encounterId, string $ihsKamar, Carbon $jamMasukKamar): void
    {
        $encounterTersimpan = $this->getEncounter($encounterId);
        foreach ($encounterTersimpan['location'] ?? [] as $indeksLokasi => $lokasiEncounter) {
            if (($lokasiEncounter['status'] ?? '') === 'active' && empty($lokasiEncounter['period']['end'])) {
                $encounterTersimpan['location'][$indeksLokasi]['status'] = 'completed';
                $encounterTersimpan['location'][$indeksLokasi]['period']['end'] = $this->waktuTerakhir(
                    (string) ($lokasiEncounter['period']['start'] ?? ''), $jamMasukKamar->toIso8601String()
                );
            }
        }
        $encounterTersimpan['location'][] = [
            'location' => ['reference' => 'Location/' . $ihsKamar],
            'status' => 'active',
            'period' => ['start' => $jamMasukKamar->toIso8601String()],
        ];
        $this->makeRequest('put', "Encounter/{$encounterId}", $encounterTersimpan);
    }

    // ───────────────────────────────────────── bantuan ─────────────────────────────────────────

    /** IHS pasien; kosong → cari/daftarkan dengan aturan pengaman Master Pasien. Gangguan = sementara, data = berhenti. */
    private function pastikanIhsPasien(array $dataKunjunganRi): string
    {
        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi);
        $regNo = (string) ($dataKunjunganRi['regNo'] ?? '');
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

    /** Encounter ber-identifier `RI-{riHdrNo}` yang SUDAH ada di SATUSEHAT, atau null. Hanya GET. */
    private function cariEncounterLewatIdentifier(string $noKunjungan): ?array
    {
        $sistemIdentifier = 'http://sys-ids.kemkes.go.id/encounter/' . $this->organizationId;
        $nilaiIdentifier = 'RI-' . $noKunjungan;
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
