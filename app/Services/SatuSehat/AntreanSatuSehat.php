<?php

namespace App\Services\SatuSehat;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : — (pintu pemicu → antrean)
// │ Arah data   : titik alur pelayanan (mis. TaskId4 RJ) → jadwalkanKirimRj() → job KirimSatuSehatRj (Redis)
// │               titik alur bertahap (TTD Dokter, Simpan Coding, hasil lab, …) → jadwalkanPemicuRj() → PEMICU_RJ
// │ Catatan     : TIDAK PERNAH melempar. SATUSEHAT_QUEUE_REDIS=false = tidak menaruh apa pun (tak konek Redis).
// │               Redis tak terjangkau = dicatat di log + RSTXN_SATUSEHAT_KIRIMS (GAGAL, muncul di tab Status
// │               Kirim) dan mengembalikan false → pemanggil menampilkan toast. Simpan petugas tetap berhasil.
// └─────────────────────────────────────────────────────────────────────────

use App\Jobs\SatuSehat\KirimSatuSehatRj;
use App\Services\SatuSehat\Kirim\DaftarLangkahKirim;
use App\Support\EresepJson;
use App\Support\Terminologi\C10AllergyIntoleranceSnomed;
use Illuminate\Support\Facades\Log;

/**
 * Satu-satunya pintu yang dipakai alur pelayanan untuk menaruh kiriman SATUSEHAT ke antrean.
 * Panggil SESUDAH transaksi DB selesai (data yang akan dibaca worker sudah tersimpan).
 */
final class AntreanSatuSehat
{
    /**
     * @param  int $tundaDetik jeda sebelum dikerjakan — perubahan beruntun (MR menambah beberapa ICD-10)
     *                         terkumpul jadi satu kiriman yang membaca data terakhir
     * @return bool false = gagal ditaruh ke Redis (sudah dicatat ke tabel status); true = ditaruh / sengaja tak dipakai.
     */
    public static function jadwalkanKirimRj(string $rjNo, string $langkahKirim, int $tundaDetik = 0): bool
    {
        try {
            if (!DaftarLangkahKirim::ada('RJ', $langkahKirim)) {
                Log::warning("SATUSEHAT antrean: langkah RJ tidak dikenal '{$langkahKirim}' (RJ {$rjNo}) — tidak ditaruh.");

                return true;
            }
            if ($rjNo === '' || !config('satusehat.antrean_redis')) {
                return true;
            }

            // Satu pernyataan, tanpa variabel: PendingDispatch baru menaruh ke Redis saat objeknya
            // dihancurkan — harus terjadi DI DALAM try ini supaya Redis mati tetap tertangkap.
            KirimSatuSehatRj::dispatch($rjNo, $langkahKirim)
                ->delay($tundaDetik > 0 ? now()->addSeconds($tundaDetik) : null);

            return true;
        } catch (\Throwable $exception) {
            // Redis/Horizon mati atau bermasalah: jangan gagalkan pekerjaan petugas — catat supaya tampil di Status Kirim.
            Log::warning("SATUSEHAT antrean: RJ:{$rjNo}:{$langkahKirim} GAGAL ditaruh — " . rtrim($exception->getMessage(), ".") . ". Kirim lewat tombol modal.");
            StatusKirimSatuSehat::tandaiGagalAkhir('RJ', $rjNo, $langkahKirim, 'Antrean (Redis) tidak terjangkau - kirim manual.');

            return false;
        }
    }

    /**
     * PEMICU RJ → langkah yang ditaruh. Satu pemicu = satu kejadian di lapangan saat bagian EMR-nya SAH
     * (bukan tiap Simpan): datanya sudah final, jadi yang terkirim bukan versi setengah jadi.
     * TaskId4 (encounter), TaskId5 & tambah diagnosa (condition) memakai jadwalkanKirimRj() langsung.
     * Finish Encounter & Resume Medis SENGAJA tidak ada di sini (keputusan user 2026-12-19: manual).
     * Daftar lengkap & alasan: skill satusehat-kirim §1c.
     */
    public const PEMICU_RJ = [
        // Dokter mengesahkan rekam medis (TTD biasa & TTD atas nama dokter).
        'ttd-dokter' => [
            'observation', 'head-to-toe', 'nyeri-kesadaran', 'penilaian', 'status-psikologis', 'riwayat-perjalanan',
            'procedure', 'clinical-impression', 'prognosis', 'rencana-tindak-lanjut', 'kondisi-pulang', 'medication-request',
            // "Tidak ada alergi" (716186003) tidak butuh Coding — jangan menunggu Simpan Coding yang belum tentu terjadi.
            'allergy',
        ],
        // Kode SNOMED/KFA baru terpasang lewat layar Coding — keluhan/riwayat/alergi menunggu ini.
        'simpan-coding' => [
            'chief-complaint', 'keluhan-penyerta', 'riwayat-penyakit', 'riwayat-keluarga', 'riwayat-pengobatan', 'allergy',
        ],
        'hasil-lab' => ['lab'],
        'bacaan-radiologi' => ['radiologi'],
        'telaah-resep' => ['telaah-resep'],
        // Resep ikut ditaruh sebagai pengaman: dispense menunjuk MedicationRequest-nya.
        'obat-diserahkan' => ['medication-request', 'medication-dispense'],
    ];

