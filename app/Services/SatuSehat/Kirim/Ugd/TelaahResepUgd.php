<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 5. Obat → QuestionnaireResponse (Q0007 telaah resep)
// │ Jalur       : UGD
// │ Arah data   : datadaftarugd_json.telaahResep (15 butir, diisi apoteker di Antrian Apotek UGD) + penanggungJawab
// │               (TTD apoteker) → E04QuestionnaireResponseQ0007 · satusehat.medicationRequestIds (butir 4)
// │ Menunjuk ke : Patient · Encounter · Practitioner (apoteker) · MedicationRequest (bila sudah terbit)
// │ Urutan kirim: sesudah status-psikologis; WAJIB sesudah medication-request
// │ Simpan key  : satusehat.telaahResepQuestionnaireId
// │ Dipakai oleh: kartu umum (jalur UGD)
// │ Catatan     : dipindah dari kartu Volt ugd/satu-sehat/⚡kirim-telaah-resep (2026-12-20). Payload sama
// │               (QuestionnaireResponseTrait::createQuestionnaireResponse). Satu perbedaan, mengikuti TelaahResepRj:
// │               author = IHS apoteker lewat IhsPetugas (users.myuser_ihs → dr_uuid) dan WAJIB (RuleNumber 10371,
// │               terbukti di PROD 2026-12-19) — kartu lama mengirim tanpa author bila dr_uuid apoteker kosong.
// │               SATU KODE MASIH KOSONG — jawaban "Tidak Sesuai" belum punya kode clinical-term; telaah yang memuat
// │               "Tidak" pada butir ber-valueCoding DITOLAK KIRIM (lihat TIDAK_SESUAI di E04QuestionnaireResponseQ0007).
// │               Tanpa sidik (sama dengan TelaahResepRj): sudah ada id → tidak dikirim lagi.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\QuestionnaireResponseTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\IhsPetugas;
use App\Support\Terminologi\E04QuestionnaireResponseQ0007;
use Carbon\Carbon;

/** Telaah resep apoteker UGD: satu QuestionnaireResponse Q0007. Sudah ada id → tidak dikirim lagi. */
class TelaahResepUgd extends LangkahKirim
{
    use QuestionnaireResponseTrait;

    public function __construct(private SumberDataUgd $sumberDataUgd) {}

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

    /** Ber-sidik (kirimSatuResourceBerSidik): isi EMR berubah sesudah terkirim → kartu kuning "Kirim Update" → PUT. */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['telaahResepQuestionnaireId', 'telaahResepSidik'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();

        $dataKunjunganUgd = $konteks->dataKunjungan;
        $telaahResep = $dataKunjunganUgd['telaahResep'] ?? [];
        if (!$this->adaTelaah($telaahResep)) {
            throw new \DomainException('Telaah resep belum diisi.');
        }

        // Telaah lama (sebelum 21/08/2026) hanya punya 10 butir. Membiarkannya lewat berarti lima pertanyaan
        // Q0007 dijawab "Sesuai" padahal tak pernah diajukan ke apoteker — mengarang isi rekam medis nasional.
        $butirBelumDijawab = E04QuestionnaireResponseQ0007::butirBelumDijawab($telaahResep);
        if ($butirBelumDijawab !== []) {
            throw new \DomainException('Belum bisa dikirim: butir "' . implode('", "', $butirBelumDijawab) . '" belum dijawab. Buka Telaah Resep dan lengkapi dulu — mengirim sekarang akan mencatat jawaban yang tidak pernah diberikan.');
        }

        // Penjagaan yang paling penting di berkas ini — lihat catatan di kepala.
        $butirPenghalang = E04QuestionnaireResponseQ0007::butirTanpaKode($telaahResep);
        if ($butirPenghalang !== []) {
            throw new \DomainException('Belum bisa dikirim: butir "' . implode('", "', $butirPenghalang) . '" dijawab Tidak, sedangkan kode "Tidak Sesuai" dari SATUSEHAT belum tersedia. Mengirimnya sekarang akan menghilangkan temuan itu dari rekam medis.');
        }

        $ihsPasien = $this->sumberDataUgd->ihsPasien($dataKunjunganUgd) ?: throw new \DomainException('Patient IHS Number kosong.');

        // Penulis = apoteker yang menandatangani telaah. author WAJIB (RuleNumber 10371) dan TIDAK diganti IHS
        // dokter (penelaah resep bukan penulis resepnya) → kosong = gagal data. Sama dengan TelaahResepRj.
        $namaApoteker = (string) ($telaahResep['penanggungJawab']['userLog'] ?? '');
        if (empty($telaahResep['penanggungJawab']['userLogCode'] ?? '')) {
            throw new \DomainException('Telaah resep belum di-TTD apoteker.');
        }
        $ihsApoteker = IhsPetugas::dariKodeUser((string) $telaahResep['penanggungJawab']['userLogCode'])
            ?: throw new \DomainException("IHS SATUSEHAT apoteker {$namaApoteker} belum diisi — isi NIK lalu Ambil IHS di User Control (menu Sistem), lalu kirim ulang.");

        // Butir 4 menunjuk resep yang dikaji; hanya disertakan bila MedicationRequest memang sudah terbit.
        $medicationRequestId = (string) (collect($konteks->satuSehat('medicationRequestIds', []))->first() ?? '');

        $statusKirimTelaahResep = $this->kirimSatuResourceBerSidik((string) $konteks->satuSehat('telaahResepQuestionnaireId', ''), $konteks->satuSehat('telaahResepSidik'), [
            'questionnaire' => E04QuestionnaireResponseQ0007::CANONICAL,
            'patientId'     => $ihsPasien,
            'patientName'   => (string) ($dataKunjunganUgd['regName'] ?? ''),
            'encounterId'   => $encounterId,
            'authorId'      => $ihsApoteker,
            'authorName'    => $namaApoteker,
            'authored'      => $this->waktuTelaah($telaahResep, $dataKunjunganUgd)->toIso8601String(),
            'item'          => E04QuestionnaireResponseQ0007::item($telaahResep, $medicationRequestId ?: null),
        ],
            fn(array $payloadTelaahResep) => $this->createQuestionnaireResponse($payloadTelaahResep),
            fn(string $idTelaahResep, string $sidikTelaahResep) => $konteks->simpan(['telaahResepQuestionnaireId' => $idTelaahResep, 'telaahResepSidik' => $sidikTelaahResep]));
        if ($statusKirimTelaahResep === 'sama') {
            return HasilKirim::sudahTerkirim('Telaah resep sudah terkirim, tidak ada perubahan.');
        }
        // Resep yang terbit belakangan mengubah butir "resep yang dikaji" → sidik berubah → telaah di-PUT dengan rujukannya.
        $pesanHasilKirimTelaahResep = $statusKirimTelaahResep === 'diperbarui' ? 'Telaah resep diperbarui di SATUSEHAT (data EMR berubah).' : 'Telaah resep terkirim.';

        return $medicationRequestId === ''
            ? HasilKirim::peringatan($pesanHasilKirimTelaahResep . ' Resep belum terkirim, jadi butir "resep yang dikaji" dilewati.')
            : HasilKirim::sukses($pesanHasilKirimTelaahResep);
    }

