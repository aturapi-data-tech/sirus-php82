<?php
/**
 * Pemeriksa tampilan baku modul dokumen (docs/modul-dokumen-ri-pattern.md §2a).
 *
 * Jalankan dari akar repo:
 *   php .claude/skills/modul-dokumen/periksa-tampilan.php            # semua modul dokumen
 *   php .claude/skills/modul-dokumen/periksa-tampilan.php <berkas…>  # sebagian saja
 *
 * Memeriksa HTML HASIL RENDER, bukan isi berkas — itu bedanya dengan grep.
 * Pola sejak 2026-12-17 (docs §2b): daftar entri + aksinya ada di KARTU tab, modal hanya berisi formulir.
 *   1. keseimbangan tag kartu & modal
 *   2. tombol tutup di header modal mepet kanan (dibaca lewat DOM: induk & saudaranya)
 *   3. kartu: tombol "Isi … Baru"/"Upload …", tabel daftar di dalam kotak gulir, keterangan saat kosong
 *   4. kartu TIDAK merender isi modal sebelum dibuka ($modalTerbuka)
 *   5. modal: display pasien, tombol Tutup ber-peringatan (tryClose), tanpa tabel daftar entri
 *   6. tanpa judul "… Tersimpan", tanpa "Klik baris …", tanpa max-w-5xl
 *   7. tabel entri tidak memakai array_reverse() (docs §2c)
 *   8. tabel daftar tanpa kolom No, ada panah rincian, Lihat/Cetak/hapus = komponen, label "Lanjutkan Pengisian" utuh
 *   9. header modal = komponen x-modul-dokumen.header & punya ikon
 *  10. kartu, banner, badge status, sel Aksi, tabel daftar, footer = komponen x-modul-dokumen.*
 *  11. tidak ada sisa pola dua layar ($layar / diForm / tambahEntri / kembaliKeDaftar)
 */
require __DIR__ . '/../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
auth()->loginUsingId(1);

function namaKomponen(string $p): string {
    $r = preg_replace('/\.blade\.php$/', '', str_replace('resources/views/pages/', '', $p));
    return 'pages::' . str_replace('/', '.', str_replace('⚡', '', $r));
}
function saldoTag(string $h): array {
    $out = [];
    foreach (['div','section','fieldset','table','ul','ol','p','span'] as $t) {
        $b = preg_match_all('/<'.$t.'[\s>]/i', $h);
        $c = preg_match_all('#</'.$t.'>#i', $h);
        if ($b !== $c) $out[$t] = $b - $c;
    }
    return $out;
}
function tutupMepetKanan(string $h): ?string {
    $doc = new DOMDocument(); libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8" ?><div>' . $h . '</div>'); libxml_clear_errors();
    $xp = new DOMXPath($doc);
    $btn = $xp->query('//button[@*[name()="wire:click"]="closeModal" or @*[name()="x-on:click"]="tryClose()"]')->item(0);
    if (!$btn) return 'tombol tutup tak ada di DOM';
    $par = $btn->parentNode;
    $prev = $btn->previousSibling; while ($prev && $prev->nodeType !== XML_ELEMENT_NODE) $prev = $prev->previousSibling;
    $kPar = $par->getAttribute('class'); $kBtn = $btn->getAttribute('class');
    $kPrev = $prev ? $prev->getAttribute('class') : '';
    if (!str_contains($kPar, 'flex')) return 'tombol tutup bukan anak baris flex';
    $mepet = str_contains($kPar, 'justify-between') || str_contains($kBtn, 'ml-auto') || str_contains($kPrev, 'flex-1');
    return $mepet ? null : 'tombol tutup tak terdorong ke kanan';
}

$berkas = array_slice($argv, 1);
if (!$berkas) $berkas = glob('resources/views/pages/transaksi/*/emr-*/modul-dokumen/*/⚡rm-*-actions.blade.php');
$berkas = array_values(array_filter($berkas, fn($f) => str_contains(file_get_contents($f), '<x-modal')));

