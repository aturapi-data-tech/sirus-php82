<?php

namespace App\Services\SatuSehat;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : — (pintu pemicu → antrean)
// │ Arah data   : titik alur pelayanan (mis. TaskId4 RJ) → jadwalkanKirimRj() → job KirimSatuSehatRj (Redis)
// │               titik alur bertahap (TTD Dokter, Simpan Coding, hasil lab, …) → jadwalkanPemicuRj() → PEMICU_RJ
// │               UGD: jadwalkanKirimUgd() / jadwalkanPemicuUgd() → PEMICU_UGD → job KirimSatuSehatUgd
// │               RI : jadwalkanKirimRi() (CPPT, observasi, penilaian, edukasi, diagnosa — hanya bila Encounter RI ada)
// │                    / jadwalkanPemicuRi() → PEMICU_RI (TTD Pengkajian Awal/Dokter, Coding, lab, radiologi,
// │                    TaskId7 per lembar, Kasir Pulang) → job KirimSatuSehatRi
// │ Manual saja : batal & koreksi lab/radiologi TIDAK ditaruh di sini (keputusan user 2026-12-30) → kartu Kirim, Kirim
// │               Semua, Monitoring. Antrean lab/radiologi hanya order baru, hasil pertama, dan yang terputus.
// │ Catatan     : TIDAK PERNAH melempar. SATUSEHAT_QUEUE_REDIS=false = tidak menaruh apa pun (tak konek Redis).
// │               Redis tak terjangkau = dicatat di log + RSTXN_SATUSEHAT_KIRIMS (GAGAL, muncul di tab Status
// │               Kirim) dan mengembalikan false → pemanggil menampilkan toast. Simpan petugas tetap berhasil.
// └─────────────────────────────────────────────────────────────────────────

