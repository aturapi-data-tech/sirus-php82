<?php

namespace App\Support\Pacs;

use App\Support\OracleLob;
use Carbon\Carbon;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * PDF dari alat tanpa DICOM (Master Alat PACS, Cara Kirim = FTP): alat menaruh PDF di foldernya di server FTP, SIRUS
 * mengambilnya tiap menit (pacs:ambil-ftp), membungkusnya menjadi DICOM bernomor A..., lalu menyimpannya di Orthanc.
 * Sesudah itu EMR menemukannya lewat Cek Gambar, sama seperti gambar dari alat DICOM.
 *
 * Pasien HANYA ditentukan dari nomor A... di nama berkas, tidak pernah ditebak dari nama. Tanpa nomor yang sah = Berkas
 * Belum Cocok (PACS - Daftar Studi), petugas mengisi nomornya. PDF asli selalu dipindah ke _arsip, tidak dihapus.
 * Catatan per berkas: RSTXN_PACS_BERKAS (DDL docs/ddl-pacs-berkas.sql).
 */
class BerkasAlat
{
    /** Folder PDF asli yang sudah diproses, sejajar dengan folder alat. */
    public const FOLDER_ARSIP = '_arsip';

    public const BELUM_COCOK = 'B';

    public const COCOK = 'C';

    public const DIGANTI = 'G';

    public const DIABAIKAN = 'A';

    private const UKURAN_MAKSIMAL = 20 * 1024 * 1024;

    /** PDF tanpa penanda akhir dianggap masih dikirim alat sampai umurnya melewati ini. */
    private const MENIT_TUNGGU_UTUH = 10;

    /** Kunjungan RJ/UGD (dan RI yang sudah pulang) yang diperiksa mundur sekian hari. */
    private const HARI_OTOMATIS = 7;

    private const HARI_MANUAL = 31;

    /** Alasan yang gugur bila kunjungannya sudah diketahui (Cek Gambar di EMR), lihat ambilNomor. */
    private const TIDAK_DITEMUKAN = 'tidak ditemukan di kunjungan';

    public function __construct(private OrthancClient $orthanc, private StudiService $studi, private AlatPacs $alatPacs) {}

    public static function aktif(): bool
    {
        return (bool) config('services.ftp_alat.aktif');
    }

    public static function siap(): bool
    {
        try {
            return DB::getSchemaBuilder()->hasTable('rstxn_pacs_berkas');
        } catch (Throwable) {
            return false;
        }
    }

    /** Server FTP dari Pengaturan Integrasi > FTP Alat. */
    protected function ftp(): Filesystem
    {
        if (! function_exists('ftp_connect')) {
            throw new \RuntimeException('Ekstensi PHP ftp belum dipasang di server SIRUS.');
        }
        if (blank(config('services.ftp_alat.host'))) {
            throw new \RuntimeException('Alamat server FTP belum diisi.');
        }

        return Storage::build([
            'driver' => 'ftp',
            'host' => (string) config('services.ftp_alat.host'),
            'port' => (int) (config('services.ftp_alat.port') ?: 21),
            'username' => (string) config('services.ftp_alat.user'),
            'password' => (string) config('services.ftp_alat.password'),
            'root' => (string) (config('services.ftp_alat.folder') ?: '/'),
            'timeout' => 10,
            'throw' => true,
        ]);
    }

    /** Tombol Tes koneksi: masuk, lalu tulis, baca, dan hapus berkas kecil di _arsip. */
    public function tes(): void
    {
        $this->selisihJam($this->ftp());
    }

    /** @return int jumlah PDF yang menunggu di folder alat (tombol Tes di Master Alat PACS) */
    public function jumlahMenunggu(string $folder): int
    {
        $ftp = $this->ftp();
        // vsftpd menjawab folder yang tidak ada dengan daftar kosong, jadi keberadaannya dicek tersendiri.
        if (! in_array($folder, $ftp->directories(), true)) {
            throw new \DomainException("Folder {$folder} tidak ada di server FTP.");
        }

        return count($this->pdfList($ftp, $folder));
    }

