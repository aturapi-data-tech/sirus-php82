<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 7. Dokumen → Composition (Resume Medis) — playbook Bab 28, docs §9.4
// │ Jalur       : RJ
// │ Arah data   : id resource terkirim di node satusehat (indeks, bukan data baru) + anamnesa/diagnosis/
// │               procedure EMR untuk narasi "Perjalanan Kunjungan Pasien" (satu-satunya section naratif)
// │ Menunjuk ke : Patient · Encounter · Practitioner (author) · semua resource terkirim kunjungan ini
// │ Urutan kirim: PALING AKHIR, sesudah encounter-selesai (finished)
// │ Simpan key  : satusehat.compositionId
// │ Dipakai oleh: kartu umum (kartu penutup modal) — MANUAL, tidak ikut Kirim Semua.
// │ Catatan     : section tanpa sumber TIDAK dikirim (entry kosong ditolak validator) dan jumlahnya dilaporkan.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\CompositionTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Support\Terminologi\G01CompositionResumeMedis;

/**
 * Resume medis RJ. Prasyarat keras: Encounter sudah finished. Isinya referensi ke key `satusehat` milik
 * langkah-langkah lain — hanya DIBACA, tidak pernah ditulis. Sekali terkirim (compositionId) tidak dikirim ulang.
 */
class ResumeMedisRj extends LangkahKirim
{
    use CompositionTrait;

    public function __construct(private SumberDataRj $sumberDataRj) {}

    public function nama(): string
    {
        return 'resume-medis';
    }

    public function judul(): string
    {
        return 'Resume Medis';
    }

    public function keterangan(): string
    {
        return 'Ringkasan kunjungan (Composition) — merangkum resource yang sudah terkirim.';
    }

