<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 2. Encounter → Encounter class AMB (arrived → in-progress)
// │ Jalur       : RJ
// │ Arah data   : rjDate (arrived) · taskIdPelayanan.taskId4 (in-progress) · passStatus/kunjunganId/postInap
// │               (status pengunjung) + IHS pasien/dokter/poli → POST Encounter + PUT in-progress
// │ Simpan key  : satusehat.encounterId · encounterInProgress · encounterFinished · statusPasienBaruLama
// │               · encounterIsianAwal (sidik awal: dokter/poli/jam berubah → koreksi lewat Kirim manual, 2026-12-23)
// │ Dipakai oleh: kartu umum (modal SATUSEHAT RJ), antrean (pemicu TaskId4)
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\EncounterTrait;
use App\Services\SatuSehat\BatalLayanan\TundaBatalEncounterTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\SidikEncounterAwalTrait;
use App\Support\IhsPasienSatuSehat;
use App\Support\TaskIdAntrean;
use App\Support\Terminologi\B01EncounterNovelty;
use Carbon\Carbon;

/**
 * Buat Encounter RJ: status datang (arrived, jam daftar), lalu masuk ruang periksa (in-progress, TaskId4).
 * TaskId4 belum ada → hanya arrived; Kirim lagi setelah pasien dipanggil poli.
 * Sebelum POST dicari dulu lewat identifier `RJ-{rjNo}` — sudah ada → id dipulihkan, tidak dibuat ulang.
 */
class EncounterRj extends LangkahKirim
{
    use EncounterTrait, SidikEncounterAwalTrait, TundaBatalEncounterTrait;

    public function __construct(protected SumberDataRj $sumberDataRj) {}

    public function nama(): string
    {
        return 'encounter';
    }

    public function judul(): string
    {
        return 'Kunjungan (Encounter)';
    }

    public function keterangan(): string
    {
        return 'Kunjungan pasien ke RS.';
    }

    public function keyMilik(): array
    {
        return ['encounterId', 'encounterInProgress', 'encounterFinished', 'statusPasienBaruLama', 'encounterDibatalkan', 'encounterSelesaiSidik', 'encounterIsianAwal'];
    }

