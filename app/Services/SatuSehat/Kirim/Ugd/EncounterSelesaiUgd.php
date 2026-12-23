<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 2. Encounter → Encounter finished (PUT)
// │ Jalur       : UGD
// │ Arah data   : taskIdPelayanan.taskId7 → perencanaan.pengkajianMedis.selesaiPemeriksaan (jam selesai) ·
// │               perencanaan.tindakLanjut (cara keluar) · satusehat.conditionIds / chiefComplaintId (diagnosis)
// │ Menunjuk ke : Encounter · Condition (Encounter.diagnosis) · ServiceRequest rujukan RJ → IGD (basedOn)
// │ Urutan kirim: sesudah kondisi-pulang, sebelum resume-medis
// │ Simpan key  : satusehat.encounterFinished · rujukanIgdId (bila baru tertaut saat finish)
// │ Dipakai oleh: kartu umum (jalur UGD) — kartu penutup; tetap ikut Kirim Semua UGD (perilaku lama UGD)
// │ Catatan     : dipindah dari bagian Finish kartu Volt ugd/satu-sehat/⚡kirim-encounter (2026-12-20). UGD TIDAK
// │               memakai task 5 (probe 150 kunjungan: 0×). Belum in-progress → dilengkapi dulu (triaged bila
// │               ada + in-progress). Encounter lama dilengkapi kelas layanan & tautan RJ di PUT yang sama.
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\SidikEncounterSelesaiTrait;
use App\Support\Terminologi\B02EncounterDischargeDisposition;

