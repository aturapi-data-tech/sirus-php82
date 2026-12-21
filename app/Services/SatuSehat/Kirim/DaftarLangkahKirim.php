<?php

namespace App\Services\SatuSehat\Kirim;

use App\Services\SatuSehat\BatalLayanan\LangkahBatalLayanan;
use App\Services\SatuSehat\Kirim\Rj\AllergyRj;
use App\Services\SatuSehat\Kirim\Rj\AsuhanKeperawatanRj;
use App\Services\SatuSehat\Kirim\Rj\RencanaRawatRj;
use App\Services\SatuSehat\Kirim\Rj\ChiefComplaintRj;
use App\Services\SatuSehat\Kirim\Rj\ClinicalImpressionRj;
use App\Services\SatuSehat\Kirim\Rj\ConditionRj;
use App\Services\SatuSehat\Kirim\Rj\EdukasiRj;
use App\Services\SatuSehat\Kirim\Rj\EncounterRj;
use App\Services\SatuSehat\Kirim\Rj\EncounterSelesaiRj;
use App\Services\SatuSehat\Kirim\Rj\HeadToToeRj;
use App\Services\SatuSehat\Kirim\Rj\KeluhanPenyertaRj;
use App\Services\SatuSehat\Kirim\Rj\KepesertaanRj;
use App\Services\SatuSehat\Kirim\Rj\KondisiPulangRj;
use App\Services\SatuSehat\Kirim\Rj\LabRj;
use App\Services\SatuSehat\Kirim\Rj\LaporanOperasiRj;
use App\Services\SatuSehat\Kirim\Rj\MedicationDispenseRj;
use App\Services\SatuSehat\Kirim\Rj\MedicationRequestRj;
use App\Services\SatuSehat\Kirim\Rj\NyeriKesadaranRj;
use App\Services\SatuSehat\Kirim\Rj\ObservationRj;
use App\Services\SatuSehat\Kirim\Rj\PenilaianRj;
use App\Services\SatuSehat\Kirim\Rj\PermintaanRawatInapRj;
use App\Services\SatuSehat\Kirim\Rj\ProcedureRj;
use App\Services\SatuSehat\Kirim\Rj\PrognosisRj;
use App\Services\SatuSehat\Kirim\Rj\RadiologiRj;
use App\Services\SatuSehat\Kirim\Rj\PemeriksaanAlatRj;
use App\Services\SatuSehat\Kirim\Rj\RencanaTindakLanjutRj;
use App\Services\SatuSehat\Kirim\Rj\ResumeMedisRj;
use App\Services\SatuSehat\Kirim\Rj\RiwayatKeluargaRj;
use App\Services\SatuSehat\Kirim\Rj\RiwayatPengobatanRj;
use App\Services\SatuSehat\Kirim\Rj\RiwayatPenyakitRj;
use App\Services\SatuSehat\Kirim\Rj\RiwayatPerjalananRj;
use App\Services\SatuSehat\Kirim\Rj\StatusPsikologisRj;
use App\Services\SatuSehat\Kirim\Rj\SumberDataRj;
use App\Services\SatuSehat\Kirim\Rj\TelaahResepRj;
use App\Services\SatuSehat\Kirim\Ri\AllergyRi;
use App\Services\SatuSehat\Kirim\Ri\BayiBaruLahirRi;
use App\Services\SatuSehat\Kirim\Ri\ChiefComplaintRi;
use App\Services\SatuSehat\Kirim\Ri\ConditionRi;
use App\Services\SatuSehat\Kirim\Ri\CpptRi;
use App\Services\SatuSehat\Kirim\Ri\DietRi;
use App\Services\SatuSehat\Kirim\Ri\EdukasiRi;
use App\Services\SatuSehat\Kirim\Ri\EncounterRi;
use App\Services\SatuSehat\Kirim\Ri\EncounterSelesaiRi;
use App\Services\SatuSehat\Kirim\Ri\EpisodeRi;
use App\Services\SatuSehat\Kirim\Ri\EpisodeSelesaiRi;
use App\Services\SatuSehat\Kirim\Ri\HeadToToeRi;
use App\Services\SatuSehat\Kirim\Ri\KeluhanPenyertaRi;
use App\Services\SatuSehat\Kirim\Ri\KondisiPulangRi;
use App\Services\SatuSehat\Kirim\Ri\LabRi;
use App\Services\SatuSehat\Kirim\Ri\MedicationDispenseRi;
use App\Services\SatuSehat\Kirim\Ri\MedicationRequestRi;
use App\Services\SatuSehat\Kirim\Ri\ObservasiLanjutanRi;
use App\Services\SatuSehat\Kirim\Ri\ObservationRi;
use App\Services\SatuSehat\Kirim\Ri\PenilaianRi;
use App\Services\SatuSehat\Kirim\Ri\PerencanaanPulangRi;
use App\Services\SatuSehat\Kirim\Ri\PersalinanRi;
use App\Services\SatuSehat\Kirim\Ri\ProcedureRi;
use App\Services\SatuSehat\Kirim\Ri\PrognosisRi;
use App\Services\SatuSehat\Kirim\Ri\RadiologiRi;
use App\Services\SatuSehat\Kirim\Ri\PemeriksaanAlatRi;
use App\Services\SatuSehat\Kirim\Ri\RencanaTindakLanjutRi;
use App\Services\SatuSehat\Kirim\Ri\ResumeMedisRi;
use App\Services\SatuSehat\Kirim\Ri\RiwayatKeluargaRi;
use App\Services\SatuSehat\Kirim\Ri\RiwayatPengobatanRi;
use App\Services\SatuSehat\Kirim\Ri\RiwayatPenyakitRi;
use App\Services\SatuSehat\Kirim\Ri\RiwayatPerjalananRi;
use App\Services\SatuSehat\Kirim\Ri\SmpkRi;
use App\Services\SatuSehat\Kirim\Ri\StatusPsikologisRi;
use App\Services\SatuSehat\Kirim\Ri\SumberDataRi;
use App\Services\SatuSehat\Kirim\Ugd\AllergyUgd;
use App\Services\SatuSehat\Kirim\Ugd\PersalinanUgd;
use App\Services\SatuSehat\Kirim\Ugd\BayiBaruLahirUgd;
use App\Services\SatuSehat\Kirim\Ugd\SmpkUgd;
use App\Services\SatuSehat\Kirim\Ugd\AsuhanKeperawatanUgd;
use App\Services\SatuSehat\Kirim\Ugd\RencanaRawatUgd;
use App\Services\SatuSehat\Kirim\Ugd\ChiefComplaintUgd;
use App\Services\SatuSehat\Kirim\Ugd\ClinicalImpressionUgd;
use App\Services\SatuSehat\Kirim\Ugd\ConditionUgd;
use App\Services\SatuSehat\Kirim\Ugd\EncounterSelesaiUgd;
use App\Services\SatuSehat\Kirim\Ugd\EdukasiUgd;
use App\Services\SatuSehat\Kirim\Ugd\EncounterUgd;
use App\Services\SatuSehat\Kirim\Ugd\HeadToToeUgd;
use App\Services\SatuSehat\Kirim\Ugd\KedatanganUgd;
use App\Services\SatuSehat\Kirim\Ugd\KondisiPulangUgd;
use App\Services\SatuSehat\Kirim\Ugd\LabUgd;
use App\Services\SatuSehat\Kirim\Ugd\LaporanOperasiUgd;
use App\Services\SatuSehat\Kirim\Ugd\MedicationDispenseUgd;
use App\Services\SatuSehat\Kirim\Ugd\MedicationRequestUgd;
use App\Services\SatuSehat\Kirim\Ugd\NyeriKesadaranUgd;
use App\Services\SatuSehat\Kirim\Ugd\ObservationUgd;
use App\Services\SatuSehat\Kirim\Ugd\PemberianObatUgd;
use App\Services\SatuSehat\Kirim\Ugd\PenilaianUgd;
use App\Services\SatuSehat\Kirim\Ugd\PermintaanRawatInapUgd;
use App\Services\SatuSehat\Kirim\Ugd\RadiologiUgd;
use App\Services\SatuSehat\Kirim\Ugd\PemeriksaanAlatUgd;
use App\Services\SatuSehat\Kirim\Ugd\PerencanaanPulangUgd;
use App\Services\SatuSehat\Kirim\Ugd\ProcedureUgd;
use App\Services\SatuSehat\Kirim\Ugd\RencanaTindakLanjutUgd;
use App\Services\SatuSehat\Kirim\Ugd\ResumeMedisUgd;
use App\Services\SatuSehat\Kirim\Ugd\RiwayatKeluargaUgd;
use App\Services\SatuSehat\Kirim\Ugd\RiwayatPengobatanUgd;
use App\Services\SatuSehat\Kirim\Ugd\RiwayatPenyakitUgd;
use App\Services\SatuSehat\Kirim\Ugd\RiwayatPerjalananUgd;
use App\Services\SatuSehat\Kirim\Ugd\StatusPsikologisUgd;
use App\Services\SatuSehat\Kirim\Ugd\TelaahResepUgd;
use App\Services\SatuSehat\Kirim\Ugd\SumberDataUgd;