    /** encounter & encounter-selesai sama-sama mengubah Encounter → satu kunci. */
    public function namaKunci(): string
    {
        return 'encounter';
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        // Antrean dibatalkan (Task 99) — patokan batal kunjungan untuk SATUSEHAT (status F kasir bisa
        // dikembalikan, Task 99 tidak). Belum terkirim → tak dikirim; sudah terkirim → PUT cancelled.
        if (TaskIdAntrean::waktuTask99($konteks->dataKunjungan) !== '') {
            return $this->batalkanLewatTask99($konteks);
        }

        if ($konteks->satuSehat('encounterId') && $konteks->satuSehat('encounterInProgress')) {
            // Dokter/poli/jam berubah sesudah terkirim → koreksi lewat Kirim manual (SidikEncounterAwalTrait).
            return $this->perbaruiEncounterAwal($konteks, (string) $konteks->satuSehat('encounterId'), $this->isianAwalRj($konteks->dataKunjungan))
                ?? HasilKirim::sudahTerkirim('Encounter sudah terkirim (datang + masuk ruang periksa).');
        }

        $dataKunjunganRj = $konteks->dataKunjungan;
        $ihsPasien = $this->pastikanIhsPasien($dataKunjunganRj);
        $ihsDokter = $this->sumberDataRj->ihsDokter($dataKunjunganRj) ?: throw new \DomainException('Dokter IHS Number kosong.');
        $ihsPoli = $this->sumberDataRj->ihsPoli($dataKunjunganRj) ?: throw new \DomainException('Poli IHS Number kosong.');
        // period.start wajib — kosong ditolak, bukan diisi jam sekarang. Salah jam sesudah terkirim → koreksi manual.
        $tanggalDaftar = $this->sumberDataRj->tanggal((string) ($dataKunjunganRj['rjDate'] ?? ''), 'Tanggal kunjungan (rj_date)');

        $catatanPulih = '';
        if (!$konteks->satuSehat('encounterId')) {
            $statusPasienBaruLama = B01EncounterNovelty::rawatJalan($dataKunjunganRj);
            $encounterLama = $this->cariEncounterLewatIdentifier($konteks->noKunjungan, $ihsPasien);
            if ($encounterLama !== null) {
                $statusEncounterLama = (string) ($encounterLama['status'] ?? '');
                $konteks->simpan([
                    'encounterId' => $encounterLama['id'],
                    'encounterInProgress' => in_array($statusEncounterLama, ['in-progress', 'finished'], true),
                    'encounterFinished' => $statusEncounterLama === 'finished',
                    'statusPasienBaruLama' => $statusPasienBaruLama,
                ]);
                $catatanPulih = ' (dipulihkan dari SATUSEHAT, tidak dikirim ulang)';
            } else {
                $responsEncounterBaru = $this->createNewEncounter([
                    'encounterId' => 'RJ-' . $konteks->noKunjungan,
                    'patientId' => $ihsPasien,
                    'patientName' => (string) ($dataKunjunganRj['regName'] ?? ''),
                    'practitionerId' => $ihsDokter,
                    'practitionerName' => (string) ($dataKunjunganRj['drDesc'] ?? ''),
                    'locationId' => $ihsPoli,
                    'class_code' => 'AMB',
                    'startDate' => $tanggalDaftar->toIso8601String(),
                    'statusPasienBaruLama' => $statusPasienBaruLama,
                    // Terisi hanya untuk pasien rujukan masuk (Encounter.basedOn) — lihat catatan di
                    // EncounterTrait::buildBaseEncounterPayload(). Dipindah dari kartu Volt lama rj/⚡kirim-encounter.
                    'serviceRequestId' => (string) ($dataKunjunganRj['rujukanMasuk']['serviceRequestId'] ?? ''),
                ]);
                // Simpan SEGERA: bila in-progress di bawah gagal, id ini tetap tercatat.
                $konteks->simpan(['encounterId' => $responsEncounterBaru['id'] ?? throw new \RuntimeException('SATUSEHAT tidak mengembalikan id Encounter.'), 'statusPasienBaruLama' => $statusPasienBaruLama]);
            }
        }

        $encounterId = $konteks->satuSehat('encounterId');
        if ($konteks->satuSehat('encounterInProgress')) {
            return HasilKirim::sukses("Encounter terkirim: {$encounterId}{$catatanPulih}.");
        }

        $jamMasukRuang = $this->sumberDataRj->jamMasukRuang($dataKunjunganRj);
        if ($jamMasukRuang === '') {
            return HasilKirim::info("Encounter terkirim (status datang): {$encounterId}{$catatanPulih}. "
                . 'Masuk ruang periksa menyusul setelah TaskId4 (pasien dipanggil poli) tercatat — tekan Kirim lagi.');
        }

        $this->kirimMasukRuang($konteks, $jamMasukRuang, $tanggalDaftar, $ihsPoli);

        return HasilKirim::sukses("Encounter berhasil dikirim: {$encounterId}{$catatanPulih}.");
    }

