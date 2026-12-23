<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 7. Dokumen → Composition (Resume Medis RI, type 18842-5 Discharge summary) — docs §9.4
// │ Jalur       : RI
// │ Arah data   : id resource terkirim di node satusehat (indeks, bukan data baru) + AnamnesaRi (keluhan utama/
// │               penyerta, Diagnosa Awal Pengkajian Dokter) · JSON diagnosis (DiagnosaKunjungan) · procedure · perencanaan.tindakLanjut · exitDate untuk narasi
// │               "Perjalanan Kunjungan Pasien" (satu-satunya section naratif) · entryDate (Composition.date)
// │ Menunjuk ke : Patient · Encounter · Practitioner (author = DPJP) · semua resource terkirim rawat inap ini
// │ Urutan kirim: PALING AKHIR, sesudah encounter-selesai & episode-selesai
// │ Simpan key  : satusehat.compositionId (lama, tetap dipakai) · compositionSidik (baru: sidik isian builder)
// │ Dipakai oleh: kartu umum (jalur RI) — kartu penutup modal
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-resume-medis (2026-12-20), payload sama (Playbook RI
// │               bab 29, jalur 'ri' di G01CompositionResumeMedis, identifier `RI-{riHdrNo}` — nomor RI bisa sama dgn
// │               nomor RJ). Key yang dibaca = persis key kartu lama. Section tanpa sumber TIDAK dikirim (entry kosong
// │               ditolak validator) dan jumlahnya dilaporkan. Tambahan model langkah (seperti ResumeMedisUgd): sidik →
// │               "Kirim Update" (PUT ke compositionId) bila isian berubah sesudah terkirim; compositionId lama tanpa
// │               sidik = patokan saja, tidak di-PUT. Encounter belum finished = prasyarat (antrean menunda).
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\CompositionTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\AnamnesaRi;
use App\Support\DiagnosaKunjungan;
use App\Support\Terminologi\B02EncounterDischargeDisposition;
use App\Support\Terminologi\G01CompositionResumeMedis;
use Illuminate\Support\Facades\DB;

/**
 * Resume medis RI. Prasyarat keras: Encounter sudah finished. Isinya referensi ke key `satusehat` milik
 * langkah-langkah lain — hanya DIBACA, tidak pernah ditulis. Satu Composition per rawat inap (compositionId).
 */
class ResumeMedisRi extends LangkahKirim
{
    use CompositionTrait;

    private const JALUR_COMPOSITION = 'ri';

    /** Kunci satu-satunya item di peta kirimPerItem (satu Composition per rawat inap). */
    private const KUNCI_ITEM_RESUME = 'resumeMedis';

    public function __construct(protected SumberDataRi $sumberDataRi) {}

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
        return 'Ringkasan pulang rawat inap (Composition) — merangkum resource yang sudah terkirim.';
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
            // Prasyarat, bukan gagal data: di Kirim Semua encounter-selesai bisa masih antre di depannya.
            throw new PrasyaratBelumTerkirim('Selesaikan Encounter dulu — resume medis dikirim setelah kunjungan selesai.');
        }

        $dataKunjunganRi = $konteks->dataKunjungan;
        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDpjp = $this->sumberDataRi->ihsDokter($dataKunjunganRi) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong — lengkapi di master dokter.');

        $petaEntriResume = $this->petaEntri($konteks);
        $narasi = $this->susunNarasi($dataKunjunganRi);
        $sectionKosongList = $this->sectionCompositionKosong($petaEntriResume, $narasi, self::JALUR_COMPOSITION);
        $jumlahSection = $this->jumlahSection();
        if (count($sectionKosongList) >= $jumlahSection) {
            throw new \DomainException('Belum ada resource yang bisa diringkas — kirim data kunjungan lebih dulu.');
        }

        // Item yang disidik = isian builder (tanpa organizationId: bacaKartu tidak memanggil siapkan()).
        // Judul eksplisit (2026-12-20): kartu Volt lama tak mengirim 'title' → bawaan builder "Resume Medis Rawat Jalan"
        // ikut terkirim untuk RI. Resume RI yang sudah bersidik otomatis ditandai "Kirim Update" (PUT) sekali.
        $isianComposition = [
            'title' => 'Resume Medis Rawat Inap',
            'identifier' => 'RI-' . $konteks->noKunjungan,
            'jalur' => self::JALUR_COMPOSITION,
            'patientId' => $ihsPasien,
            'patientName' => (string) ($dataKunjunganRi['regName'] ?? ''),
            'encounterId' => $encounterId,
            'authorId' => $ihsDpjp,
            'authorName' => (string) ($dataKunjunganRi['drDesc'] ?? ''),
            'date' => $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)')->toIso8601String(),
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
     * Node satusehat → slot section resume medis RI. Key yang dibaca = PERSIS key kartu Volt lama.
     *
     * Tanda vital = pengkajian awal + tiap entri observasi lanjutan (+ observationIds record lama); CPPT ikut
     * diagnosis akhir (asesmen harian DPJP), diet = NutritionOrder, riwayat perjalanan = Riwayat Penyakit Sekarang
     * (pola section alur Rawat Inap apikesehatan.com). satusehat.observasiLanjutanIds sengaja TIDAK dimasukkan:
     * isinya campuran MedicationAdministration & Observation tanpa penanda jenis. Belum ada sumber: obat pulang,
     * rekomendasi diet.
     *
     * @return array<string, list<string>> kunci section → daftar referensi "Tipe/id"
     */
    private function petaEntri(KonteksKirim $konteks): array
    {
        // Sama dengan kartu lama: nilai tunggal / daftar datar; isi bersarang diabaikan (kecuali tandaVitalLanjutanIds,
        // yang memang berbentuk [kunci entri => [id, …]] dan diratakan).
        $referensi = fn(string $tipeResource, string $keySatuSehat, bool $ratakan = false) => collect(
            $ratakan ? collect((array) $konteks->satuSehat($keySatuSehat, []))->flatten()->all() : $this->nilaiSebagaiDaftar($konteks->satuSehat($keySatuSehat, []))
        )
            ->filter(fn($idSatuSehat) => is_string($idSatuSehat) && trim($idSatuSehat) !== '')
            ->map(fn($idSatuSehat) => $tipeResource . '/' . $idSatuSehat)
            ->values()
            ->all();

        return [
            'keluhanUtama' => $referensi('Condition', 'chiefComplaintId'),
            'keluhanPenyerta' => $referensi('Condition', 'keluhanPenyertaIds'),
            'riwayatPenyakitSekarang' => array_merge(
                $referensi('Condition', 'riwayatPenyakitSekarangIds'),
                $referensi('ClinicalImpression', 'riwayatPerjalananId'), // bab 6
            ),
            'riwayatPenyakitTerdahulu' => $referensi('Condition', 'riwayatPenyakitDahuluIds'),
            'riwayatPenyakitKeluarga' => $referensi('FamilyMemberHistory', 'riwayatPenyakitKeluargaIds'),
            'riwayatPengobatan' => $referensi('MedicationStatement', 'riwayatPengobatanIds'),
            'riwayatAlergi' => array_merge($referensi('AllergyIntolerance', 'allergyId'), $referensi('AllergyIntolerance', 'allergyIds')),
            'headToToe' => $referensi('Observation', 'headToToeIds'),
            'tandaVital' => array_merge(
                $referensi('Observation', 'pemeriksaanAwalIds'),
                $referensi('Observation', 'observationIds'),
                $referensi('Observation', 'tandaVitalLanjutanIds', true),
            ),
            // Risiko jatuh & skrining gizi = asesmen fungsional berskala; slot LOINC 47420-5 rumahnya.
            'pemeriksaanFungsional' => array_merge(
                $referensi('Observation', 'penilaianObservationIds'),
                $referensi('Observation', 'statusPsikologisIds'), // bab 5b: status psikologis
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
            // Diagnosa RI dipakai sebagai diagnosis akhir — konsisten dengan Encounter.diagnosis saat finish.
            'diagnosisAkhir' => array_merge(
                $referensi('Condition', 'conditionIds'),
                $referensi('ClinicalImpression', 'cpptClinicalImpressionIds'),
            ),
            'dietDiberikan' => $referensi('NutritionOrder', 'nutritionOrderId'),
            'edukasi' => $referensi('Procedure', 'edukasiIds'), // bab 21
            'perencanaanPerawatan' => $referensi('CarePlan', 'perencanaanPulangId'), // bab 22b
            'tindakan' => $referensi('Procedure', 'procedureIds'),
            'kondisiPulang' => $referensi('Condition', 'kondisiPulangId'),
            'rencanaTindakLanjut' => $referensi('ServiceRequest', 'rencanaTindakLanjutId'),
            'obatSaatKunjungan' => array_merge(
                $referensi('MedicationRequest', 'medicationRequestIds'),
                $referensi('MedicationDispense', 'medicationDispenseIds'),
            ),
        ];
    }

    /** Nilai key satusehat → daftar: array apa adanya, nilai tunggal dibungkus (sama dengan kartu lama). */
    private function nilaiSebagaiDaftar(mixed $nilaiKey): array
    {
        return is_array($nilaiKey) ? $nilaiKey : [$nilaiKey];
    }

    /** Narasi section "Perjalanan Kunjungan Pasien" (satu-satunya yang naratif). */
    private function susunNarasi(array $dataKunjunganRi): string
    {
        $bagianNarasiList = [];

        if (($keluhanUtama = AnamnesaRi::keluhanUtama($dataKunjunganRi)) !== '') {
            $bagianNarasiList[] = 'Keluhan utama: ' . $keluhanUtama . '.';
        }
        if (($keluhanPenyerta = AnamnesaRi::keluhanPenyerta($dataKunjunganRi)) !== '') {
            $bagianNarasiList[] = 'Keluhan penyerta: ' . $keluhanPenyerta . '.';
        }

        // Diagnosa Awal Pengkajian Dokter (teks dokter saat masuk) — sumber sama dengan Condition teks RI.
        if (($teksDiagnosaAwalRi = AnamnesaRi::diagnosaAwal($dataKunjunganRi)) !== '') {
            $bagianNarasiList[] = 'Diagnosis awal: ' . rtrim($teksDiagnosaAwalRi, '. ') . '.';
        }

        // Diagnosa RI dari JSON diagnosis (DiagnosaKunjungan, sumber sama dengan Condition RI; primer di depan).
        $diagnosaList = DiagnosaKunjungan::teksKodeNamaIcd10(DiagnosaKunjungan::daftarIcd10UrutPrimer($dataKunjunganRi));
        if ($diagnosaList !== []) {
            $bagianNarasiList[] = 'Diagnosis: ' . implode('; ', $diagnosaList) . '.';
        }

        $tindakanList = collect($dataKunjunganRi['procedure'] ?? [])
            ->map(fn($row) => trim((string) ($row['procedureDesc'] ?? '')))
            ->filter()
            ->all();
        if ($tindakanList !== []) {
            $bagianNarasiList[] = 'Tindakan: ' . implode('; ', $tindakanList) . '.';
        }

        $tindakLanjut = trim((string) ($dataKunjunganRi['perencanaan']['tindakLanjut']['tindakLanjut'] ?? ''));
        if ($tindakLanjut !== '') {
            $bagianNarasiList[] = 'Pulang: ' . (B02EncounterDischargeDisposition::label($tindakLanjut) ?: $tindakLanjut)
                . (filled($dataKunjunganRi['exitDate'] ?? null) ? ' (' . $dataKunjunganRi['exitDate'] . ')' : '') . '.';
        }

        return implode(' ', $bagianNarasiList);
    }
}
