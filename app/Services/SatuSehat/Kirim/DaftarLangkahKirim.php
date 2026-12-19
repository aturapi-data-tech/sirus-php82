<?php

namespace App\Services\SatuSehat\Kirim;

use App\Services\SatuSehat\Kirim\Rj\AllergyRj;
use App\Services\SatuSehat\Kirim\Rj\ChiefComplaintRj;
use App\Services\SatuSehat\Kirim\Rj\ClinicalImpressionRj;
use App\Services\SatuSehat\Kirim\Rj\ConditionRj;
use App\Services\SatuSehat\Kirim\Rj\EncounterRj;
use App\Services\SatuSehat\Kirim\Rj\EncounterSelesaiRj;
use App\Services\SatuSehat\Kirim\Rj\HeadToToeRj;
use App\Services\SatuSehat\Kirim\Rj\KeluhanPenyertaRj;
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
use App\Services\SatuSehat\Kirim\Rj\RencanaTindakLanjutRj;
use App\Services\SatuSehat\Kirim\Rj\ResumeMedisRj;
use App\Services\SatuSehat\Kirim\Rj\RiwayatKeluargaRj;
use App\Services\SatuSehat\Kirim\Rj\RiwayatPengobatanRj;
use App\Services\SatuSehat\Kirim\Rj\RiwayatPenyakitRj;
use App\Services\SatuSehat\Kirim\Rj\RiwayatPerjalananRj;
use App\Services\SatuSehat\Kirim\Rj\StatusPsikologisRj;
use App\Services\SatuSehat\Kirim\Rj\SumberDataRj;
use App\Services\SatuSehat\Kirim\Rj\TelaahResepRj;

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
        'laporan-operasi' => LaporanOperasiRj::class,
        'clinical-impression' => ClinicalImpressionRj::class,
        'penilaian' => PenilaianRj::class,
        'nyeri-kesadaran' => NyeriKesadaranRj::class,
        'status-psikologis' => StatusPsikologisRj::class,
        'telaah-resep' => TelaahResepRj::class,
        'prognosis' => PrognosisRj::class,
        'rencana-tindak-lanjut' => RencanaTindakLanjutRj::class,
        'permintaan-rawat-inap' => PermintaanRawatInapRj::class,
        'kondisi-pulang' => KondisiPulangRj::class,
        'encounter-selesai' => EncounterSelesaiRj::class,
        'resume-medis' => ResumeMedisRj::class,
    ];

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
        throw new \InvalidArgumentException("Jalur SATUSEHAT belum didukung model langkah: {$jalur}");
    }

    /** @return array<string, class-string<LangkahKirim>> */
    private static function kelasPerLangkah(string $jalur): array
    {
        if ($jalur === 'RJ') {
            return self::RJ;
        }

        return [];
    }
}
