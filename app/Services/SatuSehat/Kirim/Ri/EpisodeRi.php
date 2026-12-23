<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 2. Encounter (sisi Episode) → EpisodeOfCare — DIHENTIKAN untuk RI biasa (2026-12-23)
// │ Jalur       : RI
// │ Simpan key  : satusehat.episodeOfCareId · episodeOfCareFinished (hanya kunjungan lama yang sempat terkirim)
// │ Dipakai oleh: kartu umum (jalur RI) — kartu hanya tampil bila episode lama ada
// │ Catatan     : Playbook RI: Encounter.episodeOfCare OPSIONAL; EpisodeOfCare dipakai modul tematik jangka panjang
// │               (ANC/PNC/TB/HIV/registri) dengan type Kemkes. Dulu SIRUS POST satu episode per rawat inap ber-type
// │               HL7 `hacc` (Home and Community Care — tak cocok), careManager drId; episode active yang lupa ditutup
// │               menolak episode berikutnya pasien itu (10109). Maka POST baru dihentikan; episode lama yang masih
// │               active tetap bisa ditutup lewat EpisodeSelesaiRi. EpisodeOfCare dipakai lagi saat modul tematik dikerjakan.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\EpisodeOfCareTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;

/** EpisodeOfCare RI — tidak dikirim lagi; hanya menampilkan episode lama yang sempat terkirim. */
class EpisodeRi extends LangkahKirim
{
    use EpisodeOfCareTrait;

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
        return 'Episode lama yang sempat terkirim. Rawat inap biasa tidak lagi mengirim EpisodeOfCare (opsional di playbook RI).';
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
        if ($konteks->satuSehat('episodeOfCareId')) {
            return HasilKirim::sudahTerkirim('EpisodeOfCare sudah pernah dikirim.');
        }

        return HasilKirim::dilewati('EpisodeOfCare tidak dikirim untuk rawat inap biasa (opsional di playbook RI).');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Rawat inap biasa tidak mengirim EpisodeOfCare.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $episodeOfCareId = (string) $konteks->satuSehat('episodeOfCareId', '');
        if ($episodeOfCareId === '') {
            return [];
        }

        return [['label' => 'Episode lama', 'nilai' => $episodeOfCareId, 'ket' => $konteks->satuSehat('episodeOfCareFinished') ? 'finished' : 'active']];
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $episodeOfCareId = (string) $konteks->satuSehat('episodeOfCareId', '');
        $statusEpisode = $konteks->satuSehat('episodeOfCareFinished') ? 'finished' : 'active';

        return new KeadaanKartu(
            tampil: $episodeOfCareId !== '',   // kunjungan baru: kartu tidak muncul
            terkirim: $episodeOfCareId !== '',
            bisaDikirim: false,
            labelTombol: 'Terkirim',
            catatanList: $episodeOfCareId !== '' ? [KeadaanKartu::catatan("ID: {$episodeOfCareId} · {$statusEpisode}", 'sukses')] : [],
        );
    }
}
