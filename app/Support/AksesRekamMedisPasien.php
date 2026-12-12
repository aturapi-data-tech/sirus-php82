<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Akses rekam medis oleh pasien tanpa login (tabel RSTXN_AKSES_RM_PASIENS, DDL
 * docs/ddl-akses-rekam-medis-pasien.sql).
 *
 * Alur: permintaan publik (NIK + tgl lahir + nomor WA) → Manager Medis menyetujui → link
 * disalin petugas ke WA pasien → pasien mengetik ulang tgl lahir dan menekan "Lihat" → aktif
 * MENIT_AKTIF menit, terikat ke browser itu → kedaluwarsa permanen.
 *
 * Pengaman yang SENGAJA ada (jangan dilonggarkan tanpa keputusan user):
 *  - Link dikirim ke nomor di RSMST_PASIENS, bukan nomor yang diketik peminta.
 *  - Jawaban halaman permintaan selalu sama, cocok atau tidak (tidak membocorkan siapa pasien RS).
 *  - Token hanya disimpan sebagai hash; link tidak bisa ditampilkan ulang, hanya dibuat ulang.
 *  - Timer 10 menit mulai saat tombol ditekan (POST), bukan saat URL dibuka: pratinjau link
 *    WhatsApp hanya melakukan GET dan tidak menghabiskan link.
 *  - No RM selalu dibaca ulang dari baris akses di server, tidak pernah dari klien.
 */
class AksesRekamMedisPasien
{
    public const TABEL = 'rstxn_akses_rm_pasiens';

    public const MENIT_AKTIF = 10;

    public const JAM_BATAS_LINK = 24;

    public const STATUS_TIDAK_COCOK = 'TIDAK_COCOK';
    public const STATUS_MENUNGGU = 'MENUNGGU';
    public const STATUS_DISETUJUI = 'DISETUJUI';
    public const STATUS_DITOLAK = 'DITOLAK';
    public const STATUS_DIBUKA = 'DIBUKA';
    public const STATUS_DICABUT = 'DICABUT';

    public const TABEL_LOG = 'rstxn_log_akses_rms';

    /* Kejadian log (kolom KEJADIAN, maks 30 karakter). */
    public const LOG_PERMINTAAN_COCOK = 'PERMINTAAN_COCOK';
    public const LOG_PERMINTAAN_TIDAK_COCOK = 'PERMINTAAN_TIDAK_COCOK';
    public const LOG_PERMINTAAN_DIBATASI = 'PERMINTAAN_DIBATASI';
    public const LOG_DISETUJUI = 'DISETUJUI';
    public const LOG_DITOLAK = 'DITOLAK';
    public const LOG_LINK_DIBUAT_ULANG = 'LINK_DIBUAT_ULANG';
    public const LOG_DICABUT = 'DICABUT';
    public const LOG_SALAH_TGL_LAHIR = 'SALAH_TGL_LAHIR';
    public const LOG_BUKA_DIBATASI = 'BUKA_DIBATASI';
    public const LOG_DIBUKA = 'DIBUKA';
    public const LOG_LINK_KEDALUWARSA = 'LINK_KEDALUWARSA';
    public const LOG_LINK_PERANGKAT_LAIN = 'LINK_PERANGKAT_LAIN';
    public const LOG_LINK_TIDAK_DIKENAL = 'LINK_TIDAK_DIKENAL';
    public const LOG_BERKAS_DIBUKA = 'BERKAS_DIBUKA';

    /** Label tampil kejadian log (urutan = urutan pilihan filter). */
    public const LABEL_LOG = [
        self::LOG_PERMINTAAN_COCOK => 'Permintaan cocok',
        self::LOG_PERMINTAAN_TIDAK_COCOK => 'Permintaan tidak cocok',
        self::LOG_PERMINTAAN_DIBATASI => 'Permintaan kena batas percobaan',
        self::LOG_DISETUJUI => 'Disetujui',
        self::LOG_DITOLAK => 'Ditolak',
        self::LOG_LINK_DIBUAT_ULANG => 'Link dibuat ulang',
        self::LOG_DICABUT => 'Akses dicabut',
        self::LOG_SALAH_TGL_LAHIR => 'Salah tgl lahir di link',
        self::LOG_BUKA_DIBATASI => 'Link dicabut otomatis (salah tgl lahir)',
        self::LOG_DIBUKA => 'Link dibuka',
        self::LOG_LINK_KEDALUWARSA => 'Link kedaluwarsa dicoba',
        self::LOG_LINK_PERANGKAT_LAIN => 'Link dicoba di perangkat lain',
        self::LOG_LINK_TIDAK_DIKENAL => 'Link tidak dikenal / dicabut',
        self::LOG_BERKAS_DIBUKA => 'Berkas radiologi dibuka',
    ];