    public function teksPratinjauKosong(): string
    {
        return 'Telaah resep belum diisi di Antrian Apotek UGD — Kirim akan ditolak.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $pratinjauTelaahResepList = [];
        foreach ($konteks->dataKunjungan['telaahResep'] ?? [] as $kodeButirTelaah => $butirTelaah) {
            if ($kodeButirTelaah === 'penanggungJawab' || !is_array($butirTelaah) || !isset($butirTelaah[$kodeButirTelaah])) {
                continue;
            }
            $pratinjauTelaahResepList[] = ['label' => $kodeButirTelaah, 'nilai' => (string) $butirTelaah[$kodeButirTelaah], 'ket' => trim((string) ($butirTelaah['desc'] ?? ''))];
        }

        return $pratinjauTelaahResepList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $telaahResep = $konteks->dataKunjungan['telaahResep'] ?? [];
        $butirBelumDijawab = $telaahResep === [] ? [] : E04QuestionnaireResponseQ0007::butirBelumDijawab($telaahResep);
        $butirPenghalang = $telaahResep === [] ? [] : E04QuestionnaireResponseQ0007::butirTanpaKode($telaahResep);
        $terkirim = (string) $konteks->satuSehat('telaahResepQuestionnaireId', '') !== '';

        $catatanList = [];
        if ($this->adaTelaah($telaahResep) && !isset($telaahResep['penanggungJawab'])) {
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
    private function adaTelaah(array $telaahResep): bool
    {
        return collect($telaahResep)->keys()->contains(fn($kodeButirTelaah) => $kodeButirTelaah !== 'penanggungJawab');
    }

    /** Waktu telaah = saat apoteker TTD; belum TTD → jatuh ke waktu kunjungan. Keduanya kosong → \DomainException. */
    private function waktuTelaah(array $telaahResep, array $dataKunjunganUgd): Carbon
    {
        $teksWaktuTtdApoteker = trim((string) ($telaahResep['penanggungJawab']['userLogDate'] ?? ''));
        if ($teksWaktuTtdApoteker !== '') {
            return $this->sumberDataUgd->tanggal($teksWaktuTtdApoteker, 'Waktu telaah (TTD apoteker)');
        }

        return $this->sumberDataUgd->tanggal((string) ($dataKunjunganUgd['rjDate'] ?? ''), 'Waktu telaah & tanggal kunjungan');
    }
}
