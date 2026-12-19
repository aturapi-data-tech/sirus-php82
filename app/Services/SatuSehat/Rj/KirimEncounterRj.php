<?php

namespace App\Services\SatuSehat\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 2. Encounter → Encounter class AMB (arrived → in-progress → finished)
// │ Jalur       : RJ
// │ Arah data   : datadaftarpolirj_json (rjDate, taskIdPelayanan.taskId4/5/7, passStatus,
// │               kunjunganId, postInap, perencanaan.tindakLanjut) + IHS master pasien/dokter/poli
// │               → kirim(): POST Encounter + PUT in-progress · selesai(): PUT finished
// │ Menunjuk ke : Patient · Practitioner · Location · Organization · Condition (diagnosis saat finish)
// │ Urutan kirim: kirim = PERTAMA; selesai = sesudah Condition, sebelum resume medis
// │ Simpan key  : satusehat.encounterId · encounterInProgress · encounterFinished · kebaruan
// │ Dipakai oleh: rj/satu-sehat/⚡kirim-encounter (tombol Kirim & Finish); nanti job antrean
// │ Terminologi : B01EncounterNovelty, B02EncounterDischargeDisposition
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\EncounterTrait;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Support\IhsPasienSatuSehat;
use App\Support\Terminologi\B01EncounterNovelty;
use App\Support\Terminologi\B02EncounterDischargeDisposition;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Kirim & selesaikan Encounter Rawat Jalan. Logika dipindah dari kartu ⚡kirim-encounter RJ
 * (perilaku sama, keputusan user 2026-12-18), ditambah:
 *  - kunci + simpan key sendiri (LayananKirimRj);
 *  - CARI DULU sebelum POST: Encounter ber-identifier `RJ-{rjNo}` yang sudah ada di SATUSEHAT
 *    (POST dulu berhasil tapi id-nya tak sempat tersimpan) dipakai lagi, bukan dibuat ulang.
 */
class KirimEncounterRj extends LayananKirimRj
{
    // EmrUGDTrait hanya untuk transferKeUgd() (Jam Datang di UGD tujuan).
    use EmrUGDTrait, EncounterTrait;

    protected function langkah(): string
    {
        return 'encounter';
    }

    // ───────────────────────────── kirim: arrived + in-progress ─────────────────────────────

    public function kirim(string $rjNo): HasilKirim
    {
        return $this->jalankanDenganKunci($rjNo, function () use ($rjNo) {
            try {
                return $this->kirimDiDalamKunci($rjNo);
            } catch (\Throwable $exception) {
                return HasilKirim::gagalSementara('Encounter gagal: ' . $this->ringkasErrorSatuSehat($exception));
            }
        });
    }

