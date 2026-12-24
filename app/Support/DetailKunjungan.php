<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Bantuan susun "detail kunjungan" di modal Kelengkapan EMR RJ / UGD / RI (tab Pendaftaran & Administrasi
 * dan kelompok "Di Luar Hitungan %"). Hasilnya [label => teks siap tampil]; nilai kosong dibuang oleh
 * buangNilaiKosong() lalu dirender komponen x-kelengkapan-emr.tab-medis-administrasi.
 *
 * Asal: modal Detail Kunjungan RJ (⚡info-kunjungan-rj, dihapus 2026-12-24 — digabung ke Kelengkapan EMR).
 */
final class DetailKunjungan
{
    /** Gabung potongan teks yang terisi dengan pemisah; kosong semua → null (baris tidak tampil). */
    public static function gabung(array $potonganList, string $pemisah = ' · '): ?string
    {
        $terisi = array_filter(array_map(fn($potongan) => is_string($potongan) ? trim($potongan) : $potongan, $potonganList), fn($potongan) => filled($potongan) && $potongan !== '-');

        return $terisi ? implode($pemisah, $terisi) : null;
    }

    public static function rupiah(int $nilai): string
    {
        return 'Rp ' . number_format($nilai, 0, ',', '.');
    }

    public static function formatTanggal(?string $tanggal): ?string
    {
        return filled($tanggal) ? Carbon::parse($tanggal)->format('d/m/Y') : null;
    }

    /** Masa berlaku rujukan 3 bulan; sisa hari dihitung dari TANGGAL KUNJUNGAN ('d/m/Y H:i:s'), bukan hari ini. */
    public static function masaBerlakuRujukan(?string $tglRujukan, ?string $tglKunjungan): ?string
    {
        if (blank($tglRujukan)) {
            return null;
        }

        $mulai = Carbon::parse($tglRujukan);
        $batas = $mulai->copy()->addMonths(3);
        $acuan = filled($tglKunjungan) ? Carbon::createFromFormat('d/m/Y H:i:s', $tglKunjungan)->startOfDay() : now()->startOfDay();
        $sisaHari = (int) $acuan->diffInDays($batas, false);

        return $mulai->format('d/m/Y') . ' s/d ' . $batas->format('d/m/Y') . ' (sisa ' . $sisaHari . ' hari saat kunjungan)';
    }

    public static function labelDiagnosaAwal(?string $icdX): ?string
    {
        if (blank($icdX)) {
            return null;
        }
        // icdx kembar di master (skill diagnosa-flow) — cukup ambil satu deskripsi untuk tampilan.
        $deskripsi = DB::table('rsmst_mstdiags')->where('icdx', $icdX)->value('diag_desc');

        return $icdX . ($deskripsi ? ' — ' . $deskripsi : '');
    }

    /**
     * Bagian "SEP" dari sep.reqSep.request.t_sep (bentuk sama di RJ / UGD / RI).
     * $tglKunjungan 'd/m/Y H:i:s' = patokan sisa masa berlaku rujukan.
     */
    public static function bagianSep(array $dataDaftar, ?string $tglKunjungan): array
    {
        $tSep = $dataDaftar['sep']['reqSep']['request']['t_sep'] ?? [];

        // Label sama dgn tujuanKunjOptions / assesmentPelOptions di vclaim-rj-actions.
        $tujuanKunjungan = match ((string) ($tSep['tujuanKunj'] ?? '')) {
            '0' => 'Normal',
            '1' => 'Prosedur',
            '2' => 'Konsul Dokter',
            default => null,
        };
        $assesmenPelayanan = match ((string) ($tSep['assesmentPel'] ?? '')) {
            '1' => 'Poli spesialis tidak tersedia pada hari sebelumnya',
            '2' => 'Jam Poli telah berakhir pada hari sebelumnya',
            '3' => 'Dokter Spesialis yang dimaksud tidak praktek pada hari sebelumnya',
            '4' => 'Atas Instruksi RS',
            '5' => 'Tujuan Kontrol',
            default => null,
        };

        return [
            'No SEP' => self::gabung([
                $dataDaftar['sep']['noSep'] ?? ($dataDaftar['noSep'] ?? null),
                self::formatTanggal($tSep['tglSep'] ?? null),
            ]),
            'Peserta' => self::gabung([
                $tSep['noKartu'] ?? null,
                filled($tSep['klsRawat']['klsRawatHak'] ?? null) ? 'Hak Kelas ' . $tSep['klsRawat']['klsRawatHak'] : null,
            ]),
            'Kode BPJS' => self::gabung([
                filled($tSep['poli']['tujuan'] ?? null) ? 'Poli ' . $tSep['poli']['tujuan'] : null,
                filled($tSep['dpjpLayan'] ?? null) ? 'DPJP ' . $tSep['dpjpLayan'] : null,
            ]),
            'Rujukan' => self::gabung([
                $tSep['rujukan']['noRujukan'] ?? null,
                filled($tSep['rujukan']['ppkRujukan'] ?? null) ? 'dari ' . $tSep['rujukan']['ppkRujukan'] : null,
            ], ' '),
            'Masa Berlaku Rujukan' => self::masaBerlakuRujukan($tSep['rujukan']['tglRujukan'] ?? null, $tglKunjungan),
            'No Surat Kontrol' => $tSep['skdp']['noSurat'] ?? null,
            'Diagnosa Awal' => self::labelDiagnosaAwal($tSep['diagAwal'] ?? null),
            'Tujuan' => self::gabung([$tujuanKunjungan, $assesmenPelayanan]),
            'Catatan' => $tSep['catatan'] ?? null,
        ];
    }