    /**
     * Ambil semua PDF yang sudah selesai dikirim alat.
     *
     * @return array{cocok: int, belumCocok: int, tertunda: int}
     */
    public function jalankan(): array
    {
        $kunci = Cache::lock('pacs-berkas-alat', 600);
        if (! $kunci->get()) {
            return ['cocok' => 0, 'belumCocok' => 0, 'tertunda' => 0];
        }
        try {
            return $this->ambil();
        } finally {
            $kunci->release();
        }
    }

    /**
     * Cek Gambar di EMR: PDF nomor ini diambil dan dijadikan DICOM saat itu juga, tanpa menunggu pacs:ambil-ftp. PDF tanpa
     * nomor ikut diproses (jadi Berkas Belum Cocok); PDF milik nomor lain dibiarkan supaya klik petugas tetap cepat.
     *
     * Nomor A... unik se-RS dan kunjungannya sudah terbuka, jadi tanpa batas hari: EKG lama tetap masuk ke pasien yang sudah
     * pulang, termasuk PDF yang terlanjur di Berkas Belum Cocok karena batas hari itu.
     *
     * @param  string  $jalur  RJ, UGD, atau RI
     * @return string|null alasan PDF tidak bisa diambil; null = tidak ada masalah (sudah diambil, atau memang belum ada PDF baru)
     */
    public function ambilNomor(string $nomor, string $jalur, string $noKunjungan, string $userName): ?string
    {
        if (! self::aktif()) {
            return 'FTP Alat belum aktif di Pengaturan Integrasi.';
        }
        if (! self::siap()) {
            return 'Tabel berkas alat belum dipasang (docs/ddl-pacs-berkas.sql).';
        }
        try {
            // Server mati ketahuan di sini, bukan menunggu batas waktu di tiap folder alat.
            $this->ftp()->directories();
        } catch (Throwable $e) {
            report($e);

            return 'Server FTP alat tidak bisa dihubungi. Coba lagi sebentar.';
        }
        try {
            $hasil = Cache::lock('pacs-berkas-alat', 600)->block(5, function () use ($nomor, $jalur, $noKunjungan, $userName) {
                $kunjungan = ['jalur' => $jalur, 'noKunjungan' => $noKunjungan];
                $hasil = $this->ambil($nomor, $kunjungan);
                if ($hasil['cocok'] === 0 && $hasil['tertunda'] === 0 && $this->cobaLagiDariArsip($nomor, $kunjungan, $userName)) {
                    $hasil['cocok']++;
                }

                return $hasil;
            });
        } catch (LockTimeoutException) {
            return 'PDF alat sedang diambil. Coba lagi sebentar.';
        } catch (ConnectionException|RequestException $e) {
            report($e);

            return 'Server gambar (Orthanc) tidak bisa dihubungi. PDF tetap aman di server FTP.';
        } catch (Throwable $e) {
            report($e);

            return 'PDF dari alat gagal diambil. Coba lagi sebentar.';
        }
        if ($hasil['cocok'] > 0) {
            return null;
        }
        if ($hasil['tertunda'] > 0) {
            return "PDF {$nomor} belum selesai dikirim alat atau gagal disimpan. Coba lagi sebentar.";
        }

        return $this->alasanDitolak($nomor);
    }

    /** PDF bernomor ini yang ditolak sesudah PDF terakhir yang diterima (mis. nomor batal, beda jenis pemeriksaan). */
    private function alasanDitolak(string $nomor): ?string
    {
        $berkas = $this->ditolakTerakhir($nomor);

        return $berkas ? "PDF {$nomor} masuk Berkas Belum Cocok: {$berkas->keterangan}" : null;
    }

    private function ditolakTerakhir(string $nomor): ?object
    {
        $terakhirCocok = (int) DB::table('rstxn_pacs_berkas')->where('nomor', $nomor)->where('status', self::COCOK)->max('berkas_id');

        return DB::table('rstxn_pacs_berkas')->where('status', self::BELUM_COCOK)->where('berkas_id', '>', $terakhirCocok)
            ->whereRaw('UPPER(nama_berkas) LIKE ?', ["%{$nomor}%"])->orderByDesc('berkas_id')->get(['berkas_id', 'nama_berkas', 'keterangan'])
            ->first(fn (object $berkas) => self::nomorDariNama((string) $berkas->nama_berkas) === $nomor);
    }