/** Selesaikan Encounter UGD. Turunan EncounterUgd: memakai kunci, key, triase & masuk ruang yang sama. */
class EncounterSelesaiUgd extends EncounterUgd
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
        return 'Update status encounter UGD menjadi finished.';
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '');
        if ($encounterId === '') {
            throw new \DomainException('Encounter belum dibuat.');
        }
        if ($konteks->satuSehat('encounterFinished')) {
            // Sudah finished: jam selesai / cara keluar yang dikoreksi di EMR dikirim ulang (sidik).
            $waktuSelesaiTerkini = $this->waktuSelesai($konteks->dataKunjungan);
            if ($waktuSelesaiTerkini === '') {
                return HasilKirim::sudahTerkirim('Encounter sudah finished.');
            }

            return $this->perbaruiEncounterSelesai($konteks, $encounterId, $waktuSelesaiTerkini,
                $this->sumberDataUgd->tanggal($waktuSelesaiTerkini, 'Jam selesai layanan')->toIso8601String(),
                $this->caraKeluar($konteks->dataKunjungan));
        }
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $waktuSelesai = $this->waktuSelesai($dataKunjunganUgd);
        if ($waktuSelesai === '') {
            throw new \DomainException('Jam selesai layanan (task 7 / Selesai Pemeriksaan) belum tercatat — Encounter tidak di-finish (jam sekarang tidak relevan).');
        }
        // Encounter.diagnosis wajib (Rule 10457) — tolak lebih dulu, jangan kirim lalu pasti ditolak.
        $conditionIdList = $konteks->satuSehat('conditionIds', []);
        if (empty($conditionIdList)) {
            throw new \DomainException('Kirim Diagnosa (Condition) dulu — SATUSEHAT mewajibkan Encounter.diagnosis saat finish.');
        }

        // Belum in-progress (Kirim Encounter terhenti di arrived/triaged): lengkapi dulu.
        $catatanMasukRuang = '';
        if (!$konteks->satuSehat('encounterInProgress')) {
            $waktuDatangIso = $this->sumberDataUgd->tanggal((string) ($dataKunjunganUgd['rjDate'] ?? ''), 'Tanggal masuk UGD (rj_date)')->toIso8601String();
            $waktuTriaseIso = '';
            if (!$konteks->satuSehat('encounterTriaged')) {
                [$waktuTriaseIso, $catatanMasukRuang] = $this->kirimTriase($konteks, $encounterId, $waktuDatangIso);
            }
            $this->kirimMasukRuang($konteks, $waktuTriaseIso ?: $waktuDatangIso, $this->sumberDataUgd->ihsLokasiIgd());
        }

        // statusHistory tiap entri wajib start+end (Rule 10122) — dirapikan di trait.
        $encounterUgdTersimpan = $this->siapkanFinishEncounter(
            $this->getEncounter($encounterId),
            $this->sumberDataUgd->tanggal($waktuSelesai, 'Jam selesai layanan')->toIso8601String(),
            $conditionIdList,
            $konteks->satuSehat('chiefComplaintId')
        );
        // Encounter dibuat sebelum tautan ada (atau saat Encounter RJ belum dikirim): coba tautkan sekarang.
        if (empty($encounterUgdTersimpan['basedOn'])) {
            $tautanRujukanRj = $this->rujukanIgdDariRj($konteks->noKunjungan, $this->sumberDataUgd->waktuMasukUgd($dataKunjunganUgd)->toIso8601String(),
                $this->sumberDataUgd->ihsDokter($dataKunjunganUgd), (string) ($dataKunjunganUgd['drDesc'] ?? ''));
            if ($tautanRujukanRj['id'] !== null) {
                $encounterUgdTersimpan['basedOn'] = [['reference' => 'ServiceRequest/' . $tautanRujukanRj['id']]];
                $konteks->simpan(['rujukanIgdId' => $tautanRujukanRj['id']]);
            }
        }
        // Pasien rujukan masuk yang Encounter-nya terkirim sebelum nomor rujukan terbit: cari lagi & ikutkan di PUT finish.
        $catatanRujukanMasuk = '';
        if ((array) ($dataKunjunganUgd['rujukanMasuk'] ?? []) !== []) {
            $rujukanMasukUgd = $this->serviceRequestRujukanMasuk($dataKunjunganUgd,
                fn(string $serviceRequestId, string $noRujukan) => $this->sumberDataUgd->catatRujukanResmi($konteks->noKunjungan, $serviceRequestId, $noRujukan));
            if ($rujukanMasukUgd['serviceRequestId'] !== '') {
                $encounterUgdTersimpan = $this->tambahBasedOnEncounter($encounterUgdTersimpan, $rujukanMasukUgd['serviceRequestId']);
            }
            if ($rujukanMasukUgd['peringatan'] !== '') {
                $catatanRujukanMasuk = ' Peringatan: ' . $rujukanMasukUgd['peringatan'] . '.';
            }
        }
        // Encounter lama (dibuat sebelum kelas layanan dipasang) dilengkapi di sini.
        $encounterUgdTersimpan = $this->pasangKelasLayanan($encounterUgdTersimpan,
            self::KELAS_LAYANAN_IGD['system'], self::KELAS_LAYANAN_IGD['code'], self::KELAS_LAYANAN_IGD['display']);
        $caraKeluar = $this->caraKeluar($dataKunjunganUgd);
        if ($caraKeluar !== null) {
            $encounterUgdTersimpan['hospitalization']['dischargeDisposition'] = $caraKeluar;
        }
        $this->makeRequest('put', "Encounter/{$encounterId}", $encounterUgdTersimpan);
        $konteks->simpan(['encounterFinished' => true, 'encounterSelesaiSidik' => $this->sidikIsianSelesai($waktuSelesai, $caraKeluar)]);

        if ($caraKeluar === null) {
            return HasilKirim::peringatan('Encounter finished, tapi TANPA cara keluar: Tindak Lanjut di Perencanaan belum diisi.' . $catatanMasukRuang . $catatanRujukanMasuk);
        }
        $pesanHasilFinish = 'Encounter finished — cara keluar: ' . $caraKeluar['text'] . '.' . $catatanMasukRuang . $catatanRujukanMasuk;

        return ($catatanMasukRuang === '' && $catatanRujukanMasuk === '') ? HasilKirim::sukses($pesanHasilFinish) : HasilKirim::peringatan($pesanHasilFinish);
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $caraKeluar = $this->caraKeluar($dataKunjunganUgd);

        return [
            ['label' => 'Jam selesai (period.end)', 'nilai' => $this->waktuSelesai($dataKunjunganUgd) ?: '(KOSONG — Finish akan ditolak)',
             'ket' => 'task 7 (obat diserahkan) → Selesai Pemeriksaan (Perencanaan)'],
            ['label' => 'Diagnosa (Encounter.diagnosis)', 'nilai' => count($konteks->satuSehat('conditionIds', [])) . ' Condition terkirim'],
            ['label' => 'Cara keluar', 'nilai' => $caraKeluar['text'] ?? '(kosong — isi Tindak Lanjut di Perencanaan EMR)'],
        ];
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $encounterSudahFinished = (bool) $konteks->satuSehat('encounterFinished');
        $caraKeluar = $this->caraKeluar($konteks->dataKunjungan);

        return new KeadaanKartu(
            tampil: (string) $konteks->satuSehat('encounterId', '') !== '',   // baru muncul setelah Encounter ada
            terkirim: $encounterSudahFinished,
            labelTombol: $encounterSudahFinished ? 'Selesai' : 'Finish',
            catatanList: [$caraKeluar !== null
                ? KeadaanKartu::catatan('Cara keluar: ' . $caraKeluar['text'])
                : KeadaanKartu::catatan('Cara keluar kosong — isi Tindak Lanjut di Perencanaan EMR dulu.', 'peringatan')],
        );
    }

    /** Jam layanan berakhir, bukan jam klik: task 7 (obat diserahkan) → Selesai Pemeriksaan. UGD tak memakai task 5. */
    private function waktuSelesai(array $dataKunjunganUgd): string
    {
        return trim((string) ($dataKunjunganUgd['taskIdPelayanan']['taskId7'] ?? ''))
            ?: trim((string) ($dataKunjunganUgd['perencanaan']['pengkajianMedis']['selesaiPemeriksaan'] ?? ''));
    }

    /** Cara keluar dari Tindak Lanjut di Perencanaan (Playbook IGD bab 26–27). Kosong/tak dikenal = tidak diisi. */
    private function caraKeluar(array $dataKunjunganUgd): ?array
    {
        $tindakLanjut = $dataKunjunganUgd['perencanaan']['tindakLanjut'] ?? [];

        return B02EncounterDischargeDisposition::gawatDarurat($tindakLanjut['tindakLanjut'] ?? null, $tindakLanjut['keteranganTindakLanjut'] ?? null);
    }
}
