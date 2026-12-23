<?php

namespace App\Support\Pacs;

use Carbon\Carbon;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Indeks studi DICOM (RSTXN_PACS_STUDIS) dan pengiriman gambar ke DICOM Router SATUSEHAT.
 * Berkas gambarnya tetap di Orthanc. DDL: docs/ddl-pacs-studi.sql.
 */
class StudiService
{
    private const PER_HALAMAN = 200;

    public function __construct(private OrthancClient $orthanc, private ImagingStudySatuSehat $imagingStudy) {}

    public static function tabelTersedia(): bool
    {
        try {
            return Schema::hasTable('rstxn_pacs_studis');
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Samakan RSTXN_PACS_STUDIS dengan isi Orthanc. Aman diulang (kunci: study_uid).
     *
     * @return array{baru: int, diperbarui: int}
     */
    public function sinkron(): array
    {
        $hasil = ['baru' => 0, 'diperbarui' => 0];
        $mulai = 0;

        do {
            $studiList = $this->orthanc->studiList($mulai, self::PER_HALAMAN);
            foreach ($studiList as $studi) {
                $kunci = $this->simpan($studi);
                if ($kunci !== null) {
                    $hasil[$kunci]++;
                }
            }
            $mulai += self::PER_HALAMAN;
        } while (count($studiList) === self::PER_HALAMAN);

        return $hasil;
    }

    /** Ambil gambar satu nomor order sekarang juga, tanpa menunggu sinkron berkala. Mengembalikan jumlah studinya. */
    public function sinkronNomor(string $nomor): int
    {
        $studiList = $this->orthanc->cariNomor($nomor);
        foreach ($studiList as $studi) {
            $this->simpan($studi);
        }

        return count($studiList);
    }

    private function simpan(array $studi): ?string
    {
        $tag = $studi['MainDicomTags'] ?? [];
        $pasien = $studi['PatientMainDicomTags'] ?? [];
        $tambahan = $studi['RequestedTags'] ?? [];
        $studyUid = $tag['StudyInstanceUID'] ?? null;
        if (! $studyUid) {
            return null;
        }

        $data = [
            'orthanc_id' => $studi['ID'],
            'accession_no' => $this->teks($tag['AccessionNumber'] ?? null, 64),
            'reg_no' => $this->teks($pasien['PatientID'] ?? null, 64),
            'reg_name' => $this->namaPasien($pasien['PatientName'] ?? null),
            'sex' => $this->teks($pasien['PatientSex'] ?? null, 16),
            'birth_date' => $this->waktu($pasien['PatientBirthDate'] ?? null),
            'modalitas' => $this->teks(str_replace('\\', ', ', $tambahan['ModalitiesInStudy'] ?? ''), 100),
            'studi_desc' => $this->teks($tag['StudyDescription'] ?? null, 400),
            'studi_date' => $this->waktu($tag['StudyDate'] ?? null, $tag['StudyTime'] ?? null),
            'jml_series' => count($studi['Series'] ?? []),
            'jml_gambar' => (int) ($tambahan['NumberOfStudyRelatedInstances'] ?? 0),
            'updated_at' => now(),
        ];

        $lama = DB::table('rstxn_pacs_studis')->where('study_uid', $studyUid)->first(['study_uid', 'jml_gambar']);
        if (! $lama) {
            DB::table('rstxn_pacs_studis')->insert($data + ['study_uid' => $studyUid, 'router_status' => 'B', 'created_at' => now()]);

            return 'baru';
        }

        // Gambar susulan sesudah studi terkirim: tandai belum terkirim supaya tidak ada gambar yang tertinggal.
        if ($data['jml_gambar'] > (int) $lama->jml_gambar) {
            $data = ['router_status' => 'B', 'imagingstudy_id' => null, 'satusehat_date' => null] + $data;
        }
        DB::table('rstxn_pacs_studis')->where('study_uid', $studyUid)->update($data);

        return 'diperbarui';
    }

    /**
     * Teruskan studi ke DICOM Router SATUSEHAT lewat C-STORE dan catat hasilnya.
     * Berhasil = DITERIMA ROUTER; penerimaan oleh SATUSEHAT adalah proses router sesudahnya.
     *
     * @param  bool  $ulang  true = petugas sengaja mengirim lagi studi yang sudah diterima router
     * @return array{berhasil: bool, pesan: string}
     */
    /**
     * @param bool $pemeriksaanAlat true hanya dari langkah SATUSEHAT `pemeriksaan-alat`, yang mengirim ServiceRequest
     *                              nomor A… lebih dulu; dari menu PACS nomor A… tetap ditolak.
     */
    /**
     * @param  list<string>|null  $fotoList  id Orthanc foto yang dikirim; null = seluruh studi. Pemeriksaan alat mengirim
     *                                       hanya foto yang belum pernah terkirim: SATUSEHAT menolak unggahan studi
     *                                       yang memuat foto lama (HTTP 409 di router, uji staging A99001 2026-12-22).
     */
    public function kirimKeRouter(string $studyUid, ?string $userName, bool $ulang = false, bool $pemeriksaanAlat = false, ?array $fotoList = null): array
    {
        $studi = DB::table('rstxn_pacs_studis')->where('study_uid', $studyUid)->first();
        if (! $studi) {
            return ['berhasil' => false, 'pesan' => 'Studi tidak ditemukan.'];
        }
        // Pemeriksaan alat (A1001, ...): gambar dikirim langkah SATUSEHAT `pemeriksaan-alat` sesudah TTD-E, tepat setelah
        // ServiceRequest-nya terbentuk — bukan dari menu PACS (No. RM gambar belum tentu sudah dicek dokter).
        if (PemeriksaanAlat::nomorAlat($studi->accession_no) && ! $pemeriksaanAlat) {
            return ['berhasil' => false, 'pesan' => 'Gambar pemeriksaan alat dikirim otomatis bersama bacaannya sesudah TTD-E (SATUSEHAT › Pemeriksaan dengan Alat).'];
        }
        // Layar bisa basi (tab lain sudah mengirim): jangan kirim dobel tanpa disengaja.
        if ($studi->router_status === 'T' && ! $ulang) {
            return ['berhasil' => false, 'pesan' => 'Studi ini sudah diterima DICOM Router. Muat ulang daftar, lalu pakai Kirim ulang bila memang perlu.'];
        }
        // Router mencocokkan citra dengan ServiceRequest lewat Accession Number.
        if (blank($studi->accession_no)) {
            return ['berhasil' => false, 'pesan' => 'Accession Number kosong, studi tidak bisa dicocokkan dengan order di SATUSEHAT.'];
        }

        $mulai = microtime(true);
        $waktuKirim = now();
        try {
            $respons = $fotoList === null
                ? $this->orthanc->kirimStudi($studi->orthanc_id, config('services.dicom_router.modality'))
                : $this->orthanc->kirimResource($fotoList, config('services.dicom_router.modality'));
            $gagal = (int) ($respons['FailedInstancesCount'] ?? 0);
            $berhasil = $gagal === 0;
            $pesan = $berhasil ? 'Studi diterima DICOM Router.' : "{$gagal} gambar ditolak DICOM Router.";
        } catch (Throwable $e) {
            report($e);
            $berhasil = false;
            // Orthanc menaruh sebab sebenarnya di Details, bukan di pesan HTTP.
            $detail = $e instanceof RequestException ? ($e->response->json('Details') ?: $e->response->json('Message')) : null;
            $pesan = 'Gagal mengirim ke DICOM Router: '.($detail ?: $e->getMessage());
        }

        DB::transaction(function () use ($studyUid, $userName, $berhasil, $pesan, $mulai, $waktuKirim) {
            DB::table('rstxn_pacs_kirims')->insert([
                'study_uid' => $studyUid,
                'user_name' => $this->teks($userName, 100),
                'sukses_status' => $berhasil ? '1' : '0',
                'keterangan' => $this->teks($pesan, 1000),
                'durasi_ms' => (int) round((microtime(true) - $mulai) * 1000),
                'created_at' => now(),
            ]);
            DB::table('rstxn_pacs_studis')->where('study_uid', $studyUid)->update([
                'router_status' => $berhasil ? 'T' : 'G',
                'router_date' => $waktuKirim,
                'imagingstudy_id' => null,
                'satusehat_date' => null,
            ]);
        });

        return ['berhasil' => $berhasil, 'pesan' => Str::limit($pesan, 200)];
    }

    /** Id Orthanc semua foto satu studi (untuk mengirim hanya foto baru). */
    public function fotoList(string $studyUid): array
    {
        $orthancId = DB::table('rstxn_pacs_studis')->where('study_uid', $studyUid)->value('orthanc_id');

        return $orthancId ? $this->orthanc->fotoList((string) $orthancId) : [];
    }

    /**
     * Tanyakan ke SATUSEHAT apakah studi yang diterima router sudah masuk: ImagingStudy ada, diperbarui sesudah
     * kiriman terakhir, dan semua berkas gambarnya tersimpan. Hasil "masuk" disimpan, tidak ditanyakan lagi.
     *
     * @return array{masuk: bool, galat: bool, pesan: string}
     */
    public function cekSatuSehat(string $studyUid): array
    {
        $studi = DB::table('rstxn_pacs_studis')->where('study_uid', $studyUid)->first();
        if (! $studi || $studi->router_status !== 'T') {
            return ['masuk' => false, 'galat' => false, 'pesan' => 'Gambar ini belum diterima DICOM Router.'];
        }
        try {
            $hasil = $this->imagingStudy->cari($studyUid);
        } catch (Throwable $e) {
            report($e);

            return ['masuk' => false, 'galat' => true, 'pesan' => 'SATUSEHAT tidak bisa ditanya sekarang. Coba lagi nanti.'];
        }
        // Kirim ulang memperbarui ImagingStudy yang sama; tanggal lama = kiriman terakhir belum sampai (2 menit = beda jam server).
        if (! $hasil || $hasil['diubah']->lt(Carbon::parse($studi->router_date)->subMinutes(2))) {
            return ['masuk' => false, 'galat' => false, 'pesan' => 'Belum masuk SATUSEHAT.'];
        }
        if ($hasil['berkas'] < $hasil['jumlah']) {
            return ['masuk' => false, 'galat' => false, 'pesan' => "Catatan sudah masuk SATUSEHAT, berkas gambar baru {$hasil['berkas']} dari {$hasil['jumlah']}."];
        }
        // Syarat router_date: jangan menandai masuk bila studi dikirim ulang selagi kita bertanya.
        DB::table('rstxn_pacs_studis')->where('study_uid', $studyUid)->where('router_status', 'T')->where('router_date', $studi->router_date)
            ->update(['imagingstudy_id' => $hasil['id'], 'satusehat_date' => now()]);

        return ['masuk' => true, 'galat' => false, 'pesan' => 'Gambar sudah masuk SATUSEHAT.'];
    }

    /** Status kirim untuk layar. @return array{label: string, variant: string} */
    public static function status(object $studi): array
    {
        return match (true) {
            $studi->router_status === 'G' => ['label' => 'Gagal kirim', 'variant' => 'danger'],
            $studi->router_status !== 'T' => ['label' => 'Belum dikirim', 'variant' => 'gray'],
            filled($studi->satusehat_date) => ['label' => 'Masuk SATUSEHAT', 'variant' => 'success'],
            // Router mengirim berkas tiap 6 menit; lewat 30 menit berarti ada yang perlu dilihat.
            Carbon::parse($studi->router_date)->lt(now()->subMinutes(30)) => ['label' => 'Belum masuk SATUSEHAT', 'variant' => 'warning'],
            default => ['label' => 'Menunggu SATUSEHAT', 'variant' => 'info'],
        };
    }

    /** DB ber-charset WE8ISO8859P1 (1 byte/karakter): potong per karakter sudah aman. */
    private function teks(?string $nilai, int $maks): ?string
    {
        $nilai = trim((string) $nilai);

        return $nilai === '' ? null : mb_substr($nilai, 0, $maks);
    }

    /** "BELAKANG^DEPAN" → "BELAKANG DEPAN" */
    private function namaPasien(?string $nama): ?string
    {
        return $this->teks(preg_replace('/\s+/', ' ', str_replace('^', ' ', (string) $nama)), 400);
    }

    /** Tanggal DICOM YYYYMMDD + jam HHMMSS.FFFFFF; alat kadang mengisi tidak lengkap → null, bukan galat. */
    private function waktu(?string $tanggal, ?string $jam = null): ?Carbon
    {
        if (! preg_match('/^(\d{4})(\d{2})(\d{2})$/', trim((string) $tanggal), $t) || ! checkdate((int) $t[2], (int) $t[3], (int) $t[1])) {
            return null;
        }
        preg_match('/^([01]\d|2[0-3])([0-5]\d)?([0-5]\d)?/', trim((string) $jam), $j);

        return Carbon::create((int) $t[1], (int) $t[2], (int) $t[3], (int) ($j[1] ?? 0), (int) ($j[2] ?? 0), (int) ($j[3] ?? 0));
    }
}
