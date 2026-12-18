<?php

namespace App\Support\Tutorial;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * TUTORIAL PENGGUNA — dibaca langsung dari docs/tutorial/NN-*.md (satu sumber: file di repo, bukan DB).
 *
 * Menambah bagian = menambah berkas `docs/tutorial/04-judul.md` (+ gambar di docs/tutorial/img/);
 * otomatis muncul di menu Bantuan → Tutorial, urut nomor depan. Judul = baris `# ` pertama
 * (awalan "Tutorial SIRUS — " dibuang). Tautan antar-bagian (`02-x.md`) & gambar (`img/x.jpg`)
 * ditulis relatif seperti biasa di markdown dan diubah ke URL aplikasi saat dirender.
 */
final class Tutorial
{
    public const FOLDER = 'docs/tutorial';

    /** Nama berkas bagian: dua angka + slug. Juga pagar terhadap path traversal. */
    private const POLA_BAGIAN = '/^\d{2}-[a-z0-9-]+$/';

    /** Gambar yang boleh dilayani dari docs/tutorial/img. */
    public const POLA_GAMBAR = '/^[A-Za-z0-9._-]+\.(jpe?g|png|gif|webp)$/';

    /** @return array<string, string> slug => judul, urut nomor */
    public static function daftar(): array
    {
        $hasil = [];
        foreach (File::glob(base_path(self::FOLDER . '/[0-9][0-9]-*.md')) ?: [] as $berkas) {
            $slug = pathinfo($berkas, PATHINFO_FILENAME);
            if (preg_match(self::POLA_BAGIAN, $slug)) {
                $hasil[$slug] = self::judul((string) File::get($berkas), $slug);
            }
        }
        ksort($hasil, SORT_STRING);

        return $hasil;
    }

    /**
     * SESI BELAJAR — bagian dikelompokkan per peserta/topik supaya mudah dipelajari bertahap (pola siklik-php82).
     * Kunci = nomor depan berkas; urutan di dalam sesi = urutan belajar (boleh beda dari nomor).
     * Nama berkas TIDAK diubah (tautan & gambar tetap). Bagian baru yang belum dipetakan masuk sesi "Lainnya".
     * Tahap 1 (Des 2026): pelayanan & EMR + persiapan master. Tahap 2: apotek, kasir, gudang, keuangan, casemix.
     */
    public const SESI = [
        ['judul' => 'Mulai di Sini', 'untuk' => 'Semua petugas', 'bagian' => ['00']],
        ['judul' => 'Sesi 0 · Persiapan Data (Master)', 'untuk' => 'Admin, IT, kepala unit (sekali di awal) · Down Time: semua unit · Bagian 35: Admin/IT', 'bagian' => ['13', '14', '15', '16', '17', '18', '19', '33', '35']],
        ['judul' => 'Sesi 1 · Rawat Jalan', 'untuk' => 'Pendaftaran, perawat & dokter poli', 'bagian' => ['01', '39', '02', '03']],
        ['judul' => 'Sesi 2 · Penunjang', 'untuk' => 'Laboratorium, radiologi, dokter', 'bagian' => ['04', '05']],
        ['judul' => 'Sesi 3 · UGD', 'untuk' => 'Pendaftaran, perawat & dokter UGD', 'bagian' => ['06', '07']],
        ['judul' => 'Sesi 4 · Rawat Inap', 'untuk' => 'Admisi, perawat ruangan, DPJP, gizi', 'bagian' => ['08', '09', '40', '10', '30']],
        ['judul' => 'Sesi 5 · Kamar Operasi & Transfer', 'untuk' => 'Tim OK, petugas RJ/UGD/RI', 'bagian' => ['11', '12']],
        ['judul' => 'Dokumen & Arsip Rekam Medis', 'untuk' => 'Dokter, perawat/bidan RJ/UGD/RI, MR · Bagian 38: Manager Medis & MR', 'bagian' => ['37', '38']],
        ['judul' => 'Sesi 6 · Apotek', 'untuk' => 'Apoteker & asisten apoteker', 'bagian' => ['20', '21', '31']],
        ['judul' => 'Sesi 7 · Kasir', 'untuk' => 'Kasir RJ, UGD & rawat inap', 'bagian' => ['22', '23']],
        ['judul' => 'Sesi 8 · Gudang & Hutang Supplier', 'untuk' => 'Gudang farmasi/umum, keuangan', 'bagian' => ['24', '25']],
        ['judul' => 'Sesi 9 · Keuangan', 'untuk' => 'Tata usaha & akuntansi', 'bagian' => ['26', '27']],
        ['judul' => 'Sesi 10 · Casemix & Pelaporan', 'untuk' => 'Petugas casemix / klaim, MR (SATUSEHAT), TU, manajemen', 'bagian' => ['28', '32', '34', '36']],
        ['judul' => 'Sesi 11 · Rujukan Antar RS', 'untuk' => 'Dokter & perawat RJ/UGD/RI, admisi IGD & ranap', 'bagian' => ['29']],
    ];