    private function kirimDiDalamKunci(string $rjNo): HasilKirim
    {
        $this->initializeSatuSehat();
        $dataDaftarPoliRJ = $this->findDataRJ($rjNo);
        if (empty($dataDaftarPoliRJ['rjNo'])) {
            return HasilKirim::gagal('Data RJ tidak ditemukan.');
        }
        $satuSehat = $dataDaftarPoliRJ['satusehat'] ?? [];

        if (!empty($satuSehat['encounterId']) && !empty($satuSehat['encounterInProgress'])) {
            return HasilKirim::info('Encounter sudah terkirim (datang + masuk ruang periksa).');
        }

        $regNo = (string) ($dataDaftarPoliRJ['regNo'] ?? '');
        $ihsPasien = $regNo !== '' ? (string) (DB::table('rsmst_pasiens')->where('reg_no', $regNo)->value('patient_uuid') ?? '') : '';
        $hasilCariIhsPasien = null;
        if ($ihsPasien === '' && $regNo !== '') {
            // IHS kosong: cari/daftarkan dulu, dengan aturan pengaman yang sama dengan Master Pasien.
            $hasilCariIhsPasien = (new IhsPasienSatuSehat())->pastikanDariMaster($regNo);
            $ihsPasien = (string) ($hasilCariIhsPasien['ihs'] ?? '');
        }
        $ihsDokter = $this->cariIhsDokter((string) ($dataDaftarPoliRJ['drId'] ?? ''));
        $ihsPoli = $this->cariIhsPoli((string) ($dataDaftarPoliRJ['poliId'] ?? ''));

        if ($ihsPasien === '') {
            // Pencarian/pendaftaran IHS gagal karena gangguan (jaringan, token, server Kemkes, simpan ke SIRUS)
            // → sementara, antrean mencoba ulang. Status lain (NIK tak valid, data kurang, nama beda, dst.) =
            // masalah data → berhenti, tunggu diperbaiki di Master Pasien.
            if (($hasilCariIhsPasien['status'] ?? null) === IhsPasienSatuSehat::GAGAL) {
                return HasilKirim::gagalSementara('Patient IHS Number belum didapat - ' . $hasilCariIhsPasien['pesan']);
            }

            return HasilKirim::gagal('Patient IHS Number kosong. ' . ($hasilCariIhsPasien['pesan'] ?? 'Daftarkan pasien ke SATUSEHAT dulu via Master Pasien.'));
        }
        if ($ihsDokter === '') {
            return HasilKirim::gagal('Dokter IHS Number kosong.');
        }
        if ($ihsPoli === '') {
            return HasilKirim::gagal('Poli IHS Number kosong.');
        }

        // period.start dibekukan SATUSEHAT begitu Encounter terbentuk — tanggal kosong ditolak
        // di sini, bukan diisi jam sekarang (skill satusehat-kirim §7).
        $tanggalKunjungan = trim((string) ($dataDaftarPoliRJ['rjDate'] ?? ''));
        if ($tanggalKunjungan === '') {
            return HasilKirim::gagal('Tanggal kunjungan (rj_date) kosong — betulkan dulu di pendaftaran sebelum kirim Encounter.');
        }
        $tanggalDaftar = $this->uraiTanggal($tanggalKunjungan);

        $catatanPulih = '';
        if (empty($satuSehat['encounterId'])) {
            $kebaruan = B01EncounterNovelty::rawatJalan($dataDaftarPoliRJ);
            $encounterLama = $this->cariEncounterLewatIdentifier($rjNo, $ihsPasien);

            if ($encounterLama !== null) {
                // Sudah ada di SATUSEHAT (kiriman lalu tak sempat tersimpan) → pulihkan, jangan POST.
                $status = (string) ($encounterLama['status'] ?? '');
                $satuSehat['encounterId'] = $encounterLama['id'];
                $satuSehat['encounterInProgress'] = in_array($status, ['in-progress', 'finished'], true);
                $satuSehat['encounterFinished'] = $status === 'finished';
                $catatanPulih = ' (dipulihkan dari SATUSEHAT, tidak dikirim ulang)';
            } else {
                $respons = $this->createNewEncounter([
                    'encounterId' => 'RJ-' . $rjNo,
                    'patientId' => $ihsPasien,
                    'patientName' => (string) ($dataDaftarPoliRJ['regName'] ?? ''),
                    'practitionerId' => $ihsDokter,
                    'practitionerName' => (string) ($dataDaftarPoliRJ['drDesc'] ?? ''),
                    'locationId' => $ihsPoli,
                    'class_code' => 'AMB',
                    'startDate' => $tanggalDaftar->toIso8601String(),
                    'kebaruan' => $kebaruan,
                ]);
                $satuSehat['encounterId'] = $respons['id'] ?? null;
            }
            $satuSehat['kebaruan'] = $satuSehat['kebaruan'] ?? $kebaruan;

            // Simpan SEGERA: bila langkah in-progress di bawah gagal, id ini tetap tercatat.
            $this->simpanKeyMilikLangkah($rjNo, $this->keyMilikEncounter($satuSehat));
        }

        if (!empty($satuSehat['encounterInProgress'])) {
            return HasilKirim::sukses('Encounter terkirim: ' . $satuSehat['encounterId'] . $catatanPulih . '.');
        }

        // in-progress hanya bila TaskId4 sudah tercatat — belum dipanggil poli = menyusul.
        $jamMasukRuang = $this->jamMasukRuang($dataDaftarPoliRJ);
        if ($jamMasukRuang === '') {
            return HasilKirim::info('Encounter terkirim (status datang): ' . $satuSehat['encounterId'] . $catatanPulih
                . '. Masuk ruang periksa menyusul setelah TaskId4 (pasien dipanggil poli) tercatat — tekan Kirim lagi.');
        }

        $this->kirimMasukRuang($satuSehat, $jamMasukRuang, $tanggalDaftar, $ihsPoli);
        $this->simpanKeyMilikLangkah($rjNo, $this->keyMilikEncounter($satuSehat));

        return HasilKirim::sukses('Encounter berhasil dikirim: ' . $satuSehat['encounterId'] . $catatanPulih . '.');
    }

