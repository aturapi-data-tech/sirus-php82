<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 2. Encounter → Encounter class AMB (arrived → in-progress)
// │ Jalur       : RJ
// │ Arah data   : rjDate (arrived) · taskIdPelayanan.taskId4 (in-progress) · passStatus/kunjunganId/postInap
// │               (status pengunjung) + IHS pasien/dokter/poli → POST Encounter + PUT in-progress
// │ Simpan key  : satusehat.encounterId · encounterInProgress · encounterFinished · kebaruan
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
        return ['encounterId', 'encounterInProgress', 'encounterFinished', 'kebaruan'];
    }

    /** encounter & encounter-selesai sama-sama mengubah Encounter → satu kunci. */
    public function namaKunci(): string
    {
        return 'encounter';
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        if ($konteks->satuSehat('encounterId') && $konteks->satuSehat('encounterInProgress')) {
            return HasilKirim::sudahTerkirim('Encounter sudah terkirim (datang + masuk ruang periksa).');
        }

        $data = $konteks->dataKunjungan;
        $ihsPasien = $this->pastikanIhsPasien($data);
        $ihsDokter = $this->sumberDataRj->ihsDokter($data) ?: throw new \DomainException('Dokter IHS Number kosong.');
        $ihsPoli = $this->sumberDataRj->ihsPoli($data) ?: throw new \DomainException('Poli IHS Number kosong.');
        // period.start dibekukan SATUSEHAT begitu Encounter terbentuk — kosong ditolak, bukan diisi jam sekarang.
        $tanggalDaftar = $this->sumberDataRj->tanggal((string) ($data['rjDate'] ?? ''), 'Tanggal kunjungan (rj_date)');

        $catatanPulih = '';
        if (!$konteks->satuSehat('encounterId')) {
            $kebaruan = B01EncounterNovelty::rawatJalan($data);
            $encounterLama = $this->cariEncounterLewatIdentifier($konteks->noKunjungan, $ihsPasien);
            if ($encounterLama !== null) {
                $status = (string) ($encounterLama['status'] ?? '');
                $konteks->simpan([
                    'encounterId' => $encounterLama['id'],
                    'encounterInProgress' => in_array($status, ['in-progress', 'finished'], true),
                    'encounterFinished' => $status === 'finished',
                    'kebaruan' => $kebaruan,
                ]);
                $catatanPulih = ' (dipulihkan dari SATUSEHAT, tidak dikirim ulang)';
            } else {
                $respons = $this->createNewEncounter([
                    'encounterId' => 'RJ-' . $konteks->noKunjungan,
                    'patientId' => $ihsPasien,
                    'patientName' => (string) ($data['regName'] ?? ''),
                    'practitionerId' => $ihsDokter,
                    'practitionerName' => (string) ($data['drDesc'] ?? ''),
                    'locationId' => $ihsPoli,
                    'class_code' => 'AMB',
                    'startDate' => $tanggalDaftar->toIso8601String(),
                    'kebaruan' => $kebaruan,
                ]);
                // Simpan SEGERA: bila in-progress di bawah gagal, id ini tetap tercatat.
                $konteks->simpan(['encounterId' => $respons['id'] ?? throw new \RuntimeException('SATUSEHAT tidak mengembalikan id Encounter.'), 'kebaruan' => $kebaruan]);
            }
        }

        $encounterId = $konteks->satuSehat('encounterId');
        if ($konteks->satuSehat('encounterInProgress')) {
            return HasilKirim::sukses("Encounter terkirim: {$encounterId}{$catatanPulih}.");
        }

        $jamMasukRuang = $this->sumberDataRj->jamMasukRuang($data);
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
        $data = $konteks->dataKunjungan;
        $tanggal = trim((string) ($data['rjDate'] ?? ''));
        $jamMasukRuang = $this->sumberDataRj->jamMasukRuang($data);

        return [
            ['label' => 'Pasien', 'nilai' => (string) ($data['regName'] ?? '-'), 'ket' => 'No. RM ' . ($data['regNo'] ?? '-')],
            ['label' => 'Dokter', 'nilai' => (string) ($data['drDesc'] ?? '-')],
            ['label' => 'Waktu mulai (period.start)', 'nilai' => $tanggal ?: '(KOSONG — Kirim akan ditolak)',
             'ket' => $tanggal ? 'status arrived (jam pendaftaran); dibekukan di SATUSEHAT begitu Encounter terbentuk' : 'betulkan dulu di pendaftaran'],
            ['label' => 'Masuk ruang periksa (in-progress)', 'nilai' => $jamMasukRuang ?: '(belum ada TaskId4)',
             'ket' => $jamMasukRuang ? 'TaskId4: mulai dilayani poli' : 'dikirim menyusul begitu pasien dipanggil poli'],
            ['label' => 'Kelas kunjungan', 'nilai' => 'AMB (rawat jalan)'],
            ...B01EncounterNovelty::ringkas(B01EncounterNovelty::rawatJalan($data)),
        ];
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '');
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
    private function pastikanIhsPasien(array $data): string
    {
        $ihsPasien = $this->sumberDataRj->ihsPasien($data);
        $regNo = (string) ($data['regNo'] ?? '');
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
            $bundle = $this->makeRequest('get', 'Encounter?identifier=' . rawurlencode("{$sistemIdentifier}|{$nilaiIdentifier}"));
        } catch (\Throwable) {
            try {
                // Cadangan bila server menolak parameter identifier: cari per pasien, saring di sini.
                $bundle = $this->makeRequest('get', 'Encounter?subject=' . rawurlencode($ihsPasien));
            } catch (\Throwable) {
                return null;
            }
        }
        foreach ($bundle['entry'] ?? [] as $entri) {
            $encounter = $entri['resource'] ?? [];
            foreach ($encounter['identifier'] ?? [] as $identifier) {
                if (($identifier['system'] ?? '') === $sistemIdentifier && ($identifier['value'] ?? '') === $nilaiIdentifier && !empty($encounter['id'])) {
                    return $encounter;
                }
            }
        }

        return null;
    }
}