    public function teksPratinjauKosong(): string
    {
        return 'Data kunjungan belum lengkap — lihat pesan saat menekan Kirim.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $dataKunjunganRj = $konteks->dataKunjungan;
        $tanggalKunjunganTeks = trim((string) ($dataKunjunganRj['rjDate'] ?? ''));
        $jamMasukRuang = $this->sumberDataRj->jamMasukRuang($dataKunjunganRj);

        return [
            ['label' => 'Pasien', 'nilai' => (string) ($dataKunjunganRj['regName'] ?? '-'), 'ket' => 'No. RM ' . ($dataKunjunganRj['regNo'] ?? '-')],
            ['label' => 'Dokter', 'nilai' => (string) ($dataKunjunganRj['drDesc'] ?? '-')],
            ['label' => 'Waktu mulai (period.start)', 'nilai' => $tanggalKunjunganTeks ?: '(KOSONG — Kirim akan ditolak)',
             'ket' => $tanggalKunjunganTeks ? 'status arrived (jam pendaftaran); salah jam sesudah terkirim → dikoreksi lewat Kirim manual' : 'betulkan dulu di pendaftaran'],
            ['label' => 'Masuk ruang periksa (in-progress)', 'nilai' => $jamMasukRuang ?: '(belum ada TaskId4)',
             'ket' => $jamMasukRuang ? 'TaskId4: mulai dilayani poli' : 'dikirim menyusul begitu pasien dipanggil poli'],
            ['label' => 'Kelas kunjungan', 'nilai' => 'AMB (rawat jalan)'],
            ...B01EncounterNovelty::ringkas(B01EncounterNovelty::rawatJalan($dataKunjunganRj)),
        ];
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '');
        $waktuTask99 = TaskIdAntrean::waktuTask99($konteks->dataKunjungan);
        if ($waktuTask99 !== '') {
            if ($encounterId === '') {
                return new KeadaanKartu(bisaDikirim: false, labelTombol: 'Tidak dikirim',
                    catatanList: [KeadaanKartu::catatan("Antrean dibatalkan (Batal Layanan, {$waktuTask99}) — Encounter tidak dikirim.", 'biasa')]);
            }
            if ($konteks->satuSehat('encounterDibatalkan')) {
                return new KeadaanKartu(terkirim: true, bisaDikirim: false, labelTombol: 'Dibatalkan', catatanList: [
                    KeadaanKartu::catatan("ID: {$encounterId}", 'sukses'),
                    KeadaanKartu::catatan('Dibatalkan di SATUSEHAT (cancelled) karena Batal Layanan.', 'biasa'),
                ]);
            }

            return new KeadaanKartu(terkirim: true, labelTombol: 'Batalkan', perluUpdate: true, teksBadge: 'Perlu dibatalkan', catatanList: [
                KeadaanKartu::catatan("ID: {$encounterId}", 'sukses'),
                KeadaanKartu::catatan("Antrean dibatalkan (Batal Layanan, {$waktuTask99}) — Encounter perlu dibatalkan di SATUSEHAT.", 'peringatan'),
            ]);
        }
        $masukRuang = (bool) $konteks->satuSehat('encounterInProgress');
        $catatanList = [];
        if ($encounterId !== '') {
            $catatanList[] = KeadaanKartu::catatan("ID: {$encounterId}", 'sukses');
            if (!$masukRuang) {
                $catatanList[] = KeadaanKartu::catatan('Status datang terkirim — masuk ruang periksa menunggu TaskId4.', 'peringatan');
            }
        }