    /** Kejadian yang patut dicurigai (ditandai merah di halaman log). */
    public const LOG_MENCURIGAKAN = [
        self::LOG_PERMINTAAN_DIBATASI,
        self::LOG_SALAH_TGL_LAHIR,
        self::LOG_BUKA_DIBATASI,
        self::LOG_LINK_PERANGKAT_LAIN,
        self::LOG_LINK_TIDAK_DIKENAL,
    ];

    private static ?bool $logTerpasang = null;

    /** Kunci session browser pembuka; nilainya kunci acak yang hash-nya ada di BUKA_SESI_HASH. */
    public const KUNCI_SESI = 'akses_rekam_medis_pasien';

    public static function tabelTerpasang(): bool
    {
        try {
            return (int) DB::selectOne("SELECT COUNT(*) AS jumlah FROM user_tables WHERE table_name = 'RSTXN_AKSES_RM_PASIENS'")->jumlah > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Nomor HP → bentuk baku "08…" hanya angka. "+62 812-3456-789", "62812…", "812…" → "0812…".
     * Hasil kosong bila tidak tampak seperti nomor HP Indonesia.
     */
    public static function seragamkanNomorWa(?string $nomor): string
    {
        $angka = preg_replace('/\D+/', '', (string) $nomor);

        if (str_starts_with($angka, '62')) {
            $angka = '0' . substr($angka, 2);
        } elseif (str_starts_with($angka, '8')) {
            $angka = '0' . $angka;
        }

        return preg_match('/^08\d{7,12}$/', $angka) ? $angka : '';
    }

    /**
     * Kolom phone master bisa berisi lebih dari satu nomor ("0812… / 0857…"): cocok bila
     * salah satunya sama dengan nomor yang diketik.
     */
    public static function nomorWaCocok(string $nomorIsianSeragam, ?string $phoneMaster): bool
    {
        if ($nomorIsianSeragam === '') {
            return false;
        }

        foreach (preg_split('#[/,;|]+#', (string) $phoneMaster) as $potongan) {
            if (self::seragamkanNomorWa($potongan) === $nomorIsianSeragam) {
                return true;
            }
        }

        return false;
    }

    /** Kolom phone master berisi setidaknya satu nomor HP yang sah (bukan kosong / "-" / sampah). */
    public static function punyaNomorHp(?string $phoneMaster): bool
    {
        foreach (preg_split('#[/,;|]+#', (string) $phoneMaster) as $potongan) {
            if (self::seragamkanNomorWa($potongan) !== '') {
                return true;
            }
        }

        return false;
    }

    /** Pasien dengan NIK + tgl lahir (dd/mm/yyyy) tersebut: kolom reg_no, reg_name, phone. */
    public static function cariPasien(string $nik, string $tglLahir): Collection
    {
        return DB::table('rsmst_pasiens')
            ->select('reg_no', 'reg_name', 'phone')
            ->where('nik_bpjs', $nik)
            ->whereRaw("trunc(birth_date) = to_date(?, 'dd/mm/yyyy')", [$tglLahir])
            ->get();
    }

    /** dd/mm/yyyy dan tanggalnya ada di kalender. */
    /**
     * Pasien mengetik tgl lahir 8 angka tanpa garis miring (ddmmyyyy, keputusan user 12/12/2026) di halaman
     * publik (Rekam Medis Saya & Pendaftaran Mandiri); diubah ke dd/mm/yyyy untuk validasi, query & simpan.
     * Isian bergaris (tempelan) tetap terbaca; selain 8 angka dikembalikan apa adanya (gagal di tanggalValid).
     */
    public static function tanggalBergaris(string $tanggal): string
    {
        $angka = preg_replace('/\D+/', '', $tanggal);

        return strlen($angka) === 8 ? substr($angka, 0, 2) . '/' . substr($angka, 2, 2) . '/' . substr($angka, 4) : trim($tanggal);
    }

    public static function tanggalValid(string $tanggal): bool
    {
        return (bool) preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $tanggal, $bagian)
            && checkdate((int) $bagian[2], (int) $bagian[1], (int) $bagian[3]);
    }

    public static function buatToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function hash(string $nilai): string
    {
        return hash('sha256', $nilai);
    }

    public static function sekarang(): Carbon
    {
        return Carbon::now(config('app.timezone'));
    }

    /**
     * Status tampil, termasuk KEDALUWARSA yang tidak disimpan di tabel.
     * $row butuh: status, token_batas_date, buka_batas_date (format Y-m-d H:i:s).
     */
    public static function statusTampil(object $row): string
    {
        $sekarang = self::sekarang();

        if ($row->status === self::STATUS_DISETUJUI && filled($row->token_batas_date) && Carbon::parse($row->token_batas_date)->lte($sekarang)) {
            return 'KEDALUWARSA';
        }

        if ($row->status === self::STATUS_DIBUKA && filled($row->buka_batas_date) && Carbon::parse($row->buka_batas_date)->lte($sekarang)) {
            return 'KEDALUWARSA';
        }

        return $row->status;
    }

    public static function logTerpasang(): bool
    {
        if (self::$logTerpasang === null) {
            try {
                self::$logTerpasang = (int) DB::selectOne("SELECT COUNT(*) AS jumlah FROM user_tables WHERE table_name = 'RSTXN_LOG_AKSES_RMS'")->jumlah > 0;
            } catch (\Throwable) {
                self::$logTerpasang = false;
            }
        }

        return self::$logTerpasang;
    }

    /**
     * Catat satu kejadian ke RSTXN_LOG_AKSES_RMS. TIDAK PERNAH melempar galat: log gagal /
     * tabel belum ada tidak boleh menggagalkan alur pasien maupun petugas.
     *
     * @param  array{akses_no?: int|null, reg_no?: string|null, nik?: string|null, keterangan?: string|null}  $data
     */
    public static function catatLog(string $kejadian, array $data = []): void
    {
        if (!self::logTerpasang()) {
            return;
        }

        try {
            $pengguna = auth()->user();
            $nomorLog = (int) DB::selectOne('SELECT SEQ_LOG_AKSES_RMS.NEXTVAL AS nomor FROM DUAL')->nomor;

            DB::table(self::TABEL_LOG)->insert([
                'log_no' => $nomorLog,
                'log_date' => self::sekarang(),
                'kejadian' => self::potong($kejadian, 30),
                'akses_no' => $data['akses_no'] ?? null,
                'reg_no' => self::potong($data['reg_no'] ?? null, 20),
                'nik' => self::potong($data['nik'] ?? null, 20),
                'keterangan' => self::potong($data['keterangan'] ?? null, 300),
                'user_name' => self::potong($pengguna ? ($pengguna->myuser_name ?: $pengguna->name) : null, 100),
                'ip_address' => self::potong(request()->ip(), 45),
                'user_agent' => self::potong(request()->userAgent(), 300),
            ]);
        } catch (\Throwable $galat) {
            Log::warning('Akses rekam medis pasien: gagal mencatat log ' . $kejadian . ' — ' . $galat->getMessage());
        }
    }

    /**
     * Nama tersamar untuk tampilan pasien (pola SSRME): tiap kata tampil 2 huruf pertama, sisanya '*'.
     * "DR YUNIAR HISA" → "DR YU**** HI**". Kata ≤ 2 huruf tetap utuh.
     */
    public static function samarkanNama(?string $nama): string
    {
        return collect(preg_split('/\s+/', trim((string) $nama)) ?: [])
            ->filter(fn($kata) => $kata !== '')
            ->map(fn($kata) => mb_strlen($kata) <= 2 ? $kata : mb_substr($kata, 0, 2) . str_repeat('*', mb_strlen($kata) - 2))
            ->implode(' ');
    }

    /** Kejadian log yang boleh dilihat pasien di "Riwayat Akses" → label untuk pasien. */
    public const LOG_UNTUK_PASIEN = [
        self::LOG_PERMINTAAN_COCOK => 'Permintaan akses diterima',
        self::LOG_DISETUJUI => 'Disetujui rumah sakit',
        self::LOG_LINK_DIBUAT_ULANG => 'Link dibuat ulang oleh rumah sakit',
        self::LOG_DITOLAK => 'Permintaan ditolak',
        self::LOG_DICABUT => 'Akses dicabut rumah sakit',
        self::LOG_SALAH_TGL_LAHIR => 'Percobaan buka dengan tanggal lahir salah',
        self::LOG_BUKA_DIBATASI => 'Link dicabut otomatis (tanggal lahir salah 3×)',
        self::LOG_DIBUKA => 'Rekam medis dibuka',
        self::LOG_LINK_PERANGKAT_LAIN => 'Percobaan buka dari perangkat lain',
        self::LOG_BERKAS_DIBUKA => 'Berkas radiologi dibuka',
    ];

    /** Baris akses milik token (format 64 heksa), null bila tidak ada / tabel belum terpasang. */
    public static function rowAksesDariToken(string $token): ?object
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $token) || !self::tabelTerpasang()) {
            return null;
        }

        return DB::table(self::TABEL)
            ->select(
                'akses_no', 'reg_no', 'status', 'buka_sesi_hash',
                DB::raw("to_char(token_batas_date, 'yyyy-mm-dd hh24:mi:ss') as token_batas_date"),
                DB::raw("to_char(buka_batas_date, 'yyyy-mm-dd hh24:mi:ss') as buka_batas_date"),
            )
            ->where('token_hash', self::hash($token))
            ->first();
    }

    /**
     * Keadaan link untuk browser yang sedang meminta:
     * TIDAK_VALID / SIAP_DIBUKA / AKTIF / PERANGKAT_LAIN / KEDALUWARSA.
     * AKTIF hanya bila kunci sesi browser ini cocok dengan BUKA_SESI_HASH.
     */
    public static function keadaanAkses(?object $rowAkses): string
    {
        if (!$rowAkses || blank($rowAkses->reg_no)) {
            return 'TIDAK_VALID';
        }

        $statusTampil = self::statusTampil($rowAkses);

        if ($statusTampil === 'KEDALUWARSA') {
            return 'KEDALUWARSA';
        }

        if ($statusTampil === self::STATUS_DISETUJUI) {
            return 'SIAP_DIBUKA';
        }

        if ($statusTampil === self::STATUS_DIBUKA) {
            $kunciSesi = (string) session(self::KUNCI_SESI . '.' . $rowAkses->akses_no, '');

            return $kunciSesi !== '' && hash_equals((string) $rowAkses->buka_sesi_hash, self::hash($kunciSesi))
                ? 'AKTIF'
                : 'PERANGKAT_LAIN';
        }

        return 'TIDAK_VALID';
    }

    /**
     * Berkas radiologi (bacaan / foto) milik pasien $regNo — null bila pemeriksaan bukan miliknya,
     * kolom berkasnya kosong, nama tidak aman, atau berkas tidak ada di disk.
     * Lokasi mengikuti display RM internal: nama ber-"/" → disk public; nama polos →
     * disk local mount/penunjang/radiologi (cadangan upload/penunjang/radiologi), sama dgn files.show.
     *
     * @return array{disk: string, path: string, namaFile: string, gambar: bool, pemeriksaan: string}|null
     */
    public static function berkasRadiologi(string $regNo, string $layanan, string $txnNoDtl, string $jenis): ?array
    {
        $kolomBerkas = ['bacaan' => 'rad_upload_pdf', 'foto' => 'rad_upload_pdf_foto'][$jenis] ?? null;
        if ($kolomBerkas === null || !in_array($layanan, ['RJ', 'UGD', 'RI'], true) || !ctype_digit($txnNoDtl)) {
            return null;
        }

        $rowRadiologi = DB::table('rsview_rads')
            ->select('rad_desc', DB::raw($kolomBerkas . ' as nama_berkas'))
            ->where('reg_no', $regNo)
            ->where('rad_rjri', $layanan)
            ->where('txn_no_dtl', $txnNoDtl)
            ->first();

        $namaBerkas = trim((string) ($rowRadiologi->nama_berkas ?? ''));
        if ($namaBerkas === '' || str_contains($namaBerkas, '..') || !preg_match('/^[A-Za-z0-9._\-\/]+$/', $namaBerkas)) {
            return null;
        }

        $kandidat = str_contains($namaBerkas, '/')
            ? [['public', ltrim($namaBerkas, '/')]]
            : [['local', 'mount/penunjang/radiologi/' . $namaBerkas], ['local', 'upload/penunjang/radiologi/' . $namaBerkas]];

        foreach ($kandidat as [$disk, $path]) {
            if (Storage::disk($disk)->exists($path)) {
                return [
                    'disk' => $disk,
                    'path' => $path,
                    'namaFile' => basename($path),
                    'gambar' => (bool) preg_match('/\.(jpe?g|png)$/i', $path),
                    'pemeriksaan' => trim((string) $rowRadiologi->rad_desc),
                ];
            }
        }

        return null;
    }

    public static function potong(?string $teks, int $panjang): ?string
    {
        return $teks === null ? null : mb_substr($teks, 0, $panjang);
    }
}
