<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 7. Dokumen → Composition (Resume Medis IGD, type 97663-9) — playbook IGD, docs §9.4
// │ Jalur       : UGD
// │ Arah data   : id resource terkirim di node satusehat (indeks, bukan data baru) + anamnesa.keluhanUtama /
// │               diagnosis / procedure EMR untuk narasi "Perjalanan Kunjungan Pasien" (satu-satunya section
// │               naratif) · rjDate (Composition.date)
// │ Menunjuk ke : Patient · Encounter · Practitioner (author = dokter UGD) · semua resource terkirim kunjungan ini
// │ Urutan kirim: PALING AKHIR, sesudah encounter-selesai (finished)
// │ Simpan key  : satusehat.compositionId (lama, tetap dipakai) · compositionSidik (baru: sidik isian builder)
// │ Dipakai oleh: kartu umum (jalur UGD) — kartu penutup modal
// │ Catatan     : dipindah dari kartu Volt ugd/satu-sehat/⚡kirim-resume-medis (2026-12-20). Susunan section IGD
// │               beda dari RJ (Asesmen Awal IGD + Skrining di depan, tanpa Diet & Edukasi) — diurus
// │               G01CompositionResumeMedis jalur 'ugd'. Section tanpa sumber TIDAK dikirim (entry kosong ditolak
// │               validator) dan jumlahnya dilaporkan. Tambahan model langkah: sidik → "Kirim Update" (PUT ke
// │               compositionId) bila isian berubah sesudah terkirim (mis. resource baru menyusul, narasi EMR
// │               diubah); compositionId lama tanpa sidik = patokan saja, tidak di-PUT.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\CompositionTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\Terminologi\G01CompositionResumeMedis;

/**
 * Resume medis UGD. Prasyarat keras: Encounter sudah finished. Isinya referensi ke key `satusehat` milik
 * langkah-langkah lain — hanya DIBACA, tidak pernah ditulis. Satu Composition per kunjungan (compositionId).
 */
class ResumeMedisUgd extends LangkahKirim
{
    use CompositionTrait;

    private const JALUR_COMPOSITION = 'ugd';

    /** Kunci satu-satunya item di peta kirimPerItem (satu Composition per kunjungan). */
    private const KUNCI_ITEM_RESUME = 'resumeMedis';

    public function __construct(private SumberDataUgd $sumberDataUgd) {}

    public function nama(): string
    {
        return 'resume-medis';
    }

    public function judul(): string
    {
        return 'Resume Medis IGD';
    }

    public function keterangan(): string
    {
        return 'Ringkasan kunjungan gawat darurat (Composition) — merangkum resource yang sudah terkirim.';
    }