        return new KeadaanKartu(
            terkirim: $encounterId !== '' && $masukRuang,
            labelTombol: $encounterId === '' ? 'Kirim' : ($masukRuang ? 'Terkirim' : 'Kirim Masuk Ruang'),
            catatanList: $catatanList,
        );
    }

    /** Task 99: Encounter yang sudah terkirim → GET, tutup riwayat status, status cancelled, PUT (diuji staging 2026-12-19). */
    private function batalkanLewatTask99(KonteksKirim $konteks): HasilKirim
    {
        $hasilTundaBatalEncounter = $this->tundaBatalEncounterBilaLayananBelumBeres($konteks);
        if ($hasilTundaBatalEncounter !== null) {
            return $hasilTundaBatalEncounter;
        }

        $encounterId = (string) $konteks->satuSehat('encounterId', '');
        if ($encounterId === '') {
            // Terkirim tapi id-nya tak sempat tersimpan → dipulihkan dulu supaya ikut dibatalkan.
            $encounterId = (string) ($this->cariEncounterLewatIdentifier($konteks->noKunjungan, $this->sumberDataRj->ihsPasien($konteks->dataKunjungan))['id'] ?? '');
            if ($encounterId !== '') {
                $konteks->simpan(['encounterId' => $encounterId]);
            }
        }
        if ($encounterId === '') {
            return HasilKirim::dilewati('Antrean dibatalkan (Batal Layanan) — Encounter tidak dikirim ke SATUSEHAT.');
        }
        if ($konteks->satuSehat('encounterDibatalkan')) {
            return HasilKirim::sudahTerkirim('Encounter sudah dibatalkan di SATUSEHAT (Batal Layanan).');
        }

        $this->batalkanEncounterTerkirim($encounterId, $this->sumberDataRj->tanggal(TaskIdAntrean::waktuTask99($konteks->dataKunjungan), 'Waktu Task 99'));
        $konteks->simpan(['encounterDibatalkan' => now()->format('d/m/Y H:i:s')]);

        return HasilKirim::sukses("Encounter {$encounterId} dibatalkan di SATUSEHAT (Batal Layanan).");
    }

    // ───────────────────────────── dipakai juga EncounterSelesaiRj ─────────────────────────────

    /**
     * Status in-progress. Jam = TaskId4, dijepit agar tidak mendahului jam daftar
     * (SATUSEHAT menolak riwayat status yang mundur).
     */
    protected function kirimMasukRuang(KonteksKirim $konteks, string $jamMasukRuang, Carbon $tanggalDaftar, string $ihsPoli): void
    {
        $mulaiIso = $this->waktuTerakhir(
            $tanggalDaftar->toIso8601String(),
            $this->sumberDataRj->tanggal($jamMasukRuang, 'Jam masuk ruang periksa (TaskId4)')->toIso8601String()
        );
        $this->startRoomEncounter($konteks->satuSehat('encounterId'), ['startDate' => $mulaiIso, 'locationId' => $ihsPoli]);
        $konteks->simpan(['encounterInProgress' => true, 'encounterIsianAwal' => $this->isianAwalRj($konteks->dataKunjungan)]);
    }

    /**
     * Isian EMR pembentuk Encounter awal RJ — dicatat saat masuk ruang terkirim, dibandingkan untuk koreksi.
     * Jam memakai aturan jepit yang sama dengan pengiriman (masuk ruang tak mendahului jam daftar).
     */
    protected function isianAwalRj(array $dataKunjunganRj): array
    {
        $waktuDatangIso = $this->sumberDataRj->tanggal((string) ($dataKunjunganRj['rjDate'] ?? ''), 'Tanggal kunjungan (rj_date)')->toIso8601String();
        $jamMasukRuang = $this->sumberDataRj->jamMasukRuang($dataKunjunganRj);

        return [
            'ihsDokter' => $this->sumberDataRj->ihsDokter($dataKunjunganRj),
            'namaDokter' => (string) ($dataKunjunganRj['drDesc'] ?? ''),
            'ihsLokasi' => $this->sumberDataRj->ihsPoli($dataKunjunganRj),
            'namaLokasi' => (string) ($dataKunjunganRj['poliDesc'] ?? ''),
            'waktuDatang' => $waktuDatangIso,
            'waktuTriase' => '',
            'waktuMasukRuang' => $jamMasukRuang === '' ? ''
                : $this->waktuTerakhir($waktuDatangIso, $this->sumberDataRj->tanggal($jamMasukRuang, 'Jam masuk ruang periksa (TaskId4)')->toIso8601String()),
        ];
    }

    // ───────────────────────────────────────── bantuan ─────────────────────────────────────────

    /**
     * IHS pasien; kosong → cari/daftarkan dengan aturan pengaman Master Pasien.
     * Gangguan (jaringan/token/Kemkes) = sementara (diulang antrean); masalah data = berhenti.
     */
    private function pastikanIhsPasien(array $dataKunjunganRj): string
    {
        $ihsPasien = $this->sumberDataRj->ihsPasien($dataKunjunganRj);
        $regNo = (string) ($dataKunjunganRj['regNo'] ?? '');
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

    /** Encounter ber-identifier `RJ-{rjNo}` yang SUDAH ada di SATUSEHAT, atau null. Hanya GET. */
    private function cariEncounterLewatIdentifier(string $noKunjungan, string $ihsPasien): ?array
    {
        $sistemIdentifier = 'http://sys-ids.kemkes.go.id/encounter/' . $this->organizationId;
        $nilaiIdentifier = 'RJ-' . $noKunjungan;
        try {
            $bundleEncounterIdentifier = $this->makeRequest('get', 'Encounter?identifier=' . rawurlencode("{$sistemIdentifier}|{$nilaiIdentifier}"));
        } catch (\Throwable) {
            try {
                // Cadangan bila server menolak parameter identifier: cari per pasien, saring di sini.
                $bundleEncounterIdentifier = $this->makeRequest('get', 'Encounter?subject=' . rawurlencode($ihsPasien));
            } catch (\Throwable) {
                return null;
            }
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