    // ─────────────────────────────────── selesai: finished ───────────────────────────────────

    public function selesai(string $rjNo): HasilKirim
    {
        return $this->jalankanDenganKunci($rjNo, function () use ($rjNo) {
            try {
                return $this->selesaiDiDalamKunci($rjNo);
            } catch (\Throwable $exception) {
                return HasilKirim::gagalSementara('Finish Encounter gagal: ' . $this->ringkasErrorSatuSehat($exception));
            }
        }, 'encounter-selesai');
    }

    private function selesaiDiDalamKunci(string $rjNo): HasilKirim
    {
        $this->initializeSatuSehat();
        $dataDaftarPoliRJ = $this->findDataRJ($rjNo);
        if (empty($dataDaftarPoliRJ['rjNo'])) {
            return HasilKirim::gagal('Data RJ tidak ditemukan.');
        }
        $satuSehat = $dataDaftarPoliRJ['satusehat'] ?? [];

        if (empty($satuSehat['encounterId'])) {
            return HasilKirim::gagal('Encounter belum dibuat.');
        }
        if (!empty($satuSehat['encounterFinished'])) {
            return HasilKirim::info('Encounter sudah finished.');
        }

        // Encounter.diagnosis wajib (RuleNumber 10457) — tolak lebih dulu, jangan kirim lalu pasti ditolak.
        $conditionIdList = $satuSehat['conditionIds'] ?? [];
        if (empty($conditionIdList)) {
            return HasilKirim::gagal('Kirim Diagnosa (Condition) dulu — SATUSEHAT mewajibkan Encounter.diagnosis saat finish.');
        }

        // Waktu selesai = jam layanan berakhir, bukan jam klik: task 7, lalu task 5,
        // lalu jam tiba di IGD bila pasien dipindah ke UGD.
        $taskIdPelayanan = $dataDaftarPoliRJ['taskIdPelayanan'] ?? [];
        $transfer = $this->transferKeUgd($rjNo);
        $waktuSelesai = trim((string) ($taskIdPelayanan['taskId7'] ?? '')) ?: trim((string) ($taskIdPelayanan['taskId5'] ?? ''))
            ?: (string) ($transfer['jamDatang'] ?? '');
        if ($waktuSelesai === '') {
            return HasilKirim::gagal($transfer !== null
                ? "Pasien dipindah ke UGD #{$transfer['ugdRjNo']}, tapi Jam Datang di Pengkajian Perawat UGD belum diisi — Encounter RJ tidak di-finish (jam sekarang tidak relevan)."
                : 'Jam selesai layanan (task 7 / task 5) belum tercatat — Encounter tidak di-finish (jam sekarang tidak relevan).');
        }

        // Belum masuk ruang periksa (TaskId4 belum ada saat Kirim): lengkapi dulu sebelum finish.
        // TaskId4 tetap kosong → cadangan jam daftar (data, bukan jam sekarang), dengan peringatan.
        $catatanMasukRuang = '';
        if (empty($satuSehat['encounterInProgress'])) {
            $tanggalKunjungan = trim((string) ($dataDaftarPoliRJ['rjDate'] ?? ''));
            $jamMasukRuang = $this->jamMasukRuang($dataDaftarPoliRJ);
            if ($jamMasukRuang === '') {
                $jamMasukRuang = $tanggalKunjungan;
                $catatanMasukRuang = ' Catatan: TaskId4 kosong, jam masuk ruang periksa = jam daftar.';
            }
            $this->kirimMasukRuang($satuSehat, $jamMasukRuang, $this->uraiTanggal($tanggalKunjungan), $this->cariIhsPoli((string) ($dataDaftarPoliRJ['poliId'] ?? '')));
            $this->simpanKeyMilikLangkah($rjNo, $this->keyMilikEncounter($satuSehat));
        }

        $akhirIso = $this->uraiTanggal($waktuSelesai)->toIso8601String();

        // statusHistory tiap entri wajib start+end (Rule 10122) — dirapikan di trait.
        $encounterTersimpan = $this->siapkanFinishEncounter(
            $this->getEncounter($satuSehat['encounterId']), $akhirIso, $conditionIdList,
            $satuSehat['chiefComplaintId'] ?? null
        );

        // Cara keluar: transfer ke UGD mengalahkan Tindak Lanjut; kosong = tidak diisi (jangan menebak).
        $caraKeluar = $this->caraKeluar($rjNo, $dataDaftarPoliRJ);
        if ($caraKeluar !== null) {
            $encounterTersimpan['hospitalization']['dischargeDisposition'] = $caraKeluar;
        }

        // Status pengunjung ikut dilengkapi — Encounter lama yang terbentuk sebelum extension ini dipakai
        // jadi ikut membawanya. Nilai yang sudah dikirim saat create dipakai lagi.
        $kebaruan = $satuSehat['kebaruan'] ?? B01EncounterNovelty::rawatJalan($dataDaftarPoliRJ);
        $encounterTersimpan = $this->pasangKebaruan($encounterTersimpan, $kebaruan);

        $this->makeRequest('put', "Encounter/{$satuSehat['encounterId']}", $encounterTersimpan);

        $satuSehat['kebaruan'] = $kebaruan;
        $satuSehat['encounterFinished'] = true;
        $this->simpanKeyMilikLangkah($rjNo, $this->keyMilikEncounter($satuSehat));

        if ($caraKeluar === null) {
            return HasilKirim::peringatan('Encounter finished, tapi TANPA cara keluar: Tindak Lanjut di Perencanaan belum diisi.' . $catatanMasukRuang);
        }

        return $catatanMasukRuang === ''
            ? HasilKirim::sukses('Encounter finished — cara keluar: ' . $caraKeluar['text'] . '.')
            : HasilKirim::peringatan('Encounter finished — cara keluar: ' . $caraKeluar['text'] . '.' . $catatanMasukRuang);
    }