    public function keyMilik(): array
    {
        return ['compositionId'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        if (empty($konteks->satuSehat('encounterFinished'))) {
            throw new \DomainException('Selesaikan Encounter dulu — resume medis dikirim setelah kunjungan selesai.');
        }
        if (!empty($konteks->satuSehat('compositionId'))) {
            return HasilKirim::sudahTerkirim('Resume medis sudah pernah dikirim.');
        }

        $data = $konteks->dataKunjungan;
        $ihsPasien = $this->sumberDataRj->ihsPasien($data) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDokter = $this->sumberDataRj->ihsDokter($data) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong.');

        $entri = $this->petaEntri($konteks);
        $narasi = $this->susunNarasi($data);
        $sectionKosongList = $this->sectionCompositionKosong($entri, $narasi);
        $jumlahSection = $this->jumlahSection();
        if (count($sectionKosongList) >= $jumlahSection) {
            throw new \DomainException('Belum ada resource yang bisa diringkas — kirim data kunjungan lebih dulu.');
        }

        $respons = $this->createComposition([
            'identifier' => $konteks->noKunjungan,
            'patientId' => $ihsPasien,
            'patientName' => (string) ($data['regName'] ?? ''),
            'encounterId' => $encounterId,
            'authorId' => $ihsDokter,
            'authorName' => (string) ($data['drDesc'] ?? ''),
            'date' => $this->sumberDataRj->tanggal((string) ($data['rjDate'] ?? ''), 'Tanggal kunjungan')->toIso8601String(),
            'entri' => $entri,
            'narasi' => $narasi,
        ]);
        $konteks->simpan(['compositionId' => ($respons['id'] ?? '') ?: throw new \RuntimeException('Resume medis gagal: respons tanpa id.')]);

        $jumlahTerisi = $jumlahSection - count($sectionKosongList);
        $pesan = "Resume medis terkirim — {$jumlahTerisi} dari {$jumlahSection} bagian terisi.";
        if ($sectionKosongList !== []) {
            $pesan .= ' Tidak terisi: ' . implode(', ', array_slice($sectionKosongList, 0, 4))
                . (count($sectionKosongList) > 4 ? ', dan ' . (count($sectionKosongList) - 4) . ' lainnya.' : '.');
        }

        return HasilKirim::sukses($pesan);
    }

    /** Jumlah rujukan per bagian (bukan isi klinisnya) — memakai petaEntri() yang SAMA dengan kirim(). */
    public function teksPratinjauKosong(): string
    {
        return 'Belum ada resource terkirim untuk dirangkum — kirim langkah-langkah di atas dulu.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $barisList = [];
        foreach ($this->petaEntri($konteks) as $bagian => $rujukanList) {
            $jumlah = count($rujukanList);
            $barisList[] = [
                'label' => $bagian,
                'nilai' => $jumlah > 0 ? $jumlah . ' resource' : '(belum ada — bagian dikosongkan)',
                'ket' => $jumlah > 0 ? implode(', ', array_slice($rujukanList, 0, 3)) . ($jumlah > 3 ? ' …' : '') : '',
            ];
        }

        return $barisList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $terkirim = !empty($konteks->satuSehat('compositionId'));
        $encounterSelesai = !empty($konteks->satuSehat('encounterFinished'));
        $jumlahSection = $this->jumlahSection();
        $jumlahTerisi = $jumlahSection - count($this->sectionCompositionKosong($this->petaEntri($konteks), $this->susunNarasi($konteks->dataKunjungan)));

        $catatanList = [KeadaanKartu::catatan(($terkirim ? 'terkirim · ' : '') . "{$jumlahTerisi} dari {$jumlahSection} bagian terisi", $terkirim ? 'sukses' : 'biasa')];
        if (!$encounterSelesai) {
            $catatanList[] = KeadaanKartu::catatan('menunggu Encounter diselesaikan', 'peringatan');
        }

        return new KeadaanKartu(
            terkirim: $terkirim,
            bisaDikirim: $encounterSelesai,
            labelTombol: $terkirim ? 'Terkirim' : 'Kirim',
            catatanList: $catatanList,
        );
    }

    // ───────────────────────────────────────── bantuan ─────────────────────────────────────────

    private function jumlahSection(): int
    {
        return count(G01CompositionResumeMedis::daftarKunci());
    }

    /**
     * Node satusehat → slot section resume medis. Yang belum punya sumber di RJ sengaja tidak diisi:
     * obat pulang, diet, edukasi.
     *
     * @return array<string, list<string>> kunci section → daftar referensi "Tipe/id"
     */
    private function petaEntri(KonteksKirim $konteks): array
    {
        $referensi = fn(string $tipe, string $key) => collect((array) $konteks->satuSehat($key, []))
            ->filter(fn($id) => is_string($id) && trim($id) !== '')
            ->map(fn($id) => $tipe . '/' . $id)
            ->values()
            ->all();

        return [
            'keluhanUtama' => $referensi('Condition', 'chiefComplaintId'),
            'keluhanPenyerta' => $referensi('Condition', 'keluhanPenyertaIds'),
            'riwayatPenyakitSekarang' => $referensi('Condition', 'riwayatPenyakitSekarangIds'),
            'riwayatPenyakitTerdahulu' => $referensi('Condition', 'riwayatPenyakitDahuluIds'),
            'riwayatPenyakitKeluarga' => $referensi('FamilyMemberHistory', 'riwayatPenyakitKeluargaIds'),
            'riwayatPengobatan' => $referensi('MedicationStatement', 'riwayatPengobatanIds'),
            'riwayatAlergi' => array_merge($referensi('AllergyIntolerance', 'allergyId'), $referensi('AllergyIntolerance', 'allergyIds')),
            'tandaVital' => $referensi('Observation', 'observationIds'),
            'headToToe' => $referensi('Observation', 'headToToeIds'),
            // Risiko jatuh & skrining gizi = asesmen fungsional berskala; slot LOINC 47420-5 rumahnya.
            'pemeriksaanFungsional' => array_merge(
                $referensi('Observation', 'penilaianObservationIds'),
                $referensi('Observation', 'statusPsikologisIds'),   // bab 5: status psikologis
            ),
            'hasilLab' => array_merge(
                $referensi('ServiceRequest', 'labServiceRequestIds'),
                $referensi('Specimen', 'labSpecimenIds'),
                $referensi('Observation', 'labObservationIds'),
                $referensi('DiagnosticReport', 'labDiagnosticReportIds'),
            ),
            'hasilRadiologi' => array_merge(
                $referensi('ServiceRequest', 'radServiceRequestIds'),
                $referensi('DiagnosticReport', 'radDiagnosticReportIds'),
            ),
            // RJ tidak memisahkan diagnosis masuk & akhir — konsisten dengan Encounter.diagnosis use=DD saat finish.
            'diagnosisAkhir' => array_merge(
                $referensi('Condition', 'conditionIds'),
                $referensi('ClinicalImpression', 'clinicalImpressionId'),
            ),
            'tindakan' => $referensi('Procedure', 'procedureIds'),
            'kondisiPulang' => $referensi('Condition', 'kondisiPulangId'),
            'rencanaTindakLanjut' => $referensi('ServiceRequest', 'rencanaTindakLanjutId'),
            'obatSaatKunjungan' => array_merge(
                $referensi('MedicationRequest', 'medicationRequestIds'),
                $referensi('MedicationDispense', 'medicationDispenseIds'),
            ),
        ];
    }

    /** Narasi section "Perjalanan Kunjungan Pasien" (satu-satunya yang naratif). */
    private function susunNarasi(array $dataDaftarPoliRJ): string
    {
        $bagianList = [];

        $keluhanUtama = trim((string) ($dataDaftarPoliRJ['anamnesa']['keluhanUtama']['keluhanUtama'] ?? ''));
        if ($keluhanUtama !== '') {
            $bagianList[] = 'Keluhan utama: ' . $keluhanUtama . '.';
        }

        $keluhanPenyerta = trim((string) ($dataDaftarPoliRJ['anamnesa']['keluhanPenyerta']['keluhanPenyerta'] ?? ''));
        if ($keluhanPenyerta !== '') {
            $bagianList[] = 'Keluhan penyerta: ' . $keluhanPenyerta . '.';
        }

        $diagnosaList = [];
        foreach ($dataDaftarPoliRJ['diagnosis'] ?? [] as $diagnosa) {
            $kode = trim((string) ($diagnosa['icdX'] ?? ($diagnosa['diagId'] ?? '')));
            $deskripsi = trim((string) ($diagnosa['diagDesc'] ?? ''));
            if ($kode !== '' || $deskripsi !== '') {
                $diagnosaList[] = trim("{$kode} - {$deskripsi}", ' -');
            }
        }
        if ($diagnosaList !== []) {
            $bagianList[] = 'Diagnosis: ' . implode('; ', $diagnosaList) . '.';
        }

        $tindakanList = [];
        foreach ($dataDaftarPoliRJ['procedure'] ?? [] as $tindakan) {
            $deskripsi = trim((string) ($tindakan['procedureDesc'] ?? ''));
            if ($deskripsi !== '') {
                $tindakanList[] = $deskripsi;
            }
        }
        if ($tindakanList !== []) {
            $bagianList[] = 'Tindakan: ' . implode('; ', $tindakanList) . '.';
        }

        return implode(' ', $bagianList);
    }
}