    /** PDF nomor ini yang ditolak hanya karena batas hari: disimpan dari arsip ke kunjungan yang sedang dibuka. */
    private function cobaLagiDariArsip(string $nomor, array $kunjungan, string $userName): bool
    {
        $ditolak = $this->ditolakTerakhir($nomor);
        if (! $ditolak || ! str_contains((string) $ditolak->keterangan, self::TIDAK_DITEMUKAN)) {
            return false;
        }
        $berkas = $this->berkasBelumCocok((int) $ditolak->berkas_id);
        try {
            $temuan = $this->entriSah($nomor, (string) $berkas->modalitas, self::HARI_OTOMATIS, $kunjungan);
        } catch (\DomainException $e) {
            // Alasan sebenarnya (mis. beda jenis pemeriksaan) menggantikan alasan batas hari.
            DB::table('rstxn_pacs_berkas')->where('berkas_id', $berkas->berkas_id)->update(['keterangan' => $e->getMessage(), 'updated_at' => now()]);

            return false;
        }
        $this->simpanDariArsip($berkas, $nomor, $temuan, $userName);

        return true;
    }

    private function simpanDariArsip(object $berkas, string $nomor, array $temuan, string $userName): void
    {
        $instanceId = $this->simpanKeOrthanc($temuan, $this->isiArsip($berkas), Carbon::parse($berkas->rekam_date));
        $this->catatCocok($nomor, $instanceId, fn () => DB::table('rstxn_pacs_berkas')->where('berkas_id', $berkas->berkas_id)->update([
            'status' => self::COCOK, 'nomor' => $nomor, 'instance_id' => $instanceId, 'keterangan' => null,
            'user_name' => Str::limit($userName, 100, ''), 'updated_at' => now(),
        ]));
    }

    /**
     * Isi pengambilan; pemanggil sudah memegang kunci pacs-berkas-alat.
     *
     * @param  string|null  $nomor  null = semua PDF; terisi = hanya PDF nomor itu dan PDF tanpa nomor yang jelas
     * @param  array{jalur: string, noKunjungan: string}|null  $kunjungan  pemilik $nomor bila sudah diketahui
     * @return array{cocok: int, belumCocok: int, tertunda: int}
     */
    private function ambil(?string $nomor = null, ?array $kunjungan = null): array
    {
        $hasil = ['cocok' => 0, 'belumCocok' => 0, 'tertunda' => 0];
        $alatList = $this->alatPacs->ftpList();
        if ($alatList->isEmpty()) {
            return $hasil;
        }
        $ftp = $this->ftp();
        $selisihJam = null;
        foreach ($alatList as $alat) {
            try {
                $pathList = $this->pdfList($ftp, (string) $alat->folder_ftp);
                if ($nomor !== null) {
                    $pathList = array_values(array_filter($pathList, fn (string $path) => in_array(self::nomorDariNama(basename($path)), [$nomor, null], true)));
                }
            } catch (Throwable $e) {
                // Satu folder bermasalah tidak menahan alat lain.
                report($e);
                $hasil['tertunda']++;

                continue;
            }
            if ($pathList !== [] && $selisihJam === null) {
                // Orthanc mati = berkas dibiarkan di folder alat, dicoba lagi menit berikutnya.
                $this->orthanc->sistem();
                $selisihJam = $this->selisihJam($ftp);
            }
            foreach ($pathList as $path) {
                try {
                    $status = $this->prosesBerkas($ftp, $alat, $path, $selisihJam, $nomor !== null && self::nomorDariNama(basename($path)) === $nomor ? $kunjungan : null);
                } catch (Throwable $e) {
                    report($e);
                    $status = 'tertunda';
                }
                // Klik petugas hanya melaporkan nomornya sendiri, bukan PDF tanpa nomor yang ikut diproses.
                if ($nomor === null || self::nomorDariNama(basename($path)) === $nomor) {
                    $hasil[$status]++;
                }
            }
        }

        return $hasil;
    }