/**
 * Daftar langkah kirim per jalur: nama langkah → kelas langkah. Satu-satunya tempat mendaftarkan
 * langkah — dipakai kartu, antrean, dan Kirim Ulang. Nama di luar daftar ditolak (tak ada cabang "lainnya").
 */
final class DaftarLangkahKirim
{
    /** @var array<string, class-string<LangkahKirim>> */
    public const RJ = [
        'encounter' => EncounterRj::class,
        'condition' => ConditionRj::class,
        'observation' => ObservationRj::class,
        'head-to-toe' => HeadToToeRj::class,
        'procedure' => ProcedureRj::class,
        'medication-request' => MedicationRequestRj::class,
        'chief-complaint' => ChiefComplaintRj::class,
        'keluhan-penyerta' => KeluhanPenyertaRj::class,
        'riwayat-penyakit' => RiwayatPenyakitRj::class,
        'riwayat-keluarga' => RiwayatKeluargaRj::class,
        'riwayat-pengobatan' => RiwayatPengobatanRj::class,
        'riwayat-perjalanan' => RiwayatPerjalananRj::class,
        'allergy' => AllergyRj::class,
        'medication-dispense' => MedicationDispenseRj::class,
        'lab' => LabRj::class,
        'radiologi' => RadiologiRj::class,
        'pemeriksaan-alat' => PemeriksaanAlatRj::class,
        'laporan-operasi' => LaporanOperasiRj::class,
        'clinical-impression' => ClinicalImpressionRj::class,
        'penilaian' => PenilaianRj::class,
        'nyeri-kesadaran' => NyeriKesadaranRj::class,
        'status-psikologis' => StatusPsikologisRj::class,
        'telaah-resep' => TelaahResepRj::class,
        'prognosis' => PrognosisRj::class,
        'rencana-rawat' => RencanaRawatRj::class,
        'asuhan-keperawatan' => AsuhanKeperawatanRj::class,
        'edukasi' => EdukasiRj::class,
        'rencana-tindak-lanjut' => RencanaTindakLanjutRj::class,
        'permintaan-rawat-inap' => PermintaanRawatInapRj::class,
        'kondisi-pulang' => KondisiPulangRj::class,
        'encounter-selesai' => EncounterSelesaiRj::class,
        'resume-medis' => ResumeMedisRj::class,
    ];