    /** Role yang melihat SEMUA bagian (pengawas lintas unit). Huruf kecil, dibandingkan setelah trim. */
    public const ROLE_SEMUA_BAGIAN = ['admin', 'manager medis', 'manager umum'];

    /**
     * PERAN PEMBACA per bagian — daftar isi & tombol sebelum/berikutnya hanya memuat bagian untuk role user
     * (permintaan user Des 2026: "biar nggak semua role keluar"). Kunci = nomor depan berkas; nilai = role
     * (huruf kecil) SELAIN ROLE_SEMUA_BAGIAN. '*' = semua petugas. Bagian yang belum dipetakan = semua petugas,
     * supaya bagian baru tidak hilang diam-diam. Ini penyaring tampilan, BUKAN hak akses: tautan langsung antar
     * bagian tetap terbuka (lihat halaman tutorial).
     */
    public const PERAN = [
        '00' => ['*'],
        '01' => ['mr', 'tu', 'supervisor tu'],
        '02' => ['perawat'],
        '03' => ['dokter'],
        '04' => ['dokter', 'perawat', 'laboratorium', 'supervisor penunjang'],
        '05' => ['dokter', 'perawat', 'radiologi', 'supervisor penunjang'],
        '06' => ['mr', 'tu', 'supervisor tu', 'perawat'],
        '07' => ['perawat', 'dokter'],
        '08' => ['mr', 'tu', 'supervisor tu', 'perawat'],
        '09' => ['perawat', 'dokter', 'apoteker', 'gizi', 'laboratorium', 'radiologi'],
        '10' => ['dokter', 'perawat', 'mr', 'tu', 'supervisor tu'],
        '11' => ['dokter', 'perawat'],
        '12' => ['perawat', 'mr', 'tu', 'supervisor tu'],
        '13' => ['supervisor tu', 'supervisor penunjang'],
        '14' => [],
        '15' => [],
        '16' => ['laboratorium', 'supervisor penunjang'],
        '17' => ['apoteker', 'gudang obat'],
        '18' => [],
        '19' => ['supervisor tu', 'supervisor penunjang'],
        '20' => ['apoteker'],
        '21' => ['apoteker', 'tu', 'supervisor tu'],
        '22' => ['tu', 'supervisor tu'],
        '23' => ['tu', 'supervisor tu'],
        '24' => ['gudang obat', 'gudang non medis', 'apoteker', 'tu', 'supervisor tu'],
        '25' => ['tu', 'supervisor tu'],
        '26' => ['tu', 'supervisor tu'],
        '27' => ['tu', 'supervisor tu'],
        '28' => ['casemix', 'tu', 'supervisor tu', 'apoteker'],
        '29' => ['mr', 'dokter', 'perawat'],
        '30' => ['gizi'],
        '31' => ['apoteker'],
        '32' => ['casemix', 'tu', 'supervisor tu'],
        '33' => ['*'],
        '34' => ['supervisor penunjang', 'tu', 'supervisor tu'],
        '35' => [],
        '36' => ['mr', 'dokter', 'perawat'],
        '37' => ['dokter', 'perawat', 'mr'],
        '38' => ['mr'],
        '39' => ['mr', 'tu', 'supervisor tu'],
        '40' => ['perawat', 'dokter', 'casemix'],
    ];