    // ───────────────────────────── dipakai juga oleh pratinjau kartu ─────────────────────────────

    /**
     * Jam pasien masuk ruang periksa = TaskId4 (mulai dilayani poli), dari JSON kunjungan.
     * Dulu in-progress memakai rjDate (jam daftar), sehingga waktu tunggu poli hilang di SATUSEHAT.
     */
    public function jamMasukRuang(array $dataDaftarPoliRJ): string
    {
        return trim((string) ($dataDaftarPoliRJ['taskIdPelayanan']['taskId4'] ?? ''));
    }

    /** Cara keluar Encounter RJ — satu sumber untuk pratinjau kartu & finish. */
    public function caraKeluar(string $rjNo, array $dataDaftarPoliRJ): ?array
    {
        $transfer = $this->transferKeUgd($rjNo);
        if ($transfer !== null) {
            return B02EncounterDischargeDisposition::pindahKeIgd($transfer['ugdRjNo']);
        }

        $tindakLanjut = $dataDaftarPoliRJ['perencanaan']['tindakLanjut'] ?? [];

        return B02EncounterDischargeDisposition::rawatJalan(
            $tindakLanjut['tindakLanjut'] ?? null, $tindakLanjut['keteranganTindakLanjut'] ?? null
        );
    }

    /** Data kunjungan untuk pratinjau kartu (tanpa menulis apa pun). */
    public function dataKunjungan(string $rjNo): array
    {
        return $this->findDataRJ($rjNo);
    }

    // ───────────────────────────────────────── bantuan ─────────────────────────────────────────