    /** Jeda sesudah Encounter pengaman — Encounter harus sudah jadi sebelum resource lain menunjuknya. */
    private const JEDA_SESUDAH_ENCOUNTER = 30;

    /** Langkah yang bergantung pada langkah lain di pemicu yang sama → jeda tambahan. */
    private const JEDA_TAMBAHAN = ['medication-dispense' => 30];

    /**
     * Taruh semua langkah milik satu pemicu. Encounter didahulukan sebagai PENGAMAN (perawat lupa TaskId4),
     * langkah lain menyusul sesudah jeda. Langkah yang datanya memang opsional (tindakan, resep, diagnosa) hanya
     * ditaruh bila datanya ada — supaya pasien tanpa resep tidak muncul merah palsu di Monitoring.
     *
     * TIDAK memeriksa "sudah terkirim" — itu tugas worker (MesinKirim membaca JSON sesudah kunci didapat).
     * Pengecualian: Encounter yang id-nya sudah ada tidak ditaruh lagi, karena bila Redis mati catatan
     * "antrean tak terjangkau" akan menimpa status hijaunya.
     *
     * @return bool false = Redis tak terjangkau (langkah pertama sudah dicatat ke tabel status) → pemanggil toast.
     */
    public static function jadwalkanPemicuRj(string $rjNo, string $pemicu): bool
    {
        if (!isset(self::PEMICU_RJ[$pemicu])) {
            Log::warning("SATUSEHAT antrean: pemicu RJ tidak dikenal '{$pemicu}' (RJ {$rjNo}) — tidak ditaruh.");

            return true;
        }
        if ($rjNo === '' || !config('satusehat.antrean_redis')) {
            return true;
        }

        try {
            $dataKunjungan = DaftarLangkahKirim::sumberData('RJ')->baca($rjNo);
        } catch (\Throwable $exception) {
            // Data tak terbaca: taruh semua, worker yang akan menolak dengan pesan yang jelas.
            $dataKunjungan = null;
        }

        $langkahList = array_values(array_filter(
            self::PEMICU_RJ[$pemicu],
            fn(string $langkahKirim) => $dataKunjungan === null || self::adaDataLangkah($langkahKirim, $dataKunjungan, $pemicu),
        ));
        $jeda = 0;
        if ($dataKunjungan === null || blank($dataKunjungan['satusehat']['encounterId'] ?? '')) {
            array_unshift($langkahList, 'encounter');
            $jeda = self::JEDA_SESUDAH_ENCOUNTER;
        }

        foreach ($langkahList as $langkahKirim) {
            $tundaDetik = $langkahKirim === 'encounter' ? 0 : $jeda + (self::JEDA_TAMBAHAN[$langkahKirim] ?? 0);
            if (!self::jadwalkanKirimRj($rjNo, $langkahKirim, $tundaDetik)) {
                // Redis mati: berhenti — mencoba langkah berikutnya hanya menambah tunggu koneksi.
                return false;
            }
        }

        return true;
    }

    /** Data opsional: tak ada isinya = langkah memang tak perlu dikirim (bukan kekurangan EMR). */
    private static function adaDataLangkah(string $langkahKirim, array $dataKunjungan, string $pemicu): bool
    {
        return match ($langkahKirim) {
            // Di TTD Dokter alergi hanya ditaruh bila sudah bisa dikirim tanpa Coding. "Ya" tanpa alergen tetap
            // ditaruh saat Simpan Coding — di sana penolakannya (alergen belum diisi) memang perlu terlihat.
            'allergy' => $pemicu !== 'ttd-dokter' || self::alergiSiapTanpaCoding($dataKunjungan),
            'procedure' => !empty($dataKunjungan['procedure']),
            'clinical-impression' => !empty($dataKunjungan['diagnosis']),
            'medication-request', 'medication-dispense' => self::adaResep($dataKunjungan),
            default => true,
        };
    }

    /** "Tidak ada alergi" (kode dipaksa 716186003 oleh normalisasi) atau "Ya" yang alergennya sudah terisi. */
    private static function alergiSiapTanpaCoding(array $dataKunjungan): bool
    {
        $alergi = C10AllergyIntoleranceSnomed::normalisasi($dataKunjungan['anamnesa']['alergi'] ?? []);

        return ($alergi['adaAlergi'] ?? '') !== 'Ya'
            || !empty($alergi['alergenList'])
            || trim((string) ($alergi['snomedCode'] ?? '')) !== '';
    }

    private static function adaResep(array $dataKunjungan): bool
    {
        foreach (EresepJson::lembar($dataKunjungan) as $lembarResep) {
            if (!empty($lembarResep['nonRacikan']) || !empty($lembarResep['racikan'])) {
                return true;
            }
        }

        return false;
    }
}
