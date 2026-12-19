<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 2. Encounter → Encounter class AMB (arrived → in-progress)
// │ Jalur       : RJ
// │ Arah data   : rjDate (arrived) · taskIdPelayanan.taskId4 (in-progress) · passStatus/kunjunganId/postInap
// │               (status pengunjung) + IHS pasien/dokter/poli → POST Encounter + PUT in-progress
// │ Simpan key  : satusehat.encounterId · encounterInProgress · encounterFinished · statusPasienBaruLama
// │ Dipakai oleh: kartu umum (modal SATUSEHAT RJ), antrean (pemicu TaskId4)
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\EncounterTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Support\IhsPasienSatuSehat;
use App\Support\Terminologi\B01EncounterNovelty;
use Carbon\Carbon;

/**
 * Buat Encounter RJ: status datang (arrived, jam daftar), lalu masuk ruang periksa (in-progress, TaskId4).
 * TaskId4 belum ada → hanya arrived; Kirim lagi setelah pasien dipanggil poli.
 * Sebelum POST dicari dulu lewat identifier `RJ-{rjNo}` — sudah ada → id dipulihkan, tidak dibuat ulang.
 */
class EncounterRj extends LangkahKirim
{
    use EncounterTrait;

    public function __construct(protected SumberDataRj $sumberDataRj) {}

    public function nama(): string
    {
        return 'encounter';
    }

    public function judul(): string
    {
        return 'Encounter';
    }

    public function keterangan(): string
    {
        return 'Kunjungan pasien ke RS.';
    }