    /**
     * Prosedur ICD-9 + teks bebas dokter (bentuk JSON sama di RJ / UGD / RI).
     */
    public static function teksProsedur(array $dataDaftar): ?string
    {
        $procedureFreeText = trim((string) ($dataDaftar['procedureFreeText'] ?? ''));
        $adaTeksBebas = $procedureFreeText !== '' && $procedureFreeText !== '-';

        return self::gabung([
            collect($dataDaftar['procedure'] ?? [])
                ->filter(fn($prosedur) => is_array($prosedur))
                ->map(fn($prosedur) => self::gabung([$prosedur['procedureId'] ?? null, $prosedur['procedureDesc'] ?? null], ' — '))
                ->filter()
                ->implode("\n"),
            empty($dataDaftar['procedure']) && $adaTeksBebas ? 'Belum dikode ICD-9' : null,
            $adaTeksBebas ? 'Catatan dokter: ' . $procedureFreeText : null,
        ], "\n");
    }

    /**
     * "13:44:07 Daftar → 14:28:20 Masuk Poli → …" — tanggal ditulis sekali di depan bila semua hari yang sama.
     *
     * @param array<string, string> $labelPerTask kunci taskIdPelayanan => label, urut tampil
     */
    public static function alurWaktuPelayanan(array $taskId, array $labelPerTask): ?string
    {
        $langkahList = collect($labelPerTask)->filter(fn($label, $kunci) => filled($taskId[$kunci] ?? null));
        if ($langkahList->isEmpty()) {
            return null;
        }

        $tanggalList = $langkahList->keys()->map(fn($kunci) => substr($taskId[$kunci], 0, 10))->unique();
        $satuHari = $tanggalList->count() === 1;

        $alur = $langkahList
            ->map(fn($label, $kunci) => ($satuHari ? substr($taskId[$kunci], 11) : $taskId[$kunci]) . ' ' . $label)
            ->implode(' → ');

        return ($satuHari ? $tanggalList->first() . ': ' : '') . $alur;
    }

    /** Selisih menit dua waktu 'd/m/Y H:i:s' (null bila salah satu kosong / terbalik). */
    public static function menitAntara(?string $dari, ?string $sampai): ?int
    {
        if (blank($dari) || blank($sampai)) {
            return null;
        }
        try {
            $selisih = (int) Carbon::createFromFormat('d/m/Y H:i:s', $dari)->diffInMinutes(Carbon::createFromFormat('d/m/Y H:i:s', $sampai), false);
        } catch (\Throwable) {
            return null;
        }

        return $selisih >= 0 ? $selisih : null;
    }

    public static function teksMenit(int $jumlahMenit): string
    {
        return $jumlahMenit < 1 ? '< 1 mnt' : $jumlahMenit . ' mnt';
    }

    /**
     * Rincian biaya [kunci komponen => nominal] → [label => "Rp …"] (hanya > 0), plus Total & Pembayaran.
     *
     * @param array<string, int>    $biaya
     * @param array<string, string> $labelBiaya kunci => label, urut tampil (ikut layar Administrasi jalurnya)
     * @return array{rincian: array<string, string>, tagihan: int, sisa: int}
     */
    public static function rincianBiaya(array $biaya, array $labelBiaya, int $totalBiaya, int $diskon, int $sudahBayar, string $labelBayar = 'Dibayar'): array
    {
        $rincianBiaya = [];
        foreach ($labelBiaya as $kunci => $label) {
            if (($biaya[$kunci] ?? 0) > 0) {
                $rincianBiaya[$label] = self::rupiah($biaya[$kunci]);
            }
        }
        $tagihan = max(0, $totalBiaya - $diskon);
        $sisaTagihan = max(0, $tagihan - $sudahBayar);
        $rincianBiaya['Total'] = self::rupiah($totalBiaya) . ($diskon > 0 ? ' − diskon ' . self::rupiah($diskon) . ' = ' . self::rupiah($tagihan) : '');
        $rincianBiaya['Pembayaran'] = $labelBayar . ' ' . self::rupiah($sudahBayar) . ' · Sisa ' . self::rupiah($sisaTagihan);

        return ['rincian' => $rincianBiaya, 'tagihan' => $tagihan, 'sisa' => $sisaTagihan];
    }

    /** Buang label bernilai kosong, lalu bagian & kelompok yang jadi kosong. */
    public static function buangNilaiKosong(array $kelompokList): array
    {
        return collect($kelompokList)
            ->map(fn(array $bagianList) => collect($bagianList)
                ->map(fn(array $isiBagian) => array_filter($isiBagian, fn($nilai) => filled($nilai) && $nilai !== '-'))
                ->filter()
                ->all())
            ->filter()
            ->all();
    }
}