    /** Key node `satusehat` yang menjadi milik langkah Encounter — hanya ini yang ditulis. */
    private function keyMilikEncounter(array $satuSehat): array
    {
        return array_intersect_key($satuSehat, array_flip(['encounterId', 'encounterInProgress', 'encounterFinished', 'kebaruan']));
    }

    /**
     * Kirim status in-progress. Jam = TaskId4, dijepit agar tidak mendahului jam daftar
     * (data waktu bisa tak rapi; SATUSEHAT menolak riwayat status yang mundur).
     */
    private function kirimMasukRuang(array &$satuSehat, string $jamMasukRuang, Carbon $tanggalDaftar, string $ihsPoli): void
    {
        $mulaiIso = $this->waktuTerakhir($tanggalDaftar->toIso8601String(), $this->uraiTanggal($jamMasukRuang)->toIso8601String());
        $this->startRoomEncounter($satuSehat['encounterId'], [
            'startDate' => $mulaiIso,
            'locationId' => $ihsPoli,
        ]);
        $satuSehat['encounterInProgress'] = true;
    }

    /**
     * Encounter ber-identifier `RJ-{rjNo}` yang SUDAH ada di SATUSEHAT, atau null.
     *
     * Dicoba pencarian identifier dulu; bila server menolak parameter itu, cadangannya
     * pencarian per pasien lalu disaring identifier-nya di sini. Hanya GET — tidak pernah
     * mengubah apa pun. Gagal mencari = null (lanjut POST seperti biasa).
     */
    private function cariEncounterLewatIdentifier(string $rjNo, string $ihsPasien): ?array
    {
        $sistemIdentifier = 'http://sys-ids.kemkes.go.id/encounter/' . $this->organizationId;
        $nilaiIdentifier = 'RJ-' . $rjNo;

        try {
            $bundle = $this->makeRequest('get', 'Encounter?identifier=' . rawurlencode("{$sistemIdentifier}|{$nilaiIdentifier}"));
        } catch (\Throwable) {
            try {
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

    /**
     * Tautan transfer kasir RJ → UGD (rstxn_ugdbiayaselamadirjs).
     *
     * @return array{ugdRjNo: string, jamDatang: string}|null null = pasien tidak dipindah ke UGD
     */
    private function transferKeUgd(string $rjNo): ?array
    {
        $noKunjunganUgd = DB::table('rstxn_ugdbiayaselamadirjs')->where('rj_no', $rjNo)->value('rj_no_rsugd');
        if (blank($noKunjunganUgd)) {
            return null;
        }

        // Jam tiba di IGD = akhir layanan RJ. Kasir tak menyimpan jam transfer (rj_date UGD
        // disalin dari RJ), jadi dipakai Jam Datang di Pengkajian Perawat UGD tujuan.
        $dataUGD = $this->findDataUGD((string) $noKunjunganUgd);

        return [
            'ugdRjNo' => (string) $noKunjunganUgd,
            'jamDatang' => trim((string) ($dataUGD['anamnesa']['pengkajianPerawatan']['jamDatang'] ?? '')),
        ];
    }

    private function cariIhsDokter(string $drId): string
    {
        return $drId === '' ? '' : (string) (DB::table('rsmst_doctors')->where('dr_id', $drId)->value('dr_uuid') ?? '');
    }

    private function cariIhsPoli(string $poliId): string
    {
        return $poliId === '' ? '' : (string) (DB::table('rsmst_polis')->where('poli_id', $poliId)->value('poli_uuid') ?? '');
    }

    private function uraiTanggal(string $teksTanggal): Carbon
    {
        if ($teksTanggal === '') {
            throw new \RuntimeException('tanggal sumber kosong — lengkapi datanya di EMR dulu (tidak diisi jam sekarang).');
        }
        try {
            return Carbon::createFromFormat('d/m/Y H:i:s', $teksTanggal);
        } catch (\Throwable) {
            try {
                return Carbon::parse($teksTanggal);
            } catch (\Throwable) {
                throw new \RuntimeException("tanggal '{$teksTanggal}' tidak terbaca — betulkan datanya di EMR dulu (tidak diisi jam sekarang).");
            }
        }
    }
}
