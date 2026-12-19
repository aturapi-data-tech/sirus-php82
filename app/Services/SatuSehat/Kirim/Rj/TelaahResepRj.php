<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 5. Obat → QuestionnaireResponse (Q0007 telaah resep)
// │ Jalur       : RJ
// │ Arah data   : telaahResep (15 butir, diisi apoteker di Antrian Apotek RJ) + penanggungJawab (TTD apoteker)
// │               → E04QuestionnaireResponseQ0007 · satusehat.medicationRequestIds (butir 4, resep yang dikaji)
// │ Menunjuk ke : Patient · Encounter · Practitioner (apoteker, bila IHS-nya ada) · MedicationRequest
// │ Urutan kirim: sesudah status-psikologis; butuh medication-request
// │ Simpan key  : satusehat.telaahResepQuestionnaireId
// │ Dipakai oleh: kartu umum
// │ Catatan     : SATU KODE MASIH KOSONG — jawaban "Tidak Sesuai" belum punya kode clinical-term. Selama itu,
// │               telaah yang memuat jawaban "Tidak" pada butir ber-valueCoding DITOLAK KIRIM, disertai sebutan
// │               butir mana. Sengaja: melewati butir "Tidak" berarti telaah bermasalah terkirim TANPA masalahnya.
// │               Lihat konstanta TIDAK_SESUAI di E04QuestionnaireResponseQ0007.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\QuestionnaireResponseTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Support\IhsPetugas;
use App\Support\Terminologi\E04QuestionnaireResponseQ0007;
use Carbon\Carbon;

/** Telaah resep apoteker RJ: satu QuestionnaireResponse Q0007. Sudah ada id → tidak dikirim lagi. */
class TelaahResepRj extends LangkahKirim
{
    use QuestionnaireResponseTrait;

    public function __construct(private SumberDataRj $sumberDataRj) {}

    public function nama(): string
    {
        return 'telaah-resep';
    }

    public function judul(): string
    {
        return 'Telaah Resep';
    }

    public function keterangan(): string
    {
        return 'Pengkajian resep apoteker — kuesioner baku SATUSEHAT Q0007.';
    }