use App\Jobs\SatuSehat\KirimSatuSehatRj;
use App\Jobs\SatuSehat\KirimSatuSehatUgd;
use App\Jobs\SatuSehat\KirimSatuSehatRi;
use App\Services\SatuSehat\Kirim\DaftarLangkahKirim;
use App\Support\AnamnesaRi;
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
        return self::jadwalkanKirim('RJ', $rjNo, $langkahKirim, $tundaDetik);
    }

    /**
     * Padanan jadwalkanKirimRj() untuk kunjungan UGD (job KirimSatuSehatUgd, langkah DaftarLangkahKirim::UGD).
     *
     * @return bool false = gagal ditaruh ke Redis (sudah dicatat ke tabel status); true = ditaruh / sengaja tak dipakai.
     */
    public static function jadwalkanKirimUgd(string $rjNo, string $langkahKirim, int $tundaDetik = 0): bool
    {
        return self::jadwalkanKirim('UGD', $rjNo, $langkahKirim, $tundaDetik);
    }

    /** Padanan untuk kunjungan RI (job KirimSatuSehatRi, langkah DaftarLangkahKirim::RI). $riHdrNo = rihdr_no. */
    public static function jadwalkanKirimRi(string $riHdrNo, string $langkahKirim, int $tundaDetik = 0): bool
    {
        return self::jadwalkanKirim('RI', $riHdrNo, $langkahKirim, $tundaDetik);
    }

    /** Inti jadwalkanKirimRj/Ugd/Ri — satu jalur, satu job per jalur. */
    private static function jadwalkanKirim(string $jalur, string $rjNo, string $langkahKirim, int $tundaDetik): bool
    {
        try {
            if (!DaftarLangkahKirim::ada($jalur, $langkahKirim)) {
                Log::warning("SATUSEHAT antrean: langkah {$jalur} tidak dikenal '{$langkahKirim}' ({$jalur} {$rjNo}) — tidak ditaruh.");

                return true;
            }
            if ($rjNo === '' || !config('satusehat.antrean_redis')) {
                return true;
            }

            // Satu pernyataan, tanpa variabel: PendingDispatch baru menaruh ke Redis saat objeknya
            // dihancurkan — harus terjadi DI DALAM try ini supaya Redis mati tetap tertangkap.
            // Cabang per jalur ditulis eksplisit (bukan nama kelas dirakit) — jalur lain tak punya job.
            if ($jalur === 'RJ') {
                KirimSatuSehatRj::dispatch($rjNo, $langkahKirim)
                    ->delay($tundaDetik > 0 ? now()->addSeconds($tundaDetik) : null);
            }
            if ($jalur === 'UGD') {
                KirimSatuSehatUgd::dispatch($rjNo, $langkahKirim)
                    ->delay($tundaDetik > 0 ? now()->addSeconds($tundaDetik) : null);
            }
            if ($jalur === 'RI') {
                KirimSatuSehatRi::dispatch($rjNo, $langkahKirim)
                    ->delay($tundaDetik > 0 ? now()->addSeconds($tundaDetik) : null);
            }

            return true;
        } catch (\Throwable $exception) {
            // Redis/Horizon mati atau bermasalah: jangan gagalkan pekerjaan petugas — catat supaya tampil di Status Kirim.
            Log::warning("SATUSEHAT antrean: {$jalur}:{$rjNo}:{$langkahKirim} GAGAL ditaruh — " . rtrim($exception->getMessage(), ".") . ". Kirim lewat tombol modal.");
            StatusKirimSatuSehat::tandaiGagalAkhir($jalur, $rjNo, $langkahKirim, 'Antrean (Redis) tidak terjangkau - kirim manual.');

            return false;
        }
    }

    /**
     * PEMICU RJ → langkah yang ditaruh. Satu pemicu = satu kejadian di lapangan saat bagian EMR-nya SAH
     * (bukan tiap Simpan): datanya sudah final, jadi yang terkirim bukan versi setengah jadi.
     * TaskId4 (encounter) & tambah diagnosa (condition) memakai jadwalkanKirimRj() langsung. Condition juga ikut
     * TTD Dokter (dulu TaskId5 — dipindah 2026-12-20 supaya sama dengan UGD).
     * Finish Encounter & Resume Medis SENGAJA tidak ada di sini (keputusan user 2026-12-19: manual).
     * Daftar lengkap & alasan: skill satusehat-kirim §1c.
     */
    public const PEMICU_RJ = [
        // Dokter mengesahkan rekam medis (TTD biasa & TTD atas nama dokter).
        'ttd-dokter' => [
            'condition', 'observation', 'head-to-toe', 'nyeri-kesadaran', 'penilaian', 'status-psikologis', 'riwayat-perjalanan',
            'procedure', 'clinical-impression', 'prognosis', 'rencana-rawat', 'rencana-tindak-lanjut', 'kondisi-pulang', 'medication-request',
            // "Tidak ada alergi" (716186003) tidak butuh Coding — jangan menunggu Simpan Coding yang belum tentu terjadi.
            'allergy',
            // Hanya bila SNOMED-nya sudah terpasang (Coding): buka kunci → keluhan diubah → TTD ulang = update (PUT).
            'chief-complaint',
            // Edukasi yang dikunci sebelum Encounter ada; sesudahnya TTD petugas menaruhnya sendiri (jadwalkanKirimRj).
            'edukasi',
        ],
        // Kode SNOMED/KFA baru terpasang lewat layar Coding — keluhan/riwayat/alergi menunggu ini.
        'simpan-coding' => [
            'chief-complaint', 'keluhan-penyerta', 'riwayat-penyakit', 'riwayat-keluarga', 'riwayat-pengobatan', 'allergy',
        ],
        // Order dibuat → ServiceRequest saja; hasilnya menyusul lewat 'hasil-lab' (TTD-E).
        'order-lab' => ['lab'],
        'hasil-lab' => ['lab'],
        // Order dibuat → ServiceRequest + ACSN; laporannya menyusul lewat 'bacaan-radiologi' (TTD-E).
        'order-radiologi' => ['radiologi'],
        'bacaan-radiologi' => ['radiologi'],
        // TTD-E bacaan Pemeriksaan dengan Alat → SR+ACSN, Observation, DiagnosticReport, lalu gambar ke DICOM Router.
        'bacaan-alat' => ['pemeriksaan-alat'],
        'telaah-resep' => ['telaah-resep'],
        // Resep ikut ditaruh sebagai pengaman: dispense menunjuk MedicationRequest-nya.
        'obat-diserahkan' => ['medication-request', 'medication-dispense'],
    ];

    /**
     * PEMICU UGD → langkah yang ditaruh. Prinsip sama dengan PEMICU_RJ, hanya nama langkah UGD
     * (UGD tak punya prognosis/keluhan-penyerta; punya kedatangan, perencanaan-pulang, pemberian-obat).
     * UGD tak punya TaskId4/TaskId5: Encounter ditaruh lewat pengaman (encounterId kosong) di pemicu mana pun
     * — paling awal saat TTD Screening (triase); Condition ikut TTD Dokter bila diagnosa sudah ada, dan
     * tambah ICD-10 di EMR Diagnosa memakai jadwalkanKirimUgd('condition', 180) langsung.
     * Lab/radiologi/laporan-operasi/permintaan-rawat-inap: langkah yang belum terdaftar di DaftarLangkahKirim::UGD
     * dilewati diam-diam (log) sampai didaftarkan.
     * Finish Encounter & Resume Medis SENGAJA tidak ada di sini (sama dengan RJ: manual).
     */
    public const PEMICU_UGD = [
        // Perawat/dokter menandatangani Screening (instrumen triase) — pasien datang & ditriase.
        'ttd-screening' => ['kedatangan'],
        // Dokter mengesahkan rekam medis UGD (TTD biasa & TTD atas nama dokter).
        'ttd-dokter' => [
            'kedatangan', 'condition', 'observation', 'head-to-toe', 'nyeri-kesadaran', 'penilaian', 'status-psikologis',
            'riwayat-perjalanan', 'procedure', 'clinical-impression', 'rencana-rawat', 'rencana-tindak-lanjut', 'perencanaan-pulang',
            'kondisi-pulang', 'medication-request', 'pemberian-obat',
            // Edukasi yang dikunci sebelum Encounter ada; sesudahnya TTD petugas menaruhnya sendiri (jadwalkanKirimUgd).
            'edukasi',
            // "Tidak ada alergi" (716186003) tidak butuh Coding — jangan menunggu Simpan Coding yang belum tentu terjadi.
            'allergy',
            // Hanya bila SNOMED-nya sudah terpasang (Coding): buka kunci → keluhan diubah → TTD ulang = update (PUT).
            'chief-complaint',
        ],
        // Kode SNOMED/KFA baru terpasang lewat layar Coding UGD — keluhan/riwayat/alergi menunggu ini.
        'simpan-coding' => [
            'chief-complaint', 'riwayat-penyakit', 'riwayat-keluarga', 'riwayat-pengobatan', 'allergy',
        ],
        // Order dibuat → ServiceRequest saja; hasilnya menyusul lewat 'hasil-lab' (TTD-E).
        'order-lab' => ['lab'],
        'hasil-lab' => ['lab'],
        // Order dibuat → ServiceRequest + ACSN; laporannya menyusul lewat 'bacaan-radiologi' (TTD-E).
        'order-radiologi' => ['radiologi'],
        'bacaan-radiologi' => ['radiologi'],
        // TTD-E bacaan Pemeriksaan dengan Alat → SR+ACSN, Observation, DiagnosticReport, lalu gambar ke DICOM Router.
        'bacaan-alat' => ['pemeriksaan-alat'],
        'telaah-resep' => ['telaah-resep'],
        // Resep ikut ditaruh sebagai pengaman: dispense menunjuk MedicationRequest-nya.
        'obat-diserahkan' => ['medication-request', 'medication-dispense'],
    ];

    /**
     * PEMICU RI → langkah yang ditaruh. Prinsip sama dengan PEMICU_RJ/UGD (kejadian saat bagian EMR-nya SAH), tapi
     * rawat inap tak punya satu momen "TTD Dokter": pengesahannya per bagian — TTD Pengkajian Awal (perawat), TTD
     * Pengkajian Dokter (DPJP), Simpan Coding, hasil lab H, bacaan radiologi TTD-E, TaskId7 per lembar resep, dan
     * Kasir Pulang (exitDate tercatat = rawat inap selesai → isian penutup + sapuan semua isian berjalan).
     * Isian berjalan selama dirawat (CPPT, observasi, penilaian, edukasi, tambah ICD-10/ICD-9) memakai
     * jadwalkanKirimRi() langsung dari layarnya, hanya bila Encounter RI sudah ada.
     * Encounter pengaman (encounterId kosong) didahulukan. EpisodeOfCare TIDAK dikirim untuk RI biasa (2026-12-23).
     * Finish Encounter / Finish Episode & Resume Medis SENGAJA tidak ada di sini (sama dengan RJ/UGD: manual).
     */
    public const PEMICU_RI = [
        // Perawat menandatangani Pengkajian Awal RI — tanda vital awal + status emosional.
        'ttd-pengkajian-awal' => ['observation', 'status-psikologis'],
        // DPJP menandatangani Pengkajian Dokter RI — pemeriksaan fisik, riwayat perjalanan penyakit, rencana diet,
        // diagnosa yang sudah ada, dan alergi bila tak butuh Coding ("Tidak ada alergi" = 716186003).
        // chief-complaint hanya bila SNOMED-nya sudah terpasang (Coding) → TTD ulang sesudah buka kunci = update (PUT).
        'ttd-pengkajian-dokter' => ['condition', 'head-to-toe', 'riwayat-perjalanan', 'diet', 'allergy', 'chief-complaint'],
        // Kode SNOMED/KFA baru terpasang lewat layar Coding SATUSEHAT RI — keluhan/riwayat/alergi menunggu ini.
        'simpan-coding' => [
            'chief-complaint', 'keluhan-penyerta', 'riwayat-penyakit', 'riwayat-keluarga', 'riwayat-pengobatan', 'allergy',
        ],
        // Order dibuat → ServiceRequest saja; hasilnya menyusul lewat 'hasil-lab' (TTD-E).
        'order-lab' => ['lab'],
        'hasil-lab' => ['lab'],
        // Order dibuat → ServiceRequest + ACSN; laporannya menyusul lewat 'bacaan-radiologi' (TTD-E).
        'order-radiologi' => ['radiologi'],
        'bacaan-radiologi' => ['radiologi'],
        // TTD-E bacaan Pemeriksaan dengan Alat → SR+ACSN, Observation, DiagnosticReport, lalu gambar ke DICOM Router.
        'bacaan-alat' => ['pemeriksaan-alat'],
        // TaskId7 satu lembar resep. Resep ikut ditaruh sebagai pengaman: dispense menunjuk MedicationRequest-nya.
        'obat-diserahkan' => ['medication-request', 'medication-dispense'],
        // Kasir memproses pulang (exitDate tercatat): penutup rawat inap + sapuan isian berjalan yang belum terkirim
        // (mis. Encounter baru dibuat sesudah entri ditulis). Worker hanya mengirim yang belum terkirim / berubah.
        'pasien-pulang' => [
            'condition', 'procedure', 'observation', 'observasi-lanjutan', 'cppt', 'penilaian', 'edukasi', 'medication-request',
            'prognosis', 'perencanaan-pulang', 'rencana-tindak-lanjut', 'kondisi-pulang',
        ],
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
        return self::jadwalkanPemicu('RJ', self::PEMICU_RJ, $rjNo, $pemicu);
    }

    /**
     * Padanan jadwalkanPemicuRj() untuk UGD (PEMICU_UGD). Aturan sama: Encounter pengaman didahulukan bila
     * encounterId kosong, langkah opsional hanya bila datanya ada, tidak memeriksa "sudah terkirim".
     *
     * @return bool false = Redis tak terjangkau (langkah pertama sudah dicatat ke tabel status) → pemanggil toast.
     */
    public static function jadwalkanPemicuUgd(string $rjNo, string $pemicu): bool
    {
        return self::jadwalkanPemicu('UGD', self::PEMICU_UGD, $rjNo, $pemicu);
    }

    /**
     * Padanan jadwalkanPemicuRj() untuk RI (PEMICU_RI). Aturan sama.
     *
     * @return bool false = Redis tak terjangkau (langkah pertama sudah dicatat ke tabel status) → pemanggil toast.
     */
    public static function jadwalkanPemicuRi(string $riHdrNo, string $pemicu): bool
    {
        return self::jadwalkanPemicu('RI', self::PEMICU_RI, $riHdrNo, $pemicu);
    }

    /**
     * Order radiologi baru (Kirim Order di EMR, Tambah Order di layar radiologi). Panggil SESUDAH transaksi selesai.
     *
     * @param  string $jalur RJ / UGD / RI
     * @return bool false = Redis tak terjangkau → pemanggil toast.
     */
    public static function jadwalkanOrderRadiologi(string $jalur, string $noKunjungan): bool
    {
        return match ($jalur) {
            'RJ' => self::jadwalkanPemicuRj($noKunjungan, 'order-radiologi'),
            'UGD' => self::jadwalkanPemicuUgd($noKunjungan, 'order-radiologi'),
            'RI' => self::jadwalkanPemicuRi($noKunjungan, 'order-radiologi'),
            default => true,
        };
    }

    /**
     * Order laboratorium baru (Kirim Order di EMR, Tambah Order di menu Lab). Panggil SESUDAH transaksi selesai.
     *
     * @param  string $jalur RJ / UGD / RI
     * @return bool false = Redis tak terjangkau → pemanggil toast.
     */
    public static function jadwalkanOrderLab(string $jalur, string $noKunjungan): bool
    {
        return match ($jalur) {
            'RJ' => self::jadwalkanPemicuRj($noKunjungan, 'order-lab'),
            'UGD' => self::jadwalkanPemicuUgd($noKunjungan, 'order-lab'),
            'RI' => self::jadwalkanPemicuRi($noKunjungan, 'order-lab'),
            default => true,
        };
    }

    /**
     * Inti jadwalkanPemicuRj/Ugd/Ri.
     *
     * @param  array<string, list<string>> $daftarPemicu PEMICU_RJ / PEMICU_UGD / PEMICU_RI
     */
    private static function jadwalkanPemicu(string $jalur, array $daftarPemicu, string $rjNo, string $pemicu): bool
    {
        if (!isset($daftarPemicu[$pemicu])) {
            Log::warning("SATUSEHAT antrean: pemicu {$jalur} tidak dikenal '{$pemicu}' ({$jalur} {$rjNo}) — tidak ditaruh.");

            return true;
        }
        if ($rjNo === '' || !config('satusehat.antrean_redis')) {
            return true;
        }

        try {
            $dataKunjungan = DaftarLangkahKirim::sumberData($jalur)->baca($rjNo);
        } catch (\Throwable $exception) {
            // Data tak terbaca: taruh semua, worker yang akan menolak dengan pesan yang jelas.
            $dataKunjungan = null;
        }

        $langkahList = array_values(array_filter(
            $daftarPemicu[$pemicu],
            fn(string $langkahKirim) => $dataKunjungan === null || self::adaDataLangkah($jalur, $langkahKirim, $dataKunjungan, $pemicu),
        ));
        $jedaDetik = 0;
        if ($dataKunjungan === null || blank($dataKunjungan['satusehat']['encounterId'] ?? '')) {
            array_unshift($langkahList, 'encounter');
            $jedaDetik = self::JEDA_SESUDAH_ENCOUNTER;
        }

        foreach ($langkahList as $langkahKirim) {
            $tundaDetik = $langkahKirim === 'encounter' ? 0 : $jedaDetik + (self::JEDA_TAMBAHAN[$langkahKirim] ?? 0);
            if (!self::jadwalkanKirim($jalur, $rjNo, $langkahKirim, $tundaDetik)) {
                // Redis mati: berhenti — mencoba langkah berikutnya hanya menambah tunggu koneksi.
                return false;
            }
        }

        return true;
    }

    /** Data opsional: tak ada isinya = langkah memang tak perlu dikirim (bukan kekurangan EMR). */
    private static function adaDataLangkah(string $jalur, string $langkahKirim, array $dataKunjungan, string $pemicu): bool
    {
        if ($jalur === 'RI') {
            return self::adaDataLangkahRi($langkahKirim, $dataKunjungan, $pemicu);
        }

        return match ($langkahKirim) {
            // Di TTD Dokter alergi hanya ditaruh bila sudah bisa dikirim tanpa Coding. "Ya" tanpa alergen tetap
            // ditaruh saat Simpan Coding — di sana penolakannya (alergen belum diisi) memang perlu terlihat.
            'allergy' => $pemicu !== 'ttd-dokter' || self::alergiSiapTanpaCoding($dataKunjungan),
            // Di TTD Dokter keluhan utama hanya ditaruh bila kode SNOMED-nya sudah diisi lewat Coding SATUSEHAT.
            'chief-complaint' => $pemicu !== 'ttd-dokter' || trim((string) ($dataKunjungan['anamnesa']['keluhanUtama']['snomedCode'] ?? '')) !== '',
            'procedure' => !empty($dataKunjungan['procedure']),
            'clinical-impression' => !empty($dataKunjungan['diagnosis']),
            'medication-request', 'medication-dispense' => EresepJson::adaObat($dataKunjungan),
            // Hanya dipakai PEMICU_UGD (RJ menaruh condition lewat jadwalkanKirimRj langsung). Tanpa ICD-10 → langkah
            // Condition UGD gagal data; tak ada diagnosa sama sekali = belum waktunya, bukan kekurangan.
            'condition' => !empty($dataKunjungan['diagnosis']),
            'pemberian-obat' => !empty($dataKunjungan['observasi']['obatDanCairan']['pemberianObatDanCairan']),
            'rencana-rawat' => trim((string) ($dataKunjungan['perencanaan']['terapi']['terapi'] ?? '')) !== '',
            'persalinan' => !empty($dataKunjungan['laporanPersalinanUGD']),
            'bayi-baru-lahir' => !empty($dataKunjungan['pengkajianAwalBayiUGD']),
            'smpk' => !empty($dataKunjungan['suratKematianUGD']['isFinal']),
            'edukasi' => !empty($dataKunjungan[$jalur === 'UGD' ? 'edukasiPasienTerintegrasiUGD' : 'edukasiPasienTerintegrasiRJ']),
            default => true,
        };
    }

    /**
     * Padanan adaDataLangkah() untuk JSON RI (datadaftarri_json). Langkah yang tanpa datanya melempar gagal DATA
     * (CPPT, penilaian, diet, diagnosa, tindakan, resep) hanya ditaruh bila isinya ada; langkah yang sudah
     * mengembalikan DILEWATI sendiri (observasi lanjutan, prognosis, edukasi kosong, …) dibiarkan.
     */
    private static function adaDataLangkahRi(string $langkahKirim, array $dataKunjunganRi, string $pemicu): bool
    {
        return match ($langkahKirim) {
            'allergy' => $pemicu !== 'ttd-pengkajian-dokter' || self::alergiSiapTanpaCodingRi($dataKunjunganRi),
            'chief-complaint' => $pemicu !== 'ttd-pengkajian-dokter' || trim((string) (AnamnesaRi::koding($dataKunjunganRi, 'keluhanUtama')['snomedCode'] ?? '')) !== '',
            // ConditionRi membaca JSON diagnosis (App\Support\DiagnosaKunjungan), diisi syncDiagnosaJson EMR Diagnosa RI.
            'condition' => !empty($dataKunjunganRi['diagnosis']),
            'procedure' => !empty($dataKunjunganRi['procedure']),
            'medication-request', 'medication-dispense' => EresepJson::adaObat($dataKunjunganRi),
            'cppt' => !empty($dataKunjunganRi['cppt']),
            'penilaian' => !empty($dataKunjunganRi['penilaian']['resikoJatuh']) || !empty($dataKunjunganRi['penilaian']['gizi']),
            'edukasi' => !empty($dataKunjunganRi['edukasiPasienTerintegrasi']),
            'diet' => trim((string) ($dataKunjunganRi['pengkajianDokter']['rencana']['diet'] ?? '')) !== '',
            default => true,
        };
    }

    /**
     * Alergi RI (Pengkajian Dokter) siap dikirim tanpa Coding: "Tidak ada alergi", atau "Ya" yang alergennya
     * sudah terisi (kode tunggal / daftar Coding). Belum diisi sama sekali → tidak ditaruh (langkahnya DILEWATI).
     */
    private static function alergiSiapTanpaCodingRi(array $dataKunjunganRi): bool
    {
        $alergiPasien = AnamnesaRi::alergi($dataKunjunganRi);
        if ($alergiPasien === null) {
            return false;
        }

        return $alergiPasien['adaAlergi'] !== 'Ya'
            || trim($alergiPasien['snomedCode']) !== ''
            || !empty(AnamnesaRi::koding($dataKunjunganRi, 'alergi')['alergenList'] ?? []);
    }

    /** "Tidak ada alergi" (kode dipaksa 716186003 oleh normalisasi) atau "Ya" yang alergennya sudah terisi. */
    private static function alergiSiapTanpaCoding(array $dataKunjungan): bool
    {
        $alergiPasienList = C10AllergyIntoleranceSnomed::normalisasi($dataKunjungan['anamnesa']['alergi'] ?? []);

        return ($alergiPasienList['adaAlergi'] ?? '') !== 'Ya'
            || !empty($alergiPasienList['alergenList'])
            || trim((string) ($alergiPasienList['snomedCode'] ?? '')) !== '';
    }
}
