<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 2. Encounter (sisi Episode) → EpisodeOfCare (1 rawat inap = 1 episode)
// │ Jalur       : RI
// │ Arah data   : datadaftarri_json (rihdr_no = episodeNo, regNo, drId DPJP = careManager, entryDate = start)
// │ Menunjuk ke : Patient · Practitioner DPJP · Organization; Encounter RI ditautkan (Encounter.episodeOfCare[])
// │ Urutan kirim: sesudah Encounter
// │ Simpan key  : satusehat.episodeOfCareId · episodeOfCareFinished
// │ Dipakai oleh: kartu umum (jalur RI)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-episode (2026-12-20), logika sama (type `hacc`
// │               masih keputusan terbuka — memori backlog PDF Petirs). Tautan ke Encounter opsional: gagal → episode
// │               tetap tersimpan, dilaporkan.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\EncounterTrait;
use App\Http\Traits\SATUSEHAT\EpisodeOfCareTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;

/** EpisodeOfCare satu rawat inap (status active), lalu Encounter RI ditautkan ke episode itu. */
class EpisodeRi extends LangkahKirim
{
    use EpisodeOfCareTrait, EncounterTrait;

    public function __construct(protected SumberDataRi $sumberDataRi) {}

    public function nama(): string
    {
        return 'episode';
    }

    public function judul(): string
    {
        return 'Episode Perawatan (Episode of Care)';
    }

    public function keterangan(): string
    {
        return 'Satu episode untuk seluruh masa rawat inap; Encounter RI ditautkan ke episode ini.';
    }

    public function keyMilik(): array
    {
        return ['episodeOfCareId', 'episodeOfCareFinished'];
    }

    /** episode & episode-selesai sama-sama mengubah EpisodeOfCare → satu kunci. */
    public function namaKunci(): string
    {
        return 'episode';
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        if ($konteks->satuSehat('episodeOfCareId')) {
            return HasilKirim::sudahTerkirim('EpisodeOfCare sudah pernah dikirim.');
        }
        $dataKunjunganRi = $konteks->dataKunjungan;
        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDpjp = $this->sumberDataRi->ihsDokter($dataKunjunganRi) ?: throw new \DomainException('IHS DPJP (dr_uuid) kosong — lengkapi di master dokter.');

        $responsEpisode = $this->createEpisodeOfCare([
            'episodeNo' => $konteks->noKunjungan,
            'patientId' => $ihsPasien,
            'careManagerId' => $ihsDpjp,
            'start' => $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)')->toIso8601String(),
            'status' => 'active',
        ]);
        $episodeOfCareId = (string) ($responsEpisode['id'] ?? '') ?: throw new \RuntimeException('SATUSEHAT tidak mengembalikan id EpisodeOfCare.');
        // Simpan SEGERA: bila tautan Encounter di bawah gagal, episode tak dikirim dobel.
        $konteks->simpan(['episodeOfCareId' => $episodeOfCareId]);

        // Encounter RI → EpisodeOfCare (Encounter.episodeOfCare[]). Opsional: gagal tidak membatalkan episode.
        try {
            $encounterTersimpan = $this->getEncounter($encounterId);
            $rujukanEpisode = 'EpisodeOfCare/' . $episodeOfCareId;
            if (!in_array($rujukanEpisode, array_column((array) ($encounterTersimpan['episodeOfCare'] ?? []), 'reference'), true)) {
                $encounterTersimpan['episodeOfCare'][] = ['reference' => $rujukanEpisode];
                $this->makeRequest('put', "Encounter/{$encounterId}", $encounterTersimpan);
            }
        } catch (\Throwable $exception) {
            return HasilKirim::peringatan("EpisodeOfCare dikirim: {$episodeOfCareId}, tapi tautan ke Encounter gagal — " . $exception->getMessage());
        }

        return HasilKirim::sukses("EpisodeOfCare dikirim: {$episodeOfCareId}.");
    }

    public function teksPratinjauKosong(): string
    {
        return 'Kirim Encounter RI dulu — episode menautkan Encounter itu.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $dataKunjunganRi = $konteks->dataKunjungan;
        $encounterId = (string) $konteks->satuSehat('encounterId', '');
        if ($encounterId === '') {
            return [];
        }

        return [
            ['label' => 'Pasien', 'nilai' => (string) ($dataKunjunganRi['regName'] ?? '-'), 'ket' => 'No. RM ' . ($dataKunjunganRi['regNo'] ?? '-')],
            ['label' => 'Encounter ditautkan', 'nilai' => $encounterId],
            ['label' => 'Penanggung jawab (careManager)', 'nilai' => (string) ($dataKunjunganRi['drDesc'] ?? '-'), 'ket' => 'DPJP'],
            ['label' => 'Mulai', 'nilai' => trim((string) ($dataKunjunganRi['entryDate'] ?? '')) ?: '(KOSONG — Kirim akan ditolak)'],
        ];
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $episodeOfCareId = (string) $konteks->satuSehat('episodeOfCareId', '');
        $statusEpisode = $konteks->satuSehat('episodeOfCareFinished') ? 'finished' : 'active';

        return new KeadaanKartu(
            terkirim: $episodeOfCareId !== '',
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $episodeOfCareId !== '' ? 'Terkirim' : 'Kirim',
            catatanList: $episodeOfCareId !== '' ? [KeadaanKartu::catatan("ID: {$episodeOfCareId} · {$statusEpisode}", 'sukses')] : [],
        );
    }
}
