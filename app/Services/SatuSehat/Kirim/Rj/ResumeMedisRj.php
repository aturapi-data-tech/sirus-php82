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

    /** Ber-sidik (kirimSatuResourceBerSidik): isi berubah sesudah terkirim → kartu kuning "Kirim Update" → PUT. */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['compositionId', 'compositionSidik'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        if (empty($konteks->satuSehat('encounterFinished'))) {
            throw new \DomainException('Selesaikan Encounter dulu — resume medis dikirim setelah kunjungan selesai.');
        }

        $dataKunjunganRj = $konteks->dataKunjungan;
        $ihsPasien = $this->sumberDataRj->ihsPasien($dataKunjunganRj) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDokter = $this->sumberDataRj->ihsDokter($dataKunjunganRj) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong.');

        $petaEntriResume = $this->petaEntri($konteks);
        $narasi = $this->susunNarasi($dataKunjunganRj);
        $sectionKosongList = $this->sectionCompositionKosong($petaEntriResume, $narasi);
        $jumlahSection = $this->jumlahSection();
        if (count($sectionKosongList) >= $jumlahSection) {
            throw new \DomainException('Belum ada resource yang bisa diringkas — kirim data kunjungan lebih dulu.');
        }

        // Pola sidik (sama dengan resume UGD/RI): resource baru menyusul / narasi EMR berubah → PUT ke compositionId.
        $statusKirimResumeMedis = $this->kirimSatuResourceBerSidik((string) $konteks->satuSehat('compositionId', ''), $konteks->satuSehat('compositionSidik'), [
            'identifier' => $konteks->noKunjungan,
            'patientId' => $ihsPasien,
            'patientName' => (string) ($dataKunjunganRj['regName'] ?? ''),
            'encounterId' => $encounterId,
            'authorId' => $ihsDokter,
            'authorName' => (string) ($dataKunjunganRj['drDesc'] ?? ''),
            'date' => $this->sumberDataRj->tanggal((string) ($dataKunjunganRj['rjDate'] ?? ''), 'Tanggal kunjungan')->toIso8601String(),
            'entri' => $petaEntriResume,
            'narasi' => $narasi,
        ],
            fn(array $payloadResumeMedis) => $this->createComposition($payloadResumeMedis),
            fn(string $idResumeMedis, string $sidikResumeMedis) => $konteks->simpan(['compositionId' => $idResumeMedis, 'compositionSidik' => $sidikResumeMedis]));
        if ($statusKirimResumeMedis === 'sama') {
            return HasilKirim::sudahTerkirim('Resume medis sudah terkirim, tidak ada perubahan.');
        }

        $jumlahTerisi = $jumlahSection - count($sectionKosongList);
        $pesanHasilKirimResume = ($statusKirimResumeMedis === 'diperbarui' ? 'Resume medis diperbarui' : 'Resume medis terkirim') . " — {$jumlahTerisi} dari {$jumlahSection} bagian terisi.";
        if ($sectionKosongList !== []) {
            $pesanHasilKirimResume .= ' Tidak terisi: ' . implode(', ', array_slice($sectionKosongList, 0, 4))
                . (count($sectionKosongList) > 4 ? ', dan ' . (count($sectionKosongList) - 4) . ' lainnya.' : '.');
        }

        return HasilKirim::sukses($pesanHasilKirimResume);
    }

    /** Jumlah rujukan per bagian (bukan isi klinisnya) — memakai petaEntri() yang SAMA dengan kirim(). */
    public function teksPratinjauKosong(): string
    {
        return 'Belum ada resource terkirim untuk dirangkum — kirim langkah-langkah di atas dulu.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $pratinjauResumeMedisList = [];
        foreach ($this->petaEntri($konteks) as $bagianResume => $rujukanList) {
            $jumlahRujukanBagian = count($rujukanList);
            $pratinjauResumeMedisList[] = [
                'label' => $bagianResume,
                'nilai' => $jumlahRujukanBagian > 0 ? $jumlahRujukanBagian . ' resource' : '(belum ada — bagian dikosongkan)',
                'ket' => $jumlahRujukanBagian > 0 ? implode(', ', array_slice($rujukanList, 0, 3)) . ($jumlahRujukanBagian > 3 ? ' …' : '') : '',
            ];
        }

        return $pratinjauResumeMedisList;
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
        $referensi = fn(string $tipeResource, string $keyIdSatuSehat) => collect((array) $konteks->satuSehat($keyIdSatuSehat, []))
            ->filter(fn($idSatuSehat) => is_string($idSatuSehat) && trim($idSatuSehat) !== '')
            ->map(fn($idSatuSehat) => $tipeResource . '/' . $idSatuSehat)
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
        $bagianNarasiList = [];

        $keluhanUtama = trim((string) ($dataDaftarPoliRJ['anamnesa']['keluhanUtama']['keluhanUtama'] ?? ''));
        if ($keluhanUtama !== '') {
            $bagianNarasiList[] = 'Keluhan utama: ' . $keluhanUtama . '.';
        }

        $keluhanPenyerta = trim((string) ($dataDaftarPoliRJ['anamnesa']['keluhanPenyerta']['keluhanPenyerta'] ?? ''));
        if ($keluhanPenyerta !== '') {
            $bagianNarasiList[] = 'Keluhan penyerta: ' . $keluhanPenyerta . '.';
        }

        $diagnosaList = [];
        foreach ($dataDaftarPoliRJ['diagnosis'] ?? [] as $diagnosa) {
            $kodeIcd10 = trim((string) ($diagnosa['icdX'] ?? ($diagnosa['diagId'] ?? '')));
            $deskripsi = trim((string) ($diagnosa['diagDesc'] ?? ''));
            if ($kodeIcd10 !== '' || $deskripsi !== '') {
                $diagnosaList[] = trim("{$kodeIcd10} - {$deskripsi}", ' -');
            }
        }
        if ($diagnosaList !== []) {
            $bagianNarasiList[] = 'Diagnosis: ' . implode('; ', $diagnosaList) . '.';
        }

        $tindakanList = [];
        foreach ($dataDaftarPoliRJ['procedure'] ?? [] as $tindakan) {
            $deskripsi = trim((string) ($tindakan['procedureDesc'] ?? ''));
            if ($deskripsi !== '') {
                $tindakanList[] = $deskripsi;
            }
        }
        if ($tindakanList !== []) {
            $bagianNarasiList[] = 'Tindakan: ' . implode('; ', $tindakanList) . '.';
        }

        return implode(' ', $bagianNarasiList);
    }
}
