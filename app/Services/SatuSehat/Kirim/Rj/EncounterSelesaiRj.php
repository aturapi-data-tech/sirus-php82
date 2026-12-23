<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 2. Encounter → PUT finished (diagnosis DD/CC, dischargeDisposition, period.end)
// │ Jalur       : RJ
// │ Arah data   : taskId7 → taskId5 → Jam Datang UGD tujuan (period.end) · perencanaan.tindakLanjut
// │               (cara keluar) · satusehat.conditionIds / chiefComplaintId (diagnosis)
// │ Urutan kirim: sesudah Condition (Rule 10457), sebelum resume medis
// │ Dipakai oleh: kartu umum (kartu penutup modal) — MANUAL. Sengaja tidak dipicu antrean (keputusan user
// │               2026-12-19: selesai di task 5 tanpa obat / task 7 dengan obat, cara otomatisnya masih dicari).
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\SidikEncounterSelesaiTrait;
use App\Support\EresepJson;
use App\Support\Terminologi\B01EncounterNovelty;
use App\Support\Terminologi\B02EncounterDischargeDisposition;

/** Selesaikan Encounter RJ. Turunan EncounterRj: memakai kunci, key, dan kirimMasukRuang yang sama. */
class EncounterSelesaiRj extends EncounterRj
{
    use SidikEncounterSelesaiTrait;

    public function nama(): string
    {
        return 'encounter-selesai';
    }

    public function judul(): string
    {
        return 'Selesaikan Encounter';
    }

    public function keterangan(): string
    {
        return 'Update status encounter menjadi finished.';
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '');
        if ($encounterId === '') {
            throw new \DomainException('Encounter belum dibuat.');
        }
        if ($konteks->satuSehat('encounterFinished')) {
            // Sudah finished: jam selesai / cara keluar yang dikoreksi di EMR dikirim ulang (sidik).
            $transferKeUgdTerkirim = $this->sumberDataRj->transferKeUgd($konteks->noKunjungan);
            $waktuSelesaiTerkini = $this->waktuSelesai($konteks->dataKunjungan, $transferKeUgdTerkirim);
            if ($waktuSelesaiTerkini === '') {
                return HasilKirim::sudahTerkirim('Encounter sudah finished.');
            }

            return $this->perbaruiEncounterSelesai($konteks, $encounterId, $waktuSelesaiTerkini,
                $this->sumberDataRj->tanggal($waktuSelesaiTerkini, 'Jam selesai layanan')->toIso8601String(),
                $this->caraKeluar($konteks->dataKunjungan, $transferKeUgdTerkirim));
        }
        // Encounter.diagnosis wajib (Rule 10457) — tolak lebih dulu, jangan kirim lalu pasti ditolak.
        $conditionIdList = $konteks->satuSehat('conditionIds', []);
        if (empty($conditionIdList)) {
            throw new \DomainException('Kirim Diagnosa (Condition) dulu — SATUSEHAT mewajibkan Encounter.diagnosis saat finish.');
        }

        $dataKunjunganRj = $konteks->dataKunjungan;
        $transferKeUgd = $this->sumberDataRj->transferKeUgd($konteks->noKunjungan);
        $waktuSelesai = $this->waktuSelesai($dataKunjunganRj, $transferKeUgd);
        if ($waktuSelesai === '') {
            throw new \DomainException(match (true) {
                $transferKeUgd !== null => "Pasien dipindah ke UGD #{$transferKeUgd['noKunjunganUgd']}, tapi Jam Datang di Pengkajian Perawat UGD belum diisi — Encounter RJ tidak di-finish (jam sekarang tidak relevan).",
                EresepJson::adaObat($dataKunjunganRj) => 'Ada e-resep: jam selesai = task 7 (obat diserahkan) yang belum tercatat — selesaikan di Apotek dulu.',
                default => 'Tanpa e-resep: jam selesai = task 5 (keluar poli) yang belum tercatat — Encounter tidak di-finish.',
            });
        }

        // Belum masuk ruang periksa: lengkapi dulu. TaskId4 kosong → cadangan jam daftar + peringatan.
        $catatanMasukRuang = '';
        if (!$konteks->satuSehat('encounterInProgress')) {
            $jamMasukRuang = $this->sumberDataRj->jamMasukRuang($dataKunjunganRj);
            if ($jamMasukRuang === '') {
                $jamMasukRuang = (string) ($dataKunjunganRj['rjDate'] ?? '');
                $catatanMasukRuang = ' Catatan: TaskId4 kosong, jam masuk ruang periksa = jam daftar.';
            }
            $this->kirimMasukRuang($konteks, $jamMasukRuang,
                $this->sumberDataRj->tanggal((string) ($dataKunjunganRj['rjDate'] ?? ''), 'Tanggal kunjungan (rj_date)'),
                $this->sumberDataRj->ihsPoli($dataKunjunganRj));
        }