    /**
     * Langkah klaim BPJS RJ — sengaja terpisah dari RJ: tidak ikut Kirim Semua, antrean otomatis, maupun
     * hitungan Capaian. Selama modulnya khusus Sandbox, ModulSandbox menutupnya di production.
     */
    public const KLAIM_RJ = [
        'kepesertaan' => KepesertaanRj::class,
    ];

    /**
     * Langkah UGD yang sudah memakai model langkah (Tahap 1: EMR). Langkah UGD lain masih kartu Volt lama di
     * pages/transaksi/ugd/satu-sehat sampai tahapnya dipindah.
     */
    /**
     * RI: seluruhnya model langkah sejak 2026-12-20 (kartu Volt lama ri/satu-sehat/⚡kirim-* dihapus). Urutan = urutan
     * Kirim Semua & kartu di modal; key `satusehat` sama dengan kartu lama, jadi data terkirim lama tetap terbaca.
     */
    public const RI = [
        'encounter' => EncounterRi::class,
        'episode' => EpisodeRi::class,
        'condition' => ConditionRi::class,
        'procedure' => ProcedureRi::class,
        'observation' => ObservationRi::class,
        'head-to-toe' => HeadToToeRi::class,
        'medication-request' => MedicationRequestRi::class,
        'chief-complaint' => ChiefComplaintRi::class,
        'keluhan-penyerta' => KeluhanPenyertaRi::class,
        'riwayat-penyakit' => RiwayatPenyakitRi::class,
        'riwayat-keluarga' => RiwayatKeluargaRi::class,
        'riwayat-pengobatan' => RiwayatPengobatanRi::class,
        'riwayat-perjalanan' => RiwayatPerjalananRi::class,
        'allergy' => AllergyRi::class,
        'medication-dispense' => MedicationDispenseRi::class,
        'observasi-lanjutan' => ObservasiLanjutanRi::class,
        'lab' => LabRi::class,
        'radiologi' => RadiologiRi::class,
        'pemeriksaan-alat' => PemeriksaanAlatRi::class,
        'cppt' => CpptRi::class,
        'penilaian' => PenilaianRi::class,
        'status-psikologis' => StatusPsikologisRi::class,
        'diet' => DietRi::class,
        'edukasi' => EdukasiRi::class,
        'perencanaan-pulang' => PerencanaanPulangRi::class,
        'prognosis' => PrognosisRi::class,
        'rencana-tindak-lanjut' => RencanaTindakLanjutRi::class,
        'kondisi-pulang' => KondisiPulangRi::class,
        'persalinan' => PersalinanRi::class,
        'bayi-baru-lahir' => BayiBaruLahirRi::class,
        'smpk' => SmpkRi::class,
        'encounter-selesai' => EncounterSelesaiRi::class,
        'episode-selesai' => EpisodeSelesaiRi::class,
        'resume-medis' => ResumeMedisRi::class,
    ];

