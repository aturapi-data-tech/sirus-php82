<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 2. Encounter → Encounter (PUT finished)
// │ Jalur       : RI
// │ Arah data   : exitDate (period.end) · satusehat.conditionIds/chiefComplaintId (diagnosis) ·
// │               perencanaan.tindakLanjut.tindakLanjutKode (dischargeDisposition)
// │ Catatan     : dipindah dari bagian Selesai kartu Volt ri/satu-sehat/⚡kirim-encounter (2026-12-20), logika sama.
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\SidikEncounterSelesaiTrait;
use App\Support\Terminologi\B02EncounterDischargeDisposition;

/** Selesaikan Encounter RI. Turunan EncounterRi: memakai kunci & key yang sama. */
class EncounterSelesaiRi extends EncounterRi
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
        return 'Update status encounter rawat inap menjadi finished (tanggal pulang).';
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '');
        if ($encounterId === '') {
            throw new \DomainException('Encounter belum dibuat.');
        }
        if ($konteks->satuSehat('encounterFinished')) {
            // Sudah finished: tanggal pulang / cara keluar yang dikoreksi di EMR dikirim ulang (sidik).
            $tanggalPulangTerkini = trim((string) ($konteks->dataKunjungan['exitDate'] ?? ''));
            if ($tanggalPulangTerkini === '') {
                return HasilKirim::sudahTerkirim('Encounter sudah finished.');
            }

            return $this->perbaruiEncounterSelesai($konteks, $encounterId, $tanggalPulangTerkini,
                $this->sumberDataRi->tanggal($tanggalPulangTerkini, 'Tanggal pulang (exit_date)')->toIso8601String(),
                $this->caraKeluar($konteks->dataKunjungan));
        }
        $dataKunjunganRi = $konteks->dataKunjungan;
        // RI: waktu selesai = tgl pulang (exitDate) — bukan jam klik petugas.
        $tanggalPulangTeks = trim((string) ($dataKunjunganRi['exitDate'] ?? ''));
        if ($tanggalPulangTeks === '') {
            throw new \DomainException('Tanggal pulang (exitDate) belum diisi — Encounter tidak di-finish (jam sekarang tidak relevan).');
        }
        // Encounter.diagnosis wajib (Rule 10457) — tolak lebih dulu, jangan kirim lalu pasti ditolak.
        $conditionIdList = $konteks->satuSehat('conditionIds', []);
        if (empty($conditionIdList)) {
            throw new \DomainException('Kirim Diagnosa (Condition) dulu — SATUSEHAT mewajibkan Encounter.diagnosis saat finish.');
        }

        // Riwayat kamar yang belum terkirim (pindah / koreksi kamar) dilengkapi dulu — sesudah finished tak dikirim lagi.
        $riwayatKamarList = $this->updateTtSatuSehat->riwayatKamar($konteks->noKunjungan);
        if ($this->updateTtSatuSehat->berubah($konteks, $riwayatKamarList)) {
            $this->sinkronkanRiwayatKamar($konteks, $encounterId, $riwayatKamarList);
        }

        // statusHistory tiap entri wajib start+end (Rule 10122) — dirapikan di trait.
        $encounterRiTersimpan = $this->siapkanFinishEncounter(
            $this->getEncounter($encounterId),
            $this->sumberDataRi->tanggal($tanggalPulangTeks, 'Tanggal pulang (exit_date)')->toIso8601String(),
            $conditionIdList,
            $konteks->satuSehat('chiefComplaintId')
        );
        // Encounter dibuat sebelum tautan ada (atau saat Encounter UGD belum dikirim): coba tautkan sekarang.
        if (empty($encounterRiTersimpan['basedOn'])) {
            $tautanRujukanUgd = $this->rujukanRawatInapDariUgd($konteks->noKunjungan,
                $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)')->toIso8601String(),
                $this->sumberDataRi->ihsDokter($dataKunjunganRi), (string) ($dataKunjunganRi['drDesc'] ?? ''));
            if ($tautanRujukanUgd['id'] !== null) {
                $encounterRiTersimpan['basedOn'] = [['reference' => 'ServiceRequest/' . $tautanRujukanUgd['id']]];
                $konteks->simpan(['rujukanRawatInapId' => $tautanRujukanUgd['id']]);
            }
        }
        // Pasien rujukan masuk rawat inap yang Encounter-nya terkirim sebelum nomor rujukan terbit: cari lagi &
        // ikutkan di PUT finish.
        $catatanRujukanMasuk = '';
        if ((array) ($dataKunjunganRi['rujukanMasuk'] ?? []) !== []) {
            $rujukanMasukRi = $this->serviceRequestRujukanMasuk($dataKunjunganRi,
                fn(string $serviceRequestId, string $noRujukan) => $this->sumberDataRi->catatRujukanResmi($konteks->noKunjungan, $serviceRequestId, $noRujukan));
            if ($rujukanMasukRi['serviceRequestId'] !== '') {
                $encounterRiTersimpan = $this->tambahBasedOnEncounter($encounterRiTersimpan, $rujukanMasukRi['serviceRequestId']);
            }
            if ($rujukanMasukRi['peringatan'] !== '') {
                $catatanRujukanMasuk = ' Peringatan: ' . $rujukanMasukRi['peringatan'] . '.';
            }
        }
        $caraKeluar = $this->caraKeluar($dataKunjunganRi);
        if ($caraKeluar !== null) {
            $encounterRiTersimpan['hospitalization']['dischargeDisposition'] = $caraKeluar;
        }
        $this->makeRequest('put', "Encounter/{$encounterId}", $encounterRiTersimpan);
        $konteks->simpan(['encounterFinished' => true, 'encounterSelesaiSidik' => $this->sidikIsianSelesai($tanggalPulangTeks, $caraKeluar)]);

        return match (true) {
            $caraKeluar === null => HasilKirim::peringatan('Encounter (Rawat Inap) finished, tapi TANPA cara keluar: Tindak Lanjut di Perencanaan belum diisi.' . $catatanRujukanMasuk),
            $catatanRujukanMasuk !== '' => HasilKirim::peringatan('Encounter (Rawat Inap) finished — cara keluar: ' . $caraKeluar['text'] . '.' . $catatanRujukanMasuk),
            default => HasilKirim::sukses('Encounter (Rawat Inap) finished — cara keluar: ' . $caraKeluar['text'] . '.'),
        };
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $dataKunjunganRi = $konteks->dataKunjungan;
        $caraKeluar = $this->caraKeluar($dataKunjunganRi);

        return [
            ['label' => 'Tanggal pulang (period.end)', 'nilai' => trim((string) ($dataKunjunganRi['exitDate'] ?? '')) ?: '(KOSONG — Finish akan ditolak)'],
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

    /** Cara keluar dari Tindak Lanjut Perencanaan RI (HL7 discharge-disposition). Kosong/tak dikenal = tidak diisi. */
    private function caraKeluar(array $dataKunjunganRi): ?array
    {
        $tindakLanjut = $dataKunjunganRi['perencanaan']['tindakLanjut'] ?? [];

        return B02EncounterDischargeDisposition::rawatInap($tindakLanjut['tindakLanjutKode'] ?? null, $tindakLanjut['keteranganTindakLanjut'] ?? null);
    }
}