    /** @return list<string> role user yang login (huruf kecil, trim — ada nama role bertrailing spasi) */
    public static function peranUser(): array
    {
        $user = auth()->user();

        return $user ? $user->getRoleNames()->map(fn ($r) => trim(strtolower((string) $r)))->all() : [];
    }

    /** @param list<string>|null $peran null = tanpa saringan (semua bagian) */
    public static function untukPeran(string $slug, ?array $peran): bool
    {
        if ($peran === null || array_intersect($peran, self::ROLE_SEMUA_BAGIAN) !== []) {
            return true;
        }
        $boleh = self::PERAN[substr($slug, 0, 2)] ?? ['*'];

        return in_array('*', $boleh, true) || array_intersect($peran, $boleh) !== [];
    }

    /**
     * Daftar bagian dikelompokkan per sesi (urutan belajar), disaring ke peran pembaca bila $peran diberikan.
     *
     * @param  list<string>|null  $peran  hasil peranUser(); null = semua bagian
     * @return list<array{judul: string, untuk: string, bagian: array<string, string>}>  bagian = slug => judul
     */
    public static function sesi(?array $peran = null): array
    {
        $semua = array_filter(self::daftar(), fn ($slug) => self::untukPeran($slug, $peran), ARRAY_FILTER_USE_KEY);
        $perNomor = [];
        foreach (array_keys($semua) as $slug) {
            $perNomor[substr($slug, 0, 2)] = $slug;
        }

        $hasil = [];
        $terpakai = [];
        foreach (self::SESI as $s) {
            $bagian = [];
            foreach ($s['bagian'] as $nomor) {
                if (isset($perNomor[$nomor])) {
                    $slug = $perNomor[$nomor];
                    $bagian[$slug] = $semua[$slug];
                    $terpakai[$slug] = true;
                }
            }
            if ($bagian !== []) {
                $hasil[] = ['judul' => $s['judul'], 'untuk' => $s['untuk'], 'bagian' => $bagian];
            }
        }

        $sisa = array_diff_key($semua, $terpakai);
        if ($sisa !== []) {
            $hasil[] = ['judul' => 'Lainnya', 'untuk' => '', 'bagian' => $sisa];
        }

        return $hasil;
    }

    /** @return array<string, string> slug => judul, urut sesi belajar (untuk tombol sebelum/berikutnya); $peran seperti sesi() */
    public static function daftarUrutBelajar(?array $peran = null): array
    {
        $hasil = [];
        foreach (self::sesi($peran) as $s) {
            $hasil += $s['bagian'];
        }

        return $hasil;
    }

    public static function ada(?string $slug): bool
    {
        return $slug !== null && preg_match(self::POLA_BAGIAN, $slug) === 1
            && File::exists(base_path(self::FOLDER . "/{$slug}.md"));
    }

    /**
     * @return array{judul: string, html: string, isi: array<string, string>}  isi = daftar subjudul (id => teks)
     */
    public static function bagian(string $slug): array
    {
        $md = (string) File::get(base_path(self::FOLDER . "/{$slug}.md"));
        $html = (string) Str::markdown($md, ['html_input' => 'strip', 'allow_unsafe_links' => false]);

        // Judul halaman sudah tampil di kepala halaman — h1 berkas dibuang.
        $html = preg_replace('#<h1>.*?</h1>#s', '', $html, 1);

        // Gambar relatif → rute gambar tutorial.
        $html = preg_replace_callback('#src="img/([^"]+)"#', fn ($m) => preg_match(self::POLA_GAMBAR, $m[1])
            ? 'src="' . e(route('bantuan.tutorial.gambar', $m[1])) . '" loading="lazy"'
            : 'src=""', $html);

        // Tautan ke bagian lain (`02-x.md` atau `02-x.md#anu`) → rute tutorial.
        $html = preg_replace_callback('#href="(\d{2}-[a-z0-9-]+)\.md(\#[^"]*)?"#', fn ($m) => self::ada($m[1])
            ? 'href="' . e(route('bantuan.tutorial', $m[1])) . ($m[2] ?? '') . '"'
            : 'href="#"', $html);

        // Subjudul h2 diberi id → daftar "Di halaman ini".
        $isi = [];
        $html = preg_replace_callback('#<h2>(.*?)</h2>#s', function ($m) use (&$isi) {
            $teks = trim(html_entity_decode(strip_tags($m[1])));
            $id = Str::slug($teks) ?: 'bagian-' . (count($isi) + 1);
            while (isset($isi[$id])) {
                $id .= '-2';
            }
            $isi[$id] = $teks;

            return '<h2 id="' . $id . '">' . $m[1] . '</h2>';
        }, $html);

        return ['judul' => self::judul($md, $slug), 'html' => $html, 'isi' => $isi];
    }

