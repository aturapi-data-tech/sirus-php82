<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 2. Encounter (sisi Episode) → EpisodeOfCare (PUT finished)
// │ Jalur       : RI
// │ Arah data   : entryDate (start) · exitDate (end) · DPJP
// │ Urutan kirim: PALING AKHIR sebelum resume — episode membungkus seluruh masa rawat, ditutup sesudah Encounter.
// │ Catatan     : dipindah dari bagian Selesai kartu Volt ri/satu-sehat/⚡kirim-episode (2026-12-20), logika sama
// │               (PUT). Simulator: PUT EpisodeOfCare bisa 403 consent di pasien titipan → PATCH (belum dipindah).
// │               Sejak 2026-12-23 hanya untuk menutup episode LAMA yang masih active (EpisodeRi tak POST lagi).
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;

/** Tutup EpisodeOfCare RI (finished, end = tanggal pulang). Turunan EpisodeRi: kunci & key sama. */
class EpisodeSelesaiRi extends EpisodeRi
{
    public function nama(): string
    {
        return 'episode-selesai';
    }

    public function judul(): string
    {
        return 'Selesaikan Episode';
    }

    public function keterangan(): string
    {
        return 'Update status EpisodeOfCare menjadi finished (tanggal pulang) — sesudah Encounter selesai.';
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $episodeOfCareId = (string) $konteks->satuSehat('episodeOfCareId', '');
        if ($episodeOfCareId === '') {
            // RI biasa tidak lagi mengirim EpisodeOfCare (EpisodeRi) → tak ada yang ditutup. Kirim Semua tetap lancar.
            return HasilKirim::dilewati('Tidak ada EpisodeOfCare untuk ditutup.');
        }
        if ($konteks->satuSehat('episodeOfCareFinished')) {
            return HasilKirim::sudahTerkirim('EpisodeOfCare sudah finished.');
        }
        $dataKunjunganRi = $konteks->dataKunjungan;
        $tanggalPulangTeks = trim((string) ($dataKunjunganRi['exitDate'] ?? ''));
        if ($tanggalPulangTeks === '') {
            throw new \DomainException('Tanggal pulang (exitDate) belum diisi — EpisodeOfCare tidak di-finish (jam sekarang tidak relevan).');
        }

        $this->updateEpisodeOfCare($episodeOfCareId, [
            'episodeNo' => $konteks->noKunjungan,
            'patientId' => $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.'),
            'careManagerId' => $this->sumberDataRi->ihsDokter($dataKunjunganRi) ?: throw new \DomainException('IHS DPJP (dr_uuid) kosong — lengkapi di master dokter.'),
            'start' => $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)')->toIso8601String(),
            'end' => $this->sumberDataRi->tanggal($tanggalPulangTeks, 'Tanggal pulang (exit_date)')->toIso8601String(),
            'status' => 'finished',
        ]);
        $konteks->simpan(['episodeOfCareFinished' => true]);

        return HasilKirim::sukses('EpisodeOfCare finished.');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Tidak ada EpisodeOfCare (rawat inap biasa tidak mengirim episode).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        if ((string) $konteks->satuSehat('episodeOfCareId', '') === '') {
            return [];
        }

        return [
            ['label' => 'Episode', 'nilai' => (string) $konteks->satuSehat('episodeOfCareId')],
            ['label' => 'Tanggal pulang (period.end)', 'nilai' => trim((string) ($konteks->dataKunjungan['exitDate'] ?? '')) ?: '(KOSONG — Finish akan ditolak)'],
        ];
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $episodeSudahFinished = (bool) $konteks->satuSehat('episodeOfCareFinished');

        return new KeadaanKartu(
            tampil: (string) $konteks->satuSehat('episodeOfCareId', '') !== '',   // baru muncul setelah episode ada
            terkirim: $episodeSudahFinished,
            labelTombol: $episodeSudahFinished ? 'Selesai' : 'Finish',
            catatanList: $konteks->satuSehat('encounterFinished') || $episodeSudahFinished ? []
                : [KeadaanKartu::catatan('Selesaikan Encounter dulu — episode ditutup paling akhir.', 'peringatan')],
        );
    }
}