        // statusHistory tiap entri wajib start+end (Rule 10122) — dirapikan di trait.
        $encounter = $this->siapkanFinishEncounter(
            $this->getEncounter($encounterId),
            $this->sumberDataRj->tanggal($waktuSelesai, 'Jam selesai layanan')->toIso8601String(),
            $conditionIdList,
            $konteks->satuSehat('chiefComplaintId')
        );
        $caraKeluar = $this->caraKeluar($dataKunjunganRj, $transferKeUgd);
        if ($caraKeluar !== null) {
            $encounter['hospitalization']['dischargeDisposition'] = $caraKeluar;
        }
        // Key lama 'kebaruan' (data PROD sebelum 2026-12-19) tetap dibaca sebagai cadangan.
        $statusPasienBaruLama = $konteks->satuSehat('statusPasienBaruLama') ?? $konteks->satuSehat('kebaruan') ?? B01EncounterNovelty::rawatJalan($dataKunjunganRj);
        $this->makeRequest('put', "Encounter/{$encounterId}", $this->pasangStatusPasienBaruLama($encounter, $statusPasienBaruLama));
        $konteks->simpan(['encounterFinished' => true, 'statusPasienBaruLama' => $statusPasienBaruLama,
            'encounterSelesaiSidik' => $this->sidikIsianSelesai($waktuSelesai, $caraKeluar)]);

        if ($caraKeluar === null) {
            return HasilKirim::peringatan('Encounter finished, tapi TANPA cara keluar: Tindak Lanjut di Perencanaan belum diisi.' . $catatanMasukRuang);
        }
        $pesanHasilFinish = 'Encounter finished — cara keluar: ' . $caraKeluar['text'] . '.' . $catatanMasukRuang;

        return $catatanMasukRuang === '' ? HasilKirim::sukses($pesanHasilFinish) : HasilKirim::peringatan($pesanHasilFinish);
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $dataKunjunganRj = $konteks->dataKunjungan;
        $transferKeUgd = $this->sumberDataRj->transferKeUgd($konteks->noKunjungan);
        $caraKeluar = $this->caraKeluar($dataKunjunganRj, $transferKeUgd);

        return [
            ['label' => 'Jam selesai (period.end)', 'nilai' => $this->waktuSelesai($dataKunjunganRj, $transferKeUgd) ?: '(KOSONG — Finish akan ditolak)',
             'ket' => EresepJson::adaObat($dataKunjunganRj) ? 'ada e-resep → task 7 (obat diserahkan)' : 'tanpa e-resep → task 5 (keluar poli)'],
            ['label' => 'Diagnosa (Encounter.diagnosis)', 'nilai' => count($konteks->satuSehat('conditionIds', [])) . ' Condition terkirim'],
            ['label' => 'Cara keluar', 'nilai' => $caraKeluar['text'] ?? '(kosong — isi Tindak Lanjut di Perencanaan EMR)'],
        ];
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $encounterSudahFinished = (bool) $konteks->satuSehat('encounterFinished');
        $caraKeluar = $this->caraKeluar($konteks->dataKunjungan, $this->sumberDataRj->transferKeUgd($konteks->noKunjungan));

        return new KeadaanKartu(
            tampil: (string) $konteks->satuSehat('encounterId', '') !== '',   // baru muncul setelah Encounter ada
            terkirim: $encounterSudahFinished,
            labelTombol: $encounterSudahFinished ? 'Selesai' : 'Finish',
            catatanList: [$caraKeluar !== null
                ? KeadaanKartu::catatan('Cara keluar: ' . $caraKeluar['text'])
                : KeadaanKartu::catatan('Cara keluar kosong — isi Tindak Lanjut di Perencanaan EMR dulu.', 'peringatan')],
        );
    }

    /**
     * Jam layanan berakhir, bukan jam klik (keputusan user 2026-12-19): ADA e-resep → task 7 (pelayanan
     * baru selesai saat obat diserahkan; task 5 tidak dipakai sebagai cadangan, nanti Encounter tertutup
     * sebelum obat diterima); TANPA e-resep → task 5 (keluar poli). Dipindah ke UGD → jam tiba di IGD.
     */
    private function waktuSelesai(array $dataKunjunganRj, ?array $transferKeUgd): string
    {
        $taskIdPelayanan = $dataKunjunganRj['taskIdPelayanan'] ?? [];
        $jamSelesaiPoli = EresepJson::adaObat($dataKunjunganRj)
            ? trim((string) ($taskIdPelayanan['taskId7'] ?? ''))
            : trim((string) ($taskIdPelayanan['taskId5'] ?? ''));

        return $jamSelesaiPoli ?: (string) ($transferKeUgd['jamDatang'] ?? '');
    }

    /** Transfer ke UGD mengalahkan Tindak Lanjut; kosong = tidak diisi (jangan menebak). */
    private function caraKeluar(array $dataKunjunganRj, ?array $transferKeUgd): ?array
    {
        if ($transferKeUgd !== null) {
            return B02EncounterDischargeDisposition::pindahKeIgd($transferKeUgd['noKunjunganUgd']);
        }
        $tindakLanjut = $dataKunjunganRj['perencanaan']['tindakLanjut'] ?? [];

        return B02EncounterDischargeDisposition::rawatJalan($tindakLanjut['tindakLanjut'] ?? null, $tindakLanjut['keteranganTindakLanjut'] ?? null);
    }
}