    /** Nomor A... dari nama berkas; tidak ada atau lebih dari satu nomor berbeda = null. */
    public static function nomorDariNama(string $namaBerkas): ?string
    {
        preg_match_all('/(?<![A-Z0-9])A\d{4,}(?![A-Z0-9])/', strtoupper($namaBerkas), $temuan);
        $nomorList = array_values(array_unique($temuan[0]));

        return count($nomorList) === 1 ? $nomorList[0] : null;
    }

    /** @return Collection berkas yang menunggu nomor dari petugas, terbaru dulu */
    public function belumCocokList(): Collection
    {
        return DB::table('rstxn_pacs_berkas as b')->leftJoin('rsmst_pacs_alats as a', 'b.alat_id', '=', 'a.alat_id')
            ->where('b.status', self::BELUM_COCOK)->orderByDesc('b.berkas_id')->limit(100)
            ->get(['b.berkas_id', 'b.nama_berkas', 'b.rekam_date', 'b.keterangan', 'a.alat_name']);
    }

    /**
     * Pasien pemilik nomor yang diketik petugas, untuk dipastikan sebelum disimpan. Nomor tak sah → DomainException.
     *
     * @return array{nomor: string, regNo: string, regName: string, pemeriksaan: string, jalur: string}
     */
    public function periksaNomor(int $berkasId, string $nomor): array
    {
        $berkas = $this->berkasBelumCocok($berkasId);
        $nomor = strtoupper(trim($nomor));
        $temuan = $this->entriSah($nomor, (string) $berkas->modalitas, self::HARI_MANUAL);

        return [
            'nomor' => $nomor,
            'regNo' => $temuan['regNo'],
            'regName' => (string) DB::table('rsmst_pasiens')->where('reg_no', $temuan['regNo'])->value('reg_name'),
            'pemeriksaan' => (string) ($temuan['entri']['pemeriksaan'] ?? 'Pemeriksaan Alat'),
            'jalur' => PemeriksaanAlat::KUNJUNGAN[$temuan['jalur']]['label'],
        ];
    }

    /** Petugas memastikan nomornya: PDF dari arsip disimpan ke Orthanc. */
    public function cocokkan(int $berkasId, string $nomor, string $userName): void
    {
        Cache::lock('pacs-berkas-alat', 600)->block(10, function () use ($berkasId, $nomor, $userName) {
            $berkas = $this->berkasBelumCocok($berkasId);
            $temuan = $this->entriSah($nomor, (string) $berkas->modalitas, self::HARI_MANUAL);
            $this->simpanDariArsip($berkas, $nomor, $temuan, $userName);
        });
    }

    /** Bukan hasil pasien (mis. rekaman percobaan): keluar dari daftar, PDF tetap di arsip. */
    public function abaikan(int $berkasId, string $userName): void
    {
        DB::table('rstxn_pacs_berkas')->where('berkas_id', $berkasId)->where('status', self::BELUM_COCOK)
            ->update(['status' => self::DIABAIKAN, 'user_name' => Str::limit($userName, 100, ''), 'updated_at' => now()]);
    }

    public function isiPdf(int $berkasId): string
    {
        return $this->isiArsip($this->berkasBelumCocok($berkasId));
    }

    /** Nama alat FTP yang mengirim PDF nomor ini; null = gambarnya bukan dari PDF alat (dipakai menahan pengiriman ke SATUSEHAT). */
    public static function alatRekam(string $nomor): ?string
    {
        if (! self::siap()) {
            return null;
        }
        $berkas = DB::table('rstxn_pacs_berkas as b')->leftJoin('rsmst_pacs_alats as a', 'b.alat_id', '=', 'a.alat_id')
            ->where('b.nomor', $nomor)->where('b.status', self::COCOK)->orderByDesc('b.berkas_id')->first(['b.berkas_id', 'a.alat_name']);

        return $berkas ? (string) $berkas->alat_name : null;
    }