    public function keyMilik(): array
    {
        return ['encounterId', 'encounterInProgress', 'encounterFinished', 'statusPasienBaruLama', 'encounterDibatalkan'];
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
        if (self::waktuTask99($konteks->dataKunjungan) !== '') {
            return $this->batalkanLewatTask99($konteks);
        }

        if ($konteks->satuSehat('encounterId') && $konteks->satuSehat('encounterInProgress')) {
            return HasilKirim::sudahTerkirim('Encounter sudah terkirim (datang + masuk ruang periksa).');
        }

        $dataKunjunganRj = $konteks->dataKunjungan;
        $ihsPasien = $this->pastikanIhsPasien($dataKunjunganRj);
        $ihsDokter = $this->sumberDataRj->ihsDokter($dataKunjunganRj) ?: throw new \DomainException('Dokter IHS Number kosong.');
        $ihsPoli = $this->sumberDataRj->ihsPoli($dataKunjunganRj) ?: throw new \DomainException('Poli IHS Number kosong.');
        // period.start dibekukan SATUSEHAT begitu Encounter terbentuk — kosong ditolak, bukan diisi jam sekarang.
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
             'ket' => $tanggalKunjunganTeks ? 'status arrived (jam pendaftaran); dibekukan di SATUSEHAT begitu Encounter terbentuk' : 'betulkan dulu di pendaftaran'],
            ['label' => 'Masuk ruang periksa (in-progress)', 'nilai' => $jamMasukRuang ?: '(belum ada TaskId4)',
             'ket' => $jamMasukRuang ? 'TaskId4: mulai dilayani poli' : 'dikirim menyusul begitu pasien dipanggil poli'],
            ['label' => 'Kelas kunjungan', 'nilai' => 'AMB (rawat jalan)'],
            ...B01EncounterNovelty::ringkas(B01EncounterNovelty::rawatJalan($dataKunjunganRj)),
        ];
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '');
        $waktuTask99 = self::waktuTask99($konteks->dataKunjungan);
        if ($waktuTask99 !== '') {
            if ($encounterId === '') {
                return new KeadaanKartu(bisaDikirim: false, labelTombol: 'Tidak dikirim',
                    catatanList: [KeadaanKartu::catatan("Antrean dibatalkan (Task 99, {$waktuTask99}) — Encounter tidak dikirim.", 'biasa')]);
            }
            if ($konteks->satuSehat('encounterDibatalkan')) {
                return new KeadaanKartu(terkirim: true, bisaDikirim: false, labelTombol: 'Dibatalkan', catatanList: [
                    KeadaanKartu::catatan("ID: {$encounterId}", 'sukses'),
                    KeadaanKartu::catatan('Dibatalkan di SATUSEHAT (cancelled) karena Task 99.', 'biasa'),
                ]);
            }

            return new KeadaanKartu(terkirim: true, labelTombol: 'Batalkan', perluUpdate: true, teksBadge: 'Perlu dibatalkan', catatanList: [
                KeadaanKartu::catatan("ID: {$encounterId}", 'sukses'),
                KeadaanKartu::catatan("Antrean dibatalkan (Task 99, {$waktuTask99}) — Encounter perlu dibatalkan di SATUSEHAT.", 'peringatan'),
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

    /** Stempel Task 99 (antrean dibatalkan) kunjungan RJ, '' bila belum. Dipakai juga MesinKirim (pengaman). */
    public static function waktuTask99(array $dataKunjungan): string
    {
        return trim((string) ($dataKunjungan['taskIdPelayanan']['taskId99'] ?? ''));
    }

    /** Task 99: Encounter yang sudah terkirim → GET, tutup riwayat status, status cancelled, PUT (diuji staging 2026-12-19). */
    private function batalkanLewatTask99(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '');
        if ($encounterId === '') {
            return HasilKirim::dilewati('Antrean dibatalkan (Task 99) — Encounter tidak dikirim ke SATUSEHAT.');
        }
        if ($konteks->satuSehat('encounterDibatalkan')) {
            return HasilKirim::sudahTerkirim('Encounter sudah dibatalkan di SATUSEHAT (Task 99).');
        }

        $encounterRjTersimpan = $this->makeRequest('get', "/Encounter/{$encounterId}");
        if (($encounterRjTersimpan['resourceType'] ?? '') !== 'Encounter') {
            throw new \RuntimeException("Encounter/{$encounterId} tidak terbaca dari SATUSEHAT — pembatalan ditunda.");
        }
        if (($encounterRjTersimpan['status'] ?? '') !== 'cancelled') {
            // Jam batal = stempel Task 99, dijepit agar tak mendahului riwayat status sebelumnya.
            $jamBatal = $this->sumberDataRj->tanggal(self::waktuTask99($konteks->dataKunjungan), 'Waktu Task 99');
            foreach ((array) ($encounterRjTersimpan['statusHistory'] ?? []) as $riwayatStatusEncounter) {
                $mulaiStatusEncounter = (string) ($riwayatStatusEncounter['period']['start'] ?? '');
                if ($mulaiStatusEncounter !== '' && Carbon::parse($mulaiStatusEncounter)->greaterThan($jamBatal)) {
                    $jamBatal = Carbon::parse($mulaiStatusEncounter);
                }
            }
            $waktuBatal = $jamBatal->toIso8601String();
            unset($encounterRjTersimpan['meta']);
            foreach ($encounterRjTersimpan['statusHistory'] ?? [] as $urutanRiwayatStatus => $riwayatStatusEncounter) {
                $encounterRjTersimpan['statusHistory'][$urutanRiwayatStatus]['period']['end'] ??= $waktuBatal;
            }
            $encounterRjTersimpan['statusHistory'][] = ['status' => 'cancelled', 'period' => ['start' => $waktuBatal, 'end' => $waktuBatal]];
            $encounterRjTersimpan['status'] = 'cancelled';
            $encounterRjTersimpan['period']['end'] = $waktuBatal;
            $this->makeRequest('put', "/Encounter/{$encounterId}", $encounterRjTersimpan);
        }
        $konteks->simpan(['encounterDibatalkan' => now()->format('d/m/Y H:i:s')]);

        return HasilKirim::sukses("Encounter {$encounterId} dibatalkan di SATUSEHAT (Task 99).");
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
        $konteks->simpan(['encounterInProgress' => true]);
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