    /**
     * PENCARIAN CEPAT — cari kata di judul bab, subjudul (h2–h4), dan isi teks bagian yang boleh dibaca $peran.
     * Hasil per subjudul h2 (hanya h2 yang punya id/anchor), urut skor: kata di subjudul > judul bab > isi.
     * Semua kata kunci wajib ada (AND), dicocokkan di AWAL kata ("sep" kena "SEP", tidak kena "resep"),
     * tak peka huruf besar/kecil.
     *
     * @param  list<string>|null  $peran  seperti sesi()
     * @return list<array{slug: string, judulBab: string, anchor: string, judulSeksi: string, cuplikan: string}>
     */
    public static function cari(string $keyword, ?array $peran = null, int $batas = 30): array
    {
        $kataList = self::kataKunci($keyword);
        if ($kataList === []) {
            return [];
        }

        $temuanList = [];
        foreach (self::daftarUrutBelajar($peran) as $slug => $judulBab) {
            foreach (self::seksiCari($slug) as $seksi) {
                $judulBabKecil = mb_strtolower($judulBab);
                $judulSeksiKecil = mb_strtolower($seksi['judulSeksi'] . ' ' . $seksi['subjudul']);
                $teksKecil = mb_strtolower($seksi['teks']);
                $skor = 0;
                foreach ($kataList as $kata) {
                    $pola = self::polaAwalKata($kata);
                    $diSeksi = preg_match($pola, $judulSeksiKecil) === 1;
                    $diBab = preg_match($pola, $judulBabKecil) === 1;
                    $jumlahDiTeks = (int) preg_match_all($pola, $teksKecil);
                    if (!$diSeksi && !$diBab && $jumlahDiTeks === 0) {
                        continue 2;
                    }
                    $skor += ($diSeksi ? 20 : 0) + ($diBab ? 8 : 0) + min($jumlahDiTeks, 10);
                }
                $temuanList[] = [
                    'slug' => $slug,
                    'judulBab' => $judulBab,
                    'anchor' => $seksi['anchor'],
                    'judulSeksi' => $seksi['judulSeksi'],
                    'cuplikan' => self::cuplikan($seksi['teks'], $keyword, $kataList),
                    'skor' => $skor,
                ];
            }
        }

        usort($temuanList, fn ($temuanA, $temuanB) => $temuanB['skor'] <=> $temuanA['skor']);

        return array_map(fn ($temuan) => array_diff_key($temuan, ['skor' => true]), array_slice($temuanList, 0, $batas));
    }

    /** @return list<string> kata kunci huruf kecil, minimal 2 huruf, tanpa duplikat */
    public static function kataKunci(string $keyword): array
    {
        $kataList = preg_split('/\s+/u', mb_strtolower(trim($keyword)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($kataList, fn ($kata) => mb_strlen($kata) >= 2)));
    }