    /**
     * Entri Pemeriksaan Alat pemilik nomor. Oracle 10g tak bisa membaca JSON: kunjungan disaring tanggal, CLOB ditandai
     * per potongan (OracleLob::penandaMany), baru yang memuat nomor itu dibaca.
     *
     * @return array{jalur: string, regNo: string, entri: array}|null
     */
    protected function cariEntri(string $nomor, int $hariMundur): ?array
    {
        $awal = today()->subDays($hariMundur);
        foreach (PemeriksaanAlat::KUNJUNGAN as $jalur => $kunjungan) {
            $query = DB::table($kunjungan['tabel']);
            $jalur === 'RI'
                ? $query->where(fn ($query) => $query->where('ri_status', 'I')->orWhere('exit_date', '>=', $awal))
                : $query->where($kunjungan['tanggal'], '>=', $awal)->whereRaw("COALESCE(rj_status, '-') <> 'F'");
            $regNoList = $query->pluck('reg_no', $kunjungan['kunci'])->all();
            if ($regNoList === []) {
                continue;
            }
            $noKunjunganList = array_map('strval', array_keys($regNoList));
            // $nomor sudah lolos PemeriksaanAlat::nomorAlat (huruf A + angka), aman ditulis di SQL.
            $penanda = OracleLob::penandaMany($kunjungan['tabel'], $kunjungan['kunci'], $noKunjunganList,
                ['ada_nomor' => "CASE WHEN DBMS_LOB.INSTR({$kunjungan['json']}, '\"{$nomor}\"') > 0 THEN 1 ELSE 0 END"]);
            $calonList = array_map('strval', array_keys(array_filter($penanda, fn (array $nilai) => (int) $nilai['ada_nomor'] === 1)));
            if ($calonList === []) {
                continue;
            }
            foreach (OracleLob::readMany($kunjungan['tabel'], $kunjungan['kunci'], $calonList, $kunjungan['json']) as $noKunjungan => $json) {
                $data = json_decode((string) $json, true) ?: [];
                foreach ((array) ($data['pemeriksaanAlat'] ?? []) as $entri) {
                    if (trim((string) ($entri['nomor'] ?? '')) === $nomor) {
                        return ['jalur' => $jalur, 'regNo' => trim((string) $regNoList[$noKunjungan]), 'entri' => $entri];
                    }
                }
            }
        }

        return null;
    }

    /** @return array{jalur: string, regNo: string, entri: array}|null entri bernomor ini di satu kunjungan, tanpa batas hari */
    protected function entriDiKunjungan(string $nomor, string $jalur, string $noKunjungan): ?array
    {
        $kunjungan = PemeriksaanAlat::KUNJUNGAN[$jalur];
        $regNo = DB::table($kunjungan['tabel'])->where($kunjungan['kunci'], $noKunjungan)->value('reg_no');
        if (blank($regNo)) {
            return null;
        }
        $json = OracleLob::readMany($kunjungan['tabel'], $kunjungan['kunci'], [$noKunjungan], $kunjungan['json'])[$noKunjungan] ?? null;
        $entri = collect((array) ((json_decode((string) $json, true) ?: [])['pemeriksaanAlat'] ?? []))
            ->first(fn ($entri) => trim((string) ($entri['nomor'] ?? '')) === $nomor);

        return $entri ? ['jalur' => $jalur, 'regNo' => trim((string) $regNo), 'entri' => $entri] : null;
    }