$masalah = 0;
foreach ($berkas as $path) {
    $catatan = [];
    $terender = false;
    foreach ([[], ['riHdrNo' => null], ['rjNo' => null]] as $args) {
        try { $t = Livewire\Livewire::test(namaKomponen($path), $args); } catch (\Throwable $e) { continue; }
        $terender = true;
        $kartu = $t->html();
        if ($s = saldoTag($kartu)) $catatan[] = 'tag kartu timpang: ' . json_encode($s);

        // Partial daftar (mis. pengkajian-pre-op *-daftar-tersimpan) ikut dibaca sebagai sumber.
        $sumber = file_get_contents($path)
            . implode('', array_map('file_get_contents', glob(dirname($path) . '/*-daftar-tersimpan.blade.php')));

        // Multi-entri = isi modal baru dirender sesudah dibuka. Dokumen sekali-entri (General Consent, Surat
        // Keterangan, Surat Kematian, Form Transfer) tidak memakai $modalTerbuka: modalnya selalu dirender.
        $multiEntri = str_contains($sumber, '$modalTerbuka');
        $modal = $kartu;
        if ($multiEntri) {
            if (str_contains($kartu, 'tryClose()')) $catatan[] = 'isi modal sudah dirender sebelum dibuka (@if ($modalTerbuka) hilang?)';
            try { $modal = $t->set('modalTerbuka', true)->html(); } catch (\Throwable $e) { $catatan[] = 'modal gagal dirender: ' . substr($e->getMessage(), 0, 80); }
            if ($s = saldoTag($modal)) $catatan[] = 'tag modal timpang: ' . json_encode($s);
        }
        if ($e = tutupMepetKanan($modal)) $catatan[] = $e;

        if (str_contains($sumber, 'display-pasien') && !str_contains($modal, 'display-pasien'))
            $catatan[] = 'display pasien hilang di modal';

        if (preg_match('/Tersimpan\s*<\/h3>/', $modal)) $catatan[] = 'masih ada judul "… Tersimpan"';
        if (str_contains($modal, 'Klik baris')) $catatan[] = 'masih memuat baris petunjuk "Klik baris …"';
        if (str_contains($modal, 'max-w-5xl')) $catatan[] = 'isi terkurung max-w-5xl (harus max-w-full)';
        // Pembungkus isi modal WAJIB min-h-full: min-h-[calc(100vh-8rem)] lebih pendek ±5rem dari panel
        // (h-[calc(100dvh-3rem)]) → footer sticky melayang, ada ruang kosong di bawahnya (2026-09-15).
        if (str_contains($sumber, 'min-h-[calc(100vh-8rem)]')) $catatan[] = 'pembungkus modal min-h-[calc(100vh-8rem)] — pakai min-h-full supaya footer menempel di dasar';

        // Urutan tabel entri: terbaru di atas, bukan urutan simpan.
        if (str_contains($sumber, 'array_reverse(')) $catatan[] = 'masih array_reverse() — pakai collect()->sortByDesc(strtotime(strtr(…)))';


        // Bentuk tabel daftar (docs §2a "Tabel daftar", BAKU 2026-09-08).
        // Kolom No: hanya <thead> PERTAMA di blok daftar (tabel di baris rincian/formulir boleh bernomor).
        // Tabel daftar berkomponen: kolom dibaca dari :kolom (thead pertama di sumber = tabel bersarang baris rincian).
        if (preg_match('/<x-modul-dokumen\.tabel-daftar[^>]*:kolom="\[(.*?)\]"/s', $sumber, $kolomDaftar)) {
            if (preg_match("/'No\\.?'/i", $kolomDaftar[1])) $catatan[] = 'tabel daftar masih punya kolom No';
        }
        // Isi tabel daftar saja — tombol di dalam formulir tidak ikut diperiksa.
        $tabelDaftar = preg_match('/<x-modul-dokumen\.tabel-daftar.*?<\/x-modul-dokumen\.tabel-daftar>/s', $sumber, $potongan) ? $potongan[0] : '';
        if (preg_match('/<x-(info|primary|secondary|outline)-button[^>]*wire:click="cetak[A-Za-z]*\(/', $tabelDaftar))  // cetak(…)/cetakFormA(…) per entri; cetakSemua tanpa kurung = cetak seluruh catatan, boleh berteks
            $catatan[] = 'Cetak di tabel daftar masih tombol berteks (harus <x-cetak-button> ikon saja)';
        if (preg_match('/>\s*Lanjutkan\s*<\//', $sumber)) $catatan[] = 'label "Lanjutkan" harus "Lanjutkan Pengisian"';
        if (preg_match('/<x-secondary-button[^>]*wire:click="(viewEntry|lihat)[^>]*>(?:(?!<\/x-secondary-button>).)*>\s*Lihat\s*<\/x-secondary-button>/s', $tabelDaftar))
            $catatan[] = 'Lihat di tabel daftar masih tombol berteks (harus <x-lihat-button>)';
        if (preg_match('/<x-(outline|danger|icon)-button[^>]*wire:click(\.prevent)?="(hapus|remove|delete)/', $tabelDaftar))
            $catatan[] = 'hapus di tabel daftar masih tombol manual (harus <x-hapus-button>)';

        // Banner status (terkunci / mode lihat / melanjutkan draft) WAJIB komponen x-modul-dokumen.banner.
        if (preg_match('/<div[^>]*class="[^"]*(text-amber-700 bg-amber-50|text-sky-700 bg-sky-50|bg-brand-lime\/10 border border-brand-lime)/', $sumber))
            $catatan[] = 'banner status ditulis tangan — pakai <x-modul-dokumen.banner jenis="terkunci|lihat|lanjut">';

        // Tabel layar daftar WAJIB komponen x-modul-dokumen.tabel-daftar (kecuali Case Manager: tabel Form A bersarang Form B).
        if ($multiEntri && !str_contains($path, 'case-manager') && !str_contains($sumber, '<x-modul-dokumen.tabel-daftar'))
            $catatan[] = 'tabel layar daftar tidak memakai <x-modul-dokumen.tabel-daftar>';

        // Badge status entri WAJIB komponen x-modul-dokumen.status-entri (Terkunci/Draft ditulis tangan ditolak).
        if (preg_match('/<x-badge[^>]*>\s*Terkunci\s*<\/x-badge>/', $sumber))
            $catatan[] = 'badge Terkunci/Draft ditulis tangan — pakai <x-modul-dokumen.status-entri :final="…" />';

        // Kartu di tab WAJIB komponen x-modul-dokumen.kartu (judul · badge · deskripsi · tombol Buka + pratinjau).
        if (!str_contains($sumber, '<x-modul-dokumen.kartu'))
            $catatan[] = 'kartu di tab tidak memakai <x-modul-dokumen.kartu>';

        // Header modal WAJIB komponen x-modul-dokumen.header (ikon · judul · deskripsi · badge · tutup),
        // bukan markup tulis-tangan — sejak 2026-09-15 (71 modal dikonversi).
        if (!str_contains($sumber, '<x-modul-dokumen.header'))
            $catatan[] = 'header modal tidak memakai <x-modul-dokumen.header>';

        // Header modal WAJIB ikon (kotak w-7 h-7 rounded-lg) sebelum judul — docs §2a "Penamaan".
        if (!str_contains($modal, 'w-7 h-7 rounded-lg'))
            $catatan[] = 'header modal tanpa ikon (kotak w-7 h-7 rounded-lg sebelum judul)';

        if (preg_match('/diForm\(|\$layar\b|tambahEntri|kembaliKeDaftar/', $sumber))
            $catatan[] = 'sisa pola dua layar ($layar/diForm/tambahEntri/kembaliKeDaftar)';

        if ($multiEntri) {
            $berkasLuar = str_contains($path, 'berkas-luar'); // tanpa draft/kunci: footernya sendiri (Upload Berkas)
            if (!$berkasLuar && !str_contains($sumber, '<x-modul-dokumen.footer')) $catatan[] = 'footer modal tidak memakai <x-modul-dokumen.footer>';
            if (!str_contains($sumber, '<x-modul-dokumen.aksi-entri')) $catatan[] = 'sel Aksi tabel daftar tidak memakai <x-modul-dokumen.aksi-entri>';
            if (preg_match('/<x-confirm-button[^>]*action="bukaKunci(Form)?\(/', $tabelDaftar)) $catatan[] = 'Buka Kunci entri ditulis tangan (pakai <x-modul-dokumen.aksi-entri>)';
            if (!str_contains($sumber, 'rotate-90')) $catatan[] = 'tabel daftar tanpa panah rincian (baris expand)';
            if (!preg_match('/Isi (Formulir|Form A) Baru|Upload Berkas Baru/', $kartu)) $catatan[] = 'kartu tanpa tombol Isi Formulir Baru';
            if (!str_contains($kartu, 'Belum ada')) $catatan[] = 'kartu tanpa keterangan saat kosong';
            if (str_contains($kartu, '<table') && !str_contains($kartu, 'max-h-[32rem]')) $catatan[] = 'tabel daftar tidak di kotak gulir (prop kartu hilang)';
            if (!preg_match('/x-on:click="tryClose\(\)"/', $modal)) $catatan[] = 'tombol Tutup modal tanpa peringatan belum-disimpan (tryClose)';
            $isiBerkas = file_get_contents($path); // tanpa partial daftar, yang ditempel di ujung $sumber
            if ((int) strpos($isiBerkas, '<x-modul-dokumen.tabel-daftar') > strpos($isiBerkas, '<x-modal ')) $catatan[] = 'tabel daftar ada di dalam modal (harus di kartu)';
            if (!preg_match("/#\[On\('simpan-[a-z-]+'\)\]/", $sumber)) $catatan[] = 'method simpan tanpa #[On(\'simpan-…\')] — "Simpan & Tutup" di peringatan tidak jalan';
        }
        break;
    }
    if (!$terender) $catatan[] = 'gagal dirender';
    if ($catatan) { $masalah++; printf("✗ %-46s %s\n", substr(basename($path), 0, 46), implode(' | ', $catatan)); }
}
printf("\nDIPERIKSA %d modul | BERMASALAH %d\n", count($berkas), $masalah);
exit($masalah > 0 ? 1 : 0);