    public function keyMilik(): array
    {
        return ['telaahResepQuestionnaireId'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        if (!empty($konteks->satuSehat('telaahResepQuestionnaireId'))) {
            return HasilKirim::sudahTerkirim('Telaah resep sudah pernah dikirim.');
        }

        $data = $konteks->dataKunjungan;
        $telaah = $data['telaahResep'] ?? [];
        if (!$this->adaTelaah($telaah)) {
            throw new \DomainException('Telaah resep belum diisi.');
        }

        // Telaah lama (sebelum 21/08/2026) hanya punya 10 butir. Membiarkannya lewat berarti lima pertanyaan
        // Q0007 dijawab "Sesuai" padahal tak pernah diajukan ke apoteker — mengarang isi rekam medis nasional.
        $butirBelumDijawab = E04QuestionnaireResponseQ0007::butirBelumDijawab($telaah);
        if ($butirBelumDijawab !== []) {
            throw new \DomainException('Belum bisa dikirim: butir "' . implode('", "', $butirBelumDijawab) . '" belum dijawab. Buka Telaah Resep dan lengkapi dulu — mengirim sekarang akan mencatat jawaban yang tidak pernah diberikan.');
        }

        // Penjagaan yang paling penting di berkas ini — lihat catatan di kepala.
        $butirPenghalang = E04QuestionnaireResponseQ0007::butirTanpaKode($telaah);
        if ($butirPenghalang !== []) {
            throw new \DomainException('Belum bisa dikirim: butir "' . implode('", "', $butirPenghalang) . '" dijawab Tidak, sedangkan kode "Tidak Sesuai" dari SATUSEHAT belum tersedia. Mengirimnya sekarang akan menghilangkan temuan itu dari rekam medis.');
        }

        $ihsPasien = $this->sumberDataRj->ihsPasien($data) ?: throw new \DomainException('Patient IHS Number kosong.');

        // Penulis = apoteker yang menandatangani telaah. author WAJIB (RuleNumber 10371, terbukti di PROD
        // 2026-12-19) dan TIDAK diganti IHS dokter (penelaah resep bukan penulis resepnya) → kosong = gagal data.
        $namaApoteker = (string) ($telaah['penanggungJawab']['userLog'] ?? '');
        if (empty($telaah['penanggungJawab']['userLogCode'] ?? '')) {
            throw new \DomainException('Telaah resep belum di-TTD apoteker.');
        }
        $ihsApoteker = IhsPetugas::dariKodeUser((string) $telaah['penanggungJawab']['userLogCode'])
            ?: throw new \DomainException("IHS SATUSEHAT apoteker {$namaApoteker} belum diisi — isi NIK lalu Ambil IHS di User Control (Sistem › User Control), lalu kirim ulang.");

        // Butir 4 menunjuk resep yang dikaji; hanya disertakan bila MedicationRequest memang sudah terbit.
        $medicationRequestId = (string) (collect($konteks->satuSehat('medicationRequestIds', []))->first() ?? '');

        $respons = $this->createQuestionnaireResponse([
            'questionnaire' => E04QuestionnaireResponseQ0007::CANONICAL,
            'patientId'     => $ihsPasien,
            'patientName'   => (string) ($data['regName'] ?? ''),
            'encounterId'   => $encounterId,
            'authorId'      => $ihsApoteker,
            'authorName'    => (string) ($telaah['penanggungJawab']['userLog'] ?? ''),
            'authored'      => $this->waktuTelaah($telaah, $data)->toIso8601String(),
            'item'          => E04QuestionnaireResponseQ0007::item($telaah, $medicationRequestId ?: null),
        ]);
        $questionnaireResponseId = (string) ($respons['id'] ?? '')
            ?: throw new \RuntimeException('SATUSEHAT tidak mengembalikan id QuestionnaireResponse.');

        $konteks->simpan(['telaahResepQuestionnaireId' => $questionnaireResponseId]);

        return $medicationRequestId === ''
            ? HasilKirim::peringatan('Telaah resep terkirim. Resep belum terkirim, jadi butir "resep yang dikaji" dilewati.')
            : HasilKirim::sukses('Telaah resep terkirim.');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Telaah resep belum diisi di Antrian Apotek RJ — Kirim akan ditolak.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $barisList = [];
        foreach ($konteks->dataKunjungan['telaahResep'] ?? [] as $key => $butir) {
            if ($key === 'penanggungJawab' || !is_array($butir) || !isset($butir[$key])) {
                continue;
            }
            $barisList[] = ['label' => $key, 'nilai' => (string) $butir[$key], 'ket' => trim((string) ($butir['desc'] ?? ''))];
        }

        return $barisList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $telaah = $konteks->dataKunjungan['telaahResep'] ?? [];
        $butirBelumDijawab = $telaah === [] ? [] : E04QuestionnaireResponseQ0007::butirBelumDijawab($telaah);
        $butirPenghalang = $telaah === [] ? [] : E04QuestionnaireResponseQ0007::butirTanpaKode($telaah);
        $terkirim = (string) $konteks->satuSehat('telaahResepQuestionnaireId', '') !== '';

        $catatanList = [];
        if ($this->adaTelaah($telaah) && !isset($telaah['penanggungJawab'])) {
            $catatanList[] = KeadaanKartu::catatan('Belum ditandatangani apoteker.');
        }
        if ($butirBelumDijawab !== []) {
            // Telaah lama yang belum memuat lima butir Q0007.
            $catatanList[] = KeadaanKartu::catatan('Butir "' . implode('", "', $butirBelumDijawab) . '" belum dijawab — lengkapi dulu di Telaah Resep.', 'peringatan');
        }
        if ($butirPenghalang !== []) {
            // Penghalang disebut di kartu, bukan hanya saat tombol ditekan.
            $catatanList[] = KeadaanKartu::catatan('Butir "' . implode('", "', $butirPenghalang) . '" dijawab Tidak — kode "Tidak Sesuai" dari SATUSEHAT belum tersedia, jadi belum bisa dikirim.', 'peringatan');
        }
        if ($terkirim) {
            $catatanList[] = KeadaanKartu::catatan('terkirim', 'sukses');
        }

        return new KeadaanKartu(
            terkirim: $terkirim,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId') && $butirPenghalang === [] && $butirBelumDijawab === [],
            labelTombol: $terkirim ? 'Terkirim' : 'Kirim',
            catatanList: $catatanList,
        );
    }

    /** Ada butir telaah selain blok TTD penanggungJawab? */
    private function adaTelaah(array $telaah): bool
    {
        return collect($telaah)->keys()->contains(fn($key) => $key !== 'penanggungJawab');
    }

    /** Waktu telaah = saat apoteker TTD; belum TTD → jatuh ke waktu kunjungan. Keduanya kosong → \DomainException. */
    private function waktuTelaah(array $telaah, array $dataDaftarPoliRJ): Carbon
    {
        $teksWaktu = trim((string) ($telaah['penanggungJawab']['userLogDate'] ?? ''));
        if ($teksWaktu !== '') {
            return $this->sumberDataRj->tanggal($teksWaktu, 'Waktu telaah (TTD apoteker)');
        }

        return $this->sumberDataRj->tanggal((string) ($dataDaftarPoliRJ['rjDate'] ?? ''), 'Waktu telaah & tanggal kunjungan');
    }
}