    /** @return array{jalur: string, regNo: string, entri: array} entri yang boleh menerima PDF alat ini */
    private function entriSah(string $nomor, string $modalitas, int $hariMundur, ?array $kunjungan = null): array
    {
        if (! PemeriksaanAlat::nomorAlat($nomor)) {
            throw new \DomainException('Nomor harus diawali huruf A, contoh A1001.');
        }
        $temuan = $kunjungan
            ? $this->entriDiKunjungan($nomor, $kunjungan['jalur'], $kunjungan['noKunjungan']) ?? throw new \DomainException("Nomor {$nomor} ".self::TIDAK_DITEMUKAN.' ini.')
            : $this->cariEntri($nomor, $hariMundur) ?? throw new \DomainException("Nomor {$nomor} ".self::TIDAK_DITEMUKAN." {$hariMundur} hari terakhir.");
        $entri = $temuan['entri'];
        $modalitasEntri = PemeriksaanAlat::modalitas($entri);

        throw_if($modalitasEntri === null, \DomainException::class, "Pemeriksaan nomor {$nomor} tidak dikenal.");
        throw_if(! empty($entri['batal']), \DomainException::class, "Nomor {$nomor} sudah dibatalkan.");
        throw_if(! empty($entri['bacaan']['ttd']), \DomainException::class, "Bacaan {$nomor} sudah TTD-E dan terkunci.");
        throw_if(AlatPacs::kelompok((string) $modalitasEntri) !== AlatPacs::kelompok($modalitas), \DomainException::class,
            "Nomor {$nomor} untuk ".($entri['pemeriksaan'] ?? 'pemeriksaan lain').', bukan pemeriksaan alat ini.');

        return $temuan;
    }

    /** @return 'cocok'|'belumCocok'|'tertunda' */
    private function prosesBerkas(Filesystem $ftp, object $alat, string $path, int $selisihJam, ?array $kunjungan = null): string
    {
        $ukuran = $ftp->size($path);
        $waktuRekam = Carbon::createFromTimestamp($ftp->lastModified($path) - $selisihJam, config('app.timezone'));
        $terlaluBesar = $ukuran > self::UKURAN_MAKSIMAL;
        $isiPdf = $terlaluBesar ? '' : (string) $ftp->get($path);
        $utuh = str_starts_with($isiPdf, '%PDF') && str_contains(substr($isiPdf, -2048), '%%EOF');
        if (! $terlaluBesar && ! $utuh && $waktuRekam->gt(now()->subMinutes(self::MENIT_TUNGGU_UTUH))) {
            return 'tertunda';
        }

        $namaBerkas = basename($path);
        $sidik = $terlaluBesar ? sha1("{$path}|{$ukuran}|{$waktuRekam->timestamp}") : sha1($isiPdf);
        $pathArsip = self::FOLDER_ARSIP."/{$alat->folder_ftp}/{$waktuRekam->format('Ymd')}/".substr($sidik, 0, 12)."-{$namaBerkas}";
        // Sudah tercatat tetapi dulu gagal dipindah: cukup dipindah, jangan disimpan dua kali ke Orthanc.
        $tercatat = DB::table('rstxn_pacs_berkas')->where('alat_id', $alat->alat_id)->where('sidik', $sidik)
            ->where('arsip_path', $pathArsip)->value('status');
        if ($tercatat !== null) {
            $this->arsipkan($ftp, $path, $pathArsip);

            return $tercatat === self::BELUM_COCOK ? 'belumCocok' : 'cocok';
        }

        $nomor = self::nomorDariNama($namaBerkas);
        $keterangan = $instanceId = null;
        try {
            throw_if($terlaluBesar, \DomainException::class, 'Ukuran berkas lebih dari 20 MB.');
            throw_if(! $utuh, \DomainException::class, 'Berkas bukan PDF yang utuh. Kirim ulang dari alat.');
            throw_if($nomor === null, \DomainException::class, 'Tidak ada satu nomor A... yang jelas di nama berkas.');
            $instanceId = $this->simpanKeOrthanc($this->entriSah($nomor, (string) $alat->modalitas, self::HARI_OTOMATIS, $kunjungan), $isiPdf, $waktuRekam);
        } catch (\DomainException $e) {
            $keterangan = $e->getMessage();
        } catch (RequestException $e) {
            // Galat server & login = coba lagi nanti; selain itu PDF-nya yang ditolak.
            if ($e->response->status() !== 400) {
                throw $e;
            }
            $keterangan = 'PDF ditolak Orthanc.';
        }

        $catat = fn () => DB::table('rstxn_pacs_berkas')->insert([
            'berkas_id' => (int) DB::table('rstxn_pacs_berkas')->max('berkas_id') + 1,
            'alat_id' => $alat->alat_id,
            'nama_berkas' => mb_substr(Str::ascii($namaBerkas), 0, 255),
            'arsip_path' => $pathArsip,
            'sidik' => $sidik,
            'rekam_date' => $waktuRekam,
            'nomor' => $instanceId ? $nomor : null,
            'status' => $instanceId ? self::COCOK : self::BELUM_COCOK,
            'instance_id' => $instanceId,
            'keterangan' => $keterangan,
            'created_at' => now(),
        ]);
        $instanceId ? $this->catatCocok($nomor, $instanceId, $catat) : $catat();
        $this->arsipkan($ftp, $path, $pathArsip);

        return $instanceId ? 'cocok' : 'belumCocok';
    }