    /**
     * Pecah satu berkas bagian per subjudul h2. Anchor dihitung SAMA dengan bagian() (Str::slug teks h2, '-2' bila kembar).
     * Teks sebelum h2 pertama ikut sebagai seksi "pembuka" (anchor kosong = awal halaman).
     *
     * @return list<array{anchor: string, judulSeksi: string, subjudul: string, teks: string}>
     */
    private static function seksiCari(string $slug): array
    {
        static $memo = [];
        if (isset($memo[$slug])) {
            return $memo[$slug];
        }

        $md = (string) File::get(base_path(self::FOLDER . "/{$slug}.md"));
        $md = (string) preg_replace('/^#\s+.*$/m', '', $md, 1);

        $seksiList = [];
        $anchorTerpakai = [];
        $seksi = ['anchor' => '', 'judulSeksi' => '', 'subjudul' => '', 'baris' => []];
        $dalamKode = false;
        foreach (preg_split('/\R/u', $md) ?: [] as $baris) {
            if (str_starts_with(ltrim($baris), '```')) {
                $dalamKode = !$dalamKode;
            }
            if (!$dalamKode && preg_match('/^##\s+(.+)$/u', $baris, $cocok)) {
                $seksiList[] = $seksi;
                $judulSeksi = trim(html_entity_decode(strip_tags(Str::inlineMarkdown(trim($cocok[1])))));
                $anchor = Str::slug($judulSeksi) ?: 'bagian-' . (count($anchorTerpakai) + 1);
                while (isset($anchorTerpakai[$anchor])) {
                    $anchor .= '-2';
                }
                $anchorTerpakai[$anchor] = true;
                $seksi = ['anchor' => $anchor, 'judulSeksi' => $judulSeksi, 'subjudul' => '', 'baris' => []];
                continue;
            }
            if (!$dalamKode && preg_match('/^#{3,4}\s+(.+)$/u', $baris, $cocok)) {
                $seksi['subjudul'] .= ' ' . $cocok[1];
            }
            $seksi['baris'][] = $baris;
        }
        $seksiList[] = $seksi;

        return $memo[$slug] = array_values(array_filter(array_map(fn ($seksi) => [
            'anchor' => $seksi['anchor'],
            'judulSeksi' => $seksi['judulSeksi'],
            'subjudul' => self::teksPolos($seksi['subjudul']),
            'teks' => self::teksPolos(implode("\n", $seksi['baris'])),
        ], $seksiList), fn ($seksi) => $seksi['judulSeksi'] !== '' || $seksi['teks'] !== ''));
    }

    /** Markdown → teks polos satu baris (gambar dibuang, teks tautan dipertahankan, tanda format dihapus). */
    private static function teksPolos(string $md): string
    {
        $teks = (string) preg_replace('/!\[[^\]]*\]\([^)]*\)/u', ' ', $md);
        $teks = (string) preg_replace('/\[([^\]]*)\]\([^)]*\)/u', '$1', $teks);
        $teks = (string) preg_replace('/^\s*(#{1,6}|>|[-*]|\d+\.)\s+/mu', '', $teks);
        $teks = str_replace(['**', '`', '|', '---', '\\*'], ['', '', ' ', ' ', '*'], $teks);
        $teks = (string) preg_replace('/(?<![\w*])\*(?!\s)|(?<!\s)\*(?![\w*])/u', '', $teks);

        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($teks)));
    }

    /** Pola regex: kata kunci di awal kata (tidak didahului huruf/angka). */
    private static function polaAwalKata(string $kata): string
    {
        return '/(?<![\\p{L}\\p{N}])' . preg_quote($kata, '/') . '/u';
    }

    /** Potongan ±160 huruf di sekitar frasa lengkap; bila tak ada, di sekitar kata kunci pertama yang ditemukan. */
    private static function cuplikan(string $teks, string $keyword, array $kataList): string
    {
        $teksKecil = mb_strtolower($teks);
        $posisi = null;
        $frasa = (string) preg_replace('/\\s+/u', ' ', mb_strtolower(trim($keyword)));
        foreach (array_merge(count($kataList) > 1 ? [$frasa] : [], $kataList) as $kata) {
            if (preg_match(self::polaAwalKata($kata), $teksKecil, $cocok, PREG_OFFSET_CAPTURE) === 1) {
                $posisi = mb_strlen(substr($teksKecil, 0, $cocok[0][1]));
                break;
            }
        }
        if ($posisi === null) {
            return mb_strimwidth($teks, 0, 160, '…');
        }
        $mulai = max(0, $posisi - 60);

        return ($mulai > 0 ? '…' : '') . mb_strimwidth(mb_substr($teks, $mulai), 0, 160, '…');
    }

    private static function judul(string $md, string $slug): string
    {
        if (preg_match('/^#\s+(.+)$/m', $md, $m)) {
            return trim((string) preg_replace('/^Tutorial SI(RUS|KLIK)\s*[—-]\s*/u', '', trim($m[1])));
        }

        return Str::headline(substr($slug, 3));
    }
}