    /** Ber-sidik; kirim() hanya membaca sampai kirimPerItem → kartu bisa menandai "Kirim Update". */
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
            // Prasyarat, bukan gagal data: di Kirim Semua UGD encounter-selesai bisa masih antre di depannya.
            throw new PrasyaratBelumTerkirim('Selesaikan Encounter dulu — resume medis dikirim setelah kunjungan selesai.');
        }

        $dataKunjunganUgd = $konteks->dataKunjungan;
        $ihsPasien = $this->sumberDataUgd->ihsPasien($dataKunjunganUgd) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDokter = $this->sumberDataUgd->ihsDokter($dataKunjunganUgd) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong.');

        $petaEntriResume = $this->petaEntri($konteks);
        $narasi = $this->susunNarasi($dataKunjunganUgd);
        $sectionKosongList = $this->sectionCompositionKosong($petaEntriResume, $narasi, self::JALUR_COMPOSITION);
        $jumlahSection = $this->jumlahSection();
        if (count($sectionKosongList) >= $jumlahSection) {
            throw new \DomainException('Belum ada resource yang bisa diringkas — kirim data kunjungan lebih dulu.');
        }

        // Item yang disidik = isian builder (tanpa organizationId: bacaKartu tidak memanggil siapkan()).
        $isianComposition = [
            'identifier' => $konteks->noKunjungan,
            'patientId' => $ihsPasien,
            'patientName' => (string) ($dataKunjunganUgd['regName'] ?? ''),
            'encounterId' => $encounterId,
            'authorId' => $ihsDokter,
            'authorName' => (string) ($dataKunjunganUgd['drDesc'] ?? ''),
            'date' => $this->sumberDataUgd->tanggal((string) ($dataKunjunganUgd['rjDate'] ?? ''), 'Tanggal masuk UGD (rj_date)')->toIso8601String(),
            'jalur' => self::JALUR_COMPOSITION,
            'title' => 'Resume Medis Gawat Darurat',
            'entri' => $petaEntriResume,
            'narasi' => $narasi,
        ];

        $compositionIdTersimpan = (string) $konteks->satuSehat('compositionId', '');
        $sidikTersimpan = (string) $konteks->satuSehat('compositionSidik', '');
        $hasilPerItem = $this->kirimPerItem(
            $compositionIdTersimpan !== '' ? [self::KUNCI_ITEM_RESUME => $compositionIdTersimpan] : [],
            [self::KUNCI_ITEM_RESUME => $isianComposition],
            fn(array $isianKirim) => (string) ($this->createComposition($isianKirim)['id'] ?? ''),
            fn(array $petaIdComposition, array $sidikPerKunci) => $konteks->simpan(array_filter([
                'compositionId' => $petaIdComposition[self::KUNCI_ITEM_RESUME] ?? null,
                'compositionSidik' => $sidikPerKunci[self::KUNCI_ITEM_RESUME] ?? null,
            ], fn($nilaiKey) => $nilaiKey !== null)),
            $sidikTersimpan !== '' ? [self::KUNCI_ITEM_RESUME => $sidikTersimpan] : [],
        );

        if ($hasilPerItem['tanpaIdList'] !== []) {
            throw new \RuntimeException('Resume medis gagal: respons tanpa id.');
        }
        if ($hasilPerItem['jumlahBaru'] + $hasilPerItem['jumlahDiperbarui'] === 0) {
            return HasilKirim::sudahTerkirim('Resume medis sudah pernah dikirim.');
        }

        $jumlahTerisi = $jumlahSection - count($sectionKosongList);
        $pesanHasilKirimResume = ($hasilPerItem['jumlahDiperbarui'] > 0 ? 'Resume medis diperbarui' : 'Resume medis terkirim')
            . " — {$jumlahTerisi} dari {$jumlahSection} bagian terisi.";
        if ($sectionKosongList !== []) {
            $pesanHasilKirimResume .= ' Tidak terisi: ' . implode(', ', array_slice($sectionKosongList, 0, 4))
                . (count($sectionKosongList) > 4 ? ', dan ' . (count($sectionKosongList) - 4) . ' lainnya.' : '.');
        }

        return HasilKirim::sukses($pesanHasilKirimResume);
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada resource terkirim untuk dirangkum — kirim langkah-langkah di atas dulu.';
    }

    /** Jumlah rujukan per bagian (bukan isi klinisnya) — memakai petaEntri() yang SAMA dengan kirim(). */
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
        $jumlahTerisi = $jumlahSection - count($this->sectionCompositionKosong(
            $this->petaEntri($konteks), $this->susunNarasi($konteks->dataKunjungan), self::JALUR_COMPOSITION));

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
        return count(G01CompositionResumeMedis::daftarKunci(self::JALUR_COMPOSITION));
    }

    /**
     * Node satusehat → slot section resume medis IGD. Key yang dibaca = key LAMA yang tetap ditulis langkah
     * UGD (peta per item baru seperti conditionIdPerKode tidak dipakai). Asesmen Awal IGD = Observation
     * kedatangan (transportasi, surat rujukan, triase). Yang belum punya sumber di UGD sengaja tidak diisi:
     * Skrining, keluhan penyerta (tak ada di alur IGD), obat pulang. Slot Diet/Edukasi tidak ada di susunan IGD.
     *
     * @return array<string, list<string>> kunci section → daftar referensi "Tipe/id"
     */
    private function petaEntri(KonteksKirim $konteks): array
    {
        // flatten: observasiLanjutanIds berbentuk [kunci entri => [id, …]] (observasi lanjutan berulang).
        $referensi = fn(string $tipeResource, string $keyIdSatuSehat) => collect((array) $konteks->satuSehat($keyIdSatuSehat, []))
            ->flatten()
            ->filter(fn($idSatuSehat) => is_string($idSatuSehat) && trim($idSatuSehat) !== '')
            ->map(fn($idSatuSehat) => $tipeResource . '/' . $idSatuSehat)
            ->values()
            ->all();

        return [
            'asesmenAwalIgd' => $referensi('Observation', 'kedatanganIds'),
            'keluhanUtama' => $referensi('Condition', 'chiefComplaintId'),
            'riwayatPenyakitSekarang' => $referensi('Condition', 'riwayatPenyakitSekarangIds'),
            'riwayatPenyakitTerdahulu' => $referensi('Condition', 'riwayatPenyakitDahuluIds'),
            'riwayatPenyakitKeluarga' => $referensi('FamilyMemberHistory', 'riwayatPenyakitKeluargaIds'),
            'riwayatPengobatan' => $referensi('MedicationStatement', 'riwayatPengobatanIds'),
            'riwayatAlergi' => array_merge($referensi('AllergyIntolerance', 'allergyId'), $referensi('AllergyIntolerance', 'allergyIds')),
            'headToToe' => $referensi('Observation', 'headToToeIds'),
            'tandaVital' => array_merge(
                $referensi('Observation', 'observationIds'),
                $referensi('Observation', 'observasiLanjutanIds'),
            ),
            // Risiko jatuh & skrining gizi = asesmen fungsional berskala; slot LOINC 47420-5 rumahnya.
            'pemeriksaanFungsional' => array_merge(
                $referensi('Observation', 'penilaianObservationIds'),
                $referensi('Observation', 'statusPsikologisIds'),   // bab 8a: status psikologis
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
            // UGD tidak memisahkan diagnosis masuk & akhir — konsisten dengan Encounter.diagnosis use=DD saat finish.
            'diagnosisAkhir' => array_merge(
                $referensi('Condition', 'conditionIds'),
                $referensi('ClinicalImpression', 'clinicalImpressionId'),
            ),
            'tindakan' => $referensi('Procedure', 'procedureIds'),
            'kondisiPulang' => $referensi('Condition', 'kondisiPulangId'),
            'rencanaTindakLanjut' => $referensi('ServiceRequest', 'rencanaTindakLanjutId'),
            'perencanaanPerawatan' => $referensi('CarePlan', 'perencanaanPulangId'),   // bab 22 rencana pemulangan
            'obatSaatKunjungan' => array_merge(
                $referensi('MedicationRequest', 'medicationRequestIds'),
                $referensi('MedicationDispense', 'medicationDispenseIds'),
                $referensi('MedicationAdministration', 'pemberianObatIds'),   // bab 21
            ),
        ];
    }

    /** Narasi section "Perjalanan Kunjungan Pasien" (satu-satunya yang naratif). */
    private function susunNarasi(array $dataKunjunganUgd): string
    {
        $bagianNarasiList = [];

        $keluhanUtama = trim((string) ($dataKunjunganUgd['anamnesa']['keluhanUtama']['keluhanUtama'] ?? ''));
        if ($keluhanUtama !== '') {
            $bagianNarasiList[] = 'Keluhan utama: ' . $keluhanUtama . '.';
        }

        $diagnosaList = [];
        foreach ($dataKunjunganUgd['diagnosis'] ?? [] as $row) {
            $kodeIcd10 = trim((string) ($row['icdX'] ?? ($row['diagId'] ?? '')));
            $deskripsi = trim((string) ($row['diagDesc'] ?? ''));
            if ($kodeIcd10 !== '' || $deskripsi !== '') {
                $diagnosaList[] = trim("{$kodeIcd10} - {$deskripsi}", ' -');
            }
        }
        if ($diagnosaList !== []) {
            $bagianNarasiList[] = 'Diagnosis: ' . implode('; ', $diagnosaList) . '.';
        }

        $tindakanList = [];
        foreach ($dataKunjunganUgd['procedure'] ?? [] as $row) {
            $deskripsi = trim((string) ($row['procedureDesc'] ?? ''));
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