    private function simpanKeOrthanc(array $temuan, string $isiPdf, Carbon $waktuRekam): string
    {
        return PemeriksaanAlat::simpanPdf($temuan['entri'], $temuan['regNo'], $isiPdf, $waktuRekam);
    }

    /**
     * Catat berkas yang sudah di Orthanc, lalu buang PDF lama bernomor sama (rekam ulang). Studinya tetap (UID diturunkan
     * dari nomor), jadi tautan gambar di EMR tidak putus. Gagal mencatat = PDF baru ditarik lagi dari Orthanc.
     */
    private function catatCocok(string $nomor, string $instanceId, \Closure $catat): void
    {
        $lamaList = DB::table('rstxn_pacs_berkas')->where('nomor', $nomor)->where('status', self::COCOK)->pluck('instance_id', 'berkas_id');
        try {
            DB::transaction(function () use ($catat, $lamaList) {
                DB::table('rstxn_pacs_berkas')->whereIn('berkas_id', $lamaList->keys()->all())->update(['status' => self::DIGANTI, 'updated_at' => now()]);
                $catat();
            });
        } catch (Throwable $e) {
            $this->orthanc->hapusInstance($instanceId);
            throw $e;
        }
        // Sudah tercatat: galat di bawah tidak boleh membuat PDF yang sama disimpan lagi. Indeks disusul pacs:sinkron.
        try {
            $lamaList->each(fn (string $instanceIdLama) => $this->orthanc->hapusInstance($instanceIdLama));
            if ($lamaList->isNotEmpty()) {
                $this->orthanc->susunUlangStudi($instanceId);
            }
            $this->studi->sinkronNomor($nomor);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function arsipkan(Filesystem $ftp, string $path, string $pathArsip): void
    {
        $ftp->exists($pathArsip) ? $ftp->delete($path) : $ftp->move($path, $pathArsip);
    }

    private function isiArsip(object $berkas): string
    {
        return (string) $this->ftp()->get($berkas->arsip_path);
    }

    private function berkasBelumCocok(int $berkasId): object
    {
        return DB::table('rstxn_pacs_berkas as b')->join('rsmst_pacs_alats as a', 'b.alat_id', '=', 'a.alat_id')
            ->where('b.berkas_id', $berkasId)->where('b.status', self::BELUM_COCOK)
            ->first(['b.berkas_id', 'b.nama_berkas', 'b.arsip_path', 'b.rekam_date', 'a.modalitas'])
            ?? throw new \DomainException('Berkas tidak ada lagi di daftar, muat ulang.');
    }

    /** @return list<string> */
    private function pdfList(Filesystem $ftp, string $folder): array
    {
        return array_values(array_filter($ftp->files($folder), fn (string $path) => strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'pdf'));
    }

    /**
     * Selisih jam server FTP dengan SIRUS (detik, dibulatkan 15 menit): vsftpd use_localtime=YES melaporkan jam lokal
     * seolah-olah UTC. Diukur dengan berkas kecil di _arsip, sekaligus memastikan akun SIRUS boleh menulis & menghapus.
     */
    private function selisihJam(Filesystem $ftp): int
    {
        $path = self::FOLDER_ARSIP.'/tes-sirus-'.Str::lower(Str::random(8)).'.txt';
        $ftp->put($path, 'tes');
        try {
            return (int) round(($ftp->lastModified($path) - now()->timestamp) / 900) * 900;
        } finally {
            $ftp->delete($path);
        }
    }
}