    public const UGD = [
        'encounter' => EncounterUgd::class,
        'kedatangan' => KedatanganUgd::class,
        'condition' => ConditionUgd::class,
        'observation' => ObservationUgd::class,
        'head-to-toe' => HeadToToeUgd::class,
        'persalinan' => PersalinanUgd::class,
        'bayi-baru-lahir' => BayiBaruLahirUgd::class,
        'procedure' => ProcedureUgd::class,
        'medication-request' => MedicationRequestUgd::class,
        'chief-complaint' => ChiefComplaintUgd::class,
        'riwayat-penyakit' => RiwayatPenyakitUgd::class,
        'riwayat-keluarga' => RiwayatKeluargaUgd::class,
        'riwayat-pengobatan' => RiwayatPengobatanUgd::class,
        'riwayat-perjalanan' => RiwayatPerjalananUgd::class,
        'allergy' => AllergyUgd::class,
        'medication-dispense' => MedicationDispenseUgd::class,
        'pemberian-obat' => PemberianObatUgd::class,
        'lab' => LabUgd::class,
        'radiologi' => RadiologiUgd::class,
        'pemeriksaan-alat' => PemeriksaanAlatUgd::class,
        'laporan-operasi' => LaporanOperasiUgd::class,
        'clinical-impression' => ClinicalImpressionUgd::class,
        'penilaian' => PenilaianUgd::class,
        'nyeri-kesadaran' => NyeriKesadaranUgd::class,
        'status-psikologis' => StatusPsikologisUgd::class,
        'telaah-resep' => TelaahResepUgd::class,
        'rencana-rawat' => RencanaRawatUgd::class,
        'asuhan-keperawatan' => AsuhanKeperawatanUgd::class,
        'edukasi' => EdukasiUgd::class,
        'rencana-tindak-lanjut' => RencanaTindakLanjutUgd::class,
        'permintaan-rawat-inap' => PermintaanRawatInapUgd::class,
        'perencanaan-pulang' => PerencanaanPulangUgd::class,
        'kondisi-pulang' => KondisiPulangUgd::class,
        'smpk' => SmpkUgd::class,
        'encounter-selesai' => EncounterSelesaiUgd::class,
        'resume-medis' => ResumeMedisUgd::class,
    ];

    /** Langkah di luar kartu Kirim: tidak ikut Kirim Semua, Capaian, maupun pemicu antrean. */
    private const DI_LUAR_KARTU = [LangkahBatalLayanan::NAMA => LangkahBatalLayanan::class];

    public static function ada(string $jalur, string $namaLangkah): bool
    {
        return isset(self::kelasPerLangkah($jalur)[$namaLangkah]);
    }

    public static function buat(string $jalur, string $namaLangkah): LangkahKirim
    {
        $kelasLangkah = self::kelasPerLangkah($jalur)[$namaLangkah]
            ?? throw new \InvalidArgumentException("Langkah SATUSEHAT {$jalur} tidak dikenal: {$namaLangkah}");

        return app($kelasLangkah);
    }

    public static function sumberData(string $jalur): SumberDataKunjungan
    {
        if ($jalur === 'RJ') {
            return app(SumberDataRj::class);
        }
        if ($jalur === 'UGD') {
            return app(SumberDataUgd::class);
        }
        if ($jalur === 'RI') {
            return app(SumberDataRi::class);
        }
        throw new \InvalidArgumentException("Jalur SATUSEHAT belum didukung model langkah: {$jalur}");
    }

    /** @return array<string, class-string<LangkahKirim>> */
    private static function kelasPerLangkah(string $jalur): array
    {
        if ($jalur === 'RI') {
            return self::RI + self::DI_LUAR_KARTU;
        }
        if ($jalur === 'RJ') {
            return self::RJ + self::KLAIM_RJ + self::DI_LUAR_KARTU;
        }
        if ($jalur === 'UGD') {
            return self::UGD + self::DI_LUAR_KARTU;
        }

        return [];
    }
}
